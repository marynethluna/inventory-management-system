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

    public function test_web_session_does_not_authenticate_api_requests(): void
    {
        $user = $this->createUser('web-session-user');

        $this->actingAs($user, 'web')
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_first_party_login_returns_a_token_scoped_to_the_current_tab(): void
    {
        $user = $this->createUser('tab-session-user');

        $response = $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk()
            ->assertJsonStructure(['token'])
            ->assertJsonPath('user.id', (string) $user->id);

        $token = $response->json('token');
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', (string) $user->id);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withHeader('Authorization', '')
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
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

    public function test_public_signup_endpoint_is_not_available(): void
    {
        $this->postJson('/api/auth/signup')->assertNotFound();
    }

    public function test_logging_out_one_tab_does_not_revoke_other_role_tokens(): void
    {
        $users = [
            'Administrator' => $this->createUser('tab-admin-user', 'Administrator'),
            'Inventory Staff' => $this->createUser('tab-staff-user', 'Inventory Staff'),
            'Viewer' => $this->createUser('tab-viewer-user', 'Viewer'),
        ];
        $tokens = [];

        foreach ($users as $role => $user) {
            $response = $this->withHeader('Origin', 'http://localhost:5173')
                ->postJson('/api/auth/login', [
                    'username' => $user->username,
                    'password' => 'current-password',
                ])
                ->assertOk()
                ->assertJsonStructure(['token']);

            $tokens[$role] = $response->json('token');
        }

        $this->withToken($tokens['Administrator'])
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($tokens['Administrator'])
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        foreach (['Inventory Staff', 'Viewer'] as $role) {
            $this->app['auth']->forgetGuards();
            $this->withToken($tokens[$role])
                ->getJson('/api/auth/me')
                ->assertOk()
                ->assertJsonPath('user.id', (string) $users[$role]->id);
        }
    }

    public function test_deactivated_user_token_cannot_access_the_api(): void
    {
        $user = $this->createUser('deactivated-token-user');
        $login = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'current-password',
        ])->assertOk();
        $token = $login->json('token');

        $user->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_first_party_password_change_returns_a_replacement_tab_token(): void
    {
        $user = $this->createUser('cookie-password-user');
        $newPassword = 'ReplacementPassword1!';
        $login = $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/auth/login', [
                'username' => $user->username,
                'password' => 'current-password',
            ])
            ->assertOk();
        $oldToken = $login->json('token');

        $response = $this->withHeader('Origin', 'http://localhost:5173')
            ->withToken($oldToken)
            ->postJson('/api/auth/change-password', [
                'currentPassword' => 'current-password',
                'password' => $newPassword,
            ])
            ->assertOk()
            ->assertJsonStructure(['token']);
        $newToken = $response->json('token');

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withToken($oldToken)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost:5173')
            ->withToken($newToken)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', (string) $user->id);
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
