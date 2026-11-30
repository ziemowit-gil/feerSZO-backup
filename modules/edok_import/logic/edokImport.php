<?php
/**
 * modules/edok_import/logic/edokImport.php — import faktur do EODoK z kontrolą duplikatów.
 *
 * Przebieg: faktury z KSeF (sprzedaż albo zakupy, zakres dat) lub pliki PDF/JPG/PNG odczytane przez OCR Claude
 * trafiają najpierw do poczekalni (edok_import_staging). Każdy wiersz ma wynik kontroli duplikatów; użytkownik
 * zaznacza, co zaimportować, a po imporcie przechodzi przez nowe dokumenty po kolei (edokImportSeq*), opisując każdy.
 *
 * Duplikat (edokImportFindDups):
 *   pewny          — ten sam numer KSeF albo ten sam numer faktury (bez spacji, bez wielkości liter) w tym samym kierunku
 *                    (zakup: dodatkowo ten sam NIP sprzedawcy; sprzedaż: numeracja jest nasza, więc sam numer wystarcza);
 *   prawdopodobny  — ten sam NIP kontrahenta, ta sama data wystawienia i ta sama kwota brutto przy innym numerze.
 */

require_once dirname(__DIR__, 3) . '/includes/edok.php';
require_once dirname(__DIR__, 3) . '/includes/edok_queue.php';

const EDOK_IMPORT_OCR_EXT = ['pdf', 'jpg', 'jpeg', 'png'];   // + xml (bez OCR, edokImportXmlStage)
const EDOK_IMPORT_SEQ_KEY = 'edok_import_seq';

function edokImportMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    edok_migrate();
    db()->exec("CREATE TABLE IF NOT EXISTS edok_import_staging (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        source         TEXT    NOT NULL DEFAULT '',
        kierunek       TEXT    NOT NULL DEFAULT 'przychod',
        ksef_reference TEXT    NOT NULL DEFAULT '',
        file_path      TEXT    NOT NULL DEFAULT '',
        orig_name      TEXT    NOT NULL DEFAULT '',
        data_json      TEXT    NOT NULL DEFAULT '{}',
        warnings_json  TEXT    NOT NULL DEFAULT '[]',
        status         TEXT    NOT NULL DEFAULT 'nowy',
        error          TEXT    NOT NULL DEFAULT '',
        doc_id         INTEGER DEFAULT NULL,
        queue_id       INTEGER DEFAULT NULL,
        created_by     INTEGER DEFAULT NULL,
        created_at     TEXT    NOT NULL DEFAULT ''
    )");
    try { db()->exec("CREATE INDEX IF NOT EXISTS ix_edok_import_staging_user ON edok_import_staging(created_by, status)"); } catch (\Throwable $e) {}
    // Biała lista VAT: wynik sprawdzenia rachunku na dzień (edokWhitelistCheck).
    db()->exec("CREATE TABLE IF NOT EXISTS edok_wl (nip TEXT NOT NULL, nrb TEXT NOT NULL, day TEXT NOT NULL, result TEXT NOT NULL DEFAULT '',
        msg TEXT NOT NULL DEFAULT '', request_id TEXT NOT NULL DEFAULT '', checked_at TEXT NOT NULL DEFAULT '', PRIMARY KEY (nip, nrb, day))");
    // Zamknięcie miesiąca (kreator rozliczenia, krok 6): kto i kiedy, podsumowanie, PDF, wysyłka do księgowej.
    db()->exec("CREATE TABLE IF NOT EXISTS edok_month_close (
        ym           TEXT    PRIMARY KEY,
        closed_by    INTEGER DEFAULT NULL,
        closed_name  TEXT    NOT NULL DEFAULT '',
        closed_at    TEXT    NOT NULL DEFAULT '',
        summary_json TEXT    NOT NULL DEFAULT '{}',
        pdf_path     TEXT    NOT NULL DEFAULT '',
        sent_to      TEXT    NOT NULL DEFAULT '',
        sent_at      TEXT    NOT NULL DEFAULT ''
    )");
}

/** Numer faktury do porównań: bez białych znaków, wielkie litery. */
/** Czy jest klucz Anthropic API (bez niego import PDF nie ma jak odczytać faktur). */
function edok_ocr_key_present(): bool {
    require_once dirname(__DIR__, 3) . '/includes/edok_invoice_ocr.php';
    return edok_ocr_api_key() !== '';
}

function edokImportNrNorm(string $nr): string {
    return mb_strtoupper(preg_replace('/\s+/u', '', $nr));
}

function edokImportMoney(string $s): ?float {
    $s = trim($s);
    return $s === '' ? null : round(_edok_kwota_float($s), 2);
}

/**
 * Dokumenty EODoK, które wyglądają na tę samą fakturę.
 * @param array $d  nr_faktury, kontrahent_nip, kwota_brutto, data_wystawienia
 * level: pewny | prawdopodobny | wycofany (dopasowany dokument wycofany/odrzucony — nie blokuje importu).
 * @return list<array{id:int, number:string, nr_faktury:string, kontrahent:string, status:string, level:string, reason:string}>
 */
