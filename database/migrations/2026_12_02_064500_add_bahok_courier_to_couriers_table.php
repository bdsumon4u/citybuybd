<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('couriers')) {
            return;
        }

        $exists = DB::table('couriers')
            ->where('id', 14)
            ->orWhereRaw('LOWER(name) = ?', ['bahok'])
            ->exists();

        if (! $exists) {
            $now = now();

            DB::table('couriers')->insert([
                'id' => 14,
                'name' => 'Bahok',
                'city_av' => null,
                'zone_av' => null,
                'charge' => 100,
                'status' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('couriers')) {
            return;
        }

        DB::table('couriers')
            ->where('id', 14)
            ->whereRaw('LOWER(name) = ?', ['bahok'])
            ->delete();
    }
};
