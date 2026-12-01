<?php
/**
 * cron/agents/esignReminders.php — przypomnienia o niepodpisanych dokumentach (podpis w formie dokumentowej, /podpis).
 *
 * Uruchamiany przez cron/dispatcher.php (agent esign_reminders: okno 9:00–10:00, odstęp 23 h) albo ręcznie z konsoli:
 *   php cron/agents/esignReminders.php             # wysyła należne przypomnienia
 *   php cron/agents/esignReminders.php --dry-run   # komu poszłoby przypomnienie — nic nie wysyła
 * Reguły i ustawienia: modules/eSign/logic/ESignReminders.php (przełączniki w /podpis/panel).
 */
if (php_sapi_name() !== 'cli' && !defined('APP_CLI')) {
    die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
}

$base_dir = dirname(__DIR__, 2);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/modules/eSign/logic/ESignReminders.php';

$dry = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if ($a === '--dry-run') $dry = true;
    else { fwrite(STDERR, "Nieznana opcja: {$a}\n"); exit(2); }
}
$ts = fn() => '[' . date('Y-m-d H:i:s') . ']';
echo $ts() . ' Start: esign_reminders' . ($dry ? ' (podgląd)' : '') . "\n";

$res = ESignReminders::run($dry);
if ($res['off']) { echo $ts() . " Przypomnienia wyłączone w /podpis/panel.\n"; exit(0); }
foreach ($res['sent'] as $l) echo $ts() . '   ' . $l . "\n";
foreach ($res['owners'] as $l) echo $ts() . '   nadawca: ' . $l . "\n";
foreach ($res['errors'] as $l) echo $ts() . ' BŁĄD ' . $l . "\n";
echo $ts() . ' Przypomnienia: ' . ($dry ? 'do wysłania ' : 'wysłano ') . count($res['sent']) . ', nadawcy: ' . count($res['owners']) . ', błędy ' . count($res['errors']) . "\n";
exit($res['errors'] ? 1 : 0);
