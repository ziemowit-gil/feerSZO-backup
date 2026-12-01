<?php
/**
 * modules/dostep/view/index.php — „Odzyskaj dostęp” (/dostep). Jasny wygląd ekranów wejścia (auth_screen 'light', authUi.php).
 * Kroki: 1 dane → 2 kod → 3 konto (diagnoza + naprawa) → 4 logowanie przez FEER SSO.
 * WCAG: kroki z aria-current, błąd pod polem (.au-ferr role=alert + aria-invalid/aria-describedby), stan konta słowami
 * i ikoną (nie samym kolorem), fokus na nagłówku kroku po przeładowaniu.
 * Zmienne: $st, $p, $diag, $code, $channel, $flash, $field, $form, $done, $loggedIn.
 */
require_once dirname(__DIR__, 3) . '/includes/branding.php';
require_once dirname(__DIR__, 3) . '/includes/auth_screen.php';

$step = $done ? 4 : ($st['step'] === 'ready' ? 3 : ($st['step'] === 'code' ? 2 : 1));
$fErr = function (string $f) use ($field): string {
    if (($field['field'] ?? '') !== $f) return '';
    return '<p class="au-ferr" id="f-' . $f . '-err" role="alert"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i><span>' . h((string)$field['msg']) . '</span></p>';
};
$fAttr = function (string $f, string $hint = '') use ($field): string {
    $bad = ($field['field'] ?? '') === $f;
    $ids = trim($hint . ($bad ? ' f-' . $f . '-err' : ''));
    return ($bad ? ' aria-invalid="true"' : '') . ($ids !== '' ? ' aria-describedby="' . h($ids) . '"' : '');
};
$focusErr = ($field['field'] ?? '') !== '' ? 'f-' . $field['field'] : '';
$caps = [1 => 'Twoje dane', 2 => 'Kod', 3 => 'Konto', 4 => 'Logowanie'];
$ssoName = 'FEER SSO';
$ssoUrl = fn(string $login) => APP_URL . '/sso/logowanie' . ($login !== '' ? '?hint=' . rawurlencode($login) : '');

$szoTxt = [
    'ok' => ['ok', 'Aktywne.'],
    'none' => ['info', 'Nie masz konta w SZO. Wystarczy konto FEER SSO.'],
    'warden' => ['warn', 'Zawieszone za brak logowania.'],
    'blocked' => ['err', 'Wyłączone, np. po zakończeniu umowy. Odblokuje je Helpdesk IT.'],
];
$ssoTxt = [
    'ok' => ['ok', 'Działa, hasło jest ustawione.'],
    'none' => ['warn', 'Nie masz jeszcze konta. Założymy je z hasłem, które wybierzesz.'],
    'suspended' => ['warn', 'Zawieszone za brak logowania.'],
    'suspended_other' => ['err', 'Zawieszone przez administratora. Odblokuje je Helpdesk IT.'],
    'nopass' => ['warn', 'Brak hasła, np. po migracji.'],
    'initial' => ['warn', 'Hasło startowe od administratora.'],
    'initial_expired' => ['warn', 'Minął termin zmiany hasła startowego.'],
    'cloud_only' => ['ok', 'Działa konto w chmurze plików.'],
    'unknown' => ['err', 'Serwer logowania nie odpowiada. Spróbuj za kilka minut.'],
];
$ico = ['ok' => 'bi-check-circle-fill', 'info' => 'bi-info-circle-fill', 'warn' => 'bi-exclamation-triangle-fill', 'err' => 'bi-x-octagon-fill'];
$word = ['ok' => 'W porządku', 'info' => 'Informacja', 'warn' => 'Do zrobienia', 'err' => 'Wymaga Helpdesku'];

