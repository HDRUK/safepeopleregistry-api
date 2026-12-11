<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\DataAccessRequestController;
use App\Http\Controllers\Api\V1\EmailLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\TestController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\QueryController;
use App\Http\Controllers\Api\V1\SectorController;
use App\Http\Controllers\Api\V1\FeatureController;
use App\Http\Controllers\Api\V1\HandoffCodeController;
use App\Http\Controllers\Api\V1\HistoryController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\IdentityController;
use App\Http\Controllers\Api\V1\LinkedIdentityController;
use App\Http\Controllers\Api\V1\RegistryController;
use App\Http\Controllers\Api\V1\TrainingController;
use App\Http\Controllers\Api\V1\ActionLogController;
use App\Http\Controllers\Api\V1\CustodianController;
use App\Http\Controllers\Api\V1\EducationController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\ExperienceController;
use App\Http\Controllers\Api\V1\FileUploadController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ResolutionController;
use App\Http\Controllers\Api\V1\SsoTenantController;
use App\Http\Controllers\Api\V1\SubsidiaryController;
use App\Http\Controllers\Api\V1\AffiliationController;
use App\Http\Controllers\Api\V1\EndorsementController;
use App\Http\Controllers\Api\V1\ProjectRoleController;
use App\Http\Controllers\Api\V1\InfringementController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganisationController;
use App\Http\Controllers\Api\V1\SystemConfigController;
use App\Http\Controllers\Api\V1\TriggerEmailController;
use App\Http\Controllers\Api\V1\AccreditationController;
use App\Http\Controllers\Api\V1\CustodianUserController;
use App\Http\Controllers\Api\V1\EmailTemplateController;
use App\Http\Controllers\Api\V1\ONSSubmissionController;
use App\Http\Controllers\Api\V1\PendingInviteController;
use App\Http\Controllers\Api\V1\ProjectDetailController;
use App\Http\Controllers\Api\V1\ValidationLogController;
use App\Http\Controllers\Api\V1\ProjectHasUserController;
use App\Http\Controllers\Api\V1\ValidationCheckController;
use App\Http\Controllers\Api\V1\CustodianModelConfigController;
use App\Http\Controllers\Api\V1\CustodianDeclarationController;
use App\Http\Controllers\Api\V1\UserDeclarationController;
use App\Http\Controllers\Api\V1\ValidationLogCommentController;
use App\Http\Controllers\Api\V1\VendorWebhookReceiverController;
use App\Http\Controllers\Api\V1\ProjectHasOrganisationController;
use App\Http\Controllers\Api\V1\CustodianHasProjectUserController;
use App\Http\Controllers\Api\V1\ProfessionalRegistrationController;
use App\Http\Controllers\Api\V1\CustodianHasProjectOrganisationController;
use App\Http\Controllers\Api\V1\VersionStatusController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware(['check.custodian.access', 'verify.signed.payload'])->post('v1/query', [QueryController::class, 'query']);
Route::middleware(['check.custodian.access', 'verify.signed.payload'])->post('v1/query/all/users', [QueryController::class, 'queryAllUsers']);
Route::middleware(['check.custodian.access', 'verify.signed.payload'])->post('v1/validate', [UserController::class, 'validateUserRequest']);
Route::middleware(['check.custodian.access', 'verify.signed.payload'])->post('v1/custodian_users/bulk', [CustodianUserController::class, 'bulkStore']);
Route::middleware(['check.custodian.access', 'verify.signed.payload'])->post('v1/project_users/bulk', [ProjectController::class, 'bulkInviteProjectUsers']);


// --- AUTH ---
Route::middleware('api')->get('auth/me', [AuthController::class, 'me']);
Route::middleware('api')->get('auth/me_unclaimed', [AuthController::class, 'meUnclaimed']);
Route::middleware('api')->post('auth/register', [AuthController::class, 'registerKeycloakUser']);
Route::middleware('api')->post('auth/claimUser/{userId}', [AuthController::class, 'claimUser']);

// Gateway SSO handoff: speedi-as-web stores claims here after completing the Keycloak
// exchange for a Gateway-originated login; Gateway redeems the code server-to-server.
Route::middleware('api')->post('auth/gateway_handoff', [HandoffCodeController::class, 'store']);
Route::middleware('verify.gateway.signature')->post('auth/gateway_handoff/{code}/redeem', [HandoffCodeController::class, 'redeem']);

