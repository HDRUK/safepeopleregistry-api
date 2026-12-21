<?php

namespace App\Console\Commands;

use App\Models\Affiliation;
use App\Traits\Notifications\NotificationUserManager;
use TriggerEmail;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CheckingOutstandingAffiliationInformation extends Command
{
    use NotificationUserManager;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:checking-outstanding-affiliation-information';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scheduler command to notify users that have not validated their affiliation email address and to notify users that they need to login and submit a new affiliation';

    /**
     * Execute the console command. Each check only picks up what it has not already done, so
     * running it more than once a day, or after a missed day, is safe.
     */
    public function handle()
    {
        $this->sendAffiliationReminders();
    }

    private function sendAffiliationReminders()
    {
        $users = Affiliation::with('registry.user')
            ->where([
                'is_verified' => false,
                'current_employer' => true,
                // Checks to see if the affiliation is more than a month old, if so, exclude it. 
                ['created_at', '>=', Carbon::now()->subMonth()],
            ])
            ->whereNull('left_at')
            ->get()
            ->pluck('registry.user')
            ->filter()
            ->values();

        // Todo: Write tests that cover this behaviour
        // Todo: Setup method for updating the date of the last reminder
        // Todo: Setup runtime for this.

        foreach ($users as $user) {
            $email = [
                'type' => 'AFFILIATION_EMAIL_VERIFY_CHASE',
                'to' => $user->id,
                'email' => $user->email,
                'identifier' => 'affiliation_user_professional_email_confirm_chase',
            ];
            TriggerEmail::spawnEmail($email);
        }

    }
}
