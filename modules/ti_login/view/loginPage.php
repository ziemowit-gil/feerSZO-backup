<?php
/**
 * modules/ti_login/view/loginPage.php — wspólna strona logowania TI (szata METRO portalu TI, modules/ti/view/portal).
 * Jeden formularz „login + hasło” dla uczestników, rodziców/opiekunów, osób upoważnionych i kadry; rodzaj konta
 * rozpoznaje TiLogin. Drugi widok: wybór panelu, gdy ten sam login i hasło pasują do kilku kont. Trzeci: wpisanie kodu
 * z SMS-a (tymczasowe logowanie samym loginem, TiLoginSms, gdy $smsOn).
 *
 * Wejście: $view ('form'|'choice'|'code'), $error, $notice, $login, $hint (tab ze starych adresów), $choiceItems, $choiceNonce,
 *          $formAction, $officeUrl, $pfronOn, $naborOn, $TI_BASE, $smsOn, $ssoOn, $ssoUrl.
 * Logowanie jednokrotne (2026-11-14 „pozwól już na jednokrotne albo logowanie kursanta”, $ssoOn): kadra wchodzi przyciskiem
 * na górze (mostek dydaktyk/sso_enter.php), formularz niżej jest dla uczestnika, rodzica i osoby upoważnionej. Kadra może nadal
 * wpisać w nim adres e-mail (kod SMS dla prowadzącego z umową); administratorzy logują się przez SSO (Microsoft 365 tylko, gdy SSO wyłączone).
 */
