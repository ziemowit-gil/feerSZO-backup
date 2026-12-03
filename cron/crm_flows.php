<?php
/**
 * cron/crm_flows.php — wznawia przepływy CRM (kreator Flow) po kroku „Odczekaj”.
 *
 * Kroki odłożone do crm_flow_queue wykonują się, gdy minie ich czas (run_at).
 * Uruchamiany przez cron/dispatcher.php co 5 minut. Silnik: includes/crm_flows.php.
 */
if (php_sapi_name() !== 'cli') die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
$base_dir = dirname(__DIR__);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/includes/crm.php';
require_once $base_dir . '/includes/crm_flows.php';
$r = crm_flow_queue_process();
echo date('Y-m-d H:i:s') . " crm_flows: wykonane {$r['done']}, błędy {$r['error']}, anulowane {$r['cancelled']}\n";
