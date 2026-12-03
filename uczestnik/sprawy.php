<?php
/**
 * uczestnik/sprawy.php — sprawy kontaktu i wiadomości z Fundacją.
 * Uczestnik widzi tytuł, numer i status swoich spraw oraz tylko wiadomości portalu: własne (crm_case_notes.portal=1)
 * i odpowiedzi zespołu oznaczone „widoczna w portalu” (portal=2). Notatki wewnętrzne zespołu są niewidoczne.
 * „Napisz do nas” zakłada nową sprawę (opiekun kontaktu, powiadomienie, automatyzacje „Nowa sprawa”).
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
portal_page_start('Sprawy i wiadomości', $c);
if ($open && isset($by_id[$open])):
    $k = $by_id[$open];
    $msgs = db_all("SELECT n.body, n.created_at, n.portal, u.first_name, u.name FROM crm_case_notes n LEFT JOIN users u ON u.id=n.created_by
                    WHERE n.case_id=? AND n.portal IN (1,2) ORDER BY n.created_at, n.id", [$open]);
?>
  <p><a href="sprawy.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wszystkie sprawy</a></p>
  <section class="pu-card mb-3" aria-labelledby="hCase">
    <h2 class="h5 mb-1" id="hCase"><?= h(preg_replace('/^Portal: /', '', (string)$k['title'])) ?></h2>
    <p class="pu-muted mb-3"><?= h((string)($k['case_number'] ?? '')) ?> · <?= h(crm_case_status_label((string)$k['status'])) ?> · założona <?= portal_date($k['created_at']) ?></p>
    <?php if (!$msgs): ?><p class="pu-muted">W tej sprawie nie ma jeszcze wiadomości w portalu.</p><?php endif; ?>
    <ol class="list-unstyled mb-0" role="list" aria-label="Wiadomości w sprawie">
    <?php foreach ($msgs as $m): $mine = (int)$m['portal'] === 1; ?>
      <li class="mb-3 p-3 rounded pu-msg<?= $mine ? ' pu-msg-me' : '' ?>">
        <div class="small fw-semibold mb-1"><?= $mine ? 'Ty' : h(trim((string)($m['first_name'] ?: $m['name'])) ?: 'Fundacja') ?> · <?= date('d.m.Y H:i', strtotime($m['created_at'])) ?></div>
        <div><?= nl2br(h((string)$m['body'])) ?></div>
      </li>
    <?php endforeach; ?>
    </ol>
  </section>
  <form method="post" class="pu-card"><?= portal_csrf_field() ?><input type="hidden" name="op" value="reply"><input type="hidden" name="case_id" value="<?= $open ?>">
    <label class="form-label fw-semibold" for="body">Twoja wiadomość <span class="fw-normal pu-muted">(wymagane)</span></label>
    <textarea class="form-control mb-1" id="body" name="body" rows="5" maxlength="5000" required aria-describedby="bodyHelp"></textarea>
    <p class="form-text mb-3" id="bodyHelp">Do 5000 znaków. Odpowiedź zobaczysz w tej sprawie i dostaniesz o niej e-mail.</p>
    <button class="btn btn-primary"<?= crm_portal_is_preview() ? ' disabled' : '' ?>>Wyślij</button>
  </form>
<?php else: ?>
  <form method="post" class="pu-card mb-4" aria-labelledby="hNew"><?= portal_csrf_field() ?><input type="hidden" name="op" value="new">
    <h2 class="h5" id="hNew">Napisz do nas</h2>
    <label class="form-label fw-semibold" for="title">Temat <span class="fw-normal pu-muted">(nieobowiązkowy)</span></label>
    <input class="form-control mb-3" id="title" name="title" maxlength="150" placeholder="np. Pytanie o zajęcia w maju">
    <label class="form-label fw-semibold" for="body">Wiadomość <span class="fw-normal pu-muted">(wymagane)</span></label>
    <textarea class="form-control mb-1" id="body" name="body" rows="5" maxlength="5000" required aria-describedby="bodyHelp"></textarea>
    <p class="form-text mb-3" id="bodyHelp">Do 5000 znaków. Odpowiedź zobaczysz tutaj i dostaniesz o niej e-mail.</p>
    <button class="btn btn-primary"<?= crm_portal_is_preview() ? ' disabled' : '' ?>>Wyślij wiadomość</button>
  </form>
  <h2 class="h5">Twoje sprawy</h2>
  <?php if ($cases): ?>
  <ul class="list-unstyled">
    <?php foreach ($cases as $k):
      $n = (int)(db_one("SELECT COUNT(*) n FROM crm_case_notes WHERE case_id=? AND portal=2", [(int)$k['id']])['n'] ?? 0); ?>
    <li class="pu-card mb-2 d-flex flex-wrap gap-2 align-items-center">
      <a class="fw-semibold me-auto" href="sprawy.php?id=<?= (int)$k['id'] ?>"><?= h(preg_replace('/^Portal: /', '', (string)$k['title'])) ?></a>
      <span class="pu-muted small"><?= h(crm_case_status_label((string)$k['status'])) ?> · <?= portal_date($k['updated_at']) ?><?= $n ? ' · odpowiedzi: ' . $n : '' ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php else: ?><p class="pu-muted">Nie masz jeszcze żadnych spraw.</p><?php endif; ?>
<?php endif;
portal_page_end();
