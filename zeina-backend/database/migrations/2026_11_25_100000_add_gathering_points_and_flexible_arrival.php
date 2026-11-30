<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where each worker boards the bus and is brought back to. Empty means the company depot.
        Schema::table('workers', function (Blueprint $table) {
            $table->foreignId('departure_point_id')->nullable()->constrained('departure_points')->nullOnDelete();
        });

        // The worker may arrive any time inside the customer's shift instead of at a fixed minute.
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('flexible_arrival')->default(false);
        });

        // The booking times each leg was planned for (they move for flexible-arrival bookings).
        Schema::table('transport_legs', function (Blueprint $table) {
            $table->time('service_start')->nullable();
            $table->time('service_end')->nullable();
        });

        // Stops can now also be worker gathering points ("point").
        Schema::table('transport_trip_stops', function (Blueprint $table) {
            $table->string('location_type', 20)->change();
        });
    }

    public function down(): void
    {
        Schema::table('transport_legs', function (Blueprint $table) {
            $table->dropColumn(['service_start', 'service_end']);
        });

        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('flexible_arrival');
        });

        Schema::table('workers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('departure_point_id');
        });
    }
};
