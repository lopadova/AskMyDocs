<?php

declare(strict_types=1);

namespace App\Agent;

/** Local presentation hints only. Never copy a question, document or tool output into the system prompt. */
final class AnswerTemplate
{
    private const SHAPES = [
        'overview' => 'Lead with the purpose, then a specific example. Example: {name} creates {output}. With {feature} you can {action}. Skip generic benefits.',
        'items' => 'One compact paragraph per item in the original order. Start the body with an action verb. Example body: Organizes {input} to produce {output}. Avoid repeated introductions, product categories and sales language.',
        'order' => 'Lead with the requested status or value. Group only requested fields by reference. Example: {order} was shipped on {date}. Carrier — {carrier}. Tracking — {code}. Distinguish units ordered from stock and shipment from delivery.',
        'comparison' => 'Use the same criteria for each item. Prefer a compact table when allowed, otherwise use parallel paragraphs. Example: {item} — {criterion} is {value}. State the practical difference when supported.',
        'procedure' => 'State the result first. Give short actions in execution order, numbered when allowed. Example: Open {section}. Choose {action}. Confirm {result}. Include required prerequisites.',
        'diagnosis' => 'Separate the observed issue, supported cause or explicitly qualified hypothesis, and documented next step. Example: {event} failed because {verified cause}. To resolve it, {action}.',
        'partial' => 'Give the verified part first, then identify only the missing detail. Example: {known result}. The sources do not establish {missing field}. Avoid repeating the whole request.',
        'direct' => 'Give the requested fact or conclusion first. Example: {result}. Add a brief explanation only when useful.',
    ];

    public static function select(string $question, bool $orderedList = false, bool $partial = false): string
    {
        if ($partial) return 'partial';
        if (preg_match('/\b(?:confront\w*|paragon\w*|differenz[ae]|rispetto a|compar\w*|differences?|versus|vs)\b/iu', $question)) return 'comparison';
        if ($orderedList) return 'items';
        if (preg_match('/\b(?:perch[ée]|come mai|errore|anomalia|non funziona|why|troubleshoot|error|failed)\b/iu', $question)) return 'diagnosis';
        if (preg_match('/\b(?:come (?:procedo|procedere|faccio|posso|si|devo|fare|configurare|creare|aprire|richiedere)|procedura|passaggi|istruzioni|how (?:to|do|can)|steps)\b/iu', $question)) return 'procedure';
        if (preg_match('/\b(?:ordin[ei]|spedizion[ei]|tracking|res[oi]|rimbors[oi]|orders?|shipments?|returns?|refunds?)\b/iu', $question)) return 'order';
        if (preg_match('/\b(?:ciascun[oa]|ognun[oa]|each|elenca|list them)\b/iu', $question)) return 'items';
        if (preg_match('/\b(?:a cosa serve|come funziona|cos[’\x27]è|spiegami|what is|how does|overview|describe)\b/iu', $question)) return 'overview';

        return 'direct';
    }

    public static function forTurn(string $question, AgentExecutionContext $context, bool $orderedList = false, bool $partial = false): string
    {
        return self::hint($question, $context->tenantId, $context->projectKey, $orderedList, $partial);
    }

    public static function hint(string $question, string $tenant, ?string $project, bool $orderedList = false, bool $partial = false): string
    {
        $kind = self::select($question, $orderedList, $partial);
        // Literal keys prevent a dot in a project name from crossing configuration boundaries.
        $projects = config('answer-templates.projects', []);
        $shape = $project === null ? null : ($projects[$tenant][$project][$kind] ?? null);
        if (! is_string($shape) || trim($shape) === '' || strlen($shape) > 500) $shape = self::SHAPES[$kind];

        return "\nAnswer layout ($kind), only for final prose. Adapt to the user's language and requested format. "
            .'Examples are structure only, never evidence. Omit placeholders and unsupported fields. Preserve required schemas and citation rules. '
            .CorrespondenceScope::RULE.' '.$shape.' If incomplete, name the precise gap. Never announce ongoing work in a final answer.';
    }
}
