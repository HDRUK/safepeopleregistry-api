<?php

namespace App\Policies;

use App\Enums\CustodianRole;
use App\Models\User;

/**
 * User declarations.
 *
 * - Configuration: any role in the Custodian may view it; only a CUSTODIAN_ADMIN may change it.
 *   Read-only always loses (docs/CONVENTIONS/write-routes.md).
 * - A User's declarations: only that User (or a platform admin) may view them.
 * - Signing: only the User themselves. Admins are deliberately not let through, as a signature
 *   must come from the person it names.
 */
class CustodianDeclarationPolicy
{
    public function before(User $user, string $ability): bool|null
    {
        if ($ability !== 'sign' && $user->isAdmin()) {
            return true;
        }

        return null;
    }

    public function viewByCustodian(User $user, int $custodianId): bool
    {
        return $this->belongsToCustodian($user, $custodianId) && $user->custodian_user?->hasAnyRole() === true;
    }

    public function updateByCustodian(User $user, int $custodianId): bool
    {
        if ($user->custodian_user?->isReadOnly() === true) {
            return false;
        }

        return $this->belongsToCustodian($user, $custodianId)
            && $user->custodian_user?->hasPermission(CustodianRole::Admin) === true;
    }

    public function viewForRegistry(User $user, int $registryId): bool
    {
        return $this->ownsRegistry($user, $registryId);
    }

    public function sign(User $user, int $registryId): bool
    {
        return $user->user_group === User::GROUP_USERS && $this->ownsRegistry($user, $registryId);
    }

    private function ownsRegistry(User $user, int $registryId): bool
    {
        return $user->registry_id !== null && (int) $user->registry_id === $registryId;
    }

    private function belongsToCustodian(User $user, int $custodianId): bool
    {
        return optional($user->custodian_user)->custodian_id === $custodianId;
    }
}
