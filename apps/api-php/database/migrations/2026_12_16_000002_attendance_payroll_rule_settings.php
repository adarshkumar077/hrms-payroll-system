<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Company settings for the rules approved in December 2026 (docs/ATTENDANCE-PAYROLL-RULES.md).
 * Only the old defaults are replaced; a value a company already changed is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $set = function (string $key, mixed $value, array $replaceOld = [], string $group = 'payroll') use ($companyId) {
                $current = Settings::get($companyId, $key);
                if ($current === null || in_array($current, $replaceOld, true)) {
                    Settings::put($companyId, $key, $value, null, $group);
                }
            };
            $set('incentive.amount', 500, [0], 'incentive');
            $set('incentive.max_late_marks', 2, [0], 'incentive');
            $set('payroll.pf_fixed_amount', 3600);
            $set('payroll.tds_percent', 1);
            $set('payroll.tds_base', 'earnings');
            $set('attendance.ulob_warning_at', 3, [], 'attendance');
            $set('attendance.ulob_penalty_from', 4, [], 'attendance');
            $set('attendance.ulob_penalty_extra_days', 1, [], 'attendance');
            $set('attendance.retention_months', 6, [], 'attendance');
        }
    }

    public function down(): void {}
};
