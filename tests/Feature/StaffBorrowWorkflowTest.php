<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\StockTransaction;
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
                'borrowerIdNumber' => '2023-04511',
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
                'borrowerIdNumber' => '2023-04512',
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
                'borrowerIdNumber' => '2023-10000',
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
