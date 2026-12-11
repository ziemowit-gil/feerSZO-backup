<?php
/**
 * Analiza ryzyka czynności przetwarzania (prawdopodobieństwo 1–5 × skutek 1–5) i katalog środków
 * technicznych i organizacyjnych (TOMs, art. 32 RODO) powiązany z czynnościami.
 */

/** Podstawy z art. 9 ust. 2 RODO (dane szczególnych kategorii, np. niepełnosprawność). */
const RODO_ART9 = [
    '9.2.a' => 'art. 9 ust. 2 lit. a — wyraźna zgoda',
    '9.2.b' => 'art. 9 ust. 2 lit. b — prawo pracy i zabezpieczenia społecznego',
    '9.2.c' => 'art. 9 ust. 2 lit. c — żywotne interesy osoby',
    '9.2.d' => 'art. 9 ust. 2 lit. d — działalność fundacji wobec członków i osób w stałym kontakcie',
    '9.2.f' => 'art. 9 ust. 2 lit. f — ustalenie, dochodzenie lub obrona roszczeń',
    '9.2.g' => 'art. 9 ust. 2 lit. g — ważny interes publiczny (przepis prawa)',
    '9.2.h' => 'art. 9 ust. 2 lit. h — opieka zdrowotna lub zabezpieczenie społeczne',
    '9.2.j' => 'art. 9 ust. 2 lit. j — archiwizacja, badania, statystyka',
];

const RODO_RISK_P = [1 => 'rzadkie (raz na kilka lat)', 2 => 'mało prawdopodobne', 3 => 'możliwe', 4 => 'prawdopodobne', 5 => 'niemal pewne'];
const RODO_RISK_S = [1 => 'znikomy (niewielka niedogodność)', 2 => 'ograniczony', 3 => 'istotny (np. strata finansowa, stres)', 4 => 'poważny (np. dyskryminacja, utrata zdrowia)', 5 => 'krytyczny (trwałe, nieodwracalne)'];

/** Poziom ryzyka: [klucz, etykieta, klasa Bootstrap]. Etykieta zawsze w tekście — kolor tylko wspiera. */
function rodoRiskLevel(?int $p, ?int $s): array {
    if (!$p || !$s) return ['brak', 'nieocenione', 'text-bg-light border'];
    $w = $p * $s;
    return match (true) {
        $w <= 4  => ['niskie', 'niskie', 'text-bg-success'],
        $w <= 9  => ['srednie', 'średnie', 'text-bg-info'],
        $w <= 15 => ['wysokie', 'wysokie', 'text-bg-warning'],
        default  => ['krytyczne', 'bardzo wysokie', 'text-bg-danger'],
    };
}

function rodoRiskText(?int $p, ?int $s): string {
    if (!$p || !$s) return 'nieocenione';
    return 'P' . $p . ' × S' . $s . ' = ' . ($p * $s) . ' (' . rodoRiskLevel($p, $s)[1] . ')';
}

function rodoArt9Text(string $csv): string {
    $k = array_filter(explode(',', $csv));
    return implode('; ', array_map(fn($x) => RODO_ART9[$x] ?? $x, $k));
}

const RODO_TOM_STATUS = ['wdrozony' => 'wdrożony', 'czesciowo' => 'wdrożony częściowo', 'planowany' => 'planowany'];

/** Migracja: kolumny ryzyka w rodo_activities + tabele TOMs. Wołana z rodoMigrate(). */
function rodoRiskMigrate(PDO $db): void {
    $have = array_column($db->query("PRAGMA table_info(rodo_activities)")->fetchAll(), 'name');
    foreach (['ryzyko_p' => 'INTEGER', 'ryzyko_s' => 'INTEGER', 'ryzyko_opis' => "TEXT NOT NULL DEFAULT ''", 'podstawa_art9' => "TEXT NOT NULL DEFAULT ''", 'retencja_mies' => 'INTEGER'] as $c => $t) {
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE rodo_activities ADD COLUMN $c $t");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS rodo_toms (
        id INTEGER PRIMARY KEY AUTOINCREMENT, nazwa TEXT NOT NULL, typ TEXT NOT NULL DEFAULT 'techniczny', opis TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'wdrozony', odpowiedzialny TEXT NOT NULL DEFAULT '', przeglad_at TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE IF NOT EXISTS rodo_activity_toms (
        activity_id INTEGER NOT NULL, tom_id INTEGER NOT NULL, PRIMARY KEY (activity_id, tom_id))");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_rodo_activity_toms_tom ON rodo_activity_toms(tom_id)");
}

