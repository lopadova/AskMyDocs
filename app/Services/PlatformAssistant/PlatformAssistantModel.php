<?php

declare(strict_types=1);

namespace App\Services\PlatformAssistant;

use App\Services\RuntimeSettings\GlobalSettingsResolver;
use Padosoft\AgentSidebar\Contracts\ModelResolver;
use Padosoft\AgentSidebar\ModelSelection;
use Padosoft\AgentSidebar\Subject;

final class PlatformAssistantModel implements ModelResolver
{
    public function resolve(Subject $subject): ModelSelection
    {
        $provider = config('agent-sidebar.provider') ?: app(GlobalSettingsResolver::class)->value('ai.default', 'openai');

        return new ModelSelection($provider, config('agent-sidebar.model'));
    }
}
