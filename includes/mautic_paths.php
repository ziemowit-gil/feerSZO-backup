<?php
/**
 * includes/mautic_paths.php — ścieżki komunikacji: SZO ↔ Mautic (marketing.feer.org.pl).
 *
 * Podział pracy (jak Engagement Studio, ale bez dublowania Mautica):
 *   • scenariusz (seria maili, warunek „kliknął link”, dodanie tagu, powiadomienie
 *     koordynatora) buduje się w kampanii Mautica — tam jest edytor ścieżek,
 *   • SZO wysyła do ścieżki ludzi z kartoteki (grupa, tag, pojedyncze kontakty):
 *     zakłada/aktualizuje kontakt w Mauticu z tagami SZO i dopisuje do kampanii albo segmentu,
 *   • Mautic odsyła do SZO webhookiem otwarcia, kliknięcia i zmiany tagów —
 *     trafiają na kartę kontaktu, a tagi z Mautica do tagów SZO,
 *   • zadanie dla koordynatora tworzy akcja kampanii „SZO: utwórz zadanie”
 *     (wtyczka FeerCampaignBundle → includes/mautic_api.php, już istnieje).
 *
 * Ustawienia (tabela settings): mautic_url, mautic_user, mautic_pass (fcEncrypt),
 * mautic_webhook_secret (fcEncrypt). Hasła wpisuje administrator na stronie Ścieżki.
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';
require_once dirname(__DIR__) . '/modules/field_crypto/lib/fieldCrypto.php';

function mautic_paths_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    crm_migrate();
    $pdo = crm_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS mautic_contact_map (
        contact_id INTEGER PRIMARY KEY,
        mautic_id  INTEGER NOT NULL,
        synced_at  DATETIME
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mautic_events (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id INTEGER,
        mautic_id  INTEGER,
        email      TEXT,
        kind       TEXT NOT NULL,
        title      TEXT,
        url        TEXT,
        occurred_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mautic_events_contact ON mautic_events(contact_id, occurred_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mautic_enrollments (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        target_type TEXT NOT NULL,
        target_id   INTEGER NOT NULL,
        target_name TEXT,
        source      TEXT,
        added       INTEGER NOT NULL DEFAULT 0,
        skipped     INTEGER NOT NULL DEFAULT 0,
        failed      INTEGER NOT NULL DEFAULT 0,
        user_id     INTEGER,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
}

/* ── Konfiguracja ─────────────────────────────────────────────────────────── */

function mautic_cfg_secret(string $key): string
{
    $enc = (string)(db_one("SELECT value FROM settings WHERE key_=?", [$key])['value'] ?? '');
    if ($enc === '') return '';
    try { return (string)fcDecrypt($enc, 'settings.' . $key); } catch (\Throwable $e) { return ''; }
}

function mautic_cfg(): array
{
    $url = rtrim((string)(db_one("SELECT value FROM settings WHERE key_='mautic_url'")['value'] ?? ''), '/');
    return [
        'url'            => $url !== '' ? $url : 'https://marketing.feer.org.pl',
        'user'           => (string)(db_one("SELECT value FROM settings WHERE key_='mautic_user'")['value'] ?? ''),
        'pass'           => mautic_cfg_secret('mautic_pass'),
        'webhook_secret' => mautic_cfg_secret('mautic_webhook_secret'),
    ];
}

function mautic_cfg_save(string $url, string $user, ?string $pass, ?string $webhook_secret): void
{
    org_setting_set('mautic_url', rtrim(trim($url), '/'));
    org_setting_set('mautic_user', trim($user));
    if ($pass !== null && $pass !== '')                     org_setting_set('mautic_pass', (string)fcEncrypt($pass, 'settings.mautic_pass'));
    if ($webhook_secret !== null && $webhook_secret !== '') org_setting_set('mautic_webhook_secret', (string)fcEncrypt($webhook_secret, 'settings.mautic_webhook_secret'));
}

function mautic_configured(): bool
{
    $c = mautic_cfg();
    return $c['user'] !== '' && $c['pass'] !== '';
}

/* ── Klient API Mautica (Basic Auth) ──────────────────────────────────────── */

