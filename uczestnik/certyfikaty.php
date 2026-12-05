<?php
/**
 * uczestnik/certyfikaty.php — „Certyfikaty i zaświadczenia” w Portalu beneficjenta (2026-12-05).
 * Osobna sekcja menu (CRM_PORTAL_SECTIONS['certyfikaty']); wcześniej karta „Zaświadczenia” w Dokumentach
 * (dokumenty.php?karta=zaswiadczenia przekierowuje tutaj). Zbiera w jednym miejscu:
 *  • zaświadczenia wydane przez Fundację (certificate_requests, status „wydane”, po e-mailu z kartoteki CRM albo TI):
 *    podgląd, pobranie, szczegóły z treścią i kodem weryfikacji (publiczna strona /weryfikuj);
 *  • wnioski o zaświadczenie w toku i odrzucone (ten sam adres e-mail);
 *  • certyfikaty, dyplomy i zaświadczenia z teczki kursanta instytucji szkoleniowej (modules/ti_student_folder,
 *    kategorie zaswiadczenie/certyfikat, tylko przyjęte i widoczne dla kursanta);
 *  • certyfikaty cyfrowe kursów (k30_ti_certs: ważność, odwołanie) — informacyjnie.
 * Prośba o nowe zaświadczenie: przez Sprawy i wiadomości (gdy sekcja jest włączona).
 * GET ?d=ID — szczegóły zaświadczenia; ?cert=ID[&inline=1] — plik zaświadczenia; ?file=ID&a=KONTO — plik z teczki.
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('certyfikaty')) { header('Location: index.php'); exit; }
$root = dirname(__DIR__);
require_once $root . '/includes/certificates.php';
$d = fn($v) => $v ? date('d.m.Y', strtotime((string)$v)) : '';

// Adresy e-mail tej osoby: z kartoteki CRM i z powiązanych kartotek instytucji szkoleniowej (jak w Dokumentach)
$emails = [];
$add = function ($m) use (&$emails) { $m = mb_strtolower(trim((string)$m)); if (filter_var($m, FILTER_VALIDATE_EMAIL)) $emails[$m] = true; };
$add($c['email'] ?? '');
$cids = crm_portal_client_ids($c);
if ($cids) foreach (db_all("SELECT email FROM k30_clients WHERE id IN (" . implode(',', array_map('intval', $cids)) . ")") as $r) $add($r['email']);
$emails = array_keys($emails);

$reqs = [];
if ($emails) {
    try {
        $reqs = db_all("SELECT * FROM certificate_requests WHERE LOWER(TRIM(requester_email)) IN (" . implode(',', array_fill(0, count($emails), '?')) . ")
                        ORDER BY COALESCE(issued_at, created_at) DESC", $emails);
    } catch (\Throwable $e) { $reqs = []; }
}
$issued  = array_values(array_filter($reqs, fn($r) => $r['status'] === 'wydane'));
$pending = array_values(array_filter($reqs, fn($r) => in_array($r['status'], ['oczekuje', 'gotowe', 'esign_oczekuje'], true)));
$rejected = array_values(array_filter($reqs, fn($r) => $r['status'] === 'odrzucone'));
$byId = array_column($issued, null, 'id');

// Instytucja szkoleniowa: teczka kursanta i certyfikaty cyfrowe kursów
$accounts = crm_portal_section_on('kursant') ? crm_portal_student_accounts((int)$c['id']) : [];
$accById = array_column($accounts, null, 'id');
$files = [];
$tiCerts = [];
if ($accounts) {
    require_once $root . '/includes/karty30.php';
    require_once $root . '/modules/ti_student_folder/logic/studentFolder.php';
    foreach ($accounts as $a) {
        try { foreach (TiStudentFolder::files((int)$a['id'], true) as $f) if (in_array($f['category'], ['zaswiadczenie', 'certyfikat'], true) && $f['status'] === 'approved') { $f['_acc'] = $a; $files[] = $f; } } catch (\Throwable $e) {}
    }
    $clientIds = array_values(array_unique(array_map(fn($a) => (int)$a['client_id'], $accounts)));
    try {
        $tiCerts = db_all("SELECT t.*, k.name AS course_name FROM k30_ti_certs t LEFT JOIN k30_ti_courses k ON k.id=t.course_id
                           WHERE t.client_id IN (" . implode(',', $clientIds) . ") ORDER BY t.issued_at DESC");
    } catch (\Throwable $e) { $tiCerts = []; }
}

// Plik zaświadczenia
if (isset($_GET['cert'])) {
    $r = $byId[(int)$_GET['cert']] ?? null;
    $path = $r && (string)$r['certificate_file'] !== '' ? realpath(UPLOAD_DIR . $r['certificate_file']) : false;
    if (!$path || !str_starts_with($path, realpath(UPLOAD_DIR)) || !is_file($path)) { http_response_code(404); exit('Nie znaleziono zaświadczenia.'); }
    crm_portal_log((int)$c['id'], 'cert_download', (string)$r['cert_number']);
    header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream'));
    header('Content-Disposition: ' . (isset($_GET['inline']) ? 'inline' : 'attachment') . '; filename="zaswiadczenie-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($r['cert_number'] ?: $r['id'])) . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path); exit;
}
// Plik z teczki kursanta (tylko certyfikaty i zaświadczenia tej osoby)
if (isset($_GET['file'])) {
    $aid = (int)($_GET['a'] ?? 0);
    $f = null;
    foreach ($files as $x) if ((int)$x['id'] === (int)$_GET['file'] && (int)$x['_acc']['id'] === $aid) $f = $x;
    if (!$f || !isset($accById[$aid])) { http_response_code(404); exit('Nie znaleziono dokumentu.'); }
    crm_portal_log((int)$c['id'], 'cert_file', (string)$f['title']);
    TiStudentFolder::send($f);
}

$cur = isset($_GET['d']) ? ($byId[(int)$_GET['d']] ?? null) : null;
$label = fn($r) => CERTIFICATE_TYPES[$r['certificate_type']]['label'] ?? 'Zaświadczenie';
$total = count($issued) + count($files) + count($tiCerts);
$canAsk = crm_portal_section_on('sprawy');

portal_page_start($cur ? $label($cur) : 'Certyfikaty i zaświadczenia', $c);
?>
<style>
.pu-doc { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.1rem 1.3rem; }
.pu-doc-body { white-space:pre-wrap; max-height:26rem; overflow:auto; background:#F6F7F9; border-radius:8px; padding:1rem; margin:.75rem 0; }
.pu-cert-h { font-size:1.15rem; font-weight:700; margin:2rem 0 .75rem; }
.pu-cert-h:first-of-type { margin-top:0; }
html.pu-hc .pu-doc, html.pu-hc .pu-doc-body { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
</style>
<?php if ($cur): $r = $cur; ?>
<p><a href="certyfikaty.php"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Wszystkie certyfikaty i zaświadczenia</a></p>
<div class="pu-doc">
  <dl class="pu-dl">
    <?php if ($r['cert_number']): ?><dt>Numer</dt><dd><?= h($r['cert_number']) ?></dd><?php endif; ?>
    <dt>Wydane</dt><dd><?= h($d($r['issued_at'])) ?><?= trim((string)$r['issued_by_name']) !== '' ? ', ' . h($r['issued_by_name']) : '' ?></dd>
    <?php if (trim((string)$r['cel']) !== ''): ?><dt>Cel</dt><dd><?= h($r['cel']) ?></dd><?php endif; ?>
    <?php if ($r['verify_code']): ?><dt>Kod weryfikacji</dt><dd><a href="<?= h(certificate_verify_url((string)$r['verify_code'])) ?>" target="_blank" rel="noopener"><?= h($r['verify_code']) ?><span class="visually-hidden"> (sprawdź autentyczność, nowa karta)</span></a>
      <span class="d-block small pu-muted">Podaj ten kod osobie, która chce sprawdzić, czy zaświadczenie jest prawdziwe.</span></dd><?php endif; ?>
  </dl>
  <?php if (trim(strip_tags((string)$r['certificate_content'])) !== ''): ?><h2 class="h6 fw-bold">Treść</h2><div class="pu-doc-body" tabindex="0" role="region" aria-label="Treść zaświadczenia"><?= h(trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string)$r['certificate_content'])), ENT_QUOTES, 'UTF-8'))) ?></div><?php endif; ?>
  <div class="d-flex flex-wrap gap-2">
    <?php if ((string)$r['certificate_file'] !== ''): ?><a class="btn btn-primary" href="certyfikaty.php?cert=<?= (int)$r['id'] ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz zaświadczenie</a><?php endif; ?>
    <button type="button" class="btn btn-outline-dark" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Drukuj</button>
  </div>
</div>
<?php else: ?>
<p>Tu są Twoje zaświadczenia wydane przez Fundację oraz certyfikaty i dyplomy z kursów w instytucji szkoleniowej. Możesz je obejrzeć, pobrać i wydrukować.</p>
<?php if ($canAsk): ?><p><a class="btn btn-outline-primary" href="sprawy.php?karta=sprawy"><i class="bi bi-envelope-plus me-1" aria-hidden="true"></i>Poproś o zaświadczenie</a>
  <span class="d-block small pu-muted mt-1">Napisz, jakiego zaświadczenia potrzebujesz i do czego. Odpowiemy w Sprawach i wiadomościach.</span></p><?php endif; ?>

<?php if ($total === 0 && !$pending && !$rejected): ?>
<div class="pu-card"><p class="mb-0">Nie masz jeszcze żadnych certyfikatów ani zaświadczeń. Gdy je wydamy, zobaczysz je tutaj.</p></div>
<?php endif; ?>

<?php if ($issued): ?>
<h2 class="pu-cert-h" id="hZas">Zaświadczenia od Fundacji</h2>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0" aria-labelledby="hZas">
  <thead><tr><th scope="col">Zaświadczenie</th><th scope="col">Numer</th><th scope="col">Wydane</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($issued as $r): $lbl = $label($r); ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="certyfikaty.php?d=<?= (int)$r['id'] ?>"><?= h($lbl) ?></a><?php if (trim((string)$r['cel']) !== ''): ?><span class="d-block small pu-muted fw-normal">Cel: <?= h($r['cel']) ?></span><?php endif; ?></th>
      <td data-l="Numer"><?= h($r['cert_number'] ?: '—') ?></td>
      <td data-l="Wydane"><?= h($d($r['issued_at'])) ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts">
        <?php if ((string)$r['certificate_file'] !== ''): ?><a class="btn btn-outline-dark" href="certyfikaty.php?cert=<?= (int)$r['id'] ?>&amp;inline=1" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($lbl) ?> (otwiera się w nowej karcie)</span></a>
        <a class="btn btn-outline-dark" href="certyfikaty.php?cert=<?= (int)$r['id'] ?>"><i class="bi bi-download" aria-hidden="true"></i><span class="pu-bt">Pobierz</span><span class="visually-hidden">: <?= h($lbl) ?></span></a><?php endif; ?>
        <a class="btn btn-outline-dark" href="certyfikaty.php?d=<?= (int)$r['id'] ?>"><i class="bi bi-info-circle" aria-hidden="true"></i><span class="pu-bt">Szczegóły</span><span class="visually-hidden">: <?= h($lbl) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<?php if ($pending || $rejected): ?>
<h2 class="pu-cert-h" id="hWn">Twoje wnioski o zaświadczenie</h2>
<ul class="list-unstyled mb-0" aria-labelledby="hWn">
  <?php foreach (array_merge($pending, $rejected) as $r): $off = $r['status'] === 'odrzucone'; ?>
  <li class="pu-lcard <?= $off ? 'pu-l-off' : 'pu-l-wait' ?>"><div class="pu-lcard-main">
    <p class="pu-lcard-title mb-1"><?= h($label($r)) ?></p>
    <p class="mb-1"><span class="pu-st <?= $off ? 'pu-st-off' : 'pu-st-wait' ?>"><?= $off ? 'Odrzucony' : 'W przygotowaniu' ?></span> <span class="pu-lcard-meta">wniosek z <?= h($d($r['created_at'] ?? '')) ?><?= trim((string)$r['cel']) !== '' ? ' · cel: ' . h($r['cel']) : '' ?></span></p>
    <?php if ($off && trim((string)$r['rejection_note']) !== ''): ?><p class="mb-0">Powód: <?= h((string)$r['rejection_note']) ?></p><?php endif; ?>
  </div></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>

<?php if ($files): ?>
<h2 class="pu-cert-h" id="hTi">Certyfikaty i dyplomy z instytucji szkoleniowej</h2>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0" aria-labelledby="hTi">
  <thead><tr><th scope="col">Dokument</th><th scope="col">Rodzaj</th><th scope="col">Ważny do</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($files as $f): $u = 'certyfikaty.php?file=' . (int)$f['id'] . '&a=' . (int)$f['_acc']['id']; ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="<?= h($u) ?>" target="_blank" rel="noopener"><?= h($f['title']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
        <span class="d-block small pu-muted fw-normal">dodany <?= h($d($f['created_at'])) ?><?= count($accounts) > 1 ? ' · ' . h($f['_acc']['client_name']) : '' ?></span></th>
      <td data-l="Rodzaj"><?= h(TiStudentFolder::CATEGORIES[$f['category']] ?? '') ?></td>
      <td data-l="Ważny do"><?= $f['valid_until'] ? h($d($f['valid_until'])) : '<span class="pu-muted">bezterminowo</span>' ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn btn-outline-dark" href="<?= h($u) ?>" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($f['title']) ?> (otwiera się w nowej karcie)</span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<?php if ($tiCerts): ?>
<h2 class="pu-cert-h" id="hCy">Certyfikaty cyfrowe kursów</h2>
<p class="pu-muted">Elektroniczne certyfikaty wystawione do kursów, które ich wymagają. Pliki certyfikatu przekazuje organizator.</p>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0" aria-labelledby="hCy">
  <thead><tr><th scope="col">Kurs</th><th scope="col">Wystawiony</th><th scope="col">Ważny do</th><th scope="col">Stan</th></tr></thead>
  <tbody>
  <?php foreach ($tiCerts as $t):
    $st = $t['revoked_at'] ? ['Odwołany ' . $d($t['revoked_at']), 'pu-st-off'] : ($t['valid_to'] && strtotime((string)$t['valid_to']) < time() ? ['Wygasł', 'pu-st-off'] : ['Ważny', 'pu-st-done']); ?>
    <tr>
      <th scope="row" class="fw-semibold"><?= h($t['course_name'] ?: 'Kurs') ?></th>
      <td data-l="Wystawiony"><?= h($d($t['issued_at'])) ?></td>
      <td data-l="Ważny do"><?= $t['valid_to'] ? h($d($t['valid_to'])) : '<span class="pu-muted">—</span>' ?></td>
      <td data-l="Stan"><span class="pu-st <?= $st[1] ?>"><?= h($st[0]) ?></span></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php endif; ?>
<?php portal_page_end();