function edokImportFindDups(array $d, string $kierunek, string $ksefRef = ''): array {
    $out = [];
    $add = function (array $row, string $level, string $reason) use (&$out) {
        $id = (int)$row['id'];
        if (isset($out[$id])) return;
        // Wycofany albo odrzucony dokument nie blokuje importu (np. błędny import poprawiany od nowa) — tylko informacja.
        if (in_array((string)$row['status'], ['wycofany', 'odrzucony'], true)) $level = 'wycofany';
        $out[$id] = ['id' => $id, 'number' => (string)$row['number'], 'nr_faktury' => (string)$row['nr_faktury'],
            'kontrahent' => (string)$row['kontrahent_nazwa'], 'status' => (string)$row['status'], 'level' => $level, 'reason' => $reason];
    };
    $cols = "id, number, nr_faktury, kontrahent_nazwa, kontrahent_nip, kwota_brutto, data_wystawienia, status";

    if ($ksefRef !== '') {
        foreach (db_all("SELECT {$cols} FROM edok_documents WHERE ksef_reference = ?", [$ksefRef]) as $r) $add($r, 'pewny', 'ten sam numer KSeF');
        $q = db_one("SELECT doc_id FROM edok_ksef_queue WHERE ksef_reference = ? AND doc_id IS NOT NULL", [$ksefRef]);
        if ($q && ($r = db_one("SELECT {$cols} FROM edok_documents WHERE id = ?", [(int)$q['doc_id']]))) $add($r, 'pewny', 'ten sam numer KSeF');
    }

    $nip = preg_replace('/\D/', '', (string)($d['kontrahent_nip'] ?? ''));
    $nr  = edokImportNrNorm((string)($d['nr_faktury'] ?? ''));
    if ($nr !== '') {
        $rows = db_all("SELECT {$cols} FROM edok_documents WHERE kierunek = ? AND UPPER(REPLACE(REPLACE(nr_faktury, ' ', ''), char(9), '')) = ?", [$kierunek, $nr]);
        foreach ($rows as $r) {
            if (edokImportNrNorm((string)$r['nr_faktury']) !== $nr) continue; // UPPER w SQLite nie zna polskich liter
            $rNip = preg_replace('/\D/', '', (string)$r['kontrahent_nip']);
            if ($kierunek === 'przychod' || $nip === '' || $rNip === '' || $rNip === $nip) $add($r, 'pewny', 'ten sam numer faktury');
        }
    }

    $brutto = edokImportMoney((string)($d['kwota_brutto'] ?? ''));
    $data   = (string)($d['data_wystawienia'] ?? '');
    if ($nip !== '' && $brutto !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
        $rows = db_all("SELECT {$cols} FROM edok_documents WHERE kierunek = ? AND data_wystawienia = ?", [$kierunek, $data]);
        foreach ($rows as $r) {
            if (preg_replace('/\D/', '', (string)$r['kontrahent_nip']) !== $nip) continue;
            if (edokImportMoney((string)$r['kwota_brutto']) !== $brutto) continue;
            $add($r, 'prawdopodobny', 'ten sam kontrahent, data i kwota brutto');
        }
    }
    return array_values($out);
}

// ── Poczekalnia ────────────────────────────────────────────────────────────

function edokImportStage(array $row): int {
    return db_insert('edok_import_staging', $row + [
        'status' => 'nowy', 'created_by' => (int)(current_user()['id'] ?? 0) ?: null, 'created_at' => date('Y-m-d H:i:s'),
    ]);
}

/**
 * Wiersze poczekalni użytkownika (status nowy/blad) z bieżącą kontrolą duplikatów
 * — w EODoK oraz w tej samej paczce (dwa pliki tej samej faktury).
 */
function edokImportPending(int $userId): array {
    // własne pozycje i pobrane przez agenta CRON (created_by NULL — wspólne dla osób z dostępem do importu)
    $rows = db_all("SELECT * FROM edok_import_staging WHERE (created_by = ? OR created_by IS NULL) AND status IN ('nowy','blad','ocr') ORDER BY id", [$userId]);
    $seen = [];
    foreach ($rows as &$r) {
        $r['data'] = json_decode((string)$r['data_json'], true) ?: [];
        $r['warnings'] = json_decode((string)$r['warnings_json'], true) ?: [];
        $all = $r['status'] !== 'nowy' ? [] : edokImportFindDups($r['data'], (string)$r['kierunek'], (string)$r['ksef_reference']);
        $r['dups'] = array_values(array_filter($all, fn($x) => $x['level'] !== 'wycofany'));        // blokujące
        $r['dups_info'] = array_values(array_filter($all, fn($x) => $x['level'] === 'wycofany'));   // tylko informacja
        $r['batch_dup'] = null;
        $key = $r['kierunek'] . '|' . edokImportNrNorm((string)($r['data']['nr_faktury'] ?? ''))
            . ($r['kierunek'] === 'wydatek' ? '|' . preg_replace('/\D/', '', (string)($r['data']['kontrahent_nip'] ?? '')) : '');
        if ($r['status'] === 'nowy' && edokImportNrNorm((string)($r['data']['nr_faktury'] ?? '')) !== '') {
            if (isset($seen[$key])) $r['batch_dup'] = $seen[$key]; else $seen[$key] = (int)$r['id'];
        }
    }
    unset($r);
    return $rows;
}

/** Pozycje poczekalni powtórzone w tej samej paczce (np. oryginał i kopia faktury na sąsiednich stronach PDF). */
function edokImportRepeatedIds(int $userId): array {
    return array_map(fn($r) => (int)$r['id'], array_filter(edokImportPending($userId), fn($r) => $r['batch_dup'] && $r['status'] === 'nowy'));
}

/** Usuwa wiersze poczekalni użytkownika (i ich pliki, bo nic innego ich nie używa). */
function edokImportDiscard(int $userId, array $ids): int {
    $n = 0;
    foreach ($ids as $id) {
        $r = db_one("SELECT * FROM edok_import_staging WHERE id = ? AND (created_by = ? OR created_by IS NULL) AND status IN ('nowy','blad','ocr')", [(int)$id, $userId]);
        if (!$r) continue;
        if ($r['file_path'] !== '' && is_file(UPLOAD_DIR . $r['file_path'])) @unlink(UPLOAD_DIR . $r['file_path']);
        db_exec("DELETE FROM edok_import_staging WHERE id = ?", [(int)$r['id']]);
        $n++;
    }
    return $n;
}

// ── KSeF ───────────────────────────────────────────────────────────────────

/**
 * Pobiera z KSeF listę faktur (sprzedaż: organizacja = sprzedawca; zakup: = nabywca) i odkłada nowe do poczekalni.
 * Faktury, których numer KSeF już jest w EODoK, nie są pobierane drugi raz — wracają w liczniku 'known'.
 * @return array{staged:int, known:int, pending:int, errors:list<string>}
 */
