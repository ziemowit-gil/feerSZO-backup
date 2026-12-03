<?php
/**
 * tasks/todoist_settings.php — osobiste połączenie z Todoist (każdy użytkownik własny token). Zob. includes/task_todoist.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/tasks.php';
require_once dirname(__DIR__) . '/includes/task_todoist.php';

require_login();
require_module_enabled('tasks_enabled', 'Moduł zadań');

$uid  = (int)(current_user()['id'] ?? 0);
$SELF = APP_URL . '/tasks/todoist_settings.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['_action'] ?? '');
    if ($action === 'connect') {
        $err = task_todoist_connect($uid, (string)($_POST['api_token'] ?? ''));
        if ($err) flash_set('error', 'Nie udało się połączyć z Todoist: ' . $err);
        else {
            $r = task_todoist_sync_user($uid);
            flash_set($r['ok'] ? 'success' : 'warning', $r['ok']
                ? 'Połączono z Todoist. Wysłano zadania: ' . $r['pushed'] . '.'
                : 'Połączono z Todoist, ale pierwsza synchronizacja się nie udała: ' . $r['error']);
        }
    } elseif ($action === 'project' && task_todoist_configured($uid)) {
        $pid = (string)($_POST['project_id'] ?? '');
        try {
            $name = '';
            foreach (task_todoist_api($uid)->projects() as $p) if ((string)$p['id'] === $pid) $name = (string)$p['name'];
            if ($name === '') flash_set('error', 'Nie ma takiego projektu w Twoim Todoist.');
            else { task_todoist_set_project($uid, $pid, $name); flash_set('success', 'Nowe zadania będą trafiać do projektu „' . $name . '”.'); }
        } catch (\Throwable $e) { flash_set('error', $e->getMessage()); }
    } elseif ($action === 'sync' && task_todoist_configured($uid)) {
        $r = task_todoist_sync_user($uid);
        flash_set($r['ok'] ? 'success' : 'error', $r['ok']
            ? sprintf('Zsynchronizowano. Nowe w Todoist: %d, zmienione: %d, zamknięte w Todoist: %d, zmienione w SZO: %d.', $r['pushed'], $r['updated'], $r['closed'], $r['pulled'])
            : 'Synchronizacja się nie udała: ' . $r['error']);
    } elseif ($action === 'disconnect') {
        task_todoist_disconnect($uid);
        flash_set('success', 'Odłączono Todoist. Zadania w Todoist zostały, ale nie będą się już zmieniać.');
    }
    header('Location: ' . $SELF); exit;
}

$cfg = task_todoist_get($uid);
$projects = [];
if ($cfg) { try { $projects = task_todoist_api($uid)?->projects() ?? []; } catch (\Throwable $e) { $projects = []; } }

$PAGE_TITLE       = 'Todoist — moje połączenie';
$TASKS_BREADCRUMB = 'Todoist';
require_once __DIR__ . '/includes/header_tasks.php';
?>
<?= flash_html() /* powiadomienie z aria-live (includes/functions.php) */ ?>

<div class="tw-max-w-[680px] tw-mx-auto">
  <h1 class="tw-text-lg tw-font-bold tw-mb-1 tw-flex tw-items-center tw-gap-2">
    <i class="bi bi-check2-circle" style="color:#B8321F" aria-hidden="true"></i>Moje połączenie z Todoist
  </h1>
  <p class="tw-text-slate-600 tw-text-sm tw-mb-4">
    Zadania, do których jesteś przypisany/a, trafiają do Twojego <strong>osobistego</strong> Todoist. Działa to w obie strony:
    gdy zamkniesz zadanie w Todoist, zakończy się też w SZO, a gdy zakończysz je w SZO, zamknie się w Todoist.
    Tytuł, opis, termin i priorytet zmieniasz w SZO. Synchronizacja co kwadrans albo od razu przyciskiem.
  </p>

  <?php if ($cfg && $cfg['last_error']): ?>
  <div class="alert alert-warning py-2" role="status"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
    Ostatnia synchronizacja się nie udała: <?= h($cfg['last_error']) ?></div>
  <?php endif; ?>

  <div class="card border-0 shadow-sm mb-3"><div class="card-body">
  <?php if (!$cfg): ?>
    <form method="post">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="connect">
      <label class="form-label fw-semibold small" for="api_token">Token API Todoist</label>
      <input type="password" class="form-control form-control-sm" id="api_token" name="api_token" required autocomplete="off" spellcheck="false" aria-describedby="tokHelp">
      <div class="form-text" id="tokHelp">W Todoist: Ustawienia → Integracje → zakładka „Dla programistów” → „Kopiuj token API”. Token jest zaszyfrowany i nikt w SZO go nie zobaczy.</div>
      <button class="btn btn-primary btn-sm mt-3"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Połącz z Todoist</button>
    </form>
  <?php else: ?>
    <p class="tw-flex tw-items-center tw-gap-2 tw-text-[.9rem] tw-text-green-800 mb-3"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>
      Połączono<?= $cfg['last_sync_at'] ? ' · ostatnia synchronizacja: ' . h(date('d.m.Y H:i', strtotime($cfg['last_sync_at']))) : '' ?></p>

    <form method="post" class="mb-3">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="project">
      <label class="form-label fw-semibold small" for="project_id">Projekt w Todoist dla nowych zadań</label>
      <div class="d-flex gap-2 flex-wrap">
        <select class="form-select form-select-sm" id="project_id" name="project_id" style="max-width:22rem">
          <?php if (!$projects): ?><option value="<?= h($cfg['project_id']) ?>"><?= h($cfg['project_name'] ?: 'Skrzynka') ?></option><?php endif; ?>
          <?php foreach ($projects as $p): ?>
          <option value="<?= h((string)$p['id']) ?>"<?= (string)$p['id'] === (string)$cfg['project_id'] ? ' selected' : '' ?>><?= h((string)$p['name']) ?><?= !empty($p['inbox_project']) ? ' (Skrzynka)' : '' ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-outline-secondary btn-sm">Zapisz projekt</button>
      </div>
      <div class="form-text">Zadania już wysłane zostają tam, gdzie są. Możesz je przenosić w Todoist, synchronizacja dalej działa.</div>
    </form>

    <div class="d-flex gap-2 flex-wrap">
      <form method="post"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="sync">
        <button class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Synchronizuj teraz</button></form>
      <form method="post" onsubmit="return confirm('Odłączyć Todoist? Zadania w Todoist zostaną, ale przestaną się synchronizować.')">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="disconnect">
        <button class="btn btn-outline-danger btn-sm"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Odłącz Todoist</button></form>
    </div>
  <?php endif; ?>
  </div></div>
</div>
<?php require_once __DIR__ . '/includes/footer_tasks.php'; ?>
