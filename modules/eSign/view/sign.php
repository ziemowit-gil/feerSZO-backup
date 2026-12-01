<?php
/**
 * modules/eSign/view/sign.php — strona podpisującego (Bootstrap). Zmienne: $token, $env, $me, $signers, $turn, $flash, $otpSent.
 */
require __DIR__ . '/_layout.php';
esignHead((string)$env['title']);
$u = fn(string $name) => route($name, ['token' => $token]);
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$final = $env['status'] === 'podpisana' && !empty($env['final_path']);
?>
<p class="text-body-secondary small mb-0">Dokument do podpisu dla: <b><?= h($me['name']) ?></b><?= $me['role_label'] !== '' ? ' (' . h($me['role_label']) . ')' : '' ?></p>
<h1 class="h3 mb-1"><?= h($env['title']) ?></h1>
<p class="text-body-secondary small">Wysłał(a): <?= h($env['created_by_name'] ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER')) ?>, <?= h($fmt($env['created_at'])) ?> · numer <?= h($env['public_code']) ?></p>

<?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

<?php if ($env['status'] !== 'w_toku'): ?>
  <div class="alert <?= $env['status'] === 'podpisana' ? 'alert-success' : 'alert-info' ?>" role="status">
    <?= $env['status'] === 'podpisana' ? 'Dokument podpisały wszystkie osoby.' : 'Ten dokument jest: ' . h(mb_strtolower(ESign::STATUSES[$env['status']] ?? $env['status'])) . '. Nie można go już podpisać.' ?>
  </div>
<?php elseif ($me['status'] === 'podpisal'): ?>
  <div class="alert alert-success" role="status">Podpisałeś(-aś) ten dokument <?= h($fmt($me['signed_at'])) ?>. Czekamy na pozostałe osoby.</div>
<?php elseif (!$turn): ?>
  <div class="alert alert-info" role="status">Na razie podpisują inne osoby. Wyślemy Ci wiadomość, gdy przyjdzie Twoja kolej.</div>
<?php endif; ?>

<section class="card mb-3" aria-labelledby="hDoc"><div class="card-body">
  <h2 id="hDoc" class="h5"><?= $final ? 'Podpisany dokument' : 'Treść dokumentu' ?></h2>
  <object class="es-pdf border rounded bg-white" data="<?= h($u('esign.pdf')) ?>#view=FitH" type="application/pdf" aria-label="Podgląd dokumentu PDF">
    <p class="p-3">Twoja przeglądarka nie pokazuje PDF na stronie. <a href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener">Otwórz dokument w nowej karcie</a>.</p>
  </object>
  <div class="d-flex flex-wrap gap-3 small mt-2">
    <a href="<?= h($u('esign.pdf')) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Otwórz w nowej karcie</a>
    <a href="<?= h($u('esign.pdf')) ?>?pobierz=1"><i class="bi bi-download" aria-hidden="true"></i> Pobierz PDF</a>
  </div>
</div></section>

<?php if ($turn): ?>
<section class="card mb-3 border-primary" id="kod" aria-labelledby="hSign"><div class="card-body">
  <h2 id="hSign" class="h5">Podpisz dokument</h2>
  <?php if (!$otpSent): ?>
    <p>Najpierw przeczytaj dokument. Potem wyślemy Ci jednorazowy kod <?= $me['auth'] === 'sms' ? 'SMS na numer <b>' . h(ESign::maskPhone((string)$me['phone'])) . '</b>' : 'na adres <b>' . h(ESign::maskEmail((string)$me['email'])) . '</b>' ?>. Wpisanie kodu to Twój podpis.</p>
    <form method="post" action="<?= h($u('esign.otp')) ?>"><?= Router::csrfField() ?>
      <button class="btn btn-primary btn-lg" type="submit"><i class="bi bi-send" aria-hidden="true"></i> Wyślij kod</button>
    </form>
  <?php else: ?>
    <form method="post" action="<?= h($u('esign.doSign')) ?>" novalidate><?= Router::csrfField() ?>
      <div class="form-check mb-1">
        <input class="form-check-input" type="checkbox" name="read" value="1" id="read" required aria-describedby="readHelp">
        <label class="form-check-label" for="read">Zapoznałem(-am) się z treścią dokumentu „<?= h($env['title']) ?>” i składam pod nim oświadczenie woli w formie dokumentowej.</label>
      </div>
      <div id="readHelp" class="form-text mb-3">Bez zaznaczenia podpis nie zostanie złożony.</div>
      <label class="form-label fw-semibold" for="code">Kod z <?= $me['auth'] === 'sms' ? 'SMS' : 'e-maila' ?></label>
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <input class="form-control es-code" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required aria-describedby="codeHelp">
        <button class="btn btn-primary btn-lg" type="submit"><i class="bi bi-pen" aria-hidden="true"></i> Podpisuję</button>
      </div>
      <div id="codeHelp" class="form-text">Kod ma 6 cyfr i jest ważny 10 minut.</div>
    </form>
    <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-3"><?= Router::csrfField() ?>
      <button class="btn btn-outline-primary btn-sm" type="submit">Nie dostałem(-am) kodu — wyślij ponownie</button>
    </form>
    <?php if ($me['auth'] === 'sms' && filter_var((string)$me['email'], FILTER_VALIDATE_EMAIL)): ?>
    <form method="post" action="<?= h($u('esign.otp')) ?>" class="mt-2"><?= Router::csrfField() ?><input type="hidden" name="kanal" value="email">
      <button class="btn btn-outline-secondary btn-sm" type="submit" aria-describedby="smsMailHelp"><i class="bi bi-envelope" aria-hidden="true"></i> SMS nie dochodzi — wyślij kod e-mailem</button>
      <div id="smsMailHelp" class="form-text">Kod przyjdzie na adres <?= h(ESign::maskEmail((string)$me['email'])) ?>. Kolejne kody też będą przychodzić e-mailem.</div>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</div></section>

<section class="card mb-3" id="odrzuc" aria-labelledby="hDecl"><div class="card-body">
  <details>
    <summary id="hDecl" class="fw-semibold link-danger">Nie zgadzam się z treścią — odrzuć dokument</summary>
    <form method="post" action="<?= h($u('esign.decline')) ?>" class="mt-3"><?= Router::csrfField() ?>
      <label class="form-label" for="reason">Dlaczego odrzucasz dokument?</label>
      <textarea class="form-control" id="reason" name="reason" rows="3" required aria-describedby="reasonHelp"></textarea>
      <div id="reasonHelp" class="form-text mb-2">Nadawca dostanie Twoje uzasadnienie. Po odrzuceniu nikt nie podpisze tego egzemplarza.</div>
      <button class="btn btn-outline-danger" type="submit">Odrzuć dokument</button>
    </form>
  </details>
</div></section>
<?php endif; ?>

<section class="card mb-3" aria-labelledby="hWho"><div class="card-body">
  <h2 id="hWho" class="h5">Osoby podpisujące</h2>
  <ul class="list-group list-group-flush">
    <?php foreach ($signers as $s): ?>
      <li class="list-group-item px-0 d-flex flex-wrap justify-content-between gap-2">
        <span><?= (int)$s['ord'] ?>. <?= h($s['name']) ?><?= $s['role_label'] !== '' ? ' <span class="text-body-secondary small">· ' . h($s['role_label']) . '</span>' : '' ?><?= (int)$s['id'] === (int)$me['id'] ? ' <span class="text-body-secondary small">(Ty)</span>' : '' ?></span>
        <span><?= esignTag((string)$s['status']) ?><?= $s['signed_at'] ? ' <span class="text-body-secondary small">' . h($fmt($s['signed_at'])) . '</span>' : '' ?></span>
      </li>
    <?php endforeach; ?>
  </ul>
  <p class="text-body-secondary small mt-2 mb-0">Ten sam numer = osoby podpisują równolegle; wyższy numer czeka na poprzednie. <a href="<?= h(ESign::verifyUrl((string)$env['public_code'])) ?>">Sprawdź dokument po numerze</a></p>
</div></section>
<?php esignFoot();
