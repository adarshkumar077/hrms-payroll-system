<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Leave\LeaveService;
use Illuminate\Console\Command;

/**
 * Monthly PL accrual (scheduled in routes/console.php: 1st of the month 00:30 IST; idempotent per
 * employee per month) or, with --carry-forward=YEAR, the yearly carry-forward (run by hand):
 *   php artisan leave:accrue   |   php artisan leave:accrue --carry-forward=2026
 */
class LeaveAccrue extends Command
{
    protected $signature = 'leave:accrue {--carry-forward= : run carry-forward from this year instead of accrual}';

    protected $description = 'Run the leave monthly accrual (or the carry-forward) for all companies';

    public function handle(LeaveService $leave): int
    {
        foreach (Company::query()->pluck('id') as $companyId) {
            $from = $this->option('carry-forward');
            $r = $from !== null && $from !== ''
                ? $leave->runCarryForward($companyId, (int) $from)
                : $leave->runMonthlyAccrual($companyId);
            $this->info($companyId.': '.(isset($r['results']) ? count($r['results']).' employee(s)' : json_encode($r)));
        }

        return self::SUCCESS;
    }
}
