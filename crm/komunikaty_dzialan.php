<?php
/**
 * crm/komunikaty_dzialan.php — „Komunikaty dla uczestników działań” (CRM → Komunikacja, 2026-12-04).
 * Lista komunikatów z filtrem po działaniu, nowy komunikat (portal + e-mail + SMS), szczegóły z odbiorcami
 * (stan e-maila, SMS-a, odczyt w portalu). Logika: modules/action_comms/logic/actionComms.php.
 *   GET  ?action=ID          — lista komunikatów działania
 *   GET  ?id=ID              — szczegóły komunikatu
 *   GET  ?nowy=1&action=ID   — formularz
 *   POST op=send             — wysyłka
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_portal.php';
require_once dirname(__DIR__) . '/modules/action_comms/logic/actionComms.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
require_once dirname(__DIR__) . '/includes/crm_perms.php';
crm_require('inbox', 'read');
crm_migrate();
action_comms_migrate();
$canSend = is_admin() || (crm_can('inbox', 'write') && can_write('crm_mailing'));
$self = APP_URL . '/crm/komunikaty_dzialan.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$canSend) { flash_set('danger', 'Brak uprawnień do wysyłania komunikatów.'); header('Location: ' . $self); exit; }
    [$mid, $err] = action_comms_send($_POST, current_user() ?? []);
    if ($err) {
        flash_set('danger', $err);
        $_SESSION['action_comms_old'] = array_intersect_key($_POST, array_flip(['action_id', 'rola', 'title', 'body', 'ch_email', 'ch_sms', 'sms_text']));
        header('Location: ' . $self . '?nowy=1&action=' . (int)($_POST['action_id'] ?? 0)); exit;
    }
    $m = action_comms_get($mid);
    $parts = ['Komunikat wysłany do ' . $m['recipients'] . ' ' . ($m['recipients'] === 1 ? 'osoby' : 'osób') . ' (portal)'];
    if ($m['ch_email']) $parts[] = 'e-mail: ' . $m['email_ok'] . ($m['email_fail'] ? ', bez e-maila: ' . $m['email_fail'] : '');
    if ($m['ch_sms']) $parts[] = 'SMS: ' . $m['sms_ok'] . ($m['sms_fail'] ? ', bez SMS-a: ' . $m['sms_fail'] : '');
    flash_set('success', implode(' · ', $parts) . '.');
    header('Location: ' . $self . '?id=' . $mid); exit;
}

$actions = action_comms_actions();
$actById = array_column($actions, null, 'id');
$aid = (int)($_GET['action'] ?? 0);
if ($aid && !isset($actById[$aid])) $aid = 0;
$view = isset($_GET['id']) ? 'show' : (isset($_GET['nowy']) && $canSend ? 'new' : 'list');
$msg = $view === 'show' ? action_comms_get((int)$_GET['id']) : null;
if ($view === 'show' && !$msg) { flash_set('warning', 'Nie ma takiego komunikatu.'); header('Location: ' . $self); exit; }
$old = $_SESSION['action_comms_old'] ?? []; unset($_SESSION['action_comms_old']);
$smsReady = false;
try { require_once dirname(__DIR__) . '/includes/sms.php'; $smsReady = sms_channel_ready(); } catch (\Throwable $e) {}

$PAGE_TITLE = 'CRM — Komunikaty dla uczestników działań';
include __DIR__ . '/includes/header_crm.php';
?>
<style>
.ac-head { display:flex; flex-wrap:wrap; gap:.75rem 1rem; align-items:flex-end; justify-content:space-between; margin-bottom:1rem; }
.ac-head h1 { font-size:1.6rem; font-weight:300; margin:0; }
.ac-panel { background:#fff; border:1px solid var(--crm-border, #e1e1e1); padding:1rem 1.25rem; margin-bottom:1rem; }
.ac-panel h2 { font-size:1.15rem; font-weight:300; border-bottom:1px solid var(--crm-border, #e1e1e1); padding-bottom:.5rem; margin-bottom:.85rem; }
.ac-muted { color:#555; }
.ac-st { display:inline-block; font-size:.8rem; font-weight:600; text-transform:uppercase; padding:.1rem .45rem; border:1px solid currentColor; }
.ac-ok { color:#0F5132; } .ac-bad { color:#9B1C1C; } .ac-wait { color:#6B4B00; }
.ac-rich { white-space:normal !important; } .ac-rich p { margin:0 0 1em; }
.ac-body { white-space:pre-wrap; background:#F6F7F9; padding:.85rem 1rem; border:1px solid var(--crm-border, #e1e1e1); }
.ac-filter { display:flex; flex-wrap:wrap; gap:.5rem; align-items:flex-end; }
</style>
<div class="crm-content">
<?php if ($view === 'show'): ?>
  <p><a href="<?= h($self . '?action=' . (int)$msg['action_id']) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Komunikaty działania „<?= h((string)$msg['action_name']) ?>”</a></p>
  <div class="ac-head"><h1><?= h($msg['title']) ?></h1></div>
  <div class="ac-panel">
    <h2>Komunikat</h2>
    <dl class="row mb-2">
      <dt class="col-sm-3">Działanie</dt><dd class="col-sm-9"><?= h((string)$msg['action_name']) ?><?= $msg['rola'] !== '' ? ' · tylko rola „' . h($msg['rola']) . '”' : '' ?></dd>
      <dt class="col-sm-3">Wysłał(a)</dt><dd class="col-sm-9"><?= h($msg['author_name']) ?> · <?= h(date('d.m.Y H:i', strtotime($msg['created_at']))) ?></dd>
      <dt class="col-sm-3">Kanały</dt><dd class="col-sm-9">Portal beneficjenta<?= $msg['ch_email'] ? ', e-mail' : '' ?><?= $msg['ch_sms'] ? ', SMS' : '' ?></dd>
    </dl>
    <div class="ac-body ac-rich"><?= action_comms_body_html((string)$msg['body']) ?></div>
    <?php if ($msg['ch_sms']): ?><p class="mt-3 mb-1 fw-semibold">Treść SMS-a</p><div class="ac-body"><?= h($msg['sms_text']) ?></div><?php endif; ?>
  </div>
  <div class="ac-panel">
    <h2>Odbiorcy</h2>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <caption class="visually-hidden">Odbiorcy komunikatu i stan doręczenia</caption>
      <thead><tr><th scope="col">Osoba</th><?php if ($msg['ch_email']): ?><th scope="col">E-mail</th><?php endif; ?><?php if ($msg['ch_sms']): ?><th scope="col">SMS</th><?php endif; ?><th scope="col">Portal</th></tr></thead>
      <tbody>
      <?php foreach ($msg['rcpts'] as $r):
        $cls = fn($s) => in_array($s, ['wysłany'], true) ? 'ac-ok' : (in_array($s, ['odłożony'], true) ? 'ac-wait' : 'ac-bad'); ?>
        <tr>
          <th scope="row" class="fw-normal"><a href="<?= h(APP_URL . '/crm/contact/view.php?id=' . (int)$r['contact_id']) ?>"><?= h((string)($r['imie_nazwisko'] ?? 'Kontakt usunięty')) ?></a></th>
          <?php if ($msg['ch_email']): ?><td><span class="ac-st <?= $cls($r['email_status']) ?>"><?= h($r['email_status'] ?: '—') ?></span><?= $r['email'] !== '' ? ' <span class="ac-muted small">' . h($r['email']) . '</span>' : '' ?></td><?php endif; ?>
          <?php if ($msg['ch_sms']): ?><td><span class="ac-st <?= $cls($r['sms_status']) ?>"><?= h($r['sms_status'] ?: '—') ?></span><?= $r['phone_tail'] !== '' ? ' <span class="ac-muted small">…' . h($r['phone_tail']) . '</span>' : '' ?><?= $r['sms_error'] !== '' ? '<span class="d-block small ac-bad">' . h($r['sms_error']) . '</span>' : '' ?></td><?php endif; ?>
          <td><?= $r['read_at'] ? '<span class="ac-st ac-ok">przeczytany</span> <span class="ac-muted small">' . h(date('d.m.Y H:i', strtotime($r['read_at']))) . '</span>' : '<span class="ac-st ac-wait">nieprzeczytany</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>

<?php elseif ($view === 'new'):
  $selA = (int)($old['action_id'] ?? $aid); $roles = $selA ? action_comms_roles($selA) : []; ?>
  <p><a href="<?= h($self . ($selA ? '?action=' . $selA : '')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Komunikaty</a></p>
  <div class="ac-head"><h1>Nowy komunikat dla uczestników w Panelu beneficjenta</h1></div>
  <form method="post" class="ac-panel" style="max-width:52rem"><?= csrf_field() ?>
    <p class="ac-muted">Komunikat zobaczą uczestnicy w Panelu beneficjenta (Portal beneficjenta → Sprawy i wiadomości → Komunikaty z działań). E-mail i SMS wysyłasz dodatkowo. Każda wysyłka zapisze się w historii komunikacji kontaktu.</p>
    <div class="row g-3">
      <div class="col-md-8">
        <label class="form-label fw-semibold" for="acA">Działanie</label>
        <select class="form-select" id="acA" name="action_id" required onchange="location.href='<?= h($self) ?>?nowy=1&action='+this.value">
          <option value="">— wybierz —</option>
          <?php foreach ($actions as $a): ?><option value="<?= (int)$a['id'] ?>"<?= $selA === (int)$a['id'] ? ' selected' : '' ?>><?= h($a['nazwa']) ?> (uczestnicy: <?= (int)$a['n'] ?>)</option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="acR">Rola</label>
        <select class="form-select" id="acR" name="rola"<?= $roles ? '' : ' disabled' ?>>
          <option value="">Wszyscy uczestnicy</option>
          <?php foreach ($roles as $r): ?><option value="<?= h($r) ?>"<?= ($old['rola'] ?? '') === $r ? ' selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-12">
        <label class="form-label fw-semibold" for="acT">Tytuł</label>
        <input class="form-control" id="acT" name="title" maxlength="200" required value="<?= h((string)($old['title'] ?? '')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label fw-semibold" id="acBL" for="acB">Treść</label>
        <div id="acEd"></div>
        <textarea class="form-control" id="acB" name="body" rows="8" aria-labelledby="acBL"><?= h((string)($old['body'] ?? '')) ?></textarea>
      </div>
      <div class="col-12">
        <fieldset><legend class="form-label fw-semibold fs-6">Dodatkowo wyślij</legend>
          <div class="form-check"><input class="form-check-input" type="checkbox" id="acE" name="ch_email" value="1"<?= !$old || !empty($old['ch_email']) ? ' checked' : '' ?>><label class="form-check-label" for="acE">E-mailem (pełna treść)</label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" id="acS" name="ch_sms" value="1"<?= !empty($old['ch_sms']) ? ' checked' : '' ?><?= $smsReady ? '' : ' disabled' ?> aria-controls="acSmsBox"><label class="form-check-label" for="acS">SMS-em<?= $smsReady ? '' : ' (bramka SMS nie jest skonfigurowana)' ?></label></div>
        </fieldset>
      </div>
      <div class="col-12" id="acSmsBox">
        <label class="form-label fw-semibold" for="acSms">Treść SMS-a <span class="fw-normal ac-muted">(puste = krótka informacja z tytułem i linkiem do portalu)</span></label>
        <textarea class="form-control" id="acSms" name="sms_text" rows="3" maxlength="480" aria-describedby="acSmsH"><?= h((string)($old['sms_text'] ?? '')) ?></textarea>
        <p class="form-text" id="acSmsH">Do 480 znaków. Z polskimi znakami SMS mieści 402 znaki, dłuższy wyjdzie bez ogonków. SMS wychodzi między 7:00 a 22:00, później czeka do rana.</p>
      </div>
    </div>
    <button class="btn btn-primary mt-2" id="acSend"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij komunikat</button>
  </form>
  <script>
  (function () {
    // Edytor WYSIWYG (CKEditor 5, modules/rich_editor — ładuje go nagłówek CRM); bez niego zostaje zwykłe pole tekstowe
    var ta = document.getElementById('acB'), form = ta.form, ed = null;
    if (window.RichEditor) {
      ed = RichEditor.attach('#acEd', { label: 'Treść komunikatu', minHeight: '240px', placeholder: 'Treść komunikatu dla uczestników…', initial: ta.value });
      ta.hidden = true;
    }
    form.addEventListener('submit', function (e) {
      if (ed) ta.value = ed.getEmailHtml();
      var text = ed ? ed.getText() : ta.value.trim();
      if (!text) { e.preventDefault(); alert('Wpisz treść komunikatu.'); return; }
      if (!confirm('Wysłać komunikat do uczestników wybranego działania?')) e.preventDefault();
    });
  })();
  </script>

<?php else:
  $list = action_comms_list($aid); ?>
  <div class="ac-head">
    <h1>Komunikaty dla uczestników działań</h1>
    <?php if ($canSend): ?><a class="btn btn-primary" href="<?= h($self . '?nowy=1' . ($aid ? '&action=' . $aid : '')) ?>"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nowy komunikat</a><?php endif; ?>
  </div>
  <form method="get" class="ac-filter mb-3" role="search" aria-label="Filtr komunikatów">
    <div><label class="form-label mb-1" for="acF">Działanie</label>
      <select class="form-select" id="acF" name="action" onchange="this.form.submit()">
        <option value="">Wszystkie działania</option>
        <?php foreach ($actions as $a): ?><option value="<?= (int)$a['id'] ?>"<?= $aid === (int)$a['id'] ? ' selected' : '' ?>><?= h($a['nazwa']) ?></option><?php endforeach; ?>
      </select></div>
    <noscript><button class="btn btn-outline-secondary">Pokaż</button></noscript>
  </form>
  <?php if (!$list): ?>
    <div class="ac-panel"><p class="mb-0 ac-muted">Nie ma jeszcze komunikatów<?= $aid ? ' w tym działaniu' : '' ?>.</p></div>
  <?php else: ?>
  <div class="ac-panel p-0"><div class="table-responsive"><table class="table align-middle mb-0">
    <caption class="visually-hidden">Wysłane komunikaty</caption>
    <thead><tr><th scope="col">Komunikat</th><?php if (!$aid): ?><th scope="col">Działanie</th><?php endif; ?><th scope="col">Odbiorcy</th><th scope="col">E-mail</th><th scope="col">SMS</th><th scope="col">Przeczytali w portalu</th></tr></thead>
    <tbody>
    <?php foreach ($list as $m): ?>
      <tr>
        <th scope="row" class="fw-normal"><a class="fw-semibold" href="<?= h($self . '?id=' . (int)$m['id']) ?>"><?= h($m['title']) ?></a>
          <span class="d-block small ac-muted"><?= h(date('d.m.Y H:i', strtotime($m['created_at']))) ?> · <?= h($m['author_name']) ?><?= $m['rola'] !== '' ? ' · rola „' . h($m['rola']) . '”' : '' ?></span></th>
        <?php if (!$aid): ?><td><a href="<?= h($self . '?action=' . (int)$m['action_id']) ?>"><?= h((string)$m['action_name']) ?></a></td><?php endif; ?>
        <td><?= (int)$m['recipients'] ?></td>
        <td><?= $m['ch_email'] ? (int)$m['email_ok'] . ($m['email_fail'] ? ' <span class="ac-bad small">(bez: ' . (int)$m['email_fail'] . ')</span>' : '') : '<span class="ac-muted">—</span>' ?></td>
        <td><?= $m['ch_sms'] ? (int)$m['sms_ok'] . ($m['sms_fail'] ? ' <span class="ac-bad small">(bez: ' . (int)$m['sms_fail'] . ')</span>' : '') : '<span class="ac-muted">—</span>' ?></td>
        <td><?= (int)$m['reads'] ?> z <?= (int)$m['recipients'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer_crm.php';
