<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Evidence\AgentEvidenceAccess;
use App\Agent\Evidence\AgentEvidenceEnvelope;
use App\Models\AgentRun;
use App\Models\AgentToolExecution;
use App\Pact\Native\TaskAccess;
use App\Services\Chat\Reasoning\EvidenceProjector;
use Illuminate\Support\Facades\DB;

/** Projects authorized preliminary observations after durable execution adoption. */
final readonly class AgentResearchResults
{
    public function __construct(
        private AgentEvidenceAccess $access,
        private AgentResultProjector $projector,
        private AgentEventPublisher $events,
        private TaskAccess $pact,
    ) {}

    public function publish(AgentRun $run, AgentToolExecution $execution, AgentEvidenceEnvelope $evidence, array $observation): void
    {
        if (! config('agent.progressive.research_results', true) || ! $run->usesSessionEvidence() || $run->conversation_id === null || $run->isTerminal()
            || isset($run->result_json[AgentProgressiveOrders::STATE])
            || (! data_get($run->input_json, 'web_text_turn') && ! is_string(data_get($run->input_json, 'pact_client_task_id')))) {
            return;
        }

        try {
            $this->pact->assertRun($run);
        } catch (\DomainException) {
            return;
        }
        $review = app(AgentResearchReview::class);
        if ($execution->status === 'completed' && $review->enabled($run)) {
            // The execution and evidence are committed first. Do not hold the
            // run lock while either model is working; siblings are already dispatched.
            $tenant = $run->tenant_id;
            $runId = $run->id;
            $executionId = $execution->id;
            DB::afterCommit(function () use ($tenant, $runId, $executionId, $observation): void {
                try {
                    $this->reviewAndPublish($tenant, $runId, $executionId, $observation);
                } catch (\Throwable $exception) {
                    \Illuminate\Support\Facades\Log::warning('Progressive research review unavailable', ['exception_class' => $exception::class]);
                }
            });
            return;
        }
        $prepared = $this->prepare($run, $execution, $evidence, $observation);
        $this->emit($run, $execution, $prepared);
    }

    private function reviewAndPublish(string $tenant, int $runId, int $executionId, array $observation): void
    {
        $run = AgentRun::query()->forTenant($tenant)->findOrFail($runId);
        if ($run->isTerminal() || app(\App\Support\TenantContext::class)->current() !== $tenant) return;
        $this->pact->assertRun($run);
        $execution = $run->toolExecutions()->whereKey($executionId)->where('status', 'completed')->firstOrFail();
        $prepared = $this->prepare($run, $execution, $this->snapshot($run), $observation);
        $approved = app(AgentResearchReview::class)->assess($run, $execution, $prepared['candidates']);
        if ($approved === []) return;
        DB::transaction(function () use ($tenant, $runId, $executionId, $observation, $prepared, $approved): void {
            $locked = AgentRun::query()->forTenant($tenant)->lockForUpdate()->findOrFail($runId);
            if ($locked->isTerminal()) return;
            $this->pact->assertRun($locked);
            $execution = $locked->toolExecutions()->whereKey($executionId)->where('status', 'completed')->firstOrFail();
            $latest = $this->prepare($locked, $execution, $this->snapshot($locked), $observation);
            // A source that changed or was revoked during inference is never published.
            if ($latest !== $prepared) return;
            $selected = ['citations' => [], 'excerpts' => [], 'records' => [], 'summaries' => [],
                'source' => $latest['source'], 'label' => $latest['label']];
            $offset = count($latest['citations']);
            foreach ($approved as $index => $summary) {
                if ($index < $offset) {
                    $selected['citations'][] = $latest['citations'][$index];
                    $selected['excerpts'][] = $latest['excerpts'][$index];
                } else {
                    $selected['records'][] = $latest['records'][$index - $offset];
                }
                if (is_string($summary)) $selected['summaries'][] = $summary;
            }
            $this->emit($locked, $execution, $selected);
        });
    }

    private function snapshot(AgentRun $run): AgentEvidenceEnvelope
    {
        $envelope = app(\App\Agent\Evidence\AgentEvidenceFactory::class)->empty();
        $envelope->import((array) data_get($run->result_json, 'evidence', []));
        return $envelope;
    }

    private function prepare(AgentRun $run, AgentToolExecution $execution, AgentEvidenceEnvelope $evidence, array $observation): array
    {
        $success = $execution->status === 'completed';
        $observedDocuments = is_array($observation['documents'] ?? null) ? $observation['documents'] : [];
        $snapshot = $evidence->jsonSerialize();
        $safe = $success ? $this->access->current($run, AgentExecutionContext::fromRun($run), [
            'documents' => array_values(array_filter($observedDocuments,
                static fn ($document): bool => is_array($document) && in_array($document['document_id'] ?? null, array_column($snapshot['documents'], 'document_id'), true))),
            'api_tools' => array_values(array_filter($snapshot['api_tools'],
                static fn (array $tool): bool => $tool['execution_id'] === $execution->id)),
        ], allowDocumentExpansion: false) : ['documents' => [], 'api_tools' => []];

        $italian = str_starts_with($run->locale, 'it');
        $citations = $excerpts = $candidates = [];
        // Deduplicate only the identical, already published source passage, not
        // overlapping result sets or different passages of the same document.
        $published = [];
        foreach ($run->events()->where('type', 'research.result')->get(['payload_json']) as $event) {
            foreach (data_get($event->payload_json, 'data.citations', []) as $citation) {
                foreach ($citation['chunks'] ?? [] as $chunk) {
                    $published[$citation['document_id'].':'.($chunk['chunk_id'] ?? '').':'.$chunk['evidence_hash']] = true;
                }
            }
        }
        foreach ($safe['documents'] as $document) {
            foreach ($document['evidence'] ?? [] as $chunk) {
                if (count($citations) >= 3) break 2;
                $identity = $document['document_id'].':'.($chunk['chunk_id'] ?? '').':'.($chunk['evidence_hash'] ?? '');
                if (isset($published[$identity])) continue;
                $published[$identity] = true;
                $title = (string) ($chunk['source_title'] ?? $document['title'] ?? ($italian ? 'Documento' : 'Document'));
                $snippet = mb_strimwidth((string) ($chunk['content'] ?? ''), 0, 330, '…');
                if ($snippet === '') {
                    continue;
                }
                $citations[] = ['document_id' => $document['document_id'], 'title' => $title,
                    'project_key' => $document['project_key'] ?? $run->project_key, 'origin' => 'primary',
                    'chunks' => [['chunk_id' => $chunk['chunk_id'], 'evidence_hash' => $chunk['evidence_hash'], 'snippet' => $snippet]]];
                $candidates[] = ['kind' => 'document', 'title' => $title,
                    'passage' => mb_substr((string) ($chunk['content'] ?? ''), 0, 1800),
                    'source_date' => $document['source_date'] ?? null];
                $excerpts[] = '**'.$this->literal($title)."**\n\n> ".$this->literal($snippet);
            }
        }

        $tool = $safe['api_tools'][0] ?? null;
        $records = $tool !== null && EvidenceProjector::isLiveRecordObservation($tool)
            ? $this->records($tool, $run, $execution) : [];
        // A successful HTTP response alone does not establish a useful observation.
        // Keep wrong-record or unstructured results out of the preliminary chat.

        $source = $tool === null ? [] : array_intersect_key($tool,
            array_flip(['execution_id', 'tool', 'display_name', 'kind', 'evidence_hash', 'retrieved_at']));
        $label = (string) ($source['display_name'] ?? $observation['tool_display_name'] ?? ($italian ? 'Fonte' : 'Source'));
        foreach ($records as $record) $candidates[] = ['kind' => 'record', 'source' => $label, 'retrieved_at' => $source['retrieved_at'] ?? null, 'record' => $record];
        return compact('citations', 'excerpts', 'records', 'source', 'label', 'candidates');
    }

    private function emit(AgentRun $run, AgentToolExecution $execution, array $prepared): void
    {
        ['citations' => $citations, 'excerpts' => $excerpts, 'records' => $records, 'source' => $source, 'label' => $label] = $prepared;
        $success = $execution->status === 'completed';
        if ($success && $records === [] && $citations === []) return;
        $italian = str_starts_with($run->locale, 'it');
        $summaries = $prepared['summaries'] ?? [];
        $parts = [...array_map(fn (string $summary) => $this->literal($summary), $summaries), ...$excerpts];
        foreach ($records as $record) {
            $parts[] = implode("\n", array_map(fn (string $field, mixed $value): string => '- **'.$this->literal($field).':** '
                .$this->literal(is_bool($value) ? ($value ? ($italian ? 'Sì' : 'Yes') : 'No') : (string) $value), array_keys($record), $record));
        }
        $status = $success ? ($italian ? 'Evidenza preliminare · non è la risposta finale' : 'Preliminary evidence · not the final answer') : ($italian ? 'Ricerca non riuscita' : 'Search failed');
        $text = '**'.$this->literal($label).' · '.$status.'**'.($parts === [] ? '' : "\n\n".implode("\n\n", $parts));
        $message = $this->projector->project($run, new AgentAnswer($text, $run->locale, 'partial', $citations,
            $source === [] ? [] : [$source], grounding: ['status' => 'host_verified', 'reason' => 'research_observation']), interim: true);

        $this->events->publish($run, 'research.result', data: [
            'execution_id' => $execution->id, 'status' => $execution->status, 'message_id' => $message?->id,
            'reply_to_user_message_id' => data_get($run->input_json, 'user_message_id'),
            'text' => $text, 'source' => $source, 'citations' => $citations, 'records' => $records, 'summaries' => $summaries,
        ]);
    }

    private function records(array $tool, AgentRun $run, AgentToolExecution $execution): array
    {
        $presentation = $tool['presentation'] ?? [];
        $roles = ['status', 'state', 'reference', 'sku', 'quantity', 'total', 'currency', 'tracking_code', 'date'];
        $fields = ['status', 'state', 'orderStatus', 'order_status', 'fulfillmentStatus', 'fulfillment_status',
            'trackingCode', 'tracking_code', 'quantity', 'total', 'currency'];
        $records = [];
        $targets = \App\Services\Chat\QuestionUnderstanding::fromArray(
            (array) data_get($run->result_json, 'question_understanding', []))->currentTargetIdentifiers();
        $arguments = json_encode($execution->arguments_json ?? [], JSON_INVALID_UTF8_SUBSTITUTE);
        $requested = array_values(array_filter($targets, static fn ($target) => is_string($target)
            && EvidenceProjector::contains((string) $arguments, $target)));
        foreach (array_slice(EvidenceProjector::records($tool), 0, 4) as $entry) {
            $record = $entry['record'];
            $selected = EvidenceProjector::identityFields($record, $presentation['identity_fields'] ?? []);
            if ($selected === [] || ($requested !== [] && ! array_intersect($requested, array_map('strval', $selected)))) {
                continue;
            }
            $aliases = array_intersect_key($presentation['field_aliases'] ?? [], array_flip($roles));
            foreach ([...$fields, ...array_values($aliases)] as $field) {
                if (isset($record[$field]) && is_scalar($record[$field])) {
                    $selected[$field] = $record[$field];
                }
            }
            if ($selected !== []) {
                $records[] = array_map(fn (mixed $value): mixed => is_string($value)
                    ? mb_strimwidth($value, 0, 160, '…') : $value, array_slice($selected, 0, 10, true));
            }
        }

        return $records;
    }

    private function literal(string $text): string
    {
        return strtr(str_replace(["\r", "\n"], ' ', $text), [
            '\\' => '\\\\', '`' => '\\`', '*' => '\\*', '_' => '\\_', '[' => '\\[', ']' => '\\]',
            '<' => '\\<', '>' => '\\>', '|' => '\\|', '~' => '\\~',
        ]);
    }
}
