<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The one gathering point a whole team boards at and is brought back to.
        Schema::table('teams', function (Blueprint $table) {
            $table->foreignId('departure_point_id')->nullable()->constrained('departure_points')->nullOnDelete();
        });

        // Decisions a dispatcher took by hand. The planner obeys them on every replan.
        Schema::create('transport_leg_overrides', function (Blueprint $table) {
            $table->id();
            $table->date('service_date');
            $table->string('leg_key');
            // vehicle: this worker rides this bus. external: arranged outside the buses (taxi, own way).
            $table->string('mode', 20);
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->cascadeOnDelete();
            // How many minutes later than the rules allow the dispatcher accepted for this worker.
            $table->unsignedInteger('allow_minutes')->default(0);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['service_date', 'leg_key']);
        });

        Schema::table('transport_legs', function (Blueprint $table) {
            $table->string('status', 20)->default('planned')->change();
            $table->string('manual_mode', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transport_legs', function (Blueprint $table) {
            $table->dropColumn('manual_mode');
        });

        Schema::dropIfExists('transport_leg_overrides');

        Schema::table('teams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('departure_point_id');
        });
    }
};
