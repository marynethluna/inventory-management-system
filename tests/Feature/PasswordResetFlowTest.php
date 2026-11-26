<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_sends_a_link_and_reset_updates_password_and_revokes_tokens(): void
    {
        $user = $this->createUser('reset-flow-user');
        $issuedToken = $user->createToken('existing-session');
        Notification::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a password reset link has been sent.');

        $resetNotification = null;
        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification, array $channels) use (&$resetNotification): bool {
                $resetNotification = $notification;

                return in_array('mail', $channels, true);
            },
        );

        $this->assertInstanceOf(ResetPasswordNotification::class, $resetNotification);
        $resetLink = $resetNotification->toMail($user)->actionUrl;
        parse_str((string) parse_url($resetLink, PHP_URL_QUERY), $linkParameters);
        $this->assertSame('/reset-password', parse_url($resetLink, PHP_URL_PATH));
        $this->assertSame($user->email, $linkParameters['email']);
        $this->assertSame($resetNotification->token, $linkParameters['token']);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $resetNotification->token,
            'password' => 'Password1',
            'confirmPassword' => 'Password1',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $newPassword = 'RecoveredPassword1!';
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $resetNotification->token,
            'password' => $newPassword,
            'confirmPassword' => $newPassword,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Password reset successfully.');

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $issuedToken->accessToken->id]);
    }

    public function test_forgot_password_uses_the_same_response_for_unknown_email_addresses(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/forgot-password', ['email' => 'unknown@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a password reset link has been sent.');

        Notification::assertNothingSent();
    }

    public function test_invalid_reset_token_does_not_change_the_password(): void
    {
        $user = $this->createUser('invalid-reset-token-user');

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => 'invalid-token',
            'password' => 'RecoveredPassword1!',
            'confirmPassword' => 'RecoveredPassword1!',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This password reset link is invalid or has expired.');

        $this->assertTrue(Hash::check('current-password', $user->fresh()->password));
    }

    private function createUser(string $username): User
    {
        return User::create([
            'name' => 'Password Reset Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'current-password',
            'role' => 'Viewer',
            'is_active' => true,
        ]);
    }
}
