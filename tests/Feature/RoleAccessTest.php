<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\Place;
use App\Models\StockTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_viewer_receives_403_for_transaction_borrowing_and_activity_log_endpoints(): void
    {
        $viewer = $this->createUser('restricted-viewer');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/transactions')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/borrows')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/activity-logs')
            ->assertForbidden();
    }

    public function test_inventory_staff_can_read_stock_history_borrowing_and_view_reports(): void
    {
        $staff = $this->createUser('inventory-staff-reader', 'Inventory Staff');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/transactions')
            ->assertOk();

        // Staff now handle day-to-day borrowing and returns.
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/borrows')
            ->assertOk();

        // Authorization passes, so an empty payload reaches validation instead of being rejected.
        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [])
            ->assertUnprocessable();

        // Staff can view inventory reports, but only administrators may generate/export them.
        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/reports?type=inventory')
            ->assertOk();
    }

    public function test_inventory_staff_can_add_and_update_products_record_stock_and_receive_low_stock_notifications(): void
    {
        $staff = $this->createUser('inventory-staff-operator', 'Inventory Staff');
        $category = Category::create(['name' => 'Staff-managed products']);

        $this->actingAs($staff, 'sanctum');

        $itemResponse = $this->postJson('/api/items', [
            'name' => 'Staff-created equipment',
            'categoryId' => $category->id,
            'quantity' => 5,
            'unit' => 'pcs',
            'minimumStock' => 3,
        ])->assertCreated();

        $itemId = $itemResponse->json('item.id');

        $this->putJson("/api/items/{$itemId}", ['description' => 'Updated by inventory staff'])
            ->assertOk();

        $this->postJson('/api/transactions', [
            'type' => 'Stock In',
            'itemId' => $itemId,
            'quantity' => 3,
        ])->assertCreated();

        $this->postJson('/api/transactions', [
            'type' => 'Stock Out',
            'itemId' => $itemId,
            'quantity' => 6,
            'reason' => 'Released to a classroom',
        ])->assertCreated();

        $this->assertDatabaseHas('items', [
            'id' => $itemId,
            'description' => 'Updated by inventory staff',
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $itemId,
            'type' => 'Stock In',
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $itemId,
            'type' => 'Stock Out',
            'quantity' => 6,
        ]);

        $this->getJson('/api/dashboard')
            ->assertOk();

        $this->getJson('/api/dashboard/notifications')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Staff-created equipment']);
    }

    public function test_only_administrators_can_manage_storage_places(): void
    {
        $staff = $this->createUser('place-management-staff', 'Inventory Staff');
        $viewer = $this->createUser('place-management-viewer');
        $administrator = $this->createUser('place-management-admin', 'Administrator');
        $place = Place::create(['name' => 'Existing storage']);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/places', ['name' => 'Staff-created storage'])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/places/{$place->id}", ['name' => 'Staff-renamed storage'])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->deleteJson("/api/places/{$place->id}")
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/places', ['name' => 'Viewer-created storage'])
            ->assertForbidden();

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/places', ['name' => 'Admin-created storage'])
            ->assertCreated()
            ->assertJsonPath('place.name', 'Admin-created storage');

        $this->assertDatabaseHas('places', ['name' => 'Existing storage']);
        $this->assertDatabaseHas('places', ['name' => 'Admin-created storage']);
        $this->assertDatabaseMissing('places', ['name' => 'Staff-created storage']);
        $this->assertDatabaseMissing('places', ['name' => 'Staff-renamed storage']);
        $this->assertDatabaseMissing('places', ['name' => 'Viewer-created storage']);
    }

    public function test_only_administrators_can_create_accounts_and_assign_roles(): void
    {
        $administrator = $this->createUser('account-creation-admin', 'Administrator');
        $staff = $this->createUser('account-creation-staff', 'Inventory Staff');
        $viewer = $this->createUser('account-creation-viewer');
        $account = [
            'name' => 'New Inventory Staff',
            'username' => 'new-inventory-staff',
            'email' => 'new-inventory-staff@example.com',
            'role' => 'Inventory Staff',
            'password' => 'StrongPassword1!',
        ];

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/users', $account)
            ->assertCreated()
            ->assertJsonPath('user.role', 'Inventory Staff');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/users', [
                ...$account,
                'username' => 'staff-created-account',
                'email' => 'staff-created-account@example.com',
            ])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/users', [
                ...$account,
                'username' => 'viewer-created-account',
                'email' => 'viewer-created-account@example.com',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('users', [
            'username' => 'new-inventory-staff',
            'role' => 'Inventory Staff',
        ]);
        $this->assertDatabaseMissing('users', ['username' => 'staff-created-account']);
        $this->assertDatabaseMissing('users', ['username' => 'viewer-created-account']);
    }

    public function test_viewer_dashboard_omits_transaction_borrowing_and_activity_rows(): void
    {
        $viewer = $this->createUser('dashboard-viewer');
        $category = Category::create(['name' => 'Private equipment']);
        $item = Item::create([
            'name' => 'Restricted projector',
            'category_id' => $category->id,
            'quantity' => 3,
        ]);

        StockTransaction::create([
            'type' => 'Borrowed',
            'item_id' => $item->id,
            'quantity' => 1,
            'balance_after' => 2,
            'recorded_by' => $viewer->id,
        ]);
        BorrowRecord::create([
            'borrower_name' => 'Protected Borrower',
            'borrower_id_number' => 'PRIVATE-ID-54321',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subDay(),
            'expected_return_date' => now()->addDay(),
            'status' => 'Borrowed',
            'recorded_by' => $viewer->id,
        ]);
        ActivityLog::create([
            'actor_id' => $viewer->id,
            'actor_name' => 'Protected Actor',
            'actor_username' => $viewer->username,
            'actor_role' => 'Viewer',
            'action' => 'Viewed protected record',
            'entity_type' => 'Borrow',
            'entity_label' => 'Protected Borrower',
            'details' => 'Protected audit details',
        ]);

        $response = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('recentTransactions', [])
            ->assertJsonPath('activeBorrows', [])
            ->assertJsonPath('recentActivities', [])
            ->assertJsonPath('stats.totalBorrowedItems', null)
            ->assertJsonPath('stats.activeBorrowRecords', null)
            ->assertJsonPath('stats.overdueBorrows', null)
            ->assertJsonPath('stats.borrowedThisMonth', null)
            ->assertJsonPath('stats.returnedThisMonth', null)
            ->assertJsonPath('stats.transactionsThisMonth', null);
        $this->assertSame(array_fill(0, 7, null), array_column($response->json('movement'), 'borrowed'));
        $this->assertSame(array_fill(0, 7, null), array_column($response->json('movement'), 'returned'));
        $payload = json_encode($response->json(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('Protected Borrower', $payload);
        $this->assertStringNotContainsString('PRIVATE-ID-54321', $payload);
        $this->assertStringNotContainsString('Protected audit details', $payload);
    }

    public function test_viewer_notifications_do_not_include_overdue_borrower_details(): void
    {
        $viewer = $this->createUser('notification-viewer');
        $category = Category::create(['name' => 'Overdue equipment']);
        $item = Item::create([
            'name' => 'Overdue projector',
            'category_id' => $category->id,
            'quantity' => 1,
        ]);
        BorrowRecord::create([
            'borrower_name' => 'Private Overdue Borrower',
            'borrower_id_number' => 'PRIVATE-ID-98765',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subDays(3),
            'expected_return_date' => now()->subDay(),
            'status' => 'Borrowed',
            'recorded_by' => $viewer->id,
        ]);

        $response = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/dashboard/notifications')
            ->assertOk()
            ->assertJsonPath('overdueBorrows', []);
        $payload = json_encode($response->json(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('Private Overdue Borrower', $payload);
        $this->assertStringNotContainsString('PRIVATE-ID-98765', $payload);
    }

    public function test_viewer_can_read_inventory_reports_but_receives_403_for_other_reports(): void
    {
        $viewer = $this->createUser('report-viewer');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=inventory')
            ->assertOk()
            ->assertJsonPath('type', 'inventory');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=stock-in')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=stock-out')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=transactions')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=borrows')
            ->assertForbidden();
    }

    public function test_unknown_report_type_returns_422_instead_of_borrowing_records(): void
    {
        $viewer = $this->createUser('invalid-report-viewer');

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/reports?type=unrecognized')
            ->assertUnprocessable();
    }

    public function test_administrator_can_still_view_borrowing_reports(): void
    {
        $administrator = $this->createUser('report-administrator', 'Administrator');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=borrows')
            ->assertOk()
            ->assertJsonPath('type', 'borrows');
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Role Access Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
