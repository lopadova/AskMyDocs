<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SystemAdmin;

use App\Services\RuntimeSettings\DeploymentSettingsDiagnostics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DeploymentSettingsController
{
    public function __invoke(Request $request, DeploymentSettingsDiagnostics $diagnostics): JsonResponse
    {
        if ($request->query() !== []) {
            return response()->json(['status' => 'invalid'], 422)->header('Cache-Control', 'no-store');
        }

        return response()->json(['fields' => $diagnostics->all()])->header('Cache-Control', 'no-store');
    }
}