function edokImportKsefFetch(string $from, string $to, string $kierunek): array {
    require_once dirname(__DIR__, 3) . '/includes/kdok_ksef.php';
    if (!org_setting('kdok_ksef_nip')) throw new RuntimeException('Brak NIP w konfiguracji KSeF.');
    $role = $kierunek === 'przychod' ? 'seller' : 'buyer';
    $st = ['staged' => 0, 'known' => 0, 'pending' => 0, 'errors' => []];
    foreach (kdok_ksef_date_chunks($from, $to, 3) as [$cf, $ct]) {
        try { $refs = kdok_ksef_query_by_date(null, $cf, $ct, 'Issue', $role); }
        catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), '429')) { $st['errors'][] = "{$cf}–{$ct}: " . $e->getMessage(); continue; }
            sleep(5);
            try { $refs = kdok_ksef_query_by_date(null, $cf, $ct, 'Issue', $role); }
            catch (\Throwable $e2) { $st['errors'][] = "{$cf}–{$ct}: " . $e2->getMessage(); continue; }
        }
        foreach ($refs as $ref) {
            $ref = (string)$ref;
            if ($ref === '') continue;
            if (db_one("SELECT 1 FROM edok_documents WHERE ksef_reference = ?", [$ref])
                || db_one("SELECT 1 FROM edok_ksef_queue WHERE ksef_reference = ? AND doc_id IS NOT NULL", [$ref])) { $st['known']++; continue; }
            if (db_one("SELECT 1 FROM edok_import_staging WHERE ksef_reference = ? AND status IN ('nowy','blad')", [$ref])) { $st['pending']++; continue; }
            try {
                $xml = kdok_ksef_get_invoice_xml(null, $ref);
                $d = edok_parse_invoice_xml($xml, $kierunek === 'przychod' ? 'Podmiot2' : 'Podmiot1');
                if (!$d) throw new RuntimeException('nie udało się odczytać XML');
                edokImportStage(['source' => 'ksef', 'kierunek' => $kierunek, 'ksef_reference' => $ref,
                    'file_path' => edok_queue_save_bytes($xml, 'xml'), 'orig_name' => $ref . '.xml',
                    'data_json' => json_encode($d, JSON_UNESCAPED_UNICODE)]);
                $st['staged']++;
            } catch (\Throwable $e) { $st['errors'][] = "Ref {$ref}: " . $e->getMessage(); }
        }
    }
    return $st;
}

// ── PDF + OCR ──────────────────────────────────────────────────────────────

/**
 * Jeden plik (PDF/JPG/PNG) → zapis, odczyt przez Claude, ustalenie kierunku po NIP organizacji, wiersz poczekalni.
 * $kierunekHint: 'auto' | 'przychod' | 'wydatek'.
 * @return array{ok:bool, error?:string, id?:int}
 */
function edokImportPdfStage(array $file, string $kierunekHint, bool $split = true): array {
    require_once dirname(__DIR__, 3) . '/includes/edok_invoice_ocr.php';
    $name = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'xml') return edokImportXmlStage($file);
    if (!in_array($ext, EDOK_IMPORT_OCR_EXT, true)) return ['ok' => false, 'error' => 'obsługiwane są PDF, JPG i PNG'];
    if (($file['size'] ?? 0) > 40 * 1024 * 1024) return ['ok' => false, 'error' => 'plik większy niż 40 MB'];
    [$rel, $err] = edok_queue_store_upload($file);
    if ($rel === null) return ['ok' => false, 'error' => $err];
    $kier = $kierunekHint === 'wydatek' ? 'wydatek' : 'przychod';
    $meta = json_encode(['hint' => $kierunekHint], JSON_UNESCAPED_UNICODE);

    // Wielostronicowy PDF: jedna strona = jedna faktura (polecenie 2026-11-30). Strony czekają w poczekalni na odczyt
    // (status „ocr”), a przeglądarka zleca odczyt strona po stronie (/ocr) — jeden odczyt to kilkanaście sekund.
    if ($ext === 'pdf' && $split) {
        $pages = edokImportSplitPdf(UPLOAD_DIR . $rel);
        if (count($pages) > 1) {
            $ids = [];
            foreach ($pages as $n => $bytes) {
                $ids[] = edokImportStage(['source' => 'pdf', 'kierunek' => $kier, 'file_path' => edok_queue_save_bytes($bytes, 'pdf'),
                    'orig_name' => $name . ' (str. ' . ($n + 1) . ')', 'status' => 'ocr', 'data_json' => $meta]);
            }
            @unlink(UPLOAD_DIR . $rel);
            return ['ok' => true, 'pages' => count($ids), 'pending' => $ids];
        }
    }
    if (filesize(UPLOAD_DIR . $rel) > EDOK_OCR_MAX_BYTES) {
        $id = edokImportStage(['source' => 'pdf', 'kierunek' => $kier, 'file_path' => $rel, 'orig_name' => $name, 'status' => 'blad', 'error' => 'plik większy niż 12 MB, za duży do odczytu']);
        return ['ok' => false, 'error' => 'plik większy niż 12 MB, za duży do odczytu', 'id' => $id];
    }
    $id = edokImportStage(['source' => 'pdf', 'kierunek' => $kier, 'file_path' => $rel, 'orig_name' => $name, 'status' => 'ocr', 'data_json' => $meta]);
    return edokImportOcrRow($id);
}

/**
 * Dzieli PDF na jednostronicowe PDF-y (bajty). [] = jedna strona albo nie udało się podzielić (wtedy plik idzie w całości).
 * Najpierw FPDI (czysty PHP), a gdy nie umie odczytać pliku (np. skompresowane xref) — qpdf z serwera. Najwyżej 80 stron.
 */
