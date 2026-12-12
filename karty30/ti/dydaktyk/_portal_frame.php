<?php
/**
 * karty30/ti/dydaktyk/_portal_frame.php — ramka panelu prowadzącego w widoku „portal” (2026-12-05).
 *
 * Ta sama ramka co Portal beneficjenta (uczestnik/_boot.php → portal_page_start): pasek pu-top, menu boczne pu-side w grupach,
 * treść obok menu, „Ułatwienia dostępu”, stopka pu-foot. Arkusz i skrypty z includes/portal_ui.php, więc wygląd jest identyczny.
 * Wołane z kursant/_layout_head.php (dyd_pf_header) i kursant/_layout_foot.php (dyd_pf_footer), gdy dydPortalOn().
 * Menu rysuje stopka, bo liczniki zakładek kursu ($_sb_ctabs w index.php) powstają po nagłówku strony; w siatce .dyd-pl
 * stoi i tak w pierwszej kolumnie (CSS), a „Przejdź do menu” prowadzi prosto do niego.
 */
require_once dirname(__DIR__, 3) . '/includes/portal_ui.php';

function dyd_pf_head_css(): string {
    $f = dirname(__DIR__) . '/assets/dyd_portal.css';
    return '<style>' . portal_ui_css() . "</style>\n"
         . '<link rel="stylesheet" href="' . h(APP_URL) . '/karty30/ti/assets/dyd_portal.css?v=' . (is_file($f) ? (int)filemtime($f) : 1) . '">' . "\n"
         . '<script>(function(){try{var d=document.documentElement,s=localStorage.getItem(\'pu_size\'),c=localStorage.getItem(\'pu_contrast\');if(s)d.setAttribute(\'data-size\',s);if(c===\'1\')d.classList.add(\'pu-hc\');}catch(e){}})();</script>' . "\n";
}

function dyd_pf_header(array $tb): void {
    $org = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $lf = basename((string)org_setting('org_logo'));
    $logo = $lf !== '' && is_file(dirname(__DIR__, 3) . '/assets/logo/' . $lf) ? APP_URL . '/assets/logo/' . rawurlencode($lf) : '';
    $um = $tb['user_menu'] ?? null;
    $name = (string)($um['name'] ?? ($tb['user'] ?? ''));
    ?>
<a class="pu-skip" href="#pu-menu">Przejdź do menu</a>
<header class="pu-top"><div class="pu-wrap">
  <a class="pu-brand" href="start.php">
    <?php if ($logo): ?><img src="<?= h($logo) ?>" alt="" height="40"><?php endif; ?><span><?= h($org) ?><small>Panel prowadzącego</small></span></a>
  <div class="pu-tools">
    <?php if ($name !== ''): ?><span class="pu-user"><span class="visually-hidden">Zalogowano jako </span><?= h($name) ?></span><?php endif; ?>
    <?php if (!empty($tb['notifications'])): ?><span class="dyd-pf-notif d-flex align-items-center gap-2"><?= $tb['notifications'] ?></span><?php endif; ?>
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
    <?php if ($um): ?>
    <div class="dropdown">
      <button type="button" class="pu-btn-plain dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-person-circle" aria-hidden="true"></i><span class="pu-btn-l">Moje konto</span></button>
      <ul class="dropdown-menu dropdown-menu-end" style="min-width:17rem">
        <?php foreach (($um['switches'] ?? []) as $sw): ?>
        <li><div class="dropdown-header"><?= h($sw['title']) ?></div></li>
        <?php foreach ($sw['options'] as [$l, $href, $on]): ?>
        <li><a class="dropdown-item d-flex align-items-center gap-2<?= $on ? ' fw-semibold' : '' ?>" href="<?= h($href) ?>"<?= $on ? ' aria-current="true"' : '' ?>><i class="bi bi-<?= $on ? 'check-circle-fill' : 'circle' ?>" aria-hidden="true"></i><?= h($l) ?></a></li>
        <?php endforeach; ?>
        <li><hr class="dropdown-divider"></li>
        <?php endforeach; ?>
        <?php foreach (($um['items'] ?? []) as [$l, $href, $ic]): ?>
        <li><a class="dropdown-item d-flex align-items-center gap-2" href="<?= h($href) ?>"><i class="bi bi-<?= h($ic) ?>" aria-hidden="true"></i><?= h($l) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
    <?php if (!empty($tb['logout'])): ?><a class="pu-btn-plain" href="<?= h($tb['logout']) ?>"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span class="pu-btn-l">Wyloguj</span></a><?php endif; ?>
  </div>
</div></header>
<div class="pu-wrap"><div class="pu-layout dyd-pl">
<?php
}

