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

        // Selection supplies evidence only. The shared composer owns the answer.
        $evidence = $this->evidence->empty();
        foreach ($selected as $id) {
            $entry = $entries[$id];
            $text = $this->masker->maskString($entry['text']);
            $source = $this->masker->maskArray(array_intersect_key($entry, array_flip(['document_id', 'source_path', 'title', 'slug', 'project_key'])));
            $chunk = ['chunk_id' => $entry['chunk_id'], 'heading' => $this->masker->maskString($entry['heading']),
                'evidence_hash' => hash('sha256', $text), 'content' => $text];
            $evidence->addDocument([...$source, 'origin' => 'primary', 'evidence' => [$chunk]]);
        }

        return new AgentLoopOutcome('answer', $evidence, [], self::ROUTE);
    }

    /** Only first-turn, single-subject definitions with matching manual passages. */
    public function overview(AgentRun $run, array $manual, string $question): ?QuestionUnderstanding
    {
        if (! preg_match("/^(a cosa serve|che cos['’]è|cos['’]è|what is) +([\p{L}][\p{L}0-9-]{2,60})[?!.]?$/iuD", trim($question), $match)
            || ! $run->usesSessionEvidence() || ! isset($run->input_json['user_message_id'])
            || $run->conversation?->messages()->where('role', 'user')->where('id', '<', $run->input_json['user_message_id'])->exists() !== false) {
            return null;
        }
        $topic = $match[2];
        $name = '/(?<![\pL\d])'.preg_quote($topic, '/').'(?![\pL\d])/iu';
        $scores = [];
        foreach ([...$manual['core'], ...$manual['recent']] as $entry) {
            $body = $entry['text'];
            $inText = preg_match($name, $body);
            if (! $inText && ! preg_match($name, $entry['title'].' '.$entry['heading'])) {
                continue;
            }
            $purpose = preg_match('/\b(serve|permette|consente|aiuta|creare|generare|realizzare|produrre|piattaforma|strumento|software|allows|helps|enables|platform|create|generate)\b/iu', $body);
            if (! $purpose && ! $inText) {
                continue;
            }
            $scores[$entry['id']] = 4 * $purpose + 2 * $inText + (int) ($entry['category'] === 'overview');
        }
        if (! $scores || max($scores) < 4) {
            return null;
        }
        arsort($scores);
        return new QuestionUnderstanding(strtolower($match[1]) === 'what is' ? 'en' : 'it', $question, [$question], [], false,
            focus: ['topic' => $topic, 'aspect' => 'overview', 'identifiers' => []],
            action: QuestionAction::Research, requiresResearch: true, manualSelection: array_slice(array_keys($scores), 0, 5));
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