function edokImportSplitPdf(string $abs): array {
    try {
        require_once dirname(__DIR__, 3) . '/includes/fpdf/fpdf.php';            // FPDI dziedziczy po FPDF (jak edok_build_monthly_combined)
        require_once dirname(__DIR__, 3) . '/includes/fpdi/autoload_fpdi.php';
        $src = new \setasign\Fpdi\Fpdi();
        $n = $src->setSourceFile($abs);
        if ($n <= 1) return [];
        $out = [];
        for ($p = 1; $p <= min($n, 80); $p++) {
            $pdf = new \setasign\Fpdi\Fpdi();
            $pdf->setSourceFile($abs);
            $tpl = $pdf->importPage($p);
            $sz = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($sz['orientation'], [$sz['width'], $sz['height']]);
            $pdf->useTemplate($tpl);
            $out[] = $pdf->Output('S');
        }
        return $out;
    } catch (\Throwable $e) { /* niżej qpdf */ }
    $qpdf = '';
    foreach (['/usr/local/bin/qpdf', '/usr/bin/qpdf', '/opt/homebrew/bin/qpdf'] as $c) if (is_executable($c)) { $qpdf = $c; break; }
    if ($qpdf === '' || !function_exists('exec')) return [];
    $o = []; $rc = 1;
    @exec(escapeshellarg($qpdf) . ' --show-npages ' . escapeshellarg($abs) . ' 2>/dev/null', $o, $rc);
    $n = (int)($o[0] ?? 0);
    if ($rc !== 0 || $n <= 1) return [];
    $dir = rtrim(sys_get_temp_dir(), '/') . '/edok_split_' . bin2hex(random_bytes(5));
    @mkdir($dir, 0700, true);
    @exec(escapeshellarg($qpdf) . ' --split-pages ' . escapeshellarg($abs) . ' ' . escapeshellarg($dir . '/s-%d.pdf') . ' 2>/dev/null', $o2, $rc2);
    $files = glob($dir . '/s-*.pdf') ?: [];
    natsort($files);
    $out = [];
    foreach (array_slice(array_values($files), 0, 80) as $f) $out[] = (string)file_get_contents($f);
    foreach ($files as $f) @unlink($f);
    @rmdir($dir);
    return count($out) > 1 ? $out : [];
}

/**
 * Odczyt przez Claude pozycji poczekalni w stanie „ocr” (plik już zapisany): rozpoznanie kierunku po NIP, lista
 * „zawsze wydatek”, kontrahent sprzedaży = nabywca. Wynik: status „nowy” albo „blad”.
 * @return array{ok:bool, id:int, error?:string}
 */
function edokImportOcrRow(int $id): array {
    require_once dirname(__DIR__, 3) . '/includes/edok_invoice_ocr.php';
    $row = db_one("SELECT * FROM edok_import_staging WHERE id = ? AND status = 'ocr'", [$id]);
    if (!$row) return ['ok' => false, 'id' => $id, 'error' => 'ta pozycja jest już odczytana albo usunięta'];
    $kierunekHint = (string)((json_decode((string)$row['data_json'], true) ?: [])['hint'] ?? 'auto');
    $rel = (string)$row['file_path'];
    $r = edok_invoice_ocr(UPLOAD_DIR . $rel);
    require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';   // w tej trasie bootstrap go nie ładuje (był fatal po odczycie PDF)
    audit_log('edok.import_ocr', ['ok' => $r['ok'], 'file' => $rel], (int)(current_user()['id'] ?? 0) ?: null);
    if (!$r['ok']) {
        db_exec("UPDATE edok_import_staging SET status = 'blad', error = ? WHERE id = ?", [(string)$r['error'], $id]);
        return ['ok' => false, 'id' => $id, 'error' => (string)$r['error']];
    }

    $o = $r['data'];
    $warn = $r['warnings'] ?? [];
    $org = edok_org_nips();
    $sellerNip = preg_replace('/\D/', '', (string)$o['kontrahent_nip']);
    $buyerNip  = preg_replace('/\D/', '', (string)($o['nabywca_nip'] ?? ''));
    $kierunek = $kierunekHint;
    // Wystawca z listy „zawsze wydatek” (np. sdata.net.pl) → zawsze zakup, bez względu na wybór przy wgrywaniu.
    if ($zw = edok_zawsze_wydatek((string)$o['kontrahent_nazwa'], $sellerNip)) {
        if ($kierunek !== 'wydatek') $warn[] = 'Wystawca „' . $zw . '” to zawsze wydatek, dokument trafi do kolejki zakupów do opisu.';
        $kierunek = 'wydatek';
    }
    if ($kierunek === 'auto') {
        if ($sellerNip !== '' && in_array($sellerNip, $org, true)) $kierunek = 'przychod';
        elseif ($buyerNip !== '' && in_array($buyerNip, $org, true)) $kierunek = 'wydatek';
        else { $kierunek = 'przychod'; $warn[] = 'Nie rozpoznano, czy to sprzedaż, czy zakup (NIP organizacji nie występuje na dokumencie) — przyjęto sprzedaż.'; }
    }
    // Sprzedaż: kontrahentem jest nabywca.
    $d = $o;
    if ($kierunek === 'przychod') {
        $d['kontrahent_nazwa'] = trim((string)($o['nabywca_nazwa'] ?? ''));
        $d['kontrahent_nip'] = $buyerNip;
        if ($sellerNip !== '' && $org && !in_array($sellerNip, $org, true)) $warn[] = 'Sprzedawcą na dokumencie nie jest organizacja — sprawdź, czy to na pewno faktura sprzedaży.';
    }
    db_exec("UPDATE edok_import_staging SET status = 'nowy', kierunek = ?, data_json = ?, warnings_json = ?, error = '' WHERE id = ?",
        [$kierunek, json_encode($d, JSON_UNESCAPED_UNICODE), json_encode(array_values($warn), JSON_UNESCAPED_UNICODE), $id]);
    return ['ok' => true, 'id' => $id];
}

