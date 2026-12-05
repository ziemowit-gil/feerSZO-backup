<?php
/**
 * cli/test_portal_panel_tabs_cgi.php — menu Portalu beneficjenta pokazuje tylko te zakładki starego panelu kursanta
 * (uczestnik/panel.php), które panel otworzy kontu: tryb uproszczony (konto albo grupy SzK) ma ich mniej.
 * auto_prepend_file przed stroną portalu; korzysta z konta testowego z cli/seedPortalTest.php (Ola Kursantka (TEST)).
 * Transakcja z ROLLBACK w zagnieżdżonym shutdown. T_MODE=0|1 ustawia tryb konta (0 = pełny: zdejmuje też tryb grup).
 * Uruchomienie (zsh, katalog główny SZO): zsh cli/test_portal_panel_tabs_cgi.sh
 */
if (PHP_SAPI !== 'cgi-fcgi' && PHP_SAPI !== 'cgi') { fwrite(STDERR, "Tylko przez php-cgi (cli/test_portal_panel_tabs_cgi.sh).\n"); exit(1); }
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['', '127.0.0.1'], true)) { http_response_code(404); exit; }
$ROOT = dirname(__DIR__);
require_once $ROOT . '/config.php';
require_once $ROOT . '/includes/db.php';
require_once $ROOT . '/includes/functions.php';
require_once $ROOT . '/includes/crm.php';
require_once $ROOT . '/includes/crm_portal.php';
crm_migrate();
crm_portal_migrate();
$pdo = db();
$pdo->beginTransaction();
$c = db_one("SELECT id FROM crm_contacts WHERE imie_nazwisko='Ola Kursantka (TEST)' AND source='test-portal'");
$a = db_one("SELECT a.id, a.client_id FROM k30_ti_student_accounts a JOIN k30_clients k ON k.id=a.client_id WHERE k.email='test.kursantka@example.org' ORDER BY a.id LIMIT 1");
if (!$c || !$a) { $pdo->rollBack(); echo "Content-Type: text/plain\n\nBRAK_DANYCH: uruchom php cli/seedPortalTest.php create\n"; exit; }
crm_setting_save('crm_portal_enabled', '1');
crm_setting_save('crm_portal_sections', '');
$mode = (int)getenv('T_MODE');
db()->prepare("UPDATE k30_ti_student_accounts SET simple_mode=?, last_login=COALESCE(last_login, datetime('now')), sec_chosen=1, reauth_at=COALESCE(reauth_at, datetime('now')) WHERE id=?")->execute([$mode, (int)$a['id']]);
if ($mode === 0) db()->prepare("UPDATE k30_ti_courses SET simple_mode=0 WHERE id IN (SELECT course_id FROM k30_ti_enrollments WHERE client_id=?)")->execute([(int)$a['client_id']]);

ini_set('session.save_path', sys_get_temp_dir());
crm_portal_session();
$_SESSION['portal'] = ['cid' => (int)$c['id'], 'ts' => time(), 'preview' => false, 'csrf' => 'csrf-test', 'ti_asked' => 1];

register_shutdown_function(function () use ($pdo) {
    register_shutdown_function(function () use ($pdo) {
        if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION = []; session_write_close(); }
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "\n<!--T rollback=" . ($pdo->inTransaction() ? 'nie' : 'tak') . "-->\n";
    });
});
