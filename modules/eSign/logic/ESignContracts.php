<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignContracts.php — podpis w formie dokumentowej dla umów z modułu Umowy (zlecenie, usługi, dzieło,
 * wolontariat, praca, inne). Koperta ma source_type 'contract_{typ}' i source_id = id umowy.
 *
 * PDF do podpisu: wgrany plik umowy (plik_umowy), jeśli to PDF; inaczej urzędowy wydruk contracts/print.php złożony w mPDF.
 * Po podpisie przez wszystkich: podpisany PDF (z kartą podpisów i pieczęcią) trafia do umowy jako plik potwierdzenia
 * (plik_potwierdzenia, jak przy Autenti), a w historii umowy pojawia się wpis.
 */
final class ESignContracts
{
    public const TYPES = [
        'zlecenie'    => ['umowy_zlecenie',    'Umowa zlecenie'],
        'uslugi'      => ['umowy_uslugi',      'Umowa o świadczenie usług'],
        'dzielo'      => ['umowy_dzielo',      'Umowa o dzieło'],
        'wolontariat' => ['umowy_wolontariat', 'Porozumienie wolontariackie'],
        'praca'       => ['umowy_praca',       'Umowa o pracę'],
        'inne'        => ['umowy_inne',        'Umowa'],
    ];

    public static function row(string $type, int $id): ?array
    {
        if (!isset(self::TYPES[$type]) || $id <= 0) return null;
        return db_one("SELECT * FROM " . self::TYPES[$type][0] . " WHERE id = ?", [$id]);
    }

    /** Tytuł koperty: „Umowa zlecenie nr ZL/1/2026 — Jan Kowalski”. */
    public static function title(string $type, array $row): string
    {
        $nr = trim((string)($row['numer_umowy'] ?? ''));
        $who = self::signer($row)['name'];
        return self::TYPES[$type][1] . ($nr !== '' ? ' nr ' . $nr : '') . ($who !== '' ? ' — ' . $who : '');
    }

    /** Druga strona umowy z danych umowy. @return array{name:string,email:string,phone:string} */
    public static function signer(array $row): array
    {
        return ['name' => trim((string)($row['imie_nazwisko'] ?? '') ?: (string)($row['nazwa_wykonawcy'] ?? '')),
                'email' => trim((string)($row['email'] ?? '')), 'phone' => trim((string)($row['telefon'] ?? ''))];
    }

    /** Skąd będzie PDF: 'plik' (wgrany PDF umowy) albo 'wydruk'. */
    public static function pdfSource(array $row): string
    {
        $rel = (string)($row['plik_umowy'] ?? '');
        return $rel !== '' && preg_match('/\.pdf$/i', $rel) && is_file(UPLOAD_DIR . $rel) ? 'plik' : 'wydruk';
    }

    /** Bajty PDF umowy. */
    public static function pdf(string $type, array $row): string
    {
        if (self::pdfSource($row) === 'plik') {
            $b = (string)file_get_contents(UPLOAD_DIR . $row['plik_umowy']);
            if (str_starts_with($b, '%PDF-')) return $b;
        }
        if (!in_array($type, ['wolontariat', 'zlecenie', 'uslugi', 'dzielo', 'praca', 'inne'], true)) throw new RuntimeException('Ten typ umowy nie ma wydruku.');
        $keep = $_GET;
        $_GET = ['type' => $type, 'id' => (string)(int)$row['id']];
        ob_start();
        try { include dirname(__DIR__, 3) . '/contracts/print.php'; }
        finally { $html = (string)ob_get_clean(); $_GET = $keep; }
        if (trim($html) === '') throw new RuntimeException('Nie udało się przygotować wydruku umowy.');
        $html = preg_replace('#<script\b.*?</script>#is', '', $html);
        // wydruk jest pisany pod przeglądarkę (flex, grid, kartka 210×297 mm, stopka absolute) — mPDF tego nie zna i robi setki pustych stron
        $html = preg_replace('#<div class="action-bar.*?</div>\s*#is', '', $html, 1);
        $html = preg_replace('#@page\s*\{[^}]*\}#', '', $html);   // @page{margin:0} z wydruku = ponad 1800 pustych stron w mPDF
        $fix = '<style>.page{width:auto!important;min-height:0!important;padding:0!important;position:static!important}'
             . '.page-footer{position:static!important;margin-top:12pt}.action-bar,.no-print{display:none!important}'
             . '.org-header,.party-row,.esig-row{display:block!important}.org-details,.org-name{text-align:left}'
             . '.parties,.signatures{display:block!important}.parties>div,.signatures>div{float:left;width:47%;margin-right:3%}'
             . '.stamp-area{display:block!important}</style>';
        $html = stripos($html, '</head>') !== false ? preg_replace('#</head>#i', $fix . '</head>', $html, 1) : $fix . $html;
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavuserif', 'tempDir' => $tmp,
                             'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 16, 'margin_bottom' => 18]);
        $m->SetTitle(self::title($type, $row));
        $html = str_replace('src="' . rtrim(APP_URL, '/') . '/uploads/', 'src="' . UPLOAD_DIR, $html);   // logo z dysku, bez pobierania przez HTTP
        $er = error_reporting(error_reporting() & ~E_WARNING & ~E_DEPRECATED);   // mPDF sypie ostrzeżeniami przy niektórych tabelach wydruku
        try { $m->WriteHTML($html); } finally { error_reporting($er); }
        return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /** Koperty umowy (najnowsza pierwsza). */
    public static function envelopes(string $type, int $id): array
    {
        ESign::migrate();
        return db_all("SELECT e.*, (SELECT COUNT(*) FROM esign_signers s WHERE s.envelope_id = e.id) AS n,
                              (SELECT COUNT(*) FROM esign_signers s WHERE s.envelope_id = e.id AND s.status = 'podpisal') AS ok
                       FROM esign_envelopes e WHERE e.source_type = ? AND e.source_id = ? ORDER BY e.id DESC", ['contract_' . $type, $id]);
    }

    /** Po podpisaniu przez wszystkich: podpisany PDF jako plik potwierdzenia umowy + wpis w historii. */
    public static function onSigned(array $e): void
    {
        $type = substr((string)$e['source_type'], strlen('contract_'));
        if (!isset(self::TYPES[$type])) return;
        $env = ESign::envelope((int)$e['id']);
        if (!$env || empty($env['final_path']) || !is_file(ESign::path((string)$env['final_path']))) return;
        $rel = $type . '/epodpis_' . date('Ymd_His') . '_' . (int)$env['id'] . '_' . bin2hex(random_bytes(8)) . '.pdf';   // losowa część — katalog uploads jest serwowany bezpośrednio
        if (!is_dir(UPLOAD_DIR . $type)) @mkdir(UPLOAD_DIR . $type, 0755, true);
        if (!copy(ESign::path((string)$env['final_path']), UPLOAD_DIR . $rel)) return;
        db_update(self::TYPES[$type][0], ['plik_potwierdzenia' => $rel, 'updated_at' => date('Y-m-d H:i:s')], (int)$env['source_id']);
        try {
            require_once dirname(__DIR__, 3) . '/includes/approval.php';
            log_contract_action($type, (int)$env['source_id'], 0, 'epodpis', 'Podpis w SZO: podpisali wszyscy, dokument ' . $env['public_code'] . ' dołączony jako plik potwierdzenia');
        } catch (\Throwable $ex) {}
    }
}
