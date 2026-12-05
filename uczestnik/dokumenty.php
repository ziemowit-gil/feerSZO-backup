<?php
/**
 * uczestnik/dokumenty.php — „Dokumenty” w Portalu beneficjenta (2026-12-03).
 * Karty: Do podpisu (czeka na Ciebie), Dokumenty (podpisane i załatwione, z podpisanym PDF), Instytucja szkoleniowa (teczka kursanta),
 * Zaświadczenia (wydane zaświadczenia z certificate_requests po e-mailu oraz zaświadczenia i certyfikaty z teczki) — gdy są.
 *  • E-podpis (modules/eSign): koperty w toku, w których ta osoba podpisuje (e-mail kontaktu albo kartoteki TI).
 *    „Podpisz” wystawia nowy link (ESign::invite bez e-maila, zdarzenie link_z_portalu) — sam podpis dalej z kodem SMS/e-mail.
 *  • Dokumenty od instytucji szkoleniowej do akceptacji (modules/ti_student_folder): akceptuję / nie akceptuję z powodem.
 *    Za niepełnoletniego decyduje opiekun w panelu rodzica (TiStudentFolder::canDecide).
 * GET ?file=ID&a=ACCOUNT — załącznik lub potwierdzenie z teczki kursanta.
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('dokumenty')) { header('Location: index.php'); exit; }
$root = dirname(__DIR__);
require_once $root . '/includes/mail_queue.php';
require_once $root . '/modules/eSign/logic/ESign.php';
require_once $root . '/includes/karty30.php';
require_once $root . '/modules/ti_student_folder/logic/studentFolder.php';
$preview = crm_portal_is_preview();

// Adresy e-mail tej osoby: z kartoteki CRM i z powiązanych kartotek instytucji szkoleniowej
$emails = [];
$add = function ($m) use (&$emails) { $m = mb_strtolower(trim((string)$m)); if (filter_var($m, FILTER_VALIDATE_EMAIL)) $emails[$m] = true; };
$add($c['email'] ?? '');
$cids = crm_portal_client_ids($c);
if ($cids) foreach (db_all("SELECT email FROM k30_clients WHERE id IN (" . implode(',', array_map('intval', $cids)) . ")") as $r) $add($r['email']);
$emails = array_keys($emails);

$signers = [];
try {
    ESign::migrate();
    if ($emails) $signers = db_all("SELECT s.*, e.title, e.message, e.status AS env_status, e.expires_at, e.completed_at, e.created_by_name, e.final_path, e.original_path, e.public_code
        FROM esign_signers s JOIN esign_envelopes e ON e.id=s.envelope_id
        WHERE LOWER(TRIM(s.email)) IN (" . implode(',', array_fill(0, count($emails), '?')) . ") AND e.status IN ('w_toku','podpisana','odrzucona','wygasla')
        ORDER BY (s.status IN ('zaproszony','otwarty','czeka')) DESC, e.created_at DESC LIMIT 100", $emails);
} catch (\Throwable $e) { $signers = []; }
$accounts = crm_portal_section_on('kursant') ? crm_portal_student_accounts((int)$c['id']) : [];
$accById = [];
foreach ($accounts as $a) $accById[(int)$a['id']] = $a;

// Pliki z teczki kursanta
if (isset($_GET['file'])) {
    $aid = (int)($_GET['a'] ?? 0);
    $f = isset($accById[$aid]) ? TiStudentFolder::file((int)$_GET['file']) : null;
    $ok = $f && (int)$f['account_id'] === $aid && (in_array($f['source'], ['student', 'parent'], true) || ((int)$f['visible_student'] && $f['status'] === 'approved'));
    if (!$ok) { http_response_code(404); exit('Nie znaleziono dokumentu.'); }
    TiStudentFolder::send($f);
}

// Zaświadczenia wydane tej osobie (zaświadczenia o wolontariacie, zatrudnieniu, współpracy) — po adresie e-mail
$certs = [];
if ($emails) {
    try {
        require_once $root . '/includes/certificates.php';
        $certs = db_all("SELECT * FROM certificate_requests WHERE status='wydane' AND LOWER(TRIM(requester_email)) IN (" . implode(',', array_fill(0, count($emails), '?')) . ") ORDER BY issued_at DESC", $emails);
    } catch (\Throwable $e) { $certs = []; }
}
$certById = [];
foreach ($certs as $r) $certById[(int)$r['id']] = $r;
// Podgląd w przeglądarce: podpisany PDF, a przed zakończeniem podpisów dokument do podpisu (oryginał)
if (isset($_GET['view'])) {
    foreach ($signers as $s) if ((int)$s['id'] === (int)$_GET['view']) {
        $fin = $s['env_status'] === 'podpisana' && (string)$s['final_path'] !== '' && is_file(ESign::path((string)$s['final_path']));
        $path = $fin ? ESign::path((string)$s['final_path']) : ((string)($s['original_path'] ?? '') !== '' ? ESign::path((string)$s['original_path']) : '');
        if ($path === '' || !is_file($path)) break;
        crm_portal_log((int)$c['id'], 'esign_view', (string)$s['title']);
        header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/pdf'));
        header('Content-Disposition: inline; filename="' . rawurlencode(ESign::fileName((string)$s['title'])) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path); exit;
    }
    http_response_code(404); exit('Nie znaleziono dokumentu.');
}
// Podpisany dokument (PDF końcowy z e-podpisu)
if (isset($_GET['final'])) {
    foreach ($signers as $s) if ((int)$s['id'] === (int)$_GET['final'] && $s['env_status'] === 'podpisana' && (string)$s['final_path'] !== '' && is_file(ESign::path((string)$s['final_path']))) {
        crm_portal_log((int)$c['id'], 'esign_download', (string)$s['title']);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . rawurlencode(ESign::fileName((string)$s['title'])) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile(ESign::path((string)$s['final_path'])); exit;
    }
    http_response_code(404); exit('Nie znaleziono dokumentu.');
}
// Plik zaświadczenia
if (isset($_GET['cert'])) {
    $r = $certById[(int)$_GET['cert']] ?? null;
    $path = $r && (string)$r['certificate_file'] !== '' ? realpath(UPLOAD_DIR . $r['certificate_file']) : false;
    if (!$path || !str_starts_with($path, realpath(UPLOAD_DIR)) || !is_file($path)) { http_response_code(404); exit('Nie znaleziono zaświadczenia.'); }
    crm_portal_log((int)$c['id'], 'cert_download', (string)$r['cert_number']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . (isset($_GET['inline']) ? 'inline' : 'attachment') . '; filename="zaswiadczenie-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)($r['cert_number'] ?: $r['id'])) . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    if ($preview) { portal_flash('err', 'W podglądzie zmiany są wyłączone.'); header('Location: dokumenty.php'); exit; }
    $op = (string)($_POST['op'] ?? '');
    if ($op === 'sign') {
        $sid = (int)($_POST['signer'] ?? 0);
        $mine = null;
        foreach ($signers as $s) if ((int)$s['id'] === $sid) $mine = $s;
        try {
            if (!$mine) throw new RuntimeException('Nie znaleziono dokumentu.');
            $link = ESign::invite($sid, false, false, 'link_z_portalu');
            crm_portal_log((int)$c['id'], 'esign_open', (string)$mine['title']);
            header('Location: ' . $link); exit;
        } catch (\Throwable $e) { portal_flash('err', $e->getMessage()); header('Location: dokumenty.php'); exit; }
    }
    if ($op === 'upload') {
        $aid = (int)($_POST['account'] ?? 0);
        $acc = $accById[$aid] ?? null;
        if (!$acc) { portal_flash('err', 'Nie znaleziono konta kursanta.'); header('Location: dokumenty.php?karta=teczka'); exit; }
        [, $err] = TiStudentFolder::upload($aid, $_FILES['file'] ?? [], ['category' => $_POST['category'] ?? 'inne', 'title' => $_POST['title'] ?? '',
            'note' => $_POST['note'] ?? '', 'valid_until' => $_POST['valid_until'] ?? ''], 'student', null, (string)$c['imie_nazwisko'] . ' (portal)');
        if ($err !== '') portal_flash('err', $err);
        else { crm_portal_log((int)$c['id'], 'ti_doc_upload', (string)($_POST['title'] ?? '')); portal_flash('ok', 'Dokument wysłany. Organizator go sprawdzi i zatwierdzi.'); }
        header('Location: dokumenty.php?karta=teczka'); exit;
    }
    if ($op === 'delete') {
        $aid = (int)($_POST['account'] ?? 0);
        $err = isset($accById[$aid]) ? TiStudentFolder::delete((int)($_POST['file_id'] ?? 0), null, (string)$c['imie_nazwisko'] . ' (portal)', $aid) : 'Brak dostępu.';
        portal_flash($err === '' ? 'ok' : 'err', $err === '' ? 'Usunięto dokument.' : $err);
        header('Location: dokumenty.php?karta=teczka'); exit;
    }
    if ($op === 'accept' || $op === 'decline') {
        $aid = (int)($_POST['account'] ?? 0);
        $acc = $accById[$aid] ?? null;
        $name = trim((string)($_POST['name'] ?? ''));
        $err = '';
        if (!$acc || !TiStudentFolder::canDecide($acc, 'student')) $err = 'Ten dokument akceptuje opiekun w panelu rodzica.';
        elseif ($op === 'accept' && empty($_POST['confirm'])) $err = 'Zaznacz, że znasz treść dokumentu.';
        elseif (mb_strlen($name) < 3) $err = 'Wpisz swoje imię i nazwisko.';
        else $err = TiStudentFolder::decide((int)($_POST['request_id'] ?? 0), $aid, $op === 'accept', (string)($_POST['reason'] ?? ''), 'student', $name);
        if ($err !== '') portal_flash('err', $err);
        else { crm_portal_log((int)$c['id'], 'ti_doc_' . $op, (string)($_POST['request_id'] ?? '')); portal_flash('ok', $op === 'accept' ? 'Dziękujemy, dokument zaakceptowany. Potwierdzenie jest poniżej.' : 'Zapisaliśmy odmowę. Organizator zobaczy Twój powód.'); }
        header('Location: dokumenty.php' . ($err !== '' ? '?d=r' . (int)($_POST['request_id'] ?? 0) : '')); exit;
    }
}

$reqs = [];
foreach ($accounts as $a) {
    try { foreach (TiStudentFolder::requests((int)$a['id']) as $r) { $r['_acc'] = $a; $reqs[] = $r; } } catch (\Throwable $e) {}
}
$d = fn($x) => $x ? date('d.m.Y', strtotime((string)$x)) : '';
// Jedna lista (tabela) z e-podpisu i dokumentów instytucji szkoleniowej; szczegóły pod ?d=s{id} / ?d=r{id}
$items = [];
foreach ($signers as $s) {
    $open = $s['env_status'] === 'w_toku' && !in_array($s['status'], ['podpisal', 'odrzucil'], true);
    $turn = $open && ESign::isTurn(['status' => $s['env_status'], 'id' => $s['envelope_id']], $s);
    if ($s['status'] === 'podpisal') $st = ['Podpisany ' . $d($s['signed_at']), 'pu-st-done'];
    elseif ($s['status'] === 'odrzucil') $st = ['Odrzucony ' . $d($s['declined_at']), 'pu-st-off'];
    elseif (!$open) $st = [ESign::STATUSES[$s['env_status']] ?? 'Zamknięty', 'pu-st-off'];
    else $st = [$turn ? 'Do podpisu' : 'Czeka na wcześniejsze podpisy', 'pu-st-wait'];
    $items['s' . $s['id']] = ['kind' => 's', 'row' => $s, 'title' => (string)$s['title'], 'from' => (string)($s['created_by_name'] ?: 'Organizacja'),
        'due' => $open ? (string)$s['expires_at'] : '', 'date' => (string)($s['invited_at'] ?: ''), 'open' => $open, 'turn' => $turn, 'st' => $st, 'type' => 'Podpis elektroniczny'];
}
foreach ($reqs as $r) {
    $open = $r['status'] === 'pending';
    $st = $open ? ['Do akceptacji', 'pu-st-wait'] : ($r['status'] === 'accepted' ? ['Zaakceptowany ' . $d($r['decided_at']), 'pu-st-done'] : ['Odmowa ' . $d($r['decided_at']), 'pu-st-off']);
    $items['r' . $r['id']] = ['kind' => 'r', 'row' => $r, 'title' => (string)$r['title'], 'from' => 'Instytucja szkoleniowa' . (count($accounts) > 1 ? ' (' . $r['_acc']['client_name'] . ')' : ''),
        'due' => $open ? (string)$r['due_date'] : '', 'date' => (string)$r['created_at'], 'open' => $open, 'turn' => $open, 'st' => $st, 'type' => 'Akceptacja dokumentu'];
}
uasort($items, fn($a, $b) => [$b['open'], $b['date']] <=> [$a['open'], $a['date']]);
$cur = $items[(string)($_GET['d'] ?? '')] ?? null;
$nOpen = count(array_filter($items, fn($i) => $i['open']));
// Teczka kursanta i zaświadczenia
$files = [];
foreach ($accounts as $a) { try { foreach (TiStudentFolder::files((int)$a['id'], true) as $f) { $f['_acc'] = $a; $files[] = $f; } } catch (\Throwable $e) {} }
$certFiles = array_values(array_filter($files, fn($f) => in_array($f['category'], ['zaswiadczenie', 'certyfikat'], true) && $f['status'] === 'approved'));
if (isset($_GET['d']) && str_starts_with((string)$_GET['d'], 'c') && isset($certById[(int)substr((string)$_GET['d'], 1)])) $cur = ['kind' => 'c', 'row' => $certById[(int)substr((string)$_GET['d'], 1)]];
if ($cur && $cur['kind'] === 'c') { $cr = $cur['row']; $cur['title'] = CERTIFICATE_TYPES[$cr['certificate_type']]['label'] ?? 'Zaświadczenie'; }
// Karty strony
$tabs = ['podpis' => ['Do podpisu', 'bi-pen'], 'dokumenty' => ['Dokumenty', 'bi-file-earmark-check']];
if ($accounts) $tabs['teczka'] = ['Instytucja szkoleniowa', 'bi-mortarboard'];
// Zaświadczenia mają od 2026-12-05 własną sekcję „Certyfikaty i zaświadczenia” (certyfikaty.php); karta zostaje, gdy sekcja jest wyłączona
$certSection = crm_portal_section_on('certyfikaty');
if (($certs || $certFiles) && !$certSection) $tabs['zaswiadczenia'] = ['Zaświadczenia', 'bi-patch-check'];
if ($certSection && (($_GET['karta'] ?? '') === 'zaswiadczenia' || ($cur && $cur['kind'] === 'c'))) {
    header('Location: certyfikaty.php' . ($cur && $cur['kind'] === 'c' ? '?d=' . (int)$cur['row']['id'] : '')); exit;
}
$karta = (string)($_GET['karta'] ?? ($nOpen ? 'podpis' : ($accounts ? 'teczka' : 'dokumenty')));
if (!isset($tabs[$karta])) $karta = 'podpis';
$openItems = array_filter($items, fn($i) => $i['open']);
$doneItems = array_filter($items, fn($i) => !$i['open']);

portal_page_start($cur ? $cur['title'] : 'Dokumenty', $c);
?>
<style>
.pu-doc { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.1rem 1.3rem; }
.pu-doc-body { white-space:pre-wrap; max-height:26rem; overflow:auto; background:#F6F7F9; border-radius:8px; padding:1rem; margin:.75rem 0; }
.pu-st { display:inline-block; font-size:.85rem; font-weight:600; padding:.15rem .55rem; border-radius:6px; white-space:nowrap; }
.pu-st-wait { background:#FFF1D6; color:#5C3A00; } .pu-st-off { background:#FDE2E2; color:#7A1111; } .pu-st-done { background:#DDF3E4; color:#0F4D25; }
.pu-dl { display:grid; grid-template-columns:max-content 1fr; gap:.35rem 1.25rem; margin:0 0 1rem; } .pu-dl dt { font-weight:600; } .pu-dl dd { margin:0; }
.pu-table td, .pu-table th { vertical-align:middle; padding:.7rem .8rem; }
.pu-tabs { display:flex; flex-wrap:wrap; gap:.25rem; list-style:none; padding:0; margin:0 0 1.5rem; border-bottom:1px solid var(--pu-line); }
.pu-tabs a { display:inline-flex; align-items:center; gap:.45rem; min-height:2.75rem; padding:.5rem 1rem; color:var(--pu-ink); text-decoration:none; font-weight:500; border-bottom:3px solid transparent; margin-bottom:-1px; }
.pu-tabs a:hover { color:var(--pu-blue-d); }
.pu-tabs a[aria-current="page"] { color:var(--pu-blue-d); font-weight:700; border-bottom-color:var(--pu-blue); }
html.pu-hc .pu-doc, html.pu-hc .pu-doc-body, html.pu-hc .pu-st { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
</style>
<?php if (!$cur): ?>
<nav aria-label="Rodzaje dokumentów"><ul class="pu-tabs">
  <?php foreach ($tabs as $k => [$l, $i]): ?><li><a href="dokumenty.php?karta=<?= $k ?>"<?= $karta === $k ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?><?= $k === 'podpis' && $nOpen ? '<span class="visually-hidden"> (czekają dokumenty)</span>' : '' ?></a></li><?php endforeach; ?>
</ul></nav>
<?php
/** Tabela dokumentów do podpisu / załatwionych. */
$itemsTable = function (array $list, string $caption) use ($d) { ?>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden"><?= h($caption) ?></caption>
  <thead><tr><th scope="col">Dokument</th><th scope="col">Od kogo</th><th scope="col">Termin</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($list as $k => $i): $fin = $i['kind'] === 's' && $i['row']['env_status'] === 'podpisana' && (string)$i['row']['final_path'] !== ''; ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="dokumenty.php?d=<?= h($k) ?>"><?= h($i['title']) ?></a><span class="d-block small pu-muted fw-normal"><?= h($i['type']) ?><?= $i['date'] ? ' · ' . h($d($i['date'])) : '' ?></span></th>
      <td data-l="Od kogo"><?= h($i['from']) ?></td>
      <td data-l="Termin"><?= $i['due'] ? h($d($i['due'])) : '<span class="pu-muted">—</span>' ?></td>
      <td data-l="Stan"><span class="pu-st <?= $i['st'][1] ?>"><?= h($i['st'][0]) ?></span></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts">
        <?php if ($i['kind'] === 's' && ($fin || (string)($i['row']['original_path'] ?? '') !== '')): ?><a class="btn btn-outline-dark" href="dokumenty.php?view=<?= (int)$i['row']['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($i['title']) ?> (otwiera się w nowej karcie)</span></a><?php endif; ?>
        <?php if ($fin): ?><a class="btn btn-outline-dark" href="dokumenty.php?final=<?= (int)$i['row']['id'] ?>"><i class="bi bi-download" aria-hidden="true"></i><span class="pu-bt">Pobierz PDF</span><span class="visually-hidden">: <?= h($i['title']) ?></span></a><?php endif; ?>
        <?php if ($i['open'] && $i['turn']): ?><a class="btn btn-primary" href="dokumenty.php?d=<?= h($k) ?>"><i class="bi <?= $i['kind'] === 's' ? 'bi-pen' : 'bi-book' ?>" aria-hidden="true"></i><span class="pu-bt"><?= $i['kind'] === 's' ? 'Podpisz' : 'Przeczytaj' ?></span><span class="visually-hidden">: <?= h($i['title']) ?></span></a>
        <?php else: ?><a class="btn btn-outline-dark" href="dokumenty.php?d=<?= h($k) ?>"><i class="bi bi-info-circle" aria-hidden="true"></i><span class="pu-bt">Szczegóły</span><span class="visually-hidden">: <?= h($i['title']) ?></span></a><?php endif; ?>
      </div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php }; ?>
