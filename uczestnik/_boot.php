<?php
/**
 * uczestnik/_boot.php — wspólny start stron Portalu beneficjenta (includes/crm_portal.php).
 * portal_page_start($tytuł) / portal_page_end() — prosty, czytelny układ (WCAG: duży tekst, kontrast, skip-link).
 * portal_require() — zalogowany kontakt albo przekierowanie na logowanie.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_portal.php';
crm_portal_migrate();
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

if (!crm_portal_enabled()) {
    http_response_code(404);
    echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Portal beneficjenta</title><body style="font-family:system-ui;padding:2rem"><h1>Portal beneficjenta jest wyłączony</h1><p>Skontaktuj się z nami telefonicznie albo e-mailem.</p></body></html>';
    exit;
}

function portal_require(): array {
    $c = crm_portal_contact();
    if (!$c) { header('Location: ' . crm_portal_url('login.php')); exit; }
    return $c;
}
function portal_flash(?string $type = null, ?string $msg = null): string {
    crm_portal_session();
    if ($type !== null) { $_SESSION['portal_flash'] = [$type, $msg]; return ''; }
    $f = $_SESSION['portal_flash'] ?? null; unset($_SESSION['portal_flash']);
    if (!$f) return '';
    return '<div class="alert alert-' . ($f[0] === 'ok' ? 'success' : 'danger') . '" role="' . ($f[0] === 'ok' ? 'status' : 'alert') . '">' . h($f[1]) . '</div>';
}
function portal_csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(crm_portal_csrf()) . '">'; }

/**
 * Układ portalu (2026-12-03, WCAG 2.2 AA): pasek z marką i kontem, menu boczne w grupach (Ty / Twój udział / Więcej; na telefonie zwijane),
 * treść obok menu (do 72rem), „Ułatwienia dostępu” (rozmiar tekstu, wysoki kontrast — localStorage, bez mignięcia),
 * skip-link, punkty orientacyjne (banner/nav/main/contentinfo), aria-current, komunikaty w aria-live,
 * fokus na nagłówku/komunikacie błędu po przeładowaniu, cele dotyku ≥ 44 px, prefers-reduced-motion.
 */
/**
 * Nazwa grupy bez imienia i nazwiska zalogowanej osoby (kursy indywidualne mają je w nazwie: „26RDI-ANG-S1 Maciej Krynicki”,
 * „ANG.94826.Krynicki”). Bierze imię i nazwisko z kartoteki i z kont kursanta; gdy po wycięciu nic nie zostaje — nazwa bez zmian.
 */
function portal_group_name(string $name, array $contact): string {
    static $people = [];
    $cid = (int)($contact['id'] ?? 0);
    if (!isset($people[$cid])) {
        $full = [trim((string)($contact['imie_nazwisko'] ?? ''))];
        try { foreach (crm_portal_student_accounts($cid) as $a) $full[] = trim((string)$a['client_name']); } catch (\Throwable $e) {}
        $people[$cid] = array_values(array_unique(array_filter($full, fn($x) => mb_strlen($x) >= 3)));
    }
    $out = $name;
    foreach ($people[$cid] as $full) {
        $out = preg_replace('/[\s._:-]*' . preg_quote($full, '/') . '/iu', '', $out);
        $parts = preg_split('/\s+/u', $full);
        $last = end($parts);
        if (mb_strlen($last) >= 3) $out = preg_replace('/[\s._-]+' . preg_quote($last, '/') . '\z/iu', '', $out);
    }
    $out = trim((string)$out, " \t.:-_");
    return $out !== '' ? $out : $name;
}

