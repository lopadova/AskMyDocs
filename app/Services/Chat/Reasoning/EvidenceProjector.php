<?php

declare(strict_types=1);

namespace App\Services\Chat\Reasoning;

use App\Agent\Evidence\ToolResultLineage;

/** Projects original evidence, never model-provided quotations or wrapper search terms. */
final class EvidenceProjector
{
    public function forPrompt(array $evidence, bool $preserveToolResult = false): array
    {
        $originalEvidence = $evidence;
        $choice = 0;
        foreach ($evidence['documents'] ?? [] as $index => $document) {
            foreach ($document['evidence'] ?? [] as $chunkIndex => $chunk) {
                if (! is_int($document['document_id'] ?? null) || ! is_string($chunk['evidence_hash'] ?? null)) {
                    continue;
                }
                $evidence['documents'][$index]['evidence'][$chunkIndex]['claim_source'] = [
                    'document_id' => $document['document_id'], 'tool_execution_id' => null,
                    'evidence_hash' => $chunk['evidence_hash'],
                ];
                $evidence['documents'][$index]['evidence'][$chunkIndex]['source_ref'] = $this->sourceRef('d', $document['document_id'], $chunk['evidence_hash']);
                $evidence['documents'][$index]['evidence'][$chunkIndex]['source_choice'] = $choice++;
            }
        }
        foreach ($evidence['api_tools'] ?? [] as $index => $tool) {
            if (! is_int($tool['execution_id'] ?? null) || ! is_string($tool['evidence_hash'] ?? null)) continue;
            $evidence['api_tools'][$index]['claim_source'] = [
                'document_id' => null, 'tool_execution_id' => $tool['execution_id'],
                'evidence_hash' => $tool['evidence_hash'],
            ];
            $records = self::records($tool);
            // References select an original record, not a tool wrapper, an
            // invented nested item or a response containing no records.
            $recordSources = [];
            foreach ($records as $entry) {
                $links = (new ToolResultLineage)->contexts($originalEvidence, $tool, $entry['path'],
                    (string) ($tool['tenant_id'] ?? ''), (string) ($tool['project_key'] ?? $tool['result']['companyKey'] ?? ''));
                $recordSources[] = ['record_path' => $entry['path'],
                    'source_ref' => $this->recordSourceRef($tool, $entry['path']), 'source_choice' => $choice++,
                    ...($links === [] ? [] : ['verified_dependency_identity' => array_map(fn ($link) => array_intersect_key($link,
                        array_flip(['execution_id', 'record_path', 'source_path', 'argument_path', 'identifiers'])), $links)])];
            }
            $evidence['api_tools'][$index]['record_sources'] = $recordSources;
            unset($evidence['api_tools'][$index]['source_ref']);
            if ($records !== [] && ! $preserveToolResult) {
                $evidence['api_tools'][$index]['result'] = ['records' => array_column($records, 'record'),
                    'record_paths' => array_column($records, 'path'), 'retrieved_at' => $tool['retrieved_at'] ?? null];
            }
        }
        return $evidence;
    }

