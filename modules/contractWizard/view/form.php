<?php
/**
 * modules/contractWizard/view/form.php — kreator krok po kroku (Bootstrap). Bez JavaScriptu wszystkie kroki są widoczne jeden pod drugim.
 * Zmienne: $tpl, $doc, $values, $groups, $sug, $title, $errors, $me, $signerRows, $message, $expires, $step.
 */
$PAGE_TITLE = 'Kreator: ' . mb_strimwidth((string)$tpl['name'], 0, 30, '…');
include dirname(__DIR__, 3) . '/includes/header.php';
$hasClient = (bool)array_filter($tpl['fields_def'], fn($f) => $f['client'] !== '');
$steps = [];
$gi = 0;
foreach ($groups as $gname => $gf) $steps[] = ['id' => 'cw-s' . $gi++, 'label' => $gname, 'kind' => 'fields', 'fields' => $gf];
$steps[] = ['id' => 'cw-sign', 'label' => 'Kto podpisuje', 'kind' => 'signers'];
$steps[] = ['id' => 'cw-sum', 'label' => 'Podsumowanie', 'kind' => 'summary'];
$start = $step === 'podpis' ? 'cw-sign' : 'cw-s0';
// błędy z serwera przy polach: klucz pola (haki wzoru) albo etykieta pola na początku komunikatu (walidacja generatora)
$fieldErr = [];
foreach ($errors as $k => $msg) {
    if (is_string($k) && isset($tpl['fields_def'][$k])) { $fieldErr[$k] = (string)$msg; continue; }
    foreach ($tpl['fields_def'] as $fk => $f) if ($f['label'] !== '' && str_starts_with((string)$msg, $f['label'])) { $fieldErr[$fk] ??= (string)$msg; break; }
}
if ($fieldErr && $step !== 'podpis') foreach ($steps as $st) {
    if ($st['kind'] === 'fields' && array_intersect(array_column($st['fields'], 'key'), array_keys($fieldErr))) { $start = $st['id']; break; }
}
$css = str_replace('body{', '.cw-doc{', preg_replace('/\.dg-page\{[^}]*\}/', '.dg-page{max-width:210mm;margin:0 auto;padding:14mm 16mm;background:#fff;color:#111;border:1px solid #d5d9de;box-shadow:0 2px 10px rgba(0,0,0,.12)}', DocGenEngine::css()));
?>
<style>
<?= $css ?>
.cw-doc{background:#eef0f3;padding:1rem .5rem;border-radius:.4rem;max-height:70vh;overflow:auto}
.cw-js .cw-step:not(.cw-on){display:none}
.cw-nav .nav-link{font-size:.875rem}
.cw-nav .nav-link.cw-done::before{content:"\2713\00a0";}
</style>
<div class="container-fluid py-3" style="max-width:1100px">
  <p class="mb-2"><a href="<?= h(route('cw.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wybór wzoru</a></p>
  <h1 class="h4 mb-1"><?= h($tpl['name']) ?></h1>
  <?php if (trim((string)$tpl['description']) !== ''): ?><p class="text-secondary small"><?= h($tpl['description']) ?></p><?php endif; ?>
  <?php if ($doc): ?><p class="small">Kontynuujesz dokument <a href="<?= h(APP_URL) ?>/generator/view.php?id=<?= (int)$doc['id'] ?>"><?= h($doc['title'] ?: '#' . (int)$doc['id']) ?></a>.</p><?php endif; ?>

  <?php if ($errors): ?>
    <div class="alert alert-danger" role="alert" id="cwErrors" tabindex="-1"><b>Popraw, zanim wyślesz:</b><ul class="mb-0"><?php foreach ($errors as $k => $e): $fk = is_string($k) && isset($fieldErr[$k]) ? $k : (array_search((string)$e, $fieldErr, true) ?: ''); ?><li><?= $fk !== '' ? '<a href="#v-' . h($fk) . '" data-err-field="' . h($fk) . '">' . h($e) . '</a>' : h($e) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <nav aria-label="Kroki kreatora" class="mb-3">
    <ol class="nav nav-pills cw-nav flex-wrap gap-1 list-unstyled mb-0" id="cwNav">
      <?php foreach ($steps as $i => $s): ?>
        <li class="nav-item"><a class="nav-link border" href="#<?= h($s['id']) ?>" data-step="<?= h($s['id']) ?>"><?= $i + 1 ?>. <?= h($s['label']) ?></a></li>
      <?php endforeach; ?>
    </ol>
  </nav>

  <form method="post" action="<?= h(route('cw.save', ['tpl' => (int)$tpl['id']])) ?>" id="cwForm" novalidate>
    <?= Router::csrfField() ?>
    <input type="hidden" name="doc_id" value="<?= (int)($doc['id'] ?? 0) ?>">

    <?php foreach ($steps as $i => $s): ?>
    <section class="card mb-3 cw-step" id="<?= h($s['id']) ?>" aria-labelledby="<?= h($s['id']) ?>-h"><div class="card-body">
      <h2 class="h5" id="<?= h($s['id']) ?>-h" tabindex="-1">Krok <?= $i + 1 ?> z <?= count($steps) ?>: <?= h($s['label']) ?></h2>

      <?php if ($s['kind'] === 'fields'): ?>
        <?php if ($i === 0 && $hasClient && !$doc): ?>
          <div class="mb-3 p-2 border rounded bg-light"><label class="form-label small mb-1" for="dg-client">Uzupełnij z karty uczestnika TI (wpisz nazwisko)</label>
            <input class="form-control form-control-sm" id="dg-client" list="dg-clients" autocomplete="off" placeholder="np. Kowalski…" aria-describedby="dg-client-h"><datalist id="dg-clients"></datalist>
            <div class="form-text" id="dg-client-h" role="status">Po wybraniu uczestnika pola z dopiskiem „z karty TI” zostaną uzupełnione — możesz je poprawić.</div></div>
        <?php endif; ?>
        <div class="row g-2">
        <?php foreach ($s['fields'] as $f): $fid = 'v-' . $f['key']; $val = (string)($values[$f['key']] ?? ''); $desc = trim(($f['hint'] !== '' ? $fid . '-h ' : '') . $fid . '-e'); ?>
          <div class="<?= $f['type'] === 'textarea' ? 'col-12' : 'col-md-6' ?>">
            <label class="form-label small mb-1" for="<?= h($fid) ?>"><?= h($f['label']) ?><?= $f['required'] ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span>' : '' ?><?= $f['client'] !== '' ? ' <span class="badge text-bg-light border fw-normal">z karty TI</span>' : '' ?></label>
            <?php $req = $f['required'] ? ' required' : ''; $aria = ' aria-describedby="' . h($desc) . '"'; ?>
            <?php if ($f['type'] === 'textarea'): ?><textarea class="form-control form-control-sm" id="<?= h($fid) ?>" name="v[<?= h($f['key']) ?>]" rows="2"<?= $req . $aria ?>><?= h($val) ?></textarea>
            <?php elseif ($f['type'] === 'select'): ?><select class="form-select form-select-sm" id="<?= h($fid) ?>" name="v[<?= h($f['key']) ?>]"<?= $req . $aria ?>><?php if (!$f['required']): ?><option value="">— nie zaznaczono —</option><?php endif; ?><?php foreach ($f['options'] as $o): ?><option value="<?= h($o) ?>" <?= $val === $o ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?></select>
            <?php elseif ($f['type'] === 'gender'): ?><select class="form-select form-select-sm" id="<?= h($fid) ?>" name="v[<?= h($f['key']) ?>]"<?= $aria ?><?= $f['client'] !== '' ? ' data-client="' . h($f['client']) . '"' : '' ?>><option value="K" <?= $val !== 'M' ? 'selected' : '' ?>>K — forma żeńska</option><option value="M" <?= $val === 'M' ? 'selected' : '' ?>>M — forma męska</option></select>
            <?php elseif ($f['type'] === 'date'): ?><input class="form-control form-control-sm" id="<?= h($fid) ?>" name="v[<?= h($f['key']) ?>]" type="date" value="<?= h($val) ?>"<?= $req . $aria ?>>
            <?php else: ?><input class="form-control form-control-sm" id="<?= h($fid) ?>" name="v[<?= h($f['key']) ?>]" type="text" value="<?= h($val) ?>"<?= $req . $aria ?><?= !empty($sug[$f['key']]) ? ' list="dl-' . h($f['key']) . '" autocomplete="off"' : '' ?><?= $f['client'] !== '' ? ' data-client="' . h($f['client']) . '"' : '' ?>>
              <?php if (!empty($sug[$f['key']])): ?><datalist id="dl-<?= h($f['key']) ?>"><?php foreach ($sug[$f['key']] as $o): ?><option value="<?= h($o) ?>"></option><?php endforeach; ?></datalist><?php endif; ?>
            <?php endif; ?>
            <?php if ($f['hint'] !== ''): ?><div class="form-text" id="<?= h($fid) ?>-h"><?= h($f['hint']) ?></div><?php endif; ?>
            <div class="invalid-feedback" id="<?= h($fid) ?>-e"></div>
          </div>
        <?php endforeach; ?>
        </div>

      <?php elseif ($s['kind'] === 'signers'): ?>
        <p class="small text-secondary">Kto ma podpisać umowę. Możesz pominąć ten krok i zapisać sam szkic.</p>
        <button type="button" class="btn btn-outline-secondary btn-sm mb-2" id="cwFromFields"><i class="bi bi-person-lines-fill" aria-hidden="true"></i> Dodaj drugą stronę z pól umowy</button>
        <div class="small text-secondary mb-2" id="cwFromFieldsMsg" role="status"></div>
        <?php $rows = $signerRows; include dirname(__DIR__, 2) . '/eSign/view/panel/_signers.php'; ?>

      <?php else: ?>
        <div class="row g-3">
          <div class="col-lg-7">
            <h3 class="h6">Podgląd treści</h3>
            <div class="cw-doc" id="cwPreview" aria-live="polite"><div class="dg-page"><p class="text-secondary">Podgląd pojawi się po przejściu do tego kroku.</p></div></div>
          </div>
          <div class="col-lg-5">
            <div class="mb-2"><label class="form-label" for="cw-title">Tytuł umowy</label>
              <input class="form-control" id="cw-title" name="title" maxlength="255" value="<?= h($title) ?>" placeholder="puste = nazwa wzoru + strona" aria-describedby="cw-title-h">
              <div class="form-text" id="cw-title-h">Widzą go podpisujący i lista dokumentów.</div></div>
            <div class="mb-2"><label class="form-label" for="cw-msg">Wiadomość do podpisujących (opcjonalnie)</label>
              <textarea class="form-control" id="cw-msg" name="message" rows="3"><?= h($message) ?></textarea></div>
            <div class="mb-3" style="max-width:12rem"><label class="form-label" for="cw-exp">Link ważny (dni)</label>
              <input class="form-control" type="number" min="1" max="90" id="cw-exp" name="expires_days" value="<?= (int)$expires ?>"></div>
            <div class="d-flex flex-wrap gap-2">
              <button class="btn btn-primary" name="act" value="send" type="submit" id="cwSend"><i class="bi bi-send" aria-hidden="true"></i> Zapisz i wyślij do podpisu</button>
              <button class="btn btn-outline-secondary" name="act" value="draft" type="submit" formnovalidate><i class="bi bi-save" aria-hidden="true"></i> Zapisz szkic</button>
            </div>
            <p class="form-text">Po wysłaniu PDF jest zamrożony: podpis dotyczy dokładnie tej treści. Zmiany = nowa wysyłka.</p>
          </div>
        </div>
      <?php endif; ?>

      <div class="d-flex justify-content-between mt-3 cw-stepnav d-none">
        <?php if ($i > 0): ?><button type="button" class="btn btn-outline-secondary" data-go="<?= h($steps[$i - 1]['id']) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button><?php else: ?><span></span><?php endif; ?>
        <?php if ($i < count($steps) - 1): ?><button type="button" class="btn btn-primary" data-go="<?= h($steps[$i + 1]['id']) ?>" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button><?php endif; ?>
      </div>
    </div></section>
    <?php endforeach; ?>
  </form>
</div>
<script>
(function () {
  var form = document.getElementById('cwForm'), nav = document.getElementById('cwNav');
  var steps = Array.prototype.slice.call(form.querySelectorAll('.cw-step'));
  var previewUrl = <?= json_encode(route('cw.preview', ['tpl' => (int)$tpl['id']])) ?>;
  document.documentElement.classList.add('cw-js');
  form.querySelectorAll('.cw-stepnav').forEach(function (n) { n.classList.remove('d-none'); });

  function idx(id) { return steps.findIndex(function (s) { return s.id === id; }); }
  function show(id, focus) {
    steps.forEach(function (s) { s.classList.toggle('cw-on', s.id === id); });
    var cur = idx(id);
    nav.querySelectorAll('[data-step]').forEach(function (a, i) {
      a.classList.toggle('active', a.dataset.step === id);
      a.classList.toggle('cw-done', i < cur);
      if (a.dataset.step === id) a.setAttribute('aria-current', 'step'); else a.removeAttribute('aria-current');
    });
    if (id === 'cw-sum') loadPreview();
    if (focus !== false) { var h = document.getElementById(id + '-h'); if (h) h.focus(); }
  }
  // walidacja pól wymaganych w kroku: komunikat przy polu (aria-invalid + invalid-feedback), fokus na pierwszym błędzie
  function validStep(sec) {
    var bad = null;
    sec.querySelectorAll('input[required], textarea[required], select[required]').forEach(function (el) {
      var e = document.getElementById(el.id + '-e'), ok = el.value.trim() !== '';
      el.classList.toggle('is-invalid', !ok); el.setAttribute('aria-invalid', ok ? 'false' : 'true');
      if (e) e.textContent = ok ? '' : 'To pole jest wymagane.';
      if (!ok && !bad) bad = el;
    });
    if (bad) bad.focus();
    return !bad;
  }
  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-go]'); if (!b) return;
    if (b.hasAttribute('data-next') && !validStep(b.closest('.cw-step'))) return;
    show(b.dataset.go);
  });
  nav.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-step]'); if (!a) return;
    ev.preventDefault();
    var target = idx(a.dataset.step), cur = steps.findIndex(function (s) { return s.classList.contains('cw-on'); });
    if (target > cur) { for (var i = cur; i < target; i++) { if (!validStep(steps[i])) { show(steps[i].id, false); return; } } }
    show(a.dataset.step);
  });
  form.addEventListener('input', function (ev) {
    var el = ev.target; if (!el.classList.contains('is-invalid') || el.value.trim() === '') return;
    el.classList.remove('is-invalid'); el.setAttribute('aria-invalid', 'false');
    var e = document.getElementById(el.id + '-e'); if (e) e.textContent = '';
  });
  // „Zapisz i wyślij”: wszystkie kroki z polami muszą być kompletne
  form.addEventListener('submit', function (ev) {
    // Enter w polu przed podsumowaniem: zamiast wysyłać — następny krok (z walidacją)
    var c = steps.findIndex(function (s) { return s.classList.contains('cw-on'); });
    if (c > -1 && steps[c].id !== 'cw-sum') { ev.preventDefault(); if (validStep(steps[c])) show(steps[c + 1].id); return; }
    var sub = ev.submitter; if (!sub || sub.value !== 'send') return;
    for (var i = 0; i < steps.length; i++) { if (!validStep(steps[i])) { ev.preventDefault(); show(steps[i].id, false); return; } }
  });

  function loadPreview() {
    var box = document.getElementById('cwPreview'); var fd = new FormData(form);
    fd.delete('act');
    fetch(previewUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (d) { box.innerHTML = '<div class="dg-page">' + d.html + '</div>'; })
      .catch(function () { box.innerHTML = '<div class="dg-page"><p class="text-danger">Nie udało się pobrać podglądu.</p></div>'; });
  }

  // druga strona z pól umowy: imię i nazwisko / e-mail / telefon wg kluczy pól
  document.getElementById('cwFromFields').addEventListener('click', function () {
    var pick = function (re) {
      var hit = Array.prototype.find.call(form.querySelectorAll('[name^="v["]'), function (el) { return re.test(el.name) && el.value.trim() !== ''; });
      return hit ? hit.value.trim() : '';
    };
    var name = pick(/v\[(imie_nazwisko|.*_nazwa|strona|nazwa|.*nazwisko.*)\]/i), email = pick(/mail/i), phone = pick(/tel/i);
    var msg = document.getElementById('cwFromFieldsMsg');
    if (!name && !email) { msg.textContent = 'W polach umowy nie ma imienia i nazwiska ani e-maila — wpisz osobę ręcznie.'; return; }
    window.esignAddSigner({ name: name, email: email, phone: phone, auth: 'email', ord: 1, role: '' });
    msg.textContent = 'Dodano: ' + (name || email) + '. Sprawdź dane.';
  });

  // Uzupełnianie z karty uczestnika TI (generator/client.php)
  var inp = document.getElementById('dg-client'), dl = document.getElementById('dg-clients');
  if (inp) {
    var base = <?= json_encode(rtrim(APP_URL, '/') . '/generator/client.php') ?>, map = {}, t;
    inp.addEventListener('input', function () {
      var v = inp.value; if (map[v]) { pickClient(map[v]); return; }
      clearTimeout(t); if (v.length < 2) return;
      t = setTimeout(function () {
        fetch(base + '?q=' + encodeURIComponent(v), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (rows) {
          dl.innerHTML = ''; map = {};
          rows.forEach(function (r) { var l = r.name + ' (#' + r.id + ')'; map[l] = r.id; var o = document.createElement('option'); o.value = l; dl.appendChild(o); });
        }).catch(function () {});
      }, 200);
    });
    function pickClient(id) {
      fetch(base + '?id=' + id, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
        var n = 0;
        document.querySelectorAll('[data-client]').forEach(function (el) { var v = d[el.dataset.client]; if (v !== undefined && v !== '') { el.value = v; n++; } });
        document.getElementById('dg-client-h').textContent = 'Uzupełniono pól: ' + n + ' — sprawdź i popraw w razie potrzeby.';
      });
    }
  }

  show(<?= json_encode($start) ?>, false);
  // błędy z serwera: oznaczenie pól (is-invalid, aria-invalid, komunikat przy polu) i linki z listy do pola w jego kroku
  var fieldErr = <?= json_encode($fieldErr, JSON_UNESCAPED_UNICODE) ?>;
  Object.keys(fieldErr).forEach(function (k) {
    var el = document.getElementById('v-' + k), e = document.getElementById('v-' + k + '-e'); if (!el) return;
    el.classList.add('is-invalid'); el.setAttribute('aria-invalid', 'true'); if (e) e.textContent = fieldErr[k];
  });
  document.querySelectorAll('[data-err-field]').forEach(function (a) {
    a.addEventListener('click', function (ev) {
      var el = document.getElementById('v-' + a.dataset.errField); if (!el) return; ev.preventDefault();
      show(el.closest('.cw-step').id, false); el.focus();
    });
  });
  var errs = document.getElementById('cwErrors'); if (errs) errs.focus();
})();
</script>
<?php include_once dirname(__DIR__, 2) . '/eSign/view/_busy.php'; ?>
<?php include dirname(__DIR__, 3) . '/includes/footer.php';
