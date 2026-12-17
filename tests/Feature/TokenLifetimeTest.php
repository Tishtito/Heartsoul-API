<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class TokenLifetimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoSeeder::class);
    }

    private function login(): string
    {
        return $this->postJson('/api/auth/login', ['login' => 'teacher@example.com', 'password' => 'Password@123', 'app' => 'portal'])
            ->assertOk()->assertJsonStructure(['token', 'expires_at'])->json('token');
    }

    /** Each request must re-authenticate from its own bearer token, as separate HTTP requests would. */
    private function me(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/auth/me', ['Authorization' => "Bearer {$token}"]);
    }

    public function test_sign_in_token_expires_30_days_after_login(): void
    {
        $token = $this->login();

        $expiresAt = PersonalAccessToken::findToken($token)->expires_at;
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $expiresAt->timestamp, 5);

        $this->travel(29)->days();
        $this->me($token)->assertOk();

        $this->travel(2)->days();
        $this->me($token)->assertUnauthorized();
    }

    public function test_changing_password_signs_out_other_devices_only(): void
    {
        $phone = $this->login();
        $laptop = $this->login();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/change-password', [
            'current_password' => 'Password@123',
            'password' => 'NewPass123',
            'password_confirmation' => 'NewPass123',
        ], ['Authorization' => "Bearer {$phone}"])->assertOk();

        $this->me($phone)->assertOk();
        $this->me($laptop)->assertUnauthorized();
        $this->assertNull(PersonalAccessToken::findToken($laptop));
    }

    public function test_prune_removes_long_expired_tokens_and_keeps_valid_ones(): void
    {
        $user = User::where('email', 'teacher@example.com')->firstOrFail();
        $old = $user->createToken('portal', ['*'], now()->subDays(2))->accessToken;
        $valid = $user->createToken('portal', ['*'], now()->addDays(10))->accessToken;

        $this->artisan('sanctum:prune-expired', ['--hours' => 24])->assertSuccessful();

        $this->assertNull(PersonalAccessToken::find($old->id));
        $this->assertNotNull(PersonalAccessToken::find($valid->id));
    }

    public function test_pruning_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'sanctum:prune-expired'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
