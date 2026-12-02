<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landfill_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('truck_id')->nullable()->constrained('trucks')->nullOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('collection_route_id')->nullable()->constrained('collection_routes')->nullOnDelete();
            $table->foreignId('barangay_id')->nullable()->constrained('barangays')->nullOnDelete();
            $table->date('delivery_date')->index();
            $table->string('arrival_time', 20)->nullable();
            $table->string('landfill_site', 160)->default('Pagalungan Sanitary Landfill Facility');
            $table->string('weighbridge_ticket_no', 80)->nullable()->unique();
            $table->decimal('gross_weight_tons', 10, 2)->nullable();
            $table->decimal('tare_weight_tons', 10, 2)->nullable();
            $table->decimal('net_weight_tons', 10, 2);
            $table->string('waste_category', 60)->default('Residual');
            $table->string('status', 30)->default('recorded')->index(); // recorded, verified, discrepancy
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['delivery_date', 'status']);
            $table->index(['truck_id', 'delivery_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landfill_deliveries');
    }
};
