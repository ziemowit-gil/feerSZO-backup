<?php
/**
 * cli/test_crm_sekrety_cgi.php — test „Wyślij sekret” z karty kontaktu (crm/api/secret_send.php) przez php-cgi.
 *
 * Każde wywołanie to jeden przypadek w transakcji, wycofanej na końcu (ROLLBACK): kontakt testowy,
 * ustawienia Sekretów, wysyłki, wpisy w historii i audit_logs znikają. Sekrety FEER, poczta i SMS są
 * podstawione (zaczepy $GLOBALS['__crm_sekrety_*']), więc nic nie wychodzi na zewnątrz.
 *
 * Uruchomienie (zsh, katalog główny SZO), przypadki: email, sms, mailfail, revoke, nokey:
 *   for C in email sms mailfail revoke nokey; do
 *     E="REDIRECT_STATUS=200 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$PWD/cli/test_crm_sekrety_cgi.php REQUEST_METHOD=POST QUERY_STRING=case=$C"
 *     env ${=E} php-cgi | grep -E '^(OK|FAIL|WYNIK)'
 *   done
 * Kod wyjścia nie jest ustawiany (CGI) — patrz linia WYNIK.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cgi-fcgi' && PHP_SAPI !== 'cgi') { fwrite(STDERR, "Uruchom przez php-cgi (opis w nagłówku pliku).\n"); exit(1); }
if (in_array($_SERVER['REMOTE_ADDR'] ?? '', ['', '127.0.0.1'], true) === false) { http_response_code(404); exit; }   // tylko lokalnie, nie przez WWW

$ROOT = dirname(__DIR__);
require_once $ROOT . '/config.php';
require_once $ROOT . '/includes/db.php';
require_once $ROOT . '/includes/auth.php';
require_once $ROOT . '/includes/functions.php';
require_once $ROOT . '/includes/crm.php';
require_once $ROOT . '/includes/crm_sekrety.php';

$CASE = (string)($_GET['case'] ?? 'email');
$SECRET = 'Hasło-Testowe ' . bin2hex(random_bytes(8)) . ' zażółć';
$T = ['fails' => 0, 'n' => 0, 'http' => [], 'mail' => null, 'sms' => null];
function t_ok(bool $c, string $what): void {
    global $T; $T['n']++;
    if (!$c) $T['fails']++;
    echo ($c ? 'OK   ' : 'FAIL ') . $what . "\n";
}

crm_migrate();
crm_sekrety_migrate();   // tabela poza transakcją (DDL), dane testu w transakcji
if (!function_exists('audit_log')) require_once $ROOT . '/modules/audit_logs/logic/audit_logs.php';
audit_logs_migrate();
$pdo = db();
$pdo->beginTransaction();

// ── Dane testu (w transakcji) ────────────────────────────────────────────────
$admin = db_one("SELECT * FROM users WHERE role='admin' AND is_active=1 ORDER BY id LIMIT 1");
if (!$admin) { echo "FAIL brak aktywnego administratora w bazie\n"; $pdo->rollBack(); exit; }
crm_setting_save('crm_sekrety_url', 'https://sekrety.test.invalid');
if ($CASE !== 'nokey') crm_setting_save('crm_sekrety_key_enc', crm_sekrety_key_encrypt('klucz-testowy-' . bin2hex(random_bytes(16))));
else crm_setting_save('crm_sekrety_key_enc', '');
$cid = crm_insert('crm_contacts', ['type' => 'osoba', 'imie_nazwisko' => 'Anna Testowa-Sekret', 'email' => 'anna.sekret@example.invalid', 'telefon' => '600 100 200', 'source' => 'manual']);
$maxAudit = (int)(db_one("SELECT MAX(id) m FROM audit_logs")['m'] ?? 0);
$maxQueue = (int)(db_one("SELECT MAX(id) m FROM mail_queue")['m'] ?? 0);

// ── Zaczepy: Sekrety, poczta, SMS ────────────────────────────────────────────
$GLOBALS['__crm_sekrety_http'] = function (string $method, string $url, ?array $body, string $key) use (&$T) {
    $T['http'][] = ['method' => $method, 'url' => $url, 'body' => $body, 'keylen' => strlen($key)];
    if ($method === 'POST') return ['status' => 201, 'json' => ['id' => '0f0e0d0c-1111-4222-8333-444455556666', 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400), 'maxViews' => $body['maxViews']]];
    if ($method === 'DELETE') return ['status' => 200, 'json' => ['deleted' => true]];
    return ['status' => 404, 'json' => null];
};
$GLOBALS['__crm_sekrety_mailer'] = function (string $to, string $name, array $mail, int $contactId) use (&$T, $CASE) {
    $T['mail'] = ['to' => $to, 'mail' => $mail];
    // jak mail_queue_add: kopia w kolejce z pełną treścią (crm_sekrety_mail_scrub ma ją oczyścić)
    $id = db_insert('mail_queue', ['to_email' => $to, 'to_name' => $name, 'subject' => $mail['subject'], 'body_html' => $mail['html'], 'body_text' => $mail['text'],
        'context_type' => 'crm_secret', 'context_id' => $contactId, 'status' => $CASE === 'mailfail' ? 'pending' : 'sent']);
    return $CASE === 'mailfail' ? ['ok' => false, 'queue_id' => $id, 'error' => 'SMTP 1: odmowa (test)'] : ['ok' => true, 'queue_id' => $id, 'error' => ''];
};
$GLOBALS['__crm_sekrety_sms'] = function (string $phone, string $text) use (&$T) { $T['sms'] = ['phone' => $phone, 'text' => $text]; return 'test'; };

// ── Sesja i żądanie ──────────────────────────────────────────────────────────
auth_start();
$_SESSION['user'] = $admin;
$_SESSION['csrf'] = $_POST['_csrf'] = 'csrf-test-' . bin2hex(random_bytes(6));
$_POST['contact_id'] = (string)$cid;
$shareId = 0;
if ($CASE === 'revoke') {
    $r = crm_sekrety_send(crm_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]), $SECRET, ['channel' => 'email', 'expires' => '1D'], $admin);
    $shareId = (int)($r['share']['id'] ?? 0);
    $T['http'] = [];
    $_POST += ['op' => 'revoke', 'share_id' => (string)$shareId];
} else {
    $_POST += ['op' => 'send', 'secret' => $SECRET, 'channel' => $CASE === 'sms' ? 'sms' : 'email', 'expires' => '3D', 'max_views' => '2', 'label' => 'konto testowe'];
}

/** Szuka tekstu we wszystkich kolumnach tekstowych tabel, które test mógł zmienić. */
function t_db_contains(string $needle): array {
    $hits = [];
    foreach (['crm_secret_shares', 'crm_communications', 'mail_queue', 'audit_logs', 'settings', 'crm_contacts', 'crm_activities', 'sms_deferred'] as $tbl) {
        try { $rows = db_all("SELECT * FROM $tbl"); } catch (\Throwable $e) { continue; }
        foreach ($rows as $row) foreach ($row as $col => $v) if (is_string($v) && str_contains($v, $needle)) $hits[] = "$tbl.$col";
    }
    return array_values(array_unique($hits));
}

