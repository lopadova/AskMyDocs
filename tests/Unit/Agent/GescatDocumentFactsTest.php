<?php

namespace Tests\Unit\Agent;

use App\Agent\Grounding\GescatDocumentFacts;
use PHPUnit\Framework\TestCase;

final class GescatDocumentFactsTest extends TestCase
{
    public function test_exact_report_row_preserves_credit_note_and_amount_columns(): void
    {
        $header = 'Pcode Causale Ordine Data ordine Nome cliente Pagamento Nota credito Rimborso Totale NC Totale NC euro Rientrati Tot. Reso Id NC prog Art Id Barcode';
        $row = 'RU123 Altro U456 02/10/2026 Example Customer Stripe - Fastcheckout 74756/UC SI € 185,00 € 190,00 1 123 74756/UC';
        $other = 'RU124 Scelta taglia errata U457 03/10/2026 Example Other Stripe 74757/UC NO € 300,00 € 300,00 0 124';
        $question = 'Incrocia l’email Resi giornalieri confermati per RU123, ordine U456. Indica causale, nota di credito, importo e rimborso.';
        $facts = new GescatDocumentFacts;
        $finding = $facts->find($question, 'Report', "$header $other $row");
        $this->assertStringContainsString('nota di credito 74756/UC, rimborso indicato SI, totale NC € 185,00, totale NC in euro € 190,00', $finding['text']);
        $this->assertStringNotContainsString('Example', $finding['text']);
        $this->assertNull($facts->find(str_replace('U456', 'U457', $question), 'Report', "$header $row $other"));
        $this->assertNull($facts->find($question, 'Report', $row));
    }

    public function test_report_comparison_uses_the_two_exact_verified_records(): void
    {
        $header = 'Pcode Causale Ordine Data ordine Nome cliente Pagamento Nota credito Rimborso Totale NC Totale NC euro Rientrati';
        $row = 'RU123 Altro U456 02/10/2026 Example Customer Stripe 74756/UC SI € 185,00 € 185,00 1';
        $question = 'Confronta Resi giornalieri confermati RU123 ordine U456.';
        $facts = new GescatDocumentFacts;
        $report = $facts->find($question, 'Report', "$header $row", includeReportFields: true)['report_fields'];
        $claims = [
            ['verification' => 'literal_record_fields', 'record_fields' => ['reso_codice' => 'RU123', 'reso_descr' => 'Altro', 'reso_prezzotot' => '185.00', 'valuta_codice' => 'EUR']],
            ['verification' => 'literal_record_fields', 'record_fields' => ['ord_codiceweb' => 'U456', 'ord_totale_finale' => 370, 'valute_codice' => 'EUR']],
        ];
        $this->assertSame('Tra report e reso attuale coincidono: causale, valuta, importo del reso. Il totale dell’ordine è distinto da quello del reso.', $facts->compareReport($report, $claims));
        $claims[0]['record_fields']['reso_descr'] = 'Prodotto fallato';
        $this->assertStringContainsString('Emergono differenze per: causale.', $facts->compareReport($report, $claims));
        $claims[1]['record_fields']['ord_codiceweb'] = 'U457';
        $this->assertNull($facts->compareReport($report, $claims));
    }

    public function test_report_distinguishes_original_currency_and_euro_equivalent(): void
    {
        $header = 'Pcode Causale Ordine Data ordine Nome cliente Pagamento Nota credito Rimborso Totale NC Totale NC euro Rientrati';
        $row = 'RU123 Prodotto fallato U456 02/10/2026 Example Customer Stripe 74756/UC SI $ 275.00 € 237,31 1';
        $finding = (new GescatDocumentFacts)->find('Resi giornalieri confermati RU123 ordine U456', 'Report', "$header $row");
        $this->assertStringContainsString('totale NC $ 275.00, totale NC in euro € 237,31', $finding['text']);
    }

    public function test_return_reason_decodes_presentation_entities_without_rendering_markup(): void
    {
        $this->assertSame('Prestazioni o qualità non soddisfacenti',
            GescatDocumentFacts::displayReason('Prestazioni o qualit&amp;agrave; non soddisfacenti'));
        $this->assertSame('&lt;tag&gt;', GescatDocumentFacts::displayReason('&lt;tag&gt;'));
    }

    public function test_payment_receipt_order_link_requires_one_matching_receipt_header(): void
    {
        $facts = new GescatDocumentFacts;
        $source = 'Receipt from Merchant \[#1234-5678\] Amount paid €210.00 Date paid yesterday'.str_repeat(' ', 800).'Ord U456 €210.00';
        $question = 'Come si collega la ricevuta 1234-5678 a U456?';
        $finding = $facts->receiptOrderLink($question, $source);
        $this->assertSame('Ord U456', $finding['quote']);
        $this->assertStringContainsString('1234-5678', $finding['text']);
        $this->assertNull($facts->receiptOrderLink($question, $source.' Receipt from Merchant [#9999-9999]'));
        $this->assertNull($facts->receiptOrderLink(str_replace('U456', 'U457', $question), $source));
    }

    public function test_exact_administrative_link_attests_reference_only(): void
    {
        $facts = new GescatDocumentFacts;
        $link = '[Ordine: U456](https://example.test/admin/documenti_testa/edit/9001)';
        $finding = $facts->find('Cosa attesta l’email ORDINE CANADA per U456?', 'ORDINE CANADA', $link);
        $this->assertSame($link, $finding['quote']);
        $this->assertStringContainsString('U456 (ID 9001)', $finding['text']);
        $this->assertNull($facts->find('Cosa attesta l’email ORDINE CANADA per U457?', 'ORDINE CANADA', $link));
    }
}