    /**
     * Recover omitted keys from an exact host reference or UNIQUE current hash.
     * Never interpret malformed model keys, overwrite explicit identities, search
     * the database, or borrow evidence from another task. bind() and the validator
     * still enforce scope, record identity and literal membership afterwards.
     */
    public function resolveSourceIdentity(array $evidence, array $claim): array
    {
        if (array_key_exists('source_choice', $claim)) {
            $choices = [];
            $prompt = $this->forPrompt($evidence);
            foreach ($prompt['documents'] ?? [] as $document) {
                foreach ($document['evidence'] ?? [] as $chunk) {
                    if (isset($chunk['source_choice'])) $choices[$chunk['source_choice']] = [...$chunk['claim_source'], 'source_ref' => $chunk['source_ref']];
                }
            }
            foreach ($prompt['api_tools'] ?? [] as $tool) {
                foreach ($tool['record_sources'] ?? [] as $source) {
                    $choices[$source['source_choice']] = [...$tool['claim_source'],
                        'record_path' => $source['record_path'], 'source_ref' => $source['source_ref']];
                }
            }
            $choice = $claim['source_choice'];
            $resolved = is_int($choice) ? ($choices[$choice] ?? null) : null;
            if ($resolved === null) return [...$claim, 'source_selection_error' => 'unknown_choice'];
            foreach ($resolved as $key => $value) {
                if (($claim[$key] ?? null) !== null && ($claim[$key] ?? '') !== '' && $claim[$key] !== $value) {
                    return [...$claim, 'source_selection_error' => 'conflicting_identity'];
                }
            }
            unset($claim['source_choice']);
            return [...$claim, ...$resolved, 'source_selection' => ['method' => 'current_prompt_choice', 'choice' => $choice]];
        }
        $hash = $claim['evidence_hash'] ?? null;
        if (($hash === null || $hash === '') && is_string($claim['source_ref'] ?? null)) {
            $matches = [];
            foreach ($evidence['documents'] ?? [] as $document) {
                foreach ($document['evidence'] ?? [] as $chunk) {
                    if (is_int($document['document_id'] ?? null) && is_string($chunk['evidence_hash'] ?? null)
                        && $claim['source_ref'] === $this->sourceRef('d', $document['document_id'], $chunk['evidence_hash'])) {
                        $matches['d:'.$document['document_id'].':'.$chunk['evidence_hash']] = [
                            'document_id' => $document['document_id'], 'tool_execution_id' => null, 'evidence_hash' => $chunk['evidence_hash']];
                    }
                }
            }
            foreach ($evidence['api_tools'] ?? [] as $tool) {
                if (! is_int($tool['execution_id'] ?? null) || ! is_string($tool['evidence_hash'] ?? null)) continue;
                // Legacy tool-level references remain readable for persisted
                // claims. New drafts receive only host-owned record references.
                if ($claim['source_ref'] === $this->sourceRef('t', $tool['execution_id'], $tool['evidence_hash'])) {
                    $matches['t:'.$tool['execution_id'].':'.$tool['evidence_hash']] = [
                        'document_id' => null, 'tool_execution_id' => $tool['execution_id'], 'evidence_hash' => $tool['evidence_hash']];
                }
                foreach (self::records($tool) as $entry) {
                    if ($claim['source_ref'] !== $this->recordSourceRef($tool, $entry['path'])) continue;
                    $matches['t:'.$tool['execution_id'].':'.$tool['evidence_hash'].':'.$entry['path']] = [
                        'document_id' => null, 'tool_execution_id' => $tool['execution_id'],
                        'evidence_hash' => $tool['evidence_hash'], 'record_path' => $entry['path']];
                }
            }
            // Only an exact, unique reference in the CURRENT envelope resolves.
            // Explicit IDs/hashes are never overwritten. bind() still checks
            // scope, record identity and literal membership against the full hash.
            if (count($matches) !== 1) return $claim;
            $resolved = array_values($matches)[0];
            // Fill missing fields only. An explicit conflicting ID remains invalid.
            foreach (['document_id', 'tool_execution_id', 'record_path'] as $field) {
                if (! array_key_exists($field, $resolved)) continue;
                if (($claim[$field] ?? null) !== null && $claim[$field] !== $resolved[$field]) return $claim;
            }
            return [...$claim, ...$resolved];
        }
        if (($claim['document_id'] ?? null) !== null || ($claim['tool_execution_id'] ?? null) !== null
            || ! is_string($hash) || $hash === '') {
            return $claim;
        }
        $matches = [];
        foreach ($evidence['documents'] ?? [] as $document) {
            foreach ($document['evidence'] ?? [] as $chunk) {
                if (($chunk['evidence_hash'] ?? null) === $hash && is_int($document['document_id'] ?? null)) {
                    $matches['document:'.$document['document_id']] = ['document_id' => $document['document_id'], 'tool_execution_id' => null];
                }
            }
        }
        foreach ($evidence['api_tools'] ?? [] as $tool) {
            if (($tool['evidence_hash'] ?? null) === $hash && is_int($tool['execution_id'] ?? null)) {
                $matches['tool:'.$tool['execution_id']] = ['document_id' => null, 'tool_execution_id' => $tool['execution_id']];
            }
        }

        return count($matches) === 1 ? [...$claim, ...array_values($matches)[0]] : $claim;
    }

    private function sourceRef(string $kind, int $id, string $hash): string
    {
        return $kind.$id.'_'.substr($hash, 0, 12);
    }

    private function recordSourceRef(array $tool, string $path): string
    {
        return $this->sourceRef('t', $tool['execution_id'], $tool['evidence_hash']).'_r'.substr(hash('sha256', $path), 0, 12);
    }

