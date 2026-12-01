<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnUpz.php — UPZ (potwierdzenie złożenia) wniosku o wsparcie działalności wydawniczej (ISBN).
 * Układ jak UPZ wniosków z Panelu współpracownika (application_documents: kod w ramce, sekcje A–D, numerowane pola):
 *   A. numery (Rejestr ISBNWn, KRO, EZD) i data złożenia,  B. wnioskodawca,  C. odbiorca i EZD (RPW, JRWA, rejestr),
 *   D. złożone pliki z sumą SHA-256 każdego + suma kontrolna całego zgłoszenia.
 * Plik: uploads/isbn_upz/UPZ_{nr}.pdf (kolumna isbn_wnioski.upz_file); kopia jako załącznik sprawy EZD.
 * Stopka z kodem rejestru dokumentów (kod kreskowy + QR weryfikacji), jak w całym systemie.
 */
require_once __DIR__ . '/IsbnCase.php';

final class IsbnUpz
{
    /**
     * Wystawia UPZ dla wpisu rejestru. $att = załączniki z mail_queue_save_attachment (ścieżki względem UPLOAD_DIR),
     * $rpw = wynik IsbnRpw::register (może być null), $acc = konto SZO albo null. Zwraca ścieżkę względną albo null.
     */
    public static function issue(int $id, array $att, ?array $rpw, ?array $acc): ?string
    {
        try {
            IsbnCase::migrate();
            $w = IsbnCase::get($id);
            if (!$w) return null;
            $files = [];
            foreach ($att as $a) {
                $p = UPLOAD_DIR . $a['path'];
                $files[] = ['name' => (string)$a['name'], 'size' => is_file($p) ? (int)filesize($p) : (int)($a['size'] ?? 0), 'sha' => is_file($p) ? hash_file('sha256', $p) : ''];
            }
            $total = hash('sha256', json_encode(['nr' => $w['nr'], 'kro' => $w['kro'], 'ezd' => $w['ezd_znak'], 'created' => $w['created_at'],
                'files' => array_column($files, 'sha')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $pdf = self::pdf($w, $files, $total, $rpw, $acc);
            if ($pdf === null) return null;
            $rel = 'isbn_upz/UPZ_' . str_replace('/', '_', (string)$w['nr']) . '.pdf';
            if (!is_dir(UPLOAD_DIR . 'isbn_upz')) @mkdir(UPLOAD_DIR . 'isbn_upz', 0750, true);
            if (@file_put_contents(UPLOAD_DIR . $rel, $pdf) === false) return null;
            db()->prepare("UPDATE isbn_wnioski SET upz_file = ?, upz_sha = ? WHERE id = ?")->execute([$rel, $total, $id]);
            self::toEzd($w, $rel, $pdf);
            return $rel;
        } catch (\Throwable $e) {
            error_log('[isbn] UPZ: ' . $e->getMessage());
            return null;
        }
    }

    /** Załącznik w sprawie EZD (do pisma utworzonego z przesyłki RPW). */
    private static function toEzd(array $w, string $rel, string $pdf): void
    {
        if (empty($w['ezd_sprawa_id'])) return;
        try {
            require_once dirname(__DIR__, 3) . '/includes/ezd.php';
            $sid = (int)$w['ezd_sprawa_id'];
            $pismo = !empty($w['ezd_rpw_id']) ? (int)(db_one("SELECT pismo_id FROM ezd_rpw WHERE id = ?", [(int)$w['ezd_rpw_id']])['pismo_id'] ?? 0) : 0;
            $dir = UPLOAD_DIR . EZD_UPLOAD_SUBDIR . $sid . '/';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
            if (@file_put_contents($dir . $stored, $pdf) === false) return;
            $uid = (int)(db_one("SELECT created_by FROM ezd_sprawy WHERE id = ?", [$sid])['created_by'] ?? 0) ?: null;
            db()->prepare("INSERT INTO ezd_zalaczniki (sprawa_id,pismo_id,filename,original_name,mime_type,file_size,uploaded_by) VALUES (?,?,?,?,?,?,?)")
                ->execute([$sid, $pismo ?: null, $stored, basename($rel), 'application/pdf', strlen($pdf), $uid]);
            $zid = (int)db()->lastInsertId();
            try { require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php'; DocRegistry::assign('ezd_zalacznik', $zid); } catch (\Throwable $e) {}
            if (function_exists('ezd_store_push')) { try { ezd_store_push($zid); } catch (\Throwable $e) {} }
            ezd_log(null, $sid, $pismo ?: null, null, (int)$uid, 'isbn_upz', 'Wystawiono UPZ wniosku ' . $w['nr']);
        } catch (\Throwable $e) { error_log('[isbn] UPZ do EZD: ' . $e->getMessage()); }
    }

    private static function pdf(array $w, array $files, string $total, ?array $rpw, ?array $acc): ?string
    {
        try {
            require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
            $tmp = UPLOAD_DIR . 'mpdf_tmp';
            if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
            $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 14, 'margin_bottom' => 22,
                                 'margin_footer' => 6, 'default_font' => 'dejavusans', 'tempDir' => $tmp]);
            $m->SetTitle('UPZ — potwierdzenie złożenia wniosku ' . $w['nr']);
            $m->SetCreator('SZO — Rejestr wniosków ISBN');
            require_once dirname(__DIR__, 2) . '/doc_registry/lib/MpdfCodesFooter.php';
            MpdfCodesFooter::apply($m, DocRegistry::printCodes('isbn_upz', (string)$w['nr'], 'UPZ wniosku ' . $w['nr']), 'UPZ · ' . $w['nr']);
            $m->WriteHTML(self::css(), \Mpdf\HTMLParserMode::HEADER_CSS);
            $m->WriteHTML(self::html($w, $files, $total, $rpw, $acc), \Mpdf\HTMLParserMode::HTML_BODY);
            return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        } catch (\Throwable $e) {
            error_log('[isbn] UPZ PDF: ' . $e->getMessage());
            return null;
        }
    }

    public static function html(array $w, array $files, string $total, ?array $rpw, ?array $acc): string
    {
        $n = 0;
        $cell = function (string $label, string $value, int $span = 1, bool $mono = false) use (&$n) {
            $n++;
            return '<td class="rc-c" colspan="' . $span . '"><div class="rc-l">' . $n . '. ' . h($label) . '</div>'
                 . '<div class="rc-v' . ($mono ? ' rc-mono' : '') . '">' . ($value !== '' ? h($value) : '&nbsp;') . '</div></td>';
        };
        $org = function_exists('org_setting') ? (org_setting('org_name') ?: 'Fundacja Edukacji Empatii Rozwoju „FEER”') : 'Fundacja Edukacji Empatii Rozwoju „FEER”';
        $j = $rpw['jrwa'] ?? null;
        $pretty = fn(string $h) => trim(chunk_split(strtoupper($h), 8, ' '));
        $h = '<table class="rc-top"><tr><td class="rc-code"><div class="rc-code-k">UPZ</div><div class="rc-code-s">potwierdzenie<br>złożenia</div></td>'
           . '<td class="rc-head"><div class="rc-h1">POTWIERDZENIE ZŁOŻENIA WNIOSKU O WSPARCIE DZIAŁALNOŚCI WYDAWNICZEJ</div>'
           . '<div class="rc-h2">pakiet dokumentów w sprawie nadania numeru ISBN · Rejestr wniosków ' . h((string)$w['rok']) . '</div></td>'
           . '<td class="rc-stamp"><div class="rc-l">Status</div><div class="rc-ok">PRZYJĘTO</div></td></tr></table>';

        $h .= '<div class="rc-sec">A. NUMERY ZGŁOSZENIA</div><table class="rc-t"><tr>'
            . $cell('Numer w Rejestrze wniosków', (string)$w['nr'], 1, true) . $cell('Numer KRO', (string)$w['kro'], 1, true)
            . $cell('Numer sprawy w EZD', (string)($w['ezd_znak'] ?: 'oczekuje na rejestrację'), 1, true) . '</tr><tr>'
            . $cell('Data i godzina złożenia', date('d.m.Y, H:i:s', (int)strtotime((string)$w['created_at'])))
            . $cell('Znak pakietu (PDF do podpisu)', (string)($w['znak_pakietu'] ?: '—'), 1, true)
            . $cell('Tytuł publikacji', (string)($w['tytul'] ?: '—')) . '</tr></table>';

        $h .= '<div class="rc-sec">B. DANE WNIOSKODAWCY</div><table class="rc-t"><tr>'
            . $cell('Imię i nazwisko', (string)$w['autor'], 2) . $cell('Adres e-mail', (string)$w['email']) . '</tr><tr>'
            . $cell('Konto w SZO', $acc ? (string)($acc['email'] ?? '') . ' (#' . (int)$acc['id'] . ')' : 'bez logowania', 2)
            . $cell('Adres IP przy złożeniu', substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64)) . '</tr></table>';

        $h .= '<div class="rc-sec">C. DANE ODBIORCY</div><table class="rc-t"><tr>'
            . $cell('Nazwa odbiorcy', $org, 2) . $cell('Numer w rejestrze przesyłek (RPW)', (string)($rpw['label'] ?? 'oczekuje na rejestrację'), 1, true) . '</tr><tr>'
            . $cell('Klasa JRWA', $j ? $j['symbol'] . ' — ' . $j['title'] . ' (kat. ' . $j['kat'] . ')' : '—', 2)
            . $cell('Sposób złożenia', 'elektronicznie — skan podpisanych dokumentów przez kreator /isbn') . '</tr><tr>'
            . $cell('Rejestr', $j && $j['teczka'] !== '' ? $j['teczka'] : 'Rejestr wniosków o wsparcie działalności wydawniczej ' . $w['rok'], 3) . '</tr></table>';

        $h .= '<div class="rc-sec">D. ZŁOŻONE PLIKI I SUMY KONTROLNE (SHA-256)</div><table class="rc-t">';
        foreach ($files as $i => $f) {
            $h .= '<tr>' . $cell('Plik ' . ($i + 1), $f['name'] . ' (' . number_format($f['size'] / 1024, 0, ',', ' ') . ' KB)')
                . $cell('Suma kontrolna pliku', $f['sha'] !== '' ? $pretty($f['sha']) : '—', 2, true) . '</tr>';
        }
        $h .= '<tr>' . $cell('Algorytm', 'SHA-256') . $cell('Suma kontrolna zgłoszenia (numery, data, pliki)', $pretty($total), 2, true) . '</tr></table>';

        $h .= '<p class="rc-note">Potwierdzenie wygenerowane automatycznie przez System Wspomagania Zarządzania Organizacją (SZO). Potwierdza wpływ wniosku '
            . 'o podanych numerach i złożonych plikach o wskazanych sumach kontrolnych. Skan nie zastępuje oryginałów: podpisane dokumenty należy przesłać pocztą na adres '
            . h(implode(', ', IsbnController::POST_ADDRESS)) . '. Status wniosku i wiadomości od Fundacji są pod prywatnym linkiem z e-maila.</p>';
        return $h;
    }

    /** Styl jak UPZ wniosków (application_documents::appDocsReceiptCss). */
    private static function css(): string
    {
        return 'body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:9pt;color:#111}table{border-collapse:collapse;width:100%}'
            . '.rc-top td{border:1.2pt solid #111;vertical-align:middle;padding:5pt 7pt}'
            . '.rc-code{width:22%;text-align:center;background:#111;color:#fff}.rc-code-k{font-size:20pt;font-weight:bold;letter-spacing:2pt}.rc-code-s{font-size:7pt;text-transform:uppercase;letter-spacing:.6pt}'
            . '.rc-h1{font-size:11pt;font-weight:bold;letter-spacing:.3pt}.rc-h2{font-size:8pt;color:#444;margin-top:2pt}'
            . '.rc-stamp{width:18%;text-align:center}.rc-ok{font-size:11pt;font-weight:bold;color:#007a00;margin-top:2pt}'
            . '.rc-sec{background:#d9d9d9;border:1.2pt solid #111;border-top:0;font-weight:bold;font-size:8.5pt;padding:3pt 7pt;letter-spacing:.4pt;margin-top:8pt}'
            . '.rc-t{margin-top:0}.rc-c{border:1pt solid #111;border-top:0;vertical-align:top;padding:2pt 5pt 4pt;background:#fff}'
            . '.rc-l{font-size:6.8pt;color:#333}.rc-v{font-size:10pt;font-weight:bold;min-height:12pt;margin-top:2pt;word-wrap:break-word}'
            . '.rc-mono{font-family:"DejaVu Sans Mono",monospace;font-size:8.5pt}.rc-note{font-size:7.5pt;color:#444;margin-top:12pt;line-height:1.45}';
    }

    /** Ścieżka pliku UPZ wpisu (pełna) albo null. */
    public static function path(array $w): ?string
    {
        $rel = (string)($w['upz_file'] ?? '');
        if ($rel === '' || str_contains($rel, '..')) return null;
        $p = UPLOAD_DIR . $rel;
        return is_file($p) ? $p : null;
    }

    /** Wysyła plik UPZ do przeglądarki. */
    public static function send(array $w): ?string
    {
        $p = self::path($w);
        if (!$p) { http_response_code(404); return 'Potwierdzenie (UPZ) nie jest jeszcze gotowe.'; }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($p));
        header('Content-Disposition: inline; filename="' . basename($p) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        readfile($p);
        return null;
    }
}
