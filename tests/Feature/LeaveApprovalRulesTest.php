<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveApprovalRulesTest extends TestCase
{
    use RefreshDatabase;

    private function createPendingLeave(User $employee): Leave
    {
        $leaveType = LeaveType::create([
            'name' => 'Cuti Tahunan',
            'quota_days' => 12,
            'is_paid' => true,
        ]);

        $startDate = Carbon::now()->addDays(7);

        LeaveBalance::firstOrCreate(
            [
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'year' => $startDate->year,
            ],
            [
                'quota_days' => 12,
                'used_days' => 0,
                'remaining_days' => 12,
                'carry_over_days' => 0,
                'last_updated' => now(),
            ]
        );

        return Leave::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->copy()->addDay()->toDateString(),
            'total_days' => 2,
            'reason' => 'Keperluan keluarga',
            'status' => Leave::STATUS_PENDING,
        ]);
    }

    public function test_approver_cannot_approve_own_leave(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $leave = $this->createPendingLeave($manager);
        Sanctum::actingAs($manager);

        $this->postJson("/api/leaves/{$leave->id}/approve")
            ->assertForbidden()
            ->assertJsonPath('message', 'Anda tidak dapat menyetujui pengajuan milik sendiri.');

        $this->assertSame(Leave::STATUS_PENDING, $leave->fresh()->status);
    }

    public function test_approver_cannot_reject_own_leave(): void
    {
        $hr = User::factory()->create(['role' => 'hr']);
        $leave = $this->createPendingLeave($hr);
        Sanctum::actingAs($hr);

        $this->postJson("/api/leaves/{$leave->id}/reject", ['notes' => 'Tidak disetujui'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Anda tidak dapat menolak pengajuan milik sendiri.');

        $this->assertSame(Leave::STATUS_PENDING, $leave->fresh()->status);
    }

    public function test_approver_can_approve_leave_of_another_employee(): void
    {
        $approver = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create(['role' => 'employee']);
        $leave = $this->createPendingLeave($employee);
        Sanctum::actingAs($approver);

        $this->postJson("/api/leaves/{$leave->id}/approve")
            ->assertOk();

        $this->assertSame(Leave::STATUS_APPROVED, $leave->fresh()->status);
    }
}
