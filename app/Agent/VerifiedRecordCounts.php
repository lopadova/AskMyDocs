<?php

declare(strict_types=1);

namespace App\Agent;

/** A count is local to one response collection and its declared identity, never an API-wide total. */
final class VerifiedRecordCounts
{
    public static function groups(array $claims, callable $bind): array
    {
        $groups = [];
        foreach ($claims as $i => $claim) {
            if (! isset($claim['tool_execution_id'], $claim['record_path'], $claim['record_fields'])) continue;
            $bound = $bind($claim);
            $keys = $bound['identity_fields'] ?? [];
            if (! $keys || ! isset($bound['record'])) continue;
            $identity = [];
            foreach ($keys as $key) {
                if (! is_string($key)) continue 2;
                $value = $claim['record_fields'][$key] ?? null;
                if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === ''
                    || str_contains((string) $value, '[') || ($bound['record'][$key] ?? null) !== $value) continue 2;
                $identity[$key] = (string) $value;
            }
            ksort($identity);
            $path = preg_replace('/(?:^|\\.)[0-9]+$/D', '', $claim['record_path']);
            $group = json_encode([$claim['tool_execution_id'], $path, array_keys($identity)], JSON_THROW_ON_ERROR);
            $groups[$group][json_encode($identity, JSON_THROW_ON_ERROR)] ??= $i + 1;
        }
        $out = [];
        foreach ($groups as $group) {
            if (count($group) < 2) continue;
            $out[] = ['count' => count($group), 'findings' => array_values($group)];
        }
        return $out;
    }

    public static function supports(string $text, array $groups, array $indices): bool
    {
        foreach ($groups as $group) {
            $count = $group['count'];
            if (array_diff($group['findings'], array_map(static fn ($n) => $n + 1, $indices))) continue;
            if (preg_match('/^'. $count .' (?:record distinti verificati|distinct verified records)$/iuD', trim($text, " *.\n"))) return true;
        }
        return false;
    }
}
