<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DateFilterValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_date_filters_are_rejected_with_a_validation_error(): void
    {
        $administrator = $this->createUser('date-admin', 'Administrator');
        $staff = $this->createUser('date-staff', 'Inventory Staff');

        $cases = [
            ['/api/transactions', $staff, 'from=not-a-date'],
            ['/api/transactions', $staff, 'to=12/31/2026 junk'],
            ['/api/borrows', $staff, 'from=yesterday-maybe'],
            ['/api/activity-logs', $administrator, 'from=banana'],
            ['/api/reports?type=inventory', $administrator, 'to=2026-13-45'],
            ['/api/reports?type=transactions', $administrator, 'from=nope'],
        ];

        foreach ($cases as [$url, $user, $query]) {
            $separator = str_contains($url, '?') ? '&' : '?';

            $this->actingAs($user, 'sanctum')
                ->getJson("{$url}{$separator}{$query}")
                ->assertStatus(422);
        }
    }

    public function test_an_earlier_from_date_with_a_later_to_date_is_still_valid(): void
    {
        $administrator = $this->createUser('date-order-admin', 'Administrator');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=inventory&from=2026-01-01&to=2026-12-31')
            ->assertOk();
    }

    public function test_a_to_date_before_the_from_date_is_rejected(): void
    {
        $administrator = $this->createUser('date-order-admin-2', 'Administrator');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=inventory&from=2026-06-01&to=2026-05-01')
            ->assertStatus(422);
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Date Filter Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
