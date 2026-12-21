<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ApiNoteRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_create_and_list_own_notes(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/api-notes', ['title' => 'Catatan', 'note' => 'Isi catatan'])
            ->assertCreated();

        $this->getJson('/api/api-notes')
            ->assertOk()
            ->assertJsonCount(1, 'notes');
    }

    public function test_note_routes_without_controller_methods_are_not_registered(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/api-notes/1')->assertNotFound();
        $this->putJson('/api/api-notes/1', ['title' => 'Ubah'])->assertNotFound();
        $this->deleteJson('/api/api-notes/1')->assertNotFound();
    }
}