    /** Table rows stay literal; match exact requested identities, never a wrapper query echo. */
    public function forTable(array $tools, array $understanding, string $tenant, string $project): array
    {
        $ids = $understanding['focus']['identifiers'] ?? [];
        $lineage = new ToolResultLineage;
        $selected = [];
        foreach ($tools as $tool) {
            if ((isset($tool['tenant_id']) && $tool['tenant_id'] !== $tenant)
                || (isset($tool['result']['companyKey']) && $tool['result']['companyKey'] !== $project)) {
                continue;
            }
            $records = self::records($tool);
            if ($records === []) {
                continue;
            }
            $rows = array_values(array_column(array_filter($records, fn ($entry) => $ids === []
                || array_intersect($ids, self::identities($entry['record'], $tool['presentation']['identity_fields'] ?? [])) !== []
                || $lineage->matches($lineage->contexts(['api_tools' => $tools], $tool, $entry['path'], $tenant, $project), $ids)
                || array_filter($entry['record'], fn ($value, $key) => preg_match('/(?:Id|Ids)$/', (string) $key)
                    && array_intersect($ids, is_array($value) ? $value : [(string) $value]) !== [], ARRAY_FILTER_USE_BOTH)), 'record'));
            if ($rows !== []) {
                $selected[] = [...$tool, 'result' => ['records' => $rows, 'total' => count($rows)],
                    'presentation' => [...($tool['presentation'] ?? []), 'collection_path' => 'records']];
            }
        }
        return $selected;
    }

    /** Literal mixed letter/digit references used only for discovery when interpretation fails. */
    public static function literalCodeCandidates(string $text): array
    {
        preg_match_all('/(?<![\pL\pN_-])(?=[\pL\pN_-]*\pL)(?=[\pL\pN_-]*\pN)[\pL\pN_-]{3,80}(?![\pL\pN_-])/u', $text, $matches);
        return array_values(array_unique($matches[0] ?? []));
    }

    public static function contains(string $text, string $identifier): bool
    {
        return $identifier !== '' && preg_match('/(?<![\pL\pN_-])'.preg_quote($identifier, '/').'(?![\pL\pN_-])/iu', $text) === 1;
    }

    public static function records(array $tool): array
    {
        $result = $tool['result'] ?? [];
        $path = data_get($tool, 'presentation.collection_path');
        $declaredFields = $tool['presentation']['identity_fields'] ?? [];
        if (empty($path) && is_array($result) && $declaredFields !== []
            && self::identities($result, $declaredFields) !== []) {
            return [['record' => $result, 'path' => '$']];
        }
        foreach (array_filter([$path, 'records', 'artifact.structuredContent.records', 'data.records', 'items', 'documents', 'orders', 'shipments', 'customers', 'products', 'data', '$']) as $candidate) {
            $rows = $candidate === '$' ? $result : data_get($result, $candidate);
            if (is_array($rows) && array_is_list($rows) && $rows !== [] && ! array_filter($rows, fn ($r) => ! is_array($r))) {
                return array_map(fn ($row, $i) => ['record' => $row, 'path' => $candidate.'.'.$i], $rows, array_keys($rows));
            }
        }
        if (is_array($result) && isset($result['id'])) {
            return [['record' => $result, 'path' => '$']];
        }
        return [];
    }

    public static function isPreviousObservation(array $tool): bool
    {
        return ($tool['historical_context'] ?? false) || ($tool['session_context'] ?? false) || isset($tool['session_memory_observation_id']);
    }

    /** Reading indexed text during this turn does not refresh a business record. */
    public static function isLiveRecordObservation(array $tool): bool
    {
        return ! self::isPreviousObservation($tool)
            && ! in_array($tool['kind'] ?? null, ['catalog', 'knowledge'], true)
            && ! in_array($tool['tool'] ?? null, ['read_knowledge_context', 'search_knowledge_entities', 'search_knowledge_base', 'list_knowledge_documents'], true);
    }

    public static function identities(array $record, array $declaredFields = []): array
    {
        return array_values(array_map('strval', self::identityFields($record, $declaredFields)));
    }

    public static function identityFields(array $record, array $declaredFields = []): array
    {
        // Foreign keys and emailEvidence are not the identity of the returned record.
        $fields = $declaredFields !== [] ? array_values(array_filter($declaredFields,
            static fn ($key) => is_string($key) && preg_match('/^[a-zA-Z0-9_-]+$/', $key)))
            : ['id', 'code', 'trackingCode', 'sku', 'orderNumber', 'customerCode', 'productCode'];
        $selection = [];
        if ($declaredFields === []) {
            foreach ($record as $key => $value) {
                if (self::isProductBarcodeField((string) $key) && self::isProductBarcode($value)) $selection[$key] = $value;
            }
        }
        foreach ($fields as $key) {
            if (isset($record[$key]) && is_scalar($record[$key]) && (bool) (string) $record[$key]) $selection[$key] = $record[$key];
        }
        return $selection;
    }

