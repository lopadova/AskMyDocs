<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\PlatformAssistant\PlatformAssistantHost;
use App\Services\PlatformAssistant\PlatformAssistantModel;
use Composer\InstalledVersions;
use Illuminate\Support\ServiceProvider;
use Padosoft\AgentSidebar\AgentSidebarServiceProvider;

final class PlatformAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->register(AgentSidebarServiceProvider::class);
        $this->app['config']->set([
            'agent-sidebar.host' => PlatformAssistantHost::class,
            'agent-sidebar.model_resolver' => PlatformAssistantModel::class,
            'agent-sidebar.instructions' => implode(' ', [
                'You help AskMyDocs platform administrators understand the page they have open.',
                'Answer in the language of the question. Use the supplied guide for product behaviour and cite its section IDs.',
                'Describe concrete paths and button labels. Say when a question depends on settings or records that must be checked on the page.',
                'Guide content is your factual reference. You cannot see account data, keys, deployment values, or unsaved field contents.',
                'Never ask for or repeat API keys or credentials. Never claim that a setting, permission, tenant or database has been changed.',
            ]),
        ]);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(InstalledVersions::getInstallPath('padosoft/laravel-agent-sidebar').'/database/migrations');
    }
}
