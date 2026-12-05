<?php

declare(strict_types=1);

namespace App\Services\PlatformAssistant;

use App\Models\User;
use App\Support\PlatformAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Padosoft\AgentSidebar\Contracts\Host;
use Padosoft\AgentSidebar\Page;
use Padosoft\AgentSidebar\Source;
use Padosoft\AgentSidebar\Subject;

final class PlatformAssistantHost implements Host
{
    public const CONTEXT_ROUTE = 'platform-assistant.context';

    public const PAGES = [
        'runtime-settings' => '/app/system/runtime-settings',
        'tenants' => '/app/system/tenants',
        'super-admins' => '/app/system/super-admins',
    ];

    private const SCOPE = 'askmydocs:platform-guide';

    public function scope(Request $request, Authenticatable $actor): ?string
    {
        // Resolve roles again between the beginning and the end of inference.
        return $actor instanceof User && $actor->fresh()?->can(PlatformAccess::PLATFORM_ADMIN_PERMISSION)
            ? self::SCOPE
            : null;
    }

    public function page(Subject $subject, string $route, array $parameters): ?Page
    {
        $key = $parameters['guide'] ?? '';
        if ($subject->scope !== self::SCOPE || $route !== self::CONTEXT_ROUTE || ! isset(self::PAGES[$key])) {
            return null;
        }

        $locale = str_starts_with(strtolower((string) $subject->actor->locale), 'it') ? 'it' : 'en';
        $guide = $this->guides()[$key][$locale];
        $summary = [$guide['intro']];
        $sourceIds = [];

        foreach ($guide['sections'] as $section) {
            $id = $this->sourceId($key, $locale, $section['id']);
            $summary[] = "[{$id}] {$section['title']}\n".implode("\n", $section['paragraphs']);
            $sourceIds[] = $id;
        }

        return new Page(
            $guide['label'],
            implode("\n\n", $summary),
            $sourceIds,
            fallbackAnswer: implode("\n\n", $guide['fallback']),
        );
    }

    public function sources(Subject $subject, array $ids): iterable
    {
        if ($subject->scope !== self::SCOPE) {
            return;
        }

        foreach ($this->guides() as $key => $locales) {
            foreach ($locales as $locale => $guide) {
                foreach ($guide['sections'] as $section) {
                    $id = $this->sourceId($key, $locale, $section['id']);
                    if (in_array($id, $ids, true)) {
                        $anchor = $key === 'runtime-settings' ? '#guide-'.$section['id'] : '';
                        yield new Source($id, $section['title'], self::PAGES[$key].$anchor, hash('sha256', serialize($section)));
                    }
                }
            }
        }
    }

    private function sourceId(string $page, string $locale, string $section): string
    {
        return "platform-guide.{$page}.{$locale}.{$section}";
    }

    private function guides(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../../resources/assistant/platform-guides.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
