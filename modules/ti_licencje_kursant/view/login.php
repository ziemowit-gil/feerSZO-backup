<?php
if (!isset($org)) { header('Location: /licencje/', true, 302); exit; }   // widok tylko przez router modułu
/**
 * modules/ti_licencje_kursant/view/login.php — logowanie do panelu licencji (jak Portal Kontrahenta): login „l” + 8 cyfr i hasło.
 * Zmienne: $org, $err, $old, $flash, $adminOn, $adminSzo, $adminMs (logowanie Administratora Licencji przez Microsoft 365 / SZO).
 */
$PAGE_TITLE = 'Logowanie do panelu licencji';
include __DIR__ . '/_top.php';
?>
<style>
  /* dwa panele (polecenie 2026-11-11, układ „panel usług” od 2026-12-01): po lewej, do czego służy panel (szary blok jak zakładka); po prawej logowanie */
  .lk-split { display: grid; grid-template-columns: 1fr; gap: 24px; }
  .lk-split > * { min-width: 0; }
  @media (min-width: 860px) { .lk-split { grid-template-columns: 1fr 1fr; align-items: stretch; } }
  .lk-intro { background: var(--pk-tab); color: var(--mt-ink); border: 1px solid #9a9a9a; box-shadow: 2px 2px 0 #b5b5b5; padding: 20px 22px; display: flex; flex-direction: column; }
  .lk-intro .lk-lead { font-size: .95rem; line-height: 1.55; margin: 0 0 12px; }
  .lk-intro ul { list-style: none; margin: 0 0 18px; padding: 0; }
  .lk-intro li { position: relative; padding: 5px 0 5px 18px; line-height: 1.5; font-size: .92rem; }
  .lk-intro li::before { content: ""; position: absolute; left: 4px; top: .9em; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
  .lk-intro .lk-help { margin-top: auto; font-size: .88rem; line-height: 1.55; color: var(--mt-muted); }
  .lk-intro .lk-help p { margin: 0; }
  html[data-contrast="high"] .lk-intro { border-color: #ffe600; box-shadow: none; }
  .lk-side .m-tile:first-child { border-top: 0; padding-top: 0; }
  .lk-side .m-tile:last-child { margin-bottom: 0; }
</style>
<div class="lk-split">
  <section class="lk-intro" aria-labelledby="lk-intro-h">
    <h1 class="m-title" id="lk-intro-h">Panel Licencji</h1>
    <p class="lk-lead">Tu masz w jednym miejscu programy i usługi, które dostajesz dzięki Fundacji FEER. Po zalogowaniu:</p>
    <ul>
      <li>sprawdzisz swoje licencje i konto Office, a gdy go nie masz, założysz je,</li>
      <li>złożysz wniosek o Office z aplikacjami na komputer albo Dysk Online,</li>
      <li>zapłacisz online albo przelewem, pobierzesz proformy i faktury, podepniesz kartę,</li>
      <li>zobaczysz swoje sprawy związane z licencjami i odpiszesz na nasze wiadomości.</li>
    </ul>
    <div class="lk-help">
      <p>Login przysyłamy e-mailem, a hasło SMS-em. Jeśli ich nie masz albo nie pamiętasz hasła, napisz do biura.</p>
    </div>
  </section>
  <div class="lk-side">
    <section class="m-tile" aria-labelledby="lk-login-h">
      <h2 class="m-head" id="lk-login-h">Zaloguj się</h2>
      <?php if ($err !== ''): ?><div class="pk-alert pk-alert-err" role="alert" id="blad"><?= h($err) ?></div><?php endif; ?>
      <form method="post" action="<?= h(route('lk.login.post')) ?>" novalidate>
        <?= Router::csrfField() ?>
        <div class="tw-mb-4"><label class="m-label" for="l-login">Twój numer w Panelu Licencji (litera l i 8 cyfr)</label>
          <input class="m-input tw-font-mono" id="l-login" name="login" value="<?= h($old) ?>" autocomplete="username" placeholder="l12345678" inputmode="text"<?= $err !== '' ? ' aria-invalid="true" aria-describedby="blad"' : '' ?>></div>
        <div class="tw-mb-4"><label class="m-label" for="l-pass">Hasło</label>
          <input class="m-input" type="password" id="l-pass" name="password" autocomplete="current-password"<?= $err !== '' ? ' aria-invalid="true" aria-describedby="blad"' : '' ?>></div>
        <button class="m-btn" type="submit">Zaloguj się</button>
      </form>
    </section>
    <section class="m-tile" aria-labelledby="adm-h">
      <h2 class="m-sect" id="adm-h">Logowanie dla kadry</h2>
      <?php if (!empty($adminOn)): ?>
        <p class="tw-text-sm tw-mb-2">Część administratora jest już otwarta.</p>
        <a class="m-btn" href="<?= h(route('lk.admin')) ?>">Przejdź do części administratora</a>
      <?php else: ?>
        <p class="tw-text-sm tw-mb-3">Dla osób z rolą Administrator Licencji w SZO. Logujesz się kontem służbowym w SZO, kluczem albo kodem jak co dzień, i wracasz tutaj.</p>
        <div class="tw-flex tw-flex-wrap tw-gap-2">
          <a class="m-btn" href="<?= h($adminMs) ?>">Zaloguj przez Microsoft 365</a>
          <a class="m-btn-ghost" href="<?= h($adminSzo) ?>">Zaloguj przez SZO</a>
        </div>
      <?php endif; ?>
    </section>
  </div>
</div>
<?php include __DIR__ . '/_bottom.php'; ?>
