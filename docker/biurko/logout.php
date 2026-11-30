<?php
require __DIR__ . '/lib.php';
sess();
$_SESSION = [];
session_destroy();
setcookie('feer_biurko', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
// Wylogowanie także z Logto (sesja logowania jednokrotnego), potem powrót na biurko
$q = http_build_query(['client_id' => cfg('logto_client_id'), 'post_logout_redirect_uri' => 'https://' . ($_SERVER['HTTP_HOST'] ?? 'biurko.feer.org.pl') . '/']);
header('Location: ' . (sso_ready() ? LOGTO_ISSUER . '/session/end?' . $q : '/'), true, 303);