function portal_page_start(string $title, ?array $contact = null): void {
    $org = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $lf = basename((string)org_setting('org_logo'));
    $logo = $lf !== '' && is_file(dirname(__DIR__) . '/assets/logo/' . $lf) ? APP_URL . '/assets/logo/' . rawurlencode($lf) : '';
    // Menu boczne w grupach, krótkie nazwy (2026-12-03, „przebuduj nawigację”)
    $short = ['zgody' => 'Zgody na kontakt', 'dane' => 'Moje dane', 'dzialania' => 'Działania', 'sprawy' => 'Sprawy i wiadomości',
              'darowizny' => 'Darowizny', 'formularze' => 'Zapisy', 'dokumenty' => 'Dokumenty',
              'dostep' => 'Dostęp do moich danych', 'sekrety' => 'Hasła i poufne dane'];
    $groups = ['Ty' => ['zgody', 'dane', 'dostep'], 'Twój udział' => ['dzialania', 'sprawy', 'dokumenty', 'sekrety'], 'Więcej' => ['formularze', 'darowizny']];
    $nav = [];
    if ($contact) {
        $nav[''][] = ['index.php', 'Start', 'bi-house'];
        // Kursant instytucji szkoleniowej: osobna grupa „Mój kurs” (zakładka Zajęcia, 2026-12-03)
        if (crm_portal_section_on('kursant') && crm_portal_client_ids($contact) && crm_portal_student_accounts((int)$contact['id'])) {
            // Pierwsza pozycja to nagłówek podmenu (link + przycisk rozwijania), pozostałe to podstrony kursu
            $nav['Mój kurs'] = [['kursant.php', 'Mój kurs', 'bi-mortarboard'], ['kursant.php?w=lekcje', 'Lekcje i terminy', 'bi-calendar-week'],
                ['kursant.php?w=zadania', 'Zadania domowe', 'bi-journal-check'], ['kursant.php?w=materialy', 'Materiały', 'bi-folder2-open'],
                ['kursant.php?w=oceny', 'Oceny', 'bi-award'], ['kursant.php?w=frekwencja', 'Frekwencja', 'bi-graph-up'],
                ['kursant.php?w=uslugi', 'Moje usługi', 'bi-globe2']];
            // Rozliczenia — gdy choć jeden kursant ma je widoczne (kierownik może je ukryć w Ewidencji; małoletnim płatności prowadzi opiekun)
            require_once __DIR__ . '/_ti.php';
            foreach (crm_portal_student_accounts((int)$contact['id']) as $_a) {
                try { if (portal_ti_billing_state($contact, (int)$_a['client_id']) === 'ok') { $nav['Mój kurs'][] = ['kursant.php?w=rozliczenia', 'Rozliczenia i płatności', 'bi-wallet2']; break; } } catch (\Throwable $e) {}
            }
            // Zakładki starego panelu kursanta bez własnej wersji w portalu, osadzone w ramce portalu (uczestnik/panel.php)
            $nav['Mój kurs'][] = ['panel.php?tab=egzaminy', 'Testy i egzaminy', 'bi-card-checklist'];
            // Mój dysk: chmura ownCloud dla kursantów (aktywacja konta w zakładce) — tylko gdy administrator ją skonfigurował
            try {
                require_once dirname(__DIR__) . '/includes/owncloud.php';
                if (owncloud_enabled() && owncloud_admin_configured()) $nav['Mój kurs'][] = ['panel.php?tab=dysk', 'Mój dysk w chmurze', 'bi-cloud'];
            } catch (\Throwable $e) {}
            // Konto kursanta: sprawy instytucji szkoleniowej zebrane pod kursem, zamiast rozrzucenia po „Ty” i „Więcej” (2026-12-04, „uporządkuj menu”)
            $nav['Konto kursanta'] = [['upowaznieni.php', 'Upoważnione osoby', 'bi-person-check']];
            $_panelMore = [['panel.php?tab=ustawienia', 'Ustawienia konta kursanta', 'bi-gear'],
                ['panel.php?tab=regulaminy', 'Regulaminy', 'bi-file-earmark-text'], ['panel.php?tab=problem', 'Zgłoś problem', 'bi-life-preserver']];
        }
        foreach ($groups as $g => $keys) foreach ($keys as $k) {
            if (!isset(CRM_PORTAL_SECTIONS[$k]) || !crm_portal_section_on($k)) continue;
            if ($k === 'sekrety') { require_once dirname(__DIR__) . '/includes/crm_sekrety.php'; if (!crm_sekrety_enabled()) continue; }
            if ($k === 'darowizny' && !db_one("SELECT 1 FROM donations WHERE contact_id=? AND deleted_at IS NULL LIMIT 1", [(int)$contact['id']])) continue;
            $nav[$g][] = [$k . '.php', $short[$k], CRM_PORTAL_SECTIONS[$k][1]];
        }
        // Poczta kursanta i Claude (stud-cloude, uczestnik/_stud.php): tylko gdy osoba ma konto @stud — w grupie Konto kursanta
        try {
            require_once __DIR__ . '/_stud.php';
            if (portal_stud_account($contact)) $nav['Konto kursanta'][] = ['claude.php', 'Poczta kursanta i Claude', 'bi-envelope-at'];
        } catch (\Throwable $e) {}
        // Ustawienia konta kursanta, Regulaminy, Zgłoś problem (zakładki starego panelu) też w Koncie kursanta
        if (!empty($_panelMore)) foreach ($_panelMore as $_pm) $nav['Konto kursanta'][] = $_pm;
        // Kolejność: Start, Mój kurs, Konto kursanta, potem sprawy z Fundacją (Ty, Twój udział, Więcej)
        $order = ['', 'Mój kurs', 'Konto kursanta'];
        $nav = array_merge(array_intersect_key(array_fill_keys($order, null), $nav), $nav);
    }
    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    // Pozycja z parametrem (kursant.php?w=lekcje) jest bieżąca, gdy zgadza się też ?w=; bez ?w= — strona startowa skryptu
    $curW = (string)($_GET['w'] ?? '');
    $curT = $cur === 'panel.php' ? (string)($_GET['tab'] ?? '') : '';
    $isCur = function (string $href) use ($cur, $curW, $curT): bool {
        [$f, $q] = array_pad(explode('?', $href, 2), 2, '');
        parse_str($q, $qa);
        return $f === $cur && (string)($qa['w'] ?? '') === ($curW === 'start' ? '' : $curW) && (string)($qa['tab'] ?? '') === $curT;
    };
    $flash = portal_flash();
    ?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> | Portal beneficjenta | <?= h($org) ?></title>
<meta name="robots" content="noindex">
<script>(function(){try{var d=document.documentElement,s=localStorage.getItem('pu_size'),c=localStorage.getItem('pu_contrast');if(s)d.setAttribute('data-size',s);if(c==='1')d.classList.add('pu-hc');}catch(e){}})();</script>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js"></script>
<style>
@font-face { font-family:"Montserrat"; font-style:normal; font-weight:400 500; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Regular.ttf") format("truetype"); }
@font-face { font-family:"Montserrat"; font-style:normal; font-weight:600 800; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Bold.ttf") format("truetype"); }
:root { --pu-blue:#1E6DFF; --pu-blue-d:#0B4FCC; --pu-ink:#1D1D1A; --pu-muted:#4B5563; --pu-line:#D9DDE3; --pu-bg:#F6F7F9; --pu-focus:#EA8F00; }
html { font-size:106.25%; } html[data-size="2"] { font-size:118.75%; } html[data-size="3"] { font-size:131.25%; }
body { font-style:normal; font-family:Montserrat, system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--pu-ink); background:var(--pu-bg); line-height:1.6; }
a { color:var(--pu-blue-d); text-underline-offset:.18em; } a:hover { color:#08307E; }
:focus-visible { outline:3px solid var(--pu-focus) !important; outline-offset:2px; box-shadow:none !important; }
.pu-skip { position:absolute; left:.5rem; top:-4rem; background:#fff; color:var(--pu-ink); padding:.7rem 1rem; z-index:2000; font-weight:600; border:2px solid var(--pu-ink); }
.pu-skip:focus { top:.5rem; }
.pu-wrap { max-width:60rem; margin:0 auto; padding:0 1rem; }
/* Pasek górny */
.pu-top { background:#fff; border-bottom:1px solid var(--pu-line); }
.pu-top .pu-wrap { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem 1rem; min-height:4.25rem; }
.pu-brand { display:flex; align-items:center; gap:.6rem; color:var(--pu-ink); text-decoration:none; font-weight:700; line-height:1.25; }
.pu-brand small { display:block; font-weight:500; color:var(--pu-muted); font-size:.8rem; }
.pu-tools { margin-left:auto; display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
.pu-btn-plain { min-height:2.75rem; display:inline-flex; align-items:center; gap:.4rem; padding:.4rem .8rem; border:1px solid var(--pu-line); background:#fff; color:var(--pu-ink); border-radius:8px; font-size:.9rem; text-decoration:none; }
.pu-btn-plain:hover { background:#EEF3FF; color:var(--pu-ink); }
.pu-user { color:var(--pu-muted); font-size:.9rem; }
.pu-btn-ti { background:#0B4FCC; color:#fff; border-color:#0B4FCC; } .pu-btn-ti:hover { background:#08307E; color:#fff; }
/* Ułatwienia dostępu */
.pu-a11y { position:relative; }
.pu-a11y-pop { position:absolute; right:0; top:calc(100% + .4rem); z-index:1500; background:#fff; border:1px solid var(--pu-line); border-radius:10px; padding:1rem; width:17rem; box-shadow:0 10px 30px rgba(0,0,0,.15); }
.pu-a11y-pop fieldset + fieldset { margin-top:.8rem; }
.pu-a11y-pop legend { font-size:.85rem; font-weight:600; margin-bottom:.35rem; }
.pu-seg { display:flex; gap:.35rem; }
.pu-seg button { flex:1; min-height:2.75rem; border:1px solid var(--pu-line); background:#fff; border-radius:8px; color:var(--pu-ink); font-weight:600; }
.pu-seg button[aria-pressed="true"] { background:var(--pu-ink); color:#fff; border-color:var(--pu-ink); }
/* Menu boczne */
.pu-wrap { max-width:72rem; }
.pu-layout { display:grid; grid-template-columns:15.5rem minmax(0,1fr); gap:2.25rem; align-items:start; padding:2rem 0 3rem; }
.pu-side { position:sticky; top:1rem; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.5rem; }
.pu-side ul { list-style:none; margin:0; padding:0; }
/* Sekcje menu: nagłówek + linia oddzielająca */
.pu-side-sec + .pu-side-sec { border-top:1px solid var(--pu-line); margin-top:.5rem; padding-top:.25rem; }
.pu-side-g { font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--pu-muted); margin:.65rem 0 .3rem .85rem; }
.pu-side a { display:flex; align-items:center; gap:.6rem; min-height:2.75rem; padding:.45rem .85rem; border-radius:8px; color:var(--pu-ink); text-decoration:none; font-weight:500; }
.pu-side a .bi { font-size:1.1rem; color:var(--pu-muted); }
.pu-side a:hover { background:#F1F4FA; }
.pu-side a[aria-current="page"] { background:#EEF3FF; color:var(--pu-blue-d); font-weight:700; box-shadow:inset 4px 0 0 var(--pu-blue); }
.pu-side a[aria-current="page"] .bi { color:var(--pu-blue-d); }
.pu-nav-toggle { display:none; }
@media (max-width: 991.98px) {
  .pu-layout { grid-template-columns:1fr; gap:0; padding-top:0; }
  .pu-side { position:static; border-radius:0; border-width:0 0 1px; margin:0 -1rem; padding:.5rem 1rem; }
  .pu-nav-toggle { display:flex; width:100%; justify-content:space-between; }
  .pu-side #pu-nav-list[hidden] { display:none; }
  .pu-user { display:none; }
  main.pu-main { padding-top:1.5rem; }
}
@media (min-width: 992px) { .pu-side #pu-nav-list[hidden] { display:block !important; } }
/* Treść */
main:focus, main:focus-visible { outline:none !important; }
.pu-h1 { font-size:1.75rem; font-weight:700; margin:0 0 1rem; }
.pu-h1:focus, .pu-h1:focus-visible { outline:none !important; }
.pu-card { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.25rem 1.35rem; }
.pu-muted { color:var(--pu-muted); }
.pu-intro { background:#fff; border-left:4px solid var(--pu-focus); border-radius:0 12px 12px 0; padding:1.1rem 1.35rem; }
.pu-intro p { max-width:46rem; }
.pu-intro-lead { font-size:1.1rem; }
.pu-dialog { border:0; border-radius:14px; padding:1.5rem 1.6rem; max-width:36rem; width:calc(100% - 2rem); box-shadow:0 20px 50px rgba(0,0,0,.3); color:var(--pu-ink); }
.pu-dialog::backdrop { background:rgba(17,24,39,.55); }
html.pu-hc .pu-dialog { background:#000; color:#FFD400; border:2px solid #FFD400; }
html.pu-hc .pu-intro { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
.pu-msg { background:#F3F4F6; border-left:4px solid #6B7280; } .pu-msg-me { background:#EEF3FF; border-left-color:var(--pu-blue); }
html.pu-hc .pu-msg { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
ul.pu-tiles, .pu-nav ul { list-style:none; }
.pu-tiles { list-style:none; padding:0; margin:0; display:grid; grid-template-columns:repeat(auto-fill, minmax(16rem, 1fr)); gap:.9rem; }
.pu-tile { display:flex; gap:.9rem; align-items:flex-start; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.1rem; text-decoration:none; color:var(--pu-ink); height:100%; }
.pu-tile:hover { border-color:var(--pu-blue); color:var(--pu-ink); background:#FAFBFF; }
.pu-tile i { font-size:1.6rem; color:var(--pu-blue-d); line-height:1; }
.pu-tile strong { display:block; }
.pu-tile small { display:block; color:var(--pu-muted); font-size:.9rem; }
/* Dzisiejsze zajęcia (pasek pod nagłówkiem) */
.pu-today { background:#fff; border:2px solid var(--pu-blue); border-radius:12px; padding:.9rem 1.1rem; margin:0 0 1.5rem; }
.pu-today-h { font-size:1rem; font-weight:700; margin:0 0 .4rem; color:var(--pu-blue-d); display:flex; gap:.5rem; align-items:center; }
.pu-today-row { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:.5rem 1rem; padding:.35rem 0; }
.pu-today-row + .pu-today-row { border-top:1px solid var(--pu-line); }
/* Listy kart (lekcje, zadania, dokumenty): pasek filtrów, karty, statusy */
[x-cloak] { display:none !important; }
.pu-toolbar { display:flex; flex-wrap:wrap; gap:.6rem; align-items:center; margin-bottom:.5rem; }
.pu-seg-tabs { display:inline-flex; flex-wrap:wrap; background:#fff; border:1px solid #8A93A0; border-radius:10px; padding:3px; gap:3px; }
.pu-seg-tabs button { min-height:2.5rem; border:0; background:transparent; color:var(--pu-ink); font-weight:600; padding:.3rem .9rem; border-radius:7px; }
.pu-seg-tabs button:hover { background:#EEF3FF; }
.pu-seg-tabs button[aria-pressed="true"] { background:var(--pu-ink); color:#fff; }
.pu-toolbar-search { position:relative; flex:1 1 14rem; min-width:12rem; }
.pu-toolbar-search .bi { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); color:var(--pu-muted); }
.pu-toolbar-search input { padding-left:2.3rem; min-height:2.75rem; }
.pu-month { font-size:.8rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--pu-muted); margin:1.2rem 0 .5rem; }
.pu-lcard { display:flex; gap:1rem; background:#fff; border:1px solid var(--pu-line); border-left:5px solid var(--pu-blue); border-radius:12px; padding:1rem 1.15rem; margin-bottom:.75rem; }
.pu-l-wait { border-left-color:#EA8F00; } .pu-l-off { border-left-color:#B42318; } .pu-l-done { border-left-color:#1E7A3C; }
.pu-lcard-when { flex:0 0 3.4rem; text-align:center; background:#EEF3FF; color:#0B3A99; border-radius:10px; padding:.45rem 0; align-self:flex-start; }
.pu-lcard-day { display:block; font-size:1.45rem; font-weight:700; line-height:1.1; }
.pu-lcard-mon { display:block; font-size:.8rem; font-weight:600; text-transform:uppercase; }
.pu-lcard-main { flex:1; min-width:0; }
.pu-lcard-date { font-weight:600; color:var(--pu-ink); }
.pu-lcard-title { font-size:1.1rem; font-weight:700; margin:.1rem 0 .15rem; overflow-wrap:anywhere; }
.pu-lcard-meta { color:var(--pu-muted); overflow-wrap:anywhere; }
.pu-lcard-res { list-style:none; padding:0; margin:.25rem 0 .5rem; }
.pu-lcard-res li { display:flex; gap:.45rem; align-items:baseline; padding:.15rem 0; }
.pu-lcard-res .bi { color:var(--pu-blue-d); }
.pu-lcard-actions { display:flex; flex-wrap:wrap; gap:.5rem; margin-top:.6rem; }
.pu-st { display:inline-block; font-size:.85rem; font-weight:600; padding:.15rem .6rem; border-radius:6px; }
.pu-st-plan { background:#E6EEFF; color:#0B3A99; } .pu-st-wait { background:#FFF1D6; color:#5C3A00; }
.pu-st-off { background:#FDE2E2; color:#7A1111; } .pu-st-done { background:#DDF3E4; color:#0F4D25; }
.pu-sub { background:#F6F7F9; border-radius:10px; padding:.8rem 1rem; }
.pu-pre { white-space:pre-line; }
.pu-clip-on { max-height:6.5em; overflow:hidden; -webkit-mask-image:linear-gradient(#000 60%, transparent); mask-image:linear-gradient(#000 60%, transparent); }
.pu-linkbtn { background:none; border:0; padding:.3rem 0; min-height:2.75rem; color:var(--pu-blue-d); text-decoration:underline; text-underline-offset:.18em; font-weight:600; }
@media (max-width: 575.98px) {
  .pu-lcard { padding:.85rem .9rem; gap:.7rem; }
  .pu-lcard-when { flex-basis:2.9rem; }
  .pu-lcard-actions .btn, .pu-today-row .btn { flex:1 1 100%; }
  .pu-seg-tabs { width:100%; } .pu-seg-tabs button { flex:1; padding:.3rem .5rem; }
}
html.pu-hc .pu-today, html.pu-hc .pu-lcard, html.pu-hc .pu-lcard-when, html.pu-hc .pu-st, html.pu-hc .pu-sub, html.pu-hc .pu-seg-tabs, html.pu-hc .pu-today-h { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-seg-tabs button[aria-pressed="true"] { background:#FFD400 !important; color:#000 !important; }
html.pu-hc .pu-clip-on { -webkit-mask-image:none; mask-image:none; }
.pu-dl { display:grid; grid-template-columns:max-content 1fr; gap:.35rem 1.25rem; margin:0 0 1rem; }
.pu-dl dt { font-weight:600; } .pu-dl dd { margin:0; overflow-wrap:anywhere; }
.pu-dl-row { display:contents; }
@media (max-width: 575.98px) { .pu-dl { grid-template-columns:1fr; gap:0; } .pu-dl dd { margin-bottom:.5rem; } }
.pu-ltable th, .pu-ltable td { padding:.7rem .8rem; vertical-align:top; }
.pu-ltable thead th { font-size:.85rem; color:var(--pu-ink); background:#F6F7F9; border-bottom:1px solid var(--pu-line); }
.pu-tacts { margin-top:0; gap:.35rem; justify-content:flex-end; flex-wrap:nowrap; }
/* W tabeli przyciski jako ikony (nazwa dalej czytana przez czytnik ekranu, podpowiedź w dymku) */
.pu-tacts .btn { width:2.5rem; height:2.5rem; min-height:2.5rem; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:8px; }
.pu-tacts .btn .bi { margin:0 !important; font-size:1.05rem; }
.pu-tacts .pu-bt { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
.pu-tacts form { display:inline-flex; }
/* Karty stron (Dokumenty, Sprawy i wiadomości) */
.pu-tabs { display:flex; flex-wrap:wrap; gap:.25rem; list-style:none; padding:0; margin:0 0 1.5rem; border-bottom:1px solid var(--pu-line); }
.pu-tabs a { display:inline-flex; align-items:center; gap:.45rem; min-height:2.75rem; padding:.5rem 1rem; color:var(--pu-ink); text-decoration:none; font-weight:500; border-bottom:3px solid transparent; margin-bottom:-1px; }
.pu-tabs a:hover { color:var(--pu-blue-d); }
.pu-tabs a[aria-current="page"] { color:var(--pu-blue-d); font-weight:700; border-bottom-color:var(--pu-blue); }
.pu-dot { display:inline-block; width:.55rem; height:.55rem; border-radius:50%; background:var(--pu-blue-d); }
.pu-table td, .pu-table th { vertical-align:middle; padding:.7rem .8rem; }
html.pu-hc .pu-dot { background:#FFD400; }
/* Spokojniejsze przyciski w kartach i tabelach */
.pu-lv .btn-outline-dark { border-color:#8A93A0; color:var(--pu-ink); background:#fff; }
.pu-lv .btn-outline-dark:hover, .pu-lv .btn-outline-dark:focus-visible { background:#EEF3FF; border-color:var(--pu-blue-d); color:var(--pu-blue-d); }
.pu-lcard-actions .btn { min-height:2.5rem; padding:.3rem .8rem; font-size:.92rem; border-radius:8px; }
@media (min-width: 768px) { .pu-ltable.table-responsive { overflow:visible; } }
@media (max-width: 767.98px) {
  .pu-ltable table, .pu-ltable tbody, .pu-ltable tr, .pu-ltable th, .pu-ltable td { display:block; width:100%; }
  .pu-ltable thead { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); }
  .pu-ltable tr { border-bottom:1px solid var(--pu-line); padding:.4rem 0; }
  .pu-ltable td, .pu-ltable tbody th { border:0; padding:.25rem .9rem; }
  .pu-ltable td[data-l]::before { content:attr(data-l); display:block; font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--pu-muted); }
  .pu-tacts { min-width:0; }
}
html.pu-hc .pu-ltable thead th { background:#000 !important; color:#FFD400 !important; }
/* Podmenu „Mój kurs”: nagłówek jako jeden wiersz (link + strzałka), podstrony bez ikon na linii prowadzącej */
.pu-sub-head { display:flex; align-items:center; border-radius:8px; }
.pu-sub-head:hover { background:#F1F4FA; }
.pu-sub-head.is-in { background:#EEF3FF; }
.pu-side .pu-sub-head a { flex:1; font-weight:600; background:transparent !important; box-shadow:none !important; }
.pu-sub-head.is-in a, .pu-sub-head.is-in a .bi { color:var(--pu-blue-d); }
.pu-sub-btn { flex:0 0 2.75rem; height:2.75rem; border:0; background:transparent; border-radius:8px; color:var(--pu-muted); }
.pu-sub-btn:hover { color:var(--pu-blue-d); background:rgba(30,109,255,.08); }
.pu-sub-btn .bi { display:inline-block; transition:transform .15s; }
.pu-sub-btn[aria-expanded="true"] .bi { transform:rotate(180deg); }
@media (prefers-reduced-motion: reduce) { .pu-sub-btn .bi { transition:none; } }
/* „Konto kursanta”: nagłówek bez własnej strony — cały wiersz to przycisk rozwijania (kolor tekstu jak linki menu, ≥ 4,5:1) */
.pu-sub-btn.pu-sub-full { flex:1; display:flex; align-items:center; gap:.6rem; height:auto; min-height:2.75rem; padding:.45rem .8rem; text-align:left; font-weight:600; color:var(--pu-ink); }
.pu-sub-btn.pu-sub-full .pu-sub-lbl { flex:1; }
.pu-sub-btn.pu-sub-full .pu-sub-ic { transform:none !important; }
.pu-sub-head.is-in .pu-sub-full { color:var(--pu-blue-d); }
.pu-side ul.pu-subnav { margin:.2rem 0 .35rem 1.55rem; padding:0; border-left:2px solid var(--pu-line); }
.pu-side ul.pu-subnav a { min-height:2.5rem; padding:.35rem .8rem; margin-left:-2px; border-left:2px solid transparent; border-radius:0 8px 8px 0; font-size:.95rem; color:var(--pu-ink); }
.pu-side ul.pu-subnav a .bi { display:none; }
.pu-side ul.pu-subnav a:hover { background:#F1F4FA; border-left-color:#8A93A0; }
.pu-side ul.pu-subnav a[aria-current="page"] { background:transparent; box-shadow:none; border-left-color:var(--pu-blue); color:var(--pu-blue-d); font-weight:700; }
html.pu-hc .pu-sub-head, html.pu-hc .pu-sub-btn { background:#000 !important; color:#FFD400 !important; }
html.pu-hc .pu-side ul.pu-subnav, html.pu-hc .pu-side ul.pu-subnav a[aria-current="page"] { border-color:#FFD400 !important; }
.pu-stats { list-style:none; padding:0; margin:0 0 1.5rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(9rem, 1fr)); gap:.75rem; }
.pu-stats li { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.9rem 1rem; }
.pu-stats strong { display:block; font-size:1.6rem; line-height:1.2; }
.pu-stats span { color:var(--pu-muted); font-size:.9rem; }
.pu-bar { height:.6rem; background:#E5E7EB; border-radius:99px; overflow:hidden; }
.pu-bar span { display:block; height:100%; border-radius:99px; }
html.pu-hc .pu-stats li { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
.pu-tacts .btn[data-tip] { position:relative; }
.pu-tacts .btn[data-tip]::after { content:attr(data-tip); position:absolute; bottom:calc(100% + 8px); left:50%; transform:translateX(-50%); background:var(--pu-ink); color:#fff; font-size:.8rem; font-weight:600; line-height:1.3; padding:.35rem .6rem; border-radius:6px; white-space:nowrap; pointer-events:none; opacity:0; visibility:hidden; z-index:20; }
.pu-tacts .btn[data-tip]::before { content:''; position:absolute; bottom:calc(100% + 2px); left:50%; transform:translateX(-50%); border:6px solid transparent; border-top-color:var(--pu-ink); border-bottom:0; opacity:0; visibility:hidden; z-index:20; }
.pu-tacts .btn[data-tip]:hover::after, .pu-tacts .btn[data-tip]:focus-visible::after, .pu-tacts .btn[data-tip]:hover::before, .pu-tacts .btn[data-tip]:focus-visible::before { opacity:1; visibility:visible; }
.pu-tacts .btn.pu-tip-off::after, .pu-tacts .btn.pu-tip-off::before { opacity:0 !important; visibility:hidden !important; }
html.pu-hc .pu-tacts .btn[data-tip]::after { background:#FFD400; color:#000; }
.pu-att { display:flex; flex-wrap:wrap; align-items:center; gap:.75rem 1.25rem; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.9rem 1.15rem; }
.pu-att-num { font-size:2rem; font-weight:700; line-height:1; }
.pu-att-body { flex:1 1 14rem; }
html.pu-hc .pu-att { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-att-num { color:#FFD400 !important; }
.btn { min-height:2.75rem; }
.btn-primary { background:var(--pu-blue-d); border-color:var(--pu-blue-d); } .btn-primary:hover, .btn-primary:focus { background:#08307E; border-color:#08307E; }
.btn-outline-primary { color:var(--pu-blue-d); border-color:var(--pu-blue-d); } .btn-outline-primary:hover, .btn-outline-primary:focus { background:var(--pu-blue-d); border-color:var(--pu-blue-d); color:#fff; }
.form-control, .form-select { border-color:#8A93A0; }
.form-check-input { width:1.3em; height:1.3em; border-color:#6B7280; }
.form-switch .form-check-input { width:2.4em; }
.alert:focus { outline:3px solid var(--pu-focus); }
.pu-preview { background:#FFF4DB; border-bottom:1px solid #EA8F00; color:#5C3A00; }
.pu-actor { background:#E8F0FF; border-bottom:1px solid #1E6DFF; color:#0B2E6B; }
.pu-actor a { color:#0B2E6B; font-weight:600; text-decoration:underline; }
footer.pu-foot { border-top:1px solid var(--pu-line); background:#fff; padding:1.25rem 0; color:var(--pu-muted); font-size:.9rem; }
/* Wysoki kontrast */
html.pu-hc body, html.pu-hc .pu-top, html.pu-hc .pu-side, html.pu-hc .pu-side a, html.pu-hc .pu-card, html.pu-hc .pu-tile, html.pu-hc footer.pu-foot, html.pu-hc .pu-a11y-pop, html.pu-hc .pu-btn-plain, html.pu-hc .table, html.pu-hc .table * { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc a, html.pu-hc .pu-muted, html.pu-hc .pu-tile small, html.pu-hc .pu-tile i, html.pu-hc .pu-brand small, html.pu-hc .pu-user, html.pu-hc .form-text, html.pu-hc .small { color:#FFD400 !important; }
html.pu-hc a { text-decoration:underline; }
html.pu-hc .btn-primary, html.pu-hc .pu-seg button[aria-pressed="true"] { background:#FFD400 !important; color:#000 !important; border-color:#FFD400 !important; }
html.pu-hc .form-control, html.pu-hc .form-select { background:#000; color:#fff; border-color:#FFD400; }
html.pu-hc .pu-side a[aria-current="page"] { box-shadow:inset 4px 0 0 #FFD400; text-decoration:underline; }
html.pu-hc :focus-visible { outline-color:#fff !important; }
@media (prefers-reduced-motion: reduce) { * { transition:none !important; animation:none !important; scroll-behavior:auto !important; } }
</style></head><body>
<a class="pu-skip" href="#tresc">Przejdź do treści</a>
<?php if ($contact && $nav): ?><a class="pu-skip" href="#pu-menu">Przejdź do menu</a><?php endif; ?>
<?php if ($contact && crm_portal_is_preview()): ?><div class="pu-preview py-2 text-center small" role="note"><strong>Podgląd pracownika:</strong> widzisz portal tak jak beneficjent. Zmiany są wyłączone.</div><?php endif; ?>
<?php if ($contact && ($_act = crm_portal_actor())): ?><div class="pu-actor py-2 text-center small" role="note"><strong>Działasz w imieniu: <?= h($contact['imie_nazwisko']) ?>.</strong>
  Zalogowany pracownik: <?= h($_act['name']) ?>. Każda zmiana zapisuje się z Twoim nazwiskiem<?= $_act['reason'] !== '' ? ' (powód: ' . h($_act['reason']) . ')' : '' ?>.
  <a href="<?= h(crm_portal_url('wyloguj.php')) ?>">Zakończ działanie w imieniu beneficjenta</a></div><?php endif; ?>
<header class="pu-top"><div class="pu-wrap">
  <a class="pu-brand" href="<?= h(crm_portal_url($contact ? 'index.php' : 'login.php')) ?>">
    <?php if ($logo): ?><img src="<?= h($logo) ?>" alt="" height="40"><?php endif; ?><span><?= h($org) ?><small>Portal beneficjenta</small></span></a>
  <div class="pu-tools">
    <?php if ($contact): ?><span class="pu-user"><span class="visually-hidden">Zalogowano jako </span><?= h($contact['imie_nazwisko']) ?></span><?php endif; ?>
    <div class="pu-a11y">
      <button type="button" class="pu-btn-plain" id="pu-a11y-btn" aria-expanded="false" aria-controls="pu-a11y-pop"><i class="bi bi-universal-access" aria-hidden="true"></i>Ułatwienia dostępu</button>
      <div class="pu-a11y-pop" id="pu-a11y-pop" hidden>
        <fieldset><legend>Rozmiar tekstu</legend><div class="pu-seg" data-pu-size>
          <button type="button" data-v="1" aria-pressed="false">A<span class="visually-hidden"> normalny</span></button>
          <button type="button" data-v="2" aria-pressed="false" style="font-size:1.1em">A+<span class="visually-hidden"> większy</span></button>
          <button type="button" data-v="3" aria-pressed="false" style="font-size:1.2em">A++<span class="visually-hidden"> największy</span></button></div></fieldset>
        <fieldset><legend>Kontrast</legend><div class="pu-seg">
          <button type="button" id="pu-hc-btn" aria-pressed="false">Wysoki kontrast</button></div></fieldset>
      </div>
    </div>
    <?php if ($contact): ?><a class="pu-btn-plain" href="<?= h(crm_portal_url('wyloguj.php')) ?>"><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Wyloguj</a><?php endif; ?>
  </div>
</div></header>
<div class="pu-wrap"><div class="<?= $nav ? 'pu-layout' : '' ?>">
<?php if ($nav): ?>
<nav class="pu-side" aria-label="Portal beneficjenta" id="pu-menu">
  <button type="button" class="pu-btn-plain pu-nav-toggle" aria-expanded="false" aria-controls="pu-nav-list"><span>Menu portalu</span><i class="bi bi-list" aria-hidden="true"></i></button>
  <div id="pu-nav-list">
  <?php foreach ($nav as $g => $items): if ($g === 'Mój kurs'): $subOpen = $cur === 'kursant.php' || ($cur === 'panel.php' && (bool)array_filter($items, fn($it) => $isCur($it[0]))); [$h0, $l0, $i0] = $items[0]; ?>
   <div class="pu-side-sec">
    <div class="pu-sub-head<?= $subOpen ? ' is-in' : '' ?>">
      <a href="<?= h(crm_portal_url($h0)) ?>"<?= $isCur($h0) ? ' aria-current="page"' : '' ?>><i class="bi <?= $i0 ?>" aria-hidden="true"></i><?= h($l0) ?></a>
      <button type="button" class="pu-sub-btn" aria-expanded="<?= $subOpen ? 'true' : 'false' ?>" aria-controls="pu-sub-kurs"><i class="bi bi-chevron-down" aria-hidden="true"></i><span class="visually-hidden">Podstrony: <?= h($l0) ?></span></button>
    </div>
    <ul class="pu-subnav" id="pu-sub-kurs"<?= $subOpen ? '' : ' hidden' ?>>
      <?php foreach (array_slice($items, 1) as [$href, $l, $i]): ?><li><a href="<?= h(crm_portal_url($href)) ?>"<?= $isCur($href) ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?></a></li><?php endforeach; ?>
    </ul>
   </div>
  <?php continue; endif; ?>
  <?php if ($g === 'Konto kursanta'):
        // Konto kursanta rozwijane jak „Mój kurs” (2026-12-04); bez własnej strony, więc cały nagłówek jest przyciskiem
        $accOpen = (bool)array_filter($items, fn($it) => $isCur($it[0])); ?>
   <div class="pu-side-sec">
    <div class="pu-sub-head<?= $accOpen ? ' is-in' : '' ?>">
      <button type="button" class="pu-sub-btn pu-sub-full" aria-expanded="<?= $accOpen ? 'true' : 'false' ?>" aria-controls="pu-sub-konto">
        <i class="bi bi-person-badge pu-sub-ic" aria-hidden="true"></i><span class="pu-sub-lbl"><?= h($g) ?></span><i class="bi bi-chevron-down" aria-hidden="true"></i>
      </button>
    </div>
    <ul class="pu-subnav" id="pu-sub-konto"<?= $accOpen ? '' : ' hidden' ?>>
      <?php foreach ($items as [$href, $l, $i]): ?><li><a href="<?= h(crm_portal_url($href)) ?>"<?= $isCur($href) ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?></a></li><?php endforeach; ?>
    </ul>
   </div>
  <?php continue; endif; ?>
   <div class="pu-side-sec">
    <?php if ($g !== ''): ?><p class="pu-side-g" id="pu-g-<?= md5($g) ?>"><?= h($g) ?></p><?php endif; ?>
    <ul<?= $g !== '' ? ' aria-labelledby="pu-g-' . md5($g) . '"' : '' ?>>
      <?php foreach ($items as [$href, $l, $i]): ?><li><a href="<?= h(crm_portal_url($href)) ?>"<?= $isCur($href) ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?></a></li><?php endforeach; ?>
    </ul>
   </div>
  <?php endforeach; ?>
  </div>
</nav>
<?php endif; ?>
<main id="tresc" class="pu-main" tabindex="-1"<?= $nav ? '' : ' style="max-width:34rem;margin:0 auto;padding:2rem 0 3rem;width:100%"' ?>>
  <h1 class="pu-h1" id="pu-h1" tabindex="-1"><?= h($title) ?></h1>
  <div id="pu-live" aria-live="polite"><?= $flash ?></div>
<?php if ($contact) portal_today_banner($contact);
}

/**
 * Dzisiejsze zajęcia kursanta (instytucja szkoleniowa) — pasek pod nagłówkiem każdej strony portalu z linkiem do zajęć zdalnych.
 * Lekkie zapytanie bez ładowania karty30; tylko zaplanowane lekcje, które jeszcze się nie skończyły, bez odwołanego udziału.
 */
function portal_today_banner(array $contact): void {
    if (!crm_portal_section_on('kursant')) return;
    try { $accs = crm_portal_student_accounts((int)$contact['id']); } catch (\Throwable $e) { return; }
    $ids = array_values(array_unique(array_map(fn($a) => (int)$a['client_id'], $accs)));
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sql = fn(string $enr) => "SELECT s.id, s.time_from, s.time_to, s.topic, s.lesson_method, s.meeting_url, c.name AS course_name, c.default_meeting_url AS course_url, $enr AS enr_url, e.client_id
        FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
        JOIN k30_ti_enrollments e ON e.course_id=s.course_id AND e.status='active' AND e.client_id IN ($in)
        LEFT JOIN k30_ti_attendance a ON a.session_id=s.id AND a.client_id=e.client_id
        WHERE s.lesson_date=? AND s.status='planned' AND COALESCE(a.cancelled,0)=0 ORDER BY s.time_from";
    $p = array_merge($ids, [date('Y-m-d')]);
    try { $rows = db_all($sql('e.zoom_meeting_url'), $p); } catch (\Throwable $e) { try { $rows = db_all($sql("''"), $p); } catch (\Throwable $e2) { return; } }
    $now = date('H:i');
    $rows = array_values(array_filter($rows, fn($r) => (substr((string)$r['time_to'], 0, 5) ?: '23:59') >= $now));
    if (!$rows) return;
    $multi = count($ids) > 1;
    ?>
  <section class="pu-today" aria-labelledby="pu-today-h">
    <h2 class="pu-today-h" id="pu-today-h"><i class="bi bi-broadcast" aria-hidden="true"></i>Dziś masz zajęcia</h2>
    <ul class="list-unstyled mb-0">
    <?php foreach ($rows as $r):
      $f = substr((string)$r['time_from'], 0, 5); $t = substr((string)$r['time_to'], 0, 5);
      $link = (string)$r['lesson_method'] === 'stacjonarna' ? '' : (trim((string)$r['meeting_url']) ?: (trim((string)$r['enr_url']) ?: trim((string)$r['course_url'])));
      if (!preg_match('~^https?://~i', $link)) $link = '';
      $lbl = $r['course_name'] . ($f !== '' ? ', ' . $f . ($t !== '' ? '–' . $t : '') : ''); ?>
      <li class="pu-today-row">
        <span><strong><?= $f !== '' ? h($f . ($t !== '' ? '–' . $t : '')) : 'Dziś' ?></strong> · <?= h($r['course_name']) ?><?= trim((string)$r['topic']) !== '' ? ' · ' . h($r['topic']) : '' ?><?= $link === '' && (string)$r['lesson_method'] === 'stacjonarna' ? ' · stacjonarnie' : '' ?></span>
        <span class="d-flex flex-wrap gap-2">
          <?php if ($link !== ''): ?><a class="btn btn-primary" href="<?= h($link) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz do zajęć<span class="visually-hidden"> <?= h($lbl) ?> (nowa karta)</span></a><?php endif; ?>
          <a class="btn btn-outline-dark" href="<?= h(crm_portal_url('kursant.php?w=lekcje' . ($multi ? '&k=' . (int)$r['client_id'] : '') . '#l' . (int)$r['id'])) ?>">Szczegóły<span class="visually-hidden"> zajęć <?= h($lbl) ?></span></a>
        </span>
      </li>
    <?php endforeach; ?>
    </ul>
  </section>
<?php
}
function portal_page_end(): void {
    // „Witamy w nowym panelu” — raz na osobę, po pierwszym przejściu ze starego panelu kursanta (uczestnik/wejdz.php)
    $welcome = false;
    if (!empty($_SESSION['portal']['welcome_new'])) {
        unset($_SESSION['portal']['welcome_new']);
        $wcid = (int)($_SESSION['portal']['cid'] ?? 0);
        try {
            if ($wcid && !db_one("SELECT 1 FROM crm_portal_log WHERE contact_id=? AND event='welcome_new_panel' LIMIT 1", [$wcid])) {
                $welcome = true; crm_portal_log($wcid, 'welcome_new_panel');
            }
        } catch (\Throwable $e) {}
    }
    ?>
</main></div></div>
<?php if ($welcome): ?>
<dialog class="pu-dialog" id="puWelcome" aria-labelledby="puWelcomeH" aria-describedby="puWelcomeD">
  <h2 class="h4" id="puWelcomeH"><i class="bi bi-stars me-2" aria-hidden="true"></i>Witamy w nowym panelu</h2>
  <p id="puWelcomeD">Panel kursanta jest teraz tutaj, w Portalu beneficjenta. Lekcje, zadania, materiały, oceny i rozliczenia znajdziesz w menu „Mój kurs”, a obok nich swoje sprawy, dokumenty i wiadomości od Fundacji. Logujesz się raz i masz dostęp do wszystkiego.</p>
  <p>Jeśli czegoś tu brakuje albo coś działa inaczej niż wcześniej, napisz do nas w „Sprawach i wiadomościach”.</p>
  <div class="d-flex flex-wrap gap-2">
    <form method="dialog" class="m-0"><button class="btn btn-primary" autofocus>Rozumiem, zaczynam</button></form>
    <a class="btn btn-outline-dark" href="<?= h(crm_portal_url('sprawy.php?karta=sprawy')) ?>">Napisz do nas</a>
  </div>
</dialog>
<script>(function(){ var d=document.getElementById('puWelcome'); if (d && d.showModal) d.showModal(); })();</script>
<?php endif; ?>
<footer class="pu-foot"><div class="pu-wrap">
  <p class="mb-1">Masz problem z logowaniem albo portalem? Zadzwoń lub napisz do nas, pomożemy.</p>
  <p class="mb-0">Po 2 godzinach bez aktywności wylogujemy Cię dla bezpieczeństwa. To, co zapisane, zostaje.</p>
</div></footer>
<script>document.querySelectorAll('.pu-sub-btn').forEach(function (b) { b.addEventListener('click', function () { var o = b.getAttribute('aria-expanded') !== 'true', l = document.getElementById(b.getAttribute('aria-controls')); b.setAttribute('aria-expanded', o ? 'true' : 'false'); if (l) l.hidden = !o; }); });
/* Przyciski-ikony w tabelach: aria-label z pełną nazwą (czynność + lekcja/zadanie) i własna podpowiedź nad ikoną (najechanie i fokus, Esc zamyka — WCAG 1.4.13) */
document.querySelectorAll('.pu-tacts .btn').forEach(function (b) {
  var t = b.querySelector('.pu-bt'); if (!t) return;
  b.setAttribute('aria-label', b.textContent.replace(/\s+/g, ' ').trim());
  b.setAttribute('data-tip', t.textContent.trim()); b.removeAttribute('title');
  b.addEventListener('keydown', function (e) { if (e.key === 'Escape') b.classList.add('pu-tip-off'); });
  b.addEventListener('mouseleave', function () { b.classList.remove('pu-tip-off'); });
  b.addEventListener('blur', function () { b.classList.remove('pu-tip-off'); });
});
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.querySelectorAll('.pu-tacts .btn:hover').forEach(function (b) { b.classList.add('pu-tip-off'); }); });</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function(){
  var d=document.documentElement;
  // Ułatwienia dostępu
  var btn=document.getElementById('pu-a11y-btn'), pop=document.getElementById('pu-a11y-pop');
  function close(){ pop.hidden=true; btn.setAttribute('aria-expanded','false'); }
  btn.addEventListener('click',function(){ var o=pop.hidden; pop.hidden=!o; btn.setAttribute('aria-expanded',o?'true':'false'); if(o){ var f=pop.querySelector('button'); f&&f.focus(); } });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&!pop.hidden){ close(); btn.focus(); } });
  document.addEventListener('click',function(e){ if(!pop.hidden&&!pop.contains(e.target)&&e.target!==btn&&!btn.contains(e.target)) close(); });
  var sizeBtns=pop.querySelectorAll('[data-pu-size] button');
  function setSize(v){ d.setAttribute('data-size',v); sizeBtns.forEach(function(b){ b.setAttribute('aria-pressed', b.dataset.v===v?'true':'false'); }); try{localStorage.setItem('pu_size',v);}catch(e){} }
  sizeBtns.forEach(function(b){ b.addEventListener('click',function(){ setSize(b.dataset.v); }); });
  setSize(d.getAttribute('data-size')||'1');
  var hc=document.getElementById('pu-hc-btn');
  function setHc(on){ d.classList.toggle('pu-hc',on); hc.setAttribute('aria-pressed',on?'true':'false'); try{localStorage.setItem('pu_contrast',on?'1':'0');}catch(e){} }
  hc.addEventListener('click',function(){ setHc(!d.classList.contains('pu-hc')); });
  setHc(d.classList.contains('pu-hc'));
  // Menu na telefonie
  var nt=document.querySelector('.pu-nav-toggle'), nl=document.getElementById('pu-nav-list');
  if(nt&&nl){ var mq=window.matchMedia?window.matchMedia('(max-width: 991.98px)'):{matches:false,addListener:function(){}};
    function sync(){ if(mq.matches){ nl.hidden=nt.getAttribute('aria-expanded')!=='true'; } else { nl.hidden=false; } }
    nt.addEventListener('click',function(){ nt.setAttribute('aria-expanded', nt.getAttribute('aria-expanded')==='true'?'false':'true'); sync(); });
    (mq.addEventListener?mq.addEventListener('change',sync):mq.addListener(sync)); sync(); }
  // Pola z błędem: aria-invalid + fokus na komunikacie błędu; inaczej po przejściu z menu fokus na nagłówek strony
  var err=document.querySelector('#pu-live .alert-danger, .alert-danger[role="alert"]');
  if(err){ err.setAttribute('tabindex','-1'); err.focus(); }
  else if(document.referrer && document.referrer.indexOf(location.host)>-1 && !location.hash){ var h=document.getElementById('pu-h1'); h&&h.focus({preventScroll:true}); }
  // Okna dialogowe (natywny <dialog>, WCAG 2.2): przycisk z data-pu-dialog otwiera okno modalnie (fokus w oknie,
  // tło niedostępne), Esc lub „Anuluj” zamyka, fokus wraca na przycisk, który otworzył okno
  document.querySelectorAll('[data-pu-dialog]').forEach(function(b){
    var dlg=document.getElementById(b.getAttribute('data-pu-dialog')); if(!dlg||!dlg.showModal) return;
    b.setAttribute('aria-controls', dlg.id);
    b.addEventListener('click',function(){ dlg.showModal(); var f=dlg.querySelector('textarea, input:not([type=hidden]), select'); f&&f.focus(); });
    dlg.addEventListener('close',function(){ b.focus(); });
    dlg.querySelectorAll('[data-pu-close]').forEach(function(x){ x.addEventListener('click',function(){ dlg.close(); }); });
    dlg.addEventListener('click',function(e){ if(e.target===dlg) dlg.close(); });   // klik w tło
  });
  // Wyszukiwarka na liście (data-pu-filter = selektor pozycji): bez wielkości liter i polskich znaków; liczba wyników w aria-live;
  // pusta sekcja (data-pu-group) chowa się razem z nagłówkiem; Esc czyści pole
  var norm=function(t){ return (t||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/ł/g,'l'); };
  document.querySelectorAll('input[data-pu-filter]').forEach(function(inp){
    var sel=inp.getAttribute('data-pu-filter'), out=document.getElementById(inp.getAttribute('aria-describedby')), t=null;
    var items=function(){ return Array.prototype.filter.call(document.querySelectorAll(sel), function(el){ return !el.closest('nav') && !el.closest('.pu-search') && !el.querySelector('table'); }); };
    function run(){ var q=norm(inp.value.trim()), n=0, all=items();
      all.forEach(function(el){ var ok=!q || norm(el.textContent).indexOf(q)>-1; el.hidden=!ok; if(ok) n++; });
      document.querySelectorAll('[data-pu-group]').forEach(function(g){ var vis=Array.prototype.some.call(g.querySelectorAll(sel), function(el){ return !el.hidden; }); g.hidden=!!q && !vis; });
      if(out) out.textContent = q ? (n ? 'Znaleziono: ' + n : 'Nic nie pasuje. Spróbuj innego słowa.') : ''; }
    inp.addEventListener('input', function(){ clearTimeout(t); t=setTimeout(run, 150); });
    inp.addEventListener('keydown', function(e){ if(e.key==='Escape' && inp.value){ e.preventDefault(); inp.value=''; run(); } });
  });
  // Pola wymagane: dopisek dla czytników
  document.querySelectorAll('main input[required], main textarea[required], main select[required]').forEach(function(f){ f.setAttribute('aria-required','true'); });
})();
</script>
</body></html><?php
}
function portal_date(?string $d): string { return $d ? date('d.m.Y', strtotime($d)) : ''; }
