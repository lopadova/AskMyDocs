<?php

declare(strict_types=1);

namespace App\Services\RuntimeSettings;

use App\Ai\AiManager;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiManager as SdkAiManager;
use Throwable;

/**
 * Fixed, read-only projection of deployment controls. It accepts no supplied
 * key or scope and returns only presentation-safe scalars.
 */
final class DeploymentSettingsDiagnostics
{
    private const EMBEDDING_PROVIDERS = ['openai', 'openrouter', 'regolo', 'gemini', 'fake'];

    public function __construct(
        private readonly AiManager $ai,
        private readonly SdkAiManager $sdk,
    ) {}

    public function all(): array
    {
        $disk = config('kb.sources.disk');
        $prefix = config('kb.sources.path_prefix');
        $dictionary = config('kb.hybrid_search.fts_language');
        [$chunksWidth, $cacheWidth, $indexDictionary, $schemaStatus] = $this->indexSchema();

        return [
            ...$this->embeddings(),
            'kb.embeddings_dimensions' => $this->configured('kb.embeddings_dimensions', $this->width(config('kb.embeddings_dimensions'))),
            'kb.chunk_vector_dimensions' => $this->entry($chunksWidth, 'schema', $schemaStatus),
            'kb.cache_vector_dimensions' => $this->entry($cacheWidth, 'schema', $schemaStatus),
            // These are logical Laravel aliases. Never inspect a disk's
            // credentials, bucket, root, endpoint or URL.
            'kb.sources.disk' => $this->configured('kb.sources.disk',
                in_array($disk, ['kb', 'kb-raw', 'local', 'public', 's3'], true) ? $disk : null,
                is_string($disk) && $disk !== '' ? 'hidden' : 'unknown'),
            'kb.sources.path_prefix' => $this->configured('kb.sources.path_prefix', null,
                ! is_string($prefix) ? 'unknown' : ($prefix === '' ? 'none' : 'hidden')),
            'kb.hybrid_search.fts_language' => $this->configured('kb.hybrid_search.fts_language', $this->dictionary($dictionary)),
            'kb.fts_index_dictionary' => $this->entry($indexDictionary, 'schema', $schemaStatus),
        ];
    }

    private function embeddings(): array
    {
        $provider = $model = $dimensions = $this->entry(null, 'unknown');
        try {
            ['provider' => $adapter, 'selection' => $selection] = $this->ai->embeddingsSelection();
            $name = $adapter->name();
            if (! in_array($name, self::EMBEDDING_PROVIDERS, true)) {
                return $this->embeddingEntries($provider, $model, $dimensions);
            }

            $source = match ($selection) {
                'explicit' => $this->origin('ai.embeddings_provider'),
                'inherited' => $this->origin('ai.default'),
                'automatic' => 'config',
            };
            $provider = [...$this->entry($name, $source), 'selection' => $selection];

            if ($name === 'fake') {
                $configuredModel = config('ai.providers.fake.embeddings_model');
                $model = is_string($configuredModel) && $configuredModel !== ''
                    ? $this->configured('ai.providers.fake.embeddings_model', $this->modelId($configuredModel), 'hidden')
                    : $this->entry('fake-deterministic', 'default');
                $dimensions = $this->configured(
                    'ai.providers.fake.dimensions',
                    $this->width(config('ai.providers.fake.dimensions', config('kb.embeddings_dimensions', 1536))),
                );
            } else {
                // PendingEmbeddingsGeneration uses these exact SDK getters
                // for model and dimensions. No provider request is made.
                $sdk = $this->sdk->embeddingProvider($name);
                $modelKey = "ai.providers.{$name}.models.embeddings.default";
                $sdkModel = $this->modelId($sdk->defaultEmbeddingsModel());
                $model = config($modelKey) === null
                    ? $this->entry($sdkModel, 'default', 'hidden')
                    : $this->configured($modelKey, $sdkModel, 'hidden');

                $dimensionsKey = "ai.providers.{$name}.models.embeddings.dimensions";
                $dimensions = $name === 'regolo'
                    // The pinned Regolo gateway sends model and input only.
                    ? $this->entry(null, 'config', 'model_defined')
                    : $this->entry(
                        $this->width($sdk->defaultEmbeddingsDimensions()),
                        config($dimensionsKey) === null ? 'default' : $this->origin($dimensionsKey),
                    );
            }
        } catch (Throwable) {
            // Provider/config exceptions can contain the supplied identifier.
            // Expose an unknown value without the exception text.
        }

        return $this->embeddingEntries($provider, $model, $dimensions);
    }

