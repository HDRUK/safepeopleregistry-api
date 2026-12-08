<?php

namespace App\Traits\Notifications;

use App\Models\User;
use App\Models\Project;
use App\Models\Organisation;
use App\Models\CustodianUser;
use App\Models\ProjectHasUser;
use App\Traits\CommonFunctions;
use App\Models\ProjectHasCustodian;
use App\Models\CustodianHasProjectUser;
use App\Notifications\CustodianEndProject;
use App\Notifications\CustodianAddApprover;
use Illuminate\Support\Facades\Notification;
use App\Notifications\CustodianRemoveApprover;
use App\Models\CustodianHasProjectOrganisation;
use App\Notifications\CustodianUserStatusUpdate;
use App\Notifications\CustodianProjectStateUpdate;
use App\Notifications\CustodianAddSponsorToProject;
use App\Notifications\CustodianConfigurationUpdate;
use App\Notifications\CustodianCredentialsRotated;
use App\Models\Custodian;
use App\Notifications\CustodianProjectDetailsUpdate;
use App\Notifications\CustodianOrganisationStatusUpdate;
use App\Notifications\CustodianConfigurationManualChecksAdded;
use App\Notifications\CustodianConfigurationManualChecksUpdate;

trait NotificationCustodianManager
{
    use CommonFunctions;

    // custodian change project state
    // send notification to users & organisations & custodians
    public function notifyOnProjectStateChange($loggedInUserId, $projectId, $oldStatus, $newStatus): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();
        $project = Project::where('id', $projectId)->first();

        if (is_null($loggedInUser) || is_null($loggedInUser->custodian_user?->custodian_id) || is_null($project)) {
            return;
        }

        $custodianId = $loggedInUser->custodian_user->custodian_id;

        // users
        $userIds = CustodianHasProjectUser::query()
            ->where('custodian_id', $custodianId)
            ->with([
                'projectHasUser.registry.user:id,registry_id,first_name,last_name,email',
                'projectHasUser.project',
            ])
            ->whereHas('projectHasUser.project', function ($query) use ($project) {
                $query->where('id', $project->id);
            })
            ->get()->pluck('projectHasUser.registry.user.id')->filter()->unique()->values()->toArray();
        if ($userIds) {
            $users = User::query()
                ->whereIn('id', $userIds)
                ->get();
            Notification::send($users, new CustodianProjectStateUpdate($loggedInUser, $project, $oldStatus, $newStatus, 'user'));
        }

        // organisation
        $organisationIds = CustodianHasProjectOrganisation::query()
            ->where('custodian_id', $custodianId)
            ->with([
                'projectOrganisation',
            ])
            ->whereHas('projectOrganisation.project', function ($query) use ($project) {
                $query->where('id', $project->id);
            })
            ->get()->pluck('projectOrganisation.organisation_id')->filter()->unique()->values()->toArray();
        if ($organisationIds) {
            foreach ($organisationIds as $organisationId) {
                $userOrganisations = $this->getUsersFromOrganisationById($organisationId);
                Notification::send($userOrganisations, new CustodianProjectStateUpdate($loggedInUser, $project, $oldStatus, $newStatus, 'organisation'));
            }
        }

