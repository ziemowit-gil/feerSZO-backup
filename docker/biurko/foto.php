<?php
/**
 * docker/biurko/foto.php?id=N — zdjęcie profilowe osoby ze struktury (zatwierdzone, z SZO: biurko_struktura.php?avatar=N).
 * Tylko dla zalogowanych w biurku.
 */
require __DIR__ . '/lib.php';
$me = me();
$id = (int)($_GET['id'] ?? 0);
if (!$me || $id <= 0 || cfg('szo_key') === '') { http_response_code($me ? 404 : 403); exit; }
session_write_close();
$ch = curl_init(SZO_URL . '/api/internal/biurko_struktura.php?' . http_build_query(['email' => $me['email'], 'avatar' => $id]));
curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['X-Internal-Key: ' . cfg('szo_key')], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
$img = (string)curl_exec($ch);
$http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);
if ($http !== 200 || !preg_match('#^image/(jpeg|png|webp|gif)$#', $type)) { http_response_code(404); exit; }
header('Content-Type: ' . $type);
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
echo $img;
