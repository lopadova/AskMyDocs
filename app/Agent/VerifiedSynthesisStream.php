<?php

declare(strict_types=1);

namespace App\Agent;

/** Buffer fragmented provider tokens until a paragraph has its own source references. */
final class VerifiedSynthesisStream
{
    private string $buffer = '';
    private int $published = 0;
    private array $covered = [];
    private bool $rejected = false;

    public function rejected(): bool { return $this->rejected; }

    public function covered(): array { return array_keys($this->covered); }

    public function __construct(private readonly array $claims, private readonly \Closure $mask, private readonly \Closure $publish, private readonly array $counts = [], private readonly bool $customerReply = false) {}

    public function push(string $delta): void
    {
        $this->buffer .= $delta;
        if (strlen($this->buffer) > 32000) throw new \LengthException('Oversized synthesis.');
        if (! str_contains($delta, ']')) return;
        // A provider delta may also contain the start of the next paragraph.
        $end = strrpos($this->buffer, ']]');
        if ($end === false) return;
        $length = $end + 2;
        if (isset($this->buffer[$length]) && str_contains('.!?', $this->buffer[$length])) $length++;
        $blocks = $this->parse(substr($this->buffer, 0, $length));
        if ($blocks === [] || count($blocks) <= $this->published) return;
        $this->published = count($blocks);
        ($this->publish)(implode("\n\n", array_column($blocks, 'text')));
    }

