<?php
/**
 * crm/includes/cv/tab_ti.php — zakładka „Instytucja szkoleniowa” kartoteki kontaktu.
 *
 * Pokazuje się, gdy kontakt jest kursantem (powiązanie z kartoteką k30_clients). Zbiera w jednym
 * miejscu kursantów powiązanych z kontaktem (np. rodzic z dwójką dzieci — każde z własnym loginem),
 * ich konta w panelu kursanta z najczęstszymi czynnościami z Ewidencji Uczestników
 * (crm/api/student_account.php) oraz kursy z frekwencją.
 * Włączany w zakresie crm/contact/view.php; potrzebuje $c360, $id.
 */
if (!isset($contact, $c360)) { http_response_code(400); exit; }
$_ti_manage = is_admin() || (function_exists('can_write') && can_write('karty30'));
$_fmt  = fn(?string $d) => $d ? date(strlen($d) > 10 && substr($d, 11, 5) !== '00:00' ? 'd.m.Y H:i' : 'd.m.Y', strtotime($d)) : '—';
$_accs = [];
foreach ($c360['accounts'] ?? [] as $_a) $_accs[(int)$_a['client_id']][] = $_a;
$_crs = [];
foreach ($c360['courses'] as $_c) $_crs[(int)($_c['client_id'] ?? 0)][] = $_c;
$_ewid = APP_URL . '/karty30/ti/dydaktyk/konta.php';
?>
      <div class="tab-pane fade<?= !empty($_cv_default_ti) ? ' show active' : '' ?>" id="cv-tab-ti" role="tabpanel" aria-labelledby="cv-tab-ti-btn" tabindex="0">

        <div id="ti-msg" class="alert d-none" role="status" aria-live="polite"></div>

        <?php foreach ($c360['clients'] as $_cl): $_cid = (int)$_cl['id']; ?>
        <div class="cv-panel" data-panel-key="ti:kursant-<?= $_cid ?>"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-mortarboard cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Kursant: <?= h((string)$_cl['name']) ?></h2>
            <div class="cv-shead__aside">
              <a href="<?= APP_URL ?>/karty30/clients/view.php?id=<?= $_cid ?>" class="cv-meta" style="text-decoration:none">Kartoteka w TI</a>
            </div>
          </div>

          <div class="row g-3">
            <!-- Konto w panelu kursanta -->
            <div class="col-lg-5">
              <h3 class="h6 small text-uppercase text-body-secondary mb-2">Panel kursanta</h3>
              <?php if (empty($_accs[$_cid])): ?>
                <p class="small mb-2">Brak konta w panelu kursanta.</p>
                <?php if ($_ti_manage): ?>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                  <button type="button" class="btn btn-sm btn-primary" data-sa-op="create" data-client="<?= $_cid ?>">Załóż konto</button>
                  <label class="form-check-label small"><input type="checkbox" class="form-check-input me-1" data-sa-sms checked>wyślij dane SMS-em</label>
                </div>
                <?php endif; ?>
              <?php else: foreach ($_accs[$_cid] as $_a): $_aid = (int)$_a['id']; ?>
                <div class="border rounded p-2 mb-2">
                  <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                    <span class="fw-semibold font-monospace"><?= h((string)$_a['login']) ?></span>
                    <span class="small px-2 rounded" style="background:<?= (int)$_a['is_active'] ? '#EFF7ED;color:#1E6B34' : '#F3F4F6;color:#4B5563' ?>"><?= (int)$_a['is_active'] ? 'aktywne' : 'wyłączone' ?></span>
                    <?php if (!empty($_a['child_access_blocked'])): ?><span class="small px-2 rounded" style="background:#FFFBEB;color:#92400E">wstrzymane przez opiekuna</span><?php endif; ?>
                  </div>
                  <dl class="row small mb-2">
                    <dt class="col-5 fw-normal text-body-secondary">Ostatnie logowanie</dt><dd class="col-7 mb-0"><?= h($_fmt($_a['last_login'] ?? null)) ?></dd>
                    <?php if (!empty($_a['student_no'])): ?><dt class="col-5 fw-normal text-body-secondary">Nr kursanta</dt><dd class="col-7 mb-0 font-monospace"><?= h((string)$_a['student_no']) ?></dd><?php endif; ?>
                    <?php if (!empty($_a['must_change_password'])): ?><dt class="col-5 fw-normal text-body-secondary">Hasło</dt><dd class="col-7 mb-0">do zmiany przy logowaniu</dd><?php endif; ?>
                  </dl>
                  <?php if ($_ti_manage): ?>
                  <label for="ti-mode-<?= $_aid ?>" class="form-label small mb-1">Tryb panelu</label>
                  <select id="ti-mode-<?= $_aid ?>" class="form-select form-select-sm mb-2" data-sa-mode data-account="<?= $_aid ?>">
                    <?php foreach (CRM_STUDENT_MODES as $_mk => $_ml): ?><option value="<?= $_mk ?>"<?= (int)($_a['simple_mode'] ?? 0) === $_mk ? ' selected' : '' ?>><?= h($_ml) ?></option><?php endforeach; ?>
                  </select>
                  <div class="d-flex flex-wrap gap-1">
                    <?php if ((int)$_a['is_active']): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-sa-op="impersonate" data-account="<?= $_aid ?>"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Zaloguj jako kursant</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-sa-op="reset_pass" data-account="<?= $_aid ?>" data-confirm="Ustawić nowe hasło dla <?= h((string)$_a['login']) ?>?">Nowe hasło</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-sa-op="reset_first_login" data-account="<?= $_aid ?>" data-confirm="Następne logowanie kursanta pójdzie kodem SMS. Kontynuować?">Do 1. logowania</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-sa-op="toggle" data-account="<?= $_aid ?>"<?= (int)$_a['is_active'] ? ' data-confirm="Wyłączyć konto? Kursant nie zaloguje się do panelu."' : '' ?>><?= (int)$_a['is_active'] ? 'Wyłącz konto' : 'Włącz konto' ?></button>
                    <a class="btn btn-sm btn-link" href="<?= $_ewid ?>?selected=<?= $_aid ?>">Więcej w Ewidencji</a>
                  </div>
                  <label class="form-check-label small mt-1 d-block"><input type="checkbox" class="form-check-input me-1" data-sa-sms>przy nowym haśle wyślij je SMS-em</label>
                  <?php endif; ?>
                </div>
              <?php endforeach; endif; ?>
            </div>

            <!-- Kursy -->
            <div class="col-lg-7">
              <h3 class="h6 small text-uppercase text-body-secondary mb-2">Kursy</h3>
              <?php if (empty($_crs[$_cid])): ?>
              <p class="small mb-0">Brak zapisów na kursy.</p>
              <?php else: ?>
              <div class="table-responsive"><table class="table table-sm small mb-0">
                <caption class="visually-hidden">Kursy: <?= h((string)$_cl['name']) ?></caption>
                <thead><tr><th scope="col">Kurs</th><th scope="col">Frekwencja</th><th scope="col">Najbliższe</th></tr></thead>
                <tbody><?php foreach ($_crs[$_cid] as $_c): $_pc = $_c['pct']; $_bc = $_pc === null ? '' : ($_pc >= 80 ? '#2E844A' : ($_pc >= 60 ? '#B45309' : '#B42318')); ?>
                  <tr>
                    <td><a href="<?= h($_c['url']) ?>"><?= h($_c['name']) ?></a><div class="text-body-secondary"><?= h($_c['status']) ?> · ostatnie <?= h($_fmt($_c['last'])) ?></div></td>
                    <td style="min-width:8rem"><?php if ($_pc === null): ?>—<?php else: ?>
                      <div class="d-flex align-items-center gap-2"><span class="flex-grow-1 rounded" style="height:.5rem;background:var(--bs-tertiary-bg)"><span class="d-block rounded" style="height:.5rem;width:<?= $_pc ?>%;background:<?= $_bc ?>"></span></span>
                      <span><?= $_pc ?>%<span class="text-body-secondary"> (<?= $_c['present'] ?>/<?= $_c['lessons'] ?>)</span></span></div><?php endif; ?></td>
                    <td><?= h($_fmt($_c['next'])) ?></td>
                  </tr>
                <?php endforeach; ?></tbody>
              </table></div>
              <?php endif; ?>
            </div>
          </div>

          <?php /* Oceny, ostatnie lekcje, oceny końcowe i zaświadczenia — includes/crm_kursant.php, 2026-12-05 */
            require_once dirname(__DIR__, 3) . '/includes/crm_kursant.php';
            $_kg = crm_kursant_grades($_cid); $_kl = crm_kursant_recent_lessons($_cid); $_kf = crm_kursant_final_grades($_cid);
            $_kz = $_cl === ($c360['clients'][0] ?? null) ? crm_kursant_certificates((string)($contact['email'] ?? '')) : [];
            $_dot = fn(string $col, string $txt) => '<span class="d-inline-flex align-items-center gap-1"><span aria-hidden="true" style="width:.6rem;height:.6rem;border-radius:50%;background:' . $col . ';display:inline-block"></span>' . h($txt) . '</span>'; ?>
          <div class="row g-3 mt-1 pt-2 border-top">
            <div class="col-lg-6">
              <h3 class="h6 small text-uppercase text-body-secondary mb-2">Oceny</h3>
              <?php if (!$_kg): ?><p class="small mb-0">Brak ocen.</p>
              <?php else: ?>
              <div class="table-responsive"><table class="table table-sm small mb-0">
                <caption class="visually-hidden">Oceny: <?= h((string)$_cl['name']) ?></caption>
                <thead><tr><th scope="col">Kurs</th><th scope="col">Oceny</th><th scope="col" class="text-center">Średnia</th></tr></thead>
                <tbody><?php foreach ($_kg as $_g): ?>
                  <tr><td><?= h($_g['name']) ?></td>
                    <td><?php foreach ($_g['grades'] as $_gg): ?><span class="d-inline-block me-2" title="<?= h(trim($_gg['category'] . ', waga ' . (float)$_gg['weight'] . ' ' . $_gg['description'])) ?>"><?= h((string)$_gg['value_text']) ?></span><?php endforeach; ?></td>
                    <td class="text-center fw-semibold"><?= $_g['avg'] !== null ? h(number_format($_g['avg'], 2, ',', '')) : '—' ?></td></tr>
                <?php endforeach; ?></tbody>
              </table></div>
              <?php endif; ?>
            </div>
            <div class="col-lg-6">
              <h3 class="h6 small text-uppercase text-body-secondary mb-2">Ostatnie lekcje</h3>
              <?php if (!$_kl): ?><p class="small mb-0">Brak lekcji.</p>
              <?php else: ?>
              <div class="table-responsive"><table class="table table-sm small mb-0">
                <caption class="visually-hidden">Ostatnie lekcje: <?= h((string)$_cl['name']) ?></caption>
                <thead><tr><th scope="col">Data</th><th scope="col">Kurs i temat</th><th scope="col">Obecność</th></tr></thead>
                <tbody><?php foreach ($_kl as $_l): ?>
                  <tr><td class="text-nowrap"><?= h(date('d.m.Y', strtotime((string)$_l['lesson_date']))) ?></td>
                    <td><?= h((string)$_l['course_name']) ?><?php if (trim((string)$_l['topic']) !== ''): ?><div class="text-body-secondary"><?= h((string)$_l['topic']) ?></div><?php endif; ?></td>
                    <td class="text-nowrap"><?= (int)$_l['cancelled'] ? $_dot('#6B7280', 'odwołał(a)') : ((int)$_l['attended'] ? $_dot('#2E844A', 'obecny') : $_dot('#B42318', 'nieobecny')) ?></td></tr>
                <?php endforeach; ?></tbody>
              </table></div>
              <?php endif; ?>
            </div>
            <div class="col-12">
              <h3 class="h6 small text-uppercase text-body-secondary mb-2">Zaświadczenia i protokoły</h3>
              <?php if (!$_kf && !$_kz): ?><p class="small mb-0">Brak ocen końcowych w zatwierdzonych protokołach i brak zaświadczeń.</p>
              <?php else: ?>
              <ul class="list-unstyled small mb-0">
                <?php foreach ($_kf as $_f): ?>
                <li class="py-1 border-bottom"><?= $_dot('#1E6DFF', 'Ocena końcowa: ' . (string)$_f['value']) ?> · <?= h((string)$_f['course_name']) ?><?= $_f['period'] !== '' ? ' (' . h((string)$_f['period']) . ')' : '' ?>
                  <span class="text-body-secondary"> · protokół zatwierdził(a) <?= h((string)$_f['approved_name']) ?><?= $_f['approved_at'] ? ', ' . h($_fmt((string)$_f['approved_at'])) : '' ?></span></li>
                <?php endforeach; ?>
                <?php foreach ($_kz as $_z): ?>
                <li class="py-1 border-bottom"><?= $_dot('#2E844A', 'Zaświadczenie') ?> · <a href="<?= h($_z['url']) ?>" target="_blank" rel="noopener"><?= h((string)$_z['training_title']) ?><span class="visually-hidden"> (PDF, nowa karta)</span></a>
                  <span class="text-body-secondary"> · nr <?= h((string)$_z['cert_number']) ?>, <?= h($_fmt((string)$_z['created_at'])) ?></span></li>
                <?php endforeach; ?>
              </ul>
              <?php endif; ?>
            </div>
          </div>

          <?php /* Dokumenty kursanta (teczka i dokumenty do akceptacji) — modules/ti_student_folder, 2026-12-03 */
            $_sf_list = [];
            foreach ($_accs[$_cid] ?? [] as $_a) {
                try {
                    require_once dirname(__DIR__, 3) . '/modules/ti_student_folder/logic/studentFolder.php';
                    foreach (TiStudentFolder::files((int)$_a['id']) as $_f) $_sf_list[] = ['f', $_f, $_a];
                    foreach (TiStudentFolder::requests((int)$_a['id']) as $_r) $_sf_list[] = ['r', $_r, $_a];
                } catch (\Throwable $e) {}
            }
            $_sf_dl = APP_URL . '/karty30/ti/dydaktyk/dokumentyKursanta.php?file=';
            $_sf_st = ['approved' => ['przyjęty', '#EFF7ED', '#1E6B34'], 'pending' => ['czeka na sprawdzenie', '#FFF4DB', '#7A4B00'], 'rejected' => ['odrzucony', '#FDECEC', '#8A1C1C'],
                       'accepted' => ['zaakceptowany', '#EFF7ED', '#1E6B34'], 'declined' => ['odmowa', '#FDECEC', '#8A1C1C']]; ?>
          <div class="mt-3 pt-2 border-top">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
              <h3 class="h6 small text-uppercase text-body-secondary mb-0 me-auto">Dokumenty kursanta</h3>
              <?php foreach ($_accs[$_cid] ?? [] as $_a): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(APP_URL . '/karty30/ti/dydaktyk/konta.php?selected=' . (int)$_a['id'] . '&ptab=dokumenty') ?>"><i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Teczka w TI<?= count($_accs[$_cid]) > 1 ? ': ' . h((string)$_a['login']) : '' ?></a><?php endforeach; ?>
            </div>
            <?php if (!$_sf_list): ?><p class="small mb-0">Brak dokumentów w teczce kursanta.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-sm small mb-0">
              <caption class="visually-hidden">Dokumenty kursanta: <?= h((string)$_cl['name']) ?></caption>
              <thead><tr><th scope="col">Dokument</th><th scope="col">Rodzaj</th><th scope="col">Dodany</th><th scope="col">Stan</th></tr></thead>
              <tbody><?php foreach ($_sf_list as [$_k, $_d, $_a]): $_s = $_k === 'r' && $_d['status'] === 'pending' ? ['czeka na kursanta', '#FFF4DB', '#7A4B00'] : ($_sf_st[$_d['status']] ?? [$_d['status'], '#F3F4F6', '#374151']); ?>
                <tr>
                  <td><?php if ($_k === 'f'): ?><a href="<?= h($_sf_dl . (int)$_d['id']) ?>" target="_blank" rel="noopener"><?= h((string)$_d['title']) ?><span class="visually-hidden"> (nowa karta)</span></a>
                      <div class="text-body-secondary">dodał(a): <?= h(TiStudentFolder::SOURCES[$_d['source']] ?? '') ?><?= $_d['valid_until'] ? ' · ważny do ' . h($_fmt($_d['valid_until'])) : '' ?></div>
                    <?php else: ?><?= h((string)$_d['title']) ?><?php if (!empty($_d['confirm_file_id'])): ?> · <a href="<?= h($_sf_dl . (int)$_d['confirm_file_id']) ?>" target="_blank" rel="noopener">potwierdzenie PDF<span class="visually-hidden"> (nowa karta)</span></a><?php endif; ?>
                      <div class="text-body-secondary">do akceptacji przez kursanta<?= $_d['due_date'] ? ' · termin ' . h($_fmt($_d['due_date'])) : '' ?></div><?php endif; ?></td>
                  <td><?= $_k === 'f' ? h(TiStudentFolder::CATEGORIES[$_d['category']] ?? '') : 'Akceptacja' ?></td>
                  <td><?= h($_fmt($_d['created_at'])) ?></td>
                  <td><span class="px-2 rounded" style="background:<?= $_s[1] ?>;color:<?= $_s[2] ?>"><?= h($_s[0]) ?></span></td>
                </tr>
              <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
          </div>

          <?php if ($_ti_manage): ?>
          <div class="mt-2 pt-2 border-top d-flex justify-content-end">
            <button type="button" class="btn btn-sm btn-link text-danger p-0" data-sa-op="unlink" data-client="<?= $_cid ?>"
                    data-confirm="Odłączyć kursanta „<?= h((string)$_cl['name']) ?>” od tego kontaktu? Kartoteka w TI zostaje bez zmian.">Odłącz od kontaktu</button>
          </div>
          <?php endif; ?>
        </div></div>
        <?php endforeach; ?>

        <?php if ($_ti_manage): ?>
        <div class="cv-panel" data-panel-key="ti:powiaz"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-link-45deg cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Powiąż innego kursanta</h2>
          </div>
          <p class="small text-body-secondary mb-2">Np. rodzic z kilkorgiem dzieci — każde dziecko ma w TI własną kartotekę i login. Szukaj po nazwisku, e-mailu, telefonie, loginie albo numerze kursanta.</p>
          <label for="ti-q" class="visually-hidden">Szukaj kursanta</label>
          <input type="search" id="ti-q" class="form-control form-control-sm mb-2" placeholder="Szukaj kursanta w TI…" autocomplete="off" style="max-width:28rem">
          <ul class="list-unstyled small mb-0" id="ti-results" aria-live="polite"></ul>
        </div></div>
        <?php endif; ?>
      </div>
