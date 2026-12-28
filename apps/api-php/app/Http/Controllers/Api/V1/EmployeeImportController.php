<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\EmployeeImport\EmployeeImportService;
use App\Support\AuthUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/employee-import/employee-import.controller.ts. */
class EmployeeImportController extends Controller
{
    public function __construct(private readonly EmployeeImportService $svc) {}

    public function template()
    {
        return new Response($this->svc->template(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="eitf-employee-import-template.xlsx"',
        ]);
    }

    public function preview(Request $request)
    {
        return $this->respond($this->svc->preview(AuthUser::of($request), $this->upload($request)), 201);
    }

    public function commit(Request $request)
    {
        $jobId = $request->input('jobId');
        $confirmed = $request->input('backupConfirmed');

        return $this->respond($this->svc->commit(AuthUser::of($request), $this->upload($request), is_scalar($jobId) ? (string) $jobId : '', $confirmed === 'true' || $confirmed === true), 201);
    }

    public function jobs(Request $request)
    {
        return $this->respond($this->svc->listJobs(AuthUser::of($request)));
    }

    /** @return array{name:string,size:int,content:string}|null */
    private function upload(Request $request): ?array
    {
        $f = $request->file('file');
        if (! $f || ! $f->isValid()) {
            return null;
        }

        return ['name' => $f->getClientOriginalName(), 'size' => (int) $f->getSize(), 'content' => (string) file_get_contents($f->getRealPath())];
    }
}
