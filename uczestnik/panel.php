<?php
/**
 * uczestnik/panel.php?tab=… — zakładki panelu kursanta, których portal nie ma we własnej wersji (2026-12-04):
 * testy i egzaminy, ustawienia konta kursanta, regulaminy, zgłoszenie problemu, Mój dysk (chmura ownCloud dla kursantów:
 * aktywacja konta, reset hasła). Kolejne zakładki: dopisz do PORTAL_PANEL_TABS,
 * do kursant_portal_target (karty30/ti/kursant/_to_portal.php) i do menu w uczestnik/_boot.php.
 *
 * Działa tak: portal rysuje swoją ramkę (menu, nagłówek), loguje osobę w sesji panelu kursanta (k30_student, to samo
 * co przycisk „Panel kursanta”, gdy konto jest zaufane) i uruchamia karty30/ti/kursant/index.php w trybie KUR_EMBED.
 * Z jego strony bierze tylko <main id="main"> (bez nagłówka, menu i stopki starego panelu). Formularze i akcje działają
 * jak w starym panelu (te same zabezpieczenia i CSRF), a linki ?tab=… i przekierowania wracają do portalu:
 * zakładki z własną wersją w portalu (lekcje, zadania…) na swoje strony, reszta na panel.php?tab=….
 * Pliki i strony obok panelu (exam.php, material_file.php…) otwierają się pod adresem starego panelu, z tą samą sesją.
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
$root = dirname(__DIR__);
require_once $root . '/karty30/ti/kursant/_to_portal.php';

const PORTAL_PANEL_TABS = [
    'egzaminy' => 'Testy i egzaminy', 'testy' => 'Testy (starsze)',
    'ustawienia' => 'Ustawienia konta kursanta', 'regulaminy' => 'Regulaminy', 'problem' => 'Zgłoś problem',
    'dysk' => 'Mój dysk w chmurze',
];

$tab = (string)($_GET['tab'] ?? '');
if (!isset(PORTAL_PANEL_TABS[$tab]) || !crm_portal_section_on('kursant')) { header('Location: kursant.php'); exit; }
$accounts = crm_portal_student_accounts((int)$c['id']);
if (!$accounts) { header('Location: index.php'); exit; }
$byId = array_column($accounts, null, 'id');
$aid = (int)($_GET['a'] ?? ($_SESSION['portal']['panel_acc'] ?? 0));
$acc = $byId[$aid] ?? $accounts[0];
$_SESSION['portal']['panel_acc'] = (int)$acc['id'];
// Zakładka, której panel kursanta nie otworzy temu kontu (tryb uproszczony) → Mój kurs, zamiast Lekcji pod cudzym tytułem
require_once __DIR__ . '/_ti.php';
if (!portal_ti_panel_tab_ok((int)$acc['id'], $tab)) {
    foreach ($accounts as $_o) if (portal_ti_panel_tab_ok((int)$_o['id'], $tab)) { header('Location: panel.php?tab=' . rawurlencode($tab) . '&a=' . (int)$_o['id']); exit; }
    header('Location: kursant.php'); exit;
}
$title = PORTAL_PANEL_TABS[$tab];

// Podgląd pracownika: bez logowania do panelu kursanta
// Działanie pracownika w imieniu beneficjenta też nie loguje do panelu kursanta (tam są testy, hasła i ustawienia konta kursanta)
if (crm_portal_is_preview() || crm_portal_actor()) {
    portal_page_start($title, $c);
    echo '<div class="pu-card"><p class="mb-0">' . (crm_portal_actor() ? 'Przy działaniu w imieniu beneficjenta' : 'W podglądzie pracownika')
       . ' ta część panelu kursanta jest niedostępna (wymaga zalogowania jako kursant).</p></div>';
    portal_page_end(); exit;
}

// Konto zaufane jak przy przycisku „Panel kursanta” (uczestnik/kursant.php, op=go): to samo konto z logowania
// albo e-mail kursanta równy e-mailowi z kartoteki. Inaczej trzeba potwierdzić logowaniem do panelu kursanta.
require_once $root . '/includes/karty30.php';
require_once $root . '/includes/ti_student_otp.php';
require_once $root . '/includes/ti_student_reauth.php';
require_once $root . '/karty30/ti/kursant/auth.php';
require_once $root . '/modules/ti_login/logic/TiLogin.php';
$client = db_one("SELECT email FROM k30_clients WHERE id=?", [(int)$acc['client_id']]);
$trusted = (int)($_SESSION['portal_student'] ?? 0) === (int)$acc['id']
    || ($client && mb_strtolower(trim((string)$client['email'])) !== '' && mb_strtolower(trim((string)$client['email'])) === mb_strtolower(trim((string)$c['email'])));
if (!$trusted || TiLogin::needsReauth(db_one("SELECT * FROM k30_ti_student_accounts WHERE id=?", [(int)$acc['id']]) ?: [])) {
    portal_page_start($title, $c);
    echo '<div class="pu-card"><p>Ta część panelu kursanta wymaga potwierdzenia logowania do konta <strong>' . h((string)$acc['login']) . '</strong>.</p>'
       . '<a class="btn btn-primary" href="' . h(TiLogin::url(['tab' => 'kursant', 'next' => 'panel'])) . '">Potwierdź logowanie</a></div>';
    portal_page_end(); exit;
}

// Ramka portalu (w sesji portalu), potem sesja panelu kursanta
ob_start();
portal_page_start($title, $c);
$GLOBALS['__pp_head'] = (string)ob_get_clean();
crm_portal_log((int)$c['id'], 'panel_tab', $tab);
session_write_close();
student_start();
$cur = $_SESSION[STUDENT_SESSION_KEY] ?? null;
if (!$cur || (int)$cur['id'] !== (int)$acc['id']) {
    student_login_user(db_one("SELECT * FROM k30_ti_student_accounts WHERE id=?", [(int)$acc['id']]), 'portal', 'zakładka w Portalu beneficjenta');
    unset($_SESSION['kp_today_popup']);
}

/** Adres z panelu kursanta → adres w portalu (zakładki) albo bezwzględny adres starego panelu (pliki, strony obok). */
function portal_panel_url(string $u, string $tab): string {
    $raw = html_entity_decode($u, ENT_QUOTES);
    if ($raw === '' || $raw[0] === '#') return $raw;
    if (preg_match('#\A([a-z][a-z0-9+.-]*:|//|/)#i', $raw)) {
        // bezwzględny adres starego panelu z ?tab= też wraca do portalu
        $panelBase = tiPanelUrl('kursant', '');
        if (str_starts_with($raw, $panelBase . 'index.php') || $raw === $panelBase) $raw = substr($raw, strlen($panelBase));
        else return $raw;
    }
    if ($raw === '' || $raw[0] === '?' || str_starts_with($raw, 'index.php')) {
        $q = (string)parse_url('x' . (str_starts_with($raw, 'index.php') ? substr($raw, 9) : $raw), PHP_URL_QUERY);
        $frag = (string)parse_url('x' . $raw, PHP_URL_FRAGMENT);
        parse_str($q, $qa);
        if (isset($qa['logout'])) return crm_portal_url('wyloguj.php');
        $t = (string)($qa['tab'] ?? $tab);
        if (count($qa) <= 1 && !isset(PORTAL_PANEL_TABS[$t]) && ($target = kursant_portal_target($t)) !== null) return $target;
        if (!isset(PORTAL_PANEL_TABS[$t])) return tiPanelUrl('kursant', 'index.php' . ($q !== '' ? '?' . $q : ''));
        $qa['tab'] = $t;
        return 'panel.php?' . http_build_query($qa) . ($frag !== '' ? '#' . $frag : '');
    }
    return tiPanelUrl('kursant', $raw);   // exam.php, material_file.php, ../ext/…
}

