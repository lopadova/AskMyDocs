<?php

declare(strict_types=1);

namespace App\Agent\Grounding;

/** Recognize exact correspondence links and the documented GESCAT credit-note report layout. */
final class GescatDocumentFacts
{
    /** Decode presentation entities while retaining the original field in the bound evidence. */
    public static function displayReason(string $reason): string
    {
        $display = html_entity_decode(html_entity_decode($reason, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/[<>\r\n|]/u', $display) ? $reason : $display;
    }

    /** A single receipt header and the exact order line establish their association. */
    public function receiptOrderLink(string $question, string $content): ?array
    {
        if (! preg_match('/\b(?:ricevuta|receipt)\b/iu', $question)) return null;
        preg_match_all('/\b[0-9]{4}-[0-9]{4}\b/u', $question, $numbers);
        preg_match_all('/\bU[0-9]+\b/u', $question, $orders);
        $numbers = array_values(array_unique($numbers[0]));
        $orders = array_values(array_unique($orders[0]));
        if (count($numbers) !== 1 || count($orders) !== 1) return null;
        preg_match_all('/Receipt from[^\r\n]{1,180}?#([0-9]{4}-[0-9]{4})/iu', $content, $headers);
        if (array_values(array_unique($headers[1])) !== $numbers) return null;
        if (preg_match_all('/(?<![\pL\pN])Ord\s+'.preg_quote($orders[0], '/').'(?=\s|$)/u', $content, $matches) !== 1) return null;

        return ['text' => "La ricevuta {$numbers[0]} riporta il riferimento dell’ordine {$orders[0]}.", 'quote' => $matches[0][0]];
    }

    public function find(string $question, string $title, string $content, bool $includeReportFields = false): ?array
    {
        preg_match_all('/\bRU[0-9]+\b/u', $question, $returns);
        preg_match_all('/\bU[0-9]+\b/u', $question, $orders);
        $returnCodes = array_values(array_unique($returns[0]));
        $orderCodes = array_values(array_unique($orders[0]));
        if (count($orderCodes) !== 1) return null;
        $order = $orderCodes[0];

        if ($returnCodes === [] && preg_match('/\bORDINE CANADA\b/iu', $question)
            && preg_match('/\bORDINE CANADA\b/iu', $title)) {
            $pattern = '~\[Ordine:\s*'.preg_quote($order, '~').'\]\(https://[^/\s)]+/admin/documenti_testa/edit/([1-9][0-9]*)\)~u';
            if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER) !== 1) return null;

            return ['text' => "L’email riporta il collegamento amministrativo all’ordine {$order} (ID {$matches[0][1]}).", 'quote' => $matches[0][0]];
        }

        if (count($returnCodes) !== 1 || ! preg_match('/resi giornalieri confermati/iu', $question)
            || ! preg_match('/Pcode\s+Causale\s+Ordine\s+Data ordine\s+Nome cliente\s+Pagamento\s+Nota credito\s+Rimborso\s+Totale NC\s+Totale NC euro\s+Rientrati/iu', $content)) return null;
        $return = $returnCodes[0];
        $amount = '[€$£]\s*[0-9]+(?:[.,][0-9]+)*';
        $pattern = '~(?<![\pL\pN_-])'.preg_quote($return, '~').'\s+((?:(?!\b(?:RU|U)[0-9]+\b)[^\r\n]){1,120}?)\s+'.preg_quote($order, '~')
            .'\s+\d{2}/\d{2}/\d{4}\s+(?:(?!\bRU[0-9]+\b)[^\r\n]){1,240}?\s+(\d+/(?:U/NC|UC))\s+(SI|NO)\s+('
            .$amount.')\s+('.$amount.')\s+(\d+)(?=\s|$)~u';
        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER) !== 1) return null;
        [$quote, $cause, $creditNote, $refund, $originalAmount, $euroAmount, $received] = $matches[0];
        if (mb_strlen($quote) > 700) return null;
        $cause = self::displayReason($cause);
        $text = "Nel report il reso {$return} dell’ordine {$order} riporta causale «{$cause}», nota di credito {$creditNote}, rimborso indicato {$refund}, totale NC {$originalAmount}, totale NC in euro {$euroAmount}, articoli rientrati {$received}.";

        $finding = ['text' => $text, 'quote' => $quote];
        if ($includeReportFields) {
            $finding['report_fields'] = ['return' => $return, 'order' => $order, 'cause' => $cause,
                'original_amount' => $originalAmount, 'euro_amount' => $euroAmount];
        }
        return $finding;
    }

    /** Compare a verified report row with the separately verified current records. */
    public function compareReport(array $report, array $claims): ?string
    {
        $return = $order = null;
        foreach ($claims as $claim) {
            if (($claim['verification'] ?? null) !== 'literal_record_fields') continue;
            $fields = $claim['record_fields'] ?? [];
            if (($fields['reso_codice'] ?? null) === $report['return'] && isset($fields['reso_descr'], $fields['reso_prezzotot'], $fields['valuta_codice'])) {
                $current = array_intersect_key($fields, array_flip(['reso_descr', 'reso_prezzotot', 'valuta_codice']));
                if ($return !== null && $return != $current) return null;
                $return = $current;
            }
            if (($fields['ord_codiceweb'] ?? null) === $report['order'] && isset($fields['ord_totale_finale'], $fields['valute_codice'])) {
                $current = array_intersect_key($fields, array_flip(['ord_totale_finale', 'valute_codice']));
                if ($order !== null && $order != $current) return null;
                $order = $current;
            }
        }
        if (! isset($return['reso_descr'], $return['reso_prezzotot'], $return['valuta_codice'])
            || ! isset($order['ord_totale_finale'], $order['valute_codice'])) return null;
        $originalCents = $this->euroCents($report['original_amount']);
        if ($originalCents === null || ! is_numeric($return['reso_prezzotot'])
            || ! is_numeric($order['ord_totale_finale'])) return null;

        $causeMatches = mb_strtolower(trim(self::displayReason((string) $return['reso_descr']))) === mb_strtolower(trim($report['cause']));
        $currencyMatches = $return['valuta_codice'] === 'EUR';
        $amountMatches = $currencyMatches && $originalCents === (int) round((float) $return['reso_prezzotot'] * 100);
        $same = $different = [];
        foreach (['causale' => $causeMatches, 'valuta' => $currencyMatches] as $label => $matches) {
            if ($matches) $same[] = $label;
            else $different[] = $label;
        }
        if ($currencyMatches) {
            if ($amountMatches) $same[] = 'importo del reso';
            else $different[] = 'importo del reso';
        }
        $parts = [];
        if ($same !== []) $parts[] = 'Tra report e reso attuale coincidono: '.implode(', ', $same).'.';
        if ($different !== []) $parts[] = 'Emergono differenze per: '.implode(', ', $different).'.';
        if (! $currencyMatches) $parts[] = 'Gli importi sono espressi in valute diverse e non sono direttamente confrontabili.';
        $orderMatches = $return['valuta_codice'] === $order['valute_codice']
            && (int) round((float) $return['reso_prezzotot'] * 100) === (int) round((float) $order['ord_totale_finale'] * 100);
        $parts[] = 'Il totale dell’ordine è distinto da quello del reso'.($orderMatches ? ', anche se i valori coincidono.' : '.');
        return implode(' ', $parts);
    }

    private function euroCents(string $display): ?int
    {
        if (! preg_match('/^€\s*((?:[0-9]{1,3}(?:\.[0-9]{3})+|[0-9]+))(?:,([0-9]{2}))?$/u', trim($display), $matches)) return null;
        $whole = str_replace('.', '', $matches[1]);
        if (strlen($whole) > 10) return null;
        return (int) ($whole.($matches[2] ?? '00'));
    }
}
