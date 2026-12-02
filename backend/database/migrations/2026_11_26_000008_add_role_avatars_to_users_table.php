<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'role_avatars')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('role_avatars')->nullable()->after('avatar');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'role_avatars')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('role_avatars');
            });
        }
    }
};
