<?php
/**
 * crm/api/secret_send.php — wysłanie sekretu (hasła, danych dostępowych) kontaktowi jednorazowym linkiem
 * Sekrety FEER (includes/crm_sekrety.php). Okno „Wyślij sekret” na karcie kontaktu.
 *
 * POST (_csrf, contact_id, op):
 *   send   {secret, channel=email|sms, expires=T1H|T12H|1D|3D|7D, max_views=1..5, label}
 *   revoke {share_id}  → unieważnia link (usuwa sekret w Sekretach)
 * Odpowiedź JSON nigdy nie zawiera sekretu ani linku z kluczem. Uprawnienia: zapis w Kontaktach CRM
 * i dostęp do tego kontaktu.
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/config.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/crm.php';
require_once $root . '/includes/crm_perms.php';
require_once $root . '/includes/crm_sekrety.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ss_out(array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$me = current_user();
if (!$me) ss_out(['ok' => false, 'error' => 'Zaloguj się.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') ss_out(['ok' => false, 'error' => 'Użyj POST.'], 405);
csrf_check();
if (!module_enabled('crm_enabled')) ss_out(['ok' => false, 'error' => 'Moduł CRM jest wyłączony.'], 403);
if (!crm_can('contacts', 'write')) ss_out(['ok' => false, 'error' => 'Brak uprawnień do wysyłania sekretów (Kontakty — zapis).'], 403);

$cid = (int)($_POST['contact_id'] ?? 0);
$contact = $cid ? crm_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]) : null;
if (!$contact || !crm_can_access_contact($cid)) ss_out(['ok' => false, 'error' => 'Nie znaleziono kontaktu.'], 404);

$pub = static fn(array $r): array => [
    'id' => (int)$r['id'], 'channel' => $r['channel'] === 'sms' ? 'SMS' : 'e-mail',
    'recipient' => $r['channel'] === 'sms' ? crm_sekrety_mask_phone((string)$r['recipient']) : (string)$r['recipient'],
    'label' => (string)$r['label'], 'link' => (string)$r['link'], 'max_views' => (int)$r['max_views'],
    'expires' => date('d.m.Y H:i', strtotime((string)$r['expires_at'])), 'created' => date('d.m.Y H:i', strtotime((string)$r['created_at'])),
    'by' => (string)$r['sent_by_name'], 'status' => (string)$r['status'],
];

$op = (string)($_POST['op'] ?? '');
if ($op === 'send') {
    $secret = (string)($_POST['secret'] ?? '');
    unset($_POST['secret'], $_REQUEST['secret']);
    $res = crm_sekrety_send($contact, $secret, [
        'channel' => (string)($_POST['channel'] ?? 'email'), 'expires' => (string)($_POST['expires'] ?? '1D'),
        'max_views' => (int)($_POST['max_views'] ?? 1), 'label' => (string)($_POST['label'] ?? ''),
    ], $me);
    unset($secret);
    if (!$res['ok']) ss_out(['ok' => false, 'error' => $res['error'] ?? 'Nie udało się wysłać.'] + (isset($res['share']) ? ['share' => $pub($res['share'])] : []), 422);
    $sh = $pub($res['share']);
    ss_out(['ok' => true, 'message' => 'Wysłano link (' . $sh['channel'] . ' do ' . $sh['recipient'] . '), ważny do ' . $sh['expires'] . '.', 'share' => $sh]);
}
if ($op === 'revoke') {
    $res = crm_sekrety_revoke((int)($_POST['share_id'] ?? 0), $cid, $me);
    if (!$res['ok']) ss_out(['ok' => false, 'error' => $res['error']], 422);
    ss_out(['ok' => true, 'message' => $res['existed'] ? 'Link unieważniony.' : 'Link był już nieaktywny (otwarty albo wygasł).']);
}
ss_out(['ok' => false, 'error' => 'Nieznana operacja.'], 400);