/** Plik XML faktury (FA z KSeF albo systemu fakturowego): bez OCR; sprzedaż, gdy sprzedawcą jest organizacja. */
function edokImportXmlStage(array $file): array {
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) return ['ok' => false, 'error' => 'plik XML większy niż 5 MB'];
    $xml = (string)@file_get_contents((string)$file['tmp_name']);
    $seller = edok_parse_invoice_xml($xml, 'Podmiot1');
    if (!$seller) return ['ok' => false, 'error' => 'to nie jest faktura ustrukturyzowana (FA)'];
    $sales = in_array(preg_replace('/\D/', '', (string)$seller['kontrahent_nip']), edok_org_nips(), true)
        && !edok_zawsze_wydatek((string)$seller['kontrahent_nazwa'], (string)$seller['kontrahent_nip']);
    $d = $sales ? edok_parse_invoice_xml($xml, 'Podmiot2') : $seller;
    [$rel, $err] = edok_queue_store_upload($file);
    if ($rel === null) return ['ok' => false, 'error' => $err];
    $id = edokImportStage(['source' => 'xml', 'kierunek' => $sales ? 'przychod' : 'wydatek', 'file_path' => $rel, 'orig_name' => (string)$file['name'],
        'data_json' => json_encode($d, JSON_UNESCAPED_UNICODE)]);
    return ['ok' => true, 'id' => $id];
}

/**
 * Decyzje przy pozycjach pasujących do wycofanego/odrzuconego dokumentu: 'nowy' (importuj jako nowy dokument),
 * 'przywroc:{docId}' (przywróć wycofany dokument, bez nowego), 'pomin' (usuń z poczekalni).
 * @param array<int|string,string> $decyzje id pozycji => decyzja
 * @return array{import:list<int>, restored:int, skipped:int, errors:list<string>}
 */
function edokImportApplyDecisions(int $userId, array $decyzje): array {
    $out = ['import' => [], 'restored' => 0, 'skipped' => 0, 'errors' => []];
    foreach ($decyzje as $id => $dec) {
        $id = (int)$id; $dec = (string)$dec;
        $r = db_one("SELECT * FROM edok_import_staging WHERE id = ? AND (created_by = ? OR created_by IS NULL) AND status = 'nowy'", [$id, $userId]);
        if (!$r || $dec === '') continue;
        if ($dec === 'nowy') { $out['import'][] = $id; continue; }
        if ($dec === 'pomin') { $out['skipped'] += edokImportDiscard($userId, [$id]); continue; }
        if (preg_match('/^przywroc:(\d+)$/', $dec, $m)) {
            try {
                edok_restore_withdrawn((int)$m[1], 'ta sama faktura wróciła przy imporcie (' . $r['orig_name'] . ')');
                db_exec("UPDATE edok_import_staging SET status = 'zaimportowany', doc_id = ? WHERE id = ?", [(int)$m[1], $id]);
                $out['restored']++;
            } catch (\Throwable $e) { $out['errors'][] = $r['orig_name'] . ': ' . $e->getMessage(); }
        }
    }
    return $out;
}

/** Usuwa z poczekalni powtórzenia w paczce (ta sama faktura księgowana raz). */
function edokImportDropRepeated(int $userId): int {
    return edokImportDiscard($userId, edokImportRepeatedIds($userId));
}

/** Dokument wydatku z odczytanej faktury zakupu (PDF przez Claude albo XML). Zwraca id dokumentu. */
function edokImportCreatePurchaseDoc(array $d, string $rel, string $source, string $creator): int {
    $now = date('Y-m-d H:i:s');
    $typ = (string)($d['typ_dokumentu'] ?? 'faktura_vat');
    if (!isset(EDOK_TYPES[$typ]) || in_array($typ, EDOK_TYPES_PRZYCHOD, true)) $typ = 'faktura_vat';
    $g = fn(string $k) => trim((string)($d[$k] ?? ''));
    $zrodlo = $source === 'xml' ? 'z pliku XML' : 'odczytana z pliku PDF (OCR), sprawdź dane z dokumentem';
    $doc = [
        'number' => edok_next_number(), 'title' => $g('nr_faktury') ?: 'faktura zakupu', 'kierunek' => 'wydatek', 'typ_dokumentu' => $typ,
        'description' => ($g('description') !== '' ? $g('description') . '. ' : '') . 'Faktura zakupu ' . $zrodlo . '.',
        'kontrahent_nazwa' => $g('kontrahent_nazwa') ?: '(sprzedawca bez nazwy)', 'kontrahent_nip' => preg_replace('/\D/', '', $g('kontrahent_nip')),
        'nr_faktury' => $g('nr_faktury'), 'data_wystawienia' => $g('data_wystawienia') ?: null, 'data_sprzedazy' => $g('data_sprzedazy') ?: null,
        'data_wplywu' => date('Y-m-d'), 'kwota_netto' => $g('kwota_netto'), 'stawka_vat' => $g('stawka_vat'), 'kwota_vat' => $g('kwota_vat'),
        'kwota_brutto' => $g('kwota_brutto'), 'waluta' => $g('waluta') ?: 'PLN', 'termin_platnosci' => $g('termin_platnosci') ?: null,
        'rachunek_bankowy' => preg_replace('/\D/', '', $g('rachunek_bankowy')), 'nr_transakcji_bramki' => $g('nr_transakcji_bramki'),
        'zaplacono_przed' => (int)$g('zaplacono_przed'), 'data_zaplaty' => $g('data_zaplaty') ?: null, 'forma_zaplaty' => $g('forma_zaplaty'),
        'file_path' => $rel, 'file_size' => $rel !== '' && is_file(UPLOAD_DIR . $rel) ? filesize(UPLOAD_DIR . $rel) : null,
        'status' => 'w_obiegu', 'created_by' => (int)(current_user()['id'] ?? 0) ?: null,
        'creator_name' => trim($creator) !== '' ? $creator . ' (import zakupu ' . ($source === 'xml' ? 'XML' : 'PDF') . ')' : 'Import zakupu (auto)',
        'created_at' => $now, 'updated_at' => $now,
    ];
    try { $doc['tytul_przelewu'] = edok_generate_tytul_przelewu(['description' => $g('description')] + $doc); } catch (\Throwable $e) {}   // tytuł z opisu faktury, bez dopisku o źródle
    $id = db_insert('edok_documents', $doc);
    edok_log($id, 'submit', '', 'draft', 'w_obiegu', 'Import faktury zakupu ' . $zrodlo . '. Uzupełnij opis i dekretację przed kontrolą merytoryczną.');
    return $id;
}

