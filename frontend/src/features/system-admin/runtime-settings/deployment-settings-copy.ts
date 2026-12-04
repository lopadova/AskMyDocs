import { SOURCE_LABELS } from './runtime-settings-copy';

export const DEPLOYMENT_SOURCES = {
    env: SOURCE_LABELS.env,
    default: SOURCE_LABELS.default,
    config: 'Deployment configuration',
    schema: 'PostgreSQL schema',
    unknown: SOURCE_LABELS.unknown,
};

export const DEPLOYMENT_STATES = {
    available: 'Available',
    unknown: 'Could not determine',
    hidden: 'Configured · value hidden',
    none: 'No prefix',
    model_defined: 'Determined by the model',
    not_applicable: 'Requires PostgreSQL',
};

export const EMBEDDING_SELECTION = {
    explicit: 'Explicitly selected',
    inherited: 'From the deployment chat default',
    automatic: 'Automatic provider fallback',
};

const VECTOR_CHANGE = 'Plan a deploy with compatible vector column widths and indexes. Re-embed the stored chunks and rebuild the embedding cache before cutover.';

export const DEPLOYMENT_GROUPS = [
    {
        title: 'Embeddings and vector schema',
        fields: [
            {
                key: 'ai.embeddings_provider', label: 'Embedding provider',
                reason: 'Existing vectors depend on the provider and model that generated them.',
                change: 'Set AI_EMBEDDINGS_PROVIDER in the deployment and plan a re-embedding run before switching traffic.',
            },
            {
                key: 'ai.embeddings_model', label: 'Embedding model',
                reason: 'Vectors from different models may be incompatible even at the same width.',
                change: 'Update the selected provider’s embedding model in deployment configuration, then re-embed the stored chunks.',
            },
            {
                key: 'ai.embeddings_request_dimensions', label: 'Embedding request dimensions',
                reason: 'The provider adapter controls the vector width it requests.',
                change: 'Verify the model and the driver’s output width before changing the deployment. Some providers determine the width from the model.',
            },
            {
                key: 'kb.embeddings_dimensions', label: 'Expected vector width',
                reason: 'The deployment expectation must match both storage columns and provider output.',
                change: 'Update KB_EMBEDDINGS_DIMENSIONS alongside the schema change. {plan}',
                plan: VECTOR_CHANGE,
            },
            {
                key: 'kb.chunk_vector_dimensions', label: 'Stored chunk vector width',
                reason: 'The knowledge index uses the installed vector column.',
                change: VECTOR_CHANGE,
            },
            {
                key: 'kb.cache_vector_dimensions', label: 'Stored cache vector width',
                reason: 'The embedding cache has its own vector column.',
                change: VECTOR_CHANGE,
            },
        ],
    },
    {
        title: 'Knowledge Base storage',
        fields: [
            {
                key: 'kb.sources.disk', label: 'Default source disk',
                reason: 'Ingestion and canonical documents depend on this logical disk.',
                change: 'Update KB_FILESYSTEM_DISK or the deployment filesystem alias. Verify existing document references and migrate objects before switching.',
            },
            {
                key: 'kb.sources.path_prefix', label: 'Source path prefix',
                reason: 'The prefix affects storage keys and how maintenance finds files.',
                change: 'Update KB_PATH_PREFIX in the deployment after aligning stored paths and document references.',
            },
        ],
    },
    {
        title: 'Full-text index',
        fields: [
            {
                key: 'kb.hybrid_search.fts_language', label: 'Default full-text dictionary',
                reason: 'The search fallback and the GIN index must use a compatible dictionary.',
                change: 'Set KB_FTS_LANGUAGE in the deployment and rebuild the PostgreSQL full-text index for the new dictionary.',
            },
            {
                key: 'kb.fts_index_dictionary', label: 'Installed index dictionary',
                reason: 'This dictionary comes from the current PostgreSQL index definition.',
                change: 'Recreate the GIN index with the configured dictionary through a database migration.',
            },
        ],
    },
] as const;
