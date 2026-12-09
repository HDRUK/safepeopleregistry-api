<?php

namespace Tests\Feature;

use App\Models\CustodianDeclaration;
use App\Models\CustodianDeclarationVersion;
use App\Models\CustodianHasFile;
use App\Models\CustodianUser;
use App\Models\File;
use App\Models\UserDeclarationSignature;
use App\Models\ValidationCheck;
use App\Models\ValidationLog;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use KeycloakGuard\ActingAsKeycloakUser;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\Authorisation;
use Tests\Traits\CustodianActors;
use Tests\Traits\DeclarationFixtures;

class CustodianDeclarationTest extends TestCase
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

    private function url(?int $custodianId = null): string
    {
        return '/api/v1/custodians/' . ($custodianId ?? $this->custodianId) . '/declaration';
    }

    private function as($user)
    {
        return $this->actingAsKeycloakUser($user, $this->getMockedKeycloakPayload())->actingAs($user);
    }

    /** @return array<string, mixed> */
    private function embeddedPayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'embedded',
            'body' => 'I will keep the data safe.',
            'validity_months' => 12,
            'requires_manual_check' => false,
        ], $overrides);
    }

    // ---------------------------------------------------------------- authorisation (regressions)

    private const NOT_SCANNED = 'This PDF declaration has not passed its virus scan. Wait for the scan to finish, or upload it again.';

    private const NOT_OURS = 'Choose a PDF declaration uploaded by this Custodian.';

    private function savePdf(?int $fileId): TestResponse
    {
        return $this->as($this->custodian_admin)
            ->json('PUT', $this->url(), ['type' => 'pdf', 'file_id' => $fileId, 'validity_months' => null, 'requires_manual_check' => false]);
    }

    public function test_a_custodian_approver_cannot_change_the_declaration(): void
    {
        [$approver] = $this->makeCustodianUserActor($this->custodianId, 'CUSTODIAN_APPROVER');

        $this->as($approver)->json('PUT', $this->url(), $this->embeddedPayload())->assertStatus(403);

        $this->assertFalse(CustodianDeclaration::where('custodian_id', $this->custodianId)->exists());
    }

    public function test_a_read_only_custodian_user_is_refused_then_an_admin_is_allowed(): void
    {
        [$readOnly] = $this->makeCustodianUserActor($this->custodianId, 'CUSTODIAN_READ_ONLY');

        $this->as($readOnly)->json('PUT', $this->url(), $this->embeddedPayload())->assertStatus(403);
        $this->assertFalse(CustodianDeclaration::where('custodian_id', $this->custodianId)->exists());

        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload())->assertStatus(200);
    }

    public function test_a_custodian_admin_cannot_change_or_view_another_custodians_declaration(): void
    {
        $other = $this->otherCustodian();

        $this->as($this->custodian_admin)->json('PUT', $this->url($other->id), $this->embeddedPayload())->assertStatus(403);
        $this->as($this->custodian_admin)->json('GET', $this->url($other->id))->assertStatus(403);
    }

    public function test_a_researcher_cannot_view_or_change_custodian_configuration(): void
    {
        $this->as($this->user)->json('GET', $this->url())->assertStatus(403);
        $this->as($this->user)->json('PUT', $this->url(), $this->embeddedPayload())->assertStatus(403);
    }

    // ---------------------------------------------------------------- validation (regressions)

    public function test_embedded_declarations_need_text(): void
    {
        $this->as($this->custodian_admin)
            ->json('PUT', $this->url(), $this->embeddedPayload(['body' => '   ']))
            ->assertStatus(400);
    }

    public function test_pdf_declarations_need_a_file(): void
    {
        foreach ([null, 999999] as $fileId) {
            $this->savePdf($fileId)->assertStatus(400)->assertJsonPath('errors.0.field', 'file_id');
        }

        $this->assertFalse(CustodianDeclaration::where('custodian_id', $this->custodianId)->exists());
    }

    public function test_a_pdf_that_has_not_passed_its_virus_scan_says_so(): void
    {
        foreach ([File::FILE_STATUS_PENDING, File::FILE_STATUS_FAILED] as $status) {
            $file = $this->makeCustodianDeclarationFile($this->custodianId, $status);

            $this->savePdf($file->id)
                ->assertStatus(400)
                ->assertJsonPath('errors.0.field', 'file_id')
                ->assertJsonPath('errors.0.message', self::NOT_SCANNED);
        }

        $this->assertFalse(CustodianDeclaration::where('custodian_id', $this->custodianId)->exists());
    }

    public function test_a_file_that_is_not_a_declaration_is_refused_as_not_this_custodians(): void
    {
        $cv = $this->makeProcessedFile(File::FILE_TYPE_CV);
        CustodianHasFile::create(['custodian_id' => $this->custodianId, 'file_id' => $cv->id]);

        $this->savePdf($cv->id)
            ->assertStatus(400)
            ->assertJsonPath('errors.0.message', self::NOT_OURS);
    }

    public function test_an_admin_cannot_publish_another_custodians_file(): void
    {
        // Pending, so the reply mustn't reveal its scan status either.
        foreach ([File::FILE_STATUS_PROCESSED, File::FILE_STATUS_PENDING] as $status) {
            $theirs = $this->makeCustodianDeclarationFile($this->otherCustodian()->id, $status);

            $this->savePdf($theirs->id)
                ->assertStatus(400)
                ->assertJsonPath('errors.0.field', 'file_id')
                ->assertJsonPath('errors.0.message', self::NOT_OURS);
        }

        $this->assertFalse(CustodianDeclaration::where('custodian_id', $this->custodianId)->exists());
    }

    public function test_an_admin_cannot_publish_an_unowned_file(): void
    {
        $unowned = $this->makeProcessedFile(File::FILE_TYPE_CUSTODIAN_DECLARATION);

        $this->savePdf($unowned->id)
            ->assertStatus(400)
            ->assertJsonPath('errors.0.message', self::NOT_OURS);
    }

    public function test_the_current_pdf_can_be_kept_when_only_the_settings_change(): void
    {
        // Covers declarations saved before uploads were linked to their Custodian.
        $file = $this->makeProcessedFile(File::FILE_TYPE_CUSTODIAN_DECLARATION);
        CustodianHasFile::create(['custodian_id' => $this->custodianId, 'file_id' => $file->id]);
        $this->configureDeclaration($this->custodianId, ['type' => 'pdf', 'body' => null, 'file_id' => $file->id]);
        CustodianHasFile::query()->delete();

        $this->as($this->custodian_admin)
            ->json('PUT', $this->url(), ['type' => 'pdf', 'file_id' => $file->id, 'validity_months' => 24, 'requires_manual_check' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.validity_months', 24)
            ->assertJsonPath('data.current_version.version', 1);
    }

    public function test_validity_must_be_one_of_the_offered_periods(): void
    {
        $this->as($this->custodian_admin)
            ->json('PUT', $this->url(), $this->embeddedPayload(['validity_months' => 5]))
            ->assertStatus(400);
    }

    // ---------------------------------------------------------------- configuration and versioning

    public function test_viewing_an_unconfigured_declaration_returns_null(): void
    {
        [$approver] = $this->makeCustodianUserActor($this->custodianId, 'CUSTODIAN_APPROVER');

        $this->as($approver)->json('GET', $this->url())
            ->assertStatus(200)
            ->assertJsonPath('data', null);
    }

    public function test_an_admin_can_save_an_embedded_declaration(): void
    {
        $response = $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload());

        $response->assertStatus(200)
            ->assertJsonPath('data.custodian_id', $this->custodianId)
            ->assertJsonPath('data.validity_months', 12)
            ->assertJsonPath('data.requires_manual_check', false)
            ->assertJsonPath('data.current_version.version', 1)
            ->assertJsonPath('data.current_version.type', 'embedded')
            ->assertJsonPath('data.current_version.body', 'I will keep the data safe.');

        $version = CustodianDeclarationVersion::firstOrFail();
        $this->assertSame(64, strlen($version->content_hash));
        $this->assertSame($this->custodian_admin->id, $version->created_by);
    }

    public function test_saving_unchanged_content_does_not_create_a_new_version(): void
    {
        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload());
        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload(['validity_months' => 24]))
            ->assertStatus(200)
            ->assertJsonPath('data.validity_months', 24)
            ->assertJsonPath('data.current_version.version', 1);

        $this->assertSame(1, CustodianDeclarationVersion::count());
    }

    public function test_changing_the_text_creates_a_new_version_and_keeps_the_old_one(): void
    {
        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload());
        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload(['body' => 'Revised text.']))
            ->assertJsonPath('data.current_version.version', 2)
            ->assertJsonPath('data.current_version.body', 'Revised text.');

        $this->assertSame(
            ['I will keep the data safe.', 'Revised text.'],
            CustodianDeclarationVersion::orderBy('version')->pluck('body')->all()
        );
    }

    public function test_an_admin_can_save_a_pdf_declaration(): void
    {
        $file = $this->makeCustodianDeclarationFile($this->custodianId);

        $this->as($this->custodian_admin)
            ->json('PUT', $this->url(), ['type' => 'pdf', 'file_id' => $file->id, 'validity_months' => null, 'requires_manual_check' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.validity_months', null)
            ->assertJsonPath('data.current_version.type', 'pdf')
            ->assertJsonPath('data.current_version.body', null)
            ->assertJsonPath('data.current_version.file.id', $file->id);
    }

    // ---------------------------------------------------------------- manual check

    public function test_the_manual_check_is_created_disabled_and_re_enabled_without_duplicates(): void
    {
        $this->enableObservers();
        $project = $this->linkUserToCustodian($this->user, $this->custodianId);

        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload(['requires_manual_check' => true]))
            ->assertJsonPath('data.requires_manual_check', true);

        $check = ValidationCheck::where(['custodian_id' => $this->custodianId, 'name' => CustodianDeclaration::VALIDATION_CHECK_NAME])->firstOrFail();
        $this->assertTrue((bool) $check->enabled);
        $logQuery = fn () => ValidationLog::withDisabled()->where([
            'validation_check_id' => $check->id,
            'secondary_entity_id' => $project->id,
            'tertiary_entity_id' => $this->user->registry_id,
        ]);
        $this->assertSame(1, $logQuery()->where('enabled', 1)->count());

        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload(['requires_manual_check' => false]));
        $this->assertFalse((bool) $check->fresh()->enabled);
        $this->assertSame(0, $logQuery()->where('enabled', 1)->count());

        $this->as($this->custodian_admin)->json('PUT', $this->url(), $this->embeddedPayload(['requires_manual_check' => true]));
        $this->assertTrue((bool) $check->fresh()->enabled);
        $this->assertSame(1, $logQuery()->where('enabled', 1)->count());
        $this->assertSame(1, ValidationCheck::where(['custodian_id' => $this->custodianId, 'name' => CustodianDeclaration::VALIDATION_CHECK_NAME])->count());
    }

    // ---------------------------------------------------------------- a User's signature, seen by the Custodian

    private function statusUrl(?int $registryId = null, ?int $custodianId = null): string
    {
        return '/api/v1/custodians/' . ($custodianId ?? $this->custodianId) . '/registries/' . ($registryId ?? $this->user->registry_id) . '/declaration';
    }

    public function test_a_custodian_cannot_see_a_user_who_has_no_relationship_with_them(): void
    {
        $this->configureDeclaration($this->custodianId);

        $this->as($this->custodian_admin)->json('GET', $this->statusUrl())->assertStatus(403);
    }

    public function test_a_custodian_from_another_custodian_cannot_see_the_users_signature(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->linkUserToCustodian($this->user, $this->custodianId);
        $other = $this->otherCustodian();
        [$outsider] = $this->makeCustodianUserActor($other->id, 'CUSTODIAN_ADMIN');

        $this->as($outsider)->json('GET', $this->statusUrl())->assertStatus(403);
    }

    public function test_a_custodian_sees_not_signed_for_a_user_on_their_project(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->linkUserToCustodian($this->user, $this->custodianId);

        $this->as($this->custodian_admin)->json('GET', $this->statusUrl())
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'not_signed')
            ->assertJsonPath('data.signature', null)
            ->assertJsonPath('data.seal_valid', null)
            ->assertJsonPath('data.declaration.version', 1);
    }

    public function test_a_custodian_sees_a_pre_signed_user_and_the_signed_text(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', "/api/v1/registries/{$this->user->registry_id}/declarations/{$this->custodianId}/sign", [
            'signed_name' => $this->fullName($this->user),
        ])->assertStatus(201);

        $this->configureDeclaration($this->custodianId, ['body' => 'A newer version.']);

        $this->as($this->custodian_admin)->json('GET', $this->statusUrl())
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'signed')
            ->assertJsonPath('data.seal_valid', true)
            ->assertJsonPath('data.declaration.version', 2)
            ->assertJsonPath('data.signature.version.version', 1)
            ->assertJsonPath('data.signature.version.body', "I will keep the data safe.\nI will not re-identify individuals.");
    }

    public function test_a_tampered_signature_is_reported_as_failing_its_seal(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', "/api/v1/registries/{$this->user->registry_id}/declarations/{$this->custodianId}/sign", [
            'signed_name' => $this->fullName($this->user),
        ])->assertStatus(201);

        UserDeclarationSignature::query()->update(['expires_at' => now()->addYears(50)]);

        $this->as($this->custodian_admin)->json('GET', $this->statusUrl())
            ->assertStatus(200)
            ->assertJsonPath('data.seal_valid', false);
    }

    public function test_a_custodian_can_download_the_signature_certificate_but_another_custodian_cannot(): void
    {
        $this->configureDeclaration($this->custodianId);
        $this->as($this->user)->json('POST', "/api/v1/registries/{$this->user->registry_id}/declarations/{$this->custodianId}/sign", [
            'signed_name' => $this->fullName($this->user),
        ])->assertStatus(201);
        $signature = UserDeclarationSignature::firstOrFail();

        $download = $this->as($this->custodian_admin)
            ->get("/api/v1/custodians/{$this->custodianId}/declaration_signatures/{$signature->id}/download");
        $download->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $download->streamedContent());

        $other = $this->otherCustodian();
        [$outsider] = $this->makeCustodianUserActor($other->id, 'CUSTODIAN_ADMIN');
        $this->as($outsider)
            ->get("/api/v1/custodians/{$other->id}/declaration_signatures/{$signature->id}/download")
            ->assertStatus(404);
    }
}
