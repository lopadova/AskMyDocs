<?php

declare(strict_types=1);

namespace App\Agent;

/** Buffer fragmented provider tokens until a paragraph has its own source references. */
final class VerifiedSynthesisStream
{
    private string $buffer = '';
    private int $published = 0;

    public function __construct(private readonly array $claims, private readonly \Closure $mask, private readonly \Closure $publish) {}

    public function push(string $delta): void
    {
        $this->buffer .= $delta;
        if (strlen($this->buffer) > 32000) throw new \LengthException('Oversized synthesis.');
        if (! str_contains($delta, ']') || ! preg_match('/\[\[F:[\d, ]+\]\]\s*$/D', $this->buffer)) return;
        $blocks = $this->parse($this->buffer);
        if ($blocks === [] || count($blocks) <= $this->published) return;
        $this->published = count($blocks);
        ($this->publish)(implode("\n\n", array_column($blocks, 'text')));
    }

    /** Local integrity checks only. Generated prose is not an independent verification of meaning. */
    public function parse(string $content): array
    {
        $content = trim(($this->mask)($content));
        if ($content === '' || mb_strlen($content) > 6400 || str_contains($content, '[[PARTIAL]]')) return [];
        $out = [];
        foreach (preg_split('/\n[ \t]*\n/u', $content) as $raw) {
            $raw = trim($raw);
            if ($raw === '') continue;
            $indices = [];
            if (preg_match('/\s*\[\[F:(\d+(?:, *\d+)*)\]\]$/D', $raw, $match)) {
                $raw = trim(substr($raw, 0, -strlen($match[0])));
                $indices = array_unique(array_map(static fn ($n) => (int) $n - 1, explode(',', $match[1])));
                if (array_diff($indices, array_keys($this->claims))) return [];
            }
            if ($raw === '' || str_contains($raw, '[[') || count($out) >= 16) return [];
            $exact = array_keys(array_column($this->claims, 'text'), $raw, true);
            if ($indices === []) $indices = $exact;
            if ($indices === [] || ($exact !== [] && ! array_intersect($exact, $indices))) return [];
            $selected = array_intersect_key($this->claims, array_flip($indices));
            $evidence = implode("\n", array_column($selected, 'text'));
            if (array_diff(self::values($raw), self::values($evidence))) return [];
            // A request alone cannot support an asserted settlement, reshipment or receipt.
            foreach ([
                '/\b(?:rimborsat[oa]|rimborso (?:eseguito|effettuato|accreditato)|refunded|refund (?:issued|paid))\b/iu',
                '/\b(?:rispedit[oa]|rispedizione (?:eseguita|effettuata)|reshipped)\b/iu',
                '/\b(?:cliente ha ricevuto (?:il pacco|la merce)|customer received (?:the )?(?:parcel|package|goods))\b/iu',
            ] as $outcome) {
                if (preg_match($outcome, $raw) && ! preg_match($outcome, $evidence)) return [];
            }
            $sources = VerifiedAnswerPresentation::references($selected);
            if (! $sources) return [];
            $out[] = ['text' => $raw, 'sources' => $sources];
        }
        return $out;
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
