<?php

declare(strict_types=1);

namespace App\Support\AppSettings;

/** The platform allowlist. Tenant settings use AppSettingRegistry. */
final class GlobalSettingRegistry
{
    public const PROVIDERS = ['openai', 'anthropic', 'gemini', 'openrouter', 'regolo'];

    public static function all(): array
    {
        $fields = [
            'ai.default' => ['type' => 'enum', 'options' => self::PROVIDERS],
            'ai.providers.openrouter.x_title' => ['type' => 'text', 'max' => 120],
            'kb.chunking.overlap_tokens' => ['type' => 'int', 'min' => 0, 'max' => 256],
            'kb.embedding_cache.enabled' => ['type' => 'bool'],
            'kb.embedding_cache.retention_days' => ['type' => 'int', 'min' => 1, 'max' => 3650],
            'kb.default_limit' => ['type' => 'int', 'min' => 1, 'max' => 100],
            'kb.default_min_similarity' => ['type' => 'decimal', 'min' => 0, 'max' => 1],
            'kb.reranking.enabled' => ['type' => 'bool'],
            'kb.prompt.timezone' => ['type' => 'timezone'],
        ];

        foreach (self::PROVIDERS as $name) {
            $fields["ai.providers.{$name}.key"] = ['type' => 'secret', 'max' => 4096];
            $fields["ai.providers.{$name}.models.text.default"] = ['type' => 'model', 'max' => 200];
        }

        return $fields;
    }
}
