<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\Payroll\DtoValidator;
use App\Services\Payroll\PayrollService;
use App\Services\Payroll\PayslipPdf;
use App\Support\AuthUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Port of apps/api/src/payroll/payroll.controller.ts. POST routes answer 201 like Nest. */
class PayrollController extends Controller
{
    private const LINE = [
        'componentId' => ['rules' => ['string']],
        'amount' => ['rules' => ['number']],
        'percentOfBasic' => ['optional' => true, 'rules' => ['number']],
    ];

    public function __construct(private readonly PayrollService $payroll) {}

    /** Nest sends an empty body for a null / undefined controller result. */
    private function respondNullable(mixed $data): JsonResponse|Response
    {
        return $data === null ? response('', 200) : $this->respond($data);
    }

    public function listComponents(Request $r)
    {
        return $this->respond($this->payroll->listComponents(AuthUser::of($r)->companyId));
    }

    public function createComponent(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'code' => ['rules' => ['string']],
            'name' => ['rules' => ['string']],
            'type' => ['rules' => [['enum', ['EARNING', 'DEDUCTION']]]],
            'isTaxable' => ['optional' => true, 'rules' => ['boolean']],
            'isStatutory' => ['optional' => true, 'rules' => ['boolean']],
            'sortOrder' => ['optional' => true, 'rules' => ['number']],
        ]);

        return $this->respond($this->payroll->createComponent(AuthUser::of($r), $dto), 201);
    }

    public function listTemplates(Request $r)
    {
        return $this->respond($this->payroll->listTemplates(AuthUser::of($r)->companyId));
    }

    public function createTemplate(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'code' => ['rules' => ['string']],
            'name' => ['rules' => ['string']],
            'description' => ['optional' => true, 'rules' => ['string']],
            'grade' => ['optional' => true, 'rules' => ['string']],
            'lines' => ['rules' => ['array', ['nested', self::LINE]]],
        ]);

        return $this->respond($this->payroll->createTemplate(AuthUser::of($r), $dto), 201);
    }

    public function assignStructure(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'employeeId' => ['rules' => ['string']],
            'effectiveFrom' => ['rules' => ['date']],
            'ctcAnnual' => ['rules' => ['number', ['min', 0]]],
            'notes' => ['optional' => true, 'rules' => ['string']],
            'lines' => ['rules' => ['array', ['nested', self::LINE]]],
            'reason' => ['optional' => true, 'rules' => ['string']],
        ]);

        return $this->respond($this->payroll->assignStructure(AuthUser::of($r), $dto), 201);
    }

    public function getStructure(Request $r, string $employeeId)
    {
        return $this->respondNullable($this->payroll->getStructure(AuthUser::of($r), $employeeId));
    }

    public function revisions(Request $r, string $employeeId)
    {
        return $this->respond($this->payroll->revisions(AuthUser::of($r)->companyId, $employeeId));
    }

    public function statutoryRules(Request $r)
    {
        $fy = $r->query('financialYear');

        return $this->respond($this->payroll->statutoryRulesView(AuthUser::of($r)->companyId, is_string($fy) ? $fy : null));
    }

    public function listRuns(Request $r)
    {
        return $this->respond($this->payroll->listRuns(AuthUser::of($r)->companyId));
    }

    public function getRun(Request $r, string $id)
    {
        return $this->respond($this->payroll->getRun(AuthUser::of($r)->companyId, $id));
    }

    public function generate(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'year' => ['rules' => ['number']],
            'month' => ['rules' => ['number', ['min', 1]]],
        ]);

        return $this->respond($this->payroll->generate(AuthUser::of($r), (int) $dto['year'], (int) $dto['month']), 201);
    }

    public function approve(Request $r, string $id)
    {
        return $this->respond($this->payroll->approve(AuthUser::of($r), $id), 201);
    }

    public function markPaid(Request $r, string $id)
    {
        return $this->respond($this->payroll->markPaid(AuthUser::of($r), $id), 201);
    }

    public function myPayslips(Request $r)
    {
        return $this->respond($this->payroll->myPayslips(AuthUser::of($r)));
    }

    public function myPayslip(Request $r, string $id)
    {
        return $this->respond($this->payroll->myPayslip(AuthUser::of($r), $id));
    }

    /** PHP-only addition: the payslip as a PDF (same content as the web payslip page). */
    public function myPayslipPdf(Request $r, string $id)
    {
        $line = $this->payroll->myPayslip(AuthUser::of($r), $id);
        $view = $this->payroll->payslipView($line);
        $name = sprintf('payslip_%s_%s.pdf', $view['period'], preg_replace('/[^A-Za-z0-9_-]/', '', (string) $view['employeeCode']));

        return response(PayslipPdf::render($view), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    public function esdSheet(Request $r)
    {
        return $this->respond($this->payroll->esdSheet(AuthUser::of($r)->companyId));
    }

    public function esdBalance(Request $r, string $employeeId)
    {
        $user = AuthUser::of($r);
        // assertEmployeeScope: EMPLOYEE-only users may read only their own record.
        if (! $user->isPrivileged() && $user->employeeId !== $employeeId) {
            throw new ApiException(403, 'You can only view your own ESD balance');
        }

        return $this->respond($this->payroll->esdBalance($user->companyId, $employeeId));
    }

    public function requestLoan(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'type' => ['rules' => [['enum', ['ADVANCE', 'LOAN']]]],
            'amount' => ['rules' => ['number', ['min', 1]]],
            'tenureMonths' => ['rules' => ['number', ['min', 1]]],
            'interestRate' => ['optional' => true, 'rules' => ['number']],
            'reason' => ['optional' => true, 'rules' => ['string']],
        ]);

        return $this->respond($this->payroll->requestLoan(AuthUser::of($r), $dto), 201);
    }

    public function myLoans(Request $r)
    {
        return $this->respond($this->payroll->myLoans(AuthUser::of($r)));
    }

    public function loanQueue(Request $r)
    {
        return $this->respond($this->payroll->loanQueue(AuthUser::of($r)->companyId));
    }

    public function loanSheet(Request $r)
    {
        return $this->respond($this->payroll->loanSheet(AuthUser::of($r)->companyId));
    }

    public function reviewLoan(Request $r, string $id)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'status' => ['rules' => ['string']],
            'note' => ['optional' => true, 'rules' => ['string']],
        ]);

        return $this->respond($this->payroll->reviewLoan(AuthUser::of($r), $id, $dto), 201);
    }

    public function submitReimbursement(Request $r)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'category' => ['rules' => ['string']],
            'amount' => ['rules' => ['number', ['min', 1]]],
            'description' => ['optional' => true, 'rules' => ['string']],
            'receiptUrl' => ['optional' => true, 'rules' => ['string']],
        ]);

        return $this->respond($this->payroll->submitReimbursement(AuthUser::of($r), $dto), 201);
    }

    public function myReimbursements(Request $r)
    {
        return $this->respond($this->payroll->myReimbursements(AuthUser::of($r)));
    }

    public function reimbursementQueue(Request $r)
    {
        return $this->respond($this->payroll->reimbursementQueue(AuthUser::of($r)->companyId));
    }

    public function reviewReimbursement(Request $r, string $id)
    {
        $dto = DtoValidator::validate($r->json()->all(), [
            'status' => ['rules' => [['enum', ['PENDING', 'APPROVED', 'REJECTED', 'PAID']]]],
            'rejectReason' => ['optional' => true, 'rules' => ['string']],
        ]);

        return $this->respond($this->payroll->reviewReimbursement(AuthUser::of($r), $id, $dto), 201);
    }
}
