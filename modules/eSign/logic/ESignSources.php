<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignSources.php — skąd bierze się PDF do podpisu: dokument z generatora (wzór + wartości pól)
 * albo plik wgrany przez użytkownika. Kreator umów (modules/contractWizard) korzysta z genDocPdf().
 */
final class ESignSources
{
    /** PDF dokumentu generatora (ten sam układ co „Do druku”). @return array{pdf:string, title:string, doc:array} */
    public static function genDocPdf(int $docId): array
    {
        require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        DocGenStore::migrate();
        $doc = DocGenStore::document($docId);
        if (!$doc) throw new RuntimeException('Nie ma takiego dokumentu w generatorze.');
        if ($doc['status'] === 'anulowany') throw new RuntimeException('Dokument jest anulowany.');
        $tpl = DocGenStore::template((int)$doc['template_id']);
        if (!$tpl) throw new RuntimeException('Wzór tego dokumentu został usunięty.');
        $built = DocGenStore::build($tpl, $doc['values']);
        $title = (string)($doc['title'] ?: $built['title']);
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavuserif', 'tempDir' => $tmp,
                             'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 18, 'margin_bottom' => 24, 'margin_footer' => 6]);
        $m->SetTitle($title);
        require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';   // kody rejestru dokumentu generatora (te same co w DOCX i druku)
        MpdfCodesFooter::apply($m, DocPurpose::with('ezd', fn() => DocRegistry::footerCodes('gen_doc', $docId)), $title);   // dokument do podpisu — zawsze z kodami
        // bez ramki „kartki” z podglądu ekranowego; mPDF nie zna flexa — ustępy numerowane jako wcięcie wiszące
        $css = preg_replace('/\.dg-page\{[^}]*\}/', '.dg-page{}', DocGenEngine::css())
             . '.dg-mp{margin:0 0 6pt 20pt;text-indent:-20pt;text-align:justify}.dg-mps{margin:0 0 6pt 42pt;text-indent:-20pt;text-align:justify}';
        $body = preg_replace_callback('#<p class="dg-num( dg-sub)?"><span>(.*?)</span><span>(.*?)</span></p>#s',
            fn($x) => '<p class="' . ($x[1] !== '' ? 'dg-mps' : 'dg-mp') . '">' . $x[2] . str_repeat('&nbsp;', 2) . $x[3] . '</p>', DocGenEngine::bodyHtml($built['blocks']));
        // podpisy: mPDF gubi pustą linię .dg-line z marginesem — w PDF miejsce na podpis, linia (krawędź komórki), pod nią opis; odstęp przed dalszym tekstem
        $body = preg_replace('#(<table class="dg-signs">.*?</table>)#s', '$1<div style="height:8mm">&nbsp;</div>', $body);   // przed zmianą komórek (potem są w niej tabele zagnieżdżone)
        $body = str_replace('<table class="dg-signs">', '<table class="dg-signs" style="width:100%;border-collapse:collapse;margin-top:6mm;page-break-inside:avoid">', $body);
        $body = preg_replace_callback('#<td><div class="dg-sl">(.*?)</div><div class="dg-line"></div>(.*?)</td>#s',
            fn($x) => '<td style="vertical-align:top;padding:0 5mm"><table width="100%" style="border-collapse:collapse"><tr><td style="height:18mm;border-bottom:0.3mm solid #000">&nbsp;</td></tr></table>'
                . '<div style="font-size:9pt;text-align:center;padding-top:1mm">' . $x[1] . '</div>' . str_replace('class="dg-sc"', 'style="font-size:8.5pt;text-align:center;color:#333"', $x[2]) . '</td>', $body);
        // krój szeryfowy DejaVu nie ma znaków pól wyboru — ☐/☒ z DejaVu Sans
        $body = str_replace(['☐', '☒'], ['<span style="font-family:dejavusans">☐</span>', '<span style="font-family:dejavusans">☒</span>'], $body);
        $m->WriteHTML('<style>' . $css . '</style><div class="dg-page">' . $body . '</div>');
        return ['pdf' => $m->Output('', \Mpdf\Output\Destination::STRING_RETURN), 'title' => $title, 'doc' => $doc];
    }

    /** Wgrany PDF z $_FILES[$field]. @return array{pdf:string, name:string} */
    public static function uploadedPdf(string $field): array
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Wybierz plik PDF do podpisu.');
        if ((int)$f['size'] > 20 * 1024 * 1024) throw new InvalidArgumentException('Plik jest za duży (maks. 20 MB).');
        $bytes = (string)file_get_contents($f['tmp_name']);
        if (!str_starts_with($bytes, '%PDF-')) throw new InvalidArgumentException('To nie jest plik PDF.');
        return ['pdf' => $bytes, 'name' => basename((string)$f['name'])];
    }
}
