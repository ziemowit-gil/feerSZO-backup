<?php
/**
 * Poczekalnia importu faktur: pobranie z KSeF, PDF-y z OCR, wynik kontroli duplikatów, import zaznaczonych.
 * @var array $rows    edokImportPending()
 * @var bool  $ksefOn
 * @var bool  $ocrOn
 * @var array $recent  dokumenty zaimportowane przez użytkownika w ostatnich 2 dniach
 */
$kierLabel = ['przychod' => 'Sprzedaż', 'wydatek' => 'Zakup'];
$srcLabel = ['ksef' => 'KSeF', 'pdf' => 'PDF (OCR)'];
$fmtDate = fn($d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$d, $m) ? "{$m[3]}.{$m[2]}.{$m[1]}" : (string)$d;
?>
<div class="d-flex align-items-center flex-wrap mb-3 gap-2">
  <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do listy EODoK"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
  <h1 class="h4 mb-0"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Dodaj dokumenty</h1>
  <a href="<?= APP_URL ?>/uslugi-it/uslugi/eodok/import-faktur" class="btn btn-sm btn-outline-secondary ms-auto" target="_blank" rel="noopener"><i class="bi bi-question-circle" aria-hidden="true"></i> Instrukcja<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
  <a href="<?= h(route('edokImport.dups')) ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-files" aria-hidden="true"></i> Duplikaty już w EODoK</a>
</div>

<?= flash_html() ?>

<p class="text-muted small mb-3">Faktury trafiają najpierw tutaj i system sprawdza, czy nie ma ich już w EODoK. Faktury z KSeF pobierają się też same co 3 godziny, a załączniki z <a href="<?= APP_URL ?>/edok/mailbox.php">skrzynki faktur</a> trafiają do <a href="<?= APP_URL ?>/edok/queue.php">kolejki do opisu</a>.</p>

<?php if ($recent): ?>
<div class="alert alert-info d-flex flex-wrap align-items-center gap-2 py-2">
  <span>Ostatnio zaimportowane przez Ciebie: <strong><?= count($recent) ?></strong> dok.</span>
  <form method="post" action="<?= h(route('edokImport.seqStart')) ?>" class="ms-auto">
    <?= Router::csrfField() ?><input type="hidden" name="label" value="Ostatni import">
    <?php foreach ($recent as $d): ?><input type="hidden" name="ids[]" value="<?= (int)$d['doc_id'] ?>"><?php endforeach; ?>
    <button class="btn btn-sm btn-primary"><i class="bi bi-play-fill" aria-hidden="true"></i> Opisz je po kolei</button>
  </form>
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
  <div class="col-lg-6">
    <section class="card shadow-sm h-100" aria-labelledby="ksefHd">
      <div class="card-header py-2"><h2 class="h6 mb-0" id="ksefHd"><i class="bi bi-cloud-download" aria-hidden="true"></i> Pobierz z KSeF</h2></div>
      <div class="card-body">
        <?php if (!$ksefOn): ?>
        <p class="small mb-0">Integracja KSeF jest wyłączona. Włącz ją w <a href="<?= APP_URL ?>/admin/kdok_ksef_settings.php">ustawieniach KSeF</a>.</p>
        <?php else: ?>
        <form method="post" action="<?= h(route('edokImport.ksef')) ?>" class="row g-2 align-items-end" id="ksefForm" onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='Pobieram…';">
          <?= Router::csrfField() ?>
          <div class="col-sm-4">
            <label class="form-label small mb-1" for="ki_kier">Faktury</label>
            <select id="ki_kier" name="kierunek" class="form-select form-select-sm">
              <option value="przychod" selected>sprzedaży</option>
              <option value="wydatek">zakupowe</option>
            </select>
          </div>
          <div class="col-sm-3"><label class="form-label small mb-1" for="ki_from">Od</label><input type="date" id="ki_from" name="from" class="form-control form-control-sm" value="<?= date('Y-m-01') ?>" required></div>
          <div class="col-sm-3"><label class="form-label small mb-1" for="ki_to">Do</label><input type="date" id="ki_to" name="to" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
          <div class="col-sm-2"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-search" aria-hidden="true"></i> Sprawdź</button></div>
        </form>
        <p class="form-text small mb-0 mt-2">Faktury, których numer KSeF już jest w EODoK, nie są pobierane drugi raz.</p>
        <?php $ksefLast = (string)org_setting('edok_ksef_auto_last'); if ($ksefLast !== ''): [$kt, $kb] = array_pad(explode("\n", $ksefLast, 2), 2, ''); ?>
        <details class="small mt-2"><summary>Ostatnie automatyczne pobranie z KSeF: <?= h($kt) ?></summary><pre class="small mb-0" style="white-space:pre-wrap"><?= h($kb) ?></pre></details>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>
  </div>
  <div class="col-lg-6">
    <section class="card shadow-sm h-100" aria-labelledby="pdfHd">
      <div class="card-header py-2"><h2 class="h6 mb-0" id="pdfHd"><i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i> Pliki: PDF, zdjęcia, XML</h2></div>
      <div class="card-body">
        <?php if (!$ocrOn): ?>
        <p class="small mb-0">Brak klucza Anthropic API (Admin → Ustawienia AI), więc odczyt PDF jest niedostępny.</p>
        <?php else: ?>
        <form id="pdfForm" class="row g-2 align-items-end">
          <div class="col-sm-6">
            <label class="form-label small mb-1" for="pi_files">Pliki (PDF, JPG, PNG, XML)</label>
            <input type="file" id="pi_files" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.xml" multiple required aria-describedby="pi_help">
          </div>
          <div class="col-sm-4">
            <label class="form-label small mb-1" for="pi_kier">To są faktury</label>
            <select id="pi_kier" class="form-select form-select-sm">
              <option value="auto" selected>rozpoznaj po NIP</option>
              <option value="przychod">sprzedaży</option>
              <option value="wydatek">zakupowe</option>
            </select>
          </div>
          <div class="col-sm-2"><button class="btn btn-sm btn-primary w-100" id="pi_btn"><i class="bi bi-magic" aria-hidden="true"></i> Odczytaj</button></div>
          <div class="col-12"><div class="form-check mb-0">
            <input type="checkbox" class="form-check-input" id="pi_split" checked>
            <label class="form-check-label small" for="pi_split">Jedna strona = jedna faktura (wielostronicowy PDF dzielony na strony)</label>
          </div></div>
        </form>
        <p class="form-text small mb-0 mt-2" id="pi_help">PDF i zdjęcia czyta Claude (kilkanaście sekund na plik), XML system odczytuje sam. Zakupy i sprzedaż stają się dokumentami do opisania.</p>
        <?php endif; ?>
      </div>
    </section>
  </div>
