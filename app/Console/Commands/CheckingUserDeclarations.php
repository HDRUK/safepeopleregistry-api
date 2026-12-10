<?php

namespace App\Console\Commands;

use App\Models\UserDeclarationSignature;
use App\Notifications\User\UserDeclarationExpiry;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * Warns Users before their User declaration expires and tells them once it has.
 * Each notice is sent once per signature; signatures replaced by a newer one are skipped.
 * Triggered by the scheduler route GET /checking_user_declarations.
 */
class CheckingUserDeclarations extends Command
{
    protected $signature = 'app:checking-user-declarations';

    protected $description = 'Scheduler command to warn Users about expiring User declarations';

    public function handle(): int
    {
        if (! Feature::active('UserDeclarationsEnabled')) {
            $this->info('UserDeclarationsEnabled is off; nothing to do.');

            return Command::SUCCESS;
        }

        try {
            $now = Carbon::now();
            $warnBefore = $now->copy()->addDays((int) config('speedi.system.declaration_expire_days', 30));

            $this->notify(
                UserDeclarationSignature::whereNull('expiry_warning_sent_at')
                    ->whereNull('expired_notified_at')
                    ->where('expires_at', '>', $now)
                    ->where('expires_at', '<=', $warnBefore),
                UserDeclarationExpiry::FOR_WARNING,
                'expiry_warning_sent_at',
            );

            $this->notify(
                UserDeclarationSignature::whereNull('expired_notified_at')->where('expires_at', '<=', $now),
                UserDeclarationExpiry::FOR_EXPIRED,
                'expired_notified_at',
            );

            return Command::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Command checking user declarations', ['message' => $e->getMessage()]);
            $this->error('An error occurred: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }

    private function notify($query, string $for, string $sentColumn): void
    {
        $query->latestPerCustodian()
            ->with(['user', 'custodian:id,name'])
            ->chunkById(200, function ($signatures) use ($for, $sentColumn) {
                foreach ($signatures as $signature) {
                    if ($signature->user) {
                        $signature->user->notify(new UserDeclarationExpiry($signature, $for));
                    }
                    $signature->{$sentColumn} = Carbon::now();
                    $signature->save();
                    $this->info("user declaration {$for} for signature {$signature->id} :: done");
                }
            });
    }
}
