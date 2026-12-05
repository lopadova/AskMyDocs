<?php

declare(strict_types=1);

// Adapt the pinned Sidebar release to AskMyDocs's Laravel AI 0.11 web guide turns.
$directory = ($argv[1] ?? __DIR__.'/../../vendor/padosoft/laravel-agent-sidebar').'/src';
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

$schema = <<<'PATCH'
    public function schema(\Illuminate\Contracts\JsonSchema\JsonSchema $schema): array
    {
        if ($this->channel !== 'web' || $this->registeredTools !== []) {
            return [];
        }

        $sourceId = $schema->string();
        if ($this->context->citations !== []) {
            $sourceId->enum(array_keys($this->context->citations));
        }

        return [
            'answer' => $schema->string()->required(),
            'source_ids' => $schema->array()->items($sourceId)->required(),
        ];
    }

    public function messages(): iterable
PATCH;

$rejectAnswer = <<<'PATCH'
        if ($answer->fails()) {
            throw new TurnStopped('invalid_response');
        }
PATCH;

$fallback = <<<'PATCH'
        if ($answer->fails()) {
            if ($channel !== 'web' || $page->fallbackAnswer === '') {
                throw new TurnStopped('invalid_response');
            }

            $answer->setData(['answer' => $page->fallbackAnswer, 'source_ids' => $page->sourceIds]);
            if ($answer->fails()) {
                throw new TurnStopped('invalid_response');
            }
            Log::notice('Agent sidebar used the page guide after an invalid response.');
        }
PATCH;

$patches = [
    'SidebarAgent.php' => [
        ['        return [function (PendingStep $step, Closure $next): StepResult {', $compatibility],
        [
            'final class SidebarAgent implements Agent, Conversational, HasMiddleware, HasTools',
            "#[\\Laravel\\Ai\\Attributes\\Strict]\nfinal class SidebarAgent implements Agent, Conversational, HasMiddleware, HasTools, \\Laravel\\Ai\\Contracts\\HasStructuredOutput",
        ],
        ['    public function messages(): iterable', $schema],
    ],
    'Page.php' => [
        ['        public array $sourceIds = [],', "        public array \$sourceIds = [],\n        public string \$fallbackAnswer = '',"],
    ],
    'TurnRunner.php' => [
        [
            '        $data = strlen($text) <= 32768 ? json_decode($text, true) : null;',
            <<<'PATCH'
        $data = null;
        if (strlen($text) <= 32768) {
            $data = $response instanceof \Laravel\Ai\Responses\StructuredAgentResponse
                ? $response->toArray()
                : json_decode($text, true);
        }
PATCH,
        ],
        [$rejectAnswer, $fallback],
    ],
];

$updatedFiles = [];
foreach ($patches as $filename => $replacements) {
    $path = $directory.'/'.$filename;
    $source = is_file($path) ? file_get_contents($path) : false;
    foreach ($replacements as [$original, $replacement]) {
        if ($source !== false && substr_count($source, $replacement) === 1) {
            continue;
        }
        if ($source === false || substr_count($source, $original) !== 1) {
            fwrite(STDERR, "Cannot apply the Laravel AI 0.11 compatibility patch to the pinned Agent Sidebar file {$filename}.\n");
            exit(1);
        }
        $source = str_replace($original, $replacement, $source);
        $updatedFiles[$path] = $source;
    }
}
foreach ($updatedFiles as $path => $source) {
    if (file_put_contents($path, $source) === false) {
        fwrite(STDERR, 'Cannot write the Agent Sidebar compatibility patch to '.basename($path).".\n");
        exit(1);
    }
}