    private function embeddingEntries(array $provider, array $model, array $dimensions): array
    {
        return [
            'ai.embeddings_provider' => $provider,
            'ai.embeddings_model' => $model,
            'ai.embeddings_request_dimensions' => $dimensions,
        ];
    }

    /** @return array{?int, ?int, ?string, string} */
    private function indexSchema(): array
    {
        try {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql') {
                return [null, null, null, 'not_applicable'];
            }

            $row = $connection->selectOne(<<<'SQL'
                SELECT
                    (SELECT pg_catalog.format_type(atttypid, atttypmod) FROM pg_catalog.pg_attribute
                     WHERE attrelid = pg_catalog.to_regclass('knowledge_chunks') AND attname = 'embedding' AND NOT attisdropped) AS chunk_type,
                    (SELECT pg_catalog.format_type(atttypid, atttypmod) FROM pg_catalog.pg_attribute
                     WHERE attrelid = pg_catalog.to_regclass('embedding_cache') AND attname = 'embedding' AND NOT attisdropped) AS cache_type,
                    (SELECT pg_catalog.pg_get_indexdef(indexrelid) FROM pg_catalog.pg_index
                     WHERE indexrelid = pg_catalog.to_regclass('idx_chunks_fts')
                       AND indrelid = pg_catalog.to_regclass('knowledge_chunks') AND indisvalid) AS fts_definition
                SQL);

            preg_match("/to_tsvector\\(\\s*'(?:pg_catalog\\.)?([a-z][a-z0-9_]{0,62})'::regconfig\\b/", (string) $row?->fts_definition, $dictionary);

            return [
                $this->schemaWidth($row?->chunk_type),
                $this->schemaWidth($row?->cache_type),
                $this->dictionary($dictionary[1] ?? null),
                'unknown',
            ];
        } catch (Throwable) {
            return [null, null, null, 'unknown'];
        }
    }

    private function schemaWidth(?string $type): ?int
    {
        return preg_match('/^(?:[a-z_][a-z0-9_]*\\.)?vector\\(([1-9][0-9]*)\\)$/', (string) $type, $match)
            ? $this->width($match[1])
            : null;
    }

    private function width(mixed $value): ?int
    {
        $number = (is_string($value) || is_int($value)) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $number !== false && $number > 0 ? $number : null;
    }

    private function dictionary(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $value) === 1 ? $value : null;
    }

    private function modelId(string $value): ?string
    {
        return strlen($value) <= 200
            && preg_match('~^[a-zA-Z0-9][a-zA-Z0-9._+-]*(?:/[a-zA-Z0-9._+-]+)*(?:[:@][a-zA-Z0-9._+-]+)?$~D', $value) === 1
            && ! preg_match('/^(?:sk-|AIza|hf_|xox[bp]-|gh[pousr]_)/i', $value)
            ? $value
            : null;
    }

    private function configured(string $key, int|string|null $value, string $missing = 'unknown'): array
    {
        return $this->entry($value, $this->origin($key), $missing);
    }

    private function origin(string $key): string
    {
        [$file, $path] = explode('.', $key, 2);
        $source = config("{$file}.runtime_origins", [])[$path] ?? null;

        return in_array($source, ['env', 'default', 'config'], true) ? $source : 'unknown';
    }

    private function entry(int|string|null $value, string $source, string $missing = 'unknown'): array
    {
        return ['value' => $value, 'source' => $source, 'state' => $value === null ? $missing : 'available'];
    }
}
