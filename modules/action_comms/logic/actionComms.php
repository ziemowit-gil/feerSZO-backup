<?php
/**
 * modules/action_comms/logic/actionComms.php — „Komunikaty dla uczestników działań” (2026-12-04).
 *
 * Komunikat trafia do uczestników jednego działania (crm_action_links, opcjonalnie tylko jedna rola):
 *   - zawsze do Portalu beneficjenta (Sprawy i wiadomości → Komunikaty, odczyt zapisywany),
 *   - e-mailem (mail_queue, kontekst action_msg) i SMS-em (rodzaj action_message) — do wyboru.
 * Każda wysyłka per osoba: action_message_recipients (stan e-maila, SMS-a, odczyt w portalu) i wpis w historii
 * komunikacji kontaktu (crm_communications), więc portal i karta kontaktu pokazują tę samą historię e-maili i SMS-ów.
 * Strona pracownika: crm/komunikaty_dzialan.php (CRM → Komunikacja). Wymaga includes/crm_portal.php (crm_portal_url).
 */


/** Treść z edytora WYSIWYG: tylko formatowanie (bez atrybutów poza bezpiecznym href w linkach). */
function action_comms_clean_html(string $html): string {
    $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $html);
    $clean = strip_tags($html, '<p><br><strong><b><em><i><u><s><ul><ol><li><blockquote><a><h2><h3><h4><table><thead><tbody><tr><th><td>');
    $clean = preg_replace_callback('#<([a-z0-9]+)\b([^>]*)>#i', function ($m) {
        $tag = strtolower($m[1]);
        if ($tag !== 'a') return '<' . $tag . '>';
        if (preg_match('#href\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $m[2], $hm)) {
            $href = html_entity_decode($hm[2] !== '' ? $hm[2] : ($hm[3] ?? ''), ENT_QUOTES);
            if (preg_match('#\A(https?://|mailto:|tel:)#i', trim($href))) return '<a href="' . htmlspecialchars(trim($href), ENT_QUOTES) . '" rel="noopener">';
        }
        return '<a>';
    }, $clean);
    return trim((string)$clean);
}

/** Czy treść komunikatu to HTML z edytora (starsze komunikaty były zwykłym tekstem). */
function action_comms_is_html(string $body): bool {
    return (bool)preg_match('#<\s*(p|br|ul|ol|li|h[2-4]|strong|em|a|table|blockquote)\b#i', $body);
}

/** Treść do wyświetlenia (portal, CRM, e-mail): HTML po oczyszczeniu albo tekst z podziałem linii. */
function action_comms_body_html(string $body): string {
    return action_comms_is_html($body) ? action_comms_clean_html($body) : nl2br(h($body));
}

/** Treść jako zwykły tekst (wersja tekstowa e-maila, zajawka). */
function action_comms_body_text(string $body): string {
    if (!action_comms_is_html($body)) return $body;
    $body = action_comms_clean_html($body);
    $t = preg_replace(['#<br\s*/?>#i', '#</(p|li|h[2-4]|tr|blockquote)>#i', '#<li>#i'], ["\n", "\n", '• '], $body);
    return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8')));
}

