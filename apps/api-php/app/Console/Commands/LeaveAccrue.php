<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Leave\LeaveService;
use Illuminate\Console\Command;

/**
 * Monthly EL accrual / yearly carry-forward for every company. Node has no cron for these (HR
 * triggers POST /leave/accrual/run and /leave/carry-forward/run), so they are NOT scheduled; run
 * from a cPanel cron if wanted:  php artisan leave:accrue   |   php artisan leave:accrue --carry-forward=2026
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
