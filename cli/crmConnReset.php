<?php
/**
 * cli/crmConnReset.php — „Wymuś ponowne połączenie” poczty i kalendarza CalDAV u wszystkich (albo jednej osoby) z CLI.
 * Ta sama logika co CRM → Ustawienia → Połączenia poczty i kalendarza (crm/includes/connReset.php):
 *   poczta    — kasuje zapisane hasło do Mojej skrzynki (user_smtp_accounts: status 'changed'); osoba poda je ponownie w CRM → Moja skrzynka,
 *   kalendarz — usuwa znacznik podpiętego kalendarza z chmury (cloud_dav_prompt); po zalogowaniu osoba znów dostaje okienko „Podepnij kalendarz”,
 *   synchronizacja CRM → chmura — czyści stan (crm_cloud_sync), najbliższy przebieg crona wysyła kontakty i wydarzenia od nowa.
 * Wiadomości i wydarzenia zostają. Wpis audit_logs 'crm_conn_reset' (source: cli).
 *
 * Użycie (na produkcji, w katalogu aplikacji):
 *   php cli/crmConnReset.php                         # podgląd: kto ma zapamiętane połączenie, bez zmian
 *   php cli/crmConnReset.php --apply                 # odepnij u wszystkich
 *   php cli/crmConnReset.php --user=jan@feer.org.pl --apply   # tylko jedna osoba (e-mail z SZO albo id)
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko CLI.\n"); }

$base = dirname(__DIR__);
defined('APP_CLI') || define('APP_CLI', true);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';
require_once $base . '/includes/functions.php';
require_once $base . '/modules/audit_logs/logic/audit_logs.php';
require_once $base . '/crm/includes/connReset.php';

$apply = false;
$user = '';
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--apply') $apply = true;
    elseif (str_starts_with($a, '--user=')) $user = trim(substr($a, 7));
    else { fwrite(STDERR, "Nieznana opcja: {$a}\nUżycie: php cli/crmConnReset.php [--user=<e-mail|id>] [--apply]\n"); exit(2); }
}

$list = crm_conn_list();
if ($user !== '') {
    $list = array_values(array_filter($list, fn($r) => (ctype_digit($user) && $r['id'] === (int)$user) || strcasecmp($r['email'], $user) === 0));
    if (!$list) { echo "Ta osoba nie ma zapamiętanego połączenia poczty ani kalendarza.\n"; exit(0); }
}
if (!$list) { echo "Nikt nie ma zapamiętanego połączenia poczty ani kalendarza.\n"; exit(0); }

$mail = $dav = $sync = 0;
$done = [];
foreach ($list as $r) {
    printf("%-6d %-40s poczta: %-12s kalendarz: %s\n", $r['id'], mb_strimwidth($r['name'] . ' <' . $r['email'] . '>', 0, 40, '…'),
        $r['mail'] !== '' ? $r['mail'] : '-', $r['dav'] !== '' ? $r['dav'] : '-');
    if (!$apply) continue;
    $res = crm_conn_reset($r['id']);
    $mail += (int)$res['mail'];
    $dav  += (int)$res['dav'];
    $sync += (int)$res['sync'];
    if ($res['mail'] || $res['dav'] || $res['sync']) $done[] = ['user_id' => $r['id'], 'mail' => $res['mail'], 'dav' => $res['dav'], 'sync' => $res['sync']];
}

if (!$apply) { echo "\nPodgląd, liczba osób: " . count($list) . ". Aby odpiąć, dodaj --apply.\n"; exit(0); }

audit_log('crm_conn_reset', ['source' => 'cli', 'target' => $user !== '' ? $user : 'all', 'mail' => $mail, 'caldav' => $dav, 'cloud_sync' => $sync, 'users' => $done], null);
echo "\nOdpięto. Poczta: {$mail}, kalendarz CalDAV: {$dav}, synchronizacja CRM → chmura od nowa: {$sync}.\n";
