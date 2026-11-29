#!/usr/bin/env php
<?php
/**
 * cli/claudeStudApiKey.php — klucz API dla stud-cloude (api/internal/claude_licences.php, nagłówek X-Internal-Key).
 *
 *   php cli/claudeStudApiKey.php            # nowy losowy klucz (poprzedni przestaje działać), wypisuje go raz
 *   php cli/claudeStudApiKey.php --status   # czy klucz jest ustawiony (bez wypisywania)
 *   php cli/claudeStudApiKey.php --off      # wyłącza endpoint (pusty klucz)
 *
 * Klucz wpisz w stud-cloude: Ustawienia → SZO (albo SZO_API_KEY w config.local.php).
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

$arg = $argv[1] ?? '';
if ($arg === '--status') {
    echo strlen(org_setting('claude_stud_api_key')) >= 32 ? "Klucz ustawiony, endpoint działa.\n" : "Brak klucza, endpoint wyłączony.\n";
    exit(0);
}
if ($arg === '--off') {
    org_setting_set('claude_stud_api_key', '');
    echo "Endpoint wyłączony.\n";
    exit(0);
}
$key = bin2hex(random_bytes(32));
org_setting_set('claude_stud_api_key', $key);
echo "Nowy klucz API dla stud-cloude (widać go tylko teraz):\n\n    {$key}\n\n";
echo "Adres: " . rtrim((string)(defined('APP_URL') ? APP_URL : ''), '/') . "/api/internal/claude_licences.php\n";
