<?php
/**
 * modules/edok_import/logic/edokMonth.php — „Rozlicz miesiąc”: zbieranie dokumentów za miesiąc (pliki, KSeF), wgranie
 * wyciągów i dopasowanie operacji do dokumentów (polecenie 2026-11-30: „zbieraj pliki i dopasowuj potem do wyciągów”).
 * Miesiąc dokumentu = COALESCE(data wpływu, data wystawienia, data dodania), jak filtr miesiąca na liście EODoK.
 */

require_once __DIR__ . '/edokImport.php';
require_once dirname(__DIR__, 3) . '/includes/edok_bank.php';

function edokMonthValid(string $ym): bool { return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym); }

/** Domyślny miesiąc do rozliczenia: do 15. dnia poprzedni, potem bieżący. */
function edokMonthDefault(): string {
    return (int)date('j') <= 15 ? date('Y-m', strtotime(date('Y-m-01') . ' -1 month')) : date('Y-m');
}

function edokMonthRange(string $ym): array { return [$ym . '-01', date('Y-m-t', strtotime($ym . '-01'))]; }

function edokMonthLabel(string $ym): string {
    $m = ['01' => 'styczeń', '02' => 'luty', '03' => 'marzec', '04' => 'kwiecień', '05' => 'maj', '06' => 'czerwiec', '07' => 'lipiec',
          '08' => 'sierpień', '09' => 'wrzesień', '10' => 'październik', '11' => 'listopad', '12' => 'grudzień'];
    return ($m[substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4);
}

/**
 * Stan miesiąca: dokumenty, operacje z wyciągów i to, co zostało do dopasowania.
 * @return array{docs:int, in:float, out:float, tx:int, tx_done:int, tx_open:list<array>, docs_open:list<array>, staging:int, queue:int}
 */
function edokMonthState(string $ym): array {
    [$from, $to] = edokMonthRange($ym);
    $mies = "substr(COALESCE(NULLIF(d.data_wplywu,''), NULLIF(d.data_wystawienia,''), d.created_at), 1, 7) = ?";
    $docs = db_all("SELECT d.* FROM edok_documents d WHERE {$mies} AND d.status NOT IN ('odrzucony','wycofany')", [$ym]);
    $st = ['docs' => count($docs), 'in' => 0.0, 'out' => 0.0, 'tx' => 0, 'tx_done' => 0, 'tx_open' => [], 'docs_open' => [], 'staging' => 0, 'queue' => 0,
           'to_describe' => [], 'in_flow' => 0];
    // Do opisania: w obiegu i bez dekretacji (rodzaju działalności) — tak wyglądają dokumenty z importu i automatu.
    foreach ($docs as $d) {
        if ($d['status'] === 'w_obiegu') $st['in_flow']++;
        if ($d['status'] !== 'w_obiegu') continue;
        $bez = trim((string)$d['rodzaj_dzialalnosci']) === '';
        // podpowiedziana dekretacja (edokImportSuggestDekretacja) — do sprawdzenia, dopóki nie ma decyzji na etapie merytorycznym
        $auto = !$bez && db_one("SELECT 1 FROM edok_events WHERE doc_id = ? AND event_type = 'dekretacja_auto' LIMIT 1", [(int)$d['id']])
            && !db_one("SELECT 1 FROM edok_steps WHERE doc_id = ? AND step_key = 'meryt' AND status IN ('ok','uwagi','odrzucono') LIMIT 1", [(int)$d['id']]);
        if ($bez || $auto) { $d['_dekretacja_auto'] = $auto; $st['to_describe'][] = $d; }
    }
    foreach ($docs as $d) {
        $kw = _edok_kwota_float((string)$d['kwota_brutto']);
        if (($d['kierunek'] ?? 'wydatek') === 'przychod') $st['in'] += $kw; else $st['out'] += $kw;
    }
    foreach (db_all("SELECT * FROM edok_bank_tx WHERE data_waluty BETWEEN ? AND ? ORDER BY data_waluty, id", [$from, $to]) as $t) {
        $st['tx']++;
        if ($t['doc_id'] || $t['ignored'] || !empty($t['transfer_id'])) { $st['tx_done']++; continue; }
        $st['tx_open'][] = $t;
    }
    // Dokumenty miesiąca, do których nie ma jeszcze operacji z wyciągu (bez opłaconych inaczej i zapłaconych przed akceptacją).
    foreach ($docs as $d) {
        if (!in_array($d['status'], ['w_obiegu', 'zaakceptowany'], true)) continue;
        if (!empty($d['zaplacono_przed']) || ($d['status_platnosci'] ?? '') === 'oplacony') continue;
        if (in_array($d['typ_dokumentu'], ['lista_plac'], true)) continue;
        if (db_one("SELECT 1 FROM edok_bank_tx WHERE doc_id = ? LIMIT 1", [(int)$d['id']])) continue;
        $st['docs_open'][] = $d;
    }
    try { $st['staging'] = (int)(db_one("SELECT COUNT(*) n FROM edok_import_staging WHERE status IN ('nowy','blad')")['n'] ?? 0); } catch (\Throwable $e) {}
    try { $st['queue'] = function_exists('edok_queue_count') ? edok_queue_count() : 0; } catch (\Throwable $e) {}
    return $st;
}

/** Wgranie plików wyciągów (MT940/Elixir) z $_FILES[$field] + automatyczne dopasowanie. */
function edokMonthStatements(array $files, int $userId): array {
    $raws = []; $errors = [];
    foreach ((array)($files['tmp_name'] ?? []) as $k => $tmp) {
        if ($tmp === '' || !is_uploaded_file($tmp)) continue;
        if ((int)($files['size'][$k] ?? 0) > 5 * 1024 * 1024) { $errors[] = (string)$files['name'][$k] . ': większy niż 5 MB'; continue; }
        $raws[] = (string)file_get_contents($tmp);
    }
    if (!$raws) return ['added' => 0, 'duplicates' => 0, 'matched' => 0, 'errors' => $errors ?: ['Wybierz plik wyciągu.']];
    $parsed = edok_bank_parse_files($raws);
    if (!$parsed['transactions']) return ['added' => 0, 'duplicates' => 0, 'matched' => 0, 'errors' => ['W plikach nie ma operacji (MT940 albo Elixir-0).']];
    $r = edok_bank_import($parsed, $userId);
    return ['added' => $r['added'], 'duplicates' => $r['duplicates'], 'matched' => edok_bank_auto_match(), 'errors' => $errors];
}

/** Czy treść to wyciąg bankowy (MT940 albo Elixir-0), a nie faktura. */
function edokMonthIsStatement(string $raw, string $ext): bool {
    if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'xml'], true)) return false;
    $head = ltrim(substr($raw, 0, 4000));
    return str_contains($head, ':61:') || str_starts_with($head, ':20:') || preg_match('/^\d{3},\d{8},/m', $head) === 1;
}

