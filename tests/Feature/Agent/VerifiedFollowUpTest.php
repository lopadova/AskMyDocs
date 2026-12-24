<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentExecutionContext;
use App\Agent\CustomerReply;
use App\Agent\AgentRunDeadline;
use App\Agent\Evidence\AgentEvidenceEnvelope;
use App\Agent\VerifiedFollowUp;
use App\Agent\VerifiedSynthesisStream;
use App\Services\Chat\QuestionUnderstanding;
use App\Ai\EmbeddingsResponse;
use App\Services\Kb\EmbeddingCacheService;
use PHPUnit\Framework\Attributes\TestWith;
use App\Agent\AgentVerifiedResearch;
use App\Ai\AiManager;
use App\Ai\AiResponse;
use App\Contracts\AgentRunHandler;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\KnowledgeDocument;
use App\Models\ProjectMembership;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class VerifiedFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $question = 'Cosa devo rispondere al cliente?'): array
    {
        $embedding = \Mockery::mock(EmbeddingCacheService::class);
        $embedding->shouldReceive('generate')->withArgs(fn (array $queries) => ! str_contains(implode(' ', $queries), 'QA1234'))
            ->andReturn(new EmbeddingsResponse([[1.0, 0.0]], 'fake', 'test'));
        $this->app->instance(EmbeddingCacheService::class, $embedding);
        config(['kb.reranking.enabled' => false, 'kb.hybrid_search.enabled' => false]);
        Queue::fake();
        Http::preventStrayRequests();
        app(TenantContext::class)->set('acme');
        config(['agent.verified_research.enabled' => true, 'agent.concurrent_session' => true,
            'kb.project_isolation.enabled' => true, 'reasoning.enabled' => true]);
        $actor = User::create(['name' => 'QA', 'email' => 'compose@example.test', 'password' => 'test']);
        $this->actingAs($actor);
        ProjectMembership::create(['tenant_id' => 'acme', 'project_key' => 'support', 'user_id' => $actor->id, 'role' => 'member']);
        $chat = Conversation::create(['tenant_id' => 'acme', 'project_key' => 'support', 'user_id' => $actor->id]);
        $facts = ['Der Code wird nicht erkannt.', 'Bitte senden Sie mir ein neues Etikett.'];
        $text = implode(' ', $facts).' Unrelated private note.';
        $hash = hash('sha256', $text);
        $scope = ['tenant_id' => 'acme', 'project_key' => 'support'];
        $doc = KnowledgeDocument::create($scope + ['source_type' => 'text', 'title' => 'Request QA1234',
            'source_path' => 'request.txt', 'status' => 'active', 'indexed_at' => now(), 'document_hash' => $hash, 'version_hash' => $hash]);
        $chunk = $doc->chunks()->create($scope + ['chunk_order' => 0, 'chunk_text' => $text, 'chunk_hash' => $hash]);
        $claims = array_map(fn ($fact) => ['document_id' => $doc->id, 'evidence_hash' => $hash,
            'text' => '«'.$fact.'»', 'quote' => $fact, 'tool_execution_id' => null], $facts);
        $evidence = ['documents' => [['document_id' => $doc->id, 'title' => $doc->title, 'project_key' => 'support',
            'origin' => 'primary', 'evidence' => [['chunk_id' => $chunk->id, 'evidence_hash' => $hash, 'content' => $text]]]], 'api_tools' => []];
        $turn = function ($q, $state, $status) use ($actor, $scope, $chat) {
            $m = $chat->messages()->create(['role' => 'user', 'content' => $q]);
            return AgentRun::create($scope + ['run_id' => (string) Str::uuid(), 'channel' => 'chat', 'actor_type' => 'user',
                'actor_id' => (string) $actor->id, 'user_id' => $actor->id, 'conversation_id' => $chat->id, 'locale' => 'it-IT',
                'timezone' => 'Europe/Rome', 'status' => $status, 'input_json' => ['question' => $q, 'user_message_id' => $m->id,
                    'session_evidence' => true, 'verified_research' => true, 'concurrent_session' => true],
                'budget_json' => [], 'counters_json' => [], 'result_json' => $state]);
        };
        $grounding = ['status' => 'grounded', 'route' => 'verified_research', 'claims' => $claims];
        $focus = ['topic' => 'QA1234', 'identifiers' => ['QA1234'], 'fields' => [], 'aspect' => 'request'];
        $prior = $turn('Cosa chiede il cliente QA1234?', ['evidence' => $evidence, 'verified_research' => ['claims' => $claims],
            'response' => ['grounding' => $grounding], 'question_understanding' => ['available' => true, 'focus' => $focus]], 'partial');
        $chat->messages()->create(['role' => 'assistant', 'content' => 'Untrusted prior prose', 'agent_run_id' => $prior->id,
            'metadata' => ['grounding' => $grounding]]);
        $intent = ['available' => true, 'language' => 'it', 'intent' => 'Prepare a reply', 'references_previous_turn' => true,
            'transition' => 'continue', 'context_mode' => 'conversation', 'focus' => $focus, 'action' => 'research',
            'requires_composition' => true, 'requires_research' => true, 'follow_up_target' => 'sources',
            'deliverable' => ['kind' => 'answer', 'freshness' => 'source_context', 'quantity' => null]];
        $run = $turn($question, ['question_understanding' => $intent], 'queued');
        return [$run, $prior, $doc, $evidence];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_composition_reuses_both_verified_passages_from_partial_turn(bool $planned): void
    {
        [$run] = $this->fixture();
        if (! $planned) $run->forceFill(['result_json' => []])->save();
        $calls = [];
        $ai = \Mockery::mock(AiManager::class)->makePartial();
        $ai->shouldReceive('chatWithHistory')->andReturnUsing(function ($system, $messages, $options) use (&$calls) {
            $calls[] = json_encode($messages);
            $this->assertSame('json_object', $options['response_format']['type']);
            $this->assertStringContainsString('operator_language', $system);
            $draft = "Guten Tag,\nwir bedauern, dass der Code nicht erkannt wird. Sie bitten um ein neues Etikett.\nFreundliche Grüße";
            $draft = json_encode(['language' => 'de', 'operator_language' => 'it', 'draft' => $draft,
                'translation' => 'Buongiorno, ci dispiace che il codice non sia riconosciuto. Chiede una nuova etichetta. Cordiali saluti.',
                'explanation' => 'Conferma la richiesta senza promettere la spedizione.']);
            return new AiResponse($draft, 'fake', 'fake', finishReason: 'stop');
        });
        $this->app->instance(AiManager::class, $ai);
        app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $run->refresh();
        $this->assertSame('completed', $run->status, json_encode([$run->error_code, count($calls), $run->result_json['session_context_gap']['limitations'] ?? []]));
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('Code wird nicht erkannt', $calls[0]);
        $this->assertStringContainsString('neues Etikett', $calls[0]);
        $this->assertStringNotContainsString('Unrelated private note', $calls[0]);
        $this->assertStringNotContainsString('Untrusted prior prose', $calls[0]);
        $this->assertStringContainsString('Guten Tag', $run->result_json['response']['answer']);
        $blocks = $run->result_json['response']['grounding']['verified_blocks'];
        $this->assertSame(['translation', 'draft', 'explanation'], array_column($blocks, 'section'));
        $this->assertSame(['it', 'de', 'it'], array_column($blocks, 'language'));
        $this->assertSame(implode("\n\n", array_column($blocks, 'text')), $run->result_json['response']['answer']);
        $this->assertCount(1, $run->result_json['response']['citations']);
        $this->assertSame(2, $run->toolExecutions()->where('tool_kind', 'knowledge')->where('status', 'completed')->count());
        $this->assertSame(0, $run->toolExecutions()->where('tool_kind', '!=', 'knowledge')->count());
        Http::assertNothingSent();
    }

    #[TestWith(['procedure', false])]
    #[TestWith(['alternatives', false])]
    #[TestWith(['alternatives', true])]
    #[TestWith(['precedent', false])]
    #[TestWith(['precedent', true])]
    #[TestWith(['forged', false])]
    public function test_guidance_is_independently_bound_and_rechecked(string $kind, bool $revoke): void
    {
        [$run, , $customer] = $this->fixture();
        $step = 'Bitte öffnen Sie das Portal und wählen Sie den richtigen Standort.';
        $alternative = $kind === 'alternatives' ? ' Alternativ können Sie eine Abholung buchen.' : '';
        $text = 'If the code is rejected: '.$step.$alternative.' QA99887';
        $doc = $customer->replicate();
        $doc->forceFill(['title' => 'Instructions', 'source_path' => $alternative ? 'docs/connectors/imap/mail.md' : 'guide.txt', 'document_hash' => hash('sha256', $text),
            'version_hash' => hash('sha256', $text)])->save();
        $chunk = $doc->chunks()->create(['tenant_id' => 'acme', 'project_key' => 'support', 'chunk_order' => 0,
            'chunk_text' => $text, 'chunk_hash' => hash('sha256', $text)]);
        $chunk->update(['embedding' => [1.0, 0.0]]);
        $other = $doc->replicate();
        $other->forceFill(['project_key' => 'foreign', 'source_path' => 'private.txt',
            'document_hash' => hash('sha256', 'foreign')])->save();
        $other->chunks()->create(['tenant_id' => 'acme', 'project_key' => 'foreign', 'chunk_order' => 0,
            'chunk_text' => 'PRIVATE OTHER PROJECT', 'chunk_hash' => hash('sha256', 'foreign'), 'embedding' => [1.0, 0.0]]);
        $ai = \Mockery::mock(AiManager::class)->makePartial();
        $ai->shouldReceive('chatWithHistory')->twice()->andReturnUsing(function ($system, $messages) use ($step, $kind, $doc, $revoke, $alternative) {
            $input = json_encode($messages, JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('QA99887', $input);
            $this->assertStringNotContainsString('PRIVATE OTHER PROJECT', $input);
            if ($kind === 'forged' && ! str_contains($system, 'Review the case')) {
                $this->assertStringNotContainsString($step, $input);
                return new AiResponse(json_encode(['draft' => 'Der Code wird nicht erkannt. Sie benötigen ein neues Etikett.',
                    'language' => 'de', 'operator_language' => 'de', 'explanation' => 'Keine Anleitung verfügbar.']), 'fake', 'fake', finishReason: 'stop');
            }
            $this->assertStringContainsString($step, $input);
            if (str_contains($system, 'Review the case')) {
                if ($alternative) {
                    $this->assertStringContainsString('explicit fallback', $system);
                    return new AiResponse(json_encode(['steps' => [
                        ['source' => 1, 'kind' => 'procedure', 'quote' => $step, 'action' => $step],
                        ['source' => 1, 'kind' => 'procedure', 'quote' => trim($alternative), 'action' => trim($alternative)],
                    ]]), 'fake', 'fake', finishReason: 'stop');
                }
                if ($kind === 'forged') {
                    return new AiResponse(json_encode(['kind' => 'procedure', 'source' => 1,
                        'quote' => 'Unsupported resolution in an unrelated case.', 'action' => $step]), 'fake', 'fake', finishReason: 'stop');
                }
                return new AiResponse(json_encode(['kind' => $kind, 'source' => 1, 'quote' => $step, 'action' => $step]), 'fake', 'fake', finishReason: 'stop');
            }
            if ($revoke) $doc->chunks()->delete();
            return new AiResponse(json_encode(['draft' => 'Der Code wird nicht erkannt. Sie benötigen ein neues Etikett. '.$step.$alternative,
                'language' => 'de', 'operator_language' => 'it', 'translation' => 'Il codice viene rifiutato. Serve una nuova etichetta. Scelga la sede corretta nel portale.'.($alternative ? ' In alternativa, può prenotare il ritiro.' : ''),
                'findings' => $alternative ? [1, 2, 3, 4] : [1, 2, 3], 'explanation' => 'La procedura documentata consiglia di scegliere la sede.']), 'fake', 'fake', finishReason: 'stop');
        });
        $this->app->instance(AiManager::class, $ai);
        app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $response = $run->refresh()->result_json['response'] ?? [];
        $this->assertSame($revoke ? 'partial' : 'completed', $run->status, (string) $run->error_code);
        if ($kind === 'forged') {
            $this->assertSame([$customer->id], array_column($response['citations'], 'document_id'));
            $this->assertArrayNotHasKey('reply_guidance', $response['grounding']);
            $this->assertStringNotContainsString($step, $response['answer']);
        } elseif ($revoke) {
            $this->assertStringNotContainsString($step, $response['answer']);
            $this->assertSame([], $response['citations']);
        } else {
            $this->assertSame([$customer->id, $doc->id], array_column($response['citations'], 'document_id'));
            if ($alternative) {
                $this->assertStringContainsString('Abholung', $response['grounding']['verified_blocks'][1]['text']);
                $this->assertStringContainsString('ritiro', $response['grounding']['verified_blocks'][0]['text']);
                $this->assertCount(2, $response['grounding']['reply_guidance_steps']);
                $kind = 'precedent';
            }
            $this->assertSame($kind, $response['grounding']['reply_guidance']['guidance']);
            $this->assertSame($kind === 'precedent' ? 'Esempio di assistenza' : 'Procedura documentata', $response['citations'][1]['title']);
            $this->assertCount(2, $response['grounding']['claims']);
            $this->assertStringContainsString($step, $response['grounding']['verified_blocks'][1]['text']);
        }
    }

    public function test_same_language_has_no_duplicate_and_invalid_translations_are_not_published(): void
    {
        $claims = [['text' => 'Der Code fehlt.', 'quote' => 'Der Code fehlt.', 'document_id' => 1]];
        $stream = new VerifiedSynthesisStream($claims, fn ($s) => $s, fn () => null, customerReply: true);
        $parse = fn ($data) => CustomerReply::blocks(json_encode($data), $stream, true, fn ($s) => $s);
        $reply = ['language' => 'de', 'operator_language' => 'de', 'draft' => 'Ihr Code fehlt.', 'explanation' => 'Der Code fehlt.'];
        $this->assertSame(['draft', 'explanation'], array_column($parse($reply), 'section'));
        $this->assertSame([], CustomerReply::blocks(json_encode($reply), $stream, true, fn ($s) => $s,
            ['Ihr Code fehlt.', 'Alternativ können Sie eine Abholung buchen.']));
        $reply['operator_language'] = 'it';
        $this->assertSame([], $parse($reply));
        $this->assertSame([], $parse($reply + ['translation' => 'Il codice arriva in 24 ore.']));
        $this->assertSame('reply', VerifiedFollowUp::mode('Mi consigli come rispondere a questa email?', null));
        $this->assertSame('reply', VerifiedFollowUp::mode('Come rispondere ad una email?', null));
        $this->assertSame('reply', VerifiedFollowUp::mode('Come rispondere a un’email?', null));
    }

    public function test_freshness_and_mixed_requests_keep_normal_planning(): void
    {
        foreach (['Ricontrolla il reso', 'Scrivi una risposta e verifica il rimborso', 'Draft a reply to QA9876', 'Traducilo'] as $question) {
            $this->assertNull(VerifiedFollowUp::mode($question, null));
        }
        $this->assertSame('transform', VerifiedFollowUp::mode('Traducilo in inglese', null));
        $this->assertSame('reply', VerifiedFollowUp::mode('How should I reply?', null));
        $intent = QuestionUnderstanding::fromArray(['available' => true, 'references_previous_turn' => true,
            'action' => 'research', 'deliverable' => ['kind' => 'answer', 'freshness' => 'current', 'quantity' => null]]);
        $this->assertNull(VerifiedFollowUp::mode('Cosa devo rispondere al cliente?', $intent));
    }

    public function test_only_the_same_project_and_documentary_claims_can_support_a_draft(): void
    {
        [$run, $prior] = $this->fixture();
        $this->assertNotNull(VerifiedFollowUp::previous($run, 'reply', null));
        $run->project_key = 'another';
        $this->assertNull(VerifiedFollowUp::previous($run, 'reply', null));
        $run->project_key = 'support';
        $state = $prior->result_json;
        $state['response']['grounding']['claims'][1]['tool_execution_id'] = 42;
        $prior->forceFill(['result_json' => $state])->save();
        $this->assertNull(VerifiedFollowUp::previous($run, 'reply', null));
    }

    public function test_linked_reply_requires_both_case_identifiers_and_a_shared_quote(): void
    {
        $quote = 'Bitte senden Sie mir ein neues Etikett.';
        $claims = [
            ['document_id' => 1, 'evidence_hash' => 'a', 'quote' => $quote],
            ['document_id' => 2, 'evidence_hash' => 'b', 'quote' => 'Please check the country.'],
        ];
        $safe = ['documents' => [
            ['document_id' => 1, 'evidence' => [['evidence_hash' => 'a', 'content' => 'QA1234 ORD42 '.$quote]]],
            ['document_id' => 2, 'evidence' => [['evidence_hash' => 'b', 'content' => 'Please check the country. QA1234 ORD42 '.$quote]]],
        ]];
        $ids = ['QA1234', 'ORD42'];
        $this->assertTrue(VerifiedFollowUp::sameThread($claims, $safe, $ids));
        $this->assertFalse(VerifiedFollowUp::sameThread($claims, $safe, []));
        $safe['documents'][1]['evidence'][0]['content'] = 'QA1234 ORD421 '.$quote;
        $this->assertFalse(VerifiedFollowUp::sameThread($claims, $safe, $ids));
        $safe['documents'][1]['evidence'][0]['content'] = 'QA1234 ORD42 unrelated';
        $this->assertFalse(VerifiedFollowUp::sameThread($claims, $safe, $ids));
    }

    public function test_deleted_chunk_cannot_be_replayed_from_session_snapshot(): void
    {
        [$run, , $doc, $snapshot] = $this->fixture();
        $evidence = app(AgentEvidenceEnvelope::class);
        $evidence->import($snapshot);
        $doc->chunks()->delete();
        $this->assertNull(app(AgentVerifiedResearch::class)->prepareComposition($run,
            AgentExecutionContext::fromRun($run), $evidence, 'reply', null));
        $this->assertArrayNotHasKey('verified_research', $run->fresh()->result_json);
    }

    public function test_withdrawn_evidence_during_generation_cannot_appear_in_the_final_answer(): void
    {
        [$run, , $doc] = $this->fixture();
        $ai = \Mockery::mock(AiManager::class)->makePartial();
        $ai->shouldReceive('chatWithHistory')->once()->andReturnUsing(function ($system, $messages, $options) use ($doc) {
            $doc->chunks()->delete();
            $draft = 'Guten Tag, der Code wird nicht erkannt. [[F:1,2]]';
            $draft = json_encode(['language' => 'de', 'operator_language' => 'it', 'draft' => $draft,
                'translation' => 'Buongiorno, ci dispiace che il codice non sia riconosciuto. Chiede una nuova etichetta. Cordiali saluti.',
                'explanation' => 'Conferma la richiesta senza promettere la spedizione.']);
            return new AiResponse($draft, 'fake', 'fake', finishReason: 'stop');
        });
        $this->app->instance(AiManager::class, $ai);
        app(AgentRunDeadline::class)->within($run, now(), 90, fn () => app(AgentRunHandler::class)->handle($run));
        $run->refresh();
        $this->assertSame('partial', $run->status);
        $this->assertStringNotContainsString('Guten Tag', $run->result_json['response']['answer']);
        $this->assertSame([], $run->result_json['response']['grounding']['claims']);
        $this->assertSame([], $run->result_json['response']['citations']);
    }

    public function test_single_message_draft_needs_both_passages_and_cannot_invent_values(): void
    {
        $claims = [
            ['document_id' => 3, 'evidence_hash' => 'a', 'text' => 'Code', 'quote' => 'Der Code wird nicht erkannt.'],
            ['document_id' => 3, 'evidence_hash' => 'a', 'text' => 'Etikett', 'quote' => 'Bitte senden Sie mir ein neues Etikett.'],
        ];
        $stream = new VerifiedSynthesisStream($claims, fn ($text) => $text, fn () => null, customerReply: true);
        $this->assertSame([], $stream->parse('Guten Tag, der Code wird nicht erkannt.'));
        $this->assertSame([], $stream->parse('Code und Etikett in 24 Stunden.'));
        $this->assertSame([], $stream->parse('Code und Etikett. Bitte versuchen Sie eine andere Annahmestelle.'));
        $this->assertSame([], $stream->parse('Code und Etikett [[F:3]]'));
        $this->assertCount(1, $stream->parse("Guten Tag,\n\nder Code wurde nicht erkannt. Sie benötigen ein neues Etikett."));
        $this->assertSame([0, 1], $stream->covered());
        $claims[1]['document_id'] = 4;
        $other = new VerifiedSynthesisStream($claims, fn ($text) => $text, fn () => null, customerReply: true);
        $this->assertSame([], $other->parse('Code und Etikett'));
    }

    public function test_draft_rejects_unconfirmed_dispatch_before_publication(): void
    {
        $stream = new VerifiedSynthesisStream([['text' => 'Bitte senden Sie mir ein Etikett.']],
            fn ($text) => $text, fn () => $this->fail('Unexpected preview'), customerReply: true);
        $stream->push('Wir haben Ihnen ein Etikett gesendet. [[F:1]]');
        $this->assertTrue($stream->rejected());
        $this->assertSame([], $stream->parse('We will send a label. [[F:1]]'));
    }
}
