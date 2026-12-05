<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\Kb\ProjectManual\ProjectManualReader;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class KbProjectManualController
{
    public function __invoke(Request $request, string $project, TenantContext $tenants, ProjectManualReader $reader): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 404);
        $manual = $reader->read($tenants->current(), $project, $actor, RetrievalFilters::forLegacyProject($project));
        abort_if($manual === null, 404);

        $sections = [];
        foreach ([...$manual['core'], ...$manual['recent']] as $entry) {
            $sections[$entry['category']][] = array_intersect_key($entry, array_flip([
                'id', 'document_id', 'chunk_id', 'title', 'heading', 'text', 'imported_at',
            ]));
        }

        return response()->json([
            'status' => $manual['status'],
            'updated_at' => $manual['updated_at'],
            'sections' => collect(['overview', 'procedures', 'decisions', 'metrics', 'recent'])
                ->filter(fn ($key) => isset($sections[$key]))
                ->map(fn ($key) => ['key' => $key, 'entries' => $sections[$key]])->values()->all(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
