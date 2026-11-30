<?php
/**
 * „Rozlicz miesiąc”: wrzucenie plików (wyciągi i faktury razem), KSeF za miesiąc, dopasowanie operacji, braki.
 * @var string $ym  RRRR-MM
 * @var array  $st  edokMonthState()
 * @var bool   $ksefOn
 * @var bool   $ocrOn
 */
$prev = date('Y-m', strtotime($ym . '-01 -1 month'));
$next = date('Y-m', strtotime($ym . '-01 +1 month'));
$fmt = fn(float $v) => number_format(round($v, 2), 2, ',', "\u{00A0}");
$fmtDate = fn($d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$d, $m) ? "{$m[3]}.{$m[2]}.{$m[1]}" : (string)$d;
$listUrl = fn(string $kier) => APP_URL . '/edok/index.php?' . http_build_query(['mies' => $ym, 'kierunek' => $kier]);
$open = count($st['tx_open']);
?>
<div class="d-flex align-items-center flex-wrap mb-3 gap-2">
  <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do listy EODoK"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
  <h1 class="h4 mb-0"><i class="bi bi-calendar2-check" aria-hidden="true"></i> Rozlicz miesiąc: <?= h(edokMonthLabel($ym)) ?></h1>
  <nav class="ms-auto d-flex gap-1 align-items-center" aria-label="Wybór miesiąca">
    <a class="btn btn-sm btn-outline-secondary" href="<?= h(route('edokMonth.index', ['ym' => $prev])) ?>" aria-label="Poprzedni miesiąc: <?= h(edokMonthLabel($prev)) ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <form method="get" action="<?= h(route('edokMonth.index')) ?>" class="d-flex gap-1">
      <?= route_field('edokMonth.index') ?>
      <label for="m_ym" class="visually-hidden">Miesiąc</label>
      <input type="month" id="m_ym" name="ym" value="<?= h($ym) ?>" class="form-control form-control-sm" onchange="this.form.submit()">
      <noscript><button class="btn btn-sm btn-outline-secondary">Pokaż</button></noscript>
    </form>
    <a class="btn btn-sm btn-outline-secondary" href="<?= h(route('edokMonth.index', ['ym' => $next])) ?>" aria-label="Następny miesiąc: <?= h(edokMonthLabel($next)) ?>"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
  </nav>
</div>

<?= flash_html() ?>

<ul class="list-unstyled row g-2 mb-3" aria-label="Stan miesiąca">
  <li class="col-6 col-lg-3"><a class="d-block border rounded p-2 h-100 text-decoration-none text-body" href="<?= h($listUrl('')) ?>"><span class="h4 d-block mb-0"><?= (int)$st['docs'] ?></span>dokumentów w miesiącu</a></li>
  <li class="col-6 col-lg-3"><div class="border rounded p-2 h-100"><a class="d-block text-success fw-semibold text-decoration-none" href="<?= h($listUrl('przychod')) ?>">+<?= h($fmt($st['in'])) ?> zł przychody</a><a class="d-block text-danger fw-semibold text-decoration-none" href="<?= h($listUrl('wydatek')) ?>">−<?= h($fmt($st['out'])) ?> zł wydatki</a></div></li>
  <li class="col-6 col-lg-3"><a class="d-block border rounded p-2 h-100 text-decoration-none text-body<?= $open ? ' border-warning' : ' border-success' ?>" href="#krok3"><span class="h4 d-block mb-0"><?= (int)$st['tx_done'] ?> / <?= (int)$st['tx'] ?></span>operacji z wyciągów rozliczonych</a></li>
  <li class="col-6 col-lg-3"><a class="d-block border rounded p-2 h-100 text-decoration-none text-body<?= $st['docs_open'] ? ' border-warning' : '' ?>" href="#krok4"><span class="h4 d-block mb-0"><?= count($st['docs_open']) ?></span>dokumentów bez operacji z wyciągu</a></li>
</ul>

