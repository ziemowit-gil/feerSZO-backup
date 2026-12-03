<?php
/** uczestnik/homework_file.php — linki z widoku zadań panelu kursanta (1:1 w portalu) → plik.php (t=attach&hw / t=sub&id). */
require __DIR__ . '/_boot.php';
portal_require();
$sub = ($_GET['t'] ?? '') === 'sub';
header('Location: plik.php?' . http_build_query(['t' => $sub ? 'oddane' : 'zadanie', 'id' => (int)($sub ? ($_GET['id'] ?? 0) : ($_GET['hw'] ?? 0)), 'k' => (int)($_SESSION['portal_ti_k'] ?? 0)])); exit;
