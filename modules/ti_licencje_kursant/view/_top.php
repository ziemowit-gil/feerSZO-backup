<?php
if (!isset($org)) { header('Location: /licencje/', true, 302); exit; }   // widok tylko przez router modułu (bezpośredni adres pliku → panel)
/**
 * modules/ti_licencje_kursant/view/_top.php — szkielet panelu licencji, układ „panel usług” (od 2026-12-01): biała ramka z nagłówkiem
 * (logo, nazwa panelu, użytkownik, e-mail, Wyloguj), po lewej szara kolumna zakładek, treść obok. Znaczniki stanu m-tag ok|due|bad|off.
 * Pasek dostępności nad ramką: kontrast + wielkość liter (localStorage). Treść: Tailwind CDN (prefiks tw-) do siatki i odstępów + komponenty m-*.
 * Zmienne: $org, $PAGE_TITLE, $me (opcjonalnie), $adm (opcjonalnie), $HEAD_WHO (opcjonalnie: podpis w nagłówku bez logowania), $flash (opcjonalnie),
 * $nav (opcjonalnie; null = bez kolumny zakładek): pozycja [adres, etykieta, plakietka, pilne, bieżąca, podpis pod nazwą]
 * albo grupa ['group' => nazwa, 'sub' => podpis, 'items' => [pozycje]]. Adres na innym hoście otwiera się w nowej karcie.
 */
$PAGE_TITLE = $PAGE_TITLE ?? 'Panel licencji';
$nav = $nav ?? null;
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($PAGE_TITLE) ?> · <?= h($org) ?></title>
<script>try { var _c = localStorage.getItem('lp_contrast'), _f = localStorage.getItem('lp_fontsize'); if (_c) document.documentElement.dataset.contrast = _c; if (_f) document.documentElement.dataset.fontsize = _f; } catch (e) {}</script>
<script src="https://cdn.tailwindcss.com/3.4.5"></script>
<script>tailwind.config = { prefix: 'tw-', corePlugins: { preflight: true }, theme: { extend: {
  colors: { m: { cyan: '#0857a6', cobalt: '#063f7a', green: '#1e7b3a', red: '#b42318', amber: '#f0a30a', orange: '#c2410c', steel: '#5a5a5a', dark: '#1b1b1b', line: '#d8dde3', bg: '#f5f7fa' } } } } }</script>
