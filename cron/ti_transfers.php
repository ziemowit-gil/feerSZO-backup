<?php
/**
 * cron/ti_transfers.php — wykonuje zaplanowane przeniesienia uczestników między grupami TI (data startu = dziś lub wcześniej).
 * Uruchamiany przez cron/dispatcher.php (agent ti_transfers) albo ręcznie:
 *   php cron/ti_transfers.php --dry-run    # co zostałoby wykonane (nic nie zmienia)
 * Logika: modules/tiTransfer/logic/transfer.php (TiTransfer::runScheduled).
 */
if (php_sapi_name() !== 'cli') die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
$base_dir = dirname(__DIR__);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/includes/karty30.php';
require_once $base_dir . '/modules/tiTransfer/logic/transfer.php';

$dry = in_array('--dry-run', array_slice($argv, 1), true);
$res = TiTransfer::runScheduled($dry);
echo '[' . date('Y-m-d H:i:s') . '] ti_transfers' . ($dry ? ' (podgląd)' : '') . ': do wykonania ' . count($res['items'])
   . ', wykonano ' . $res['done'] . ', błędy ' . $res['failed'] . "\n";
foreach ($res['items'] as $i) echo '  - ' . $i . "\n";
