export const PROVIDER_NAMES: Record<string, string> = {
    openai: 'OpenAI',
    anthropic: 'Anthropic',
    gemini: 'Google Gemini',
    openrouter: 'OpenRouter',
    regolo: 'Regolo',
};

export const RUNTIME_GROUPS = [
    {
        id: 'ai',
        title: 'AI providers',
        intro: 'Choose the default chat provider and manage each integration.',
        sections: [
            { id: 'ai-default', title: 'Default chat routing', fields: ['ai.default'] },
            ...Object.entries(PROVIDER_NAMES).map(([id, title]) => ({
                id,
                title,
                fields: [
                    `ai.providers.${id}.models.text.default`,
                    `ai.providers.${id}.key`,
                    ...(id === 'openrouter' ? ['ai.providers.openrouter.x_title'] : []),
                ],
            })),
        ],
    },
    {
        id: 'knowledge-base',
        title: 'Knowledge Base settings',
        intro: 'Tune Markdown ingestion, embedding reuse, and retrieval.',
        sections: [
            { id: 'kb-ingestion', title: 'Ingestion and indexing', fields: ['kb.chunking.overlap_tokens'] },
            { id: 'kb-embeddings', title: 'Embedding cache', fields: ['kb.embedding_cache.enabled', 'kb.embedding_cache.retention_days'] },
            {
                id: 'kb-retrieval',
                title: 'Retrieval and ranking',
                fields: ['kb.default_limit', 'kb.default_min_similarity', 'kb.reranking.enabled', 'kb.prompt.timezone'],
            },
        ],
    },
];

const PROVIDER_DEFAULT_MODELS: Record<string, string> = {
    openai: 'gpt-4o',
    anthropic: 'claude-sonnet-4-20250514',
    gemini: 'gemini-2.0-flash',
    openrouter: 'openai/gpt-4o-mini',
    regolo: 'Llama-3.3-70B-Instruct',
};

type FieldCopy = { label: string; hint: string; detail: string; defaultValue: string };

export const RUNTIME_FIELDS: Record<string, FieldCopy> = {
    'ai.default': {
        label: 'Default chat provider',
        hint: 'Applies when the organisation has no provider override.',
        detail: 'Changes the platform fallback for chat and related text requests. Embeddings keep their deployment configuration.',
        defaultValue: 'OpenAI',
    },
    'ai.providers.openrouter.x_title': {
        label: 'OpenRouter application name',
        hint: 'Attribution sent with OpenRouter requests.',
        detail: 'Sets the application title in the attribution header. An empty field saves an empty title.',
        defaultValue: 'AskMyDocs',
    },
    'kb.chunking.overlap_tokens': {
        label: 'Markdown chunk overlap',
        hint: 'Approximate tokens carried from one chunk into the next.',
        detail: 'Applies to new or changed Markdown during ingestion. Existing chunks stay indexed as they are. Zero disables overlap.',
        defaultValue: '64',
    },
    'kb.embedding_cache.enabled': {
        label: 'Reuse embeddings',
        hint: 'Reuse vectors for matching text, provider and model.',
        detail: 'Disabling reuse sends requests directly to the configured embedding provider and leaves stored entries available for future reuse or pruning.',
        defaultValue: 'Enabled',
    },
    'kb.embedding_cache.retention_days': {
        label: 'Embedding cache retention',
        hint: 'Days since last use before an entry is eligible for pruning.',
        detail: 'The next scheduled prune uses this value. Earlier pruning can increase embedding requests.',
        defaultValue: '30',
    },
    'kb.default_limit': {
        label: 'Default retrieval limit',
        hint: 'Maximum primary chunks requested by standard chat retrieval.',
        detail: 'Search can return fewer matches. Increasing the limit can add context and increase latency or token use.',
        defaultValue: '8',
    },
    'kb.default_min_similarity': {
        label: 'Minimum cosine similarity',
        hint: 'Default score floor for semantic candidates in standard chat retrieval.',
        detail: 'Use a number from 0 to 1. Raising the floor makes candidate selection stricter. Other retrieval signals can still contribute context.',
        defaultValue: '0.30',
    },
    'kb.reranking.enabled': {
        label: 'Rerank candidates',
        hint: 'Reorder search candidates using additional relevance signals.',
        detail: 'Reranking can use keywords, headings and other configured signals alongside vector similarity. Changes affect subsequent searches.',
        defaultValue: 'Enabled',
    },
    'kb.prompt.timezone': {
        label: 'Knowledge prompt time zone',
        hint: 'Time zone used for the date and time in the knowledge prompt.',
        detail: 'Use an IANA name such as Europe/Rome or UTC. The application and scheduler keep their own time zones.',
        defaultValue: 'Europe/Rome',
    },
};

for (const [provider, model] of Object.entries(PROVIDER_DEFAULT_MODELS)) {
    RUNTIME_FIELDS[`ai.providers.${provider}.models.text.default`] = {
        label: 'Default text model',
        hint: 'Used when the request does not select a model.',
        detail: 'Enter the provider’s exact model identifier. Tenant, project, and per-request model selections keep their precedence.',
        defaultValue: model,
    };
    RUNTIME_FIELDS[`ai.providers.${provider}.key`] = {
        label: 'API key',
        hint: 'Enter a new key to save it in the encrypted vault.',
        detail: 'Used to authenticate requests to this provider. The panel only shows where the key comes from. Removing the override restores the configured fallback.',
        defaultValue: 'Absent',
    };
}

export const SOURCE_LABELS = {
    db: 'Database override',
    env: 'Environment',
    default: 'Configuration default',
    absent: 'Absent',
    unknown: 'Configuration source unverified',
} as const;

export const RESULT_LABELS = {
    ok: 'Setting saved.',
    conflict: 'This setting changed. Review the current value and try again.',
    expired: 'Your session needs a fresh security token. Try again.',
    invalid: 'Enter a value that matches the required format and range.',
    no_environment_value: 'There is no valid environment value to import.',
    unavailable: 'Runtime storage is unavailable.',
    failed: 'The setting could not be saved. Try again.',
} as const;
