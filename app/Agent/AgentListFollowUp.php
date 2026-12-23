<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Budget\AgentBudgetTracker;
use App\Agent\Evidence\AgentEvidenceFactory;
use App\Agent\Tools\AgentToolRegistry;
use App\Models\AgentRun;
use App\Models\KnowledgeDocument;
use App\Scopes\AccessScopeScope;
use App\Services\Kb\ProjectManual\ProjectManual;
use App\Services\Widget\WidgetPiiMasker;
use App\Support\TenantContext;

/** Previous answers supply ordered coordinates only. Reload content under this turn's permissions. */
final readonly class AgentListFollowUp
{
    public const ROUTE = 'list_follow_up';

    public function __construct(private AgentEvidenceFactory $factory, private WidgetPiiMasker $masker) {}

    /** Zero-based selection, or all. Leave qualified requests to the ordinary planner. */
    public static function selection(string $question): int|string|null
    {
        $q = trim(mb_strtolower($question), " \t\n\r?!. ");
        $q = preg_replace('/\s+/u', ' ', $q);
        if (preg_match('/^(?:e )?(?:confrontali|confrontale|mettili a confronto|compare them)$/uD', $q)) return 'compare';
        $q = preg_replace('/^(?:e |puoi |mi |can you |please )+/u', '', $q);
        $q = preg_replace('/^(?:fai |fare |dai |dare |fammi |dammi |give me )?(?:una? |a )?(?:breve |brief )?(?:descrizione di |description of |descrivi |descrivere |descrivimi |spiegami |describe |explain |a cosa serv(?:e|ono) |what is )/u', '', $q, 1, $matched);
        if (! $matched && ! preg_match('/^(?:il |la |the )?\w+(?: one)?$/uD', $q)) return null;
        $q = preg_replace('/(?: e (?:mi )?(?:dici |dimmi |dire )?a cosa serv(?:e|ono)| and (?:tell me )?what (?:each|it) is (?:for|used for)| used for)$/uD', '', $q);
        if ($matched && preg_match('/^(?:ciascun[oa]|ognun[oa]|tutti|tutte|each|each one|all)(?: di (?:loro|essi|questi)| of them)?$/uD', $q)) return 'all';
        if (! preg_match('/^(?:il |la |the )?(prim[oa]|second[oa]|terz[oa]|quart[oa]|quint[oa]|sest[oa]|settim[oa]|ottav[oa]|non[oa]|decim[oa]|first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth)(?: one)?$/uD', $q, $m)) return null;
        foreach (['prim', 'second', 'terz', 'quart', 'quint', 'sest', 'settim', 'ottav', 'non', 'decim'] as $i => $stem) {
            if (in_array($m[1], [$stem.'o', $stem.'a'], true)) return $i;
        }
        $index = array_search($m[1], ['first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth', 'tenth'], true);
        return $index === false ? null : $index;
    }

    public function load(AgentRun $run, AgentExecutionContext $context, ?AgentBudgetTracker $budget = null): ?AgentLoopOutcome
    {
        $selection = self::selection((string) ($run->input_json['question'] ?? ''));
        if ($selection === null || ! $run->usesSessionEvidence() || $run->channel !== 'chat' || ! $context->projectKey
            || ! $run->conversation_id || app(TenantContext::class)->current() !== $context->tenantId
            || array_intersect(['selection', 'pact_task_id', 'pact_client_task_id', 'research_parent_id'], array_keys(array_filter($run->input_json)))) return null;
        $context->assertMatches($run);
        $last = $run->conversation?->messages()->where('id', '<', $run->input_json['user_message_id'] ?? 0)
            ->whereIn('role', ['user', 'assistant'])->latest('id')->first();
        $grounding = $last?->metadata['grounding'] ?? [];
        if ($last?->role !== 'assistant' || ! in_array($grounding['route'] ?? '', [AgentCatalogInventory::ROUTE, self::ROUTE], true)
            || ! data_get($grounding, 'coverage_validation.sufficient')) return null;
        $items = $grounding['claims'] ?? [];
        if ($selection === 'compare' && count($items) < 2) return null;
        if (is_int($selection)) $items = isset($items[$selection]) ? [$items[$selection]] : [];
        $ids = array_column($items, 'document_id');
        // VerifiedSynthesisStream accepts up to sixteen independently cited paragraphs.
        if (! $ids || count($ids) > 16 || count(array_unique($ids)) !== count($items)) return null;
        $actor = $run->user()->first();
        $filters = app(AgentRetrievalFiltersFactory::class)->forRun($run, $context);
        if (! $actor || ! ProjectManual::canRead($actor, $context->projectKey)
            || array_filter(array_diff_key((array) $filters, ['projectKeys' => true, 'docIds' => true]))
            || ($filters->docIds && array_diff($ids, $filters->docIds))) return null;
        $tool = app(AgentToolRegistry::class)->forResearch($run, $context)['search_knowledge_base'] ?? null;
        if (! $tool || ! $tool->readOnly) return null;
        $query = KnowledgeDocument::query()->withoutGlobalScope(AccessScopeScope::class)
            ->forTenant($context->tenantId)->where('project_key', $context->projectKey)->where('status', 'active')->whereIn('id', $ids);
        (new AccessScopeScope)->constrainForUser($query, $query->getModel(), $actor);
        $docs = $query->get()->keyBy('id');
        foreach ($items as $item) {
            $doc = $docs->get($item['document_id']);
            if (! $doc || ! $actor->hasDocumentAccess($doc) || data_get($doc->metadata, 'generated_fixture')
                || $this->masker->maskForDisplay($doc->title, $context->locale) !== ($item['source_title'] ?? $item['quote'])) return null;
        }
        // One bounded eager read for the entire selection, including non-contiguous IDs.
        $docs->load(['chunks' => fn ($q) => $q->forTenant($context->tenantId)->where('project_key', $context->projectKey)
            ->select(['id', 'knowledge_document_id', 'chunk_text'])->orderBy('chunk_order')->orderBy('id')->limit(4)]);
        $evidence = $this->factory->empty();
        foreach ($items as $item) {
            $doc = $docs[$item['document_id']];
            $chunk = $doc->chunks->first(fn ($c) => mb_strlen(trim($c->chunk_text)) >= 40) ?? $doc->chunks->first();
            $text = $this->masker->maskString(trim(mb_substr((string) $chunk?->chunk_text, 0, 1800)));
            if ($text === '') return null;
            $evidence->addDocument(['document_id' => $doc->id, 'title' => $this->masker->maskForDisplay($doc->title, $context->locale), 'project_key' => $context->projectKey,
                'origin' => 'primary', 'item_name' => $item['item_name'] ?? $item['text'], 'evidence' => [[
                    'chunk_id' => $chunk->id, 'content' => $text, 'evidence_hash' => hash('sha256', $text),
                ]]]);
        }
        if ($budget) {
            $bytes = $evidence->byteSize();
            if (! $budget->canFitEvidence($bytes) || ! $budget->reserve($tool, ['doc_ids' => $ids], 0)->allowed()) return null;
            $budget->recordResult(0, $bytes, true);
        }
        return new AgentLoopOutcome('answer', $evidence, [], self::ROUTE);
    }
}
