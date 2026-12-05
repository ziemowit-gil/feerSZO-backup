<?php
/**
 * includes/crm_portal.php — Portal beneficjenta (2026-12-03): samoobsługa dla kontaktów CRM pod /uczestnik/.
 *
 * Logowanie bez hasła: link albo 6-cyfrowy kod wysyłany na e-mail z kartoteki (ważne 20 min, jednorazowe).
 * Zaproszenie z karty kontaktu: link ważny 7 dni. Podgląd pracownika: link ważny 2 min, tryb tylko do odczytu.
 * Połączenie z panelem kursanta: kontakt powiązany z kursantem (crm_beneficiary_links, confirmed) ma przycisk
 * „Panel kursanta” — jednorazowy token k30_imp_tokens typu 'por' loguje do panelu (karty30/ti/kursant/from_portal.php);
 * w drugą stronę panel kursanta wystawia token portalu (crm_portal_token_create(..., 'kursant')).
 *
 * Tabele: crm_portal_tokens (skrót tokenu i kodu, cel, ważność), crm_portal_log (logowania i zmiany).
 * Ustawienia (settings): crm_portal_enabled, crm_portal_sections (JSON lista), crm_portal_welcome.
 * Wiadomości w sprawach: crm_case_notes.portal = 1 (od uczestnika) albo 2 (odpowiedź widoczna w portalu).
 */

// Kolejność: portal powstał po to, by beneficjent każdego działania sam zarządzał zgodami i danymi — te sekcje są pierwsze.
const CRM_PORTAL_SECTIONS = [
    'zgody'      => ['Moje zgody', 'bi-shield-check'],
    'dane'       => ['Moje dane', 'bi-person-vcard'],
    'dzialania'  => ['Moje działania i zajęcia', 'bi-calendar-event'],
    'sprawy'     => ['Moje sprawy i wiadomości', 'bi-chat-left-text'],
    'darowizny'  => ['Moje darowizny', 'bi-heart'],
    'formularze' => ['Zapisy i formularze', 'bi-ui-checks'],
    'kursant'    => ['Moje kursy (instytucja szkoleniowa)', 'bi-mortarboard'],
    'dokumenty'  => ['Dokumenty do podpisu', 'bi-pen'],
    'dostep'     => ['Dostęp do moich danych', 'bi-eye'],
    'sekrety'    => ['Hasła i poufne dane', 'bi-key'],
    'certyfikaty' => ['Certyfikaty i zaświadczenia', 'bi-patch-check'],
];
const CRM_PORTAL_SESSION = 'feer_uczestnik';