$smsOn = !empty($smsOn);
$ssoOn = !empty($ssoOn) && !empty($ssoUrl);
$_lpOrg = (string)(org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER'));
$_lpBase = rtrim((string)(parse_url(APP_URL, PHP_URL_PATH) ?? ''), '/');
$_lpTiles = [TiLogin::STUDENT => '#0f6fa8', TiLogin::PARENT => '#00a300', TiLogin::AUTHP => '#7e3878', TiLogin::STAFF => '#1d1d1d'];
?><!DOCTYPE html>
<?php
// Portal beneficjenta (CRM) — ta strona jest wspólnym logowaniem dla uczestników wszystkich działań, nie tylko TI
$_lpPortal = (string)(db_one("SELECT value FROM settings WHERE key_='crm_portal_enabled'")['value'] ?? '') === '1';
?>
<html lang="pl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(($view === 'choice' ? 'Wybierz panel' : ($view === 'code' ? 'Kod z SMS-a' : 'Logowanie')) . ($_lpPortal ? ': portal beneficjenta, panel kursanta i dydaktyka, ' : ': panel kursanta i dydaktyka, ') . $_lpOrg) ?></title>
<meta name="robots" content="noindex,nofollow">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<?php include dirname(__DIR__, 2) . '/ti/view/portal/_style.php'; ?>
<style>
  .lp-lead { font-size: 1.08rem; margin: -.3rem 0 1.4rem; color: var(--pp-muted); max-width: 46rem; }
  .lp-row { display: flex; align-items: flex-start; gap: 1rem; }
  .lp-row > :first-child { flex: 1 1 auto; min-width: 0; }
  .lp-sec { display: flex; align-items: center; gap: .6rem; max-width: 12rem; background: var(--pp-bg); padding: .45rem .6rem; }
  .lp-sec[hidden] { display: none; }
  .lp-sec-img { width: 56px; height: 56px; flex-shrink: 0; }
  .lp-help { font-size: .95rem; color: var(--pp-muted); margin: .4rem 0 0; }
  .lp-office { border-left: 5px solid var(--pp-blue); background: #e8f2f9; padding: .75rem 1rem; margin: 0 0 1.35rem; }
  .lp-office[hidden] { display: none; }
  .lp-pass { position: relative; }
  .lp-pass .pp-input { padding-right: 3.2rem; }
  .lp-pass-btn { position: absolute; right: 2px; top: 2px; bottom: 2px; width: 3rem; border: 0; background: #fff; font-size: 1.15rem; cursor: pointer; }
  .lp-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .8rem 1.2rem; }
  .lp-ms { display: inline-flex; align-items: center; gap: .5rem; min-height: 48px; padding: .55rem 1.3rem; background: #fff; color: var(--pp-ink) !important;
           border: 2px solid var(--pp-ink); font-weight: 600; text-decoration: none; }
  .lp-ms:hover { background: var(--pp-bg); }
  .lp-or { display: flex; align-items: center; gap: .8rem; margin: 1.6rem 0 1rem; color: var(--pp-muted); font-size: .95rem; }
  .lp-or::before, .lp-or::after { content: ""; flex: 1; border-top: 1px solid var(--pp-line); }
  .lp-more { margin-top: 1.6rem; border-top: 1px solid var(--pp-line); padding-top: 1rem; }
  .lp-more > summary { cursor: pointer; font-weight: 600; color: #0b5f91; min-height: 44px; display: flex; align-items: center; }
  .lp-more ul { list-style: none; padding: 0; margin: .5rem 0 0; display: grid; gap: .5rem; }
  .lp-more a, .lp-more button.lp-link { display: flex; align-items: center; gap: .6rem; min-height: 44px; padding: .5rem .8rem; border: 1px solid var(--pp-line);
                                         background: #fff; color: var(--pp-ink) !important; text-decoration: none; font: inherit; text-align: left; width: 100%; cursor: pointer; }
  .lp-more a:hover, .lp-more button.lp-link:hover { border-color: var(--pp-blue); }
  .lp-more .bi { font-size: 1.2rem; color: var(--pp-blue); }
  .lp-kinds { list-style: none; padding: 0; margin: .4rem 0 0; }
  .lp-kinds li { padding: .45rem 0; border-top: 1px solid #374151; }
  .lp-kinds li:first-child { border-top: 0; }
  .lp-kinds code { color: #fde68a; font-size: .95rem; }
  /* Wybór panelu — kafle METRO */
  .lp-tiles { list-style: none; padding: 0; margin: 0 0 1.5rem; display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .75rem; }
  .lp-tile { display: flex; flex-direction: column; justify-content: space-between; gap: .9rem; width: 100%; min-height: 128px; padding: 1rem 1.1rem; border: 0;
             color: #fff; text-align: left; font: inherit; cursor: pointer; }
  .lp-tile:hover { filter: brightness(.9); }
  .lp-tile .bi { font-size: 2rem; }
  .lp-tile-t { display: block; font-size: 1.15rem; font-weight: 600; }
  .lp-tile-d { display: block; font-size: .92rem; opacity: .92; }
  /* Kod z SMS-a (tymczasowe logowanie samym loginem) */
  .lp-sms { border-left: 5px solid var(--pp-blue); background: #e8f2f9; padding: .75rem 1rem; margin: 0 0 1.35rem; }
  .lp-code { max-width: 12rem; font-size: 1.5rem; letter-spacing: .3em; font-variant-numeric: tabular-nums; }
  .lp-linkbtn { background: none; border: 0; padding: 0; min-height: 44px; font: inherit; color: #0b5f91; text-decoration: underline; cursor: pointer; }
  .lp-linkbtn:hover { color: #084466; }
  /* 2026-11-14 („prostszy, podobny do Logto”, „tak samo ti.feer.org.pl”): jedna wąska kolumna, kolor #1e6dff jak logowanie SZO.
     Biały na #1e6dff = 4,48:1, więc napis przycisku duży i pogrubiony (WCAG: duży tekst wymaga 3:1). */
  .lp-one { max-width: 28rem; margin: 0 auto; }
  .lp-one > .pp-h1, .lp-one > .lp-lead { text-align: center; }
  .lp-one .lp-lead { margin: -.3rem auto 1.4rem; }
  .lp-one .pp-input { width: 100%; }
  .lp-one .pp-submit { width: 100%; min-height: 50px; background: #1e6dff; border-color: #1e6dff; color: #fff; font-size: 1.2rem; font-weight: 700; }
  .lp-one .pp-submit:hover { background: #1559e0; border-color: #1559e0; }
  .lp-one .lp-actions { display: block; }
  .lp-one .lp-ms { width: 100%; justify-content: center; }
  .lp-one .lp-row { flex-wrap: wrap; }
  .lp-kinds2 { margin: .5rem 0 0; padding-left: 1.2rem; }
  .lp-kinds2 li { margin: 0 0 .35rem; }
  .lp-imp { margin: 1.5rem 0 0; padding: .85rem 1rem; background: #fffbeb; border: 2px solid #b45309; font-size: .95rem; line-height: 1.5; }
  .lp-imp p { margin: 0 0 .35rem; } .lp-imp p:last-child { margin: 0; }
  .lp-imp-h { font-size: .8rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #78350f; }
  .lp-new { margin: 1.25rem 0 0; text-align: center; }
  /* Logowanie jednokrotne kadry: ten sam kolor i rozmiar co „Zaloguj się” (biały na #1e6dff tylko dużym, pogrubionym tekstem) */
  .lp-sso { display: flex; align-items: center; justify-content: center; gap: .55rem; width: 100%; min-height: 50px; padding: .55rem 1rem;
            background: #1e6dff; border: 2px solid #1e6dff; color: #fff !important; font-size: 1.2rem; font-weight: 700; text-decoration: none; }
  .lp-sso:hover { background: #1559e0; border-color: #1559e0; }
  .lp-sso-h { text-align: center; }
  /* 2026-12-05 („szybka przeróbka na nowy wygląd”): czcionka i kolory jak Portal beneficjenta / nowy panel prowadzącego */
  @font-face { font-family:"Montserrat"; font-style:normal; font-weight:400 500; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Regular.ttf") format("truetype"); }
  @font-face { font-family:"Montserrat"; font-style:normal; font-weight:600 800; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Bold.ttf") format("truetype"); }
  body.pp, body.pp .pp-input, body.pp button, body.pp .btn { font-family: Montserrat, system-ui, -apple-system, "Segoe UI", sans-serif; }
  body.pp { color: #1D1D1A; }
  .pp-top img { max-height: 44px; width: auto; }
  .lp-one .pp-h1 { font-weight: 700; letter-spacing: -.01em; }
  .lp-one .pp-input { border: 1px solid #8A93A0 !important; min-height: 3rem; }
  .lp-one .pp-input:focus { border-color: #0B4FD9 !important; box-shadow: 0 0 0 3px rgba(11,79,217,.25) !important; outline: 0; }
  .lp-one .pp-submit, .lp-sso { background: #0B4FD9 !important; border-color: #0B4FD9 !important; }
  .lp-one .pp-submit:hover, .lp-sso:hover { background: #08307E !important; border-color: #08307E !important; }
  .lp-alt, .lp-more a { color: #0B4FD9; }
  /* 2026-12-03 („zmień layout, uprość logowanie”): jasne tło bez zdjęcia, jedna wąska karta, jeden formularz. */
  body.pp { background: #F3F5F8; }
  .pp-top { background: #fff; border-bottom: 1px solid #D9DDE3; }
  #pp-main { border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.08); border: 1px solid #D9DDE3; max-width: 32rem !important; margin-left: auto; margin-right: auto; }
  .lp-one .pp-h1 { font-size: 1.75rem; }
  .lp-help { color: #4B5563; }
  .lp-alt { display: block; margin: 1.1rem 0 0; text-align: center; font-weight: 600; }
  .lp-where { background: #FFF7E6; border-left: 4px solid #EA8F00; border-radius: 0 8px 8px 0; padding: .8rem 1rem; margin: 0 0 1.25rem; font-size: .95rem; color: #1D1D1A; }
  .lp-where-h { font-weight: 700; margin: 0 0 .25rem; }
  html.pp-contrast .lp-where { background: #000; color: #ffd400; border-color: #ffd400; }
  .lp-note { font-size: .9rem; color: #4B5563; margin: 1.25rem 0 0; }
  .lp-more summary { min-height: 44px; display: flex; align-items: center; cursor: pointer; }
  .lp-more li { margin: .35rem 0; }
  @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
  .lp-one .pp-input, .lp-pass-btn, .lp-ms, .lp-sso, .lp-one .pp-submit, .pp-error, .pp-ok, .lp-sms, .lp-office, .lp-imp, .lp-more a, .lp-more button.lp-link, .lp-tile { border-radius: 8px !important; }
  .lp-pass-btn { right: 3px; top: 3px; bottom: 3px; }
  .pp-foot-links a { color: #e2e8f0; } .pp-foot-links a:hover { color: #fff; }
  body.pp > div.pp-wrap { color: #cbd5e1 !important; }
  html.pp-contrast body.pp { background: #000; }
  html.pp-contrast .pp-foot-links a, html.pp-contrast body.pp > div.pp-wrap { color: #ffd400 !important; }
</style>
</head>
<body class="pp">
<?php
$ppTitle = $_lpPortal ? 'Portal beneficjenta' : 'Panel kursanta / dydaktyka';   // nazwa wg polecenia 2026-11-14 „Panel TI = Panel kursanta / dydaktyka”
 $ppOrg = $_lpOrg; $ppCrumb = 'Logowanie'; $_lpLf = basename((string)org_setting('org_logo')); $ppLogo = $_lpLf !== '' && is_file(dirname(__DIR__, 3) . '/assets/logo/' . $_lpLf) ? APP_URL . '/assets/logo/' . rawurlencode($_lpLf) : '';   // kolorowe logo na białym pasku (jak Portal beneficjenta) $ppLoginUrl = $formAction; $ppAccount = null; $ppHideAuth = true;
include dirname(__DIR__, 2) . '/ti/view/portal/_header.php';
?>
<main id="pp-main" class="pp-wrap" tabindex="-1">
<?php if ($view === 'choice'): ?>
  <h1 class="pp-h1">Wybierz panel</h1>
  <p class="lp-lead">Ten login i hasło pasują do kilku kont. Wybierz, do którego panelu chcesz wejść. Zmienisz go, wylogowując się i logując ponownie.</p>
  <form method="post" action="<?= h($formAction) ?>">
    <input type="hidden" name="nonce" value="<?= h($choiceNonce) ?>">
    <ul class="lp-tiles" aria-label="Twoje konta">
      <?php foreach ($choiceItems as $_i => $_it): [$_t, $_d, $_ic] = TiLogin::LABELS[$_it['type']]; ?>
      <li><button type="submit" name="wybor" value="<?= (int)$_i ?>" class="lp-tile" style="background:<?= h($_lpTiles[$_it['type']]) ?>">
        <i class="bi <?= h($_ic) ?>" aria-hidden="true"></i>
        <span><span class="lp-tile-t"><?= h($_t) ?></span><span class="lp-tile-d"><?= h($_d) ?></span></span>
      </button></li>
      <?php endforeach; ?>
    </ul>
  </form>
  <p><a href="<?= h($formAction) ?>">Anuluj i wróć do logowania</a></p>
<?php elseif ($view === 'code'): ?>
  <div class="lp-one">
  <h1 class="pp-h1">Wpisz kod z SMS-a</h1>
  <p class="lp-lead">Jeśli login należy do uczestnika albo prowadzącego z umową i mamy jego numer, wysłaliśmy SMS z kodem. Kod działa 10 minut.</p>
  <?php if ($error): ?><div class="pp-error" role="alert" id="lp-err"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error && $notice): ?><div class="pp-ok" role="status"><?= h($notice) ?></div><?php endif; ?>
  <form method="post" action="<?= h($formAction) ?>" autocomplete="off">
    <div class="pp-field">
      <label for="lp-code">Kod z SMS-a</label>
      <input type="text" class="pp-input lp-code" id="lp-code" name="kod" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"
             autocomplete="one-time-code" required autofocus aria-describedby="lp-code-h<?= $error ? ' lp-err' : '' ?>"<?= $error ? ' aria-invalid="true"' : '' ?>>
      <p id="lp-code-h" class="lp-help">Sześć cyfr, bez spacji.</p>
    </div>
    <div class="lp-actions">
      <button type="submit" class="pp-submit">Zaloguj się</button>
    </div>
  </form>
  <form method="post" action="<?= h($formAction) ?>" style="margin-top:1rem">
    <button type="submit" name="ponow" value="1" class="lp-linkbtn">Kod nie przyszedł? Wyślij nowy</button>
  </form>
  <p style="margin-top:.5rem"><a href="<?= h($formAction) ?>">Wróć do logowania</a></p>
  <details class="lp-more">
    <summary>Skąd bierzemy numer?</summary>
    <p>Uczestnik dostaje SMS na numer z karty w placówce. Prowadzący dostaje go na numer komórkowy z konta SZO, a gdy go tam nie ma, z umowy.
      Numer się zmienił albo kod nie przychodzi? Skontaktuj się z placówką. Rodzic, opiekun i osoba upoważniona logują się hasłem.</p>
  </details>
  </div>
<?php else: ?>
  <div class="lp-one">
  <h1 class="pp-h1">Zaloguj się</h1>
  <p class="lp-lead"><?= $_lpPortal ? 'Dobrze Cię widzieć. To jeden portal dla wszystkich, którzy działają z nami. Zaloguj się, a zobaczysz to, co dotyczy Ciebie: swoje zgody, dane, działania, a jeśli się u nas uczysz albo pracujesz, także swój panel.' : 'Panel kursanta i dydaktyka: jedno logowanie.' ?></p>
  <?php if ($_lpPortal): ?>
  <div class="lp-where" role="note" aria-labelledby="lp-where-h">
    <p class="lp-where-h" id="lp-where-h"><i class="bi bi-signpost-split" aria-hidden="true"></i> Gdzie jest panel kursanta i dydaktyka?</p>
    <p class="mb-0">W tym samym portalu. Logujesz się tak jak dotąd, swoim loginem, a po zalogowaniu przechodzisz do swojego panelu przyciskiem na górze strony.</p>
  </div>
  <?php endif; ?>
  <?php if ($error): ?><div class="pp-error" role="alert" id="lp-err"><?= h($error) ?></div><?php endif; ?>
  <?php if (!$error && $notice): ?><div class="pp-ok" role="status"><?= h($notice) ?></div><?php endif; ?>
  <form method="post" action="<?= h($formAction) ?>" autocomplete="on" id="lp-form" novalidate>
    <?php if (($_GET['next'] ?? $_POST['next'] ?? '') === 'panel'): ?><input type="hidden" name="next" value="panel"><?php endif; ?>
    <div class="pp-field">
      <label for="lp-login">Login lub adres e-mail</label>
      <div class="lp-row">
        <div>
          <input type="text" class="pp-input" id="lp-login" name="login" value="<?= h($login) ?>" required aria-required="true" autocomplete="username"
                 autocapitalize="none" spellcheck="false" autofocus aria-describedby="lp-login-h<?= $error ? ' lp-err' : '' ?>"<?= $error ? ' aria-invalid="true"' : '' ?>>
          <p id="lp-login-h" class="lp-help"><?= $_lpPortal ? 'Login z panelu kursanta albo adres e-mail, który podajesz w fundacji.' : 'Login z panelu kursanta albo adres e-mail kadry.' ?></p>
        </div>
        <div class="lp-sec" id="lp-sec" hidden aria-live="polite">
          <div class="lp-sec-img" id="lp-sec-img" aria-hidden="true"></div>
          <div class="small"><span class="visually-hidden">Twój obrazek bezpieczeństwa: </span><span id="lp-sec-label"></span></div>
        </div>
      </div>
    </div>
    <div class="lp-office" id="lp-office" role="status" hidden>
      Adres <?= h(TiLogin::OFFICE_DOMAIN) ?>: wpisz hasło do SZO<?= $smsOn ? ' albo zostaw puste, a dostaniesz kod SMS' : '' ?>.<?= $ssoOn ? ' Administratorzy logują się przez logowanie jednokrotne.' : '' ?>
    </div>
    <div class="pp-field" id="lp-pass-field">
      <label for="lp-password">Hasło <span class="lp-help" style="font-weight:400">(jeśli masz)</span></label>
      <div class="lp-pass">
        <input type="password" class="pp-input" id="lp-password" name="password" autocomplete="current-password" aria-describedby="lp-pass-h">
        <button type="button" class="lp-pass-btn" id="lp-pass-btn" aria-label="Pokaż hasło" aria-pressed="false" aria-controls="lp-password">
          <i class="bi bi-eye" aria-hidden="true"></i>
        </button>
      </div>
      <p id="lp-pass-h" class="lp-help">Bez hasła wyślemy Ci kod<?= $smsOn ? ' SMS-em albo e-mailem' : ' e-mailem' ?>.</p>
    </div>
    <div class="lp-actions">
      <button type="submit" class="pp-submit" id="lp-submit">Dalej</button>
    </div>
  </form>

  <?php if ($ssoOn): ?>
  <a class="lp-alt" href="<?= h($ssoUrl) ?>"><i class="bi bi-key" aria-hidden="true"></i> Kadra i administratorzy: logowanie jednokrotne</a>
  <?php endif; ?>

  <details class="lp-more mt-3"<?= in_array($hint, ['rodzic', 'up'], true) ? ' open' : '' ?>>
    <summary>Inne sposoby logowania</summary>
    <ul>
      <?php if (!$ssoOn): ?><li><a href="<?= h($officeUrl) ?>"><i class="bi bi-microsoft" aria-hidden="true"></i> Microsoft 365 (kadra i administratorzy)</a></li><?php endif; ?>
      <li><a href="<?= h(tiPanelUrl('kursant', 'parent.php')) ?>"><i class="bi bi-chat-dots" aria-hidden="true"></i> Rodzic lub opiekun bez hasła: kod SMS</a></li>
      <li><button type="button" class="lp-link" id="lp-key"><i class="bi bi-usb-drive" aria-hidden="true"></i> Kursant: klucz sprzętowy (najpierw wpisz login)</button>
        <div class="pp-error" id="lp-key-err" role="alert" hidden style="margin:.5rem 0 0"></div></li>
      <?php if ($pfronOn): ?>
      <li><a href="<?= h(tiPanelUrl('kursant', 'pfron.php')) ?>"><i class="bi bi-shield-lock" aria-hidden="true"></i> Rozliczenia PFRON: numer umowy i telefon</a></li>
      <?php endif; ?>
      <li><a href="/nabor/logowanie"><i class="bi bi-person-badge" aria-hidden="true"></i> Kandydat na zajęcia: konto kandydata</a></li>
    </ul>
  </details>

  <p class="lp-note">Nikt z fundacji nie poprosi Cię o hasło ani o kod. Nie pamiętasz loginu? Skontaktuj się z nami.
    Nie masz konta? <?php if ($naborOn): ?><a href="/nabor">Zapisz się na zajęcia</a><?php else: ?><a href="<?= h($TI_BASE) ?>zapisy.php">Zostaw kontakt</a><?php endif; ?>.</p>
  </div>
<?php endif; ?>
</main>
<?php
$ppFootLinks = ['Co nowego w panelu' => $TI_BASE . 'nowosci.php', 'Czym jest SSO' => $TI_BASE . 'sso.php', 'Strona Fundacji FEER' => 'https://feer.org.pl',
                'Panel współpracownika' => rtrim(APP_URL, '/') . '/panel/index.php', 'Logowanie do systemu (SZO)' => rtrim(APP_URL, '/') . '/auth/login.php'];
include dirname(__DIR__, 2) . '/ti/view/portal/_footer.php';
?>
<?php if ($view === 'form'): ?>
<script>
(function () {
  var officeDomain = <?= json_encode(TiLogin::OFFICE_DOMAIN) ?>;
  var inp = document.getElementById('lp-login'), pass = document.getElementById('lp-password');
  var passField = document.getElementById('lp-pass-field'), office = document.getElementById('lp-office');
  var submit = document.getElementById('lp-submit'), sec = document.getElementById('lp-sec');
  var secImg = document.getElementById('lp-sec-img'), secLbl = document.getElementById('lp-sec-label');
  var err = document.getElementById('lp-err');
  if (err) { (pass.value === '' && inp.value !== '' ? pass : inp).focus(); }

  // Pokaż / ukryj hasło (klawiatura, aria-pressed).
  var pbtn = document.getElementById('lp-pass-btn');
  pbtn.addEventListener('click', function () {
    var show = pass.type === 'password';
    pass.type = show ? 'text' : 'password';
    pbtn.setAttribute('aria-pressed', show ? 'true' : 'false');
    pbtn.setAttribute('aria-label', show ? 'Ukryj hasło' : 'Pokaż hasło');
  });

  // Rodzaj loginu po samym zapisie (bez pytania serwera): domena Microsoft 365 → bez hasła; e-mail kadry; konto panelu.
  var lastKind = '';
  function kind(v) {
    v = v.trim().toLowerCase();
    if (v.indexOf('@') >= 0) return v.slice(-officeDomain.length) === officeDomain ? 'office' : 'staff';
    return v === '' ? '' : 'panel';
  }
  // Tymczasowe logowanie kodem SMS: pusty login lub hasło (albo adres w domenie Microsoft 365) → „Wyślij kod SMS”.
  var smsOn = <?= json_encode($smsOn) ?>;
  function update() {
    var k = kind(inp.value);
    var isOffice = k === 'office';
    office.hidden = !isOffice;   // adres @feer.org.pl: podpowiedź, ale pole hasła zostaje (hasło do SZO)
    var empty = pass.value === '';
    submit.textContent = empty ? 'Dalej' : 'Zaloguj się';
    if (k !== 'panel') { sec.hidden = true; }
    lastKind = k;
  }
  pass.addEventListener('input', update);
  // Obrazek bezpieczeństwa uczestnika (nie dla e-maili ani loginów rodzica „-r” / osoby upoważnionej „-up”).
  function showSec() {
    var v = inp.value.trim();
    if (kind(v) !== 'panel' || /-(r|up)\d*$/i.test(v)) { sec.hidden = true; return; }
    fetch(<?= json_encode(rtrim(APP_URL, '/') . '/karty30/ti/kursant/sec_image.php?login=') ?> + encodeURIComponent(v), { credentials: 'omit', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j.none || inp.value.trim() !== v) { sec.hidden = true; return; } secImg.innerHTML = j.svg; secLbl.textContent = j.label; sec.hidden = false; })
      .catch(function () { sec.hidden = true; });
  }
  var t = null;
  inp.addEventListener('input', function () { update(); clearTimeout(t); t = setTimeout(showSec, 300); });
  inp.addEventListener('change', function () { update(); showSec(); });
  update(); if (inp.value.trim() !== '') showSec();

  // Logowanie kluczem sprzętowym uczestnika (WebAuthn) — jak w module Tożsamość.
  var kbtn = document.getElementById('lp-key'), kerr = document.getElementById('lp-key-err');
  function b64uToBuf(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '=';
    var bin = atob(s), buf = new Uint8Array(bin.length); for (var i = 0; i < bin.length; i++) buf[i] = bin.charCodeAt(i); return buf.buffer; }
  function bufToB64u(buf) { var b = new Uint8Array(buf), s = ''; for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function keyError(m) { kerr.textContent = m; kerr.hidden = false; }
  if (!window.PublicKeyCredential || !navigator.credentials) { kbtn.disabled = true; kbtn.setAttribute('aria-describedby', 'lp-key-na'); kbtn.insertAdjacentHTML('beforeend', '<span id="lp-key-na" class="visually-hidden">, przeglądarka nie obsługuje kluczy</span>'); }
  kbtn.addEventListener('click', function () {
    var login = inp.value.trim(); kerr.hidden = true;
    if (!login || kind(login) !== 'panel') { keyError('Najpierw wpisz login uczestnika.'); inp.focus(); return; }
    var api = <?= json_encode(rtrim(APP_URL, '/') . '/tozsamosc/kursant_klucz_login.php?api=') ?>;
    fetch(api + 'begin&login=' + encodeURIComponent(login), { credentials: 'omit', cache: 'no-store' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Błąd'); return j; }); })
      .then(function (o) {
        o.challenge = b64uToBuf(o.challenge);
        o.allowCredentials = (o.allowCredentials || []).map(function (c) { return { id: b64uToBuf(c.id), type: c.type, transports: c.transports }; });
        return navigator.credentials.get({ publicKey: o });
      })
      .then(function (c) {
        var fd = new FormData();
        fd.append('data', JSON.stringify({ id: c.id, rawId: bufToB64u(c.rawId), clientDataJSON: bufToB64u(c.response.clientDataJSON),
          authenticatorData: bufToB64u(c.response.authenticatorData), signature: bufToB64u(c.response.signature) }));
        return fetch(api + 'complete', { method: 'POST', body: fd, credentials: 'omit' })
          .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Błąd'); return j; }); });
      })
      .then(function (j) { window.location = j.redirect; })
      .catch(function (e) { keyError(e && e.message ? e.message : 'Nie udało się zalogować kluczem.'); });
  });
})();
</script>
<?php endif; ?>
</body>
</html>
