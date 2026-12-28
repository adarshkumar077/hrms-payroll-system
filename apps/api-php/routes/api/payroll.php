<?php

use App\Http\Controllers\Api\V1\PayrollController as P;
use App\Http\Controllers\Api\V1\PayrollExportsController as X;
use App\Http\Controllers\Api\V1\PayrollTaxOpeningController as T;
use Illuminate\Support\Facades\Route;

/*
| Payroll module (apps/api/src/payroll): salary components / templates / structures, statutory
| rules, payroll runs + payslips, ESD, loans, reimbursements, tax opening balances, exports.
| Roles mirror the Nest @Roles decorators exactly.
*/

Route::middleware('auth.jwt')->group(function () {
    $sa = 'roles:SUPER_ADMIN';
    $fin = 'roles:SUPER_ADMIN,HR,ADMIN';
    $all = 'roles:EMPLOYEE,ADMIN,HR,SUPER_ADMIN';
    $staff = 'roles:EMPLOYEE,ADMIN,HR';

    Route::get('salary/components', [P::class, 'listComponents'])->middleware($sa);
    Route::post('salary/components', [P::class, 'createComponent'])->middleware($sa);
    Route::get('salary/templates', [P::class, 'listTemplates'])->middleware($sa);
    Route::post('salary/templates', [P::class, 'createTemplate'])->middleware($sa);
    Route::post('salary/structures', [P::class, 'assignStructure'])->middleware($sa);
    Route::get('salary/structures/{employeeId}', [P::class, 'getStructure'])->middleware('roles:SUPER_ADMIN,HR,ADMIN,EMPLOYEE');
    Route::get('salary/revisions/{employeeId}', [P::class, 'revisions'])->middleware($sa);

    Route::get('payroll/statutory-rules', [P::class, 'statutoryRules'])->middleware($fin);

    // Tax opening balances (registered before payroll/runs/{id} style routes; static paths)
    Route::get('payroll/tax-opening-balances', [T::class, 'list'])->middleware($sa);
    Route::put('payroll/tax-opening-balances', [T::class, 'save'])->middleware($sa);
    Route::delete('payroll/tax-opening-balances/{id}', [T::class, 'remove'])->middleware($sa);

    // Exports (SUPER_ADMIN, HR)
    Route::get('payroll/exports/tds', [X::class, 'tds'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('payroll/runs/{id}/exports/validation', [X::class, 'validation'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('payroll/runs/{id}/exports/pf-ecr', [X::class, 'pfEcr'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('payroll/runs/{id}/exports/esi', [X::class, 'esi'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('payroll/runs/{id}/exports/bank', [X::class, 'bank'])->middleware('roles:SUPER_ADMIN,HR');

    Route::get('payroll/runs', [P::class, 'listRuns'])->middleware($sa);
    Route::get('payroll/runs/{id}', [P::class, 'getRun'])->middleware($sa);
    Route::post('payroll/generate', [P::class, 'generate'])->middleware($sa);
    Route::post('payroll/runs/{id}/approve', [P::class, 'approve'])->middleware($sa);
    Route::post('payroll/lines/{id}/paid', [P::class, 'markPaid'])->middleware($sa);
    Route::get('payroll/my-payslips', [P::class, 'myPayslips'])->middleware($all);
    Route::get('payroll/my-payslips/{id}/pdf', [P::class, 'myPayslipPdf'])->middleware($all); // PHP-only addition
    Route::get('payroll/my-payslips/{id}', [P::class, 'myPayslip'])->middleware($all);

    Route::get('esd/sheet', [P::class, 'esdSheet'])->middleware($fin);
    Route::get('esd/{employeeId}', [P::class, 'esdBalance'])->middleware('roles:SUPER_ADMIN,HR,ADMIN,EMPLOYEE');

    Route::post('loans', [P::class, 'requestLoan'])->middleware($staff);
    Route::get('loans/mine', [P::class, 'myLoans'])->middleware($all);
    Route::get('loans/queue', [P::class, 'loanQueue'])->middleware($fin);
    Route::get('loans/sheet', [P::class, 'loanSheet'])->middleware($fin);
    Route::post('loans/{id}/review', [P::class, 'reviewLoan'])->middleware($fin);

    Route::post('reimbursements', [P::class, 'submitReimbursement'])->middleware($staff);
    Route::get('reimbursements/mine', [P::class, 'myReimbursements'])->middleware($all);
    Route::get('reimbursements/queue', [P::class, 'reimbursementQueue'])->middleware('roles:SUPER_ADMIN,HR');
    Route::post('reimbursements/{id}/review', [P::class, 'reviewReimbursement'])->middleware($sa);
});
