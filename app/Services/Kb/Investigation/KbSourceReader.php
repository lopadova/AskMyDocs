<?php

declare(strict_types=1);

namespace App\Services\Kb\Investigation;

use App\Agent\AgentRunCancelledException;
use App\Connectors\Freshdesk\FreshdeskCaseStudyLineage;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Services\EmailTriage\EmailConnectorRegistry;
use App\Services\Kb\KbSearchService;
use App\Services\Kb\Knowledge\KnowledgeSource;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\TenantContext;
use Closure;
use Generator;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Turns a vector candidate into bounded, readable source evidence.
 *
 * Short documents (including ordinary IMAP messages) are read in full. For a
 * long source the reader opens only the matching chunk and neighbouring chunks;
 * this prevents a distant manual chapter from leaking into a grounded answer.
 */
class KbSourceReader
{
    public const BATCH_SIZE = 5;

    public function __construct(private readonly TenantContext $tenant)
    {
    }

    /** @return Generator<int, array|Throwable|null> In candidate order, including per-candidate failures. */
    public function readCandidates(array $candidates, ?string $projectKey = null, ?User $actor = null,
        ?RetrievalFilters $filters = null, ?Closure $diagnostics = null): Generator
    {
        foreach (array_chunk($candidates, self::BATCH_SIZE, true) as $group) {
            $prepared = [];
            if (count($group) > 1) {
                try {
                    $read = fn () => $this->readBatch($group, $projectKey, $actor, $filters ?? new RetrievalFilters);
                    $prepared = $diagnostics === null ? $read() : $diagnostics('kb.source_read_batch', $read,
                        ['wait_reason' => 'local_source_read', 'error_handled' => true]);
                } catch (AgentRunCancelledException $exception) {
                    throw $exception;
                } catch (Throwable) {
                    // Retry each candidate with the ordinary reader.
                }
            }
            foreach ($group as $index => $candidate) {
                if (array_key_exists($index, $prepared)) {
                    yield $index => $prepared[$index];
                    continue;
                }
                try {
                    $read = fn () => $this->readCandidate($candidate, $projectKey, $actor, $filters, $diagnostics);
                    yield $index => $diagnostics === null ? $read() : $diagnostics('kb.source_read', $read,
                        ['wait_reason' => 'local_source_read', 'error_handled' => true]);
                } catch (AgentRunCancelledException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    yield $index => $exception;
                }
            }
        }
    }

