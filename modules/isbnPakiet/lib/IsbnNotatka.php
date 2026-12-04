<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnNotatka.php — krótka notatka do akt po zakończeniu sprawy ISBN (status „Zakończone” albo „odrzucony”),
 * do wydruku i dołączenia do wersji papierowej (podpisanych oryginałów). Jedna strona A4, mPDF, układ jak UPZ:
 *   numery (EZD, Rejestr, KRO, znak pakietu), wnioskodawca i publikacja, wynik (nadane ISBN albo powód odrzucenia),
 *   przebieg (historia statusów), podpis sporządzającego, miejsce na decyzję i podpis osoby podejmującej decyzję. Stopka z kodem rejestru dokumentów (doc_prints, kind isbn_notatka).
 * Generowana na żądanie: GET /isbn/rejestr/{id}/notatka (rola admin); nic nie zapisuje poza wpisem w rejestrze wydruków.
 */
require_once __DIR__ . '/IsbnCase.php';

final class IsbnNotatka
{
    /** Statusy, po których notatka jest dostępna. */
    public const FINAL = ['zakonczone', 'dokumentacja', 'odrzucony'];

    /** Statusy, po których karta wniosku przypomina o wydruku (zakończenie sprawy). */
    public const REMIND = ['zakonczone', 'odrzucony'];

    public static function available(array $w): bool { return in_array((string)$w['status'], self::FINAL, true); }

    /** Wysyła PDF notatki do przeglądarki (inline, do druku). */
    public static function send(array $w): ?string
    {
        if (!self::available($w)) { http_response_code(409); return 'Notatkę można wydrukować dopiero po zakończeniu sprawy.'; }
        $pdf = self::pdf($w);
        if ($pdf === null) { http_response_code(500); return 'Nie udało się przygotować notatki.'; }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: inline; filename="Notatka_' . str_replace('/', '_', (string)$w['nr']) . '.pdf"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        echo $pdf;
        return null;
    }

