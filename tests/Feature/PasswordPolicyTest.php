<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    public static function passwordsMissingRequirements(): array
    {
        return [
            'minimum length' => ['Ab1!xyz'],
            'uppercase letter' => ['password1!'],
            'lowercase letter' => ['PASSWORD1!'],
            'number' => ['Password!'],
            'special character' => ['Password1'],
            'space is not a special character' => ['Abcdefg1 '],
        ];
    }

    #[DataProvider('passwordsMissingRequirements')]
    public function test_administrator_account_creation_rejects_passwords_missing_each_requirement(string $password): void
    {
        $admin = $this->createUser('password-policy-create-admin', 'Administrator');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/users', [
                'name' => 'Password Test',
                'username' => 'password-test-user',
                'email' => 'password-test@example.com',
                'role' => 'Viewer',
                'password' => $password,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseMissing('users', ['username' => 'password-test-user']);
    }

    public function test_administrator_account_creation_hashes_a_valid_password(): void
    {
        $password = 'SecurePassword1!';
        $admin = $this->createUser('password-policy-valid-admin', 'Administrator');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/users', [
                'name' => 'Password Test',
                'username' => 'password-test-user',
                'email' => 'password-test@example.com',
                'role' => 'Inventory Staff',
                'password' => $password,
            ])
            ->assertCreated()
            ->assertJsonPath('user.role', 'Inventory Staff');

        $user = User::where('email', 'password-test@example.com')->firstOrFail();

        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_password_change_rejects_a_password_missing_an_uppercase_letter(): void
    {
        $user = $this->createUser('password-change-policy');
        $token = $user->createToken('test-session')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/auth/change-password', [
                'currentPassword' => 'current-password',
                'password' => 'password1!',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('current-password', $user->fresh()->password));
    }

    public function test_administrator_cannot_reset_an_account_to_a_weak_password(): void
    {
        $admin = $this->createUser('password-reset-policy-admin', 'Administrator');
        $target = $this->createUser('password-reset-policy-target');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/users/{$target->id}/reset-password", ['password' => 'Password1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('current-password', $target->fresh()->password));
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Password Policy Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'current-password',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