register_shutdown_function(function () use ($pdo, &$T, $CASE, $SECRET, $cid, $maxAudit, $maxQueue, &$shareId) {
    $resp = (string)ob_get_clean();
    $json = json_decode($resp, true) ?: [];
    header('Content-Type: text/plain; charset=utf-8', true, 200);
    echo "Przypadek: $CASE\n";
    t_ok(!str_contains($resp, $SECRET), 'odpowiedź JSON nie zawiera sekretu');
    t_ok(!preg_match('~/s/[0-9a-f-]{36}#~', $resp), 'odpowiedź JSON nie zawiera linku z kluczem');
    t_ok(t_db_contains($SECRET) === [], 'sekretu nie ma w bazie' . (($h = t_db_contains($SECRET)) ? ' (' . implode(', ', $h) . ')' : ''));
    t_ok(t_db_contains('/s/0f0e0d0c-1111-4222-8333-444455556666#') === [], 'linku z kluczem nie ma w bazie');
    t_ok(!str_contains(json_encode($T['http']), $SECRET), 'do API Sekretów nie poszedł jawny tekst');
    $share = db_one("SELECT * FROM crm_secret_shares WHERE contact_id=? ORDER BY id DESC LIMIT 1", [$cid]);
    $audit = db_all("SELECT action, details FROM audit_logs WHERE id > ? ORDER BY id", [$maxAudit]);
    $acts  = array_column($audit, 'action');

    if ($CASE === 'email' || $CASE === 'sms') {
        t_ok(($json['ok'] ?? false) === true, 'wysyłka przyjęta: ' . ($json['message'] ?? $json['error'] ?? $resp));
        t_ok(($T['http'][0]['method'] ?? '') === 'POST' && str_ends_with($T['http'][0]['url'] ?? '', '/api/v1/secrets'), 'POST /api/v1/secrets');
        t_ok(($T['http'][0]['body']['expires'] ?? '') === '3D' && ($T['http'][0]['body']['maxViews'] ?? 0) === 2, 'ważność 3D i 2 otwarcia w API');
        $body = $CASE === 'email' ? ($T['mail']['mail']['text'] ?? '') : ($T['sms']['text'] ?? '');
        t_ok((bool)preg_match('~https://sekrety\.test\.invalid/s/0f0e0d0c-1111-4222-8333-444455556666#([A-Za-z0-9_-]{43})~', $body, $m), 'wiadomość ma pełny link z kluczem');
        // klucz z linku odszyfrowuje treść zapisaną w Sekretach = sekret
        $key = base64_decode(strtr(($m[1] ?? '') . '=', '-_', '+/'));
        $raw = base64_decode($T['http'][0]['body']['content'] ?? '');
        $pt = openssl_decrypt(substr($raw, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($T['http'][0]['body']['iv'] ?? ''), substr($raw, -16));
        t_ok($pt === $SECRET, 'link odszyfrowuje dokładnie wysłany sekret');
        t_ok($share && $share['status'] === 'wysłany' && $share['link'] === 'https://sekrety.test.invalid/s/0f0e0d0c-1111-4222-8333-444455556666', 'crm_secret_shares: link bez klucza, stan wysłany');
        t_ok($share && (int)$share['sent_by'] > 0 && $share['expires_at'] !== '' && (int)$share['max_views'] === 2, 'crm_secret_shares: kto, termin, otwarcia');
        t_ok(in_array('crm.secret_send', $acts, true), 'audit_logs: crm.secret_send');
        t_ok((int)(db_one("SELECT COUNT(*) n FROM crm_communications WHERE contact_id=? AND template_name='Sekrety FEER'", [$cid])['n'] ?? 0) === 1, 'historia komunikacji kontaktu: 1 wpis');
        if ($CASE === 'email') {
            t_ok(($T['mail']['to'] ?? '') === 'anna.sekret@example.invalid', 'mail do adresu kontaktu');
            t_ok(str_contains($T['mail']['mail']['text'] ?? '', 'Dzień dobry Anna,') && str_contains($T['mail']['mail']['text'] ?? '', '(konto testowe)'), 'mail: powitanie i opis');
            $q = db_one("SELECT * FROM mail_queue WHERE id > ? ORDER BY id DESC LIMIT 1", [$maxQueue]);
            t_ok($q && str_contains((string)$q['body_text'], '[klucz usunięty z kopii w SZO]') && str_contains((string)$q['body_html'], '[klucz usunięty z kopii w SZO]'), 'kopia w mail_queue bez klucza');
        } else {
            t_ok(mb_strlen($T['sms']['text'] ?? '') <= CRM_SEKRETY_SMS_MAX, 'SMS ≤ ' . CRM_SEKRETY_SMS_MAX . ' znaków (' . mb_strlen($T['sms']['text'] ?? '') . ')');
            t_ok(str_contains($T['sms']['phone'] ?? '', '600100200'), 'SMS na numer kontaktu');
            t_ok(!str_contains((string)json_encode($audit), '600100200'), 'audit_logs: numer zamaskowany');
        }
    } elseif ($CASE === 'mailfail') {
        t_ok(($json['ok'] ?? true) === false && str_contains((string)($json['error'] ?? ''), 'unieważniony'), 'błąd zgłoszony: ' . ($json['error'] ?? ''));
        t_ok(in_array('DELETE', array_column($T['http'], 'method'), true), 'sekret usunięty w Sekretach po błędzie');
        t_ok($share && $share['status'] === 'błąd', 'crm_secret_shares: stan błąd');
        $q = db_one("SELECT * FROM mail_queue WHERE id > ? ORDER BY id DESC LIMIT 1", [$maxQueue]);
        t_ok($q && $q['status'] === 'cancelled', 'niewysłany mail anulowany w kolejce');
        t_ok(in_array('crm.secret_send_failed', $acts, true), 'audit_logs: crm.secret_send_failed');
        t_ok((int)(db_one("SELECT COUNT(*) n FROM crm_communications WHERE contact_id=?", [$cid])['n'] ?? 0) === 0, 'bez wpisu w historii komunikacji');
    } elseif ($CASE === 'revoke') {
        t_ok($shareId > 0 && ($json['ok'] ?? false) === true, 'unieważnienie przyjęte: ' . ($json['message'] ?? $json['error'] ?? ''));
        t_ok(($T['http'][0]['method'] ?? '') === 'DELETE' && str_ends_with($T['http'][0]['url'] ?? '', '/api/v1/secrets/0f0e0d0c-1111-4222-8333-444455556666'), 'DELETE /api/v1/secrets/{id}');
        t_ok($share && $share['status'] === 'unieważniony' && $share['deleted_at'] !== null, 'crm_secret_shares: unieważniony');
        t_ok(in_array('crm.secret_revoke', $acts, true), 'audit_logs: crm.secret_revoke');
    } elseif ($CASE === 'nokey') {
        t_ok(($json['ok'] ?? true) === false && str_contains((string)($json['error'] ?? ''), 'nie są skonfigurowane'), 'bez klucza: czytelny błąd');
        t_ok($T['http'] === [] && $T['mail'] === null, 'bez klucza: nic nie wysłano');
        t_ok(!$share, 'bez klucza: brak wpisu wysyłki');
    }

    try { session_write_close(); } catch (\Throwable $e) {}   // zapis sesji wpada do transakcji i też się wycofa
    $pdo->rollBack();
    t_ok((int)(db_one("SELECT COUNT(*) n FROM crm_contacts WHERE id=?", [$cid])['n'] ?? 1) === 0, 'ROLLBACK: kontakt testowy wycofany');
    t_ok((int)(db_one("SELECT COUNT(*) n FROM crm_secret_shares WHERE contact_id=?", [$cid])['n'] ?? 1) === 0, 'ROLLBACK: wysyłki wycofane');
    echo 'WYNIK ' . ($T['fails'] === 0 ? 'OK' : 'BŁĘDY') . ': ' . ($T['n'] - $T['fails']) . '/' . $T['n'] . " ($CASE)\n";
});

ob_start();
require $ROOT . '/crm/api/secret_send.php';
