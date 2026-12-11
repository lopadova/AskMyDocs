<?php

declare(strict_types=1);

return [
    'default' => env('DECISION_MODEL', 'jev'),
    // Application guardrail for sanitized UTF-8 JSON, NOT the model token window.
    // Questions retain their independent 12,000-byte limit in Decisions::decide().
    // Real mixed email/ERP cases exceed 80 KiB even after shared-source dedup.
    // Keep complete originals and contradictions; never truncate them to fit.
    'max_state_bytes' => (int) env('DECISION_MAX_STATE_BYTES', 131072),
    'models' => [
        'progressive_jev' => [
            'driver' => \App\Decisions\Models\JevDecisionModel::class,
            'model' => env('JEV_PROGRESSIVE_MODEL', 'typesafe/jev-1.13'),
            'timeout' => max(1, min(5, (int) env('JEV_PROGRESSIVE_TIMEOUT', 3))),
        ],
        // Knowledge thresholds are measured against this snapshot, independently
        // of other decision consumers. A model change requires recalibration.
        'knowledge_jev' => [
            'driver' => \App\Decisions\Models\JevDecisionModel::class,
            'model' => env('KB_KNOWLEDGE_JEV_MODEL', 'typesafe/jev-1.13-20260917'),
            'timeout' => (int) env('JEV_TIMEOUT', 15),
        ],
        'jev' => [
            'driver' => \App\Decisions\Models\JevDecisionModel::class,
            'model' => env('JEV_MODEL', 'typesafe/jev-1.13'),
            'timeout' => (int) env('JEV_TIMEOUT', 15),
        ],
    ],
];
