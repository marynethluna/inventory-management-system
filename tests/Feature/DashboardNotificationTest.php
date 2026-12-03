<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_read_state_is_persisted_per_user_and_overdue_days_are_returned(): void
    {
        $this->travelTo('2026-12-03 12:00:00');
        $staff = $this->createUser('notification-staff', 'Inventory Staff');
        $otherUser = $this->createUser('notification-other-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Notification test equipment']);
        $item = Item::create([
            'name' => 'Low stock monitor',
            'category_id' => $category->id,
            'quantity' => 1,
            'minimum_stock' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $borrow = BorrowRecord::create([
            'borrower_name' => 'Overdue Borrower',
            'borrower_id_number' => 'FAC-2201',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subWeek(),
            'expected_return_date' => now()->subDays(3),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertOk()
            ->assertJsonPath('lowStock.0.isRead', false)
            ->assertJsonPath('overdueBorrows.0.overdueDays', 3)
            ->assertJsonPath('overdueBorrows.0.isRead', false)
            ->assertJsonPath('unreadTotal', 2);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/dashboard/notifications/read', [
                'type' => 'low_stock',
                'id' => $item->id,
            ])
            ->assertOk()
            ->assertJsonPath('isRead', true);

        $this->assertDatabaseHas('notification_reads', [
            'user_id' => $staff->id,
            'notification_key' => "low_stock:{$item->id}",
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertJsonPath('lowStock.0.isRead', true)
            ->assertJsonPath('unreadTotal', 1);

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertJsonPath('lowStock.0.isRead', false)
            ->assertJsonPath('unreadTotal', 2);

        $this->assertDatabaseMissing('notification_reads', [
            'user_id' => $otherUser->id,
            'notification_key' => "overdue_borrow:{$borrow->id}",
        ]);
    }

    public function test_inactive_alerts_cannot_be_marked_read(): void
    {
        $user = $this->createUser('inactive-alert-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Resolved notification equipment']);
        $item = Item::create([
            'name' => 'Restocked item',
            'category_id' => $category->id,
            'quantity' => 8,
            'minimum_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/dashboard/notifications/read', [
                'type' => 'low_stock',
                'id' => $item->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('notification_reads', 0);
    }

    public function test_mark_all_read_persists_current_alerts_for_only_the_authenticated_user(): void
    {
        $this->travelTo('2026-12-03 12:00:00');
        $staff = $this->createUser('mark-all-notifications-staff', 'Inventory Staff');
        $otherUser = $this->createUser('mark-all-notifications-other', 'Inventory Staff');
        $category = Category::create(['name' => 'Mark all notifications equipment']);
        Item::create([
            'name' => 'Low stock paper',
            'category_id' => $category->id,
            'quantity' => 1,
            'minimum_stock' => 3,
            'unit' => 'ream',
            'is_active' => true,
        ]);
        Item::create([
            'name' => 'Out of stock toner',
            'category_id' => $category->id,
            'quantity' => 0,
            'minimum_stock' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $borrowItem = Item::create([
            'name' => 'Overdue projector',
            'category_id' => $category->id,
            'quantity' => 5,
            'minimum_stock' => 2,
            'unit' => 'unit',
            'is_active' => true,
        ]);
        $borrow = BorrowRecord::create([
            'borrower_name' => 'Overdue Borrower',
            'borrower_id_number' => 'FAC-2301',
            'item_id' => $borrowItem->id,
            'quantity' => 1,
            'date_borrowed' => now()->subWeek(),
            'expected_return_date' => now()->subDays(2),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/dashboard/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('markedCount', 3);

        $this->assertDatabaseCount('notification_reads', 3);
        $this->assertDatabaseHas('notification_reads', [
            'user_id' => $staff->id,
            'notification_key' => "overdue_borrow:{$borrow->id}",
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertOk()
            ->assertJsonPath('lowStock.0.isRead', true)
            ->assertJsonPath('outOfStock.0.isRead', true)
            ->assertJsonPath('overdueBorrows.0.isRead', true)
            ->assertJsonPath('unreadTotal', 0);

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertOk()
            ->assertJsonPath('unreadTotal', 3);
    }

    public function test_viewers_cannot_mark_overdue_borrow_alerts_read(): void
    {
        $this->travelTo('2026-12-03 12:00:00');
        $viewer = $this->createUser('overdue-viewer');
        $staff = $this->createUser('overdue-owner', 'Inventory Staff');
        $category = Category::create(['name' => 'Viewer overdue equipment']);
        $item = Item::create([
            'name' => 'Overdue projector',
            'category_id' => $category->id,
            'quantity' => 1,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $borrow = BorrowRecord::create([
            'borrower_name' => 'Borrower',
            'borrower_id_number' => 'FAC-2202',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subWeek(),
            'expected_return_date' => now()->subDay(),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/dashboard/notifications/read', [
                'type' => 'overdue_borrow',
                'id' => $borrow->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('notification_reads', 0);
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Notification Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