// --- USERS ---
Route::middleware(['auth:api'])
    ->prefix('v1/users')
    ->group(function () {

        Route::get('/', [UserController::class, 'index']);
        Route::get('/test', [UserController::class, 'fakeEndpointForTesting']);
        Route::get('/identifier', [UserController::class, 'showByUniqueIdentifier']);
        Route::get('/{id}', [UserController::class, 'show']);
        Route::get('/{id}/history', [AuditLogController::class, 'showUserHistory'])->whereNumber('id');
        Route::get('/{id}/projects', [UserController::class, 'userProjects']);
        Route::get('/pending_invites/invite_code/{inviteCode}', [UserController::class, 'getPendingInviteByInviteCode']);


        // create
        Route::post('/', [UserController::class, 'store']);
        Route::post('/invite', [UserController::class, 'invite']);
        Route::post('/permissions', [PermissionController::class, 'assignUserPermissionsToFrom']);
        Route::post('/search_affiliations', [UserController::class, 'searchUsersByNameAndProfessionalEmail']);


        //update
        Route::put('/{id}', [UserController::class, 'update']);
        Route::put('/pending_invites/claim_email/{inviteCode}', [UserController::class, 'updateUserEmailByInviteCode']);

        // the method not found in controller
        // Route::patch('/{id}', [UserController::class, 'edit']);
        Route::delete('/{id}', [UserController::class, 'destroy']);


        // Notifications
        Route::get('/{id}/notifications', [NotificationController::class, 'getUserNotifications']);
        Route::get('/{id}/notifications/count', [NotificationController::class, 'getNotificationCounts']);
        Route::patch('/{id}/notifications/read', [NotificationController::class, 'markUserNotificationsAsRead']);
        Route::patch('/{id}/notifications/{notificationId}/read', [NotificationController::class, 'markUserNotificationAsRead']);
        Route::patch('/{id}/notifications/{notificationId}/unread', [NotificationController::class, 'markUserNotificationAsUnread']);

        // keycloak
        Route::put('/{id}/keycloak/update_email', [UserController::class, 'updateKeycloakUserEmailById']);
        Route::put('/{id}/keycloak/reset_password', [UserController::class, 'resetPasswordById']);
        Route::put('/keycloak/resend_verify_email', [UserController::class, 'resendKeycloakVerificationEmailById']);

    });

// --- ACTION LOGS ---
Route::middleware('auth:api')
    ->prefix('v1')
    ->controller(ValidationLogCommentController::class)
    ->group(function () {
        Route::get('{entity}/{id}/action_log', [ActionLogController::class, 'getEntityActionLog']);
        Route::put('action_log/{id}', [ActionLogController::class, 'update']);
    });


// --- VersionStatus ---
Route::middleware('auth:api')
    ->prefix('v1')
    ->controller(VersionStatusController::class)
    ->group(function () {
        Route::get('/version/status', [VersionStatusController::class, 'index']);
    });

// --- Pending Invites ---
Route::middleware('auth:api')
    ->prefix('v1/pending_invites')
    ->controller(PendingInviteController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('{inviteId}/resend_invite', 'resendInvite');
    });



// --- VALIDATION LOGS ---
Route::middleware('auth:api')
    ->prefix('v1')
    ->group(function () {

        // /validation_logs
        Route::prefix('validation_logs')
            ->controller(ValidationLogController::class)
            ->group(function () {
                Route::get('{id}', 'index');
                Route::get('{id}/comments', 'comments');
                Route::put('{id}', 'update');
            });

        // /custodians/.../validation_logs
        Route::prefix('custodians')
            ->controller(ValidationLogController::class)
            ->group(function () {
                Route::get('{custodianId}/projects/{projectId}/registries/{registryId}/validation_logs', 'getCustodianProjectUserValidationLogs');
                Route::get('{custodianId}/organisations/{organisationId}/validation_logs', 'getCustodianOrganisationValidationLogs');
                Route::put('{custodianId}/validation_logs', 'updateCustodianValidationLogs');
            });
    });

