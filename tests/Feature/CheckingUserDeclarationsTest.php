<?php

namespace Tests\Feature;

use App\Models\CustodianUser;
use App\Models\UserDeclarationSignature;
use App\Notifications\User\UserDeclarationExpiry;
use App\Services\Declarations\UserDeclarationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Tests\TestCase;
use Tests\Traits\CustodianActors;
use Tests\Traits\DeclarationFixtures;

class CheckingUserDeclarationsTest extends TestCase
{
    use CustodianActors;
    use DeclarationFixtures;

    private int $custodianId;

    public function setUp(): void
    {
        parent::setUp();
        Feature::activate('UserDeclarationsEnabled');
        $this->withUsers(true);
        $this->custodianId = CustodianUser::find($this->custodian_admin->custodian_user_id)->custodian_id;
        Storage::fake($this->scannedDisk());
        Notification::fake();
        config(['speedi.system.declaration_expire_days' => 30]);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function signAt(string $when, ?int $validityMonths = 12, ?int $custodianId = null): UserDeclarationSignature
    {
        Carbon::setTestNow($when);
        $declaration = $this->configureDeclaration($custodianId ?? $this->custodianId, ['validity_months' => $validityMonths]);

        return app(UserDeclarationService::class)->signTyped(
            $this->user,
            $declaration->fresh('currentVersion'),
            $this->fullName($this->user),
            '192.0.2.1',
            'Example/1.0',
        );
    }

    private function run_command(string $now): void
    {
        Carbon::setTestNow($now);
        $this->artisan('app:checking-user-declarations')->assertExitCode(0);
    }

    private function sentFor(string $for): int
    {
        return Notification::sent($this->user, UserDeclarationExpiry::class)
            ->filter(fn (UserDeclarationExpiry $n) => $n->for === $for)
            ->count();
    }

    public function test_nothing_is_sent_while_the_flag_is_off(): void
    {
        $this->signAt('2026-01-01 09:00:00');
        Feature::deactivate('UserDeclarationsEnabled');

        $this->run_command('2027-01-02 09:00:00');

        Notification::assertNothingSent();
        $this->assertNull(UserDeclarationSignature::first()->expired_notified_at);
    }

    public function test_a_signature_outside_the_warning_window_is_left_alone(): void
    {
        $this->signAt('2026-01-01 09:00:00');

        $this->run_command('2026-11-30 09:00:00');

        Notification::assertNothingSent();
    }

    public function test_a_warning_is_sent_once_inside_the_window(): void
    {
        $this->signAt('2026-01-01 09:00:00');

        $this->run_command('2026-12-05 09:00:00');
        $this->run_command('2026-12-06 09:00:00');

        $this->assertSame(1, $this->sentFor('warning'));
        $this->assertNotNull(UserDeclarationSignature::first()->expiry_warning_sent_at);
    }

    public function test_an_expiry_notice_is_sent_once_after_expiry(): void
    {
        $this->signAt('2026-01-01 09:00:00');

        $this->run_command('2027-01-02 09:00:00');
        $this->run_command('2027-01-03 09:00:00');

        $this->assertSame(1, $this->sentFor('expired'));
    }

    public function test_a_signature_replaced_by_a_newer_one_is_skipped(): void
    {
        $this->signAt('2026-01-01 09:00:00');
        $this->signAt('2026-06-01 09:00:00');

        $this->run_command('2026-12-05 09:00:00');

        Notification::assertNothingSent();
    }

    public function test_an_indefinite_signature_is_never_reported(): void
    {
        $this->signAt('2020-01-01 09:00:00', null);

        $this->run_command('2030-01-01 09:00:00');

        Notification::assertNothingSent();
    }

    public function test_seals_stay_valid_after_reminder_timestamps_are_recorded(): void
    {
        $this->signAt('2026-01-01 09:00:00');

        $this->run_command('2026-12-05 09:00:00');

        $this->assertTrue(UserDeclarationSignature::first()->hasValidSeal());
    }
}
