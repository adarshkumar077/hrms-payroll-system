<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paid leave (PL) rules approved in December 2026 (docs/ATTENDANCE-PAYROLL-RULES.md §5):
 *  - attendance_records.leave_application_id: the approved leave that wrote this PL / ULOB row, so a
 *    cancel / withdraw can remove exactly the rows it created;
 *  - leave_ledger.period (YYYY-MM): the month an ACCRUAL credit is for; a unique index makes the
 *    monthly accrual idempotent per employee per month;
 *  - the earned-leave type becomes code PL ("Paid Leave"): a company that has EL and no PL has EL
 *    renamed in place (same id, so balances and history are kept);
 *  - probation is 6 completed months (old default 7), then 6 PL, then +1 a month.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_records', 'leave_application_id')) {
            DB::statement('ALTER TABLE "attendance_records" ADD COLUMN "leave_application_id" TEXT');
            DB::statement('CREATE INDEX IF NOT EXISTS "attendance_records_leave_application_id_idx" ON "attendance_records"("leave_application_id")');
        }
        if (! Schema::hasColumn('leave_ledger', 'period')) {
            DB::statement('ALTER TABLE "leave_ledger" ADD COLUMN "period" TEXT');
        }
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS "leave_ledger_accrual_period_key"
            ON "leave_ledger"("employee_id", "leave_type_id", "period")
            WHERE "entry_type" = 'ACCRUAL' AND "period" IS NOT NULL
        SQL);

        DB::statement(<<<'SQL'
            UPDATE "leave_types" t SET "code" = 'PL', "name" = 'Paid Leave', "updated_at" = CURRENT_TIMESTAMP
            WHERE t."code" = 'EL'
              AND NOT EXISTS (SELECT 1 FROM "leave_types" p WHERE p."company_id" = t."company_id" AND p."code" = 'PL')
        SQL);

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $set = function (string $key, mixed $value, array $replaceOld = []) use ($companyId) {
                $current = Settings::get($companyId, $key);
                if ($current === null || in_array($current, $replaceOld, true)) {
                    Settings::put($companyId, $key, $value, null, 'leave');
                }
            };
            $set('leave.probation_months', 6, [7]);
            $set('leave.credit_at_probation_end', 6);
            $set('leave.monthly_credit_after', 1);
            $set('leave.pl_max_per_month', 1);
        }
    }

    public function down(): void
    {
        // Keep the columns and the PL code: dropping them would lose leave/attendance links.
    }
};