    /** Local integrity checks only. Generated prose is not an independent verification of meaning. */
    public function parse(string $content): array
    {
        $this->covered = [];
        $this->rejected = false;
        $content = trim(($this->mask)($content));
        if ($content === '' || mb_strlen($content) > 6400 || str_contains($content, '[[PARTIAL]]')) return [];
        if ($this->customerReply) {
            // Keep greetings and closings with the cited draft. A customer request
            // cannot authorize a promise or establish a completed action.
            $content = preg_replace('/\n[ \t]*\n+/u', "\n", $content);
            if (preg_match('/\b(?:we (?:will|have sent|have issued|guarantee)|wir (?:werden|garantieren|senden|schicken)|wir haben .{0,80}(?:gesendet|geschickt|erstattet)|(?:invieremo|rimborseremo|garantiamo|abbiamo (?:inviato|rimborsato)))\b/ius', $content)) {
                $this->rejected = true;
                return [];
            }
        }
        // A single-source draft is one block. Attach its sole document locally
        // only if the text retains a distinctive term from each verified passage.
        $singleReply = $this->customerReply && $this->claims && count(array_unique(array_column($this->claims, 'document_id'))) === 1;
        if ($singleReply) {
            if (preg_match('/\b(?:bitte (?:prüfen|versuchen|wenden|senden|teilen|stellen|kontrollieren)|(?:prüfen|versuchen|wenden|kontaktieren|schicken) sie|please (?:try|check|contact|send)|(?:provi|verifichi|contatti|invii) (?:a|il|la|un|una)|le consigliamo)\b/iu', $content)) {
                $this->rejected = true;
                return [];
            }
        }
        if ($singleReply && ! str_contains($content, '[[')) {
            foreach ($this->claims as $claim) {
                preg_match_all('/\b\pL{4,}\b/u', mb_strtolower($claim['quote'] ?? ''), $words);
                $terms = array_diff($words[0], ['bitte', 'nicht', 'wird', 'habe', 'kann', 'leider', 'eine', 'senden', 'neues',
                    'please', 'this', 'that', 'with', 'send', 'have', 'your', 'sono', 'della', 'delle', 'come', 'grazie']);
                if (! array_filter($terms, static fn ($term) => str_contains(mb_strtolower($content), $term))) {
                    $this->rejected = true;
                    return [];
                }
            }
            $content .= ' [[F:'.implode(',', range(1, count($this->claims))).']]';
        }
        // Markers delimit blocks even when the model uses a single newline or puts
        // punctuation after the citation. Adjacent markers refer to the same block.
        $content = preg_replace('/\]\]\s*\[\[F:\s*/u', ',', $content);
        $content = preg_replace('/[ \t]*(\[\[F:[\d, ]+\]\])([.!?])?/u', "$2$1\n\n", $content);
        $out = [];
        foreach (preg_split('/\n[ \t]*\n/u', $content) as $raw) {
            $raw = trim($raw);
            if ($raw === '') continue;
            $indices = [];
            if (preg_match('/\s*\[\[F: *(\d+(?: *, *\d+)*) *\]\]$/D', $raw, $match)) {
                $raw = trim(substr($raw, 0, -strlen($match[0])));
                $indices = array_unique(array_map(static fn ($n) => (int) $n - 1, explode(',', $match[1])));
                if (array_diff($indices, array_keys($this->claims))) {
                    $this->rejected = true;
                    continue;
                }
            }
            if ($raw === '' || str_contains($raw, '[[') || count($out) >= 16) {
                $this->rejected = true;
                continue;
            }
            $exact = array_keys(array_column($this->claims, 'text'), $raw, true);
            if ($indices === []) $indices = $exact;
            if ($indices === [] || ($exact !== [] && ! array_intersect($exact, $indices))) {
                $this->rejected = true;
                continue;
            }
            $selected = array_intersect_key($this->claims, array_flip($indices));
            if (isset($this->claims[0]['item_name'])) {
                $index = $indices[0];
                $label = $this->claims[$index]['item_name'];
                $plain = trim(str_replace('**', '', $raw));
                // The host owns the label. An alternative name in the body must be
                // attributed to the actual sheet, never silently mapped to a sibling.
                $wrongItem = false;
                foreach ($this->claims as $other => $item) {
                    if ($other !== $index && preg_match('/^'.preg_quote($item['item_name'], '/').'(?:\s|[,:.—–-]|$)/iu', $plain)
                        && ! preg_match('/^'.preg_quote($label, '/').'(?:\s|[,:.—–-])/iu', $plain)) {
                        $wrongItem = true;
                        break;
                    }
                }
                if ($wrongItem || count($indices) !== 1 || ($this->covered && $index <= array_key_last($this->covered))
                    || mb_strlen($plain) < 12 || mb_strtolower($plain) === mb_strtolower($label)) {
                    $this->rejected = true;
                    continue;
                }
                // Render a consistent heading even when the model repeats the item name.
                $name = preg_quote($label, '/');
                if (preg_match('/(?<![\pL\pN])'.$name.'(?![\pL\pN])/iu', $this->claims[$index]['text'], $spelling)) {
                    $label = $spelling[0];
                }
                // A differing name belongs in the prose. Remove only an exact redundant attribution.
                $plain = preg_replace('/^(?:la scheda presenta|the sheet presents)\s+'.$name.',\s+/iu', '', $plain);
                $body = $plain;
                if (preg_match('/^('.$name.')(?:\s*[:—–]\s*|\s+-\s+|\s+|[,.]\s+)/iu', $plain, $prefix)) {
                    $body = substr($plain, strlen($prefix[0]));
                }
                if (mb_strlen($body) < 12) {
                    $this->rejected = true;
                    continue;
                }
                $raw = '**'.$label.'** — '.$body;
            }
            $examples = array_filter($selected, static fn ($claim) => ! empty($claim['example_only']));
            if ($examples) {
                if (! CorrespondenceScope::transferable($raw)) {
                    $this->rejected = true;
                    continue;
                }
                if (! preg_match('/\b(?:esempio|altro caso|caso simile|another case|example|similar case)\b/iu', $raw)) {
                    $raw = (str_starts_with(reset($examples)['text'] ?? '', 'Esempio') ? 'Esempio da un altro caso — ' : 'Example from another case — ').$raw;
                }
            }
            $evidence = implode("\n", array_column($selected, 'text'));
            if (isset($this->claims[0]['item_name'])) $evidence = $label."\n".$evidence;
            $codes = array_merge([], ...array_values(array_column($selected, 'case_codes')));
            $computedCount = preg_match('/^\d+ (?:record distinti verificati|distinct verified records)$/iuD', trim($raw, " *.\n"));
            if ($computedCount ? ! VerifiedRecordCounts::supports($raw, $this->counts, $indices)
                : array_diff(self::values($raw), self::values($evidence), $codes)) {
                $this->rejected = true;
                continue;
            }
            // A request alone cannot support an asserted settlement, reshipment or receipt.
            foreach ([
                '/\b(?:rimborsat[oa]|rimborso (?:eseguito|effettuato|accreditato)|refunded|refund (?:issued|paid))\b/iu',
                '/\b(?:rispedit[oa]|rispedizione (?:eseguita|effettuata)|reshipped)\b/iu',
                '/\b(?:cliente ha ricevuto (?:il pacco|la merce)|customer received (?:the )?(?:parcel|package|goods))\b/iu',
            ] as $outcome) {
                if (preg_match($outcome, $raw) && ! preg_match($outcome, $evidence)) {
                    $this->rejected = true;
                    continue 2;
                }
            }
            // Do not let a cited stock observation disappear behind wording such
            // as "availability unknown" or the ordered quantity. Fall back to the row.
            $observations = array_filter($selected, static fn ($c) => isset($c['inventory_field']));
            if ($observations || (array_column($this->claims, 'inventory_field')
                && preg_match('/\b(?:stock|inventory|giacenz[ae]|disponibilit[àa]|availability)\b/iu', $raw))) {
                if (! $observations || array_filter($observations, static fn ($c) =>
                    ! self::supportedValues((string) $c['record_fields'][$c['inventory_field']], $raw))) {
                    $this->rejected = true;
                    continue;
                }
            }
            $sources = VerifiedAnswerPresentation::references($selected);
            if (! $sources) return [];
            $this->covered += array_fill_keys($indices, true);
            $out[] = ['text' => $raw, 'sources' => $sources];
        }
        return $out;
    }

    public static function supportedValues(string $text, string $source): bool
    {
        return array_diff(self::values($text), self::values($source)) === [];
    }

    public static function sameValues(string $first, string $second): bool
    {
        return self::supportedValues($first, $second) && self::supportedValues($second, $first);
    }

    private static function values(string $text): array
    {
        // Keep identifiers, times and amounts intact. Accept 185,00 for 185, but not 1850 or 185,01.
        $text = strtr(mb_strtoupper($text), ['€' => ' EUR ', '£' => ' GBP ', '$' => ' $ ']);
        preg_match_all('~HTTPS?://[^\s)]+|\b[A-Z]+-?\d+[A-Z0-9_-]*\b|\d+:\d+|[-−]?\d+(?:[.,]\d+)?%?|\$|\b(?:EUR|USD|GBP|CHF|CAD|JPY|AUD)\b~u', $text, $matches);
        return array_map(static fn ($value) => preg_match('/^-?\d+[.,]\d+$/D', $value)
            ? rtrim(rtrim(str_replace(',', '.', $value), '0'), '.') : $value, $matches[0]);
    }
}
