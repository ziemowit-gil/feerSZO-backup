#!/usr/bin/env php
<?php
/**
 * cli/biurko_m365_key.php — klucz dla api/internal/biurko_m365.php (konto Microsoft 365 z biurka.feer.org.pl).
 * Zapisuje losowy klucz w ustawieniu SZO biurko_m365_key i wypisuje go raz. Ten sam klucz trzeba wpisać w config.php biurka
 * jako 'm365_key'. Klucz sam nie wystarczy do zmiany hasła: SZO sprawdza też token logowania osoby w Logto.
 *
 *   php cli/biurko_m365_key.php          # pokaż, czy klucz jest ustawiony
 *   php cli/biurko_m365_key.php --new    # wygeneruj nowy (stary przestaje działać)
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

if (!in_array('--new', $argv, true)) {
    echo strlen(org_setting('biurko_m365_key')) >= 32 ? "Klucz biurko_m365_key jest ustawiony.\n" : "Brak klucza. Uruchom z --new.\n";
    exit;
}
$k = bin2hex(random_bytes(32));
org_setting_set('biurko_m365_key', $k);
echo $k . "\n";
