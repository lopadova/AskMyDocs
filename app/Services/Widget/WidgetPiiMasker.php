<?php

declare(strict_types=1);

namespace App\Services\Widget;

/**
 * WidgetPiiMasker — maschera PII (email, telefono, IBAN, token/card) nei
 * payload JSON e nei log PRIMA del salvataggio e della scrittura su log.
 *
 * Port di KittPiiMasker adattato al pattern AskMyDocs. Applicato da
 * WidgetOrchestratorService::addStep() su args_json e diagnostic_json
 * e dal replay endpoint (M5.9) prima di restituire i dati.
 *
 * Difesa in profondità: il FE fa data-kitt-sensitive, ma il BE non si fida.
 * I pattern coprono PII tipica dei form (contatti, pagamenti) che potrebbe
 * finire in args_json o diagnostic_json durante il loop ReAct.
 */
final class WidgetPiiMasker
{
    /** Display placeholders as unavailable data, never as usable reference values. */
    public function maskForDisplay(string $input, string $locale): string
    {
        $label = str_starts_with($locale, 'it') ? '(dato mascherato)' : '(redacted value)';
        return strtr($this->maskString($input), array_fill_keys(
            ['[EMAIL]', '[IBAN]', '[CARD]', '[PHONE]', '[TOKEN]', '[JWT]', '[CF]', '[VAT]'], $label));
    }

    /**
     * Mask una stringa rimpiazzando i pattern PII con placeholder.
     * I pattern coprono: email, telefono (IT/intl), IBAN, numeri carta,
     * token API/segreti comuni (sk_, pk_, Bearer, JWT), Codice Fiscale e
     * Partita IVA italiani (#42). Per una detection più ricca esiste
     * padosoft/laravel-pii-redactor; questo masker resta always-on e leggero.
     */
    public function maskString(string $input): string
    {
        // An explicitly labelled logistics reference can resemble an IBAN.
        // Exempt only a contiguous code with an invalid IBAN checksum, never
        // a bank/payment line or an actual valid account number.
        $references = [];
        // Several short case codes are separate identifiers, not one IBAN.
        // Keep this exception bounded below IBAN length and out of financial
        // contexts; formatted/unformatted bank accounts remain protected.
        $input = preg_replace_callback('/^.*$/mu', function (array $line) use (&$references): string {
            if (preg_match('/\b(?:IBAN|bank|banca|conto|account|payment|pagamento|card|carta)\b/iu', $line[0])) return $line[0];
            return preg_replace_callback('/(?<![\pL\pN_-])[A-Z]{1,3}\d{3,9}(?:[\t ]+[A-Z]{1,3}\d{3,9})+(?![\pL\pN_-])/u',
                function (array $match) use (&$references): string {
                    if ($this->hasIbanChecksum(preg_replace('/[\t ]/', '', $match[0]))) return $match[0];
                    $token = '__AMD_CASE_'.hash('sha256', $match[0]).'__';
                    $references[$token] = $match[0];
                    return $token;
                }, $line[0]) ?? $line[0];
        }, $input) ?? $input;
        $input = preg_replace_callback('/^.*\b(?:tracking|AWB|waybill|Packlink)\b.*$/imu', function (array $line) use (&$references): string {
            if (preg_match('/\b(?:IBAN|bank|banca|conto|account|payment|pagamento|card|carta)\b/iu', $line[0])) return $line[0];
            return preg_replace_callback('/\b(?:tracking|AWB|waybill|Packlink)\b[\t :#*_`-]*(?:(?:reference|riferimento|ref|code|codice|ID)[\t :#*_`-]*)?([A-Z]{2}\d{2}[A-Z0-9]{11,30})\b/i',
                function (array $match) use (&$references): string {
                    if ($this->hasIbanChecksum($match[1])) return $match[0];
                    $token = '__AMD_LOGISTICS_'.hash('sha256', $match[1]).'__';
                    $references[$token] = $match[1];
                    return substr($match[0], 0, -strlen($match[1])).$token;
                }, $line[0]) ?? $line[0];
        }, $input) ?? $input;
        // Retail identifiers need both a barcode field and a valid GTIN-13
        // checksum. Unlabelled numbers and payment fields remain protected.
        $barcodes = [];
        $input = preg_replace_callback('/^.*\b(?:barcode|EAN|GTIN)\b.*$/imu', function (array $line) use (&$barcodes): string {
            if (preg_match('/\b(?:card|carta|credit|credito|payment|pagamento|IBAN)\b/iu', $line[0])) {
                return $line[0];
            }
            return preg_replace_callback('/\b\d{13}\b/', function (array $match) use (&$barcodes): string {
                $sum = 0;
                for ($i = 0; $i < 12; $i++) {
                    $sum += (int) $match[0][$i] * ($i % 2 === 0 ? 1 : 3);
                }
                if ((10 - $sum % 10) % 10 !== (int) $match[0][12]) {
                    return $match[0];
                }
                $token = '__AMD_GTIN_'.hash('sha256', $match[0]).'__';
                $barcodes[$token] = $match[0];
                return $token;
            }, $line[0]) ?? $line[0];
        }, $input) ?? $input;
        // 1. Email — qualunque <local>@<domain>
        $result = preg_replace(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/',
            '[EMAIL]',
            $input,
        );

        // 2. IBAN — 2 lettere + 2 cifre di check + fino a 30 alfanumerici (spazi ammessi)
        $result = preg_replace(
            '/\b[A-Z]{2}\d{2}[A-Z0-9 ]{11,30}\b/',
            '[IBAN]',
            $result,
        );

        // 3. Numeri carta — 13-19 cifre, spazi/dash ammessi
        $result = preg_replace(
            '/\b\d{4}[\s\-]?\d{4}[\s\-]?\d{4}[\s\-]?\d{1,4}\b/',
            '[CARD]',
            $result,
        );

        // 4. Telefono — +39… o 0039… o 3xx locale IT, e formato intl generico
        $result = preg_replace(
            '/(?:\+39|0039)\s*[\d\s.\-]{6,15}|\b3\d{2}[\s.\-]?\d{3,7}\b|\+\d{1,3}\s*[\d\s.\-]{6,15}/',
            '[PHONE]',
            $result,
        );

        // 5. Token/secret comuni — sk_live_…, pk_live_…, Bearer …, token API
        $result = preg_replace(
            '/\b(sk|pk)_(live|test|key)_[a-zA-Z0-9]{10,}\b/',
            '[$1_***]',
            $result,
        );
        $result = preg_replace(
            '/\bBearer\s+[a-zA-Z0-9.\-_]{20,}\b/',
            'Bearer [TOKEN]',
            $result,
        );

        // 6. Token generici lunghi (JWT-like: xxx.yyy.zzz) — almeno 20 chars per segment
        $result = preg_replace(
            '/\beyJ[a-zA-Z0-9_\-]{10,}\.[a-zA-Z0-9_\-]{10,}/',
            '[JWT]',
            $result,
        );

        // 7. Codice Fiscale italiano (#42) — 6 lettere, 2 cifre, 1 lettera, 2 cifre,
        // 1 lettera, 3 cifre, 1 lettera (16 char). Era una delle PII IT che il
        // padosoft/laravel-pii-redactor copre e questo masker no (drift GDPR).
        $result = preg_replace(
            '/\b[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z]\b/i',
            '[CF]',
            $result,
        ) ?? $result;

        // 8. Partita IVA italiana (#42 / BUG6) — 11 cifre CON check digit valido.
        // Il pattern context-free `\b\d{11}\b` mascherava QUALSIASI codice a 11
        // cifre (id DB, codici logistici/retail, contatori) come [VAT], rendendo
        // opachi i log di debug e perdendo dati non-PII in modo irreversibile.
        // Ora la maschera scatta solo se il check digit (algoritmo Luhn-variant
        // ufficiale della P.IVA) è valido: i codici a 11 cifre che non sono P.IVA
        // restano in chiaro.
        $result = preg_replace_callback(
            '/\b\d{11}\b/',
            fn (array $m): string => $this->isValidItalianVat($m[0]) ? '[VAT]' : $m[0],
            $result,
        ) ?? $result;

        return strtr($result, [...$barcodes, ...$references]);
    }