/** @return array{0:int,1:array} [status HTTP, odpowiedź JSON] */
function mautic_http(string $method, string $path, ?array $data = null): array
{
    $c = mautic_cfg();
    if ($c['user'] === '' || $c['pass'] === '') return [0, ['error' => 'Brak danych logowania do API Mautica.']];
    $ch = curl_init($c['url'] . '/api/' . ltrim($path, '/'));
    $headers = ['Accept: application/json'];
    if ($data !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $c['user'] . ':' . $c['pass'],
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) return [0, ['error' => 'Mautic nie odpowiada: ' . $err]];
    $json = json_decode((string)$body, true);
    return [$code, is_array($json) ? $json : ['error' => 'Nieczytelna odpowiedź Mautica (HTTP ' . $code . ').']];
}

function mautic_error_text(array $r): string
{
    if (!empty($r['errors'][0]['message'])) return (string)$r['errors'][0]['message'];
    return (string)($r['error'] ?? 'nieznany błąd');
}

/** Kampanie Mautica (ścieżki). */
function mautic_campaigns(): array
{
    [$code, $r] = mautic_http('GET', 'campaigns?limit=200&orderBy=name');
    if ($code !== 200) return ['error' => mautic_error_text($r)];
    $out = [];
    foreach ((array)($r['campaigns'] ?? []) as $c) {
        $out[] = ['id' => (int)$c['id'], 'name' => (string)$c['name'], 'published' => !empty($c['isPublished']),
                  'description' => (string)($c['description'] ?? '')];
    }
    return $out;
}

/** Segmenty Mautica. */
function mautic_segments(): array
{
    [$code, $r] = mautic_http('GET', 'segments?limit=300&orderBy=name');
    if ($code !== 200) return ['error' => mautic_error_text($r)];
    $out = [];
    foreach ((array)($r['lists'] ?? []) as $s) {
        $out[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'alias' => (string)($s['alias'] ?? '')];
    }
    return $out;
}

/** Tagi SZO kontaktu. */
function mautic_szo_tags(int $contact_id): array
{
    return array_map(fn($r) => (string)$r['tag'], crm_all("SELECT tag FROM crm_tags WHERE contact_id=? ORDER BY tag", [$contact_id]));
}

/**
 * Załóż albo zaktualizuj kontakt w Mauticu (Mautic łączy po e-mailu). Zwraca id Mautica albo 0.
 */
