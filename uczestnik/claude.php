<?php
/**
 * uczestnik/claude.php — „Poczta kursanta i Claude” (2026-12-04): zakładki panelu kursanta stud-cloude (/konto/) w portalu.
 * Dane i akcje przez /portal-api/ stud-cloude (uczestnik/_stud.php). Po każdej akcji powrót na zakładkę z komunikatem.
 */
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_stud.php';
$c = portal_require();
$tab = preg_match('/\A[a-z]{2,20}\z/', (string)($_GET['tab'] ?? '')) ? (string)$_GET['tab'] : '';

// Pobranie dokumentu (faktura, zamówienie, korekta, rozliczenie) — strumień z stud-cloude
if (isset($_GET['plik'])) {
    $q = ['mode' => 'file'] + array_intersect_key($_GET, array_flip(['id', 'doc']));
    $r = portal_stud_call($c, 'GET', $q);
    if ($r['code'] !== 200 || !str_starts_with($r['type'], 'application/pdf')) { http_response_code(404); exit('Nie ma takiego dokumentu.'); }
    header('Content-Type: application/pdf');
    if (preg_match('/^attachment; filename="[A-Za-z0-9._-]+"$/', $r['disposition'])) header('Content-Disposition: ' . $r['disposition']);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $r['body'];
    exit;
}

$html = null; $data = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    if (crm_portal_is_preview()) { portal_flash('err', 'W podglądzie nie można nic zmieniać.'); header('Location: claude.php' . ($tab ? '?tab=' . $tab : '')); exit; }
    $r = portal_stud_call($c, 'POST', ['mode' => 'tab', 'tab' => $tab], $_POST, $_FILES);
    $data = $r['json'];
    if (!$data || empty($data['ok'])) {
        portal_flash('err', 'Nie udało się wysłać. Spróbuj jeszcze raz za chwilę.');
        header('Location: claude.php' . ($tab ? '?tab=' . $tab : '')); exit;
    }
    if (isset($data['redirect_tab'])) {
        $f = $data['flashes'][0] ?? null;
        if ($f) portal_flash($f['type'] === 'success' ? 'ok' : 'err', (string)$f['msg']);
        $_SESSION['portal']['stud']['ts'] = 0;   // stan konta mógł się zmienić (menu)
        $to = preg_match('/\A[a-z]{2,20}\z/', (string)$data['redirect_tab']) ? $data['redirect_tab'] : $tab;
        header('Location: claude.php' . ($to ? '?tab=' . $to : '') . '#studTabH'); exit;
    }
    // formularz z błędami: wracamy z HTML-em zakładki (komunikaty przy polach)
} else {
    $r = portal_stud_call($c, 'GET', ['mode' => 'tab', 'tab' => $tab]);
    $data = $r['json'];
}

portal_page_start('Poczta kursanta i Claude', $c);
$acc = $data['account'] ?? null;
if (!portal_stud_configured() || !$data || empty($data['ok'])): ?>
  <div class="alert alert-warning" role="status">Nie udało się teraz pobrać danych poczty kursanta i Claude. Spróbuj za kilka minut. Jeśli to się powtarza, napisz do nas w „Sprawach i wiadomościach”.</div>
<?php elseif (!$acc): ?>
  <p>Nie masz jeszcze konta poczty kursanta ani dostępu do Claude z Fundacją. Jeśli chcesz z nich korzystać, zapytaj prowadzącego kurs albo napisz do nas w „Sprawach i wiadomościach”.</p>
<?php elseif (empty($acc['panel'])): ?>
  <p>Twoje konto <strong><?= h($acc['stud_email']) ?></strong> nie jest jeszcze aktywne. Gdy je aktywujesz (link przyszedł e-mailem), zobaczysz tu stan Claude, płatności i faktury.</p>
<?php else:
    $tabs = $data['tabs'] ?? [];
    $cur = (string)($data['tab'] ?? ''); ?>
  <p class="pu-muted mb-3">Konto poczty kursanta: <strong class="text-break"><?= h($acc['stud_email']) ?></strong> · Claude: <?= $acc['claude'] ? 'masz dostęp' : 'jeszcze bez dostępu' ?> · <?= h((string)$acc['payment']) ?></p>
  <nav class="pu-stud-tabs mb-4" aria-label="Zakładki poczty kursanta i Claude">
    <ul>
    <?php foreach ($tabs as $t): $on = $t['key'] === $cur; ?>
      <li><a href="claude.php?tab=<?= h($t['key']) ?>"<?= $on ? ' aria-current="page"' : '' ?>><strong><?= h($t['label']) ?></strong>
        <small><?= h($t['sub']) ?></small><?php if (!empty($t['urgent'])): ?><span class="pu-stud-todo"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>do zrobienia<?= $t['countSr'] !== '' ? '<span class="visually-hidden">: ' . h($t['countSr']) . '</span>' : '' ?></span><?php endif; ?></a></li>
    <?php endforeach; ?>
    </ul>
  </nav>
  <div class="pu-card pu-stud"><?= portal_stud_rewrite((string)$data['html'], (string)($data['base'] ?? portal_stud_base() . '/konto/')) ?></div>
  <script>(function(){ if (location.hash === '#studTabH') { var h = document.getElementById('studTabH'); if (h) h.focus(); } })();</script>