/**
 * Dekretacja z historii: ostatni dokument tego kontrahenta (ten sam kierunek; po NIP, bez NIP po nazwie) z rodzajem
 * działalności → rodzaj, projekt i MPK przepisane do nowego dokumentu, jeśli go nie ma. Wpis „dekretacja_auto” w historii
 * (krok „Opis” kreatora pokazuje takie dokumenty do sprawdzenia). Zwraca numer dokumentu-wzoru albo null.
 */
function edokImportSuggestDekretacja(int $docId): ?string {
    $d = db_one("SELECT * FROM edok_documents WHERE id = ?", [$docId]);
    if (!$d || trim((string)$d['rodzaj_dzialalnosci']) !== '') return null;
    $kier = ($d['kierunek'] ?? 'wydatek') === 'przychod' ? 'przychod' : 'wydatek';
    $nip = preg_replace('/\D/', '', (string)$d['kontrahent_nip']);
    $where = "id <> ? AND COALESCE(kierunek,'wydatek') = ? AND rodzaj_dzialalnosci <> '' AND status NOT IN ('wycofany','odrzucony')";
    $wz = strlen($nip) === 10
        ? db_one("SELECT * FROM edok_documents WHERE {$where} AND REPLACE(REPLACE(kontrahent_nip,'-',''),' ','') = ? ORDER BY id DESC LIMIT 1", [$docId, $kier, $nip])
        : null;
    if (!$wz && trim((string)$d['kontrahent_nazwa']) !== '' && !str_starts_with((string)$d['kontrahent_nazwa'], '(')) {
        $wz = db_one("SELECT * FROM edok_documents WHERE {$where} AND LOWER(TRIM(kontrahent_nazwa)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1", [$docId, $kier, (string)$d['kontrahent_nazwa']]);
    }
    if (!$wz) return null;
    db_exec("UPDATE edok_documents SET rodzaj_dzialalnosci = ?, projekt = ?, mpk = ?, updated_at = datetime('now') WHERE id = ? AND rodzaj_dzialalnosci = ''",
        [(string)$wz['rodzaj_dzialalnosci'], (string)$wz['projekt'], (string)$wz['mpk'], $docId]);
    edok_log($docId, 'dekretacja_auto', '', (string)$d['status'], (string)$d['status'], 'Dekretacja podpowiedziana z ' . $wz['number'] . ' (ten sam kontrahent): '
        . (EDOK_RODZAJ_DZIALALNOSCI[$wz['rodzaj_dzialalnosci']] ?? $wz['rodzaj_dzialalnosci']) . ($wz['projekt'] !== '' ? ', projekt ' . $wz['projekt'] : '') . '. Sprawdź przy opisie.');
    return (string)$wz['number'];
}

// ── Import zaznaczonych ────────────────────────────────────────────────────

/**
 * Zakłada dokumenty z zaznaczonych wierszy poczekalni.
 * Sprzedaż (KSeF, PDF) → dokument przychodowy; zakup z KSeF → dokument wydatkowy jak przy synchronizacji;
 * zakup z PDF/XML → dokument wydatku z odczytanych danych (edokImportCreatePurchaseDoc), do sprawdzenia przy opisie.
 * @return array{doc_ids:list<int>, queued:int, errors:list<string>}
 */
