<?php
/**
 * Cron — obecność na zajęciach TI w BigBlueButton (modules/ti_bbb/lib/TiBbbPresence.php).
 * Uruchamiany przez dispatcher (agent ti_bbb_presence) co minutę; nic nie robi, gdy BBB jest wyłączony.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko z CLI.'); }
define('APP_CLI', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ti_bbb/lib/BbbClient.php';
require_once dirname(__DIR__) . '/modules/ti_bbb/lib/TiBbbPresence.php';

try {
    $n = TiBbbPresence::collect();
    if (date('H:i') === '03:30') TiBbbPresence::purge();
    if ($n > 0) echo date('Y-m-d H:i:s') . " ti_bbb_presence: uczestników {$n}\n";
} catch (\Throwable $e) {
    echo date('Y-m-d H:i:s') . ' ti_bbb_presence: błąd ' . $e->getMessage() . "\n";
}
