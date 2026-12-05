<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Jobs\CompileProjectManualJob;
use App\Models\User;
use App\Services\Kb\ProjectManual\ProjectManual;
use App\Services\Kb\ProjectManual\ProjectManualCompiler;
use App\Services\Kb\ProjectManual\ProjectManualReader;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class KbProjectManualController
{
    public function __construct(private TenantContext $tenants, private ProjectManualReader $reader, private ProjectManualCompiler $compiler) {}

    public function __invoke(Request $request, string $project): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 404);
        $tenant = $this->tenants->current();
        $manual = $this->reader->read($tenant, $project, $actor, RetrievalFilters::forLegacyProject($project));
        abort_if($manual === null, 404);
        $canRefresh = $actor->hasAnyRole(['admin', 'super-admin']);

        $sections = [];
        foreach ([...$manual['core'], ...$manual['recent']] as $entry) {
            $sections[$entry['category']][] = array_intersect_key($entry, array_flip([
                'id', 'document_id', 'chunk_id', 'title', 'heading', 'text', 'imported_at',
            ]));
        }

        return response()->json([
            'status' => $manual['status'],
            'updated_at' => $manual['updated_at'],
            'can_refresh' => $canRefresh,
            ...$canRefresh ? ['needs_refresh' => $this->compiler->needsRefresh($tenant, $project)] : [],
            'sections' => collect(['overview', 'procedures', 'decisions', 'metrics', 'recent'])
                ->filter(fn ($key) => isset($sections[$key]))
                ->map(fn ($key) => ['key' => $key, 'entries' => $sections[$key]])->values()->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, string $project): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->hasAnyRole(['admin', 'super-admin']), 403);
        $tenant = $this->tenants->current();
        abort_unless(ProjectManual::enabled($tenant, $project) && ProjectManual::canRead($actor, $project), 404);

        if (! $this->compiler->needsRefresh($tenant, $project)) {
            return response()->json(['status' => 'current']);
        }

        abort_unless(CompileProjectManualJob::schedule($tenant, $project, delaySeconds: 0), 503);

        return response()->json(['status' => 'queued'], 202);
    }
}