/**
 * Jeden plik z pola „Wrzuć pliki za miesiąc”: wyciąg (MT940/Elixir) → zapis operacji i dopasowanie,
 * faktura (PDF/JPG/PNG przez OCR, XML bez OCR) → poczekalnia z kontrolą duplikatów.
 * @return array{ok:bool, kind:string, msg:string}
 */
function edokMonthFile(array $file, int $userId): array {
    $name = (string)($file['name'] ?? '');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'kind' => '', 'msg' => 'nie przesłano pliku'];
    $raw = (string)@file_get_contents((string)$file['tmp_name']);
    if (edokMonthIsStatement($raw, $ext)) {
        $parsed = edok_bank_parse_files([$raw]);
        if (!$parsed['transactions']) return ['ok' => false, 'kind' => 'wyciag', 'msg' => 'wyciąg bez operacji'];
        $r = edok_bank_import($parsed, $userId);
        $m = edok_bank_auto_match();
        return ['ok' => true, 'kind' => 'wyciag', 'msg' => "wyciąg: nowych operacji {$r['added']}, już zapisanych {$r['duplicates']}, dopasowano {$m}"];
    }
    $r = edokImportPdfStage($file, 'auto', ($_POST['split'] ?? '1') === '1');
    if (!$r['ok']) return ['ok' => false, 'kind' => 'faktura', 'msg' => (string)($r['error'] ?? 'błąd odczytu')];
    if (!empty($r['pending'])) return ['ok' => true, 'kind' => 'faktura', 'msg' => 'PDF ma ' . $r['pages'] . ' ' . edokMonthStrony((int)$r['pages']) . ', każda to osobna faktura', 'pending' => $r['pending']];
    $row = db_one("SELECT kierunek, data_json FROM edok_import_staging WHERE id = ?", [(int)$r['id']]);
    $d = json_decode((string)($row['data_json'] ?? '{}'), true) ?: [];
    return ['ok' => true, 'kind' => 'faktura', 'msg' => (($row['kierunek'] ?? '') === 'przychod' ? 'sprzedaż' : 'zakup') . ' ' . ($d['nr_faktury'] ?? '') . ' · ' . ($d['kontrahent_nazwa'] ?? '')];
}

