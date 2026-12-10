<?php

namespace Tests\Feature;

use App\Models\Custodian;
use App\Models\CustodianUser;
use App\Models\CustodianUserHasPermission;
use App\Models\Permission;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use HDRUK\DataAccessModule\DamClient;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Custodian users review and decide on data access requests in SPR, through
 * the Data Access Module's embedded custodian screens
 * (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md). SPR is the authority for what
 * each may do; these tests check the DAM permissions it grants.
 */
class DataAccessModuleCustodianTest extends TestCase
{
    private const REVIEW = [
        'data-access-applications.provider.read',
        'data-access-applications.review.read',
        'data-access-applications.review.create',
        'data-access-applications.review.update',
    ];

    private const DECIDE = ['data-access-applications.provider.update', 'workflow.assign'];

    private const SET_UP = [
        'data-access-template.read',
        'data-access-template.create',
        'data-access-template.update',
        'data-access-template.delete',
        'notifications.update',
        'question-bank.read',
    ];

    private Custodian $custodian;

    private MockHandler $dam;

    /** @var array<int, array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withUsers();

        Config::set('services.dam', [
            'url' => 'http://dam.test',
            'client_id' => 'spr-client',
            'secret' => 'test-secret',
            'tenant' => 'spr',
            'web_url' => 'http://{tenant}.dam.test',
        ]);

        $this->custodian = Custodian::orderBy('id')->firstOrFail();

        $this->dam = new MockHandler();
        $stack = HandlerStack::create($this->dam);
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(DamClient::class, new DamClient('http://dam.test', 'spr-client', 'test-secret', new Client(['handler' => $stack])));
    }

    /** A signed-in custodian user of $this->custodian, with the given SPR permissions. */
    private function custodianUser(string ...$permissions): User
    {
        $custodianUser = CustodianUser::factory()->create(['custodian_id' => $this->custodian->id]);
        foreach ($permissions as $name) {
            CustodianUserHasPermission::create([
                'custodian_user_id' => $custodianUser->id,
                'permission_id' => Permission::where('name', $name)->firstOrFail()->id,
            ]);
        }

        return User::factory()->create([
            'user_group' => User::GROUP_CUSTODIANS,
            'email' => $custodianUser->email,
            'keycloak_id' => (string) Str::uuid(),
            'custodian_user_id' => $custodianUser->id,
            'unclaimed' => 0,
        ]);
    }

    private function ok(mixed $data): Response
    {
        return new Response(200, ['content-type' => 'application/json'], json_encode(['message' => 'success', 'data' => $data]));
    }

    private function damSession(): void
    {
        $this->dam->append(
            $this->ok(null),  // register the custodian as a team
            $this->ok(['token' => 'dam-token', 'token_type' => 'Bearer', 'expires_at' => '2026-11-16T12:15:00Z', 'handoff_code' => 'handoff-code-123', 'handoff_expires_at' => '2026-11-16T12:01:00Z']),
        );
    }

    /** @return array<string, mixed> */
    private function body(int $i): array
    {
        return json_decode((string) $this->sent[$i]['request']->getBody(), true) ?? [];
    }

    /** @return array<int, string> */
    private function teamPerms(): array
    {
        $perms = $this->body(1)['role_perms']['teams'][(string) $this->custodian->id]['perms'];
        sort($perms);

        return $perms;
    }

    /** @param array<int, string> ...$sets */
    private function perms(array ...$sets): array
    {
        $all = array_merge(...$sets);
        sort($all);

        return $all;
    }

    public function test_a_custodian_user_can_review_their_custodians_requests(): void
    {
        $user = $this->custodianUser();
        $this->damSession();

        $this->actingAs($user)->json('POST', '/api/v1/data_access_module/custodian_session')
            ->assertStatus(200)
            ->assertJsonPath('data.token', 'dam-token')
            ->assertJsonPath('data.expires_at', '2026-11-16T12:15:00Z')
            ->assertJsonPath('data.team_id', (string) $this->custodian->id)
            ->assertJsonPath('data.settings', false)
            ->assertJsonMissingPath('data.handoff_code');

        // The custodian is registered as a team, by name.
        $this->assertSame('PUT', $this->sent[0]['request']->getMethod());
        $this->assertSame(
            [['external_entity_type' => 'Team', 'external_entity_id' => (string) $this->custodian->id, 'label' => $this->custodian->name]],
            $this->body(0)['entities']
        );

        // The session is for this user, with review permissions on their custodian only.
        $this->assertSame('/api/v1/auth/sessions', $this->sent[1]['request']->getUri()->getPath());
        $this->assertSame((string) $user->id, $this->body(1)['user']['external_entity_id']);
        // (PHP decodes the JSON key "1" as an integer.)
        $this->assertSame([(string) $this->custodian->id], array_map('strval', array_keys($this->body(1)['role_perms']['teams'])));
        $this->assertSame($this->perms(self::REVIEW), $this->teamPerms());
        $this->assertSame([], $this->body(1)['role_perms']['summary']['perms']);
    }