function mautic_upsert_contact(array $c, string &$error = ''): int
{
    $email = trim((string)($c['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $error = 'brak poprawnego e-maila'; return 0; }
    $first = (string)($c['imie'] ?? '');
    $last  = (string)($c['nazwisko'] ?? '');
    if ($first === '' && $last === '') {
        $parts = preg_split('/\s+/u', trim((string)$c['imie_nazwisko'])) ?: [];
        $last  = (string)array_pop($parts);
        $first = implode(' ', $parts);
    }
    $payload = ['email' => $email, 'firstname' => $first, 'lastname' => $last, 'overwriteWithBlank' => false];
    if (($c['type'] ?? '') !== 'osoba') $payload['company'] = (string)$c['imie_nazwisko'];
    if (!empty($c['telefon'])) $payload['phone'] = (string)$c['telefon'];
    $tags = mautic_szo_tags((int)$c['id']);
    if ($tags) $payload['tags'] = implode(',', $tags);
    [$code, $r] = mautic_http('POST', 'contacts/new', $payload);
    $mid = (int)($r['contact']['id'] ?? 0);
    if (!in_array($code, [200, 201], true) || !$mid) { $error = mautic_error_text($r); return 0; }
    $pdo = crm_db();
    $pdo->prepare("DELETE FROM mautic_contact_map WHERE contact_id=?")->execute([(int)$c['id']]);
    $pdo->prepare("INSERT INTO mautic_contact_map (contact_id, mautic_id, synced_at) VALUES (?,?,?)")
        ->execute([(int)$c['id'], $mid, date('Y-m-d H:i:s')]);
    return $mid;
}

/** Czy adres jest wykluczony z wysyłek (wypisanie, odbicie, skarga). */
function mautic_is_suppressed(string $email): bool
{
    try {
        return (bool)crm_one("SELECT 1 FROM crm_suppressions WHERE LOWER(email)=? LIMIT 1", [mb_strtolower(trim($email), 'UTF-8')]);
    } catch (\Throwable $e) { return false; }
}

/**
 * Dopisz kontakty SZO do kampanii albo segmentu Mautica.
 * @param string $type 'campaign' | 'segment'
 * @return array{added:int, skipped:int, failed:int, problems:string[]}
 */
function mautic_enroll(array $contact_ids, string $type, int $target_id, string $target_name = '', string $source = ''): array
{
    mautic_paths_migrate();
    $res = ['added' => 0, 'skipped' => 0, 'failed' => 0, 'problems' => []];
    $ids = array_values(array_unique(array_filter(array_map('intval', $contact_ids))));
    foreach ($ids as $cid) {
        $c = crm_one("SELECT * FROM crm_contacts WHERE id=? AND crm_active=1", [$cid]);
        if (!$c || !crm_can_access_contact($cid)) { $res['skipped']++; continue; }
        if (trim((string)$c['email']) === '' || mautic_is_suppressed((string)$c['email'])) { $res['skipped']++; continue; }
        $err = '';
        $mid = mautic_upsert_contact($c, $err);
        if (!$mid) { $res['failed']++; if (count($res['problems']) < 5) $res['problems'][] = $c['imie_nazwisko'] . ': ' . $err; continue; }
        $path = $type === 'segment' ? "segments/{$target_id}/contact/{$mid}/add" : "campaigns/{$target_id}/contact/{$mid}/add";
        [$code, $r] = mautic_http('POST', $path, []);
        if ($code === 200 && !empty($r['success'])) $res['added']++;
        else { $res['failed']++; if (count($res['problems']) < 5) $res['problems'][] = $c['imie_nazwisko'] . ': ' . mautic_error_text($r); }
    }
    crm_insert('mautic_enrollments', [
        'target_type' => $type, 'target_id' => $target_id, 'target_name' => mb_substr($target_name, 0, 200),
        'source' => mb_substr($source, 0, 200), 'added' => $res['added'], 'skipped' => $res['skipped'], 'failed' => $res['failed'],
        'user_id' => (int)(current_user()['id'] ?? 0) ?: null, 'created_at' => date('Y-m-d H:i:s'),
    ]);
    return $res;
}

/** Kontakty z grupy (z podgrupami) albo z tagu. */
function mautic_source_contacts(string $kind, string $value): array
{
    if ($kind === 'group') {
        $gid = (int)$value;
        $rows = crm_all("SELECT contact_id FROM crm_group_members WHERE group_id=?
                          UNION SELECT gm.contact_id FROM crm_group_members gm JOIN crm_groups g ON g.id=gm.group_id WHERE g.parent_id=?", [$gid, $gid]);
    } else {
        $rows = crm_all("SELECT contact_id FROM crm_tags WHERE tag=?", [$value]);
    }
    return array_map(fn($r) => (int)$r['contact_id'], $rows);
}

/* ── Webhook Mautica → SZO ────────────────────────────────────────────────── */

/** Mautic podpisuje treść: base64(HMAC-SHA256(treść, sekret)) w nagłówku Webhook-Signature. */
function mautic_webhook_verify(string $raw, string $signature): bool
{
    $secret = mautic_cfg()['webhook_secret'];
    if ($secret === '' || $signature === '') return false;
    return hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), trim($signature));
}

function mautic_contact_by_email(string $email): int
{
    $email = mb_strtolower(trim($email), 'UTF-8');
    if ($email === '') return 0;
    return (int)(crm_one("SELECT id FROM crm_contacts WHERE LOWER(TRIM(email))=? AND crm_active=1 ORDER BY id LIMIT 1", [$email])['id'] ?? 0);
}

/** E-mail z obiektu kontaktu w webhooku (różne kształty zależnie od zdarzenia). */
function mautic_lead_email_any(array $lead): string
{
    return (string)($lead['email'] ?? $lead['fields']['core']['email']['value'] ?? $lead['fields']['all']['email'] ?? '');
}

/**
 * Obsłuż treść webhooka. Zwraca liczbę zapisanych zdarzeń.
 * Obsługiwane: mautic.lead_post_save_update / _new (tagi), mautic.email_on_open,
 * mautic.page_on_hit (kliknięcia w linki śledzone i odwiedziny stron), mautic.form_on_submit.
 */
function mautic_webhook_handle(array $payload): int
{
    mautic_paths_migrate();
    $n = 0;
    $log = function (int $cid, int $mid, string $email, string $kind, string $title, string $url, string $at) use (&$n) {
        crm_insert('mautic_events', [
            'contact_id' => $cid ?: null, 'mautic_id' => $mid ?: null, 'email' => $email ?: null, 'kind' => $kind,
            'title' => mb_substr($title, 0, 300) ?: null, 'url' => mb_substr($url, 0, 500) ?: null,
            'occurred_at' => $at ?: date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $n++;
    };
    $at = fn($v) => $v ? date('Y-m-d H:i:s', strtotime((string)$v) ?: time()) : date('Y-m-d H:i:s');

    foreach ($payload as $event => $items) {
        if (!is_array($items)) continue;
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            switch ($event) {
                case 'mautic.lead_post_save_update':
                case 'mautic.lead_post_save_new':
                    $lead  = (array)($it['contact'] ?? $it['lead'] ?? []);
                    $email = mautic_lead_email_any($lead);
                    $cid   = mautic_contact_by_email($email);
                    if (!$cid) break;
                    // Tagi Mautica → tagi SZO (tylko dopisujemy; zdjęcie tagu w Mauticu nie kasuje go w SZO)
                    foreach ((array)($lead['tags'] ?? []) as $t) {
                        $tag = trim((string)(is_array($t) ? ($t['tag'] ?? '') : $t));
                        if ($tag === '' || mb_strlen($tag) > 60) continue;
                        if (!crm_one("SELECT 1 FROM crm_tags WHERE contact_id=? AND tag=?", [$cid, $tag])) {
                            crm_insert('crm_tags', ['contact_id' => $cid, 'tag' => $tag, 'created_at' => date('Y-m-d H:i:s')]);
                            $log($cid, (int)($lead['id'] ?? 0), $email, 'tag', 'Tag z Mautica: ' . $tag, '', '');
                        }
                    }
                    break;
                case 'mautic.email_on_open':
                    $stat  = (array)($it['stat'] ?? []);
                    $lead  = (array)($stat['lead'] ?? []);
                    $email = mautic_lead_email_any($lead) ?: (string)($stat['emailAddress'] ?? '');
                    $log(mautic_contact_by_email($email), (int)($lead['id'] ?? 0), $email, 'open',
                         'Otworzył(a) e-mail: ' . (string)($stat['email']['name'] ?? $stat['email']['subject'] ?? ''), '', $at($stat['dateRead'] ?? null));
                    break;
                case 'mautic.page_on_hit':
                    $hit   = (array)($it['hit'] ?? []);
                    $lead  = (array)($hit['lead'] ?? []);
                    $email = mautic_lead_email_any($lead);
                    $url   = (string)($hit['url'] ?? '');
                    $isClick = !empty($hit['email']) || !empty($hit['redirect']);
                    $log(mautic_contact_by_email($email), (int)($lead['id'] ?? 0), $email, $isClick ? 'click' : 'visit',
                         ($isClick ? 'Kliknął(-ęła) link' : 'Odwiedził(a) stronę') . (!empty($hit['email']['name']) ? ' w e-mailu: ' . $hit['email']['name'] : ''),
                         $url, $at($hit['dateHit'] ?? null));
                    break;
                case 'mautic.form_on_submit':
                    $sub   = (array)($it['submission'] ?? []);
                    $lead  = (array)($sub['lead'] ?? []);
                    $email = mautic_lead_email_any($lead);
                    $log(mautic_contact_by_email($email), (int)($lead['id'] ?? 0), $email, 'form',
                         'Wysłał(a) formularz: ' . (string)($sub['form']['name'] ?? ''), (string)($sub['referer'] ?? ''), $at($sub['dateSubmitted'] ?? null));
                    break;
            }
        }
    }
    return $n;
}

/** Ostatnie zdarzenia z Mautica dla kontaktu (karta kontaktu). */
function mautic_events_for_contact(int $contact_id, int $limit = 15): array
{
    mautic_paths_migrate();
    return crm_all("SELECT * FROM mautic_events WHERE contact_id=? ORDER BY occurred_at DESC, id DESC LIMIT " . max(1, min(100, $limit)), [$contact_id]);
}

const MAUTIC_EVENT_ICONS = ['open' => 'bi-envelope-open', 'click' => 'bi-cursor', 'visit' => 'bi-globe', 'form' => 'bi-ui-checks', 'tag' => 'bi-tag'];
