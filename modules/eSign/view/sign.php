<?php
/**
 * modules/eSign/view/sign.php — strona podpisującego w układzie jak w Autenti (Bootstrap): po lewej dokument na całą wysokość,
 * po prawej panel z krokami (przeczytaj → kod → podpisz), „Koryguj”, podpisującymi i odrzuceniem. Na telefonie panel pod dokumentem.
 * Zmienne: $token, $env, $me, $signers, $turn, $flash, $otpSent, $correct (dostawca korekty albo null).
 */
require __DIR__ . '/_layout.php';
esignHead((string)$env['title'], true);
$u = fn(string $name) => route($name, ['token' => $token]);
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$final = $env['status'] === 'podpisana' && !empty($env['final_path']);
$done = $me['status'] === 'podpisal';
$canCorrect = $correct && $env['status'] === 'w_toku' && !in_array($me['status'], ['czeka', 'odrzucil'], true);
$step = $done ? 4 : (!$turn ? 0 : ($otpSent ? 3 : 2));
$cls = fn(int $n) => $step > $n ? 'ok' : ($step === $n ? 'on' : '');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div>
    <h1 class="h4 mb-1"><?= h($env['title']) ?></h1>
    <p class="text-body-secondary small mb-0">Od: <?= h($env['created_by_name'] ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER')) ?>, <?= h($fmt($env['created_at'])) ?> · numer <?= h($env['public_code']) ?>
      · dla: <b><?= h($me['name']) ?></b><?= $me['role_label'] !== '' ? ' (' . h($me['role_label']) . ')' : '' ?></p>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary btn-sm" href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Otwórz</a>
    <a class="btn btn-outline-secondary btn-sm" href="<?= h($u('esign.pdf')) ?>?pobierz=1"><i class="bi bi-download" aria-hidden="true"></i> Pobierz PDF</a>
  </div>
</div>

<?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

<div class="row g-3">
  <div class="col-lg-8 order-2 order-lg-1">
    <section aria-labelledby="hDoc">
      <h2 id="hDoc" class="visually-hidden"><?= $final ? 'Podpisany dokument' : 'Treść dokumentu' ?></h2>
      <object class="es-doc w-100 border rounded bg-white shadow-sm" data="<?= h($u('esign.pdf')) ?>#view=FitH" type="application/pdf" aria-label="Dokument PDF do przeczytania">
        <div class="p-4">Twoja przeglądarka nie pokazuje PDF na stronie. <a href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener">Otwórz dokument w nowej karcie</a>.</div>
      </object>
    </section>
  </div>

  <div class="col-lg-4 order-1 order-lg-2">
    <aside class="es-side" aria-label="Podpis">
      <section class="card shadow-sm mb-3 border-primary" id="kod" aria-labelledby="hSign"><div class="card-body">
        <h2 id="hSign" class="h5"><?= $final ? 'Dokument podpisany' : ($done ? 'Podpisałeś(-aś)' : 'Twój podpis') ?></h2>

        <?php if ($env['status'] !== 'w_toku'): ?>
          <p class="mb-0"><?= $env['status'] === 'podpisana' ? 'Dokument podpisały wszystkie osoby. Podpisany plik możesz pobrać przyciskiem „Pobierz PDF”.' : 'Ten dokument jest: ' . h(mb_strtolower(ESign::STATUSES[$env['status']] ?? $env['status'])) . '. Nie można go już podpisać.' ?></p>
        <?php elseif ($done): ?>
          <p class="mb-0">Podpis złożony <?= h($fmt($me['signed_at'])) ?>. Gdy podpiszą pozostałe osoby, dostaniesz e-mailem podpisany dokument.</p>
        <?php elseif (!$turn): ?>
          <p class="mb-0">Na razie podpisują inne osoby. Wyślemy Ci wiadomość, gdy przyjdzie Twoja kolej.</p>
        <?php else: ?>
          <ol class="es-steps mb-3">
            <li class="<?= $cls(1) ?> ok"><span class="n" aria-hidden="true">1</span><span>Przeczytaj dokument obok.</span></li>
            <li class="<?= $cls(2) ?>"><span class="n" aria-hidden="true">2</span><span>Wyślij sobie kod <?= $me['auth'] === 'sms' ? 'SMS na numer ' . h(ESign::maskPhone((string)$me['phone'])) : 'e-mailem na adres ' . h(ESign::maskEmail((string)$me['email'])) ?>.</span></li>
            <li class="<?= $cls(3) ?>"><span class="n" aria-hidden="true">3</span><span>Wpisz kod i kliknij „Podpisuję”.</span></li>
          </ol>
          <?php if (!$otpSent): ?>
            <form method="post" action="<?= h($u('esign.otp')) ?>"><?= Router::csrfField() ?>
              <button class="btn btn-primary btn-lg w-100" type="submit"><i class="bi bi-send" aria-hidden="true"></i> Wyślij kod</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= h($u('esign.doSign')) ?>" novalidate><?= Router::csrfField() ?>
              <div class="form-check mb-1">
                <input class="form-check-input" type="checkbox" name="read" value="1" id="read" required aria-describedby="readHelp">
                <label class="form-check-label" for="read">Zapoznałem(-am) się z treścią dokumentu i składam pod nim oświadczenie woli w formie dokumentowej.</label>
              </div>
              <div id="readHelp" class="form-text mb-3">Bez zaznaczenia podpis nie zostanie złożony.</div>
              <label class="form-label fw-semibold" for="code">Kod z <?= $me['auth'] === 'sms' ? 'SMS' : 'e-maila' ?></label>
              <input class="form-control es-code mb-1" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required aria-describedby="codeHelp">
              <div id="codeHelp" class="form-text mb-3">6 cyfr, ważny 10 minut.</div>
              <button class="btn btn-primary btn-lg w-100" type="submit"><i class="bi bi-pen" aria-hidden="true"></i> Podpisuję</button>
            </form>
            <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-3"><?= Router::csrfField() ?>
              <button class="btn btn-link btn-sm p-0" type="submit">Nie dostałem(-am) kodu — wyślij ponownie</button>
            </form>
            <?php if ($me['auth'] === 'sms' && filter_var((string)$me['email'], FILTER_VALIDATE_EMAIL)): ?>
            <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-1"><?= Router::csrfField() ?><input type="hidden" name="kanal" value="email">
              <button class="btn btn-link btn-sm p-0" type="submit" aria-describedby="smsMailHelp">SMS nie dochodzi — wyślij kod e-mailem</button>
              <div id="smsMailHelp" class="form-text">Kod przyjdzie na adres <?= h(ESign::maskEmail((string)$me['email'])) ?>.</div>
            </form>
            <?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>
      </div></section>

      <?php if ($canCorrect): ?>
      <section class="card shadow-sm mb-3" aria-labelledby="hFix"><div class="card-body">
        <h2 id="hFix" class="h6"><?= h($correct['title']) ?> się nie zgadzają?</h2>
        <p class="small text-body-secondary mb-2">Popraw je przed podpisem. Powstanie nowa wersja dokumentu i wszyscy podpiszą ją od nowa.</p>
        <a class="btn btn-outline-primary btn-sm" href="<?= h($u('esign.correct')) ?>"><i class="bi bi-pencil-square" aria-hidden="true"></i> Koryguj</a>
      </div></section>
      <?php endif; ?>

      <section class="card shadow-sm mb-3" aria-labelledby="hWho"><div class="card-body">
        <h2 id="hWho" class="h6">Osoby podpisujące</h2>
        <ul class="list-group list-group-flush">
          <?php foreach ($signers as $s): ?>
            <li class="list-group-item px-0">
              <div class="d-flex justify-content-between gap-2"><span><?= (int)$s['ord'] ?>. <?= h($s['name']) ?><?= (int)$s['id'] === (int)$me['id'] ? ' <span class="text-body-secondary small">(Ty)</span>' : '' ?></span><?= esignTag((string)$s['status']) ?></div>
              <?php if ($s['role_label'] !== '' || $s['signed_at']): ?><div class="small text-body-secondary"><?= h($s['role_label']) ?><?= $s['role_label'] !== '' && $s['signed_at'] ? ' · ' : '' ?><?= $s['signed_at'] ? h($fmt($s['signed_at'])) : '' ?></div><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <p class="text-body-secondary small mt-2 mb-0">Ten sam numer = podpis równoległy; wyższy numer czeka na poprzednie. <a href="<?= h(ESign::verifyUrl((string)$env['public_code'])) ?>">Sprawdź dokument</a></p>
      </div></section>

      <?php if ($turn): ?>
      <section class="card shadow-sm mb-3" id="odrzuc" aria-labelledby="hDecl"><div class="card-body">
        <details>
          <summary id="hDecl" class="fw-semibold link-danger">Odrzuć dokument</summary>
          <form method="post" action="<?= h($u('esign.decline')) ?>" class="mt-3"><?= Router::csrfField() ?>
            <label class="form-label" for="reason">Dlaczego odrzucasz dokument?</label>
            <textarea class="form-control" id="reason" name="reason" rows="3" required aria-describedby="reasonHelp"></textarea>
            <div id="reasonHelp" class="form-text mb-2">Nadawca dostanie Twoje uzasadnienie. Jeśli chodzi tylko o błędne dane, użyj „Koryguj”.</div>
            <button class="btn btn-outline-danger btn-sm" type="submit">Odrzuć dokument</button>
          </form>
        </details>
      </div></section>
      <?php endif; ?>
    </aside>
  </div>
</div>
<?php esignFoot();
