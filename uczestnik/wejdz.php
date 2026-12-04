<?php
/**
 * uczestnik/wejdz.php?t= — wejście z linku (logowanie, zaproszenie, podgląd pracownika, działanie pracownika w imieniu
 * beneficjenta, przejście z panelu kursanta).
 */
require __DIR__ . '/_boot.php';
$row = crm_portal_token_consume((string)($_GET['t'] ?? ''));
if (!$row) {
    portal_page_start('Link nie działa');
    echo '<div class="pu-card"><p>Ten link wygasł albo został już użyty. Linki do logowania działają 20 minut i tylko raz.</p>'
       . '<a class="btn btn-primary" href="' . h(crm_portal_url('login.php')) . '">Zaloguj się ponownie</a></div>';
    portal_page_end(); exit;
}
$how = ['login' => 'link e-mail', 'invite' => 'zaproszenie', 'preview' => 'podgląd pracownika', 'kursant' => 'z panelu kursanta',
        'act' => 'działanie pracownika w imieniu beneficjenta'][$row['purpose']] ?? $row['purpose'];
if ($row['purpose'] === 'act') {
    // Pracownik z karty CRM (crm/api/portal.php op=act): nazwisko i powód zapisane przy tokenie, zmiany włączone
    $u = db_one("SELECT id, name FROM users WHERE id=?", [(int)$row['created_by']]);
    if (!$u) { http_response_code(403); exit('Brak pracownika dla tego linku.'); }
    crm_portal_session(); session_regenerate_id(true);
    $_SESSION['portal'] = ['cid' => (int)$row['contact_id'], 'ts' => time(), 'preview' => false, 'csrf' => bin2hex(random_bytes(16)),
        'actor' => ['id' => (int)$u['id'], 'name' => (string)$u['name'], 'reason' => (string)($row['note'] ?? '')]];
    crm_portal_log((int)$row['contact_id'], 'act_start', (string)$u['name'] . ' #' . (int)$u['id'] . ($row['note'] ?? '' ? ': ' . $row['note'] : ''));
} else {
    crm_portal_login((int)$row['contact_id'], $how, $row['purpose'] === 'preview');
}
// Z panelu kursanta: to konto jest już uwierzytelnione w TI — przycisk „Otwórz panel kursanta” wraca bez ponownego logowania.
if ($row['purpose'] === 'kursant' && !empty($row['account_id'])) $_SESSION['portal_student'] = (int)$row['account_id'];
// Przejście ze starego panelu kursanta: strona docelowa (tylko adres w portalu) i powitanie w nowym panelu
$next = (string)($_GET['n'] ?? '');
if (!preg_match('/\A[a-z_]+\.php(\?[a-z]+=[a-z_]+)?\z/', $next)) $next = 'index.php';
if ($row['purpose'] === 'kursant') $_SESSION['portal']['welcome_new'] = 1;
header('Location: ' . crm_portal_url($row['purpose'] === 'kursant' ? $next : 'index.php')); exit;
