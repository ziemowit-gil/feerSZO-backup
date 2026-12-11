<?php
/**
 * Cron — rola bbb-prowadzacy w Logto dla prowadzących TI (modules/ti_bbb/lib/TiBbbInstructors.php).
 * Uruchamiany przez dispatcher (agent ti_bbb_logto_roles) co godzinę; nic nie robi, gdy BBB jest wyłączony.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko z CLI.'); }
define('APP_CLI', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ti_bbb/lib/TiBbbInstructors.php';

if (org_setting('ti_bbb_enabled') !== '1') exit;
try {
    [$added, $missing] = TiBbbInstructors::syncLogtoRole();
    echo date('Y-m-d H:i:s') . " ti_bbb_logto_roles: nadano {$added}, prowadzących bez konta w Logto {$missing}\n";
} catch (\Throwable $e) {
    echo date('Y-m-d H:i:s') . ' ti_bbb_logto_roles: błąd ' . $e->getMessage() . "\n";
}
