<?php
/**
 * modules/eSign/view/sign.php — strona podpisującego, jeden widok dla każdego podpisu w SZO (także umów WU). Układ dwukolumnowy
 * wzorowany ogólnie na Autenti: po lewej wąska kolumna przyklejona przy przewijaniu (kroki ze stanem, działanie bieżącego kroku,
 * strony i stan podpisów, numer i termin, „Koryguj”, „Pobierz PDF”), po prawej szeroki podgląd PDF. Na wąskim ekranie kroki nad dokumentem
 * (kolejność w kodzie = kolejność tabulacji). Zmienne: $token, $env, $me, $signers, $turn, $flash, $otpSent, $correct.
 */
require __DIR__ . '/_layout.php';
esignHead((string)$env['title'], true);
$u = fn(string $name) => route($name, ['token' => $token]);
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$final = $env['status'] === 'podpisana' && !empty($env['final_path']);
$done = $me['status'] === 'podpisal';
$active = $env['status'] === 'w_toku' && $turn && !$done;
$canCorrect = $correct && $env['status'] === 'w_toku' && !in_array($me['status'], ['czeka', 'odrzucil', 'podpisal'], true);   // po podpisie bez korekty — nie otwiera procesu od nowa

// kroki: [etykieta, stan: done|current|next]
$steps = [];
$steps[] = [$canCorrect ? 'Sprawdź dane i przeczytaj dokument' : 'Przeczytaj dokument', $done || $otpSent ? 'done' : ($active ? 'current' : 'next')];
$steps[] = ['Wyślij kod', $done || $otpSent ? 'done' : 'next'];
$steps[] = ['Podpisz kodem', $done ? 'done' : ($active && $otpSent ? 'current' : 'next')];
$stateTxt = ['done' => 'zrobione', 'current' => 'bieżący krok', 'next' => 'następny'];
?>
<?php $flashInCard = $flash && $flash['type'] === 'danger' && $active;   // błąd kodu / podpisu pokazujemy w karcie bieżącego kroku, przy polu ?>
<?php if ($flash && !$flashInCard): ?><div class="alert alert-<?= h($flash['type']) ?>" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

