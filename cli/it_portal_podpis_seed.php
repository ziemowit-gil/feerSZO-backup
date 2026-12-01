#!/usr/bin/env php
<?php
/**
 * cli/it_portal_podpis_seed.php — Portal Usług IT (/uslugi-it): usługa „Podpis dokumentów w SZO” z artykułami o wysyłce
 * do podpisu, podpisie z linku i sprawdzaniu dokumentu. Bezpieczny do ponownego uruchomienia.
 * Raz automatycznie: migracja '2026-12_it_portal_podpis'.
 *
 * Użycie (w katalogu aplikacji):
 *   php cli/it_portal_podpis_seed.php --dry-run    # pokaż, co się zmieni, bez zapisu
 *   php cli/it_portal_podpis_seed.php              # zapisz i opublikuj
 */

if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }

if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/it_portal/lib/itPortalPodpisSeed.php';
require_once dirname(__DIR__) . '/modules/it_portal/lib/itPortalSzoLinks.php';

$dry = in_array('--dry-run', $argv, true);
echo ($dry ? "PODGLĄD (bez zapisu)" : "ZAPIS") . " — baza: " . DB_PATH . "\n\n";
foreach (itPortalPodpisApply(ITP_SZO_URL, $dry) as $line) echo "  - {$line}\n";   // linki zawsze na szo.feer.org.pl, nie na APP_URL
echo $dry ? "\nNic nie zapisano. Uruchom bez --dry-run, żeby zapisać.\n" : "\nGotowe: " . ITP_SZO_URL . "/uslugi-it/uslugi/podpis-dokumentow\n";