<?php if ($karta === 'teczka'): ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <p class="mb-0">Dokumenty z Twojej kartoteki w instytucji szkoleniowej: umowy, zaświadczenia, orzeczenia i potwierdzenia. Możesz też wysłać nowy dokument.</p>
  <button type="button" class="btn btn-primary" data-pu-dialog="dUp" aria-haspopup="dialog"<?= $preview ? ' disabled' : '' ?>><i class="bi bi-upload me-1" aria-hidden="true"></i>Wyślij dokument</button>
</div>
<?php if (!$files): ?><p class="pu-muted">Teczka jest pusta.</p>
<?php else: ?>
<div class="table-responsive pu-card p-0"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Dokumenty w teczce</caption>
  <thead><tr><th scope="col">Dokument</th><th scope="col">Rodzaj</th><th scope="col">Ważny do</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($files as $f): $vs = TiStudentFolder::validity($f['valid_until']); $mine = in_array($f['source'], ['student', 'parent'], true); ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="dokumenty.php?file=<?= (int)$f['id'] ?>&amp;a=<?= (int)$f['_acc']['id'] ?>" target="_blank" rel="noopener"><?= h($f['title']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
        <span class="d-block small pu-muted fw-normal"><?= h($d($f['created_at'])) ?> · dodał(a): <?= h(TiStudentFolder::SOURCES[$f['source']] ?? '') ?><?= count($accounts) > 1 ? ' · ' . h($f['_acc']['client_name']) : '' ?></span></th>
      <td><?= h(TiStudentFolder::CATEGORIES[$f['category']] ?? '') ?></td>
      <td><?php if (!$f['valid_until']): ?><span class="pu-muted">—</span><?php else: ?><span class="<?= $vs === 'expired' ? 'pu-st pu-st-off' : ($vs === 'soon' ? 'pu-st pu-st-wait' : '') ?>"><?= $vs === 'expired' ? 'Wygasł ' : '' ?><?= h($d($f['valid_until'])) ?></span><?php endif; ?></td>
      <td><?php if ($f['status'] === 'pending'): ?><span class="pu-st pu-st-wait">Czeka na sprawdzenie</span><?php elseif ($f['status'] === 'rejected'): ?><span class="pu-st pu-st-off">Odrzucony</span><?php if ((string)$f['reject_reason'] !== ''): ?><span class="d-block small"><?= h($f['reject_reason']) ?></span><?php endif; ?><?php else: ?><span class="pu-st pu-st-done">Przyjęty</span><?php endif; ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn btn-outline-dark" href="dokumenty.php?file=<?= (int)$f['id'] ?>&amp;a=<?= (int)$f['_acc']['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($f['title']) ?> (otwiera się w nowej karcie)</span></a>
        <?php if ($mine && $f['status'] !== 'approved' && !$preview): ?>
        <form method="post" class="m-0" onsubmit="return confirm('Usunąć ten dokument?')"><?= portal_csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="account" value="<?= (int)$f['_acc']['id'] ?>"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
          <button class="btn btn-outline-dark"><i class="bi bi-trash" aria-hidden="true"></i><span class="pu-bt">Usuń</span><span class="visually-hidden">: <?= h($f['title']) ?></span></button></form>
      <?php endif; ?></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<dialog class="pu-dialog" id="dUp" aria-labelledby="dUpH" aria-describedby="dUpD">
  <form method="post" enctype="multipart/form-data"><?= portal_csrf_field() ?><input type="hidden" name="op" value="upload">
    <h2 class="h4" id="dUpH">Wyślij dokument</h2>
    <p id="dUpD">Na przykład nowe orzeczenie, zaświadczenie albo podpisaną zgodę. Organizator sprawdzi plik i go zatwierdzi.</p>
    <?php if (count($accounts) > 1): ?><label class="form-label" for="upA">Czyj to dokument?</label>
      <select class="form-select mb-2" id="upA" name="account"><?php foreach ($accounts as $a): ?><option value="<?= (int)$a['id'] ?>"><?= h($a['client_name']) ?></option><?php endforeach; ?></select>
    <?php else: ?><input type="hidden" name="account" value="<?= (int)($accounts[0]['id'] ?? 0) ?>"><?php endif; ?>
    <label class="form-label" for="upF">Plik: PDF, JPG, PNG, DOCX albo ODT, do 15 MB <span class="pu-muted">(wymagane)</span></label>
    <input class="form-control mb-2" type="file" id="upF" name="file" required accept="<?= TiStudentFolder::ACCEPT_ATTR ?>">
    <label class="form-label" for="upT">Nazwa dokumentu</label>
    <input class="form-control mb-2" id="upT" name="title" maxlength="200" placeholder="np. Orzeczenie o niepełnosprawności">
    <div class="row g-2">
      <div class="col-sm-6"><label class="form-label" for="upC">Rodzaj</label>
        <select class="form-select" id="upC" name="category"><?php foreach (TiStudentFolder::CATEGORIES as $k => $l): if ($k === 'potwierdzenie') continue; ?><option value="<?= h($k) ?>"<?= $k === 'inne' ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-6"><label class="form-label" for="upV">Ważny do (jeśli dotyczy)</label><input class="form-control" type="date" id="upV" name="valid_until"></div>
    </div>
    <label class="form-label mt-2" for="upN">Uwagi (nieobowiązkowe)</label>
    <input class="form-control" id="upN" name="note" maxlength="1000">
    <div class="d-flex flex-wrap gap-2 mt-3"><button class="btn btn-primary">Wyślij</button><button type="button" class="btn btn-outline-dark" data-pu-close>Anuluj</button></div>
  </form>
</dialog>
<?php elseif ($karta === 'podpis'): ?>
<p>Dokumenty, które czekają na Twój podpis albo akceptację. Podpisujesz kodem, który wyślemy SMS-em lub e-mailem. Podpisane znajdziesz w karcie Dokumenty.</p>
<?php if (!$openItems): ?><p class="pu-muted">Nic nie czeka na Twój podpis.</p>
<?php else: $itemsTable($openItems, 'Dokumenty czekające na podpis'); endif; ?>
<?php elseif ($karta === 'dokumenty'): ?>
<p>Dokumenty podpisane i załatwione. Podpisany dokument pobierzesz jako PDF, gdy podpiszą go wszystkie osoby.</p>
<?php if (!$doneItems): ?><p class="pu-muted">Nie masz jeszcze podpisanych dokumentów.</p>
<?php else: $itemsTable($doneItems, 'Dokumenty podpisane i załatwione'); endif; ?>
<?php else: /* zaświadczenia */ ?>
<p>Zaświadczenia wydane przez organizację oraz zaświadczenia i certyfikaty z kartoteki instytucji szkoleniowej.</p>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Zaświadczenia</caption>
  <thead><tr><th scope="col">Zaświadczenie</th><th scope="col">Numer</th><th scope="col">Wydane</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($certs as $r): $lbl = CERTIFICATE_TYPES[$r['certificate_type']]['label'] ?? 'Zaświadczenie'; ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="dokumenty.php?d=c<?= (int)$r['id'] ?>"><?= h($lbl) ?></a><?php if (trim((string)$r['cel']) !== ''): ?><span class="d-block small pu-muted fw-normal">Cel: <?= h($r['cel']) ?></span><?php endif; ?></th>
      <td data-l="Numer"><?= h($r['cert_number'] ?: '—') ?></td>
      <td data-l="Wydane"><?= h($d($r['issued_at'])) ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts">
        <?php if ((string)$r['certificate_file'] !== ''): ?><a class="btn btn-outline-dark" href="dokumenty.php?cert=<?= (int)$r['id'] ?>&amp;inline=1" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($lbl) ?> (otwiera się w nowej karcie)</span></a>
        <a class="btn btn-outline-dark" href="dokumenty.php?cert=<?= (int)$r['id'] ?>"><i class="bi bi-download" aria-hidden="true"></i><span class="pu-bt">Pobierz</span><span class="visually-hidden">: <?= h($lbl) ?></span></a><?php endif; ?>
        <a class="btn btn-outline-dark" href="dokumenty.php?d=c<?= (int)$r['id'] ?>"><i class="bi bi-info-circle" aria-hidden="true"></i><span class="pu-bt">Szczegóły</span><span class="visually-hidden">: <?= h($lbl) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  <?php foreach ($certFiles as $f): ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="dokumenty.php?file=<?= (int)$f['id'] ?>&amp;a=<?= (int)$f['_acc']['id'] ?>" target="_blank" rel="noopener"><?= h($f['title']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a><span class="d-block small pu-muted fw-normal"><?= h(TiStudentFolder::CATEGORIES[$f['category']] ?? '') ?> · instytucja szkoleniowa<?= $f['valid_until'] ? ' · ważny do ' . h($d($f['valid_until'])) : '' ?></span></th>
      <td data-l="Numer"><span class="pu-muted">—</span></td>
      <td data-l="Wydane"><?= h($d($f['created_at'])) ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn btn-outline-dark" href="dokumenty.php?file=<?= (int)$f['id'] ?>&amp;a=<?= (int)$f['_acc']['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Podgląd</span><span class="visually-hidden">: <?= h($f['title']) ?> (otwiera się w nowej karcie)</span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; /* karta */ ?>
<?php elseif ($cur['kind'] === 'c'): $r = $cur['row']; ?>
<p><a href="dokumenty.php?karta=zaswiadczenia"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Wszystkie zaświadczenia</a></p>
<div class="pu-doc">
  <dl class="pu-dl">
    <?php if ($r['cert_number']): ?><dt>Numer</dt><dd><?= h($r['cert_number']) ?></dd><?php endif; ?>
    <dt>Wydane</dt><dd><?= h($d($r['issued_at'])) ?><?= trim((string)$r['issued_by_name']) !== '' ? ', ' . h($r['issued_by_name']) : '' ?></dd>
    <?php if (trim((string)$r['cel']) !== ''): ?><dt>Cel</dt><dd><?= h($r['cel']) ?></dd><?php endif; ?>
    <?php if ($r['verify_code']): ?><dt>Kod weryfikacji</dt><dd><a href="<?= h(certificate_verify_url((string)$r['verify_code'])) ?>" target="_blank" rel="noopener"><?= h($r['verify_code']) ?><span class="visually-hidden"> (sprawdź autentyczność, nowa karta)</span></a></dd><?php endif; ?>
  </dl>
  <?php if (trim(strip_tags((string)$r['certificate_content'])) !== ''): ?><h2 class="h6 fw-bold">Treść</h2><div class="pu-doc-body" tabindex="0" role="region" aria-label="Treść zaświadczenia"><?= h(trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string)$r['certificate_content'])), ENT_QUOTES, 'UTF-8'))) ?></div><?php endif; ?>
  <div class="d-flex flex-wrap gap-2">
    <?php if ((string)$r['certificate_file'] !== ''): ?><a class="btn btn-primary" href="dokumenty.php?cert=<?= (int)$r['id'] ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz zaświadczenie</a><?php endif; ?>
    <button type="button" class="btn btn-outline-dark" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Drukuj</button>
  </div>
