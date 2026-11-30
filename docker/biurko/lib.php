<?php
/**
 * docker/biurko/lib.php — biurko.feer.org.pl: miejsce startowe Fundacji FEER (od 1 grudnia 2026).
 * Logowanie jednokrotne (Logto, OIDC kod + PKCE, klient poufny), dane osoby z SZO (api/internal/nc_pulpit.php?profile=1).
 *
 * config.php (na serwerze, poza repozytorium, chmod 600):
 *   <?php return ['logto_client_id' => '…', 'logto_client_secret' => '…',
 *                 'szo_key' => '<ustawienie SZO roundcube_signature_key>',
 *                 'm365_key' => '<ustawienie SZO biurko_m365_key, cli/biurko_m365_key.php>'];
 * Microsoft 365 (m365.php): token dostępu Logto z logowania trzymamy w sesji (ok. 1 h) i przekazujemy do SZO
 * (api/internal/biurko_m365.php), który sam pyta Logto, kim jest osoba. Po wygaśnięciu tokenu strona prosi o ponowne logowanie.
 * Adres powrotu w Logto: https://biurko.feer.org.pl/callback.php, po wylogowaniu: https://biurko.feer.org.pl/
 */

const LOGTO_ISSUER = 'https://logto.feer.org.pl/oidc';
const SZO_URL = 'https://szo.feer.org.pl';

