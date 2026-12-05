<?php

declare(strict_types=1);

namespace App\Services\Kb\ProjectManual;

use App\Models\KbProjectManualDocument;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Scopes\AccessScopeScope;
use App\Services\Kb\KbSearchService;
use App\Services\Kb\Knowledge\KnowledgeSource;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\TenantContext;
use Illuminate\Support\Collection;

final readonly class ProjectManualReader
{
    private const SOURCE_LIMIT = 100;

    public function __construct(private KbSearchService $search, private KnowledgeSource $sources) {}

    /** A reader-specific projection. Its contents are only valid for this read. */
    public function read(string $tenant, string $project, User $actor, RetrievalFilters $filters, bool $fullCorpus = false): ?array
    {
        if (! ProjectManual::enabled($tenant, $project) || ! ProjectManual::canRead($actor, $project)
            || app(TenantContext::class)->current() !== $tenant) {
            return null;
        }

        // A queue has no reliable request principal. Apply the retrieval scope
        // explicitly and run the authoritative per-document check as well.
        $query = KnowledgeDocument::query()->withoutGlobalScope(AccessScopeScope::class)
            ->forTenant($tenant)->where('project_key', $project)->where('status', 'active');
        (new AccessScopeScope)->constrainForUser($query, $query->getModel(), $actor);
        if ($filters->docIds !== []) {
            $query->whereIn('id', $filters->docIds);
        }
        $latest = (clone $query)->whereNotNull('indexed_at')->orderByDesc('indexed_at')->orderByDesc('id')->limit(30)->get();
        $documents = $query->orderByRaw("CASE WHEN canonical_status = 'accepted' THEN 0 ELSE 1 END")
            ->orderByRaw('CASE WHEN indexed_at IS NULL THEN 1 ELSE 0 END')->orderByDesc('indexed_at')->orderByDesc('id')
            ->limit(self::SOURCE_LIMIT + 1)->get();
        $complete = $documents->count() <= self::SOURCE_LIMIT;
        $documents = $documents->take(self::SOURCE_LIMIT)->concat($latest)->keyBy('id')
            ->filter(fn (KnowledgeDocument $document) => $actor->hasDocumentAccess($document)
                && ! $this->sources->navigationOnly($document) && ! data_get($document->metadata, 'generated_fixture'));

        $contributions = KbProjectManualDocument::query()->forTenant($tenant)->where('project_key', $project)
            ->whereIn('document_id', $documents->keys())->get()->keyBy('document_id')
            ->filter(fn (KbProjectManualDocument $projection) => $projection->source_revision === ProjectManual::sourceRevision($documents[$projection->document_id]));
        $complete = $complete && $contributions->count() === $documents->count();
        $chunkIds = $contributions->flatMap(fn ($projection) => array_column($projection->payload['entries'], 'chunk_id'))->unique()->values();
        $scopedChunks = $this->matchingChunks($tenant, $documents->keys()->all(), $chunkIds->all(), $filters);

        $entries = $curated = $recent = $invoices = [];
        $classifiedInvoices = [];
        $updated = null;
        foreach ($contributions as $projection) {
            $document = $documents[$projection->document_id];
            $payload = $projection->payload;
            $complete = $complete && $payload['complete'];
            $passages = $this->passages($payload['entries'], $document, $scopedChunks);
            if ($payload['complete'] && $payload['available'] && $payload['invoice'] === 'other') {
                $classifiedInvoices[$document->id] = false;
            }
            if ($passages === []) {
                continue;
            }
            $updated = max($updated, $projection->updated_at?->toIso8601String());
            if ($payload['invoice'] !== 'other') {
                $dated = collect($passages)->firstWhere('category', 'recent');
                if ($dated !== null && $document->indexed_at !== null) {
                    $invoices[] = $dated;
                    if ($payload['complete']) {
                        $classifiedInvoices[$document->id] = $dated['id'];
                    }
                }
                continue;
            }

            array_push($entries, ...$passages);
            $ranked = collect($passages)->sortByDesc(fn ($entry) => match (true) {
                $entry['category'] === 'metrics' => 3,
                $entry['verified'] => 2,
                $entry['category'] !== 'overview' => 1,
                default => 0,
            });
            array_push($curated, ...$ranked->unique(fn ($entry) => $entry['heading'].'|'.$entry['category'])->take(4)->values()->all());
            if ($document->indexed_at !== null) {
                $recent[] = [...$passages[0], 'category' => 'recent'];
            }
        }

        usort($invoices, self::newest(...));
        usort($recent, self::newest(...));
        $invoices = array_slice($invoices, 0, 3);
        $model = (string) config('ai.question_preprocessor.model');
        $fresh = $this->limited([...$invoices, ...array_slice($recent, 0, 4)], min(ProjectManual::maxTokens(), (int) config('project-manual.recent_tokens', 2000)), $model);
        $freshIds = array_column($fresh, 'id');
        $remaining = ProjectManual::maxTokens() - $this->entryTokens($fresh, $model);
        $all = array_values(array_filter($entries, fn ($entry) => ! in_array($entry['id'], $freshIds, true)));
        $selected = $fullCorpus && $complete && $this->entryTokens($all, $model) <= $remaining
            ? $all : $this->limited(array_filter($curated, fn ($entry) => ! in_array($entry['id'], $freshIds, true)), $remaining, $model);

        // Prove the latest records by walking the authorized import prefix.
        // A missing classification or a newer record omitted by the budget
        // ends the proof, even if several older invoices are visible.
        $coveredInvoices = [];
        foreach ($latest as $document) {
            if (! $documents->has($document->id)) {
                continue;
            }
            if (! array_key_exists($document->id, $classifiedInvoices)) {
                break;
            }
            $id = $classifiedInvoices[$document->id];
            if ($id === false) {
                continue;
            }
            if (! in_array($id, $freshIds, true)) {
                break;
            }
            $coveredInvoices[] = $id;
            if (count($coveredInvoices) === 3) {
                break;
            }
        }

        return [
            'status' => $selected !== [] || $fresh !== [] ? 'ready' : ($documents->count() > $contributions->count() ? 'updating' : 'empty'),
            'updated_at' => $updated,
            'core' => $selected,
            'recent' => $fresh,
            'invoice_ids' => $coveredInvoices,
        ];
    }

    private function matchingChunks(string $tenant, array $documentIds, array $chunkIds, RetrievalFilters $filters): Collection
    {
        $eligible = [];
        // Batch for both parameter limits and adjacency-map size. Only hashes
        // cross the database boundary here; the text is already compiled.
        foreach (array_chunk($chunkIds, 500) as $batch) {
            $ids = $this->search->allowedMemoryChunks($documentIds, $batch, $filters)->pluck('id');
            foreach (KnowledgeChunk::query()->forTenant($tenant)->whereIn('id', $ids)->pluck('chunk_hash', 'id') as $id => $hash) {
                $eligible[$id] = $hash;
            }
        }

        return collect($eligible);
    }

    private function passages(array $entries, KnowledgeDocument $document, Collection $chunks): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if ($chunks->get($entry['chunk_id']) !== $entry['chunk_hash']) {
                continue;
            }
            $result[$entry['id']] = [...$entry, 'document_id' => $document->id, 'title' => (string) $document->title,
                'source_path' => $document->source_path, 'slug' => $document->slug, 'project_key' => $document->project_key,
                'imported_at' => $document->indexed_at?->toIso8601String()];
        }

        return array_values($result);
    }

    private static function newest(array $left, array $right): int
    {
        return [strtotime($right['imported_at']), $right['document_id']] <=> [strtotime($left['imported_at']), $left['document_id']];
    }

    private function limited(array $entries, int $budget, string $model): array
    {
        $result = [];
        foreach ($entries as $entry) {
            $cost = $this->entryTokens([$entry], $model);
            if ($cost <= $budget) {
                $result[] = $entry;
                $budget -= $cost;
            }
        }

        return $result;
    }

    private function entryTokens(array $entries, string $model): int
    {
        return ProjectManual::tokens(implode("\n", array_map(fn ($entry) => $entry['id'].' '.$entry['title'].' '.$entry['heading'].' '.$entry['text'], $entries)), $model);
    }
}