/** Katalog startowy (raz, gdy pusty) i powiązania z czynnościami wg formy zbioru i szyfrowania. */
function rodoSeedToms(): void {
    if ((int)(db_one("SELECT COUNT(*) c FROM rodo_toms")['c'] ?? 0) > 0) return;
    $T = [
        // [nazwa, typ, opis, dla: all|elektr|papier|szyfr]
        ['Kontrola dostępu wg ról i uprawnień', 'techniczny', 'Role i uprawnienia modułowe w SZO; dostęp tylko w zakresie zadań', 'all'],
        ['Uwierzytelnianie dwuskładnikowe (2FA / WebAuthn)', 'techniczny', 'Kod SMS/TOTP lub klucz sprzętowy przy logowaniu', 'elektr'],
        ['Szyfrowanie transmisji (HTTPS/TLS)', 'techniczny', 'Cały ruch do SZO szyfrowany', 'elektr'],
        ['Szyfrowanie pól wrażliwych w bazie (AES-256-GCM)', 'techniczny', 'modules/field_crypto — PESEL, dokumenty, rachunki, dane RPTS', 'szyfr'],
        ['Maskowanie PESEL z dziennikiem odsłonięć', 'techniczny', 'Widoki pokazują 6 cyfr; odsłonięcie zapisuje niezmienny dziennik rodo_audit', 'szyfr'],
        ['Dziennik zdarzeń i dostępu (audit log)', 'techniczny', 'audit_logs + niezmienny rodo_audit.sqlite', 'all'],
        ['Kopie zapasowe szyfrowane, kopia zdalna', 'techniczny', 'Co 4 h przyrostowo, kopia zdalna SFTP, test integralności', 'elektr'],
        ['Retencja i anonimizacja danych', 'techniczny', 'Reguły retencji, anonimizacja po terminie lub na wniosek', 'all'],
        ['Upoważnienia do przetwarzania danych', 'organizacyjny', 'Imienne upoważnienia z ewidencją (art. 29)', 'all'],
        ['Szkolenia z ochrony danych', 'organizacyjny', 'Szkolenie przy wdrożeniu i okresowe', 'all'],
        ['Polityka bezpieczeństwa i zasady pracy', 'organizacyjny', 'Akceptowana przez pracowników i wolontariuszy', 'all'],
        ['Umowy powierzenia z podmiotami przetwarzającymi', 'organizacyjny', 'Art. 28 — dla dostawców usług', 'elektr'],
        ['Zamykane szafy i pomieszczenia', 'organizacyjny', 'Dokumenty papierowe w zamykanych szafach, klucze u wyznaczonych osób', 'papier'],
        ['Zasada czystego biurka i ekranu', 'organizacyjny', 'Brak dokumentów na biurkach, blokada ekranu', 'all'],
        ['Niszczenie dokumentów (niszczarka, protokół brakowania)', 'organizacyjny', 'Kopie robocze w niszczarce; akta po terminie — protokół brakowania', 'papier'],
        ['Procedura obsługi naruszeń (72 h)', 'organizacyjny', 'Rejestr naruszeń, ocena ryzyka, zgłoszenie do UODO', 'all'],
    ];
    $ids = [];
    foreach ($T as [$n, $t, $o, $dla]) $ids[$dla][] = (int)db_insert('rodo_toms', ['nazwa' => $n, 'typ' => $t, 'opis' => $o, 'status' => 'wdrozony']);
    foreach (db_all("SELECT id, forma, zbior FROM rodo_activities") as $a) {
        $set = $ids['all'] ?? [];
        if ($a['forma'] !== 'papierowa') $set = array_merge($set, $ids['elektr'] ?? []);
        if ($a['forma'] !== 'elektroniczna') $set = array_merge($set, $ids['papier'] ?? []);
        if (defined('RODO_SZYFROWANIE') && isset(RODO_SZYFROWANIE[$a['zbior']])) $set = array_merge($set, $ids['szyfr'] ?? []);
        foreach (array_unique($set) as $tid) db_exec("INSERT OR IGNORE INTO rodo_activity_toms (activity_id, tom_id) VALUES (?, ?)", [(int)$a['id'], $tid]);
    }
}

/** [activity_id => [tom...]] */
function rodoActivityTomsMap(): array {
    $m = [];
    foreach (db_all("SELECT at.activity_id, t.* FROM rodo_activity_toms at JOIN rodo_toms t ON t.id = at.tom_id ORDER BY t.typ DESC, t.nazwa") as $r) $m[(int)$r['activity_id']][] = $r;
    return $m;
}

function rodoSaveActivityToms(int $activityId, array $tomIds): void {
    db_exec("DELETE FROM rodo_activity_toms WHERE activity_id = ?", [$activityId]);
    foreach (array_unique(array_filter(array_map('intval', $tomIds))) as $t) db_exec("INSERT OR IGNORE INTO rodo_activity_toms (activity_id, tom_id) VALUES (?, ?)", [$activityId, $t]);
}

/** Czynności z listą środków (toms_txt) — do raportów. */
function rodoWithToms(array $rows): array {
    $m = rodoActivityTomsMap();
    foreach ($rows as &$r) $r['toms_txt'] = implode("\n", array_map(fn($t) => $t['nazwa'] . ($t['status'] !== 'wdrozony' ? ' (' . (RODO_TOM_STATUS[$t['status']] ?? $t['status']) . ')' : ''), $m[(int)$r['id']] ?? []));
    return $rows;
}

/** Wiersze raportu ryzyka: czynności od najwyższego wyniku. */
function rodoRiskRows(): array {
    $rows = rodoWithToms(db_all("SELECT * FROM rodo_activities ORDER BY COALESCE(ryzyko_p * ryzyko_s, -1) DESC, zbior"));
    foreach ($rows as &$r) { $lv = rodoRiskLevel($r['ryzyko_p'] ? (int)$r['ryzyko_p'] : null, $r['ryzyko_s'] ? (int)$r['ryzyko_s'] : null); $r['poziom'] = $lv[0]; $r['poziom_txt'] = $lv[1]; }
    return $rows;
}

/** Wiersze raportu TOMs z liczbą powiązanych czynności. */
function rodoTomsReport(): array {
    return db_all("SELECT t.*, (SELECT COUNT(*) FROM rodo_activity_toms at WHERE at.tom_id = t.id) AS czynnosci,
        (SELECT GROUP_CONCAT(a.zbior, '\n') FROM rodo_activity_toms at JOIN rodo_activities a ON a.id = at.activity_id WHERE at.tom_id = t.id) AS zbiory
        FROM rodo_toms t ORDER BY t.typ DESC, t.nazwa");
}
