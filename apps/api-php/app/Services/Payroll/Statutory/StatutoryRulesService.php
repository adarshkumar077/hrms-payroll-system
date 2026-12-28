<?php

namespace App\Services\Payroll\Statutory;

use App\Exceptions\ApiException;
use App\Models\StatutoryRuleSet;
use Carbon\CarbonImmutable;

/** Port of apps/api/src/payroll/statutory/statutory-rules.service.ts. */
class StatutoryRulesService
{
    /**
     * Active rules for a company and FY; built-in defaults when no (active) row exists. A stored
     * row that fails validation is a 400 (never silently replaced by defaults).
     *
     * @return array{rules:array,source:string,verifyWithCA:bool,id?:string,updatedAt?:\DateTimeInterface}
     */
    public function getRules(string $companyId, string $financialYear): array
    {
        $row = StatutoryRuleSet::where('company_id', $companyId)->where('financial_year', $financialYear)->first();
        if (! $row || ! $row->is_active) {
            return ['rules' => Defaults::rules($financialYear), 'source' => 'DEFAULT', 'verifyWithCA' => true];
        }
        try {
            $rules = RulesParser::parse($row->rules);
        } catch (StatutoryRulesError $e) {
            throw new ApiException(400, "Statutory rules for FY {$financialYear} are invalid: ".$e->getMessage());
        }
        $rules['financialYear'] = $financialYear;

        return [
            'rules' => $rules,
            'source' => 'DATABASE',
            'verifyWithCA' => $row->verify_with_ca || $rules['verifyWithCA'],
            'id' => $row->id,
            'updatedAt' => $row->updated_at,
        ];
    }

    public function getRulesForMonth(string $companyId, int $year, int $month): array
    {
        return $this->getRules($companyId, Common::financialYearOf($year, $month));
    }

    /** Read-only view for the payroll settings screen (GET /payroll/statutory-rules). */
    public function view(string $companyId, ?string $financialYear = null): array
    {
        $now = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'));
        $current = Common::financialYearOf($now->year, $now->month);
        $fy = ($financialYear !== null && preg_match('/^\d{4}-\d{2}$/', $financialYear)) ? $financialYear : $current;
        $rows = StatutoryRuleSet::where('company_id', $companyId)->orderBy('financial_year')->pluck('financial_year')->all();
        $years = array_values(array_unique([...Defaults::DEFAULT_FINANCIAL_YEARS, ...$rows, $current]));
        sort($years, SORT_STRING);
        $resolved = $this->getRules($companyId, $fy);

        return [
            'financialYear' => $fy,
            'currentFinancialYear' => $current,
            'availableYears' => $years,
            'source' => $resolved['source'],
            'verifyWithCA' => $resolved['verifyWithCA'],
            'updatedAt' => $resolved['updatedAt'] ?? null,
            'ptStates' => Defaults::PT_STATE_CODES,
            'rules' => $resolved['rules'],
        ];
    }

    /** Idempotently create the default rule sets for a company (seed-rules.ts). Returns rows created. */
    public function seedDefaults(string $companyId): int
    {
        $created = 0;
        foreach (Defaults::all() as $rules) {
            if (StatutoryRuleSet::where('company_id', $companyId)->where('financial_year', $rules['financialYear'])->exists()) {
                continue;
            }
            StatutoryRuleSet::create([
                'company_id' => $companyId,
                'financial_year' => $rules['financialYear'],
                'rules' => $rules,
                'verify_with_ca' => true,
                'notes' => 'Seeded defaults — verify with your CA before go-live.',
            ]);
            $created++;
        }

        return $created;
    }
}
