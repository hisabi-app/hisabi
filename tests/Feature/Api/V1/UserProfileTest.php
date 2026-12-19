<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_the_name_keeps_the_email_and_password(): void
    {
        $user = User::factory()->create(['name' => 'Old Name', 'email' => 'owner@example.com', 'password' => Hash::make('secret123')]);

        $this->actingAs($user)
            ->putJson('/api/v1/user/profile', ['name' => 'New Name'])
            ->assertOk();

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('owner@example.com', $user->email);
        $this->assertTrue(Hash::check('secret123', $user->password));
    }

    public function test_a_new_password_needs_the_current_one(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret123')]);

        $this->actingAs($user)
            ->putJson('/api/v1/user/profile', ['password' => 'newpass456', 'currentPassword' => 'wrong999'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['currentPassword']);

        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));

        $this->actingAs($user)
            ->putJson('/api/v1/user/profile', ['password' => 'newpass456', 'currentPassword' => 'secret123'])
            ->assertOk();

        $this->assertTrue(Hash::check('newpass456', $user->fresh()->password));
    }
}
