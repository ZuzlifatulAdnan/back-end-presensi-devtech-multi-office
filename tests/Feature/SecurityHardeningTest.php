<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\UserResource;
use App\Models\Overtime;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_endpoint_is_disabled(): void
    {
        $this->post('/register', [
            'name' => 'Orang Asing',
            'email' => 'orang.asing@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'orang.asing@example.com']);
    }

    public function test_panel_registration_page_is_disabled(): void
    {
        $this->get('/admin/register')->assertNotFound();
    }

    public function test_manager_cannot_create_edit_or_delete_users(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($manager);

        $this->assertFalse(UserResource::canCreate());
        $this->assertFalse(UserResource::canEdit($employee));
        $this->assertFalse(UserResource::canDelete($employee));
        $this->assertFalse(UserResource::canDeleteAny());
    }

    public function test_admin_can_create_edit_and_delete_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'employee']);
        $this->actingAs($admin);

        $this->assertTrue(UserResource::canCreate());
        $this->assertTrue(UserResource::canEdit($employee));
        $this->assertTrue(UserResource::canDelete($employee));
        $this->assertTrue(UserResource::canDeleteAny());
    }

    public function test_profile_image_filename_is_not_predictable(): void
    {
        Storage::fake('public');
        $employee = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($employee);

        $this->post('/api/api-user/edit', [
            'image' => UploadedFile::fake()->image('avatar.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $storedPath = $employee->fresh()->image_url;

        $this->assertNotNull($storedPath);
        $this->assertDoesNotMatchRegularExpression('#^images/users/\d+-\d{14}\.#', $storedPath);
        Storage::disk('public')->assertExists($storedPath);
    }

    public function test_fcm_token_is_not_returned_in_profile_payload(): void
    {
        $employee = User::factory()->create([
            'role' => 'employee',
            'fcm_token' => 'secret-device-token',
        ]);
        Sanctum::actingAs($employee);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonMissingPath('user.fcm_token')
            ->assertJsonMissingPath('data.user.fcm_token');
    }

    public function test_database_seeder_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(\RuntimeException::class);

        (new \Database\Seeders\DatabaseSeeder)->run();
    }

    public function test_end_overtime_rejects_oversized_reason(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $overtime = Overtime::create([
            'user_id' => $employee->id,
            'date' => now('Asia/Jakarta')->toDateString(),
            'start_time' => '17:00',
            'end_time' => null,
            'reason' => 'Menyelesaikan laporan',
            'status' => 'pending',
        ]);
        Sanctum::actingAs($employee);

        $this->postJson('/api/end-overtime', [
            'id' => $overtime->id,
            'reason' => str_repeat('a', 256),
        ])->assertUnprocessable();

        $this->assertNull($overtime->fresh()->end_time);
    }
}
