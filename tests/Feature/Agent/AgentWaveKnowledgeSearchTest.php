<?php

declare(strict_types=1);

namespace Tests\Feature\Agent;

use App\Agent\AgentExecutionContext;
use App\Agent\Waves\AgentWaveKnowledgeSearch;
use App\Models\AgentRun;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Services\Kb\Chat\ChatRetrievalService;
use App\Services\Kb\Retrieval\RetrievalFilters;
use App\Services\Kb\Retrieval\SearchResult;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentWaveKnowledgeSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_research_keeps_relevant_ranked_sources_and_rejects_weak_or_cross_tenant_candidates(): void
    {
        app(TenantContext::class)->set('acme');
        $strong = $this->document('acme', 'orders', 'Resi', ['Consegna il modulo di reso allo sportello.']);
        $weak = $this->document('acme', 'orders', 'Meteo', ['Pioggia prevista per domani.']);
        $alien = $this->document('other', 'orders', 'Procedura riservata', ['Procedura di un altro tenant.']);
        $candidate = function (KnowledgeDocument $document, float $score): array {
            $chunk = $document->chunks()->firstOrFail();
            return ['chunk_id' => $chunk->id, 'chunk_text' => $chunk->chunk_text,
                'document' => $document->toArray(), 'rerank_score' => $score];
        };
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect([
            $candidate($alien, .95), $candidate($strong, .85), $candidate($weak, .02),
        ]), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['input_json' => ['web_text_turn' => true]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('procedura restituzione', $run, $context,
            new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$strong->id], array_column($result->body['documents'], 'document_id'));
        $this->assertSame(1, $result->stats['semantic_rejected_low_relevance']);
        $this->assertTrue($result->complete);
    }

    public function test_exact_sources_survive_semantic_failure_and_obey_scope_and_boundaries(): void
    {
        app(TenantContext::class)->set('acme');
        $wanted = $this->document('acme', 'orders', 'Messaggio generico', ['Introduzione.', 'Il documento U532638 è completo.']);
        $this->document('acme', 'orders', 'U532638R_1', ['Solo un codice diverso U532638R_1.']);
        $this->document('other', 'orders', 'Alien', ['U532638']);
        $this->document('acme', 'other', 'Another project', ['U532638']);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $observedTimeout = null;
        $retrieval->shouldReceive('retrieve')->once()->withArgs(fn ($q, $p, $f, $aux) => $aux === false)
            ->andReturnUsing(function () use (&$observedTimeout) {
                $observedTimeout = \App\Ai\EmbeddingTimeoutScope::seconds();
                throw new \RuntimeException('embedding timeout');
            });
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['U532638']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('Trova U532638', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$wanted->id], array_column($result->body['documents'], 'document_id'));
        $this->assertStringContainsString('U532638', $result->body['documents'][0]['evidence'][0]['content']);
        $this->assertTrue($result->stats['semantic_lookup_error']);
        $this->assertFalse($result->complete);
        $this->assertSame('retrieval_partial', $result->stopReason);
        $this->assertSame(10, $observedTimeout);
        $this->assertNull(\App\Ai\EmbeddingTimeoutScope::seconds());
    }

    public function test_conceptual_seeds_scope_targets_and_explicit_ids_do_not_pull_other_subjects(): void
    {
        app(TenantContext::class)->set('acme');
        $a = $this->document('acme', 'orders', 'Risposta', ['Barcode U532638 disponibile.']);
        $b = $this->document('acme', 'orders', 'Antwort', ['Barcode U998877 verfügbar.']);
        $irrelevant = [];
        for ($i = 0; $i < 8; $i++) {
            $doc = $this->document('acme', 'orders', 'Return '.$i, ['Generic return process '.$i]);
            $chunk = $doc->chunks()->first();
            $irrelevant[] = ['chunk_id' => $chunk->id, 'chunk_text' => $chunk->chunk_text, 'document' => $doc->toArray()];
        }
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->twice()->andReturn(new SearchResult(collect($irrelevant), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => [
            'available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638', 'U998877']],
            'subquestions' => [
                ['identifiers' => ['U532638'], 'kb_queries' => ['barcode reso']],
                ['identifiers' => ['U998877'], 'kb_queries' => ['barcode reso']],
            ],
        ]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $filters = new RetrievalFilters(projectKeys: ['orders']);
        $service = app(AgentWaveKnowledgeSearch::class);
        $both = $service->search('barcode reso', $run, $context, $filters);
        $this->assertSame([$a->id, $b->id], array_slice(array_column($both->body['documents'], 'document_id'), 0, 2));
        $this->assertCount(5, $both->body['documents']);
        $onlyA = $service->search('barcode U532638', $run, $context, $filters);
        $this->assertSame($a->id, $onlyA->body['documents'][0]['document_id']);
        $this->assertNotContains($b->id, array_column($onlyA->body['documents'], 'document_id'));
        $this->assertCount(5, $onlyA->body['documents']);
    }

    public function test_full_exact_result_prefers_recorded_recent_email_updates_without_waiting_for_unused_embeddings(): void
    {
        app(TenantContext::class)->set('acme');
        $documents = [];
        for ($i = 1; $i <= 7; $i++) {
            $document = $this->document('acme', 'orders', 'Email', ['ORDER-A event '.$i]);
            $document->forceFill(['metadata' => ['connector' => 'imap',
                'converter_hints' => ['imap' => ['date' => sprintf('2026-01-%02dT12:00:00+00:00', $i)]]]])->save();
            $documents[] = $document;
        }
        // A much later ingestion timestamp does not make an old message current.
        $documents[0]->forceFill(['updated_at' => now()->addYear()])->save();
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldNotReceive('retrieve');
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A history', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame(array_map(fn ($d) => $d->id, array_reverse(array_slice($documents, 2))),
            array_column($result->body['documents'], 'document_id'));
        $this->assertTrue($result->complete);
        $this->assertTrue($result->stats['semantic_skipped_full_exact']);
        $this->assertSame(0, $result->stats['semantic_candidates']);
    }

    public function test_semantic_policy_without_record_id_is_kept_after_exact_source(): void
    {
        app(TenantContext::class)->set('acme');
        $exact = $this->document('acme', 'orders', 'Email', ['U532638 barcode ricevuto.']);
        $policy = $this->document('acme', 'orders', 'Policy resi', ['La restituzione è gratuita.']);
        $chunk = $policy->chunks()->first();
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect([
            ['chunk_id' => $chunk->id, 'chunk_text' => $chunk->chunk_text, 'document' => $policy->toArray()],
        ]), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => [
            'available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638']],
        ]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('barcode reso', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$exact->id, $policy->id], array_column($result->body['documents'], 'document_id'));
    }

    public function test_later_reply_is_not_lost_behind_sixty_four_old_thread_chunks(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.investigation.full_source_max_chars' => 10, 'kb.investigation.long_source_neighbor_radius' => 0]);
        $old = $this->document('acme', 'orders', 'ORDER-A RETURN-A old history',
            array_map(fn ($i) => 'ORDER-A RETURN-A old event '.$i, range(1, 70)));
        $old->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => '2026-07-01T12:00:00Z']]]])->save();
        $new = $this->document('acme', 'orders', 'ORDER-A later customer reply', ['ORDER-A customer finally replied.']);
        $new->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => '2026-09-02T12:00:00Z']]]])->save();
        $this->document('other', 'orders', 'ORDER-A private', ['ORDER-A unrelated tenant update.']);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldNotReceive('retrieve');
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A', 'RETURN-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A RETURN-A contacts and replies', $run, $context,
            new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$new->id, $old->id], array_column($result->body['documents'], 'document_id'));
        $this->assertStringContainsString('finally replied', $result->body['documents'][0]['evidence'][0]['content']);
        $this->assertTrue($result->stats['semantic_skipped_full_exact']);
        $this->assertLessThanOrEqual(128, $result->stats['exact_candidates']);
    }

    public function test_distinct_case_documents_precede_extra_windows_of_one_long_thread(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.investigation.full_source_max_chars' => 10, 'kb.investigation.long_source_neighbor_radius' => 0]);
        $long = $this->document('acme', 'orders', 'ORDER-A long thread',
            array_map(fn ($i) => 'ORDER-A long event '.$i, range(1, 12)));
        $others = [];
        for ($i = 0; $i < 4; $i++) $others[] = $this->document('acme', 'orders', 'ORDER-A supporting file '.$i, ['ORDER-A separate source '.$i]);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldNotReceive('retrieve');
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A history', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$long->id, ...array_map(fn ($document) => $document->id, $others)], array_column($result->body['documents'], 'document_id'));
        $this->assertCount(1, $result->body['documents'][0]['evidence']);
    }

    public function test_latest_long_email_opens_at_the_update_before_its_quoted_history(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.investigation.full_source_max_chars' => 10, 'kb.investigation.long_source_neighbor_radius' => 0]);
        $latest = $this->document('acme', 'orders', 'ORDER-A', ['The customer has now replied.', 'ORDER-A old quoted complaint.']);
        $latest->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => '2026-09-02T12:00:00Z']]]])->save();
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect(), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A customer response', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame('The customer has now replied.', $result->body['documents'][0]['evidence'][0]['content']);
        $this->assertStringContainsString('old quoted complaint', $result->body['documents'][0]['evidence'][1]['content']);
    }

    public function test_requested_historical_fact_survives_recent_general_updates(): void
    {
        app(TenantContext::class)->set('acme');
        $history = $this->document('acme', 'orders', 'ORDER-A RETURN-A', ['ORDER-A RETURN-A: same AWB, original mission closed; DHL asked to inspect both parcels.']);
        $history->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => '2026-07-15T12:00:00Z']]]])->save();
        $latest = null;
        for ($i = 1; $i <= 6; $i++) {
            $latest = $this->document('acme', 'orders', 'ORDER-A RETURN-A', ['ORDER-A RETURN-A: general case update '.$i]);
            $latest->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => sprintf('2026-09-%02dT12:00:00Z', $i)]]]])->save();
        }
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldNotReceive('retrieve');
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A', 'RETURN-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A RETURN-A same AWB and request to DHL', $run, $context,
            new RetrievalFilters(projectKeys: ['orders']));
        $ids = array_column($result->body['documents'], 'document_id');
        $this->assertSame($latest->id, $ids[0]);
        $this->assertSame($history->id, $ids[1]);
        $this->assertCount(5, $ids);
    }

    public function test_a_topic_window_can_accompany_the_opening_update_without_losing_other_documents(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.investigation.full_source_max_chars' => 10, 'kb.investigation.long_source_neighbor_radius' => 0]);
        $thread = $this->document('acme', 'orders', 'ORDER-A', ['ORDER-A latest general update.', 'ORDER-A original serial mismatch documented.']);
        $thread->forceFill(['metadata' => ['converter_hints' => ['imap' => ['date' => '2026-09-02T12:00:00Z']]]])->save();
        for ($i = 0; $i < 4; $i++) $this->document('acme', 'orders', 'ORDER-A other '.$i, ['ORDER-A other case event '.$i]);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldNotReceive('retrieve');
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A']], 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A original serial mismatch', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame($thread->id, $result->body['documents'][0]['document_id']);
        $this->assertCount(2, $result->body['documents'][0]['evidence']);
        $this->assertCount(4, $result->body['documents']);
    }

    public function test_a_mentioned_source_name_does_not_expand_an_exact_order_search(): void
    {
        app(TenantContext::class)->set('acme');
        $wanted = $this->document('acme', 'orders', 'Order email', ['ORDER-A return update.']);
        $this->document('acme', 'orders', 'Other case', ['Unrelated Gescat procedure.']);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect(), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true,
            'focus' => ['identifiers' => ['ORDER-A']], 'mentions' => [['text' => 'Gescat', 'type' => 'name']]]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('ORDER-A in Gescat', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$wanted->id], array_column($result->body['documents'], 'document_id'));
        $this->assertSame(1, $result->stats['exact_candidates']);
    }

    public function test_followup_skips_already_collected_exact_sources_and_returns_new_policy(): void
    {
        app(TenantContext::class)->set('acme');
        $existing = [];
        for ($i = 0; $i < 5; $i++) {
            $text = "U532638 messaggio $i.";
            $doc = $this->document('acme', 'orders', 'Email '.$i, [$text]);
            $existing[] = ['document_id' => $doc->id, 'evidence' => [['evidence_hash' => hash('sha256', $text)]]];
        }
        $policy = $this->document('acme', 'orders', 'Policy', ['Restituzione gratuita.']);
        $chunk = $policy->chunks()->first();
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect([
            ['chunk_id' => $chunk->id, 'chunk_text' => $chunk->chunk_text, 'document' => $policy->toArray()],
        ]), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => [
            'question_understanding' => ['available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638']]],
            'evidence' => ['documents' => $existing],
        ]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('U532638 policy', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$policy->id], array_column($result->body['documents'], 'document_id'));
        $this->assertSame(1, $result->stats['selected_sources']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_long_document_retains_distinct_relevant_windows_with_their_own_provenance(bool $batch): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.investigation.full_source_max_chars' => 10, 'kb.investigation.long_source_neighbor_radius' => 0,
            'agent.waves.batch_kb_source_reads' => $batch]);
        $doc = $this->document('acme', 'orders', 'Report', [
            'U532638 primo evento.', 'Testo intermedio.', 'U532638 secondo evento.',
        ]);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect(), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => [
            'available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638']],
        ]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('barcode reso', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$doc->id], array_column($result->body['documents'], 'document_id'));
        $evidence = $result->body['documents'][0]['evidence'];
        $this->assertCount(2, $evidence);
        $this->assertNotSame($evidence[0]['evidence_hash'], $evidence[1]['evidence_hash']);
        $this->assertNotSame($evidence[0]['source_chunk_ids'], $evidence[1]['source_chunk_ids']);
        $this->assertFalse($evidence[0]['complete_source']);
    }

    public function test_generic_query_retains_semantic_sources_and_document_filter(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.mentions.mode' => 'filter']);
        $wanted = $this->document('acme', 'orders', 'Manuale', ['Procedura di reso.']);
        $other = $this->document('acme', 'orders', 'Other', ['Other procedure.']);
        $candidates = KnowledgeChunk::whereIn('knowledge_document_id', [$wanted->id, $other->id])->with('document')->get()
            ->map(fn ($c) => ['chunk_id' => $c->id, 'chunk_text' => $c->chunk_text, 'document' => $c->document->toArray()]);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult($candidates, collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true, 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('Procedura di reso', $run, $context,
            new RetrievalFilters(projectKeys: ['orders'], docIds: [$wanted->id]));
        $this->assertSame([$wanted->id], array_column($result->body['documents'], 'document_id'));
    }

    public function test_mention_boost_keeps_other_semantic_documents(): void
    {
        app(TenantContext::class)->set('acme');
        config(['kb.mentions.mode' => 'boost']);
        $wanted = $this->document('acme', 'orders', 'Manuale', ['Procedura.']);
        $other = $this->document('acme', 'orders', 'Altro', ['Altra procedura.']);
        $candidates = KnowledgeChunk::whereIn('knowledge_document_id', [$wanted->id, $other->id])->with('document')->get()
            ->map(fn ($c) => ['chunk_id' => $c->id, 'chunk_text' => $c->chunk_text, 'document' => $c->document->toArray()]);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult($candidates, collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => ['available' => true, 'mentions' => []]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('procedura', $run, $context,
            new RetrievalFilters(projectKeys: ['orders'], docIds: [$wanted->id]));
        $this->assertEqualsCanonicalizing([$wanted->id, $other->id], array_column($result->body['documents'], 'document_id'));
    }

    public function test_email_original_is_verified_and_restricted_source_is_not_exposed(): void
    {
        app(TenantContext::class)->set('acme');
        \Illuminate\Support\Facades\Storage::fake('kb');
        $original = "Return U532638: please send a label.";
        $email = $this->document('acme', 'orders', 'Email', [$original."\nGenerated triage card."]);
        $email->forceFill(['metadata' => ['connector' => 'imap', 'disk' => 'kb',
            'email_body_hash' => hash('sha256', $original),
            'email_triage' => ['evaluation_id' => 1, 'original_hash' => hash('sha256', $original)]]])->save();
        \Illuminate\Support\Facades\Storage::disk('kb')->put($email->source_path, $original);
        $restricted = $this->document('acme', 'orders', 'Private', ['U532638 private.']);
        $restricted->forceFill(['source_acl_enforced_at' => now()])->save();
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andReturn(new SearchResult(collect(), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => [
            'available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638']],
        ]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('U532638', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([$email->id], array_column($result->body['documents'], 'document_id'));
        $evidence = $result->body['documents'][0]['evidence'][0];
        $this->assertSame($original, $evidence['content']);
        $this->assertSame(hash('sha256', $original), $evidence['evidence_hash']);
        $this->assertSame('verified_email_original', $evidence['evidence_origin']);
    }

    public function test_semantic_failure_without_exact_hits_is_partial_even_when_empty(): void
    {
        app(TenantContext::class)->set('acme');
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->once()->andThrow(new \RuntimeException('unavailable'));
        $this->app->instance(ChatRetrievalService::class, $retrieval);
        $run = new AgentRun(['result_json' => ['question_understanding' => [
            'available' => true, 'mentions' => [], 'focus' => ['identifiers' => ['U532638']],
        ]]]);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', '1', 'it', 'UTC');
        $result = app(AgentWaveKnowledgeSearch::class)->search('barcode reso', $run, $context, new RetrievalFilters(projectKeys: ['orders']));
        $this->assertSame([], $result->body['documents']);
        $this->assertFalse($result->complete);
        $this->assertSame('retrieval_partial', $result->stopReason);
    }

    #[DataProvider('exactSourceCases')]
    public function test_exact_source_shortcut_respects_intent_and_document_access(bool $eligible, array $case): void
    {
        app(TenantContext::class)->set('acme');
        $this->freezeTime();
        config(['kb.investigation.full_source_max_chars' => 1000]);
        $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'password']);
        DB::table('project_memberships')->insert([
            'tenant_id' => 'acme', 'project_key' => 'orders', 'user_id' => $user->id, 'role' => 'member',
        ]);
        $this->actingAs($user);

        $title = $case['title'] ?? 'Manuale ordini';
        $content = ($case['long'] ?? false) ? str_repeat('Testo', 240) : 'Testo originale del documento.';
        $wanted = $this->document('acme', 'orders', $title, [$content, ...($case['more_text'] ?? [])]);
        $wanted->forceFill(['doc_id' => 'MAN-104', ...($case['document'] ?? [])])->save();
        $this->document('other', 'orders', $title, ['Altro tenant.']);
        $this->document('acme', 'another-project', $title, ['Altro progetto.']);
        if ($case['duplicate'] ?? false) {
            $this->document('acme', 'orders', $title, ['Secondo documento.']);
        }
        if ($case['missing'] ?? false) {
            $wanted->delete();
        }
        if ($case['revoked'] ?? false) {
            DB::table('knowledge_document_acl')->insert([
                'tenant_id' => 'acme', 'knowledge_document_id' => $wanted->id,
                'subject_type' => 'user', 'subject_id' => (string) $user->id,
                'permission' => 'view', 'effect' => 'deny',
            ]);
        }

        $reference = $case['reference'] ?? $title;
        $question = $case['question'] ?? 'Mostrami il testo originale di '.$reference;
        $run = new AgentRun([
            'input_json' => ['question' => $question],
            'result_json' => ['question_understanding' => [
                'available' => true, 'action' => 'read_source', 'mentions' => [],
                'focus' => ['identifiers' => [$reference]],
                ...($case['understanding'] ?? []),
            ]],
            'counters_json' => $case['counters'] ?? [],
        ]);
        $run->setRelation('user', $user);
        $context = new AgentExecutionContext('run', 'acme', 'orders', 'chat', 'user', (string) $user->id, 'it', 'UTC');
        $filters = new RetrievalFilters(projectKeys: ['orders'], docIds: ($case['pick'] ?? false) ? [$wanted->id] : [],
            folderGlobs: $case['folders'] ?? [], sourceTypes: $case['types'] ?? []);
        $retrieval = Mockery::mock(ChatRetrievalService::class)->makePartial();
        $retrieval->shouldReceive('retrieve')->times($eligible ? 1 : 2)->andReturn(new SearchResult(collect(), collect(), collect()));
        $this->app->instance(ChatRetrievalService::class, $retrieval);

        $service = app(AgentWaveKnowledgeSearch::class);
        config(['agent.waves.exact_source_fast_path' => false]);
        $baseline = $service->search($reference, $run, $context, $filters);
        config(['agent.waves.exact_source_fast_path' => true]);
        $result = $service->search($reference, $run, $context, $filters);

        $this->assertSame($eligible, $result->stats['semantic_skipped_exact_source'] ?? false);
        if ($eligible) {
            $this->assertTrue($result->complete);
            $this->assertSame([$wanted->id], array_column($result->body['documents'], 'document_id'));
            $evidence = $result->body['documents'][0]['evidence'][0];
            $this->assertTrue($evidence['complete_source']);
            $this->assertTrue(str_contains($evidence['content'], $content));
        } else {
            $this->assertSame($baseline->body, $result->body);
            if (($case['revoked'] ?? false) || ($case['missing'] ?? false)) {
                $this->assertNotContains($wanted->id, array_column($result->body['documents'], 'document_id'));
            }
        }
    }

    public static function exactSourceCases(): array
    {
        return [
            'unique title' => [true, []],
            'case insensitive title' => [true, ['reference' => 'manuale ordini']],
            'canonical code' => [true, ['reference' => 'MAN-104']],
            'selected exact title' => [true, ['pick' => true]],
            'selected duplicate title' => [true, ['pick' => true, 'duplicate' => true]],
            'selected canonical code' => [true, ['pick' => true, 'reference' => 'MAN-104']],
            'literal special characters' => [true, ['title' => 'Manuale_100%']],
            'multiple chunks in one document' => [true, ['more_text' => ['Seconda parte.']]],
            'source filter matches' => [true, ['types' => ['markdown']]],
            'interpreted mention' => [true, ['understanding' => ['focus' => [], 'mentions' => [['text' => 'Manuale ordini', 'type' => 'name']]]]],
            'single subquestion' => [true, ['understanding' => ['subquestions' => [['identifiers' => ['Manuale ordini']]]]]],
            'resolved follow-up' => [true, ['question' => 'Mostrami il testo originale', 'understanding' => ['references_previous_turn' => true, 'resolved_references' => ['Manuale ordini']]]],
            'duplicate title' => [false, ['duplicate' => true]],
            'partial document' => [false, ['long' => true]],
            'revoked access' => [false, ['revoked' => true, 'pick' => true]],
            'deleted document' => [false, ['missing' => true]],
            'archived document' => [false, ['document' => ['status' => 'archived']]],
            'generated summary' => [false, ['document' => ['metadata' => ['autowiki_concept' => true]]]],
            'selection conflicts with target' => [false, ['pick' => true, 'reference' => 'Altro documento']],
            'multiple requested sources' => [false, ['understanding' => ['subquestions' => [[], []]]]],
            'current data requested' => [false, ['understanding' => ['memory_decisions' => [['task_index' => 0, 'refresh_requested' => true]]]]],
            'folder excludes document' => [false, ['folders' => ['other/**']]],
            'insufficient evidence budget' => [false, ['counters' => ['evidence_bytes' => 524287]]],
            'ordinary fact-finding' => [false, ['understanding' => ['action' => 'research']]],
        ];
    }

    private function document(string $tenant, string $project, string $title, array $texts): KnowledgeDocument
    {
        $doc = KnowledgeDocument::create(['tenant_id' => $tenant, 'project_key' => $project, 'source_type' => 'markdown',
            'title' => $title, 'source_path' => uniqid().'.md', 'status' => 'active', 'document_hash' => hash('sha256', implode('', $texts))]);
        foreach ($texts as $order => $text) KnowledgeChunk::create(['tenant_id' => $tenant, 'project_key' => $project,
            'knowledge_document_id' => $doc->id, 'chunk_order' => $order, 'chunk_text' => $text, 'chunk_hash' => hash('sha256', $text)]);
        return $doc;
    }
}
