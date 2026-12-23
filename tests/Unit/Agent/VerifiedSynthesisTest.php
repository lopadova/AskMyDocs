<?php

namespace Tests\Unit\Agent;

use App\Agent\VerifiedSynthesisStream;
use PHPUnit\Framework\TestCase;

final class VerifiedSynthesisTest extends TestCase
{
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
