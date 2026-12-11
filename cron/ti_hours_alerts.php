<?php
/**
 * cron/ti_hours_alerts.php — przypomnienia o kończącej się puli godzin konsultantów i szkoleniowców (raz dziennie, 7:00).
 * Uruchamiany przez cron/dispatcher.php (agent ti_hours_alerts) albo ręcznie:
 *   php cron/ti_hours_alerts.php --dry-run        # kto dostałby dziś przypomnienie (nic nie wysyła)
 * Reguły i ustawienia: modules/ti_scheduler/logic/hoursPlanning.php (sc_hours_alert_*), włącznik w Planowanie › Liczba dostępnych godzin.
 * Ten sam okres i poziom (blisko puli / ponad pulę) przypomina się tylko raz.
 */
if (php_sapi_name() !== 'cli') die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
$base_dir = dirname(__DIR__);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/modules/ti_scheduler/logic/hoursPlanning.php';

$dry = in_array('--dry-run', array_slice($argv, 1), true);
$res = sc_hours_alert_run($dry);
echo '[' . date('Y-m-d H:i:s') . '] ti_hours_alerts' . ($dry ? ' (podgląd)' : '') . ': ' . ($res['enabled'] ? 'włączone' : 'wyłączone')
   . ', do przypomnienia: ' . count($res['plan']) . ', wysłano: ' . $res['sent'] . "\n";
if ($dry) foreach ($res['plan'] as $a) echo '  - ' . $a['name'] . ' · ' . $a['period'] . ' · ' . ($a['level'] === 'over' ? 'ponad pulę' : 'blisko końca puli') . ' · wolne ' . sc_hours_fmt($a['free']) . " h\n";