    public function test_an_approver_can_also_decide_and_assign_reviewers(): void
    {
        $this->damSession();

        $this->actingAs($this->custodianUser('CUSTODIAN_APPROVER'))
            ->json('POST', '/api/v1/data_access_module/custodian_session')
            ->assertStatus(200)
            ->assertJsonPath('data.settings', false);

        $this->assertSame($this->perms(self::REVIEW, self::DECIDE), $this->teamPerms());
    }

    public function test_an_admin_can_also_set_up_the_custodians_form_and_notifications(): void
    {
        $this->damSession();

        $this->actingAs($this->custodianUser('CUSTODIAN_ADMIN'))
            ->json('POST', '/api/v1/data_access_module/custodian_session')
            ->assertStatus(200)
            ->assertJsonPath('data.settings', true);

        $this->assertSame($this->perms(self::REVIEW, self::DECIDE, self::SET_UP), $this->teamPerms());
        // The template editor reads the shared question bank (not team-scoped)...
        $this->assertSame(['question-bank.read'], $this->body(1)['role_perms']['summary']['perms']);
    }

    public function test_nobody_gets_to_change_what_all_custodians_share(): void
    {
        $this->damSession();

        $this->actingAs($this->custodianUser('CUSTODIAN_ADMIN', 'CUSTODIAN_APPROVER'))
            ->json('POST', '/api/v1/data_access_module/custodian_session')
            ->assertStatus(200);

        $granted = array_merge($this->teamPerms(), $this->body(1)['role_perms']['summary']['perms']);
        foreach (['question-bank.create', 'question-bank.update', 'question-bank.delete', 'email-templates.update', 'tenant-theme.update', 'webhooks.manage', 'tenant-clients.manage'] as $shared) {
            $this->assertNotContains($shared, $granted);
        }
    }

    public function test_an_admin_can_open_the_dam_settings_signed_in(): void
    {
        $this->damSession();

        $this->actingAs($this->custodianUser('CUSTODIAN_ADMIN'))
            ->json('POST', '/api/v1/data_access_module/custodian_settings')
            ->assertStatus(200)
            ->assertJsonPath(
                'data.url',
                'http://spr.dam.test/auth/handoff?code=handoff-code-123&next=' . rawurlencode("/en/account/team/{$this->custodian->id}/data-access-requests/templates")
            );
    }

    public function test_only_admins_can_open_the_dam_settings(): void
    {
        $this->actingAs($this->custodianUser('CUSTODIAN_APPROVER'))
            ->json('POST', '/api/v1/data_access_module/custodian_settings')
            ->assertStatus(403);

        $this->assertCount(0, $this->sent);
    }

    public function test_people_who_are_not_custodian_users_are_refused_without_calling_the_dam(): void
    {
        foreach (['custodian_session', 'custodian_settings'] as $path) {
            $this->actingAs($this->user)->json('POST', "/api/v1/data_access_module/{$path}")->assertStatus(403);
        }

        $this->assertCount(0, $this->sent);
    }

    public function test_nothing_happens_when_the_dam_is_not_configured(): void
    {
        Config::set('services.dam.url', null);
        $admin = $this->custodianUser('CUSTODIAN_ADMIN');

        $this->actingAs($admin)->json('POST', '/api/v1/data_access_module/custodian_session')->assertStatus(503);
        $this->actingAs($admin)->json('POST', '/api/v1/data_access_module/custodian_settings')->assertStatus(503);

        Config::set('services.dam.url', 'http://dam.test');
        Config::set('services.dam.web_url', null);
        $this->actingAs($admin)->json('POST', '/api/v1/data_access_module/custodian_settings')->assertStatus(503);

        $this->assertCount(0, $this->sent);
    }
}
