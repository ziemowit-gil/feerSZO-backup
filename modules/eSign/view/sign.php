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
$canCorrect = $correct && $env['status'] === 'w_toku' && !in_array($me['status'], ['czeka', 'odrzucil'], true);

// kroki: [etykieta, stan: done|current|next]
$steps = [];
$steps[] = [$canCorrect ? 'Sprawdź dane i przeczytaj dokument' : 'Przeczytaj dokument', $done || $otpSent ? 'done' : ($active ? 'current' : 'next')];
$steps[] = ['Wyślij kod', $done || $otpSent ? 'done' : 'next'];
$steps[] = ['Podpisz kodem', $done ? 'done' : ($active && $otpSent ? 'current' : 'next')];
$stateTxt = ['done' => 'zrobione', 'current' => 'bieżący krok', 'next' => 'następny'];
?>
<?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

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

      <section class="card mb-3 border-primary" id="kod" aria-labelledby="hAct"><div class="card-body">
        <h2 id="hAct" class="es-label"><?= $active ? 'Bieżący krok' : 'Stan' ?></h2>
        <?php if ($env['status'] !== 'w_toku'): ?>
          <p class="mb-0 small"><?= $env['status'] === 'podpisana' ? 'Dokument podpisały wszystkie osoby. Podpisany plik pobierzesz niżej.' : 'Ten dokument jest: ' . h(mb_strtolower(ESign::STATUSES[$env['status']] ?? $env['status'])) . '. Nie można go już podpisać.' ?></p>
        <?php elseif ($done): ?>
          <p class="mb-0 small">Podpisałeś(-aś) <?= h($fmt($me['signed_at'])) ?>. Gdy podpiszą pozostałe osoby, dostaniesz e-mailem podpisany dokument.</p>
        <?php elseif (!$turn): ?>
          <p class="mb-0 small">Na razie podpisują inne osoby. Wyślemy Ci wiadomość, gdy przyjdzie Twoja kolej.</p>
        <?php elseif (!$otpSent): ?>
          <p class="small">Sprawdź dane i przeczytaj dokument obok. Potem wyślemy Ci jednorazowy kod <?= $me['auth'] === 'sms' ? 'SMS na numer ' . h(ESign::maskPhone((string)$me['phone'])) : 'e-mailem na adres ' . h(ESign::maskEmail((string)$me['email'])) ?>.</p>
          <form method="post" action="<?= h($u('esign.otp')) ?>"><?= Router::csrfField() ?>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-send" aria-hidden="true"></i> Wyślij kod</button>
          </form>
        <?php else: ?>
          <form method="post" action="<?= h($u('esign.doSign')) ?>" novalidate><?= Router::csrfField() ?>
            <div class="form-check mb-1">
              <input class="form-check-input" type="checkbox" name="read" value="1" id="read" required aria-describedby="readHelp">
              <label class="form-check-label small" for="read">Zapoznałem(-am) się z treścią dokumentu i składam pod nim oświadczenie woli w formie dokumentowej.</label>
            </div>
            <div id="readHelp" class="form-text mb-2">Bez zaznaczenia podpis nie zostanie złożony.</div>
            <label class="form-label fw-semibold small" for="code">Kod z <?= $me['auth'] === 'sms' ? 'SMS' : 'e-maila' ?></label>
            <input class="form-control es-code mb-1" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required aria-describedby="codeHelp">
            <div id="codeHelp" class="form-text mb-2">6 cyfr, ważny 10 minut.</div>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-pen" aria-hidden="true"></i> Podpisuję</button>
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
<?php esignFoot();
