<?php

namespace App\Console\Commands;

use App\Models\PendingInvite;
use App\Traits\Notifications\NotificationUserManager;
use Carbon\Carbon;
use Illuminate\Console\Command;
use TriggerEmail;

class CheckingOutstandingUserInvites extends Command
{
    use NotificationUserManager;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:checking-outstanding-user-invites';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scheduler command to notify users that they have been invited to the safe people registry and they should create an account';

    public function handle()
    {
        $this->sendUserInviteReminder();
    }

    private function sendUserInviteReminder()
    {
        $users = PendingInvite::with('user')
            ->where([
                'status' => PendingInvite::STATE_PENDING,
                'invite_accepted_at' => null,
                // Checks to see if the invite is more than a month old, if so, exclude it.
                ['invite_sent_at', '>=', Carbon::now()->subMonth()],
            ])
            ->whereIn(
                'type', ['organisation_user_invite','custodian_user_invite'])
            ->get()
            ->pluck('user')
            ->filter()
            ->unique('id')
            ->values();

        foreach ($users as $user) {
            $email = [
                'type' => 'RESEARCHER_INVITE_CHASE',
                'to' => $user->id,
                'email' => $user->email,
                'identifier' => 'researcher_invite_chase',
            ];
            TriggerEmail::spawnEmail($email);
        }
    }
}