function cfg(string $k): string
{
    static $c = null;
    if ($c === null) $c = is_file(__DIR__ . '/config.php') ? (array)require __DIR__ . '/config.php' : [];
    return (string)($c[$k] ?? '');
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function sess(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('feer_biurko');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function sso_ready(): bool { return cfg('logto_client_id') !== '' && cfg('logto_client_secret') !== ''; }

/** Zalogowana osoba albo null (sesja 12 h). */
function me(): ?array
{
    sess();
    $u = $_SESSION['me'] ?? null;
    return (is_array($u) && (int)$u['at'] > time() - 43200) ? $u : null;
}

function b64url(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

function redirect_uri(): string { return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'biurko.feer.org.pl') . '/callback.php'; }

/** Strony, na które wolno wrócić po logowaniu (login.php?wroc=…). */
const BACK_PAGES = ['m365' => '/m365.php'];

function sso_start(string $back = ''): never
{
    sess();
    $v = b64url(random_bytes(48));
    $_SESSION['flow'] = ['state' => b64url(random_bytes(24)), 'nonce' => b64url(random_bytes(24)), 'v' => $v, 'at' => time(),
                         'back' => BACK_PAGES[$back] ?? '/'];
    header('Location: ' . LOGTO_ISSUER . '/auth?' . http_build_query([
        'client_id' => cfg('logto_client_id'), 'redirect_uri' => redirect_uri(), 'response_type' => 'code',
        'scope' => 'openid profile email', 'state' => $_SESSION['flow']['state'], 'nonce' => $_SESSION['flow']['nonce'],
        'code_challenge' => b64url(hash('sha256', $v, true)), 'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
}

/** Token ID prosto z /token przez HTTPS: sprawdzamy iss, aud, exp, nonce (OIDC Core 3.1.3.7). '' = OK. */
function sso_finish(): string
{
    sess();
    $f = $_SESSION['flow'] ?? null;
    unset($_SESSION['flow']);
    $GLOBALS['sso_back'] = is_array($f) && in_array($f['back'] ?? '', BACK_PAGES, true) ? $f['back'] : '/';
    if (!empty($_GET['error'])) return 'Logowanie przerwane.';
    if (!is_array($f) || time() - (int)$f['at'] > 900 || !hash_equals((string)$f['state'], (string)($_GET['state'] ?? ''))) return 'Sesja logowania wygasła. Spróbuj jeszcze raz.';
    $ch = curl_init(LOGTO_ISSUER . '/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'authorization_code', 'code' => (string)($_GET['code'] ?? ''), 'redirect_uri' => redirect_uri(), 'code_verifier' => (string)$f['v']]),
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode(rawurlencode(cfg('logto_client_id')) . ':' . rawurlencode(cfg('logto_client_secret')))],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
    ]);
    $raw = (string)curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $t = json_decode($raw, true);
    if ($http !== 200 || empty($t['id_token'])) { error_log('[biurko] token HTTP ' . $http); return 'Logowanie nie powiodło się (HTTP ' . $http . ').'; }
    $p = explode('.', (string)$t['id_token']);
    $c = count($p) === 3 ? json_decode((string)base64_decode(strtr($p[1], '-_', '+/')), true) : null;
    $aud = is_array($c['aud'] ?? null) ? $c['aud'] : [(string)($c['aud'] ?? '')];
    if (!is_array($c) || rtrim((string)($c['iss'] ?? ''), '/') !== LOGTO_ISSUER || !in_array(cfg('logto_client_id'), $aud, true)
        || (int)($c['exp'] ?? 0) < time() - 60 || !hash_equals((string)$f['nonce'], (string)($c['nonce'] ?? ''))) return 'Nieprawidłowy token logowania.';
    session_regenerate_id(true);
    $_SESSION['me'] = ['email' => strtolower((string)($c['email'] ?? '')), 'name' => (string)($c['name'] ?? ''), 'at' => time()];
    // Token dostępu (do /oidc/me) — SZO potwierdza nim tożsamość przy zmianie hasła Microsoft 365
    $_SESSION['tok'] = !empty($t['access_token']) ? ['v' => (string)$t['access_token'], 'exp' => time() + max(60, (int)($t['expires_in'] ?? 3600))] : null;
    return '';
}

/** Dane z SZO (profil, komunikaty, zadania, zespoły); w sesji na 5 minut. */
function szo_data(array $me): array
{
    sess();
    $c = $_SESSION['szo'] ?? null;
    if (is_array($c) && (int)$c['at'] > time() - 300) return $c['d'];
    $d = [];
    if (cfg('szo_key') !== '' && $me['email'] !== '') {
        $ch = curl_init(SZO_URL . '/api/internal/nc_pulpit.php?' . http_build_query(['email' => $me['email'], 'profile' => 1, 'limit' => 6]));
        curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['X-Internal-Key: ' . cfg('szo_key')], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        $j = json_decode((string)curl_exec($ch), true);
        if ((int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && is_array($j)) $d = $j;
        curl_close($ch);
    }
    $_SESSION['szo'] = ['at' => time(), 'd' => $d];
    return $d;
}

/** Struktura organizacyjna z SZO (api/internal/biurko_struktura.php, tylko odczyt); w sesji na 10 minut.
 *  Zwraca [dane, komunikat błędu] — przy błędzie dane są puste. */
function szo_structure(array $me): array
{
    sess();
    $c = $_SESSION['szo_org'] ?? null;
    if (is_array($c) && (int)$c['at'] > time() - 600) return [$c['d'], ''];
    if (cfg('szo_key') === '' || $me['email'] === '') return [[], 'Biurko nie ma jeszcze połączenia z SZO.'];
    $ch = curl_init(SZO_URL . '/api/internal/biurko_struktura.php?' . http_build_query(['email' => $me['email']]));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['X-Internal-Key: ' . cfg('szo_key')], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $j = json_decode((string)curl_exec($ch), true);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http === 404) return [[], 'Nie znaleźliśmy Twojego konta w SZO, więc struktura się nie pokaże.'];
    if ($http === 409) return [[], 'Moduł struktury organizacyjnej jest w SZO wyłączony.'];
    if ($http !== 200 || !is_array($j)) { error_log('[biurko] struktura HTTP ' . $http); return [[], 'Nie udało się pobrać struktury z SZO. Spróbuj za chwilę.']; }
    $_SESSION['szo_org'] = ['at' => time(), 'd' => $j];
    return [$j, ''];
}

/** Ważny token dostępu Logto (z zapasem 2 minut) albo ''. */
function access_token(): string
{
    sess();
    $t = $_SESSION['tok'] ?? null;
    return is_array($t) && (int)$t['exp'] > time() + 120 ? (string)$t['v'] : '';
}

/**
 * Konto Microsoft 365 przez SZO (api/internal/biurko_m365.php): $action 'status' | 'change'. Zwraca [HTTP, odpowiedź].
 * HTTP 401 = token nieważny (trzeba się zalogować jeszcze raz), 403 = brak klucza m365_key.
 */
function szo_m365(string $action, array $data = []): array
{
    $tok = access_token();
    if ($tok === '') return [401, ['ok' => false, 'relogin' => true]];
    if (cfg('m365_key') === '') return [403, ['ok' => false]];
    $ch = curl_init(SZO_URL . '/api/internal/biurko_m365.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['action' => $action] + $data),
        CURLOPT_HTTPHEADER => ['X-Internal-Key: ' . cfg('m365_key'), 'Authorization: Bearer ' . $tok, 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40]);
    $j = json_decode((string)curl_exec($ch), true);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http === 401) $_SESSION['tok'] = null;
    if (!is_array($j)) { error_log('[biurko] m365 ' . $action . ' HTTP ' . $http); return [$http ?: 502, ['ok' => false]]; }
    return [$http, $j];
}

/** SZO: główny system Fundacji (na biurku osobna, duża karta). */
function szo_main(): array
{
    return ['SZO', SZO_URL . '/', 'System Zarządzania Organizacją, główny system Fundacji. Tu są umowy, zadania, komunikaty, wnioski, struktura, helpdesk i dokumenty. Pozostałe aplikacje go wspomagają.'];
}

/** Aplikacje wspomagające (logowanie jednokrotne FEER albo osobne hasło). */
function apps(): array
{
    return [
        'Codzienna praca' => [
            ['Struktura organizacyjna', 'struktura.php', 'Jednostki, zespoły i osoby z SZO, tylko do przeglądania', '#1E6DFF', 'biurko'],
            ['Zadania', SZO_URL . '/tasks/', 'Moje zadania, obszary pracy, terminy i kalendarz (moduł SZO)', '#1E6DFF', true],
            ['Poczta', 'https://poczta.feer.org.pl/', 'Poczta @feer.org.pl w przeglądarce (osobne hasło do poczty)', '#475569', false],
            ['TI · panel prowadzącego', 'https://ti.feer.org.pl/', 'Zajęcia, dziennik, materiały i godziny prowadzących', '#B45309', true],
            ['CRM', 'https://crm.feer.org.pl/', 'Kontakty, sprawy i korespondencja z beneficjentami', '#0E7490', true],
        ],
        'Pliki i dokumenty' => [
            ['Atlas', 'https://atlas.feer.org.pl/', 'Chmura administracyjna: dokumenty biura i foldery zespołów', '#1E6DFF', true],
            ['Galaxy', 'https://galaxy.feer.org.pl/', 'Chmura projektów i wolontariatu, 10 GB na konto', '#7C3AED', true],
            ['EZD', 'https://ezd.feer.org.pl/', 'Elektroniczne Zarządzanie Dokumentacją: pisma i sprawy', '#334155', true],
            ['Sea', 'https://sd136.sdata.net.pl:8027/', 'Archiwum dokumentacji EZD (osobne konto Seafile)', '#0F766E', false],
        ],
        'Narzędzia' => [
            ['Sekrety', 'https://sekrety.feer.org.pl/', 'Bezpieczne przekazywanie haseł i poufnych plików', '#1D4ED8', true],
            ['Ankieter', 'https://formularz.feer.org.pl/', 'Ankiety i formularze', '#047857', true],
            ['Audytor', 'https://audytor.feer.org.pl/', 'Audyty i tajemniczy klient', '#9D174D', true],
            ['Marketing', 'https://marketing.feer.org.pl/', 'Kampanie e-mail (Mautic)', '#C2410C', true],
            // Microsoft 365 = tylko aplikacje Office, bez poczty (polecenie 2026-11-30); hasło: m365.php na biurku
            ['Microsoft 365 (Office)', 'https://www.office.com/', 'Word, Excel, PowerPoint, Teams i OneDrive. Bez poczty: poczta jest na poczta.feer.org.pl.', '#0078D4', 'microsoft',
                ['Ustaw albo zresetuj hasło Microsoft 365', 'm365.php']],
            ['Canva', 'https://www.canva.com/login', 'Grafiki, plakaty i prezentacje. Wybierz „Kontynuuj z Microsoft” i zaloguj się kontem Microsoft Fundacji (adres @feer.org.pl).', '#7D2AE8', 'microsoft'],
            ['Panel subskrypcji Claude', 'https://stud-cloude.feer.org.pl/admin/', 'Konta @stud i licencje Claude (tylko administratorzy)', '#6D28D9', true],
            ['Strona FEER', 'https://feer.org.pl/', 'Strona internetowa Fundacji', '#1E6DFF', true],
        ],
    ];
}