        // custodian
        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $custodianId)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianProjectStateUpdate($loggedInUser, $project, $oldStatus, $newStatus, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianProjectStateUpdate($loggedInUser, $project, $oldStatus, $newStatus, 'custodian'));
            }
        }

    }

    // custodian changes validation status of user
    // send notification to users & organisations & custodians
    public function notifyOnUserStateChange(int $loggedInUserId, int $custodianId, int $projectUserId, ?string $newState, ?string $oldState): void
    {
        $projectUser = ProjectHasUser::with([
            'project',
            'registry.user',
            'affiliation',
            'affiliation.organisation'
        ])->findOrFail($projectUserId);

        $project = $projectUser->project;
        $user = $projectUser->registry->user;
        $affiliation = $projectUser->affiliation;
        $organisation = $affiliation?->organisation;
        $userOrganisations = $this->getUsersFromOrganisationById($affiliation?->organisation_id);
        $userCurr = User::where('id', $loggedInUserId)->first();
        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $custodianId)
                ->pluck('id')
        )->get();

        $details = [
            'custodian_name' => $userCurr->first_name . ' ' . $userCurr->last_name,
            'user_name' => $user->first_name . ' ' . $user->last_name,
            'project_title' => $project->title,
            'organisation_name' => $organisation?->organisation_name,
            'old_state' => $oldState,
            'new_state' => $newState,
        ];

        // user
        Notification::send($user, new CustodianUserStatusUpdate($details, 'user'));

        // organisation
        Notification::send($userOrganisations, new CustodianUserStatusUpdate($details, 'organisation'));

        // custodians
        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianUserStatusUpdate($details, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianUserStatusUpdate($details, 'custodian'));
            }
        }
    }

    // custodian changes validation status of organisation
    // send notification to users & organisations & custodians
    public function notifyOnOrganisationStateChange(int $loggedInUserId, int $custodianId, int $projectOrganisationId, ?string $newState, ?string $oldState): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $custodianHasProjectOrganisation = CustodianHasProjectOrganisation::query()
            ->where([
                'project_has_organisation_id' => $projectOrganisationId,
                'custodian_id' => $custodianId,
            ])
            ->with([
                'projectOrganisation.organisation',
                'projectOrganisation.project'
            ])
            ->first();

        $project = $custodianHasProjectOrganisation->projectOrganisation->project;
        $organisation = $custodianHasProjectOrganisation->projectOrganisation->organisation;

        // user
        $userIds = CustodianHasProjectUser::query()
            ->where('custodian_id', $custodianId)
            ->with([
                'projectHasUser.registry.user:id,registry_id,first_name,last_name,email',
                'projectHasUser.project',
            ])
            ->whereHas('projectHasUser.project', function ($query) use ($project) {
                $query->where('id', $project->id);
            })
            ->get()->pluck('projectHasUser.registry.user.id')->filter()->unique()->values()->toArray();

        if ($userIds) {
            $users = User::query()
                ->whereIn('id', $userIds)
                ->get();
            Notification::send($users, new CustodianOrganisationStatusUpdate($loggedInUser, $project, $organisation, $oldState, $newState, 'user'));
        }

        // organisation
        $userOrganisations = $this->getUsersFromOrganisationById($organisation->id);
        Notification::send($userOrganisations, new CustodianOrganisationStatusUpdate($loggedInUser, $project, $organisation, $oldState, $newState, 'organisation'));

        // custodian
        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $custodianId)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianOrganisationStatusUpdate($loggedInUser, $project, $organisation, $oldState, $newState, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianOrganisationStatusUpdate($loggedInUser, $project, $organisation, $oldState, $newState, 'custodian'));
            }
        }
    }

    // custodian changes fields in a project
    // send notification to users & organisations & custodians
    public function notifyOnProjectDetailsChange($loggedInUserId, $project, $changes): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        // user
        $userIds = CustodianHasProjectUser::query()
            ->where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
            ->with([
                'projectHasUser.registry.user:id,registry_id,first_name,last_name,email',
                'projectHasUser.project',
            ])
            ->whereHas('projectHasUser.project', function ($query) use ($project) {
                $query->where('id', $project?->id);
            })
            ->get()->pluck('projectHasUser.registry.user.id')->filter()->unique()->values()->toArray();

        if ($userIds) {
            $users = User::query()
                ->whereIn('id', $userIds)
                ->get();
            Notification::send($users, new CustodianProjectDetailsUpdate($loggedInUser, $project, $changes, 'user'));
        }

        // organisation
        $organisationIds = CustodianHasProjectOrganisation::query()
            ->where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
            ->with([
                'projectOrganisation',
            ])
            ->whereHas('projectOrganisation.project', function ($query) use ($project) {
                $query->where('id', $project?->id);
            })
            ->get()->pluck('projectOrganisation.organisation_id')->filter()->unique()->values()->toArray();

        if ($organisationIds) {
            foreach ($organisationIds as $organisationId) {
                $userOrganisations = $this->getUsersFromOrganisationById($organisationId);
                Notification::send($userOrganisations, new CustodianProjectDetailsUpdate($loggedInUser, $project, $changes, 'organisation'));
            }
        }

        // custodian
        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianProjectDetailsUpdate($loggedInUser, $project, $changes, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianProjectDetailsUpdate($loggedInUser, $project, $changes, 'custodian'));
            }
        }
    }

    // custodian adds approver
    // send notification to custodians
    public function notifyOnAddedApprover($loggedInUserId, $approver): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianAddApprover($loggedInUser, $approver, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianAddApprover($loggedInUser, $approver, 'custodian'));
            }
        }
    }

    // Custodian remove approver
    // send notification to custodians
    public function notifyOnRemovedApprover($loggedInUserId, $approver): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->whereNot('id', $approver->id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianRemoveApprover($loggedInUser, $approver, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianRemoveApprover($loggedInUser, $approver, 'custodian'));
            }
        }
    }

    // Project end date is reached
    // send notification to users & organisations & custodians
    public function notifyOnProjectEndDate($project): void
    {
        // user
        $userIds = CustodianHasProjectUser::query()
            ->with([
                'projectHasUser.registry.user:id,registry_id,first_name,last_name,email',
                'projectHasUser.project',
            ])
            ->whereHas('projectHasUser.project', function ($query) use ($project) {
                $query->where('id', $project->id);
            })
            ->get()
            ->pluck('projectHasUser.registry.user.id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();
        if (count($userIds)) {
            $users = User::whereIn('id', $userIds)->get();
            Notification::send($users, new CustodianEndProject($project, 'user'));
        }

        // organisation
        $organisationIds = CustodianHasProjectOrganisation::query()
            ->with([
                'projectOrganisation.organisation',
            ])
            ->whereHas('projectOrganisation.project', function ($query) use ($project) {
                $query->where('id', $project->id);
            })
            ->get()
            ->pluck('projectOrganisation.organisation.id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();
        foreach ($organisationIds as $organisationId) {
            $userOrganisations = $this->getUsersFromOrganisationById($organisationId);
            Notification::send($userOrganisations, new CustodianEndProject($project, 'organisation'));
        }

        // custodian
        $projectCustodianIds = ProjectHasCustodian::query()
            ->where('project_id', $project->id)
            ->get()
            ->pluck('custodian_id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();
        $userCustodians = User::where('user_group', 'CUSTODIANS')
            ->whereIn('custodian_user_id', function ($query) use ($projectCustodianIds) {
                $query->select('id')
                    ->from('custodian_users')
                    ->whereIn('custodian_id', $projectCustodianIds);
            })
            ->get();
        Notification::send($userCustodians, new CustodianEndProject($project, 'custodian'));
    }

    // Custodian updated the configuration
    // send notification to custodians
    public function notifyOnConfirationWasUpdated($loggedInUserId): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianConfigurationUpdate($loggedInUser, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianConfigurationUpdate($loggedInUser, 'custodian'));
            }
        }
    }

    // public function notifyOnCredentialsRotated(User $rotatedBy, Custodian $custodian): void
    // {
    //     $members = User::whereIn(
    //         'custodian_user_id',
    //         CustodianUser::where('custodian_id', $custodian->id)->pluck('id')
    //     )->get();

    //     foreach ($members as $member) {
    //         $for = (int) $member->id === (int) $rotatedBy->id ? 'current_custodian' : 'custodian';
    //         Notification::send($member, new CustodianCredentialsRotated($rotatedBy, $for));
    //     }
    // }

    // Custodian updated the manual checks configuration
    // send notification to custodians
    public function notifyOnConfirationManualChecksWasUpdated($loggedInUserId): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianConfigurationManualChecksUpdate($loggedInUser, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianConfigurationManualChecksUpdate($loggedInUser, 'custodian'));
            }
        }
    }

    // Custodian added a new manual checks in the configuration
    // send notification to custodians
    public function notifyOnConfigurationManualChecksWasAdded($loggedInUserId): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();

        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();

        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianConfigurationManualChecksAdded($loggedInUser, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianConfigurationManualChecksAdded($loggedInUser, 'custodian'));
            }
        }
    }

    // Custodian add soponsorship to the project
    // send notification to users & organisations & custodians
    public function notifyOnAddSponsorToProject($loggedInUserId, $projectId, $organisationId): void
    {
        $loggedInUser = User::where('id', $loggedInUserId)->first();
        $project = Project::where('id', $projectId)->first();
        $organisation = Organisation::where('id', $organisationId)->first();

        // user
        $userIds = CustodianHasProjectUser::query()
            ->with([
                'projectHasUser.registry.user:id,registry_id,first_name,last_name,email',
                'projectHasUser.project',
            ])
            ->whereHas('projectHasUser.project', function ($query) use ($projectId) {
                $query->where('id', $projectId);
            })
            ->get()
            ->pluck('projectHasUser.registry.user.id')
            ->filter()
            ->unique()
            ->values()
            ->toArray();
        if (count($userIds)) {
            $users = User::whereIn('id', $userIds)->get();
            Notification::send($users, new CustodianAddSponsorToProject($loggedInUser, $project, $organisation, 'user'));
        }

        // organisation
        $userOrganisations = $this->getUsersFromOrganisationById($organisationId);
        Notification::send($userOrganisations, new CustodianAddSponsorToProject($loggedInUser, $project, $organisation, 'organisation'));

        // custodian
        $userCustodians = User::whereIn(
            'custodian_user_id',
            CustodianUser::where('custodian_id', $loggedInUser?->custodian_user->custodian_id)
                ->pluck('id')
        )->get();
        foreach ($userCustodians as $userCustodian) {
            if ((int)$userCustodian->id === (int)$loggedInUserId) {
                Notification::send($userCustodian, new CustodianAddSponsorToProject($loggedInUser, $project, $organisation, 'current_custodian'));
            } else {
                Notification::send($userCustodian, new CustodianAddSponsorToProject($loggedInUser, $project, $organisation, 'custodian'));
            }
        }
    }


}