function crm_portal_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_portal_tokens (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id  INTEGER NOT NULL REFERENCES crm_contacts(id) ON DELETE CASCADE,
        token_hash  TEXT    NOT NULL UNIQUE,
        code_hash   TEXT,
        purpose     TEXT    NOT NULL DEFAULT 'login',
        attempts    INTEGER NOT NULL DEFAULT 0,
        created_by  INTEGER,
        expires_at  DATETIME NOT NULL,
        used_at     DATETIME,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_portal_tok_c ON crm_portal_tokens(contact_id, purpose)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_portal_log (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id  INTEGER,
        event       TEXT    NOT NULL,
        detail      TEXT    NOT NULL DEFAULT '',
        ip          TEXT,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    try { $pdo->exec("ALTER TABLE crm_case_notes ADD COLUMN portal INTEGER NOT NULL DEFAULT 0"); } catch (\Throwable $e) {}
    try { $pdo->exec("ALTER TABLE crm_portal_tokens ADD COLUMN account_id INTEGER"); } catch (\Throwable $e) {}
    try { $pdo->exec("ALTER TABLE crm_portal_tokens ADD COLUMN note TEXT"); } catch (\Throwable $e) {}   // powód działania pracownika (purpose=act)
    // Portal aktywowany dla konkretnej osoby (przycisk „Aktywuj portal” w kartotece) — bez tego nie da się wejść
    try { $pdo->exec("ALTER TABLE crm_contacts ADD COLUMN portal_active INTEGER NOT NULL DEFAULT 0"); } catch (\Throwable $e) {}
    try { $pdo->exec("ALTER TABLE crm_contacts ADD COLUMN portal_active_at DATETIME"); } catch (\Throwable $e) {}   // konto panelu kursanta (przejście TI → portal)
}

function crm_portal_enabled(): bool { return crm_setting('crm_portal_enabled') === '1'; }

/** Włączone sekcje (domyślnie wszystkie). */
function crm_portal_sections(): array {
    $raw = crm_setting('crm_portal_sections');
    $list = $raw === '' ? array_keys(CRM_PORTAL_SECTIONS) : (json_decode($raw, true) ?: []);
    // Sekcja dodana później (2026-12-03): włączona także przy zapisanych wcześniej ustawieniach, dopóki ktoś jej nie wyłączy (znacznik _v2)
    if ($raw !== '' && !in_array('_v2', $list, true)) $list[] = 'dokumenty';
    // „Dostęp do moich danych” (2026-12-04, dziennik wejść w kartotekę) — tak samo, znacznik _v3
    if ($raw !== '' && !in_array('_v3', $list, true)) $list[] = 'dostep';
    // „Hasła i poufne dane” (2026-12-04, Sekrety FEER) — znacznik _v4
    if ($raw !== '' && !in_array('_v4', $list, true)) $list[] = 'sekrety';
    // „Certyfikaty i zaświadczenia” (2026-12-05, osobna sekcja zamiast karty w Dokumentach) — znacznik _v5
    if ($raw !== '' && !in_array('_v5', $list, true)) $list[] = 'certyfikaty';
    return array_values(array_intersect(array_keys(CRM_PORTAL_SECTIONS), $list));
}
function crm_portal_section_on(string $s): bool { return in_array($s, crm_portal_sections(), true); }

function crm_portal_url(string $path = ''): string { return rtrim(APP_URL, '/') . '/uczestnik/' . ltrim($path, '/'); }

function crm_portal_log(?int $cid, string $event, string $detail = ''): void {
    crm_portal_migrate();
    // Pracownik działający w imieniu beneficjenta: każde zdarzenie dostaje jego nazwisko
    if (($a = crm_portal_actor()) && !str_starts_with($event, 'act')) $detail = trim($detail . ' [pracownik: ' . $a['name'] . ' #' . $a['id'] . ']');
    try { db_insert('crm_portal_log', ['contact_id' => $cid, 'event' => $event, 'detail' => mb_substr($detail, 0, 500),
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null, 'created_at' => date('Y-m-d H:i:s')]); } catch (\Throwable $e) {}
}

/**
 * Nowy token portalu. Zwraca ['token' => …, 'code' => '123456' | null].
 * purpose: login (20 min, z kodem), invite (7 dni), preview (2 min, tylko do odczytu), kursant (2 min),
 * act (2 min: pracownik działa w imieniu beneficjenta, zmiany włączone i podpisane jego nazwiskiem).
 */
function crm_portal_token_create(int $contact_id, string $purpose = 'login', ?int $by = null, ?int $account_id = null, ?string $note = null): array {
    crm_portal_migrate();
    $ttl = ['login' => 1200, 'invite' => 7 * 86400, 'preview' => 120, 'kursant' => 120, 'act' => 120][$purpose] ?? 1200;
    $token = bin2hex(random_bytes(24));
    $code = $purpose === 'login' ? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT) : null;
    db_exec("DELETE FROM crm_portal_tokens WHERE expires_at < ? OR (used_at IS NOT NULL AND used_at < ?)",
        [date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() - 86400)]);
    db_insert('crm_portal_tokens', ['contact_id' => $contact_id, 'token_hash' => hash('sha256', $token),
        'code_hash' => $code ? hash('sha256', $contact_id . ':' . $code) : null, 'purpose' => $purpose,
        'created_by' => $by, 'account_id' => $account_id, 'note' => $note, 'expires_at' => date('Y-m-d H:i:s', time() + $ttl), 'created_at' => date('Y-m-d H:i:s')]);
    return ['token' => $token, 'code' => $code];
}

