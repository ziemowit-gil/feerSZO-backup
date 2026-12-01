<?php
/**
 * modules/eSign/view/panel/create.php — „Wyślij do podpisu” krok po kroku (wzorce serwisów e-podpisu): 1. dokument, 2. odbiorcy
 * i kolejność, 3. wiadomość i termin, 4. podsumowanie. Źródło: umowa z modułu Umowy, dokument z generatora albo wgrany PDF.
 * Bez JavaScriptu wszystkie kroki są widoczne jeden pod drugim; walidacja i tak jest na serwerze.
 * Zmienne: $gen, $contract, $me, $flash, $old.
 */
$PAGE_TITLE = 'Wyślij do podpisu';
include dirname(__DIR__, 4) . '/includes/header.php';
require __DIR__ . '/_ui.php';
$old = $old ?? [];
$contract = $contract ?? null;
$rows = [];
if ($contract && empty($old['signer']['name'])) {   // druga strona z umowy, potem osoba wysyłająca za organizację
    $cs = $contract['signer'];
    $rows[] = ['name' => $cs['name'], 'email' => $cs['email'], 'phone' => $cs['phone'], 'auth' => 'email', 'ord' => 1, 'role' => '', 'user_id' => ''];
    $rows[] = ['name' => $me['name'], 'email' => $me['email'], 'phone' => $me['phone'], 'auth' => 'email', 'ord' => 2, 'role' => 'w imieniu organizacji', 'user_id' => $me['id']];
}
if (!empty($old['signer']['name'])) {
    foreach ($old['signer']['name'] as $i => $n) {
        $rows[] = ['name' => $n, 'email' => $old['signer']['email'][$i] ?? '', 'phone' => $old['signer']['phone'][$i] ?? '', 'auth' => $old['signer']['auth'][$i] ?? 'email',
                   'ord' => $old['signer']['ord'][$i] ?? 1, 'role' => $old['signer']['role'][$i] ?? '', 'user_id' => $old['signer']['user_id'][$i] ?? ''];
    }
}
$steps = ['s-doc' => 'Dokument', 's-who' => 'Odbiorcy i kolejność', 's-msg' => 'Wiadomość i termin', 's-sum' => 'Podsumowanie'];
$docName = $contract ? $contract['title'] : ($gen ? ($gen['title'] ?: 'Dokument #' . (int)$gen['id']) : '');
?>
<div class="container-fluid py-3 es-ui" style="max-width:980px">
  <p class="mb-2 small"><a href="<?= h(route('esign.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wszystkie dokumenty</a></p>
  <h1 class="h3 mb-3">Wyślij do podpisu</h1>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="alert" tabindex="-1" id="esFlash"><?= h($flash['msg']) ?></div><?php endif; ?>

  <nav aria-label="Kroki wysyłki">
    <ol class="es-steps-h" id="esNav">
      <?php $i = 0; foreach ($steps as $id => $label): $i++; ?><li><a href="#<?= $id ?>" data-step="<?= $id ?>"><span class="n"><?= $i ?>.</span><?= h($label) ?></a></li><?php endforeach; ?>
    </ol>
  </nav>
  <div class="alert alert-danger small d-none" role="alert" id="esErr" tabindex="-1"></div>

  <form method="post" action="<?= h(route('esign.store')) ?>" enctype="multipart/form-data" id="esForm" novalidate>
    <?= Router::csrfField() ?>

    <section class="card mb-3 es-step" id="s-doc" aria-labelledby="s-doc-h"><div class="card-body">
      <h2 class="h5" id="s-doc-h" tabindex="-1">1. Dokument</h2>
      <?php if ($contract): ?>
        <input type="hidden" name="umowa" value="<?= h($contract['type']) ?>"><input type="hidden" name="umowa_id" value="<?= (int)$contract['id'] ?>">
        <div class="d-flex gap-3 align-items-start p-3 border mb-3"><i class="bi bi-file-earmark-text fs-3 text-body-secondary" aria-hidden="true"></i>
          <div><a class="fw-semibold" href="<?= h(APP_URL) ?>/contracts/<?= h($contract['type']) ?>/view.php?id=<?= (int)$contract['id'] ?>"><?= h($contract['title']) ?></a>
            <div class="small text-body-secondary"><?= $contract['source'] === 'plik' ? 'Do podpisu pójdzie wgrany plik umowy (PDF).' : 'Do podpisu pójdzie wydruk umowy z aktualnych danych. Jeśli umowa ma inną treść, najpierw wgraj jej plik PDF w karcie umowy.' ?></div></div></div>
      <?php elseif ($gen): ?>
        <input type="hidden" name="gen_doc" value="<?= (int)$gen['id'] ?>">
        <div class="d-flex gap-3 align-items-start p-3 border mb-3"><i class="bi bi-file-earmark-richtext fs-3 text-body-secondary" aria-hidden="true"></i>
          <div><span class="fw-semibold"><?= h($docName) ?></span><div class="small text-body-secondary">Z generatora dokumentów. PDF powstanie z aktualnych danych dokumentu.</div></div></div>
      <?php else: ?>
        <div class="mb-3"><label class="form-label fw-semibold" for="pdf">Plik PDF <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
          <input class="form-control" type="file" id="pdf" name="pdf" accept="application/pdf,.pdf" required aria-describedby="pdfHelp pdf-e">
          <div id="pdfHelp" class="form-text">Do 20 MB. Podpis dotyczy dokładnie tego pliku. Umowę z wzoru przygotujesz w <a href="<?= h(APP_URL) ?>/kreator-umow">kreatorze umów</a>.</div>
          <div class="invalid-feedback" id="pdf-e"></div></div>
      <?php endif; ?>
      <div class="mb-0"><label class="form-label fw-semibold" for="title">Tytuł widoczny dla odbiorców</label>
        <input class="form-control" id="title" name="title" value="<?= h((string)($old['title'] ?? ($contract['title'] ?? ($gen['title'] ?? '')))) ?>" maxlength="255" aria-describedby="titleHelp">
        <div id="titleHelp" class="form-text">Puste = nazwa pliku albo dokumentu.</div></div>
      <div class="d-flex justify-content-end mt-3 es-nav d-none"><button type="button" class="btn btn-primary" data-go="s-who" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button></div>
    </div></section>

    <section class="card mb-3 es-step" id="s-who" aria-labelledby="s-who-h"><div class="card-body">
      <h2 class="h5" id="s-who-h" tabindex="-1">2. Odbiorcy i kolejność</h2>
      <p class="small text-body-secondary">Każda osoba dostanie link e-mailem i podpisze kodem z e-maila. Ten sam numer kolejności = podpis równoległy.</p>
      <?php include __DIR__ . '/_signers.php'; ?>
      <div class="d-flex justify-content-between mt-3 es-nav d-none">
        <button type="button" class="btn btn-outline-secondary" data-go="s-doc"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="button" class="btn btn-primary" data-go="s-msg" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </div>
    </div></section>

    <section class="card mb-3 es-step" id="s-msg" aria-labelledby="s-msg-h"><div class="card-body">
      <h2 class="h5" id="s-msg-h" tabindex="-1">3. Wiadomość i termin</h2>
      <div class="mb-3"><label class="form-label fw-semibold" for="message">Wiadomość do odbiorców <span class="fw-normal small text-body-secondary">(nieobowiązkowe)</span></label>
        <textarea class="form-control" id="message" name="message" rows="3" maxlength="2000"><?= h((string)($old['message'] ?? '')) ?></textarea></div>
      <div class="mb-0" style="max-width:16rem"><label class="form-label fw-semibold" for="exp">Termin na podpis (dni)</label>
        <input class="form-control" type="number" min="1" max="90" id="exp" name="expires_days" value="<?= (int)($old['expires_days'] ?? 14) ?>" aria-describedby="expHelp exp-e">
        <div id="expHelp" class="form-text">Od 1 do 90 dni. Po terminie linki przestają działać.</div><div class="invalid-feedback" id="exp-e"></div></div>
      <div class="d-flex justify-content-between mt-3 es-nav d-none">
        <button type="button" class="btn btn-outline-secondary" data-go="s-who"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="button" class="btn btn-primary" data-go="s-sum" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </div>
    </div></section>

    <section class="card mb-3 es-step" id="s-sum" aria-labelledby="s-sum-h"><div class="card-body">
      <h2 class="h5" id="s-sum-h" tabindex="-1">4. Podsumowanie</h2>
      <div id="esSum" class="mb-3 small text-body-secondary">Sprawdź dane w poprzednich krokach i wyślij.</div>
      <p class="small text-body-secondary">Po wysłaniu treść dokumentu jest zamrożona: podpis dotyczy dokładnie tego pliku. Osoby z pierwszej kolejności dostaną zaproszenie od razu.</p>
      <div class="d-flex justify-content-between flex-wrap gap-2">
        <button type="button" class="btn btn-outline-secondary es-nav d-none" data-go="s-msg"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i> Wyślij do podpisu</button>
      </div>
    </div></section>
  </form>