ob_start(); ?>
<style>
  .ds-state{list-style:none;margin:0 0 1.5rem;padding:0;display:grid;gap:.6rem}
  .ds-state li{display:flex;gap:.7rem;align-items:flex-start;padding:.75rem .9rem;border:1px solid var(--au-line2);border-left-width:4px;background:#fff}
  .ds-state li>i{font-size:1.2rem;line-height:1.3;flex-shrink:0}
  .ds-state .ds-k{display:block;font-size:.8rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--au-muted)}
  .ds-state li.ds-ok{border-left-color:var(--au-ok)} .ds-state li.ds-ok>i{color:var(--au-ok)}
  .ds-state li.ds-info{border-left-color:var(--au-acc)} .ds-state li.ds-info>i{color:var(--au-acc)}
  .ds-state li.ds-warn{border-left-color:var(--au-warn)} .ds-state li.ds-warn>i{color:var(--au-warn-ink)}
  .ds-state li.ds-err{border-left-color:var(--au-err)} .ds-state li.ds-err>i{color:var(--au-err)}
  .ds-login{font-size:1.1rem;font-weight:700;word-break:break-all}
  .ds-h2{font-size:1.15rem;font-weight:700;margin:1.5rem 0 .75rem;color:var(--au-ink)}
  .ds-steps{display:flex;gap:.25rem;margin:0 0 1.5rem;padding:0;list-style:none;counter-reset:ds}
  .ds-steps li{flex:1;display:flex;flex-direction:column;gap:.35rem;font-size:.8rem;line-height:1.3;color:var(--au-muted)}
  .ds-steps li::before{content:"";height:4px;background:var(--au-line2)}
  .ds-steps li.is-done::before{background:var(--au-acc)}
  .ds-steps li[aria-current="step"]{color:var(--au-ink);font-weight:700}
  .ds-steps li[aria-current="step"]::before{background:var(--au-brand)}
  .ds-imp{margin:1.5rem 0 0;padding:.8rem 1rem;border-left:4px solid var(--au-warn);background:var(--au-warn-bg);color:var(--au-warn-ink);font-size:.9rem;line-height:1.5}
  .ds-imp p{margin:.2rem 0}
  .ds-linkbtn{background:none;border:0;padding:0;font:inherit;color:var(--au-acc);text-decoration:underline;cursor:pointer;min-height:44px}
  .ds-linkbtn:hover{color:var(--au-acc-h)}
  .ds-row{display:flex;flex-wrap:wrap;gap:.25rem 1.25rem;align-items:center;margin:1rem 0 0}
  .au textarea.form-control{min-height:6rem}
</style>
<?php $head = ob_get_clean();

auth_screen_head(['title' => 'Odzyskaj dostęp', 'light' => true, 'width' => 560, 'main_id' => 'ds-main', 'account_buttons' => [], 'head_html' => $head]);
?>
<div class="ks-hero-ico" aria-hidden="true"><i class="bi bi-shield-lock-fill"></i></div>
<h1 class="ks-h1">Odzyskaj dostęp</h1>
<p class="ks-lead">Odblokujesz tu zawieszone konto, ustawisz hasło po migracji albo zamienisz hasło startowe na własne.</p>

<ol class="ds-steps" aria-label="Kroki">
  <?php foreach ($caps as $n => $cap): ?>
  <li class="<?= $n < $step ? 'is-done' : '' ?>"<?= $n === $step ? ' aria-current="step"' : '' ?>><span><span class="sr">Krok <?= $n ?> z 4: </span><?= h($cap) ?><?= $n < $step ? '<span class="sr"> (zrobione)</span>' : '' ?></span></li>
  <?php endforeach; ?>
</ol>

<?php if ($flash): ?>
<div class="l-alert l-alert-<?= h($flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'success' ? 'success' : 'info')) ?>" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>">
  <i class="bi <?= $flash['type'] === 'danger' ? 'bi-exclamation-triangle-fill' : ($flash['type'] === 'success' ? 'bi-check-circle-fill' : 'bi-info-circle-fill') ?>" aria-hidden="true"></i>
  <div><?= h($flash['msg']) ?></div>
</div>
<?php endif; ?>

<section id="krok" aria-labelledby="ds-step-h">
<?php if ($step === 1): ?>
  <h2 class="ds-h2" id="ds-step-h" tabindex="-1">Podaj swoje dane</h2>
  <?php if ($loggedIn): ?>
  <div class="l-alert l-alert-info" role="note"><i class="bi bi-info-circle-fill" aria-hidden="true"></i>
    <div>Jesteś zalogowany(-a) do SZO. Hasła zmienisz na stronie <a href="<?= h(APP_URL) ?>/nowehaslo">Nowe hasło</a>.</div></div>
  <?php endif; ?>
  <form method="post" action="<?= h(route('ds.ident')) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="ks-field">
      <label for="f-address">Adres służbowy albo e-mail konta</label>
      <input type="email" name="address" id="f-address" class="form-control" autocomplete="username" inputmode="email" required
             value="<?= h((string)($form['address'] ?? '')) ?>"<?= $fAttr('address', 'f-address-h') ?>>
      <p class="ks-fieldhint" id="f-address-h">Np. imie.nazwisko@feer.org.pl. Bez adresu w Fundacji wpisz e-mail, którym logujesz się do SZO.</p>
      <?= $fErr('address') ?>
    </div>
    <div class="ks-field">
      <label for="f-ident">Prywatny e-mail albo PESEL</label>
      <input type="text" name="ident" id="f-ident" class="form-control" autocomplete="off" required<?= $fAttr('ident', 'f-ident-h') ?>>
      <p class="ks-fieldhint" id="f-ident-h">Ten z umowy albo z konta SZO.</p>
      <?= $fErr('ident') ?>
    </div>
    <button type="submit" class="ks-btn ks-btn--primary"><i class="bi bi-send" aria-hidden="true"></i>Wyślij kod</button>
  </form>

