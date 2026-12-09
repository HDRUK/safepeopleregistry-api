<?php

namespace Tests\Feature;

use App\Models\CustodianHasFile;
use App\Models\CustodianUser;
use App\Models\File;
use App\Models\User;
use App\Models\UserDeclarationSignature;
use App\Services\Declarations\DeclarationSeal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use KeycloakGuard\ActingAsKeycloakUser;
use Spatie\Activitylog\Models\Activity;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\Authorisation;
use Tests\Traits\CustodianActors;
use Tests\Traits\DeclarationFixtures;

class UserDeclarationTest extends TestCase
{
    use Authorisation;
    use ActingAsKeycloakUser;
    use CustodianActors;
    use DeclarationFixtures;

    private int $custodianId;

    public function setUp(): void
    {
        parent::setUp();
        Feature::activate('UserDeclarationsEnabled');
        $this->withUsers(true);
        $custodianUser = CustodianUser::find($this->custodian_admin->custodian_user_id);
        $this->grantCustodianAdmin($custodianUser);
        $this->custodianId = $custodianUser->custodian_id;
        Storage::fake($this->scannedDisk());
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as($user)
    {
        return $this->actingAsKeycloakUser($user, $this->getMockedKeycloakPayload())->actingAs($user);
    }

    private function signUrl(?int $custodianId = null, ?int $registryId = null): string
    {
        return '/api/v1/registries/' . ($registryId ?? $this->user->registry_id) . '/declarations/' . ($custodianId ?? $this->custodianId) . '/sign';
    }

    private function listUrl(?int $registryId = null): string
    {
        return '/api/v1/registries/' . ($registryId ?? $this->user->registry_id) . '/declarations';
    }

    private function otherResearcher(): User
    {
        return User::where('user_group', User::GROUP_USERS)
            ->where('id', '!=', $this->user->id)
            ->whereNotNull('registry_id')
            ->firstOrFail();
    }

    // ---------------------------------------------------------------- feature flag

    public function test_every_declaration_route_is_behind_the_feature_flag(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/') && str_contains($route->uri(), 'declaration'))
            ->reject(fn ($route) => str_contains($route->uri(), 'sro_declaration') || str_contains($route->uri(), 'sro-declaration'));

        $this->assertGreaterThanOrEqual(10, $routes->count());
        foreach ($routes as $route) {
            $this->assertContains('feature:UserDeclarationsEnabled', $route->middleware(), $route->uri() . ' is not behind the flag');
            $this->assertContains('auth:api', $route->middleware(), $route->uri() . ' is not authenticated');
        }
    }

    // ---------------------------------------------------------------- signing (regressions)

    public function test_an_empty_name_is_rejected(): void
    {
        $this->configureDeclaration($this->custodianId);

        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => '  '])->assertStatus(400);
        $this->assertSame(0, UserDeclarationSignature::count());
    }

    public function test_a_name_that_does_not_match_the_profile_is_rejected(): void
    {
        $this->configureDeclaration($this->custodianId);

        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => 'Somebody Else'])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'signed_name');
        $this->assertSame(0, UserDeclarationSignature::count());
    }

    public function test_a_user_cannot_sign_for_somebody_else(): void
    {
        $this->configureDeclaration($this->custodianId);
        $other = $this->otherResearcher();

        $this->as($this->user)
            ->json('POST', $this->signUrl(null, $other->registry_id), ['signed_name' => $this->fullName($other)])
            ->assertStatus(403);
        $this->assertSame(0, UserDeclarationSignature::count());
    }

    public function test_a_custodian_user_cannot_sign(): void
    {
        $this->configureDeclaration($this->custodianId);

        $this->as($this->custodian_admin)
            ->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])
            ->assertStatus(403);
    }

    public function test_signing_a_custodian_without_a_declaration_returns_not_found(): void
    {
        $other = $this->otherCustodian();

        $this->as($this->user)
            ->json('POST', $this->signUrl($other->id), ['signed_name' => $this->fullName($this->user)])
            ->assertStatus(404);
    }

    public function test_the_signing_method_must_match_the_declaration_type(): void
    {
        $this->configureDeclaration($this->custodianId);
        $scan = $this->makeProcessedFile(File::FILE_TYPE_USER_DECLARATION, $this->user->registry_id);

        $this->as($this->user)->json('POST', $this->signUrl(), ['file_id' => $scan->id])->assertStatus(400);

        $template = $this->makeCustodianDeclarationFile($this->custodianId);
        $this->configureDeclaration($this->custodianId, ['type' => 'pdf', 'body' => null, 'file_id' => $template->id]);

        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(400);
        $this->assertSame(0, UserDeclarationSignature::count());
    }

    public function test_an_uploaded_scan_must_be_the_users_own_processed_declaration(): void
    {
        $template = $this->makeCustodianDeclarationFile($this->custodianId);
        $this->configureDeclaration($this->custodianId, ['type' => 'pdf', 'body' => null, 'file_id' => $template->id]);

        $someoneElses = $this->makeProcessedFile(File::FILE_TYPE_USER_DECLARATION, $this->otherResearcher()->registry_id);
        $unscanned = $this->makeProcessedFile(File::FILE_TYPE_USER_DECLARATION, $this->user->registry_id, File::FILE_STATUS_PENDING);
        $wrongType = $this->makeProcessedFile(File::FILE_TYPE_CV, $this->user->registry_id);

        foreach ([$someoneElses, $unscanned, $wrongType] as $file) {
            $this->as($this->user)->json('POST', $this->signUrl(), ['file_id' => $file->id])->assertStatus(400);
        }
        $this->assertSame(0, UserDeclarationSignature::count());
    }

    // ---------------------------------------------------------------- signing (happy paths)

    public function test_a_user_can_sign_an_embedded_declaration_by_typing_their_name(): void
    {
        Carbon::setTestNow('2026-03-12 10:00:00');
        $this->configureDeclaration($this->custodianId);
        $typed = '  ' . strtoupper($this->user->first_name) . '   ' . strtolower($this->user->last_name) . ' ';

        $response = $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $typed]);

        $response->assertStatus(201)
            ->assertJsonPath('data.method', 'typed')
            ->assertJsonPath('data.status', 'signed')
            ->assertJsonPath('data.version.version', 1)
            ->assertJsonPath('data.expires_at', '2027-03-12T10:00:00.000000Z');

        $signature = UserDeclarationSignature::firstOrFail();
        $this->assertSame($this->user->id, $signature->user_id);
        $this->assertSame($signature->version->content_hash, $signature->content_hash);
        $this->assertNotEmpty($signature->ip_address);
        $this->assertTrue($signature->hasValidSeal());

        $certificate = File::findOrFail($signature->certificate_file_id);
        $this->assertSame(File::FILE_STATUS_PROCESSED, $certificate->status);
        $this->assertStringStartsWith('%PDF', Storage::disk($this->scannedDisk())->get($certificate->path));

        $this->assertTrue(Activity::where('event', 'user_declaration_signed')->where('subject_id', $this->user->id)->exists());
    }

    public function test_an_indefinite_declaration_never_expires(): void
    {
        $this->configureDeclaration($this->custodianId, ['validity_months' => null]);

        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])
            ->assertStatus(201)
            ->assertJsonPath('data.expires_at', null);
    }

    public function test_a_user_can_sign_a_pdf_declaration_by_uploading_a_scan(): void
    {
        $template = $this->makeCustodianDeclarationFile($this->custodianId);
        $this->configureDeclaration($this->custodianId, ['type' => 'pdf', 'body' => null, 'file_id' => $template->id]);
        $scan = $this->makeProcessedFile(File::FILE_TYPE_USER_DECLARATION, $this->user->registry_id);

        $this->as($this->user)->json('POST', $this->signUrl(), ['file_id' => $scan->id])
            ->assertStatus(201)
            ->assertJsonPath('data.method', 'upload')
            ->assertJsonPath('data.signed_name', null)
            ->assertJsonPath('data.file.id', $scan->id);

        $this->assertTrue(UserDeclarationSignature::firstOrFail()->hasValidSeal());
    }

    public function test_a_new_version_does_not_invalidate_an_existing_signature(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->linkUserToCustodian($this->user, $this->custodianId);
        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);

        $this->configureDeclaration($this->custodianId, ['body' => 'Version two.']);

        $this->as($this->user)->json('GET', $this->listUrl())
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'signed')
            ->assertJsonPath('data.0.declaration.version', 2)
            ->assertJsonPath('data.0.signature.version.version', 1);
    }

    public function test_an_expired_signature_is_reported_as_expired(): void
    {
        Carbon::setTestNow('2024-01-01 09:00:00');
        $this->configureDeclaration($this->custodianId, ['validity_months' => 6]);
        $this->linkUserToCustodian($this->user, $this->custodianId);
        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);

        Carbon::setTestNow('2024-07-02 09:00:00');

        $this->as($this->user)->json('GET', $this->listUrl())
            ->assertJsonPath('data.0.status', 'expired')
            ->assertJsonPath('data.0.signature.status', 'expired');
    }

    // ---------------------------------------------------------------- listing

    public function test_a_user_cannot_list_somebody_elses_declarations(): void
    {
        $this->as($this->user)->json('GET', $this->listUrl($this->otherResearcher()->registry_id))->assertStatus(403);
    }

    public function test_the_list_shows_project_custodians_and_pre_signed_custodians(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->linkUserToCustodian($this->user, $this->custodianId, 'Genomic Markers Study');

        $preSigned = $this->otherCustodian();
        $this->configureDeclaration($preSigned->id);

        $noDeclaration = $this->otherCustodian();
        $this->linkUserToCustodian($this->user, $noDeclaration->id);

        $before = $this->as($this->user)->json('GET', $this->listUrl())->assertStatus(200)->json('data');
        $this->assertSame([$this->custodianId], array_column(array_column($before, 'custodian'), 'id'));
        $this->assertSame('not_signed', $before[0]['status']);
        $this->assertSame(['Genomic Markers Study'], array_column($before[0]['projects'], 'title'));
        $this->assertArrayNotHasKey('body', $before[0]['declaration']);

        $this->as($this->user)->json('POST', $this->signUrl($preSigned->id), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);

        $after = collect($this->as($this->user)->json('GET', $this->listUrl())->json('data'))->keyBy('custodian.id');
        $this->assertEqualsCanonicalizing([$this->custodianId, $preSigned->id], $after->keys()->all());
        $this->assertSame('signed', $after[$preSigned->id]['status']);
        $this->assertSame([], $after[$preSigned->id]['projects']);
    }

    public function test_the_detail_view_returns_the_current_text(): void
    {
        $this->configureDeclaration($this->custodianId);

        $this->as($this->user)->json('GET', $this->listUrl() . '/' . $this->custodianId)
            ->assertStatus(200)
            ->assertJsonPath('data.custodian.id', $this->custodianId)
            ->assertJsonPath('data.status', 'not_signed')
            ->assertJsonPath('data.declaration.body', "I will keep the data safe.\nI will not re-identify individuals.");
    }

    public function test_available_lists_enabled_custodians_with_a_declaration(): void
    {
        $this->configureDeclaration($this->custodianId);
        $disabled = $this->otherCustodian();
        $disabled->update(['enabled' => 0]);
        $this->configureDeclaration($disabled->id);
        $this->otherCustodian(); // no declaration

        $this->as($this->user)->json('GET', '/api/v1/declarations/available')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.custodian_id', $this->custodianId)
            ->assertJsonPath('data.0.type', 'embedded');
    }

    // ---------------------------------------------------------------- downloads

    public function test_the_embedded_declaration_downloads_as_a_generated_pdf(): void
    {
        $this->configureDeclaration($this->custodianId);

        $response = $this->as($this->user)->get("/api/v1/declarations/{$this->custodianId}/download");

        $response->assertStatus(200)->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_pdf_declaration_downloads_the_custodians_file(): void
    {
        $template = $this->makeCustodianDeclarationFile($this->custodianId);
        $this->configureDeclaration($this->custodianId, ['type' => 'pdf', 'body' => null, 'file_id' => $template->id]);

        $response = $this->as($this->user)->get("/api/v1/declarations/{$this->custodianId}/download");

        $response->assertStatus(200);
        $this->assertSame("%PDF-1.4\n% test file\n", $response->streamedContent());
    }

    public function test_a_user_can_download_their_own_certificate_but_not_someone_elses(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);
        $signature = UserDeclarationSignature::firstOrFail();

        $own = $this->as($this->user)->get("/api/v1/registries/{$this->user->registry_id}/declaration_signatures/{$signature->id}/download");
        $own->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $own->streamedContent());

        $other = $this->otherResearcher();
        $this->as($other)->get("/api/v1/registries/{$this->user->registry_id}/declaration_signatures/{$signature->id}/download")->assertStatus(403);
        $this->as($other)->get("/api/v1/registries/{$other->registry_id}/declaration_signatures/{$signature->id}/download")->assertStatus(404);
    }

    public function test_a_signature_whose_file_is_missing_returns_the_standard_not_found_response(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);
        $signature = UserDeclarationSignature::firstOrFail();
        Storage::disk($this->scannedDisk())->delete(File::findOrFail($signature->certificate_file_id)->path);

        foreach ([
            "/api/v1/registries/{$this->user->registry_id}/declaration_signatures/{$signature->id}/download" => $this->user,
            "/api/v1/custodians/{$this->custodianId}/declaration_signatures/{$signature->id}/download" => $this->custodian_admin,
        ] as $url => $actor) {
            $this->as($actor)->get($url)
                ->assertStatus(404)
                ->assertExactJson(['message' => 'not found', 'data' => null]);
        }
    }

    // ---------------------------------------------------------------- uploads through /files

    public function test_only_an_admin_of_the_custodian_can_upload_a_declaration_file(): void
    {
        Storage::fake(config('speedi.system.scanning_filesystem_disk') . '_unscanned');
        $payload = fn () => [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('declaration.pdf', 10, 'application/pdf'),
            'file_type' => File::FILE_TYPE_CUSTODIAN_DECLARATION,
            'entity_type' => 'custodian',
            'custodian_id' => $this->custodianId,
        ];

        [$approver] = $this->makeCustodianUserActor($this->custodianId, 'CUSTODIAN_APPROVER');
        $this->as($approver)->post('/api/v1/files', $payload())->assertStatus(403);
        $this->as($this->user)->post('/api/v1/files', $payload())->assertStatus(403);

        $this->as($this->custodian_admin)->post('/api/v1/files', $payload())
            ->assertStatus(200)
            ->assertJsonPath('data.type', File::FILE_TYPE_CUSTODIAN_DECLARATION)
            ->assertJsonPath('data.status', File::FILE_STATUS_PENDING);

        $uploaded = File::where('type', File::FILE_TYPE_CUSTODIAN_DECLARATION)->latest('id')->firstOrFail();
        $this->assertTrue(CustodianHasFile::where(['custodian_id' => $this->custodianId, 'file_id' => $uploaded->id])->exists());
        $this->assertSame(1, File::where('type', File::FILE_TYPE_CUSTODIAN_DECLARATION)->count(), 'refused uploads must not be stored');
    }

    public function test_custodian_declaration_uploads_are_refused_while_the_flag_is_off(): void
    {
        Feature::deactivate('UserDeclarationsEnabled');
        Storage::fake(config('speedi.system.scanning_filesystem_disk') . '_unscanned');

        $this->as($this->custodian_admin)->post('/api/v1/files', [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('declaration.pdf', 10, 'application/pdf'),
            'file_type' => File::FILE_TYPE_CUSTODIAN_DECLARATION,
            'entity_type' => 'custodian',
            'custodian_id' => $this->custodianId,
        ])->assertStatus(403);

        $this->assertFalse(File::where('type', File::FILE_TYPE_CUSTODIAN_DECLARATION)->exists());
    }

    public function test_the_seal_covers_the_evidence(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', $this->signUrl(), ['signed_name' => $this->fullName($this->user)])->assertStatus(201);
        $signature = UserDeclarationSignature::firstOrFail();

        $this->assertTrue(app(DeclarationSeal::class)->verify($signature->sealPayload(), $signature->seal));

        $signature->signed_name = 'Someone Else';
        $this->assertFalse($signature->hasValidSeal());
    }
}
