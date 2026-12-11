<?php
/**
 * cli/ssoPasskeySetup.php — konfiguracja Logto potrzebna do dodawania klucza dostępu w Tożsamości (Logowanie jednokrotne),
 * SsoSelfService::passkeySetup: Account API włączone z edycją MFA, adresy stron SZO w webauthnRelatedOrigins Account Center
 * (przeglądarka tworzy klucz dla domeny Logto na stronie SZO) i wymiana tokenu (allowTokenExchange) w aplikacji logowania do SZO.
 * Tylko dopisuje, niczego nie usuwa.
 *
 * Użycie:
 *   php cli/ssoPasskeySetup.php --dry-run                         # pokaż braki
 *   php cli/ssoPasskeySetup.php                                   # dopisz (domyślnie https://szo.feer.org.pl)
 *   php cli/ssoPasskeySetup.php https://szo.feer.org.pl https://…  # własna lista adresów
 */
require_once dirname(__DIR__) . '/includes/cli_inproc.php';
if (PHP_SAPI !== 'cli' && !defined('SZO_CLI_INPROC')) { http_response_code(403); exit("Tylko CLI.\n"); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/sso_logto/logic/SsoSelfService.php';

$dry = in_array('--dry-run', $argv, true);
$origins = array_values(array_filter(array_slice($argv, 1), fn($a) => str_starts_with($a, 'https://')));
if (!$origins) $origins = ['https://szo.feer.org.pl'];
$origins = array_map(fn($o) => rtrim($o, '/'), $origins);
if (!SsoConfig::logtoConfigured()) { fwrite(STDERR, "Logto nie jest skonfigurowane (/ssoadmin).\n"); cli_exit(2); }
$r = SsoSelfService::passkeySetup($origins, !$dry);
echo 'Adresy: ' . implode(', ', $origins) . "\n";
echo $r['missing'] ? "Brakowało:\n  - " . implode("\n  - ", $r['missing']) . "\n" : "Wszystko ustawione.\n";
if ($r['changed']) echo 'Zmieniono: ' . implode(', ', $r['changed']) . "\n";
if ($dry && $r['missing']) echo "Nic nie zapisano. Uruchom bez --dry-run, żeby dopisać.\n";
