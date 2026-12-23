<?php

namespace Tests\Unit\Ai;

use App\Ai\AiResponse;
use App\Ai\Providers\OpenRouterProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AskMyDocs OpenRouterProvider — HYBRID adapter (v8.16/W2).
 *
 * No-tools chat + embeddings flow through the laravel/ai SDK (native
 * `openrouter` driver — OpenAI-compatible /chat/completions + /embeddings),
 * metered by the finops hook. The MCP with-tools turn stays on the raw `Http::`
 * /chat/completions branch (the SDK cannot host AskMyDocs's external MCP tool
 * loop). The SDK call sets `usage: { include: true }` for real-cost capture and
 * sends the OpenRouter attribution headers. Both branches hit /chat/completions,
 * so these tests pin the request BODY (usage.include + tools) and headers.
 */
class OpenRouterProviderTest extends TestCase
{
    public function test_verified_synthesis_consumes_one_native_stream_with_usage_and_routing(): void
    {
        $this->setupConfig();
        Http::preventStrayRequests();
        $sse = '';
        foreach (['First ', 'paragraph.', ' Next.'] as $delta) {
            $sse .= 'data: '.json_encode(['model' => 'demo/model', 'choices' => [['index' => 0, 'delta' => ['content' => $delta]]]])."\n\n";
        }
        $sse .= 'data: {"choices":[{"index":0,"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":12,"completion_tokens":8}}'."\n\ndata: [DONE]\n\n";
        Http::fake(['openrouter.ai/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $parts = [];
        $result = $this->provider()->chat('System', 'Question', ['model' => 'demo/model', 'provider' => ['sort' => 'price'],
            'reasoning' => ['effort' => 'none'],
            'on_text_delta' => function (string $delta) use (&$parts) { $parts[] = $delta; }]);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['stream'] && $r['reasoning']['effort'] === 'none' && $r['provider']['sort'] === 'price' && $r['usage']['include']);
        self::assertSame(['First ', 'paragraph.', ' Next.'], $parts);
        self::assertSame(implode('', $parts), $result->content);
        self::assertSame(20, $result->totalTokens);
        self::assertSame('stop', $result->finishReason);
    }

    public function test_economical_routing_caps_reach_both_sdk_and_strict_http_requests(): void
    {
        $this->setupConfig();
        Http::fake(['openrouter.ai/*' => Http::response([
            'model' => 'economical/model', 'choices' => [['message' => ['role' => 'assistant', 'content' => '{}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 1, 'cost' => .000001],
        ])]);
        $routing = ['sort' => 'price', 'require_parameters' => true, 'max_price' => ['prompt' => .12, 'completion' => .60]];
        foreach ([[], ['response_format' => ['type' => 'json_object']]] as $extra) {
            $this->provider()->chat('Return JSON', 'question', ['model' => 'economical/model', 'provider' => $routing, ...$extra]);
        }
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST');
        $this->assertCount(2, $posts);
        foreach ($posts as [$request]) {
            $this->assertSame($routing, $request->data()['provider']);
            $this->assertTrue($request->data()['usage']['include']);
        }
    }

    private function setupConfig(array $overrides = []): void
    {
        config()->set('ai.providers.openrouter', array_merge([
            'driver' => 'openrouter',
            'name' => 'openrouter',
            'key' => 'sk-or-test',
            'url' => 'https://openrouter.ai/api/v1',
            'http_referer' => 'https://kb.example.com',
            'x_title' => 'Enterprise KB',
            'timeout' => 30,
            'temperature' => 0.2,
            'max_tokens' => 1024,
            'models' => [
                'text' => ['default' => 'anthropic/claude-sonnet-4-20250514'],
                'embeddings' => ['default' => 'openai/text-embedding-3-small'],
            ],
        ], $overrides));
    }

    private function provider(): OpenRouterProvider
    {
        return new OpenRouterProvider(config('ai.providers.openrouter'));
    }

    public function test_name_and_embedding_support(): void
    {
        $this->setupConfig();
        $p = $this->provider();

        $this->assertSame('openrouter', $p->name());
        $this->assertTrue($p->supportsEmbeddings());
    }

    public function test_no_tools_chat_via_sdk_sets_usage_include_and_attribution_headers(): void
    {
        $this->setupConfig();
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'model' => 'anthropic/claude-sonnet-4-20250514',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => 'Hi there'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5, 'cost' => 0.00012],
            ], 200),
        ]);

        $res = $this->provider()->chat('sys', 'user');

        $this->assertInstanceOf(AiResponse::class, $res);
        $this->assertSame('Hi there', $res->content);
        $this->assertSame('openrouter', $res->provider);
        $this->assertSame(3, $res->promptTokens);
        $this->assertSame(2, $res->completionTokens);

