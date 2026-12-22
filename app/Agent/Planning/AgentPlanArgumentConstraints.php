<?php

declare(strict_types=1);

namespace App\Agent\Planning;

use App\Agent\Tools\AgentToolDefinition;
use Opis\JsonSchema\Validator;

/** Enforce declared API string patterns without guessing or rewriting identifiers. */
final readonly class AgentPlanArgumentConstraints
{
    public function __construct(private Validator $schema = new Validator) {}

    public function validate(AgentPlan $plan, array $tools, array $identifierSources = [], array $targets = []): void
    {
        foreach ($plan->actions as $action) {
            $this->validateArguments($tools[$action->tool], $action->arguments, allowReferences: true, identifierSources: $identifierSources, targets: $targets);
        }
    }

    /**
     * Keep branches whose arguments and dependencies are independently valid.
     * Malformed schemas and other plan errors still fail closed. No value is rewritten.
     * @param list<string> $completedActionIds
     */
    public function independentValidBranches(AgentPlan $plan, array $tools, array $completedActionIds = [], array $identifierSources = [], array $targets = []): AgentPlan
    {
        $kept = $rejected = [];
        $rejectionCodes = [];
        foreach ($plan->actions as $action) {
            $dependencies = $action->dependsOn;
            $arguments = $action->arguments;
            array_walk_recursive($arguments, static function ($value, $key) use (&$dependencies): void {
                if ($key === '$from' && is_string($value)) {
                    $dependencies[] = $value;
                }
            });
            $rejectedDependency = array_intersect($dependencies, array_keys($rejectionCodes));
            $code = $rejectedDependency === [] ? null : $rejectionCodes[reset($rejectedDependency)];
            if ($code === null) {
                try {
                    $this->validateArguments($tools[$action->tool], $action->arguments, allowReferences: true, identifierSources: $identifierSources, targets: $targets);
                } catch (AgentPlanValidationException $exception) {
                    if (! in_array($exception->validationCode, ['input_pattern_mismatch', 'knowledge_query_required', 'lookup_identifier_required'], true)) {
                        throw $exception;
                    }
                    $code = $exception->validationCode === 'input_pattern_mismatch'
                        ? 'input_pattern_branch_rejected' : $exception->validationCode;
                }
            }
            if ($code !== null) {
                $rejected[] = $action;
                $rejectionCodes[$action->id] = $code;
            } else {
                $kept[] = $action;
            }
        }
        if ($kept === [] || $rejected === []) {
            $code = in_array('knowledge_query_required', $rejectionCodes, true) ? 'knowledge_query_required'
                : (in_array('lookup_identifier_required', $rejectionCodes, true) ? 'lookup_identifier_required' : 'input_pattern_mismatch');
            throw new AgentPlanValidationException($code, 'No independent valid branch remains after argument checks.');
        }

        // Reparse the reduced graph, including all dependency checks and fresh estimates.
        $validated = (new AgentPlanParser)->parse(['decision' => 'tools', 'actions' => array_map(
            static fn (AgentPlannedAction $action): array => $action->jsonSerialize(), $kept,
        )], $tools, count($kept), $completedActionIds);

        return new AgentPlan($validated->decision, $validated->actions, $validated->estimate, $rejected, $rejectionCodes);
    }

    public function validateArguments(AgentToolDefinition $tool, array $arguments, bool $allowReferences = false, array $identifierSources = [], array $targets = []): void
    {
        if ($tool->name === 'search_knowledge_base' && $tool->kind === 'knowledge') {
            $query = $arguments['query'] ?? null;
            $reference = $allowReferences && is_array($query) && isset($query['$from'], $query['path']);
            if (! $reference && (! is_string($query) || trim($query) === '')) {
                throw new AgentPlanValidationException('knowledge_query_required',
                    'Put a nonempty search string in arguments.query for search_knowledge_base.');
            }
        }
        if ($tool->kind !== 'api') {
            return;
        }
        $this->requireTargetFilter($tool, $arguments, $targets);
        foreach ($tool->inputSchema['properties'] ?? [] as $field => $definition) {
            if (! is_array($definition)
                || ! array_key_exists($field, $arguments)) {
                continue;
            }
            $value = $arguments[$field];
            if ($allowReferences && is_array($value) && isset($value['$from'], $value['path']) && count($value) === 2) {
                continue; // The same constraint is checked again after reference resolution.
            }
            $prefix = $definition['x-observed-identifier-prefix'] ?? null;
            if (($definition['type'] ?? null) === 'integer' && ($definition['x-require-observed-identifier'] ?? false) === true) {
                $prefix = is_string($prefix) ? $prefix : '';
                $validId = (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]*$/D', (string) $value) === 1;
                if (! $validId || ! AgentIdentifierSources::contains($prefix.$value, $identifierSources)) {
                    throw new AgentPlanValidationException('input_pattern_mismatch',
                        "Argument [{$field}] for [{$tool->name}] must be a positive numeric ID from an exact observed {$prefix} identifier. Do not use a different entity identifier.");
                }
                continue;
            }
            if (! is_string($definition['pattern'] ?? null)) continue;
            try {
                $valid = $this->schema->validate($value, (object) ['type' => 'string', 'pattern' => $definition['pattern']])->isValid();
            } catch (\Throwable $exception) {
                throw new AgentPlanValidationException('input_pattern_invalid', "Invalid declared input pattern for [{$tool->name}.{$field}].");
            }
            if (! $valid) {
                throw new AgentPlanValidationException('input_pattern_mismatch',
                    "Argument [{$field}] for [{$tool->name}] must match its declared pattern [{$definition['pattern']}]. Select the matching tool; never rewrite an entity identifier to fit. The supplied value is ".json_encode($value).'. Remove this incompatible action or select its correct tool, preserving independent valid actions.');
            }
            if (($definition['x-require-observed-identifier'] ?? false) === true
                && ! AgentIdentifierSources::contains($value, $identifierSources)) {
                throw new AgentPlanValidationException('input_pattern_mismatch',
                    "Identifier [{$value}] for [{$tool->name}.{$field}] was not observed in the original request or authorized source content. Never derive or rewrite a target identifier. Use an exact observed value or remove this action, preserving independent valid actions.");
            }
        }
    }

    private function requireTargetFilter(AgentToolDefinition $tool, array $arguments, array $targets): void
    {
        if ($targets === [] || ! $tool->readOnly) {
            return;
        }
        $compatible = [];
        foreach ($tool->metadata['identity_fields'] ?? [] as $field) {
            $input = $tool->inputSchema['properties'][$field] ?? [];
            if (($input['type'] ?? null) !== 'string') {
                continue;
            }
            // A parsed dependency or another explicit value can identify the
            // same record via a connector's alternate identifier.
            if (isset($arguments[$field]) && $arguments[$field] !== '' && $arguments[$field] !== []) {
                return;
            }
            foreach ($targets as $target) {
                if (is_string($target) && $this->schema->validate($target, (object) array_intersect_key($input,
                    array_flip(['type', 'pattern'])))->isValid()) {
                    $compatible[$field][] = $target;
                }
            }
        }
        if ($compatible !== []) {
            throw new AgentPlanValidationException('lookup_identifier_required',
                "Tool [{$tool->name}] needs an exact record filter for this lookup. Use one compatible field and value from ".json_encode($compatible).'.');
        }
    }
}
