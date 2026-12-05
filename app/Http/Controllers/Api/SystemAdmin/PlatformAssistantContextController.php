<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SystemAdmin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Padosoft\AgentSidebar\PageContext;

final class PlatformAssistantContextController
{
    public function __invoke(Request $request, PageContext $pages): JsonResponse
    {
        $context = $pages->share($request);
        abort_if($context === null, 403);

        return response()->json($context);
    }
}