    /** A missing entry uses the individual reader. A null entry was found ineligible. */
    private function readBatch(array $candidates, ?string $projectKey, ?User $actor, RetrievalFilters $filters): array
    {
        $ordinary = array_filter($candidates, fn (array $candidate) => ! isset($candidate['knowledge_section_ordinal'])
            && ! isset($candidate['knowledge_observation_id']));
        if (count($ordinary) < 2) {
            return [];
        }
        $anchors = app(KbSearchService::class)->allowedMemoryChunks(
            array_column(array_column($ordinary, 'document'), 'id'), array_column($ordinary, 'chunk_id'), $filters,
        )->keyBy('id');
        $prepared = $documents = $allowed = $windows = [];
        foreach ($ordinary as $index => $candidate) {
            $documentId = (int) data_get($candidate, 'document.id');
            $anchor = $anchors->get((int) ($candidate['chunk_id'] ?? 0));
            $document = $anchor?->document;
            if ($document === null || (int) $document->id !== $documentId || $document->tenant_id !== $this->tenant->current()
                || ! ($allowed[$documentId] ??= $this->mayRead($document, $projectKey, $actor))) {
                $prepared[$index] = null;
                continue;
            }
            if ($document->source_type === FreshdeskCaseStudyLineage::SOURCE_TYPE || $this->hasVerifiedEmail($document)
                || (($candidate['session_document_context'] ?? false) && app(KnowledgeSource::class)->navigationOnly($document))) {
                continue;
            }
            $documents[$documentId] = $document;
            $windows[$index] = $anchor;
        }
        if ($windows === []) {
            return $prepared;
        }

        $query = KnowledgeChunk::query()->forTenant($this->tenant->current())->whereIntegerInRaw('knowledge_document_id', array_keys($documents));
        $length = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'char_length' : 'length';
        $chunks = (clone $query)->select(['id', 'knowledge_document_id', 'chunk_order', 'chunk_hash'])
            ->selectRaw("$length(chunk_text) as text_length")->orderBy('chunk_order')->get()->groupBy('knowledge_document_id');
        $short = $selected = $ids = [];
        foreach ($windows as $index => $anchor) {
            $group = $chunks->get($anchor->knowledge_document_id, collect());
            if ($group->firstWhere('id', $anchor->id)?->chunk_order !== $anchor->chunk_order
                || $group->unique('chunk_order')->count() !== $group->count()) {
                continue;
            }
            $short[$index] = $this->isShort($group, $group->sum('text_length'));
            $selected[$index] = $short[$index] ? $group : $this->neighboringChunks(
                $group, $anchor->chunk_order, ($ordinary[$index]['session_document_context'] ?? false) === true,
            );
            array_push($ids, ...$selected[$index]->pluck('id'));
        }
        if ($ids === []) {
            return $prepared;
        }
        // A reindexed or archived document must not mix a fresh body with older coverage.
        $texts = $query->whereIn('knowledge_chunks.id', array_values(array_unique($ids)))
            ->whereHas('document', function ($query) use ($documents): void {
                $query->forTenant($this->tenant->current())->where('status', '!=', 'archived')
                    ->where(function ($versions) use ($documents): void {
                        foreach ($documents as $document) {
                            $versions->orWhere(fn ($entry) => $entry->whereKey($document->id)
                                ->where('version_hash', $document->version_hash)->where('updated_at', $document->getRawOriginal('updated_at')));
                        }
                    });
            })->get(['id', 'chunk_order', 'chunk_hash', 'chunk_text'])->keyBy('id');

        foreach ($selected as $index => $selection) {
            $current = $selection->map(fn (KnowledgeChunk $chunk) => $texts->get($chunk->id));
            if ($selection->contains(fn (KnowledgeChunk $chunk, int $key) => $current[$key]?->chunk_hash !== $chunk->chunk_hash
                || $current[$key]?->chunk_order !== $chunk->chunk_order
                || mb_strlen((string) $current[$key]?->chunk_text) !== (int) $chunk->text_length)) {
                continue;
            }
            $candidate = $ordinary[$index];
            $anchor = $windows[$index];
            $session = ($candidate['session_document_context'] ?? false) === true;
            [$excerpt, $used] = $this->renderWindow($current, $anchor->chunk_order, $short[$index], $session);
            $prepared[$index] = $this->source($candidate, $documents[$anchor->knowledge_document_id],
                $chunks[$anchor->knowledge_document_id], $used, $excerpt, $short[$index]);
        }

        return $prepared;
    }

