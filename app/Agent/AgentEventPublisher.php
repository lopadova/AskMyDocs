<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Debug\KbActivityDebugPayload;
use App\Mcp\Debug\McpActivityDebugPayload;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Pact\Native\TaskAccess;
use App\Services\Widget\WidgetPiiMasker;
use Illuminate\Support\Facades\DB;

final readonly class AgentEventPublisher
{
    public function __construct(
        private AgentMessageCatalog $messages,
        private WidgetPiiMasker $masker,
        private McpActivityDebugPayload $mcpDebug,
        private KbActivityDebugPayload $kbDebug,
    ) {}

    /**
     * @param  array<string,scalar|null>  $messageParameters
     * @param  array<string,mixed>  $data
     */
    public function publish(
        AgentRun $run,
        string $type,
        ?string $messageKey = null,
        array $messageParameters = [],
        array $data = [],
        ?AgentProgress $progress = null,
        bool $canCancel = true,
    ): AgentRunEvent {
        $this->assertEventName($type);

        // Surface progress of every independent branch in the original chat event stream.
        $parentId = data_get($run->input_json, 'research_parent_id');
        if ($parentId !== null) {
            $parent = AgentRun::query()->forTenant($run->tenant_id)->find($parentId);
            $flow = data_get($run->input_json, 'research_flow_id');
            if ($parent !== null && $parent->conversation_id === $run->conversation_id
                && data_get($parent->result_json, 'research_runs.'.$flow) === $run->id) {
                $data = [...$data, 'research_flow_id' => $flow, 'research_run_id' => $run->run_id];
                if (in_array($type, ['run.awaiting_confirmation', 'run.mcp_interaction_required'], true)) {
                    $data['branch_event'] = $type;
                    $type = 'research.limited';
                    $messageKey = null;
                }
                $run = $parent;
            }
        }

        return DB::transaction(function () use (
            $run, $type, $messageKey, $messageParameters, $data, $progress, $canCancel,
        ): AgentRunEvent {
            /** @var AgentRun $locked */
            $locked = AgentRun::query()
                ->forTenant($run->tenant_id)
                ->whereKey($run->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            // Terminal progress and durable tool state commit together. Emit each
            // interrupted tool before the terminal event so connected clients close it too.
            if ($locked->isTerminal() && in_array($type, ['run.failed', 'run.cancelled', 'run.completed', 'run.partial'], true)) {
                $orders = isset($locked->result_json[AgentProgressiveOrders::STATE]);
                foreach (app(AgentTerminalExecutionFinalizer::class)->close($locked) as $outcome) {
                    $label = $orders ? [] : ['tool' => $outcome['tool']];
                    if ($orders) unset($outcome['tool']);
                    $this->publish($locked, 'tool.failed', $orders ? null : 'tool.failed', $label,
                        [...$outcome, 'outcome_unknown' => true], canCancel: false);
                }
                if ($orders) {
                    $data['order_executions'] = array_column($locked->result_json['completed_actions'] ?? [], 'execution_id');
                }
            }
            // The append log is authoritative, including runs affected by an older
            // stale-model save. The run-row lock serializes all branch publishers.
            $sequence = max((int) $locked->last_sequence, (int) $locked->events()->max('sequence')) + 1;
            $safeParameters = $this->masker->maskArray($messageParameters) ?? [];
            if (array_key_exists('mcp_debug', $data)) {
                if (! $this->mcpDebug->enabled()) {
                    unset($data['mcp_debug']);
                } elseif (is_array($data['mcp_debug'])) {
                    $data['mcp_debug'] = $this->mcpDebug->sanitize($data['mcp_debug']);
                } else {
                    unset($data['mcp_debug']);
                }
            }
            if (array_key_exists('kb_debug', $data)) {
                if (! $this->kbDebug->enabled()) {
                    unset($data['kb_debug']);
                } elseif (is_array($data['kb_debug'])) {
                    $data['kb_debug'] = $this->mcpDebug->sanitize($data['kb_debug']);
                } else {
                    unset($data['kb_debug']);
                }
            }
            $safeData = $this->masker->maskArray($data) ?? [];
            $copy = $messageKey === null
                ? ['locale' => $locked->locale, 'message_key' => null, 'message_params' => [], 'message' => null]
                : $this->messages->format($locked->locale, $messageKey, $safeParameters);
            if (is_string($copy['message'])) {
                $copy['message'] = $this->masker->maskString($copy['message']);
            }

            $event = $locked->events()->create([
                'sequence' => $sequence,
                'type' => $type,
                'phase' => strtok($type, '.') ?: $type,
                'locale' => $locked->locale,
                'message_key' => $copy['message_key'],
                'message_params' => $copy['message_params'],
                'message' => $copy['message'],
                'payload_json' => [
                    'progress' => $progress?->jsonSerialize(),
                    'can_cancel' => $canCancel,
                    'data' => $safeData,
                ],
            ]);

            $locked->forceFill(['last_sequence' => $sequence])->save();
            // This value has ALREADY been saved by $locked. Leaving it dirty on
            // the caller would overwrite newer events when the caller next saves
            // a retrieval checkpoint after the parallel observers have advanced it.
            $run->setAttribute('last_sequence', $sequence)->syncOriginalAttribute('last_sequence');

            app(AgentRealtime::class)->notifyAfterCommit($locked, $sequence);
            if (is_string(data_get($locked->input_json, 'pact_client_task_id'))) {
                $stage = match ($type) {
                    'run.started' => 'Sto esaminando la richiesta…',
                    'retrieval.started' => 'Sto cercando nei documenti…',
                    'research.started' => 'Sto approfondendo la ricerca…',
                    'tool.started' => ($data['tool'] ?? null) === 'search_knowledge_base'
                        ? 'Sto cercando nei documenti…'
                        : 'Sto consultando una fonte…',
                    'synthesis.started' => 'Sto preparando la risposta…',
                    default => null,
                };
                if ($stage !== null) {
                    DB::afterCommit(fn () => app(TaskAccess::class)->reportProgress($locked, $stage));
                }
            }

            return $event;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function serialize(AgentRunEvent $event): array
    {
        $payload = is_array($event->payload_json) ? $event->payload_json : [];
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        if (isset($data['order_executions'])) {
            $run = $event->run->fresh();
            $snapshot = $run === null ? [] : app(AgentProgressiveOrders::class)->snapshot($run, $data['order_executions']);
            unset($data['order_executions']);
            $data['order_lookup'] = $snapshot === [] ? null : $snapshot;
        }

        return [
            'run_id' => $event->run->run_id,
            'conversation_id' => $event->run->conversation_id,
            'sequence' => $event->sequence,
            'type' => $event->type,
            'phase' => $event->phase,
            'locale' => $event->locale,
            'message_key' => $event->message_key,
            'message_params' => $event->message_params ?? [],
            'message' => $event->message,
            'progress' => $payload['progress'] ?? null,
            'can_cancel' => (bool) ($payload['can_cancel'] ?? false),
            'data' => $data,
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }

    private function assertEventName(string $type): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/', $type) !== 1) {
            throw new \InvalidArgumentException("Invalid agent event type [{$type}].");
        }
    }
}