    private function hasIbanChecksum(string $code): bool
    {
        $code = strtoupper($code);
        if (strlen($code) < 15 || strlen($code) > 34) return false;
        $remainder = 0;
        foreach (str_split(substr($code, 4).substr($code, 0, 4)) as $character) {
            $digits = ctype_digit($character) ? $character : (string) (ord($character) - 55);
            foreach (str_split($digits) as $digit) $remainder = ($remainder * 10 + (int) $digit) % 97;
        }
        return $remainder === 1;
    }

    /**
     * Valida il check digit di una Partita IVA italiana (11 cifre).
     *
     * Algoritmo Luhn-variant ufficiale: le cifre in posizione pari (1-based)
     * raddoppiano e, se > 9, si sottrae 9; la cifra di controllo (11ª) è
     * (10 - (somma % 10)) % 10. Esempio valido: 00743110157.
     */
    private function isValidItalianVat(string $digits): bool
    {
        if (strlen($digits) !== 11 || ! ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $d = (int) $digits[$i];
            if ($i % 2 === 1) {            // posizione pari (1-based) → raddoppia
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        $check = (10 - ($sum % 10)) % 10;

        return $check === (int) $digits[10];
    }

    /**
     * Maschera ricorsivamente tutti i valori stringa in un array/JSON.
     * I valori non-stringa (int, bool, null, array annidati) passano invariati.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    public function maskArray(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        return $this->maskRecursive($data);
    }

    /**
     * Maschera il contenuto JSON di un campo (longText) ritornando la
     * stringa JSON encodata. Se il JSON non è validamente decodificabile,
     * maschera la stringa grezza (difesa in profondità).
     */
    public function maskJsonString(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return $json;
        }

        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            $masked = $this->maskRecursive($decoded);

            return (string) json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        // Fallback: maschera la stringa grezza
        return $this->maskString($json);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function maskRecursive(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $barcodeField = in_array(strtolower(str_replace(['_', '-'], '', (string) $key)),
                    ['barcode', 'ean', 'ean13', 'gtin', 'gtin13', 'idartcod'], true);
                $result[$key] = $barcodeField && preg_match('/^\d{13}$/D', $value)
                    ? substr($this->maskString('Barcode '.$value), strlen('Barcode ')) : $this->maskString($value);
            } elseif (is_array($value)) {
                $result[$key] = $this->maskRecursive($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