    /**
     * @param array<string, mixed> $candidate
     * @return array<string, mixed>|null
     */
    public function readCandidate(array $candidate, ?string $projectKey = null, ?User $actor = null, ?RetrievalFilters $filters = null, ?Closure $diagnostics = null): ?array
    {
        $sessionContext = ($candidate['session_document_context'] ?? false) === true;
        $window = $this->windowLength($sessionContext);
        if (isset($candidate['knowledge_section_ordinal']) && $projectKey !== null) {
            $context = app(\App\Services\Kb\Knowledge\KnowledgeDocumentContext::class)->read($this->tenant->current(), $projectKey,
                (int) data_get($candidate, 'document.id'), $actor, (int) $candidate['knowledge_section_ordinal'], 1, $filters);
            $section = $context['sections'][0] ?? null;
            if (! $section || $section['ordinal'] !== (int) $candidate['knowledge_section_ordinal']) return null;
            if ($sessionContext) {
                $expanded = $this->readDocumentContext($candidate, $context['document_id'], $section['chunk_id'], $section['text'], $projectKey, $actor, $filters, $diagnostics);
                if ($expanded !== null) return $expanded;
            }
            return ['document_id' => $context['document_id'], 'title' => $context['title'], 'source_path' => $context['source_path'],
                'source_type' => 'original', 'excerpt' => $section['text'], 'complete_source' => ! $context['coverage']['partial'],
                'chunk_ids' => [$section['chunk_id']], 'candidate' => $candidate, 'coverage' => $context['coverage'],
                'evidence_origin' => 'verified_source_section', 'retrieved_at' => now()->toIso8601String()];
        }
        if (isset($candidate['knowledge_observation_id']) && $projectKey !== null) {
            $event = app(\App\Services\Kb\Knowledge\KnowledgeReadService::class)->observation(
                $this->tenant->current(), $projectKey, (int) $candidate['knowledge_observation_id'], $actor, $filters);
            if ($event === null) return null;
            if ($sessionContext) {
                $expanded = $this->readDocumentContext($candidate, $event['source']['document_id'], $event['source']['chunk_id'], $event['quote'], $projectKey, $actor, $filters, $diagnostics);
                if ($expanded !== null) return $expanded;
            }
            return ['document_id' => $event['source']['document_id'], 'title' => $event['source']['title'],
                'source_path' => $event['source']['source_path'], 'source_type' => $event['source']['source_type'],
                'excerpt' => $event['quote'], 'complete_source' => false, 'chunk_ids' => [$event['source']['chunk_id']],
                'candidate' => $candidate, 'evidence_origin' => 'verified_knowledge_original',
                'coverage' => $event['coverage'], 'retrieved_at' => now()->toIso8601String()];
        }
        $documentId = (int) data_get($candidate, 'document.id', 0);
        $chunkId = (int) data_get($candidate, 'chunk_id', 0);
        if ($documentId < 1 || $chunkId < 1) {
            return null;
        }
        if ($filters !== null && ! app(KbSearchService::class)->allowsMemoryCandidate($documentId, $chunkId, $filters)) {
            return null;
        }

        // The model keeps the normal ACL global scope in HTTP. Queue workers
        // have no authenticated principal, so cited-source re-reads also apply
        // the explicit actor policy below. A guessed document id is never
        // enough to open its adjacent chunks.
        $document = KnowledgeDocument::query()
            ->forTenant($this->tenant->current())
            ->whereKey($documentId)
            ->first();
        if ($document === null || ! $this->mayRead($document, $projectKey, $actor)) {
            return null;
        }

        $anchor = KnowledgeChunk::query()
            ->forTenant($this->tenant->current())
            ->where('knowledge_document_id', $document->id)
            ->whereKey($chunkId)
            ->first(['id', 'chunk_order']);
        if ($anchor === null) {
            return null;
        }

        if ($sessionContext && app(KnowledgeSource::class)->navigationOnly($document)) {
            // A generated page points the session at original documents. It supplies no verifiable business text.
            $links = $actor && $filters ? app(\App\Services\Kb\Knowledge\KnowledgeDocumentContext::class)
                ->linkedOriginals($document, $actor, $filters) : [];
            return ['document_id' => $documentId, 'excerpt' => '', 'complete_source' => false, 'chunk_ids' => [],
                'navigation_coordinates' => $links];
        }

        if ($document->source_type === FreshdeskCaseStudyLineage::SOURCE_TYPE) {
            $excerpt = app(FreshdeskCaseStudyLineage::class)->originalEvidence($document);
            if ($excerpt === null || trim($excerpt) === '') {
                return null;
            }
            return ['retrieved_at' => now()->toIso8601String(), 'document_id' => (int) $document->id, 'title' => (string) $document->title,
                'source_path' => (string) $document->source_path, 'source_type' => (string) $document->source_type,
                'excerpt' => $excerpt, 'complete_source' => false, 'chunk_ids' => [$chunkId], 'candidate' => $candidate,
                'evidence_origin' => 'original_freshdesk_quotes'];
        }

        $chunks = KnowledgeChunk::query()
            ->forTenant($this->tenant->current())
            ->where('knowledge_document_id', $document->id)
            ->orderBy('chunk_order')
            ->get(['id', 'chunk_order', 'chunk_text']);
        $isShort = $this->isShort($chunks, $chunks->sum(fn (KnowledgeChunk $chunk): int => mb_strlen((string) $chunk->chunk_text)));

        $evidenceOrigin = null;
        if ($this->hasVerifiedEmail($document)) {
            try {
                $readOriginal = fn () => app(\App\Services\EmailTriage\TriageCampaigns::class)->body($document);
                $original = $diagnostics === null ? $readOriginal() : $diagnostics('kb.original_source_read', $readOriginal,
                    ['wait_reason' => 'source_store_read', 'error_handled' => true]);
                if (hash('sha256', $original) !== data_get($document->metadata, 'email_triage.original_hash')) {
                    return null;
                }
            } catch (\Throwable) {
                return null;
            }
            $evidenceOrigin = 'verified_email_original';
            // Search tags locate the email; a generated classification is not
            // the sender's evidence and must never become a literal quotation.
            $isShort = mb_strlen($original) <= (int) config('kb.investigation.full_source_max_chars', 24000);
            $usedChunks = $chunks;
            if ($isShort) {
                $excerpt = $original;
            } else {
                $anchorText = (string) $chunks->firstWhere('id', $chunkId)?->chunk_text;
                $position = $anchorText === '' ? false : mb_strpos($original, trim($anchorText));
                if ($position === false) {
                    // The card separator can be assigned to the last original
                    // chunk. Remove only that trailing Markdown rule, then
                    // require an exact literal match in the verified original.
                    $withoutSeparator = trim(preg_replace('/(?:\R[\t ]*)+---[\t ]*\z/u', '', trim($anchorText)) ?? '');
                    if ($withoutSeparator !== '' && $withoutSeparator !== trim($anchorText)) {
                        $position = mb_strpos($original, $withoutSeparator);
                    }
                }
                if ($position === false) {
                    return null;
                }
                $start = max(0, $position - intdiv($window, 3));
                if ($start > 0 && $window >= 600) {
                    // Preserve the email identity and table column headings.
                    // A middle-of-report row otherwise loses the labels that
                    // explain adjacent values. Both portions remain literal;
                    // the omission is explicit and never claims completeness.
                    $headerSize = min(1000, intdiv($window, 6));
                    $gap = "\n\n[... omitted source text ...]\n\n";
                    $excerpt = mb_substr($original, 0, $headerSize).$gap
                        .mb_substr($original, $start, $window - $headerSize - mb_strlen($gap));
                } else {
                    $excerpt = mb_substr($original, $start, $window);
                }
                $usedChunks = $chunks->where('id', $chunkId);
            }
        } else {
            $selection = $isShort ? $chunks : $this->neighboringChunks($chunks, $anchor->chunk_order, $sessionContext);
            [$excerpt, $usedChunks] = $this->renderWindow($selection, $anchor->chunk_order, $isShort, $sessionContext);
        }

        return $this->source($candidate, $document, $chunks, $usedChunks, $excerpt, $isShort, $evidenceOrigin);
    }

