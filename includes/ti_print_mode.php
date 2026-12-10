<?php
/**
 * includes/ti_print_mode.php — tryb wydruku PDF w TI: podgląd albo dokument formalny.
 * Panel dydaktyka pyta o tryb przed otwarciem PDF (skrypt w kursant/_layout_foot.php) i dokleja ?druk=podglad|formalny.
 * Podgląd: bez wpisu w rejestrze dokumentów (brak kodów QR/kreskowych), pasek „PODGLĄD” na każdej stronie (TiPdf),
 * w rejestrze wydruków wpis z dopiskiem [podgląd]. Brak parametru = dotychczasowe zachowanie (dokument formalny).
 */
function ti_print_mode(): string {
    $v = (string)($_GET['druk'] ?? $_POST['druk'] ?? '');
    return $v === 'podglad' ? 'preview' : ($v === 'formalny' ? 'formal' : '');
}

function ti_print_is_preview(): bool { return ti_print_mode() === 'preview'; }
