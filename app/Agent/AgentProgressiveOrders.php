<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Evidence\AgentEvidenceAccess;
use App\Agent\Planning\AgentPlan;
use App\Agent\Planning\AgentPlanArgumentConstraints;
use App\Agent\Planning\AgentPlanParser;
use App\Agent\Planning\AgentPlanValidationException;
use App\Agent\Tools\AgentToolDefinition;
use App\Agent\Tools\AgentToolRegistry;
use App\Models\AgentRun;
use App\Models\KnowledgeDocument;
use App\Services\Chat\Reasoning\EvidenceProjector;
use App\Services\EmailTriage\EmailConnectorRegistry;
use App\Services\Kb\Investigation\KbSourceReader;
use App\Services\Widget\WidgetPiiMasker;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class AgentProgressiveOrders
{
    public const STATE = 'order_lookup';
    public const EVENT = 'research.orders';
    private const KNOWLEDGE_ACTION = 'order_email';

    public function __construct(
        private AgentToolRegistry $registry,
        private AgentEvidenceAccess $access,
        private AgentRetrievalFiltersFactory $filters,
        private KbSourceReader $reader,
        private WidgetPiiMasker $masker,
        private TenantContext $tenant,
    ) {}

    public function start(AgentRun $run, array $tools): bool
    {
        if (isset($run->result_json[self::STATE])) {
            return true;
        }
        if (! config('agent.progressive_orders.enabled') || ! $run->usesSessionEvidence() || ! data_get($run->input_json, 'web_text_turn')
            || isset($run->result_json['question_understanding']) || isset($run->result_json['waves'])
            || data_get($run->input_json, 'selection') !== null || data_get($run->input_json, 'mcp_app_id') !== null) {
            return false;
        }
        $contract = $this->contract($run);
        $tool = $this->tool($contract, $tools);
        if ($tool === null || ! isset($tools['search_knowledge_base'])) {
            return false;
        }
        $question = trim((string) data_get($run->input_json, 'question'));
        $id = '[A-Za-z0-9][A-Za-z0-9_-]{0,39}';
        $separator = '(?:\s*,\s*(?:(?:and|e)\s+)?|\s+(?:and|e)\s+)';
        $prefix = '(?:(?:what is the )?(?:current )?status (?:of |for )?(?:the )?orders|(?:qual [èe] lo )?stato (?:attuale )?(?:degli )?ordini)';
        if (! preg_match('~\A'.$prefix.'\s+(?<ids>'.$id.'(?:'.$separator.$id.'){1,4})[?.]?\z~iu', $question, $match)) {
            return false;
        }
        $ids = array_values(array_unique(preg_split('~'.$separator.'~i', $match['ids'])));
        if (count($ids) < 2 || array_filter($ids, fn ($id) => ! preg_match('/\d/', $id) || $this->masker->maskString($id) !== $id)) {
            return false;
        }
        $state = ['ids' => $ids, 'contract' => $this->fingerprint($contract)];
        if ($this->makePlan($run, $state, $contract, $tools, []) === null) {
            return false;
        }

        DB::transaction(function () use ($run, $state): void {
            $locked = AgentRun::query()->forTenant($run->tenant_id)->lockForUpdate()->findOrFail($run->id);
            app(AgentRunControl::class)->ensureActive($locked);
            if (! isset($locked->result_json[self::STATE])) {
                $locked->update(['result_json' => [...(array) $locked->result_json, self::STATE => $state]]);
                app(AgentEventPublisher::class)->publish($locked, self::EVENT, data: ['order_executions' => []]);
            }
            $run->refresh();
        });

        return true;
    }

    public function plan(AgentRun $run, array $tools, array $completed): ?AgentPlan
    {
        $state = $run->result_json[self::STATE];
        $contract = $this->contract($run);
        if (! config('agent.progressive_orders.enabled') || $contract === null || $state['contract'] !== $this->fingerprint($contract)) {
            return null;
        }

        return $this->makePlan($run, $state, $contract, $tools, $completed);
    }

    private function makePlan(AgentRun $run, array $state, array $contract, array $tools, array $completed): ?AgentPlan
    {
        $tool = $this->tool($contract, $tools);
        if ($tool === null) {
            return null;
        }
        $resolved = array_column(array_filter($completed, static fn ($entry) => ($entry['status'] ?? null) !== 'skipped'
            || ! in_array($entry['error_code'] ?? null, ['logical_hard_limit', 'physical_hard_limit', 'logical_soft_limit'], true)), 'id');
        $question = (string) data_get($run->input_json, 'question');
        $actions = [];
        foreach ($state['ids'] as $index => $id) {
            $actions[] = ['id' => 'order_'.$index, 'tool' => $tool->name, 'arguments' => [$contract['input'] => $id],
                'purpose' => 'Read current order status'];
        }
        if (isset($tools['search_knowledge_base'])) {
            array_splice($actions, 1, 0, [[
                'id' => self::KNOWLEDGE_ACTION, 'tool' => 'search_knowledge_base', 'arguments' => ['query' => $question],
                'purpose' => 'Find dated email updates for the requested orders',
            ]]);
        }
        $actions = array_values(array_filter($actions, static fn ($action) => ! in_array($action['id'], $resolved, true)));
        if ($actions === [] || count($actions) > (int) config('agent.planner.max_actions_per_plan', 20)) {
            return null;
        }
        try {
            $plan = app(AgentPlanParser::class)->parse(['decision' => 'tools', 'actions' => $actions], $tools);
            app(AgentPlanArgumentConstraints::class)->validate($plan, $tools, [$question]);

            return $plan;
        } catch (AgentPlanValidationException) {
            return null;
        }
    }

    public function publishObservation(AgentRun $run, int $executionId, array $completed): void
    {
        $ids = array_column($completed, 'execution_id');
        app(Debug\RunDiagnostics::class)->measure($run, 'orders.verify_observation', function () use ($run, $ids, $executionId): void {
            $snapshot = $this->snapshot($run, [$executionId], adopting: true);
            if ($snapshot !== []) {
                $state = (array) $run->result_json;
                $state[self::STATE]['accepted'][$executionId] = [
                    'current' => $snapshot['verified'] > 0,
                    'emails' => $this->emailProofs($snapshot['orders']),
                ];
                $run->update(['result_json' => $state]);
                app(AgentEventPublisher::class)->publish($run, self::EVENT, data: ['order_executions' => $ids]);
            }
        });
    }

    public function answer(AgentRun $run, AgentLoopOutcome $outcome): AgentSessionAnswer
    {
        $snapshot = $this->snapshot($run, array_column($outcome->completedActions, 'execution_id'));
        $complete = $snapshot !== [] && $snapshot['verified'] === count($snapshot['orders']);
        $answer = new AgentAnswer(str_starts_with($run->locale, 'it') ? 'Ricerca ordini terminata.' : 'Order search finished.',
            $run->locale, $complete ? 'complete' : 'partial', [], [], grounding: ['route' => self::STATE]);

        return new AgentSessionAnswer($answer, $outcome);
    }

    public function terminalSnapshot(AgentRun $run): array
    {
        if (! isset($run->result_json[self::STATE])) {
            return [];
        }
        $snapshot = $this->snapshot($run, array_column($run->result_json['completed_actions'] ?? [], 'execution_id'));

        return ['order_lookup' => $snapshot === [] ? null : $snapshot];
    }

    /**
     * The append log stores only the visible execution frontier. Build the public
     * cards from the same authorized checkpoint on publication, SSE, polling and history.
     */
    public function snapshot(AgentRun $run, array $executionIds, bool $adopting = false): array
    {
        $state = $run->result_json[self::STATE] ?? null;
        $contract = $this->contract($run);
        $user = $run->user;
        if ($state === null || $contract === null || $state['contract'] !== $this->fingerprint($contract)
            || $user === null || ! $user->is_active
            || (! $user->canReadAllProjects() && ! in_array($run->project_key, $user->allowedProjects(), true))) {
            return [];
        }
        $context = AgentExecutionContext::fromRun($run);
        $context->assertMatches($run);
        $tools = $this->registry->forResearch($run, $context);
        $tool = $this->tool($contract, $tools);
        $evidence = (array) data_get($run->result_json, 'evidence', []);
        $observations = array_values(array_filter($evidence['api_tools'] ?? [], fn ($source) => $tool !== null
            && ($source['tool'] ?? null) === $tool->name && in_array($source['execution_id'] ?? null, $executionIds, true)
            && ($adopting || ($state['accepted'][$source['execution_id']]['current'] ?? false))));
        $authorized = $observations === [] ? [] : array_column(
            $this->access->current($run, $context, ['api_tools' => $observations])['api_tools'], null, 'execution_id');
        $orders = array_map(static fn ($id) => ['id' => $id, 'outcome' => 'unverified', 'current' => null, 'emails' => []], $state['ids']);
        $knowledge = 'pending';
        if ($executionIds !== []) {
            foreach ($run->toolExecutions()->whereIn('id', $executionIds)->orderBy('id')->get() as $execution) {
                $action = data_get($execution->result_meta_json, 'action_id');
                $accepted = $state['accepted'][$execution->id] ?? [];
                if ($action === self::KNOWLEDGE_ACTION && isset($tools['search_knowledge_base'])) {
                    $knowledge = $execution->status === 'completed'
                        ? (data_get($execution, 'result_meta_json.complete') === true ? 'searched' : 'partial')
                        : 'failed';
                    if ($execution->status === 'completed' && ($adopting || ! empty($accepted['emails']))) {
                        $this->addEmails($orders, $run, $context, $execution->result_meta_json['result']['documents'] ?? [],
                            $contract['statuses'], $adopting ? null : ($accepted['emails'] ?? []));
                    }
                    continue;
                }
                if (! is_string($action) || ! preg_match('/\Aorder_([0-4])\z/', $action, $match) || $tool === null
                    || $execution->api_route_id !== $contract['route_id'] || $execution->tool_name !== $tool->name) {
                    continue;
                }
                $index = (int) $match[1];
                $target = $orders[$index]['id'] ?? null;
                if ($target === null || ($execution->arguments_json[$contract['input']] ?? null) !== $target) {
                    continue;
                }
                if ($execution->status === 'failed') {
                    $orders[$index]['outcome'] = $execution->error_code === 'wave_timeout' ? 'timeout' : 'failed';
                }
                $source = $authorized[$execution->id] ?? [];
                if ($source === [] || ! EvidenceProjector::isLiveRecordObservation($source)
                    || data_get($execution, 'result_meta_json.complete') !== true
                    || data_get($execution, 'result_meta_json.stats.mode') !== 'single'
                    || ! empty($source['presentation']['evidence_limitations'])
                    || ($source['result'] ?? null) !== data_get($execution, 'result_meta_json.result')) {
                    continue;
                }
                $rows = EvidenceProjector::records($source);
                $row = $rows[0]['record'] ?? [];
                $identity = $row[$contract['identity']] ?? null;
                $status = $row[$contract['status']] ?? null;
                if (count($rows) !== 1 || (! is_string($identity) && ! is_int($identity)) || (string) $identity !== $target
                    || ! in_array($status, $contract['statuses'], true)) {
                    continue;
                }
                $orders[$index]['outcome'] = 'verified';
                $orders[$index]['current'] = ['status' => $status, 'source' => $this->plain($tool->displayName),
                    'observed_at' => $execution->completed_at?->toIso8601String(), 'execution_id' => $execution->id];
            }
        }
        foreach ($orders as &$order) {
            $statuses = array_column($order['emails'], 'status');
            if ($order['current'] !== null) {
                $statuses[] = $order['current']['status'];
            }
            $order['different_statuses'] = count(array_unique($statuses)) > 1;
        }
        unset($order);

        return ['orders' => $orders, 'knowledge' => $knowledge,
            'verified' => count(array_filter($orders, static fn ($order) => $order['outcome'] === 'verified'))];
    }

    private function addEmails(array &$orders, AgentRun $run, AgentExecutionContext $context, array $documents, array $statuses, ?array $accepted): void
    {
        $filters = $this->filters->forRun($run, $context);
        foreach (array_slice($documents, 0, 10) as $document) {
            $row = KnowledgeDocument::query()->forTenant($run->tenant_id)->where('project_key', $run->project_key)
                ->where('status', 'active')->find($document['document_id'] ?? 0);
            $metadata = (array) $row?->metadata;
            $connector = $metadata['connector'] ?? '';
            $date = EmailConnectorRegistry::date($metadata) ?? data_get($metadata, 'converter_hints.imap.date');
            if ($row === null || ! is_string($connector) || ! EmailConnectorRegistry::supportsKey($connector)
                || EmailConnectorRegistry::messageKey($metadata) === null || EmailConnectorRegistry::isAttachment($metadata) || ! is_string($date)
                || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $date)
                || strtotime($date) === false) {
                continue;
            }
            foreach ($document['evidence'] ?? [] as $chunk) {
                $source = $this->reader->readCandidate([
                    'document' => ['id' => $row->id], 'chunk_id' => $chunk['chunk_id'] ?? 0,
                    'session_document_context' => true,
                ], $context->projectKey, $run->user, $filters);
                $excerpt = $chunk['content'] ?? '';
                if ($source === null || ! is_string($excerpt) || $excerpt === ''
                    || ! str_contains($this->masker->maskString($source['excerpt'] ?? ''), $excerpt)) {
                    continue;
                }
                [$body] = preg_split('/^(?:On .+ wrote:|Il .+ ha scritto:|[- ]*Original Message[- ]*|>)/mi', $excerpt, 2);
                foreach ($orders as &$order) {
                    if (isset($order['emails'][$row->id]) || count($order['emails']) >= 3) {
                        continue;
                    }
                    // Bind a literal labelled status on the same line as the exact
                    // identifier. A title, quoted reply, or semantic hit alone cannot bind it.
                    $pattern = '/^(?i:order|ordine)[ \t]+'.preg_quote($order['id'], '/').'[ \t]*:[ \t]*(.+?)[ \t]*\r?$/m';
                    if (preg_match_all($pattern, $body, $matches) !== 1 || ! in_array($matches[1][0], $statuses, true)) {
                        continue;
                    }
                    $title = $this->plain($source['title']);
                    $quote = trim($matches[0][0]);
                    $email = ['status' => $matches[1][0], 'date' => $date, 'quote' => $quote, 'citation' => [
                        'document_id' => $row->id, 'title' => $title, 'source_path' => null,
                        'project_key' => $run->project_key, 'origin' => 'primary',
                        'chunks' => [['chunk_id' => $chunk['chunk_id'], 'snippet' => $quote]],
                    ]];
                    if ($accepted === null || in_array($this->emailProof($order['id'], $email), $accepted, true)) {
                        $order['emails'][$row->id] = $email;
                    }
                }
                unset($order);
            }
        }
        foreach ($orders as &$order) {
            $order['emails'] = array_values($order['emails']);
            usort($order['emails'], static fn ($a, $b) => strtotime($b['date']) <=> strtotime($a['date']));
        }
    }

    private function emailProofs(array $orders): array
    {
        return array_merge([], ...array_map(fn ($order) => array_map(
            fn ($email) => $this->emailProof($order['id'], $email), $order['emails'],
        ), $orders));
    }

    private function emailProof(string $subject, array $email): string
    {
        return hash('sha256', implode("\0", [$subject, $email['citation']['document_id'],
            $email['citation']['chunks'][0]['chunk_id'], $email['date'], $email['quote']]));
    }

    private function contract(AgentRun $run): ?array
    {
        $contract = config('agent.progressive_orders.contract');
        if (! is_array($contract)
            || $run->channel !== 'chat' || $run->actor_type !== 'user' || $run->isConsoleContext()
            || $run->tenant_id !== $this->tenant->current() || $run->project_key === null
            || $run->tenant_id !== ($contract['tenant'] ?? null) || $run->project_key !== ($contract['project'] ?? null)
            || ! is_int($contract['route_id'] ?? null) || ! is_array($contract['statuses'] ?? null) || $contract['statuses'] === []) {
            return null;
        }
        foreach (['input', 'identity', 'status'] as $field) {
            if (! is_string($contract[$field] ?? null) || ! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,39}\z/', $contract[$field])) {
                return null;
            }
        }
        foreach ($contract['statuses'] as $status) {
            if (! is_string($status) || ! preg_match('/\A[\pL\pN][\pL\pN _-]{0,39}\z/u', $status)
                || $this->masker->maskString($status) !== $status) {
                return null;
            }
        }

        return $contract;
    }

    private function tool(?array $contract, array $tools): ?AgentToolDefinition
    {
        if ($contract === null) {
            return null;
        }
        foreach ($tools as $tool) {
            if ($tool->kind === 'api' && $tool->executorReference === $contract['route_id'] && $tool->readOnly && $tool->idempotent
                && ($tool->metadata['source_project_key'] ?? null) === $contract['project']
                && ($tool->metadata['endpoint_type'] ?? null) === 'detail' && empty($tool->metadata['pagination'])
                && in_array($contract['identity'], $tool->metadata['identity_fields'] ?? [], true)
                && ($tool->inputSchema['properties'][$contract['input']]['type'] ?? null) === 'string'
                && ($tool->inputSchema['required'] ?? []) === [$contract['input']]) {
                return $tool;
            }
        }

        return null;
    }

    private function fingerprint(array $contract): string
    {
        ksort($contract);

        return hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR));
    }

    private function plain(string $text): string
    {
        return mb_substr($this->masker->maskString(trim(strip_tags($text))), 0, 140);
    }
}
