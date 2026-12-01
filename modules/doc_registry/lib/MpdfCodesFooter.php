<?php
declare(strict_types=1);

/**
 * modules/doc_registry/lib/MpdfCodesFooter.php — stopka PDF (mPDF) z kodami rejestru dokumentów: QR (weryfikacja online),
 * Code128, kod i numer dokumentu, opis i numer strony. Wspólna dla dokumentów generowanych w mPDF (generator, podpis w SZO,
 * kreator umowy szkoleniowej, zestawienia). mPDF nie zna flexa, więc układ jest tabelą (renderFooterHtml() z DocRegistry
 * jest pisany pod przeglądarkę).
 *
 * Kody: DocRegistry::footerCodes($typ, $id) dla dokumentów z rejestru albo DocRegistry::printCodes($rodzaj, $ref, $tytuł)
 * dla pozostałych wydruków. Brak kodów (błąd rejestru) → sama stopka z opisem i numerem strony; PDF powstaje zawsze.
 * Strona z treścią powinna mieć margin_bottom ≥ 22 mm i margin_footer ok. 6 mm.
 */
require_once __DIR__ . '/DocRegistry.php';

final class MpdfCodesFooter
{
    public static function html(?array $codes, string $label): string
    {
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $img = static fn(?string $png, string $style) => $png ? '<img src="data:image/png;base64,' . base64_encode($png) . '" style="' . $style . '">' : '';
        $mid = $e($label);
        $left = '';
        if ($codes) {
            $left = $img($codes['qr'] ?? null, 'height:11mm;width:11mm');
            $mid = $img($codes['bar'] ?? null, 'height:5mm;width:40mm') . '<br><span style="font-family:dejavusansmono">' . $e($codes['code']) . '</span>'
                 . (($codes['doc_number'] ?? '') !== '' ? ' · ' . $e($codes['doc_number']) : '') . ($label !== '' ? ' · ' . $e($label) : '');
        }
        return '<table width="100%" style="font-family:dejavusans;font-size:6.5pt;color:#555;border-top:0.2mm solid #bbb"><tr>'
             . ($left !== '' ? '<td width="13mm" style="padding-top:1mm">' . $left . '</td>' : '')
             . '<td style="padding-top:1mm">' . $mid . '</td><td align="right" width="20mm" style="padding-top:1mm">{PAGENO}/{nbpg}</td></tr></table>';
    }

    public static function apply(\Mpdf\Mpdf $m, ?array $codes, string $label): void
    {
        $m->SetHTMLFooter(self::html($codes, $label));
    }
}