// --- VALIDATION LOG COMMENTS ---
Route::middleware('auth:api')
    ->prefix('v1/validation_log_comments')
    ->controller(ValidationLogCommentController::class)
    ->group(function () {
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- VALIDATION CHECKS ---
Route::middleware('auth:api')
    ->prefix('v1')
    ->controller(ValidationCheckController::class)
    ->group(function () {

        Route::prefix('validation_checks')
            ->group(function () {
                Route::get('/', 'index');
                Route::get('/{id}', 'show');
                Route::post('/', 'store');
                Route::put('/{id}', 'update');
                Route::delete('/{id}', 'destroy');
            });

        Route::prefix('custodians/{custodianId}/validation_checks')
            ->group(function () {
                Route::post('/', 'createCustodianValidationChecks');
            });
        Route::prefix('custodians/{custodianId}/validation_checks')
            ->group(function () {
                Route::get('/', 'getCustodianValidationChecks');
            });
    });


// --- TRAINING ---
Route::middleware('auth:api')
    ->prefix('v1/training')
    ->controller(TrainingController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('/{id}', 'show');
        Route::get('/registry/{registryId}', 'indexByRegistryId');

        Route::post('/', 'store');
        Route::post('/{trainingId}/link_file/{fileId}', 'linkTrainingFile');

        Route::put('/{id}', 'update');
        Route::delete('/{id}', 'destroy');
    });

// --- CUSTODIANS ---
Route::middleware(['auth:api'])
    ->prefix('v1/custodians')
    ->controller(CustodianController::class)
    ->group(function () {
        // Read
        Route::get('/', 'index');
        Route::get('/{id}', 'show');
        Route::get('/identifier/{uniqueIdentifier}', 'showByUniqueIdentifier');
        Route::get('/{id}/projects', 'getProjects');
        Route::get('/{id}/users/{userId}/projects', 'getUserProjects');
        Route::get('/{id}/organisations', 'getProjectsOrganisations');
        Route::get('/{id}/custodian_users', 'getCustodianUsers');
        Route::get('/{id}/projects_users', 'getProjectsUsers');
        Route::get('/{id}/rules', 'getRules');
        Route::get('/{id}/organisations/{organisationId}/users', 'getOrganisationUsers');
        Route::get('/{id}/projectUsers/{projectUserId}/statuses', 'getStatusesUsers');
        Route::get('/{id}/access_revocations', 'getAccessRevocations');

        // Write
        Route::post('/', 'store');
        Route::post('/push', 'push');
        Route::post('/{id}/invite', 'invite');
        Route::post('/{id}/projects', 'addProject');

        // Update
        Route::put('/{id}', 'update');
        Route::put('/{id}/access_revocations/{custodianProjectUserId}', 'confirmAccessRevoked');
        // cannot find the method in this controller
        // Route::patch('/{id}/rules', 'updateCustodianRules');

        // Delete
        Route::delete('/{id}', 'destroy');
    });

// --- SSO TENANTS (enterprise SAML onboarding) ---
Route::middleware(['auth:api', 'feature:EnterpriseSAMLSSOEnabled'])
    ->prefix('v1/sso_tenants')
    ->controller(SsoTenantController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('/{id}', 'show');
        Route::post('/', 'store');
        Route::put('/{id}', 'update');
        Route::post('/{id}/approve', 'approve');
        Route::post('/{id}/reject', 'reject');
        Route::post('/{id}/reimport', 'reimportMetadata');
        Route::post('/{id}/enable', 'enable');
        Route::delete('/{id}', 'destroy');
        Route::delete('/{id}/purge', 'purge');
    });

// Unauthenticated - runs before the user has a session, so it can't sit
// behind auth:api. Throttled since it's a domain-existence oracle otherwise.
Route::middleware(['throttle:30,1', 'feature:EnterpriseSAMLSSOEnabled'])
    ->post('v1/sso/lookup', [SsoTenantController::class, 'lookupDomain']);


// --- CUSTODIAN USERS ---
Route::middleware('auth:api')
    ->prefix('v1/custodian_users')
    ->controller(CustodianUserController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
        Route::post('invite/{id}', 'invite');
    });

