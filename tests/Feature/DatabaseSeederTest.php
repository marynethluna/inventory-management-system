<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_items_use_the_corrected_categories_and_storage_places(): void
    {
        $this->configureInitialAdministrator();
        $this->seed(DatabaseSeeder::class);
        $projectors = Category::where('name', 'Projectors')->firstOrFail();

        $administrator = User::where('username', 'setup-admin')->firstOrFail();
        $this->assertTrue(Hash::check('BootstrapPassword7!', $administrator->password));

        $this->assertDatabaseHas('items', [
            'name' => 'Bond Paper (A4)',
            'location' => 'Supply Room',
            'is_borrowable' => false,
        ]);
        $this->assertDatabaseHas('items', [
            'name' => 'Whiteboard Marker (box of 12)',
            'location' => 'Supply Room',
            'is_borrowable' => false,
        ]);
        $this->assertDatabaseHas('items', [
            'name' => 'Printer Ink Cartridge (Black)',
            'is_borrowable' => false,
        ]);
        $this->assertDatabaseHas('items', [
            'name' => 'Network Laser Printer',
            'is_borrowable' => true,
        ]);
        $this->assertDatabaseHas('items', [
            'name' => 'HDMI Cable 1.5m',
            'category_id' => $projectors->id,
            'location' => 'AV Room',
        ]);
    }

    public function test_seeder_requires_custom_administrator_credentials_when_no_administrator_exists(): void
    {
        Config::set('auth.initial_admin', [
            'name' => null,
            'username' => null,
            'email' => null,
            'password' => null,
        ]);

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('The seeder should not create a default Administrator account.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Set INITIAL_ADMIN_NAME, INITIAL_ADMIN_USERNAME, INITIAL_ADMIN_EMAIL, and INITIAL_ADMIN_PASSWORD before running the database seeder.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_rejects_an_initial_administrator_password_shorter_than_eight_characters(): void
    {
        $this->configureInitialAdministrator('short');

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('The seeder should reject an Administrator password shorter than eight characters.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('password', $exception->errors());
        }

        $this->assertDatabaseCount('users', 0);
    }

    private function configureInitialAdministrator(string $password = 'BootstrapPassword7!'): void
    {
        Config::set('auth.initial_admin', [
            'name' => 'Configured Administrator',
            'username' => 'setup-admin',
            'email' => 'setup-admin@example.com',
            'password' => $password,
        ]);
    }
}
