<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BorrowingSummaryFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_borrowing_summary_counts_remain_available_when_a_status_is_selected(): void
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
            'name' => 'Projector',
            'category_id' => $category->id,
            'quantity' => 10,
        ]);

        BorrowRecord::create([
            'borrower_name' => 'Current borrower',
            'borrower_id_number' => 'ID-001',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now(),
            'expected_return_date' => now()->addDay(),
            'status' => 'Borrowed',
            'recorded_by' => $admin->id,
        ]);
        BorrowRecord::create([
            'borrower_name' => 'Overdue borrower',
            'borrower_id_number' => 'ID-002',
            'item_id' => $item->id,
            'quantity' => 2,
            'date_borrowed' => now()->subDays(3),
            'expected_return_date' => now()->subDay(),
            'status' => 'Borrowed',
            'recorded_by' => $admin->id,
        ]);
        BorrowRecord::create([
            'borrower_name' => 'Returned borrower',
            'borrower_id_number' => 'ID-003',
            'item_id' => $item->id,
            'quantity' => 3,
            'date_borrowed' => now()->subDays(5),
            'expected_return_date' => now()->subDays(2),
            'actual_return_date' => now()->subDay(),
            'status' => 'Returned',
            'recorded_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/borrows?status=Returned')
            ->assertOk()
            ->assertJsonCount(1, 'borrows')
            ->assertJsonPath('borrows.0.displayStatus', 'Returned')
            ->assertJsonPath('summaryTotal', 3)
            ->assertJsonPath('summary.Borrowed.count', 2)
            ->assertJsonPath('summary.Borrowed.quantity', 3)
            ->assertJsonPath('summary.Returned.count', 1)
            ->assertJsonPath('summary.Returned.quantity', 3)
            ->assertJsonPath('overdueCount', 1);
    }
}
