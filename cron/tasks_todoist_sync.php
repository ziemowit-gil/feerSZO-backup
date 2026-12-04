<?php
/**
 * Skrypt cron: Synchronizacja zadań do osobistych kont Todoist użytkowników.
 * Uruchamiaj co kilkanaście minut — zarejestrowany w cron/dispatcher.php
 * (patrz $AGENTS['tasks_todoist_sync']), NIE bezpośrednio w docker/crontab.
 *
 * Dla każdego użytkownika z aktywną konfiguracją (task_todoist_tokens) synchronizuje
 * jego przypisane zadania z jego WŁASNYM Todoist, w obie strony. Zob. includes/task_todoist.php.
 */

if (php_sapi_name() !== 'cli') {
    die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
}

$base_dir = dirname(__DIR__);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/includes/tasks.php';
require_once $base_dir . '/includes/task_todoist.php';
require_once $base_dir . '/includes/crm_todoist.php';

echo "[" . date('Y-m-d H:i:s') . "] Start: tasks_todoist_sync\n";

$user_ids = task_todoist_active_user_ids();
if (!$user_ids) {
    echo "  Brak użytkowników z aktywnym połączeniem Todoist.\n";
    exit(0);
}

$totalPushed = $totalUpdated = $totalCompleted = $totalErrors = 0;

foreach ($user_ids as $uid) {
    $r = task_todoist_sync_user($uid);
    if ($r['ok']) {
        echo "  ✓ user #{$uid}: pushed={$r['pushed']} updated={$r['updated']} closed={$r['closed']} pulled={$r['pulled']}\n";
        $totalPushed    += $r['pushed'];
        $totalUpdated   += $r['updated'] + $r['pulled'];
        $totalCompleted += $r['closed'];
    } else {
        echo "  ✗ user #{$uid}: {$r['error']}\n";
        $totalErrors++;
    }
}

// Zadania CRM i terminy spraw (każdy włącza w CRM → Ustawienia → Moje zadania w Todoist)
if (module_enabled('crm_enabled')) {
    foreach (crm_todoist_user_ids() as $uid) {
        $r = crm_todoist_sync_user($uid);
        if ($r['ok']) echo "  ✓ CRM user #{$uid}: pushed={$r['pushed']} updated={$r['updated']} closed={$r['closed']} pulled={$r['pulled']} removed={$r['removed']}\n";
        else { echo "  ✗ CRM user #{$uid}: {$r['error']}\n"; $totalErrors++; }
    }
}

echo "[" . date('Y-m-d H:i:s') . "] Koniec: użytkownicy=" . count($user_ids)
   . " pushed={$totalPushed} updated={$totalUpdated} completed={$totalCompleted} błędy={$totalErrors}\n";
