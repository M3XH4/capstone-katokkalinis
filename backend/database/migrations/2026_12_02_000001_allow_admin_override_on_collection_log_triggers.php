<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_collection_logs_prevent_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_collection_logs_prevent_delete');

            DB::unprepared('
                CREATE TRIGGER trg_collection_logs_prevent_update
                BEFORE UPDATE ON collection_logs
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@kk_admin_weight_override, 0) != 1 AND OLD.is_finalized = 1 THEN
                        SIGNAL SQLSTATE "45000"
                        SET MESSAGE_TEXT = "Immutable audit policy: finalized collection logs cannot be modified.";
                    END IF;
                END
            ');

            DB::unprepared('
                CREATE TRIGGER trg_collection_logs_prevent_delete
                BEFORE DELETE ON collection_logs
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@kk_admin_weight_override, 0) != 1 THEN
                        SIGNAL SQLSTATE "45000"
                        SET MESSAGE_TEXT = "Immutable audit policy: collection logs cannot be deleted.";
                    END IF;
                END
            ');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_collection_logs_prevent_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_collection_logs_prevent_delete');

            DB::unprepared('
                CREATE TRIGGER trg_collection_logs_prevent_update
                BEFORE UPDATE ON collection_logs
                FOR EACH ROW
                BEGIN
                    IF OLD.is_finalized = 1 THEN
                        SIGNAL SQLSTATE "45000"
                        SET MESSAGE_TEXT = "Immutable audit policy: finalized collection logs cannot be modified.";
                    END IF;
                END
            ');

            DB::unprepared('
                CREATE TRIGGER trg_collection_logs_prevent_delete
                BEFORE DELETE ON collection_logs
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE "45000"
                    SET MESSAGE_TEXT = "Immutable audit policy: collection logs cannot be deleted.";
                END
            ');
        }
    }
};
