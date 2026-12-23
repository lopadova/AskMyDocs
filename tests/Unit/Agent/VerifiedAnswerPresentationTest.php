<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use App\Agent\VerifiedAnswerPresentation;
use PHPUnit\Framework\TestCase;

final class VerifiedAnswerPresentationTest extends TestCase
{
    public function test_only_independently_approved_references_are_projected(): void
    {
        $claims = [
            ['document_id' => 17],
            ['tool_execution_id' => 32, 'lineage' => [['execution_id' => 19]]],
        ];
        $blocks = VerifiedAnswerPresentation::proposedBlocks("Useful fact. [[F:1]]\n\nLinked record. [[F:2]]\n\nIncorrect index. [[F:4]]", $claims);
        $this->assertSame([
            ['text' => 'Useful fact.', 'sources' => []],
            ['text' => 'Linked record.', 'sources' => ['api:32', 'api:19']],
            ['text' => 'Incorrect index.', 'sources' => []],
        ], VerifiedAnswerPresentation::blocks($blocks, $claims, ['citation_0' => false, 'citation_1' => true, 'citation_2' => true]));
    }
}
