<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\StockTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BorrowReturnIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_returning_a_borrowed_item_updates_stock_once(): void
    {
        $administrator = User::create([
            'name' => 'Inventory Administrator',
            'username' => 'return-integrity-admin',
            'email' => 'return-integrity-admin@example.com',
            'password' => 'current-password',
            'role' => 'Administrator',
            'is_active' => true,
        ]);
        $category = Category::create(['name' => 'Return Test Category']);
        $item = Item::create([
            'name' => 'Return Test Item',
            'category_id' => $category->id,
            'quantity' => 5,
            'unit' => 'pcs',
            'minimum_stock' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($administrator, 'sanctum');
        $borrowResponse = $this->postJson('/api/borrows', [
            'borrowerName' => 'Test Borrower',
            'borrowerIdNumber' => 'FAC-0001',
            'itemId' => $item->id,
            'quantity' => 2,
            'expectedReturnDate' => now()->addWeek()->toDateString(),
        ]);
        $borrowResponse->assertCreated()->assertJsonPath('borrow.status', 'Borrowed');

        $borrowId = $borrowResponse->json('borrow.id');
        $this->postJson("/api/borrows/{$borrowId}/return")
            ->assertOk()
            ->assertJsonPath('borrow.status', 'Returned');

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 5]);
        $this->assertDatabaseHas('borrow_records', [
            'id' => $borrowId,
            'status' => 'Returned',
            'returned_by' => $administrator->id,
        ]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $item->id,
            'type' => 'Returned',
            'quantity' => 2,
            'balance_after' => 5,
        ]);

        $this->postJson("/api/borrows/{$borrowId}/return")->assertConflict();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 5]);
        $this->assertSame(2, StockTransaction::where('item_id', $item->id)->count());
    }
}