<?php endif; ?>
<style>
.pu-stud-tabs ul { list-style:none; padding:0; margin:0; display:flex; flex-wrap:wrap; gap:.5rem; }
.pu-stud-tabs a { display:flex; flex-direction:column; min-height:2.75rem; padding:.55rem .9rem; border:1px solid var(--pu-line); border-radius:10px; background:#fff; color:var(--pu-ink); text-decoration:none; }
.pu-stud-tabs a small { color:var(--pu-muted); font-size:.8rem; }
.pu-stud-tabs a:hover { border-color:var(--pu-blue); background:#FAFBFF; }
.pu-stud-tabs a[aria-current="page"] { border-color:var(--pu-blue-d); box-shadow:inset 0 -3px 0 var(--pu-blue); }
.pu-stud-todo { color:#9B1C1C; font-size:.8rem; font-weight:600; }
/* Klasy z panelu stud-cloude (Tailwind) przełożone na portal */
.pu-stud .sr-only { position:absolute !important; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
.pu-stud .pu-section { margin-bottom:1.75rem; }
.pu-stud .pu-list { padding-left:1.4rem; } .pu-stud .pu-list li + li { margin-top:.6rem; }
.pu-stud .dl-grid { display:grid; grid-template-columns:1fr; gap:.4rem 1.5rem; margin:0; }
@media (min-width:640px) { .pu-stud .dl-grid { grid-template-columns:max-content 1fr; } }
.pu-stud .dl-grid dt { font-weight:600; } .pu-stud .dl-grid dd { margin:0 0 .4rem; overflow-wrap:anywhere; }
.pu-stud .link { color:var(--pu-blue-d); text-decoration:underline; }
.pu-stud .field { margin-bottom:1.1rem; } .pu-stud .field-label { display:block; font-weight:600; margin-bottom:.3rem; }
.pu-stud .field-hint { color:var(--pu-muted); font-size:.9rem; margin:0 0 .3rem; }
.pu-stud .field-input { display:block; width:100%; min-height:2.75rem; padding:.5rem .75rem; border:2px solid #6B7280; border-radius:8px; background:#fff; color:var(--pu-ink); }
.pu-stud .field-error, .pu-stud .text-danger { color:#9B1C1C; font-weight:600; }
.pu-stud .alert-error { background:#FDECEC; color:#8A1A12; border:1px solid #F1B0B0; }
.pu-stud .m-imp { border-left:4px solid var(--pu-blue); background:#EEF3FF; padding:.75rem 1rem; border-radius:6px; }
.pu-stud .btn-secondary { background:#fff; color:var(--pu-ink); border:2px solid var(--pu-ink); }
.pu-stud .btn-secondary:hover { background:#EEF3FF; color:var(--pu-ink); }
.pu-stud .flex { display:flex; } .pu-stud .items-start { align-items:flex-start; } .pu-stud .gap-2 { gap:.5rem; } .pu-stud .gap-3 { gap:.75rem; }
.pu-stud .shrink-0 { flex-shrink:0; } .pu-stud .block { display:block; } .pu-stud .break-all { word-break:break-all; }
.pu-stud .size-5 { width:1.25rem; height:1.25rem; } .pu-stud .size-6 { width:1.5rem; height:1.5rem; }
.pu-stud .border-l-4 { border-left:4px solid var(--pu-blue); } .pu-stud .pl-4 { padding-left:1rem; } .pu-stud .space-y-4 > * + * { margin-top:1rem; }
.pu-stud .my-2 { margin:.5rem 0; } .pu-stud .cursor-pointer { cursor:pointer; } .pu-stud .font-semibold { font-weight:600; }
.pu-stud details > summary { min-height:2.75rem; }
.pu-stud [x-cloak] { display:none !important; }
html.pu-hc .pu-stud-tabs a, html.pu-hc .pu-stud .m-imp { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-stud-tabs a small, html.pu-hc .pu-stud-todo { color:#FFD400 !important; }
</style>
<?php portal_page_end();
