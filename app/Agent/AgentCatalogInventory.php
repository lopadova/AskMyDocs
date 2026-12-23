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

/** Compute bounded inventories from explicit catalog identities, never from hit counts. */
final readonly class AgentCatalogInventory
{
    public const ROUTE = 'catalog_inventory';

    public function __construct(private WidgetPiiMasker $masker, private AgentEventPublisher $events,
        private AgentRunControl $control, private AgentEvidenceFactory $factory) {}

    public static function intent(string $question): ?string
    {
        $question = mb_strtolower(trim($question));
        if (! preg_match('/^(?:quanti|quali|quali sono|elenca|mostrami|lista|how many|which|list|show)(?: (?:i|gli|dei|degli|the|our|nostri)){0,2} (software|programmi|applicazioni|prodotti|products|apps|applications|manuali|manuals|documenti|documents|moduli|modules)(?: (?:abbiamo|sono|ci sono|do we have|are there|are))?(?: (?:a disposizione|disponibili|nel catalogo|nel progetto|documentati|available|in the catalog))?[?!.]?$/uD', $question, $m)) {
            return null;
        }
        return match ($m[1]) {
            'documenti', 'documents' => 'documents',
            'manuali', 'manuals' => 'manuals',
            'moduli', 'modules' => 'modules',
            default => 'products',
        };
    }

    public static function resolve(AgentRun $run, string $question): ?string
    {
        $kind = self::intent($question);
        if ($kind !== null || ! preg_match('/^(?:e )?(?:quali sono|quanti sono|elencameli|which ones|how many|list them)[?.!]?$/iuD', trim($question))) {
            return $kind;
        }
        // Recompute from current authorizations. Only the previous scope is inherited.
        $last = $run->conversation?->messages()->where('id', '<', $run->input_json['user_message_id'] ?? 0)
            ->whereIn('role', ['user', 'assistant'])->latest('id')->first();
        if ($last?->role !== 'assistant' || data_get($last->metadata, 'grounding.route') !== self::ROUTE) return null;
        $prior = data_get($last->metadata, 'grounding.aggregation.kind');
        return in_array($prior, ['documents', 'products', 'modules', 'manuals'], true) ? $prior : null;
    }

    public static function identity(string $title, string $kind): ?string
    {
        $name = trim(preg_replace('/[ _–—:.-]+/u', ' ', $title));
        $label = match ($kind) {
            'products' => '(?:presentazione prodotto|scheda prodotto|product overview|product presentation|software overview|product sheet)',
            'modules' => '(?:modulo|module)',
            'manuals' => '(?:manuale(?: istruzioni| utente)?|user manual|manual)',
            default => null,
        };
        if ($label === null) return trim($title);
        if (! preg_match('/^(?:'.$label.' (.+)|(.+) '.$label.')$/iuD', $name, $m)) return null;
        $name = trim($m[1] ?: $m[2]);
        return preg_match("/^[\\pL\\pN][\\pL\\pN +'’&]{0,78}$/uD", $name) ? $name : null;
    }

    public function answer(AgentRun $run, AgentExecutionContext $context, AgentBudgetTracker $budget, string $kind): ?AgentLoopOutcome
    {
        $context->assertMatches($run);
        if (! $run->usesSessionEvidence() || $run->channel !== 'chat' || ! $run->conversation_id || ! $context->projectKey
            || array_intersect(['selection', 'pact_task_id', 'pact_client_task_id', 'research_parent_id'], array_keys(array_filter($run->input_json)))
            || app(TenantContext::class)->current() !== $context->tenantId) return null;
        $filters = app(AgentRetrievalFiltersFactory::class)->forRun($run, $context);
        // Rich chunk, folder and collection filters require ordinary retrieval.
        if (array_filter(array_diff_key((array) $filters, ['projectKeys' => true, 'docIds' => true]))) return null;
        $tool = app(AgentToolRegistry::class)->forResearch($run, $context)['list_knowledge_documents'] ?? null;
        if (! $tool || $tool->kind !== 'catalog' || ! $tool->readOnly) return null;
        $read = fn () => $this->rows($run, $context, $kind, $filters->docIds);
        $rows = $read();
        if (! $rows || count($rows) > 40 || ! $budget->canFitEvidence($bytes = strlen(json_encode($rows, JSON_THROW_ON_ERROR)))
            || ! $budget->reserve($tool, ['limit' => 100], 0)->allowed()) return null;
        $budget->recordResult(0, $bytes, true);
        $it = str_starts_with($context->locale, 'it');
        $count = count($rows);
        $label = ($it ? ['products' => 'prodotti', 'manuals' => 'manuali', 'documents' => 'documenti', 'modules' => 'moduli']
            : ['products' => 'products', 'manuals' => 'manuals', 'documents' => 'documents', 'modules' => 'modules'])[$kind];
        if ($count === 1) {
            $label = ($it ? ['products' => 'prodotto', 'manuals' => 'manuale', 'documents' => 'documento', 'modules' => 'modulo']
                : ['products' => 'product', 'manuals' => 'manual', 'documents' => 'document', 'modules' => 'module'])[$kind];
        }
        $names = array_column($rows, 'name');
        $lead = $it ? "Nel catalogo del progetto risultano **{$count} {$label}**" : "The project catalog lists **{$count} {$label}**";
        if ($count === 1 && $it) $lead = "Nel catalogo del progetto risulta **1 {$label}**";
        if ($kind === 'products') {
            $lead .= $it ? ' con una scheda dedicata' : ' with dedicated product sheets';
        }
        $parts = [$lead.'.', implode(', ', $names).'.'];
        $previous = $run->conversation->messages()->where('role', 'user')->where('id', '<', $run->input_json['user_message_id'] ?? 0)
            ->latest('id')->value('content');
        if ($kind === 'products') {
            $parts[] = $it ? 'Il catalogo documenta i prodotti, ma non indica quali licenze siano attive per il team.'
                : 'The catalog does not establish which licenses are active for the team.';
            foreach ($names as $i => $name) {
                if (! preg_match('/(?<![\\pL\\d])'.preg_quote($name, '/').'(?![\\pL\\d])/iu', (string) $previous, $m)) continue;
                $names[$i] = $m[0];
                $parts[1] = implode(', ', $names).'.';
                $parts[2] = ($it ? "Ho contato {$m[0]} una sola volta, senza contare separatamente i suoi moduli. "
                    : "I counted {$m[0]} once, without counting its modules separately. ").$parts[2];
                break;
            }
        }
        $citations = $claims = [];
        foreach ($rows as $row) {
            $citations[] = ['document_id' => $row['id'], 'project_key' => $context->projectKey, 'title' => $row['title'], 'chunks' => []];
            $claims[] = ['kind' => 'catalog_title', 'text' => $row['name'], 'quote' => $row['title'],
                'document_id' => $row['id'], 'evidence_hash' => hash('sha256', $row['title'])];
        }
        $references = VerifiedAnswerPresentation::references($claims);
        $this->events->publish($run, 'synthesis.started', 'synthesis.started');
        $this->events->publish($run, 'synthesis.writing');
        $blocks = [];
        foreach ($parts as $part) {
            $this->control->ensureActive($run);
            if ($read() !== $rows) {
                $answer = new AgentAnswer($it ? 'Il catalogo è cambiato durante la verifica.' : 'The catalog changed during verification.',
                    $context->locale, 'partial', [], [], ['source_changed']);
                return new AgentLoopOutcome('partial', $this->factory->empty(), [], self::ROUTE, $answer);
            }
            $blocks[] = ['text' => $part, 'sources' => $references];
            $text = implode("\n\n", array_column($blocks, 'text'));
            $this->events->publish($run, 'synthesis.snapshot', data: ['text' => $text]);
        }
        $answer = new AgentAnswer($text, $context->locale, 'complete', $citations, [],
            grounding: ['status' => 'host_verified', 'route' => self::ROUTE, 'claims' => $claims, 'verified_blocks' => $blocks,
                'aggregation' => ['kind' => $kind, 'count' => $count, 'scope' => 'visible_catalog', 'distinct_names' => $names],
                'coverage_validation' => ['sufficient' => true]]);
        return new AgentLoopOutcome('answer', $this->factory->empty(), [], self::ROUTE, $answer);
    }

    private function rows(AgentRun $run, AgentExecutionContext $context, string $kind, array $ids): array
    {
        $actor = $run->user()->first();
        if (! $actor || ! ProjectManual::canRead($actor, $context->projectKey)) return [];
        $query = KnowledgeDocument::query()->withoutGlobalScope(AccessScopeScope::class)
            ->forTenant($context->tenantId)->where('project_key', $context->projectKey)->where('status', 'active');
        (new AccessScopeScope)->constrainForUser($query, $query->getModel(), $actor);
        if ($ids) $query->whereIn('id', $ids);
        $docs = $query->orderBy('id')->limit(101)->get();
        if ($docs->count() > 100) return [];
        $rows = [];
        foreach ($docs as $doc) {
            if (! $actor->hasDocumentAccess($doc) || data_get($doc->metadata, 'generated_fixture')) continue;
            $title = $this->masker->maskForDisplay((string) $doc->title, $context->locale);
            $name = self::identity($title, $kind);
            if ($name === null) continue;
            if ($name === '' || mb_strlen($name) > 120 || preg_match('/[<>\\[\\]~*#`\\r\\n]/u', $name)) return [];
            $key = $kind === 'products' || $kind === 'modules' ? mb_strtolower($name) : $doc->id;
            $rows[$key] ??= ['id' => $doc->id, 'title' => $title, 'name' => $kind !== 'documents' && $name === mb_strtolower($name) ? mb_convert_case($name, MB_CASE_TITLE) : $name];
        }
        ksort($rows);
        return array_values($rows);
    }
}
