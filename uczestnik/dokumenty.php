<?php
/**
 * uczestnik/dokumenty.php — „Dokumenty do podpisu” w Portalu beneficjenta (2026-12-03).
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
    if ($emails) $signers = db_all("SELECT s.*, e.title, e.message, e.status AS env_status, e.expires_at, e.completed_at, e.created_by_name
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

portal_page_start($cur ? $cur['title'] : 'Dokumenty do podpisu', $c);
?>
<style>
.pu-doc { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1.1rem 1.3rem; }
.pu-doc-body { white-space:pre-wrap; max-height:26rem; overflow:auto; background:#F6F7F9; border-radius:8px; padding:1rem; margin:.75rem 0; }
.pu-st { display:inline-block; font-size:.85rem; font-weight:600; padding:.15rem .55rem; border-radius:6px; white-space:nowrap; }
.pu-st-wait { background:#FFF1D6; color:#5C3A00; } .pu-st-off { background:#FDE2E2; color:#7A1111; } .pu-st-done { background:#DDF3E4; color:#0F4D25; }
.pu-dl { display:grid; grid-template-columns:max-content 1fr; gap:.35rem 1.25rem; margin:0 0 1rem; } .pu-dl dt { font-weight:600; } .pu-dl dd { margin:0; }
.pu-table td, .pu-table th { vertical-align:middle; padding:.7rem .8rem; }
html.pu-hc .pu-doc, html.pu-hc .pu-doc-body, html.pu-hc .pu-st { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
</style>
<?php if (!$cur): ?>
<p>Tu znajdziesz dokumenty, które czekają na Twój podpis albo akceptację, i te już załatwione. Podpisujesz kodem, który wyślemy SMS-em lub e-mailem.</p>
<?php if (!$items): ?><p class="pu-muted">Nie masz jeszcze żadnych dokumentów.</p>
<?php else: ?>
<p class="fw-semibold"><?= $nOpen ? 'Czeka na Ciebie: ' . $nOpen : 'Nic nie czeka na Twój podpis.' ?></p>
<div class="table-responsive pu-card p-0"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Dokumenty do podpisu i załatwione</caption>
  <thead><tr><th scope="col">Dokument</th><th scope="col">Od kogo</th><th scope="col">Termin</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($items as $k => $i): ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="dokumenty.php?d=<?= h($k) ?>"><?= h($i['title']) ?></a><span class="d-block small pu-muted fw-normal"><?= h($i['type']) ?></span></th>
      <td><?= h($i['from']) ?></td>
      <td><?= $i['due'] ? h($d($i['due'])) : '<span class="pu-muted">—</span>' ?></td>
      <td><span class="pu-st <?= $i['st'][1] ?>"><?= h($i['st'][0]) ?></span></td>
      <td class="text-end"><a class="btn <?= $i['open'] && $i['turn'] ? 'btn-primary' : 'btn-outline-dark' ?> btn-sm" href="dokumenty.php?d=<?= h($k) ?>"><?= $i['open'] && $i['turn'] ? ($i['kind'] === 's' ? 'Podpisz' : 'Przeczytaj') : 'Szczegóły' ?><span class="visually-hidden">: <?= h($i['title']) ?></span></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php else: $i = $cur; $row = $i['row']; ?>
<p><a href="dokumenty.php"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Wszystkie dokumenty</a></p>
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
  <?php elseif ($s['status'] === 'podpisal'): ?><p class="mb-0">Podpisany dokument z potwierdzeniem wysłaliśmy e-mailem, gdy podpisały go wszystkie osoby.</p>
  <?php elseif ($s['status'] === 'odrzucil' && trim((string)$s['decline_reason']) !== ''): ?><p class="mb-0"><strong>Twój powód:</strong> <?= h($s['decline_reason']) ?></p><?php endif; ?>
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