function action_comms_migrate(): void {
    static $done = false; if ($done) return; $done = true;
    if (function_exists('szo_schema_current') && szo_schema_current('action_comms_migrate', __FILE__)) return;
    $pk = DB_TYPE === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    db()->exec("CREATE TABLE IF NOT EXISTS action_messages (
        id {$pk}, action_id INTEGER NOT NULL, rola VARCHAR(40) NOT NULL DEFAULT '',
        title VARCHAR(200) NOT NULL, body TEXT NOT NULL, sms_text VARCHAR(480) NOT NULL DEFAULT '',
        ch_email INTEGER NOT NULL DEFAULT 0, ch_sms INTEGER NOT NULL DEFAULT 0,
        recipients INTEGER NOT NULL DEFAULT 0, email_ok INTEGER NOT NULL DEFAULT 0, email_fail INTEGER NOT NULL DEFAULT 0,
        sms_ok INTEGER NOT NULL DEFAULT 0, sms_fail INTEGER NOT NULL DEFAULT 0,
        author_id INTEGER, author_name VARCHAR(190) NOT NULL DEFAULT '', created_at VARCHAR(19) NOT NULL
    )");
    db()->exec("CREATE INDEX IF NOT EXISTS idx_action_msg_action ON action_messages(action_id, created_at)");
    db()->exec("CREATE TABLE IF NOT EXISTS action_message_recipients (
        id {$pk}, message_id INTEGER NOT NULL, contact_id INTEGER NOT NULL,
        email VARCHAR(190) NOT NULL DEFAULT '', email_status VARCHAR(20) NOT NULL DEFAULT '', mail_queue_id INTEGER,
        phone_tail VARCHAR(8) NOT NULL DEFAULT '', sms_status VARCHAR(20) NOT NULL DEFAULT '', sms_error VARCHAR(255) NOT NULL DEFAULT '',
        read_at VARCHAR(19)
    )");
    db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_action_msg_rcpt ON action_message_recipients(message_id, contact_id)");
    db()->exec("CREATE INDEX IF NOT EXISTS idx_action_msg_rcpt_contact ON action_message_recipients(contact_id)");
}

