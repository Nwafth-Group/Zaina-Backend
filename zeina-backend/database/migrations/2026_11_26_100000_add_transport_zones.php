<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the buses of a zone start from and come back to.
        Schema::table('service_zones', function (Blueprint $table) {
            $table->foreignId('departure_point_id')->nullable()->constrained('departure_points')->nullOnDelete();
        });

        // The zone a bus (and its driver) works in. Empty: the bus may work anywhere.
        Schema::table('vehicles', function (Blueprint $table) {
            $table->foreignId('service_zone_id')->nullable()->constrained('service_zones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_zone_id');
        });

        Schema::table('service_zones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('departure_point_id');
        });
    }
};