/** Odmiana „strona”: 1 strona, 2–4 strony (bez 12–14), 5 stron. */
function edokMonthStrony(int $n): string {
    if ($n === 1) return 'strona';
    return ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? 'strony' : 'stron';
}

// ── Zamknięcie miesiąca ────────────────────────────────────────────────────

function edokMonthClosed(string $ym): ?array {
    if (!edokMonthValid($ym)) return null;
    try { return db_one("SELECT * FROM edok_month_close WHERE ym = ?", [$ym]); } catch (\Throwable $e) { return null; }
}

/** Miesiąc dokumentu (jak filtr listy): data wpływu, potem wystawienia, potem dodania. */
function edokMonthOfDoc(array $d): string {
    foreach (['data_wplywu', 'data_wystawienia', 'created_at'] as $k) if (!empty($d[$k])) return substr((string)$d[$k], 0, 7);
    return date('Y-m');
}

/** Zamyka miesiąc: zapis kto/kiedy, podsumowanie i PDF. Zwraca ścieżkę PDF (względną do UPLOAD_DIR). */
function edokMonthClose(string $ym, array $user, string $override = '', int $blokady = 0): string {
    $st = edokMonthState($ym);
    $sum = ['docs' => $st['docs'], 'in' => round($st['in'], 2), 'out' => round($st['out'], 2), 'tx' => $st['tx'], 'tx_done' => $st['tx_done'],
            'tx_open' => count($st['tx_open']), 'docs_open' => count($st['docs_open']), 'to_describe' => count($st['to_describe']), 'in_flow' => $st['in_flow']]
         + ($override !== '' ? ['zamkniete_mimo_brakow' => $blokady, 'powod' => $override] : []);
    $pdf = edokMonthPdf($ym, $user['name'] ?? '');
    db_exec("INSERT OR REPLACE INTO edok_month_close (ym, closed_by, closed_name, closed_at, summary_json, pdf_path, sent_to, sent_at) VALUES (?,?,?,?,?,?,'','')",
        [$ym, (int)($user['id'] ?? 0) ?: null, (string)($user['name'] ?? ''), date('Y-m-d H:i:s'), json_encode($sum), $pdf]);
    require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
    audit_log('edok.month_close', ['ym' => $ym] + $sum, (int)($user['id'] ?? 0) ?: null);
    return $pdf;
}

function edokMonthReopen(string $ym, array $user): void {
    db_exec("DELETE FROM edok_month_close WHERE ym = ?", [$ym]);
    require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
    audit_log('edok.month_reopen', ['ym' => $ym], (int)($user['id'] ?? 0) ?: null);
}