/** Działania z liczbą uczestników (do wyboru i filtra). */
function action_comms_actions(): array {
    try {
        return db_all("SELECT a.id, a.nazwa, a.status, a.data_od, a.data_do,
                              (SELECT COUNT(*) FROM crm_action_links l JOIN crm_contacts c ON c.id=l.contact_id WHERE l.action_id=a.id AND c.crm_active=1) AS n
                       FROM actions a ORDER BY (a.status IN ('zakończone','anulowane')), a.nazwa");
    } catch (\Throwable $e) { return []; }
}

/** Role uczestników w działaniu (crm_action_links.rola). */
function action_comms_roles(int $action_id): array {
    try { return array_column(db_all("SELECT DISTINCT rola FROM crm_action_links WHERE action_id=? AND COALESCE(rola,'')<>'' ORDER BY rola", [$action_id]), 'rola'); }
    catch (\Throwable $e) { return []; }
}

/** Odbiorcy: aktywne kontakty przypięte do działania (opcjonalnie tylko jedna rola). */
function action_comms_recipients(int $action_id, string $rola = ''): array {
    $sql = "SELECT c.id, c.imie_nazwisko, c.email, c.telefon, l.rola FROM crm_action_links l JOIN crm_contacts c ON c.id=l.contact_id
            WHERE l.action_id=? AND c.crm_active=1";
    $p = [$action_id];
    if ($rola !== '') { $sql .= " AND l.rola=?"; $p[] = $rola; }
    return db_all($sql . " ORDER BY c.imie_nazwisko", $p);
}

function action_comms_default_sms(string $action_name, string $title): string {
    $org = org_setting('org_short_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    // Krótko (SerwerSMS: z polskimi znakami najwyżej 402 znaki): nazwa działania i tytuł przycięte, adres zawsze w całości
    $cut = fn(string $s, int $n) => mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;
    return $org . ': nowy komunikat „' . $cut($title, 70) . '” (' . $cut($action_name, 50) . '). Przeczytasz go w Portalu beneficjenta: '
        . crm_portal_url('sprawy.php?karta=komunikaty');
}

function action_comms_email_html(array $action, string $title, string $body, string $name): string {
    $link = crm_portal_url('sprawy.php?karta=komunikaty');
    $org = h(org_setting('org_name') ?: 'Fundacja');
    return '<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.6;color:#1D1D1A;max-width:640px">'
        . '<p>Dzień dobry' . ($name !== '' ? ' ' . h($name) : '') . ',</p>'
        . '<p>to komunikat dla uczestników działania <strong>' . h((string)$action['nazwa']) . '</strong>.</p>'
        . '<h2 style="font-size:20px;margin:16px 0 8px">' . h($title) . '</h2>'
        . '<div>' . action_comms_body_html($body) . '</div>'
        . '<p style="margin-top:20px">Ten komunikat jest też w Portalu beneficjenta, w zakładce Sprawy i wiadomości: '
        . '<a href="' . h($link) . '" style="color:#0B4FCC">' . h($link) . '</a></p>'
        . '<p>Pozdrawiamy,<br>' . $org . '</p></div>';
}

/**
 * Wysyła komunikat. $in: action_id, rola, title, body, ch_email, ch_sms, sms_text.
 * @return array{0:int,1:?string} [id komunikatu, błąd]
 */
function action_comms_send(array $in, array $user): array {
    action_comms_migrate();
    $aid = (int)($in['action_id'] ?? 0);
    $action = $aid ? db_one("SELECT id, nazwa FROM actions WHERE id=?", [$aid]) : null;
    if (!$action) return [0, 'Wybierz działanie.'];
    $title = trim((string)($in['title'] ?? ''));
    $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
    if (action_comms_is_html($body)) $body = action_comms_clean_html($body);
    if ($title === '' || mb_strlen($title) > 200) return [0, 'Wpisz tytuł komunikatu (do 200 znaków).'];
    if (trim(action_comms_body_text($body)) === '' || mb_strlen($body) > 40000) return [0, 'Wpisz treść komunikatu.'];
    $rola = trim((string)($in['rola'] ?? ''));
    $chEmail = !empty($in['ch_email']); $chSms = !empty($in['ch_sms']);
    $sms = trim((string)($in['sms_text'] ?? ''));
    if ($chSms && $sms === '') $sms = action_comms_default_sms((string)$action['nazwa'], $title);
    if ($chSms && mb_strlen($sms) > 480) return [0, 'SMS może mieć najwyżej 480 znaków (3 części).'];
    $rcpts = action_comms_recipients($aid, $rola);
    if (!$rcpts) return [0, 'To działanie nie ma uczestników' . ($rola !== '' ? ' z rolą „' . $rola . '”' : '') . '.'];
    if ($chSms) {
        require_once dirname(__DIR__, 3) . '/includes/sms.php';
        if (!sms_channel_ready()) return [0, 'SMS nie jest skonfigurowany. Odznacz SMS albo skonfiguruj bramkę w Ustawieniach SMS.'];
    }
    if ($chEmail) require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
    $now = date('Y-m-d H:i:s');
    $uid = (int)($user['id'] ?? 0) ?: null;
    $mid = (int)db_insert('action_messages', ['action_id' => $aid, 'rola' => $rola, 'title' => $title, 'body' => $body, 'sms_text' => $chSms ? $sms : '',
        'ch_email' => $chEmail ? 1 : 0, 'ch_sms' => $chSms ? 1 : 0, 'recipients' => count($rcpts),
        'author_id' => $uid, 'author_name' => (string)($user['name'] ?? ''), 'created_at' => $now]);
    $st = ['email_ok' => 0, 'email_fail' => 0, 'sms_ok' => 0, 'sms_fail' => 0];
    $log = function (int $cid, string $ch, string $subject, string $text, string $status) use ($uid, $now) {
        try { db_insert('crm_communications', ['contact_id' => $cid, 'channel' => $ch, 'direction' => 'out', 'template_name' => 'Komunikat działania',
            'subject' => $subject, 'body' => $text, 'status' => $status, 'sent_by' => $uid, 'sent_at' => $now]); } catch (\Throwable $e) {}
    };
    foreach ($rcpts as $r) {
        $row = ['message_id' => $mid, 'contact_id' => (int)$r['id']];
        if ($chEmail) {
            $em = trim((string)$r['email']);
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { $row['email_status'] = 'brak adresu'; $st['email_fail']++; }
            else {
                try {
                    $name = trim((string)$r['imie_nazwisko']);
                    $row['mail_queue_id'] = (int)mail_queue_add($em, $name, $title, action_comms_email_html($action, $title, $body, $name),
                        "Komunikat dla uczestników działania „{$action['nazwa']}”\n\n{$title}\n\n" . action_comms_body_text($body) . "\n\nPortal beneficjenta: " . crm_portal_url('sprawy.php?karta=komunikaty'),
                        'action_msg', $mid);
                    $row['email'] = $em; $row['email_status'] = 'wysłany'; $st['email_ok']++;
                    $log((int)$r['id'], 'email', $title, action_comms_body_html($body), 'wysłana');
                } catch (\Throwable $e) { $row['email_status'] = 'błąd'; $st['email_fail']++; }
            }
        }
        if ($chSms) {
            $tel = preg_replace('/\D+/', '', (string)$r['telefon']);
            if (strlen($tel) < 9) { $row['sms_status'] = 'brak numeru'; $st['sms_fail']++; }
            else {
                $row['phone_tail'] = substr($tel, -3);
                try {
                    $res = sms_send((string)$r['telefon'], $sms, 'action_message');
                    $row['sms_status'] = $res === 'odlozony' ? 'odłożony' : ($res === '' ? 'pominięty' : 'wysłany');
                    if ($res !== '') { $st['sms_ok']++; $log((int)$r['id'], 'sms', $title, $sms, 'wysłana'); } else $st['sms_fail']++;
                } catch (\Throwable $e) { $row['sms_status'] = 'błąd'; $row['sms_error'] = mb_substr($e->getMessage(), 0, 250); $st['sms_fail']++; }
            }
        }
        db_insert('action_message_recipients', $row);
    }
    db_exec("UPDATE action_messages SET email_ok=?, email_fail=?, sms_ok=?, sms_fail=? WHERE id=?", [$st['email_ok'], $st['email_fail'], $st['sms_ok'], $st['sms_fail'], $mid]);
    if (function_exists('audit_log')) { try { audit_log('action_comms.send', ['message_id' => $mid, 'action_id' => $aid, 'recipients' => count($rcpts)]); } catch (\Throwable $e) {} }
    return [$mid, null];
}

/** Lista komunikatów (opcjonalnie jednego działania) z liczbą odczytów w portalu. */
function action_comms_list(int $action_id = 0, int $limit = 200): array {
    action_comms_migrate();
    $w = $action_id ? 'WHERE m.action_id=' . $action_id : '';
    return db_all("SELECT m.*, a.nazwa AS action_name,
                          (SELECT COUNT(*) FROM action_message_recipients r WHERE r.message_id=m.id AND r.read_at IS NOT NULL) AS reads
                   FROM action_messages m LEFT JOIN actions a ON a.id=m.action_id {$w} ORDER BY m.created_at DESC, m.id DESC LIMIT " . (int)$limit);
}

function action_comms_get(int $id): ?array {
    action_comms_migrate();
    $m = db_one("SELECT m.*, a.nazwa AS action_name FROM action_messages m LEFT JOIN actions a ON a.id=m.action_id WHERE m.id=?", [$id]);
    if (!$m) return null;
    $m['rcpts'] = db_all("SELECT r.*, c.imie_nazwisko FROM action_message_recipients r LEFT JOIN crm_contacts c ON c.id=r.contact_id
                          WHERE r.message_id=? ORDER BY c.imie_nazwisko", [$id]);
    return $m;
}

// ── Portal beneficjenta ────────────────────────────────────────────────────────

/** Komunikaty działań dla kontaktu (portal), najnowsze pierwsze. */
function action_comms_for_contact(int $contact_id): array {
    try {
        action_comms_migrate();
        return db_all("SELECT m.id, m.action_id, m.title, m.body, m.created_at, m.author_name, a.nazwa AS action_name, r.read_at
                       FROM action_message_recipients r JOIN action_messages m ON m.id=r.message_id LEFT JOIN actions a ON a.id=m.action_id
                       WHERE r.contact_id=? ORDER BY m.created_at DESC, m.id DESC LIMIT 300", [$contact_id]);
    } catch (\Throwable $e) { return []; }
}

function action_comms_mark_read(int $message_id, int $contact_id): void {
    try { db_exec("UPDATE action_message_recipients SET read_at=? WHERE message_id=? AND contact_id=? AND read_at IS NULL", [date('Y-m-d H:i:s'), $message_id, $contact_id]); }
    catch (\Throwable $e) {}
}

function action_comms_unread(int $contact_id): int {
    try { action_comms_migrate(); return (int)(db_one("SELECT COUNT(*) n FROM action_message_recipients WHERE contact_id=? AND read_at IS NULL", [$contact_id])['n'] ?? 0); }
    catch (\Throwable $e) { return 0; }
}
