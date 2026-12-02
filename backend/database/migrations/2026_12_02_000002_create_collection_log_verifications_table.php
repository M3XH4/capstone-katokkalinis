<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_log_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_log_id')
                ->unique()
                ->constrained('collection_logs')
                ->cascadeOnDelete();
            $table->string('status', 30)->default('pending')->index(); // pending, verified, flagged
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('flagged_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_log_verifications');
    }
};
