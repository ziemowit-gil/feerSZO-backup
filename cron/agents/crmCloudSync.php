#!/usr/bin/env php
<?php
/**
 * cron/agents/crmCloudSync.php — kontakty i wydarzenia CRM → chmura Nextcloud (modules/crmCloud/lib/CrmCloudSync.php).
 *
 * Uruchamiany przez cron/dispatcher.php co 15 min, porcja do 10 min. Bez zmian w CRM osoba jest pomijana bez łączenia z chmurą
 * (raz na dobę pełny przebieg). Wyłączone ustawieniem crm_cloud_sync_enabled = pomija cicho.
 * Ręcznie: php cli/crmCloudSync.php (podgląd i opcje).
 */

define('APP_CLI', true);
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/crmCloud/lib/CrmCloudSync.php';

@set_time_limit(0);
foreach (CrmCloudSync::runDue(600) as $l) echo '[' . date('Y-m-d H:i:s') . '] ', $l, "\n";
exit(0);
