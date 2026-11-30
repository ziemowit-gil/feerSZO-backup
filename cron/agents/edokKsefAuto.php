<?php
/**
 * cron/agents/edokKsefAuto.php — automatyczne pobieranie faktur z KSeF do EODoK (polecenie 2026-11-30: „maksymalnie
 * zautomatyzuj rozliczenia i pobieranie dokumentów”).
 *
 * Co 3 godziny w oknie 6–22 (cron/dispatcher.php, agent edok_ksef_auto) albo ręcznie:
 *   php cron/agents/edokKsefAuto.php              # pobierz sprzedaż i zakupy z ostatnich 30 dni
 *   php cron/agents/edokKsefAuto.php --dni=60     # dłuższy okres
 *   php cron/agents/edokKsefAuto.php --dry-run    # tylko podgląd, bez połączenia z KSeF
 * Faktury bez duplikatu od razu stają się dokumentami EODoK (do opisania: strona importu → „Opisz je po kolei”),
 * podejrzane o duplikat czekają w poczekalni importu. Potem ponowne dopasowanie operacji z wyciągów.
 * Reguły: edokImportAutoRun() w modules/edok_import/logic/edokImport.php. Wyłączenie: integracja KSeF wyłączona
 * albo agent wyłączony w edytorze CRON.
 */
if (php_sapi_name() !== 'cli' && !defined('APP_CLI')) {
    die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
}

$base_dir = dirname(__DIR__, 2);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/includes/auth.php';
require_once $base_dir . '/modules/edok_import/logic/edokImport.php';
auth_start();   // sesja przed pierwszym wypisaniem tekstu (current_user() w imporcie; w CLI bez użytkownika)

$dry = false; $dni = (int)(org_setting('edok_ksef_auto_dni') ?: 30);
foreach (array_slice($argv ?? [], 1) as $a) {
    if ($a === '--dry-run') $dry = true;
    elseif (preg_match('/^--dni=(\d{1,3})$/', $a, $m)) $dni = (int)$m[1];
    else { fwrite(STDERR, "Nieznana opcja: {$a}\n"); exit(2); }
}
$ts = fn() => '[' . date('Y-m-d H:i:s') . ']';
echo $ts() . ' Start: edok_ksef_auto' . ($dry ? ' (podgląd)' : '') . "\n";
@set_time_limit(900);
$res = edokImportAutoRun($dni, $dry);
$all = $res['lines'];
if (!$dry && org_setting('kdok_ksef_enabled') === '1') $all = array_merge($all, edokImportKsefBackfillStep($dni));
foreach ($all as $line) echo $ts() . ' ' . $line . "\n";
// wynik ostatniego przebiegu w ustawieniach (na serwerze bez LOG_PATH dispatcher pisze log do /dev/null) — pokazuje go „Dodaj dokumenty”
if (!$dry) org_setting_set('edok_ksef_auto_last', date('Y-m-d H:i') . "\n" . implode("\n", $all));
echo $ts() . " Koniec.\n";