/** Zużyj token z linku. Zwraca wiersz tokenu albo null. */
function crm_portal_token_consume(string $token): ?array {
    crm_portal_migrate();
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $row = db_one("SELECT * FROM crm_portal_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at >= ?", [hash('sha256', $token), date('Y-m-d H:i:s')]);
    if (!$row) return null;
    db_exec("UPDATE crm_portal_tokens SET used_at=? WHERE id=?", [date('Y-m-d H:i:s'), (int)$row['id']]);
    return $row;
}

/** Sprawdź kod z e-maila (najnowszy aktywny token logowania kontaktu, maks. 5 prób). */
function crm_portal_code_check(int $contact_id, string $code): bool {
    crm_portal_migrate();
    $row = db_one("SELECT * FROM crm_portal_tokens WHERE contact_id=? AND purpose='login' AND used_at IS NULL AND expires_at >= ? ORDER BY id DESC LIMIT 1",
        [$contact_id, date('Y-m-d H:i:s')]);
    if (!$row || (int)$row['attempts'] >= 5) return false;
    if (!hash_equals((string)$row['code_hash'], hash('sha256', $contact_id . ':' . preg_replace('/\D/', '', $code)))) {
        db_exec("UPDATE crm_portal_tokens SET attempts=attempts+1 WHERE id=?", [(int)$row['id']]);
        return false;
    }
    db_exec("UPDATE crm_portal_tokens SET used_at=? WHERE id=?", [date('Y-m-d H:i:s'), (int)$row['id']]);
    return true;
}

/** Kontakty, do których może się zalogować dany adres (aktywne, nieanonimizowane). */
function crm_portal_contacts_by_email(string $email): array {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
    return db_all("SELECT * FROM crm_contacts WHERE LOWER(TRIM(email))=? AND crm_active=1 AND anonymized_at IS NULL AND " . crm_portal_active_sql('crm_contacts') . " ORDER BY updated_at DESC LIMIT 5", [$email]);
}

