<?php

declare(strict_types=1);

// The pinned Sidebar release uses Laravel AI 1.x per-step middleware.
// AskMyDocs 0.11 exposes prompt middleware and only mounts web guide turns.
$path = ($argv[1] ?? __DIR__.'/../../vendor/padosoft/laravel-agent-sidebar').'/src/SidebarAgent.php';
$original = '        return [function (PendingStep $step, Closure $next): StepResult {';
$compatibility = <<<'PATCH'
        if (! class_exists(PendingStep::class)) {
            return [function (\Laravel\Ai\Prompts\AgentPrompt $prompt, Closure $next) {
                if ($this->channel !== 'web' || $this->registeredTools !== [] || $this->beforeStep !== null) {
                    throw new TurnStopped('unsupported_sdk_capability');
                }

                $this->context->check();
                $response = $next($prompt);
                $this->context->check();

                return $response;
            }];
        }

        return [function (PendingStep $step, Closure $next): StepResult {
PATCH;

$source = is_file($path) ? file_get_contents($path) : false;
if ($source !== false && str_contains($source, $compatibility)) {
    exit(0);
}
if ($source === false || substr_count($source, $original) !== 1
    || file_put_contents($path, str_replace($original, $compatibility, $source)) === false) {
    fwrite(STDERR, "Cannot apply the Laravel AI 0.11 compatibility patch to the pinned Agent Sidebar.\n");
    exit(1);
}
