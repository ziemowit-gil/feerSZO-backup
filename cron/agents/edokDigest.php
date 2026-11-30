<?php
/**
 * cron/agents/edokDigest.php — poranne podsumowanie EODoK e-mailem (polecenie 2026-11-30): nowe dokumenty z ostatniej doby,
 * do opisania, w obiegu, operacje z wyciągów bez dokumentu, poczekalnia importu, kolejka do opisu.
 * Adresy: org_setting('edok_digest_emails') (kreator rozliczenia → krok 6 → Ustawienia); puste = nic nie wysyła.
 * Gdy nie ma nic do zrobienia, e-mail nie wychodzi.
 *   php cron/agents/edokDigest.php            # wyślij (raz dziennie z dispatchera, okno 7–8)
 *   php cron/agents/edokDigest.php --dry-run  # tylko pokaż treść
 */
if (php_sapi_name() !== 'cli' && !defined('APP_CLI')) {
    die("Dostęp dozwolony tylko z poziomu konsoli (CLI).\n");
}
$base_dir = dirname(__DIR__, 2);
require_once $base_dir . '/config.php';
require_once $base_dir . '/includes/db.php';
require_once $base_dir . '/includes/functions.php';
require_once $base_dir . '/includes/auth.php';
auth_start();
require_once $base_dir . '/modules/edok_import/logic/edokMonth.php';
require_once $base_dir . '/includes/mail_queue.php';

$dry = in_array('--dry-run', array_slice($argv ?? [], 1), true);
$ts = fn() => '[' . date('Y-m-d H:i:s') . ']';
echo $ts() . ' Start: edok_digest' . ($dry ? ' (podgląd)' : '') . "\n";
edokImportMigrate();
$to = edokEmails('edok_digest_emails');
$dg = edokDigest();
foreach ($dg['lines'] as $l) echo $ts() . '   ' . $l . "\n";
if (!$to) { echo $ts() . " Brak adresów (edok_digest_emails) — nic nie wysłano.\n"; exit(0); }
if (!$dg['any']) { echo $ts() . " Nic do zrobienia — bez e-maila.\n"; exit(0); }
$url = APP_URL . '/modules/edok_import/router.php?_route=/miesiac';
$html = '<p>Stan EODoK na ' . date('d.m.Y') . ':</p><ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $dg['lines'])) . '</li></ul>'
      . '<p><a href="' . htmlspecialchars($url) . '">Otwórz kreator rozliczenia</a></p>';
foreach ($to as $email) {
    if ($dry) { echo $ts() . " Podgląd: wysłałbym do {$email}\n"; continue; }
    mail_queue_add($email, '', 'EODoK: podsumowanie ' . date('d.m.Y'), $html, '', 'edok_digest');
    echo $ts() . " Dodano do kolejki: {$email}\n";
}
echo $ts() . " Koniec.\n";