// --- DEPARTMENTS ---
Route::middleware('auth:api')
    ->prefix('v1/departments')
    ->controller(DepartmentController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::patch('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- ENDORSEMENTS ---
Route::middleware('auth:api')
    ->prefix('v1/endorsements')
    ->controller(EndorsementController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
    });

// --- DATA ACCESS REQUESTS (HDR UK Data Access Module, docs/INTEGRATIONS/DATA_ACCESS_MODULE.md) ---
Route::middleware('auth:api')
    ->prefix('v1')
    ->controller(DataAccessRequestController::class)
    ->group(function () {
        Route::post('projects/{id}/data_access_request', 'show')->whereNumber('id');
        Route::post('projects/{id}/data_access_request/applications', 'store')->whereNumber('id');
        Route::post('data_access_module/session', 'session');
        Route::post('data_access_module/custodian_session', 'custodianSession');
        Route::post('data_access_module/custodian_settings', 'custodianSettings');
    });

// --- PROJECTS ---
Route::middleware('auth:api')
    ->prefix('v1/projects')
    ->controller(ProjectController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');

        // Project user management
        Route::get('user/{registryId}/validated', 'getValidatedProjects');
        Route::get('{id}/users', 'getProjectUsers');
        Route::get('{id}/all_users/{userId}', 'getAllUsersFlagProjectByUserId');
        Route::get('{id}/all_users', 'getAllUsersFlagProject');
        Route::put('{projectId}/all_users', 'updateAllProjectUsers');
        // no method in controller
        // Route::post('{projectId}/users', 'addProjectUser');
        Route::put('{projectId}/users/{registryId}', 'updateProjectUser');
        // no method in controller
        // Route::delete('{projectId}/users/registry/{registryId}', 'deleteUserFromProject');
        // no method in controller
        // Route::delete('{projectId}/organisations/{organisationId}', 'deleteOrganisationFromProject');
        Route::put('{projectId}/users/{registryId}/primary_contact', 'makePrimaryContact');

        Route::get('{projectId}/users/{userId}', 'getProjectByIdAndUserId');

        Route::get('{projectId}/organisations/{organisationId}', 'getProjectByIdAndOrganisationId');
        Route::get('{projectId}/organisations/{organisationId}/users', 'getProjectUsersByOrganisationId');

        Route::patch('{projectId}/organisations/{organisationId}/sponsorship/resendRequest', 'resendSponsorshipRequest');
    });

