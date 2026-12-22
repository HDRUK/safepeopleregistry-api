<?php

namespace App\TriggerEmail;

use Str;
use Carbon\Carbon;
use App\Models\User;
use App\Models\Project;
use App\Models\Custodian;
use App\Jobs\SendEmailJob;
use App\Models\Permission;
use App\Models\Affiliation;
use App\Models\Organisation;
use App\Models\CustodianUser;
use App\Models\PendingInvite;
use Hdruk\LaravelMjml\Models\EmailTemplate;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class TriggerEmail
{
    // LS - Stubbed for later.
    // public function spawnAdminEmail(array $input): void
    // {
    //     $replacements = [];
    //     $recipients = [];
    //     $template = null;

    //     $recipients = [
    //         'id' => $input['to'],
    //         'email' => $input['email'],
    //     ];

    //     $replacements = [
    //         '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
    //         '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
    //         '[[ORGANISATION_NAME]]' => $input['name'],
    //     ];

    //     SendEmailJob::dispatch($recipients, $template, $replacements, $recipients['email']);
    // }

    public function generateInviteCode(): string
    {
        return Str::uuid();
    }

    /**
     * A resend must email the code stored on the invite, otherwise its link points at a
     * code that was never saved. Invites created before codes were stored are given one
     * here, so this mutates the invite.
     */
    private function storedInviteCode(int $inviteId): string
    {
        $invite = PendingInvite::findOrFail($inviteId);

        if ($invite->invite_code === null) {
            $invite->invite_code = $this->generateInviteCode();
            $invite->save();
        }

        return $invite->invite_code;
    }

    public function spawnEmail(array $input): void
    {
        $replacements = [];
        $newRecipients = [];
        $invitedBy = [];
        $template = null;

        $type = $input['type'];
        $unclaimedUserId = isset($input['unclaimed_user_id']) ? $input['unclaimed_user_id'] : null;
        $to = $input['to'];
        $by = isset($input['by']) ? $input['by'] : null;
        $for = isset($input['for']) ? $input['for'] : null;
        $affiliationId = isset($input['affiliationId']) ? $input['affiliationId'] : null;
        $custodianId = isset($input['custodianId']) ? $input['custodianId'] : null;
        $identifier = $input['identifier'];
        $inviteId = isset($input['inviteId']) ? $input['inviteId'] : null;
        $inviteCode = $inviteId === null ? $this->generateInviteCode() : $this->storedInviteCode($inviteId);
        $userName = isset($input['userName']) ? $input['userName'] : null;
        $organisationId = isset($input['organisationId']) ? $input['organisationId'] : null;
        $projectId = isset($input['projectId']) ? $input['projectId'] : null;
        $typeInvite = isset($input['typeInvite']) ? $input['typeInvite'] : null;
        $userId = isset($input['userId']) ? $input['userId'] : null;
        $typeName = isset($input['typeName']) ? $input['typeName'] : null;
        $expiryDate = isset($input['expiryDate']) ? $input['expiryDate'] : null;
        $typeCode = isset($input['typeCode']) ? $input['typeCode'] : null;

        switch (strtoupper($type)) {
            case 'AFFILIATION':
                if ($input['email'] === '') {
                    // Log and return
                    return;
                }

                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();

                $newRecipients = [
                    'id' => $user->id,
                    'email' => $input['pro_email'],
                ];

                $replacements = [
                    '[[users.first_name]]' => $user->first_name,
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                ];
                break;
            case 'USER_WITHOUT_ORGANISATION':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();

                $newRecipients = [
                    'id' => $user->id,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[users.first_name]]' => $user->first_name,
                    '[[users.last_name]]' => $user->last_name,
                    '[[users.created_at]]' => $user->created_at,
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[registration.email]]' => urlencode($user->email),


                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $user->id,
                        'invite_sent_at' => Carbon::now(),
                        'status' => PendingInvite::STATE_PENDING,
                    ]);
                }

                break;
            case 'USER':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();
                $organisation = Organisation::where('id', $by)->first();
                $custodian = $custodianId ? User::where('id', $custodianId)->first() : null;

                $newRecipients = [
                    'id' => $user->id,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[users.first_name]]' => $user->first_name,
                    '[[users.last_name]]' => $user->last_name,
                    '[[users.created_at]]' => $user->created_at,
                    '[[custodian.name]]' => $custodianId ? $custodian->name : '',
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[registration.email]]' => urlencode($user->email),
                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $user->id,
                        'organisation_id' => $organisation->id,
                        'invite_sent_at' => Carbon::now(),
                        'status' => PendingInvite::STATE_PENDING,
                        'type' => $typeInvite,
                    ]);
                }

                break;
            case 'USER_DELEGATE':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $delegate = User::where('id', $to)->first();
                $organisation = Organisation::where('id', $by)->first();

                $newRecipients = [
                    'id' => $delegate->id,
                    'email' => $delegate->email,
                ];

                $invitedBy = [
                    'id' => $organisation->id,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[delegate_first_name]]' => $delegate->first_name,
                    '[[delegate_last_name]]' => $delegate->last_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(INVITE_TIME_HOURS)]]' => config('speedi.system.invite_time_hours'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[organisations.id]]' => $organisation->id,
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[registration.email]]' => urlencode($delegate->email),

                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $delegate->id,
                        'organisation_id' => $organisation->id,
                        'invite_sent_at' => Carbon::now(),
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_code' => $inviteCode,
                        'type' => $typeInvite,
                    ]);
                }

                break;
            case 'CUSTODIAN':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $custodian = Custodian::where('id', $to)->first();

                $newRecipients = [
                    'id' => $custodian->id,
                    'email' => $custodian->contact_email,
                ];

                $replacements = [
                    '[[custodian.name]]' => $custodian->name,
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[registration.email]]' => urlencode($custodian->contact_email),

                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $unclaimedUserId,
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_sent_at' => Carbon::now()
                    ]);
                }

                break;
            case 'CUSTODIAN_USER':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $custodianUser = CustodianUser::with('userPermissions.permission')->where('id', $to)->first();
                $custodian = Custodian::where('id', $custodianUser->custodian_id)->first();
                $user = User::where('id', $unclaimedUserId)->first();

                $role_description = '';

                if (count($custodianUser->userPermissions) > 0) {
                    $permission = Permission::where('id', $custodianUser->userPermissions[0]->permission_id)->first();
                    $role_description = "as an $permission->description";
                }

                $newRecipients = [
                    'id' => $custodianUser->id,
                    'email' => $custodianUser->email,
                ];

                $replacements = [
                    '[[custodian_user.id]]' => $custodianUser->id,
                    '[[custodian_user.first_name]]' => $custodianUser->first_name,
                    '[[custodian_user.last_name]]' => $custodianUser->last_name,
                    '[[custodian.name]]' => $custodian->name,
                    '[[custodian.id]]' => $custodian->id,
                    '[[users.first_name]]' => $user->first_name,
                    '[[users.last_name]]' => $user->last_name,
                    '[[role_description]]' => $role_description,
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[registration.email]]' => urlencode($custodianUser->email),

                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $unclaimedUserId,
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_sent_at' => Carbon::now()
                    ]);
                }

                break;
            case 'ORGANISATION':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $to)->first();

                $newRecipients = [
                    'id' => $organisation->id,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[registration.email]]' => urlencode($organisation->lead_applicant_email),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    // '[[digi_ident]]' => User::where('id', $unclaimedUserId)->first()->registry->digi_ident,
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[USER_NAME]]' => $userName,
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',
                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $unclaimedUserId,
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_sent_at' => Carbon::now(),
                        'invite_code' => $inviteCode,
                        'organisation_id' => $to,
                        'type' => 'organisation_invite',
                    ]);
                }

                break;
            case 'DELEGATE_AFFILIATION_REQUEST':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $delegate = User::where('id', $to)->first();

                $newRecipients = [
                    'id' => $delegate->id,
                    'email' => $delegate->email,
                ];

                $organisation = Organisation::where('id', $by)->first();
                $affiliation = Affiliation::where('id', $affiliationId)->first();
                $user = User::where('registry_id', $by)->first();

                $replacements = [
                    '[[delegate_first_name]]' => $delegate->first_name,
                    '[[delegate_last_name]]' => $delegate->last_name,
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[users.first_name]]' => $user->first_name,
                    '[[users.last_name]]' => $user->last_name,
                    '[[users.email]]' => $affiliation->email,
                    '[[users.profile]]' => config('speedi.system.portal_url') . '/organisation/profile/user-administration/employees-and-students/' . $user->id . '/identity',
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $delegate->id,
                        'organisation_id' => $organisation->id,
                        'invite_sent_at' => Carbon::now(),
                        'status' => PendingInvite::STATE_PENDING,
                    ]);
                }

                break;

            case 'ORGANISATION_NEEDS_CONFIRMATION':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $to)->first();
                $userAdmin = User::where('id', $by)->first();

                $newRecipients = [
                    'id' => $userAdmin->id,
                    'email' => $userAdmin->email,
                ];

                $replacements = [
                    '[[organisation_name]]' => $organisation->organisation_name,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[ORGANISATION_PATH_PROFILE]]' => config('speedi.system.portal_url') . '/organisation/profile/details',
                ];

                break;

            case 'ORGANISATION_CONFIRMATION_WITH_SUCCESS':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $to)->first();
                $newRecipients = [
                    'id' => $to,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[organisation_name]]' => $organisation->organisation_name,
                    '[[ORGANISATION_PATH_PROFILE]]' => config('speedi.system.portal_url') . '/organisation/profile/details',
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];

                break;
            case 'AFFILIATION_VERIFY':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $affiliation = Affiliation::where([
                    'id' => $to,
                    'current_employer' => true
                ])->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $affiliation->email,
                ];

                $validationHours = round((int)config('speedi.system.otp_affiliation_validity_minutes') / 60, 0);
                $replacements = [
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[AFFILIATION_VERIFICATION_PATH]]' => config('speedi.system.portal_url') . '/user/profile/affiliations?verify=' . $affiliation->verification_code,
                    '[[env(OTP_AFFILIATION_VALIDITY_HOURS)]]' => $validationHours,
                ];

                break;
            case 'AFFILIATION_EMAIL_VERIFY_CHASE':
                $template = EmailTemplate::where('identifier', $identifier)-> first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $input['email'],
                ];
                $replacements = [
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];
                break;
            case 'CUSTODIAN_SPONSORSHIP_REQUEST':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $dataCustodian = User::where('id', $by)->first();
                $userDelegate = User::where('id', $to)->first();
                $organisation = Organisation::where('id', $organisationId)->select(['organisation_name'])->first();
                $project = Project::where('id', $projectId)->select(['title'])->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $userDelegate->email,
                ];

                $replacements = [
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[data_custodian_name]]' => $dataCustodian-> first_name . ' ' . $dataCustodian->last_name,
                    '[[organisation_name]]' => $organisation->organisation_name,
                    '[[delegate_name]]' => $userDelegate-> first_name . ' ' . $userDelegate->last_name,
                    '[[project_name]]' => $project->title,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[SPONSOR_PROJECT_URL]]' => config('speedi.system.keycloak_redirect_uri') . str_replace("{id}", $projectId, config('speedi.system.sponsor_project_path'))
                ];

                PendingInvite::create([
                    'user_id' => $userDelegate->id,
                    'organisation_id' => $organisationId,
                    'project_id' => $projectId,
                    'invite_sent_at' => Carbon::now(),
                    'status' => PendingInvite::STATE_PENDING,
                    'type' => 'sponsorship_request'
                ]);

                break;
            case 'USER_WARNING_TRAINING_EXPIRE':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[TRAINING_EXPIRE_DAYS]]' => config('speedi.system.training_expire_days'),
                ];

                break;

            case 'USER_TRAINING_EXPIRED':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();
                $userTraining = User::where('id', $userId)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                ];

                break;

            case 'CUST_ORG_TRAINING_EXPIRED':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();
                $userTraining = User::where('id', $userId)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[training_user_name]]' => $userTraining-> first_name . ' ' . $userTraining->last_name,
                ];

                break;

            case 'ORG_SECURITY_COMPLIANCE_EXPIRED':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[security_compliance_name]]' => $typeName,
                    '[[security_compliance_code]]' => $typeCode,
                    '[[security_compliance_expiry_date]]' => $expiryDate,
                ];

                break;

            case 'CUST_SECURITY_COMPLIANCE_EXPIRED':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $user = User::where('id', $to)->first();
                $organisation = Organisation::where('id', $organisationId)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $user->email,
                ];

                $replacements = [
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[security_compliance_name]]' => $typeName,
                    '[[security_compliance_code]]' => $typeCode,
                    '[[security_compliance_expiry_date]]' => $expiryDate,
                    '[[organisation_name]]' => $organisation->organisation_name,
                ];

                break;

            case 'ORGANISATION_INVITE_BY_SUPERADMIN':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[registration.email]]' => urlencode($organisation->lead_applicant_email),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    // '[[digi_ident]]' => User::where('id', $unclaimedUserId)->first()->registry->digi_ident,
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[USER_NAME]]' => $userName,
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',
                ];

                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $unclaimedUserId,
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_sent_at' => Carbon::now(),
                        'invite_code' => $inviteCode,
                        'organisation_id' => $organisationId,
                        'type' => 'organisation_invite',
                    ]);
                }

                break;

            case 'ORGANISATION_INVITE_BY_CUSTODIAN':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $inviter = User::with('custodian_user.custodian')->where('id', $by)->firstOrFail();
                $custodian = $inviter->custodian_user->custodian
                    ?? throw (new ModelNotFoundException())->setModel(Custodian::class);

                $newRecipients = [
                    'id' => 0,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[registration.email]]' => urlencode($organisation->lead_applicant_email),
                    '[[inviter_name]]' => $inviter->first_name . ' ' . $inviter->last_name,
                    '[[custodian_name]]' => $custodian->name,
                    '[[inviter_name_urlencoded]]' => rawurlencode($inviter->first_name . ' ' . $inviter->last_name),
                    '[[organisation_name_urlencoded]]' => rawurlencode($organisation->organisation_name),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',
                ];

                break;

            case 'ORGANISATION_INVITE_BY_USER':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $inviter = User::where('id', $by)->firstOrFail();

                $newRecipients = [
                    'id' => 0,
                    'email' => $organisation->lead_applicant_email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[registration.email]]' => urlencode($organisation->lead_applicant_email),
                    '[[inviter_name]]' => $inviter->first_name . ' ' . $inviter->last_name,
                    '[[inviter_name_urlencoded]]' => rawurlencode($inviter->first_name . ' ' . $inviter->last_name),
                    '[[organisation_name_urlencoded]]' => rawurlencode($organisation->organisation_name),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',
                ];

                break;

            case 'DELEGATE_REMOVED_USER':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $delegate = User::where('id', $to)->first();
                $actor = User::where('id', $by)->first();

                $newRecipients = [
                    'id' => $delegate->id,
                    'email' => $delegate->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[delegate_first_name]]' => $delegate->first_name,
                    '[[actor_first_name]]' => $actor->first_name,
                    '[[actor_last_name]]' => $actor->last_name,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];

                break;

            case 'DELEGATE_REMOVED_ORGANISATION':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $recipient = User::where('id', $to)->first();
                $delegate = User::where('id', $for)->first();
                $actor = User::where('id', $by)->first();

                $newRecipients = [
                    'id' => $recipient->id,
                    'email' => $recipient->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[recipient_first_name]]' => $recipient->first_name,
                    '[[delegate_first_name]]' => $delegate->first_name,
                    '[[delegate_last_name]]' => $delegate->last_name,
                    '[[actor_first_name]]' => $actor->first_name,
                    '[[actor_last_name]]' => $actor->last_name,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];

                break;

            case 'SRO_INVITE':
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $invitee = User::where('id', $to)->first();
                $actor = User::where('id', $by)->first();

                $newRecipients = [
                    'id' => $invitee->id,
                    'email' => $invitee->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[recipient_first_name]]' => $invitee->first_name,
                    '[[actor_first_name]]' => $actor->first_name,
                    '[[actor_last_name]]' => $actor->last_name,
                    '[[inviteCode]]' => $inviteCode,
                    '[[registration.email]]' => urlencode($invitee->email),
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',
                ];

                // A resend passes inviteId and reuses the code already stored on that invite.
                if (!$inviteId) {
                    PendingInvite::create([
                        'user_id' => $invitee->id,
                        'organisation_id' => $organisation->id,
                        'invite_sent_at' => Carbon::now(),
                        'status' => PendingInvite::STATE_PENDING,
                        'invite_code' => $inviteCode,
                        'type' => 'sro_invite',
                    ]);
                }

                break;

            case 'SRO_REPLACED_USER':
            case 'SRO_APPOINTED_USER':
            case 'SRO_CLAIMED_USER':
            case 'SRO_APPOINTED_ORGANISATION':
                // Same placeholders; the identifier picks which SRO template is sent.
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $organisation = Organisation::where('id', $organisationId)->first();
                $recipient = User::where('id', $to)->first();
                $sro = User::where('id', $for)->first();
                $actor = User::where('id', $by)->first();

                $newRecipients = [
                    'id' => $recipient->id,
                    'email' => $recipient->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $organisation->organisation_name,
                    '[[recipient_first_name]]' => $recipient->first_name,
                    '[[sro_first_name]]' => $sro->first_name,
                    '[[sro_last_name]]' => $sro->last_name,
                    '[[actor_first_name]]' => $actor->first_name,
                    '[[actor_last_name]]' => $actor->last_name,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[SRO_TEMPLATE_DECLARATION_URL]]' => config('speedi.system.portal_url') . '/Registry_SRO_Declaration.pdf',

                ];

                break;

            case 'AFFILIATION_ENDING_SOON_USER':
            case 'AFFILIATION_ENDED_USER':
            case 'AFFILIATION_ENDED_ORGANISATION':
            case 'AFFILIATION_ENDED_CUSTODIAN':
            case 'AFFILIATION_ACCESS_REVOCATION_REMINDER':
            case 'PROJECT_USER_ADDED_CUSTODIAN':
                // Same placeholders; the identifier picks which affiliation template is sent.
                // `to` is the recipient, `for` the user whose affiliation is ending (or who joined a project).
                $template = EmailTemplate::where('identifier', $identifier)->first();
                $affiliation = Affiliation::with('organisation')->findOrFail($affiliationId);
                $recipient = User::where('id', $to)->first();
                $affiliatedUser = User::where('id', $for ?? $to)->first();
                $project = $projectId ? Project::where('id', $projectId)->first() : null;

                $newRecipients = [
                    'id' => $recipient->id,
                    'email' => $recipient->email,
                ];

                $replacements = [
                    '[[organisation.organisation_name]]' => $affiliation->organisation?->organisation_name,
                    '[[affiliation.end_date]]' => Carbon::parse($affiliation->to)->format('j F Y'),
                    '[[affiliation.end_date_recorded_at]]' => ($affiliation->end_date_recorded_at ?? Carbon::now())->format('j F Y'),
                    '[[recipient_first_name]]' => $recipient->first_name,
                    '[[user_first_name]]' => $affiliatedUser->first_name,
                    '[[user_last_name]]' => $affiliatedUser->last_name,
                    '[[project.title]]' => $project?->title,
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                ];

                break;
            case 'RESEARCHER_INVITE_CHASE':
                $template = EmailTemplate::where('identifier', $identifier)->first();

                $newRecipients = [
                    'id' => $to,
                    'email' => $input['email'],
                ];

                $replacements = [
                    '[[env(APP_NAME)]]' => config('speedi.system.app_name'),
                    '[[env(SUPPORT_EMAIL)]]' => config('speedi.system.support_email'),
                    '[[env(PORTAL_URL)]]' => config('speedi.system.portal_url'),
                    '[[env(PORTAL_PATH_INVITE)]]' => config('speedi.system.portal_path_invite'),
                    '[[env(REGISTRY_IMAGE_URL)]]' => config('speedi.system.registry_image_url'),
                    '[[registration.email]]' => urlencode($input['email']),
                ];
                break;
            default: // Unknown type.
                break;
        }
        // newRecipients needs to have 'id' and 'email'
        SendEmailJob::dispatch($newRecipients, $template, $replacements, $newRecipients['email']);
    }
}
