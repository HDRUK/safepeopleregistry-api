<?php

namespace App\Services\DataAccessModule;

use App\Models\Custodian;
use App\Models\Project;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use HDRUK\DataAccessModule\DamApiException;
use HDRUK\DataAccessModule\DamClient;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Researchers complete data access requests for their projects in the HDR UK
 * Data Access Module (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md).
 *
 * - The researcher is the DAM user with their SPR user id.
 * - Each of the project's data custodians is a DAM team, with the same id.
 * - The request names one "dataset" per custodian,
 *   `spr-project-{project}-custodian-{custodian}`, which is also how the
 *   researcher's applications for a project are found again.
 *
 * The client secret stays here. The browser only ever gets a short-lived
 * session token for the researcher.
 */
class DataAccessRequests
{
    public function __construct(private readonly Container $container)
    {
    }

    /**
     * A session token for the researcher, for the embedded DAM screens.
     *
     * @return array{token: string, expires_at: string}
     */
    public function session(User $user): array
    {
        $session = $this->call(fn (DamClient $dam) => $dam->createSession($this->applicant($user)));

        return ['token' => $session['token'], 'expires_at' => $session['expires_at']];
    }

    /**
     * A session token for a custodian user, for the embedded custodian
     * screens, with the permissions CustodianAccess grants.
     *
     * @return array{token: string, expires_at: string, team_id: string, settings: bool}
     */
    public function custodianSession(User $user, CustodianAccess $access): array
    {
        $session = $this->custodianDamSession($user, $access);

        return [
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
            'team_id' => $access->teamId(),
            'settings' => $access->admin,
        ];
    }

    /**
     * A one-time link that signs a custodian admin in to the DAM web app, at
     * their custodian's application form templates.
     */
    public function custodianSettingsUrl(User $user, CustodianAccess $access): string
    {
        $webUrl = Config::get('services.dam.web_url');
        if (empty($webUrl)) {
            throw DataAccessModuleUnavailable::notConfigured();
        }

        $session = $this->custodianDamSession($user, $access);

        return DamClient::handoffUrl(
            $webUrl,
            (string) Config::get('services.dam.tenant', 'spr'),
            $session['handoff_code'],
            '/en/account/team/' . rawurlencode($access->teamId()) . '/data-access-requests/templates'
        );
    }

    /** @return array{token: string, token_type: string, expires_at: string, handoff_code: string, handoff_expires_at: string} */
    private function custodianDamSession(User $user, CustodianAccess $access): array
    {
        return $this->call(function (DamClient $dam) use ($user, $access) {
            $dam->upsertExternalEntities([[
                'external_entity_type' => 'Team',
                'external_entity_id' => $access->teamId(),
                'label' => $access->custodian->name,
            ]]);

            return $dam->createSession($this->applicant($user), $access->rolePerms());
        });
    }

    /**
     * What the researcher needs to see the project's requests: a session
     * token, the project's dataset ids (to list its applications) and which
     * applications are still in progress. Nothing is created.
     *
     * @return array{token: string, expires_at: string, dataset_ids: array<int, string>, in_progress: array<int, string>}
     */
    public function openForProject(User $user, Project $project): array
    {
        $custodians = $this->custodians($project);
        $session = $this->session($user);

        $inProgress = $this->call(function (DamClient $dam) use ($user, $project, $custodians) {
            $this->registerCustodians($dam, $custodians);

            return $this->inProgress($dam, $user, $project, $custodians);
        });

        return $session + [
            'dataset_ids' => $this->datasetIds($project, $custodians),
            'in_progress' => $inProgress,
        ];
    }

    /**
     * Long enough to cover a whole start (three DAM calls, each with a 15s
     * timeout), so a lock can't expire while its start is still running.
     */
    private const START_LOCK_SECONDS = 60;

