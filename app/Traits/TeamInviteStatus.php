<?php

namespace App\Traits;

use App\Models\PendingInvite;
use Closure;
use Illuminate\Database\Eloquent\Builder;

trait TeamInviteStatus
{
    /**
     * Adds invite_status and status_changed_at from each member's team invite, or null if not
     * invited. $scopeToMember narrows pending_invites to the member's team invites.
     *
     * A completed invite wins over a newer pending one, because registering completes the
     * user's oldest invite (AuthController::acceptInvite). Then the newest invite wins.
     * status_changed_at is when the invite was accepted, else last sent, else created.
     */
    public function scopeWithTeamInviteStatus(Builder $query, Closure $scopeToMember): Builder
    {
        $memberInvite = PendingInvite::query();
        $scopeToMember($memberInvite);
        $memberInvite
            ->orderByRaw('CASE WHEN pending_invites.status = ? THEN 0 ELSE 1 END', [PendingInvite::STATE_COMPLETE])
            ->orderByDesc('pending_invites.id')
            ->limit(1);

        return $query
            ->addSelect([
                'invite_status' => (clone $memberInvite)->select('pending_invites.status'),
                'status_changed_at' => (clone $memberInvite)->selectRaw(
                    'COALESCE(pending_invites.invite_accepted_at, pending_invites.invite_sent_at, pending_invites.created_at)'
                ),
            ])
            ->withCasts(['status_changed_at' => 'datetime']);
    }
}