</div>

<section class="card shadow-sm" aria-labelledby="stHd">
  <div class="card-header py-2 d-flex align-items-center gap-2">
    <h2 class="h6 mb-0" id="stHd">Do sprawdzenia i importu</h2>
    <span class="badge bg-secondary"><?= count($rows) ?></span>
  </div>
  <?php if (!$rows): ?>
  <p class="text-muted small m-3">Poczekalnia jest pusta. Pobierz faktury z KSeF albo dodaj pliki PDF.</p>
  <?php else: ?>
  <form method="post" action="<?= h(route('edokImport.commit')) ?>" id="stForm">
    <?= Router::csrfField() ?>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0 small">
        <caption class="visually-hidden">Faktury czekające na import, z wynikiem kontroli duplikatów</caption>
        <thead class="table-light">
          <tr>
            <th scope="col"><input type="checkbox" class="form-check-input" id="stAll" aria-label="Zaznacz wszystkie bez duplikatów"></th>
            <th scope="col">Źródło</th><th scope="col">Rodzaj</th><th scope="col">Nr faktury</th><th scope="col">Kontrahent</th>
            <th scope="col">Wystawiona</th><th scope="col" class="text-end">Brutto</th><th scope="col">Kontrola</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
            $d = $r['data'];
            $pewny = array_filter($r['dups'], fn($x) => $x['level'] === 'pewny');
            $waiting = $r['status'] === 'ocr';
            $blocked = $r['status'] === 'blad' || $waiting;
            $ask = !$blocked && !$r['dups'] && !$r['batch_dup'] && !empty($r['dups_info']);   // pasuje do wycofanego: zapytaj
            $clean = !$blocked && !$r['dups'] && !$r['batch_dup'] && !$ask;
            $cbId = 'st_' . (int)$r['id'];
        ?>
          <tr class="<?= $blocked ? 'table-secondary' : ($pewny ? 'table-danger' : ($r['dups'] || $r['batch_dup'] ? 'table-warning' : '')) ?>"<?= $waiting ? ' data-ocr-id="' . (int)$r['id'] . '"' : '' ?>>
            <td><input type="checkbox" class="form-check-input st-sel" name="ids[]" value="<?= (int)$r['id'] ?>" id="<?= $cbId ?>"
                       data-clean="<?= $clean ? 1 : 0 ?>" <?= $clean ? 'checked' : '' ?>
                       aria-label="Importuj <?= h(($d['nr_faktury'] ?? '') ?: $r['orig_name']) ?>"></td>
            <td><?= h($srcLabel[$r['source']] ?? $r['source']) ?><?php if ($r['source'] === 'pdf'): ?><br><span class="text-muted text-break"><?= h($r['orig_name']) ?></span><?php endif; ?></td>
            <td><?= h($kierLabel[$r['kierunek']] ?? $r['kierunek']) ?><?= ($d['typ_dokumentu'] ?? '') === 'faktura_korygujaca' ? '<br><span class="text-muted">korekta</span>' : '' ?></td>
            <td class="font-monospace"><label for="<?= $cbId ?>" class="mb-0"><?= h($d['nr_faktury'] ?? '') ?: '<span class="text-muted">—</span>' ?></label></td>
            <td><?= h($d['kontrahent_nazwa'] ?? '') ?><?php if (!empty($d['kontrahent_nip'])): ?><br><span class="text-muted">NIP <?= h($d['kontrahent_nip']) ?></span><?php endif; ?></td>
            <td class="text-nowrap"><?= h($fmtDate($d['data_wystawienia'] ?? '')) ?></td>
            <td class="text-end font-monospace text-nowrap"><?= h($d['kwota_brutto'] ?? '') ?> <?= h($d['waluta'] ?? '') ?></td>
            <td>
              <?php if ($waiting): ?>
                <span class="badge bg-info text-dark ocr-state">Czeka na odczyt</span>
              <?php elseif ($blocked): ?>
                <span class="badge bg-secondary">Błąd odczytu</span> <?= h($r['error']) ?>
              <?php elseif ($clean): ?>
                <span class="badge bg-success">Nowa</span>
              <?php endif; ?>
              <?php foreach ($r['dups'] as $x): ?>
                <div><span class="badge <?= $x['level'] === 'pewny' ? 'bg-danger' : 'bg-warning text-dark' ?>"><?= $x['level'] === 'pewny' ? 'Duplikat' : 'Możliwy duplikat' ?></span>
                  <a href="<?= APP_URL ?>/edok/view.php?id=<?= $x['id'] ?>" target="_blank" rel="noopener"><?= h($x['number']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
                  <span class="text-muted">: <?= h($x['reason']) ?></span></div>
              <?php endforeach; ?>
              <?php foreach ($r['dups_info'] ?? [] as $x): ?>
                <div><span class="badge bg-secondary"><?= $x['status'] === 'odrzucony' ? 'Wcześniej odrzucony' : 'Wcześniej wycofany' ?></span>
                  <a href="<?= APP_URL ?>/edok/view.php?id=<?= $x['id'] ?>" target="_blank" rel="noopener"><?= h($x['number']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
                  <span class="text-muted">: <?= h($x['reason']) ?></span></div>
              <?php endforeach; ?>
              <?php if ($ask): $w = $r['dups_info'][0]; ?>
                <label class="form-label small fw-semibold mb-0 mt-1" for="dec_<?= (int)$r['id'] ?>">Co zrobić?</label>
                <select name="decyzja[<?= (int)$r['id'] ?>]" id="dec_<?= (int)$r['id'] ?>" class="form-select form-select-sm st-dec" style="max-width:22rem">
                  <option value="">— wybierz —</option>
                  <option value="nowy">Zaimportuj jako nowy dokument</option>
                  <?php if ($w['status'] === 'wycofany'): ?><option value="przywroc:<?= (int)$w['id'] ?>">Przywróć <?= h($w['number']) ?> do obiegu (bez nowego)</option><?php endif; ?>
                  <option value="pomin">Pomiń (usuń z poczekalni)</option>
                </select>
              <?php endif; ?>
              <?php if ($r['batch_dup']): ?><div><span class="badge bg-warning text-dark">Powtórzona</span> <span class="text-muted">ta sama faktura jest wyżej na tej liście</span></div><?php endif; ?>
              <?php foreach ($r['warnings'] as $w): ?><div class="text-warning-emphasis"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= h($w) ?></div><?php endforeach; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2 align-items-center">
      <button class="btn btn-primary btn-sm" name="seq" value="1"><i class="bi bi-play-fill" aria-hidden="true"></i> Importuj zaznaczone i opisuj po kolei</button>
      <button class="btn btn-outline-primary btn-sm"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Tylko importuj</button>
      <?php $powt = array_filter($rows, fn($r) => $r['batch_dup'] && $r['status'] === 'nowy'); if ($powt): ?>
      <button class="btn btn-outline-warning btn-sm ms-auto" formaction="<?= h(route('edokImport.discardRepeated')) ?>" formnovalidate
              onclick="return confirm('Usunąć z poczekalni <?= count($powt) ?> powtórzonych pozycji (ta sama faktura jest wyżej na liście)?');"><i class="bi bi-files" aria-hidden="true"></i> Usuń powtórzone (<?= count($powt) ?>)</button>
      <?php endif; ?>
      <button class="btn btn-outline-danger btn-sm<?= !empty($powt) ? '' : ' ms-auto' ?>" formaction="<?= h(route('edokImport.discard')) ?>"
              onclick="return confirm('Usunąć zaznaczone z poczekalni? Nie trafią do EODoK.');"><i class="bi bi-trash" aria-hidden="true"></i> Usuń zaznaczone z poczekalni</button>
    </div>
  </form>
  <?php endif; ?>
</section>

<div class="modal fade" id="ocrModal" tabindex="-1" aria-labelledby="ocrModalT" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
 <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="ocrModalT">Odczyt plików</h5></div>
  <div class="modal-body">
    <div class="progress mb-2" style="height:1.4rem"><div class="progress-bar" id="ocrModalBar" role="progressbar" aria-label="Postęp odczytu" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width:0%">0%</div></div>
    <p class="small mb-2" id="ocrModalCount" aria-live="polite"></p>
    <ol id="pi_progress" class="small mb-0 ps-3"></ol>
  </div>
  <div class="modal-footer"><span id="ocrModalSum" class="me-auto small" role="status"></span><button type="button" class="btn btn-primary" id="ocrModalClose" disabled>Trwa odczyt…</button></div>
 </div></div></div>
<script>
function strony(n) { return n === 1 ? 'strona' : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14) ? 'strony' : 'stron'); }
(function () {
  var all = document.getElementById('stAll');
  if (all) all.addEventListener('change', function () {
    document.querySelectorAll('.st-sel').forEach(function (c) { c.checked = all.checked && c.dataset.clean === '1'; });
  });
  var st = document.getElementById('stForm');
  if (st) st.addEventListener('submit', function (e) {
    var sub = e.submitter;
    if (sub && sub.getAttribute('formaction')) return;
    var dup = Array.prototype.filter.call(document.querySelectorAll('.st-sel:checked'), function (c) { return c.dataset.clean !== '1'; });
    var decided = Array.prototype.some.call(document.querySelectorAll('.st-dec'), function (d) { return d.value !== ''; });
    if (!document.querySelector('.st-sel:checked') && !decided) { e.preventDefault(); alert('Zaznacz przynajmniej jedną fakturę albo wybierz, co zrobić z fakturą pasującą do wycofanego dokumentu.'); return; }
    if (dup.length && !confirm('Zaznaczono ' + dup.length + ' poz. oznaczonych jako duplikat lub możliwy duplikat. Zaimportować je mimo to?')) e.preventDefault();
  });

  // Okienko postępu odczytu (polecenie 2026-11-30: „informacje o odczycie w okienku”)
  function prog(mid) {
    var m = document.getElementById(mid); if (!m) return null;
    if (m.parentNode !== document.body) document.body.appendChild(m);
    var inst = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(m) : null;
    var bar = document.getElementById(mid + 'Bar'), cnt = document.getElementById(mid + 'Count'), sum = document.getElementById(mid + 'Sum'), cls = document.getElementById(mid + 'Close');
    return {
      open: function (total) { if (inst) inst.show(); this.step(0, total); sum.textContent = ''; cls.disabled = true; cls.textContent = 'Trwa odczyt…'; },
      step: function (done, total, what) { var p = total ? Math.round(done * 100 / total) : 0; bar.style.width = p + '%'; bar.textContent = p + '%'; bar.setAttribute('aria-valuenow', p); cnt.textContent = done + ' z ' + total + (what ? ': ' + what : ''); },
      finish: function (text, label, onClose) { sum.textContent = text; cls.disabled = false; cls.textContent = label; cls.onclick = onClose; cls.focus(); }
    };
  }
  var csrf = <?= json_encode(Router::csrfToken()) ?>, ocrUrl = <?= json_encode(route('edokImport.ocr')) ?>;
  // Odczyt stron czekających w poczekalni (status „ocr”), jedna po drugiej. Zwraca liczbę błędów.
  async function ocrPending(ids, onStep) {
    var bad = 0;
    for (var k = 0; k < ids.length; k++) {
      if (onStep) onStep(k + 1, ids.length);
      var fd = new FormData(); fd.append('_csrf', csrf); fd.append('id', ids[k]);
      try { var r = await fetch(ocrUrl, { method: 'POST', body: fd, credentials: 'same-origin' }); var j = JSON.parse(await r.text()); if (!j.ok) bad++; }
      catch (e) { bad++; }
    }
    return bad;
  }
  // Zaległe strony (np. przerwane wgrywanie): dokończ odczyt po otwarciu strony.
  var tries = {}; try { tries = JSON.parse(sessionStorage.getItem('edokOcrTries') || '{}'); } catch (e) {}
  var waiting = Array.prototype.map.call(document.querySelectorAll('tr[data-ocr-id]'), function (tr) { return tr.dataset.ocrId; })
    .filter(function (id) { return (tries[id] || 0) < 2; });
  waiting.forEach(function (id) { tries[id] = (tries[id] || 0) + 1; });
  try { sessionStorage.setItem('edokOcrTries', JSON.stringify(tries)); } catch (e) {}
  if (waiting.length) {
    var pw = prog('ocrModal'), lst = document.getElementById('pi_progress'), info = document.createElement('li');
    if (pw) pw.open(waiting.length);
    if (lst) { lst.appendChild(info); }
    ocrPending(waiting, function (k, n) { info.textContent = 'Odczytuję zaległe strony: ' + k + ' z ' + n + '…'; if (pw) pw.step(k - 1, n, 'zaległe strony'); }).then(function (bad) {
      if (pw) { pw.step(waiting.length, waiting.length); pw.finish('Odczytano zaległe strony' + (bad ? ', z błędem: ' + bad : '') + '.', 'Zamknij i odśwież listę', function () { location.reload(); }); }
      else location.reload();
    });
  }
  var form = document.getElementById('pdfForm');
  if (!form) return;
  var url = <?= json_encode(route('edokImport.pdf')) ?>;
  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    var files = Array.prototype.slice.call(document.getElementById('pi_files').files);
    if (!files.length) return;
    var btn = document.getElementById('pi_btn'), list = document.getElementById('pi_progress');
    btn.disabled = true; list.innerHTML = '';
    var ok = 0, pr = prog('ocrModal');
    if (pr) pr.open(files.length);
    for (var i = 0; i < files.length; i++) {
      var li = document.createElement('li');
      li.textContent = files[i].name + ' — odczyt…';
      list.appendChild(li);
      if (pr) pr.step(i, files.length, files[i].name);
      var fd = new FormData();
      fd.append('_csrf', csrf); fd.append('file', files[i]); fd.append('kierunek', document.getElementById('pi_kier').value);
      fd.append('split', document.getElementById('pi_split').checked ? '1' : '0');
      try {
        var res = await fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' });
        var txt = await res.text(), j;
        try { j = JSON.parse(txt); } catch (pe) { j = { ok: false, error: 'serwer zwrócił ' + res.status + ': ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) }; }
        if (j.ok && j.pending && j.pending.length) {
          var bad = await ocrPending(j.pending, function (k, n) { li.textContent = files[i].name + ': odczyt strony ' + k + ' z ' + n + '…'; });
          li.textContent = files[i].name + ': ' + j.pages + ' ' + strony(j.pages) + ', odczytano ' + (j.pages - bad) + (bad ? ', z błędem ' + bad : '');
          if (bad) li.className = 'text-danger'; else ok++;
        } else {
          li.textContent = files[i].name + (j.ok ? ': odczytano' : ': błąd: ' + (j.error || 'nieznany'));
          if (j.ok) ok++; else li.className = 'text-danger';
        }
      } catch (err) { li.textContent = files[i].name + ': błąd połączenia'; li.className = 'text-danger'; }
    }
    btn.disabled = false;
    if (pr) { pr.step(files.length, files.length); pr.finish('Wczytano ' + ok + ' z ' + files.length + (ok < files.length ? '. Pliki z błędem są na liście na czerwono.' : '.'), 'Zamknij i odśwież listę', function () { location.reload(); }); }
    else location.reload();
  });
})();
</script>
