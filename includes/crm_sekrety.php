<?php
/**
 * includes/crm_sekrety.php — wysyłanie sekretów (haseł, danych dostępowych) do kontaktów CRM
 * jednorazowym linkiem Sekrety FEER (sekrety.feer.org.pl, alancwoo/secret w wersji FEER, API v1).
 *
 * Jak w stud-konta (includes/sekrety.php): szyfrujemy sami, tak jak przeglądarka w Sekretach
 * (AES-256-GCM, content = base64(szyfrogram + tag), iv = base64(12 bajtów)), klucz trafia tylko do
 * fragmentu linku (#k, base64url), więc serwer Sekretów nie zna treści.
 *
 * Czego SZO NIE zapisuje: treści sekretu ani pełnego linku z kluczem (ani w bazie, ani w logach, ani
 * w odpowiedziach). Pełny link istnieje tylko w pamięci na czas wysyłki i w samej wiadomości do kontaktu.
 * Kopia maila w mail_queue dostaje link bez klucza, historia komunikacji kontaktu i audit_logs też.
 * W crm_secret_shares zostaje: id sekretu, link bez klucza, termin ważności, liczba otwarć, kanał,
 * adresat, kto i kiedy wysłał.
 *
 * Ustawienia (CRM → Ustawienia → Sekrety FEER): crm_sekrety_url, crm_sekrety_key_enc (klucz API
 * zaszyfrowany kluczem z APP_KEY; po stronie Sekretów w .env API_KEYS="szo:<sha256 klucza>").
 *
 * Zaczepy testowe (tylko testy, cli/test_crm_sekrety_cgi.php): $GLOBALS['__crm_sekrety_http'],
 * $GLOBALS['__crm_sekrety_mailer'], $GLOBALS['__crm_sekrety_sms'] — wywoływalne zamiast HTTP, poczty i SMS-a.
 */
declare(strict_types=1);

/** Ważność linku: kod API Sekretów => etykieta (API przyjmuje najwyżej 7 dni). */
const CRM_SEKRETY_EXPIRES = ['T1H' => '1 godzina', 'T12H' => '12 godzin', '1D' => '1 dzień', '3D' => '3 dni', '7D' => '7 dni'];
const CRM_SEKRETY_DEFAULT_URL = 'https://sekrety.feer.org.pl';
/** Limit SMS-a w kodowaniu UTF (SerwerSMS: 6 części po 67 znaków). */
const CRM_SEKRETY_SMS_MAX = 402;

// ── Ustawienia ───────────────────────────────────────────────────────────────

function crm_sekrety_url(): string {
    $u = trim(crm_setting('crm_sekrety_url'));
    return rtrim($u !== '' ? $u : CRM_SEKRETY_DEFAULT_URL, '/');
}

/** Adres musi być https (http tylko dla localhost, do testów lokalnych). */
function crm_sekrety_url_valid(string $url): bool {
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !empty($p['query']) || !empty($p['fragment']) || !empty($p['user'])) return false;
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    return $scheme === 'https' || ($scheme === 'http' && in_array($p['host'], ['localhost', '127.0.0.1'], true));
}

function _crm_sekrety_box_key(): string {
    if (!defined('APP_KEY') || APP_KEY === '') throw new RuntimeException('Brak APP_KEY w konfiguracji SZO.');
    return hash('sha256', 'crm_sekrety|' . APP_KEY, true);
}

