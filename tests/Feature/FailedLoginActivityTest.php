<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FailedLoginActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_wrong_password_is_recorded_in_the_activity_log(): void
    {
        $user = $this->createUser('audit-login-user');

        $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'definitely-wrong-password',
        ])->assertUnauthorized();

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'Failed login attempt',
            'entity_type' => 'User',
            'entity_id' => (string) $user->id,
            'entity_label' => $user->username,
            'actor_name' => 'System',
        ]);
    }

    public function test_an_unknown_username_is_recorded_without_revealing_account_details(): void
    {
        $this->postJson('/api/auth/login', [
            'username' => 'ghost-username',
            'password' => 'WhateverPassword1!',
        ])->assertUnauthorized();

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'Failed login attempt',
            'entity_type' => 'User',
            'entity_id' => '',
            'entity_label' => 'ghost-username',
        ]);
    }

    public function test_a_deactivated_account_sign_in_is_recorded(): void
    {
        $user = $this->createUser('audit-disabled-user');
        $user->update(['is_active' => false]);

        $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'CurrentPassword1!',
        ])->assertForbidden();

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'Failed login attempt',
            'entity_id' => (string) $user->id,
            'actor_name' => 'System',
        ]);
    }

    public function test_successful_logins_are_not_recorded_as_failures(): void
    {
        $user = $this->createUser('audit-success-user');

        $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'CurrentPassword1!',
        ])->assertOk();

        $failed = ActivityLog::where('action', 'Failed login attempt')->count();
        $this->assertSame(0, $failed);

        $this->assertDatabaseHas('activity_logs', ['action' => 'Logged in', 'entity_id' => (string) $user->id]);
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Failed Login Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => Hash::make('CurrentPassword1!'),
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
