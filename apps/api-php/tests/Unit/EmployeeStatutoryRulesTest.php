<?php

namespace Tests\Unit;

use App\Services\Employees\Payroll\Statutory;
use App\Services\Payroll\Statutory\Defaults;
use PHPUnit\Framework\TestCase;

/** Regression: open-ended top tax slab (upTo: null) must be accepted by the employees-module parser. */
class EmployeeStatutoryRulesTest extends TestCase
{
    public function test_default_rules_with_open_ended_slab_parse(): void
    {
        foreach (Defaults::all() as $fy => $rules) {
            $json = json_decode(json_encode($rules), true);
            $parsed = Statutory::parseRules($json);
            $this->assertIsArray($parsed, "FY $fy");
        }
    }
}
