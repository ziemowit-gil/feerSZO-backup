<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnRpw.php — rejestracja wysłanego skanu pakietu ISBN w EZD jako przesyłki wpływającej (RPW),
 * na wzór wniosków z Panelu współpracownika (appDocsAfterSubmit). Wszystkie wgrane pliki (PDF, JPG, PNG) składamy
 * w jeden PDF = skan przesyłki. Znak z PDF (kod rejestru dokumentów spod kodu kreskowego) → znak_obcy.
 * Zarejestrował(a): konto odbiorcy IsbnController::TO (kreator jest publiczny, bez zalogowanego użytkownika).
 * Potem przesyłka idzie do NOWEJ sprawy w segregatorze „Rejestr wniosków o wsparcie działalności wydawniczej {rok}”
 * z klasy JRWA 32.NNN „Wsparcie działalności wydawniczej — wnioski o ISBN” (klasa i segregator zakładane same, gdy ich brak;
 * migracja 2026-12_ezd_jrwa_isbn) — składający dostaje znak sprawy, np. 32.005.1.2026.
 * Błąd EZD nie blokuje wysyłki e-maila — trafia do logu.
 */
final class IsbnRpw
{
    /** @param array $att [['path' => względem UPLOAD_DIR, 'name', 'mime', 'size'], …] @return array|null ['id','rpw_nr','rok','label','znak','sprawa_id'] */
    public static function register(string $name, string $email, string $title, string $znak, string $note, array $att, ?array $account = null): ?array
    {
        if (!function_exists('module_enabled') || !module_enabled('ezd_enabled')) return null;
        try {
            require_once dirname(__DIR__, 3) . '/includes/ezd.php';
            $uid = (int)(db_one("SELECT id FROM users WHERE lower(email) = lower(?) AND is_active = 1", [IsbnController::TO])['id']
                ?? db_one("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1")['id'] ?? 0);
            $rpw = ezd_rpw_create([
                'data_wplywu' => date('Y-m-d'),
                'typ'         => 'inne',
                'nadawca'     => $name . ' <' . $email . '>',
                'znak_obcy'   => $znak,
                'opis'        => 'Pakiet dokumentów ISBN — podpisane oświadczenie i prośba o wystąpienie o ISBN' . ($title !== '' ? ': „' . $title . '”' : ''),
                'uwagi'       => 'Złożono przez kreator /isbn ' . ($account ? '(zalogowany: konto SZO #' . (int)$account['id'] . ', ' . ($account['email'] ?? '') . ')' : '(bez logowania)') . ', IP ' . substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64) . '. '
                               . 'Pliki: ' . implode(', ', array_column($att, 'name')) . '.' . ($note !== '' ? ' Uwagi składającego: ' . $note : ''),
            ], $uid);
            $pdf = self::merge($att);
            if ($pdf !== null) {
                $dir = UPLOAD_DIR . EZD_RPW_SUBDIR . (int)$rpw['id'] . '/';
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $stored = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
                if (@file_put_contents($dir . $stored, $pdf) !== false) {
                    db()->prepare("UPDATE ezd_rpw SET scan_file=?, scan_name=?, scan_mime='application/pdf', scan_size=? WHERE id=?")
                        ->execute([$stored, 'ISBN_' . $rpw['rpw_nr'] . '_' . $rpw['rok'] . '.pdf', strlen($pdf), (int)$rpw['id']]);
                    try { require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php'; DocRegistry::assign('ezd_rpw_scan', (int)$rpw['id']); } catch (\Throwable $e) {}
                }
            }
            $rpw['label'] = 'RPW ' . $rpw['rpw_nr'] . '/' . $rpw['rok'];
            $rpw['znak'] = '';
            $rpw['sprawa_id'] = 0;
            try {   // sprawa w segregatorze ISBN — błąd zostawia samą przesyłkę w RPW (do ręcznej dekretacji)
                $tid = self::teczka($uid);
                ezd_rpw_assign((int)$rpw['id'], ['teczka_id' => $tid, 'sprawa_title' => 'Nadanie ISBN — „' . ($title ?: 'publikacja') . '” — ' . $name], $uid);
                $sid = (int)(ezd_rpw_get((int)$rpw['id'])['sprawa_id'] ?? 0);
                $sp = $sid ? ezd_sprawa_get($sid) : null;
                if ($sp) {
                    $rpw['znak'] = (string)$sp['znak_sprawy']; $rpw['sprawa_id'] = $sid;
                    $j = !empty($sp['jrwa_id']) ? db_one("SELECT symbol, title, kat_arch FROM ezd_jrwa WHERE id = ?", [(int)$sp['jrwa_id']]) : null;
                    if ($j) $rpw['jrwa'] = ['symbol' => (string)$j['symbol'], 'title' => (string)$j['title'], 'kat' => (string)$j['kat_arch'], 'teczka' => (string)($sp['teczka_title'] ?? '')];
                }
            } catch (\Throwable $e) { error_log('[isbn] EZD sprawa dla ' . $rpw['label'] . ': ' . $e->getMessage()); }
            return $rpw;
        } catch (\Throwable $e) {
            error_log('[isbn] EZD RPW: ' . $e->getMessage());
            return null;
        }
    }

