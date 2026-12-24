<?php

declare(strict_types=1);

namespace App\Agent;

use App\Services\Chat\QuestionUnderstanding;
use App\Services\Chat\Reasoning\EvidenceProjector;

/** Classify the source independently of the model's description of it. */
final class CorrespondenceScope
{
    public const RULE = 'For general advice use only transferable steps and conditions. An individual message is an example, never policy or proof of an action for the user. Preserve documented alternatives.';

    public static function correspondence(array $document): bool
    {
        return in_array(strtolower((string) ($document['source_type'] ?? '')), ['imap', 'email', 'mail', 'freshdesk'], true)
            || preg_match('~(?:^|/)connectors/(?:imap|email|freshdesk|gmail|outlook)/|\\.eml$~i', (string) ($document['source_path'] ?? '')) === 1
            || preg_match('/^(?:(?:re|fw|fwd|aw|r|sv|tr)\\s*:\\s*)+/iu', trim((string) ($document['title'] ?? ''))) === 1;
    }

    public static function anchors(string $question, QuestionUnderstanding $intent): array
    {
        $ids = EvidenceProjector::literalCodeCandidates($question);
        if ($intent->referencesPreviousTurn) {
            $ids = [...$ids, ...EvidenceProjector::literalCodeCandidates(implode(' ', $intent->targetIdentifiers()))];
        }
        return array_values(array_unique($ids));
    }

    public static function advice(string $question, QuestionUnderstanding $intent): bool
    {
        if (self::anchors($question, $intent)) return false;
        foreach ([$intent->deliverable, ...array_column($intent->subquestions, 'deliverable')] as $task) {
            if (($task['kind'] ?? '') === 'procedure') return true;
        }

        return AnswerTemplate::select($question) === 'procedure'
            || preg_match('/\\b(?:posso|vorrei|devo|come proced\\w*|come funziona|can i|should i|what should|how (?:do|can|to)|wie (?:kann|soll)|comment (?:faire|puis)|c[oó]mo (?:puedo|hago))\\b/iu', $question) === 1;
    }

    /** Explicit past outcomes are not instructions. Also guard repair, excerpt and stream paths. */
    public static function transferable(string $text): bool
    {
        return ! preg_match('/\\b(?:(?:[eè]|sono|era|erano|ha|hanno|abbiamo|ho|aveva|risulta)\\s+(?:(?:gi[àa]|stat[oaie]|appena|regolarmente)\\s+)*(?:registrat|inoltrat|autorizzat|approvat|accettat|ricevut|effettuat|rimborsat|emess|spedit|inviat|apert|confermat|elaborat|annullat|creat)\\w*|(?:was|were|has|have|had|is|we)\\s+(?:(?:already|been|just)\\s+)*(?:registered|approved|requested|submitted|received|issued|sent|shipped|processed|refunded|created|confirmed|cancelled))\\b/iu', $text)
            && ! preg_match('/\\b[A-Z]{1,6}[-_]?\\d{4,}\\b/u', $text);
    }
}
