<?php
/**
 * modules/edok_przeniesienia/logic/edokPrzeniesienia.php — przeniesienie kosztu dokumentu EODoK między
 * działalnością odpłatną, nieodpłatną i projektami (źródłami finansowania). Polecenie 2026-11-30.
 *
 * Zasada: dekretacja i podpisy na dokumencie zostają bez zmian. Przeniesienie to osobny wpis
 * (edok_przeniesienia): skąd, dokąd, jaka kwota brutto, uzasadnienie, kto, PIN. Bieżący podział kosztu
 * (edokPrzAlokacja) = kwota brutto na dekretacji dokumentu ± aktywne przeniesienia. Z niego korzystają
 * karta dokumentu, rejestr przeniesień i Zestawienie wydatków wg działania. Wpisu nie usuwa się,
 * można go tylko anulować z powodem (też w historii dokumentu).
 *
 * Uprawnienia: administrator albo rola EODoK „dekretacja”. Potwierdzenie PIN-em EODoK (albo aktywną sesją PIN).
 */

require_once dirname(__DIR__, 3) . '/includes/edok.php';

const EDOK_PRZ_MIN_UZASADNIENIE = 10;

function edokPrzMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS edok_przeniesienia (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id        INTEGER NOT NULL,
        rodzaj_z      TEXT    NOT NULL DEFAULT '',
        projekt_z     TEXT    NOT NULL DEFAULT '',
        rodzaj_do     TEXT    NOT NULL DEFAULT '',
        projekt_do    TEXT    NOT NULL DEFAULT '',
        kwota         REAL    NOT NULL DEFAULT 0,
        waluta        TEXT    NOT NULL DEFAULT 'PLN',
        uzasadnienie  TEXT    NOT NULL DEFAULT '',
        created_by    INTEGER,
        creator_name  TEXT    NOT NULL DEFAULT '',
        created_at    TEXT    NOT NULL DEFAULT '',
        anulowane_at  TEXT,
        anulowane_by  INTEGER,
        anulowane_kto TEXT    NOT NULL DEFAULT '',
        anulowane_powod TEXT  NOT NULL DEFAULT ''
    )");
    db()->exec("CREATE INDEX IF NOT EXISTS idx_edok_prz_doc ON edok_przeniesienia(doc_id)");
}

/** Czy bieżący użytkownik może przenosić koszty. */
function edokPrzCanMove(): bool {
    return is_admin() || edok_has_role('dekretacja');
}

/** Klucz działania: rodzaj|projekt (projekt tylko gdy ma znaczenie). */
function edokPrzKey(string $rodzaj, string $projekt): string {
    return $rodzaj . '|' . trim($projekt);
}

/** [rodzaj, projekt] z klucza. */
function edokPrzSplitKey(string $key): array {
    $p = explode('|', $key, 2);
    return [$p[0], $p[1] ?? ''];
}

/** Czytelna nazwa działania (ta sama zasada co w Zestawieniu wydatków). */
function edokPrzLabel(string $rodzaj, string $projekt): string {
    $projekt = trim($projekt);
    if ($rodzaj === '' && $projekt === '') return 'Bez działania (do dekretacji)';
    if ($rodzaj === 'rozrachunek') return 'Rozrachunek (składowa rachunków, nie koszt)';
    if ($projekt !== '') {   // kod ze słownika działań, np. „P-001 Forum Dostępności”
        require_once dirname(__DIR__, 2) . '/edok_dzialania/logic/edokDzialania.php';
        try { $projekt = edokDzLabel($projekt, $rodzaj); } catch (\Throwable $e) {}
    }
    if ($rodzaj === '') return $projekt;
    $l = EDOK_RODZAJ_DZIALALNOSCI[$rodzaj] ?? $rodzaj;
    return $projekt !== '' ? ($rodzaj === 'projekt' ? $projekt : $l . ': ' . $projekt) : $l;
}

/** Aktywne (albo wszystkie) przeniesienia dokumentu, od najstarszego. */
function edokPrzList(int $docId, bool $zAnulowanymi = false): array {
    edokPrzMigrate();
    return db_all("SELECT * FROM edok_przeniesienia WHERE doc_id = ?" . ($zAnulowanymi ? '' : " AND anulowane_at IS NULL") . " ORDER BY id", [$docId]);
}

/**
 * Bieżący podział kosztu dokumentu: klucz działania => kwota brutto (zaokrąglona do grosza, bez zer).
 * $pominId — liczy tak, jakby tego przeniesienia nie było (sprawdzenie przed anulowaniem).
 */
