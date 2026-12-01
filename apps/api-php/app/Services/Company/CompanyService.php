<?php

namespace App\Services\Company;

use App\Exceptions\ApiException;
use App\Models\Company;
use App\Models\CompanyPolicy;
use App\Support\Audit;
use App\Support\Cuid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/company/company.service.ts. */
final class CompanyService
{
    /** DTO key => column. Nullable columns accept null; name/timezone/currency do not (Prisma rejects). */
    private const COMPANY_FIELDS = [
        'name' => 'name', 'legalName' => 'legal_name', 'registrationNo' => 'registration_no', 'gstin' => 'gstin',
        'pan' => 'pan', 'email' => 'email', 'phone' => 'phone', 'website' => 'website',
        'addressLine1' => 'address_line1', 'addressLine2' => 'address_line2', 'city' => 'city', 'state' => 'state',
        'country' => 'country', 'pincode' => 'pincode', 'timezone' => 'timezone', 'currency' => 'currency',
        'logoUrl' => 'logo_url',
    ];

    private const NOT_NULL = ['name', 'timezone', 'currency'];

    public function getCompany(string $companyId): Company
    {
        $company = Company::find($companyId);
        if (! $company) {
            throw new ApiException(404, 'Company not found');
        }

        return $company;
    }

    /** Company card for employees, filtered by `company.field_visibility`. @return array<string,mixed> */
    public function getCompanyPublic(string $companyId): array
    {
        $c = $this->getCompany($companyId);
        $byKey = [];
        foreach (DB::table('company_settings')->where('company_id', $companyId)->where('group', 'company_profile')->get() as $s) {
            $byKey[$s->key] = json_decode($s->value, false);
        }
        $visibility = $byKey['company.field_visibility'] ?? null;
        $visibility = is_object($visibility) ? (array) $visibility : [];
        $show = fn (string $field, bool $fallback = true) => ! array_key_exists($field, $visibility)
            ? $fallback
            : ! in_array($visibility[$field], [false, null, 0, 0.0, ''], true);
        $s = fn (string $key, mixed $default) => $byKey[$key] ?? $default;

        $out = ['id' => $c->id];
        if ($show('name')) {
            $out['name'] = $c->name;
        }
        if ($show('legalName')) {
            $out['legalName'] = $c->legal_name;
        }
        if ($show('email')) {
            $out['email'] = $c->email;
        }
        if ($show('phone')) {
            $out['phone'] = $c->phone;
        }
        if ($show('website')) {
            $out['website'] = $c->website;
        }
        if ($show('address')) {
            $out['addressLine1'] = $c->address_line1;
            $out['addressLine2'] = $c->address_line2;
            $out['city'] = $c->city;
            $out['state'] = $c->state;
            $out['country'] = $c->country;
            $out['pincode'] = $c->pincode;
        }
        if ($show('logo')) {
            $out['logoUrl'] = $c->logo_url;
        }
        if ($show('gstin')) {
            $out['gstin'] = $c->gstin;
        }
        if ($show('pan')) {
            $out['pan'] = $c->pan;
        }
        if ($show('registrationNo')) {
            $out['registrationNo'] = $c->registration_no;
        }
        if ($show('timezone')) {
            $out['timezone'] = $c->timezone;
        }
        if ($show('currency')) {
            $out['currency'] = $c->currency;
        }
        if ($show('cin')) {
            $out['cin'] = $s('company.cin', '');
        }
        if ($show('industry')) {
            $out['industry'] = $s('company.industry', '');
        }
        if ($show('companyType')) {
            $out['companyType'] = $s('company.company_type', '');
        }
        if ($show('foundedDate')) {
            $out['foundedDate'] = $s('company.founded_date', '');
        }
        if ($show('description')) {
            $out['description'] = $s('company.description', '');
        }
        if ($show('branches')) {
            $out['branches'] = $s('company.branches', []);
        }
        if ($show('contactNumbers')) {
            $out['contactNumbers'] = $s('company.contact_numbers', []);
        }
        if ($show('socialLinks')) {
            $out['socialLinks'] = $s('company.social_links', new \stdClass);
        }
        if ($show('bankDetails')) {
            $out['bankDetails'] = $s('company.bank_details', new \stdClass);
        }
        if ($show('upi')) {
            $out['upi'] = $s('company.upi', '');
        }

        return $out;
    }

    /** @param array<string,mixed> $dto validated DTO (only keys the client sent) */
    public function updateCompany(string $companyId, string $actorId, array $dto): Company
    {
        $company = Company::find($companyId);
        if (! $company) {
            throw new ApiException(404, 'Record not found.');
        }
        foreach ($dto as $key => $value) {
            if (! isset(self::COMPANY_FIELDS[$key]) || $value === null && in_array($key, self::NOT_NULL, true)) {
                if ($value === null && in_array($key, self::NOT_NULL, true)) {
                    throw new ApiException(400, 'Invalid request.');
                }

                continue;
            }
            $company->{self::COMPANY_FIELDS[$key]} = $value;
        }
        $company->updated_at = now('UTC');
        $company->save();
        Audit::log($companyId, 'UPDATE', 'Company', $companyId, $actorId, ['fields' => array_keys($dto)]);

        return $company->refresh();
    }

