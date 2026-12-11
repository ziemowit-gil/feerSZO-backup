#!/usr/bin/env php
<?php
/**
 * cli/tiBbbGreenlightKey.php — klucz serwera BBB dla api/internal/ti_bbb_greenlight.php (zatwierdzanie prowadzących w Greenlight).
 * Ten sam klucz wpisuje się na serwerze BBB w /etc/greenlight-autoapprove.conf (SZO_KEY).
 *
 *   php cli/tiBbbGreenlightKey.php          # czy klucz jest ustawiony
 *   php cli/tiBbbGreenlightKey.php --new    # nowy klucz, wypisany raz (stary przestaje działać)
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

if (!in_array('--new', $argv, true)) {
    echo strlen(org_setting('ti_bbb_gl_key')) >= 32 ? "Klucz ti_bbb_gl_key jest ustawiony.\n" : "Brak klucza. Uruchom z --new.\n";
    exit;
}
$k = bin2hex(random_bytes(32));
org_setting_set('ti_bbb_gl_key', $k);
echo $k . "\n";
