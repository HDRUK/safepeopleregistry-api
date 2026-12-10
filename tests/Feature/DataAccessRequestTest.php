<?php

namespace Tests\Feature;

use App\Models\Custodian;
use App\Models\Project;
use App\Models\ProjectHasCustodian;
use App\Models\ProjectHasUser;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use HDRUK\DataAccessModule\DamClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * Researchers see, and start, data access requests for their projects in
 * the Data Access Module (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md). The DAM is
 * faked at the HTTP level, so these tests check the exact calls SPR makes.
 */
class DataAccessRequestTest extends TestCase
{
    private Project $project;

    /** @var array<int, Custodian> */
    private array $custodians;

    private MockHandler $dam;

    /** @var array<int, array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withUsers();

        Config::set('services.dam', ['url' => 'http://dam.test', 'client_id' => 'spr-client', 'secret' => 'test-secret']);

        $this->project = Project::first();
        ProjectHasUser::create([
            'project_id' => $this->project->id,
            'user_digital_ident' => $this->user->registry->digi_ident,
            'project_role_id' => 1,
        ]);

        ProjectHasCustodian::where('project_id', $this->project->id)->delete();
        $this->custodians = Custodian::orderBy('id')->take(2)->get()->all();
        foreach ($this->custodians as $custodian) {
            ProjectHasCustodian::create(['project_id' => $this->project->id, 'custodian_id' => $custodian->id]);
        }

        $this->dam = new MockHandler();
        $stack = HandlerStack::create($this->dam);
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(DamClient::class, new DamClient('http://dam.test', 'spr-client', 'test-secret', new Client(['handler' => $stack])));
    }

    private function ok(mixed $data, int $status = 200): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode(['message' => 'success', 'data' => $data]));
    }

    private function sessionResponse(): Response
    {
        return $this->ok(['token' => 'dam-token', 'token_type' => 'Bearer', 'expires_at' => '2026-11-13T12:15:00Z', 'handoff_code' => 'x', 'handoff_expires_at' => '2026-11-13T12:01:00Z']);
    }

    private function datasetId(Custodian $custodian): string
    {
        return "spr-project-{$this->project->id}-custodian-{$custodian->id}";
    }

    /** @return array<string, mixed> */
    private function body(int $i): array
    {
        return json_decode((string) $this->sent[$i]['request']->getBody(), true) ?? [];
    }