/** Szyfruje klucz API do zapisu w settings (v1: base64(iv12 + tag16 + szyfrogram)). */
function crm_sekrety_key_encrypt(string $plain): string {
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', _crm_sekrety_box_key(), OPENSSL_RAW_DATA, $iv, $tag, 'crm_sekrety', 16);
    if ($ct === false) throw new RuntimeException('Nie udało się zaszyfrować klucza API.');
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

function crm_sekrety_key_decrypt(string $enc): ?string {
    if (!str_starts_with($enc, 'v1:')) return null;
    $raw = base64_decode(substr($enc, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    try {
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', _crm_sekrety_box_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'crm_sekrety');
    } catch (\Throwable $e) {
        return null;
    }
    return $pt === false ? null : $pt;
}

/** Klucz API Sekretów (null = nieustawiony albo nie da się odszyfrować, np. po zmianie APP_KEY). */
function crm_sekrety_key(): ?string {
    $enc = crm_setting('crm_sekrety_key_enc');
    return $enc === '' ? null : crm_sekrety_key_decrypt($enc);
}

function crm_sekrety_enabled(): bool {
    return crm_sekrety_url_valid(crm_sekrety_url()) && crm_sekrety_key() !== null;
}

// ── Tabela wysyłek ───────────────────────────────────────────────────────────

function crm_sekrety_migrate(): void {
    static $done = false;
    if ($done) return;
    $pdo = crm_db();
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pk = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_secret_shares (
        id           $pk,
        contact_id   INTEGER NOT NULL,
        secret_id    VARCHAR(40) NOT NULL DEFAULT '',
        link         VARCHAR(255) NOT NULL DEFAULT '',
        channel      VARCHAR(10) NOT NULL DEFAULT 'email',
        recipient    VARCHAR(255) NOT NULL DEFAULT '',
        label        VARCHAR(120) NOT NULL DEFAULT '',
        max_views    INTEGER NOT NULL DEFAULT 1,
        expires_at   VARCHAR(20) NOT NULL DEFAULT '',
        status       VARCHAR(20) NOT NULL DEFAULT 'wysłany',
        error        VARCHAR(500) NOT NULL DEFAULT '',
        sent_by      INTEGER NULL,
        sent_by_name VARCHAR(190) NOT NULL DEFAULT '',
        created_at   VARCHAR(20) NOT NULL DEFAULT '',
        deleted_at   VARCHAR(20) NULL
    )");
    try { $pdo->exec("CREATE INDEX " . ($mysql ? '' : 'IF NOT EXISTS ') . "idx_crm_secret_shares_contact ON crm_secret_shares(contact_id)"); } catch (\Throwable $e) {}
    // out = Fundacja → kontakt (karta CRM), in = kontakt → Fundacja (portal beneficjenta, crm_sekrety_receive)
    try { $pdo->exec("ALTER TABLE crm_secret_shares ADD COLUMN direction VARCHAR(5) NOT NULL DEFAULT 'out'"); } catch (\Throwable $e) {}
    $done = true;
}

/** Ostatnie wysyłki do kontaktu (bez treści — tej nie ma nigdzie). */
function crm_sekrety_shares(int $contactId, int $limit = 20): array {
    crm_sekrety_migrate();
    return crm_all("SELECT * FROM crm_secret_shares WHERE contact_id=? ORDER BY id DESC LIMIT " . max(1, min(200, $limit)), [$contactId]);
}

// ── API Sekretów ─────────────────────────────────────────────────────────────

/** @return array{status:int, json:?array} */
function crm_sekrety_request(string $method, string $path, ?array $body = null): array {
    $key = crm_sekrety_key();
    if ($key === null) throw new RuntimeException('Nie ustawiono klucza API Sekretów (CRM → Ustawienia → Sekrety FEER).');
    $url = crm_sekrety_url() . $path;
    if (isset($GLOBALS['__crm_sekrety_http']) && is_callable($GLOBALS['__crm_sekrety_http'])) {
        $r = ($GLOBALS['__crm_sekrety_http'])($method, $url, $body, $key);
        return ['status' => (int)($r['status'] ?? 0), 'json' => is_array($r['json'] ?? null) ? $r['json'] : null];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Content-Type: application/json', 'X-Api-Key: ' . $key],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($ch);
    if ($raw === false) throw new RuntimeException('Sekrety FEER nie odpowiadają (' . curl_error($ch) . ').');
    $json = json_decode((string)$raw, true);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => is_array($json) ? $json : null];
}

/**
 * Szyfruje tekst i zakłada sekret. Pełny link (z kluczem) zwracamy wyłącznie do wysyłki — nie zapisuj go.
 * @return array{id:string, url:string, link:string, expires:string, maxViews:int}
 */
function crm_sekrety_create(string $plain, string $expiresCode, int $maxViews): array {
    if (!isset(CRM_SEKRETY_EXPIRES[$expiresCode])) throw new RuntimeException('Nieprawidłowa ważność linku.');
    $key = random_bytes(32);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) throw new RuntimeException('Szyfrowanie sekretu nie powiodło się.');
    $maxViews = max(1, min(5, $maxViews));
    $res = crm_sekrety_request('POST', '/api/v1/secrets', [
        'content'  => base64_encode($ct . $tag),
        'iv'       => base64_encode($iv),
        'expires'  => $expiresCode,
        'maxViews' => $maxViews,
    ]);
    $id = (string)($res['json']['id'] ?? '');
    if ($res['status'] !== 201 || !preg_match('/\A[0-9a-f-]{36}\z/i', $id)) {
        $why = $res['status'] === 401 ? 'nieprawidłowy klucz API' : (string)($res['json']['error'] ?? 'brak szczegółów');
        throw new RuntimeException('Sekrety FEER odrzuciły zapis (HTTP ' . $res['status'] . ': ' . $why . ').');
    }
    $link = crm_sekrety_url() . '/s/' . $id;
    return [
        'id'       => $id,
        'url'      => $link . '#' . rtrim(strtr(base64_encode($key), '+/', '-_'), '='),
        'link'     => $link,
        'expires'  => crm_sekrety_expiry_local((string)($res['json']['expires'] ?? ''), $expiresCode),
        'maxViews' => (int)($res['json']['maxViews'] ?? $maxViews),
    ];
}

function crm_sekrety_delete(string $id): bool {
    if (!preg_match('/\A[0-9a-f-]{36}\z/i', $id)) return false;
    $res = crm_sekrety_request('DELETE', '/api/v1/secrets/' . rawurlencode($id));
    return $res['status'] === 200;
}

/** Termin ważności z API (UTC) w czasie lokalnym SZO, Y-m-d H:i:s; bez odpowiedzi — liczony z kodu. */
function crm_sekrety_expiry_local(string $apiExpires, string $code): string {
    try {
        $d = $apiExpires !== '' ? new DateTime($apiExpires, new DateTimeZone('UTC')) : null;
    } catch (\Throwable $e) {
        $d = null;
    }
    if (!$d) {
        $d = new DateTime('now', new DateTimeZone('UTC'));
        $d->add(new DateInterval(['T1H' => 'PT1H', 'T12H' => 'PT12H', '1D' => 'P1D', '3D' => 'P3D', '7D' => 'P7D'][$code] ?? 'P1D'));
    }
    $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
    return $d->format('Y-m-d H:i:s');
}

// ── Treść wiadomości ─────────────────────────────────────────────────────────

function crm_sekrety_org(): string {
    return defined('ORG_NAME') && ORG_NAME !== '' ? (string)ORG_NAME : 'Fundacja FEER';
}

function crm_sekrety_views_text(int $n): string {
    return $n <= 1 ? 'tylko raz' : $n . ' razy';
}

/** Imię z „Imię Nazwisko” (dla firm — bez imienia). */
function crm_sekrety_first_name(array $contact): string {
    if (!empty(CRM_CONTACT_TYPES[$contact['type'] ?? '']['org_like'] ?? false)) return '';
    $p = preg_split('/\s+/u', trim((string)($contact['imie_nazwisko'] ?? '')));
    return (string)($p[0] ?? '');
}

/** @return array{subject:string, text:string, html:string} */
function crm_sekrety_email(array $contact, array $s, string $sender, string $label): array {
    $org   = crm_sekrety_org();
    $first = crm_sekrety_first_name($contact);
    $opis  = $label !== '' ? ' (' . $label . ')' : '';
    $term  = date('d.m.Y, H:i', strtotime($s['expires']));
    $views = crm_sekrety_views_text((int)$s['maxViews']);
    $hello = 'Dzień dobry' . ($first !== '' ? ' ' . $first : '') . ',';
    $p1 = $sender . ' z ' . $org . ' przesyła Ci dane dostępowe' . $opis . '. Dla bezpieczeństwa nie ma ich w tej wiadomości, otworzysz je pod linkiem:';
    $p2 = 'Link działa do ' . $term . ' i można go otworzyć ' . $views . ', potem dane znikną. Zapisz je od razu w bezpiecznym miejscu, na przykład w menedżerze haseł.';
    $p3 = 'Jeśli nie spodziewasz się tej wiadomości, nie otwieraj linku i odpisz nam.';
    $text = $hello . "\n\n" . $p1 . "\n\n" . $s['url'] . "\n\n" . $p2 . "\n\n" . $p3 . "\n\nPozdrawiamy\n" . $org . "\n";
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#1D1D1A">'
          . '<p>' . $e($hello) . '</p><p>' . $e($p1) . '</p>'
          . '<p><a href="' . $e($s['url']) . '" style="color:#0B4FC4;font-weight:bold;word-break:break-all">' . $e($s['url']) . '</a></p>'
          . '<p>' . $e($p2) . '</p><p>' . $e($p3) . '</p><p>Pozdrawiamy<br>' . $e($org) . '</p></div>';
    return ['subject' => 'Dane dostępowe od ' . $org, 'text' => $text, 'html' => $html];
}

/** SMS w UTF, najwyżej CRM_SEKRETY_SMS_MAX znaków (najpierw znika opis, potem nadawca). */
function crm_sekrety_sms_text(array $s, string $sender, string $label): string {
    $org  = crm_sekrety_org();
    $term = date('d.m H:i', strtotime($s['expires']));
    $opis = $label !== '' ? ' (' . $label . ')' : '';
    foreach ([[$sender, $opis], [$sender, ''], ['', '']] as [$who, $op]) {
        $msg = $org . ': ' . ($who !== '' ? $who . ' przesyła' : 'przesyłamy') . ' Ci dane dostępowe' . $op . '. Link ważny do ' . $term . ': ' . $s['url'];
        if (mb_strlen($msg) <= CRM_SEKRETY_SMS_MAX) return $msg;
    }
    return $msg;
}

// ── Wysyłka ──────────────────────────────────────────────────────────────────

/** @return array{ok:bool, queue_id:int, error:string} */
function crm_sekrety_mail_send(string $to, string $name, array $mail, int $contactId): array {
    if (isset($GLOBALS['__crm_sekrety_mailer']) && is_callable($GLOBALS['__crm_sekrety_mailer'])) {
        return ($GLOBALS['__crm_sekrety_mailer'])($to, $name, $mail, $contactId);
    }
    require_once __DIR__ . '/mail_queue.php';
    $qid = (int)mail_queue_add($to, $name, $mail['subject'], $mail['html'], $mail['text'], 'crm_secret', $contactId, '', true);
    if ($qid <= 0) return ['ok' => false, 'queue_id' => 0, 'error' => 'Ten adres jest wyłączony z wysyłki.'];
    $row = db_one("SELECT status, last_error FROM mail_queue WHERE id=?", [$qid]);
    return ['ok' => ($row['status'] ?? '') === 'sent', 'queue_id' => $qid, 'error' => (string)($row['last_error'] ?? '')];
}

/** Kopia maila w kolejce dostaje link bez klucza; niewysłany mail jest anulowany (nie wyjdzie później). */
function crm_sekrety_mail_scrub(int $queueId, string $fullUrl, string $link, bool $sent): void {
    if ($queueId <= 0) return;
    $row = db_one("SELECT body_html, body_text FROM mail_queue WHERE id=?", [$queueId]);
    if (!$row) return;
    $mask = $link . ' [klucz usunięty z kopii w SZO]';
    $set = 'body_html=?, body_text=?' . ($sent ? '' : ", status='cancelled'");
    db()->prepare("UPDATE mail_queue SET $set WHERE id=?")
        ->execute([str_replace($fullUrl, $mask, (string)$row['body_html']), str_replace($fullUrl, $mask, (string)$row['body_text']), $queueId]);
}

/** @return string niepusty = przyjęty (nazwa dostawcy) */
function crm_sekrety_sms_send(string $phone, string $text): string {
    if (isset($GLOBALS['__crm_sekrety_sms']) && is_callable($GLOBALS['__crm_sekrety_sms'])) {
        return (string)($GLOBALS['__crm_sekrety_sms'])($phone, $text);
    }
    require_once __DIR__ . '/sms.php';
    // Wysyłka ręczna pracownika: bez kolejki godzin ciszy (sms_deferred zapisałoby link z kluczem w bazie).
    $prev = $GLOBALS['__sms_quiet_bypass'] ?? null;
    $GLOBALS['__sms_quiet_bypass'] = true;
    try {
        return sms_send($phone, $text, 'crm_secret');
    } finally {
        if ($prev === null) unset($GLOBALS['__sms_quiet_bypass']); else $GLOBALS['__sms_quiet_bypass'] = $prev;
    }
}

function crm_sekrety_mask_phone(string $phone): string {
    $d = preg_replace('/\D/', '', $phone);
    return strlen($d) > 3 ? str_repeat('•', max(0, strlen($d) - 3)) . substr($d, -3) : $d;
}

/**
 * Tworzy jednorazowy link i wysyła go kontaktowi. Treści sekretu nie zapisuje nigdzie.
 *
 * @param array $opt channel (email|sms), expires (kod z CRM_SEKRETY_EXPIRES), max_views (1–5), label (opis, bez sekretu)
 * @return array{ok:bool, error?:string, share?:array}
 */
function crm_sekrety_send(array $contact, string $secret, array $opt, array $user): array {
    crm_sekrety_migrate();
    $cid     = (int)$contact['id'];
    $channel = ($opt['channel'] ?? 'email') === 'sms' ? 'sms' : 'email';
    $expires = (string)($opt['expires'] ?? '1D');
    $views   = max(1, min(5, (int)($opt['max_views'] ?? 1)));
    $label   = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($opt['label'] ?? ''))), 0, 60);
    $uid     = (int)($user['id'] ?? 0);
    $sender  = trim((string)($user['name'] ?? '')) ?: trim(((string)($user['first_name'] ?? '')) . ' ' . ((string)($user['last_name'] ?? ''))) ?: 'Pracownik';

    if (!crm_sekrety_enabled()) return ['ok' => false, 'error' => 'Sekrety FEER nie są skonfigurowane (CRM → Ustawienia → Sekrety FEER).'];
    if (trim($secret) === '') return ['ok' => false, 'error' => 'Wpisz sekret do wysłania.'];
    if (mb_strlen($secret) > 10000) return ['ok' => false, 'error' => 'Sekret może mieć najwyżej 10 000 znaków.'];
    if (!isset(CRM_SEKRETY_EXPIRES[$expires])) return ['ok' => false, 'error' => 'Wybierz ważność linku.'];
    if ($label !== '' && str_contains($secret, $label) && mb_strlen($label) >= 4) {
        return ['ok' => false, 'error' => 'Opis nie może zawierać sekretu: opis trafia do wiadomości i historii.'];
    }

    if ($channel === 'email') {
        $recipient = trim((string)($contact['email'] ?? ''));
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Kontakt nie ma poprawnego adresu e-mail.'];
    } else {
        require_once __DIR__ . '/sms.php';
        $recipient = sms_normalize_phone((string)($contact['telefon'] ?? ''));
        if (strlen(preg_replace('/\D/', '', $recipient)) < 9) return ['ok' => false, 'error' => 'Kontakt nie ma numeru telefonu.'];
        if (!isset($GLOBALS['__crm_sekrety_sms']) && !sms_channel_ready()) return ['ok' => false, 'error' => 'SMS nie jest skonfigurowany (Ustawienia SMS).'];
    }

    try {
        $s = crm_sekrety_create($secret, $expires, $views);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    unset($secret);

    $err = '';
    $qid = 0;
    if ($channel === 'email') {
        $mail = crm_sekrety_email($contact, $s, $sender, $label);
        try {
            $r = crm_sekrety_mail_send($recipient, (string)($contact['imie_nazwisko'] ?? ''), $mail, $cid);
            $qid = (int)($r['queue_id'] ?? 0);
            if (empty($r['ok'])) $err = 'Mail nie wyszedł' . (($r['error'] ?? '') !== '' ? ': ' . $r['error'] : '.');
        } catch (\Throwable $e) {
            $err = 'Mail nie wyszedł: ' . $e->getMessage();
        }
        try { crm_sekrety_mail_scrub($qid, $s['url'], $s['link'], $err === ''); } catch (\Throwable $e) { error_log('[crm_sekrety] scrub mail_queue #' . $qid . ': ' . $e->getMessage()); }
        $logText = $mail['subject'] . "\n\nWysłano jednorazowy link Sekrety FEER" . ($label !== '' ? ' (' . $label . ')' : '') . ': ' . $s['link']
                 . "\nWażny do " . date('d.m.Y H:i', strtotime($s['expires'])) . ', otwarć: ' . $s['maxViews'] . '. Treść sekretu i klucz linku nie są zapisywane w SZO.';
        unset($mail);
    } else {
        $text = crm_sekrety_sms_text($s, $sender, $label);
        try {
            if (crm_sekrety_sms_send($recipient, $text) === '') $err = 'SMS nie wyszedł (numer wyłączony z wysyłki).';
        } catch (\Throwable $e) {
            $err = 'SMS nie wyszedł: ' . (function_exists('sms_scrub') ? sms_scrub($e->getMessage()) : $e->getMessage());
        }
        $logText = 'SMS z jednorazowym linkiem Sekrety FEER' . ($label !== '' ? ' (' . $label . ')' : '') . ': ' . $s['link']
                 . "\nWażny do " . date('d.m.Y H:i', strtotime($s['expires'])) . ', otwarć: ' . $s['maxViews'] . '. Treść sekretu i klucz linku nie są zapisywane w SZO.';
        unset($text);
    }
    $fullUrl = $s['url'];
    unset($s['url']);

    if ($err !== '') {
        try { crm_sekrety_delete($s['id']); } catch (\Throwable $e) { /* wygaśnie sam */ }
    }
    $err = str_replace($fullUrl, $s['link'], $err);
    unset($fullUrl);

    $now = date('Y-m-d H:i:s');
    $row = [
        'contact_id' => $cid, 'secret_id' => $s['id'], 'link' => $s['link'], 'channel' => $channel,
        'recipient' => $recipient, 'label' => $label, 'max_views' => (int)$s['maxViews'], 'expires_at' => $s['expires'],
        'status' => $err === '' ? 'wysłany' : 'błąd', 'error' => mb_substr($err, 0, 500),
        'sent_by' => $uid ?: null, 'sent_by_name' => mb_substr($sender, 0, 190), 'created_at' => $now,
    ];
    $row['id'] = crm_insert('crm_secret_shares', $row);

    if ($err === '') {
        try {
            crm_insert('crm_communications', ['contact_id' => $cid, 'channel' => $channel, 'direction' => 'out', 'template_name' => 'Sekrety FEER',
                'subject' => 'Dane dostępowe (jednorazowy link)', 'body' => $logText, 'status' => 'wysłana', 'sent_by' => $uid ?: null, 'sent_at' => $now]);
        } catch (\Throwable $e) { error_log('[crm_sekrety] historia komunikacji: ' . $e->getMessage()); }
    }
    crm_sekrety_audit($err === '' ? 'crm.secret_send' : 'crm.secret_send_failed', [
        'share_id' => $row['id'], 'contact_id' => $cid, 'channel' => $channel,
        'recipient' => $channel === 'sms' ? crm_sekrety_mask_phone($recipient) : $recipient,
        'secret_id' => $s['id'], 'expires' => $s['expires'], 'max_views' => (int)$s['maxViews'],
    ] + ($err !== '' ? ['error' => mb_substr($err, 0, 250)] : []), $uid);

    if ($err !== '') return ['ok' => false, 'error' => $err . ' Link został unieważniony.', 'share' => $row];
    return ['ok' => true, 'share' => $row];
}

