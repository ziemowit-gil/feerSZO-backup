#!/usr/bin/env php
<?php
/**
 * cron/agents/rodoRetention.php — retencja danych RODO (Obsługa RODO → Retencja): wykonuje reguły z zaznaczonym „auto”,
 * tylko gdy włączono wyłącznik „Wykonuj automatycznie”. Pomija rekordy z blokadą prawną.
 * Uruchamiany przez cron/dispatcher.php raz na dobę w nocy. Ręcznie: php cron/agents/rodoRetention.php
 */
define('APP_CLI', true);
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/audit_logs/logic/audit_logs.php';
require_once dirname(__DIR__, 2) . '/modules/rodo_register/logic/rodoRegister.php';

rodoMigrate();
$res = rodoRetentionCron();
if (!empty($res['wylaczone'])) { echo "[INFO] automatyczna retencja wyłączona — nic nie robię\n"; exit(0); }
foreach ($res as $t => $m) echo "[OK] $t: $m\n";
if (!$res) echo "[INFO] brak reguł z „auto”\n";