/** Wyślij link i kod logowania (albo zaproszenie). */
function crm_portal_send_link(array $contact, string $purpose = 'login', ?int $by = null): bool {
    require_once __DIR__ . '/mail_queue.php';
    $email = trim((string)$contact['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    $t = crm_portal_token_create((int)$contact['id'], $purpose, $by);
    $url = crm_portal_url('wejdz.php?t=' . $t['token']);
    $org = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $name = trim((string)($contact['imie'] ?? '')) ?: (string)$contact['imie_nazwisko'];
    // Treści przepisane skillem humanizer (2026-12-03)
    $hi = '<p>Dzień dobry' . ($name ? ', ' . h($name) : '') . ',</p>';
    $btn = '<p><a href="' . h($url) . '" style="display:inline-block;background:#1E6DFF;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Wejdź do portalu</a></p>';
    if ($purpose === 'invite') {
        $subject = 'Zaproszenie do portalu beneficjenta, ' . $org;
        $html = $hi . '<p>zapraszamy Cię do portalu beneficjenta. Zobaczysz tam swoje zajęcia i sprawy, sprawdzisz swoje dane i zgody, a jeśli będziesz mieć pytanie, napiszesz do nas wprost z portalu.</p>'
            . $btn . '<p style="color:#4B5563;font-size:13px">Link jest ważny 7 dni. Potem wystarczy wpisać swój adres e-mail na stronie portalu, a wyślemy nowy.</p>';
    } else {
        $subject = 'Kod do portalu beneficjenta, ' . $org;
        $html = $hi . '<p>ktoś poprosił o zalogowanie do portalu beneficjenta na ten adres. Jeśli to Ty, kliknij przycisk' . ($t['code'] ? ' albo wpisz kod.' : '.') . '</p>' . $btn
            . ($t['code'] ? '<p>Kod: <strong style="font-size:20px;letter-spacing:4px">' . $t['code'] . '</strong></p>' : '')
            . '<p style="color:#4B5563;font-size:13px">Link i kod są ważne 20 minut i działają tylko raz. Jeśli to nie Ty, po prostu zignoruj tę wiadomość.</p>';
    }
    $html .= '<p>Pozdrawiamy<br>' . h($org) . '</p>';
    $ok = (bool)mail_queue_add($email, (string)$contact['imie_nazwisko'], $subject, $html, '', 'crm_portal', (int)$contact['id'], '', true);
    crm_portal_log((int)$contact['id'], $purpose === 'invite' ? 'invite_sent' : 'link_sent', $email);
    return $ok;
}

/* ── Sesja portalu (osobna od sesji pracowników SZO) ─────────────────────── */
function crm_portal_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name(CRM_PORTAL_SESSION);
    // Zwykłe sesje PHP, jak panel kursanta (student_start) — wspólne logowanie otwiera obie w jednym żądaniu.
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
function crm_portal_login(int $contact_id, string $how, bool $preview = false): void {
    crm_portal_session();
    session_regenerate_id(true);
    $_SESSION['portal'] = ['cid' => $contact_id, 'ts' => time(), 'preview' => $preview, 'csrf' => bin2hex(random_bytes(16))];
    crm_portal_log($contact_id, $preview ? 'preview' : 'login', $how);
}
function crm_portal_logout(): void {
    crm_portal_session();
    $_SESSION = [];
    session_destroy();
}
/** Zalogowany kontakt albo null (sesja wygasa po 2 godzinach bezczynności). */
function crm_portal_contact(): ?array {
    crm_portal_session();
    $p = $_SESSION['portal'] ?? null;
    if (!$p || time() - (int)$p['ts'] > 7200) return null;
    $_SESSION['portal']['ts'] = time();
    $c = db_one("SELECT * FROM crm_contacts WHERE id=? AND crm_active=1 AND anonymized_at IS NULL", [(int)$p['cid']]);
    if ($c && empty($p['preview']) && empty($p['actor']) && (int)($c['portal_active'] ?? 0) !== 1 && !crm_portal_is_auto((int)$c['id'])) return null;   // portal wyłączony dla tej osoby
    return $c ?: null;
}
function crm_portal_is_preview(): bool { return !empty($_SESSION['portal']['preview']); }
/** Pracownik działający w imieniu beneficjenta (wejście z karty CRM, op=act): ['id', 'name', 'reason'] albo null. */
function crm_portal_actor(): ?array {
    $a = $_SESSION['portal']['actor'] ?? null;
    return is_array($a) && !empty($a['id']) ? $a : null;
}
function crm_portal_csrf(): string { return (string)($_SESSION['portal']['csrf'] ?? ''); }
function crm_portal_csrf_check(): void {
    if (!hash_equals(crm_portal_csrf(), (string)($_POST['_csrf'] ?? ''))) { http_response_code(403); exit('Sesja wygasła. Odśwież stronę i spróbuj ponownie.'); }
    if (crm_portal_is_preview()) { http_response_code(403); exit('Podgląd pracownika — zmiany są wyłączone.'); }
}

/* ── Dane dla sekcji ─────────────────────────────────────────────────────── */

/** Kartoteki kursantów (k30_clients) powiązane z kontaktem — jak na karcie CRM (potwierdzone + PESEL), pamiętane 10 min w sesji. */
function crm_portal_client_ids(array $contact): array {
    $cid = (int)$contact['id'];
    $cache = $_SESSION['portal_cl'] ?? null;
    if (is_array($cache) && $cache['cid'] === $cid && time() - $cache['ts'] < 600) return $cache['ids'];
    $ids = [];
    try {
        require_once __DIR__ . '/crm_beneficiary.php';
        foreach (crm_contact_beneficiaries($contact)['linked'] as $c) $ids[] = (int)$c['id'];
        // Rodzic → dziecko, opiekun prawny → osoba pod opieką (crm_relations): portal pokazuje też ich konta kursanta
        foreach (crm_portal_ward_contacts($cid) as $w) foreach (crm_contact_beneficiaries($w)['linked'] as $c) $ids[] = (int)$c['id'];
    } catch (\Throwable $e) {}
    $ids = array_values(array_unique(array_filter($ids)));
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['portal_cl'] = ['cid' => $cid, 'ts' => time(), 'ids' => $ids];
    return $ids;
}

/**
 * Kartoteki CRM, za które kontakt odpowiada: relacja „rodzic”/„dziecko” i „opiekun prawny”/„pod opieką” (crm_relations, obie strony).
 * Tylko aktywne, nieanonimizowane kartoteki.
 */
function crm_portal_ward_contacts(int $contact_id): array {
    try {
        // Ustawiane z karty rodzica („rodzic”, „opiekun prawny”) albo z karty dziecka („dziecko”, „pod opieką”)
        return db_all("SELECT c.* FROM crm_relations r JOIN crm_contacts c ON c.id=r.contact_b_id
                       WHERE r.contact_a_id=? AND r.relation_type IN ('rodzic','opiekun') AND c.crm_active=1 AND c.anonymized_at IS NULL
                       UNION
                       SELECT c.* FROM crm_relations r JOIN crm_contacts c ON c.id=r.contact_a_id
                       WHERE r.contact_b_id=? AND r.relation_type IN ('dziecko','pod_opieka') AND c.crm_active=1 AND c.anonymized_at IS NULL", [$contact_id, $contact_id]);
    } catch (\Throwable $e) { return []; }
}

/** Aktywne konta panelu kursanta powiązane z kontaktem. */
function crm_portal_student_accounts(int $contact_id): array {
    $c = db_one("SELECT * FROM crm_contacts WHERE id=?", [$contact_id]);
    $ids = $c ? crm_portal_client_ids($c) : [];
    if (!$ids) return [];
    // Blokada dostępu dziecka nie dotyczy rodzica ani opiekuna, który widzi konto dziecka
    $ward = [];
    try {
        require_once __DIR__ . '/crm_beneficiary.php';
        foreach (crm_portal_ward_contacts($contact_id) as $w) foreach (crm_contact_beneficiaries($w)['linked'] as $x) $ward[] = (int)$x['id'];
    } catch (\Throwable $e) {}
    try {
        return db_all("SELECT a.*, k.name AS client_name FROM k30_ti_student_accounts a JOIN k30_clients k ON k.id=a.client_id
                       WHERE a.client_id IN (" . implode(',', array_map('intval', $ids)) . ") AND a.is_active=1
                         AND (COALESCE(a.child_access_blocked,0)=0 OR a.client_id IN (" . implode(',', array_map('intval', $ward ?: [0])) . ")) ORDER BY a.id");
    } catch (\Throwable $e) { return []; }
}

/**
 * Kontakt CRM dla konta panelu kursanta (wspólne logowanie): powiązanie potwierdzone, potem PESEL,
 * potem e-mail i imię z nazwiskiem naraz (wtedy powiązanie zapisujemy jak karta CRM). Null — brak kartoteki w CRM.
 */
function crm_portal_contact_for_account(array $acc): ?int {
    $client_id = (int)$acc['client_id'];
    $r = db_one("SELECT l.contact_id FROM crm_beneficiary_links l JOIN crm_contacts c ON c.id=l.contact_id
                 WHERE l.client_id=? AND l.status='confirmed' AND c.crm_active=1 AND c.anonymized_at IS NULL ORDER BY l.id LIMIT 1", [$client_id]);
    if ($r) return (int)$r['contact_id'];
    $cl = db_one("SELECT * FROM k30_clients WHERE id=?", [$client_id]);
    if (!$cl) return null;
    require_once __DIR__ . '/crm_beneficiary.php';
    $rejected = array_column(db_all("SELECT contact_id FROM crm_beneficiary_links WHERE client_id=? AND status='rejected'", [$client_id]), 'contact_id');
    $pesel = preg_replace('/\D/', '', (string)($cl['pesel'] ?? ''));
    if (strlen($pesel) === 11) {
        foreach (db_all("SELECT id, pesel FROM crm_contacts WHERE crm_active=1 AND anonymized_at IS NULL AND COALESCE(pesel,'')<>''") as $c)
            if (preg_replace('/\D/', '', (string)$c['pesel']) === $pesel && !in_array($c['id'], $rejected)) return (int)$c['id'];
    }
    $email = mb_strtolower(trim((string)($cl['email'] ?? '')));
    if ($email !== '' && function_exists('_crm_benef_name_key')) {
        $nk = _crm_benef_name_key($cl['name'] ?? null);
        foreach (crm_portal_contacts_by_email($email) as $c) {
            if (in_array($c['id'], $rejected) || $nk === '' || _crm_benef_name_key($c['imie_nazwisko']) !== $nk) continue;
            if (function_exists('crm_beneficiary_autolink')) { try { crm_beneficiary_autolink((int)$c['id'], $client_id, 'portal_login'); } catch (\Throwable $e) {} }
            return (int)$c['id'];
        }
    }
    return null;
}

/** Instytucja szkoleniowa w portalu: kursy z frekwencją i najbliższe zajęcia (14 dni). */
function crm_portal_ti(array $contact): array {
    $ids = crm_portal_client_ids($contact);
    $out = ['courses' => [], 'upcoming' => [], 'accounts' => crm_portal_student_accounts((int)$contact['id'])];
    if (!$ids) return $out;
    $in = implode(',', array_map('intval', $ids));
    try {
        foreach (db_all("SELECT e.course_id, e.status, e.start_date, e.end_date, k.name, k.group_code, k.status AS course_status
                         FROM k30_ti_enrollments e LEFT JOIN k30_ti_courses k ON k.id=e.course_id WHERE e.client_id IN ($in)
                         ORDER BY COALESCE(e.start_date, e.created_at) DESC") as $e) {
            $att = db_one("SELECT COUNT(*) t, SUM(CASE WHEN a.attended=1 THEN 1 ELSE 0 END) p FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id=a.session_id
                           WHERE a.client_id IN ($in) AND s.course_id=? AND COALESCE(a.cancelled,0)=0", [(int)$e['course_id']]) ?: [];
            $active = !in_array((string)$e['status'], ['completed', 'zakonczony', 'resigned', 'rezygnacja', 'removed', 'cancelled'], true) && (string)($e['course_status'] ?? '') !== 'closed';
            $t = (int)($att['t'] ?? 0);
            $out['courses'][] = ['name' => trim((string)($e['name'] ?? 'Kurs')), 'active' => $active, 'start' => $e['start_date'], 'end' => $e['end_date'],
                'lessons' => $t, 'pct' => $t ? (int)round((int)$att['p'] * 100 / $t) : null, 'course_id' => (int)$e['course_id']];
        }
        $cids = array_column(array_filter($out['courses'], fn($c) => $c['active']), 'course_id');
        if ($cids) $out['upcoming'] = db_all("SELECT s.lesson_date, s.time_from, s.time_to, s.topic, k.name FROM k30_ti_sessions s LEFT JOIN k30_ti_courses k ON k.id=s.course_id
            WHERE s.course_id IN (" . implode(',', array_map('intval', $cids)) . ") AND s.lesson_date BETWEEN ? AND ? AND COALESCE(s.status,'') NOT IN ('cancelled','odwolane')
            ORDER BY s.lesson_date, s.time_from LIMIT 20", [date('Y-m-d'), date('Y-m-d', strtotime('+14 days'))]);
    } catch (\Throwable $e) {}
    return $out;
}

function crm_portal_actions(int $contact_id): array {
    try {
        return db_all("SELECT a.id, a.nazwa, a.opis, a.status, a.data_od, a.data_do, a.lokalizacja, a.forma, a.link_online, l.rola
                       FROM crm_action_links l JOIN actions a ON a.id=l.action_id WHERE l.contact_id=?
                       ORDER BY COALESCE(a.data_od,'9999') DESC", [$contact_id]);
    } catch (\Throwable $e) { return []; }
}

/** Powiadomienie opiekuna kontaktu (albo administratorów CRM) o zdarzeniu z portalu. */
function crm_portal_notify_owner(array $contact, string $title, string $url): void {
    require_once __DIR__ . '/notifications.php';
    $uid = (int)($contact['owner_id'] ?? 0);
    $uids = $uid ? [$uid] : array_column(db_all("SELECT id FROM users WHERE role='admin' AND COALESCE(is_active,1)=1 LIMIT 3"), 'id');
    foreach ($uids as $u) { try { notif_create((int)$u, 'crm_portal', $title, 'Portal beneficjenta: ' . $contact['imie_nazwisko'], $url); } catch (\Throwable $e) {} }
}

/** E-mail do uczestnika: nowa odpowiedź w sprawie (bez treści — treść tylko po zalogowaniu). */
function crm_portal_notify_participant(int $contact_id, string $case_title): void {
    $c = db_one("SELECT id, imie, imie_nazwisko, email FROM crm_contacts WHERE id=?", [$contact_id]);
    if (!$c || !filter_var(trim((string)$c['email']), FILTER_VALIDATE_EMAIL)) return;
    require_once __DIR__ . '/mail_queue.php';
    $org = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $name = trim((string)($c['imie'] ?? '')) ?: (string)$c['imie_nazwisko'];
    $url = crm_portal_url('sprawy.php');
    // Treść przepisana skillem humanizer (2026-12-03)
    $html = '<p>Dzień dobry' . ($name ? ', ' . h($name) : '') . ',</p><p>odpisaliśmy w sprawie „'
        . h(preg_replace('/^Portal:\s*/u', '', $case_title)) . '”. Odpowiedź czeka w portalu beneficjenta.</p>'
        . '<p><a href="' . h($url) . '" style="display:inline-block;background:#1E6DFF;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Przeczytaj odpowiedź</a></p>'
        . '<p>Pozdrawiamy<br>' . h($org) . '</p>';
    mail_queue_add(trim((string)$c['email']), (string)$c['imie_nazwisko'], 'Odpowiedź w Twojej sprawie, ' . $org, $html, '', 'crm_portal', $contact_id, '', true);
    crm_portal_log($contact_id, 'reply_notified', $case_title);
}

/** Czy portal jest aktywny dla kontaktu (przycisk „Aktywuj portal” w kartotece). */
function crm_portal_is_active(int $contact_id): bool {
    crm_portal_migrate();
    return (int)(db_one("SELECT portal_active FROM crm_contacts WHERE id=?", [$contact_id])['portal_active'] ?? 0) === 1 || crm_portal_is_auto($contact_id);
}
/** Włącz / wyłącz portal dla osoby. */
function crm_portal_set_active(int $contact_id, bool $on): void {
    crm_portal_migrate();
    db_exec("UPDATE crm_contacts SET portal_active=?, portal_active_at=? WHERE id=?", [$on ? 1 : 0, $on ? date('Y-m-d H:i:s') : null, $contact_id]);
    crm_portal_log($contact_id, $on ? 'activated' : 'deactivated');
}

/**
 * Logowanie kodem z e-maila (jeden punkt logowania, 2026-12-03). Wysyła link i kod do aktywnych kontaktów z tym adresem
 * (limit 5 próśb na adres lub IP w 15 min). Zwraca listę id kontaktów, do których poszedł kod.
 */
function crm_portal_email_login_send(string $email): array {
    crm_portal_migrate();
    $email = mb_strtolower(trim($email));
    $since = date('Y-m-d H:i:s', time() - 900);
    $n = (int)(db_one("SELECT COUNT(*) n FROM crm_portal_log WHERE event='login_request' AND created_at>=? AND (detail=? OR ip=?)",
        [$since, $email, $_SERVER['REMOTE_ADDR'] ?? ''])['n'] ?? 0);
    crm_portal_log(null, 'login_request', $email);
    $ids = [];
    if ($n < 5) foreach (crm_portal_contacts_by_email($email) as $c) { if (crm_portal_send_link($c)) $ids[] = (int)$c['id']; }
    return $ids;
}

/**
 * Wspólna strona logowania (karty30/ti/login.php): adres e-mail beneficjenta z aktywnym portalem → kod na e-mail.
 * Zwraca adres strony „wpisz kod” (przekazanie przez jednorazowy token 5 min) albo null, gdy adres nie należy
 * do beneficjenta z aktywnym portalem (wtedy strona TI robi swoje: kod SMS kadry itd.).
 */
function crm_portal_email_login_handoff(string $email): ?string {
    if (!crm_portal_enabled() || !filter_var(trim($email), FILTER_VALIDATE_EMAIL) || !crm_portal_contacts_by_email($email)) return null;
    $ids = crm_portal_email_login_send($email);
    $first = $ids[0] ?? (int)crm_portal_contacts_by_email($email)[0]['id'];
    $token = bin2hex(random_bytes(24));
    db_insert('crm_portal_tokens', ['contact_id' => $first, 'token_hash' => hash('sha256', $token), 'purpose' => 'handoff',
        'expires_at' => date('Y-m-d H:i:s', time() + 300), 'created_at' => date('Y-m-d H:i:s')]);
    return crm_portal_url('login.php?email=1&h=' . $token);
}

/* ── Obowiązkowe włączenie portalu (CRM → Ustawienia → Portal beneficjenta, 2026-12-03) ─────────────────────
 * crm_portal_auto (JSON): {"groups":[id grup CRM], "ti":bool (kursanci TI z powiązaną kartoteką), "actions":bool (uczestnicy działań)}.
 * Osoba ma portal, gdy portal_active=1 ALBO należy do którejś z tych grup. Ręczne „Wyłącz portal” nie działa wbrew grupie. */
function crm_portal_auto(): array {
    $raw = crm_setting('crm_portal_auto');
    // Domyślnie (nic nie zapisano): portal mają wszyscy uczestnicy działań i kursanci — każdy beneficjent zarządza swoimi zgodami i danymi.
    $a = $raw === '' ? ['actions' => true, 'ti' => true] : json_decode($raw, true);
    $a = is_array($a) ? $a : [];
    return ['groups' => array_values(array_filter(array_map('intval', (array)($a['groups'] ?? [])))), 'ti' => !empty($a['ti']), 'actions' => !empty($a['actions'])];
}
/** Warunek SQL „portal aktywny” dla aliasu tabeli crm_contacts. */
function crm_portal_active_sql(string $al = 'c'): string {
    $a = crm_portal_auto();
    $or = ["COALESCE($al.portal_active,0)=1"];
    if ($a['groups']) $or[] = "$al.id IN (SELECT contact_id FROM crm_group_members WHERE group_id IN (" . implode(',', $a['groups']) . "))";
    if ($a['actions']) $or[] = "$al.id IN (SELECT contact_id FROM crm_action_links)";
    if ($a['ti']) $or[] = "$al.id IN (SELECT contact_id FROM crm_beneficiary_links WHERE status='confirmed')";
    return '(' . implode(' OR ', $or) . ')';
}
/** Czy portal jest włączony obowiązkowo (z grupy), a nie tylko ręcznie. */
function crm_portal_is_auto(int $contact_id): bool {
    $a = crm_portal_auto();
    if (!$a['groups'] && !$a['ti'] && !$a['actions']) return false;
    $or = [];
    if ($a['groups']) $or[] = "c.id IN (SELECT contact_id FROM crm_group_members WHERE group_id IN (" . implode(',', $a['groups']) . "))";
    if ($a['actions']) $or[] = "c.id IN (SELECT contact_id FROM crm_action_links)";
    if ($a['ti']) $or[] = "c.id IN (SELECT contact_id FROM crm_beneficiary_links WHERE status='confirmed')";
    try { return (bool)db_one("SELECT 1 FROM crm_contacts c WHERE c.id=? AND (" . implode(' OR ', $or) . ")", [$contact_id]); } catch (\Throwable $e) { return false; }
}
