<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffBorrowWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_staff_can_record_a_borrow_and_its_return(): void
    {
        $staff = $this->createUser('borrow-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Borrowable lab equipment']);
        $item = Item::create([
            'name' => 'HDMI projector',
            'category_id' => $category->id,
            'quantity' => 4,
            'unit' => 'pcs',
            'minimum_stock' => 1,
            'is_active' => true,
        ]);

        $borrowResponse = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'Juan Dela Cruz',
                'borrowerIdNumber' => 'FAC-4511',
                'itemId' => $item->id,
                'quantity' => 1,
                'expectedReturnDate' => now()->addWeek()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('borrow.status', 'Borrowed');

        $borrowId = $borrowResponse->json('borrow.id');

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 3]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $item->id,
            'type' => 'Borrowed',
            'quantity' => 1,
            'balance_after' => 3,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/borrows/{$borrowId}/return")
            ->assertOk()
            ->assertJsonPath('borrow.status', 'Returned');

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 4]);
        $this->assertDatabaseHas('borrow_records', [
            'id' => $borrowId,
            'status' => 'Returned',
            'returned_by' => $staff->id,
        ]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $item->id,
            'type' => 'Returned',
            'quantity' => 1,
            'balance_after' => 4,
        ]);
    }

    public function test_staff_cannot_borrow_more_than_the_available_stock(): void
    {
        $staff = $this->createUser('borrow-stock-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Limited lab equipment']);
        $item = Item::create([
            'name' => 'USB mouse',
            'category_id' => $category->id,
            'quantity' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'Over Borrower',
                'borrowerIdNumber' => 'FAC-4512',
                'itemId' => $item->id,
                'quantity' => 5,
                'expectedReturnDate' => now()->addWeek()->toDateString(),
            ])
            ->assertStatus(409);

        // Data integrity: the failed borrow must not change the recorded quantity.
        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 2]);
        $this->assertDatabaseCount('borrow_records', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_borrower_ids_can_use_different_seed_formats(): void
    {
        $staff = $this->createUser('borrow-id-format-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'ID format category']);
        $item = Item::create([
            'name' => 'Borrow ID format projector',
            'category_id' => $category->id,
            'quantity' => 5,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        foreach (['SEC-2024-0315', 'FAC-2041', 'LAB-RESEARCH-02', 'LAB-MM-01', 'OFF-EXT-11'] as $borrowerIdNumber) {
            $this->actingAs($staff, 'sanctum')
                ->postJson('/api/borrows', [
                    'borrowerName' => 'ID Format Borrower',
                    'borrowerIdNumber' => $borrowerIdNumber,
                    'itemId' => $item->id,
                    'quantity' => 1,
                    'expectedReturnDate' => now()->addWeek()->toDateString(),
                ])
                ->assertCreated()
                ->assertJsonPath('borrow.borrowerIdNumber', $borrowerIdNumber);
        }

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'ID Format Borrower',
                'borrowerIdNumber' => str_repeat('A', 41),
                'itemId' => $item->id,
                'quantity' => 1,
                'expectedReturnDate' => now()->addWeek()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['borrowerIdNumber']);

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 0]);
        $this->assertDatabaseCount('borrow_records', 5);
    }

    public function test_staff_cannot_borrow_a_stock_out_only_consumable(): void
    {
        $staff = $this->createUser('stock-out-only-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Consumable supplies']);
        $item = Item::create([
            'name' => 'A4 paper',
            'category_id' => $category->id,
            'quantity' => 10,
            'unit' => 'ream',
            'is_borrowable' => false,
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'Paper Requester',
                'borrowerIdNumber' => 'FAC-0001',
                'itemId' => $item->id,
                'quantity' => 1,
                'expectedReturnDate' => now()->addWeek()->toDateString(),
            ])
            ->assertStatus(400)
            ->assertJsonPath('message', 'This item is marked as Stock Out only and cannot be borrowed. Record its use with a Stock Out transaction.');

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 10]);
        $this->assertDatabaseCount('borrow_records', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_borrowable_items_filter_excludes_stock_out_only_items(): void
    {
        $staff = $this->createUser('borrow-options-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Borrow options']);
        $borrowableItem = Item::create([
            'name' => 'Laboratory webcam',
            'category_id' => $category->id,
            'quantity' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        Item::create([
            'name' => 'Printer ink',
            'category_id' => $category->id,
            'quantity' => 3,
            'unit' => 'pcs',
            'is_borrowable' => false,
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/items?limit=100&borrowableOnly=1')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', (string) $borrowableItem->id)
            ->assertJsonPath('items.0.isBorrowable', true);
    }

    public function test_inventory_staff_can_mark_an_item_as_stock_out_only(): void
    {
        $staff = $this->createUser('classify-stock-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Supply classification']);
        $item = Item::create([
            'name' => 'Printer toner',
            'category_id' => $category->id,
            'quantity' => 4,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/items/{$item->id}", ['isBorrowable' => false])
            ->assertOk()
            ->assertJsonPath('item.isBorrowable', false);

        $this->assertDatabaseHas('items', ['id' => $item->id, 'is_borrowable' => false]);
    }

    public function test_stock_out_remains_available_for_stock_out_only_consumables(): void
    {
        $staff = $this->createUser('issue-consumable-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Stock out consumables']);
        $item = Item::create([
            'name' => 'Printer ink',
            'category_id' => $category->id,
            'quantity' => 10,
            'unit' => 'pcs',
            'is_borrowable' => false,
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Stock Out',
                'itemId' => $item->id,
                'quantity' => 3,
                'reason' => 'Issued for laboratory printing',
                'remarks' => 'Requested by Computer Laboratory 1.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 7]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $item->id,
            'type' => 'Stock Out',
            'quantity' => 3,
            'balance_after' => 7,
            'reason' => 'Issued for laboratory printing',
        ]);
    }

    public function test_expected_return_time_cannot_precede_the_borrowing_time_on_the_same_day(): void
    {
        $staff = $this->createUser('borrow-time-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Borrow time category']);
        $item = Item::create([
            'name' => 'Borrow time projector',
            'category_id' => $category->id,
            'quantity' => 2,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $borrowedAt = now()->setTime(15, 0);
        $expectedReturnAt = $borrowedAt->copy()->subMinute();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'Time Test Borrower',
                'borrowerIdNumber' => 'FAC-0001',
                'itemId' => $item->id,
                'quantity' => 1,
                'dateBorrowed' => $borrowedAt->format('Y-m-d\TH:i:s'),
                'expectedReturnDate' => $expectedReturnAt->format('Y-m-d\TH:i:s'),
            ])
            ->assertStatus(400)
            ->assertJsonPath('message', 'The expected return date and time cannot be earlier than the borrowing date and time.');

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 2]);
        $this->assertDatabaseCount('borrow_records', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_viewers_still_cannot_access_the_borrowing_module(): void
    {
        $viewer = $this->createUser('borrow-viewer');
        $staff = $this->createUser('borrow-owner', 'Inventory Staff');
        $category = Category::create(['name' => 'Viewer-protected equipment']);
        $item = Item::create([
            'name' => 'Graphics tablet',
            'category_id' => $category->id,
            'quantity' => 3,
            'is_active' => true,
        ]);
        $borrow = BorrowRecord::create([
            'borrower_name' => 'Curious Viewer',
            'borrower_id_number' => '2023-09999',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subDay(),
            'expected_return_date' => now()->addDay(),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/borrows')
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/borrows', [
                'borrowerName' => 'Viewer Borrower',
                'borrowerIdNumber' => 'FAC-0000',
                'itemId' => $item->id,
                'quantity' => 1,
                'expectedReturnDate' => now()->addWeek()->toDateString(),
            ])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/borrows/{$borrow->id}/return")
            ->assertForbidden();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 3]);
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Staff Borrow Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