function edokPrzAlokacja(array $doc, ?array $lista = null, int $pominId = 0, ?array $podzial = null): array {
    $lista ??= edokPrzList((int)$doc['id']);
    // Podział dekretacji po kwocie (modules/edok_podzial) zastępuje jedną pozycję z dekretacji.
    if ($podzial === null) { require_once dirname(__DIR__, 2) . '/edok_podzial/logic/edokPodzial.php'; $podzial = edokPodzialGet((int)$doc['id']); }
    $a = [];
    if ($podzial) { foreach ($podzial as $c) { $k = edokPrzKey((string)$c['rodzaj'], (string)$c['projekt']); $a[$k] = ($a[$k] ?? 0) + (float)$c['kwota']; } }
    else $a = [edokPrzKey((string)($doc['rodzaj_dzialalnosci'] ?? ''), (string)($doc['projekt'] ?? '')) => _edok_kwota_float((string)($doc['kwota_brutto'] ?? '0'))];
    foreach ($lista as $p) {
        if ((int)$p['id'] === $pominId || !empty($p['anulowane_at'])) continue;
        $z  = edokPrzKey($p['rodzaj_z'], $p['projekt_z']);
        $do = edokPrzKey($p['rodzaj_do'], $p['projekt_do']);
        $a[$z]  = ($a[$z] ?? 0) - (float)$p['kwota'];
        $a[$do] = ($a[$do] ?? 0) + (float)$p['kwota'];
    }
    foreach ($a as $k => $v) { $a[$k] = round($v, 2); if (abs($a[$k]) < 0.005) unset($a[$k]); }
    return $a;
}

/** Podział kosztu dla wielu dokumentów naraz (jedno zapytanie): doc_id => alokacja. Tylko dokumenty z przeniesieniami. */
function edokPrzAlokacjaMany(array $docsById): array {
    edokPrzMigrate();
    if (!$docsById) return [];
    $ids = array_map('intval', array_keys($docsById));
    $rows = db_all("SELECT * FROM edok_przeniesienia WHERE anulowane_at IS NULL AND doc_id IN (" . implode(',', $ids) . ") ORDER BY id");
    $by = [];
    foreach ($rows as $r) $by[(int)$r['doc_id']][] = $r;
    require_once dirname(__DIR__, 2) . '/edok_podzial/logic/edokPodzial.php';
    $pod = edokPodzialMany($ids);
    $out = [];
    foreach (array_unique(array_merge(array_keys($by), array_keys($pod))) as $id) $out[$id] = edokPrzAlokacja($docsById[$id], $by[$id] ?? [], 0, $pod[$id] ?? []);
    return $out;
}

/** Dlaczego dokumentu nie można przenieść (albo null). */
function edokPrzDocBlocked(array $doc): ?string {
    if (in_array($doc['status'] ?? '', ['odrzucony', 'wycofany'], true)) return 'dokument jest ' . ($doc['status'] === 'odrzucony' ? 'odrzucony' : 'wycofany');
    if (($doc['kierunek'] ?? 'wydatek') === 'przychod') return 'to przychód, a przenosi się koszty';
    if (_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) <= 0) return 'dokument nie ma dodatniej kwoty brutto';
    return null;
}

/** PIN EODoK albo aktywna sesja PIN. Zwraca komunikat błędu albo null. */
function edokPrzCheckPin(int $userId, string $pin, int $docId): ?string {
    if (edok_pin_session_until($userId) > 0) return null;
    if ($pin === '') return 'Podaj PIN EdEK.';
    return edok_pin_verify_for_decision($userId, $pin, $docId, 'dekretacja');
}

/** Wspólne sprawdzenie celu i uzasadnienia. Zwraca [rodzaj_do, projekt_do, uzasadnienie] albo komunikat błędu. */
function edokPrzCel(string $rodzajDo, string $projektDo, string $uzasadnienie): array|string {
    $projektDo = mb_substr(trim($projektDo), 0, 200);
    $uzasadnienie = mb_substr(trim($uzasadnienie), 0, 1000);
    if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$rodzajDo])) return 'Wybierz, dokąd przenieść koszt.';
    if ($rodzajDo === 'projekt' && $projektDo === '') return 'Wpisz nazwę projektu albo źródła finansowania.';
    if (mb_strlen($uzasadnienie) < EDOK_PRZ_MIN_UZASADNIENIE) return 'Wpisz uzasadnienie (co najmniej ' . EDOK_PRZ_MIN_UZASADNIENIE . ' znaków).';
    return [$rodzajDo, $projektDo, $uzasadnienie];
}

