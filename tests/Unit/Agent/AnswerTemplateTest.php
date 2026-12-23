<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use App\Agent\AnswerTemplate;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AnswerTemplateTest extends TestCase
{
    #[TestWith(['A cosa serve un editor?', 'overview'])]
    #[TestWith(['Mi descrivi ciascuno?', 'items'])]
    #[TestWith(['Qual è il tracking del reso?', 'order'])]
    #[TestWith(['Compare the two orders', 'comparison'])]
    #[TestWith(['Come posso richiedere un reso?', 'procedure'])]
    #[TestWith(['Perché il tracking non funziona?', 'diagnosis'])]
    #[TestWith(['What is a compiler?', 'overview'])]
    #[TestWith(['Tell me more', 'direct'])]
    public function test_one_layout_without_user_input_in_system_context(string $question, string $kind): void
    {
        $hint = AnswerTemplate::hint($question.' UNTRUSTED_SENTINEL', 'team', 'docs');
        $this->assertSame(1, substr_count($hint, 'Answer layout'));
        $this->assertStringContainsString("Answer layout ($kind)", $hint);
        $this->assertStringNotContainsString('UNTRUSTED_SENTINEL', $hint);
        $this->assertLessThan(850, strlen($hint));
    }

    public function test_partial_context_and_comparisons_take_priority(): void
    {
        $this->assertSame('items', AnswerTemplate::select('Il secondo?', true));
        $this->assertSame('comparison', AnswerTemplate::select('Confrontali', true));
        $this->assertSame('partial', AnswerTemplate::select('Tracking ordine', false, true));
        $this->assertStringContainsString('Never announce ongoing work', AnswerTemplate::hint('Tracking', 'team', null, false, true));
    }

    public function test_rag_view_uses_investigation_coverage_without_injecting_the_question(): void
    {
        $prompt = view('prompts.kb_rag', [
            'layoutQuestion' => 'UNTRUSTED_SENTINEL ordine',
            'layoutTenant' => 'team',
            'retrievalInvestigation' => ['partial' => true],
            'chunks' => collect(),
        ])->render();
        $this->assertStringContainsString('Answer layout (partial)', $prompt);
        $this->assertStringNotContainsString('UNTRUSTED_SENTINEL', $prompt);
    }

    public function test_project_override_never_leaks_to_other_tenants_or_questions(): void
    {
        config(['answer-templates.projects' => ['a' => ['shop.eu' => ['order' => 'CUSTOM_LAYOUT', 'direct' => str_repeat('x', 501)]]]]);
        $this->assertStringContainsString('CUSTOM_LAYOUT', AnswerTemplate::hint('Tracking', 'a', 'shop.eu'));
        foreach ([['a', 'shop'], ['b', 'shop.eu'], ['a', null]] as [$tenant, $project]) {
            $this->assertStringNotContainsString('CUSTOM_LAYOUT', AnswerTemplate::hint('Tracking', $tenant, $project));
        }
        $this->assertStringContainsString('requested fact', AnswerTemplate::hint('Hello', 'a', 'shop.eu'));
    }
}