/** Unieważnia wysłany link (usuwa sekret w Sekretach). */
function crm_sekrety_revoke(int $shareId, int $contactId, array $user): array {
    crm_sekrety_migrate();
    $row = crm_one("SELECT * FROM crm_secret_shares WHERE id=? AND contact_id=?", [$shareId, $contactId]);
    if (!$row) return ['ok' => false, 'error' => 'Nie ma takiej wysyłki.'];
    if ($row['status'] !== 'wysłany') return ['ok' => false, 'error' => 'Ten link jest już nieaktywny.'];
    try {
        $deleted = crm_sekrety_delete((string)$row['secret_id']);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    $now = date('Y-m-d H:i:s');
    crm_db()->prepare("UPDATE crm_secret_shares SET status='unieważniony', deleted_at=? WHERE id=?")->execute([$now, $shareId]);
    crm_sekrety_audit('crm.secret_revoke', ['share_id' => $shareId, 'contact_id' => $contactId, 'secret_id' => $row['secret_id'], 'existed' => $deleted], (int)($user['id'] ?? 0));
    return ['ok' => true, 'existed' => $deleted];
}

function crm_sekrety_audit(string $action, array $details, int $uid): void {
    if (!function_exists('audit_log')) @include_once dirname(__DIR__) . '/modules/audit_logs/logic/audit_logs.php';
    try { if (function_exists('audit_log')) audit_log($action, $details, $uid ?: null); } catch (\Throwable $e) { error_log('[crm_sekrety] audit_log: ' . $e->getMessage()); }
}


// ── Od beneficjenta (portal) ─────────────────────────────────────────────────

/** Kto dostaje dane przekazane w portalu: opiekun kontaktu, a bez opiekuna adres Fundacji. @return array{email:string, name:string, uid:int} */
function crm_sekrety_inbox_for(array $contact): array {
    $u = !empty($contact['owner_id']) ? db_one("SELECT id, name, email FROM users WHERE id=? AND COALESCE(is_active,1)=1", [(int)$contact['owner_id']]) : null;
    if ($u && filter_var(trim((string)$u['email']), FILTER_VALIDATE_EMAIL)) return ['email' => trim((string)$u['email']), 'name' => (string)$u['name'], 'uid' => (int)$u['id']];
    $org = trim((string)(function_exists('org_setting') ? org_setting('org_email') : ''));
    return ['email' => filter_var($org, FILTER_VALIDATE_EMAIL) ? $org : '', 'name' => 'Biuro ' . crm_sekrety_org(), 'uid' => 0];
}

/** Mail do pracownika z linkiem do danych od beneficjenta. Treść w stylu humanizera. @return array{subject:string, text:string, html:string} */
function crm_sekrety_email_in(array $contact, array $s, string $label, ?array $actor): array {
    $who   = (string)($contact['imie_nazwisko'] ?? 'Beneficjent');
    $opis  = $label !== '' ? ' (' . $label . ')' : '';
    $term  = date('d.m.Y, H:i', strtotime($s['expires']));
    $card  = rtrim(APP_URL, '/') . '/crm/contact/view.php?id=' . (int)$contact['id'];
    $p1 = $actor ? $actor['name'] . ' wpisał(a) w portalu beneficjenta, w imieniu: ' . $who . ', poufne dane' . $opis . '. Otworzysz je pod linkiem:'
                 : $who . ' przekazuje przez portal beneficjenta poufne dane' . $opis . '. Otworzysz je pod linkiem:';
    $p2 = 'Link działa do ' . $term . ' i otworzy się tylko raz. Zapisz dane od razu tam, gdzie powinny trafić. SZO ich nie przechowuje.';
    $p3 = 'Karta kontaktu w CRM: ' . $card;
    $text = "Dzień dobry,\n\n" . $p1 . "\n\n" . $s['url'] . "\n\n" . $p2 . "\n\n" . $p3 . "\n";
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:#1D1D1A">'
          . '<p>Dzień dobry,</p><p>' . $e($p1) . '</p>'
          . '<p><a href="' . $e($s['url']) . '" style="color:#0B4FC4;font-weight:bold;word-break:break-all">' . $e($s['url']) . '</a></p>'
          . '<p>' . $e($p2) . '</p><p><a href="' . $e($card) . '" style="color:#0B4FC4">Karta kontaktu w CRM</a></p></div>';
    return ['subject' => 'Poufne dane z portalu: ' . $who, 'text' => $text, 'html' => $html];
}

/**
 * Beneficjent przekazuje Fundacji poufne dane przez portal: jednorazowy link (3 dni, 1 otwarcie) idzie mailem do opiekuna
 * kontaktu albo na adres Fundacji. W SZO zostaje link bez klucza, termin i notatka na karcie; treści nie ma nigdzie.
 * $actor: pracownik działający w imieniu beneficjenta (crm_portal_actor) albo null.
 * @return array{ok:bool, error?:string, to?:string}
 */
function crm_sekrety_receive(array $contact, string $secret, string $label, ?array $actor = null): array {
    crm_sekrety_migrate();
    $cid   = (int)$contact['id'];
    $label = mb_substr(trim(preg_replace('/\s+/u', ' ', $label)), 0, 60);
    if (!crm_sekrety_enabled()) return ['ok' => false, 'error' => 'Przekazywanie danych jest chwilowo niedostępne. Napisz do nas w sprawach.'];
    if (trim($secret) === '') return ['ok' => false, 'error' => 'Wpisz dane do przekazania.'];
    if (mb_strlen($secret) > 10000) return ['ok' => false, 'error' => 'Dane mogą mieć najwyżej 10 000 znaków.'];
    if ($label !== '' && mb_strlen($label) >= 4 && str_contains($secret, $label)) return ['ok' => false, 'error' => 'Opis nie może zawierać samych danych: opis widać w historii.'];
    $to = crm_sekrety_inbox_for($contact);
    if ($to['email'] === '') return ['ok' => false, 'error' => 'Nie mamy adresu, na który moglibyśmy to przekazać. Napisz do nas w sprawach.'];

    try { $s = crm_sekrety_create($secret, '3D', 1); }
    catch (\Throwable $e) { return ['ok' => false, 'error' => 'Nie udało się zapisać danych. Spróbuj za chwilę.']; }
    unset($secret);

    $mail = crm_sekrety_email_in($contact, $s, $label, $actor);
    $err = ''; $qid = 0;
    try {
        $r = crm_sekrety_mail_send($to['email'], $to['name'], $mail, $cid);
        $qid = (int)($r['queue_id'] ?? 0);
        if (empty($r['ok'])) $err = 'Mail nie wyszedł' . (($r['error'] ?? '') !== '' ? ': ' . $r['error'] : '.');
    } catch (\Throwable $e) { $err = 'Mail nie wyszedł: ' . $e->getMessage(); }
    try { crm_sekrety_mail_scrub($qid, $s['url'], $s['link'], $err === ''); } catch (\Throwable $e) {}
    $err = str_replace($s['url'], $s['link'], $err);
    unset($s['url'], $mail);
    if ($err !== '') { try { crm_sekrety_delete($s['id']); } catch (\Throwable $e) {} }

    $now = date('Y-m-d H:i:s');
    $by = $actor ? 'Pracownik ' . $actor['name'] . ' w imieniu beneficjenta (portal)' : 'Beneficjent (portal)';
    $row = ['contact_id' => $cid, 'secret_id' => $s['id'], 'link' => $s['link'], 'channel' => 'email', 'direction' => 'in',
        'recipient' => $to['email'], 'label' => $label, 'max_views' => (int)$s['maxViews'], 'expires_at' => $s['expires'],
        'status' => $err === '' ? 'wysłany' : 'błąd', 'error' => mb_substr($err, 0, 500),
        'sent_by' => $actor ? (int)$actor['id'] : null, 'sent_by_name' => mb_substr($by, 0, 190), 'created_at' => $now];
    $row['id'] = crm_insert('crm_secret_shares', $row);
    if ($err === '') {
        try {
            db_insert('crm_notes', ['contact_id' => $cid, 'body' => $by . ': przekazano poufne dane' . ($label !== '' ? ' (' . $label . ')' : '')
                . ' przez Sekrety FEER. Jednorazowy link poszedł na ' . $to['email'] . ', ważny do ' . date('d.m.Y H:i', strtotime($s['expires']))
                . '. Treść i klucz linku nie są zapisywane w SZO.', 'created_by' => $actor ? (int)$actor['id'] : null, 'created_at' => $now]);
        } catch (\Throwable $e) {}
    }
    crm_sekrety_audit($err === '' ? 'crm.secret_receive' : 'crm.secret_receive_failed',
        ['share_id' => $row['id'], 'contact_id' => $cid, 'to' => $to['email'], 'secret_id' => $s['id'], 'actor' => $actor['id'] ?? null]
        + ($err !== '' ? ['error' => mb_substr($err, 0, 250)] : []), (int)($actor['id'] ?? 0));
    if ($err !== '') return ['ok' => false, 'error' => 'Nie udało się wysłać danych do Fundacji. Spróbuj za chwilę albo napisz do nas w sprawach.'];
    return ['ok' => true, 'to' => $to['uid'] ? $to['name'] : 'biuro Fundacji'];
}