<?php elseif ($step === 2): ?>
  <h2 class="ds-h2" id="ds-step-h" tabindex="-1">Wpisz kod potwierdzenia</h2>
  <p>Jeśli dane się zgadzają, wysłaliśmy 6-cyfrowy kod e-mailem albo SMS-em. Jest ważny 10 minut.</p>
  <form method="post" action="<?= h(route('ds.code')) ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="op" value="check">
    <div class="ks-field">
      <label for="f-code">Kod</label>
      <input type="text" name="code" id="f-code" class="form-control ks-otp" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required<?= $fAttr('code') ?>>
      <?= $fErr('code') ?>
    </div>
    <button type="submit" class="ks-btn ks-btn--primary"><i class="bi bi-check-lg" aria-hidden="true"></i>Potwierdź</button>
  </form>
  <div class="ds-row">
    <form method="post" action="<?= h(route('ds.code')) ?>"><?= csrf_field() ?><input type="hidden" name="op" value="resend">
      <button type="submit" class="ds-linkbtn"<?= ($code['canResendIn'] ?? 0) > 0 ? ' aria-describedby="ds-resend-h"' : '' ?>>Wyślij kod ponownie</button></form>
    <form method="post" action="<?= h(route('ds.code')) ?>"><?= csrf_field() ?><input type="hidden" name="op" value="restart">
      <button type="submit" class="ds-linkbtn">Popraw dane</button></form>
  </div>
  <?php if (($code['canResendIn'] ?? 0) > 0): ?><p class="ks-hint" id="ds-resend-h">Nowy kod możesz zamówić po minucie.</p><?php endif; ?>
  <p class="ks-note">Kod nie przychodzi? Sprawdź folder spam. Bez dostępu do e-maila i SMS-ów napisz do Helpdesku IT, a przyśle Ci jednorazowy link.</p>