    /** Klasa JRWA wniosków (działalność statutowa, grupa 32 „Działalność edukacyjna”) — wyszukiwana po tytule. */
    public const JRWA_PARENT = '32';
    public const JRWA_TITLE = 'Wsparcie działalności wydawniczej — wnioski o ISBN';
    public const TECZKA_TITLE = 'Rejestr wniosków o wsparcie działalności wydawniczej';

    /** Id klasy JRWA; brak → zakłada ją pod JRWA_PARENT z pierwszym wolnym symbolem 32.NNN (jak 32.002–32.004). */
    public static function jrwa(int $uid): int
    {
        $j = db_one("SELECT id FROM ezd_jrwa WHERE title = ?", [self::JRWA_TITLE]);
        if ($j) return (int)$j['id'];
        $parent = db_one("SELECT id FROM ezd_jrwa WHERE symbol = ?", [self::JRWA_PARENT]);
        $used = array_column(db_all("SELECT symbol FROM ezd_jrwa WHERE symbol LIKE ?", [self::JRWA_PARENT . '.%']), 'symbol');
        for ($n = 1; in_array(sprintf('%s.%03d', self::JRWA_PARENT, $n), $used, true); $n++);
        $id = ezd_jrwa_create(['symbol' => sprintf('%s.%03d', self::JRWA_PARENT, $n), 'title' => self::JRWA_TITLE, 'kat_arch' => 'B10',
            'description' => 'Wnioski autorów o wsparcie wydawnicze Fundacji: oświadczenia o prawach do publikacji, prośby o wystąpienie o ISBN, wnioski do Biblioteki Narodowej (kreator /isbn).',
            'sort_order' => $n], $uid);
        if ($parent) db()->prepare("UPDATE ezd_jrwa SET parent_id = ? WHERE id = ?")->execute([(int)$parent['id'], $id]);
        return $id;
    }

    /** Otwarty segregator „Rejestr wniosków o wsparcie działalności wydawniczej {rok}” z klasy JRWA; brak → zakłada. */
    public static function teczka(int $uid): int
    {
        $rok = (int)date('Y');
        $jid = self::jrwa($uid);
        $t = db_one("SELECT id FROM ezd_teczki WHERE jrwa_id = ? AND rok = ? AND status = 'open' ORDER BY id LIMIT 1", [$jid, $rok]);
        if ($t) return (int)$t['id'];
        $sym = (string)(db_one("SELECT symbol FROM ezd_jrwa WHERE id = ?", [$jid])['symbol'] ?? '32');
        return ezd_teczka_create(['jrwa_id' => $jid, 'symbol' => $sym, 'title' => self::TECZKA_TITLE . ' ' . $rok, 'rok' => $rok, 'owner_id' => $uid ?: null], $uid);
    }

    /** PDF-y (strony importowane) i obrazy (strona A4 na obraz) → jeden PDF. */
    public static function merge(array $att): ?string
    {
        if (!$att) return null;
        if (count($att) === 1 && ($att[0]['mime'] ?? '') === 'application/pdf') return (string)@file_get_contents(UPLOAD_DIR . $att[0]['path']) ?: null;
        try {
            require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
            $tmp = UPLOAD_DIR . 'mpdf_tmp';
            if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
            $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tmp, 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0]);
            foreach ($att as $a) {
                $path = UPLOAD_DIR . $a['path'];
                if (($a['mime'] ?? '') === 'application/pdf') {
                    $n = $m->setSourceFile($path);
                    for ($i = 1; $i <= $n; $i++) {
                        $tpl = $m->importPage($i);
                        $size = $m->getTemplateSize($tpl);
                        $m->AddPageByArray(['orientation' => $size['orientation'] ?? 'P', 'sheet-size' => [$size['width'], $size['height']]]);
                        $m->useTemplate($tpl);
                    }
                } else {
                    $m->AddPage();
                    $m->WriteHTML('<div style="text-align:center"><img src="' . htmlspecialchars($path) . '" style="max-width:200mm;max-height:287mm;margin-top:5mm"></div>');
                }
            }
            return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        } catch (\Throwable $e) {
            error_log('[isbn] scalanie skanu: ' . $e->getMessage());
            return (string)@file_get_contents(UPLOAD_DIR . $att[0]['path']) ?: null;
        }
    }
}
