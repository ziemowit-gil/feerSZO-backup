<?php
/** uczestnik/material_file.php — link z widoku zadań panelu kursanta (1:1 w portalu) → plik.php. */
require __DIR__ . '/_boot.php';
portal_require();
header('Location: plik.php?' . http_build_query(['t' => 'material', 'id' => (int)($_GET['id'] ?? 0), 'k' => (int)($_SESSION['portal_ti_k'] ?? 0)])); exit;
