<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use App\Agent\CorrespondenceScope;
use App\Agent\VerifiedSynthesisStream;
use App\Services\Chat\QuestionUnderstanding;
use PHPUnit\Framework\TestCase;

final class CorrespondenceScopeTest extends TestCase
{
    public function test_unidentified_procedure_does_not_inherit_the_status_of_a_past_case(): void
    {
        $intent = new QuestionUnderstanding('it', '', [], [], false);
        self::assertTrue(CorrespondenceScope::advice('Come procedo senza account?', $intent));
        self::assertTrue(CorrespondenceScope::advice('Can I replace my card?', $intent));
        self::assertFalse(CorrespondenceScope::advice('Come procedo per DOC-42?', $intent));
        self::assertTrue(CorrespondenceScope::correspondence(['source_type' => 'markdown', 'source_path' => 'docs/connectors/imap/mail.md']));
        self::assertFalse(CorrespondenceScope::correspondence(['source_type' => 'markdown', 'source_path' => 'docs/manual.md']));
        self::assertFalse(CorrespondenceScope::transferable('La richiesta di reso è stata inoltrata per email.'));
        self::assertFalse(CorrespondenceScope::transferable('Your request has already been approved.'));
        self::assertTrue(CorrespondenceScope::transferable('Se hai il modulo, stampalo.'));
    }

    public function test_precedent_cannot_become_a_confirmation_even_in_a_streamed_preview(): void
    {
        $published = [];
        $stream = new VerifiedSynthesisStream([['text' => 'Esempio da un altro caso — Se hai il modulo, stampalo.',
            'document_id' => 46, 'example_only' => true]], fn ($s) => $s, function ($s) use (&$published) { $published[] = $s; });
        $stream->push('La richiesta è stata registrata. [[F:1]]');
        self::assertSame([], $published);
        self::assertTrue($stream->rejected());
        $block = $stream->parse('Se hai il modulo, stampalo. [[F:1]]')[0];
        self::assertStringStartsWith('Esempio da un altro caso', $block['text']);
        self::assertSame(['document:46'], $block['sources']);
    }
}
