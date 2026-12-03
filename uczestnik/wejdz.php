<?php
/**
 * uczestnik/wejdz.php?t= — wejście z linku (logowanie, zaproszenie, podgląd pracownika, przejście z panelu kursanta).
 */
require __DIR__ . '/_boot.php';
$row = crm_portal_token_consume((string)($_GET['t'] ?? ''));
if (!$row) {
    portal_page_start('Link nie działa');
    echo '<div class="pu-card"><p>Ten link wygasł albo został już użyty. Linki do logowania działają 20 minut i tylko raz.</p>'
       . '<a class="btn btn-primary" href="' . h(crm_portal_url('login.php')) . '">Zaloguj się ponownie</a></div>';
    portal_page_end(); exit;
}
$how = ['login' => 'link e-mail', 'invite' => 'zaproszenie', 'preview' => 'podgląd pracownika', 'kursant' => 'z panelu kursanta'][$row['purpose']] ?? $row['purpose'];
crm_portal_login((int)$row['contact_id'], $how, $row['purpose'] === 'preview');
// Z panelu kursanta: to konto jest już uwierzytelnione w TI — przycisk „Otwórz panel kursanta” wraca bez ponownego logowania.
if ($row['purpose'] === 'kursant' && !empty($row['account_id'])) $_SESSION['portal_student'] = (int)$row['account_id'];
header('Location: ' . crm_portal_url('index.php')); exit;