</div>
<script>
(function () {
  var form = document.getElementById('esForm'), nav = document.getElementById('esNav'), err = document.getElementById('esErr');
  var steps = Array.prototype.slice.call(form.querySelectorAll('.es-step'));
  document.documentElement.classList.add('es-js');
  form.querySelectorAll('.es-nav').forEach(function (n) { n.classList.remove('d-none'); });
  var docName = <?= json_encode($docName) ?>;
  function idx(id) { return steps.findIndex(function (s) { return s.id === id; }); }
  function mark(el, msg) {
    el.classList.toggle('is-invalid', !!msg); el.setAttribute('aria-invalid', msg ? 'true' : 'false');
    var e = document.getElementById(el.id + '-e'); if (e) e.textContent = msg || '';
  }
  function check(sec) {
    var problems = [], first = null;
    var add = function (el, msg) { mark(el, msg); if (msg) { problems.push(msg); if (!first) first = el; } };
    if (sec.id === 's-doc') { var f = document.getElementById('pdf'); if (f) add(f, f.files && f.files.length ? (/\.pdf$/i.test(f.files[0].name) ? '' : 'Wybierz plik PDF.') : 'Wybierz plik PDF do podpisu.'); }
    if (sec.id === 's-msg') { var x = document.getElementById('exp'), v = parseInt(x.value, 10); add(x, v >= 1 && v <= 90 ? '' : 'Termin musi mieć od 1 do 90 dni.'); }
    if (sec.id === 's-who') {
      var rows = sec.querySelectorAll('[data-row]'), any = false;
      rows.forEach(function (r, i) {
        var n = r.querySelector('input[name="signer[name][]"]'), m = r.querySelector('input[name="signer[email][]"]');
        if (!n.value.trim() && !m.value.trim()) { n.removeAttribute('aria-invalid'); n.classList.remove('is-invalid'); m.classList.remove('is-invalid'); return; }
        any = true;
        add(n, n.value.trim() ? '' : 'Osoba ' + (i + 1) + ': wpisz imię i nazwisko.');
        add(m, /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(m.value.trim()) ? '' : 'Osoba ' + (i + 1) + ': wpisz poprawny adres e-mail.');
      });
      if (!any) { problems.push('Dodaj co najmniej jedną osobę podpisującą.'); first = first || sec.querySelector('input[name="signer[name][]"]'); }
    }
    if (problems.length) {
      err.innerHTML = '<b>Popraw, zanim przejdziesz dalej:</b><ul class="mb-0"><li>' + problems.map(function (p) { return p.replace(/[<>&]/g, ''); }).join('</li><li>') + '</li></ul>';
      err.classList.remove('d-none'); if (first) first.focus(); return false;
    }
    err.classList.add('d-none'); return true;
  }
  function summary() {
    var box = document.getElementById('esSum'), f = document.getElementById('pdf'), t = document.getElementById('title').value.trim();
    var name = t || docName || (f && f.files && f.files[0] ? f.files[0].name : '');
    var rows = [];
    form.querySelectorAll('#s-who [data-row]').forEach(function (r) {
      var n = r.querySelector('input[name="signer[name][]"]').value.trim(), m = r.querySelector('input[name="signer[email][]"]').value.trim(), o = r.querySelector('input[name="signer[ord][]"]').value;
      if (n || m) rows.push({ n: n, m: m, o: parseInt(o, 10) || 1 });
    });
    rows.sort(function (a, b) { return a.o - b.o; });
    var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
    box.className = 'mb-3';
    box.innerHTML = '<dl class="row mb-0"><dt class="col-sm-3 fw-normal text-body-secondary">Dokument</dt><dd class="col-sm-9">' + esc(name || '—') + '</dd>'
      + '<dt class="col-sm-3 fw-normal text-body-secondary">Odbiorcy</dt><dd class="col-sm-9"><ol class="ps-3 mb-0">' + rows.map(function (r) { return '<li>' + esc(r.n) + ' <span class="text-body-secondary">' + esc(r.m) + ' · krok ' + r.o + '</span></li>'; }).join('') + '</ol></dd>'
      + '<dt class="col-sm-3 fw-normal text-body-secondary">Termin</dt><dd class="col-sm-9">' + esc(document.getElementById('exp').value) + ' dni</dd>'
      + (document.getElementById('message').value.trim() ? '<dt class="col-sm-3 fw-normal text-body-secondary">Wiadomość</dt><dd class="col-sm-9">' + esc(document.getElementById('message').value.trim()) + '</dd>' : '') + '</dl>';
  }
  function show(id, focus) {
    steps.forEach(function (s) { s.classList.toggle('es-on', s.id === id); });
    var cur = idx(id);
    nav.querySelectorAll('[data-step]').forEach(function (a, i) {
      a.classList.toggle('on', i === cur); a.classList.toggle('ok', i < cur);
      if (i === cur) a.setAttribute('aria-current', 'step'); else a.removeAttribute('aria-current');
    });
    if (id === 's-sum') summary();
    if (focus !== false) { var h = document.getElementById(id + '-h'); if (h) h.focus(); }
  }
  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-go]'); if (!b) return;
    if (b.hasAttribute('data-next') && !check(b.closest('.es-step'))) return;
    show(b.dataset.go);
  });
  nav.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-step]'); if (!a) return; ev.preventDefault();
    var t = idx(a.dataset.step), c = steps.findIndex(function (s) { return s.classList.contains('es-on'); });
    for (var i = c; i < t; i++) { if (!check(steps[i])) { show(steps[i].id, false); return; } }
    show(a.dataset.step);
  });
  form.addEventListener('submit', function (ev) {
    // Enter w polu przed ostatnim krokiem: zamiast wysyłać — dalej (z walidacją bieżącego kroku)
    var c = steps.findIndex(function (s) { return s.classList.contains('es-on'); });
    if (c > -1 && c < steps.length - 1) { ev.preventDefault(); if (check(steps[c])) show(steps[c + 1].id); return; }
    for (var i = 0; i < steps.length - 1; i++) { if (!check(steps[i])) { ev.preventDefault(); show(steps[i].id, false); return; } }
  });
  show(<?= json_encode(!empty($old) && ($contract || $gen) ? 's-who' : 's-doc') ?>, false);
  var fl = document.getElementById('esFlash'); if (fl) fl.focus();
})();
</script>
<?php include_once dirname(__DIR__) . '/_busy.php'; ?>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
