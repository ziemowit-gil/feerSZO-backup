<?php
/**
 * cli/test_portal_certyfikaty_cgi.php — test sekcji „Certyfikaty i zaświadczenia” Portalu beneficjenta przez php-cgi.
 * auto_prepend_file przed stroną portalu: transakcja, kontakt testowy z włączonym portalem, zaświadczenia (wydane,
 * w przygotowaniu, odrzucone), sesja portalu (pliki sesji w katalogu tymczasowym); na końcu zagnieżdżony shutdown
 * zapisuje sesję i robi ROLLBACK. T_SECTIONS=… ustawia listę sekcji (JSON), T_D=1 otwiera szczegóły wydanego zaświadczenia.
 * Uruchomienie (zsh, katalog główny SZO): zsh cli/test_portal_certyfikaty_cgi.sh
 */
if (PHP_SAPI !== 'cgi-fcgi' && PHP_SAPI !== 'cgi') { fwrite(STDERR, "Tylko przez php-cgi (cli/test_portal_certyfikaty_cgi.sh).\n"); exit(1); }
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['', '127.0.0.1'], true)) { http_response_code(404); exit; }
$ROOT = dirname(__DIR__);
require_once $ROOT . '/config.php';
require_once $ROOT . '/includes/db.php';
require_once $ROOT . '/includes/functions.php';
require_once $ROOT . '/includes/crm.php';
require_once $ROOT . '/includes/crm_portal.php';
require_once $ROOT . '/includes/certificates.php';
crm_migrate();
crm_portal_migrate();
$pdo = db();
$pdo->beginTransaction();

crm_setting_save('crm_portal_enabled', '1');
crm_setting_save('crm_portal_sections', (string)(getenv('T_SECTIONS') ?: ''));
$mail = 'cert.test.' . bin2hex(random_bytes(3)) . '@example.invalid';
$cid = crm_insert('crm_contacts', ['type' => 'osoba', 'imie_nazwisko' => 'Celina Testowa-Certyfikat', 'email' => $mail, 'source' => 'manual']);
db()->prepare("UPDATE crm_contacts SET portal_active=1, crm_active=1 WHERE id=?")->execute([$cid]);
$base = ['contract_type' => 'wolontariat', 'contract_id' => 0, 'requester_name' => 'Celina Testowa-Certyfikat', 'requester_email' => $mail, 'certificate_type' => 'wolontariat'];
$issued = db_insert('certificate_requests', $base + ['cel' => 'do pracodawcy', 'status' => 'wydane', 'issued_at' => date('Y-m-d H:i:s'),
    'cert_number' => 'ZAWOL/TEST/1', 'verify_code' => 'ABCDE12345', 'certificate_content' => '<p>Zaświadcza się, że Celina Testowa była wolontariuszką.</p>']);
db_insert('certificate_requests', $base + ['cel' => 'na studia', 'status' => 'oczekuje']);
db_insert('certificate_requests', $base + ['cel' => 'do banku', 'status' => 'odrzucone', 'rejection_note' => 'Brak umowy w tym okresie']);
if (getenv('T_D')) $_GET['d'] = (string)$issued;

ini_set('session.save_path', sys_get_temp_dir());
crm_portal_session();
$_SESSION['portal'] = ['cid' => $cid, 'ts' => time(), 'preview' => false, 'csrf' => 'csrf-test'];

register_shutdown_function(function () use ($pdo) {
    register_shutdown_function(function () use ($pdo) {
        if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION = []; session_write_close(); }
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "\n<!--T rollback=" . ($pdo->inTransaction() ? 'nie' : 'tak') . "-->\n";
    });
});
