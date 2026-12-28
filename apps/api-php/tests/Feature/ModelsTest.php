<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Smoke test that the models talk to the Prisma-created schema (cuid ids, enums, money, arrays). */
class ModelsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_core_models_round_trip_and_serialize_like_prisma(): void
    {
        $company = Company::create(['name' => 'Acme']);
        $this->assertSame(25, strlen($company->id));
        $this->assertStringStartsWith('c', $company->id);

        $role = Role::create(['company_id' => $company->id, 'code' => 'ADMIN', 'name' => 'Admin']);
        $this->assertSame('ADMIN', $role->fresh()->code);

        $emp = Employee::create([
            'company_id' => $company->id, 'employee_code' => 'E1', 'first_name' => 'A',
            'joined_at' => '2026-01-05 00:00:00',
        ]);
        $h = Holiday::create([
            'company_id' => $company->id, 'name' => 'Diwali', 'date' => '2026-11-08',
            'departments' => ['Eng', 'Ops "x"'],
        ]);
        $this->assertSame(['Eng', 'Ops "x"'], $h->fresh()->departments);

        $run = PayrollRun::create(['company_id' => $company->id, 'year' => 2026, 'month' => 4]);
        PayrollLine::create([
            'payroll_run_id' => $run->id, 'company_id' => $company->id, 'employee_id' => $emp->id,
            'earnings_json' => ['basic' => 100], 'deductions_json' => [],
            'gross_earnings' => '45000.5', 'total_deductions' => 0, 'net_pay' => 44999.999,
        ]);

        $api = $run->load('lines')->toApi();
        $line = $api['lines'][0];
        $this->assertSame(45000.5, $line['grossEarnings']);
        $this->assertSame(45000, $line['netPay']);
        $this->assertSame(['basic' => 100], $line['earningsJson']);
        $this->assertSame(4, $api['month']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $api['createdAt']);
        $this->assertSame('2026-11-08T00:00:00.000Z', $h->fresh()->toApi()['date']);
    }
}