// --- REGISTRIES ---
Route::middleware('auth:api')
    ->prefix('v1/registries')
    ->controller(RegistryController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- EXPERIENCES ---
Route::middleware('auth:api')
    ->prefix('v1/experiences')
    ->controller(ExperienceController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- IDENTITIES ---
Route::middleware('auth:api')
    ->prefix('v1/identities')
    ->controller(IdentityController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- LINKED IDENTITIES ---
Route::middleware('auth:api')
    ->prefix('v1/linked_identities')
    ->controller(LinkedIdentityController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('{provider}', 'sync');
        Route::delete('{provider}', 'unlink');
    });

// --- ORGANISATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/organisations')
    ->group(function () {
        Route::controller(OrganisationController::class)->group(function () {
            // Read
            Route::get('/', 'index');
            Route::get('/ror/{ror}', 'validateRor');
            Route::get('/{id}', 'show');
            Route::get('/{id}/status', 'getStatus');
            Route::get('/{id}/idvt', 'idvt');
            Route::get('/{id}/counts/certifications', 'countCertifications');
            Route::get('/{id}/counts/users', 'countUsers');
            Route::get('/{id}/counts/projects/present', 'countPresentProjects');
            Route::get('/{id}/counts/projects/past', 'countPastProjects');
            Route::get('/{id}/projects/present', 'presentProjects');
            Route::get('/{id}/projects/past', 'pastProjects');
            Route::get('/{id}/projects/future', 'futureProjects');
            Route::get('/{id}/projects', 'getProjects');
            Route::get('/{id}/projects/sponsorships', 'getSponsorshipsProjects');
            Route::get('/{id}/users', 'getUsers');
            Route::get('/{id}/delegates', 'getDelegates');
            Route::get('/{id}/registries', 'getRegistries');
            Route::get('/{id}/sro_declaration', 'getSroDeclaration');
            Route::get('/{id}/sro_declaration/details', 'getSroDeclarationDetails');

            // Create
            Route::post('/', 'store');
            Route::post('/new_account', 'createOrgWithUser');
            Route::post('/unclaimed', 'storeUnclaimed');
            Route::post('/unclaimed_before_superadmin_invitation', 'storeUnclaimedBeforeSuperadminInvitation');
            Route::post('/{id}/invite', 'invite');
            Route::post('/{id}/invite_to_contact_superadmin', 'inviteToContactSuperadmin');
            Route::post('/{id}/invite_user', 'inviteUser');
            Route::post('/{id}/custodian_invite_user', 'custodianInviteUser');

            // Update
            Route::put('/{id}', 'update');
            Route::put('/{id}/approved', 'updateApproved');
            Route::put('/{id}/sro', 'appointSro');
            Route::post('/{id}/sro/invite', 'inviteSro');
            Route::post('/{id}/sro/resend_invite', 'resendSroInvite');

            // Delete
            Route::delete('/{id}', 'destroy');
            Route::delete('/{id}/delegates/{userId}', 'removeDelegate');

            Route::get('/{id}/history', [AuditLogController::class, 'showOrganisationHistory'])
                ->whereNumber('id');

            Route::patch('/{id}/sponsorships/statuses', 'updateSponsorshipStatuses');

            Route::patch('/{id}/resendInvite', 'resendInvite');
        });

        Route::controller(PermissionController::class)->group(function () {
            Route::post('/permissions', 'assignOrganisationPermissionsToFrom');
        });
    });

// --- SUBSIDIARIES ---
Route::middleware('auth:api')
    ->prefix('v1/subsidiaries')
    ->group(function () {
        Route::controller(SubsidiaryController::class)->group(function () {
            Route::post('organisations/{organisationId}', 'store');
            Route::put('{subsidiaryId}/organisations/{organisationId}', 'update');
            Route::delete('{subsidiaryId}/organisations/{organisationId}', 'destroy');
        });
    });

// --- ACCREDITATIONS ---

// --- ACCREDITATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/accreditations')
    ->controller(AccreditationController::class)
    ->group(function () {
        Route::get('{registryId}', 'indexByRegistryId');
        Route::post('{registryId}', 'storeByRegistryId');
        Route::put('{id}/registries/{registryId}', 'updateByRegistryId');
        // not found in controller
        // Route::patch('{id}/registries/{registryId}', 'editByRegistryId');
        Route::delete('{id}/registries/{registryId}', 'destroyByRegistryId');
    });

// --- AFFILIATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/affiliations')
    ->controller(AffiliationController::class)
    ->group(function () {
        Route::get('workflowStates', 'getWorkflowStates');
        Route::get('workflowTransitions', 'getWorkflowTransitions');
        Route::get('{registryId}', 'indexByRegistryId');
        Route::get('{registryId}/organisation/{organisationId}', 'getOrganisationAffiliation');
        Route::post('{registryId}', 'storeByRegistryId'); //
        Route::put('{id}', 'update');
        Route::put('{id}/end_date', 'updateEndDate');
        Route::delete('{id}', 'destroy');

        // I think this is a wrong format
        Route::put('{registryId}/affiliation/{id}', 'updateRegistryAffiliation');
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::put('{id}/registries/{registryId}', 'updateRegistryAffiliation');

        Route::get('{id}/resend/verification', 'resendVerificationEmail');
        Route::put('/verify_email/{verificationCode}', 'verifyEmail');
    });

// --- PROFESSIONAL REGISTRATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/professional_registrations')
    ->controller(ProfessionalRegistrationController::class)
    ->group(function () {
        Route::get('registry/{registryId}', 'indexByRegistryId');
        Route::post('registry/{registryId}', 'storeByRegistryId');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- EDUCATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/educations')
    ->controller(EducationController::class)
    ->group(function () {
        Route::get('{registryId}', 'indexByRegistryId'); //
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::get('registries/{registryId}', 'indexByRegistryId');
        Route::get('{id}/{registryId}', 'showByRegistryId'); //
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::get('{id}/registries/{registryId}', 'showByRegistryId');
        Route::post('{registryId}', 'storeByRegistryId');
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::get('registries/{registryId}', 'storeByRegistryId');
        Route::put('{id}/{registryId}', 'updateByRegistryId');
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::put('{id}/registries/{registryId}', 'updateByRegistryId');
        // no method in controller
        Route::patch('{id}/{registryId}', 'editByRegistryId');
        Route::delete('{id}/{registryId}', 'destroyByRegistryId');
        // I think need to be like this - I dont know if fe use this endpoint
        // Route::delete('{id}/registries/{registryId}', 'destroyByRegistryId');
    });

// --- SECTORS ---
Route::middleware('auth:api')
    ->prefix('v1/sectors')
    ->controller(SectorController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
    });

// --- RESOLUTIONS ---
Route::middleware('auth:api')
    ->prefix('v1/resolutions')
    ->controller(ResolutionController::class)
    ->group(function () {
        Route::get('{registryId}', 'indexByRegistryId');
        Route::post('{registryId}', 'storeByRegistryId');
    });

// --- HISTORIES ---
Route::middleware('auth:api')
    ->prefix('v1/histories')
    ->controller(HistoryController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
    });

// --- INFRINGEMENTS ---
Route::middleware('auth:api')
    ->prefix('v1/infringements')
    ->controller(InfringementController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
    });

// --- PERMISSIONS ---
Route::middleware('auth:api')->get('v1/permissions', [PermissionController::class, 'index']);

// --- EMAIL TEMPLATES ---
Route::middleware('auth:api')->get('v1/email_templates', [EmailTemplateController::class, 'index']);

// --- TRIGGER EMAIL ---
Route::middleware('auth:api')->post('v1/trigger_email', [TriggerEmailController::class, 'spawnEmail']);

// --- FILE UPLOADS ---
Route::middleware('auth:api')
    ->prefix('v1/files')
    ->controller(FileUploadController::class)
    ->group(function () {
        Route::post('/', 'store');
        Route::get('{id}', 'show');
        Route::get('{id}/download', 'download');
    });

// --- WEBHOOKS ---
Route::middleware('auth:api')
    ->prefix('v1/webhooks')
    ->controller(WebhookController::class)
    ->group(function () {
        Route::get('receivers', 'getAllReceivers');
        Route::get('receivers/{custodianId}', 'getReceiversByCustodian')->whereNumber('custodianId');
        Route::post('receivers', 'createReceiver');
        Route::put('receivers/{custodianId}', 'updateReceiver')->whereNumber('custodianId');
        Route::delete('receivers/{custodianId}', 'deleteReceiver')->whereNumber('custodianId');
        Route::get('event-triggers', 'getAllEventTriggers');
        Route::post('sendgrid', 'sendgrid');
    });

Route::post('v1/webhooks/{provider}', [VendorWebhookReceiverController::class, 'receive']);

// --- CUSTODIAN CONFIG ---
Route::middleware('auth:api')
    ->prefix('v1/custodian_config')
    ->controller(CustodianModelConfigController::class)
    ->group(function () {
        Route::post('/', 'store');
        Route::get('{id}', 'getByCustodianID');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
        Route::get('{custodianId}/decision_models', 'getDecisionModels');
        Route::put('{id}/decision_models', 'updateDecisionModels');
    });

// --- USER DECLARATIONS --- (docs/ARCHITECTURE/user-declarations.md)
Route::middleware(['auth:api', 'feature:UserDeclarationsEnabled'])
    ->prefix('v1')
    ->group(function () {
        Route::controller(CustodianDeclarationController::class)->group(function () {
            Route::get('custodians/{custodianId}/declaration', 'show')->whereNumber('custodianId');
            Route::put('custodians/{custodianId}/declaration', 'update')->whereNumber('custodianId');
            Route::get('custodians/{custodianId}/registries/{registryId}/declaration', 'showForRegistry')
                ->whereNumber(['custodianId', 'registryId']);
            Route::get('custodians/{custodianId}/declaration_signatures/{signatureId}/download', 'downloadSignature')
                ->whereNumber(['custodianId', 'signatureId']);
        });

        Route::controller(UserDeclarationController::class)->group(function () {
            Route::get('declarations/available', 'available');
            Route::get('declarations/{custodianId}/download', 'download')->whereNumber('custodianId');
            Route::get('registries/{registryId}/declarations', 'index')->whereNumber('registryId');
            Route::get('registries/{registryId}/declarations/{custodianId}', 'show')->whereNumber(['registryId', 'custodianId']);
            Route::post('registries/{registryId}/declarations/{custodianId}/sign', 'sign')->whereNumber(['registryId', 'custodianId']);
            Route::get('registries/{registryId}/declaration_signatures/{signatureId}/download', 'downloadSignature')
                ->whereNumber(['registryId', 'signatureId']);
        });
    });

// --- PROJECT DETAILS ---
Route::middleware('auth:api')
    ->prefix('v1/project_details')
    ->controller(ProjectDetailController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
        Route::delete('{id}', 'destroy');
        Route::post('query_gateway_dur', 'queryGatewayDurByProjectID');
    });

