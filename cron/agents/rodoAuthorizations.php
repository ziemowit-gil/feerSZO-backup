#!/usr/bin/env php
<?php
/**
 * cron/agents/rodoAuthorizations.php — upoważnienia do przetwarzania danych (rodo_authorizations):
 * wygaszenie po końcu umowy / terminu i cofnięcie, gdy konto osoby w SZO jest nieaktywne.
 * Uruchamiany przez cron/dispatcher.php co godzinę. Ręcznie: php cron/agents/rodoAuthorizations.php [--dry]
 */
define('APP_CLI', true);
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/audit_logs/logic/audit_logs.php';
require_once dirname(__DIR__, 2) . '/includes/rodo.php';

rodo_migrate();
$dry = in_array('--dry', $argv ?? [], true);
if ($dry) {
    foreach (rodo_revoke_for_inactive_users(true) as $r) echo "[DRY] cofnąłbym {$r['number']} ({$r['osoba']}) — konta: " . implode(',', $r['konta']) . "\n";
    exit(0);
}
rodo_auto_expire();
echo "[OK] upoważnienia RODO sprawdzone\n";
require_once dirname(__DIR__, 2) . '/modules/rodo_register/lib/ConsentLog.php';
try { echo "[OK] historia zgód: nowych zdarzeń " . ConsentLog::sync() . "\n"; } catch (\Throwable $e) { echo "[ERR] historia zgód: " . $e->getMessage() . "\n"; }