        Http::assertSent(function (Request $req) {
            $body = $req->data();
            return str_contains($req->url(), '/chat/completions')
                && $req->hasHeader('Authorization', 'Bearer sk-or-test')
                && $req->hasHeader('HTTP-Referer', 'https://kb.example.com')
                && $req->hasHeader('X-OpenRouter-Title', 'Enterprise KB')
                // usage.include=true → OpenRouter returns the real billed cost.
                && ($body['usage']['include'] ?? null) === true;
        });
    }

    public function test_with_tools_chat_uses_raw_http_with_legacy_title_header(): void
    {
        $this->setupConfig();
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'model' => 'anthropic/claude-sonnet-4-20250514',
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_7',
                            'type' => 'function',
                            'function' => ['name' => 'kb_search', 'arguments' => '{"q":"y"}'],
                        ]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 4, 'total_tokens' => 13],
            ], 200),
        ]);

        $tools = [['type' => 'function', 'function' => ['name' => 'kb_search', 'parameters' => []]]];
        $res = $this->provider()->chatWithHistory('sys', [
            ['role' => 'user', 'content' => 'find y'],
        ], ['tools' => $tools, 'tool_choice' => 'auto']);

        $this->assertSame('tool_calls', $res->finishReason);
        $this->assertCount(1, $res->toolCalls);
        $this->assertSame('kb_search', $res->toolCalls[0]['name']);
        $this->assertSame('{"q":"y"}', $res->toolCalls[0]['arguments']);

        Http::assertSent(function (Request $req) {
            $body = $req->data();
            return $req->url() === 'https://openrouter.ai/api/v1/chat/completions'
                && $req->hasHeader('Authorization', 'Bearer sk-or-test')
                && $req->hasHeader('HTTP-Referer', 'https://kb.example.com')
                && $req->hasHeader('X-Title', 'Enterprise KB')
                && isset($body['tools'])
                && $body['tool_choice'] === 'auto';
        });
    }

    public function test_strict_schema_request_requires_compatible_openrouter_routing(): void
    {
        $this->setupConfig();
        Http::fake(['openrouter.ai/*' => Http::response([
            'model' => 'openai/gpt-4o-mini',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"language":"it"}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 6, 'total_tokens' => 18],
        ])]);
        $format = ['type' => 'json_schema', 'json_schema' => [
            'name' => 'test', 'strict' => true,
            'schema' => ['type' => 'object', 'properties' => ['language' => ['type' => 'string']], 'required' => ['language'], 'additionalProperties' => false],
        ]];

        $response = $this->provider()->chatWithHistory('sys', [['role' => 'user', 'content' => 'ciao']], [
            'model' => 'openai/gpt-4o-mini', 'response_format' => $format,
        ]);

        $this->assertSame('openai/gpt-4o-mini', $response->model);
        Http::assertSent(static function (Request $request) use ($format): bool {
            $body = $request->data();
            return str_contains($request->url(), '/chat/completions') && $body['model'] === 'openai/gpt-4o-mini'
                && $body['response_format'] === $format
                && $body['provider']['require_parameters'] === true;
        });
    }

    public function test_optional_sampling_uses_catalog_capabilities_without_weakening_required_schema(): void
    {
        $this->setupConfig();
        Http::preventStrayRequests();
        Http::fake([
            '*/models/vendor/native-sampling/endpoints' => Http::response(['data' => ['endpoints' => [
                ['supported_parameters' => ['response_format', 'tools', 'tool_choice', 'max_tokens']],
            ]]]),
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{}']]]]),
        ]);
        $options = ['model' => 'vendor/native-sampling', 'temperature' => 0,
            'response_format' => ['type' => 'json_schema'], 'tools' => [], 'tool_choice' => 'auto'];
        $this->provider()->chat('sys', 'data', $options);
        $this->provider()->chat('sys', 'data', $options);

        Http::assertSentCount(3); // One cached public capability read, two actual turns.
        Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/completions')
            && ! isset($request['temperature']) && $request['response_format'] === $options['response_format']
            && $request['provider']['require_parameters'] === true && $request['tool_choice'] === 'auto');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/')
            && ! $request->hasHeader('Authorization'));
    }

    public function test_unknown_or_compatible_catalog_preserves_explicit_sampling(): void
    {
        $this->setupConfig();
        Http::fake([
            '*/models/vendor/compatible/endpoints' => Http::response(['data' => ['endpoints' => [
                ['supported_parameters' => ['temperature']],
            ]]]),
            '*/models/vendor/unknown/endpoints' => Http::response([], 503),
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{}']]]]),
        ]);
        foreach (['vendor/compatible', 'vendor/unknown'] as $model) {
            $this->provider()->chat('sys', 'data', ['model' => $model, 'temperature' => .15, 'tools' => []]);
            Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/completions')
                && $request['model'] === $model && $request['temperature'] === .15);
        }
    }

    public function test_request_budget_reaches_http_and_sdk_and_reasoning_is_sent_only_when_advertised(): void
    {
        $this->setupConfig();
        Http::preventStrayRequests();
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            if (str_contains($request->url(), '/models/')) {
                return Http::response(['data' => ['endpoints' => [['supported_parameters' => ['tools', 'temperature', 'reasoning']]]]]);
            }
            $timeouts[] = $options['timeout'];
            return Http::response(['model' => 'vendor/bounded', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'Done'], 'finish_reason' => 'stop']]]);
        });
        $provider = $this->provider();
        foreach ([['tools' => []], []] as $extra) {
            $provider->chat('sys', 'data', ['model' => 'vendor/bounded', 'timeout' => 4, 'reasoning' => ['effort' => 'low'], ...$extra]);
        }
        $this->assertCount(2, $timeouts);
        foreach ($timeouts as $timeout) {
            $this->assertGreaterThan(0, $timeout);
            $this->assertLessThanOrEqual(4, $timeout);
        }
        Http::assertSent(fn ($request) => isset($request['tools']) && $request['reasoning'] === ['effort' => 'low']
            && ! isset($request['timeout']));
    }

    public function test_optional_reasoning_is_omitted_when_the_model_does_not_advertise_it(): void
    {
        $this->setupConfig();
        Http::fake([
            '*/models/vendor/plain/endpoints' => Http::response(['data' => ['endpoints' => [['supported_parameters' => ['tools']]]]]),
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{}']]]]),
        ]);
        $this->provider()->chat('sys', 'data', ['model' => 'vendor/plain', 'tools' => [], 'reasoning' => ['effort' => 'low']]);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/completions') && ! isset($request['reasoning']));
    }

    public function test_mcp_final_turn_with_tool_history_and_no_tools_routes_to_http(): void
    {
        // The MCP loop's final answer turn (no `tools`, but tool-role history)
        // must route to raw Http:: /chat/completions, not the SDK path. Both
        // OpenRouter branches hit /chat/completions, so assert via the body:
        // tool history present, no `tools` key offered.
        $this->setupConfig();
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'model' => 'anthropic/claude-sonnet-4-20250514',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'final answer'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 5, 'total_tokens' => 45],
            ], 200),
        ]);

        $res = $this->provider()->chatWithHistory('sys', [
            ['role' => 'user', 'content' => 'find x'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'kb', 'arguments' => '{}']]]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'name' => 'kb', 'content' => '{"r":1}'],
        ], []);

        $this->assertSame('final answer', $res->content);

        Http::assertSent(function (Request $req) {
            $body = $req->data();
            return str_contains($req->url(), '/chat/completions')
                && ! array_key_exists('tools', $body)
                && $body['messages'][2]['role'] === 'assistant'
                && $body['messages'][3]['role'] === 'tool';
        });
    }

    public function test_generate_embeddings_via_sdk_returns_vectors(): void
    {
        $this->setupConfig(['models' => [
            'text' => ['default' => 'anthropic/claude-sonnet-4-20250514'],
            'embeddings' => ['default' => 'qwen/qwen3-embedding-4b'],
        ]]);
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'model' => 'qwen/qwen3-embedding-4b',
                'data' => [
                    ['index' => 0, 'embedding' => [0.1, 0.2, 0.3]],
                    ['index' => 1, 'embedding' => [0.4, 0.5, 0.6]],
                ],
                'usage' => ['prompt_tokens' => 12],
            ], 200),
        ]);

        $res = $this->provider()->generateEmbeddings(['hello', 'world']);

        $this->assertSame('openrouter', $res->provider);
        $this->assertSame('qwen/qwen3-embedding-4b', $res->model);
        $this->assertSame([[0.1, 0.2, 0.3], [0.4, 0.5, 0.6]], $res->embeddings);

        Http::assertSent(function (Request $req) {
            return str_contains($req->url(), '/embeddings')
                && $req->hasHeader('HTTP-Referer', 'https://kb.example.com')
                && $req['model'] === 'qwen/qwen3-embedding-4b'
                && $req['input'] === ['hello', 'world'];
        });
    }

    public function test_no_tools_chat_with_history_rejects_non_user_last_message(): void
    {
        $this->setupConfig();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('chatWithHistory requires the last message to have role="user"; got role="assistant".');

        $this->provider()->chatWithHistory('s', [
            ['role' => 'user', 'content' => 'Hi.'],
            ['role' => 'assistant', 'content' => 'Hello.'],
        ]);
    }
}