/** Menu boczne pu-side z sekcji panelu (modules/ti_dyd_menu: dydMenuSections). */
function dyd_pf_nav(): string {
    $secs = dydMenuSections();
    foreach ($secs as $si => $s) foreach ($s['items'] as $ii => $i) $secs[$si]['items'][$ii]['active'] = dydMenuIsActive($i);
    $link = function (array $i): string {
        return '<li><a href="' . h($i['href']) . '"' . (!empty($i['active']) ? ' aria-current="page"' : '')
            . ($i['blank'] ? ' target="_blank" rel="noopener"' : '')
            . ($i['js'] !== '' ? ' role="button" onclick="' . h($i['js']) . '; return false;"' : '') . '>'
            . '<i class="bi bi-' . h($i['icon']) . '" aria-hidden="true"></i><span class="flex-grow-1">' . h($i['label']) . '</span>'
            . ($i['n'] > 0 ? '<span class="badge dyd-pf-n dyd-pf-n-' . h($i['v']) . '">' . (int)$i['n'] . '<span class="visually-hidden"> do uwagi</span></span>' : '')
            . ($i['blank'] ? '<span class="visually-hidden"> (otwiera się w nowej karcie)</span>' : '') . '</a></li>';
    };
    ob_start(); ?>
<nav class="pu-side" aria-label="Panel prowadzącego" id="pu-menu" tabindex="-1">
  <button type="button" class="pu-btn-plain pu-nav-toggle" aria-expanded="false" aria-controls="pu-nav-list"><span>Menu panelu</span><i class="bi bi-list" aria-hidden="true"></i></button>
  <div id="pu-nav-list">
  <?php
  // Jedna grupa menu (akordeon) albo sekcja płaska
  $sec = function (array $s) use ($link): string {
      if (!empty($s['flat'])) return '<div class="pu-side-sec"><ul>' . implode('', array_map($link, $s['items'])) . '</ul></div>';
      $in  = (bool)array_filter($s['items'], fn($i) => !empty($i['active']));
      $sum = array_sum(array_map(fn($i) => (int)$i['n'], $s['items'])); $id = 'pu-sub-' . h($s['key']);
      return '<div class="pu-side-sec"><div class="pu-sub-head' . ($in ? ' is-in' : '') . '">'
          . '<button type="button" class="pu-sub-btn pu-sub-full" aria-expanded="' . ($in ? 'true' : 'false') . '" aria-controls="' . $id . '">'
          . '<span class="pu-sub-lbl">' . h($s['label']) . ($sum > 0 ? ' <span class="badge dyd-pf-n dyd-pf-n-warning">' . $sum . '<span class="visually-hidden"> do uwagi</span></span>' : '')
          . '</span><i class="bi bi-chevron-down" aria-hidden="true"></i></button></div>'
          . '<ul class="pu-subnav" id="' . $id . '"' . ($in ? '' : ' hidden') . '>'
          . (($s['sub'] ?? '') !== '' ? '<li class="dyd-pf-sub">' . h($s['sub']) . '</li>' : '')
          . implode('', array_map($link, $s['items'])) . '</ul></div>';
  };
  $staff = array_values(array_filter($secs, fn($s) => !empty($s['staff'])));
  foreach ($secs as $s) if (empty($s['staff'])) echo $sec($s);
  // Sekcja „Kierownik”: jedna rozwijana grupa z podgrupami w środku (2026-12-12); otwarta, gdy bieżąca strona do niej należy
  if ($staff):
    $kIn  = (bool)array_filter($staff, fn($s) => (bool)array_filter($s['items'], fn($i) => !empty($i['active'])));
    $kSum = array_sum(array_map(fn($s) => array_sum(array_map(fn($i) => (int)$i['n'], $s['items'])), $staff)); ?>
   <div class="pu-side-sec">
    <div class="pu-sub-head<?= $kIn ? ' is-in' : '' ?>">
      <button type="button" class="pu-sub-btn pu-sub-full" aria-expanded="<?= $kIn ? 'true' : 'false' ?>" aria-controls="pu-sub-kierownik">
        <i class="bi bi-briefcase pu-sub-ic" aria-hidden="true"></i><span class="pu-sub-lbl">Kierownik<?php if ($kSum > 0): ?> <span class="badge dyd-pf-n dyd-pf-n-warning"><?= $kSum ?><span class="visually-hidden"> do uwagi</span></span><?php endif; ?></span><i class="bi bi-chevron-down" aria-hidden="true"></i>
      </button>
    </div>
    <div class="dyd-pf-kier" id="pu-sub-kierownik"<?= $kIn ? '' : ' hidden' ?>>
      <?php foreach ($staff as $s) echo $sec($s); ?>
    </div>
   </div>
  <?php endif; ?>
  </div>
</nav>
<?php
    return (string)ob_get_clean();
}

function dyd_pf_footer(string $version = ''): void {
    echo dyd_pf_nav();
    ?>
</div></div>
<footer class="pu-foot"><div class="pu-wrap">
  <p class="mb-1">Coś nie działa albo czegoś tu brakuje? Napisz do kierownika instytucji albo zgłoś problem w menu „Moje konto”.</p>
  <?= $version ?>
</div></footer>
<?= portal_ui_js_menu() ?>
<?= portal_ui_js() ?>
<?php
}

// ── Własne strony widoku „portal” (start, zajęcia, obecność, oceny, materiały, komunikaty) ───────────────────────

/** Strony, na które może wrócić zapis wysłany do index.php (pole _ret; obsługa w index.php, blok POST). */
const DYD_PF_PAGES = ['start.php', 'zajecia.php', 'obecnosc.php', 'oceny.php', 'materialy.php', 'komunikaty.php'];

