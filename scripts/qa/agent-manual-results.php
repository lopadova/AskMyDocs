<?php

declare(strict_types=1);

/** Compare paired, independently judged probe rounds without reading source text. */
$directories = array_slice($argv, 1);
if ($directories === []) {
    fwrite(STDERR, "Usage: php scripts/qa/agent-manual-results.php /private/small /private/large /private/frequent\n");
    exit(2);
}

$budgets = ['baseline' => 0, '8k' => 8000, '16k' => 16000, '32k' => 32000];
$metrics = [];
$coldPairs = [];
foreach (['cold', 'warm'] as $phase) {
    $baselineCases = null;
    foreach ($budgets as $name => $budget) {
        $rows = [];
        foreach ($directories as $corpus => $directory) {
            $pattern = rtrim($directory, '/')."/{$name}-{$phase}-*.json";
            foreach (glob($pattern) ?: [] as $path) {
                $row = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $judgment = $row['evaluation']['answers']['outcome']['choice'] ?? null;
                $usage = array_column($row['provider_replies'] ?? [], 'usage');
                $costs = array_column($usage, 'cost');
                $case = $corpus.':'.$row['case'];
                $pair = $row['cache_pair'] ?? null;
                if (($row['project_manual_tokens'] ?? null) !== $budget || $judgment === null
                    || ! is_string($pair) || $pair === '' || isset($rows[$case])
                    || ($phase === 'warm' && ($coldPairs[$name][$case] ?? null) !== $pair)
                    || ! is_numeric($row['elapsed_seconds'] ?? null) || $costs === []
                    || count($costs) !== count($row['provider_replies'])
                    || array_filter($costs, fn ($cost) => ! is_numeric($cost)) !== []) {
                    fwrite(STDERR, "Incomplete benchmark row: ".basename($path)."\n");
                    exit(2);
                }
                $rows[$case] = [
                    'correct' => $judgment === 'pass',
                    'direct' => $judgment === 'pass' && ($row['response']['grounding']['route'] ?? null) === 'project_manual',
                    'seconds' => (float) $row['elapsed_seconds'],
                    'cost' => array_sum($costs),
                    'cache_hit' => ($usage[0]['prompt_tokens_details']['cached_tokens'] ?? 0) > 0,
                ];
                if ($phase === 'cold') {
                    $coldPairs[$name][$case] = $pair;
                }
            }
        }
        ksort($rows);
        $cases = array_keys($rows);
        $baselineCases ??= $cases;
        $coldCases = array_keys($coldPairs[$name] ?? []);
        sort($coldCases);
        if ($cases === [] || $cases !== $baselineCases || $cases !== $coldCases
            || count(array_unique(array_map(fn ($id) => explode(':', $id)[0], $cases))) !== count($directories)) {
            fwrite(STDERR, "Missing or unpaired cases for {$name}-{$phase}.\n");
            exit(2);
        }
        $seconds = array_column($rows, 'seconds');
        sort($seconds, SORT_NUMERIC);
        $count = count($rows);
        $metrics[$phase][$name] = [
            'cases' => $count,
            'accuracy' => array_sum(array_column($rows, 'correct')) / $count,
            'correct_without_search' => array_sum(array_column($rows, 'direct')) / $count,
            'p95_seconds' => $seconds[(int) ceil(0.95 * $count) - 1],
            'mean_provider_cost' => array_sum(array_column($rows, 'cost')) / $count,
            'observed_cache_hit_rate' => array_sum(array_column($rows, 'cache_hit')) / $count,
        ];
    }
}

$selected = null;
foreach (array_slice($budgets, 1, preserve_keys: true) as $name => $budget) {
    foreach ($metrics as $rounds) {
        $baseline = $rounds['baseline'];
        $candidate = $rounds[$name];
        if ($metrics['cold'][$name]['observed_cache_hit_rate'] > 0 || $metrics['cold']['baseline']['observed_cache_hit_rate'] > 0
            || $metrics['warm'][$name]['observed_cache_hit_rate'] <= 0 || $metrics['warm']['baseline']['observed_cache_hit_rate'] <= 0
            || $candidate['accuracy'] < $baseline['accuracy'] || $candidate['correct_without_search'] <= 0
            || $candidate['correct_without_search'] + 0.02 < max(array_column($rounds, 'correct_without_search'))
            || $candidate['p95_seconds'] > $baseline['p95_seconds']
            || $candidate['mean_provider_cost'] > $baseline['mean_provider_cost']) {
            continue 2;
        }
    }
    $selected = $budget;
    break;
}

echo json_encode(['selected_tokens' => $selected, 'rounds' => $metrics], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
exit($selected === null ? 1 : 0);