/** PDF podsumowania miesiąca (mPDF): stan, dokumenty, operacje bez dokumentu, dokumenty bez operacji. Zwraca ścieżkę względną. */
function edokMonthPdf(string $ym, string $who = ''): string {
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    $st = edokMonthState($ym);
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
    $f = fn(float $v) => number_format(round($v, 2), 2, ',', ' ');
    [$from, $to] = edokMonthRange($ym);
    $docs = db_all("SELECT * FROM edok_documents WHERE substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 7) = ? AND status NOT IN ('odrzucony','wycofany') ORDER BY kierunek DESC, number", [$ym]);
    $rows = '';
    foreach ($docs as $d) {
        $paid = db_one("SELECT 1 FROM edok_bank_tx WHERE doc_id = ? LIMIT 1", [(int)$d['id']]) ? 'tak' : (($d['status_platnosci'] ?? '') === 'oplacony' || !empty($d['zaplacono_przed']) ? 'inaczej' : 'nie');
        $rows .= '<tr><td>' . $e($d['number']) . '</td><td>' . (($d['kierunek'] ?? '') === 'przychod' ? 'przychód' : 'wydatek') . '</td><td>' . $e($d['kontrahent_nazwa']) . '</td><td>'
            . $e($d['nr_faktury']) . '</td><td class="r">' . $e($d['kwota_brutto']) . ' ' . $e($d['waluta'] ?: 'PLN') . '</td><td>' . $e(EDOK_STATUSES[$d['status']]['label'] ?? $d['status']) . '</td><td>' . $paid . '</td></tr>';
    }
    $txRows = '';
    foreach ($st['tx_open'] as $t) $txRows .= '<tr><td>' . $e($t['data_waluty']) . '</td><td class="r">' . ($t['znak'] === 'C' ? '+' : '−') . $f((float)$t['kwota']) . '</td><td>' . $e($t['kontrahent_nazwa']) . '</td><td>' . $e(mb_substr((string)$t['tytul'], 0, 80)) . '</td></tr>';
    $html = '<style>body{font-family:dejavusans;font-size:9pt}h1{font-size:15pt;margin:0 0 4pt}h2{font-size:11pt;margin:12pt 0 4pt}table{width:100%;border-collapse:collapse}th,td{border:0.5pt solid #999;padding:2pt 3pt;vertical-align:top}th{background:#eee;text-align:left}.r{text-align:right;white-space:nowrap}.m{color:#555}</style>'
        . '<h1>Rozliczenie miesiąca: ' . $e(edokMonthLabel($ym)) . '</h1>'
        . '<p class="m">' . $e(ORG_NAME) . ' · wygenerowano ' . date('d.m.Y H:i') . ($who !== '' ? ' · ' . $e($who) : '') . '</p>'
        . '<p>Dokumentów: <b>' . $st['docs'] . '</b> · przychody: <b>' . $f($st['in']) . ' zł</b> · wydatki: <b>' . $f($st['out']) . ' zł</b> · operacje z wyciągów rozliczone: <b>' . $st['tx_done'] . ' z ' . $st['tx'] . '</b>'
        . ' · w obiegu: <b>' . $st['in_flow'] . '</b> · bez operacji z wyciągu: <b>' . count($st['docs_open']) . '</b></p>'
        . (function () use ($ym, $e, $f) {
            require_once __DIR__ . '/edokChecks.php';
            $r = '';
            foreach (edokMonthByProject($ym) as $p) $r .= '<tr><td>' . ($p['kierunek'] === 'przychod' ? 'przychody' : 'wydatki') . '</td><td>' . $e($p['rodzaj']) . '</td><td>' . $e($p['projekt'] ?: '—') . '</td><td class="r">' . $p['n'] . '</td><td class="r">' . $f($p['suma']) . ' zł</td></tr>';
            return '<h2>Według rodzaju działalności i projektu</h2><table><thead><tr><th>Kierunek</th><th>Rodzaj działalności</th><th>Projekt</th><th>Dok.</th><th>Suma brutto</th></tr></thead><tbody>' . ($r ?: '<tr><td colspan="5">brak</td></tr>') . '</tbody></table>';
        })()
        . (function () use ($from, $to) {   // przeniesienia kosztu między działaniami zapisane albo anulowane w miesiącu
            require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
            return edokPrzPdfSection(substr((string)$from, 0, 10), substr((string)$to, 0, 10));
        })()
        . '<h2>Dokumenty</h2><table><thead><tr><th>Numer</th><th>Rodzaj</th><th>Kontrahent</th><th>Nr faktury</th><th>Brutto</th><th>Status</th><th>Zapłata z wyciągu</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="7">brak</td></tr>') . '</tbody></table>'
        . '<h2>Operacje z wyciągów bez dokumentu (' . count($st['tx_open']) . ')</h2><table><thead><tr><th>Data</th><th>Kwota</th><th>Kontrahent</th><th>Tytuł</th></tr></thead><tbody>' . ($txRows ?: '<tr><td colspan="4">brak</td></tr>') . '</tbody></table>';
    $mp = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4-L', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 10, 'tempDir' => rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp']);
    $mp->WriteHTML($html);
    $dir = UPLOAD_DIR . 'edok_month/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $rel = 'edok_month/rozliczenie_' . $ym . '_' . date('Ymd_His') . '.pdf';
    $mp->Output(UPLOAD_DIR . $rel, \Mpdf\Output\Destination::FILE);
    return $rel;
}

