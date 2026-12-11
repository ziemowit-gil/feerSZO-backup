<?php
/**
 * karty30/ti/bbb.php — publiczne wejście na zajęcia BigBlueButton po linku grupy (?_route=/wejdz/{klucz}).
 * Logika i widoki: modules/ti_bbb (router.php, logic/BbbJoinController.php).
 */
define('TI_BBB_PUBLIC', true);
require dirname(__DIR__, 2) . '/modules/ti_bbb/router.php';