    public static function isProductBarcodeField(string $path): bool
    {
        $field = strtolower(str_replace(['_', '-'], '', basename(str_replace('.', '/', $path))));
        return in_array($field, ['barcode', 'ean', 'ean13', 'gtin', 'gtin13', 'idartcod'], true);
    }

    public static function isProductBarcode(mixed $value): bool
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^\d{13}$/D', (string) $value)) return false;
        $barcode = (string) $value;
        $sum = 0;
        for ($i = 0; $i < 12; $i++) $sum += (int) $barcode[$i] * ($i % 2 === 0 ? 1 : 3);
        return (10 - $sum % 10) % 10 === (int) $barcode[12];
    }

    public function bind(array $evidence, array $claim, array $ids, string $tenant, string $project): array
    {
        if (isset($claim['source_selection_error'])) return ['reason' => 'invalid_source_identity'];
        $hash = $claim['evidence_hash'] ?? '';
        $doc = $claim['document_id'] ?? null;
        $execution = $claim['tool_execution_id'] ?? null;
        if (! is_string($hash) || $hash === '' || ($doc === null) === ($execution === null)) {
            return ['reason' => 'invalid_source_identity'];
        }
        foreach ($doc !== null ? ($evidence['documents'] ?? []) : ($evidence['api_tools'] ?? []) as $source) {
            if (($doc !== null ? ($source['document_id'] ?? null) : ($source['execution_id'] ?? null)) != ($doc ?? $execution)) {
                continue;
            }
            if ((isset($source['tenant_id']) && $source['tenant_id'] !== $tenant)
                || (isset($source['project_key']) && $source['project_key'] !== $project)
                || (isset($source['result']['companyKey']) && $source['result']['companyKey'] !== $project)) {
                return ['reason' => 'source_scope_mismatch'];
            }
            if ($doc !== null) {
                foreach ($source['evidence'] ?? [] as $chunk) {
                    if (($chunk['evidence_hash'] ?? null) !== $hash) {
                        continue;
                    }
                    $text = $chunk['content'] ?? '';
                    if (! is_string($text) || ! $this->documentSubjectsMatch($evidence, $source, $ids, (string) ($claim['text'] ?? ''))) {
                        return ['reason' => 'entity_mismatch'];
                    }
                    return ['quote' => $text, 'record' => null, 'path' => $chunk['chunk_id'] ?? null,
                        'source_title' => $chunk['source_title'] ?? $source['title'] ?? '',
                        'complete_source' => $chunk['complete_source'] ?? false];
                }
                return ['reason' => 'source_hash_mismatch'];
            }
            if (! hash_equals((string) ($source['evidence_hash'] ?? ''), $hash)) {
                return ['reason' => 'source_hash_mismatch'];
            }
            $records = self::records($source);
            $lineage = new ToolResultLineage;
            $matches = array_values(array_filter($records, function ($entry) use ($ids, $claim, $source, $lineage, $evidence, $tenant, $project): bool {
                if (isset($claim['record_path']) && $claim['record_path'] !== $entry['path']) {
                    return false;
                }
                return $ids === [] || array_intersect($ids, self::identities($entry['record'], $source['presentation']['identity_fields'] ?? [])) !== []
                    || $lineage->matches($lineage->contexts($evidence, $source, $entry['path'], $tenant, $project), $ids);
            }));
            if (count($matches) !== 1) {
                return ['reason' => $matches === [] ? 'entity_mismatch' : 'ambiguous_record'];
            }
            return ['quote' => json_encode($matches[0]['record'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'record' => $matches[0]['record'], 'path' => $matches[0]['path'],
                'identity_fields' => $source['presentation']['identity_fields'] ?? [],
                'field_aliases' => $source['presentation']['field_aliases'] ?? [],
                'record_collections' => $source['presentation']['record_collections'] ?? [],
                'source_title' => $source['display_name'] ?? $source['tool'] ?? '',
                'observed_at' => $source['retrieved_at'] ?? null,
                'dependency_context' => $lineage->contexts($evidence, $source, $matches[0]['path'], $tenant, $project)];
        }
        return ['reason' => 'source_not_in_authorized_evidence'];
    }

    private function documentSubjectsMatch(array $evidence, array $source, array $identifiers, string $claimText = ''): bool
    {
        $matches = static fn ($document, $identifier) => self::contains($document['title'] ?? '', $identifier)
            || array_filter($document['evidence'] ?? [], fn ($chunk) => self::contains(($chunk['source_title'] ?? '')."\n".($chunk['content'] ?? ''), $identifier)
                || in_array(hash('sha256', $identifier), $chunk['verified_identifier_hashes'] ?? [], true));
        $opaque = array_filter($identifiers, fn ($id) => preg_match('/^[\pL\pN_-]+$/u', $id)
            && preg_match('/[\pN_-]/u', $id));
        // A compound request may name an order, return and label. Its email
        // need not repeat the label's identifier, nor vice versa. Require a
        // current exact request anchor and every identifier actually asserted
        // by this claim; relatedness alone never proves a cross-entity fact.
        $asserted = array_filter($opaque, fn ($id) => self::contains($claimText, $id));
        if (($opaque !== [] && ! array_filter($opaque, fn ($id) => $matches($source, $id)))
            || array_filter($asserted, fn ($id) => ! $matches($source, $id))) {
            return false;
        }
        // A current exact case anchor already scopes this document. A person's
        // name in another reply cannot require that actor to repeat in every
        // document about the case. Actor/fact attribution still needs grounding.
        if ($opaque !== []) {
            return true;
        }
        $prose = array_diff($identifiers, $opaque);
        // When this request has an exact subject anchor, a similar unrelated
        // case cannot supply its procedure. Prose names may also be actors or
        // attributes: do not demand that every name repeat in every reply.
        if ($prose !== [] && ! array_filter($prose, fn ($id) => $matches($source, $id))) {
            return ! array_filter($evidence['documents'] ?? [], fn ($document) => array_filter($prose, fn ($id) => $matches($document, $id)));
        }

        return true;
    }

    /** Include other current evidence about the same entity, even when the draft did not cite it. */
    public function alternatives(array $evidence, array $ids, string $quote, string $tenant, string $project, ?int $documentId = null): array
    {
        $alternatives = [];
        foreach ($evidence['documents'] ?? [] as $document) {
            // Exact case codes may connect a thread whose replies name different
            // subsets of the requested codes. Prose-only common actors still
            // cannot pull unrelated customer cases into the comparison.
            $opaque = array_filter($ids, fn ($id) => preg_match('/^[\pL\pN_-]+$/u', $id) && preg_match('/[\pN_-]/u', $id));
            if (($document['document_id'] ?? null) !== $documentId && ($ids === []
                || ($opaque !== [] ? ! $this->documentSubjectsMatch($evidence, $document, $ids)
                : array_filter($ids, fn ($id) => ! self::contains($document['title'] ?? '', $id)
                    && ! array_filter($document['evidence'] ?? [], fn ($chunk) => self::contains(($chunk['source_title'] ?? '')."\n".($chunk['content'] ?? ''), $id)
                        || in_array(hash('sha256', $id), $chunk['verified_identifier_hashes'] ?? [], true)))))) {
                continue;
            }
            foreach ($document['evidence'] ?? [] as $chunk) {
                $bound = $this->bind($evidence, ['document_id' => $document['document_id'], 'evidence_hash' => $chunk['evidence_hash']], $ids, $tenant, $project);
                if (isset($bound['quote']) && $bound['quote'] !== $quote) {
                    $alternatives[hash('sha256', $bound['quote'])] = ['source' => $bound['quote'], 'document_id' => $document['document_id']];
                }
            }
        }
        foreach ($ids === [] ? [] : ($evidence['api_tools'] ?? []) as $tool) {
            foreach (self::records($tool) as $entry) {
                $bound = $this->bind($evidence, ['tool_execution_id' => $tool['execution_id'], 'evidence_hash' => $tool['evidence_hash'], 'record_path' => $entry['path']], $ids, $tenant, $project);
                if (isset($bound['quote']) && $bound['quote'] !== $quote) {
                    $alternatives[hash('sha256', $bound['quote'])] = ['source' => $bound['quote'], 'tool_execution_id' => $tool['execution_id'], 'retrieved_at' => $tool['retrieved_at'] ?? null];
                }
            }
        }
        return array_values($alternatives);
    }
}
