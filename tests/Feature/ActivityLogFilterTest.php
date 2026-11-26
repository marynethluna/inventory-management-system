<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_filters_return_only_matching_activity_logs(): void
    {
        $admin = $this->createAdmin();

        $this->createActivityLog('Added inventory item', 'Item');
        $this->createActivityLog('Created category', 'Category');
        $this->createActivityLog('Created place', 'Place');
        $this->createActivityLog('Recorded borrowed item', 'Borrow');
        $this->createActivityLog('Created user account', 'User');
        $this->createActivityLog('Updated system settings', 'Settings');
        $this->createActivityLog('Generated report', 'Report');

        $filterCases = [
            'inventory' => ['Category', 'Item', 'Place'],
            'borrowing' => ['Borrow'],
            'account-management' => ['User'],
            'system-settings' => ['Settings'],
            'other' => ['Report'],
        ];

        $this->actingAs($admin, 'sanctum');

        foreach ($filterCases as $actionGroup => $expectedEntityTypes) {
            $response = $this->getJson('/api/activity-logs?'.http_build_query([
                'actionGroup' => $actionGroup,
            ]));

            $response->assertOk()->assertJsonCount(count($expectedEntityTypes), 'logs');
            $actualEntityTypes = array_values(array_unique(array_column($response->json('logs'), 'entityType')));
            sort($actualEntityTypes);
            sort($expectedEntityTypes);

            $this->assertSame($expectedEntityTypes, $actualEntityTypes);
        }

        $this->getJson('/api/activity-logs')
            ->assertOk()
            ->assertJsonCount(7, 'logs')
            ->assertJsonPath('total', 7);
    }

    public function test_category_search_and_date_filters_are_applied_together(): void
    {
        $admin = $this->createAdmin();

        $this->createActivityLog('Updated inventory item', 'Item', '2026-01-02 12:00:00');
        $this->createActivityLog('Archived inventory item', 'Item', '2026-01-02 12:00:00');
        $this->createActivityLog('Updated inventory item', 'Item', '2026-01-01 12:00:00');
        $this->createActivityLog('Updated borrowing record', 'Borrow', '2026-01-02 12:00:00');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/activity-logs?'.http_build_query([
                'actionGroup' => 'inventory',
                'search' => 'Updated',
                'from' => '2026-01-02',
                'to' => '2026-01-02',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'logs')
            ->assertJsonPath('logs.0.action', 'Updated inventory item')
            ->assertJsonPath('total', 1);
    }

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Activity Log Admin',
            'username' => 'activity-log-admin',
            'email' => 'activity-log-admin@example.com',
            'password' => 'password',
            'role' => 'Administrator',
            'is_active' => true,
        ]);
    }

    private function createActivityLog(string $action, string $entityType, ?string $createdAt = null): void
    {
        $attributes = [
            'actor_name' => 'Activity Log Admin',
            'actor_username' => 'activity-log-admin',
            'actor_role' => 'Administrator',
            'action' => $action,
            'entity_type' => $entityType,
        ];

        $activityLog = ActivityLog::create($attributes);

        if ($createdAt !== null) {
            $activityLog->created_at = $createdAt;
            $activityLog->save();
        }
    }
}
