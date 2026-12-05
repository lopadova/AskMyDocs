<?php

declare(strict_types=1);

namespace App\Services\Kb\ProjectManual;

use App\Connectors\Freshdesk\FreshdeskCaseStudyLineage;
use App\Models\KbProjectManualDocument;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeExtraction;
use App\Models\KnowledgeObservation;
use App\Scopes\AccessScopeScope;
use App\Services\Kb\Knowledge\KnowledgeSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ProjectManualCompiler
{
    public function __construct(private KnowledgeSource $sources) {}

    /** Process only out-of-date sources. A bounded job can yield to other projects. */
    public function compile(string $tenant, string $project, int $limit): bool
    {
        $pending = $this->pendingDocuments($tenant, $project)
            ->orderByDesc('indexed_at')->orderByDesc('id')->limit($limit + 1)->get();

        foreach ($pending->take($limit) as $document) {
            $this->compileDocument($document);
        }

        return $pending->count() > $limit;
    }

    public function needsRefresh(string $tenant, string $project): bool
    {
        return $this->pendingDocuments($tenant, $project)->exists();
    }

    private function pendingDocuments(string $tenant, string $project): Builder
    {
        return $this->documents($tenant, $project)
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('kb_project_manual_documents as manual')
                    ->whereColumn('manual.document_id', 'knowledge_documents.id');
                foreach (['version_hash', 'document_hash', 'indexed_at'] as $column) {
                    $query->where(fn ($same) => $same->whereColumn('manual.'.$column, 'knowledge_documents.'.$column)
                        ->orWhere(fn ($null) => $null->whereNull('manual.'.$column)->whereNull('knowledge_documents.'.$column)));
                }
                $query->whereNotExists(fn ($runs) => $runs->selectRaw('1')->from('knowledge_extractions as extraction')
                    ->whereColumn('extraction.knowledge_document_id', 'knowledge_documents.id')
                    ->whereColumn('extraction.tenant_id', 'knowledge_documents.tenant_id')
                    ->whereIn('extraction.status', ['complete', 'partial'])
                    ->whereRaw('extraction.id > COALESCE(manual.extraction_id, 0)'));
            });
    }

    private function documents(string $tenant, string $project): Builder
    {
        return KnowledgeDocument::query()->withoutGlobalScope(AccessScopeScope::class)
            ->forTenant($tenant)->where('project_key', $project)->where('status', 'active');
    }

    private function latestExtraction(KnowledgeDocument $document): ?int
    {
        $id = KnowledgeExtraction::query()->forTenant($document->tenant_id)
            ->where('knowledge_document_id', $document->id)->whereIn('status', ['complete', 'partial'])->max('id');

        return $id === null ? null : (int) $id;
    }

    private function compileDocument(KnowledgeDocument $document): void
    {
        $revision = ProjectManual::sourceRevision($document);
        $extraction = $this->latestExtraction($document);
        $payload = $this->contributions($document, $extraction, $revision);

        DB::transaction(function () use ($document, $revision, $extraction, $payload): void {
            $current = $this->documents($document->tenant_id, $document->project_key)->lockForUpdate()->find($document->id);
            if ($current === null || ProjectManual::sourceRevision($current) !== $revision
                || $this->latestExtraction($current) !== $extraction) {
                return;
            }

            KbProjectManualDocument::query()->forTenant($current->tenant_id)->updateOrCreate(['document_id' => $current->id], [
                'tenant_id' => $current->tenant_id, 'project_key' => $current->project_key,
                'source_revision' => $revision,
                'version_hash' => $current->getRawOriginal('version_hash'),
                'document_hash' => $current->getRawOriginal('document_hash'),
                'indexed_at' => $current->getRawOriginal('indexed_at'),
                'extraction_id' => $extraction, 'payload' => $payload,
            ]);
        }, 3);
    }

    private function contributions(KnowledgeDocument $document, ?int $extraction, string $revision): array
    {
        $payload = ['available' => false, 'complete' => false, 'invoice' => 'unknown', 'entries' => []];
        if ($this->sources->navigationOnly($document) || data_get($document->metadata, 'generated_fixture')
            || $document->source_type === FreshdeskCaseStudyLineage::SOURCE_TYPE
            || (data_get($document->metadata, 'email_triage.evaluation_id') && ! data_get($document->metadata, 'attachment_filename'))) {
            return $payload;
        }

        $quotes = $extraction === null ? collect() : KnowledgeObservation::query()->forTenant($document->tenant_id)
            ->where('extraction_id', $extraction)->orderBy('id')->limit(80)->pluck('quote')
            ->filter(fn ($quote) => is_string($quote) && mb_strlen($quote) >= 16)->unique();
        $invoiceTitle = preg_match('/\b(?:invoice|fattura)\b/iu', (string) $document->title) === 1;
        $bytes = 0;
        $complete = true;
        $entries = [];
        $invoice = $invoiceTitle ? 'unknown' : 'other';
        foreach ($document->chunks()->forTenant($document->tenant_id)->orderBy('chunk_order')->orderBy('id')->cursor() as $chunk) {
            $body = (string) $chunk->chunk_text;
            $bytes += strlen($body);
            if ($bytes > 150000 || count($entries) >= 220) {
                $complete = false;
                break;
            }
            $heading = is_array($chunk->heading_path) ? implode(' / ', $chunk->heading_path) : (string) $chunk->heading_path;
            $verified = $quotes->filter(fn ($quote) => str_contains($body, $quote));
            $segments = preg_split('/\R\h*\R/u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [$body];
            foreach ($segments as $segment) {
                // Preserve exact source passages and bound even a single large table or paragraph.
                foreach (mb_str_split($segment, 1350) as $part) {
                    $text = trim($part);
                    if ($text === '') {
                        continue;
                    }
                    $category = $this->category($document, $heading, $text);
                    $invoiceLabel = preg_match('/^\h*(?:invoice|fattura)\b(?:\h*[:#-]?\h*(?:n[o°.]?\h*)?[\pL\pN_-]*\d)/imu', $text) === 1;
                    if (($invoiceTitle || $invoiceLabel)
                        && preg_match('/\b(?:\d{4}-\d{2}-\d{2}|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4})\b/u', $text) === 1) {
                        $invoice = 'dated';
                        $category = 'recent';
                    } elseif ($invoiceLabel && $invoice !== 'dated') {
                        $invoice = 'unknown';
                    }
                    $entries[] = [
                        'id' => hash('sha256', $document->id.'|'.$revision.'|'.$chunk->id.'|'.$text),
                        'chunk_id' => $chunk->id, 'chunk_hash' => hash('sha256', $body),
                        'heading' => mb_substr($heading, 0, 170), 'text' => $text,
                        'category' => $category, 'verified' => $verified->contains(fn ($quote) => str_contains($text, $quote)),
                    ];
                    if (count($entries) === 220) {
                        $complete = false;
                        break 3;
                    }
                }
            }
        }

        return ['available' => $entries !== [], 'complete' => $complete, 'invoice' => $invoice, 'entries' => $entries];
    }

    private function category(KnowledgeDocument $document, string $heading, string $text): string
    {
        if (preg_match('/\b(?:KPI|metric|metrica|indicatore|SLA)\b/iu', $heading.' '.$text) === 1
            && preg_match('/\d/u', preg_replace('/\b(?:20\d{2}(?:-\d{2}-\d{2})?|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}|Q[1-4])\b/iu', '', $text) ?? '') === 1
            && preg_match('/\b(?:20\d{2}|quarter|trimestre|annuale|annual|mensile|monthly|settimanale|weekly)\b/iu', $text) === 1) {
            return 'metrics';
        }

        return match ($document->canonical_type) {
            'decision' => 'decisions',
            'runbook', 'procedure', 'playbook' => 'procedures',
            default => match (true) {
                preg_match('/\b(?:procedure|runbook|playbook|procedura|istruzioni)\b/iu', $heading) === 1 => 'procedures',
                preg_match('/\b(?:decision|decisione|decisioni|ADR)\b/iu', $heading) === 1 => 'decisions',
                default => 'overview',
            },
        };
    }
}