<section class="card shadow-sm mb-3" id="krok1" aria-labelledby="k1">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k1">1. Wrzuć pliki za miesiąc: wyciągi i faktury</h2></div>
  <div class="card-body">
    <form id="mFiles" class="d-flex flex-wrap gap-2 align-items-end">
      <div class="flex-grow-1">
        <label class="form-label small mb-1" for="m_files">Wyciągi (MT940, Elixir) i faktury (PDF, zdjęcia, XML), wszystko naraz</label>
        <input type="file" id="m_files" class="form-control" multiple required accept=".sta,.txt,.mt940,.exp,.pli,.csv,.pdf,.jpg,.jpeg,.png,.xml" aria-describedby="m_files_h">
      </div>
      <button class="btn btn-primary" id="m_btn"><i class="bi bi-upload" aria-hidden="true"></i> Wgraj i rozlicz</button>
    </form>
    <p class="form-text mb-0" id="m_files_h">System sam rozpozna wyciąg i fakturę. Faktury bez duplikatu staną się dokumentami, a operacje z wyciągów połączą się z nimi automatycznie.<?= $ocrOn ? '' : ' Brak klucza Anthropic API, więc PDF-y nie zostaną odczytane.' ?></p>
    <ol id="m_progress" class="small mt-2 mb-0 ps-3" aria-live="polite"></ol>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <?php if ($ksefOn): ?>
      <form method="post" action="<?= h(route('edokMonth.ksef')) ?>" data-busy="Pobieram z KSeF, to może potrwać kilka minut…"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
        <button class="btn btn-sm btn-outline-primary"><i class="bi bi-cloud-download" aria-hidden="true"></i> Pobierz faktury z KSeF za <?= h(edokMonthLabel($ym)) ?></button></form>
      <?php endif; ?>
      <?php if ($st['staging']): ?>
      <a class="btn btn-sm btn-outline-warning" href="<?= h(route('edokImport.index')) ?>"><i class="bi bi-files" aria-hidden="true"></i> Do sprawdzenia w poczekalni: <?= (int)$st['staging'] ?></a>
      <?php endif; ?>
      <?php if ($st['queue']): ?>
      <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/edok/queue.php"><i class="bi bi-inboxes" aria-hidden="true"></i> Kolejka do opisu: <?= (int)$st['queue'] ?></a>
      <?php endif; ?>
    </div>
    <form method="post" action="<?= h(route('edokMonth.commit')) ?>" id="mCommit" class="d-none"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>"></form>
  </div>
</section>

<section class="card shadow-sm mb-3" id="krok2" aria-labelledby="k2">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k2">2. Opisz nowe dokumenty</h2></div>
  <div class="card-body small">
    Nowe dokumenty opiszesz po kolei z <a href="<?= h(route('edokImport.index')) ?>">poczekalni importu</a> („Opisz je po kolei”), a skany zakupów z <a href="<?= APP_URL ?>/edok/queue.php">kolejki do opisu</a>.
  </div>
</section>

