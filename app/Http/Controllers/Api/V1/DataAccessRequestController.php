<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\Responses;
use App\Models\Project;
use App\Models\ProjectHasUser;
use App\Models\User;
use App\Services\DataAccessModule\CustodianAccess;
use App\Services\DataAccessModule\DataAccessModuleUnavailable;
use App\Services\DataAccessModule\DataAccessRequests;
use App\Services\DataAccessModule\ProjectHasNoCustodians;
use App\Services\DataAccessModule\RequestInProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Data access requests for researchers' projects, completed in the HDR UK
 * Data Access Module (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md).
 */
class DataAccessRequestController extends Controller
{
    use Responses;

    public function __construct(private readonly DataAccessRequests $requests)
    {
    }

    /**
     * @OA\Post(
     *      path="/api/v1/projects/{id}/data_access_request",
     *      summary="Open the researcher's data access requests for a project",
     *      description="Only researchers on the project. Returns a short-lived DAM session token, the project's dataset ids (to list its applications in the DAM) and the applications still in progress. Nothing is created.",
     *      tags={"DataAccessRequest"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=200, description="Success", @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="object",
     *              @OA\Property(property="token", type="string"),
     *              @OA\Property(property="expires_at", type="string", format="date-time"),
     *              @OA\Property(property="dataset_ids", type="array", @OA\Items(type="string")),
     *              @OA\Property(property="in_progress", type="array", description="Application uuids, newest first", @OA\Items(type="string"))
     *          )
     *      )),
     *      @OA\Response(response=400, description="The project has no data custodians"),
     *      @OA\Response(response=403, description="Not a researcher on the project"),
     *      @OA\Response(response=502, description="The Data Access Module returned an error"),
     *      @OA\Response(response=503, description="The Data Access Module is not configured")
     * )
     */
    public function show(Request $request, int $id): JsonResponse
    {
        return $this->forProject($request, $id, fn (User $user, Project $project) => $this->OKResponse($this->requests->openForProject($user, $project)));
    }

    /**
     * @OA\Post(
     *      path="/api/v1/projects/{id}/data_access_request/applications",
     *      summary="Start a new data access request for a project",
     *      description="Only researchers on the project, and only when none of theirs for it is in progress (a draft, or being reviewed).",
     *      tags={"DataAccessRequest"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *      @OA\Response(response=201, description="Created", @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="object",
     *              @OA\Property(property="application_uuid", type="string")
     *          )
     *      )),
     *      @OA\Response(response=400, description="The project has no data custodians"),
     *      @OA\Response(response=403, description="Not a researcher on the project"),
     *      @OA\Response(response=409, description="A request for the project is already in progress"),
     *      @OA\Response(response=502, description="The Data Access Module returned an error"),
     *      @OA\Response(response=503, description="The Data Access Module is not configured")
     * )
     */
    public function store(Request $request, int $id): JsonResponse
    {
        return $this->forProject($request, $id, function (User $user, Project $project) {
            try {
                return $this->CreatedResponse($this->requests->startForProject($user, $project));
            } catch (RequestInProgress $e) {
                return $this->ConflictResponse($e->getMessage());
            }
        });
    }

    /**
     * @OA\Post(
     *      path="/api/v1/data_access_module/session",
     *      summary="A fresh Data Access Module session token for the signed-in user",
     *      tags={"DataAccessRequest"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Response(response=200, description="Success", @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="object",
     *              @OA\Property(property="token", type="string"),
     *              @OA\Property(property="expires_at", type="string", format="date-time")
     *          )
     *      )),
     *      @OA\Response(response=502, description="The Data Access Module returned an error"),
     *      @OA\Response(response=503, description="The Data Access Module is not configured")
     * )
     */
    public function session(Request $request): JsonResponse
    {
        try {
            return $this->OKResponse($this->requests->session($request->user()));
        } catch (DataAccessModuleUnavailable $e) {
            return $this->unavailable($e);
        }
    }

    /**
     * @OA\Post(
     *      path="/api/v1/data_access_module/custodian_session",
     *      summary="A Data Access Module session token for a custodian user",
     *      description="For the embedded custodian screens. The DAM permissions follow the user's SPR permissions: every custodian user reviews; CUSTODIAN_APPROVER also decides and assigns reviewers; CUSTODIAN_ADMIN also sets up the custodian's form and notifications (settings: true).",
     *      tags={"DataAccessRequest"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Response(response=200, description="Success", @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="object",
     *              @OA\Property(property="token", type="string"),
     *              @OA\Property(property="expires_at", type="string", format="date-time"),
     *              @OA\Property(property="team_id", type="string", description="The custodian's id, its team id in the DAM"),
     *              @OA\Property(property="settings", type="boolean", description="Whether the user can open the DAM settings")
     *          )
     *      )),
     *      @OA\Response(response=403, description="Not a custodian user"),
     *      @OA\Response(response=502, description="The Data Access Module returned an error"),
     *      @OA\Response(response=503, description="The Data Access Module is not configured")
     * )
     */
    public function custodianSession(Request $request): JsonResponse
    {
        $access = CustodianAccess::for($request->user());
        if (!$access) {
            return $this->ForbiddenResponse();
        }

        try {
            return $this->OKResponse($this->requests->custodianSession($request->user(), $access));
        } catch (DataAccessModuleUnavailable $e) {
            return $this->unavailable($e);
        }
    }

    /**
     * @OA\Post(
     *      path="/api/v1/data_access_module/custodian_settings",
     *      summary="A one-time link to the Data Access Module's settings for a custodian admin",
     *      description="Signs the user in to the DAM web app at their custodian's application form templates. CUSTODIAN_ADMIN only.",
     *      tags={"DataAccessRequest"},
     *      security={{"bearerAuth":{}}},
     *      @OA\Response(response=200, description="Success", @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="object", @OA\Property(property="url", type="string"))
     *      )),
     *      @OA\Response(response=403, description="Not a custodian admin"),
     *      @OA\Response(response=502, description="The Data Access Module returned an error"),
     *      @OA\Response(response=503, description="The Data Access Module is not configured")
     * )
     */
    public function custodianSettings(Request $request): JsonResponse
    {
        $access = CustodianAccess::for($request->user());
        if (!$access?->admin) {
            return $this->ForbiddenResponse();
        }

        try {
            return $this->OKResponse(['url' => $this->requests->custodianSettingsUrl($request->user(), $access)]);
        } catch (DataAccessModuleUnavailable $e) {
            return $this->unavailable($e);
        }
    }

    /**
     * Runs $work for a researcher on the project, turning the service's
     * errors into responses.
     *
     * @param  callable(User, Project): JsonResponse  $work
     */
    private function forProject(Request $request, int $id, callable $work): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $project = Project::findOrFail($id);

        if (!$this->isOnProject($user, $project)) {
            return $this->ForbiddenResponse();
        }

        try {
            return $work($user, $project);
        } catch (ProjectHasNoCustodians $e) {
            return $this->BadRequestResponse($e->getMessage());
        } catch (DataAccessModuleUnavailable $e) {
            return $this->unavailable($e);
        }
    }

    private function isOnProject(User $user, Project $project): bool
    {
        $ident = $user->registry?->digi_ident;

        return $ident !== null && ProjectHasUser::where('project_id', $project->id)->where('user_digital_ident', $ident)->exists();
    }

    private function unavailable(DataAccessModuleUnavailable $e): JsonResponse
    {
        $status = $e->getCode() === 503 ? 503 : 502;

        return response()->json([
            'message' => $status === 503 ? 'service unavailable' : 'bad gateway',
            'data' => $e->getMessage(),
        ], $status);
    }
}
