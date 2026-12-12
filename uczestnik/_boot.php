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
require_once dirname(__DIR__) . '/includes/portal_ui.php';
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
              'dostep' => 'Dostęp do moich danych', 'sekrety' => 'Hasła i poufne dane', 'certyfikaty' => 'Certyfikaty i zaświadczenia'];
    $groups = ['Ty' => ['zgody', 'dane', 'dostep'], 'Twój udział' => ['dzialania', 'sprawy', 'dokumenty', 'certyfikaty', 'sekrety'], 'Więcej' => ['formularze', 'darowizny']];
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
            $_stAcc = crm_portal_student_accounts((int)$contact['id']);
            foreach ($_stAcc as $_a) {
                try { if (portal_ti_billing_state($contact, (int)$_a['client_id']) === 'ok') { $nav['Mój kurs'][] = ['kursant.php?w=rozliczenia', 'Rozliczenia i płatności', 'bi-wallet2']; break; } } catch (\Throwable $e) {}
            }
            // Zakładki starego panelu kursanta bez własnej wersji w portalu, osadzone w ramce portalu (uczestnik/panel.php)
            // Tylko zakładki, które panel kursanta otworzy (konto w trybie uproszczonym ma ich mniej — reszta szła na Lekcje)
            if (portal_ti_panel_tab_any($_stAcc, 'egzaminy')) $nav['Mój kurs'][] = ['panel.php?tab=egzaminy', 'Testy i egzaminy', 'bi-card-checklist'];
            // Mój dysk: chmura ownCloud dla kursantów (aktywacja konta w zakładce) — tylko gdy administrator ją skonfigurował
            try {
                require_once dirname(__DIR__) . '/includes/owncloud.php';
                if (owncloud_enabled() && owncloud_admin_configured() && portal_ti_panel_tab_any($_stAcc, 'dysk')) $nav['Mój kurs'][] = ['panel.php?tab=dysk', 'Mój dysk w chmurze', 'bi-cloud'];
            } catch (\Throwable $e) {}
            // Konto kursanta: sprawy instytucji szkoleniowej zebrane pod kursem, zamiast rozrzucenia po „Ty” i „Więcej” (2026-12-04, „uporządkuj menu”)
            $nav['Konto kursanta'] = [['upowaznieni.php', 'Upoważnione osoby', 'bi-person-check']];
            $_panelMore = [['panel.php?tab=ustawienia', 'Ustawienia konta kursanta', 'bi-gear'],
                ['panel.php?tab=regulaminy', 'Regulaminy', 'bi-file-earmark-text'], ['panel.php?tab=problem', 'Zgłoś problem', 'bi-life-preserver']];
            $_panelMore = array_values(array_filter($_panelMore, fn($_pm) => portal_ti_panel_tab_any($_stAcc, substr($_pm[0], strlen('panel.php?tab=')))));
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
<?= portal_ui_css() ?>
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
      <button type="button" class="pu-btn-plain" id="pu-a11y-btn" aria-expanded="false" aria-controls="pu-a11y-pop"><i class="bi bi-universal-access" aria-hidden="true"></i><span class="pu-btn-l">Ułatwienia dostępu</span></button>
      <div class="pu-a11y-pop" id="pu-a11y-pop" hidden>
        <fieldset><legend>Rozmiar tekstu</legend><div class="pu-seg" data-pu-size>
          <button type="button" data-v="1" aria-pressed="false">A<span class="visually-hidden"> normalny</span></button>
          <button type="button" data-v="2" aria-pressed="false" style="font-size:1.1em">A+<span class="visually-hidden"> większy</span></button>
          <button type="button" data-v="3" aria-pressed="false" style="font-size:1.2em">A++<span class="visually-hidden"> największy</span></button></div></fieldset>
        <fieldset><legend>Kontrast</legend><div class="pu-seg">
          <button type="button" id="pu-hc-btn" aria-pressed="false">Wysoki kontrast</button></div></fieldset>
      </div>
    </div>
    <?php if ($contact): ?><a class="pu-btn-plain" href="<?= h(crm_portal_url('wyloguj.php')) ?>"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span class="pu-btn-l">Wyloguj</span></a><?php endif; ?>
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
<?= portal_ui_js_menu() ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?= portal_ui_js() ?>
</body></html><?php
}
function portal_date(?string $d): string { return $d ? date('d.m.Y', strtotime($d)) : ''; }