<script>
(function () {
  var root = document.getElementById('cv-tab-ti'); if (!root) return;
  var API = <?= json_encode(APP_URL . '/crm/api/student_account.php') ?>, CSRF = <?= json_encode(csrf_token()) ?>, CID = <?= (int)$id ?>;
  var msg = document.getElementById('ti-msg');
  function show(kind, html) { msg.className = 'alert alert-' + kind; msg.innerHTML = html; msg.focus && msg.scrollIntoView({block: 'nearest'}); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function call(data) {
    var fd = new FormData(); fd.append('_csrf', CSRF); fd.append('contact_id', CID);
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(API, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); });
  }
  function reload() { location.hash = 'cv-tab-ti'; location.reload(); }
  root.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-sa-op]'); if (!b) return;
    if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
    var op = b.dataset.saOp, box = b.closest('.border, .cv-panel__body');
    var sms = box && box.querySelector('[data-sa-sms]');
    var d = {op: op};
    if (b.dataset.account) d.account_id = b.dataset.account;
    if (b.dataset.client) d.client_id = b.dataset.client;
    if (sms && sms.checked) d.sms = 1;
    b.disabled = true;
    call(d).then(function (r) {
      if (!r.ok) { show('danger', esc(r.error || 'Nie udało się.')); return; }
      if (op === 'impersonate') { window.open(r.url, '_blank', 'noopener'); show('info', 'Panel kursanta otwarty w nowej karcie.'); return; }
      if (r.password) {
        show('success', esc(r.message || '') + '<br>Login: <strong class="font-monospace">' + esc(r.login) + '</strong> · hasło: <strong class="font-monospace user-select-all">' + esc(r.password) + '</strong>'
          + '<br><span class="small">Hasło widać tylko teraz. <button type="button" class="btn btn-link btn-sm p-0" onclick="location.hash=\'cv-tab-ti\';location.reload()">Odśwież kartę</button></span>');
        return;
      }
      show('success', esc(r.message || 'Zapisano.'));
      setTimeout(reload, 600);
    }).catch(function () { show('danger', 'Błąd połączenia.'); }).finally(function () { b.disabled = false; });
  });
  root.addEventListener('change', function (ev) {
    var s = ev.target.closest('[data-sa-mode]'); if (!s) return;
    call({op: 'set_simple', account_id: s.dataset.account, mode: s.value}).then(function (r) { show(r.ok ? 'success' : 'danger', esc(r.ok ? r.message : r.error)); });
  });
  var q = document.getElementById('ti-q'), res = document.getElementById('ti-results'), t = null;
  if (q) q.addEventListener('input', function () {
    clearTimeout(t);
    t = setTimeout(function () {
      if (q.value.trim().length < 2) { res.innerHTML = ''; return; }
      call({op: 'search', q: q.value.trim()}).then(function (r) {
        if (!r.ok) { res.innerHTML = '<li class="text-danger">' + esc(r.error) + '</li>'; return; }
        if (!r.items.length) { res.innerHTML = '<li class="text-body-secondary">Nic nie znaleziono.</li>'; return; }
        res.innerHTML = r.items.map(function (it) {
          return '<li class="d-flex gap-2 align-items-center py-1 border-bottom"><span class="me-auto"><strong>' + esc(it.name) + '</strong>'
            + (it.logins ? ' · login: <span class="font-monospace">' + esc(it.logins) + '</span>' : ' · bez konta')
            + (it.email ? ' · ' + esc(it.email) : '') + '</span>'
            + (it.linked ? '<span class="text-body-secondary">już powiązany</span>'
                         : '<button type="button" class="btn btn-sm btn-outline-primary" data-sa-op="link" data-client="' + it.id + '">Powiąż</button>') + '</li>';
        }).join('');
      });
    }, 300);
  });
})();
</script>
