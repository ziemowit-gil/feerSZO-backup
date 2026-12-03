<?php
/**
 * uczestnik/_boot.php — wspólny start stron Portalu beneficjenta (includes/crm_portal.php).
 * portal_page_start($tytuł) / portal_page_end() — prosty, czytelny układ (WCAG: duży tekst, kontrast, skip-link).
 * portal_require() — zalogowany kontakt albo przekierowanie na logowanie.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_portal.php';
crm_portal_migrate();
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

if (!crm_portal_enabled()) {
    http_response_code(404);
    echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Portal beneficjenta</title><body style="font-family:system-ui;padding:2rem"><h1>Portal beneficjenta jest wyłączony</h1><p>Skontaktuj się z nami telefonicznie albo e-mailem.</p></body></html>';
    exit;
}

function portal_require(): array {
    $c = crm_portal_contact();
    if (!$c) { header('Location: ' . crm_portal_url('login.php')); exit; }
    return $c;
}
function portal_flash(?string $type = null, ?string $msg = null): string {
    crm_portal_session();
    if ($type !== null) { $_SESSION['portal_flash'] = [$type, $msg]; return ''; }
    $f = $_SESSION['portal_flash'] ?? null; unset($_SESSION['portal_flash']);
    if (!$f) return '';
    return '<div class="alert alert-' . ($f[0] === 'ok' ? 'success' : 'danger') . '" role="' . ($f[0] === 'ok' ? 'status' : 'alert') . '">' . h($f[1]) . '</div>';
}
function portal_csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(crm_portal_csrf()) . '">'; }

function portal_page_start(string $title, ?array $contact = null): void {
    $org = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $lf = basename((string)org_setting('org_logo'));
    $logo = $lf !== '' && is_file(dirname(__DIR__) . '/assets/logo/' . $lf) ? APP_URL . '/assets/logo/' . rawurlencode($lf) : '';
    $nav = [];
    if ($contact) {
        $nav[] = ['index.php', 'Start', 'bi-house'];
        foreach (CRM_PORTAL_SECTIONS as $k => [$l, $i]) {
            if (!crm_portal_section_on($k)) continue;
            if ($k === 'kursant' && !crm_portal_client_ids($contact)) continue;
            if ($k === 'darowizny' && !db_one("SELECT 1 FROM donations WHERE contact_id=? AND deleted_at IS NULL LIMIT 1", [(int)$contact['id']])) continue;
            $nav[] = [$k . '.php', $l, $i];
        }
    }
    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    ?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> — Portal beneficjenta · <?= h($org) ?></title>
<meta name="robots" content="noindex">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root { --pu-blue:#1E6DFF; --pu-dark:#1D1D1A; }
body { font-size:1.0625rem; color:#1D1D1A; background:#F6F7F9; }
a { color:#0B4FCC; } a:hover { color:#08307E; }
.pu-skip { position:absolute; left:-999px; top:0; background:#fff; padding:.6rem 1rem; z-index:2000; }
.pu-skip:focus { left:.5rem; top:.5rem; }
.pu-top { background:#fff; border-bottom:1px solid #E1E4E8; }
.pu-brand { font-weight:700; color:#1D1D1A; text-decoration:none; }
.pu-nav a { display:flex; align-items:center; gap:.5rem; padding:.55rem .8rem; border-radius:8px; text-decoration:none; color:#1D1D1A; }
.pu-nav a:hover { background:#EEF3FF; }
.pu-nav a[aria-current="page"] { background:#1E6DFF; color:#fff; }
.pu-card { background:#fff; border:1px solid #E1E4E8; border-radius:12px; padding:1.25rem; }
.pu-tile { display:flex; gap:.9rem; align-items:flex-start; background:#fff; border:1px solid #E1E4E8; border-radius:12px; padding:1.1rem; text-decoration:none; color:#1D1D1A; height:100%; }
.pu-tile:hover, .pu-tile:focus-visible { border-color:#1E6DFF; box-shadow:0 0 0 3px rgba(30,109,255,.2); color:#1D1D1A; }
.pu-tile i { font-size:1.6rem; color:#1E6DFF; }
.pu-tile small { display:block; color:#4B5563; }
.btn-primary { background:#1E6DFF; border-color:#1E6DFF; } .btn-primary:hover { background:#0B4FCC; border-color:#0B4FCC; }
:focus-visible { outline:3px solid #EA8F00 !important; outline-offset:2px; }
.pu-preview { background:#FFF4DB; border-bottom:1px solid #EA8F00; color:#5C3A00; }
.pu-muted { color:#4B5563; }
</style></head><body>
<a class="pu-skip" href="#tresc">Przejdź do treści</a>
<?php if ($contact && crm_portal_is_preview()): ?><div class="pu-preview py-2 text-center small" role="note"><strong>Podgląd pracownika</strong> — widzisz portal tak jak beneficjent. Zmiany są wyłączone.</div><?php endif; ?>
<header class="pu-top"><div class="container py-3 d-flex flex-wrap align-items-center gap-3">
  <a class="pu-brand d-flex align-items-center gap-2" href="<?= h(crm_portal_url($contact ? 'index.php' : 'login.php')) ?>">
    <?php if ($logo): ?><img src="<?= h($logo) ?>" alt="" height="36"><?php endif; ?><span><?= h($org) ?><span class="d-block small fw-normal pu-muted">Portal beneficjenta</span></span></a>
  <?php if ($contact): ?>
  <div class="ms-auto d-flex align-items-center gap-3"><span class="pu-muted"><?= h($contact['imie_nazwisko']) ?></span>
    <a class="btn btn-outline-secondary btn-sm" href="<?= h(crm_portal_url('wyloguj.php')) ?>">Wyloguj</a></div>
  <?php endif; ?>
</div></header>
<div class="container py-4"><div class="row g-4">
<?php if ($nav): ?>
  <nav class="col-lg-3" aria-label="Portal beneficjenta"><ul class="list-unstyled pu-nav mb-0">
    <?php foreach ($nav as [$href, $l, $i]): ?><li><a href="<?= h(crm_portal_url($href)) ?>"<?= $cur === $href ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?></a></li><?php endforeach; ?>
  </ul></nav>
  <main class="col-lg-9" id="tresc" tabindex="-1">
<?php else: ?>
  <main class="col-md-8 col-lg-6 mx-auto" id="tresc" tabindex="-1">
<?php endif; ?>
  <h1 class="h3 mb-3"><?= h($title) ?></h1>
  <?= portal_flash() ?>
<?php
}
function portal_page_end(): void {
    ?>
  </main></div></div>
<footer class="container pb-4 small pu-muted">Masz problem z logowaniem albo portalem? Zadzwoń lub napisz do nas — pomożemy.</footer>
</body></html><?php
}
function portal_date(?string $d): string { return $d ? date('d.m.Y', strtotime($d)) : ''; }
