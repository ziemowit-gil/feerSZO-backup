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
        if ($d['status'] === 'w_obiegu' && trim((string)$d['rodzaj_dzialalnosci']) === '') $st['to_describe'][] = $d;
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
