<?php

namespace Tests\Unit\Agent;

use App\Agent\VerifiedSynthesisStream;
use PHPUnit\Framework\TestCase;

final class VerifiedSynthesisTest extends TestCase
{
    public function test_zero_observation_cannot_be_replaced_by_order_quantity_or_an_unknown(): void
    {
        $claims = [
            ['tool_execution_id' => 1, 'text' => 'Quantity ordered 1.'],
            ['tool_execution_id' => 2, 'text' => 'Stock 0.', 'inventory_field' => 'available', 'record_fields' => ['available' => 0]],
        ];
        $stream = new VerifiedSynthesisStream($claims, fn ($v) => $v, fn () => null);
        self::assertSame([], $stream->parse('Giacenza non disponibile. [[F:1]]'));
        self::assertSame([], $stream->parse('Stock 1. [[F:1,2]]'));
        self::assertSame([], $stream->parse('Unknown. [[F:2]]'));
        self::assertCount(1, $stream->parse('Giacenza 0. [[F:2]]'));
    }

    public function test_computed_counts_require_distinct_verified_keys_same_collection_and_all_sources(): void
    {
        $claims = [];
        foreach (['Blue', 'Blue', 'Green', 'Other', 'Unbound'] as $i => $code) {
            $claims[] = ['tool_execution_id' => $i === 3 ? 9 : 8, 'record_path' => 'rows.'.$i, 'text' => $code,
                'record_fields' => ['code' => $code]];
        }
        $groups = \App\Agent\VerifiedRecordCounts::groups($claims, static fn ($claim) => [
            'identity_fields' => ['code'], 'record' => $claim['text'] === 'Unbound' ? [] : $claim['record_fields']]);
        self::assertSame([['count' => 2, 'findings' => [1, 3]]], $groups);
        $stream = new VerifiedSynthesisStream($claims, fn ($v) => $v, fn () => null, $groups);
        self::assertCount(1, $stream->parse('2 record distinti verificati [[F:1,3]]'));
        self::assertSame([], $stream->parse('2 record distinti verificati [[F:1]]'));
        self::assertSame([], $stream->parse('3 record distinti verificati [[F:1,2,3]]'));
        self::assertSame([], $stream->parse('Totale 2 EUR [[F:1,3]]'));
    }

    public function test_list_template_keeps_the_sign_and_never_duplicates_the_item_label(): void
    {
        $claims = [['item_name' => 'Sample', 'document_id' => 42, 'text' => 'Temperature -5 degrees']];
        $stream = new VerifiedSynthesisStream($claims, static fn ($value) => $value, static fn () => null);
        $this->assertSame([['text' => '**Sample** — -5 degrees in storage.', 'sources' => ['document:42']]],
            $stream->parse('**Sample** — -5 degrees in storage. [[F:1]]'));
        $this->assertSame([], $stream->parse('Sample 5 degrees in storage. [[F:1]]'));
    }

    public function test_list_template_retains_source_spelling_and_keeps_conflicting_names_explicit(): void
    {
        $claims = [['item_name' => 'Bluebook', 'document_id' => 42, 'text' => 'BlueBook organizza le note.'],
            ['item_name' => 'Red', 'document_id' => 43, 'text' => 'Orange ordina le immagini.']];
        $stream = new VerifiedSynthesisStream($claims, static fn ($value) => $value, static fn () => null);
        $blocks = $stream->parse("La scheda presenta BlueBook, un gestore di note. [[F:1]]\n\nLa scheda presenta Orange, un archivio di immagini. [[F:2]]");
        $this->assertSame('**BlueBook** — un gestore di note.', $blocks[0]['text']);
        $this->assertSame('**Red** — La scheda presenta Orange, un archivio di immagini.', $blocks[1]['text']);
    }

    private function stream(array &$published): VerifiedSynthesisStream
    {
        return new VerifiedSynthesisStream([
            ['document_id' => 3, 'text' => 'The customer reports non-delivery and requests a replacement or refund.'],
            ['tool_execution_id' => 7, 'text' => 'U123456 SPEDITO 185 EUR'],
        ], static fn ($value) => str_replace('secret', '(masked)', $value),
            static function ($value) use (&$published) { $published[] = $value; });
    }

    public function test_fragments_are_masked_and_published_only_after_their_reference_arrives(): void
    {
        $published = [];
        $stream = $this->stream($published);
        $stream->push('Il cliente se');
        $stream->push('cret contesta la consegna. [[F:1]');
        self::assertSame([], $published);
        $stream->push(']');
        self::assertSame(['Il cliente (masked) contesta la consegna.'], $published);
        $stream->push("\n\nU123456 spedito, 185,00 EUR. [[F:2]]");
        self::assertCount(2, $published);
        self::assertStringNotContainsString('[[', $published[1]);
        self::assertSame(['api:7'], $stream->parse('Totale 185 EUR. [[F:2]]')[0]['sources']);
    }

    public function test_a_delta_can_span_two_paragraphs_and_an_invalid_third_does_not_remove_them(): void
    {
        $published = [];
        $stream = $this->stream($published);
        $first = 'Consegna contestata. [[F: 1]]';
        $next = 'Ordine U123456 spedito, 185 EUR [[F:2]].';
        $stream->push($first."\nOrdine");
        $stream->push(substr($next, 6)."\n");
        self::assertCount(2, $published);
        self::assertSame("Consegna contestata.\n\nOrdine U123456 spedito, 185 EUR.", $published[1]);
        $blocks = $stream->parse($first."\n".$next."\nTotale 900 EUR [[F:2]]");
        self::assertCount(2, $blocks);
        self::assertTrue($stream->rejected());
        self::assertSame([0, 1], $stream->covered());
    }

    public function test_invalid_links_amounts_currencies_and_identifiers_do_not_reach_the_chat(): void
    {
        $published = [];
        foreach (['185 EUR [[F:1]]', '1850 EUR [[F:2]]', 'Rimborso effettuato. [[F:1]]', 'Il cliente ha ricevuto il pacco. [[F:1]]', '185 USD [[F:2]]', 'U123457 [[F:2]]',
            'Reso confermato.', 'Reso [[F:0]]', 'Reso [[F:1,99]]', 'U123456 SPEDITO 185 EUR [[F:1]]'] as $candidate) {
            $stream = $this->stream($published);
            $stream->push($candidate);
            self::assertSame([], $stream->parse($candidate));
        }
        self::assertSame([], $published);
    }
}
