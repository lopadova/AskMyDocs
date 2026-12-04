<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SystemAdmin;

use App\Services\RuntimeSettings\ManageGlobalSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class GlobalSettingsController
{
    public function index(ManageGlobalSettings $settings): JsonResponse
    {
        try {
            return response()->json($settings->all())->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            return $this->unavailable($exception);
        }
    }

    public function update(Request $request, ManageGlobalSettings $settings, string $key): JsonResponse
    {
        // Read JSON directly so an intentional empty string survives Laravel's
        // TrimStrings and ConvertEmptyStringsToNull middleware.
        $body = $request->isJson() ? json_decode($request->getContent(), true) : null;
        $action = $body['action'] ?? null;
        $revision = $body['revision'] ?? null;
        try {
            $status = is_string($action) && ($revision === null || (is_string($revision) && Str::isUuid($revision)))
                ? $settings->change(
                    $key, $action, $revision, (int) $request->user()->getAuthIdentifier(),
                    $body['value'] ?? null, ($body['confirm_overwrite'] ?? false) === true,
                )
                : 'invalid';
        } catch (Throwable $exception) {
            return $this->unavailable($exception);
        }

        return response()->json(['status' => $status], match ($status) {
            'ok' => 200,
            'conflict' => 409,
            'unavailable' => 503,
            default => 422,
        })->header('Cache-Control', 'no-store');
    }

    private function unavailable(Throwable $exception): JsonResponse
    {
        Log::error('Platform runtime settings storage operation failed.', ['exception_type' => $exception::class]);

        return response()->json(['status' => 'unavailable'], 503)->header('Cache-Control', 'no-store');
    }
}