function edokImportCommit(int $userId, array $ids): array {
    $res = ['doc_ids' => [], 'queued' => 0, 'errors' => [], 'closed' => []];
    $creator = (string)(current_user()['name'] ?? '');
    foreach ($ids as $id) {
        $r = db_one("SELECT * FROM edok_import_staging WHERE id = ? AND (created_by = ? OR created_by IS NULL) AND status = 'nowy'", [(int)$id, $userId]);
        if (!$r) continue;
        $d = json_decode((string)$r['data_json'], true) ?: [];
        $label = ($d['nr_faktury'] ?? '') !== '' ? $d['nr_faktury'] : $r['orig_name'];
        try {
            $ref = (string)$r['ksef_reference'];
            if ($ref !== '' && db_one("SELECT 1 FROM edok_documents WHERE ksef_reference = ?", [$ref])) throw new RuntimeException('numer KSeF jest już w EODoK');
            $docId = null; $queueId = null;
            if ($r['kierunek'] === 'przychod') {
                $d += ['typ_dokumentu' => 'faktura_vat', 'nr_faktury' => '', 'kontrahent_nazwa' => '', 'kontrahent_nip' => '', 'description' => '',
                    'data_wystawienia' => '', 'data_sprzedazy' => '', 'kwota_netto' => '', 'stawka_vat' => '', 'kwota_vat' => '', 'kwota_brutto' => '',
                    'waluta' => 'PLN', 'termin_platnosci' => ''];
                $docId = edok_create_sales_doc($d, (string)$r['file_path'], $ref,
                    $r['source'] === 'ksef' ? 'KSeF (import faktur sprzedaży)' : $creator . ($r['source'] === 'xml' ? ' (import XML sprzedaży)' : ' (import PDF sprzedaży, OCR)'), $r['source'] === 'pdf' ? 'pdf' : 'xml');
            } elseif ($r['source'] === 'ksef') {
                $xml = (string)@file_get_contents(UPLOAD_DIR . $r['file_path']);
                db_exec("INSERT OR IGNORE INTO edok_ksef_queue (ksef_reference, invoice_number, seller_name, seller_nip, gross_value, currency, issue_date, ksef_date, created_at) VALUES (?,?,?,?,?,?,?,?,?)",
                    [$ref, $d['nr_faktury'] ?? '', $d['kontrahent_nazwa'] ?? '', $d['kontrahent_nip'] ?? '', $d['kwota_brutto'] ?? '', $d['waluta'] ?? 'PLN', $d['data_wystawienia'] ?? '', date('Y-m-d'), date('Y-m-d H:i:s')]);
                $docId = edok_ksef_create_doc(['ksef_reference' => $ref, 'invoice_number' => $d['nr_faktury'] ?? '', 'seller_name' => $d['kontrahent_nazwa'] ?? '',
                    'seller_nip' => $d['kontrahent_nip'] ?? '', 'issue_date' => $d['data_wystawienia'] ?? '', 'gross_value' => $d['kwota_brutto'] ?? '',
                    'currency' => $d['waluta'] ?? 'PLN', 'xml' => $xml]);
                db_exec("UPDATE edok_ksef_queue SET doc_id = ? WHERE ksef_reference = ?", [$docId, $ref]);
            } else {
                // Zakup z PDF/XML od razu jako dokument wydatku (polecenie 2026-11-30) — dane z odczytu, do sprawdzenia przy opisie.
                $docId = edokImportCreatePurchaseDoc($d, (string)$r['file_path'], (string)$r['source'], $creator);
            }
            if ($docId) {
                $res['doc_ids'][] = $docId;
                edokImportSuggestDekretacja($docId);
                if (function_exists('edokMonthClosed')) {
                    $ymDoc = edokMonthOfDoc((array)db_one("SELECT data_wplywu, data_wystawienia, created_at FROM edok_documents WHERE id = ?", [$docId]));
                    if (edokMonthClosed($ymDoc)) $res['closed'][$ymDoc] = true;
                }
                $dups = edokImportFindDups($d, (string)$r['kierunek'], '');
                $dups = array_filter($dups, fn($x) => $x['id'] !== $docId && $x['level'] !== 'wycofany');
                if ($dups) edok_log($docId, 'edit', '', 'w_obiegu', 'w_obiegu', 'Zaimportowano mimo ostrzeżenia o duplikacie: '
                    . implode(', ', array_map(fn($x) => $x['number'] . ' (' . $x['reason'] . ')', $dups)) . '.');
            }
            db_exec("UPDATE edok_import_staging SET status = 'zaimportowany', doc_id = ?, queue_id = ? WHERE id = ?", [$docId, $queueId, (int)$r['id']]);
        } catch (\Throwable $e) {
            $res['errors'][] = $label . ': ' . $e->getMessage();
        }
    }
    return $res;
}

// ── Duplikaty już zapisane w EODoK ─────────────────────────────────────────

/**
 * Grupy dokumentów, które wyglądają na tę samą fakturę (bez wycofanych).
 * @return list<array{kierunek:string, reason:string, docs:list<array>}>
 */
