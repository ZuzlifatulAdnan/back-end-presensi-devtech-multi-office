<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_created_within_expiration_window_is_accepted(): void
    {
        $plainTextToken = User::factory()->create()->createToken('test-device')->plainTextToken;

        $this->withToken($plainTextToken)
            ->getJson('/api/me')
            ->assertOk();
    }

    public function test_token_older_than_expiration_window_is_rejected(): void
    {
        $newAccessToken = User::factory()->create()->createToken('test-device');
        $newAccessToken->accessToken->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->withToken($newAccessToken->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_logout_deletes_the_current_token(): void
    {
        $plainTextToken = User::factory()->create()->createToken('test-device')->plainTextToken;

        $this->withToken($plainTextToken)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
