<?php

namespace App\Notifications\User;

use App\Models\UserDeclarationSignature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells a User their signed User declaration is about to expire ('warning') or has expired ('expired').
 */
class UserDeclarationExpiry extends Notification implements ShouldQueue
{
    use Queueable;

    public const FOR_WARNING = 'warning';
    public const FOR_EXPIRED = 'expired';

    public function __construct(public readonly UserDeclarationSignature $signature, public readonly string $for)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'message' => $this->message(),
            'action_url' => config('speedi.system.portal_url') . '/en/user/profile/user-declarations',
            'details' => [
                'signature_id' => $this->signature->id,
                'custodian_id' => $this->signature->custodian_id,
                'expires_at' => $this->signature->expires_at?->toJSON(),
            ],
            'time' => now(),
        ];
    }

    private function message(): string
    {
        $custodian = $this->signature->custodian->name;
        $date = $this->signature->expires_at?->format('j F Y');

        return $this->for === self::FOR_EXPIRED
            ? "Your User declaration for {$custodian} expired on {$date}. Sign it again to keep access to their projects."
            : "Your User declaration for {$custodian} expires on {$date}. Sign it again before then to keep access to their projects.";
    }
}
