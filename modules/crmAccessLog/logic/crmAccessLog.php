<?php
/**
 * modules/crmAccessLog/logic/crmAccessLog.php — uzasadnienie wejścia w kartotekę CRM (2026-12-04).
 *
 * Każde otwarcie kartoteki kontaktu (crm/contact/view.php) wymaga podania celu: pracownik wybiera
 * gotowy szablon (crm_access_reasons, edytowalne w CRM → Ustawienia → Uzasadnienia wejść) i może dopisać
 * szczegóły; szablon z needs_text wymaga własnego opisu („Inne”).
 *
 * Ważność: jedno uzasadnienie na kartotekę w sesji logowania, dopóki pracownik do niej zagląda —
 * wygasa po crm_access_ttl minutach bez otwarcia kartoteki (domyślnie 60). Każde kolejne otwarcie w tym
 * czasie przedłuża ważność i zwiększa licznik views we wpisie, zamiast pytać od nowa.
 *
 * Widoczność dla beneficjenta: szablon ma znacznik visible, który przechodzi na wpis w chwili wejścia;
 * w ustawieniach można zmienić znacznik pojedynczego wpisu. Portal (uczestnik/dostep.php) pokazuje
 * wyłącznie wpisy z visible = 1, bez treści szczegółów (to notatka wewnętrzna).
 *
 * Tabele: crm_access_reasons (szablony), crm_access_log (dziennik wejść).
 */

require_once dirname(__DIR__, 3) . '/modules/audit_logs/logic/audit_logs.php';

const CRM_ACCESS_TTL_DEFAULT = 60;

function crmAccessMigrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (function_exists('szo_schema_current') && szo_schema_current('crm_access_log', __FILE__)) return;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_access_reasons (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        label       TEXT    NOT NULL,
        needs_text  INTEGER NOT NULL DEFAULT 0,
        visible     INTEGER NOT NULL DEFAULT 1,
        sort        INTEGER NOT NULL DEFAULT 0,
        is_active   INTEGER NOT NULL DEFAULT 1,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_access_log (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id   INTEGER NOT NULL,
        user_id      INTEGER,
        user_name    TEXT    NOT NULL DEFAULT '',
        reason_id    INTEGER,
        reason_label TEXT    NOT NULL DEFAULT '',
        reason_text  TEXT    NOT NULL DEFAULT '',
        visible      INTEGER NOT NULL DEFAULT 1,
        views        INTEGER NOT NULL DEFAULT 1,
        ip           TEXT,
        created_at   DATETIME NOT NULL,
        last_at      DATETIME NOT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_access_log_c ON crm_access_log(contact_id, created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_access_log_u ON crm_access_log(user_id, created_at)");
    // Gotowe szablony raz (znacznik w ustawieniach) — usunięte przez administratora nie wracają
    if (crm_setting('crm_access_seeded') !== '1') {
        if (!(int)(db_one("SELECT COUNT(*) AS n FROM crm_access_reasons")['n'] ?? 0)) {
            $seed = [
                ['Obsługa sprawy lub zgłoszenia', 0, 1],
                ['Kontakt z beneficjentem', 0, 1],
                ['Rozliczenie lub dokumentacja projektu', 0, 1],
                ['Weryfikacja danych', 0, 1],
                ['Wniosek osoby (RODO)', 0, 1],
                ['Czynności techniczne lub administracyjne systemu', 0, 0],
                ['Kontrola wewnętrzna lub audyt', 0, 0],
                ['Inne (opisz cel)', 1, 1],
            ];
            foreach ($seed as $i => [$l, $t, $v]) {
                db_insert('crm_access_reasons', ['label' => $l, 'needs_text' => $t, 'visible' => $v, 'sort' => ($i + 1) * 10, 'is_active' => 1]);
            }
        }
        crm_setting_save('crm_access_seeded', '1');
    }
}

/** Czas ważności uzasadnienia w minutach (bez otwierania kartoteki). */
function crmAccessTtl(): int {
    $v = (int)crm_setting('crm_access_ttl');
    return $v >= 5 && $v <= 720 ? $v : CRM_ACCESS_TTL_DEFAULT;
}

/** Szablony uzasadnień; $activeOnly — tylko do wyboru przy wejściu. */
function crmAccessReasons(bool $activeOnly = true): array {
    crmAccessMigrate();
    return db_all("SELECT * FROM crm_access_reasons" . ($activeOnly ? " WHERE is_active=1" : '') . " ORDER BY sort, id");
}

/** Zapis szablonu (nowy, gdy $id = 0). Zwraca ['ok'=>bool, 'error'=>?string]. */
function crmAccessReasonSave(int $id, array $d): array {
    crmAccessMigrate();
    $label = mb_substr(trim((string)($d['label'] ?? '')), 0, 120);
    if ($label === '') return ['ok' => false, 'error' => 'Podaj nazwę szablonu.'];
    $row = ['label' => $label, 'needs_text' => !empty($d['needs_text']) ? 1 : 0, 'visible' => !empty($d['visible']) ? 1 : 0,
            'sort' => (int)($d['sort'] ?? 0), 'is_active' => !empty($d['is_active']) ? 1 : 0];
    if ($id) {
        if (!db_one("SELECT id FROM crm_access_reasons WHERE id=?", [$id])) return ['ok' => false, 'error' => 'Nie ma takiego szablonu.'];
        db_update('crm_access_reasons', $row, $id);
    } else {
        if (!$row['sort']) $row['sort'] = (int)(db_one("SELECT COALESCE(MAX(sort),0) AS m FROM crm_access_reasons")['m'] ?? 0) + 10;
        $id = (int)db_insert('crm_access_reasons', $row);
    }
    audit_log('crm.access_reason.save', ['id' => $id] + $row);
    return ['ok' => true, 'error' => null];
}

function crmAccessReasonDelete(int $id): void {
    crmAccessMigrate();
    $r = db_one("SELECT label FROM crm_access_reasons WHERE id=?", [$id]);
    if (!$r) return;
    db_exec("DELETE FROM crm_access_reasons WHERE id=?", [$id]);   // wpisy dziennika mają własną kopię nazwy i znacznika
    audit_log('crm.access_reason.delete', ['id' => $id, 'label' => $r['label']]);
}

/** Czy bieżąca sesja ma ważne uzasadnienie dla kartoteki; przy $touch przedłuża je i liczy wejście. */
function crmAccessValid(int $contactId, bool $touch = false): bool {
    $s = $_SESSION['crm_access'][$contactId] ?? null;
    if (!$s || (int)($s['until'] ?? 0) < time()) return false;
    if ($touch) {
        $_SESSION['crm_access'][$contactId]['until'] = time() + crmAccessTtl() * 60;
        try { db_exec("UPDATE crm_access_log SET views = views + 1, last_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), (int)$s['log_id']]); } catch (\Throwable $e) {}
    }
    return true;
}

/**
 * Zapisuje uzasadnienie wejścia. Zwraca ['ok'=>bool, 'error'=>?string].
 * Własny cel pracownik wpisuje przy szablonie z needs_text („Inne”); przy pozostałych szczegóły są opcjonalne.
 */
function crmAccessRecord(int $contactId, int $reasonId, string $text): array {
    crmAccessMigrate();
    $text = mb_substr(trim($text), 0, 500);
    $r = $reasonId ? db_one("SELECT * FROM crm_access_reasons WHERE id=? AND is_active=1", [$reasonId]) : null;
    if (!$r) return ['ok' => false, 'error' => 'Wybierz cel wejścia z listy.'];
    if ((int)$r['needs_text'] && mb_strlen($text) < 5) return ['ok' => false, 'error' => 'Opisz cel wejścia (co najmniej 5 znaków).'];
    $u = current_user() ?: [];
    $name = trim((string)($u['first_name'] ?? '') . ' ' . (string)($u['last_name'] ?? '')) ?: (string)($u['name'] ?? ($u['email'] ?? ''));
    $now = date('Y-m-d H:i:s');
    $logId = (int)db_insert('crm_access_log', [
        'contact_id' => $contactId, 'user_id' => (int)($u['id'] ?? 0) ?: null, 'user_name' => $name,
        'reason_id' => (int)$r['id'], 'reason_label' => (string)$r['label'], 'reason_text' => $text,
        'visible' => (int)$r['visible'], 'views' => 1, 'ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        'created_at' => $now, 'last_at' => $now,
    ]);
    $_SESSION['crm_access'][$contactId] = ['log_id' => $logId, 'until' => time() + crmAccessTtl() * 60];
    audit_log('crm.contact.access', ['contact_id' => $contactId, 'log_id' => $logId, 'reason' => $r['label'], 'visible' => (int)$r['visible']]);
    return ['ok' => true, 'error' => null];
}

/** Zmiana znacznika widoczności pojedynczego wpisu. */
function crmAccessSetVisible(int $logId, bool $visible): void {
    crmAccessMigrate();
    $row = db_one("SELECT contact_id, visible FROM crm_access_log WHERE id=?", [$logId]);
    if (!$row || (int)$row['visible'] === ($visible ? 1 : 0)) return;
    db_exec("UPDATE crm_access_log SET visible=? WHERE id=?", [$visible ? 1 : 0, $logId]);
    audit_log('crm.access_log.visible', ['log_id' => $logId, 'contact_id' => (int)$row['contact_id'], 'visible' => $visible ? 1 : 0]);
}

/** Dziennik wejść (najnowsze pierwsze); filtr po kontakcie opcjonalny. */
function crmAccessLog(?int $contactId = null, int $limit = 100): array {
    crmAccessMigrate();
    $limit = max(1, min(500, $limit));
    if ($contactId) {
        return db_all("SELECT l.*, c.imie_nazwisko FROM crm_access_log l LEFT JOIN crm_contacts c ON c.id = l.contact_id
            WHERE l.contact_id = ? ORDER BY l.created_at DESC, l.id DESC LIMIT $limit", [$contactId]);
    }
    return db_all("SELECT l.*, c.imie_nazwisko FROM crm_access_log l LEFT JOIN crm_contacts c ON c.id = l.contact_id
        ORDER BY l.created_at DESC, l.id DESC LIMIT $limit");
}

/** Wejścia widoczne dla beneficjenta w portalu (bez treści szczegółów). */
function crmAccessForPortal(int $contactId, int $limit = 200): array {
    crmAccessMigrate();
    $limit = max(1, min(500, $limit));
    return db_all("SELECT created_at, last_at, user_name, reason_label, views FROM crm_access_log
        WHERE contact_id = ? AND visible = 1 ORDER BY created_at DESC, id DESC LIMIT $limit", [$contactId]);
}
