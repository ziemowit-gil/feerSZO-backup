<?php
/** uczestnik/wyloguj.php — wylogowanie z Portalu beneficjenta. */
require __DIR__ . '/_boot.php';
$c = crm_portal_contact();
if ($c) crm_portal_log((int)$c['id'], 'logout');
crm_portal_logout();
header('Location: ' . crm_portal_url('login.php')); exit;
