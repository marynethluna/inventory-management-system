<?php

namespace Tests\Feature;

use App\Models\BorrowRecord;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BorrowControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_overdue_duration_is_refreshed_each_day(): void
    {
        $this->travelTo('2026-12-03 12:00:00');
        $staff = $this->createUser('overdue-duration-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Overdue duration equipment']);
        $item = Item::create([
            'name' => 'Overdue duration laptop',
            'category_id' => $category->id,
            'quantity' => 1,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        $borrow = BorrowRecord::create([
            'borrower_name' => 'Overdue Duration Borrower',
            'borrower_id_number' => 'FAC-2203',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subWeek(),
            'expected_return_date' => now()->subDays(3),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/borrows?status=Overdue')
            ->assertOk()
            ->assertJsonPath('borrows.0.id', (string) $borrow->id)
            ->assertJsonPath('borrows.0.overdueDays', 3);

        $this->travel(1)->days();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/borrows?status=Overdue')
            ->assertJsonPath('borrows.0.overdueDays', 4);
    }

    public function test_borrow_due_earlier_today_shows_at_least_one_day_overdue(): void
    {
        $this->travelTo('2026-12-03 12:00:00');
        $staff = $this->createUser('same-day-overdue-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Same day overdue equipment']);
        $item = Item::create([
            'name' => 'Same day overdue tablet',
            'category_id' => $category->id,
            'quantity' => 1,
            'unit' => 'pcs',
            'is_active' => true,
        ]);
        BorrowRecord::create([
            'borrower_name' => 'Same Day Borrower',
            'borrower_id_number' => 'FAC-2204',
            'item_id' => $item->id,
            'quantity' => 1,
            'date_borrowed' => now()->subDay(),
            'expected_return_date' => now()->setTime(8, 0),
            'status' => 'Borrowed',
            'recorded_by' => $staff->id,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/borrows?status=Overdue')
            ->assertOk()
            ->assertJsonPath('borrows.0.overdueDays', 1);
    }

    private function createUser(string $username, string $role): User
    {
        return User::create([
            'name' => 'Borrow Controller Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
