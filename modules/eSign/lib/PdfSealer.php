<?php
declare(strict_types=1);

/**
 * modules/eSign/lib/PdfSealer.php — pieczęć systemowa: podpis PDF certyfikatem X.509 (PAdES, adbe.pkcs7.detached).
 *
 * Podpis dopisujemy jako aktualizację przyrostową (incremental update) na końcu pliku: nowy słownik /Sig, niewidoczne
 * pole podpisu (widget 0×0 na 1. stronie), /AcroForm w katalogu dokumentu i nowa sekcja xref z /Prev. Zawartość
 * podpisu to CMS (PKCS#7) odłączony, w DER, liczony przez openssl_cms_sign() z bajtów spoza /Contents (/ByteRange).
 * Czytniki PDF (Acrobat, pdfsig, DSS) pokazują wtedy podpis i wykrywają każdą zmianę pliku po podpisaniu.
 *
 * Obsługujemy PDF-y z klasyczną tablicą xref i nieskompresowanymi słownikami obiektów (tak pisze mPDF, którym
 * generujemy dokumenty do podpisu). Inny układ (strumienie obiektów, xref jako strumień) → wyjątek, a nie zepsuty plik.
 */
final class PdfSealer
{
    /** Miejsce na podpis CMS (bajty) — z łańcuchem certyfikatów i znacznikiem czasu mieści się z zapasem. */
    private const SIG_BYTES = 16384;

