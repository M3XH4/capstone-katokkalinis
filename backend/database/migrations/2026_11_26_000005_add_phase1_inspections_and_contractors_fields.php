<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inspections') && !Schema::hasColumn('inspections', 'photo_url')) {
            Schema::table('inspections', function (Blueprint $table) {
                $table->string('photo_url', 500)->nullable()->after('notes');
            });
        }

        if (Schema::hasTable('contractors')) {
            Schema::table('contractors', function (Blueprint $table) {
                $table->string('status', 30)->default('active')->change();
                if (!Schema::hasColumn('contractors', 'type')) {
                    $table->string('type', 80)->nullable()->after('company_name');
                }
                if (!Schema::hasColumn('contractors', 'assigned_sector')) {
                    $table->string('assigned_sector', 160)->nullable()->after('type');
                }
                if (!Schema::hasColumn('contractors', 'fleet_size')) {
                    $table->unsignedInteger('fleet_size')->nullable()->after('assigned_sector');
                }
                if (!Schema::hasColumn('contractors', 'sla_rate')) {
                    $table->string('sla_rate', 30)->nullable()->after('fleet_size');
                }
                if (!Schema::hasColumn('contractors', 'contract_expiry')) {
                    $table->string('contract_expiry', 40)->nullable()->after('status');
                }
            });
        }

        if (Schema::hasTable('feedback')) {
            Schema::table('feedback', function (Blueprint $table) {
                if (!Schema::hasColumn('feedback', 'admin_response')) {
                    $table->text('admin_response')->nullable()->after('status');
                }
                if (!Schema::hasColumn('feedback', 'responded_by')) {
                    $table->foreignId('responded_by')->nullable()->after('admin_response')->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('feedback', 'responded_at')) {
                    $table->timestamp('responded_at')->nullable()->after('responded_by');
                }
            });
        }

        if (Schema::hasTable('violations')) {
            Schema::table('violations', function (Blueprint $table) {
                if (!Schema::hasColumn('violations', 'resolution_notes')) {
                    $table->text('resolution_notes')->nullable()->after('status');
                }
                if (!Schema::hasColumn('violations', 'resolved_by')) {
                    $table->foreignId('resolved_by')->nullable()->after('resolution_notes')->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('violations', 'resolved_at')) {
                    $table->timestamp('resolved_at')->nullable()->after('resolved_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inspections') && Schema::hasColumn('inspections', 'photo_url')) {
            Schema::table('inspections', function (Blueprint $table) {
                $table->dropColumn('photo_url');
            });
        }

        if (Schema::hasTable('contractors')) {
            Schema::table('contractors', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['type', 'assigned_sector', 'fleet_size', 'sla_rate', 'contract_expiry'],
                    fn (string $c) => Schema::hasColumn('contractors', $c)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('feedback')) {
            Schema::table('feedback', function (Blueprint $table) {
                if (Schema::hasColumn('feedback', 'responded_by')) {
                    $table->dropForeign(['responded_by']);
                }
                $cols = array_values(array_filter(
                    ['admin_response', 'responded_by', 'responded_at'],
                    fn (string $c) => Schema::hasColumn('feedback', $c)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('violations')) {
            Schema::table('violations', function (Blueprint $table) {
                if (Schema::hasColumn('violations', 'resolved_by')) {
                    $table->dropForeign(['resolved_by']);
                }
                $cols = array_values(array_filter(
                    ['resolution_notes', 'resolved_by', 'resolved_at'],
                    fn (string $c) => Schema::hasColumn('violations', $c)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
