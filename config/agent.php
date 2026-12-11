<?php

declare(strict_types=1);

return [
    'diagnostics' => [
        // Explicit immutable deployment label/commit SHA. Never shell out or read .git on requests.
        'release' => env('APP_RELEASE'),
    ],
    'tenant_instructions' => '',
    'two_call_search' => [
        'enabled' => (bool) env('AGENT_TWO_CALL_SEARCH', false),
        'interpretation_tokens' => 4000,
        'answer_tokens' => 8000,
        'answer_timeout_seconds' => 8,
        'fallback_timeout_seconds' => 20,
    ],
    'waves' => [
        'intent_kb_dedup' => (bool) env('AGENT_INTENT_KB_DEDUP', true),
        'semantic_kb_dedup' => (bool) env('AGENT_SEMANTIC_KB_DEDUP', true),
        'ranked_web_kb' => (bool) env('AGENT_RANKED_WEB_KB', true),
        'enabled' => (bool) env('AGENT_WAVES_ENABLED', true),
        'combined_initial_planning' => (bool) env('AGENT_COMBINED_INITIAL_PLANNING', true),
        'combined_post_research_answer' => (bool) env('AGENT_COMBINED_POST_RESEARCH_ANSWER', false),
        'concurrency' => max(1, (int) env('AGENT_WAVE_CONCURRENCY', 10)),
        // A task boots a whole PHP application. Keep the default safe for the
        // 512 MiB development worker, independently of logical wave width.
        'process_concurrency' => max(1, (int) env('AGENT_WAVE_PROCESS_CONCURRENCY', 2)),
        'timeout_seconds' => max(1, (int) env('AGENT_WAVE_TIMEOUT_SECONDS', 45)),
        'exact_source_fast_path' => (bool) env('AGENT_EXACT_SOURCE_FAST_PATH', false),
        'batch_kb_source_reads' => (bool) env('AGENT_BATCH_KB_SOURCE_READS', false),
        'exact_embedding_timeout_seconds' => max(1, (int) env('AGENT_EXACT_EMBEDDING_TIMEOUT_SECONDS', 10)),
        'minimum_dispatch_seconds' => max(1, (int) env('AGENT_WAVE_MINIMUM_DISPATCH_SECONDS', 5)),
    ],
    'progressive' => [
        'enabled' => (bool) env('AGENT_PROGRESSIVE_ANSWERS_ENABLED', true),
        'research_results' => (bool) env('AGENT_PROGRESSIVE_RESEARCH_RESULTS', true),
        'review' => [
            'enabled' => (bool) env('AGENT_PROGRESSIVE_REVIEW', true),
            'model' => env('AGENT_PROGRESSIVE_SUMMARY_MODEL'),
            'timeout_seconds' => (int) env('AGENT_PROGRESSIVE_SUMMARY_TIMEOUT', 3),
            'max_results' => (int) env('AGENT_PROGRESSIVE_REVIEW_MAX_RESULTS', 4),
        ],
    ],
    'progressive_orders' => [
        'enabled' => (bool) env('AGENT_PROGRESSIVE_ORDERS', false),
        'contract' => json_decode((string) env('AGENT_PROGRESSIVE_ORDERS_CONTRACT', ''), true),
    ],
    'session_evidence' => [
        'previous_turns' => 12,
        'previous_bytes' => max(0, (int) env('AGENT_SESSION_EVIDENCE_BYTES', 262144)),
        'long_source_neighbor_radius' => 4,
        'long_source_max_chars' => 24000,
    ],
    'finalization' => ['safety_seconds' => 5, 'provider_reserve_seconds' => 10, 'repair_min_seconds' => 45, 'presentation_min_seconds' => 45],
    'queue' => env('AGENT_QUEUE', 'agent'),
    'session_queue' => env('AGENT_SESSION_QUEUE', 'agent-session'),
    'concurrent_session' => (bool) env('AGENT_CONCURRENT_SESSION', true),
    'verify_session_workers' => env('APP_ENV') !== 'testing',
    // Must remain below the queue connection's retry_after. See the reasoning runbook.
    'job_timeout_seconds' => (int) env('AGENT_JOB_TIMEOUT', 120),
    'planner' => [
        'mode' => env('AGENT_PLANNER_MODE', 'classic'),
        // Avoid starting another planning round without enough collection time.
        'time_reserve_seconds' => (int) env('AGENT_PLANNER_TIME_RESERVE_SECONDS', 30),
        'max_actions_per_plan' => (int) env('AGENT_MAX_ACTIONS_PER_PLAN', 20),
        'router_catalog_limit' => (int) env('AGENT_ROUTER_CATALOG_LIMIT', 40),
        'candidate_limit' => (int) env('AGENT_PLANNER_CANDIDATE_LIMIT', 8),
    ],
    'synthesis' => [
        'request_timeout_seconds' => max(1, (int) env('AGENT_TEXT_REQUEST_TIMEOUT_SECONDS', 60)),
        'reasoning_effort' => env('AGENT_TEXT_REASONING_EFFORT', 'low'),
        'time_reserve_seconds' => (int) env('AGENT_SYNTHESIS_TIME_RESERVE_SECONDS', 60),
        // Provider-native model ids; null inherits the selected chat model.
        'model' => env('AGENT_ANSWER_MODEL'),
        'repair_model' => env('AGENT_ANSWER_REPAIR_MODEL'),
        // Reasoning may exhaust the ordinary completion budget before the
        // structured tool arguments finish. Only the one retry gets more room.
        'structured_retry_max_tokens' => (int) env('AGENT_STRUCTURED_RETRY_MAX_TOKENS', 16384),
    ],
    'presentation' => [
        'enabled' => (bool) env('AGENT_PRESENTATION_ENABLED', true),
        // Inherits the answer model unless a separate provider-native id is chosen.
        'model' => env('AGENT_PRESENTATION_MODEL'),
    ],
    'grounding' => [
        // Agent answers are assembled from evidence-bound claims. This remains
        // configurable only as an emergency rollback; production defaults to
        // fail closed for every agent surface.
        'enabled' => (bool) env('AGENT_CLAIM_GROUNDING_ENABLED', true),
        // Batch Jev validation is the default on every agent surface. Disable
        // this switch to roll back to the previous literal-quote gate.
        'batch' => ['enabled' => (bool) env('AGENT_BATCH_SEMANTIC_GROUNDING_ENABLED', true)],
        'semantic' => [
            'enabled' => (bool) env('AGENT_SEMANTIC_GROUNDING_ENABLED', false),
            // No universal default: calibrate this on labeled agent turns before enabling.
            'threshold' => env('AGENT_SEMANTIC_GROUNDING_THRESHOLD', 0.8),
        ],
    ],
    'events' => [
        'poll_ms' => (int) env('AGENT_EVENT_POLL_MS', 100),
        'stream_seconds' => (float) env('AGENT_EVENT_STREAM_SECONDS', 25),
    ],
    'tools' => [
        'pagination_max_pages' => (int) env('AGENT_PAGINATION_MAX_PAGES', 100),
        'fanout_max_items' => (int) env('AGENT_FANOUT_MAX_ITEMS', 100),
        'fanout_concurrency' => (int) env('AGENT_FANOUT_CONCURRENCY', 5),
        'fanout_driver' => env('AGENT_FANOUT_DRIVER', 'process'),
        'fanout_timeout_seconds' => (int) env('AGENT_FANOUT_TIMEOUT_SECONDS', 90),
    ],
    'limits' => [
        'iterations' => (int) env('AGENT_ITERATION_LIMIT', 8),
        'logical_soft' => (int) env('AGENT_LOGICAL_SOFT_LIMIT', 12),
        'logical_hard' => (int) env('AGENT_LOGICAL_HARD_LIMIT', 25),
        'physical_hard' => (int) env('AGENT_PHYSICAL_HARD_LIMIT', 100),
        'consecutive_errors' => (int) env('AGENT_CONSECUTIVE_ERROR_LIMIT', 3),
        'duplicate_calls' => (int) env('AGENT_DUPLICATE_CALL_LIMIT', 2),
        // Stops the knowledge-base tool after this many DIFFERENT queries in
        // a row that each failed to surface any evidence the run didn't
        // already have — a safety net against the planner blindly guessing
        // topic after topic on a question with no answerable query (e.g. a
        // catalog/overview request search_knowledge_base can't satisfy).
        // Fixed regardless of investigation depth by design (AgentBudgetTracker::
        // DEPTH_SCALED_LIMITS deliberately excludes it) — a higher depth
        // should search MORE when it's finding something, never search
        // blindly longer once it demonstrably isn't.
        'consecutive_unproductive_searches' => (int) env('AGENT_CONSECUTIVE_UNPRODUCTIVE_SEARCH_LIMIT', 3),
        'interactive_time_seconds' => (int) env('AGENT_INTERACTIVE_TIME_LIMIT', 60),
        'bulk_time_seconds' => (int) env('AGENT_BULK_TIME_LIMIT', 90),
        'evidence_bytes' => (int) env('AGENT_EVIDENCE_BYTE_LIMIT', 524288),
        'confirmation_logical_extension_max' => (int) env('AGENT_CONFIRMATION_LOGICAL_EXTENSION_MAX', 25),
        'confirmation_physical_extension_max' => (int) env('AGENT_CONFIRMATION_PHYSICAL_EXTENSION_MAX', 100),
    ],
    /*
    |--------------------------------------------------------------------------
    | Investigation depth (1-5, user-facing "livello di approfondimento")
    |--------------------------------------------------------------------------
    |
    | Authenticated text chat uses depth as the maximum path length in the
    | dependency graph. The multipliers below apply to other agent paths.
    |
    */
    'depth' => [
        'multipliers' => [
            1 => (float) env('AGENT_DEPTH_MULTIPLIER_1', 0.5),
            2 => (float) env('AGENT_DEPTH_MULTIPLIER_2', 0.75),
            3 => (float) env('AGENT_DEPTH_MULTIPLIER_3', 1.0),
            4 => (float) env('AGENT_DEPTH_MULTIPLIER_4', 2.0),
            5 => (float) env('AGENT_DEPTH_MULTIPLIER_5', 3.0),
        ],
        'default' => (int) env('AGENT_DEPTH_DEFAULT', 3),
    ],
    'locales' => [
        'supported' => array_values(array_filter(array_map(
            static fn (string $locale): string => trim($locale),
            explode(',', (string) env('AGENT_SUPPORTED_LOCALES', 'en,it')),
        ))),
        'fallback' => env('APP_LOCALE', 'en'),
    ],
];
