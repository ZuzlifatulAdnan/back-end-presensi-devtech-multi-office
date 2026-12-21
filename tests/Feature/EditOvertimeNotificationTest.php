<?php

namespace Tests\Feature;

use App\Filament\Resources\Overtimes\Pages\EditOvertime;
use App\Models\Overtime;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class EditOvertimeNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function createPendingOvertime(?string $fcmToken): Overtime
    {
        $employee = User::factory()->create();
        $employee->forceFill(['fcm_token' => $fcmToken])->save();

        return Overtime::create([
            'user_id' => $employee->id,
            'date' => now('Asia/Jakarta')->toDateString(),
            'start_time' => '17:00',
            'end_time' => '19:00',
            'reason' => 'Menyelesaikan laporan',
            'status' => 'pending',
        ]);
    }

    public function test_approving_overtime_sends_fcm_notification_to_employee_device(): void
    {
        $overtime = $this->createPendingOvertime('device-token-123');

        $this->mock(Messaging::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->with(Mockery::type(CloudMessage::class))
                ->andReturn([]);
        });

        Livewire::test(EditOvertime::class, ['record' => $overtime->getRouteKey()])
            ->fillForm(['status' => 'approved'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('approved', $overtime->fresh()->status);
    }

    public function test_approving_overtime_without_fcm_token_skips_push_and_still_saves(): void
    {
        $overtime = $this->createPendingOvertime(null);

        $this->mock(Messaging::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('send');
        });

        Livewire::test(EditOvertime::class, ['record' => $overtime->getRouteKey()])
            ->fillForm(['status' => 'approved'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('approved', $overtime->fresh()->status);
    }

    public function test_failed_push_does_not_block_approval(): void
    {
        $overtime = $this->createPendingOvertime('device-token-123');

        $this->mock(Messaging::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->andThrow(new RuntimeException('FCM tidak tersedia'));
        });

        Livewire::test(EditOvertime::class, ['record' => $overtime->getRouteKey()])
            ->fillForm(['status' => 'approved'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame('approved', $overtime->fresh()->status);
    }
}
