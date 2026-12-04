<?php
/**
 * crm/settings/todoist.php — moje zadania CRM i terminy spraw w Todoist (osobiste, każdy użytkownik osobno).
 * Połączenie (token, projekt) jest wspólne z Zadaniami SZO (tasks/todoist_settings.php). Zob. includes/crm_todoist.php.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_tasks.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_todoist.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
crm_require('contacts', 'read');
crm_migrate();
crm_tasks_migrate();
crm_todoist_migrate();

$uid  = (int)(current_user()['id'] ?? 0);
$SELF = APP_URL . '/crm/settings/todoist.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['_op'] ?? '');
    $syncMsg = function (array $r): string {
        return sprintf('Nowe w Todoist: %d, zmienione: %d, zamknięte w Todoist: %d, odhaczone w CRM: %d, usunięte z Todoist: %d.',
            $r['pushed'], $r['updated'], $r['closed'], $r['pulled'], $r['removed']);
    };
    if ($op === 'connect') {
        $err = task_todoist_connect($uid, (string)($_POST['api_token'] ?? ''));
        if ($err) flash_set('danger', 'Nie udało się połączyć z Todoist: ' . $err);
        else {
            crm_todoist_set_prefs($uid, true, true);
            $r = crm_todoist_sync_user($uid);
            flash_set($r['ok'] ? 'success' : 'warning', $r['ok'] ? 'Połączono z Todoist. ' . $syncMsg($r)
                : 'Połączono z Todoist, ale pierwsza synchronizacja się nie udała: ' . $r['error']);
        }
    } elseif ($op === 'prefs' && task_todoist_configured($uid)) {
        crm_todoist_set_prefs($uid, !empty($_POST['crm_tasks']), !empty($_POST['crm_cases']));
        $r = crm_todoist_sync_user($uid);
        flash_set($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Zapisano. ' . $syncMsg($r) : 'Zapisano, ale synchronizacja się nie udała: ' . $r['error']);
    } elseif ($op === 'sync' && task_todoist_configured($uid)) {
        $r = crm_todoist_sync_user($uid);
        flash_set($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Zsynchronizowano. ' . $syncMsg($r) : 'Synchronizacja się nie udała: ' . $r['error']);
    }
    header('Location: ' . $SELF); exit;
}

$cfg   = task_todoist_get($uid);
$on    = $cfg && (int)$cfg['is_active'] === 1;
$prefs = crm_todoist_prefs($uid);
$cnt   = db_one("SELECT SUM(kind='task') AS t, SUM(kind='case') AS c FROM crm_todoist_links WHERE user_id=? AND state='active'", [$uid]) ?: [];
$tasksOn = module_enabled('tasks_enabled');

$PAGE_TITLE = 'CRM — Todoist';
include __DIR__ . '/../includes/header_crm.php';
require_once __DIR__ . '/_nav.php';
?>
<nav aria-label="Ścieżka nawigacji" class="mb-3">
  <ol class="breadcrumb mb-0">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/dashboard.php">CRM</a></li>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/">Ustawienia</a></li>
    <li class="breadcrumb-item active" aria-current="page">Todoist</li>
  </ol>
</nav>

<h1 class="h4 fw-light mb-2">Moje zadania CRM w Todoist</h1>
<p style="color:#4A4A4A;max-width:48rem">Zadania CRM, które masz zrobić, i terminy spraw, których jesteś opiekunem, pojawiają się w Twoim osobistym Todoist. Gdy odhaczysz zadanie w Todoist, odhaczy się też w CRM. Termin sprawy odhaczony w Todoist nie zamyka sprawy, a zamknięta sprawa znika z listy w Todoist. Synchronizacja co kwadrans albo od razu przyciskiem.</p>

<?= flash_html() ?>

<?php if ($cfg && !empty($cfg['last_error'])): ?>
<div class="alert alert-warning py-2" role="status" style="max-width:48rem"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
  Ostatnia synchronizacja się nie udała: <?= h((string)$cfg['last_error']) ?></div>
<?php endif; ?>

<div class="card mb-4" style="max-width:48rem"><div class="card-body">
<?php if (!$on): ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="_op" value="connect">
    <label class="form-label fw-semibold" for="api_token">Token API Todoist</label>
    <input type="password" class="form-control" id="api_token" name="api_token" required autocomplete="off" spellcheck="false" aria-describedby="tokHelp">
    <div class="form-text" id="tokHelp" style="color:#4A4A4A">W Todoist: Ustawienia → Integracje → zakładka „Dla programistów” → „Kopiuj token API”. Token jest zaszyfrowany i nikt w SZO go nie zobaczy. To samo połączenie działa też dla Zadań SZO.</div>
    <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Połącz z Todoist</button>
  </form>
<?php else: ?>
  <p class="mb-3" style="color:#14532D"><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>Połączono z Todoist, projekt: <strong><?= h((string)($cfg['project_name'] ?: 'Skrzynka')) ?></strong><?= $cfg['last_sync_at'] ? ' · ostatnia synchronizacja: ' . h(date('d.m.Y H:i', strtotime((string)$cfg['last_sync_at']))) : '' ?>.
    <?php if ($tasksOn): ?><a href="<?= APP_URL ?>/tasks/todoist_settings.php">Zmień projekt albo odłącz</a><?php endif; ?></p>

  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="_op" value="prefs">
    <fieldset class="mb-3">
      <legend class="form-label fw-semibold fs-6">Co wysyłać do Todoist</legend>
      <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" id="crmTasks" name="crm_tasks" value="1"<?= $prefs['tasks'] ? ' checked' : '' ?> aria-describedby="crmTasksHelp">
        <label class="form-check-label" for="crmTasks">Zadania CRM, które mam zrobić</label>
        <div class="form-text" id="crmTasksHelp" style="color:#4A4A4A">W obie strony: odhaczenie i ponowne otwarcie. Tytuł, termin i pilność zmieniasz w CRM. W Todoist teraz: <?= (int)($cnt['t'] ?? 0) ?>.</div>
      </div>
      <div class="form-check">
        <input class="form-check-input" type="checkbox" id="crmCases" name="crm_cases" value="1"<?= $prefs['cases'] ? ' checked' : '' ?> aria-describedby="crmCasesHelp">
        <label class="form-check-label" for="crmCases">Terminy spraw, których jestem opiekunem</label>
        <div class="form-text" id="crmCasesHelp" style="color:#4A4A4A">Tylko z CRM do Todoist. Nowy termin sprawy wraca w Todoist jako nieodhaczony. W Todoist teraz: <?= (int)($cnt['c'] ?? 0) ?>.</div>
      </div>
    </fieldset>
    <p class="small" style="color:#4A4A4A">Wyłączenie usuwa te pozycje z Twojego Todoist przy najbliższej synchronizacji.</p>
    <div class="d-flex gap-2 flex-wrap">
      <button type="submit" class="btn btn-primary">Zapisz i synchronizuj</button>
    </div>
  </form>
  <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="_op" value="sync">
    <button type="submit" class="btn btn-outline-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Synchronizuj teraz</button>
  </form>
<?php endif; ?>
</div></div>

<?php require __DIR__ . '/_nav_end.php'; include __DIR__ . '/../includes/footer_crm.php'; ?>
