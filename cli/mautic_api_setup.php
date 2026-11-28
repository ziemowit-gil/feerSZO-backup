<?php
/**
 * cli/mautic_api_setup.php — konfiguracja API dla wtyczki Mautica (includes/mautic_api.php).
 *
 *   php84 cli/mautic_api_setup.php --generate          nowy losowy sekret (zapisany zaszyfrowany, wypisany raz — wklej go w Mauticu)
 *   php84 cli/mautic_api_setup.php --secret            sekret wpisany ze standardowego wejścia (nie trafia do historii powłoki)
 *   php84 cli/mautic_api_setup.php --owner=adres@…      domyślny koordynator zadań (konto z dostępem do CRM); --owner= czyści
 *   php84 cli/mautic_api_setup.php --status             co jest ustawione (bez pokazywania sekretu)
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/mautic_api.php';

mautic_api_migrate();
$opts = getopt('', ['generate', 'secret', 'owner::', 'status']);

if (isset($opts['generate'])) {
    $secret = bin2hex(random_bytes(32));
    mautic_api_set_secret($secret);
    echo "Zapisano nowy sekret. Wklej go w Mauticu (Ustawienia → Wtyczki → FEER SZO → Sekret):\n{$secret}\n";
}
if (isset($opts['secret'])) {
    fwrite(STDERR, "Wklej sekret i naciśnij Enter: ");
    $secret = trim((string)fgets(STDIN));
    if (strlen($secret) < 32) { fwrite(STDERR, "Sekret musi mieć co najmniej 32 znaki.\n"); exit(1); }
    mautic_api_set_secret($secret);
    echo "Zapisano sekret.\n";
}
if (array_key_exists('owner', $opts)) {
    $email = trim((string)$opts['owner']);
    if ($email !== '' && mautic_owner_by_email($email) === 0) {
        fwrite(STDERR, "Nie ma aktywnego konta z dostępem do CRM o adresie {$email}.\n");
        exit(1);
    }
    org_setting_set('mautic_task_owner_email', $email);
    echo $email === '' ? "Wyczyszczono domyślnego koordynatora.\n" : "Domyślny koordynator: {$email}\n";
}
if (isset($opts['status']) || !$opts) {
    $src = org_setting('mautic_api_secret') !== '' ? 'ustawienia (zaszyfrowany)'
         : (defined('MAUTIC_API_SECRET') && MAUTIC_API_SECRET !== '' ? 'config.local.php (MAUTIC_API_SECRET)' : 'BRAK — API zwraca 503');
    echo "Sekret: {$src}\n";
    echo 'Domyślny koordynator: ' . (org_setting('mautic_task_owner_email') ?: '(brak — zadanie bez właściciela, jeśli kampania nikogo nie wskaże)') . "\n";
    $codes = db_all("SELECT id, name, code FROM print_templates WHERE category='zaswiadczenie' AND is_active=1 AND code IS NOT NULL AND code<>''");
    echo 'Wzory zaświadczeń z kodem: ' . ($codes ? implode(', ', array_map(fn($r) => "{$r['code']} (#{$r['id']} {$r['name']})", $codes)) : '(brak)') . "\n";
    echo 'Adres dla Mautica: ' . rtrim(APP_URL, '/') . "/api/mautic\n";
}