<style>
  /* Układ „panel usług” (polecenie 2026-12-01, wzór: panel usług sieciowych uczelni): biała ramka z nagłówkiem (logo, nazwa panelu, użytkownik, e-mail, Wyloguj),
     po lewej szara kolumna z zakładkami (pogrubiona nazwa + drobny podpis), wybrana zakładka niebieska z czerwoną obwódką; treść na białym obok. Verdana / Tahoma.
     Kontrast: biały na #1550c8 ok. 7:1 (zakładka, przycisk), #1550c8 na białym ok. 7:1 (link), #333 na #f4f4f4 ponad 11:1, #3a3a3a na #f4f4f4 ok. 10:1,
     #555 na białym 7,5:1 (tekst pomocniczy), znaczniki stanu >= 4,5:1. Wysoki kontrast: czarne tło, żółty akcent. */
  :root { --mt-ink: #1d1d1d; --mt-muted: #555; --mt-line: #d1d5db; --mt-bg: #ececec; --mt-card: #fff; --mt-accent: #1550c8; --mt-link: #1550c8;
          --mt-ok: #107c10; --mt-due: #8a5300; --mt-bad: #a4262c; --mt-off: #555; --mt-focus: #d13438; --pk-fs: 15px;
          --pk-tabs: #c9c9c9; --pk-tab: #f4f4f4; --pk-tab-on: #1550c8; --pk-border: var(--mt-line); }
  html[data-contrast="high"] { --mt-ink: #fff; --mt-muted: #e5e5e5; --mt-line: #ffe600; --mt-bg: #000; --mt-card: #000; --mt-accent: #ffe600; --mt-link: #ffe600;
          --mt-ok: #7CFC00; --mt-due: #ffe600; --mt-bad: #ff8a8a; --mt-off: #e5e5e5; --mt-focus: #ff8a8a; --pk-tabs: #000; --pk-tab: #000; --pk-tab-on: #ffe600; }
  html[data-fontsize="lg"] { --pk-fs: 18px; } html[data-fontsize="xl"] { --pk-fs: 21px; }
  html { font-size: var(--pk-fs); }
  body { margin: 0; font-family: Verdana, Tahoma, "Segoe UI", system-ui, sans-serif; background: var(--mt-bg); color: var(--mt-ink); }
  a { color: var(--mt-link); text-underline-offset: 2px; }
  html[data-contrast="high"] a { text-decoration: underline; }
  :focus-visible { outline: 3px solid var(--mt-focus); outline-offset: 2px; }
  .skip { position: absolute; left: -9999px; } .skip:focus { left: 8px; top: 8px; background: #fff; color: #000; padding: 8px 12px; z-index: 10; }

  /* pasek dostępności nad ramką */
  .pk-a11ybar { display: flex; justify-content: flex-end; max-width: 1180px; margin: 0 auto; padding: 8px 16px 6px; }
  .pk-a11y { display: flex; align-items: center; gap: 14px; font-size: .8rem; flex-wrap: wrap; color: var(--mt-muted); }
  .pk-a11y-group { display: flex; align-items: center; gap: 4px; }
  .pk-a11y button { border: 1px solid #8a8a8a; background: var(--mt-card); color: var(--mt-ink); border-radius: 0; padding: 3px 9px; font-weight: 600; cursor: pointer; font-size: .82rem; min-height: 28px; min-width: 28px; }
  .pk-a11y button:hover { background: var(--pk-tab); }
  .pk-a11y button.active { background: var(--mt-ink); color: var(--mt-card); border-color: var(--mt-ink); }

  /* ramka i nagłówek */
  .pk-frame { max-width: 1180px; margin: 0 auto; background: var(--mt-card); border: 1px solid #a9a9a9; box-shadow: 0 1px 4px rgba(0,0,0,.18); }
  .pk-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding: 14px 20px 12px; border-bottom: 1px solid #a9a9a9; }
  .pk-head-l { display: flex; align-items: center; gap: 16px; }
  .pk-logo { display: inline-flex; flex-direction: column; align-items: center; justify-content: center; width: 58px; height: 58px; flex: none; background: #1E6DFF; color: #fff; font-weight: 700; font-size: .95rem; letter-spacing: .06em; text-decoration: none; line-height: 1; }
  .pk-logo small { font-size: .55rem; font-weight: 400; letter-spacing: .02em; margin-top: 4px; }
  html[data-contrast="high"] .pk-logo { background: #000; border: 2px solid #ffe600; color: #ffe600; }
  .pk-head-title { font-size: 1.15rem; font-weight: 700; color: var(--mt-ink); text-decoration: none; display: block; margin-bottom: 8px; }
  .pk-head-who { font-size: .78rem; line-height: 1.5; color: var(--mt-ink); }
  .pk-head-r { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .pk-head-r a { font-size: .8rem; }
  .pk-btn-classic { font: inherit; font-size: .8rem; padding: 3px 12px; min-height: 28px; color: #111; background: linear-gradient(#ffffff, #e2e2e2); border: 1px solid #8a8a8a; border-radius: 2px; cursor: pointer; }
  .pk-btn-classic:hover { background: linear-gradient(#f7f7f7, #d6d6d6); }
  html[data-contrast="high"] .pk-btn-classic { background: #000; color: #ffe600; border-color: #ffe600; }
  .pk-note-bar { padding: 8px 20px; font-size: .85rem; background: #fff8d6; border-bottom: 1px solid #d9c56b; color: #3d3200; }
  html[data-contrast="high"] .pk-note-bar { background: #000; color: #ffe600; }
  .pk-body { display: grid; grid-template-columns: 1fr; min-height: 420px; }
  .pk-body.pk-nonav { display: block; }
  @media (min-width: 900px) { .pk-body { grid-template-columns: 190px 1fr; } }
  .pk-body > main { padding: 18px 26px 32px; min-width: 0; }
  @media (max-width: 600px) { .pk-body > main { padding: 16px 16px 28px; } .pk-head { padding: 12px 16px; } }
  .pk-footer { max-width: 1180px; margin: 0 auto; text-align: center; padding: 24px; color: var(--mt-muted); font-size: .8rem; }

  /* kolumna zakładek: jasnoszary prostokąt z ramką i cieniem 2px, pogrubiona nazwa, drobny podpis; wybrana: niebieska, biały tekst, czerwona obwódka */
  .pk-side { background: var(--pk-tabs); border-right: 1px solid #a9a9a9; padding: 6px 7px 14px 6px; display: flex; flex-direction: column; gap: 3px; }
  @media (max-width: 899px) { .pk-side { flex-direction: row; flex-wrap: wrap; border-right: 0; border-bottom: 1px solid #a9a9a9; } .pk-side > a, .pk-side > .pk-grp { flex: 1 1 150px; } }
  .pk-side a, .pk-grp > summary { display: block; padding: 6px 8px 7px; background: var(--pk-tab); color: var(--mt-ink); text-decoration: none; border: 1px solid #9a9a9a; box-shadow: 2px 2px 0 #8f8f8f; font-weight: 700; font-size: .88rem; line-height: 1.25; min-height: 28px; }
  .pk-side a:hover, .pk-side a:focus-visible, .pk-grp > summary:hover, .pk-grp > summary:focus-visible { background: #fff; }
  .pk-side a[aria-current="page"] { background: var(--pk-tab-on); color: #fff; border: 2px solid #c0392b; padding: 5px 7px 6px; }
  html[data-contrast="high"] .pk-side a:hover, html[data-contrast="high"] .pk-grp > summary:hover { background: #222; }
  html[data-contrast="high"] .pk-side a[aria-current="page"] { color: #000; }
  .pk-tabsub { display: block; font-weight: 400; font-size: .7rem; margin-top: 2px; color: #3a3a3a; overflow-wrap: anywhere; }
  .pk-side a[aria-current="page"] .pk-tabsub { color: #fff; }
  html[data-contrast="high"] .pk-tabsub { color: #e5e5e5; } html[data-contrast="high"] .pk-side a[aria-current="page"] .pk-tabsub { color: #000; }
  .pk-side .pk-badge { display: block; font-size: .7rem; margin-top: 2px; color: var(--mt-muted); font-weight: 400; font-variant-numeric: tabular-nums; }
  .pk-side .pk-badge.due { color: var(--mt-bad); font-weight: 700; }
  .pk-side a[aria-current="page"] .pk-badge, .pk-side a[aria-current="page"] .pk-badge.due { color: #fff; }
  html[data-contrast="high"] .pk-side a[aria-current="page"] .pk-badge { color: #000; }
  /* rozwijane grupy (Office: konto, A3, A5; Produkty i usługi: wszystkie, Dysk Online) */
  .pk-grp { display: flex; flex-direction: column; gap: 3px; }
  .pk-grp > summary { list-style: none; display: flex; align-items: center; justify-content: space-between; gap: 8px; cursor: pointer; }
  .pk-grp > summary::-webkit-details-marker { display: none; }
  .pk-grp > summary::after { content: ""; flex: none; width: 7px; height: 7px; border-right: 2px solid currentColor; border-bottom: 2px solid currentColor; transform: rotate(-45deg); transition: transform .15s; }
  .pk-grp[open] > summary::after { transform: rotate(45deg); }
  .pk-grp[open] > summary .pk-badge { display: none; }
  .pk-grp > a { margin-left: 10px; padding-left: 8px; font-size: .84rem; }

  /* kafle strony startowej w stylu zakładek */
  .m-tiles { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); }
  .m-tilelink { display: flex; flex-direction: column; justify-content: space-between; gap: 10px; min-height: 100px; padding: 12px 14px; background: var(--pk-tab); border: 1px solid #9a9a9a; box-shadow: 2px 2px 0 #b5b5b5; color: var(--mt-ink); text-decoration: none; }
  .m-tilelink:hover, .m-tilelink:focus-visible { background: var(--mt-card); }
  .m-tilelink.due { border-left: 4px solid var(--mt-due); }
  .m-tilelink-title { font-size: 1rem; font-weight: 700; }
  .m-tilelink .m-tag { align-self: flex-start; }
  .m-tilelink-sum { font-size: .82rem; color: var(--mt-muted); word-break: break-all; }
  .m-docs { list-style: none; margin: 6px 0 0; padding: 0; font-size: .9rem; }
  .m-docs li { padding: 4px 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
  .m-docs .m-btn-ghost { min-height: 30px; padding: 3px 10px; font-size: .85rem; }
  /* kroki kreatora */
  .m-steps { list-style: none; display: flex; flex-wrap: wrap; gap: 0; margin: 4px 0 18px; padding: 0; border: 1px solid #9a9a9a; background: var(--pk-tab); max-width: 760px; }
  .m-steps li { flex: 1 1 160px; padding: 8px 12px; color: var(--mt-muted); border-bottom: 3px solid transparent; font-size: .88rem; }
  .m-steps li.cur { color: var(--mt-ink); font-weight: 700; border-bottom-color: var(--mt-accent); background: var(--mt-card); }
  .m-steps li.done { color: var(--mt-ok); }
  .m-steps-n { display: inline-block; min-width: 1.6em; height: 1.6em; line-height: 1.5em; text-align: center; border: 1px solid currentColor; margin-right: 6px; font-size: .8rem; }
  /* komunikaty: płaskie, z paskiem po lewej */
  .pk-alert { padding: 10px 14px; margin-bottom: 16px; font-size: .92rem; background: var(--mt-card); border: 1px solid var(--mt-line); border-left: 4px solid var(--mt-link); }
  .pk-alert-err { border-left-color: var(--mt-bad); } .pk-alert-ok { border-left-color: var(--mt-ok); } .pk-alert-info { border-left-color: var(--mt-link); }

  /* treść w stylu panelu: pogrubiony tytuł, sekcje z kropką */
  .m-title { font-size: 1.3rem; font-weight: 700; margin: 0 0 6px; }
  .m-lead { color: var(--mt-muted); margin: 0 0 18px; font-size: .92rem; }
  .m-sect { font-size: .8rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--mt-muted); margin: 0 0 10px; }
  .m-sect small { text-transform: none; letter-spacing: 0; font-weight: 400; }
  .m-explain { color: var(--mt-muted); font-size: .9rem; margin: -2px 0 16px; max-width: 70ch; }
  .m-tile { background: var(--mt-card); border: 0; border-top: 1px solid #dcdcdc; padding: 16px 4px 6px; margin-bottom: 8px; scroll-margin-top: 16px; }
  main > div.m-tile { border-top: 0; padding-top: 0; }   /* jedna ramka treści na ekranach bez menu (kod, karta, kontakt, zmiana ceny, kreator) */
  .m-head { font-size: 1.05rem; font-weight: 700; margin: 0 0 12px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
  .m-head::before { content: ""; width: 6px; height: 6px; background: currentColor; border-radius: 50%; flex: none; }
  .m-label { display: block; font-size: .85rem; font-weight: 600; margin-bottom: 4px; color: var(--mt-ink); }
  .m-input { width: 100%; padding: 7px 10px; border: 1px solid #8a8a8a; border-radius: 0; font-size: 1rem; background: var(--mt-card); color: var(--mt-ink); }
  .m-input:focus-visible { outline: 3px solid var(--mt-focus); outline-offset: 0; }
  .m-input[aria-invalid="true"] { border: 2px solid var(--mt-bad); }
  .m-err { font-size: .85rem; color: var(--mt-bad); margin-top: 4px; font-weight: 600; }
  .m-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; background: var(--mt-link); color: #fff; border: 1px solid var(--mt-link); border-radius: 2px; padding: 6px 16px; font-weight: 600; font-size: .92rem; cursor: pointer; text-decoration: none; min-height: 36px; }
  .m-btn:hover { background: #0f3d9e; }
  html[data-contrast="high"] .m-btn { color: #000; }
  .m-btn-ghost { display: inline-flex; align-items: center; gap: 6px; color: #111; background: linear-gradient(#ffffff, #e2e2e2); border: 1px solid #8a8a8a; border-radius: 2px; padding: 5px 12px; font-weight: 600; cursor: pointer; text-decoration: none; min-height: 34px; font-size: .86rem; }
  .m-btn-ghost:hover { background: linear-gradient(#f7f7f7, #d6d6d6); }
  html[data-contrast="high"] .m-btn-ghost { background: #000; color: #ffe600; border-color: #ffe600; }
  .m-btn-danger { color: var(--mt-bad); border-color: var(--mt-bad); }
  .m-check { display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid var(--mt-line); background: var(--pk-tab); cursor: pointer; }
  .m-check input { margin-top: 4px; width: 20px; height: 20px; flex-shrink: 0; }
  /* znacznik stanu: tekst + ramka, bez wypełnienia */
  .m-tag { display: inline-block; padding: 1px 8px; font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; border: 1px solid currentColor; color: var(--mt-off); vertical-align: middle; line-height: 1.6; }
  .m-tag.ok { color: var(--mt-ok); } .m-tag.due { color: var(--mt-due); } .m-tag.bad { color: var(--mt-bad); } .m-tag.off { color: var(--mt-off); }
  .m-kv dt { font-size: .74rem; text-transform: uppercase; letter-spacing: .06em; color: var(--mt-muted); }
  .m-kv dd { margin: 0 0 12px; font-weight: 600; }
  .m-row { border-top: 1px solid var(--mt-line); padding: 14px 0; }
  .m-num { font-size: 1.7rem; font-weight: 400; line-height: 1.1; font-variant-numeric: tabular-nums; }
  .m-box { border: 1px solid var(--mt-line); padding: 12px 14px; background: var(--mt-card); }
  .m-box.now { border-top: 3px solid var(--mt-ink); }
  .m-note { font-size: .78rem; color: var(--mt-muted); }
  .m-imp { font-size: .92rem; color: var(--mt-ink); background: var(--mt-card); border: 1px solid var(--mt-line); border-left: 4px solid var(--mt-accent); padding: 10px 14px; margin-top: 12px; }   /* ważne informacje (kod SMS, ceny, kto realizuje): nigdy jako drobny przypis */
  .m-imp p:last-child, .m-imp ul:last-child { margin-bottom: 0; }
  .m-muted { color: var(--mt-muted); }
  .m-mono { font-family: Consolas, "SFMono-Regular", Menlo, monospace; }
  .m-copy { padding: 2px 10px !important; min-height: 28px; font-size: .78rem !important; margin-left: 6px; vertical-align: middle; }   /* „Kopiuj” przy danych do przelewu (cel >= 24 px, WCAG 2.5.8) */
  summary { cursor: pointer; font-weight: 600; min-height: 28px; }
  .m-code { font-size: 1.6rem; letter-spacing: .4em; text-align: center; max-width: 12ch; font-family: Consolas, Menlo, monospace; }
</style>
</head>
<body>
<a class="skip" href="#tresc">Przejdź do treści</a>
<div class="pk-a11ybar">
  <div class="pk-a11y" aria-label="Ułatwienia dostępu">
    <div class="pk-a11y-group" role="group" aria-label="Kontrast"><span>Kontrast:</span><button type="button" data-lp-contrast="normal">Normalny</button><button type="button" data-lp-contrast="high">Wysoki</button></div>
    <div class="pk-a11y-group" role="group" aria-label="Wielkość liter"><span>Wielkość liter:</span><button type="button" data-lp-fontsize="md" aria-label="Litery normalne">A</button><button type="button" data-lp-fontsize="lg" aria-label="Litery większe" style="font-size:1rem">A</button><button type="button" data-lp-fontsize="xl" aria-label="Litery największe" style="font-size:1.15rem">A</button></div>
  </div>
</div>
<div class="pk-frame">
<header class="pk-head">
  <?php $_pkHome = isset($adm) ? route('lk.admin') : (isset($me) ? route('lk.index') : route('lk.login')); ?>
  <div class="pk-head-l">
    <a class="pk-logo" href="<?= h($_pkHome) ?>" aria-label="Panel licencji: strona startowa">FEER<small>licencje</small></a>
    <div>
      <a class="pk-head-title" href="<?= h($_pkHome) ?>">Panel licencji <?= h($org) ?></a>
      <div class="pk-head-who">
        <?php if (isset($adm)): ?>Administrator Licencji: <?= h($adm['name']) ?><br>Logowanie: <?= h($adm['via']) ?>
        <?php elseif (isset($me)): ?>Użytkownik: <?= h($me['name']) ?><?php if (($me['email'] ?? '') !== ''): ?><br>E-mail: <?= h($me['email']) ?><?php endif; ?>
        <?php else: ?><?= h($HEAD_WHO ?? 'Logowanie do panelu licencji') ?><?php endif; ?>
      </div>
    </div>
  </div>
  <div class="pk-head-r">
    <?php if (isset($me) && ($me['fromTi'] ?? false) && ($me['imp'] ?? '') === ''): ?><a href="/karty30/ti/kursant/index.php">Panel uczestnika TI</a><?php endif; ?>
    <?php if (isset($adm)): ?>
    <form method="post" action="<?= h(route('lk.admin.logout')) ?>"><?= Router::csrfField() ?><button class="pk-btn-classic" type="submit">Wyloguj</button></form>
    <?php elseif (isset($me) && ($me['imp'] ?? '') !== ''): ?>
    <form method="post" action="<?= h(route('lk.admin.as.end')) ?>"><?= Router::csrfField() ?><button class="pk-btn-classic" type="submit">Wróć do administratora</button></form>
    <?php elseif (isset($me)): ?>
    <form method="post" action="<?= h(route('lk.logout')) ?>"><?= Router::csrfField() ?><button class="pk-btn-classic" type="submit">Wyloguj</button></form>
    <?php endif; ?>
  </div>
</header>
<?php if (isset($me) && ($me['imp'] ?? '') !== ''): ?>
<div class="pk-note-bar" role="note">Podgląd Administratora Licencji (<?= h($me['imp']) ?>): widzisz panel tak jak <b><?= h($me['name']) ?></b>. Operacje uczestnika (wnioski, płatności, zmiany) są wyłączone.</div>
<?php endif; ?>
<div class="pk-body<?= $nav === null ? ' pk-nonav' : '' ?>">
<?php if ($nav !== null): ?>
  <nav class="pk-side" aria-label="Menu panelu licencji">
    <?php $_pkLink = function (array $it) { [$href, $label, $badge, $due, $cur] = $it; $sub = (string)($it[5] ?? ''); $ext = preg_match('#^https?://#i', $href) && strcasecmp((string)parse_url($href, PHP_URL_HOST), (string)($_SERVER['HTTP_HOST'] ?? '')) !== 0; ?>
      <a href="<?= h($href) ?>"<?= $cur ? ' aria-current="page"' : '' ?><?= $ext ? ' target="_blank" rel="noopener"' : '' ?>><?= h($label) ?><?php if ($ext): ?><span class="tw-sr-only"> (nowa karta)</span><?php endif; ?><?php if ($sub !== ''): ?><span class="pk-tabsub"><?= h($sub) ?></span><?php endif; ?><?php if ($badge !== ''): ?><span class="pk-badge<?= $due ? ' due' : '' ?>"><?= h($badge) ?></span><?php endif; ?></a>
    <?php }; ?>
    <?php foreach ($nav as $_n): ?>
      <?php if (isset($_n['group'])): $_gCur = false; $_gDue = ''; foreach ($_n['items'] as $_it) { $_gCur = $_gCur || $_it[4]; if ($_it[3] && $_gDue === '') $_gDue = (string)$_it[2]; } ?>
      <details class="pk-grp<?= $_gCur ? ' cur' : '' ?>"<?= $_gCur || $_gDue !== '' ? ' open' : '' ?>>
        <summary><span><?= h($_n['group']) ?><?php if (($_n['sub'] ?? '') !== ''): ?><span class="pk-tabsub"><?= h($_n['sub']) ?></span><?php endif; ?><?php if ($_gDue !== ''): ?><span class="pk-badge due"><?= h($_gDue) ?></span><?php endif; ?></span></summary>
        <?php foreach ($_n['items'] as $_it) $_pkLink($_it); ?>
      </details>
      <?php else: $_pkLink($_n); endif; ?>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>
<main id="tresc">
<?php if (!empty($flash)): ?>
<div class="pk-alert pk-alert-<?= $flash[0] === 'ok' ? 'ok' : ($flash[0] === 'info' ? 'info' : 'err') ?>" role="<?= $flash[0] === 'err' ? 'alert' : 'status' ?>" tabindex="-1" id="komunikat"><?= h($flash[1]) ?></div>
<script>document.getElementById('komunikat').focus();</script>
<?php endif; ?>
