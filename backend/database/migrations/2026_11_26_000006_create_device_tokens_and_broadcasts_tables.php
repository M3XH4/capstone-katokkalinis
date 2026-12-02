<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('device_tokens')) {
            Schema::create('device_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('token', 255)->unique();
                $table->string('role', 50)->default('resident')->index();
                $table->unsignedBigInteger('barangay_id')->nullable()->index();
                $table->string('platform', 30)->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->index(['role', 'barangay_id']);
            });
        }

        if (!Schema::hasTable('notification_broadcasts')) {
            Schema::create('notification_broadcasts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('type', 40)->index();
                $table->string('title', 150);
                $table->text('message');
                $table->string('target_role', 50)->nullable()->index();
                $table->unsignedBigInteger('barangay_id')->nullable()->index();
                $table->json('extra_data')->nullable();
                $table->unsignedInteger('devices_targeted')->default(0);
                $table->unsignedInteger('users_notified')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_broadcasts');
        Schema::dropIfExists('device_tokens');
    }
};
