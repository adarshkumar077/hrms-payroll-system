<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * attendance_records.status_override: true when Super Admin / HR set the day's status by hand.
 * The late-mark cycle and hour-based status rules never change an overridden day
 * (docs/ATTENDANCE-PAYROLL-RULES.md §3). Existing hand corrections are back-filled from the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_records', 'status_override')) {
            DB::statement('ALTER TABLE "attendance_records" ADD COLUMN "status_override" BOOLEAN NOT NULL DEFAULT false');
        }
        DB::statement(<<<'SQL'
            UPDATE "attendance_records" r SET "status_override" = true
            WHERE EXISTS (
                SELECT 1 FROM "attendance_audit_logs" l
                WHERE l."record_id" = r."id" AND l."action" = 'CORRECT'
            )
        SQL);
    }

    public function down(): void
    {
        // Keep the column: dropping it would silently undo Super Admin corrections.
    }
};
