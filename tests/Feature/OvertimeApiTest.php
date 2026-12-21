<?php

namespace Tests\Feature;

use App\Models\Overtime;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OvertimeApiTest extends TestCase
{
    use RefreshDatabase;

    private function createOvertime(User $user, array $attributes = []): Overtime
    {
        return Overtime::create(array_merge([
            'user_id' => $user->id,
            'date' => now('Asia/Jakarta')->toDateString(),
            'start_time' => '17:00',
            'end_time' => '19:00',
            'reason' => 'Menyelesaikan laporan',
            'status' => 'pending',
        ], $attributes));
    }

    public function test_status_reports_completed_pending_overtime_as_awaiting_approval(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['status' => 'pending']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtime-status')
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('message', 'Lembur telah selesai, menunggu persetujuan');
    }

    public function test_status_reports_approved_overtime_as_approved(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['status' => 'approved']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtime-status')
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('message', 'Lembur telah disetujui');
    }

    public function test_status_reports_rejected_overtime_as_rejected(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['status' => 'rejected']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtime-status')
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('message', 'Lembur ditolak');
    }

    public function test_index_rejects_month_that_does_not_exist(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/overtimes?month=2024-13')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Format bulan tidak valid. Gunakan YYYY-MM.');
    }

    public function test_index_filters_by_month(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['date' => '2026-05-10']);
        $this->createOvertime($user, ['date' => '2026-06-02']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtimes?month=2026-05')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date', '2026-05-10');
    }

    public function test_index_returns_every_record_without_pagination_by_default(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['date' => '2026-05-10']);
        $this->createOvertime($user, ['date' => '2026-05-11']);
        $this->createOvertime($user, ['date' => '2026-05-12']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtimes')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissingPath('meta');
    }

    public function test_index_paginates_when_page_is_requested(): void
    {
        $user = User::factory()->create();
        $this->createOvertime($user, ['date' => '2026-05-10']);
        $this->createOvertime($user, ['date' => '2026-05-11']);
        $this->createOvertime($user, ['date' => '2026-05-12']);
        Sanctum::actingAs($user);

        $this->getJson('/api/overtimes?page=1&per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
    }
}
