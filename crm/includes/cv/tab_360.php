<?php
/**
 * crm/includes/cv/tab_360.php — zakładka „360°” kartoteki kontaktu (includes/crm_360.php).
 * Włączany w zakresie crm/contact/view.php; potrzebuje $c360 (wynik crm_360_for_contact) i $id.
 * Panele (.cv-panel) zwija i ukrywa assets/js/crm-panels.js.
 */
if (!isset($contact, $c360)) { http_response_code(400); exit; }
$_s   = $c360['stats'];
$_p   = $c360['profile'];
$_fmt = fn(?string $d) => $d ? date(strlen($d) > 10 && substr($d, 11, 5) !== '00:00' ? 'd.m.Y H:i' : 'd.m.Y', strtotime($d)) : '—';
$_zl  = fn(float $v) => number_format($v, 2, ',', ' ') . ' zł';
$_months = ['', 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];

$_tiles = array_values(array_filter([
    ['Ostatnia aktywność', $_fmt($_s['last_activity'])],
    ($_s['comms_in'] || $_s['comms_out']) ? ['Wiadomości (12 mies.)', $_s['comms_out'] . ' wysł. / ' . $_s['comms_in'] . ' odebr.'] : null,
    $_s['camp_sent']      ? ['Kampanie mailowe', $_s['camp_opened'] . ' otw. / ' . $_s['camp_sent'] . ($_s['camp_clicked'] ? ', ' . $_s['camp_clicked'] . ' klik.' : '')] : null,
    $_s['courses']        ? ['Kursy', $_s['courses_active'] . ' w toku / ' . $_s['courses']] : null,
    $_s['attendance_pct'] !== null ? ['Frekwencja', $_s['attendance_pct'] . '% (' . $_s['present'] . ' z ' . $_s['lessons'] . ')'] : null,
    $_s['grade_avg'] !== null ? ['Średnia ocen', number_format((float)$_s['grade_avg'], 2, ',', '')] : null,
    $_s['homework']       ? ['Prace domowe', (string)$_s['homework']] : null,
    $_s['consultations']  ? ['Konsultacje', (string)$_s['consultations']] : null,
    $_s['exams']          ? ['Egzaminy', (string)$_s['exams']] : null,
    $_s['certs']          ? ['Zaświadczenia', (string)$_s['certs']] : null,
    $_s['billed'] > 0     ? ['Zajęcia: naliczono / wpłacono', $_zl($_s['billed']) . ' / ' . $_zl($_s['paid'])] : null,
    $_s['events']         ? ['Wydarzenia', (string)$_s['events']] : null,
    $_s['volunteer']      ? ['Wolontariat (zgłoszenia)', (string)$_s['volunteer']] : null,
    $_s['contracts']      ? ['Umowy', (string)$_s['contracts']] : null,
    $_s['cases_open']     ? ['Otwarte sprawy', (string)$_s['cases_open']] : null,
    $_s['tasks_open']     ? ['Zadania otwarte', $_s['tasks_open'] . ($_s['tasks_late'] ? ' (' . $_s['tasks_late'] . ' po terminie)' : '')] : null,
    $_s['donations_sum'] > 0 ? ['Wpłaty (ostatnie 20)', $_zl($_s['donations_sum']) . (!empty($_s['donor_segment']) ? ' · ' . $_s['donor_segment'] : '')] : null,
]));
$_alert_cls = ['danger' => ['#B42318', '#FEF2F2', 'bi-exclamation-octagon'], 'warn' => ['#92400E', '#FFFBEB', 'bi-exclamation-triangle'], 'info' => ['#1D4ED8', '#EFF6FF', 'bi-info-circle']];
$_score = (int)$_s['score'];
$_scol  = $_score >= 70 ? '#2E844A' : ($_score >= 40 ? '#B45309' : '#5E6470');
$_years = array_values(array_unique(array_map(fn($t) => substr($t['date'], 0, 4), $c360['timeline'])));
$_chips = function (array $items) { return implode(' ', array_map(fn($x) => '<span class="d-inline-block px-2 rounded small" style="background:var(--bs-tertiary-bg)">' . h((string)$x) . '</span>', $items)); };
?>
      <div class="tab-pane fade" id="cv-tab-360" role="tabpanel" aria-labelledby="cv-tab-360-btn" tabindex="0">

        <!-- Podsumowanie: zaangażowanie, alerty, liczniki -->
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-bullseye cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Kartoteka 360°</h2>
          </div>
          <div class="d-flex flex-wrap gap-3 align-items-center mb-3">
            <div class="d-flex align-items-center gap-2">
              <div role="img" aria-label="Zaangażowanie: <?= $_score ?> na 100, <?= h($_s['score_label']) ?>"
                   style="width:3.6rem;height:3.6rem;border-radius:50%;background:conic-gradient(<?= $_scol ?> <?= $_score * 3.6 ?>deg, var(--bs-tertiary-bg) 0);display:grid;place-items:center">
                <span style="width:2.8rem;height:2.8rem;border-radius:50%;background:var(--bs-body-bg);display:grid;place-items:center;font-weight:700"><?= $_score ?></span>
              </div>
              <div><div class="fw-semibold">Zaangażowanie: <?= h($_s['score_label']) ?></div>
                <div class="cv-meta">aktywność z 12 miesięcy, świeżość i różnorodność kontaktu</div></div>
            </div>
            <?php if ($_p['age'] !== null): ?><div><div class="cv-meta">Wiek</div><div class="fw-semibold"><?= (int)$_p['age'] ?> lat</div></div><?php endif; ?>
            <?php if ($_p['household']): ?>
            <div><div class="cv-meta">Gospodarstwo</div>
              <a class="fw-semibold" href="<?= APP_URL ?>/crm/households.php?id=<?= (int)$_p['household']['id'] ?>"><?= h((string)$_p['household']['name']) ?></a></div>
            <?php endif; ?>
          </div>

          <?php if ($c360['alerts']): ?>
          <h3 class="h6 small text-uppercase text-body-secondary">Na co zwrócić uwagę</h3>
          <ul class="list-unstyled mb-3">
            <?php foreach ($c360['alerts'] as [$_lv, $_msg]): [$_fc, $_bg, $_ic] = $_alert_cls[$_lv] ?? $_alert_cls['info']; ?>
            <li class="d-flex gap-2 align-items-start px-2 py-1 mb-1 rounded small" style="background:<?= $_bg ?>;color:<?= $_fc ?>">
              <i class="bi <?= $_ic ?> mt-1" aria-hidden="true"></i><span><?= h($_msg) ?></span>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>

          <dl class="row row-cols-2 row-cols-md-3 row-cols-xl-4 g-2 mb-0">
            <?php foreach ($_tiles as [$_l, $_v]): ?>
            <div class="col"><div class="p-2 rounded h-100" style="background:var(--bs-tertiary-bg)">
              <dt class="cv-meta fw-normal"><?= h($_l) ?></dt>
              <dd class="mb-0 fw-semibold"><?= h($_v) ?></dd>
            </div></div>
            <?php endforeach; ?>
          </dl>
          <?php if (!$c360['can_view']): ?>
          <p class="cv-meta mt-2 mb-0">Kursy, obecności i konsultacje widzą osoby z dostępem do Dydaktyki / Kart 30.</p>
          <?php elseif (!$c360['clients']): ?>
          <p class="cv-meta mt-2 mb-0">Kontakt nie jest powiązany z kartoteką uczestnika (Dydaktyka). Powiązanie potwierdzisz w zakładce „Dane i powiązania” → Beneficjent działań.</p>
          <?php endif; ?>
        </div></div>

        <!-- Profil: przynależność, relacje, zgody -->
        <?php if ($_p['groups'] || $_p['tags'] || $_p['categories'] || $_p['services'] || $_p['relations'] || $_p['consents'] || $_p['household']): ?>
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-person-vcard cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Profil i powiązania</h2>
          </div>
          <dl class="row mb-0 small">
            <?php if ($_p['categories']): ?><dt class="col-sm-3 fw-normal text-body-secondary">Kategorie</dt><dd class="col-sm-9"><?= $_chips($_p['categories']) ?></dd><?php endif; ?>
            <?php if ($_p['groups']): ?><dt class="col-sm-3 fw-normal text-body-secondary">Grupy</dt><dd class="col-sm-9"><?= $_chips($_p['groups']) ?></dd><?php endif; ?>
            <?php if ($_p['tags']): ?><dt class="col-sm-3 fw-normal text-body-secondary">Tagi</dt><dd class="col-sm-9"><?= $_chips($_p['tags']) ?></dd><?php endif; ?>
            <?php if ($_p['services']): ?><dt class="col-sm-3 fw-normal text-body-secondary">Usługi</dt><dd class="col-sm-9"><?= $_chips($_p['services']) ?></dd><?php endif; ?>
            <?php if ($_p['household']): ?>
            <dt class="col-sm-3 fw-normal text-body-secondary">Domownicy</dt>
            <dd class="col-sm-9"><?php if (!$_p['household']['members']): ?>—<?php endif; ?>
              <?php foreach ($_p['household']['members'] as $_i => $_m): ?><?= $_i ? ', ' : '' ?><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$_m['id'] ?>"><?= h((string)$_m['imie_nazwisko']) ?></a><?php endforeach; ?></dd>
            <?php endif; ?>
            <?php if ($_p['relations']): ?>
            <dt class="col-sm-3 fw-normal text-body-secondary">Relacje</dt>
            <dd class="col-sm-9"><?php foreach ($_p['relations'] as $_i => $_r): ?><?= $_i ? ', ' : '' ?><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$_r['id'] ?>"><?= h((string)$_r['imie_nazwisko']) ?></a> <span class="text-body-secondary">(<?= h((string)$_r['relation_type']) ?>)</span><?php endforeach; ?></dd>
            <?php endif; ?>
            <?php if ($_p['consents']): ?>
            <dt class="col-sm-3 fw-normal text-body-secondary">Zgody</dt>
            <dd class="col-sm-9 mb-0"><?php foreach ($_p['consents'] as $_c): ?>
              <div><i class="bi <?= $_c['granted'] ? 'bi-check-circle text-success' : 'bi-x-circle text-danger' ?>" aria-hidden="true"></i>
                <?= h($_c['name']) ?> — <?= $_c['granted'] ? 'udzielona' : 'wycofana' ?> <?= h($_fmt($_c['at'])) ?></div>
            <?php endforeach; ?></dd>
            <?php endif; ?>
          </dl>
        </div></div>
        <?php endif; ?>

        <?php if ($c360['courses'] || $c360['account']): ?>
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-mortarboard cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Kursy i panel kursanta</h2>
          </div>
          <?php if ($c360['account']): $_a = $c360['account']; ?>
          <p class="small mb-2">
            Konto w panelu kursanta: <strong><?= h((string)$_a['login']) ?></strong>
            — <?= (int)$_a['is_active'] ? 'aktywne' : 'wyłączone' ?>,
            ostatnie logowanie: <?= h($_fmt($_a['last_login'] ?? null)) ?>.
            <a href="<?= APP_URL ?>/karty30/clients/view.php?id=<?= (int)$_a['client_id'] ?>">Kartoteka uczestnika</a>
          </p>
          <?php endif; ?>
          <?php if ($c360['courses']): ?>
          <div class="table-responsive"><table class="table table-sm small mb-0">
            <caption class="visually-hidden">Kursy uczestnika</caption>
            <thead><tr><th scope="col">Kurs</th><th scope="col">Status</th><th scope="col">Frekwencja</th><th scope="col">Ostatnie</th><th scope="col">Najbliższe</th></tr></thead>
            <tbody><?php foreach ($c360['courses'] as $_c): $_pc = $_c['pct']; $_bc = $_pc === null ? '' : ($_pc >= 80 ? '#2E844A' : ($_pc >= 60 ? '#B45309' : '#B42318')); ?>
              <tr>
                <td><a href="<?= h($_c['url']) ?>"><?= h($_c['name']) ?></a></td>
                <td><?= h($_c['status'] ?: ($_c['active'] ? 'w toku' : 'zakończony')) ?></td>
                <td style="min-width:9rem"><?php if ($_pc === null): ?>—<?php else: ?>
                  <div class="d-flex align-items-center gap-2"><span class="flex-grow-1 rounded" style="height:.5rem;background:var(--bs-tertiary-bg)"><span class="d-block rounded" style="height:.5rem;width:<?= $_pc ?>%;background:<?= $_bc ?>"></span></span>
                  <span><?= $_pc ?>% <span class="text-body-secondary">(<?= $_c['present'] ?>/<?= $_c['lessons'] ?>)</span></span></div><?php endif; ?></td>
                <td><?= h($_fmt($_c['last'])) ?></td>
                <td><?= h($_fmt($_c['next'])) ?></td>
              </tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div></div>
        <?php endif; ?>

        <!-- Oś czasu -->
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-clock-history cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Oś czasu</h2>
            <div class="cv-shead__aside"><span class="cv-meta" id="c360_count" aria-live="polite"></span></div>
          </div>
          <?php if (!$c360['timeline']): ?>
          <p class="cv-meta mb-0">Brak zdarzeń.</p>
          <?php else: ?>
          <div class="d-flex flex-wrap gap-2 mb-2" role="search" aria-label="Filtry osi czasu">
            <label for="c360_f" class="visually-hidden">Rodzaj zdarzenia</label>
            <select id="c360_f" class="form-select form-select-sm w-auto">
              <option value="">Wszystkie rodzaje</option>
              <?php foreach (array_unique(array_column($c360['timeline'], 'kind')) as $_k): ?>
              <option value="<?= h($_k) ?>"><?= h(CRM_360_KINDS[$_k][0] ?? $_k) ?></option>
              <?php endforeach; ?>
            </select>
            <label for="c360_y" class="visually-hidden">Rok</label>
            <select id="c360_y" class="form-select form-select-sm w-auto">
              <option value="">Każdy rok</option>
              <?php foreach ($_years as $_y): ?><option value="<?= h($_y) ?>"><?= h($_y) ?></option><?php endforeach; ?>
            </select>
            <label for="c360_q" class="visually-hidden">Szukaj w osi czasu</label>
            <input type="search" id="c360_q" class="form-control form-control-sm w-auto" placeholder="Szukaj…">
          </div>
          <?php
            $_future = array_reverse(array_values(array_filter($c360['timeline'], fn($t) => $t['future'])));
            $_past   = array_values(array_filter($c360['timeline'], fn($t) => !$t['future']));
          ?>
          <?php if ($_future): ?>
          <h3 class="h6 small text-uppercase text-body-secondary mt-2">Zaplanowane</h3>
          <ol class="list-unstyled mb-2 c360-list" style="font-size:.86rem">
            <?php foreach ($_future as $_t): include __DIR__ . '/tab_360_item.php'; endforeach; ?>
          </ol>
          <?php endif; ?>
          <ol class="list-unstyled mb-0 c360-list" id="c360_past" style="font-size:.86rem">
            <?php $_curM = ''; foreach ($_past as $_t):
              $_m = substr($_t['date'], 0, 7);
              if ($_m !== $_curM): $_curM = $_m; ?>
            <li class="c360-month h6 small text-uppercase text-body-secondary mt-3 mb-1" data-month="<?= h($_m) ?>"><?= h($_months[(int)substr($_m, 5, 2)] . ' ' . substr($_m, 0, 4)) ?></li>
            <?php endif; include __DIR__ . '/tab_360_item.php'; endforeach; ?>
          </ol>
          <button type="button" class="btn btn-sm btn-link px-0 mt-2" id="c360_more" hidden>Pokaż więcej</button>
          <?php endif; ?>
        </div></div>
      </div>