    private function mayRead(KnowledgeDocument $document, ?string $projectKey, ?User $actor): bool
    {
        return $document->status !== 'archived' && ($projectKey === null || $document->project_key === $projectKey)
            && ($actor !== null ? $actor->hasDocumentAccess($document, 'view')
                : ($projectKey === null || $document->source_acl_enforced_at === null));
    }

    private function hasVerifiedEmail(KnowledgeDocument $document): bool
    {
        $connector = data_get($document->metadata, 'connector');

        return is_string($connector) && EmailConnectorRegistry::supportsKey($connector)
            && data_get($document->metadata, 'attachment_filename') === null
            && (bool) data_get($document->metadata, 'email_triage.evaluation_id');
    }

    private function isShort(Collection $chunks, int $characters): bool
    {
        return $characters + max(0, $chunks->count() - 1) * 2 <= (int) config('kb.investigation.full_source_max_chars', 24000);
    }

    private function neighboringChunks(Collection $chunks, int $order, bool $session): Collection
    {
        $radius = max(0, (int) ($session ? config('agent.session_evidence.long_source_neighbor_radius', 4)
            : config('kb.investigation.long_source_neighbor_radius', 1)));

        return $chunks->filter(fn (KnowledgeChunk $chunk): bool => abs($chunk->chunk_order - $order) <= $radius)->values();
    }

