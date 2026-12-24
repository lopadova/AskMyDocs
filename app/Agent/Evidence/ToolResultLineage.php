<?php

declare(strict_types=1);

namespace App\Agent\Evidence;

use App\Agent\Tools\AgentToolDefinition;
use App\Services\Chat\Reasoning\EvidenceProjector;

/** Exact host-recorded argument dependencies; remote payloads never declare links. */
final class ToolResultLineage
{
    public static function exactFilterContract(AgentToolDefinition $tool): array
    {
        $argument = $tool->metadata['output_schema']['x-record-filter-argument'] ?? null;
        $parentField = $tool->metadata['output_schema']['x-record-filter-parent-field'] ?? null;
        if ($tool->kind !== 'api' || ! $tool->readOnly || ! $tool->idempotent
            || ! is_string($argument) || ! is_string($parentField)
            || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $parentField)
            || ! in_array($argument, $tool->inputSchema['required'] ?? [], true)
            || ($tool->inputSchema['properties'][$argument]['x-require-observed-identifier'] ?? false) !== true) return [];

        return ['record_filter_argument' => $argument, 'record_filter_parent_field' => $parentField];
    }

    public function capture(array $planned, array $resolved, array $completed, array $evidence, array $filter = []): array
    {
        $bindings = [];
        $walk = function (array $arguments, string $prefix = '', int $depth = 0) use (&$walk, &$bindings, $resolved, $completed, $evidence, $filter): void {
            if ($depth > 12 || count($bindings) >= 32) return;
            foreach ($arguments as $key => $value) {
                $argumentPath = $prefix === '' ? (string) $key : $prefix.'.'.$key;
                if (! is_array($value)) {
                    $binding = ($filter['record_filter_argument'] ?? null) === $argumentPath
                        ? $this->filteredParentBinding($argumentPath, $value, $resolved, $completed, $evidence, $filter['record_filter_parent_field'])
                        : $this->barcodeBinding($argumentPath, $value, $resolved, $completed, $evidence);
                    if ($binding !== null) $bindings[] = $binding;
                    continue;
                }
                if (count($value) !== 2 || ! is_string($value['$from'] ?? null) || ! $this->exactPath($value['path'] ?? null)) {
                    $walk($value, $argumentPath, $depth + 1);
                    continue;
                }
                $parents = array_values(array_filter($completed, fn ($entry) => ($entry['id'] ?? null) === $value['$from']
                    && ($entry['status'] ?? null) === 'completed' && is_int($entry['execution_id'] ?? null)));
                if (count($parents) !== 1) continue;
                $parent = $this->observation($evidence, $parents[0]['execution_id']);
                if ($parent === null || ! $this->intact($parent) || $this->parentRecord($parent, $value['path']) === null) continue;
                $identifier = $this->identifier(data_get($parent['result'], $value['path']));
                if ($identifier === null || $identifier !== $this->identifier(data_get($resolved, $argumentPath))) continue;
                $bindings[] = ['parent_execution_id' => $parent['execution_id'], 'parent_evidence_hash' => $parent['evidence_hash'],
                    'source_path' => $value['path'], 'argument_path' => $argumentPath, 'value_hash' => hash('sha256', $identifier)];
            }
        };
        $walk($planned);

        return $bindings;
    }

    /** Context verifies identity only; operational values still belong to the child record. */
    public function contexts(array $evidence, array $source, string $recordPath, string $tenant = '', string $project = '', int $depth = 0, ?int &$remaining = null): array
    {
        $remaining ??= 64;
        $bindings = $source['argument_bindings'] ?? [];
        if ($remaining-- <= 0 || $depth >= 8 || ! is_array($bindings) || $bindings === []
            || ! $this->intact($source) || ! $this->inScope($source, $tenant, $project)) return [];
        $records = array_values(array_filter(EvidenceProjector::records($source), fn ($r) => $r['path'] === $recordPath));
        if (count($records) !== 1) return [];
        $identities = EvidenceProjector::identities($records[0]['record'], $source['presentation']['identity_fields'] ?? []);
        $contexts = [];
        foreach (array_slice($bindings, 0, 32) as $binding) {
            if (count($contexts) >= 64) break;
            if (! is_array($binding) || ! is_int($binding['parent_execution_id'] ?? null)
                || $binding['parent_execution_id'] >= ($source['execution_id'] ?? 0)
                || ! is_string($binding['value_hash'] ?? null)
                || ! $this->exactPath($binding['source_path'] ?? null) || ! $this->exactPath($binding['argument_path'] ?? null)) continue;
            $parent = $this->observation($evidence, $binding['parent_execution_id']);
            if ($parent === null || ! $this->inScope($parent, $tenant, $project) || ! $this->intact($parent)
                || ($binding['parent_evidence_hash'] ?? null) !== $parent['evidence_hash']) continue;
            $entry = $this->parentRecord($parent, $binding['source_path']);
            $identifier = $this->identifier(data_get($parent['result'], $binding['source_path']));
            $barcode = $identifier !== null && EvidenceProjector::isProductBarcodeField($binding['argument_path'])
                && EvidenceProjector::isProductBarcodeField($binding['source_path']) && EvidenceProjector::isProductBarcode($identifier);
            $argument = data_get($source['arguments'] ?? [], $binding['argument_path']);
            // Legacy evidence can contain a redacted barcode. The binding is
            // captured before masking, and must still match the exact returned ID.
            $matchesArgument = $identifier === $this->identifier($argument) || ($barcode && $argument === '[CARD]');
            // A declared exact, required filter can scope child rows such as shipments
            // whose payload omits the parent ID. The parent record must attest that ID.
            $relative = $entry === null ? null : ($entry['path'] === '$' ? $binding['source_path'] : substr($binding['source_path'], strlen($entry['path']) + 1));
            $parentField = $source['presentation']['record_filter_parent_field'] ?? null;
            $filteredByParent = $entry !== null && $identifier !== null && is_string($parentField)
                && ($source['presentation']['record_filter_argument'] ?? null) === $binding['argument_path']
                && $relative === $parentField
                && ($this->identifier(EvidenceProjector::identityFields($entry['record'], $parent['presentation']['identity_fields'] ?? [])[$parentField] ?? null) === $identifier);
            if ($entry === null || $identifier === null || (! in_array($identifier, $identities, true) && ! $filteredByParent)
                || ! $matchesArgument || ! hash_equals(hash('sha256', $identifier), (string) ($binding['value_hash'] ?? ''))) continue;
            $values = $this->pathValues($entry['record'], $relative);
            $item = $barcode ? $this->barcodeItem($parent, $entry['path'], $binding['source_path']) : null;
            $itemReference = isset($item['reference_field']) ? $this->identifier(data_get($parent['result'], $item['path'].'.'.$item['reference_field'])) : null;
            $contexts[] = ['execution_id' => $parent['execution_id'], 'evidence_hash' => $parent['evidence_hash'],
                'record_path' => $entry['path'], 'source_path' => $binding['source_path'], 'argument_path' => $binding['argument_path'],
                'identifiers' => $values, 'root_identifiers' => EvidenceProjector::identities($entry['record'], $parent['presentation']['identity_fields'] ?? []),
                ...($itemReference === null ? [] : ['item_reference' => $itemReference]),
                'quote' => json_encode($entry['record'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'record' => $entry['record']];
            $contexts = array_slice([...$contexts, ...$this->contexts($evidence, $parent, $entry['path'], $tenant, $project, $depth + 1, $remaining)], 0, 64);
        }

        return $contexts;
    }

    public function matches(array $contexts, array $identifiers): bool
    {
        $anchored = false;
        foreach ($contexts as $context) {
            // A parent identity alone cannot authorize the wrong requested item.
            // A multi-item focus may include siblings; this record must still
            // follow at least one of the requested item paths.
            $all = [];
            array_walk_recursive($context['record'], function ($value) use (&$all): void {
                if (($id = $this->identifier($value)) !== null) $all[] = $id;
            });
            $specific = array_diff(array_intersect($identifiers, $all), $context['root_identifiers']);
            if ($specific !== [] && array_intersect($specific, $context['identifiers']) === []) return false;
            $anchored = $anchored || array_intersect($identifiers, $context['root_identifiers']) !== []
                || (isset($context['item_reference']) && in_array($context['item_reference'], $identifiers, true)
                    && ! array_diff($identifiers, $context['identifiers']));
        }

        return $anchored;
    }

    /** A later planner may use a literal parent ID. Recover only a unique completed record's declared identity. */
    private function filteredParentBinding(string $argumentPath, mixed $value, array $resolved, array $completed, array $evidence, string $parentField): ?array
    {
        $identifier = $this->identifier($value);
        if ($identifier === null || $identifier !== $this->identifier(data_get($resolved, $argumentPath))) return null;
        $matches = [];
        foreach ($completed as $action) {
            if (($action['status'] ?? null) !== 'completed' || ! is_int($action['execution_id'] ?? null)) continue;
            $parent = $this->observation($evidence, $action['execution_id']);
            if ($parent === null || ! $this->intact($parent)) continue;
            foreach (EvidenceProjector::records($parent) as $entry) {
                $fields = EvidenceProjector::identityFields($entry['record'], $parent['presentation']['identity_fields'] ?? []);
                if ($this->identifier($fields[$parentField] ?? null) !== $identifier) continue;
                $path = $entry['path'] === '$' ? $parentField : $entry['path'].'.'.$parentField;
                $matches[$parent['execution_id'].':'.$path] = ['parent_execution_id' => $parent['execution_id'],
                    'parent_evidence_hash' => $parent['evidence_hash'], 'source_path' => $path,
                    'argument_path' => $argumentPath, 'value_hash' => hash('sha256', $identifier)];
            }
        }
        return count($matches) === 1 ? reset($matches) : null;
    }

    /** Recover a literal barcode only if a unique typed field or item of a completed record supplied it. */
    private function barcodeBinding(string $argumentPath, mixed $value, array $resolved, array $completed, array $evidence): ?array
    {
        $identifier = $this->identifier($value);
        if (! EvidenceProjector::isProductBarcodeField($argumentPath) || $identifier === null || ! EvidenceProjector::isProductBarcode($identifier)
            || $identifier !== $this->identifier(data_get($resolved, $argumentPath))) return null;
        // A follow-up may obtain a fresh measurement using an item from authorized
        // session evidence. Never take the measurement itself from the old observation.
        $parents = [];
        foreach ($completed as $action) {
            if (($action['status'] ?? null) === 'completed' && is_int($action['execution_id'] ?? null)) {
                $parents[$action['execution_id']] = true;
            }
        }
        foreach ($evidence['api_tools'] ?? [] as $source) {
            if (($source['session_context'] ?? false) && is_int($source['execution_id'] ?? null)) {
                $parents[$source['execution_id']] ??= false;
            }
        }
        // A detail endpoint can repeat the entire row without the list endpoint's
        // collection schema. Prefer the typed row only for an exact copy in the
        // same freshness group. Never infer a schema from a matching barcode alone.
        $observations = $typedRows = $matches = [];
        foreach ($parents as $execution => $live) {
            $parent = $this->observation($evidence, $execution);
            if ($parent === null || ! $this->intact($parent)) continue;
            $entries = EvidenceProjector::records($parent);
            $typed = in_array('items', array_column($parent['presentation']['record_collections'] ?? [], 'role'), true);
            $observations[] = [$parent, $live, $entries, $typed];
            if ($typed) {
                foreach ($entries as $entry) $typedRows[(int) $live][] = $entry['record'];
            }
        }
        foreach ($observations as [$parent, $live, $entries, $typed]) {
            $local = [];
            foreach ($entries as $entry) {
                if (! $typed && in_array($entry['record'], $typedRows[(int) $live] ?? [], true)) continue;
                $walk = function (array $record, string $prefix, int $depth = 0) use (&$walk, &$local, $parent, $entry, $identifier, $argumentPath, $live): void {
                    if ($depth > 12 || count($local) > 1) return;
                    foreach ($record as $field => $fieldValue) {
                        $path = $prefix === '' ? (string) $field : $prefix.'.'.$field;
                        if (is_array($fieldValue)) {
                            $walk($fieldValue, $path, $depth + 1);
                        } elseif (EvidenceProjector::isProductBarcodeField((string) $field) && $this->identifier($fieldValue) === $identifier && $this->exactPath($path)) {
                            $item = $this->barcodeItem($parent, $entry['path'], $path);
                            if (! $live && $item === null) continue;
                            $key = $item['path'] ?? $path;
                            if (! isset($local[$key]) || strlen($path) < strlen($local[$key]['binding']['source_path'])) {
                                $local[$key] = ['identity' => $this->itemIdentity($parent, $entry, $item),
                                    'binding' => ['parent_execution_id' => $parent['execution_id'], 'parent_evidence_hash' => $parent['evidence_hash'],
                                        'source_path' => $path, 'argument_path' => $argumentPath, 'value_hash' => hash('sha256', $identifier)]];
                            }
                        }
                    }
                };
                $walk($entry['record'], $entry['path'] === '$' ? '' : $entry['path']);
                if (count($local) > 1) return null;
            }
            if ($local) $matches[(int) $live][] = reset($local);
        }
        $rows = $matches[1] ?? $matches[0] ?? [];
        if (! $rows) return null;
        // List and detail endpoints can return the very same order line. Only
        // collapse across executions, never across items within an observation.
        foreach (array_slice($rows, 1) as $row) {
            if ($row['identity'] === null || $row['identity'] !== $rows[0]['identity']) return null;
        }
        return $rows[0]['binding'];
    }

    private function itemIdentity(array $parent, array $entry, ?array $item): ?array
    {
        if (! isset($item['reference_field'])) return null;
        $reference = $parent['presentation']['field_aliases']['reference'] ?? null;
        $ids = EvidenceProjector::identityFields($entry['record'], $parent['presentation']['identity_fields'] ?? []);
        $root = $this->identifier($ids[$reference ?? ''] ?? (count($ids) === 1 ? reset($ids) : null));
        $sku = $this->identifier(data_get($parent['result'], $item['path'].'.'.$item['reference_field']));
        $variant = isset($item['variant_field']) ? $this->identifier(data_get($parent['result'], $item['path'].'.'.$item['variant_field'])) : null;
        return $root && $sku ? [$root, $sku, $variant] : null;
    }

    /** Multiple barcode aliases are one identity only inside the same declared item. */
    private function barcodeItem(array $parent, string $recordPath, string $sourcePath): ?array
    {
        foreach ($parent['presentation']['record_collections'] ?? [] as $collection) {
            if (($collection['role'] ?? null) !== 'items' || ! is_string($collection['path'] ?? null)) continue;
            $prefix = $recordPath === '$' ? '' : preg_quote($recordPath, '/').'\.';
            $pattern = str_replace('\*', '[0-9]+', preg_quote($collection['path'], '/'));
            if (preg_match('/^('.$prefix.$pattern.')\./D', $sourcePath, $match) === 1) {
                $reference = $collection['fields']['reference'] ?? null;
                $variant = $collection['fields']['variant'] ?? null;
                return ['path' => $match[1], 'variant_field' => $this->exactPath($variant) ? $variant : null, 'reference_field' => $this->exactPath($reference) ? $reference : null];
            }
        }
        return null;
    }

    private function observation(array $evidence, int $execution): ?array
    {
        $matches = array_values(array_filter($evidence['api_tools'] ?? [], fn ($t) => ($t['execution_id'] ?? null) === $execution));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private function parentRecord(array $source, string $path): ?array
    {
        $records = array_values(array_filter(EvidenceProjector::records($source), fn ($r) => $r['path'] === '$'
            || str_starts_with($path, $r['path'].'.')));
        return count($records) === 1 ? $records[0] : null;
    }

    private function pathValues(array $result, string $path): array
    {
        $values = [];
        $cursor = $result;
        foreach (explode('.', $path) as $part) {
            if (! is_array($cursor) || ! array_key_exists($part, $cursor)) return [];
            if (! array_is_list($cursor)) {
                foreach ($cursor as $value) if (($id = $this->identifier($value)) !== null) $values[] = $id;
            }
            $cursor = $cursor[$part];
        }
        if (($id = $this->identifier($cursor)) !== null) $values[] = $id;
        return array_values(array_unique($values));
    }

    private function intact(array $source): bool
    {
        $encoded = json_encode($source['result'] ?? null, JSON_UNESCAPED_UNICODE);
        return is_int($source['execution_id'] ?? null) && is_array($source['result'] ?? null)
            && is_string($source['evidence_hash'] ?? null) && is_string($encoded)
            && hash_equals($source['evidence_hash'], hash('sha256', $encoded));
    }

    private function inScope(array $source, string $tenant, string $project): bool
    {
        return (! isset($source['tenant_id']) || $source['tenant_id'] === $tenant)
            && (! isset($source['project_key']) || $source['project_key'] === $project)
            && (! isset($source['result']['companyKey']) || $source['result']['companyKey'] === $project);
    }

    private function exactPath(mixed $path): bool
    {
        return is_string($path) && strlen($path) <= 256 && preg_match('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/', $path) === 1;
    }

    private function identifier(mixed $value): ?string
    {
        if (! is_int($value) && ! is_string($value)) return null;
        $value = (string) $value;
        return $value !== '' && strlen($value) <= 256 && ! preg_match('/\[[A-Z_]+\]/', $value) ? $value : null;
    }
}