</div>
<?php else: $i = $cur; $row = $i['row']; ?>
<p><a href="dokumenty.php?karta=<?= $i['open'] ? 'podpis' : 'dokumenty' ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= $i['open'] ? 'Wszystkie dokumenty do podpisu' : 'Wszystkie dokumenty' ?></a></p>
<div class="pu-doc">
  <dl class="pu-dl">
    <dt>Rodzaj</dt><dd><?= h($i['type']) ?></dd>
    <dt>Od kogo</dt><dd><?= h($i['from']) ?></dd>
    <dt>Stan</dt><dd><span class="pu-st <?= $i['st'][1] ?>"><?= h($i['st'][0]) ?></span></dd>
    <?php if ($i['date']): ?><dt>Wysłany</dt><dd><?= h($d($i['date'])) ?></dd><?php endif; ?>
    <?php if ($i['due']): ?><dt>Termin</dt><dd><?= h($d($i['due'])) ?></dd><?php endif; ?>
  </dl>
<?php if ($i['kind'] === 's'): $s = $row; ?>
  <?php if (trim((string)$s['message']) !== ''): ?><h2 class="h6 fw-bold">Wiadomość</h2><p><?= nl2br(h($s['message'])) ?></p><?php endif; ?>
  <?php if ($i['open'] && $i['turn']): ?>
  <p>Po kliknięciu zobaczysz cały dokument. Podpiszesz go kodem z SMS-a albo e-maila.</p>
  <form method="post" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="sign"><input type="hidden" name="signer" value="<?= (int)$s['id'] ?>">
    <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>><i class="bi bi-pen me-1" aria-hidden="true"></i>Przeczytaj i podpisz</button></form>
  <?php elseif ($i['open']): ?><p class="mb-0">Podpiszesz, gdy dokument podpiszą osoby przed Tobą. Wyślemy Ci wtedy e-mail.</p>
  <?php elseif ($s['env_status'] === 'podpisana' && (string)$s['final_path'] !== ''): ?><p>Dokument podpisały wszystkie osoby. Kopię wysłaliśmy też e-mailem.</p>
  <a class="btn btn-primary" href="dokumenty.php?final=<?= (int)$s['id'] ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz podpisany dokument (PDF)</a>
  <?php elseif ($s['status'] === 'podpisal'): ?><p class="mb-0">Podpisałeś(-aś) ten dokument. Gdy podpiszą go wszystkie osoby, pobierzesz go tutaj i dostaniesz e-mailem.</p>
  <?php elseif ($s['status'] === 'odrzucil' && trim((string)$s['decline_reason']) !== ''): ?><p class="mb-0"><strong>Twój powód:</strong> <?= h($s['decline_reason']) ?></p><?php endif; ?>
  <?php if ((string)($s['original_path'] ?? '') !== '' || (string)$s['final_path'] !== ''): ?><p class="mt-3 mb-0"><a class="btn btn-outline-dark" href="dokumenty.php?view=<?= (int)$s['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-eye me-1" aria-hidden="true"></i>Podgląd dokumentu<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a></p><?php endif; ?>
