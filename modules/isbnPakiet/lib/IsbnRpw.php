<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnRpw.php — rejestracja wysłanego skanu pakietu ISBN w EZD jako przesyłki wpływającej (RPW),
 * na wzór wniosków z Panelu współpracownika (appDocsAfterSubmit). Wszystkie wgrane pliki (PDF, JPG, PNG) składamy
 * w jeden PDF = skan przesyłki. Znak z PDF (kod rejestru dokumentów spod kodu kreskowego) → znak_obcy.
 * Zarejestrował(a): konto odbiorcy IsbnController::TO (kreator jest publiczny, bez zalogowanego użytkownika).
 * Błąd EZD nie blokuje wysyłki e-maila — trafia do logu.
 */
final class IsbnRpw
{
    /** @param array $att [['path' => względem UPLOAD_DIR, 'name', 'mime', 'size'], …] @return array|null ['id','rpw_nr','rok'] */
    public static function register(string $name, string $email, string $title, string $znak, string $note, array $att): ?array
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
                'uwagi'       => 'Złożono przez kreator /isbn (formularz publiczny), IP ' . substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64) . '. '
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
            return $rpw;
        } catch (\Throwable $e) {
            error_log('[isbn] EZD RPW: ' . $e->getMessage());
            return null;
        }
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
