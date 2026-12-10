<?php

namespace App\Services\DataAccessModule;

use App\Enums\CustodianRole;
use App\Models\Custodian;
use App\Models\CustodianUserHasPermission;
use App\Models\User;

/**
 * What a custodian user may do with data access requests in the Data Access
 * Module, from their SPR permissions (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md).
 * SPR is the authority: the DAM enforces what is granted here.
 *
 * - Every custodian user reviews: sees the custodian's requests, comments and
 *   messages applicants.
 * - CUSTODIAN_APPROVER also decides and assigns reviewers.
 * - CUSTODIAN_ADMIN also sets up the custodian's form and notifications.
 *
 * Nobody gets what all SPR custodians share in the DAM tenant: changing the
 * question bank, email templates, theme or webhooks.
 */
class CustodianAccess
{
    public const REVIEW = [
        'data-access-applications.provider.read',
        'data-access-applications.review.read',
        'data-access-applications.review.create',
        'data-access-applications.review.update',
    ];

    public const DECIDE = [
        'data-access-applications.provider.update',
        'workflow.assign',
    ];

    public const SET_UP = [
        'data-access-template.read',
        'data-access-template.create',
        'data-access-template.update',
        'data-access-template.delete',
        'notifications.update',
        'question-bank.read',
    ];

    private function __construct(
        public readonly Custodian $custodian,
        public readonly bool $approver,
        public readonly bool $admin,
    ) {
    }

    /** The user's access, or null if they aren't a custodian user. */
    public static function for(User $user): ?self
    {
        $custodianUser = $user->custodian_user_id ? $user->custodian_user()->with('custodian')->first() : null;
        if (!$custodianUser?->custodian) {
            return null;
        }

        $granted = CustodianUserHasPermission::where('custodian_user_id', $custodianUser->id)
            ->with('permission')
            ->get()
            ->pluck('permission.name')
            ->all();

        return new self(
            $custodianUser->custodian,
            in_array(CustodianRole::Approver->value, $granted, true),
            in_array(CustodianRole::Admin->value, $granted, true),
        );
    }

    public function teamId(): string
    {
        return (string) $this->custodian->id;
    }

    /**
     * The DAM session's role_perms: the custodian's team permissions, and
     * (for set-up) reading the shared question bank, which isn't team-scoped.
     *
     * @return array{summary: array{roles: array<int, string>, perms: array<int, string>}, teams: array<string, array{roles: array<int, string>, perms: array<int, string>}>}
     */
    public function rolePerms(): array
    {
        $perms = [
            ...self::REVIEW,
            ...($this->approver || $this->admin ? self::DECIDE : []),
            ...($this->admin ? self::SET_UP : []),
        ];

        return [
            'summary' => ['roles' => [], 'perms' => $this->admin ? ['question-bank.read'] : []],
            'teams' => [$this->teamId() => ['roles' => [], 'perms' => $perms]],
        ];
    }
}
