<?php
/**
 * cli/crmCloudSync.php — synchronizacja CRM → chmura Nextcloud z wiersza poleceń (modules/crmCloud/lib/CrmCloudSync.php).
 *
 * Użycie (na produkcji, w katalogu aplikacji):
 *   php cli/crmCloudSync.php                           # stan: kto jest zapisany, ostatni przebieg, błąd
 *   php cli/crmCloudSync.php --enroll=jan@feer.org.pl  # zapisz osobę do synchronizacji (e-mail z SZO albo id)
 *   php cli/crmCloudSync.php --run [--user=…] [--force]  # przebieg teraz (także przy wyłączonym ustawieniu); --force bez pomijania „bez zmian”
 *   php cli/crmCloudSync.php --dump --user=…           # podgląd vCard/iCal tej osoby, bez łączenia z chmurą
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko CLI.\n"); }

$base = dirname(__DIR__);
defined('APP_CLI') || define('APP_CLI', true);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';
require_once $base . '/includes/functions.php';
require_once $base . '/modules/crmCloud/lib/CrmCloudSync.php';

$run = $force = $dump = false;
$user = $enroll = '';
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--run') $run = true;
    elseif ($a === '--force') $force = true;
    elseif ($a === '--dump') $dump = true;
    elseif (str_starts_with($a, '--user=')) $user = trim(substr($a, 7));
    elseif (str_starts_with($a, '--enroll=')) $enroll = trim(substr($a, 9));
    else { fwrite(STDERR, "Nieznana opcja: {$a}\nUżycie: php cli/crmCloudSync.php [--enroll=<e-mail|id>] [--run] [--user=<e-mail|id>] [--force] [--dump]\n"); exit(2); }
}

$resolve = static function (string $who): int {
    if ($who === '') return 0;
    $r = ctype_digit($who) ? db_one("SELECT id FROM users WHERE id = ?", [(int)$who]) : db_one("SELECT id FROM users WHERE lower(email) = lower(?)", [$who]);
    if (!$r) { fwrite(STDERR, "Nie ma konta: {$who}\n"); exit(1); }
    return (int)$r['id'];
};

if ($enroll !== '') {
    $id = $resolve($enroll);
    CrmCloudSync::enroll($id);
    echo "Zapisano do synchronizacji: #{$id}\n";
    if (!$run) exit(0);
}

$uid = $resolve($user);

if ($dump) {
    if (!$uid) { fwrite(STDERR, "--dump wymaga --user=\n"); exit(2); }
    $cards = CrmCloudSync::contactCards();
    $events = CrmCloudSync::eventObjects($uid);
    echo "Kontakty: " . count($cards) . ", wydarzenia: " . count($events) . "\n\n";
    foreach (array_slice($cards, 0, 3, true) as $k => $v) echo "== {$k}\n{$v}\n";
    foreach (array_slice($events, 0, 3, true) as $k => $v) echo "== {$k}\n{$v}\n";
    exit(0);
}

if ($run) {
    CrmCloudSync::$force_enabled = true;   // ręczny przebieg działa także przy wyłączonym ustawieniu
    foreach (CrmCloudSync::runDue(3600, $uid ?: null, $force) as $l) echo $l, "\n";
    exit(0);
}

echo 'Synchronizacja z crona: ' . (CrmCloudSync::enabled() ? 'włączona' : 'wyłączona') . "\n";
$rows = CrmCloudSync::listAll();
if (!$rows) { echo "Nikt nie jest zapisany (zapis następuje przy wejściu do CRM albo --enroll=).\n"; exit(0); }
foreach ($rows as $r) {
    printf("#%d %s <%s> chmura=%s kontakty=%d wydarzenia=%d ostatni=%s sukces=%s%s\n",
        $r['user_id'], $r['name'] ?? '?', $r['email'] ?? '', $r['cloud_uid'] !== '' ? $r['cloud_uid'] : '-',
        $r['contacts'], $r['events'], $r['last_run_at'] ?? '-', $r['last_ok_at'] ?? '-',
        !empty($r['last_error']) ? ' BŁĄD: ' . $r['last_error'] : '');
}
