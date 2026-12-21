<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserProfileAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_read_own_profile(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($employee);

        $this->getJson("/api/api-user/{$employee->id}")
            ->assertOk();
    }

    public function test_employee_cannot_read_another_profile(): void
    {
        $employee = User::factory()->create(['role' => 'employee']);
        $other = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($employee);

        $this->getJson("/api/api-user/{$other->id}")
            ->assertForbidden();
    }

    public function test_manager_cannot_read_another_profile(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $other = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($manager);

        $this->getJson("/api/api-user/{$other->id}")
            ->assertForbidden();
    }

    public function test_hr_cannot_read_another_profile(): void
    {
        $hr = User::factory()->create(['role' => 'hr']);
        $other = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($hr);

        $this->getJson("/api/api-user/{$other->id}")
            ->assertForbidden();
    }

    public function test_admin_can_read_any_profile(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'employee']);
        Sanctum::actingAs($admin);

        $this->getJson("/api/api-user/{$other->id}")
            ->assertOk();
    }
}