    private static function pdf(array $w): ?string
    {
        try {
            require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
            $tmp = UPLOAD_DIR . 'mpdf_tmp';
            if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
            $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 16, 'margin_bottom' => 22,
                                 'margin_footer' => 6, 'default_font' => 'dejavusans', 'tempDir' => $tmp]);
            $m->SetTitle('Notatka do akt — wniosek ' . $w['nr']);
            $m->SetCreator('SZO — Rejestr wniosków ISBN');
            require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
            MpdfCodesFooter::apply($m, DocRegistry::printCodes('isbn_notatka', (string)$w['nr'], 'Notatka do akt wniosku ' . $w['nr'],
                '/isbn/rejestr/' . (int)$w['id']), 'Notatka · ' . $w['nr']);
            $m->WriteHTML(self::css(), \Mpdf\HTMLParserMode::HEADER_CSS);
            $m->WriteHTML(self::html($w), \Mpdf\HTMLParserMode::HTML_BODY);
            return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        } catch (\Throwable $e) {
            error_log('[isbn] notatka PDF: ' . $e->getMessage());
            return null;
        }
    }

    public static function html(array $w): string
    {
        $d = fn($v) => $v ? date('d.m.Y', (int)strtotime((string)$v)) : '—';
        $hist = IsbnCase::history((int)$w['id']);
        $last = $hist ? end($hist) : null;
        $closedAt = $last['created_at'] ?? $w['updated_at'] ?? null;
        $closedBy = (string)($last['user_name'] ?? '');
        $msgs = count(IsbnCase::messages((int)$w['id']));
        $ok = (string)$w['status'] !== 'odrzucony';
        $org = function_exists('org_setting') ? (org_setting('org_name') ?: 'Fundacja Edukacji Empatii Rozwoju „FEER”') : 'Fundacja Edukacji Empatii Rozwoju „FEER”';
        $row = fn(string $l, string $v, bool $mono = false) => '<tr><th>' . h($l) . '</th><td' . ($mono ? ' class="mono"' : '') . '>' . ($v !== '' ? $v : '—') . '</td></tr>';

        $h = '<div class="org">' . h($org) . '</div>'
           . '<table class="hd"><tr><td><div class="h1">NOTATKA DO AKT SPRAWY</div>'
           . '<div class="h2">wniosek o wsparcie działalności wydawniczej (ISBN) · zakończenie sprawy</div></td>'
           . '<td class="date">' . h($d($closedAt)) . '</td></tr></table>';

        $h .= '<table class="kv">'
            . $row('Znak sprawy EZD', h((string)($w['ezd_znak'] ?: '—')), true)
            . $row('Nr w Rejestrze', h((string)$w['nr']), true)
            . $row('Nr KRO', h((string)$w['kro']), true)
            . $row('Znak pakietu', h((string)($w['znak_pakietu'] ?: '—')), true)
            . $row('Wnioskodawca', h((string)$w['autor']) . ($w['email'] !== '' ? ' <span class="muted">(' . h((string)$w['email']) . ')</span>' : ''))
            . $row('Publikacja', $w['tytul'] !== '' ? '„' . h((string)$w['tytul']) . '”' : '')
            . $row('Złożono', h($d($w['created_at'])))
            . '</table>';

        $h .= '<div class="sec">Wynik</div>';
        if ($ok) {
            $isbn = trim((string)$w['isbn_numery']);
            $h .= '<p>Sprawę zakończono. Biblioteka Narodowa nadała numery ISBN'
                . ($isbn !== '' ? ':</p><div class="isbn">' . nl2br(h($isbn)) . '</div>' : '.</p>');
        } else {
            $why = '';
            foreach (array_reverse($hist) as $x) if ($x['status'] === 'odrzucony') { $why = trim((string)$x['uwaga']); break; }
            $h .= '<p>Weryfikacja negatywna, wniosek odrzucony.' . ($why !== '' ? ' Powód przekazany wnioskodawcy:</p><div class="why">' . nl2br(h($why)) . '</div>' : '</p>');
        }

        $h .= '<div class="sec">Przebieg</div><table class="hi">';
        foreach ($hist as $x) {
            $h .= '<tr><td class="hd-d">' . h($d($x['created_at'])) . '</td><td>' . h(IsbnCase::label((string)$x['status']))
                . ($x['user_name'] ? ' <span class="muted">(' . h((string)$x['user_name']) . ')</span>' : '') . '</td></tr>';
        }
        $h .= '</table><p class="muted small">Wiadomości w wątku wniosku: ' . $msgs . '. Pełna historia i korespondencja: Rejestr wniosków ISBN w SZO'
            . ($w['ezd_znak'] ? ' oraz sprawa ' . h((string)$w['ezd_znak']) . ' w EZD' : '') . '.</p>';

        $h .= '<table class="sig"><tr><td>Sporządził(a): ' . h($closedBy !== '' ? $closedBy : (string)(function_exists('current_user') ? (current_user()['name'] ?? '') : '')) . '</td>'
            . '<td class="line">data i podpis</td></tr></table>';

        // decyzja: wypełnia odręcznie osoba podejmująca decyzję
        $h .= '<div class="sec">Decyzja</div><div class="dec">'
            . str_repeat('<div class="wl">&nbsp;</div>', 5) . '</div>'
            . '<table class="sig dsig"><tr><td class="line">imię i nazwisko osoby podejmującej decyzję</td><td class="gap"></td>'
            . '<td class="line sm">data</td><td class="gap"></td><td class="line">podpis</td></tr></table>';
        return $h;
    }

    private static function css(): string
    {
        return 'body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10pt;color:#111;line-height:1.4}table{border-collapse:collapse;width:100%}'
            . '.org{font-size:8.5pt;color:#444;margin-bottom:8pt}'
            . '.hd td{border-bottom:1.4pt solid #111;padding:0 0 5pt;vertical-align:bottom}.h1{font-size:14pt;font-weight:bold;letter-spacing:.4pt}'
            . '.h2{font-size:8.5pt;color:#444;margin-top:2pt}.date{text-align:right;width:25%;font-size:10pt}'
            . '.kv{margin-top:10pt}.kv th{width:30%;text-align:left;font-weight:normal;color:#444;font-size:8.5pt;padding:3pt 6pt 3pt 0;vertical-align:top;border-bottom:.4pt solid #bbb}'
            . '.kv td{padding:3pt 0;border-bottom:.4pt solid #bbb;font-weight:bold}.mono{font-family:"DejaVu Sans Mono",monospace;font-size:9.5pt}'
            . '.sec{font-weight:bold;font-size:9pt;letter-spacing:.5pt;text-transform:uppercase;margin-top:14pt;border-bottom:.8pt solid #111;padding-bottom:2pt}'
            . '.isbn{font-family:"DejaVu Sans Mono",monospace;font-size:11pt;font-weight:bold;border:1pt solid #111;padding:5pt 8pt}'
            . '.why{border-left:2.5pt solid #111;padding:2pt 8pt;font-size:9.5pt}'
            . '.hi td{padding:2pt 0;font-size:9pt;vertical-align:top}.hd-d{width:22%;color:#444}'
            . '.muted{color:#555;font-weight:normal}.small{font-size:8pt;margin-top:6pt}'
            . '.sig{margin-top:26pt}.dsig{margin-top:30pt}.sig .gap{width:4%}.sig .sm{width:18%}.dec{margin-top:4pt}.wl{border-bottom:.6pt dotted #777;height:20pt}.sig td{font-size:9pt;vertical-align:bottom}.sig .line{width:36%;border-top:.6pt dotted #111;text-align:center;font-size:7.5pt;color:#555;padding-top:2pt}';
    }
}
