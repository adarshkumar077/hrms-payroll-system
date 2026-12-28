<?php

namespace App\Services\Payroll;

/**
 * Loans / advances / reimbursements notify the approval-workflow engine (Node WorkflowService
 * startInstance / syncFromLegacy). The workflow module is ported separately; until
 * App\Services\Workflow\WorkflowService exists this bridge is a no-op (same as the Node test stub).
 */
class WorkflowBridge
{
    private const SERVICE = 'App\\Services\\Workflow\\WorkflowService';

    private function service(): ?object
    {
        return class_exists(self::SERVICE) ? app(self::SERVICE) : null;
    }

    /** Non-fatal in Node (wrapped in try/catch by every caller). */
    public function startInstance(array $params): void
    {
        $svc = $this->service();
        if (! $svc || ! method_exists($svc, 'startInstance')) {
            return;
        }
        try {
            $svc->startInstance($params);
        } catch (\Throwable) {
            // non-fatal
        }
    }

    public function syncFromLegacy(array $params): void
    {
        $svc = $this->service();
        if ($svc && method_exists($svc, 'syncFromLegacy')) {
            $svc->syncFromLegacy($params);
        }
    }
}
