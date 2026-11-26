<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryArchiveFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_filter_returns_only_archived_items_for_current_and_legacy_query_parameters(): void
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

        Item::create([
            'name' => 'Active item',
            'category_id' => $category->id,
            'quantity' => 5,
            'is_active' => true,
        ]);
        Item::create([
            'name' => 'Archived item',
            'category_id' => $category->id,
            'quantity' => 3,
            'is_active' => false,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/items')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'Active item');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/items?archivedOnly=true')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'Archived item');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/items?includeArchived=true')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'Archived item');
    }
}