    private function windowLength(bool $session): int
    {
        return max(1, (int) ($session ? config('agent.session_evidence.long_source_max_chars', 24000)
            : config('kb.investigation.long_source_max_chars', 9000)));
    }

    private function renderWindow(Collection $chunks, int $order, bool $short, bool $session): array
    {
        $excerpt = $chunks->pluck('chunk_text')->implode("\n\n");
        if ($short) {
            return [$excerpt, $chunks];
        }
        $window = $this->windowLength($session);
        $anchorOffset = $chunks->where('chunk_order', '<', $order)
            ->sum(fn (KnowledgeChunk $chunk): int => mb_strlen((string) $chunk->chunk_text) + 2);
        $start = $session ? min(max(0, $anchorOffset - intdiv($window, 3)), max(0, mb_strlen($excerpt) - $window)) : 0;
        $offset = 0;
        $used = $chunks->filter(function (KnowledgeChunk $chunk) use (&$offset, $start, $window): bool {
            $end = $offset + mb_strlen((string) $chunk->chunk_text);
            $included = $end > $start && $offset < $start + $window;
            $offset = $end + 2;

            return $included;
        })->values();

        return [mb_substr($excerpt, $start, $window), $used];
    }

    private function source(array $candidate, KnowledgeDocument $document, Collection $chunks, Collection $usedChunks,
        string $excerpt, bool $isShort, ?string $evidenceOrigin = null): ?array
    {
        $excerpt = trim($excerpt);
        if ($excerpt === '') {
            return null;
        }

        return [
            'document_id' => (int) $document->id,
            'retrieved_at' => now()->toIso8601String(),
            'title' => (string) $document->title,
            'source_path' => (string) $document->source_path,
            'source_type' => (string) $document->source_type,
            'excerpt' => $excerpt,
            'complete_source' => $isShort,
            'chunk_ids' => $usedChunks->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
            'candidate' => $candidate,
            'coverage' => ['total_chunks' => $chunks->count(), 'read_chunk_ids' => $usedChunks->pluck('id')->all(),
                'partial' => ! $isShort, 'unread_chunk_ids' => $chunks->whereNotIn('id', $usedChunks->pluck('id')->all())->pluck('id')->all()],
            ...$evidenceOrigin === null ? [] : ['evidence_origin' => $evidenceOrigin],
        ];
    }

    private function readDocumentContext(array $candidate, int $documentId, ?int $chunkId, string $anchor, string $projectKey,
        ?User $actor, ?RetrievalFilters $filters, ?Closure $diagnostics): ?array
    {
        if ($chunkId === null) {
            return null;
        }
        $expanded = $this->readCandidate(['document' => ['id' => $documentId], 'chunk_id' => $chunkId, 'session_document_context' => true],
            $projectKey, $actor, $filters, $diagnostics);

        return $expanded !== null && str_contains($expanded['excerpt'], $anchor) ? [...$expanded, 'candidate' => $candidate] : null;
    }
}
