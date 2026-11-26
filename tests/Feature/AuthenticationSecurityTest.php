<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_protected_api_returns_401_without_authentication(): void
    {
        $this->getJson('/api/items')->assertUnauthorized();
    }

    public function test_protected_api_returns_a_json_401_even_without_an_accept_header(): void
    {
        // Plain requests (no "Accept: application/json") must not crash with
        // "Route [login] not defined" now that guests are never redirected.
        $this->call('GET', '/api/items')->assertUnauthorized();
    }

    public function test_first_party_login_authenticates_following_requests_with_a_session(): void
    {
        $user = $this->createUser('cookie-session-user');

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk()
            ->assertJsonMissingPath('token')
            ->assertJsonPath('user.id', (string) $user->id);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', (string) $user->id);
    }

    public function test_stateless_login_returns_a_bearer_token_for_api_clients(): void
    {
        $user = $this->createUser('bearer-login-user');

        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'current-password',
        ]);
        $response->assertOk()->assertJsonStructure(['token']);

        $this->withToken($response->json('token'))
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_first_party_signup_authenticates_the_new_account_with_a_session(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/signup', [
                'name' => 'Cookie Session User',
                'email' => 'cookie-session@example.com',
                'password' => 'SecurePassword1!',
                'confirmPassword' => 'SecurePassword1!',
            ])
            ->assertCreated()
            ->assertJsonMissingPath('token');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'cookie-session@example.com');
    }

    public function test_first_party_logout_invalidates_the_session(): void
    {
        $user = $this->createUser('cookie-logout-user');

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_bearer_logout_revokes_the_current_token(): void
    {
        $user = $this->createUser('bearer-logout-user');
        $token = $user->createToken('test-session')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_deactivated_user_session_cannot_access_the_api(): void
    {
        $user = $this->createUser('deactivated-cookie-user');

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $user->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_session_password_change_keeps_the_current_session_authenticated(): void
    {
        $user = $this->createUser('cookie-password-user');
        $newPassword = 'ReplacementPassword1!';

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/change-password', [
                'currentPassword' => 'current-password',
                'password' => $newPassword,
            ])
            ->assertOk()
            ->assertJsonMissingPath('token');

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', (string) $user->id);
    }

    public function test_viewer_cannot_create_inventory_items(): void
    {
        $viewer = $this->createUser('read-only-viewer');

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/items', [])
            ->assertForbidden();
    }

    public function test_expired_bearer_tokens_are_rejected_with_401(): void
    {
        $user = $this->createUser('expired-token-user');
        $issuedToken = $user->createToken('test-token');
        $issuedToken->accessToken->forceFill([
            'created_at' => now()->subMinutes(61),
        ])->save();

        $this->assertSame(60, config('sanctum.expiration'));

        $this->withToken($issuedToken->plainTextToken)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_password_change_revokes_old_tokens_and_returns_a_replacement(): void
    {
        $user = $this->createUser('password-change-user');
        $oldToken = $user->createToken('old-session')->plainTextToken;
        $newPassword = 'ReplacementPassword1!';

        $response = $this->withToken($oldToken)->postJson('/api/auth/change-password', [
            'currentPassword' => 'current-password',
            'password' => $newPassword,
        ]);
        $response->assertOk()->assertJsonStructure(['token']);

        $newToken = $response->json('token');
        $this->assertNotSame($oldToken, $newToken);
        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->getJson('/api/auth/me')->assertOk();
    }

    public function test_administrator_password_reset_revokes_the_user_tokens(): void
    {
        $admin = $this->createUser('security-admin', 'Administrator');
        $target = $this->createUser('reset-target');
        $adminToken = $admin->createToken('admin-session')->plainTextToken;
        $targetToken = $target->createToken('target-session')->plainTextToken;
        $newPassword = 'AdministratorResetPassword1!';

        $this->withToken($adminToken)
            ->postJson("/api/users/{$target->id}/reset-password", [
                'password' => $newPassword,
            ])
            ->assertOk();

        $this->assertTrue(Hash::check($newPassword, $target->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->app['auth']->forgetGuards();
        $this->withToken($targetToken)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_account_deactivation_revokes_the_user_tokens(): void
    {
        $admin = $this->createUser('deactivation-admin', 'Administrator');
        $target = $this->createUser('deactivation-target');
        $adminToken = $admin->createToken('admin-session')->plainTextToken;
        $targetToken = $target->createToken('target-session')->plainTextToken;

        $this->withToken($adminToken)
            ->postJson("/api/users/{$target->id}/toggle")
            ->assertOk()
            ->assertJsonPath('user.isActive', false);

        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_active' => false]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->app['auth']->forgetGuards();
        $this->withToken($targetToken)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_login_attempts_are_rate_limited_per_account_and_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/login', [
                'username' => 'unknown-security-user',
                'password' => 'incorrect-password',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/auth/login', [
            'username' => 'unknown-security-user',
            'password' => 'incorrect-password',
        ])->assertTooManyRequests();
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Security Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'current-password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