    /**
     * A new application for the project, addressed to its custodians. Only
     * one at a time: a withdrawn or decided request can be started again.
     *
     * The check and the create are one step under a lock, so two starts at
     * once (a double click) can't both find nothing in progress. The lock is
     * only shared between servers when the cache store is (e.g. Redis).
     *
     * @return array{application_uuid: string}
     *
     * @throws RequestInProgress
     */
    public function startForProject(User $user, Project $project): array
    {
        $custodians = $this->custodians($project);

        $lock = Cache::lock("dam-start:{$project->id}:{$user->id}", self::START_LOCK_SECONDS);
        if (!$lock->get()) {
            throw new RequestInProgress('You already have a data access request in progress for this project.');
        }

        try {
            return $this->createApplication($user, $project, $custodians);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  Collection<int, Custodian>  $custodians
     * @return array{application_uuid: string}
     *
     * @throws RequestInProgress
     */
    private function createApplication(User $user, Project $project, Collection $custodians): array
    {
        $uuid = $this->call(function (DamClient $dam) use ($user, $project, $custodians) {
            $this->registerCustodians($dam, $custodians);

            if ($this->inProgress($dam, $user, $project, $custodians) !== []) {
                throw new RequestInProgress('You already have a data access request in progress for this project.');
            }

            $created = $dam->request('POST', 'dar/applications', [
                'project_title' => $project->title,
                'datasets' => $custodians->map(fn ($c) => [
                    'dataset_id' => $this->datasetId($project, $c->id),
                    'team_id' => (string) $c->id,
                    'label' => $project->title,
                ])->values()->all(),
                'applicant' => $this->applicant($user),
            ]);

            return (string) $created['uuid'];
        });

        return ['application_uuid' => $uuid];
    }

    /**
     * @return Collection<int, Custodian>
     *
     * @throws ProjectHasNoCustodians
     */
    private function custodians(Project $project): Collection
    {
        $custodians = $project->custodians()->orderBy('custodians.id')->get(['custodians.id', 'custodians.name']);
        if ($custodians->isEmpty()) {
            throw new ProjectHasNoCustodians('This project has no data custodians to send a request to.');
        }

        return $custodians;
    }

    /** @param Collection<int, Custodian> $custodians */
    private function registerCustodians(DamClient $dam, Collection $custodians): void
    {
        $dam->upsertExternalEntities($custodians->map(fn ($c) => [
            'external_entity_type' => 'Team',
            'external_entity_id' => (string) $c->id,
            'label' => $c->name,
        ])->values()->all());
    }

    /**
     * The researcher's applications for the project that are drafts or
     * still being reviewed, newest first.
     *
     * @param  Collection<int, Custodian>  $custodians
     * @return array<int, string>
     */
    private function inProgress(DamClient $dam, User $user, Project $project, Collection $custodians): array
    {
        $found = $dam->request('GET', "users/{$user->id}/dar/applications", null, [
            'dataset_id' => $this->datasetIds($project, $custodians),
            'sort' => 'updated_at:desc',
            'per_page' => 50,
        ]);

        return collect($found['data'] ?? [])
            ->filter(fn (array $a) => in_array($a['approval_status'] ?? null, [null, 'FEEDBACK'], true))
            ->map(fn (array $a) => (string) $a['uuid'])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Custodian>  $custodians
     * @return array<int, string>
     */
    private function datasetIds(Project $project, Collection $custodians): array
    {
        return $custodians->map(fn ($c) => $this->datasetId($project, $c->id))->values()->all();
    }

    private function datasetId(Project $project, int $custodianId): string
    {
        return "spr-project-{$project->id}-custodian-{$custodianId}";
    }

    /** @return array{external_entity_type: string, external_entity_id: string, name: string, email: string|null} */
    private function applicant(User $user): array
    {
        return [
            'external_entity_type' => 'User',
            'external_entity_id' => (string) $user->id,
            'name' => trim($user->first_name . ' ' . $user->last_name),
            'email' => $user->email,
        ];
    }

    /**
     * @template T
     *
     * @param  callable(DamClient): T  $work
     * @return T
     */
    private function call(callable $work): mixed
    {
        $config = Config::get('services.dam', []);
        if (empty($config['url']) || empty($config['client_id']) || empty($config['secret'])) {
            throw DataAccessModuleUnavailable::notConfigured();
        }

        try {
            return $work($this->container->make(DamClient::class));
        } catch (DamApiException $e) {
            throw new DataAccessModuleUnavailable(self::safeMessage($e), 502, $e);
        } catch (GuzzleException $e) {
            throw new DataAccessModuleUnavailable('The Data Access Module could not be reached.', 502, $e);
        }
    }

    /**
     * What the user may see of a DAM error. The DAM's business-rule 4xx
     * messages (e.g. "No published application template…") are about the
     * request, so they're passed on. 401/403 mean SPR's own client
     * credentials or permissions are wrong, and 5xx can carry internals, so
     * those are replaced by a generic message and logged here instead.
     */
    private static function safeMessage(DamApiException $e): string
    {
        $isBusinessError = $e->status >= 400 && $e->status < 500 && !in_array($e->status, [401, 403], true);
        if ($isBusinessError) {
            return $e->getMessage();
        }

        Log::warning('Data Access Module call failed', ['status' => $e->status, 'message' => $e->getMessage()]);

        return 'The Data Access Module could not complete the request.';
    }
}