    /**
     * Podpisuje PDF. $certPem/$keyPem — PEM certyfikatu i klucza; $extraCertsPem — pośrednie CA (opcjonalnie).
     * $meta: name, reason, location, contact. Zwraca bajty podpisanego PDF.
     */
    public static function sign(string $pdf, string $certPem, string $keyPem, string $keyPass = '', array $meta = [], string $extraCertsPem = ''): string
    {
        if (!str_starts_with($pdf, '%PDF-')) throw new RuntimeException('To nie jest plik PDF.');
        if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $m)) throw new RuntimeException('PDF bez końcowego startxref.');
        $prevXref = (int)$m[1];
        if (substr($pdf, $prevXref, 4) !== 'xref') throw new RuntimeException('PDF z tablicą xref w postaci strumienia — nieobsługiwany.');

        $trailer = self::trailer($pdf);
        if (!preg_match('/\/Root\s+(\d+)\s+0\s+R/', $trailer, $mr)) throw new RuntimeException('Brak /Root w trailerze.');
        if (!preg_match('/\/Size\s+(\d+)/', $trailer, $ms)) throw new RuntimeException('Brak /Size w trailerze.');
        $rootId = (int)$mr[1];
        $size = (int)$ms[1];
        $info = preg_match('/\/Info\s+(\d+\s+0\s+R)/', $trailer, $mi) ? $mi[1] : '';
        $id = preg_match('/\/ID\s*(\[[^\]]*\])/', $trailer, $mid) ? $mid[1] : '';

        $root = self::objDict($pdf, $rootId);
        if (preg_match('/\/AcroForm\b/', $root)) throw new RuntimeException('PDF ma już formularz (AcroForm) — nieobsługiwany.');
        if (!preg_match('/\/Pages\s+(\d+)\s+0\s+R/', $root, $mp)) throw new RuntimeException('Brak /Pages w katalogu.');
        $pageId = self::firstPage($pdf, (int)$mp[1]);
        $page = self::objDict($pdf, $pageId);

        $sigId = $size; $widgetId = $size + 1; $acroId = $size + 2; $newSize = $size + 3;

        // strona 1 z widgetem podpisu w /Annots
        if (preg_match('/\/Annots\s*\[([^\]]*)\]/', $page)) {
            $page = preg_replace('/\/Annots\s*\[([^\]]*)\]/', '/Annots [$1 ' . $widgetId . ' 0 R]', $page, 1);
        } elseif (preg_match('/\/Annots\s+\d+\s+0\s+R/', $page)) {
            throw new RuntimeException('Adnotacje strony jako obiekt pośredni — nieobsługiwane.');
        } else {
            $page = self::dictAppend($page, '/Annots [' . $widgetId . ' 0 R]');
        }
        $root = self::dictAppend($root, '/AcroForm ' . $acroId . ' 0 R');

        $s = static fn(string $v): string => '(' . strtr(self::pdfText($v), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
        $when = 'D:' . gmdate('YmdHis') . "+00'00'";
        $brPh = '/ByteRange [0 ********** ********** **********]';
        $contentsPh = '<' . str_repeat('0', self::SIG_BYTES * 2) . '>';
        $sigDict = '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached ' . $brPh . ' /Contents ' . $contentsPh
            . ' /M (' . $when . ')'
            . (!empty($meta['name']) ? ' /Name ' . $s((string)$meta['name']) : '')
            . (!empty($meta['reason']) ? ' /Reason ' . $s((string)$meta['reason']) : '')
            . (!empty($meta['location']) ? ' /Location ' . $s((string)$meta['location']) : '')
            . (!empty($meta['contact']) ? ' /ContactInfo ' . $s((string)$meta['contact']) : '')
            . ' >>';

        $objs = [
            $rootId   => $root,
            $pageId   => $page,
            $sigId    => $sigDict,
            $widgetId => '<< /Type /Annot /Subtype /Widget /FT /Sig /Rect [0 0 0 0] /F 132 /T ' . $s('Pieczec systemowa') . ' /V ' . $sigId . ' 0 R /P ' . $pageId . ' 0 R >>',
            $acroId   => '<< /Fields [' . $widgetId . ' 0 R] /SigFlags 3 >>',
        ];

        $out = rtrim($pdf, "\r\n") . "\n";
        $offsets = [];
        foreach ($objs as $n => $dict) {
            $offsets[$n] = strlen($out);
            $out .= $n . " 0 obj\n" . $dict . "\nendobj\n";
        }
        ksort($offsets);
        $xrefPos = strlen($out);
        $out .= "xref\n";
        foreach ($offsets as $n => $off) {
            $out .= $n . " 1\n" . sprintf('%010d 00000 n', $off) . " \n";
        }
        $out .= "trailer\n<< /Size " . $newSize . ' /Root ' . $rootId . ' 0 R' . ($info !== '' ? ' /Info ' . $info : '')
            . ($id !== '' ? ' /ID ' . $id : '') . ' /Prev ' . $prevXref . " >>\nstartxref\n" . $xrefPos . "\n%%EOF\n";

        // ByteRange: wszystko poza <…> w /Contents
        $cPos = strpos($out, $contentsPh, $offsets[$sigId]);
        $a = $cPos;                         // początek „<”
        $b = $cPos + strlen($contentsPh);   // za „>”
        $c = strlen($out) - $b;
        $br = '/ByteRange [0 ' . $a . ' ' . $b . ' ' . $c . ']';
        $br = str_pad($br, strlen($brPh), ' ');
        if (strlen($br) !== strlen($brPh)) throw new RuntimeException('ByteRange nie mieści się w miejscu zarezerwowanym.');
        $out = substr_replace($out, $br, strpos($out, $brPh, $offsets[$sigId]), strlen($brPh));

        $cms = self::cms(substr($out, 0, $a) . substr($out, $b), $certPem, $keyPem, $keyPass, $extraCertsPem);
        $hex = bin2hex($cms);
        if (strlen($hex) > self::SIG_BYTES * 2) throw new RuntimeException('Podpis CMS za duży (' . strlen($cms) . ' B).');
        return substr_replace($out, str_pad($hex, self::SIG_BYTES * 2, '0'), $a + 1, self::SIG_BYTES * 2);
    }

    /** Podpis CMS odłączony (DER) przez OpenSSL — pliki tymczasowe, bo openssl_cms_sign() pracuje na plikach. */
    private static function cms(string $data, string $certPem, string $keyPem, string $keyPass, string $extraCertsPem): string
    {
        $tmp = sys_get_temp_dir();
        $in = tempnam($tmp, 'esg'); $outF = tempnam($tmp, 'esg'); $extra = null;
        try {
            file_put_contents($in, $data);
            if ($extraCertsPem !== '') { $extra = tempnam($tmp, 'esg'); file_put_contents($extra, $extraCertsPem); }
            $key = $keyPass !== '' ? [$keyPem, $keyPass] : $keyPem;
            $ok = $extra
                ? openssl_cms_sign($in, $outF, $certPem, $key, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, $extra)
                : openssl_cms_sign($in, $outF, $certPem, $key, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
            if (!$ok) throw new RuntimeException('OpenSSL: ' . (openssl_error_string() ?: 'podpis nieudany'));
            return (string)file_get_contents($outF);
        } finally {
            @unlink($in); @unlink($outF); if ($extra) @unlink($extra);
        }
    }

    /** Ostatni trailer pliku (słownik). */
    private static function trailer(string $pdf): string
    {
        $p = strrpos($pdf, 'trailer');
        if ($p === false) throw new RuntimeException('Brak trailera.');
        $q = strpos($pdf, 'startxref', $p);
        return substr($pdf, $p, ($q === false ? strlen($pdf) : $q) - $p);
    }

    /** Słownik obiektu „n 0 obj << … >> endobj” — ostatnia definicja w pliku (po aktualizacjach przyrostowych). */
    private static function objDict(string $pdf, int $n): string
    {
        if (!preg_match_all('/(?:^|[\r\n\s])' . $n . '\s+0\s+obj\b/', $pdf, $mm, PREG_OFFSET_CAPTURE)) throw new RuntimeException('Brak obiektu ' . $n . '.');
        $start = end($mm[0])[1] + strlen(end($mm[0])[0]);
        $end = strpos($pdf, 'endobj', $start);
        $body = trim(substr($pdf, $start, $end - $start));
        if (!str_starts_with($body, '<<') || str_contains($body, 'stream')) throw new RuntimeException('Obiekt ' . $n . ' nie jest zwykłym słownikiem.');
        return $body;
    }

    /** Pierwsza strona dokumentu (zejście po /Kids). */
    private static function firstPage(string $pdf, int $nodeId, int $depth = 0): int
    {
        if ($depth > 30) throw new RuntimeException('Zbyt głębokie drzewo stron.');
        $d = self::objDict($pdf, $nodeId);
        if (preg_match('/\/Type\s*\/Page\b(?!s)/', $d)) return $nodeId;
        if (!preg_match('/\/Kids\s*\[\s*(\d+)\s+0\s+R/', $d, $m)) throw new RuntimeException('Brak /Kids w drzewie stron.');
        return self::firstPage($pdf, (int)$m[1], $depth + 1);
    }

    /** Dopisuje wpis przed zamykającym „>>” słownika najwyższego poziomu. */
    private static function dictAppend(string $dict, string $entry): string
    {
        $p = strrpos($dict, '>>');
        return rtrim(substr($dict, 0, $p)) . ' ' . $entry . ' >>';
    }

    /** Tekst do łańcucha PDF: polskie znaki → ASCII (pola /Name, /Reason pokazują czytniki; bez UTF-16 dla prostoty). */
    private static function pdfText(string $v): string
    {
        $t = strtr($v, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
                        'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N', 'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z',
                        '„' => '"', '”' => '"', '–' => '-', '—' => '-']);
        return preg_replace('/[^\x20-\x7E]/', '', $t) ?? '';
    }
}
