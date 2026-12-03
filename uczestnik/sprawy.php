<?php
/**
 * uczestnik/sprawy.php — sprawy kontaktu i wiadomości z Fundacją.
 * Uczestnik widzi tytuł, numer i status swoich spraw oraz tylko wiadomości portalu: własne (crm_case_notes.portal=1)
 * i odpowiedzi zespołu oznaczone „widoczna w portalu” (portal=2). Notatki wewnętrzne zespołu są niewidoczne.
 * „Napisz do nas” zakłada nową sprawę (opiekun kontaktu, powiadomienie, automatyzacje „Nowa sprawa”).
 * Karty jak w Dokumentach (2026-12-04): Sprawy, Komunikaty z działań (modules/action_comms, filtr po działaniu),
 * Z panelu kursanta (komunikaty placówki TI, odczyt wspólny z panelem), E-maile i SMS-y (historia crm_communications).
 *   ?karta=sprawy|komunikaty|panel|email|sms   ?a=ID (filtr działania)   ?m=a{id}|t{id}|c{id} (komunikat, odczyt)
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('sprawy')) { header('Location: index.php'); exit; }
$cid = (int)$c['id'];
$cases = db_all("SELECT * FROM crm_cases WHERE contact_id=? ORDER BY updated_at DESC LIMIT 50", [$cid]);
$by_id = array_column($cases, null, 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    crm_portal_csrf_check();
    $body = trim((string)($_POST['body'] ?? ''));
    $op = (string)($_POST['op'] ?? '');
    if ($body === '' || mb_strlen($body) > 5000) { portal_flash('err', 'Wpisz treść wiadomości (do 5000 znaków).'); header('Location: sprawy.php'); exit; }
    $now = date('Y-m-d H:i:s');
    if ($op === 'new') {
        $title = trim((string)($_POST['title'] ?? '')) ?: mb_strimwidth($body, 0, 60, '…');
        $case_id = (int)db_insert('crm_cases', ['contact_id' => $cid, 'title' => 'Portal: ' . mb_substr($title, 0, 150), 'description' => $body,
            'status' => 'open', 'priority' => 'medium', 'owner_id' => ((int)$c['owner_id']) ?: null, 'created_by' => null, 'created_at' => $now, 'updated_at' => $now]);
        if (function_exists('crm_case_ensure_number')) { try { crm_case_ensure_number($case_id); } catch (\Throwable $e) {} }
        db_insert('crm_case_notes', ['case_id' => $case_id, 'body' => $body, 'created_by' => null, 'created_at' => $now, 'portal' => 1]);
        try { require_once dirname(__DIR__) . '/includes/crm_automation.php'; crm_automation_fire('case_created', $cid, ['case_id' => $case_id]); } catch (\Throwable $e) {}
        crm_portal_notify_owner($c, 'Nowa wiadomość z portalu: ' . $title, APP_URL . '/crm/cases/view.php?id=' . $case_id);
        crm_portal_log($cid, 'case_new', (string)$case_id);
        portal_flash('ok', 'Wiadomość wysłana. Odpowiemy najszybciej, jak to możliwe — odpowiedź zobaczysz tutaj.');
        header('Location: sprawy.php?id=' . $case_id); exit;
    }
    if ($op === 'reply' && isset($by_id[(int)($_POST['case_id'] ?? 0)])) {
        $case_id = (int)$_POST['case_id'];
        db_insert('crm_case_notes', ['case_id' => $case_id, 'body' => $body, 'created_by' => null, 'created_at' => $now, 'portal' => 1]);
        if (crm_case_is_closed((string)$by_id[$case_id]['status'])) db_exec("UPDATE crm_cases SET status='open', closed_at=NULL WHERE id=?", [$case_id]);
        db_exec("UPDATE crm_cases SET updated_at=? WHERE id=?", [$now, $case_id]);
        crm_portal_notify_owner($c, 'Odpowiedź z portalu: ' . $by_id[$case_id]['title'], APP_URL . '/crm/cases/view.php?id=' . $case_id . '#notes');
        crm_portal_log($cid, 'case_reply', (string)$case_id);
        portal_flash('ok', 'Wiadomość dodana do sprawy.');
        header('Location: sprawy.php?id=' . $case_id); exit;
    }
    header('Location: sprawy.php'); exit;
}

$open = (int)($_GET['id'] ?? 0);
require_once dirname(__DIR__) . '/modules/action_comms/logic/actionComms.php';
$acMsgs = action_comms_for_contact($cid);
// Komunikaty placówki TI (panel kursanta): ta sama lista i odczyt co w karty30/ti/kursant (?tab=komunikaty)
$tiAcc = crm_portal_section_on('kursant') ? crm_portal_student_accounts($cid) : [];
$tiNotes = [];
if ($tiAcc) {
    try {
        require_once dirname(__DIR__) . '/includes/ti_notices.php';
        ti_notices_migrate();
        foreach ($tiAcc as $a) foreach (ti_notices_list_for_student((int)$a['id']) as $n) {
            $id = (int)$n['id'];
            if (!isset($tiNotes[$id])) { $n['is_read'] = (int)$n['is_read'] > 0; $tiNotes[$id] = $n; }
            elseif (!(int)$n['is_read']) $tiNotes[$id]['is_read'] = false;
        }
    } catch (\Throwable $e) {}
}
$comm = function (string $ch) use ($cid) {
    try { return db_all("SELECT id, subject, body, sent_at, status, template_name FROM crm_communications WHERE contact_id=? AND channel=? AND direction='out' ORDER BY sent_at DESC, id DESC LIMIT 200", [$cid, $ch]); }
    catch (\Throwable $e) { return []; }
};
$emails = $comm('email'); $smses = $comm('sms');
$plain = fn($t) => trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</p>|</div>|</h[1-6]>|</li>#i', "\n", (string)$t)), ENT_QUOTES, 'UTF-8'));

// Szczegóły komunikatu / wiadomości (?m=…); otwarcie = przeczytany
$m = (string)($_GET['m'] ?? ''); $cur = null;
if ($m !== '' && preg_match('/\A([atc])(\d+)\z/', $m, $mm)) {
    $mid = (int)$mm[2];
    if ($mm[1] === 'a') { foreach ($acMsgs as $x) if ((int)$x['id'] === $mid) $cur = ['k' => 'a', 'title' => $x['title'], 'body' => '', 'html' => action_comms_body_html((string)$x['body']), 'date' => $x['created_at'], 'from' => 'Działanie: ' . $x['action_name'], 'back' => 'komunikaty'];
        if ($cur && !crm_portal_is_preview()) action_comms_mark_read($mid, $cid); }
    if ($mm[1] === 't' && isset($tiNotes[$mid])) { $x = $tiNotes[$mid]; $cur = ['k' => 't', 'title' => $x['title'], 'body' => $plain($x['body']), 'date' => $x['created_at'], 'from' => 'Instytucja szkoleniowa' . ($x['author_name'] ? ' · ' . $x['author_name'] : ''), 'back' => 'panel'];
        if (!crm_portal_is_preview()) foreach ($tiAcc as $a) ti_notices_mark_read($mid, (int)$a['id']); }
    if ($mm[1] === 'c') { foreach (array_merge($emails, $smses) as $x) if ((int)$x['id'] === $mid) $cur = ['k' => 'c', 'title' => (string)($x['subject'] ?: 'Wiadomość SMS'), 'body' => $plain($x['body']), 'date' => $x['sent_at'], 'from' => (string)($x['template_name'] ?: 'Fundacja'), 'back' => in_array($x, $smses, true) ? 'sms' : 'email']; }
}

$acUnread = count(array_filter($acMsgs, fn($x) => !$x['read_at']));
$tiUnread = count(array_filter($tiNotes, fn($x) => !$x['is_read']));
$tabs = ['sprawy' => ['Sprawy', 'bi-chat-left-text'], 'komunikaty' => ['Komunikaty z działań', 'bi-broadcast']];
if ($tiAcc) $tabs['panel'] = ['Z panelu kursanta', 'bi-mortarboard'];
$tabs['email'] = ['E-maile', 'bi-envelope'];
$tabs['sms'] = ['SMS-y', 'bi-phone'];
$karta = (string)($_GET['karta'] ?? ($acUnread ? 'komunikaty' : ($tiUnread ? 'panel' : 'sprawy')));
if (!isset($tabs[$karta])) $karta = 'sprawy';
$d = fn($v) => $v ? date('d.m.Y', strtotime((string)$v)) : '';
$preview = crm_portal_is_preview();

portal_page_start($cur ? $cur['title'] : 'Sprawy i wiadomości', $c);
if ($cur): ?>
  <p><a href="sprawy.php?karta=<?= h($cur['back']) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= h($tabs[$cur['back']][0] ?? 'Wróć') ?></a></p>
  <article class="pu-card" aria-labelledby="hMsg">
    <h2 class="h4 mb-1" id="hMsg"><?= h($cur['title']) ?></h2>
    <p class="pu-muted mb-3"><?= h($cur['from']) ?> · <?= h(date('d.m.Y H:i', strtotime((string)$cur['date']))) ?></p>
    <?php if (isset($cur['html'])): ?><div class="pu-rich"><?= $cur['html'] ?></div><?php else: ?><div class="pu-pre"><?= h($cur['body']) ?></div><?php endif; ?>
  </article>
  <style>.pu-rich p { margin:0 0 1em; } .pu-rich table { border-collapse:collapse; } .pu-rich th, .pu-rich td { border:1px solid var(--pu-line); padding:.35rem .6rem; }</style>
<?php elseif ($open && isset($by_id[$open])):
    $k = $by_id[$open];
    $msgs = db_all("SELECT n.body, n.created_at, n.portal, u.first_name, u.name FROM crm_case_notes n LEFT JOIN users u ON u.id=n.created_by
                    WHERE n.case_id=? AND n.portal IN (1,2) ORDER BY n.created_at, n.id", [$open]);
?>
  <p><a href="sprawy.php?karta=sprawy"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wszystkie sprawy</a></p>
  <section class="pu-card mb-3" aria-labelledby="hCase">
    <h2 class="h5 mb-1" id="hCase"><?= h(preg_replace('/^Portal: /', '', (string)$k['title'])) ?></h2>
    <p class="pu-muted mb-3"><?= h((string)($k['case_number'] ?? '')) ?> · <?= h(crm_case_status_label((string)$k['status'])) ?> · założona <?= portal_date($k['created_at']) ?></p>
    <?php if (!$msgs): ?><p class="pu-muted">W tej sprawie nie ma jeszcze wiadomości w portalu.</p><?php endif; ?>
    <ol class="list-unstyled mb-0" role="list" aria-label="Wiadomości w sprawie">
    <?php foreach ($msgs as $mg): $mine = (int)$mg['portal'] === 1; ?>
      <li class="mb-3 p-3 rounded pu-msg<?= $mine ? ' pu-msg-me' : '' ?>">
        <div class="small fw-semibold mb-1"><?= $mine ? 'Ty' : h(trim((string)($mg['first_name'] ?: $mg['name'])) ?: 'Fundacja') ?> · <?= date('d.m.Y H:i', strtotime($mg['created_at'])) ?></div>
        <div><?= nl2br(h((string)$mg['body'])) ?></div>
      </li>
    <?php endforeach; ?>
    </ol>
  </section>
  <form method="post" class="pu-card"><?= portal_csrf_field() ?><input type="hidden" name="op" value="reply"><input type="hidden" name="case_id" value="<?= $open ?>">
    <label class="form-label fw-semibold" for="body">Twoja wiadomość <span class="fw-normal pu-muted">(wymagane)</span></label>
    <textarea class="form-control mb-1" id="body" name="body" rows="5" maxlength="5000" required aria-describedby="bodyHelp"></textarea>
    <p class="form-text mb-3" id="bodyHelp">Do 5000 znaków. Odpowiedź zobaczysz w tej sprawie i dostaniesz o niej e-mail.</p>
    <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>>Wyślij</button>
  </form>
<?php else: ?>
<nav aria-label="Rodzaje wiadomości"><ul class="pu-tabs">
  <?php foreach ($tabs as $k => [$l, $i]): $new = ($k === 'komunikaty' && $acUnread) || ($k === 'panel' && $tiUnread); ?><li><a href="sprawy.php?karta=<?= $k ?>"<?= $karta === $k ? ' aria-current="page"' : '' ?>><i class="bi <?= $i ?>" aria-hidden="true"></i><?= h($l) ?><?= $new ? '<span class="visually-hidden"> (są nowe)</span><span class="pu-dot" aria-hidden="true"></span>' : '' ?></a></li><?php endforeach; ?>
</ul></nav>
<?php if ($karta === 'sprawy'): ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <p class="mb-0">Twoje sprawy i rozmowy z Fundacją. Napisz, jeśli masz pytanie albo coś chcesz zgłosić. Odpowiedź zobaczysz tutaj.</p>
  <button type="button" class="btn btn-primary" data-pu-dialog="dNew" aria-haspopup="dialog"<?= $preview ? ' disabled' : '' ?>><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Napisz do nas</button>
</div>
<?php if (!$cases): ?><p class="pu-muted">Nie masz jeszcze żadnych spraw.</p>
<?php else: ?>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Twoje sprawy</caption>
  <thead><tr><th scope="col">Sprawa</th><th scope="col">Numer</th><th scope="col">Ostatnia zmiana</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($cases as $k):
    $t = preg_replace('/^Portal: /', '', (string)$k['title']); $closed = crm_case_is_closed((string)$k['status']);
    $n = (int)(db_one("SELECT COUNT(*) n FROM crm_case_notes WHERE case_id=? AND portal=2", [(int)$k['id']])['n'] ?? 0); ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="sprawy.php?id=<?= (int)$k['id'] ?>"><?= h($t) ?></a><span class="d-block small pu-muted fw-normal">założona <?= h($d($k['created_at'])) ?><?= $n ? ' · są odpowiedzi Fundacji' : '' ?></span></th>
      <td data-l="Numer"><?= h((string)($k['case_number'] ?? '')) ?: '<span class="pu-muted">—</span>' ?></td>
      <td data-l="Ostatnia zmiana"><?= h($d($k['updated_at'])) ?></td>
      <td data-l="Stan"><span class="pu-st <?= $closed ? 'pu-st-done' : 'pu-st-wait' ?>"><?= h(crm_case_status_label((string)$k['status'])) ?></span></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn btn-outline-dark" href="sprawy.php?id=<?= (int)$k['id'] ?>"><i class="bi bi-chat-left-text" aria-hidden="true"></i><span class="pu-bt">Otwórz</span><span class="visually-hidden">: <?= h($t) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<dialog class="pu-dialog" id="dNew" aria-labelledby="hNew" aria-describedby="dNewD">
  <form method="post"><?= portal_csrf_field() ?><input type="hidden" name="op" value="new">
    <h2 class="h4" id="hNew">Napisz do nas</h2>
    <p id="dNewD">Odpowiemy najszybciej, jak to możliwe. Odpowiedź zobaczysz w zakładce Sprawy i dostaniesz o niej e-mail.</p>
    <label class="form-label fw-semibold" for="title">Temat <span class="fw-normal pu-muted">(nieobowiązkowy)</span></label>
    <input class="form-control mb-3" id="title" name="title" maxlength="150" placeholder="np. Pytanie o zajęcia w maju">
    <label class="form-label fw-semibold" for="body">Wiadomość <span class="fw-normal pu-muted">(wymagane)</span></label>
    <textarea class="form-control mb-1" id="body" name="body" rows="5" maxlength="5000" required aria-describedby="bodyHelp"></textarea>
    <p class="form-text mb-3" id="bodyHelp">Do 5000 znaków.</p>
    <div class="d-flex flex-wrap gap-2"><button class="btn btn-primary">Wyślij wiadomość</button><button type="button" class="btn btn-outline-dark" data-pu-close>Anuluj</button></div>
  </form>
</dialog>
<?php elseif ($karta === 'komunikaty'):
  $acts = []; foreach ($acMsgs as $x) $acts[(int)$x['action_id']] = (string)$x['action_name'];
  $fa = (int)($_GET['a'] ?? 0); if (!isset($acts[$fa])) $fa = 0;
  $list = $fa ? array_filter($acMsgs, fn($x) => (int)$x['action_id'] === $fa) : $acMsgs; ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
  <p class="mb-0">Komunikaty od organizatorów działań, w których bierzesz udział.</p>
  <?php if (count($acts) > 1): ?>
  <form method="get" class="d-flex flex-wrap align-items-end gap-2" role="search" aria-label="Filtr komunikatów"><input type="hidden" name="karta" value="komunikaty">
    <div><label class="form-label mb-1" for="fa">Działanie</label>
      <select class="form-select" id="fa" name="a"><option value="">Wszystkie działania</option><?php foreach ($acts as $i => $n): ?><option value="<?= $i ?>"<?= $fa === $i ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></div>
    <button class="btn btn-outline-dark">Pokaż</button>
  </form>
  <?php endif; ?>
</div>
<?php if (!$list): ?><p class="pu-muted">Nie masz jeszcze komunikatów z działań.</p>
<?php else: ?>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Komunikaty z działań</caption>
  <thead><tr><th scope="col">Komunikat</th><th scope="col">Działanie</th><th scope="col">Data</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($list as $x): ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="sprawy.php?m=a<?= (int)$x['id'] ?>"><?= h($x['title']) ?></a><span class="d-block small pu-muted fw-normal"><?= h(mb_strimwidth(preg_replace('/\s+/', ' ', action_comms_body_text((string)$x['body'])), 0, 110, '…')) ?></span></th>
      <td data-l="Działanie"><?= h((string)$x['action_name']) ?></td>
      <td data-l="Data"><?= h($d($x['created_at'])) ?></td>
      <td data-l="Stan"><span class="pu-st <?= $x['read_at'] ? 'pu-st-done' : 'pu-st-wait' ?>"><?= $x['read_at'] ? 'Przeczytany' : 'Nowy' ?></span></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn <?= $x['read_at'] ? 'btn-outline-dark' : 'btn-primary' ?>" href="sprawy.php?m=a<?= (int)$x['id'] ?>"><i class="bi bi-book" aria-hidden="true"></i><span class="pu-bt">Przeczytaj</span><span class="visually-hidden">: <?= h($x['title']) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php elseif ($karta === 'panel'): ?>
<p class="mb-3">Komunikaty instytucji szkoleniowej, te same co w panelu kursanta. Przeczytane tutaj są przeczytane też tam.</p>
<?php if (!$tiNotes): ?><p class="pu-muted">Nie ma teraz komunikatów.</p>
<?php else: ?>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden">Komunikaty z panelu kursanta</caption>
  <thead><tr><th scope="col">Komunikat</th><th scope="col">Data</th><th scope="col">Stan</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($tiNotes as $x): ?>
    <tr>
      <th scope="row" class="fw-semibold"><?= !empty($x['is_pinned']) ? '<i class="bi bi-pin-angle me-1" aria-hidden="true"></i><span class="visually-hidden">Przypięty: </span>' : '' ?><a href="sprawy.php?m=t<?= (int)$x['id'] ?>"><?= h($x['title']) ?></a><span class="d-block small pu-muted fw-normal"><?= h(mb_strimwidth(preg_replace('/\s+/', ' ', $plain($x['body'])), 0, 110, '…')) ?></span></th>
      <td data-l="Data"><?= h($d($x['created_at'])) ?></td>
      <td data-l="Stan"><span class="pu-st <?= $x['is_read'] ? 'pu-st-done' : 'pu-st-wait' ?>"><?= $x['is_read'] ? 'Przeczytany' : 'Nowy' ?></span></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn <?= $x['is_read'] ? 'btn-outline-dark' : 'btn-primary' ?>" href="sprawy.php?m=t<?= (int)$x['id'] ?>"><i class="bi bi-book" aria-hidden="true"></i><span class="pu-bt">Przeczytaj</span><span class="visually-hidden">: <?= h($x['title']) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php else: $list = $karta === 'sms' ? $smses : $emails; $isSms = $karta === 'sms'; ?>
<p class="mb-3"><?= $isSms ? 'SMS-y, które wysłaliśmy do Ciebie.' : 'E-maile, które wysłaliśmy do Ciebie.' ?> Tu jest ich historia.</p>
<?php if (!$list): ?><p class="pu-muted"><?= $isSms ? 'Nie wysłaliśmy jeszcze do Ciebie SMS-ów.' : 'Nie wysłaliśmy jeszcze do Ciebie e-maili.' ?></p>
<?php else: ?>
<div class="table-responsive pu-card p-0 pu-ltable"><table class="table pu-table mb-0">
  <caption class="visually-hidden"><?= $isSms ? 'Historia SMS-ów' : 'Historia e-maili' ?></caption>
  <thead><tr><th scope="col"><?= $isSms ? 'Treść' : 'Temat' ?></th><th scope="col">Data</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
  <tbody>
  <?php foreach ($list as $x): $t = $isSms ? mb_strimwidth($plain($x['body']), 0, 90, '…') : ((string)$x['subject'] ?: '(bez tematu)'); ?>
    <tr>
      <th scope="row" class="fw-semibold"><a href="sprawy.php?m=c<?= (int)$x['id'] ?>"><?= h($t) ?></a><?php if ((string)$x['template_name'] !== ''): ?><span class="d-block small pu-muted fw-normal"><?= h($x['template_name']) ?></span><?php endif; ?></th>
      <td data-l="Data"><?= h($d($x['sent_at'])) ?></td>
      <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><a class="btn btn-outline-dark" href="sprawy.php?m=c<?= (int)$x['id'] ?>"><i class="bi bi-eye" aria-hidden="true"></i><span class="pu-bt">Pokaż</span><span class="visually-hidden">: <?= h($t) ?></span></a></div></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php endif; ?>
<?php endif;
portal_page_end();
