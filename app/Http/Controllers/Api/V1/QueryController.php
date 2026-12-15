<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\NotFoundException;
use App\Http\Controllers\Controller;
use App\Models\Affiliation;
use App\Models\Endorsement;
use App\Models\History;
use App\Models\Identity;
use App\Models\Infringement;
use App\Models\Project;
use App\Models\Registry;
use App\Models\Training;
use App\Models\User;
use App\Models\RegistryHasTraining;
use App\Models\Custodian;
use App\Models\ProjectHasUser;
use App\Models\CustodianHasProjectUser;
use DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;

class QueryController extends Controller
{
    /**
     * @OA\Post(
     *      path="/api/v1/query",
     *      operationId="queryQuery",
     *      summary="Query the registry by Digital Identifier",
     *      description="Query the registry by Digital Identifier. Authenticated via x-client-id/x-signature headers (Custodian client credential + HMAC-signed payload), not a bearer token.",
     *      tags={"Query"},
     *      summary="Query@query",
     *      @OA\Parameter(
     *          name="x-client-id",
     *          in="header",
     *          required=true,
     *          description="Custodian client ID used to authenticate the requesting custodian",
     *          @OA\Schema(type="string", example="8f14e45f-ceea-467e-adc1-0000example")
     *      ),
     *      @OA\Parameter(
     *          name="x-signature",
     *          in="header",
     *          required=true,
     *          description="HMAC signature of the raw request body, signed with the custodian's unique identifier",
     *          @OA\Schema(type="string")
     *      ),
     *      @OA\RequestBody(
     *          required=true,
     *          description="Query definition",
     *          @OA\JsonContent(
     *              @OA\Property(property="ident", type="string", example="$2y$12$V6SSFQLyQDQRZxvz.Tswa.HA.ixJIXofs7.omitted", description="The Registry's digi_ident value")
     *          )
     *      ),
     *      @OA\Response(
     *          response=401,
     *          description="Unauthorised - missing or unrecognised x-client-id header",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="no known custodian matches the credentials provided")
     *          )
     *      ),
     *      @OA\Response(
     *          response=404,
     *          description="Not found response",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="not found")
     *          )
     *      ),
     *      @OA\Response(
     *          response=200,
     *          description="Success",
     *          @OA\JsonContent(
     *              @OA\Property(property="message", type="string", example="success"),
     *              @OA\Property(property="data", type="object",
     *                  @OA\Property(property="user", type="object",
     *                      description="The User record linked to the matched Registry",
     *                      @OA\Property(property="id", type="integer", example=10),
     *                      @OA\Property(property="first_name", type="string", example="Dan"),
     *                      @OA\Property(property="last_name", type="string", example="Ackroyd"),
     *                      @OA\Property(property="name", type="string", example="Dan Ackroyd"),
     *                      @OA\Property(property="registry_id", type="integer", example=1),
     *                      @OA\Property(property="created_at", type="string", example="2024-03-12T13:11:55.000000Z"),
     *                      @OA\Property(property="updated_at", type="string", example="2024-03-12T13:11:55.000000Z"),
     *                      @OA\Property(property="user_group", type="string", example="USERS"),
     *                      @OA\Property(property="consent_scrape", type="boolean", example=false),
     *                      @OA\Property(property="orc_id", type="string", nullable=true, example=null),
     *                      @OA\Property(property="unclaimed", type="integer", example=0),
     *                      @OA\Property(property="feed_source", type="string", nullable=true, example=null),
     *                      @OA\Property(property="public_opt_in", type="integer", example=0),
     *                      @OA\Property(property="organisation_id", type="integer", example=0),
     *                      @OA\Property(property="orcid_scanning", type="boolean", example=false),
     *                      @OA\Property(property="orcid_scanning_completed_at", type="string", nullable=true, example=null),
     *                      @OA\Property(property="is_delegate", type="integer", example=0),
     *                      @OA\Property(property="is_org_admin", type="integer", example=0),
     *                      @OA\Property(property="custodian_id", type="integer", nullable=true, example=null),
     *                      @OA\Property(property="custodian_user_id", type="integer", nullable=true, example=null),
     *                      @OA\Property(property="role", type="string", nullable=true, example=null),
     *                      @OA\Property(property="location", type="string", nullable=true, example=null),
     *                      @OA\Property(property="t_and_c_agreed", type="boolean", example=true),
     *                      @OA\Property(property="t_and_c_agreement_date", type="string", nullable=true, example="2024-03-12 13:11:55"),
     *                      @OA\Property(property="is_sro", type="boolean", example=false),
     *                      @OA\Property(property="invited_by", type="integer", nullable=true, example=null),
     *                      @OA\Property(property="status", type="string", example="registered"),
     *                      @OA\Property(property="evaluation", type="string", nullable=true, example=null),
     *                      @OA\Property(property="identity", ref="#/components/schemas/Identity", nullable=true)
     *                  ),
     *                  @OA\Property(property="registry", type="object",
     *                      description="The matched Registry record",
     *                      allOf={
     *                          @OA\Schema(ref="#/components/schemas/Registry"),
     *                          @OA\Schema(
     *                              @OA\Property(property="training", type="array",
     *                                  description="Training records linked to the registry",
     *                                  @OA\Items(ref="#/components/schemas/Training")
     *                              ),
     *                              @OA\Property(property="history", type="array",
     *                                  description="History records linked to the registry, each with its related affiliation and project",
     *                                  @OA\Items(
     *                                      allOf={
     *                                          @OA\Schema(ref="#/components/schemas/History"),
     *                                          @OA\Schema(
     *                                              @OA\Property(property="affiliation", ref="#/components/schemas/Affiliation", nullable=true),
     *                                              @OA\Property(property="project", ref="#/components/schemas/Project", nullable=true)
     *                                          )
     *                                      }
     *                                  )
     *                              )
     *                          )
     *                      }
     *                  ),
     *                  @OA\Property(property="projects", type="array",
     *                      description="Projects the queried user is linked to, scoped to the requesting custodian",
     *
     *                      @OA\Items(
     *                          @OA\Property(property="project_id", type="integer", example=1),
     *                          @OA\Property(property="project_title", type="string", example="Project Title"),
     *                          @OA\Property(property="project_user_validation_status", type="string", nullable=true, example="ValidationComplete")
     *                      )
     *                  )
     *              )
     *          )
     *      )
     *  )
     */
    public function query(Request $request): JsonResponse
    {
        $input = $request->all();

        $custodianKey = $request->header('x-client-id', null);
        if (!$custodianKey) {
            return response()->json([
                'message' => 'you must provide your Custodian key',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $custodian = Custodian::where('client_id', $custodianKey)->first();
        if (! $custodian) {
            return response()->json([
                'message' => 'no known custodian matches the credentials provided',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // We could do the following with eloquent, but as it's quite a large hit,
        // it's far more performant to just pull the records manually and form
        // the resulting payload, to avoid Laravel bloat.
        $payload = [
            'user' => [
                'identity' => [],
            ],
            'registry' => [
                'training' => [],
                'history' => [],
            ],
        ];

        $registry = Registry::where('digi_ident', $input['ident'])->first();
        $payload['registry'] = $registry;

        $user = User::where('registry_id', $registry->id)->first()->setHidden(['email']);
        $payload['user'] = $user;

        $linkedTraining = RegistryHasTraining::where('registry_id', $registry->id)->select('training_id')->get()->toArray();
        $training = Training::whereIn('id', $linkedTraining)->get();
        $payload['registry']['training'] = $training;

        $identity = Identity::where('registry_id', $registry->id)->first();
        $payload['user']['identity'] = $identity;

        $rhh = DB::table('registry_has_histories')->where('registry_id', '=', $registry->id)->get();
        $historyResults = [];
        foreach ($rhh as $item) {
            $history = History::where('id', $item->history_id)->first()->toArray();

            $affiliation = Affiliation::where('id', $history['affiliation_id'])->first();
            $history['affiliation'] = $affiliation;

            // LS 18/02/25 - Removed for now as in talks by IG team - and not MVP
            // $endorsement = Endorsement::where('id', $history['endorsement_id'])->first();
            // $history['endorsement'] = $endorsement;

            // $infringement = Infringement::where('id', $history['infringement_id'])->first();
            // $history['infringement'] = $infringement;

            $project = Project::where('id', $history['project_id'])->first();
            $history['project'] = $project;

            $historyResults[] = $history;
        }
        $payload['registry']['history'] = $historyResults;

        $projectHasUserIds = ProjectHasUser::where('user_digital_ident', $registry->digi_ident)->pluck('id')->toArray();
        $linkedChPUs = CustodianHasProjectUser::where(['custodian_id' => $custodian->id])->whereIn('project_has_user_id', $projectHasUserIds)
            ->with(['projectHasUser.project' => function ($query) {
                $query->select(['id', 'title']);
            }])->get();
        $projectResults = [];
        foreach ($linkedChPUs as $chpu) {
            $projectResults[] = [
                'project_id' => $chpu->projectHasUser->project->id,
                'project_title' => $chpu->projectHasUser->project->title,
                'project_user_validation_status' => $chpu->modelState->state->name ?? null,
            ];
        }
        $payload['projects'] = $projectResults;

        if ($registry) {
            return response()->json([
                'message' => 'success',
                'data' => $payload,
            ], 200);
        }

        throw new NotFoundException;
    }

    /**
     * @OA\Post(
     *     path="/api/v1/query/users",
     *     operationId="queryQueryAllUsers",
     *     summary="Query the registry for all user information linked to the requesting custodian",
     *     description="Query the registry for all user information linked to the requesting custodian. Authenticated via x-client-id/x-signature headers (Custodian client credential + HMAC-signed payload), not a bearer token.",
     *     tags={"Query"},
     *
     *     @OA\Parameter(
     *         name="x-client-id",
     *         in="header",
     *         required=true,
     *         description="Custodian client ID used to authenticate the requesting custodian",
     *
     *         @OA\Schema(
     *             type="string",
     *             example="8f14e45f-ceea-467e-adc1-0000example"
     *         )
     *     ),
     *
     *     @OA\Parameter(
     *         name="x-signature",
     *         in="header",
     *         required=true,
     *         description="HMAC signature of the raw request body, signed with the custodian's unique identifier",
     *
     *         @OA\Schema(type="string")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=true,
     *         description="Query definition",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(
     *                 property="ident",
     *                 type="string",
     *                 example="$2y$12$V6SSFQLyQDQRZxvz.Tswa.HA.ixJIXofs7.omitted",
     *                 description="The custodian's digi_ident value"
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=401,
     *         description="Unauthorised - missing or unrecognised x-client-id header",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(
     *                 property="message",
     *                 type="string",
     *                 example="no known custodian matches the credentials provided"
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=404,
     *         description="Not found response",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(
     *                 property="message",
     *                 type="string",
     *                 example="not found"
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Success",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(
     *                 property="message",
     *                 type="string",
     *                 example="success"
     *             ),
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(
     *                     property="users",
     *                     type="array",
     *                     description="Users linked to projects accessible by the requesting custodian",
     *
     *                     @OA\Items(
     *
     *                         @OA\Property(
     *                             property="name",
     *                             type="string",
     *                             example="Dan Ackroyd"
     *                         ),
     *                         @OA\Property(
     *                             property="email",
     *                             type="string",
     *                             example="dan.ackroyd@example.com"
     *                         ),
     *                         @OA\Property(
     *                             property="orcid",
     *                             type="string",
     *                             nullable=true,
     *                             example=null
     *                         ),
     *                         @OA\Property(
     *                             property="identity_success",
     *                             type="boolean",
     *                             example=true
     *                         ),
     *                         @OA\Property(
     *                             property="trainings",
     *                             type="array",
     *                             description="Training records linked to the user's registry",
     *
     *                             @OA\Items(
     *
     *                                 @OA\Property(
     *                                     property="provider",
     *                                     type="string",
     *                                     example="Training Provider"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="training_name",
     *                                     type="string",
     *                                     example="Training Name"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="awarded_at",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2024-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="expires_at",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2025-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="pro_registration",
     *                                     type="boolean",
     *                                     example=false
     *                                 )
     *                             )
     *                         ),
     *                         @OA\Property(
     *                             property="projects",
     *                             type="array",
     *                             description="Projects the queried user is linked to, scoped to the requesting custodian",
     *
     *                             @OA\Items(
     *
     *                                 @OA\Property(
     *                                     property="project_title",
     *                                     type="string",
     *                                     example="Project Title"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="project_start_date",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2024-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="project_end_date",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2025-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="latest_approval_date",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2024-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="affiliations",
     *                                     type="array",
     *                                     description="Affiliations associated with the user for this specific project",
     *
     *                                     @OA\Items(
     *
     *                                         @OA\Property(
     *                                             property="organisation",
     *                                             type="string",
     *                                             example="Example University"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="relationship",
     *                                             type="string",
     *                                             example="Employment"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="department",
     *                                             type="string",
     *                                             example="Research Department"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="role",
     *                                             type="string",
     *                                             example="Researcher"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="from",
     *                                             type="string",
     *                                             format="date-time",
     *                                             example="2024-03-12T13:11:55.000000Z"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="to",
     *                                             type="string",
     *                                             format="date-time",
     *                                             example="2025-03-12T13:11:55.000000Z"
     *                                         ),
     *                                         @OA\Property(
     *                                             property="current_employer",
     *                                             type="boolean",
     *                                             example=false
     *                                         ),
     *                                         @OA\Property(
     *                                             property="is_verified",
     *                                             type="boolean",
     *                                             example=true
     *                                         ),
     *                                         @OA\Property(
     *                                             property="left_at",
     *                                             type="string",
     *                                             format="date-time",
     *                                             example="2025-03-12T13:11:55.000000Z"
     *                                         )
     *                                     )
     *                                 )
     *                             )
     *                         ),
     *                         @OA\Property(
     *                             property="accreditations",
     *                             type="array",
     *                             description="Accreditation records linked to the registry",
     *
     *                             @OA\Items(
     *
     *                                 @OA\Property(
     *                                     property="accreditating_organisation",
     *                                     type="string",
     *                                     example="Accrediting Organisation"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="accreditation_id",
     *                                     type="string",
     *                                     example="Accreditation ID"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="issue_date",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2024-03-12T13:11:55.000000Z"
     *                                 ),
     *                                 @OA\Property(
     *                                     property="expiry_date",
     *                                     type="string",
     *                                     format="date-time",
     *                                     example="2025-03-12T13:11:55.000000Z"
     *                                 )
     *                             )
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     )
     * )
     */
    public function queryAllUsers(Request $request): JsonResponse
    {
        $payload = [
            'users' => [],
        ];
        $custodianKey = $request->header('x-client-id', null);

        $custodian = Custodian::where('client_id', $custodianKey)->first();

        $projectHasUserIds = CustodianHasProjectUser::where('custodian_id',$custodian->id)->pluck('project_has_user_id');

        $projectHasUsers = ProjectHasUser::whereIn('id',$projectHasUserIds)->get();

        $userDigitalIdents = $projectHasUsers->pluck('user_digital_ident')->unique()->filter()->values();

        $registries = Registry::whereIn('digi_ident', $userDigitalIdents)->get()->keyBy('id');

        $registryIds = $registries->keys();
        
        $users = User::whereIn('registry_id', $registryIds)->with([
            'registry.identity',
            'registry.trainings',
            'registry.accreditations',
        ])->get();

        $affiliationIds = $projectHasUsers
            ->pluck('affiliation_id')
            ->filter()
            ->unique()
            ->values();

        $affiliations = Affiliation::whereIn('id', $affiliationIds)
            ->with('organisation')
            ->get()
            ->keyBy('id');


        $projectUsersByUser = $projectHasUsers
            ->filter(fn ($item) => !empty($item->user_digital_ident))
            ->groupBy('user_digital_ident');

        $allProjectIds = $projectHasUsers->pluck('project_id')->unique()->filter()->values();

        $projects = Project::whereIn('id', $allProjectIds)->get()->keyBy('id');

        foreach ($users as $user) {

            $registry = $user->registry;
            $userDigitalIdent = $registry?->digi_ident;

            $trainingResults = $registry->trainings->map(function ($training) {
                return [
                    'provider' => $training->provider,
                    'training_name' => $training->training_name,
                    'awarded_at' => $training->awarded_at,
                    'expires_at' => $training->expires_at,
                    'pro_registration' => $training->pro_registration,
                ];
            })->toArray();

            $userProjectUsers = $projectUsersByUser->get(
                $userDigitalIdent,
                collect()
            );

            $userProjectIds = $userProjectUsers
                ->pluck('project_id')
                ->unique()
                ->values();

            $projectResults = $projects->only($userProjectIds->toArray())
                ->map(function ($project) use (
                    $userProjectUsers,
                    $affiliations
                ) {
                    $projectAffiliationIds = $userProjectUsers
                        ->where('project_id', $project->id)
                        ->pluck('affiliation_id')
                        ->filter()
                        ->unique();

                    $projectAffiliationResults = $affiliations
                        ->only($projectAffiliationIds->toArray())
                        ->map(function ($affiliation) {
                            return [
                                'organisation' => $affiliation->organisation?->organisation_name,
                                'relationship' => $affiliation->relationship,
                                'department' => $affiliation->department,
                                'role' => $affiliation->role,
                                'from' => $affiliation->from,
                                'to' => $affiliation->to,
                                'current_employer' => $affiliation->current_employer,
                                'is_verified' => $affiliation->is_verified,
                                'left_at' => $affiliation->left_at,
                            ];
                        })
                        ->values()
                        ->toArray();

                    return [
                        'project_title' => $project->title,
                        'project_start_date' => $project->start_date,
                        'project_end_date' => $project->end_date,
                        'latest_approval_date' => $project->latest_approval_date,
                        'affiliations' => $projectAffiliationResults,
                    ];
                })->values()->toArray();

            $accreditationResults = $registry->accreditations
                ->map(function ($accreditation) {
                    return [
                        'accrediting_organisation' => $accreditation->associated_organisation_name,
                        'accreditation_id' => $accreditation->id_string,
                        'issue_date' => $accreditation->issue_date,
                        'expiry_date' => $accreditation->expiry_date,
                    ];
                })->toArray();

            $payload['users'][] =
            [
                // List is deliberately limited to only the required fields for the API consumer, 
                // as full user records can be quite large and contain sensitive or redundant information
                'name' => $user->name,
                'email' => $user->email,
                'orcid' => $user->orc_id,
                'identity_success' => $registry?->identity !== null,
                'trainings' => $trainingResults,
                'projects' => $projectResults,
                'accreditations' => $accreditationResults,
            ];
        }

        return response()->json([
            'message' => 'success',
            'data' => $payload,
        ], 200);
    }
}
