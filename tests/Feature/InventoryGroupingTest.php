<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryGroupingTest extends TestCase
{
    use RefreshDatabase;

    public function test_grouped_inventory_paginates_items_and_keeps_all_condition_variants_together(): void
    {
        $staff = User::create([
            'name' => 'Inventory Grouping Staff',
            'username' => 'inventory-grouping-staff',
            'email' => 'inventory-grouping-staff@example.com',
            'password' => 'CurrentPassword1!',
            'role' => 'Inventory Staff',
            'is_active' => true,
        ]);
        $category = Category::create(['name' => 'Grouped supplies']);

        foreach ([
            ['condition' => 'New', 'quantity' => 85],
            ['condition' => 'Good', 'quantity' => 2],
        ] as $variant) {
            Item::create([
                'name' => 'Bond Paper (A4)',
                'category_id' => $category->id,
                'description' => 'A4 paper stock',
                'quantity' => $variant['quantity'],
                'unit' => 'ream',
                'minimum_stock' => 25,
                'location' => 'Supply Room',
                'condition' => $variant['condition'],
                'is_borrowable' => false,
                'is_active' => true,
            ]);
        }

        Item::create([
            'name' => 'Zebra Mouse',
            'category_id' => $category->id,
            'quantity' => 3,
            'unit' => 'pcs',
            'minimum_stock' => 5,
            'location' => 'Laboratory Stockroom',
            'condition' => 'Good',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/items?groupVariants=1&limit=1&page=1')
            ->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonCount(2, 'groups.0.variants')
            ->assertJsonPath('groups.0.name', 'Bond Paper (A4)')
            ->assertJsonPath('groups.0.quantity', 87)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('pages', 2)
            ->assertJsonPath('summary.totalItems', 2)
            ->assertJsonPath('summary.totalQuantity', 90)
            ->assertJsonPath('statusCounts.Low Stock', 1);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/items?groupVariants=1&status=In%20Stock&limit=1')
            ->assertOk()
            ->assertJsonCount(2, 'groups.0.variants')
            ->assertJsonPath('groups.0.name', 'Bond Paper (A4)')
            ->assertJsonPath('total', 1);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/items?groupVariants=1&category=Unknown')
            ->assertOk()
            ->assertJsonCount(0, 'items')
            ->assertJsonCount(0, 'groups');
    }
}
