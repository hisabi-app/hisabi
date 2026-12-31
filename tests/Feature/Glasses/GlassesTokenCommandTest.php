<?php

namespace Tests\Feature\Glasses;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class GlassesTokenCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_token_that_can_only_read_the_month(): void
    {
        $user = User::factory()->create();

        $this->assertEquals(0, Artisan::call('hisabi:glasses-token'));

        $token = $this->printedToken();
        $stored = PersonalAccessToken::findToken($token);

        $this->assertEquals('glasses', $stored->name);
        $this->assertTrue($stored->tokenable->is($user));
        $this->assertEquals(['glasses:read'], $stored->abilities);

        $this->withToken($token)->getJson('/api/v1/glasses')->assertOk();
    }

    public function test_a_new_token_replaces_the_old_one_with_the_same_name(): void
    {
        User::factory()->create();

        Artisan::call('hisabi:glasses-token', ['name' => 'reading-glasses']);
        $first = $this->printedToken();

        Artisan::call('hisabi:glasses-token', ['name' => 'reading-glasses']);
        $second = $this->printedToken();

        $this->assertNull(PersonalAccessToken::findToken($first));
        $this->assertNotNull(PersonalAccessToken::findToken($second));
        $this->assertEquals(1, PersonalAccessToken::count());
    }

    public function test_it_revokes_a_devices_token(): void
    {
        User::factory()->create();

        Artisan::call('hisabi:glasses-token');
        $token = $this->printedToken();

        Artisan::call('hisabi:glasses-token', ['--revoke' => true]);

        $this->assertNull(PersonalAccessToken::findToken($token));
        $this->assertEquals(0, PersonalAccessToken::count());
    }

    public function test_it_needs_a_user(): void
    {
        $this->assertEquals(1, Artisan::call('hisabi:glasses-token'));
        $this->assertEquals(0, PersonalAccessToken::count());
    }

    private function printedToken(): string
    {
        preg_match('/^\d+\|\S+$/m', Artisan::output(), $matches);

        $this->assertNotEmpty($matches, 'No token was printed');

        return $matches[0];
    }
}
