<?php

declare(strict_types=1);

namespace App\Services\Kb\ProjectManual;

use App\Models\KbAnalysisSetting;
use App\Models\KnowledgeDocument;
use App\Models\User;
use Padosoft\LaravelAiFinOps\Contracts\TokenEstimator;

final class ProjectManual
{
    public static function enabled(string $tenant, string $project): bool
    {
        if ($project === '' || $project === '*') {
            return false;
        }

        return in_array($project, (array) (config('project-manual.projects', [])[$tenant] ?? []), true)
            || KbAnalysisSetting::query()->forTenant($tenant)->where('project_key', $project)
                ->where('project_manual_enabled', true)->exists();
    }

    public static function enable(string $tenant, string $project): void
    {
        KbAnalysisSetting::query()->upsert([
            'tenant_id' => $tenant,
            'project_key' => $project,
            'project_manual_enabled' => true,
        ], ['tenant_id', 'project_key'], ['project_manual_enabled']);
    }

    public static function canRead(User $actor, string $project): bool
    {
        return $actor->is_active && ($actor->canReadAllProjects() || in_array($project, $actor->allowedProjects(), true));
    }

    public static function maxTokens(): int
    {
        return min(32000, max(0, (int) config('project-manual.tokens', 8000)));
    }

    public static function tokens(string $text, string $model): int
    {
        if ($text === '') {
            return 0;
        }
        // The FinOps estimator can be heuristic. A byte-sensitive floor also
        // budgets code, identifiers and non-Latin text conservatively.
        return max(app(TokenEstimator::class)->estimate($text, $model)->input, (int) ceil(strlen($text) / 3));
    }

    public static function sourceRevision(KnowledgeDocument $document): string
    {
        return hash('sha256', json_encode([
            $document->getRawOriginal('version_hash'),
            $document->getRawOriginal('document_hash'),
            $document->getRawOriginal('indexed_at'),
        ], JSON_THROW_ON_ERROR));
    }
}
