<?php

declare(strict_types=1);

namespace App\Agent;

use App\Models\AgentRun;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final readonly class AgentRunControl
{
    public function __construct(private AgentEventPublisher $events) {}

    public function executionLock(AgentRun $run): Lock
    {
        return Cache::lock('agent-run:'.$run->tenant_id.':'.$run->run_id,
            max(120, (int) config('agent.job_timeout_seconds', 120)) + 60);
    }

    public function cancel(AgentRun $run): AgentRun
    {
        $updated = DB::transaction(function () use ($run): AgentRun {
            /** @var AgentRun $locked */
            $locked = AgentRun::query()
                ->forTenant($run->tenant_id)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($locked->isTerminal()) {
                throw new \DomainException('run_not_cancellable');
            }

            $locked->forceFill([
                'status' => AgentRun::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'completed_at' => now(),
            ])->save();
            if (data_get($locked->result_json, 'pact_session_pending')) app(\App\Pact\SessionContinuation::class)->cancel($locked);

            return $locked;
        }, 3);

        $pendingTools = array_keys((array) data_get($updated->result_json, 'pending_api_tools', []));
        $legacyPending = data_get($updated->result_json, 'pending_api_tool.run_id');
        if (is_string($legacyPending)) { $pendingTools[] = $legacyPending; }
        foreach (array_unique($pendingTools) as $pendingTool) {
            $toolRun = \App\ApiTools\Models\ApiToolRun::query()->forTenant($updated->tenant_id)->find($pendingTool);
            if ($toolRun !== null) { app(\App\ApiTools\ToolRuntime::class)->cancel($toolRun); }
        }

        $this->events->publish($updated, 'run.cancelled', 'run.cancelled', canCancel: false);
        if ($updated->usesConcurrentSession()) {
            // An executing collector recovers legacy waiting turns from its finally block.
            $this->executionLock($updated)->get(fn () => app(AgentSessionResearch::class)->startNext($updated));
        }

        return $updated->refresh();
    }

    /** @param array<string,int> $required */
    public function awaitConfirmation(AgentRun $run, array $required): AgentRun
    {
        $run->forceFill([
            'status' => AgentRun::STATUS_AWAITING_CONFIRMATION,
            'budget_json' => array_merge($run->budget_json ?? [], ['requested_extension' => $required]),
        ])->save();

        $this->events->publish(
            $run,
            'run.awaiting_confirmation',
            'run.awaiting_confirmation',
            data: ['requested_extension' => $required],
            canCancel: true,
        );

        return $run->refresh();
    }

    /** @param array<string,mixed> $interaction */
    public function awaitMcpInteraction(AgentRun $run, string $reason, array $interaction): AgentRun
    {
        $status = match ($reason) {
            'mcp_confirmation_required' => AgentRun::STATUS_AWAITING_MCP_CONFIRMATION,
            'mcp_input_required' => AgentRun::STATUS_AWAITING_MCP_INPUT,
            'mcp_task_accepted' => AgentRun::STATUS_WAITING_MCP_TASK,
            default => throw new \InvalidArgumentException("Unsupported MCP interaction [{$reason}]."),
        };
        $checkpoint = is_array($run->result_json) ? $run->result_json : [];
        $run->forceFill([
            'status' => $status,
            'result_json' => array_merge($checkpoint, [
                'pending_mcp_interaction' => $interaction + ['reason' => $reason],
            ]),
        ])->save();

        $this->events->publish(
            $run,
            'run.mcp_interaction_required',
            null,
            data: ['status' => $status, 'reason' => $reason, 'interaction' => $interaction],
            canCancel: true,
        );

        return $run->refresh();
    }

    public function resume(AgentRun $run, int $logicalExtension, int $physicalExtension): AgentRun
    {
        $logicalMax = max(1, (int) config('agent.limits.confirmation_logical_extension_max', 25));
        $physicalMax = max(1, (int) config('agent.limits.confirmation_physical_extension_max', 100));
        if ($logicalExtension < 0 || $logicalExtension > $logicalMax
            || $physicalExtension < 1 || $physicalExtension > $physicalMax) {
            throw new \DomainException('extension_out_of_bounds');
        }

        $updated = DB::transaction(function () use ($run, $logicalExtension, $physicalExtension): AgentRun {
            /** @var AgentRun $locked */
            $locked = AgentRun::query()
                ->forTenant($run->tenant_id)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($locked->status !== AgentRun::STATUS_AWAITING_CONFIRMATION) {
                throw new \DomainException('run_not_awaiting_confirmation');
            }

            $budget = $locked->budget_json ?? [];
            $budget['confirmed_logical_extension'] = (int) ($budget['confirmed_logical_extension'] ?? 0) + $logicalExtension;
            $budget['confirmed_physical_extension'] = (int) ($budget['confirmed_physical_extension'] ?? 0) + $physicalExtension;
            unset($budget['requested_extension']);

            $locked->forceFill([
                'status' => AgentRun::STATUS_QUEUED,
                'budget_json' => $budget,
                'error_code' => null,
            ])->save();

            return $locked;
        });

        $this->events->publish(
            $updated,
            'budget.extended',
            'budget.extended',
            data: [
                'logical_extension' => $logicalExtension,
                'physical_extension' => $physicalExtension,
            ],
        );
        app(AgentRunDispatcher::class)->enqueue($updated);

        return $updated->refresh();
    }

    public function ensureActive(AgentRun $run): void
    {
        app(\App\Pact\Native\TaskAccess::class)->assertRun($run);
        $parentId = data_get($run->input_json, 'research_parent_id');
        if ($parentId !== null) {
            $parent = AgentRun::query()->forTenant($run->tenant_id)->find($parentId);
            if ($parent === null || $parent->isTerminal()) {
                throw new AgentRunCancelledException($run->run_id);
            }
        }
        $status = AgentRun::query()
            ->forTenant($run->tenant_id)
            ->whereKey($run->id)
            ->value('status');
        if ($status === AgentRun::STATUS_CANCELLED) {
            throw new AgentRunCancelledException($run->run_id);
        }
        if ($status === null || in_array($status, [AgentRun::STATUS_FAILED, AgentRun::STATUS_COMPLETED, AgentRun::STATUS_PARTIAL], true)) {
            throw new \DomainException('agent_run_not_active');
        }
    }
}
