#!/usr/bin/env php
<?php
/**
 * cron/agents/internships.php — automaty modułu Praktyki i Staże (modules/internships/lib/InternshipAutomation.php):
 * Mietek — alerty 14/3 dni przed końcem, wygasające badania i ubezpieczenie, wyłączenie panelu WWW po zakończeniu;
 * Gosposia — retencja RODO odrzuconych/anulowanych kandydatów (praktyki_retention_mode = live; domyślnie tylko raport).
 * Uruchamiany przez cron/dispatcher.php raz na dobę w godzinach pracy. Ręcznie: php cron/agents/internships.php
 */
define('APP_CLI', true);
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/audit_logs/logic/audit_logs.php';
require_once dirname(__DIR__, 2) . '/modules/internships/lib/InternshipAutomation.php';

foreach (InternshipAutomation::run() as $k => $n) echo "[OK] $k: $n\n";
