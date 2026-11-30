<?php
require __DIR__ . '/lib.php';
if (!sso_ready()) { header('Location: /', true, 303); exit; }
if (me()) { header('Location: /', true, 303); exit; }
sso_start();
