<?php
/**
 * modules/srs/kalendarz.php — Interaktywny kalendarz SRS z filtrami (kategoria, zasób, osoba, status) i widokami:
 *   przestrzen        — jedna przestrzeń, tydzień/dzień,
 *   przestrzen_osoba  — przestrzeń + rezerwujący, tydzień/dzień,
 *   przestrzen_mies   — przestrzeń, miesiąc,
 *   osoba_mies        — rezerwacje osoby we wszystkich przestrzeniach, miesiąc.
 * Wybór w adresie (?tryb=&resource=&user=&d=) — link można przekazać dalej.
 *
 * Powłoka jak w modules/srs/index.php: wolontariusz dostaje powłokę panelu,
 * edytor/admin powłokę SZO.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/srs/logic/srs.php';

require_login();
resources_migrate();

$PAGE_TITLE = 'Kalendarz rezerwacji';
$user       = current_user();
$categories = res_categories();
$resources  = res_list(0);
$people     = db_all("SELECT DISTINCT u.id, u.name FROM resource_reservations rr JOIN users u ON u.id = rr.user_id ORDER BY u.name");
$CAL_MODES  = [
    'przestrzen'       => ['Przestrzeń', 'bi-door-open'],
    'przestrzen_osoba' => ['Przestrzeń / osoba', 'bi-person-workspace'],
    'przestrzen_mies'  => ['Przestrzeń / miesiąc', 'bi-calendar-month'],
    'osoba_mies'       => ['Osoba / miesiąc', 'bi-person-lines-fill'],
];
$calMode = isset($CAL_MODES[$_GET['tryb'] ?? '']) ? (string)$_GET['tryb'] : 'przestrzen';
$calRes  = (int)($_GET['resource'] ?? 0);
$calUser = (int)($_GET['user'] ?? 0);
if (!$calUser && $calMode === 'osoba_mies') $calUser = (int)current_user()['id'];
$calDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['d'] ?? '')) ? (string)$_GET['d'] : '';

$_is_volunteer_only = is_viewer()
    && !user_is_k30_consultant((int)$user['id']);

if ($_is_volunteer_only) {
    include dirname(__DIR__, 2) . '/panel/includes/header_panel.php';
} else {
    include dirname(__DIR__, 2) . '/includes/header.php';
}
require_once dirname(__DIR__, 2) . '/panel/includes/pv_ui.php';

pv_page_header('Kalendarz rezerwacji', [
    'icon'    => 'bi-calendar3',
    'sub'     => 'Rezerwacje SRS per przestrzeń, osoba i miesiąc — filtruj wg kategorii, zasobu, osoby i statusu',
    'actions' => '<a href="' . APP_URL . '/modules/srs/" class="tz-btn tz-btn--ghost">'
               . '<i class="bi bi-grid" aria-hidden="true"></i>Lista zasobów</a> '
               . '<a href="' . APP_URL . '/modules/srs/my.php" class="tz-btn tz-btn--ghost">'
               . '<i class="bi bi-list-check" aria-hidden="true"></i>Moje rezerwacje</a>',
]);
?>

<div class="pv-wrap">
<?= flash_html() ?>

<div class="tz-card mb-3" aria-label="Filtry kalendarza">
  <div class="tz-card__bd">
    <fieldset class="mb-3">
      <legend class="form-label small fw-semibold mb-1" style="font-size:.875rem">Widok</legend>
      <div class="btn-group btn-group-sm flex-wrap" role="group">
        <?php foreach ($CAL_MODES as $mk => [$ml, $mi]): ?>
        <input type="radio" class="btn-check f-mode" name="f-mode" id="f-mode-<?= h($mk) ?>" value="<?= h($mk) ?>" autocomplete="off" <?= $mk === $calMode ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary" for="f-mode-<?= h($mk) ?>"><i class="bi <?= h($mi) ?> me-1" aria-hidden="true"></i><?= h($ml) ?></label>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <div class="row g-3 align-items-end">
      <div class="col-sm-4 col-lg-3">
        <label class="form-label small fw-semibold mb-1" for="f-cat">Kategoria</label>
        <select id="f-cat" class="form-select form-select-sm">
          <option value="0">Wszystkie</option>
          <?php foreach ($categories as $c): ?>
          <option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-sm-4 col-lg-3">
        <label class="form-label small fw-semibold mb-1" for="f-res">Zasób</label>
        <select id="f-res" class="form-select form-select-sm">
          <option value="0">Wszystkie</option>
          <?php foreach ($resources as $r): ?>
          <option value="<?= (int)$r['id'] ?>" data-cat="<?= (int)($r['category_id'] ?? 0) ?>" <?= (int)$r['id'] === $calRes ? 'selected' : '' ?>><?= h($r['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-sm-4 col-lg-3" id="f-user-wrap">
        <label class="form-label small fw-semibold mb-1" for="f-user">Osoba</label>
        <select id="f-user" class="form-select form-select-sm">
          <option value="0">Wszystkie</option>
          <?php foreach ($people as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === $calUser ? 'selected' : '' ?>><?= h($p['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12">
        <span class="form-label small fw-semibold mb-1 d-block">Status</span>
        <div class="d-flex flex-wrap gap-2" id="f-status">
          <?php foreach (RES_STATUSES as $key => $st):
            $checked = !in_array($key, ['odmowa', 'anulowana'], true);
          ?>
          <label class="d-inline-flex align-items-center gap-1 px-2 py-1 rounded-pill border small"
                 data-bg="<?= h($st['bg']) ?>"
                 style="cursor:pointer;border-color:<?= h($st['color']) ?>66;background:<?= $checked ? h($st['bg']) : 'transparent' ?>">
            <input type="checkbox" class="form-check-input mt-0 f-status-cb" value="<?= h($key) ?>" <?= $checked ? 'checked' : '' ?>
                   style="accent-color:<?= h($st['color']) ?>">
            <span style="color:<?= h($st['color']) ?>"><?= h($st['label']) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="tz-card mb-0">
  <div class="tz-card__bd">
    <p class="small text-body-secondary mb-2" id="srs-cal-hint" aria-live="polite"></p>
    <div id="srs-calendar"></div>
  </div>
</div>

</div><!-- /pv-wrap -->

<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.js"></script>
<script>
(function() {
    var catSel  = document.getElementById('f-cat');
    var resSel  = document.getElementById('f-res');
    var resOpts = Array.prototype.slice.call(resSel.options);
    var userSel = document.getElementById('f-user');
    var userWrap = document.getElementById('f-user-wrap');
    var hint = document.getElementById('srs-cal-hint');
    var MODES = {
        przestrzen:       { month: false, user: false, title: 'user' },
        przestrzen_osoba: { month: false, user: true,  title: 'purpose' },
        przestrzen_mies:  { month: true,  user: false, title: 'user' },
        osoba_mies:       { month: true,  user: true,  title: 'resource' }
    };
    function mode() { var c = document.querySelector('.f-mode:checked'); return c ? c.value : 'przestrzen'; }

    function applyResourceFilter() {
        var cat = catSel.value;
        resOpts.forEach(function(o) {
            o.hidden = cat !== '0' && o.value !== '0' && o.dataset.cat !== cat;
        });
        if (resSel.selectedOptions[0] && resSel.selectedOptions[0].hidden) resSel.value = '0';
    }

    function currentStatuses() {
        return Array.prototype.slice.call(document.querySelectorAll('.f-status-cb:checked')).map(function(c) { return c.value; });
    }

    var calendarEl = document.getElementById('srs-calendar');
    var calendar = new FullCalendar.Calendar(calendarEl, {
        locale: 'pl',
        height: 'auto',
        initialView: MODES[mode()].month ? 'dayGridMonth' : 'timeGridWeek',
        <?php if ($calDate !== ''): ?>initialDate: <?= json_encode($calDate) ?>,<?php endif; ?>
        headerToolbar: { left: 'prev,next today', center: 'title', right: MODES[mode()].month ? 'dayGridMonth' : 'timeGridWeek,timeGridDay' },
        dayMaxEvents: 4,
        datesSet: function() { syncUrl(); },
        eventDataTransform: function(e) {
            var p = e.extendedProps || {}, t = MODES[mode()].title;
            var main = t === 'resource' ? p.resource : (t === 'user' ? p.user : (p.purpose || p.resource));
            if (resSel.value === '0' && t !== 'resource') main = p.resource + ' · ' + main;
            e.title = main + (t !== 'purpose' && p.purpose ? ' — ' + p.purpose : '');
            return e;
        },
        firstDay: 1,
        nowIndicator: true,
        events: function(info, successCallback, failureCallback) {
            var params = new URLSearchParams({
                start: info.startStr,
                end: info.endStr,
                cat: catSel.value,
                resource: resSel.value,
                user: MODES[mode()].user ? userSel.value : '0',
            });
            currentStatuses().forEach(function(s) { params.append('status[]', s); });
            fetch('<?= APP_URL ?>/modules/srs/calendar.php?' + params.toString())
                .then(function(r) { return r.json(); })
                .then(successCallback)
                .catch(failureCallback);
        },
        eventDidMount: function(info) {
            var p = info.event.extendedProps;
            info.el.setAttribute('title', info.event.title + ' · ' + p.status + ' · ' + p.user);
        },
    });
    function syncUrl() {
        var q = new URLSearchParams(location.search);
        q.set('tryb', mode());
        q.set('resource', resSel.value);
        if (MODES[mode()].user) q.set('user', userSel.value); else q.delete('user');
        if (calendar) { var dt = calendar.getDate(); q.set('d', dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0')); }
        history.replaceState(null, '', location.pathname + '?' + q.toString());
    }
    function applyMode() {
        var m = MODES[mode()];
        userWrap.hidden = !m.user;
        calendar.setOption('headerToolbar', { left: 'prev,next today', center: 'title', right: m.month ? 'dayGridMonth' : 'timeGridWeek,timeGridDay' });
        calendar.changeView(m.month ? 'dayGridMonth' : 'timeGridWeek');
        var needRes = mode() !== 'osoba_mies' && resSel.value === '0';
        var needUser = m.user && userSel.value === '0';
        hint.textContent = needRes ? 'Wybierz przestrzeń w polu „Zasób” — teraz widać wszystkie.'
                         : (needUser ? 'Wybierz osobę — teraz widać wszystkich rezerwujących.' : '');
        syncUrl();
        calendar.refetchEvents();
    }
    calendar.render();

    document.querySelectorAll('.f-mode').forEach(function(r) { r.addEventListener('change', applyMode); });
    userSel.addEventListener('change', applyMode);
    catSel.addEventListener('change', function() { applyResourceFilter(); applyMode(); });
    resSel.addEventListener('change', applyMode);
    document.querySelectorAll('.f-status-cb').forEach(function(cb) {
        cb.addEventListener('change', function() {
            var label = cb.closest('label');
            label.style.background = cb.checked ? label.dataset.bg : 'transparent';
            calendar.refetchEvents();
        });
    });
    applyResourceFilter();
    applyMode();
})();
</script>

<?php if ($_is_volunteer_only): ?>
<?php include dirname(__DIR__, 2) . '/panel/includes/footer_panel.php'; ?>
<?php else: ?>
<?php include dirname(__DIR__, 2) . '/includes/footer.php'; ?>
<?php endif; ?>