<?php else: $r = $row; $rid = (int)$r['id']; $acc = $r['_acc']; $can = TiStudentFolder::canDecide($acc, 'student'); ?>
  <?php if ((string)$r['body'] !== ''): ?><h2 class="h6 fw-bold">Treść</h2><div class="pu-doc-body" tabindex="0" role="region" aria-label="Treść dokumentu"><?= h($r['body']) ?></div><?php endif; ?>
  <?php if ($r['file_id']): ?><p><a href="dokumenty.php?file=<?= (int)$r['file_id'] ?>&amp;a=<?= (int)$acc['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>Otwórz załącznik<span class="visually-hidden"> (nowa karta)</span></a></p><?php endif; ?>
  <?php if ($r['confirm_file_id']): ?><p><a href="dokumenty.php?file=<?= (int)$r['confirm_file_id'] ?>&amp;a=<?= (int)$acc['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-check me-1" aria-hidden="true"></i>Potwierdzenie akceptacji (PDF)<span class="visually-hidden">, nowa karta</span></a></p><?php endif; ?>
  <?php if ($r['status'] === 'declined' && (string)$r['decline_reason'] !== ''): ?><p><strong>Twój powód odmowy:</strong> <?= h($r['decline_reason']) ?></p><?php endif; ?>
  <?php if ($i['open'] && !$can): ?><p class="mb-0">Ten dokument akceptuje opiekun w panelu rodzica.</p>
  <?php elseif ($i['open']): ?>
  <form method="post" class="mt-3"><?= portal_csrf_field() ?><input type="hidden" name="account" value="<?= (int)$acc['id'] ?>"><input type="hidden" name="request_id" value="<?= $rid ?>">
    <div class="mb-2" style="max-width:24rem"><label class="form-label" for="nm<?= $rid ?>">Imię i nazwisko</label>
      <input class="form-control" id="nm<?= $rid ?>" name="name" value="<?= h($acc['client_name']) ?>" required autocomplete="name"></div>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="cf<?= $rid ?>">
      <label class="form-check-label" for="cf<?= $rid ?>">Znam treść dokumentu<?= $r['file_id'] ? ' i załącznika' : '' ?> i akceptuję go.</label></div>
    <div class="d-flex flex-wrap gap-2 align-items-start">
      <button class="btn btn-primary" name="op" value="accept"<?= $preview ? ' disabled' : '' ?>>Akceptuję</button>
      <details><summary class="btn btn-outline-dark">Nie akceptuję</summary>
        <div class="mt-2" style="max-width:26rem"><label class="form-label" for="rs<?= $rid ?>">Dlaczego? Organizator zobaczy ten powód.</label>
          <textarea class="form-control mb-2" id="rs<?= $rid ?>" name="reason" rows="2"></textarea>
          <button class="btn btn-outline-danger" name="op" value="decline"<?= $preview ? ' disabled' : '' ?>>Wyślij odmowę</button></div>
      </details>
    </div>
  </form>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php endif; ?>
<?php portal_page_end();
