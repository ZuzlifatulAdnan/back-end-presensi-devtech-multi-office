<?php

namespace Tests\Feature;

use App\Filament\Resources\Attendances\Pages\ListAttendances;
use App\Filament\Resources\Leaves\Pages\ListLeaves;
use App\Models\Attendance;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\PrivateMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class PrivateMediaAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_photo_is_served_through_a_signed_url(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::disk(PrivateMedia::DISK)->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        $attendance = Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);

        $url = $attendance->photoInUrl();

        $this->assertStringContainsString('/media/attendances/'.$attendance->id.'/in', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('/storage/', $url);
        $this->get($url)->assertOk();
    }

    public function test_attendance_photo_without_signature_is_forbidden(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::disk(PrivateMedia::DISK)->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        $attendance = Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);

        $this->get('/media/attendances/'.$attendance->id.'/in')->assertForbidden();
    }

    public function test_expired_attendance_photo_url_is_forbidden(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::disk(PrivateMedia::DISK)->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        $attendance = Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);
        $expiredUrl = URL::temporarySignedRoute(
            'media.attendance-photo',
            now()->subMinute(),
            ['attendance' => $attendance->id, 'slot' => 'in']
        );

        $this->get($expiredUrl)->assertForbidden();
    }

    public function test_signed_attendance_photo_url_returns_not_found_when_file_is_missing(): void
    {
        Storage::fake(PrivateMedia::DISK);
        $attendance = Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/missing.jpg',
        ]);

        $this->get($attendance->photoInUrl())->assertNotFound();
    }

    public function test_leave_attachment_is_served_through_a_signed_url(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::disk(PrivateMedia::DISK)->put('leave-attachments/2026/01/1-surat.pdf', 'surat-dokter');
        $leave = $this->createLeaveWithAttachment('leave-attachments/2026/01/1-surat.pdf');

        $url = $leave->attachmentUrl();

        $this->assertStringContainsString('/media/leaves/'.$leave->id.'/attachment', $url);
        $this->assertStringNotContainsString('/storage/', $url);
        $this->get($url)->assertOk();
        $this->get('/media/leaves/'.$leave->id.'/attachment')->assertForbidden();
    }

    public function test_leave_attachment_upload_is_stored_on_the_private_disk(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::fake('public');
        $employee = User::factory()->create(['role' => 'employee']);
        $leaveType = LeaveType::create(['name' => 'Cuti Sakit', 'quota_days' => 12, 'is_paid' => true]);
        $startDate = Carbon::now()->addWeeks(2)->startOfWeek();
        Sanctum::actingAs($employee);

        $this->post('/api/leaves', [
            'leave_type_id' => $leaveType->id,
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->toDateString(),
            'reason' => 'Sakit demam, lampiran surat dokter.',
            'attachment' => UploadedFile::fake()->image('surat-dokter.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $storedPath = Leave::query()->latest('id')->value('attachment_url');

        $this->assertStringStartsWith('leave-attachments/', $storedPath);
        Storage::disk(PrivateMedia::DISK)->assertExists($storedPath);
        Storage::disk('public')->assertMissing($storedPath);
    }

    public function test_media_privatize_command_moves_public_files_to_the_private_disk(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::fake('public');
        Storage::disk('public')->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        Storage::disk('public')->put('leave-attachments/2026/01/1-surat.pdf', 'surat-dokter');
        Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);
        $this->createLeaveWithAttachment('leave-attachments/2026/01/1-surat.pdf');

        $this->artisan('media:privatize')->assertSuccessful();

        Storage::disk(PrivateMedia::DISK)->assertExists('attendances/2026/01/1-in-proof.jpg');
        Storage::disk(PrivateMedia::DISK)->assertExists('leave-attachments/2026/01/1-surat.pdf');
        Storage::disk('public')->assertMissing('attendances/2026/01/1-in-proof.jpg');
        Storage::disk('public')->assertMissing('leave-attachments/2026/01/1-surat.pdf');
    }

    public function test_media_privatize_dry_run_keeps_public_files_in_place(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::fake('public');
        Storage::disk('public')->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);

        $this->artisan('media:privatize', ['--dry-run' => true])->assertSuccessful();

        Storage::disk('public')->assertExists('attendances/2026/01/1-in-proof.jpg');
        Storage::disk(PrivateMedia::DISK)->assertMissing('attendances/2026/01/1-in-proof.jpg');
    }

    public function test_admin_panel_lists_link_private_media_through_signed_urls(): void
    {
        Storage::fake(PrivateMedia::DISK);
        Storage::disk(PrivateMedia::DISK)->put('attendances/2026/01/1-in-proof.jpg', 'proof-image-bytes');
        Storage::disk(PrivateMedia::DISK)->put('leave-attachments/2026/01/1-surat.pdf', 'surat-dokter');
        $admin = User::factory()->create(['role' => 'admin']);
        $attendance = Attendance::factory()->create([
            'user_id' => User::factory()->create()->id,
            'photo_in' => 'attendances/2026/01/1-in-proof.jpg',
        ]);
        $leave = $this->createLeaveWithAttachment('leave-attachments/2026/01/1-surat.pdf');
        $this->actingAs($admin);
        $this->freezeTime();

        Livewire::test(ListAttendances::class)
            ->assertCanSeeTableRecords([$attendance])
            ->assertTableColumnStateSet('photo_in', $attendance->photoInUrl(), $attendance);

        Livewire::test(ListLeaves::class)
            ->assertCanSeeTableRecords([$leave])
            ->assertSee('/media/leaves/'.$leave->id.'/attachment');
    }

    private function createLeaveWithAttachment(string $path): Leave
    {
        $leaveType = LeaveType::create(['name' => 'Cuti Sakit', 'quota_days' => 12, 'is_paid' => true]);
        $startDate = Carbon::now()->addWeeks(2)->startOfWeek();

        return Leave::create([
            'employee_id' => User::factory()->create()->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->toDateString(),
            'total_days' => 1,
            'reason' => 'Sakit demam',
            'status' => Leave::STATUS_PENDING,
            'attachment_url' => $path,
            'attachment_name' => 'surat-dokter.pdf',
            'attachment_mime' => 'application/pdf',
            'attachment_size' => 12,
        ]);
    }
}
