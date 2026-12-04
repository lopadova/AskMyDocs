<?php

declare(strict_types=1);

namespace App\Ai;

use App\Services\RuntimeSettings\GlobalSettingsResolver;
use Laravel\Ai\AiManager;

/** Apply platform overrides at the SDK boundary, including native embeddings. */
final class RuntimeSdkAiManager extends AiManager
{
    private array $providerRevisions = [];

    public function getInstanceConfig($name): array
    {
        return app(GlobalSettingsResolver::class)->providerConfig($name, parent::getInstanceConfig($name));
    }

    protected function get($name)
    {
        $revision = app(GlobalSettingsResolver::class)->providerRevision($name);
        if (($this->providerRevisions[$name] ?? null) !== $revision) {
            $this->forgetInstance($name);
            $this->providerRevisions[$name] = $revision;
        }

        return parent::get($name);
    }
}
