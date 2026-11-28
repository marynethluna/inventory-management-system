<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockIntegrityGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_quantities_can_only_be_changed_through_stock_transactions(): void
    {
        $staff = $this->createUser('integrity-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Integrity category']);
        $item = Item::create([
            'name' => 'Integrity monitor',
            'category_id' => $category->id,
            'quantity' => 7,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/items/{$item->id}", ['quantity' => 99])
            ->assertStatus(400);

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 7]);
    }

    public function test_inventory_staff_cannot_record_direct_stock_adjustments(): void
    {
        $staff = $this->createUser('adjust-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Adjustment category']);
        $item = Item::create([
            'name' => 'Adjustment keyboard',
            'category_id' => $category->id,
            'quantity' => 10,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Adjustment',
                'itemId' => $item->id,
                'quantity' => 4,
                'reason' => 'Physical count correction',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 10]);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_stock_out_rejected_when_it_would_overdraw_the_quantity(): void
    {
        $staff = $this->createUser('overdraw-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Overdraw category']);
        $item = Item::create([
            'name' => 'Overdraw camera',
            'category_id' => $category->id,
            'quantity' => 3,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Stock Out',
                'itemId' => $item->id,
                'quantity' => 8,
                'reason' => 'Released to a classroom',
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 3]);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_archived_items_cannot_receive_new_stock_transactions(): void
    {
        $staff = $this->createUser('archive-txn-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Archived category']);
        $item = Item::create([
            'name' => 'Archived printer',
            'category_id' => $category->id,
            'quantity' => 2,
            'is_active' => false,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Stock In',
                'itemId' => $item->id,
                'quantity' => 5,
            ])
            ->assertStatus(400);

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 2]);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_administrators_can_still_correct_stock_with_adjustments(): void
    {
        $administrator = $this->createUser('adjust-admin', 'Administrator');
        $category = Category::create(['name' => 'Admin adjust category']);
        $item = Item::create([
            'name' => 'Admin adjust headset',
            'category_id' => $category->id,
            'quantity' => 12,
            'unit' => 'pcs',
            'is_active' => true,
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Adjustment',
                'itemId' => $item->id,
                'quantity' => 9,
                'reason' => 'Physical count correction',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'quantity' => 9]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $item->id,
            'type' => 'Adjustment',
            'quantity' => 3,
            'balance_after' => 9,
        ]);
    }

    public function test_stock_in_creates_a_condition_variant_without_changing_existing_stock(): void
    {
        $staff = $this->createUser('condition-stock-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Condition variant category']);
        $item = Item::create([
            'name' => 'Condition variant laptop',
            'category_id' => $category->id,
            'quantity' => 8,
            'unit' => 'pcs',
            'condition' => 'Good',
            'is_borrowable' => false,
            'is_active' => true,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Stock In',
                'itemId' => $item->id,
                'quantity' => 3,
                'condition' => 'New',
            ])
            ->assertCreated()
            ->assertJsonPath('transaction.itemCondition', 'New')
            ->assertJsonPath('item.condition', 'New');

        $newVariantId = $response->json('transaction.itemId');

        $this->assertDatabaseHas('items', [
            'id' => $item->id,
            'condition' => 'Good',
            'quantity' => 8,
            'is_borrowable' => false,
        ]);
        $this->assertDatabaseHas('items', [
            'id' => $newVariantId,
            'name' => $item->name,
            'category_id' => $category->id,
            'condition' => 'New',
            'quantity' => 3,
            'is_borrowable' => false,
        ]);
        $this->assertDatabaseHas('stock_transactions', [
            'item_id' => $newVariantId,
            'type' => 'Stock In',
            'quantity' => 3,
            'balance_after' => 3,
        ]);
    }

    public function test_stock_in_adds_to_the_existing_matching_condition_variant(): void
    {
        $staff = $this->createUser('condition-merge-staff', 'Inventory Staff');
        $category = Category::create(['name' => 'Condition merge category']);
        $oldStock = Item::create([
            'name' => 'Condition merge camera',
            'category_id' => $category->id,
            'quantity' => 8,
            'unit' => 'pcs',
            'condition' => 'Good',
            'is_active' => true,
        ]);
        $newStock = Item::create([
            'name' => $oldStock->name,
            'category_id' => $category->id,
            'quantity' => 2,
            'unit' => 'pcs',
            'condition' => 'New',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/transactions', [
                'type' => 'Stock In',
                'itemId' => $oldStock->id,
                'quantity' => 3,
                'condition' => 'New',
            ])
            ->assertCreated()
            ->assertJsonPath('transaction.itemId', (string) $newStock->id)
            ->assertJsonPath('item.quantity', 5);

        $this->assertDatabaseHas('items', ['id' => $oldStock->id, 'condition' => 'Good', 'quantity' => 8]);
        $this->assertDatabaseHas('items', ['id' => $newStock->id, 'condition' => 'New', 'quantity' => 5]);
        $this->assertDatabaseCount('items', 2);
    }

    private function createUser(string $username, string $role = 'Viewer'): User
    {
        return User::create([
            'name' => 'Stock Integrity Test User',
            'username' => $username,
            'email' => "{$username}@example.com",
            'password' => 'CurrentPassword1!',
            'role' => $role,
            'is_active' => true,
        ]);
    }
}