    /** @return array<int,array<string,mixed>> */
    public function getSettings(string $companyId, ?string $group = null): array
    {
        $q = DB::table('company_settings')->where('company_id', $companyId);
        if ($group) {
            $q->where('group', $group);
        }

        return $q->orderBy('group')->orderBy('key')->get()->map(fn ($r) => self::settingToApi($r))->all();
    }

    /** @return array<int,array<string,mixed>> */
    public function getPublicSettings(string $companyId, ?string $group = null): array
    {
        $allowed = ['attendance', 'holidays', 'leave'];
        $blocked = ['attendance.qr_secret'];

        return array_values(array_filter(
            $this->getSettings($companyId, $group),
            fn ($row) => in_array($row['group'], $allowed, true) && ! in_array($row['key'], $blocked, true),
        ));
    }

    /**
     * @param  mixed  $value  decoded with objects preserved (stdClass) so `{}` survives
     * @return array<string,mixed>
     */
    public function upsertSetting(string $companyId, string $actorId, string $key, mixed $value, ?string $label = null, ?string $group = null): array
    {
        if ($value === null) {
            throw new ApiException(400, 'Invalid request.');
        }
        $now = now('UTC');
        $json = json_encode($value);
        $existing = DB::table('company_settings')->where('company_id', $companyId)->where('key', $key)->first();
        if ($existing) {
            $upd = ['value' => $json, 'updated_by' => $actorId, 'updated_at' => $now];
            if ($label) {
                $upd['label'] = $label;
            }
            if ($group) {
                $upd['group'] = $group;
            }
            DB::table('company_settings')->where('id', $existing->id)->update($upd);
            $id = $existing->id;
        } else {
            $id = Cuid::generate();
            DB::table('company_settings')->insert([
                'id' => $id, 'company_id' => $companyId, 'key' => $key, 'value' => $json,
                'label' => $label ?? $key, 'group' => $group ?? 'general', 'updated_by' => $actorId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        Audit::log($companyId, $existing ? 'UPDATE' : 'CREATE', 'CompanySetting', $id, $actorId, [
            'key' => $key, 'value' => json_decode($json, true),
        ]);

        return self::settingToApi(DB::table('company_settings')->where('id', $id)->first());
    }

    /**
     * @param  object  $settings  decoded JSON object (stdClass)
     * @return array<int,array<string,mixed>>
     */
    public function updateSettingsBulk(string $companyId, string $actorId, object $settings): array
    {
        $results = [];
        foreach ((array) $settings as $key => $value) {
            $results[] = $this->upsertSetting($companyId, $actorId, (string) $key, $value);
        }
        Audit::log($companyId, 'SETTINGS_CHANGE', 'CompanySetting', null, $actorId, ['keys' => array_map('strval', array_keys((array) $settings))]);

        return $results;
    }

    /** @return CompanyPolicy[] */
    public function getPolicies(string $companyId): array
    {
        return CompanyPolicy::where('company_id', $companyId)->orderBy('code')->get()->all();
    }

    /** @param array<string,mixed> $dto */
    public function updatePolicy(string $companyId, string $actorId, string $code, array $dto): CompanyPolicy
    {
        $existing = CompanyPolicy::where('company_id', $companyId)->where('code', $code)->first();
        if (! $existing) {
            throw new ApiException(404, 'Policy not found');
        }
        foreach (['title' => 'title', 'description' => 'description', 'content' => 'content', 'isEnabled' => 'is_enabled'] as $k => $col) {
            if (array_key_exists($k, $dto)) {
                if ($dto[$k] === null && in_array($k, ['title', 'isEnabled'], true)) {
                    throw new ApiException(400, 'Invalid request.');
                }
                $existing->{$col} = $dto[$k];
            }
        }
        $existing->version = $existing->version + 1;
        $existing->save();
        Audit::log($companyId, 'UPDATE', 'CompanyPolicy', $existing->id, $actorId, ['code' => $code, 'fields' => array_keys($dto)]);

        return $existing->refresh();
    }

    /** @return array<string,mixed> */
    private static function settingToApi(object $r): array
    {
        $iso = fn ($v) => $v === null ? null : CarbonImmutable::parse($v, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');

        return [
            'id' => $r->id, 'companyId' => $r->company_id, 'key' => $r->key,
            'value' => json_decode($r->value, false), 'label' => $r->label, 'group' => $r->group,
            'updatedBy' => $r->updated_by, 'createdAt' => $iso($r->created_at), 'updatedAt' => $iso($r->updated_at),
        ];
    }
}
