<?php
/**
 * karty30/ti/dydaktyk/bbb.php — BigBlueButton w panelu dydaktyka: ustawienia, wejście prowadzącego, konwersja Zoom ↔ BBB.
 * Wejście routera modułu modules/ti_bbb (sesja i CSRF panelu).
 */
require_once __DIR__ . '/auth.php';
define('TI_BBB_PANEL', true);
require dirname(__DIR__, 3) . '/modules/ti_bbb/router.php';