<div class="row g-3">
  <!-- lewa kolumna: kroki i informacje -->
  <div class="col-lg-4 col-xl-3">
    <aside class="es-side" aria-label="Kroki i informacje o dokumencie">
      <div class="card mb-3"><div class="card-body">
        <p class="es-label mb-1">Dokument do podpisu</p>
        <h1 class="h6 mb-1"><?= h($env['title']) ?></h1>
        <p class="small text-body-secondary mb-0">dla: <b><?= h($me['name']) ?></b><?= $me['role_label'] !== '' ? ' (' . h($me['role_label']) . ')' : '' ?></p>
      </div></div>

      <nav class="card mb-3" aria-labelledby="hSteps"><div class="card-body">
        <h2 id="hSteps" class="es-label">Kroki</h2>
        <ol class="es-steps">
          <?php foreach ($steps as $i => [$label, $st]): ?>
            <li class="<?= $st === 'done' ? 'ok' : ($st === 'current' ? 'on' : '') ?>"<?= $st === 'current' ? ' aria-current="step"' : '' ?>>
              <span class="n" aria-hidden="true"><?= $st === 'done' ? '✓' : $i + 1 ?></span>
              <span><?= h($label) ?> <span class="visually-hidden">(<?= $stateTxt[$st] ?>)</span></span>
            </li>
          <?php endforeach; ?>
        </ol>
      </div></nav>

      <?php if ($done || $env['status'] === 'podpisana'): ?>
      <!-- ekran po podpisie -->
      <section class="card mb-3 es-done" id="kod" aria-labelledby="hAct" tabindex="-1"><div class="card-body text-center">
        <i class="bi bi-check-circle es-done-ico" aria-hidden="true"></i>
        <h2 id="hAct" class="h5 mt-2 mb-1"><?= $final ? 'Dokument podpisany' : 'Twój podpis został złożony' ?></h2>
        <p class="small text-body-secondary mb-3"><?= $final
            ? 'Podpisały wszystkie osoby. Plik ma kartę podpisów i pieczęć systemową. Kopię wysłaliśmy też e-mailem.'
            : 'Podpisano ' . h($fmt($me['signed_at'])) . '. Gdy podpiszą pozostałe osoby, dostaniesz e-mailem podpisany dokument.' ?></p>
        <?php if ($final): ?><a class="btn btn-primary w-100" href="<?= h($u('esign.pdf')) ?>?pobierz=1"><i class="bi bi-download" aria-hidden="true"></i> Pobierz podpisany dokument</a><?php endif; ?>
        <p class="small mb-0 mt-2">Numer do weryfikacji: <span class="font-monospace"><?= h($env['public_code']) ?></span></p>
      </div></section>
      <?php else: ?>
      <section class="card mb-3 border-primary" id="kod" aria-labelledby="hAct"><div class="card-body">
        <h2 id="hAct" class="es-label"><?= $active ? 'Bieżący krok' : 'Stan' ?></h2>
        <?php if ($flashInCard): ?><div class="alert alert-danger small py-2" id="signErr" role="alert" tabindex="-1"><?= h($flash['msg']) ?></div><?php endif; ?>
        <?php if ($env['status'] !== 'w_toku'): ?>
          <p class="mb-0 small"><?= 'Ten dokument jest: ' . h(mb_strtolower(ESign::STATUSES[$env['status']] ?? $env['status'])) . '. Nie można go już podpisać.' ?></p>
        <?php elseif (!$turn): ?>
          <p class="mb-0 small">Na razie podpisują inne osoby. Wyślemy Ci wiadomość, gdy przyjdzie Twoja kolej.</p>
        <?php elseif (!$otpSent): ?>
          <p class="small">Sprawdź dane i przeczytaj dokument obok. Potem wyślemy Ci jednorazowy kod <?= $me['auth'] === 'sms' ? 'SMS na numer ' . h(ESign::maskPhone((string)$me['phone'])) : 'e-mailem na adres ' . h(ESign::maskEmail((string)$me['email'])) ?>.</p>
          <form method="post" action="<?= h($u('esign.otp')) ?>"><?= Router::csrfField() ?>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-send" aria-hidden="true"></i> Wyślij kod</button>
          </form>
        <?php else: ?>
          <form method="post" action="<?= h($u('esign.doSign')) ?>" id="signForm" novalidate><?= Router::csrfField() ?>
            <input type="hidden" name="forma_ack" id="formaAck" value="">
            <div class="form-check mb-1">
              <input class="form-check-input" type="checkbox" name="read" value="1" id="read" required aria-describedby="readHelp">
              <label class="form-check-label small" for="read"><?= h(ESign::DECLARATION) ?></label>
            </div>
            <div id="readHelp" class="form-text mb-2">Bez zaznaczenia podpis nie zostanie złożony.</div>
            <div id="readErr" class="invalid-feedback d-block mb-2" aria-live="polite"></div>
            <label class="form-label fw-semibold small" for="code">Kod z <?= $me['auth'] === 'sms' ? 'SMS' : 'e-maila' ?></label>
            <input class="form-control es-code mb-1<?= $flashInCard ? ' is-invalid' : '' ?>" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required
                   aria-describedby="codeHelp<?= $flashInCard ? ' signErr' : '' ?> codeErr"<?= $flashInCard ? ' aria-invalid="true"' : '' ?>>
            <div id="codeErr" class="invalid-feedback d-block" aria-live="polite"></div>
            <div id="codeHelp" class="form-text mb-2">6 cyfr, ważny 10 minut.</div>
            <noscript><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="forma_ack" value="1" id="formaAckNs">
              <label class="form-check-label small" for="formaAckNs">Rozumiem, czym jest podpis w formie dokumentowej (art. 77<sup>2</sup> Kodeksu cywilnego): wpisanie kodu jest moim podpisem i wiąże mnie treścią dokumentu.</label></div></noscript>
            <button class="btn btn-primary w-100" type="submit" id="signBtn"><i class="bi bi-pen" aria-hidden="true"></i> Podpisuję</button>
          </form>
          <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-2"><?= Router::csrfField() ?>
            <button class="btn btn-link btn-sm p-0" type="submit">Nie dostałem(-am) kodu — wyślij ponownie</button>
          </form>
          <?php if ($me['auth'] === 'sms' && filter_var((string)$me['email'], FILTER_VALIDATE_EMAIL)): ?>
          <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-1"><?= Router::csrfField() ?><input type="hidden" name="kanal" value="email">
            <button class="btn btn-link btn-sm p-0" type="submit">SMS nie dochodzi — wyślij kod e-mailem</button>
          </form>
          <?php endif; ?>
        <?php endif; ?>
      </div></section>
      <?php endif; ?>

      <section class="card mb-3" aria-labelledby="hInfo"><div class="card-body">
        <h2 id="hInfo" class="es-label">Informacje</h2>
        <dl class="small mb-2">
          <dt class="fw-normal text-body-secondary">Numer</dt><dd class="mb-1 font-monospace"><?= h($env['public_code']) ?></dd>
          <dt class="fw-normal text-body-secondary">Wysłał(a)</dt><dd class="mb-1"><?= h($env['created_by_name'] ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER')) ?>, <?= h($fmt($env['created_at'])) ?></dd>
          <?php if ($env['status'] === 'w_toku'): ?><dt class="fw-normal text-body-secondary">Termin podpisu</dt><dd class="mb-1"><?= h($fmt($env['expires_at'])) ?></dd><?php endif; ?>
          <?php if ($env['completed_at']): ?><dt class="fw-normal text-body-secondary">Zakończono</dt><dd class="mb-1"><?= h($fmt($env['completed_at'])) ?></dd><?php endif; ?>
        </dl>
        <p class="es-label mb-1">Strony i podpisy</p>
        <ul class="list-unstyled small mb-3">
          <?php foreach ($signers as $s): ?>
            <li class="d-flex justify-content-between gap-2 py-1 border-bottom">
              <span><?= (int)$s['ord'] ?>. <?= h($s['name']) ?><?= (int)$s['id'] === (int)$me['id'] ? ' (Ty)' : '' ?><?= $s['role_label'] !== '' ? '<br><span class="text-body-secondary">' . h($s['role_label']) . '</span>' : '' ?></span>
              <span class="text-end"><?= esignTag((string)$s['status']) ?><?= $s['signed_at'] ? '<br><span class="text-body-secondary">' . h($fmt($s['signed_at'])) . '</span>' : '' ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <div class="d-grid gap-2">
          <?php if ($canCorrect): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?= h($u('esign.correct')) ?>" aria-describedby="fixHelp"><i class="bi bi-pencil-square" aria-hidden="true"></i> Koryguj <?= h(mb_strtolower($correct['title'])) ?></a>
            <div id="fixHelp" class="form-text mt-0">Po korekcie powstaje nowa wersja dokumentu i wszyscy podpisują ją od nowa.</div>
          <?php endif; ?>
          <a class="btn btn-outline-secondary btn-sm" href="<?= h($u('esign.pdf')) ?>?pobierz=1"><i class="bi bi-download" aria-hidden="true"></i> Pobierz PDF</a>
          <a class="btn btn-link btn-sm" href="<?= h(ESign::verifyUrl((string)$env['public_code'])) ?>">Sprawdź dokument po numerze</a>
        </div>
      </div></section>

      <section class="card mb-3" aria-labelledby="hRodo"><div class="card-body">
        <details>
          <summary id="hRodo" class="small fw-semibold">Ochrona danych przy podpisie</summary>
          <div class="small text-body-secondary mt-2"><?php foreach (ESign::privacyNotice() as $p): ?><p class="mb-1"><?= h($p) ?></p><?php endforeach; ?></div>
        </details>
      </div></section>

      <?php if ($turn && !$done): ?>
      <section class="card mb-3" id="odrzuc" aria-labelledby="hDecl"><div class="card-body">
        <details>
          <summary id="hDecl" class="small fw-semibold link-danger">Odrzuć dokument</summary>
          <form method="post" action="<?= h($u('esign.decline')) ?>" class="mt-2"><?= Router::csrfField() ?>
            <label class="form-label small" for="reason">Dlaczego odrzucasz dokument?</label>
            <textarea class="form-control form-control-sm" id="reason" name="reason" rows="3" required aria-describedby="reasonHelp"></textarea>
            <div id="reasonHelp" class="form-text mb-2">Nadawca dostanie Twoje uzasadnienie. Jeśli chodzi tylko o błędne dane, użyj „Koryguj”.</div>
            <button class="btn btn-outline-danger btn-sm" type="submit">Odrzuć dokument</button>
          </form>
        </details>
      </div></section>
      <?php endif; ?>
    </aside>
  </div>

  <!-- prawa kolumna: podgląd dokumentu -->
  <div class="col-lg-8 col-xl-9">
    <section aria-labelledby="hDoc">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 id="hDoc" class="es-label mb-0"><?= $final ? 'Podpisany dokument' : 'Podgląd dokumentu' ?></h2>
        <a class="small" href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener">Otwórz w nowej karcie<span class="visually-hidden"> (dokument PDF)</span></a>
      </div>
      <object class="es-doc w-100 border bg-white" data="<?= h($u('esign.pdf')) ?>#view=FitH" type="application/pdf" aria-label="Dokument PDF do przeczytania">
        <div class="p-4">Twoja przeglądarka nie pokazuje PDF na stronie. <a href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener">Otwórz dokument w nowej karcie</a>.</div>
      </object>
    </section>
  </div>
</div>
<?php if ($active && $otpSent): ?>
<!-- okienko przed podpisem: czym jest forma dokumentowa (natywny <dialog>: fokus zostaje w okienku, Esc zamyka) -->
<dialog id="formaDlg" class="border-0 p-0 shadow" aria-labelledby="formaDlgH" aria-describedby="formaDlgD" style="max-width:40rem;width:calc(100% - 2rem)">
  <div class="p-4">
    <h2 id="formaDlgH" class="h5 mb-3" tabindex="-1">Zanim podpiszesz: forma dokumentowa</h2>
    <div id="formaDlgD" class="small">
      <p>Podpisujesz dokument „<?= h($env['title']) ?>” w <b>formie dokumentowej</b> (art. 77<sup>2</sup> i 77<sup>3</sup> Kodeksu cywilnego). To oświadczenie woli złożone w postaci dokumentu, który pozwala ustalić, kto je złożył.</p>
      <ul class="ps-3">
        <li class="mb-1"><b>Twoim podpisem jest wpisanie kodu</b> wysłanego <?= $me['auth'] === 'sms' ? 'SMS-em na Twój telefon' : 'na Twój adres e-mail' ?>. Kod potwierdza, że oświadczenie składasz Ty. Nie przekazuj go nikomu.</li>
        <li class="mb-1"><b>Podpis wiąże Cię treścią dokumentu</b>, tak jak umowa zawarta w inny sposób, jeżeli przepisy nie wymagają dla niej formy szczególnej.</li>
        <li class="mb-1">To <b>nie jest</b> kwalifikowany podpis elektroniczny ani podpis zaufany. Nie zastępuje formy pisemnej tam, gdzie wymaga jej prawo.</li>
        <li class="mb-1">System zapisuje: imię i nazwisko, czas, adres IP, przeglądarkę, sposób wysłania kodu i skrót SHA-256 dokumentu. Po podpisach wszystkich osób plik dostaje kartę podpisów i pieczęć systemową, a Ty swój egzemplarz e-mailem.</li>
        <li class="mb-1">Jeśli nie zgadzasz się z treścią, nie podpisuj. Możesz odrzucić dokument z uzasadnieniem albo napisać do nadawcy.</li>
        <li class="mb-1">Dane przy podpisie przetwarzamy zgodnie z informacją „Ochrona danych przy podpisie” na tej stronie.</li>
      </ul>
    </div>
    <div class="form-check mt-3">
      <input class="form-check-input" type="checkbox" id="formaDlgOk" aria-describedby="formaDlgErr">
      <label class="form-check-label" for="formaDlgOk">Rozumiem, czym jest podpis w formie dokumentowej, i chcę podpisać ten dokument.</label>
      <div id="formaDlgErr" class="invalid-feedback">Zaznacz, że rozumiesz, czym jest forma dokumentowa — bez tego nie złożysz podpisu.</div>
    </div>
    <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
      <button type="button" class="btn btn-outline-secondary" id="formaDlgBack">Wróć do dokumentu</button>
      <button type="button" class="btn btn-primary" id="formaDlgGo"><i class="bi bi-pen" aria-hidden="true"></i> Rozumiem i podpisuję</button>
    </div>
  </div>
</dialog>
<style>#formaDlg::backdrop{background:rgba(20,24,31,.55)}</style>
<script>
(function () {
  var form = document.getElementById('signForm'), dlg = document.getElementById('formaDlg');
  if (!form || !dlg) return;
  var ack = document.getElementById('formaAck'), ok = document.getElementById('formaDlgOk'), btn = document.getElementById('signBtn');
  if (typeof dlg.showModal !== 'function') {   // bardzo stara przeglądarka bez <dialog>: zwykłe pytanie z tym samym sensem
    form.addEventListener('submit', function (ev) {
      if (ack.value === '1') return;
      if (!document.getElementById('read').checked || !/^\d{6}$/.test(document.getElementById('code').value.replace(/\s/g, ''))) { ev.preventDefault(); window.alert('Zaznacz oświadczenie i wpisz 6-cyfrowy kod.'); return; }
      if (window.confirm('Podpis w formie dokumentowej: wpisanie kodu jest Twoim podpisem i wiąże Cię treścią dokumentu. To nie jest kwalifikowany podpis elektroniczny. System zapisuje czas, adres IP i skrót dokumentu. Czy rozumiesz to i chcesz podpisać?')) ack.value = '1';
      else ev.preventDefault();
    });
    return;
  }
  // przed okienkiem: oświadczenie zaznaczone i kod 6 cyfr — błąd przy polu, fokus na nim, okienko się nie otwiera
  function fieldsOk() {
    var r = document.getElementById('read'), c = document.getElementById('code'), bad = null;
    var set = function (el, errId, msg) { el.classList.toggle('is-invalid', !!msg); el.setAttribute('aria-invalid', msg ? 'true' : 'false'); document.getElementById(errId).textContent = msg; if (msg && !bad) bad = el; };
    set(r, 'readErr', r.checked ? '' : 'Zaznacz, że zapoznałeś(-aś) się z treścią dokumentu.');
    set(c, 'codeErr', /^\d{6}$/.test(c.value.replace(/\s/g, '')) ? '' : 'Wpisz 6-cyfrowy kod z ' + <?= json_encode($me['auth'] === 'sms' ? 'SMS' : 'e-maila') ?> + '.');
    if (bad) bad.focus();
    return !bad;
  }
  form.addEventListener('submit', function (ev) {
    if (ack.value === '1') return;
    ev.preventDefault();
    if (!fieldsOk()) return;
    ok.checked = false; ok.classList.remove('is-invalid'); ok.removeAttribute('aria-invalid');
    dlg.showModal();
    document.getElementById('formaDlgH').focus();
  });
  document.getElementById('formaDlgGo').addEventListener('click', function () {
    if (!ok.checked) { ok.classList.add('is-invalid'); ok.setAttribute('aria-invalid', 'true'); ok.focus(); return; }
    ack.value = '1'; dlg.close(); if (window.esignBusy) window.esignBusy('Składam podpis…'); form.submit();
  });
  ok.addEventListener('change', function () { if (ok.checked) { ok.classList.remove('is-invalid'); ok.setAttribute('aria-invalid', 'false'); } });
  document.getElementById('formaDlgBack').addEventListener('click', function () { dlg.close(); });
  dlg.addEventListener('close', function () { if (ack.value !== '1' && btn) btn.focus(); });
})();
</script>
<?php endif; ?>
<?php if ($done || $env['status'] === 'podpisana'): ?><script>(function(){var d=document.querySelector('.es-done');if(d&&window.innerWidth<992)d.focus();})();</script><?php endif; ?>
<?php if ($flashInCard): ?><script>(function () { var e = document.getElementById('signErr'); if (e) { e.scrollIntoView({ block: 'center' }); e.focus(); } })();</script><?php endif; ?>
<?php esignFoot();