/** Bezpieczny adres powrotu: tylko strona z DYD_PF_PAGES i proste parametry; inaczej ''. */
function dyd_pf_ret(string $r): string {
    $r = trim($r);
    if (!preg_match('#\A([a-z]+\.php)(\?[A-Za-z0-9_=&%.\-]*)?(\#[A-Za-z0-9_\-]*)?\z#', $r, $m)) return '';
    return in_array($m[1], DYD_PF_PAGES, true) ? $r : '';
}

/**
 * Start własnej strony: zalogowany prowadzący, widok „portal” (w innym widoku → odpowiednik w klasycznym panelu),
 * jego grupy i bieżąca grupa (?course=, potem wybór z panelu w tej sesji, potem pierwsza). Zwraca [$me, $uid, $courses, $cur].
 */
function dyd_pf_boot(string $classicTab): array {
    require_once dirname(__DIR__, 3) . '/modules/ti_dyd_menu/logic/dydMenu.php';
    $me  = dyd_require();
    $uid = (int)$me['user_id'];
    if (dyd_mode() === 'konsultacje') { header('Location: konsultacjeStart.php'); exit; }
    if (dydMenuLayout($uid) !== 'portal') { header('Location: index.php?tab=' . $classicTab); exit; }
    $courses = k30_ti_instructor_courses($uid, true);
    $ids = array_map(fn($c) => (int)$c['id'], $courses);
    $key = 'dyd_course_' . $uid;
    $cur = (int)($_GET['course'] ?? 0);
    if (!in_array($cur, $ids, true)) $cur = (int)($_SESSION[$key] ?? 0);
    if (!in_array($cur, $ids, true)) $cur = $ids[0] ?? 0;
    if ($cur) $_SESSION[$key] = $cur;
    return [$me, $uid, $courses, $cur];
}

function dyd_pf_begin(array $me, string $title): void {
    global $KP_TITLE, $KP_TOPBAR, $KP_BODY_CLASS, $KP_SKIP_TAB_MEMORY;
    $KP_TITLE = $title . ' — Panel dydaktyka';
    $KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => (string)($me['name'] ?? ''), 'logout' => 'logout.php'];
    $KP_TOPBAR['notifications'] = dyd_pf_group_picker((int)$me['user_id']);
    $KP_BODY_CLASS = 'dyd-usos ti-skin';
    $KP_SKIP_TAB_MEMORY = true;
    include dirname(__DIR__) . '/kursant/_layout_head.php';
    echo '<main id="main" class="pu-main" tabindex="-1">' . "\n" . '<h1 class="pu-h1" id="pu-h1" tabindex="-1">' . h($title) . "</h1>\n"
       . '<div id="pu-live" aria-live="polite">' . flash_html() . "</div>\n";
}

function dyd_pf_end(): void {
    global $KP_SKIP_TAB_MEMORY;
    echo "</main>\n";
    include dirname(__DIR__) . '/kursant/_layout_foot.php';
}

/** Globalny przełącznik grupy w pasku górnym (ten sam co w index.php), linki prowadzą na bieżącą stronę z ?course=. */
function dyd_pf_group_picker(int $uid): string {
    $courses = k30_ti_instructor_courses($uid, true);
    if (count($courses) < 2) return '';
    require_once dirname(__DIR__, 3) . '/modules/ti_dyd_group_picker/logic/dydGroupPicker.php';
    $q = $_GET; unset($q['course']);
    $base = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'start.php')) . ($q ? '?' . http_build_query($q) : '');
    $open = array_values(array_filter($courses, fn($c) => ($c['status'] ?? '') !== 'archived'));
    $arch = array_values(array_filter($courses, fn($c) => ($c['status'] ?? '') === 'archived'));
    return dydGroupPickerRender($open, $arch, [], false, (int)($_SESSION['dyd_course_' . $uid] ?? 0), '', $base);
}

/** Bieżąca grupa jest wybierana globalnie w pasku górnym; tu tylko informacja (lokalny wybór usunięty 2026-12-05). */
function dyd_pf_course_form(array $courses, int $cur, string $page, array $keep = []): string {
    return '';
}

/** Pola ukryte formularza wysyłanego do index.php (CSRF, grupa, powrót na tę stronę). */
function dyd_pf_hidden(int $courseId, string $ret, string $op): string {
    return '<input type="hidden" name="_token" value="' . h(dyd_token()) . '">'
         . '<input type="hidden" name="_op" value="' . h($op) . '">'
         . '<input type="hidden" name="course_id" value="' . $courseId . '">'
         . '<input type="hidden" name="_ret" value="' . h($ret) . '">';
}

/** Brak grup — wspólny komunikat. */
function dyd_pf_no_courses(): string {
    return '<div class="pu-card"><p class="mb-0">Nie prowadzisz teraz żadnej grupy. Jeśli to pomyłka, napisz do kierownika instytucji.</p></div>';
}

const DYD_PF_DAYS = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
const DYD_PF_MONTHS = ['', 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
const DYD_PF_MON3 = ['', 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
