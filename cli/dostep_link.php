<?php
/**
 * cli/dostep_link.php — jednorazowy link do /dostep („Odzyskaj dostęp”) dla osoby, która nie odbierze kodu SMS ani e-mailem
 * (polecenie 2026-12-02). Logika: modules/dostep/logic/DostepLink.php.
 *
 * Najpierw potwierdź tożsamość inną drogą (telefon, osobiście). Link pomija dane i kod: otwiera /dostep od razu na kroku „Konto”
 * (diagnoza, odblokowanie po Mietku, założenie konta, nowe hasło). Działa raz, domyślnie 24 h, najwyżej 72 h; nowy link unieważnia
 * poprzedni. Link przekaż osobie sam albo wyślij na adres, który podała (--wyslij).
 *
 * Użycie (na produkcji, w katalogu aplikacji):
 *   php cli/dostep_link.php jan.kowalski@feer.org.pl                          # podgląd: osoba i stan konta, bez linku
 *   php cli/dostep_link.php jan.kowalski@feer.org.pl --wydaj --kto="Jan IT"   # link na ekranie
 *   php cli/dostep_link.php jan.kowalski@feer.org.pl --wydaj --wyslij=jan@example.com --godzin=48
 *   php cli/dostep_link.php jan.kowalski@feer.org.pl --ident=PESEL_ALBO_PRYWATNY_EMAIL --wydaj   # osoba bez konta SZO (tylko umowa)
 * Adres: służbowy, e-mail konta SZO albo zapasowy e-mail z konta.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko CLI.\n"); }

$base = dirname(__DIR__);
defined('APP_CLI') || define('APP_CLI', true);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';
require_once $base . '/includes/auth.php';
require_once $base . '/includes/functions.php';
require_once $base . '/includes/sms.php';
require_once $base . '/modules/dostep/logic/DostepAccount.php';
require_once $base . '/modules/dostep/logic/DostepLink.php';
if (session_status() === PHP_SESSION_NONE) @auth_start();

$args = array_slice($argv, 1);
$opt = [];
$pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true; else $pos[] = $a;
}
if (!$pos || isset($opt['help'])) { fwrite(STDERR, "Użycie: php cli/dostep_link.php <adres> [--wydaj] [--wyslij=e-mail] [--godzin=24] [--kto=…] [--ident=PESEL|e-mail]\n"); exit(2); }

try {
    $p = DostepLink::personFor($pos[0], is_string($opt['ident'] ?? null) ? $opt['ident'] : '');
} catch (\Throwable $e) { fwrite(STDERR, 'Błąd: ' . $e->getMessage() . "\n"); exit(1); }
if (!$p) { fwrite(STDERR, "Nie znaleziono osoby dla {$pos[0]}. Bez konta SZO podaj --ident (PESEL albo prywatny e-mail z umowy).\n"); exit(1); }

$d = DostepAccount::diagnose($p);
echo "Osoba:  {$p['name']} (konto SZO #{$p['user_id']})\nLogin:  {$d['login']}\nStan:   SZO {$d['szo']}, FEER SSO {$d['sso']}\n";
echo 'Na /dostep: ' . ($d['helpdesk'] ? 'tylko prośba do Helpdesku (blokada administratora albo koniec umowy)'
    : ($d['actions'] ? implode(', ', $d['actions']) : 'konto działa; osoba może ustawić nowe hasło')) . "\n";

if (empty($opt['wydaj'])) { echo "\nPodgląd. Link wyda dopiero --wydaj.\n"; exit(0); }
if ($d['helpdesk']) echo "Uwaga: tego konta nie odblokuje sama osoba. Link pozwoli jej tylko wysłać prośbę.\n";

$to = is_string($opt['wyslij'] ?? null) ? strtolower(trim($opt['wyslij'])) : '';
if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Błąd: --wyslij wymaga adresu e-mail.\n"); exit(1); }
$by = 'CLI ' . (is_string($opt['kto'] ?? null) && $opt['kto'] !== '' ? $opt['kto'] : (get_current_user() ?: 'admin'));
$link = DostepLink::issue($p, $by, (int)($opt['godzin'] ?? DostepLink::DEFAULT_HOURS));
echo "\nLink (działa raz, do {$link['expires']}):\n{$link['url']}\n";
if ($to !== '') {
    $ok = DostepLink::mail($to, $p, $link);
    echo $ok ? "Wysłany e-mailem na {$to}.\n" : "E-mail na {$to} nie wyszedł. Przekaż link sam.\n";
    DostepAuth::audit('dostep.link_mailed', ['key' => $p['key'], 'to' => $to, 'ok' => $ok]);
}
try {
    NoweHasloHelpdesk::event($p + ['login' => $d['login']], 'Link jednorazowy do /dostep wydany z CLI (' . $by . '), ważny do ' . $link['expires']
        . ($to !== '' ? ', wysłany na ' . $to : ', przekazany ręcznie') . '. Stan: SZO ' . $d['szo'] . ', logowanie jednokrotne ' . $d['sso'] . '.');
} catch (\Throwable $e) {}
