<?php

namespace Tests\Feature;

use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Notifications\PasswordChanged;
use App\Notifications\PasswordResetCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    public static function accountRoles(): array
    {
        return [
            'administrator' => ['Administrator'],
            'inventory staff' => ['Inventory Staff'],
            'viewer' => ['Viewer'],
        ];
    }

    #[DataProvider('accountRoles')]
    public function test_active_accounts_in_each_role_can_request_an_email_reset(string $role): void
    {
        $user = $this->createUser('reset-role-'.strtolower(str_replace(' ', '-', $role)), $role);
        Notification::fake();

        $this->postJson('/api/auth/forgot', ['login' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'If an account matches, we sent a 6-digit code and a reset link. It expires in 15 minutes.')
            ->assertJsonPath('sent_to', 're••••@example.com')
            ->assertJsonPath('expires_in', 900);

        Notification::assertSentTo($user, PasswordResetCode::class);
        $this->assertDatabaseHas('password_reset_requests', ['user_id' => $user->id, 'channel' => 'email']);
    }

    public function test_unknown_and_deactivated_accounts_get_the_same_generic_response(): void
    {
        $activeUser = $this->createUser('reset-generic-active');
        $inactiveUser = $this->createUser('reset-generic-inactive');
        $inactiveUser->update(['is_active' => false]);
        Notification::fake();

        $activeResponse = $this->postJson('/api/auth/forgot', ['login' => $activeUser->email])
            ->assertOk()
            ->json();
        $unknownResponse = $this->postJson('/api/auth/forgot', ['login' => 'unknown@example.com'])
            ->assertOk()
            ->json();
        $inactiveResponse = $this->postJson('/api/auth/forgot', ['login' => $inactiveUser->email])
            ->assertOk()
            ->json();

        $this->assertSame($activeResponse['message'], $unknownResponse['message']);
        $this->assertSame($activeResponse['message'], $inactiveResponse['message']);
        $this->assertSame('un••••@example.com', $unknownResponse['sent_to']);
        $this->assertDatabaseCount('password_reset_requests', 1);
        Notification::assertSentTo($activeUser, PasswordResetCode::class);
        Notification::assertNotSentTo($inactiveUser, PasswordResetCode::class);
    }

    public function test_code_and_link_are_hashed_and_code_verification_does_not_consume_them(): void
    {
        $user = $this->createUser('reset-hashes');
        Notification::fake();
        $notification = $this->requestReset($user);
        $resetRequest = PasswordResetRequest::query()->sole();
        parse_str((string) parse_url($notification->resetUrl, PHP_URL_QUERY), $linkParameters);

        $this->assertSame(hash('sha256', $notification->code), $resetRequest->code_hash);
        $this->assertSame(hash('sha256', $linkParameters['token']), $resetRequest->token_hash);
        $this->assertStringNotContainsString($notification->code, $resetRequest->code_hash);
        $this->assertNull($resetRequest->used_at);

        $this->postJson('/api/auth/reset/verify', [
            'login' => $user->email,
            'code' => $notification->code,
        ])->assertOk()->assertJsonPath('message', 'Code verified.');

        $this->assertNull($resetRequest->fresh()->used_at);
    }

    public function test_password_errors_do_not_use_the_code_and_a_successful_reset_revokes_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->createUser('reset-complete');
        $issuedToken = $user->createToken('existing-session');
        DB::table('sessions')->insert([
            'id' => 'password-reset-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);
        Notification::fake();
        $notification = $this->requestReset($user);

        $this->postJson('/api/auth/reset/verify', [
            'login' => $user->email,
            'code' => $notification->code,
        ])->assertOk();

        $this->postJson('/api/auth/reset', [
            'login' => $user->email,
            'code' => $notification->code,
            'password' => 'CurrentPassword1!',
            'confirm_password' => 'CurrentPassword1!',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Choose a password that is different from your current password.');

        $resetRequest = PasswordResetRequest::query()->sole();
        $this->assertSame(0, $resetRequest->fresh()->attempts);
        $this->assertNull($resetRequest->fresh()->used_at);

        $this->postJson('/api/auth/reset', [
            'login' => $user->email,
            'code' => $notification->code,
            'password' => 'short',
            'confirm_password' => 'short',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertSame(0, $resetRequest->fresh()->attempts);
        $this->assertNull($resetRequest->fresh()->used_at);

        $newPassword = '12345678';
        $this->postJson('/api/auth/reset', [
            'login' => $user->email,
            'code' => $notification->code,
            'password' => $newPassword,
            'confirm_password' => $newPassword,
        ])->assertOk()
            ->assertJsonPath('redirect', '/login')
            ->assertJsonPath('message', 'Your password has been reset. Log in with your new password.');

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->assertNotNull($resetRequest->fresh()->used_at);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $issuedToken->accessToken->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'password-reset-session']);
        Notification::assertSentTo($user, PasswordChanged::class);

        $this->postJson('/api/auth/reset/verify', [
            'login' => $user->email,
            'code' => $notification->code,
        ])->assertStatus(410);
    }

    public function test_fifth_wrong_code_locks_the_reset_request(): void
    {
        $user = $this->createUser('reset-wrong-codes');
        Notification::fake();
        $notification = $this->requestReset($user);
        $wrongCode = $notification->code === '000000' ? '000001' : '000000';

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/reset/verify', [
                'login' => $user->email,
                'code' => $wrongCode,
            ])->assertUnprocessable()
                ->assertJsonPath('message', 'That code is not correct. '.(5 - $attempt).' attempts left.');
        }

        $this->postJson('/api/auth/reset/verify', [
            'login' => $user->email,
            'code' => $wrongCode,
        ])->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many wrong codes. Request a new one.');

        $this->postJson('/api/auth/reset/verify', [
            'login' => $user->email,
            'code' => $notification->code,
        ])->assertTooManyRequests();

        $this->assertSame(5, PasswordResetRequest::query()->sole()->attempts);
    }

    public function test_reset_link_expires_after_fifteen_minutes_and_cannot_be_reused(): void
    {
        $user = $this->createUser('reset-expiry');
        Notification::fake();
        $notification = $this->requestReset($user);
        parse_str((string) parse_url($notification->resetUrl, PHP_URL_QUERY), $linkParameters);

        $this->travel(16)->minutes();

        $this->postJson('/api/auth/reset/verify', ['token' => $linkParameters['token']])
            ->assertStatus(410)
            ->assertJsonPath('message', 'This reset request has expired or was already used.');
    }

    public function test_reset_link_completes_reset_without_a_code_and_cannot_be_reused(): void
    {
        $user = $this->createUser('reset-link-success');
        Notification::fake();
        $notification = $this->requestReset($user);
        parse_str((string) parse_url($notification->resetUrl, PHP_URL_QUERY), $linkParameters);

        $this->postJson('/api/auth/reset/verify', ['token' => $linkParameters['token']])
            ->assertOk()
            ->assertJsonPath('message', 'Code verified.');

        $newPassword = 'password';
        $this->postJson('/api/auth/reset', [
            'token' => $linkParameters['token'],
            'password' => $newPassword,
            'confirm_password' => $newPassword,
        ])->assertOk();

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
        $this->postJson('/api/auth/reset', [
            'token' => $linkParameters['token'],
            'password' => 'AnotherPassword1!',
            'confirm_password' => 'AnotherPassword1!',
        ])->assertStatus(410);
    }

    public function test_account_requests_are_limited_and_resend_waits_sixty_seconds(): void
    {
        $user = $this->createUser('reset-request-limit');
        Notification::fake();

        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();
        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();
        $this->assertDatabaseCount('password_reset_requests', 1);

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();
        $this->assertNotNull(PasswordResetRequest::query()->oldest('id')->firstOrFail()->used_at);
        $this->travel(61)->seconds();
        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();
        $this->travel(61)->seconds();
        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();

        $this->assertDatabaseCount('password_reset_requests', 3);
    }

    public function test_demo_code_is_only_returned_for_non_production_log_mail_delivery(): void
    {
        $user = $this->createUser('reset-demo-code');
        Notification::fake();
        $this->app->detectEnvironment(static fn (): string => 'local');
        config(['mail.default' => 'log']);

        $response = $this->postJson('/api/auth/forgot', ['login' => $user->email])
            ->assertOk()
            ->assertJsonStructure(['demo_code'])
            ->json();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $response['demo_code']);

        $this->app->detectEnvironment(static fn (): string => 'local');
        config(['mail.default' => 'smtp']);
        $mailerUser = $this->createUser('reset-real-mailer');

        $this->postJson('/api/auth/forgot', ['login' => $mailerUser->email])
            ->assertOk()
            ->assertJsonMissingPath('demo_code');
        Notification::assertSentTo($mailerUser, PasswordResetCode::class);

        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['mail.default' => 'log']);
        $productionUser = $this->createUser('reset-no-demo-code');

        $this->postJson('/api/auth/forgot', ['login' => $productionUser->email])
            ->assertOk()
            ->assertJsonMissingPath('demo_code');
    }

    private function requestReset(User $user): PasswordResetCode
    {
        $this->postJson('/api/auth/forgot', ['login' => $user->email])->assertOk();

        $notification = null;
        Notification::assertSentTo(
            $user,
            PasswordResetCode::class,
            function (PasswordResetCode $sentNotification, array $channels) use (&$notification): bool {
                $notification = $sentNotification;

                return in_array('mail', $channels, true);
            },
        );

        $this->assertInstanceOf(PasswordResetCode::class, $notification);

        return $notification;
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Password Reset Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
