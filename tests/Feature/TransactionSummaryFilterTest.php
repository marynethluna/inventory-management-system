<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\StockTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionSummaryFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_counts_remain_available_when_a_transaction_type_is_selected(): void
    {
        $admin = User::create([
            'name' => 'Inventory Admin',
            'username' => 'inventory-admin',
            'email' => 'admin@example.com',
            'password' => 'password',
            'role' => 'Administrator',
            'is_active' => true,
        ]);
        $category = Category::create(['name' => 'Equipment']);
        $item = Item::create([
            'name' => 'Keyboard',
            'category_id' => $category->id,
            'quantity' => 10,
        ]);

        foreach ([
            ['type' => 'Stock In', 'quantity' => 4],
            ['type' => 'Borrowed', 'quantity' => 3],
            ['type' => 'Returned', 'quantity' => 2],
        ] as $transaction) {
            StockTransaction::create([
                ...$transaction,
                'item_id' => $item->id,
                'balance_after' => 10,
                'recorded_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/transactions?type=Borrowed')
            ->assertOk()
            ->assertJsonCount(1, 'transactions')
            ->assertJsonPath('transactions.0.type', 'Borrowed')
            ->assertJsonPath('summary.Stock In.quantity', 4)
            ->assertJsonPath('summary.Stock In.count', 1)
            ->assertJsonPath('summary.Borrowed.quantity', 3)
            ->assertJsonPath('summary.Borrowed.count', 1)
            ->assertJsonPath('summary.Returned.quantity', 2)
            ->assertJsonPath('summary.Returned.count', 1);
    }
}
