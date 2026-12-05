<?php
/**
 * cli/test_dyd_portal_cgi.php — test nowego widoku panelu prowadzącego („portal”, modules/ti_dyd_menu) przez php-cgi.
 *
 * Plik dołączany jako auto_prepend_file przed prawdziwą stroną panelu dydaktyka (start.php, index.php?tab=…).
 * Zakłada transakcję, loguje prowadzącego testowego w sesji panelu (k30_dydaktyk, bez TOTP: totp_bypass), ustawia
 * mu widok „portal” (user_prefs dyd_menu_layout) i dokłada grupę z dzisiejszą lekcją. Na końcu (zagnieżdżony shutdown,
 * po wszystkich innych) zapisuje sesję i robi ROLLBACK — w bazie nic nie zostaje (też sesja w tabeli sesji).
 * Zmienna DYD_T_LAYOUT=top|side|portal wybiera widok (domyślnie portal), DYD_T_MENU=… dokłada ?menu=… (przełącznik),
 * DYD_T_COURSE=1 otwiera stronę na grupie testowej (?course=…), DYD_T_POST=a=1&b=2 wysyła formularz POST-em.
 *
 * Uruchomienie (zsh, katalog główny SZO): cli/test_dyd_portal_cgi.sh — sprawdza strony i wypisuje OK / FAIL / WYNIK.
 */
if (PHP_SAPI !== 'cgi-fcgi' && PHP_SAPI !== 'cgi') { fwrite(STDERR, "Tylko przez php-cgi (cli/test_dyd_portal_cgi.sh).\n"); exit(1); }
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['', '127.0.0.1'], true)) { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/karty30/ti/dydaktyk/auth.php';
karty30_migrate();
$pdo = db();
$pdo->beginTransaction();

$u = db_one("SELECT * FROM users WHERE id=18 AND is_active=1")
  ?: db_one("SELECT u.* FROM users u JOIN k30_ti_courses c ON c.instructor_id=u.id WHERE u.is_active=1 ORDER BY u.id LIMIT 1");
$profile = $u ? dyd_profile_from_user($u) : null;
if (!$profile) { echo "Content-Type: text/plain\n\nFAIL brak prowadzącego testowego\n"; $pdo->rollBack(); exit; }
$uid = (int)$u['id'];

// Grupa testowa z dzisiejszą lekcją (zajęcia zdalne) i lekcją za tydzień
$cid = db_insert('k30_ti_courses', ['name' => 'Grupa testowa portalu prowadzącego', 'instructor_id' => $uid, 'status' => 'active']);
$sid = db_insert('k30_ti_sessions', ['course_id' => $cid, 'lesson_date' => date('Y-m-d'), 'time_from' => '00:00', 'time_to' => '23:59',
    'status' => 'planned', 'topic' => 'Temat dzisiejszej lekcji testowej', 'lesson_method' => 'zdalna', 'meeting_url' => 'https://meet.example.invalid/test']);
db_insert('k30_ti_sessions', ['course_id' => $cid, 'lesson_date' => date('Y-m-d', strtotime('+7 days')), 'time_from' => '10:00', 'time_to' => '11:30',
    'status' => 'planned', 'topic' => 'Temat lekcji za tydzień']);

// Kursant testowy zapisany do grupy (obecność, oceny)
$client = db_insert('k30_clients', ['name' => 'Kursant Testowy Portalu']);
db_insert('k30_ti_enrollments', ['course_id' => $cid, 'client_id' => $client, 'status' => 'active']);

// Komunikaty placówki przeczytane (inaczej bramka nieprzeczytanych zasłania zakładki — w obu widokach tak samo)
require_once dirname(__DIR__) . '/includes/ti_notices.php';
ti_notices_migrate();
ti_notices_mark_all_read_instructor($uid);

dyd_start();
$profile['totp_bypass'] = 'test php-cgi';
$profile['is_staff'] = getenv('DYD_T_STAFF') === '1';
$profile['ts'] = time();
$_SESSION[DYD_SESSION_KEY] = $profile;
$_SESSION['k30_dyd_ctx'] = ['role' => getenv('DYD_T_STAFF') === '1' ? 'staff' : 'instructor', 'mode' => 'kursy'];
$layout = (string)(getenv('DYD_T_LAYOUT') ?: 'portal');
dyd_pref_set($uid, 'dyd_menu_layout', $layout);
if (($m = (string)getenv('DYD_T_MENU')) !== '') $_GET['menu'] = $m;
if (getenv('DYD_T_COURSE') && !isset($_GET['course'])) $_GET['course'] = (string)$cid;   // strona/zakładka na grupie testowej
// DYD_T_POST=… — formularz (query string) wysłany POST-em; {CID} {SID} {CLIENT} zamieniane na id testowe, token z sesji
if (($post = (string)getenv('DYD_T_POST')) !== '') {
    parse_str(strtr($post, ['{CID}' => $cid, '{SID}' => $sid, '{CLIENT}' => $client]), $_POST);
    $_POST['_token'] = dyd_token();
    $_SERVER['REQUEST_METHOD'] = 'POST';
}
$GLOBALS['__dyd_t'] = ['uid' => $uid, 'cid' => $cid, 'sid' => $sid, 'client' => $client];

register_shutdown_function(function () use ($pdo, $uid, $cid, $sid) {
    register_shutdown_function(function () use ($pdo, $uid, $cid, $sid) {
        // stan preferencji po żądaniu (dla testu przełącznika), zanim wszystko zniknie
        $pref = (string)(db_one("SELECT value FROM user_prefs WHERE user_id=? AND pref_key='dyd_menu_layout'", [$uid])['value'] ?? '');
        $grades = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_grades WHERE course_id=?", [$cid])['n'] ?? 0);
        $att = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_attendance WHERE session_id=? AND attended=1", [$sid])['n'] ?? 0);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "\n<!--DYD_T pref=" . $pref . " grades=" . $grades . " att=" . $att . " rollback=" . ($pdo->inTransaction() ? 'nie' : 'tak') . "-->\n";
    });
});
