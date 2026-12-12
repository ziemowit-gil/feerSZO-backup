<?php
/**
 * includes/portal_ui.php — wspólny wygląd Portalu beneficjenta (2026-12-05, wydzielony z uczestnik/_boot.php).
 * Ten sam arkusz i skrypty (menu boczne pu-side, kafelki pu-tile, karty pu-card, „Ułatwienia dostępu”, wysoki kontrast)
 * w Portalu beneficjenta (uczestnik/) i w nowym widoku panelu prowadzącego (karty30/ti/dydaktyk, układ „portal”),
 * żeby oba wyglądały identycznie. Zmiany wyglądu portalu rób tutaj.
 *   portal_ui_css()      — zawartość <style> (bez znacznika),
 *   portal_ui_js_menu()  — <script>: rozwijane podmenu i podpowiedzi przycisków-ikon (przed bootstrap.bundle),
 *   portal_ui_js()       — <script>: ułatwienia dostępu, menu na telefonie, fokus, okna dialogowe, wyszukiwarka list.
 */
if (!function_exists('portal_ui_css')) {
function portal_ui_css(): string { ob_start(); ?>
@font-face { font-family:"Montserrat"; font-style:normal; font-weight:400 500; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Regular.ttf") format("truetype"); }
@font-face { font-family:"Montserrat"; font-style:normal; font-weight:600 800; font-display:swap; src:url("<?= h(APP_URL) ?>/assets/fonts/Montserrat-Bold.ttf") format("truetype"); }
:root { --pu-blue:#1E6DFF; --pu-blue-d:#0B4FCC; --pu-ink:#1D1D1A; --pu-muted:#4B5563; --pu-line:#D9DDE3; --pu-bg:#F6F7F9; --pu-focus:#EA8F00; }
html { font-size:106.25%; } html[data-size="2"] { font-size:118.75%; } html[data-size="3"] { font-size:131.25%; }
body { font-style:normal; font-family:Montserrat, system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--pu-ink); background:var(--pu-bg); line-height:1.6; }
a { color:var(--pu-blue-d); text-underline-offset:.18em; } a:hover { color:#08307E; }
/* Fokus dwukolorowy: ciemny obrys (16:1 na bieli) + pomarańczowa obwódka przy elemencie; sam pomarańcz miał 2,5:1 (WCAG 1.4.11 wymaga 3:1) */
:focus-visible { outline:3px solid var(--pu-ink) !important; outline-offset:2px; box-shadow:0 0 0 2px var(--pu-focus) !important; }
.pu-skip { position:absolute; left:.5rem; top:-4rem; background:#fff; color:var(--pu-ink); padding:.7rem 1rem; z-index:2000; font-weight:600; border:2px solid var(--pu-ink); }
.pu-skip:focus { top:.5rem; }
.pu-wrap { max-width:60rem; margin:0 auto; padding:0 1rem; }
/* Pasek górny */
.pu-top { background:#fff; border-bottom:1px solid var(--pu-line); }
.pu-top .pu-wrap { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem 1rem; min-height:4.25rem; }
.pu-brand { display:flex; align-items:center; gap:.6rem; color:var(--pu-ink); text-decoration:none; font-weight:700; line-height:1.25; }
.pu-brand small { display:block; font-weight:500; color:var(--pu-muted); font-size:.8rem; }
.pu-tools { margin-left:auto; display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; }
.pu-btn-plain { min-height:2.75rem; display:inline-flex; align-items:center; gap:.4rem; padding:.4rem .8rem; border:1px solid var(--pu-line); background:#fff; color:var(--pu-ink); border-radius:8px; font-size:.9rem; text-decoration:none; }
.pu-btn-plain:hover { background:#EEF3FF; color:var(--pu-ink); }
.pu-user { color:var(--pu-muted); font-size:.9rem; }
.pu-btn-ti { background:#0B4FCC; color:#fff; border-color:#0B4FCC; } .pu-btn-ti:hover { background:#08307E; color:#fff; }
/* Ułatwienia dostępu */
.pu-a11y { position:relative; }
.pu-a11y-pop { position:absolute; right:0; top:calc(100% + .4rem); z-index:1500; background:#fff; border:1px solid var(--pu-line); border-radius:10px; padding:1rem; width:17rem; box-shadow:0 10px 30px rgba(0,0,0,.15); }
.pu-a11y-pop fieldset + fieldset { margin-top:.8rem; }
.pu-a11y-pop legend { font-size:.85rem; font-weight:600; margin-bottom:.35rem; }
.pu-seg { display:flex; gap:.35rem; }
.pu-seg button { flex:1; min-height:2.75rem; border:1px solid var(--pu-line); background:#fff; border-radius:8px; color:var(--pu-ink); font-weight:600; }
.pu-seg button[aria-pressed="true"] { background:var(--pu-ink); color:#fff; border-color:var(--pu-ink); }
/* Menu boczne */
.pu-wrap { max-width:72rem; }
.pu-layout { display:grid; grid-template-columns:15.5rem minmax(0,1fr); gap:2.25rem; align-items:start; padding:2rem 0 3rem; }
.pu-side { position:sticky; top:1rem; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.5rem; }
.pu-side ul { list-style:none; margin:0; padding:0; }
/* Sekcje menu: nagłówek + linia oddzielająca */
.pu-side-sec + .pu-side-sec { border-top:1px solid var(--pu-line); margin-top:.5rem; padding-top:.25rem; }
.pu-side-g { font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--pu-muted); margin:.65rem 0 .3rem .85rem; }
.pu-side a { display:flex; align-items:center; gap:.6rem; min-height:2.75rem; padding:.45rem .85rem; border-radius:8px; color:var(--pu-ink); text-decoration:none; font-weight:500; }
.pu-side a .bi { font-size:1.1rem; color:var(--pu-muted); }
.pu-side a:hover { background:#F1F4FA; }
.pu-side a[aria-current="page"] { background:#EEF3FF; color:var(--pu-blue-d); font-weight:700; box-shadow:inset 4px 0 0 var(--pu-blue); }
.pu-side a[aria-current="page"] .bi { color:var(--pu-blue-d); }
.pu-nav-toggle { display:none; }
@media (max-width: 991.98px) {
  .pu-layout { grid-template-columns:1fr; gap:0; padding-top:0; }
  .pu-side { position:static; border-radius:0; border-width:0 0 1px; margin:0 -1rem; padding:.5rem 1rem; }
  .pu-nav-toggle { display:flex; width:100%; justify-content:space-between; }
  .pu-side #pu-nav-list[hidden] { display:none; }
  .pu-user { display:none; }
  main.pu-main { padding-top:1.5rem; }
}
@media (min-width: 992px) {
  .pu-side #pu-nav-list[hidden] { display:block !important; }
  /* Menu bez własnego przewijania: gdy jest wyższe niż okno (klasa z portal_ui_js), nie przykleja się i przewija razem ze stroną */
  .pu-side.pu-side-tall { position:static; }
}
/* Telefon: przyciski paska jako ikony (nazwa zostaje dla czytnika), okno ułatwień na szerokość ekranu, mniejszy nagłówek */
@media (max-width: 575.98px) {
  .pu-top .pu-wrap { position:relative; flex-wrap:nowrap; gap:.5rem; min-height:3.75rem; }
  .pu-top .pu-brand { flex:1 1 auto; min-width:0; }
  .pu-top .pu-brand span { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:.9rem; }
  .pu-top .pu-brand small { overflow:hidden; text-overflow:ellipsis; }
  .pu-top .pu-brand img { height:32px; width:auto; }
  .pu-top .pu-tools { flex-wrap:nowrap; flex-shrink:0; gap:.35rem; }
  .pu-top .pu-btn-l { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
  .pu-top .pu-btn-plain { min-width:2.75rem; justify-content:center; padding:.4rem .55rem; }
  .pu-top .pu-btn-plain > .bi { font-size:1.2rem; }
  .pu-a11y { position:static; }
  .pu-a11y-pop { left:1rem; right:1rem; width:auto; top:calc(100% + .25rem); }
  .pu-h1 { font-size:1.45rem; overflow-wrap:anywhere; }
  .pu-card { padding:1rem; }
}
/* Treść */
main:focus, main:focus-visible { outline:none !important; box-shadow:none !important; }
.pu-h1 { font-size:1.75rem; font-weight:700; margin:0 0 1rem; }
.pu-h1:focus, .pu-h1:focus-visible { outline:none !important; box-shadow:none !important; }
.pu-card { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.25rem 1.35rem; }
.pu-muted { color:var(--pu-muted); }
.pu-intro { background:#fff; border-left:4px solid var(--pu-focus); border-radius:0 12px 12px 0; padding:1.1rem 1.35rem; }
.pu-intro p { max-width:46rem; }
.pu-intro-lead { font-size:1.1rem; }
.pu-dialog { border:0; border-radius:14px; padding:1.5rem 1.6rem; max-width:36rem; width:calc(100% - 2rem); box-shadow:0 20px 50px rgba(0,0,0,.3); color:var(--pu-ink); }
.pu-dialog::backdrop { background:rgba(17,24,39,.55); }
html.pu-hc .pu-dialog { background:#000; color:#FFD400; border:2px solid #FFD400; }
html.pu-hc .pu-intro { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
.pu-msg { background:#F3F4F6; border-left:4px solid #6B7280; } .pu-msg-me { background:#EEF3FF; border-left-color:var(--pu-blue); }
html.pu-hc .pu-msg { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
ul.pu-tiles, .pu-nav ul { list-style:none; }
.pu-tiles { list-style:none; padding:0; margin:0; display:grid; grid-template-columns:repeat(auto-fill, minmax(16rem, 1fr)); gap:.9rem; }
.pu-tile { display:flex; gap:.9rem; align-items:flex-start; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.1rem; text-decoration:none; color:var(--pu-ink); height:100%; }
.pu-tile:hover { border-color:var(--pu-blue); color:var(--pu-ink); background:#FAFBFF; }
.pu-tile i { font-size:1.6rem; color:var(--pu-blue-d); line-height:1; }
.pu-tile strong { display:block; }
.pu-tile small { display:block; color:var(--pu-muted); font-size:.9rem; }
/* Dzisiejsze zajęcia (pasek pod nagłówkiem) */
.pu-today { background:#fff; border:2px solid var(--pu-blue); border-radius:12px; padding:.9rem 1.1rem; margin:0 0 1.5rem; }
.pu-today-h { font-size:1rem; font-weight:700; margin:0 0 .4rem; color:var(--pu-blue-d); display:flex; gap:.5rem; align-items:center; }
.pu-today-row { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:.5rem 1rem; padding:.35rem 0; }
.pu-today-row + .pu-today-row { border-top:1px solid var(--pu-line); }
/* Listy kart (lekcje, zadania, dokumenty): pasek filtrów, karty, statusy */
[x-cloak] { display:none !important; }
.pu-toolbar { display:flex; flex-wrap:wrap; gap:.6rem; align-items:center; margin-bottom:.5rem; }
.pu-seg-tabs { display:inline-flex; flex-wrap:wrap; background:#fff; border:1px solid #8A93A0; border-radius:10px; padding:3px; gap:3px; }
.pu-seg-tabs button { min-height:2.5rem; border:0; background:transparent; color:var(--pu-ink); font-weight:600; padding:.3rem .9rem; border-radius:7px; }
.pu-seg-tabs button:hover { background:#EEF3FF; }
.pu-seg-tabs button[aria-pressed="true"] { background:var(--pu-ink); color:#fff; }
.pu-toolbar-search { position:relative; flex:1 1 14rem; min-width:12rem; }
.pu-toolbar-search .bi { position:absolute; left:.8rem; top:50%; transform:translateY(-50%); color:var(--pu-muted); }
.pu-toolbar-search input { padding-left:2.3rem; min-height:2.75rem; }
.pu-month { font-size:.8rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--pu-muted); margin:1.2rem 0 .5rem; }
.pu-lcard { display:flex; gap:1rem; background:#fff; border:1px solid var(--pu-line); border-left:5px solid var(--pu-blue); border-radius:12px; padding:1rem 1.15rem; margin-bottom:.75rem; }
.pu-l-wait { border-left-color:#EA8F00; } .pu-l-off { border-left-color:#B42318; } .pu-l-done { border-left-color:#1E7A3C; }
.pu-lcard-when { flex:0 0 3.4rem; text-align:center; background:#EEF3FF; color:#0B3A99; border-radius:10px; padding:.45rem 0; align-self:flex-start; }
.pu-lcard-day { display:block; font-size:1.45rem; font-weight:700; line-height:1.1; }
.pu-lcard-mon { display:block; font-size:.8rem; font-weight:600; text-transform:uppercase; }
.pu-lcard-main { flex:1; min-width:0; }
.pu-lcard-date { font-weight:600; color:var(--pu-ink); }
.pu-lcard-title { font-size:1.1rem; font-weight:700; margin:.1rem 0 .15rem; overflow-wrap:anywhere; }
.pu-lcard-meta { color:var(--pu-muted); overflow-wrap:anywhere; }
.pu-lcard-res { list-style:none; padding:0; margin:.25rem 0 .5rem; }
.pu-lcard-res li { display:flex; gap:.45rem; align-items:baseline; padding:.15rem 0; }
.pu-lcard-res .bi { color:var(--pu-blue-d); }
.pu-lcard-actions { display:flex; flex-wrap:wrap; gap:.5rem; margin-top:.6rem; }
.pu-st { display:inline-block; font-size:.85rem; font-weight:600; padding:.15rem .6rem; border-radius:6px; }
.pu-st-plan { background:#E6EEFF; color:#0B3A99; } .pu-st-wait { background:#FFF1D6; color:#5C3A00; }
.pu-st-off { background:#FDE2E2; color:#7A1111; } .pu-st-done { background:#DDF3E4; color:#0F4D25; }
.pu-sub { background:#F6F7F9; border-radius:10px; padding:.8rem 1rem; }
.pu-pre { white-space:pre-line; }
.pu-clip-on { max-height:6.5em; overflow:hidden; -webkit-mask-image:linear-gradient(#000 60%, transparent); mask-image:linear-gradient(#000 60%, transparent); }
.pu-linkbtn { background:none; border:0; padding:.3rem 0; min-height:2.75rem; color:var(--pu-blue-d); text-decoration:underline; text-underline-offset:.18em; font-weight:600; }
@media (max-width: 575.98px) {
  .pu-lcard { padding:.85rem .9rem; gap:.7rem; }
  .pu-lcard-when { flex-basis:2.9rem; }
  .pu-lcard-actions .btn, .pu-today-row .btn { flex:1 1 100%; }
  .pu-seg-tabs { width:100%; } .pu-seg-tabs button { flex:1; padding:.3rem .5rem; }
}
html.pu-hc .pu-today, html.pu-hc .pu-lcard, html.pu-hc .pu-lcard-when, html.pu-hc .pu-st, html.pu-hc .pu-sub, html.pu-hc .pu-seg-tabs, html.pu-hc .pu-today-h { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-seg-tabs button[aria-pressed="true"] { background:#FFD400 !important; color:#000 !important; }
html.pu-hc .pu-clip-on { -webkit-mask-image:none; mask-image:none; }
.pu-dl { display:grid; grid-template-columns:max-content 1fr; gap:.35rem 1.25rem; margin:0 0 1rem; }
.pu-dl dt { font-weight:600; } .pu-dl dd { margin:0; overflow-wrap:anywhere; }
.pu-dl-row { display:contents; }
@media (max-width: 575.98px) { .pu-dl { grid-template-columns:1fr; gap:0; } .pu-dl dd { margin-bottom:.5rem; } }
.pu-ltable th, .pu-ltable td { padding:.7rem .8rem; vertical-align:top; }
.pu-ltable thead th { font-size:.85rem; color:var(--pu-ink); background:#F6F7F9; border-bottom:1px solid var(--pu-line); }
.pu-tacts { margin-top:0; gap:.35rem; justify-content:flex-end; flex-wrap:nowrap; }
/* W tabeli przyciski jako ikony (nazwa dalej czytana przez czytnik ekranu, podpowiedź w dymku) */
.pu-tacts .btn { width:2.5rem; height:2.5rem; min-height:2.5rem; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:8px; }
.pu-tacts .btn .bi { margin:0 !important; font-size:1.05rem; }
.pu-tacts .pu-bt { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
.pu-tacts form { display:inline-flex; }
/* Karty stron (Dokumenty, Sprawy i wiadomości) */
.pu-tabs { display:flex; flex-wrap:wrap; gap:.25rem; list-style:none; padding:0; margin:0 0 1.5rem; border-bottom:1px solid var(--pu-line); }
.pu-tabs a { display:inline-flex; align-items:center; gap:.45rem; min-height:2.75rem; padding:.5rem 1rem; color:var(--pu-ink); text-decoration:none; font-weight:500; border-bottom:3px solid transparent; margin-bottom:-1px; }
.pu-tabs a:hover { color:var(--pu-blue-d); }
.pu-tabs a[aria-current="page"] { color:var(--pu-blue-d); font-weight:700; border-bottom-color:var(--pu-blue); }
.pu-dot { display:inline-block; width:.55rem; height:.55rem; border-radius:50%; background:var(--pu-blue-d); }
.pu-table td, .pu-table th { vertical-align:middle; padding:.7rem .8rem; }
html.pu-hc .pu-dot { background:#FFD400; }
/* Spokojniejsze przyciski w kartach i tabelach */
.pu-lv .btn-outline-dark { border-color:#8A93A0; color:var(--pu-ink); background:#fff; }
.pu-lv .btn-outline-dark:hover, .pu-lv .btn-outline-dark:focus-visible { background:#EEF3FF; border-color:var(--pu-blue-d); color:var(--pu-blue-d); }
.pu-lcard-actions .btn { min-height:2.5rem; padding:.3rem .8rem; font-size:.92rem; border-radius:8px; }
@media (min-width: 768px) { .pu-ltable.table-responsive { overflow:visible; } }
@media (max-width: 767.98px) {
  .pu-ltable table, .pu-ltable tbody, .pu-ltable tr, .pu-ltable th, .pu-ltable td { display:block; width:100%; }
  .pu-ltable thead { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); }
  .pu-ltable tr { border-bottom:1px solid var(--pu-line); padding:.4rem 0; }
  .pu-ltable td, .pu-ltable tbody th { border:0; padding:.25rem .9rem; }
  .pu-ltable td[data-l]::before { content:attr(data-l); display:block; font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--pu-muted); }
  .pu-tacts { min-width:0; }
}
html.pu-hc .pu-ltable thead th { background:#000 !important; color:#FFD400 !important; }
/* Podmenu „Mój kurs”: nagłówek jako jeden wiersz (link + strzałka), podstrony bez ikon na linii prowadzącej */
.pu-sub-head { display:flex; align-items:center; border-radius:8px; }
.pu-sub-head:hover { background:#F1F4FA; }
.pu-sub-head.is-in { background:#EEF3FF; }
.pu-side .pu-sub-head a { flex:1; font-weight:600; background:transparent !important; box-shadow:none !important; }
.pu-sub-head.is-in a, .pu-sub-head.is-in a .bi { color:var(--pu-blue-d); }
.pu-sub-btn { flex:0 0 2.75rem; height:2.75rem; border:0; background:transparent; border-radius:8px; color:var(--pu-muted); }
.pu-sub-btn:hover { color:var(--pu-blue-d); background:rgba(30,109,255,.08); }
.pu-sub-btn .bi { display:inline-block; transition:transform .15s; }
.pu-sub-btn[aria-expanded="true"] .bi { transform:rotate(180deg); }
@media (prefers-reduced-motion: reduce) { .pu-sub-btn .bi { transition:none; } }
/* „Konto kursanta”: nagłówek bez własnej strony — cały wiersz to przycisk rozwijania (kolor tekstu jak linki menu, ≥ 4,5:1) */
.pu-sub-btn.pu-sub-full { flex:1; display:flex; align-items:center; gap:.6rem; height:auto; min-height:2.75rem; padding:.45rem .8rem; text-align:left; font-weight:600; color:var(--pu-ink); }
.pu-sub-btn.pu-sub-full .pu-sub-lbl { flex:1; }
.pu-sub-btn.pu-sub-full .pu-sub-ic { transform:none !important; }
.pu-sub-head.is-in .pu-sub-full { color:var(--pu-blue-d); }
.pu-side ul.pu-subnav { margin:.2rem 0 .35rem 1.55rem; padding:0; border-left:2px solid var(--pu-line); }
.pu-side ul.pu-subnav a { min-height:2.5rem; padding:.35rem .8rem; margin-left:-2px; border-left:2px solid transparent; border-radius:0 8px 8px 0; font-size:.95rem; color:var(--pu-ink); }
.pu-side ul.pu-subnav a .bi { display:none; }
.pu-side ul.pu-subnav a:hover { background:#F1F4FA; border-left-color:#8A93A0; }
.pu-side ul.pu-subnav a[aria-current="page"] { background:transparent; box-shadow:none; border-left-color:var(--pu-blue); color:var(--pu-blue-d); font-weight:700; }
html.pu-hc .pu-sub-head, html.pu-hc .pu-sub-btn { background:#000 !important; color:#FFD400 !important; }
html.pu-hc .pu-side ul.pu-subnav, html.pu-hc .pu-side ul.pu-subnav a[aria-current="page"] { border-color:#FFD400 !important; }
.pu-stats { list-style:none; padding:0; margin:0 0 1.5rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(9rem, 1fr)); gap:.75rem; }
.pu-stats li { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.9rem 1rem; }
.pu-stats strong { display:block; font-size:1.6rem; line-height:1.2; }
.pu-stats span { color:var(--pu-muted); font-size:.9rem; }
.pu-bar { height:.6rem; background:#E5E7EB; border-radius:99px; overflow:hidden; }
.pu-bar span { display:block; height:100%; border-radius:99px; }
html.pu-hc .pu-stats li { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
.pu-tacts .btn[data-tip] { position:relative; }
.pu-tacts .btn[data-tip]::after { content:attr(data-tip); position:absolute; bottom:calc(100% + 8px); left:50%; transform:translateX(-50%); background:var(--pu-ink); color:#fff; font-size:.8rem; font-weight:600; line-height:1.3; padding:.35rem .6rem; border-radius:6px; white-space:nowrap; pointer-events:none; opacity:0; visibility:hidden; z-index:20; }
.pu-tacts .btn[data-tip]::before { content:''; position:absolute; bottom:calc(100% + 2px); left:50%; transform:translateX(-50%); border:6px solid transparent; border-top-color:var(--pu-ink); border-bottom:0; opacity:0; visibility:hidden; z-index:20; }
.pu-tacts .btn[data-tip]:hover::after, .pu-tacts .btn[data-tip]:focus-visible::after, .pu-tacts .btn[data-tip]:hover::before, .pu-tacts .btn[data-tip]:focus-visible::before { opacity:1; visibility:visible; }
.pu-tacts .btn.pu-tip-off::after, .pu-tacts .btn.pu-tip-off::before { opacity:0 !important; visibility:hidden !important; }
html.pu-hc .pu-tacts .btn[data-tip]::after { background:#FFD400; color:#000; }
.pu-att { display:flex; flex-wrap:wrap; align-items:center; gap:.75rem 1.25rem; background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:.9rem 1.15rem; }
.pu-att-num { font-size:2rem; font-weight:700; line-height:1; }
.pu-att-body { flex:1 1 14rem; }
html.pu-hc .pu-att { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-att-num { color:#FFD400 !important; }
.btn { min-height:2.75rem; }
.btn-primary { background:var(--pu-blue-d); border-color:var(--pu-blue-d); } .btn-primary:hover, .btn-primary:focus { background:#08307E; border-color:#08307E; }
.btn-outline-primary { color:var(--pu-blue-d); border-color:var(--pu-blue-d); } .btn-outline-primary:hover, .btn-outline-primary:focus { background:var(--pu-blue-d); border-color:var(--pu-blue-d); color:#fff; }
.form-control, .form-select { border-color:#8A93A0; }
.form-check-input { width:1.3em; height:1.3em; border-color:#6B7280; }
.form-switch .form-check-input { width:2.4em; }
.alert:focus { outline:3px solid var(--pu-focus); }
.pu-preview { background:#FFF4DB; border-bottom:1px solid #EA8F00; color:#5C3A00; }
.pu-actor { background:#E8F0FF; border-bottom:1px solid #1E6DFF; color:#0B2E6B; }
.pu-actor a { color:#0B2E6B; font-weight:600; text-decoration:underline; }
footer.pu-foot { border-top:1px solid var(--pu-line); background:#fff; padding:1.25rem 0; color:var(--pu-muted); font-size:.9rem; }
/* Wysoki kontrast */
html.pu-hc body, html.pu-hc .pu-top, html.pu-hc .pu-side, html.pu-hc .pu-side a, html.pu-hc .pu-card, html.pu-hc .pu-tile, html.pu-hc footer.pu-foot, html.pu-hc .pu-a11y-pop, html.pu-hc .pu-btn-plain, html.pu-hc .table, html.pu-hc .table * { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc a, html.pu-hc .pu-muted, html.pu-hc .pu-tile small, html.pu-hc .pu-tile i, html.pu-hc .pu-brand small, html.pu-hc .pu-user, html.pu-hc .form-text, html.pu-hc .small { color:#FFD400 !important; }
html.pu-hc a { text-decoration:underline; }
html.pu-hc .btn-primary, html.pu-hc .pu-seg button[aria-pressed="true"] { background:#FFD400 !important; color:#000 !important; border-color:#FFD400 !important; }
html.pu-hc .form-control, html.pu-hc .form-select { background:#000; color:#fff; border-color:#FFD400; }
html.pu-hc .pu-side a[aria-current="page"] { box-shadow:inset 4px 0 0 #FFD400; text-decoration:underline; }
html.pu-hc :focus-visible { outline-color:#fff !important; }
/* Wysoki kontrast: kolory z tokenów (tekst, linie, akcent) przechodzą na żółty — obejmuje elementy bez własnej reguły */
html.pu-hc { --pu-ink:#FFD400; --pu-muted:#FFD400; --pu-line:#FFD400; --pu-blue:#FFD400; --pu-blue-d:#FFD400; --pu-bg:#000; }
html.pu-hc .pu-skip { background:#000; color:#FFD400; border-color:#FFD400; }
html.pu-hc ::placeholder { color:#fff; opacity:.85; }
html.pu-hc .pu-brand img { filter:grayscale(1) invert(1) brightness(1.6); }
/* Wysoki kontrast: przyciski obrysowe (ciemny napis ginął na czarnym tle), komunikaty, plakietki, listy rozwijane, zakładki */
html.pu-hc .btn, html.pu-hc .alert, html.pu-hc .dropdown-menu, html.pu-hc .dropdown-item,
html.pu-hc .modal-content, html.pu-hc .card, html.pu-hc .card-header, html.pu-hc .card-footer, html.pu-hc .list-group-item,
html.pu-hc .pu-linkbtn, html.pu-hc .pu-tabs a, html.pu-hc .pu-preview, html.pu-hc .pu-actor { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .btn { border-width:2px; }
html.pu-hc .btn-primary, html.pu-hc .btn-danger, html.pu-hc .btn-success, html.pu-hc .badge, html.pu-hc .btn-check:checked + .btn, html.pu-hc .btn.active,
html.pu-hc .btn:not(.btn-link):hover { background:#FFD400 !important; color:#000 !important; border-color:#FFD400 !important; }
html.pu-hc .alert { border:2px solid #FFD400 !important; }
html.pu-hc .text-muted, html.pu-hc .text-body-secondary, html.pu-hc .text-danger, html.pu-hc .text-success, html.pu-hc .form-label, html.pu-hc .pu-side-g, html.pu-hc .pu-month { color:#FFD400 !important; }
html.pu-hc .form-check-input:not(:checked) { background-color:#000; border-color:#FFD400; }
html.pu-hc .pu-tabs { border-color:#FFD400; }
html.pu-hc .pu-tabs a[aria-current="page"] { border-bottom-color:#FFD400 !important; text-decoration:underline; }
html.pu-hc .pu-bar { background:#000; outline:1px solid #FFD400; }
html.pu-hc .pu-tacts .btn[data-tip]::before { border-top-color:#FFD400; }
/* Płynne przewijanie (Lenis, portal_ui_js): bez reguły blokującej ramki iframe — edytor treści i podglądy PDF muszą reagować na mysz */
html.lenis, html.lenis body { height:auto; }
.lenis.lenis-stopped { overflow:clip; }
@media (prefers-reduced-motion: reduce) { * { transition:none !important; animation:none !important; scroll-behavior:auto !important; } }
<?php return (string)ob_get_clean(); }
function portal_ui_js_menu(): string { ob_start(); ?>
<script>document.querySelectorAll('.pu-sub-btn').forEach(function (b) { b.addEventListener('click', function () { var o = b.getAttribute('aria-expanded') !== 'true', l = document.getElementById(b.getAttribute('aria-controls')); b.setAttribute('aria-expanded', o ? 'true' : 'false'); if (l) l.hidden = !o; }); });
/* Przyciski-ikony w tabelach: aria-label z pełną nazwą (czynność + lekcja/zadanie) i własna podpowiedź nad ikoną (najechanie i fokus, Esc zamyka — WCAG 1.4.13) */
document.querySelectorAll('.pu-tacts .btn').forEach(function (b) {
  var t = b.querySelector('.pu-bt'); if (!t) return;
  b.setAttribute('aria-label', b.textContent.replace(/\s+/g, ' ').trim());
  b.setAttribute('data-tip', t.textContent.trim()); b.removeAttribute('title');
  b.addEventListener('keydown', function (e) { if (e.key === 'Escape') b.classList.add('pu-tip-off'); });
  b.addEventListener('mouseleave', function () { b.classList.remove('pu-tip-off'); });
  b.addEventListener('blur', function () { b.classList.remove('pu-tip-off'); });
});
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.querySelectorAll('.pu-tacts .btn:hover').forEach(function (b) { b.classList.add('pu-tip-off'); }); });</script>
<?php return (string)ob_get_clean(); }
function portal_ui_js(): string { ob_start(); ?>
<script>
(function(){
  var d=document.documentElement;
  // Ułatwienia dostępu
  var btn=document.getElementById('pu-a11y-btn'), pop=document.getElementById('pu-a11y-pop');
  function close(){ pop.hidden=true; btn.setAttribute('aria-expanded','false'); }
  btn.addEventListener('click',function(){ var o=pop.hidden; pop.hidden=!o; btn.setAttribute('aria-expanded',o?'true':'false'); if(o){ var f=pop.querySelector('button'); f&&f.focus(); } });
  document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&!pop.hidden){ close(); btn.focus(); } });
  document.addEventListener('click',function(e){ if(!pop.hidden&&!pop.contains(e.target)&&e.target!==btn&&!btn.contains(e.target)) close(); });
  var sizeBtns=pop.querySelectorAll('[data-pu-size] button');
  function setSize(v){ d.setAttribute('data-size',v); sizeBtns.forEach(function(b){ b.setAttribute('aria-pressed', b.dataset.v===v?'true':'false'); }); try{localStorage.setItem('pu_size',v);}catch(e){} }
  sizeBtns.forEach(function(b){ b.addEventListener('click',function(){ setSize(b.dataset.v); }); });
  setSize(d.getAttribute('data-size')||'1');
  var hc=document.getElementById('pu-hc-btn');
  function setHc(on){ d.classList.toggle('pu-hc',on); hc.setAttribute('aria-pressed',on?'true':'false'); try{localStorage.setItem('pu_contrast',on?'1':'0');}catch(e){} }
  hc.addEventListener('click',function(){ setHc(!d.classList.contains('pu-hc')); });
  setHc(d.classList.contains('pu-hc'));
  // Menu na telefonie
  var nt=document.querySelector('.pu-nav-toggle'), nl=document.getElementById('pu-nav-list');
  if(nt&&nl){ var mq=window.matchMedia?window.matchMedia('(max-width: 991.98px)'):{matches:false,addListener:function(){}};
    function sync(){ if(mq.matches){ nl.hidden=nt.getAttribute('aria-expanded')!=='true'; } else { nl.hidden=false; } }
    nt.addEventListener('click',function(){ nt.setAttribute('aria-expanded', nt.getAttribute('aria-expanded')==='true'?'false':'true'); sync(); });
    (mq.addEventListener?mq.addEventListener('change',sync):mq.addListener(sync)); sync();
    document.addEventListener('keydown',function(e){ if(e.key==='Escape'&&mq.matches&&nt.getAttribute('aria-expanded')==='true'){ nt.setAttribute('aria-expanded','false'); sync(); nt.focus(); } }); }
  // Menu boczne bez własnego przewijania: przyklejone tylko wtedy, gdy mieści się w oknie; w panelu prowadzącego otwarta jedna grupa naraz
  var side=document.querySelector('.pu-side');
  if(side){
    var fit=function(){ side.classList.remove('pu-side-tall'); if(side.offsetHeight>window.innerHeight-32) side.classList.add('pu-side-tall'); };
    side.querySelectorAll('.pu-sub-btn').forEach(function(b){ b.addEventListener('click',function(){
      if(side.closest('.dyd-pl')&&b.getAttribute('aria-expanded')==='true') side.querySelectorAll('.pu-sub-btn[aria-expanded="true"]').forEach(function(o){
        var l=document.getElementById(o.getAttribute('aria-controls')); if(o===b||(l&&l.contains(b))) return;   // grupa nadrzędna zostaje otwarta
        o.setAttribute('aria-expanded','false'); if(l) l.hidden=true; });
      fit(); }); });
    window.addEventListener('resize',fit); fit();
  }
  // Pola z błędem: aria-invalid + fokus na komunikacie błędu; inaczej po przejściu z menu fokus na nagłówek strony
  var err=document.querySelector('#pu-live .alert-danger, .alert-danger[role="alert"]');
  if(err){ err.setAttribute('tabindex','-1'); err.focus(); }
  else if(document.referrer && document.referrer.indexOf(location.host)>-1 && !location.hash){ var h=document.getElementById('pu-h1'); h&&h.focus({preventScroll:true}); }
  // Okna dialogowe (natywny <dialog>, WCAG 2.2): przycisk z data-pu-dialog otwiera okno modalnie (fokus w oknie,
  // tło niedostępne), Esc lub „Anuluj” zamyka, fokus wraca na przycisk, który otworzył okno
  document.querySelectorAll('[data-pu-dialog]').forEach(function(b){
    var dlg=document.getElementById(b.getAttribute('data-pu-dialog')); if(!dlg||!dlg.showModal) return;
    b.setAttribute('aria-controls', dlg.id);
    b.addEventListener('click',function(){ dlg.showModal(); var f=dlg.querySelector('textarea, input:not([type=hidden]), select'); f&&f.focus(); });
    dlg.addEventListener('close',function(){ b.focus(); });
    dlg.querySelectorAll('[data-pu-close]').forEach(function(x){ x.addEventListener('click',function(){ dlg.close(); }); });
    dlg.addEventListener('click',function(e){ if(e.target===dlg) dlg.close(); });   // klik w tło
  });
  // Wyszukiwarka na liście (data-pu-filter = selektor pozycji): bez wielkości liter i polskich znaków; liczba wyników w aria-live;
  // pusta sekcja (data-pu-group) chowa się razem z nagłówkiem; Esc czyści pole
  var norm=function(t){ return (t||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/ł/g,'l'); };
  document.querySelectorAll('input[data-pu-filter]').forEach(function(inp){
    var sel=inp.getAttribute('data-pu-filter'), out=document.getElementById(inp.getAttribute('aria-describedby')), t=null;
    var items=function(){ return Array.prototype.filter.call(document.querySelectorAll(sel), function(el){ return !el.closest('nav') && !el.closest('.pu-search') && !el.querySelector('table'); }); };
    function run(){ var q=norm(inp.value.trim()), n=0, all=items();
      all.forEach(function(el){ var ok=!q || norm(el.textContent).indexOf(q)>-1; el.hidden=!ok; if(ok) n++; });
      document.querySelectorAll('[data-pu-group]').forEach(function(g){ var vis=Array.prototype.some.call(g.querySelectorAll(sel), function(el){ return !el.hidden; }); g.hidden=!!q && !vis; });
      if(out) out.textContent = q ? (n ? 'Znaleziono: ' + n : 'Nic nie pasuje. Spróbuj innego słowa.') : ''; }
    inp.addEventListener('input', function(){ clearTimeout(t); t=setTimeout(run, 150); });
    inp.addEventListener('keydown', function(e){ if(e.key==='Escape' && inp.value){ e.preventDefault(); inp.value=''; run(); } });
  });
  // Pola wymagane: dopisek dla czytników
  document.querySelectorAll('main input[required], main textarea[required], main select[required]').forEach(function(f){ f.setAttribute('aria-required','true'); });
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/lenis@1.3.30/dist/lenis.min.js"></script>
<script>
/* Płynne przewijanie strony kółkiem myszy (Lenis). Wyłączone przy systemowym „ogranicz ruch”; w oknach, menu bocznym
   i innych przewijanych polach zostaje zwykłe przewijanie przeglądarki. Dotyk przewija natywnie. */
(function(){
  if(!window.Lenis) return;
  if(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  try {
    window.puLenis = new Lenis({ autoRaf:true, anchors:true, allowNestedScroll:true, lerp:.14,
      prevent:function(n){ return !!(n.closest && n.closest('.modal, dialog, .offcanvas, .dropdown-menu, .pu-a11y-pop, [data-lenis-prevent]')); } });
  } catch(e) {}
})();
</script>
<?php return (string)ob_get_clean(); }
}
