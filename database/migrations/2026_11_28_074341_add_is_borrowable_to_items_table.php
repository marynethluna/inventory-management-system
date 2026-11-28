<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->boolean('is_borrowable')->default(true);
        });

        DB::table('items')
            ->whereIn('name', [
                'Bond Paper (A4)',
                'Whiteboard Marker (box of 12)',
                'Printer Ink Cartridge (Black)',
            ])
            ->update(['is_borrowable' => false]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('is_borrowable');
        });
    }
};
