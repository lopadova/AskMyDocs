<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Evidence\AgentEvidenceAccess;
use App\Agent\Evidence\AgentEvidenceEnvelope;
use App\Models\AgentRun;
use App\Models\AgentToolExecution;
use App\Pact\Native\TaskAccess;
use App\Services\Chat\Reasoning\EvidenceProjector;

/** Projects source observations from the same transaction that adopts an execution. */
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
        $success = $execution->status === 'completed';
        $documentIds = is_array($observation['documents'] ?? null) ? array_column($observation['documents'], 'document_id') : [];
        $snapshot = $evidence->jsonSerialize();
        $safe = $success ? $this->access->current($run, AgentExecutionContext::fromRun($run), [
            'documents' => array_values(array_filter($snapshot['documents'],
                static fn (array $document): bool => in_array($document['document_id'], $documentIds, true))),
            'api_tools' => array_values(array_filter($snapshot['api_tools'],
                static fn (array $tool): bool => $tool['execution_id'] === $execution->id)),
        ], allowDocumentExpansion: false) : ['documents' => [], 'api_tools' => []];

        $italian = str_starts_with($run->locale, 'it');
        $citations = $excerpts = [];
        foreach (array_slice($safe['documents'], 0, 3) as $document) {
            $chunk = $document['evidence'][0] ?? [];
            $title = (string) ($chunk['source_title'] ?? $document['title'] ?? ($italian ? 'Documento' : 'Document'));
            $snippet = mb_strimwidth((string) ($chunk['content'] ?? ''), 0, 330, '…');
            if ($snippet === '') {
                continue;
            }
            $citations[] = ['document_id' => $document['document_id'], 'title' => $title,
                'project_key' => $document['project_key'] ?? $run->project_key, 'origin' => 'primary',
                'chunks' => [['chunk_id' => $chunk['chunk_id'], 'evidence_hash' => $chunk['evidence_hash'], 'snippet' => $snippet]]];
            $excerpts[] = '**'.$this->literal($title)."**\n\n> ".$this->literal($snippet);
        }

        $tool = $safe['api_tools'][0] ?? null;
        $records = $tool !== null && EvidenceProjector::isLiveRecordObservation($tool)
            ? $this->records($tool, $run, $execution) : [];
        // A successful HTTP response alone does not establish a useful observation.
        // Keep wrong-record or unstructured results out of the preliminary chat.
        if ($success && $records === [] && $citations === []) return;
        $source = $tool === null ? [] : array_intersect_key($tool,
            array_flip(['execution_id', 'tool', 'display_name', 'kind', 'evidence_hash', 'retrieved_at']));
        $label = (string) ($source['display_name'] ?? $observation['tool_display_name'] ?? ($italian ? 'Fonte' : 'Source'));
        $parts = $excerpts;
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
            'text' => $text, 'source' => $source, 'citations' => $citations, 'records' => $records,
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
