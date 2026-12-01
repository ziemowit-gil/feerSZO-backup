<?php
/**
 * modules/tiSzkWizard/view/form.php — publiczny kreator umowy szkoleniowej (Bootstrap 5.3.3). Zmienne: $v (wartości), $errors (klucz => komunikat).
 * Bez JavaScriptu wszystkie kroki są widoczne jeden pod drugim, a walidację robi serwer (błędy przy polach).
 */
$org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja FEER';
$steps = ['ty' => 'Twoje dane', 'platnosc' => 'Kto płaci', 'szkolenie' => 'Szkolenie', 'podsumowanie' => 'Podsumowanie'];
$start = 'ty';
foreach ($errors as $k => $_) { $start = SzkWizardController::FIELDS[$k][1] ?? 'ty'; break; }
$val = fn(string $k) => h((string)($v[$k] ?? ''));
$inv = fn(string $k) => isset($errors[$k]) ? ' is-invalid" aria-invalid="true' : '';
$err = fn(string $k) => '<div class="invalid-feedback" id="e-' . $k . '">' . h($errors[$k] ?? '') . '</div>';
$field = function (string $k, string $type = 'text', array $o = []) use ($val, $inv, $err, $errors): string {
    $label = SzkWizardController::FIELDS[$k][0];
    $req = !empty($o['req']);
    $desc = trim((isset($o['hint']) ? 'h-' . $k . ' ' : '') . 'e-' . $k);
    return '<div class="mb-3' . (isset($o['wrap']) ? ' ' . $o['wrap'] : '') . '"><label class="form-label fw-semibold" for="f-' . $k . '">' . h($label)
        . ($req ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span>' : ' <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span>') . '</label>'
        . '<input class="form-control' . $inv($k) . '" type="' . $type . '" id="f-' . $k . '" name="' . $k . '" value="' . $val($k) . '"'
        . ($req ? ' required data-req' : '') . (isset($o['ac']) ? ' autocomplete="' . $o['ac'] . '"' : '') . (isset($o['im']) ? ' inputmode="' . $o['im'] . '"' : '')
        . (isset($o['check']) ? ' data-check="' . $o['check'] . '"' : '') . ' maxlength="300" aria-describedby="' . $desc . '">'
        . (isset($o['hint']) ? '<div class="form-text" id="h-' . $k . '">' . h($o['hint']) . '</div>' : '') . $err($k) . '</div>';
};
$fin = (string)($v['finansowanie'] ?? 'publiczne');
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Umowa szkoleniowa — kreator · <?= h($org) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root{--bs-primary:#0F4FD1;--bs-primary-rgb:15,79,209;--bs-link-color:#0F4FD1;--bs-link-color-rgb:15,79,209}   /* odcień marki #1E6DFF przyciemniony do kontrastu ≥ 4,5:1 z białym tekstem */
.btn-primary{--bs-btn-bg:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0B3FA8;--bs-btn-hover-border-color:#0B3FA8;--bs-btn-active-bg:#093487}   /* biały tekst na #1E6DFF ma kontrast 4,4:1 — za mało (WCAG 1.4.3) */
.btn-outline-primary{--bs-btn-color:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0F4FD1;--bs-btn-hover-border-color:#0F4FD1}
.bg-primary{background-color:#0F4FD1!important}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.sw-js .sw-step:not(.sw-on){display:none}
.sw-nav .nav-link.sw-done::before{content:"\2713\00a0"}
.sw-fund{background:#e4e7ec;border-left:4px solid #6c757d}
</style></head><body class="bg-body-tertiary">
<header class="bg-primary text-white py-2 px-3"><b><?= h($org) ?></b> <span class="opacity-75 small">· umowa o świadczenie usług szkoleniowych</span></header>
<main id="main" class="container py-4" style="max-width:860px">
  <h1 class="h3 mb-1">Umowa szkoleniowa — wypełnij swoje dane</h1>
  <p class="text-body-secondary">Kreator przygotuje umowę w PDF z Twoimi danymi. Pola, które uzupełnia Fundacja (numer, data, program, kwoty), zostaną w PDF na szarym tle. Twoich danych nie zapisujemy — PDF powstaje od razu i trafia tylko do Ciebie.</p>

  <?php if ($errors): ?>
    <div class="alert alert-danger" role="alert" id="swErrors" tabindex="-1"><b>Popraw zaznaczone pola:</b>
      <ul class="mb-0"><?php foreach ($errors as $k => $m): ?><li><a href="#f-<?= h($k) ?>" class="alert-link"><?= h(SzkWizardController::FIELDS[$k][0] ?? $k) ?></a>: <?= h($m) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <nav aria-label="Kroki kreatora" class="mb-3">
    <ol class="nav nav-pills sw-nav flex-wrap gap-1 list-unstyled mb-0" id="swNav">
      <?php $i = 0; foreach ($steps as $id => $label): $i++; ?><li class="nav-item"><a class="nav-link border" href="#s-<?= $id ?>" data-step="s-<?= $id ?>"><?= $i ?>. <?= h($label) ?></a></li><?php endforeach; ?>
    </ol>
  </nav>

  <form method="post" action="<?= h(route('szkw.pdf')) ?>" id="swForm" novalidate data-busy-download>
    <?= Router::csrfField() ?>

    <section class="card mb-3 sw-step" id="s-ty" aria-labelledby="s-ty-h"><div class="card-body">
      <h2 class="h5" id="s-ty-h" tabindex="-1">Krok 1 z 4: Twoje dane</h2>
      <fieldset class="mb-3"><legend class="form-label fw-semibold fs-6">Jak mamy się do Ciebie zwracać w umowie? <span class="text-danger" aria-hidden="true">*</span></legend>
        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="plec" id="f-plec" value="K" <?= ($v['plec'] ?? 'K') !== 'M' ? 'checked' : '' ?>><label class="form-check-label" for="f-plec">Pani (Kursantka)</label></div>
        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="plec" id="f-plec-m" value="M" <?= ($v['plec'] ?? '') === 'M' ? 'checked' : '' ?>><label class="form-check-label" for="f-plec-m">Pan (Kursant)</label></div>
        <?php if (isset($errors['plec'])): ?><div class="text-danger small" id="e-plec"><?= h($errors['plec']) ?></div><?php endif; ?>
      </fieldset>
      <?= $field('imie_nazwisko', 'text', ['req' => 1, 'ac' => 'name']) ?>
      <?= $field('adres', 'text', ['req' => 1, 'ac' => 'street-address', 'hint' => 'Ulica, numer domu i mieszkania, kod pocztowy, miejscowość.']) ?>
      <div class="row">
        <?= $field('pesel', 'text', ['req' => 1, 'im' => 'numeric', 'check' => 'pesel', 'wrap' => 'col-md-6', 'hint' => '11 cyfr.']) ?>
        <?= $field('telefon', 'tel', ['req' => 1, 'ac' => 'tel', 'check' => 'phone', 'wrap' => 'col-md-6', 'hint' => 'Na ten numer przyjdzie hasło do panelu.']) ?>
      </div>
      <?= $field('email', 'email', ['req' => 1, 'ac' => 'email', 'check' => 'email', 'hint' => 'Na ten adres przyjdzie nazwa użytkownika do panelu.']) ?>
      <div class="d-flex justify-content-end sw-stepnav d-none"><button type="button" class="btn btn-primary" data-go="s-platnosc" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button></div>
    </div></section>

    <section class="card mb-3 sw-step" id="s-platnosc" aria-labelledby="s-platnosc-h"><div class="card-body">
      <h2 class="h5" id="s-platnosc-h" tabindex="-1">Krok 2 z 4: Kto płaci za szkolenie</h2>
      <fieldset class="mb-3" aria-describedby="e-finansowanie"><legend class="visually-hidden">Kto płaci za szkolenie</legend>
        <?php foreach (TiTrainingContract::FUNDING as $k => $label): ?>
          <div class="form-check mb-1"><input class="form-check-input" type="radio" name="finansowanie" id="fin-<?= h($k) ?>" value="<?= h($k) ?>" <?= $fin === $k ? 'checked' : '' ?>>
            <label class="form-check-label" for="fin-<?= h($k) ?>"><?= h($label) ?></label></div>
        <?php endforeach; ?>
        <?php if (isset($errors['finansowanie'])): ?><div class="text-danger small" id="e-finansowanie"><?= h($errors['finansowanie']) ?></div><?php endif; ?>
      </fieldset>
      <div data-fin="publiczne">
        <?= $field('platnik', 'text', ['hint' => 'Np. Miejski Ośrodek Pomocy Społecznej w Krakowie. Jeśli nie wiesz — zostaw puste, uzupełni Fundacja.']) ?>
      </div>
      <div data-fin="osoba_trzecia">
        <div class="row">
          <?= $field('platnik_osoba', 'text', ['req' => 1, 'wrap' => 'col-md-7']) ?>
          <?= $field('platnik_relacja', 'text', ['wrap' => 'col-md-5', 'hint' => 'Np. rodzic, opiekun prawny, pracodawca.']) ?>
        </div>
        <?= $field('platnik_adres', 'text', ['req' => 1]) ?>
        <div class="row">
          <?= $field('platnik_email', 'email', ['check' => 'email', 'wrap' => 'col-md-6']) ?>
          <?= $field('platnik_telefon', 'tel', ['wrap' => 'col-md-6']) ?>
        </div>
      </div>
      <div class="d-flex justify-content-between sw-stepnav d-none">
        <button type="button" class="btn btn-outline-secondary" data-go="s-ty"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="button" class="btn btn-primary" data-go="s-szkolenie" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </div>
    </div></section>

    <section class="card mb-3 sw-step" id="s-szkolenie" aria-labelledby="s-szkolenie-h"><div class="card-body">
      <h2 class="h5" id="s-szkolenie-h" tabindex="-1">Krok 3 z 4: Szkolenie</h2>
      <?= $field('temat', 'text', ['hint' => 'Np. Obsługa czytnika ekranu NVDA. Jeśli nie wiesz — zostaw puste.']) ?>
      <div class="sw-fund p-3 rounded small mb-3"><b>Uzupełnia Fundacja:</b> numer umowy, data zawarcia, wymiar i program szkolenia, prowadzący, wynagrodzenie i kwoty, dane reprezentanta. Dane Fundacji zapisane w systemie wpiszą się same.</div>
      <div class="d-flex justify-content-between sw-stepnav d-none">
        <button type="button" class="btn btn-outline-secondary" data-go="s-platnosc"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="button" class="btn btn-primary" data-go="s-podsumowanie" data-next>Dalej <i class="bi bi-arrow-right" aria-hidden="true"></i></button>
      </div>
    </div></section>

    <section class="card mb-3 sw-step" id="s-podsumowanie" aria-labelledby="s-podsumowanie-h"><div class="card-body">
      <h2 class="h5" id="s-podsumowanie-h" tabindex="-1">Krok 4 z 4: Sprawdź dane</h2>
      <dl class="row mb-3" id="swSummary"><dd class="col-12 text-body-secondary">Podsumowanie pojawi się po przejściu kroków.</dd></dl>
      <p class="small text-body-secondary">PDF zawiera całą umowę z załącznikami (program szkolenia, klauzula informacyjna RODO, wzór odstąpienia). Przeczytaj ją przed podpisaniem. Podpisane egzemplarze przekaż Fundacji.</p>
      <div class="d-flex flex-wrap justify-content-between gap-2 sw-stepnav-last">
        <button type="button" class="btn btn-outline-secondary sw-stepnav d-none" data-go="s-szkolenie"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="submit" class="btn btn-primary btn-lg"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Pobierz umowę w PDF</button>
      </div>
    </div></section>
  </form>
</main>
<footer class="container pb-4 small text-body-secondary" style="max-width:860px"><?= h($org) ?> · dane z formularza służą tylko do utworzenia pliku PDF i nie są przechowywane.</footer>
<script>
(function () {
  var form = document.getElementById('swForm'), nav = document.getElementById('swNav');
  var steps = Array.prototype.slice.call(form.querySelectorAll('.sw-step'));
  document.documentElement.classList.add('sw-js');
  form.querySelectorAll('.sw-stepnav').forEach(function (n) { n.classList.remove('d-none'); });

  // warianty płatnika: ukryte pola nie są wymagane i nie idą w formularzu
  function syncFin() {
    var f = (form.querySelector('input[name="finansowanie"]:checked') || {}).value;
    form.querySelectorAll('[data-fin]').forEach(function (box) {
      var on = box.dataset.fin === f; box.hidden = !on;
      box.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
    });
  }
  form.querySelectorAll('input[name="finansowanie"]').forEach(function (r) { r.addEventListener('change', syncFin); });
  syncFin();

  function peselOk(p) {
    if (!/^\d{11}$/.test(p)) return false;
    var w = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3], s = 0;
    for (var i = 0; i < 10; i++) s += w[i] * +p[i];
    return (10 - s % 10) % 10 === +p[10];
  }
  function check(el) {
    var v = el.value.trim(), msg = '';
    if (el.hasAttribute('data-req') && v === '') msg = 'To pole jest wymagane.';
    else if (v !== '' && el.dataset.check === 'pesel' && !peselOk(v.replace(/\s+/g, ''))) msg = 'PESEL ma 11 cyfr — sprawdź, czy nie ma literówki.';
    else if (v !== '' && el.dataset.check === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) msg = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
    else if (v !== '' && el.dataset.check === 'phone' && v.replace(/\D/g, '').length < 9) msg = 'Numer telefonu ma co najmniej 9 cyfr.';
    else if (el.name === 'imie_nazwisko' && v !== '' && !/\S+\s+\S+/.test(v)) msg = 'Wpisz imię i nazwisko (dwa wyrazy).';
    var e = document.getElementById('e-' + el.name);
    el.classList.toggle('is-invalid', msg !== ''); el.setAttribute('aria-invalid', msg ? 'true' : 'false');
    if (e) e.textContent = msg;
    return msg === '';
  }
  function validStep(sec) {
    var bad = null;
    sec.querySelectorAll('input.form-control:not(:disabled)').forEach(function (el) { if (!check(el) && !bad) bad = el; });
    if (bad) bad.focus();
    return !bad;
  }
  function idx(id) { return steps.findIndex(function (s) { return s.id === id; }); }
  function show(id, focus) {
    steps.forEach(function (s) { s.classList.toggle('sw-on', s.id === id); });
    var cur = idx(id);
    nav.querySelectorAll('[data-step]').forEach(function (a, i) {
      a.classList.toggle('active', a.dataset.step === id); a.classList.toggle('sw-done', i < cur);
      if (a.dataset.step === id) a.setAttribute('aria-current', 'step'); else a.removeAttribute('aria-current');
    });
    if (id === 's-podsumowanie') summary();
    if (focus !== false) { var h = document.getElementById(id + '-h'); if (h) h.focus(); }
  }
  function summary() {
    var dl = document.getElementById('swSummary'); dl.innerHTML = '';
    var add = function (label, val) {
      if (!val) return;
      var dt = document.createElement('dt'); dt.className = 'col-sm-4 fw-normal text-body-secondary'; dt.textContent = label;
      var dd = document.createElement('dd'); dd.className = 'col-sm-8'; dd.textContent = val;
      dl.appendChild(dt); dl.appendChild(dd);
    };
    var plec = form.querySelector('input[name="plec"]:checked'), fin = form.querySelector('input[name="finansowanie"]:checked');
    add('Forma zwrotu', plec ? plec.nextElementSibling.textContent : '');
    form.querySelectorAll('input.form-control:not(:disabled)').forEach(function (el) {
      var l = form.querySelector('label[for="' + el.id + '"]');
      add(l ? l.firstChild.textContent.trim() : el.name, el.value.trim());
      if (el.name === 'telefon' && fin) add('Kto płaci', fin.nextElementSibling.textContent);
    });
  }
  form.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-go]'); if (!b) return;
    if (b.hasAttribute('data-next') && !validStep(b.closest('.sw-step'))) return;
    show(b.dataset.go);
  });
  nav.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-step]'); if (!a) return;
    ev.preventDefault();
    var target = idx(a.dataset.step), cur = steps.findIndex(function (s) { return s.classList.contains('sw-on'); });
    for (var i = cur; i < target; i++) { if (!validStep(steps[i])) { show(steps[i].id, false); return; } }
    show(a.dataset.step);
  });
  form.addEventListener('input', function (ev) { if (ev.target.classList.contains('is-invalid')) check(ev.target); });
  form.addEventListener('submit', function (ev) {
    for (var i = 0; i < steps.length; i++) { if (!validStep(steps[i])) { ev.preventDefault(); show(steps[i].id, false); return; } }
  });
  show(<?= json_encode('s-' . $start) ?>, false);
  var errs = document.getElementById('swErrors');
  if (errs) {
    errs.focus();
    errs.addEventListener('click', function (ev) {   // link z listy błędów: pokaż krok z tym polem
      var a = ev.target.closest('a[href^="#f-"]'); if (!a) return;
      var el = document.querySelector(a.getAttribute('href')); if (!el) return;
      ev.preventDefault(); show(el.closest('.sw-step').id, false); el.focus();
    });
  }
})();
</script>
<?php include_once dirname(__DIR__, 2) . '/eSign/view/_busy.php'; ?>
</body></html>