function edokImportExistingDupGroups(string $kierunek = ''): array {
    $where = "status <> 'wycofany' AND typ_dokumentu NOT IN ('lista_plac','operacja_bankowa')";
    $params = [];
    if ($kierunek !== '') { $where .= ' AND kierunek = ?'; $params[] = $kierunek; }
    $rows = db_all("SELECT id, number, kierunek, typ_dokumentu, nr_faktury, kontrahent_nazwa, kontrahent_nip, kwota_brutto, data_wystawienia, ksef_reference, status
        FROM edok_documents WHERE {$where} ORDER BY id", $params);
    $byNr = []; $byAmt = [];
    foreach ($rows as $r) {
        $nip = preg_replace('/\D/', '', (string)$r['kontrahent_nip']);
        $nr = edokImportNrNorm((string)$r['nr_faktury']);
        if ($nr !== '') $byNr[$r['kierunek'] . '|' . $nr . ($r['kierunek'] === 'wydatek' ? '|' . $nip : '')][] = $r;
        $b = edokImportMoney((string)$r['kwota_brutto']);
        if ($nip !== '' && $b !== null && $b != 0.0 && $r['data_wystawienia']) $byAmt[$r['kierunek'] . '|' . $nip . '|' . $r['data_wystawienia'] . '|' . $b][] = $r;
    }
    $groups = []; $covered = [];
    foreach ($byNr as $docs) {
        if (count($docs) < 2) continue;
        $groups[] = ['kierunek' => $docs[0]['kierunek'], 'reason' => 'ten sam numer faktury', 'docs' => $docs];
        foreach ($docs as $d) $covered[(int)$d['id']] = true;
    }
    foreach ($byAmt as $docs) {
        if (count($docs) < 2) continue;
        $new = array_filter($docs, fn($d) => !isset($covered[(int)$d['id']]));
        if (count($new) === 0) continue;
        $groups[] = ['kierunek' => $docs[0]['kierunek'], 'reason' => 'ten sam kontrahent, data i kwota brutto (różne numery)', 'docs' => $docs];
    }
    return $groups;
}

// ── Automat (agent CRON edok_ksef_auto) ────────────────────────────────────

/**
 * Pobiera z KSeF faktury sprzedaży i zakupu z ostatnich $dni dni do poczekalni, zakłada dokumenty z tych bez żadnego
 * duplikatu (w EODoK ani w paczce), a podejrzane zostawia w poczekalni do decyzji. Na koniec ponownie dopasowuje
 * operacje z wyciągów (dokument mógł dojść po imporcie wyciągu). Pozycje i dokumenty bez autora (created_by NULL).
 * @return array{lines:list<string>, docs:int, waiting:int, matched:int}
 */
function edokImportAutoRun(int $dni = 30, bool $dry = false, ?string $from = null, ?string $to = null): array {
    edokImportMigrate();
    $out = ['lines' => [], 'docs' => 0, 'waiting' => 0, 'matched' => 0];
    if (org_setting('kdok_ksef_enabled') !== '1') { $out['lines'][] = 'Integracja KSeF wyłączona — nic do pobrania.'; return $out; }
    $from = $from ?: date('Y-m-d', strtotime('-' . max(1, $dni) . ' days')); $to = $to ?: date('Y-m-d');
    $before = (int)(db_one("SELECT COALESCE(MAX(id),0) AS m FROM edok_import_staging")['m'] ?? 0);
    if ($dry) { $out['lines'][] = "Podgląd: pobrałbym faktury {$from} – {$to} (sprzedaż i zakupy)."; return $out; }
    $first = true;
    foreach (['przychod' => 'sprzedaż', 'wydatek' => 'zakupy'] as $kier => $lbl) {
        if (!$first) sleep(5);   // limit zapytań KSeF na minutę
        $first = false;
        try {
            $r = edokImportKsefFetch($from, $to, $kier);
            $out['lines'][] = "KSeF {$lbl} {$from} – {$to}: nowych {$r['staged']}, już w EODoK {$r['known']}, w poczekalni {$r['pending']}"
                . ($r['errors'] ? '; błędy: ' . implode('; ', array_slice($r['errors'], 0, 3)) : '');
        } catch (\Throwable $e) { $out['lines'][] = "KSeF {$lbl}: " . $e->getMessage(); }
    }
    edokImportDropRepeated(0);
    $clean = [];
    foreach (edokImportPending(0) as $r) {
        if ((int)$r['id'] <= $before || $r['source'] !== 'ksef' || $r['status'] !== 'nowy') continue;
        if ($r['dups'] || $r['batch_dup'] || $r['dups_info']) { $out['waiting']++; continue; }   // wycofany odpowiednik: decyzja człowieka
        $clean[] = (int)$r['id'];
    }
    if ($clean) {
        $res = edokImportCommit(0, $clean);
        $out['docs'] = count($res['doc_ids']);
        foreach ($res['errors'] as $e) $out['lines'][] = 'Nie zaimportowano: ' . $e;
    }
    require_once dirname(__DIR__, 3) . '/includes/edok_bank.php';
    $out['matched'] = edok_bank_auto_match();
    $out['lines'][] = "Założono dokumentów: {$out['docs']}, czeka w poczekalni (możliwy duplikat): {$out['waiting']}, dopasowano operacji z wyciągów: {$out['matched']}.";
    return $out;
}

/**
 * Pobieranie wstecz („sprawdzaj do tyłu”, 2026-11-30): przy każdym przebiegu agenta jeden miesiąc od
 * edok_ksef_backfill_od (domyślnie 2026-09, start EODoK; wcześniejsze faktury są w KDOK) do miesiąca sprzed okna
 * bieżącego. Kursor w edok_ksef_backfill_kursor; po dojściu do końca nic nie robi.
 * @return list<string>
 */
function edokImportKsefBackfillStep(int $dni = 30): array {
    $start = (string)org_setting('edok_ksef_backfill_od') ?: '2026-09';
    $cur = (string)org_setting('edok_ksef_backfill_kursor') ?: $start;
    $limit = date('Y-m', strtotime('-' . max(1, $dni) . ' days'));   // okno bieżące obejmuje już ten miesiąc częściowo
    if (!preg_match('/^\d{4}-\d{2}$/', $cur) || $cur > $limit) return ['Pobieranie wstecz zakończone (od ' . $start . ').'];
    $from = $cur . '-01'; $to = date('Y-m-t', strtotime($from));
    sleep(5);
    $res = edokImportAutoRun(0, false, $from, $to);
    $ok = !array_filter($res['lines'], fn($l) => str_contains($l, 'błędy:') || str_contains($l, '429'));
    if ($ok) org_setting_set('edok_ksef_backfill_kursor', date('Y-m', strtotime($from . ' +1 month')));
    return array_merge(['Pobieranie wstecz: ' . $cur . ($ok ? '' : ' (do powtórzenia w następnym przebiegu)')], $res['lines']);
}

// ── Opis po kolei ──────────────────────────────────────────────────────────

function edokImportSeqStart(array $docIds, string $label): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $docIds))));
    if (!$ids) { unset($_SESSION[EDOK_IMPORT_SEQ_KEY]); return; }
    $_SESSION[EDOK_IMPORT_SEQ_KEY] = ['ids' => $ids, 'label' => $label, 'done' => []];
}

/** Stan dla karty dokumentu $docId albo null, gdy dokument nie należy do bieżącej serii. */
function edokImportSeqState(int $docId): ?array {
    $s = $_SESSION[EDOK_IMPORT_SEQ_KEY] ?? null;
    if (!is_array($s) || empty($s['ids'])) return null;
    $pos = array_search($docId, $s['ids'], true);
    if ($pos === false) return null;
    return ['pos' => (int)$pos, 'total' => count($s['ids']), 'label' => (string)$s['label'],
        'prev' => $s['ids'][$pos - 1] ?? null, 'next' => $s['ids'][$pos + 1] ?? null, 'done' => array_map('intval', $s['done'] ?? [])];
}

function edokImportSeqMarkDone(int $docId): void {
    if (!isset($_SESSION[EDOK_IMPORT_SEQ_KEY]['ids'])) return;
    if (!in_array($docId, $_SESSION[EDOK_IMPORT_SEQ_KEY]['done'] ?? [], true)) $_SESSION[EDOK_IMPORT_SEQ_KEY]['done'][] = $docId;
}

function edokImportSeqUrl(int $docId): string {
    return APP_URL . '/edok/view.php?id=' . $docId;
}

/** Adres po „Zapisz i następny”: następny dokument serii albo — na końcu — podsumowanie na liście. */
function edokImportSeqAfterSave(int $docId): string {
    edokImportSeqMarkDone($docId);
    $st = edokImportSeqState($docId);
    if ($st && $st['next']) return edokImportSeqUrl((int)$st['next']);
    $n = $st ? $st['total'] : 0;
    unset($_SESSION[EDOK_IMPORT_SEQ_KEY]);
    flash_set('success', 'Opisano ostatni dokument z serii' . ($n ? " ({$n} dok.)" : '') . '.');
    return APP_URL . '/edok/index.php';
}

function edokImportSeqEnd(): void {
    unset($_SESSION[EDOK_IMPORT_SEQ_KEY]);
}