register_shutdown_function(function () use ($tab) {
    $html = '';
    while (ob_get_level() > 0) $html = (string)ob_get_clean() . $html;
    foreach (headers_list() as $h) {
        if (stripos($h, 'Location:') === 0) {
            $to = portal_panel_url(trim(substr($h, 9)), $tab);
            header_remove('Location');
            header('Location: ' . (preg_match('#\A[a-z]+:#i', $to) ? $to : crm_portal_url($to)), true, 302);
            return;
        }
    }
    $ctype = '';
    foreach (headers_list() as $h) if (stripos($h, 'Content-Type:') === 0) $ctype = strtolower($h);
    $start = strpos($html, '<main id="main"');
    if ($start === false || ($ctype !== '' && !str_contains($ctype, 'text/html'))) { echo $html; return; }   // pliki, JSON
    // Sama treść zakładki: między znacznikami KUR_EMBED_START/END (bez banerów, kalendarza i okienek starego panelu)
    $open = strpos($html, '<!--KUR_EMBED_START-->', $start);
    $end = $open !== false ? strpos($html, '<!--KUR_EMBED_END-->', $open) : false;
    if ($open !== false && $end !== false) $open += strlen('<!--KUR_EMBED_START-->');
    else { $open = strpos($html, '>', $start) + 1; $end = strrpos($html, '</main>'); }
    $body = substr($html, $open, ($end !== false && $end > $open ? $end : strlen($html)) - $open);
    $body = preg_replace_callback('/\b(href|action|src|formaction)="([^"]*)"/i',
        fn($m) => $m[1] . '="' . htmlspecialchars(portal_panel_url($m[2], $tab), ENT_QUOTES) . '"', $body);
    // nagłówek h1 starego panelu → h2 (w portalu h1 to tytuł strony)
    $body = preg_replace(['#<h1(\s|>)#i', '#</h1>#i'], ['<h2$1', '</h2>'], $body);
    echo $GLOBALS['__pp_head'];
    echo '<div class="pu-panel-embed">', $body, '</div>';
    echo '<style>.pu-panel-embed .container-xl{padding:0!important;max-width:none}.pu-panel-embed .card{border-color:var(--pu-line);border-radius:12px}</style>';
    portal_page_end();
});

// Panel kursanta w trybie osadzonym
define('KUR_EMBED', true);
$_GET = ['tab' => $tab] + array_diff_key($_GET, ['a' => 1]);
ob_start();
chdir($root . '/karty30/ti/kursant');
include $root . '/karty30/ti/kursant/index.php';