// --- PROJECT ROLES ---
Route::middleware('auth:api')
    ->prefix('v1/project_roles')
    ->controller(ProjectRoleController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::post('/', 'store');
        Route::put('{id}', 'update');
    });

// --- PROJECT USER  ---
Route::middleware('auth:api')
    ->prefix('v1/project_users')
    ->controller(ProjectHasUserController::class)
    ->group(function () {
        Route::get('/{id}', 'show');
        Route::delete('/{id}', 'delete');
    });

// --- PROJECT ORGANISATION  ---
Route::middleware('auth:api')
    ->prefix('v1/project_organisations')
    ->controller(ProjectHasOrganisationController::class)
    ->group(function () {
        Route::get('/{id}', 'show');
    });

// --- CUSTODIAN PROJECT USERS VALIDATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/custodian_approvals/{custodianId}')
    ->controller(CustodianHasProjectUserController::class)
    ->group(function () {
        Route::get('/projectUsers', 'index');
        Route::get('/projectUsers/{projectUserId}', 'show');
        Route::put('/projectUsers/{projectUserId}', 'update');
    });

Route::middleware('auth:api')
    ->prefix('v1/custodian_approvals/projectUsers')
    ->controller(CustodianHasProjectUserController::class)
    ->group(function () {
        Route::get('/workflowStates', 'getWorkflowStates');
        Route::get('/workflowTransitions', 'getWorkflowTransitions');
    });


