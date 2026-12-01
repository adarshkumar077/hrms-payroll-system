<?php

namespace App\Services\Leave;

use App\Support\Cuid;
use Illuminate\Support\Facades\DB;

/**
 * The slice of Nest's WorkflowService that the leave module calls (ensureDefaults, startInstance,
 * syncFromLegacy), done with direct table access so leave does not depend on the workflow port.
 * Same rows are written, so the workflow module sees leave instances exactly as under Node.
 */
final class LeaveWorkflow
{
    private const DEFAULTS = [
        ['LEAVE', 'Leave approval', [[1, 'ADMIN', 'ADMIN'], [2, 'HR', 'HR']]],
        ['LOAN', 'Loan approval', [[1, 'ADMIN', 'ADMIN']]],
        ['ADVANCE', 'Advance approval', [[1, 'ADMIN', 'ADMIN']]],
        ['EXPENSE', 'Reimbursement approval', [[1, 'HR', 'HR'], [2, 'SUPER_ADMIN', 'Super Admin']]],
        ['RESIGNATION', 'Resignation approval', [[1, 'HR', 'HR']]],
        ['SALARY', 'Salary revision approval', [[1, 'HR', 'HR'], [2, 'SUPER_ADMIN', 'Super Admin']]],
    ];

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.v');
    }

    public function ensureDefaults(string $companyId): void
    {
        foreach (self::DEFAULTS as [$type, $name, $steps]) {
            $exists = DB::table('approval_workflows')->where('company_id', $companyId)->where('type', $type)->exists();
            if ($exists) {
                continue;
            }
            $id = Cuid::generate();
            DB::table('approval_workflows')->insert([
                'id' => $id, 'company_id' => $companyId, 'type' => $type, 'name' => $name,
                'is_active' => true, 'created_at' => $this->now(), 'updated_at' => $this->now(),
            ]);
            foreach ($steps as [$order, $role, $label]) {
                DB::table('approval_chain_steps')->insert([
                    'id' => Cuid::generate(), 'workflow_id' => $id, 'step_order' => $order,
                    'approver_role' => $role, 'label' => $label,
                ]);
            }
        }
    }

    public function startInstance(string $companyId, string $type, string $entityType, string $entityId, ?string $requesterId, ?string $summary): void
    {
        $this->ensureDefaults($companyId);
        $open = DB::table('approval_instances')
            ->where('entity_type', $entityType)->where('entity_id', $entityId)->where('status', 'PENDING')->exists();
        if ($open) {
            return;
        }
        $wf = DB::table('approval_workflows')->where('company_id', $companyId)->where('type', $type)->first();
        if (! $wf) {
            return;
        }
        $first = DB::table('approval_chain_steps')->where('workflow_id', $wf->id)->orderBy('step_order')->first();
        if (! $first) {
            throw new \RuntimeException('Workflow has no steps');
        }
        DB::table('approval_instances')->insert([
            'id' => Cuid::generate(), 'company_id' => $companyId, 'workflow_id' => $wf->id, 'type' => $type,
            'entity_type' => $entityType, 'entity_id' => $entityId, 'requester_id' => $requesterId,
            'status' => 'PENDING', 'current_step_order' => $first->step_order, 'summary' => $summary,
            'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);
        DB::table('notifications')->insert([
            'id' => Cuid::generate(), 'company_id' => $companyId, 'employee_id' => $requesterId,
            'title' => 'Approval started: '.$type, 'body' => $summary ?? ($entityType.' '.$entityId),
            'category' => 'approval', 'status' => 'SENT', 'created_at' => $this->now(),
        ]);
    }

    public function syncFromLegacy(string $companyId, string $entityType, string $entityId, string $action, string $actorId, ?string $comment): void
    {
        $instance = DB::table('approval_instances')
            ->where('company_id', $companyId)->where('entity_type', $entityType)
            ->where('entity_id', $entityId)->where('status', 'PENDING')->first();
        if (! $instance) {
            return;
        }
        $steps = DB::table('approval_chain_steps')->where('workflow_id', $instance->workflow_id)->orderBy('step_order')->get();
        $step = $steps->firstWhere('step_order', $instance->current_step_order);
        DB::table('approval_actions')->insert([
            'id' => Cuid::generate(), 'instance_id' => $instance->id, 'step_order' => $instance->current_step_order,
            'actor_id' => $actorId, 'actor_role' => $step->approver_role ?? null,
            'action' => $action, 'comment' => $comment ?? 'Via legacy module endpoint', 'created_at' => $this->now(),
        ]);
        $upd = ['updated_at' => $this->now()];
        if ($action === 'REJECT') {
            $upd += ['status' => 'REJECTED', 'completed_at' => $this->now()];
        } else {
            $next = $steps->first(fn ($s) => $s->step_order > $instance->current_step_order);
            $upd += $next
                ? ['current_step_order' => $next->step_order]
                : ['status' => 'APPROVED', 'completed_at' => $this->now()];
        }
        DB::table('approval_instances')->where('id', $instance->id)->update($upd);
    }
}