<section class="card shadow-sm mb-3" id="krok3" aria-labelledby="k3">
  <div class="card-header py-2 d-flex align-items-center gap-2 flex-wrap">
    <h2 class="h6 mb-0" id="k3">3. Dopasuj operacje z wyciągów</h2>
    <span class="badge <?= $open ? 'bg-warning text-dark' : 'bg-success' ?>"><?= $open ? $open . ' bez dokumentu' : 'wszystkie rozliczone' ?></span>
    <form method="post" action="<?= h(route('edokMonth.match')) ?>" class="ms-auto"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
      <button class="btn btn-sm btn-outline-success"><i class="bi bi-magic" aria-hidden="true"></i> Dopasuj automatycznie</button></form>
  </div>
  <?php if (!$st['tx']): ?>
  <p class="text-muted small m-3">Brak operacji z wyciągów za ten miesiąc. Wrzuć wyciągi w kroku 1.</p>
  <?php elseif (!$open): ?>
  <p class="text-success small m-3"><i class="bi bi-check-circle" aria-hidden="true"></i> Każda operacja ma dokument albo jest pominięta.</p>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <caption class="visually-hidden">Operacje z wyciągów bez dokumentu</caption>
      <thead class="table-light"><tr><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th><th scope="col">Kontrahent i tytuł</th><th scope="col" style="min-width:22rem">Dokument</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($st['tx_open'] as $t):
          $wplyw = $t['znak'] === 'C';
          $cands = edok_bank_candidates($t, 10, true);
          $pick = edok_bank_pick($cands, $t);
          $cands = array_slice($cands, 0, 4);
      ?>
        <tr>
          <td class="text-nowrap"><?= h($fmtDate($t['data_waluty'])) ?></td>
          <td class="text-end text-nowrap fw-semibold font-monospace <?= $wplyw ? 'text-success' : 'text-danger' ?>"><?= $wplyw ? '+' : '−' ?><?= h($fmt((float)$t['kwota'])) ?></td>
          <td><?= h($t['kontrahent_nazwa'] ?: '—') ?><div class="text-muted"><?= h(mb_substr((string)$t['tytul'], 0, 90)) ?></div></td>
          <td>
            <?php foreach ($cands as $c): $hint = edok_bank_doc_hint($c['doc']); ?>
            <form method="post" action="<?= h(route('edokMonth.assign')) ?>" class="d-flex align-items-center gap-1 mb-1"><?= Router::csrfField() ?>
              <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="doc_id" value="<?= (int)$c['doc']['id'] ?>">
              <button class="btn btn-sm py-0 <?= $pick && (int)$pick['doc']['id'] === (int)$c['doc']['id'] ? 'btn-success' : 'btn-outline-success' ?>" aria-label="Powiąż z <?= h($hint['number']) ?>"><i class="bi bi-link-45deg" aria-hidden="true"></i></button>
              <span><a href="<?= h($hint['url']) ?>" target="_blank" rel="noopener" data-doc-tip title="<?= h(edok_bank_doc_title($hint)) ?>"><?= h($hint['number']) ?></a> · <?= h(mb_substr($hint['kontrahent'], 0, 28)) ?> · <?= h($hint['kwota']) ?>
                <span class="text-muted">(<?= h(implode(', ', $c['reasons'])) ?>)</span><?= $pick && (int)$pick['doc']['id'] === (int)$c['doc']['id'] ? ' <span class="badge text-bg-success">pewne</span>' : '' ?></span>
            </form>
            <?php endforeach; ?>
            <div data-doc-picker data-kierunek="<?= $wplyw ? 'przychod' : 'wydatek' ?>">
              <input type="search" class="form-control form-control-sm doc-picker-q" placeholder="Szukaj: numer, kontrahent, nr faktury, kwota" aria-label="Szukaj dokumentu do operacji z <?= h($fmtDate($t['data_waluty'])) ?>" autocomplete="off">
              <div class="list-group doc-picker-res mt-1"></div>
              <form method="post" action="<?= h(route('edokMonth.assign')) ?>" class="d-flex gap-1 mt-1"><?= Router::csrfField() ?>
                <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>">
                <input type="text" name="doc_number" data-doc-fill class="form-control form-control-sm" placeholder="Nr EODoK" aria-label="Numer dokumentu EODoK" style="max-width:12rem">
                <button class="btn btn-sm btn-outline-primary">Powiąż</button>
              </form>
              <div class="doc-picker-card border rounded px-2 py-1 mt-1 bg-light" hidden aria-live="polite"></div>
            </div>
          </td>
          <td>
            <form method="post" action="<?= h(route('edokMonth.ignore')) ?>"><?= Router::csrfField() ?>
              <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>">
              <button class="btn btn-sm btn-outline-secondary text-nowrap" title="Operacja nie wymaga dokumentu (np. przelew między kontami)">Pomiń</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="card shadow-sm mb-3" id="krok4" aria-labelledby="k4">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k4">4. Dokumenty bez operacji z wyciągu <span class="badge <?= $st['docs_open'] ? 'bg-warning text-dark' : 'bg-success' ?>"><?= count($st['docs_open']) ?></span></h2></div>
  <?php if (!$st['docs_open']): ?>
  <p class="text-success small m-3"><i class="bi bi-check-circle" aria-hidden="true"></i> Każdy dokument z tego miesiąca ma operację z wyciągu albo jest opłacony inaczej.</p>
  <?php else: ?>
  <p class="small text-muted mx-3 mt-2 mb-1">Wydatek bez operacji zwykle czeka na zapłatę (Preliminarz) albo był zapłacony gotówką lub kartą, co zaznaczysz na karcie dokumentu. Przychód bez operacji czeka na wpłatę.</p>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <caption class="visually-hidden">Dokumenty miesiąca bez operacji z wyciągu</caption>
      <thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col">Kontrahent</th><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th><th scope="col">Status</th></tr></thead>
      <tbody>
      <?php foreach ($st['docs_open'] as $d): $hint = edok_bank_doc_hint($d); $in = ($d['kierunek'] ?? 'wydatek') === 'przychod'; ?>
        <tr>
          <td><a href="<?= h($hint['url']) ?>" data-doc-tip title="<?= h(edok_bank_doc_title($hint)) ?>"><?= h($hint['number']) ?></a><div class="text-muted"><?= h($hint['typ']) ?><?= $hint['nr_faktury'] !== '' ? ' ' . h($hint['nr_faktury']) : '' ?></div></td>
          <td><?= h($hint['kontrahent']) ?></td>
          <td class="text-nowrap"><?= h($hint['data']) ?></td>
          <td class="text-end text-nowrap fw-semibold <?= $in ? 'text-success' : 'text-danger' ?>"><?= $in ? '+' : '−' ?><?= h($hint['kwota']) ?></td>
          <td><?= h($hint['status']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="card shadow-sm mb-4" aria-labelledby="k5">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k5">5. Zakończ</h2></div>
  <div class="card-body small d-flex flex-wrap gap-2">
    <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/edok/index.php?status=w_obiegu">Dokumenty w obiegu do akceptacji</a>
    <a class="btn btn-sm btn-outline-secondary" href="<?= APP_URL ?>/edok/preliminarz.php">Preliminarz płatności</a>
    <a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/edok/dla_ksiegowego.php">Dla księgowego (PDF/Excel)</a>
  </div>
</section>

<script src="<?= APP_URL ?>/modules/edok_import/view/docPicker.js?v=1" data-url="<?= h(APP_URL . '/modules/edok_import/router.php?_route=/docs') ?>"></script>
<script>
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button');
    if (b) { b.disabled = true; b.textContent = f.dataset.busy; }
  });
});
(function () {
  var form = document.getElementById('mFiles');
  if (!form) return;
  var url = <?= json_encode(route('edokMonth.file')) ?>, csrf = <?= json_encode(Router::csrfToken()) ?>;
  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    var files = Array.prototype.slice.call(document.getElementById('m_files').files);
    if (!files.length) return;
    var btn = document.getElementById('m_btn'), list = document.getElementById('m_progress');
    btn.disabled = true; list.innerHTML = '';
    var okN = 0, bad = 0;
    // wyciągi najpierw: faktury założone potem dopasują się do już zapisanych operacji
    files.sort(function (a, b) { var s = /\.(sta|txt|mt940|exp|pli|csv)$/i; return (s.test(b.name) ? 1 : 0) - (s.test(a.name) ? 1 : 0); });
    for (var i = 0; i < files.length; i++) {
      var li = document.createElement('li');
      li.textContent = files[i].name + ': wczytuję…';
      list.appendChild(li);
      var fd = new FormData();
      fd.append('_csrf', csrf); fd.append('file', files[i]);
      try {
        var res = await fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' });
        var txt = await res.text(), j;
        try { j = JSON.parse(txt); } catch (pe) { j = { ok: false, msg: 'serwer zwrócił ' + res.status + ': ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) }; }
        li.textContent = files[i].name + ': ' + (j.ok ? j.msg : 'błąd: ' + (j.msg || j.error || 'nieznany'));
        if (j.ok) okN++; else { li.className = 'text-danger'; bad++; }
      } catch (err) { li.textContent = files[i].name + ': błąd połączenia'; li.className = 'text-danger'; bad++; }
    }
    var done = document.createElement('li');
    btn.disabled = false;
    if (!okN) { done.textContent = 'Żaden plik się nie wczytał, nic nie zostało zapisane.'; list.appendChild(done); return; }
    done.textContent = 'Zakładam dokumenty i dopasowuję wyciągi…' + (bad ? ' (pliki z błędem są wyżej na liście, wrzuć je jeszcze raz)' : '');
    list.appendChild(done);
    setTimeout(function () { document.getElementById('mCommit').submit(); }, bad ? 4000 : 300);
  });
})();
</script>
