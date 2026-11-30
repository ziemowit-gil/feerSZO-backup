<?php
require __DIR__ . '/lib.php';
if (!sso_ready()) { header('Location: /', true, 303); exit; }
$back = (string)($_GET['wroc'] ?? '');
// ?wroc=m365: ponowne logowanie po wygaśnięciu tokenu (zmiana hasła Microsoft 365) — także gdy sesja biurka jeszcze trwa
if (me() && !isset(BACK_PAGES[$back])) { header('Location: /', true, 303); exit; }
sso_start($back);