<script>
(function () {
  var f = document.getElementById('c360_f'); if (!f) return;
  var y = document.getElementById('c360_y'), q = document.getElementById('c360_q');
  var more = document.getElementById('c360_more'), cnt = document.getElementById('c360_count');
  var PAGE = 30, limit = PAGE;
  function apply() {
    var shown = 0, matched = 0, needle = (q.value || '').trim().toLowerCase();
    document.querySelectorAll('#cv-tab-360 .c360-list li.c360-item').forEach(function (li) {
      var ok = (!f.value || li.dataset.kind === f.value) && (!y.value || li.dataset.date.indexOf(y.value) === 0)
            && (!needle || li.textContent.toLowerCase().indexOf(needle) !== -1);
      var past = li.closest('#c360_past');
      if (ok) matched++;
      var vis = ok && (!past || shown < limit);
      if (ok && past) shown++;
      li.hidden = !vis;
    });
    document.querySelectorAll('#c360_past li.c360-month').forEach(function (h) {
      var n = h.nextElementSibling, any = false;
      while (n && !n.classList.contains('c360-month')) { if (!n.hidden) { any = true; break; } n = n.nextElementSibling; }
      h.hidden = !any;
    });
    var pastMatched = Array.prototype.filter.call(document.querySelectorAll('#c360_past li.c360-item'), function (li) {
      return (!f.value || li.dataset.kind === f.value) && (!y.value || li.dataset.date.indexOf(y.value) === 0) && (!needle || li.textContent.toLowerCase().indexOf(needle) !== -1);
    }).length;
    more.hidden = pastMatched <= limit;
    more.textContent = 'Pokaż więcej (' + (pastMatched - limit) + ')';
    cnt.textContent = matched + ' zdarzeń';
  }
  [f, y].forEach(function (el) { el.addEventListener('change', function () { limit = PAGE; apply(); }); });
  q.addEventListener('input', function () { limit = PAGE; apply(); });
  more.addEventListener('click', function () { limit += PAGE; apply(); });
  apply();
})();
</script>
