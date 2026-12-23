<?php

namespace Tests\Unit\Agent;

use App\Agent\VerifiedAnswerPresentation;
use PHPUnit\Framework\TestCase;

final class VerifiedSynthesisTest extends TestCase
{
    public function test_missing_evidence_only_stops_rewriting_when_comparisons_are_covered(): void
    {
        $proof = ['exhausted' => true];
        $blocks = [['sources' => ['api:1']]];
        self::assertSame('rewrite', VerifiedAnswerPresentation::repairMode($proof, $blocks));
        self::assertSame('seek_evidence', VerifiedAnswerPresentation::repairMode($proof + ['comparison_coverage' => true], $blocks));
    }

    public function test_only_individually_verified_paragraphs_can_be_used_as_a_draft(): void
    {
        $draft = VerifiedAnswerPresentation::proposedBlocks("Shipped. [[F:1]]\n\nDelivery disputed. [[F:2]]", ['a', 'b']);
        $claims = [['tool_execution_id' => 1], ['document_id' => 2]];
        $proof = ['comparison_coverage' => true, 'citation_0' => true];
        $blocks = VerifiedAnswerPresentation::blocks($draft, $claims, $proof);
        self::assertSame('rewrite', VerifiedAnswerPresentation::repairMode($proof, $blocks));
        $proof['citation_1'] = true;
        $blocks = VerifiedAnswerPresentation::blocks($draft, $claims, $proof);
        self::assertSame('append', VerifiedAnswerPresentation::repairMode($proof, $blocks));
        self::assertSame('rewrite', VerifiedAnswerPresentation::repairMode($proof, array_fill(0, 8, $blocks[0])));
    }
}
