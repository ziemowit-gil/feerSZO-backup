<?php
/**
 * crm/includes/cv/tab_360.php — zakładka „360°” kartoteki kontaktu (includes/crm_360.php).
 * Włączany w zakresie crm/contact/view.php; potrzebuje $c360 (wynik crm_360_for_contact) i $id.
 */
if (!isset($contact, $c360)) { http_response_code(400); exit; }
$_s   = $c360['stats'];
$_fmt = fn(?string $d) => $d ? date(strlen($d) > 10 && substr($d, 11, 5) !== '00:00' ? 'd.m.Y H:i' : 'd.m.Y', strtotime($d)) : '—';
$_tiles = array_values(array_filter([
    $_s['courses']        ? ['Kursy', $_s['courses_active'] . ' w toku / ' . $_s['courses']] : null,
    $_s['attendance_pct'] !== null ? ['Frekwencja', $_s['attendance_pct'] . '% (' . $_s['present'] . ' z ' . $_s['lessons'] . ')'] : null,
    $_s['consultations']  ? ['Konsultacje', (string)$_s['consultations']] : null,
    $_s['events']         ? ['Wydarzenia', (string)$_s['events']] : null,
    $_s['certs']          ? ['Zaświadczenia', (string)$_s['certs']] : null,
    $_s['grade_avg'] !== null ? ['Średnia ocen', number_format((float)$_s['grade_avg'], 2, ',', '')] : null,
    $_s['cases_open']     ? ['Otwarte sprawy', (string)$_s['cases_open']] : null,
    $_s['donations_sum'] > 0 ? ['Wpłaty', number_format($_s['donations_sum'], 2, ',', ' ') . ' zł'] : null,
    ['Ostatnia aktywność', $_fmt($_s['last_activity'])],
]));
$_future = array_values(array_filter($c360['timeline'], fn($t) => $t['future']));
$_past   = array_values(array_filter($c360['timeline'], fn($t) => !$t['future']));
?>
      <div class="tab-pane fade" id="cv-tab-360" role="tabpanel" aria-labelledby="cv-tab-360-btn" tabindex="0">

        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-bullseye cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Kartoteka 360°</h2>
          </div>
          <dl class="row row-cols-2 row-cols-md-3 row-cols-xl-5 g-2 mb-0">
            <?php foreach ($_tiles as [$_l, $_v]): ?>
            <div class="col"><div class="p-2 rounded" style="background:var(--bs-tertiary-bg)">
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
            <thead><tr><th scope="col">Kurs</th><th scope="col">Status</th><th scope="col" class="text-end">Frekwencja</th><th scope="col">Ostatnie</th><th scope="col">Najbliższe</th></tr></thead>
            <tbody><?php foreach ($c360['courses'] as $_c): ?>
              <tr>
                <td><a href="<?= h($_c['url']) ?>"><?= h($_c['name']) ?></a></td>
                <td><?= h($_c['status'] ?: ($_c['active'] ? 'w toku' : 'zakończony')) ?></td>
                <td class="text-end"><?= $_c['pct'] === null ? '—' : $_c['pct'] . '% <span class="text-body-secondary">(' . $_c['present'] . '/' . $_c['lessons'] . ')</span>' ?></td>
                <td><?= h($_fmt($_c['last'])) ?></td>
                <td><?= h($_fmt($_c['next'])) ?></td>
              </tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div></div>
        <?php endif; ?>

        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-clock-history cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Oś czasu</h2>
            <div class="cv-shead__aside">
              <label for="c360_f" class="visually-hidden">Pokaż</label>
              <select id="c360_f" class="form-select form-select-sm w-auto">
                <option value="">Wszystko</option>
                <?php foreach (array_unique(array_column($c360['timeline'], 'kind')) as $_k): ?>
                <option value="<?= h($_k) ?>"><?= h(CRM_360_KINDS[$_k][0] ?? $_k) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <?php if (!$c360['timeline']): ?>
          <p class="cv-meta mb-0">Brak zdarzeń.</p>
          <?php else: ?>
          <?php foreach (['Zaplanowane' => array_reverse($_future), 'Historia' => $_past] as $_head => $_items): if (!$_items) continue; ?>
          <h3 class="h6 small text-uppercase text-body-secondary mt-2"><?= $_head ?></h3>
          <ol class="list-unstyled mb-2 c360-list" style="font-size:.86rem">
            <?php foreach (array_slice($_items, 0, 80) as $_t): [$_kl, $_ki] = CRM_360_KINDS[$_t['kind']] ?? [$_t['kind'], 'bi-dot']; ?>
            <li class="d-flex gap-2 py-1 border-bottom" data-kind="<?= h($_t['kind']) ?>">
              <span class="text-body-secondary flex-shrink-0" style="width:7.5rem"><?= h($_fmt($_t['date'])) ?></span>
              <i class="bi <?= h($_ki) ?> mt-1" aria-hidden="true"></i>
              <div class="flex-grow-1 overflow-hidden">
                <span class="visually-hidden"><?= h($_kl) ?>: </span>
                <?php if ($_t['url']): ?><a href="<?= h($_t['url']) ?>"><?= h($_t['title']) ?></a><?php else: ?><?= h($_t['title']) ?><?php endif; ?>
                <?php if ($_t['detail'] !== ''): ?><span class="cv-meta"> · <?= h($_t['detail']) ?></span><?php endif; ?>
              </div>
            </li>
            <?php endforeach; ?>
          </ol>
          <?php endforeach; ?>
          <?php endif; ?>
        </div></div>
      </div>
<script>
(function () {
  var f = document.getElementById('c360_f'); if (!f) return;
  f.addEventListener('change', function () {
    document.querySelectorAll('#cv-tab-360 .c360-list li').forEach(function (li) {
      li.hidden = f.value !== '' && li.dataset.kind !== f.value;
    });
  });
})();
</script>
