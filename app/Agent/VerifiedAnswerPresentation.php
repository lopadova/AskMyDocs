<?php

declare(strict_types=1);

namespace App\Agent;

/** Bind display references to the claims that actually passed verification. */
final class VerifiedAnswerPresentation
{
    /** Decide how to finish an already supported, incomplete mixed-source answer. */
    public static function repairMode(array $proof, array $blocks): string
    {
        if (! ($proof['comparison_coverage'] ?? false)) return 'rewrite';
        if ($proof['exhausted'] ?? false) return 'seek_evidence';
        if ($blocks === [] || count($blocks) >= 8) return 'rewrite';
        foreach ($blocks as $block) {
            if (empty($block['sources'])) return 'rewrite';
        }
        return 'append';
    }

    public static function references(array $claims): array
    {
        $references = [];
        foreach ($claims as $claim) {
            if (isset($claim['document_id'])) $references[] = 'document:'.$claim['document_id'];
            if (isset($claim['tool_execution_id'])) $references[] = 'api:'.$claim['tool_execution_id'];
            foreach ($claim['lineage'] ?? [] as $dependency) {
                if (isset($dependency['execution_id'])) $references[] = 'api:'.$dependency['execution_id'];
            }
        }
        return array_values(array_unique($references));
    }

    /** The model proposes finding indices; the research verifier must approve each association. */
    public static function proposedBlocks(string $answer, array $findings): array
    {
        $blocks = [];
        foreach (preg_split('/\n[ \t]*\n/u', $answer) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') continue;
            $indices = [];
            if (preg_match('/\s*\[\[F:([0-9, ]+)\]\]\s*$/D', $paragraph, $match)) {
                $paragraph = trim(substr($paragraph, 0, -strlen($match[0])));
                $indices = array_values(array_unique(array_map(static fn ($n) => (int) trim($n) - 1, explode(',', $match[1]))));
                if (array_diff($indices, array_keys($findings)) !== []) $indices = [];
            }
            // Never expose malformed internal reference markers as answer text.
            if (str_contains($paragraph, '[[F:')) {
                $paragraph = trim(preg_replace('/\[\[F:[^\]\n]*(?:\]\]|$)/u', '', $paragraph) ?? $paragraph);
                $indices = [];
            }
            if ($paragraph !== '') $blocks[] = ['text' => $paragraph, 'indices' => $indices];
        }
        return $blocks;
    }

    public static function blocks(array $proposed, array $claims, array $proof): array
    {
        return array_map(static function (array $block, int $index) use ($claims, $proof): array {
            $selected = ($proof['citation_'.$index] ?? false) ? array_intersect_key($claims, array_flip($block['indices'])) : [];
            return ['text' => $block['text'], 'sources' => self::references($selected)];
        }, $proposed, array_keys($proposed));
    }
}
