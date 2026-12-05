<?php
/**
 * includes/crm_ewidencja.php — karta uczestnika z Ewidencji TI (karty30/ti/dydaktyk/konta.php) w CRM (2026-12-04).
 *
 * Karta kontaktu ma zakładkę „Ewidencja IS”: ta sama karta uczestnika co w TI (dane konta, hasła, opiekun, upoważnieni,
 * płatności, produkty, teczka), renderowana przez konta.php w trybie CRM ($KK_CRM_ME). Formularze trafiają do
 * crm/ewidencja.php, który uruchamia tę samą obsługę z sesją i uprawnieniami użytkownika CRM, a przekierowania
 * konta.php?selected=… zamienia na adres karty kontaktu. Wejście na kartę w TI (GET konta.php?selected=…) przekierowuje do CRM.
 */

/** Kontakt CRM kursanta: potwierdzone powiązanie, a bez niego zgodny PESEL (bez odrzuconych). */
function crm_ewidencja_contact_for_client(int $client_id): ?int
{
    if ($client_id <= 0) return null;
    try {
        $r = db_one("SELECT l.contact_id FROM crm_beneficiary_links l JOIN crm_contacts c ON c.id=l.contact_id AND c.crm_active=1
                      WHERE l.client_id=? AND l.status='confirmed' ORDER BY l.contact_id LIMIT 1", [$client_id]);
        if ($r) return (int)$r['contact_id'];
        $cl = db_one("SELECT pesel FROM k30_clients WHERE id=?", [$client_id]);
        $p  = preg_replace('/\D+/', '', (string)($cl['pesel'] ?? ''));
        if (strlen($p) !== 11) return null;
        foreach (db_all("SELECT id, pesel FROM crm_contacts WHERE crm_active=1 AND pesel IS NOT NULL AND pesel <> '' AND REPLACE(REPLACE(pesel,' ',''),'-','')=?", [$p]) as $c) {
            if (!db_one("SELECT 1 FROM crm_beneficiary_links WHERE contact_id=? AND client_id=? AND status='rejected'", [(int)$c['id'], $client_id])) return (int)$c['id'];
        }
    } catch (\Throwable $e) {}
    return null;
}

/** Kontakt CRM konta kursanta (k30_ti_student_accounts.id). */
function crm_ewidencja_contact_for_account(int $account_id): ?int
{
    $a = db_one("SELECT client_id FROM k30_ti_student_accounts WHERE id=?", [$account_id]);
    return $a ? crm_ewidencja_contact_for_client((int)$a['client_id']) : null;
}

/** Adres karty kontaktu na zakładce „Ewidencja IS” z wybranym kontem i podzakładką. */
function crm_ewidencja_url(int $contact_id, int $account_id = 0, array $extra = []): string
{
    $q = ['id' => $contact_id] + ($account_id ? ['ewid' => $account_id] : []) + array_filter($extra, fn($v) => $v !== null && $v !== '');
    require_once __DIR__ . '/hostAliases.php';
    return szo_main_url() . '/crm/contact/view.php?' . http_build_query($q) . '#cv-tab-ewidencja';
}

/** Parametry konta.php (?selected / ?guardian / ?authp, ptab, …) → adres w CRM, albo null, gdy kursant nie ma kontaktu. */
function crm_ewidencja_url_from_query(array $q, ?int $contact_id = null): ?string
{
    $acc = (int)($q['selected'] ?? $q['guardian'] ?? $q['authp'] ?? 0);
    if (!$acc) return $contact_id ? crm_ewidencja_url($contact_id) : null;
    $cid = $contact_id ?: crm_ewidencja_contact_for_account($acc);
    if (!$cid) return null;
    $ptab = (string)($q['ptab'] ?? (isset($q['guardian']) ? 'opiekun' : (isset($q['authp']) ? 'upowaznieni' : '')));
    $keep = array_intersect_key($q, array_flip(['new_authp', 'pedit', 'pnew']));
    return crm_ewidencja_url($cid, $acc, ['ptab' => $ptab] + $keep);
}

/**
 * Przepisuje adresy w HTML karty: formularze bez action i odnośniki konta.php → crm/ewidencja.php (ta sama obsługa w CRM),
 * pozostałe ścieżki względne → bezwzględne adresy panelu TI.
 */
function crm_ewidencja_rewrite_html(string $html, int $contact_id, int $account_id): string
{
    $ti  = rtrim(APP_URL, '/') . '/karty30/ti/dydaktyk/';
    $ep  = rtrim(APP_URL, '/') . '/crm/ewidencja.php?' . http_build_query(['cid' => $contact_id, 'acc' => $account_id]);
    // <form method="post"> bez action → endpoint CRM
    $html = preg_replace_callback('/<form\b([^>]*)>/i', function ($m) use ($ep) {
        $attrs = $m[1];
        if (!preg_match('/\baction\s*=/i', $attrs) && preg_match('/\bmethod\s*=\s*["\']?post/i', $attrs)) return '<form action="' . htmlspecialchars($ep, ENT_QUOTES) . '"' . $attrs . '>';
        return $m[0];
    }, $html);
    // href/action/src względne
    return preg_replace_callback('/\b(href|action|src)="([^"]*)"/i', function ($m) use ($ti, $ep) {
        $v = html_entity_decode($m[2], ENT_QUOTES);
        if ($v === '' || preg_match('~^(#|/|[a-z][a-z0-9+.-]*:)~i', $v)) return $m[0];
        if (str_starts_with($v, 'dokumentyKursanta.php')) {
            $qs = (string)parse_url('x' . substr($v, 21), PHP_URL_QUERY);
            return $m[1] . '="' . htmlspecialchars($ep . '&_f=teczka' . ($qs !== '' ? '&' . $qs : ''), ENT_QUOTES) . '"';
        }
        if (str_starts_with($v, 'konta.php') || str_starts_with($v, '?')) {
            $qs = (string)parse_url('x' . ltrim(str_starts_with($v, '?') ? $v : substr($v, 9), ''), PHP_URL_QUERY);
            $frag = (string)parse_url('x' . (str_starts_with($v, '?') ? $v : substr($v, 9)), PHP_URL_FRAGMENT);
            $u = $ep . ($qs !== '' ? '&' . $qs : '') . ($frag !== '' ? '#' . $frag : '');
            return $m[1] . '="' . htmlspecialchars($u, ENT_QUOTES) . '"';
        }
        return $m[1] . '="' . htmlspecialchars($ti . $v, ENT_QUOTES) . '"';
    }, $html);
}

/**
 * Profil „dydaktyka” dla użytkownika CRM: kierownik/zastępca TI albo uprawnienie zapisu karty30 (jak dyd_is_staff).
 * Null = brak uprawnień do Ewidencji.
 */
function crm_ewidencja_profile(): ?array
{
    $u = function_exists('current_user') ? current_user() : null;
    if (!$u) return null;
    $full = db_one("SELECT * FROM users WHERE id=? AND is_active=1", [(int)$u['id']]);
    if (!$full) return null;
    require_once dirname(__DIR__) . '/karty30/ti/dydaktyk/auth.php';
    $p = dyd_profile_from_user($full);
    if (!$p || empty($p['is_staff'])) return null;
    $p['login_method'] = 'crm';
    return $p;
}

/**
 * Konta kursanta, które pokazuje zakładka „Ewidencja IS” kontaktu: własne (powiązane kartoteki kursanta) i dzieci /
 * osób pod opieką (relacje rodzic–dziecko, opiekun prawny–pod opieką w „Powiązanych kartotekach”). Rodzic przełącza się
 * między nimi na karcie. @return array<int,array{id:int,client_id:int,client_name:string,login:string,ward:string}>
 */
function crm_ewidencja_accounts(array $contact): array
{
    require_once __DIR__ . '/crm_beneficiary.php';
    require_once __DIR__ . '/crm_portal.php';
    $clients = [];
    try { foreach (crm_contact_beneficiaries($contact)['linked'] as $c) $clients[(int)$c['id']] = ''; } catch (\Throwable $e) {}
    try {
        foreach (crm_portal_ward_contacts((int)$contact['id']) as $w)
            foreach (crm_contact_beneficiaries($w)['linked'] as $c) $clients[(int)$c['id']] ??= (string)$w['imie_nazwisko'];
    } catch (\Throwable $e) {}
    if (!$clients) return [];
    $in = implode(',', array_fill(0, count($clients), '?'));
    $out = [];
    foreach (db_all("SELECT a.id, a.client_id, a.login, a.is_active, c.name AS client_name FROM k30_ti_student_accounts a
                     JOIN k30_clients c ON c.id=a.client_id WHERE a.client_id IN ($in) ORDER BY a.is_active DESC, c.name, a.id", array_keys($clients)) as $a) {
        $out[(int)$a['id']] = ['id' => (int)$a['id'], 'client_id' => (int)$a['client_id'], 'client_name' => (string)$a['client_name'],
                               'login' => (string)$a['login'], 'active' => (int)$a['is_active'], 'ward' => $clients[(int)$a['client_id']]];
    }
    return $out;
}

/**
 * Renderuje kartę uczestnika z konta.php w trybie CRM i zwraca HTML (z przepisanymi adresami).
 * Wołane z zakładki kontaktu; konta.php wolno dołączyć raz na żądanie (deklaruje funkcje).
 */
function crm_ewidencja_render(array $profile, int $contact_id, int $account_id, string $ptab = ''): string
{
    $saveGet = $_GET; $saveM = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $_SERVER['REQUEST_METHOD'] = 'GET';   // karta tylko się wyświetla — obsługa formularzy jest w crm/ewidencja.php
    $_GET = ['selected' => $account_id] + ($ptab !== '' ? ['ptab' => $ptab] : []) + array_intersect_key($saveGet, array_flip(['new_authp', 'pedit', 'pnew']));
    ob_start();
    try {
        (function () use ($profile) { $KK_CRM_ME = $profile; include dirname(__DIR__) . '/karty30/ti/dydaktyk/konta.php'; })();
    } catch (\Throwable $e) {
        ob_end_clean(); $_GET = $saveGet; $_SERVER['REQUEST_METHOD'] = $saveM;
        error_log('[crm_ewidencja] ' . $e->getMessage());
        return '<div class="alert alert-danger">Nie udało się wczytać karty z Ewidencji: ' . h($e->getMessage()) . '</div>';
    }
    $html = (string)ob_get_clean();
    $_GET = $saveGet; $_SERVER['REQUEST_METHOD'] = $saveM;
    return crm_ewidencja_rewrite_html($html, $contact_id, $account_id);
}
