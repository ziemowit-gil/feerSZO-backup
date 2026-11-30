<?php
require __DIR__ . '/lib.php';
$err = sso_ready() ? sso_finish() : 'Logowanie nie jest jeszcze skonfigurowane.';
header('Location: ' . ($err !== '' ? '/?blad=' . rawurlencode($err) : ($GLOBALS['sso_back'] ?? '/')), true, 303);
