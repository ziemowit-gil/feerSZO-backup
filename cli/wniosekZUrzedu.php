<?php
/**
 * cli/wniosekZUrzedu.php — oznacza wniosek (np. SZD) jako złożony z urzędu przez administratora i odświeża jego PDF-y
 * (druk z dopiskiem „ZMIANA Z URZĘDU”, UPZ, skan w EZD i nadawca/uwagi przesyłki RPW). Numer i suma kontrolna zostają.
 * E-maili nie wysyła.
 *
 *   php cli/wniosekZUrzedu.php SZD/5/2026 --by=admin@feer.org.pl            # podgląd
 *   php cli/wniosekZUrzedu.php SZD/5/2026 --by=admin@feer.org.pl --apply
 *   php cli/wniosekZUrzedu.php SZD/5/2026 --odswiez --apply                 # tylko odtwórz PDF-y (np. po zmianie wzoru)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko CLI.\n"); }
$base = dirname(__DIR__);
defined('APP_CLI') || define('APP_CLI', true);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
defined('APP_INSTALLED') || define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';
require_once $base . '/includes/auth.php';
require_once $base . '/includes/functions.php';
require_once $base . '/includes/applications.php';
require_once $base . '/modules/application_documents/logic/applicationDocuments.php';
if (session_status() === PHP_SESSION_NONE) @auth_start();

$no = ''; $by = ''; $apply = false; $refreshOnly = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--apply') $apply = true;
    elseif ($a === '--odswiez') $refreshOnly = true;
    elseif (str_starts_with($a, '--by=')) $by = strtolower(trim(substr($a, 5)));
    elseif (!str_starts_with($a, '--') && $no === '') $no = $a;
    else { fwrite(STDERR, "Nieznana opcja: {$a}\n"); exit(2); }
}
if ($no === '' || (!$refreshOnly && !filter_var($by, FILTER_VALIDATE_EMAIL))) {
    fwrite(STDERR, "Użycie: php cli/wniosekZUrzedu.php <numer wniosku> --by=<e-mail administratora> [--apply] | --odswiez [--apply]\n");
    exit(2);
}
_applications_init();
appDocsMigrateUpz();
$row = db_one("SELECT id FROM user_applications WHERE doc_number = ?", [$no]);
if (!$row) { fwrite(STDERR, "Nie ma wniosku {$no}.\n"); exit(1); }
$app = appDocsLoad((int)$row['id']);
echo "Wniosek: {$no} (#{$app['id']}) — {$app['tytul']}\nDotyczy: {$app['user_name']} <{$app['user_email']}>\n"
   . "Z urzędu teraz: " . (appDocsExOfficio($app) ?: 'nie') . "\n";
if (!$refreshOnly && !db_one("SELECT id FROM users WHERE LOWER(email) = ? AND role = 'admin'", [$by])) {
    fwrite(STDERR, "{$by} nie jest administratorem SZO.\n"); exit(1);
}
if (!$apply) { echo "\nPODGLĄD — nic nie zmieniono. Dodaj --apply.\n"; exit(0); }

if (!$refreshOnly) {
    db()->prepare("UPDATE user_applications SET ex_officio_by = ? WHERE id = ?")->execute([$by, (int)$app['id']]);
    $app = appDocsLoad((int)$app['id']);
    if (!empty($app['ezd_rpw_id'])) {
        db()->prepare("UPDATE ezd_rpw SET nadawca = ?, uwagi = ? WHERE id = ?")->execute([
            'z urzędu (' . $by . ')',
            'Złożono z urzędu przez administratora ' . $by . ' w sprawie: ' . $app['user_name'] . ' (' . ($app['user_email'] ?: 'konto #' . $app['user_id']) . '). '
            . 'Suma kontrolna SHA-256: ' . $app['doc_hash'] . '. W skanie: wniosek i potwierdzenie UPZ.',
            (int)$app['ezd_rpw_id']]);
    }
    if (!function_exists('audit_log')) require_once $base . '/modules/audit_logs/logic/audit_logs.php';
    audit_log('application.ex_officio', ['application_id' => (int)$app['id'], 'doc_number' => $no, 'by' => $by], null);
    echo "Oznaczono jako złożony z urzędu ({$by}).\n";
}
foreach (appDocsRefreshPdfs((int)$app['id']) as $l) echo "- {$l}\n";