/** Zapis jednego przeniesienia (bez sprawdzania PIN-u — robi to wywołujący) i wpis w historii dokumentu. */
function edokPrzInsert(array $doc, string $zKey, string $rodzajDo, string $projektDo, float $kwota, string $uzasadnienie, int $userId): int {
    [$rz, $pz] = edokPrzSplitKey($zKey);
    $u = current_user();
    $id = (int)db_insert('edok_przeniesienia', [
        'doc_id' => (int)$doc['id'], 'rodzaj_z' => $rz, 'projekt_z' => $pz, 'rodzaj_do' => $rodzajDo, 'projekt_do' => $projektDo,
        'kwota' => round($kwota, 2), 'waluta' => $doc['waluta'] ?: 'PLN', 'uzasadnienie' => $uzasadnienie,
        'created_by' => $userId, 'creator_name' => $u['name'] ?? ('uid:' . $userId), 'created_at' => date('Y-m-d H:i:s'),
    ]);
    edok_log((int)$doc['id'], 'przeniesienie', 'dekretacja', $doc['status'], $doc['status'],
        'Przeniesienie kosztu ' . number_format($kwota, 2, ',', ' ') . ' ' . ($doc['waluta'] ?: 'PLN') . ': z „' . edokPrzLabel($rz, $pz)
        . '” do „' . edokPrzLabel($rodzajDo, $projektDo) . '”. Uzasadnienie: ' . $uzasadnienie, $doc);
    return $id;
}

/**
 * Przeniesienie części albo całości kosztu jednego dokumentu.
 * $kwota null = cała kwota przypisana do działania $zKey. Zwraca komunikat błędu albo null.
 */
function edokPrzAdd(int $docId, string $zKey, string $rodzajDo, string $projektDo, ?float $kwota, string $uzasadnienie, int $userId, string $pin): ?string {
    edokPrzMigrate();
    if (!edokPrzCanMove()) return 'Przenosić koszty może administrator albo osoba z rolą „Dekretacja” w EdEK.';
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$docId]);
    if (!$doc) return 'Nie ma takiego dokumentu.';
    if ($why = edokPrzDocBlocked($doc)) return 'Nie można przenieść kosztu: ' . $why . '.';
    $cel = edokPrzCel($rodzajDo, $projektDo, $uzasadnienie);
    if (is_string($cel)) return $cel;
    [$rodzajDo, $projektDo, $uzasadnienie] = $cel;
    $alok = edokPrzAlokacja($doc);
    if (!isset($alok[$zKey]) || $alok[$zKey] <= 0) return 'Na wybranym działaniu nie ma już kosztu tego dokumentu.';
    if ($zKey === edokPrzKey($rodzajDo, $projektDo)) return 'Działanie docelowe jest takie samo jak źródłowe.';
    $kwota = $kwota === null ? $alok[$zKey] : round($kwota, 2);
    if ($kwota <= 0) return 'Kwota musi być większa od zera.';
    if ($kwota > $alok[$zKey] + 0.005) return 'Na tym działaniu jest tylko ' . number_format($alok[$zKey], 2, ',', ' ') . ' ' . ($doc['waluta'] ?: 'PLN') . '.';
    if ($err = edokPrzCheckPin($userId, $pin, $docId)) return $err;
    edokPrzInsert($doc, $zKey, $rodzajDo, $projektDo, $kwota, $uzasadnienie, $userId);
    return null;
}

