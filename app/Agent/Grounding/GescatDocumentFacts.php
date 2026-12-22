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

    public function find(string $question, string $title, string $content): ?array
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

        return ['text' => $text, 'quote' => $quote];
    }
}
