<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Evidence\AgentEvidenceFactory;
use App\Models\AgentRun;
use App\Services\Chat\QuestionAction;
use App\Services\Chat\QuestionContextMode;
use App\Services\Chat\QuestionUnderstanding;
use App\Services\Kb\ProjectManual\ProjectManual;
use App\Services\Kb\ProjectManual\ProjectManualReader;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Services\Widget\WidgetPiiMasker;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class AgentProjectManual
{
    public const ROUTE = 'project_manual';

    public function __construct(private ProjectManualReader $reader, private AgentRetrievalFiltersFactory $filters,
        private AgentEvidenceFactory $evidence, private WidgetPiiMasker $masker) {}

    public function load(AgentRun $run, AgentExecutionContext $context, ?RetrievalFilters $filters = null): ?array
    {
        $project = $context->projectKey;
        if ($project === null
            || $run->channel !== 'chat' || $run->actor_type !== 'user' || $run->conversation_id === null
            || data_get($run->input_json, 'research_parent_id') !== null
            || data_get($run->input_json, 'pact_task_id') !== null || data_get($run->input_json, 'pact_client_task_id') !== null
            || data_get($run->input_json, 'selection') !== null) {
            return null;
        }

        try {
            if (! ProjectManual::enabled($context->tenantId, $project)) {
                return null;
            }
            $actor = $run->user()->first();
            return $actor === null ? null : $this->reader->read($context->tenantId, $project, $actor,
                $filters ?? $this->filters->forRun($run, $context), fullCorpus: true);
        } catch (Throwable $exception) {
            Log::warning('Project manual could not be loaded for chat.', ['run_id' => $run->run_id, 'error' => $exception::class]);
            return null;
        }
    }

    private function canAnswer(QuestionUnderstanding $understanding, string $question): bool
    {
        $delivery = $understanding->subquestions[0]['deliverable'] ?? $understanding->deliverable ?? [];
        return $understanding->manualSelection !== [] && $understanding->available && ! $understanding->needsClarification
            && $understanding->effectiveContextMode() === QuestionContextMode::NewRequest
            && $understanding->effectiveAction() === QuestionAction::Research && count($understanding->subquestions) <= 1
            && in_array($delivery['kind'] ?? 'answer', ['answer', 'summary', 'procedure'], true)
            && (! $understanding->requiresCurrentObservation() || self::importedInvoiceCount($question) !== null)
            && ! preg_match('/\b(?:totale|total|somma|sum|quante|quanto|how many|tutte|tutti|all|elenco completo|saldo|balance|in tempo reale|live|today|oggi)\b/iu', $question);
    }

    public function response(AgentRun $run, AgentExecutionContext $context, QuestionUnderstanding $understanding): ?AgentLoopOutcome
    {
        $question = (string) data_get($run->input_json, 'question');
        if (! $this->canAnswer($understanding, $question) || ($manual = $this->load($run, $context)) === null) {
            return null;
        }
        $entries = array_column([...$manual['core'], ...$manual['recent']], null, 'id');
        $selected = $understanding->manualSelection;
        if (array_diff($selected, array_keys($entries)) !== []) {
            return null;
        }
        $invoiceCount = self::importedInvoiceCount($question);
        $delivery = $understanding->subquestions[0]['deliverable'] ?? $understanding->deliverable ?? [];
        if ($invoiceCount !== null) {
            if (count($selected) !== $invoiceCount || $selected !== array_slice($manual['invoice_ids'], 0, $invoiceCount)) {
                return null;
            }
        } elseif (($delivery['quantity'] ?? 1) > 1
            || array_filter($selected, fn ($id) => $entries[$id]['category'] === 'recent'
                && preg_match('/\b(?:invoice|fattura|fatture|invoices)\b/iu', $entries[$id]['title'].' '.$entries[$id]['text']))) {
            return null;
        }

        // The inference may select passages. The host writes the answer from
        // the reauthorized originals and never uses generated claims here.
        $evidence = $this->evidence->empty();
        $citations = $claims = $body = [];
        foreach ($selected as $id) {
            $entry = $entries[$id];
            $documentId = $entry['document_id'];
            $text = $this->masker->maskString($entry['text']);
            $hash = hash('sha256', $text);
            $source = $this->masker->maskArray(array_intersect_key($entry, array_flip(['document_id', 'source_path', 'title', 'slug', 'project_key'])));
            $chunk = ['chunk_id' => $entry['chunk_id'], 'heading' => $this->masker->maskString($entry['heading']), 'evidence_hash' => $hash];
            $claim = ['kind' => 'source_excerpt', 'text' => $text, 'quote' => $text, 'document_id' => $documentId, 'evidence_hash' => $hash];
            $evidence->addDocument([...$source, 'origin' => 'primary', 'evidence' => [[...$chunk, 'content' => $text]]]);
            $citations[$documentId] ??= [...$source, 'chunks' => [], 'claims' => []];
            $citations[$documentId]['chunks'][] = [...$chunk, 'snippet' => $text];
            $citations[$documentId]['claims'][] = [...$claim, 'business_claim_approved' => false];
            $claims[] = $claim;
            $literal = addcslashes(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), '\\`*_{}[]()#+!|');
            $body[] = '> '.str_replace("\n", "\n> ", $literal);
        }

        $answer = new AgentAnswer(implode("\n\n", $body), $understanding->language ?? $context->locale, 'complete', array_values($citations), [],
            grounding: ['status' => 'grounded', 'route' => self::ROUTE, 'inference_requests' => 1,
                'claims' => $claims, 'coverage_validation' => ['sufficient' => true, 'status' => 'source_selection', 'tasks' => [[
                    'question' => $question, 'status' => 'satisfied', 'next_action' => null, 'source_document_ids' => array_keys($citations),
                ]]]]);

        return new AgentLoopOutcome('answer', $evidence, [], self::ROUTE, $answer);
    }

    /** Only explicitly imported invoices have collection coverage in the manual. */
    public static function importedInvoiceCount(string $question): ?int
    {
        $pattern = '/^\h*(?:(?:quali sono|mostrami|elenca|show(?: me)?|list|what are)\h+)?(?:(?:le|the)\h+)?'
            .'(?:ultime|latest|last)\h+(?<count>due|tre|two|three|[23])\h+(?:fatture\h+importate|imported\h+invoices)\h*[?.!]?\h*$/iu';
        if (! preg_match($pattern, $question, $match)) {
            return null;
        }

        return in_array(mb_strtolower($match['count']), ['due', 'two', '2'], true) ? 2 : 3;
    }
}
