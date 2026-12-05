<?php

return [
    // Map of tenant IDs to project keys. An empty map keeps the feature off.
    'projects' => json_decode((string) env('KB_PROJECT_MANUAL_PROJECTS', '{}'), true) ?: [],
    'tokens' => (int) env('KB_PROJECT_MANUAL_TOKENS', 8000),
    'interpretation_context_tokens' => (int) env('KB_PROJECT_MANUAL_MODEL_CONTEXT', 0),
    'recent_tokens' => 2000,
    'debounce_seconds' => 30,
    'batch_size' => 12,
];