// --- ORGANISATION CUSTODIAN VALIDATIONS ---
Route::middleware('auth:api')
    ->prefix('v1/custodian_approvals/{custodianId}')
    ->controller(CustodianHasProjectOrganisationController::class)
    ->group(function () {
        Route::get('/projectOrganisations', 'index');
        Route::get('/projectOrganisations/{projectOrganisationId}', 'show');
        Route::put('/projectOrganisations/{projectOrganisationId}', 'update');
    });
Route::middleware('auth:api')
    ->prefix('v1/custodian_approvals/{custodianId}/project/{projectId}/organisation/{organisationId}/projectOrganisations')
    ->controller(CustodianHasProjectOrganisationController::class)
    ->group(function () {
        Route::get('/status', 'getStatus');
    });
Route::middleware('auth:api')
    ->prefix('v1/custodian_approvals/projectOrganisations')
    ->controller(CustodianHasProjectOrganisationController::class)
    ->group(function () {
        Route::get('/workflowStates', 'getWorkflowStates');
        Route::get('/workflowTransitions', 'getWorkflowTransitions');
    });

// --- SYSTEM CONFIG ---
Route::middleware('auth:api')
    ->prefix('v1/system_config')
    ->controller(SystemConfigController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('{name}', 'getByName');
    });

// feature flags
Route::prefix('v1/features')
    ->controller(FeatureController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::middleware('auth:api')->group(function () {
            Route::get('/{featureId}', 'show');
            Route::put('/{featureId}/toggle', 'toggleByFeatureId');
            Route::get('/flush', 'flushAllFeatures');
        });
    });

Route::middleware('auth:api')
    ->prefix('v1/email_logs')
    ->controller(EmailLogController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::put('/messages/{id}/status', 'updateMessageStatus');
        Route::put('/emails/{id}/resend', 'resendEmail');
    });

// --- RULES ---
Route::middleware('auth:api')->get('v1/rules', [RulesEngineManagementController::class, 'getRules']);

// ONS CSV RESEARCHER FEED
Route::middleware('auth:api')->post('v1/ons_researcher_feed', [ONSSubmissionController::class, 'receiveCSV']);

// test
Route::get('v1/test', [TestController::class, 'test']);


// stop all all other routes
Route::fallback(function () {
    return response()->json([
        'message' => 'Resource not found',
    ], 404);
});