/** Anulowanie przeniesienia (wpis zostaje, oznaczony jako anulowany). Zwraca komunikat błędu albo null. */
function edokPrzCancel(int $przId, int $userId, string $powod, string $pin): ?string {
    edokPrzMigrate();
    if (!edokPrzCanMove()) return 'Anulować przeniesienie może administrator albo osoba z rolą „Dekretacja” w EdEK.';
    $p = db_one("SELECT * FROM edok_przeniesienia WHERE id = ?", [$przId]);
    if (!$p || $p['anulowane_at']) return 'To przeniesienie nie istnieje albo już je anulowano.';
    $powod = mb_substr(trim($powod), 0, 500);
    if (mb_strlen($powod) < 3) return 'Wpisz powód anulowania.';
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [(int)$p['doc_id']]);
    if (!$doc) return 'Nie ma dokumentu tego przeniesienia.';
    foreach (edokPrzAlokacja($doc, null, $przId) as $k => $v) {
        if ($v < -0.005) return 'Najpierw anuluj późniejsze przeniesienie z „' . edokPrzLabel(...edokPrzSplitKey($k)) . '”, które korzysta z tej kwoty.';
    }
    if ($err = edokPrzCheckPin($userId, $pin, (int)$doc['id'])) return $err;
    $u = current_user();
    db_exec("UPDATE edok_przeniesienia SET anulowane_at = ?, anulowane_by = ?, anulowane_kto = ?, anulowane_powod = ? WHERE id = ?",
        [date('Y-m-d H:i:s'), $userId, $u['name'] ?? ('uid:' . $userId), $powod, $przId]);
    edok_log((int)$doc['id'], 'przeniesienie_anul', 'dekretacja', $doc['status'], $doc['status'],
        'Anulowano przeniesienie kosztu ' . number_format((float)$p['kwota'], 2, ',', ' ') . ' ' . $p['waluta'] . ' z „' . edokPrzLabel($p['rodzaj_z'], $p['projekt_z'])
        . '” do „' . edokPrzLabel($p['rodzaj_do'], $p['projekt_do']) . '”. Powód: ' . $powod, $doc);
    return null;
}

/**
 * Przeniesienie całego kosztu wielu dokumentów do jednego działania (jeden PIN).
 * Zwraca ['error' => ?string, 'done' => list<string>, 'skipped' => list<['label','title','reason']>] jak akcje zbiorcze (edokBulkRemember).
 */
function edokPrzBulk(array $ids, string $rodzajDo, string $projektDo, string $uzasadnienie, int $userId, string $pin): array {
    edokPrzMigrate();
    $res = ['error' => null, 'done' => [], 'skipped' => []];
    if (!edokPrzCanMove()) { $res['error'] = 'Przenosić koszty może administrator albo osoba z rolą „Dekretacja” w EdEK.'; return $res; }
    $cel = edokPrzCel($rodzajDo, $projektDo, $uzasadnienie);
    if (is_string($cel)) { $res['error'] = $cel; return $res; }
    [$rodzajDo, $projektDo, $uzasadnienie] = $cel;
    $docs = $ids ? db_all("SELECT * FROM edok_documents WHERE id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY id") : [];
    if (!$docs) { $res['error'] = 'Nie znaleziono zaznaczonych dokumentów.'; return $res; }
    if ($err = edokPrzCheckPin($userId, $pin, (int)$docs[0]['id'])) { $res['error'] = $err; return $res; }
    $cel = edokPrzKey($rodzajDo, $projektDo);
    foreach ($docs as $doc) {
        $line = ['label' => $doc['number'], 'title' => (string)($doc['kontrahent_nazwa'] ?: $doc['title'])];
        if ($why = edokPrzDocBlocked($doc)) { $res['skipped'][] = $line + ['reason' => $why]; continue; }
        $n = 0;
        foreach (edokPrzAlokacja($doc) as $k => $v) {
            if ($k === $cel || $v <= 0) continue;
            edokPrzInsert($doc, $k, $rodzajDo, $projektDo, $v, $uzasadnienie, $userId);
            $n++;
        }
        if ($n) $res['done'][] = $doc['number'] . ' ' . $line['title'] . ': przeniesiono do „' . edokPrzLabel($rodzajDo, $projektDo) . '”';
        else    $res['skipped'][] = $line + ['reason' => 'koszt jest już w tym działaniu'];
    }
    return $res;
}

