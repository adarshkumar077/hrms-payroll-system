<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Company\UpdateCompanyRequest;
use App\Http\Requests\Company\UpdatePolicyRequest;
use App\Http\Requests\Company\UpdateSettingsBulkRequest;
use App\Http\Requests\Company\UpsertSettingRequest;
use App\Services\Company\CompanyService;
use App\Support\AuthUser;
use Illuminate\Http\Request;

/** Port of apps/api/src/company/company.controller.ts. */
class CompanyController extends Controller
{
    public function __construct(private readonly CompanyService $company) {}

    public function show(Request $request)
    {
        return $this->respond($this->company->getCompany(AuthUser::of($request)->companyId));
    }

    public function details(Request $request)
    {
        return $this->respond($this->company->getCompanyPublic(AuthUser::of($request)->companyId));
    }

    public function update(UpdateCompanyRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->company->updateCompany($u->companyId, $u->id, $request->dto()));
    }

    /** PUT /company/logo: body is not validated (no DTO in Nest). */
    public function updateLogo(Request $request)
    {
        $u = AuthUser::of($request);
        $body = json_decode($request->getContent(), true);
        $logo = is_array($body) ? ($body['logoUrl'] ?? null) : null;

        return $this->respond($this->company->updateCompany($u->companyId, $u->id, $logo === null ? [] : ['logoUrl' => $logo]));
    }

    public function settings(Request $request)
    {
        return $this->respond($this->company->getSettings(AuthUser::of($request)->companyId, $this->group($request)));
    }

    public function publicSettings(Request $request)
    {
        return $this->respond($this->company->getPublicSettings(AuthUser::of($request)->companyId, $this->group($request)));
    }

    public function updateSettingsBulk(UpdateSettingsBulkRequest $request)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->company->updateSettingsBulk($u->companyId, $u->id, $request->rawSettings()));
    }

    public function upsertSetting(UpsertSettingRequest $request, string $key)
    {
        $u = AuthUser::of($request);
        $dto = $request->dto();

        return $this->respond($this->company->upsertSetting($u->companyId, $u->id, $key, $request->rawValue(), $dto['label'] ?? null, $dto['group'] ?? null));
    }

    public function policies(Request $request)
    {
        return $this->respond($this->company->getPolicies(AuthUser::of($request)->companyId));
    }

    public function updatePolicy(UpdatePolicyRequest $request, string $code)
    {
        $u = AuthUser::of($request);

        return $this->respond($this->company->updatePolicy($u->companyId, $u->id, $code, $request->dto()));
    }

    private function group(Request $request): ?string
    {
        $g = $request->query('group');

        return is_string($g) && $g !== '' ? $g : null;
    }
}
