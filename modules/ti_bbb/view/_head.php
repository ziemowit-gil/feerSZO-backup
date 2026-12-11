<?php
/**
 * modules/ti_bbb/view/_head.php — nagłówek panelu dydaktyka dla ekranów BigBlueButton.
 * Wejście: $title, $actor. Względne adresy liczą się od karty30/ti/dydaktyk/bbb.php.
 */
$_dyd = dirname(__DIR__, 3) . '/karty30/ti/dydaktyk';
$KP_TITLE  = $title . ' — Panel dydaktyka';
$KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => $actor['name'], 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
include dirname($_dyd) . '/kursant/_layout_head.php';
$_skin_css = dirname($_dyd) . '/assets/ti_skin.css';
?>
<link rel="stylesheet" href="../assets/ti_skin.css?v=<?= is_file($_skin_css) ? (int)filemtime($_skin_css) : 1 ?>">
<?php if (dyd_is_staff()) { $KIER_CUR = 'bbb.php'; $KIER_LABEL = $title; include $_dyd . '/_kierownik_bar.php'; } ?>
<main id="main" class="dyd-wrap">
<div class="container-fluid py-3" style="max-width:1100px">
<?= flash_html() ?>