/** Projekty używane w EODoK (podpowiedzi w polu „projekt”). */
function edokPrzProjekty(): array {
    edokPrzMigrate();
    $a = array_column(db_all("SELECT DISTINCT TRIM(projekt) AS p FROM edok_documents WHERE TRIM(projekt) <> ''
                              UNION SELECT DISTINCT TRIM(projekt_do) FROM edok_przeniesienia WHERE TRIM(projekt_do) <> ''"), 'p');
    natcasesort($a);
    return array_values($a);
}

// ── Wydruki dla księgowej (dla_ksiegowego.php, PDF rozliczenia miesiąca) ──

/** Podział kosztu po przeniesieniach jako tekst („A: 10,00; B: 62,57 PLN”) albo '' gdy koszt jest tam, gdzie dekretacja. */
function edokPrzPodzialTekst(array $doc): string {
    if (($doc['kierunek'] ?? 'wydatek') === 'przychod') return '';
    $a = edokPrzAlokacja($doc);
    $base = edokPrzKey((string)($doc['rodzaj_dzialalnosci'] ?? ''), (string)($doc['projekt'] ?? ''));
    if (count($a) === 1 && array_key_first($a) === $base) return '';
    if (!edokPrzList((int)$doc['id'])) return '';
    $o = [];
    foreach ($a as $k => $v) $o[] = edokPrzLabel(...edokPrzSplitKey($k)) . ': ' . number_format($v, 2, ',', ' ');
    return implode('; ', $o) . ' ' . ($doc['waluta'] ?: 'PLN');
}

/**
 * Przeniesienia zapisane albo anulowane w okresie [$od, $do] (daty RRRR-MM-DD), z numerem dokumentu.
 * Anulowanie w okresie przeniesienia z wcześniejszego okresu też jest na liście (księgowa musi je odwrócić).
 */
function edokPrzOkres(string $od, string $do): array {
    edokPrzMigrate();
    return db_all("SELECT p.*, d.number, d.kontrahent_nazwa, d.nr_faktury
                     FROM edok_przeniesienia p LEFT JOIN edok_documents d ON d.id = p.doc_id
                    WHERE substr(p.created_at,1,10) BETWEEN ? AND ? OR substr(COALESCE(p.anulowane_at,''),1,10) BETWEEN ? AND ?
                    ORDER BY p.created_at, p.id", [$od, $do, $od, $do]);
}

/** Opis stanu wpisu z okresu: aktywne / anulowane (kiedy). */
function edokPrzStanTekst(array $p): string {
    return empty($p['anulowane_at']) ? 'obowiązuje' : 'anulowane ' . date('d.m.Y', strtotime($p['anulowane_at'])) . ' (' . $p['anulowane_powod'] . ')';
}

/** Sekcja HTML (mPDF) „Przeniesienia kosztów w okresie”; '' gdy nie ma wpisów. */
function edokPrzPdfSection(string $od, string $do): string {
    $rows = edokPrzOkres($od, $do);
    if (!$rows) return '';
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
    $h = '<h2>Przeniesienia kosztów w okresie (' . count($rows) . ')</h2>'
       . '<p>Dekretacja na dokumencie się nie zmienia. Koszt przenosi osobny wpis zatwierdzony PIN-em: zaksięguj przeksięgowanie z działania „Skąd” na „Dokąd”. Anulowany wpis odwróć.</p>'
       . '<table><thead><tr><th>Data</th><th>Nr EdEK</th><th>Kontrahent / nr faktury</th><th>Skąd</th><th>Dokąd</th><th class="r">Kwota brutto</th><th>Uzasadnienie</th><th>Kto</th><th>Stan</th></tr></thead><tbody>';
    foreach ($rows as $p) {
        $h .= '<tr><td>' . $e(date('d.m.Y', strtotime($p['created_at']))) . '</td><td>' . $e($p['number']) . '</td><td>' . $e($p['kontrahent_nazwa']) . ($p['nr_faktury'] ? '<br>' . $e($p['nr_faktury']) : '') . '</td>'
            . '<td>' . $e(edokPrzLabel($p['rodzaj_z'], $p['projekt_z'])) . '</td><td>' . $e(edokPrzLabel($p['rodzaj_do'], $p['projekt_do'])) . '</td>'
            . '<td class="r">' . number_format((float)$p['kwota'], 2, ',', ' ') . ' ' . $e($p['waluta']) . '</td><td>' . $e($p['uzasadnienie']) . '</td><td>' . $e($p['creator_name']) . '</td><td>' . $e(edokPrzStanTekst($p)) . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

/** Arkusz Excel (format edok_xlsx) z przeniesieniami okresu albo null. */
function edokPrzSheet(string $od, string $do): ?array {
    $rows = edokPrzOkres($od, $do);
    if (!$rows) return null;
    return ['cols' => ['Data', 'Nr EdEK', 'Kontrahent', 'Nr faktury', 'Skąd', 'Dokąd', 'Kwota brutto', 'Waluta', 'Uzasadnienie', 'Kto', 'Stan'],
        'num' => [6], 'sum' => false, 'widths' => [12, 18, 30, 18, 30, 30, 14, 8, 40, 20, 30],
        'rows' => array_map(fn($p) => [date('Y-m-d', strtotime($p['created_at'])), (string)$p['number'], (string)$p['kontrahent_nazwa'], (string)$p['nr_faktury'],
            edokPrzLabel($p['rodzaj_z'], $p['projekt_z']), edokPrzLabel($p['rodzaj_do'], $p['projekt_do']), (float)$p['kwota'], $p['waluta'],
            $p['uzasadnienie'], $p['creator_name'], edokPrzStanTekst($p)], $rows)];
}
