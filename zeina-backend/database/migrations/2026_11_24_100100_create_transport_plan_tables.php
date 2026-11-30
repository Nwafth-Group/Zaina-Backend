<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport_plans', function (Blueprint $table) {
            $table->id();
            $table->date('service_date')->unique();
            $table->dateTime('generated_at')->nullable();
            $table->json('stats')->nullable();
            $table->json('issues')->nullable();
            $table->timestamps();
        });

        Schema::create('transport_trips', function (Blueprint $table) {
            $table->id();
            $table->date('service_date')->index();
            $table->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->unsignedInteger('sequence')->default(1);
            $table->time('planned_start_time');
            $table->time('planned_end_time');
            $table->unsignedInteger('max_load')->default(0);
            $table->unsignedInteger('drive_minutes')->default(0);
            $table->enum('status', ['planned', 'frozen', 'in_progress', 'completed'])->default('planned');
            $table->timestamps();
        });

        Schema::create('transport_trip_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transport_trip_id')->constrained('transport_trips')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->enum('location_type', ['depot', 'customer']);
            $table->foreignId('departure_point_id')->nullable()->constrained('departure_points')->nullOnDelete();
            $table->foreignId('customer_address_id')->nullable()->constrained('customer_addresses')->nullOnDelete();
            $table->string('label')->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->time('planned_arrival_time');
            $table->time('planned_departure_time');
            $table->unsignedInteger('load_after')->default(0);
            $table->timestamps();
        });

        Schema::create('transport_legs', function (Blueprint $table) {
            $table->id();
            $table->date('service_date')->index();
            $table->string('leg_key');
            $table->foreignId('worker_id')->constrained('workers')->cascadeOnDelete();
            $table->enum('type', ['outbound', 'transfer', 'return']);
            $table->foreignId('from_booking_id')->nullable()->constrained('bookings')->cascadeOnDelete();
            $table->foreignId('to_booking_id')->nullable()->constrained('bookings')->cascadeOnDelete();
            $table->string('origin_key');
            $table->string('destination_key');
            $table->time('pickup_earliest');
            $table->time('pickup_latest');
            $table->time('dropoff_earliest');
            $table->time('dropoff_latest');
            $table->enum('status', ['planned', 'unserved'])->default('planned');
            $table->string('unserved_reason')->nullable();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->foreignId('transport_trip_id')->nullable()->constrained('transport_trips')->nullOnDelete();
            $table->foreignId('pickup_stop_id')->nullable()->constrained('transport_trip_stops')->nullOnDelete();
            $table->foreignId('dropoff_stop_id')->nullable()->constrained('transport_trip_stops')->nullOnDelete();
            $table->time('planned_pickup_time')->nullable();
            $table->time('planned_dropoff_time')->nullable();
            $table->unsignedInteger('pickup_order')->nullable();
            $table->unsignedInteger('dropoff_order')->nullable();
            $table->timestamps();

            $table->unique(['service_date', 'leg_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_legs');
        Schema::dropIfExists('transport_trip_stops');
        Schema::dropIfExists('transport_trips');
        Schema::dropIfExists('transport_plans');
    }
};