    private function postAsResearcher(string $path): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->json('POST', $path);
    }

    /** @param array<int, array<string, mixed>> $applications */
    private function listed(array $applications): Response
    {
        return $this->ok(['data' => $applications, 'total' => count($applications)]);
    }

    /** @return array<string, mixed> */
    private function application(string $uuid, string $submission, ?string $approval = null): array
    {
        return ['uuid' => $uuid, 'submission_status' => $submission, 'approval_status' => $approval];
    }

    public function test_opening_a_projects_requests_signs_the_researcher_in_and_says_which_are_in_progress(): void
    {
        $this->dam->append(
            $this->sessionResponse(),
            $this->ok(null),                                    // register teams
            $this->listed([
                $this->application('draft', 'DRAFT'),
                $this->application('withdrawn', 'SUBMITTED', 'WITHDRAWN'),
                $this->application('submitted', 'SUBMITTED'),
                $this->application('feedback', 'SUBMITTED', 'FEEDBACK'),
                $this->application('approved', 'SUBMITTED', 'APPROVED'),
            ]),
        );

        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request")
            ->assertStatus(200)
            ->assertJsonPath('data.token', 'dam-token')
            ->assertJsonPath('data.expires_at', '2026-11-13T12:15:00Z')
            ->assertJsonPath('data.dataset_ids', array_map(fn ($c) => $this->datasetId($c), $this->custodians))
            ->assertJsonPath('data.in_progress', ['draft', 'submitted', 'feedback']);

        // Nothing is created just by looking.
        $this->assertCount(3, $this->sent);

        // Every call is signed with the client credentials.
        $this->assertSame('spr-client', $this->sent[0]['request']->getHeaderLine('x-client-id'));
        $this->assertNotSame('', $this->sent[0]['request']->getHeaderLine('x-signature'));

        // The session is for this researcher, identified by their SPR user id.
        $this->assertSame('/api/v1/auth/sessions', $this->sent[0]['request']->getUri()->getPath());
        $this->assertSame((string) $this->user->id, $this->body(0)['user']['external_entity_id']);
        $this->assertSame($this->user->email, $this->body(0)['user']['email']);

        // The custodians are registered as teams, by name.
        $this->assertSame('PUT', $this->sent[1]['request']->getMethod());
        $this->assertSame(
            array_map(fn ($c) => ['external_entity_type' => 'Team', 'external_entity_id' => (string) $c->id, 'label' => $c->name], $this->custodians),
            $this->body(1)['entities']
        );

        // The researcher's applications are found by all the project's dataset ids at once.
        $this->assertSame("/api/v1/users/{$this->user->id}/dar/applications", $this->sent[2]['request']->getUri()->getPath());
        parse_str($this->sent[2]['request']->getUri()->getQuery(), $query);
        $this->assertSame(array_map(fn ($c) => $this->datasetId($c), $this->custodians), $query['dataset_id']);
    }

    public function test_a_new_request_is_addressed_to_the_projects_custodians(): void
    {
        $this->dam->append(
            $this->ok(null),                                                           // register teams
            $this->listed([$this->application('withdrawn', 'SUBMITTED', 'WITHDRAWN')]), // nothing in progress
            $this->ok(['uuid' => 'app-uuid-1'], 201),                                   // created
        );

        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")
            ->assertStatus(201)
            ->assertJsonPath('data.application_uuid', 'app-uuid-1');

        $this->assertCount(3, $this->sent);
        $this->assertSame('/api/v1/dar/applications', $this->sent[2]['request']->getUri()->getPath());
        $this->assertSame($this->project->title, $this->body(2)['project_title']);
        $this->assertSame((string) $this->user->id, $this->body(2)['applicant']['external_entity_id']);
        $this->assertSame([
            ['dataset_id' => $this->datasetId($this->custodians[0]), 'team_id' => (string) $this->custodians[0]->id, 'label' => $this->project->title],
            ['dataset_id' => $this->datasetId($this->custodians[1]), 'team_id' => (string) $this->custodians[1]->id, 'label' => $this->project->title],
        ], $this->body(2)['datasets']);
    }

    public function test_a_new_request_is_refused_while_one_is_in_progress(): void
    {
        $this->dam->append(
            $this->ok(null),
            $this->listed([$this->application('submitted', 'SUBMITTED')]),
        );

        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")
            ->assertStatus(409)
            ->assertJsonPath('data', 'You already have a data access request in progress for this project.');

        $this->assertCount(2, $this->sent);
    }

    public function test_someone_not_on_the_project_is_refused_without_calling_the_dam(): void
    {
        $other = User::factory()->create(['user_group' => User::GROUP_USERS]);

        foreach (['data_access_request', 'data_access_request/applications'] as $path) {
            $this->actingAs($other)
                ->json('POST', "/api/v1/projects/{$this->project->id}/{$path}")
                ->assertStatus(403);
        }

        $this->assertCount(0, $this->sent);
    }

    public function test_a_project_without_custodians_cannot_have_a_request(): void
    {
        ProjectHasCustodian::where('project_id', $this->project->id)->delete();

        foreach (['data_access_request', 'data_access_request/applications'] as $path) {
            $this->postAsResearcher("/api/v1/projects/{$this->project->id}/{$path}")
                ->assertStatus(400)
                ->assertJsonPath('data', 'This project has no data custodians to send a request to.');
        }

        $this->assertCount(0, $this->sent);
    }

    public function test_dam_business_errors_are_passed_on_as_a_bad_gateway(): void
    {
        $this->dam->append(
            $this->ok(null),
            $this->listed([]),
            new Response(400, ['content-type' => 'application/json'], json_encode(['message' => 'No published application template for team(s): 1.'])),
        );

        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")
            ->assertStatus(502)
            ->assertJsonPath('data', 'No published application template for team(s): 1.');
    }

    public function test_dam_server_and_auth_errors_are_not_shown_to_the_researcher(): void
    {
        foreach ([500 => 'SQLSTATE[42S22]: Column not found: teams.secret', 401 => 'Invalid signature for client spr-client', 403 => 'Client spr-client lacks dar.create'] as $status => $detail) {
            $this->dam->append(
                $this->ok(null),
                $this->listed([]),
                new Response($status, ['content-type' => 'application/json'], json_encode(['message' => $detail])),
            );

            Log::spy();

            $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")
                ->assertStatus(502)
                ->assertJsonPath('data', 'The Data Access Module could not complete the request.');

            // The detail is kept for us, server-side.
            Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['status'] ?? null) === $status && ($context['message'] ?? null) === $detail)->once();
        }
    }

    public function test_unexpected_invalid_arguments_are_not_reported_as_the_researchers_bad_request(): void
    {
        // e.g. a malformed URI deep inside an HTTP library: a fault on our side, not the researcher's.
        $this->dam->append(new \InvalidArgumentException('Unable to parse URI: http://dam.test:bad'));

        $response = $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications");

        $this->assertNotSame(400, $response->status());
        $this->assertStringNotContainsString('Unable to parse URI', (string) $response->json('data'));
    }

    public function test_a_second_start_while_one_is_being_started_is_refused_without_calling_the_dam(): void
    {
        // A double click: the first POST holds the lock while it talks to the DAM.
        $held = Cache::lock("dam-start:{$this->project->id}:{$this->user->id}", 30);
        $this->assertTrue($held->get());

        try {
            $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")
                ->assertStatus(409)
                ->assertJsonPath('data', 'You already have a data access request in progress for this project.');
        } finally {
            $held->release();
        }

        $this->assertCount(0, $this->sent);
    }

    public function test_nothing_happens_when_the_dam_is_not_configured(): void
    {
        Config::set('services.dam', ['url' => null, 'client_id' => null, 'secret' => null]);

        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request")->assertStatus(503);
        $this->postAsResearcher("/api/v1/projects/{$this->project->id}/data_access_request/applications")->assertStatus(503);
        $this->postAsResearcher('/api/v1/data_access_module/session')->assertStatus(503);

        $this->assertCount(0, $this->sent);
    }

    public function test_a_fresh_session_token_can_be_fetched(): void
    {
        $this->dam->append($this->sessionResponse());

        $this->postAsResearcher('/api/v1/data_access_module/session')
            ->assertStatus(200)
            ->assertJsonPath('data.token', 'dam-token')
            ->assertJsonMissingPath('data.handoff_code');

        $this->assertSame((string) $this->user->id, $this->body(0)['user']['external_entity_id']);
    }
}