<?php elseif ($step === 3): ?>
  <h2 class="ds-h2" id="ds-step-h" tabindex="-1">Twoje konto</h2>
  <?php if (!$p): ?>
    <div class="l-alert l-alert-danger" role="alert"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
      <div>Nie znaleźliśmy konta dla tych danych. Sprawdź adres i prywatny e-mail albo PESEL. Jeśli wszystko się zgadza, napisz do Helpdesku IT.</div></div>
    <form method="post" action="<?= h(route('ds.code')) ?>"><?= csrf_field() ?><input type="hidden" name="op" value="restart">
      <button type="submit" class="ks-btn ks-btn--ghost">Wpisz dane jeszcze raz</button></form>
  <?php elseif (!$diag): ?>
    <div class="l-alert l-alert-danger" role="alert"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
      <div>Nie udało się sprawdzić konta. Odśwież stronę za chwilę.</div></div>
  <?php else: ?>
    <?php if ($channel !== ''): ?><p class="ks-hint">Potwierdzone: <?= h($channel) ?>.</p><?php endif; ?>
    <p>Login do FEER SSO, SZO i chmury:<br><span class="ds-login"><?= h($diag['login']) ?></span></p>
    <ul class="ds-state">
      <?php foreach ([['SZO', $szoTxt[$diag['szo']] ?? null], [$ssoName . ' (logowanie jednokrotne i chmura)', $ssoTxt[$diag['sso']] ?? null]] as [$k, $t]): if (!$t) continue; ?>
      <li class="ds-<?= h($t[0]) ?>"><i class="bi <?= h($ico[$t[0]]) ?>" aria-hidden="true"></i>
        <div><span class="ds-k"><?= h($k) ?> · <?= h($word[$t[0]]) ?></span><?= h($t[1]) ?></div></li>
      <?php endforeach; ?>
      <?php if ($diag['mailbox'] !== ''): ?>
      <li class="ds-info"><i class="bi bi-envelope-fill" aria-hidden="true"></i>
        <div><span class="ds-k">Poczta <?= h($diag['mailbox']) ?></span>Ma osobne hasło. Zmienisz je na stronie <a href="<?= h(APP_URL) ?>/nowehaslo">Nowe hasło</a>.</div></li>
      <?php endif; ?>
    </ul>

    <?php if ($diag['helpdesk']): ?>
      <h3 class="ds-h2">Prośba do Helpdesku IT</h3>
      <form method="post" action="<?= h(route('ds.helpdesk')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="ks-field">
          <label for="f-note">Wiadomość (nieobowiązkowa)</label>
          <textarea name="note" id="f-note" class="form-control" maxlength="1000" aria-describedby="f-note-h"></textarea>
          <p class="ks-fieldhint" id="f-note-h">Np. że masz nową umowę albo do czego potrzebujesz dostępu.</p>
        </div>
        <button type="submit" class="ks-btn ks-btn--primary"><i class="bi bi-life-preserver" aria-hidden="true"></i>Wyślij prośbę</button>
      </form>
    <?php elseif ($diag['sso'] === 'unknown'): ?>
      <a class="ks-btn ks-btn--ghost" href="<?= h(route('ds.index')) ?>#krok"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i>Sprawdź ponownie</a>
    <?php elseif ($diag['canFix']): ?>
      <?php
        $acts = $diag['actions'];
        $react = in_array('reactivate', $acts, true);
        $need = $diag['needPassword'];
        $optional = !$need;   // konto działa albo wystarczy odblokować — hasło można zmienić przy okazji
        $btn = $react ? ($need ? 'Odblokuj konto i ustaw hasło' : 'Odblokuj konto') : (in_array('create', $acts, true) ? 'Załóż konto i ustaw hasło' : 'Ustaw hasło');
      ?>
      <form method="post" action="<?= h(route('ds.repair')) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($optional): ?>
          <h3 class="ds-h2"><?= $react ? 'Odblokuj konto' : 'Zmień hasło' ?></h3>
          <p>Nowe hasło wpisz tylko wtedy, gdy nie pamiętasz obecnego.</p>
        <?php else: ?>
          <h3 class="ds-h2">Ustaw hasło <?= h($ssoName) ?></h3>
        <?php endif; ?>
        <div class="ks-field">
          <label for="f-pw1">Nowe hasło</label>
          <div class="pass-wrap">
            <input type="password" name="pw1" id="f-pw1" class="form-control" autocomplete="new-password"<?= $optional ? '' : ' required' ?><?= $fAttr('pw1', 'f-pw-h') ?>>
            <button type="button" class="pass-toggle" aria-label="Pokaż hasło" aria-pressed="false" aria-controls="f-pw1" onclick="togglePass('f-pw1', this)"><i class="bi bi-eye" aria-hidden="true"></i></button>
          </div>
          <p class="ks-fieldhint" id="f-pw-h">Co najmniej <?= NoweHaslo::MIN_LEN ?> znaków, małe i wielkie litery oraz cyfry. Bez imienia, nazwiska i loginu, inne niż do poczty.</p>
          <?= $fErr('pw1') ?>
        </div>
        <div class="ks-field">
          <label for="f-pw2">Powtórz hasło</label>
          <div class="pass-wrap">
            <input type="password" name="pw2" id="f-pw2" class="form-control" autocomplete="new-password"<?= $optional ? '' : ' required' ?><?= $fAttr('pw2') ?>>
            <button type="button" class="pass-toggle" aria-label="Pokaż hasło" aria-pressed="false" aria-controls="f-pw2" onclick="togglePass('f-pw2', this)"><i class="bi bi-eye" aria-hidden="true"></i></button>
          </div>
          <?= $fErr('pw2') ?>
        </div>
        <button type="submit" class="ks-btn ks-btn--primary"><i class="bi bi-unlock-fill" aria-hidden="true"></i><?= h($react || $need ? $btn : 'Ustaw nowe hasło') ?></button>
      </form>
      <?php if (!$acts): ?>
        <a class="ks-btn ks-btn--ghost" href="<?= h($ssoUrl($diag['login'])) ?>"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>Zaloguj się przez <?= h($ssoName) ?></a>
      <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
  <form method="post" action="<?= h(route('ds.end')) ?>" class="ds-row"><?= csrf_field() ?><button type="submit" class="ds-linkbtn">Zakończ</button></form>

<?php else: ?>
  <h2 class="ds-h2" id="ds-step-h" tabindex="-1">Gotowe</h2>
  <div class="l-alert l-alert-success" role="status"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><div><?= h($done['msg']) ?></div></div>
  <p>Login:<br><span class="ds-login"><?= h($done['login']) ?></span></p>
  <a class="ks-btn ks-btn--primary" href="<?= h($ssoUrl((string)$done['login'])) ?>"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>Zaloguj się przez <?= h($ssoName) ?></a>
  <p class="ks-note">Ten sam login i hasło działają w SZO, chmurze plików i innych aplikacjach Fundacji. Poczta ma osobne hasło.</p>
<?php endif; ?>
</section>

<div class="ds-imp" role="note">
  <p>Nikt z Fundacji nie poprosi Cię o kod ani o hasło.</p>
</div>
<div class="au-links"><a href="<?= h(APP_URL) ?>/auth/login.php"><i class="bi bi-arrow-left" aria-hidden="true"></i>Wróć do logowania</a></div>

<script>
(function(){
  var id = <?= json_encode($focusErr) ?>;
  var el = id ? document.getElementById(id) : (location.hash === '#krok' ? document.getElementById('ds-step-h') : null);
  if (el) el.focus();
})();
</script>
<?php
auth_screen_foot(['no_new_tiles' => true]);