/** Wysyłka podsumowania (PDF w załączniku) przez kolejkę e-maili. */
function edokMonthSend(string $ym, string $email, array $user): void {
    require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
    $c = edokMonthClosed($ym);
    $pdf = $c && $c['pdf_path'] !== '' && is_file(UPLOAD_DIR . $c['pdf_path']) ? $c['pdf_path'] : edokMonthPdf($ym, (string)($user['name'] ?? ''));
    $label = edokMonthLabel($ym);
    $html = '<p>' . edokMonthMailText($ym) . '</p>'
        . '<p>' . htmlspecialchars((string)($user['name'] ?? '')) . '<br>' . htmlspecialchars(ORG_NAME) . '</p>';
    mail_queue_add($email, '', 'Rozliczenie miesiąca ' . $label . ' (EODoK)', $html, '', 'edok_month', null, '', true,
        [['path' => $pdf, 'name' => 'rozliczenie_' . $ym . '.pdf', 'mime' => 'application/pdf', 'size' => (int)@filesize(UPLOAD_DIR . $pdf)]]);
    db_exec("UPDATE edok_month_close SET sent_to = ?, sent_at = ? WHERE ym = ?", [$email, date('Y-m-d H:i:s'), $ym]);
    require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
    audit_log('edok.month_send', ['ym' => $ym, 'to' => $email], (int)($user['id'] ?? 0) ?: null);
}

// ── Codzienne podsumowanie (agent CRON edok_digest) ───────────────────────

/** Adresy z ustawienia (po przecinku), tylko poprawne. */
function edokEmails(string $key): array {
    return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)org_setting($key))), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
}

/** Stan EODoK do porannego e-maila. @return array{lines:list<string>, any:bool} */
function edokDigest(): array {
    $since = date('Y-m-d H:i:s', strtotime('-1 day'));
    $n = fn(string $sql, array $p = []) => (int)(db_one($sql, $p)['n'] ?? 0);
    $new = $n("SELECT COUNT(*) n FROM edok_documents WHERE created_at >= ?", [$since]);
    $opis = $n("SELECT COUNT(*) n FROM edok_documents WHERE status = 'w_obiegu' AND rodzaj_dzialalnosci = ''");
    $obieg = $n("SELECT COUNT(*) n FROM edok_documents WHERE status = 'w_obiegu'");
    $tx = function_exists('edok_bank_unassigned_count') ? edok_bank_unassigned_count() : 0;
    $staging = 0; try { $staging = $n("SELECT COUNT(*) n FROM edok_import_staging WHERE status IN ('nowy','blad','ocr')"); } catch (\Throwable $e) {}
    $queue = function_exists('edok_queue_count') ? edok_queue_count() : 0;
    require_once __DIR__ . '/edokChecks.php';
    $due = edokDueSoon(3, 10);
    $po = count(array_filter($due, fn($d) => $d['termin_platnosci'] < date('Y-m-d')));
    $lines = ["Do zapłaty w ciągu 3 dni albo po terminie: " . count($due) . ($po ? " (po terminie: {$po})" : '')];
    foreach ($due as $d) $lines[] = '  • ' . $d['number'] . ' · ' . mb_substr((string)$d['kontrahent_nazwa'], 0, 40) . ' · ' . $d['kwota_brutto'] . ' ' . ($d['waluta'] ?: 'PLN') . ' · termin ' . date('d.m', strtotime($d['termin_platnosci']));
    $lines = array_merge($lines, ["Nowe dokumenty w ostatniej dobie: {$new}", "Do opisania (bez dekretacji): {$opis}", "W obiegu akceptacji: {$obieg}",
              "Zaakceptowane, niewpisane do UEPIK: " . (function () { require_once dirname(__DIR__, 2) . '/edok_uepik/logic/edokUepik.php'; return edokUepikPendingCount(); })(),
              "Operacje z wyciągów bez dokumentu: {$tx}", "W poczekalni importu: {$staging}", "Skany w kolejce do opisu: {$queue}"]);
    return ['lines' => $lines, 'any' => ($new + $opis + $tx + $staging + $queue + count($due)) > 0];
}

/** Treść e-maila do księgowej (pokazywana w kreatorze przed wysłaniem). */
function edokMonthMailText(string $ym): string {
    return 'W załączniku podsumowanie rozliczenia miesiąca ' . htmlspecialchars(edokMonthLabel($ym)) . ' z EODoK: dokumenty, sumy przychodów i wydatków oraz operacje z wyciągów bez dokumentu.';
}
