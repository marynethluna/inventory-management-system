<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryReportGroupingTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_reports_group_variants_and_filter_by_group_stock_status(): void
    {
        $administrator = User::create([
            'name' => 'Inventory Report Administrator',
            'username' => 'inventory-report-admin',
            'email' => 'inventory-report-admin@example.com',
            'password' => 'CurrentPassword1!',
            'role' => 'Administrator',
            'is_active' => true,
        ]);
        $category = Category::create(['name' => 'Report equipment']);

        foreach ([
            ['name' => 'USB Keyboard', 'condition' => 'New', 'quantity' => 15, 'minimum_stock' => 10],
            ['name' => 'USB Keyboard', 'condition' => 'Needs Repair', 'quantity' => 0, 'minimum_stock' => 10],
            ['name' => 'HDMI Cable', 'condition' => 'Good', 'quantity' => 4, 'minimum_stock' => 5],
            ['name' => 'HDMI Cable', 'condition' => 'Fair', 'quantity' => 0, 'minimum_stock' => 5],
            ['name' => 'Old Projector', 'condition' => 'Good', 'quantity' => 0, 'minimum_stock' => 4],
            ['name' => 'Old Projector', 'condition' => 'Fair', 'quantity' => 0, 'minimum_stock' => 4],
        ] as $variant) {
            Item::create([
                'name' => $variant['name'],
                'category_id' => $category->id,
                'quantity' => $variant['quantity'],
                'unit' => 'pcs',
                'minimum_stock' => $variant['minimum_stock'],
                'location' => 'Computer Laboratory',
                'condition' => $variant['condition'],
                'is_active' => true,
            ]);
        }

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=inventory')
            ->assertOk()
            ->assertJsonCount(6, 'rows')
            ->assertJsonPath('summary.totalItems', 3)
            ->assertJsonPath('summary.totalQuantity', 19)
            ->assertJsonPath('summary.lowStock', 1)
            ->assertJsonPath('summary.outOfStock', 1);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=low')
            ->assertOk()
            ->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.name', 'HDMI Cable')
            ->assertJsonPath('summary.totalItems', 1)
            ->assertJsonPath('summary.totalQuantity', 4)
            ->assertJsonPath('summary.lowStock', 1);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/reports?type=available')
            ->assertOk()
            ->assertJsonCount(4, 'rows')
            ->assertJsonPath('summary.totalItems', 2)
            ->assertJsonPath('summary.totalQuantity', 19);
    }
}
