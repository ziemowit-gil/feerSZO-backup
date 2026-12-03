<?php
/**
 * api/v1/mautic.php — wejście HTTP dla wtyczki Mautica FeerCampaignBundle.
 *
 *   POST /api/mautic/certificates/generate   (?op=certificates/generate)
 *   POST /api/mautic/tasks/create            (?op=tasks/create)
 *   GET  /api/mautic/certificate/<token>     (?op=certificate&token=…) — pobranie PDF
 *   POST /api/mautic/webhook                 (?op=webhook) — webhook Mautica, includes/mautic_paths.php
 *
 * Logika i opis kontraktu: includes/mautic_api.php.
 */

declare(strict_types=1);
define('SKIP_CONSENT_CHECK', true);

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/mautic_api.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$op     = (string)($_GET['op'] ?? '');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($op === 'certificate') {
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }
    $cert = mautic_certificate_by_token((string)($_GET['token'] ?? ''));
    $path = $cert ? rtrim(UPLOAD_DIR, '/') . '/' . $cert['file_path'] : '';
    if (!$cert || !is_file($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Nie znaleziono zaświadczenia.';
        exit;
    }
    db_exec("UPDATE mautic_certificates SET download_count = download_count + 1 WHERE id=?", [(int)$cert['id']]);
    $filename = 'zaswiadczenie-' . str_replace('/', '-', (string)$cert['cert_number']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Robots-Tag: noindex, nofollow');
    if ($method !== 'HEAD') readfile($path);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

// Webhook Mautica (Ustawienia → Webhooki): otwarcia, kliknięcia, formularze, tagi → karta kontaktu w SZO.
// Mautic podpisuje treść nagłówkiem Webhook-Signature = base64(HMAC-SHA256(treść, sekret webhooka)).
if ($op === 'webhook') {
    require_once dirname(__DIR__, 2) . '/includes/mautic_paths.php';
    if ($method !== 'POST') { http_response_code(405); echo '{"message":"Użyj POST."}'; exit; }
    $raw = (string)file_get_contents('php://input');
    if (!mautic_webhook_verify($raw, (string)($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''))) {
        http_response_code(401);
        echo json_encode(['message' => 'Niepoprawny podpis Webhook-Signature albo brak sekretu webhooka w SZO.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) { http_response_code(400); echo '{"message":"Zły JSON."}'; exit; }
    try {
        $n = mautic_webhook_handle($payload);
        echo json_encode(['ok' => true, 'saved' => $n]);
    } catch (\Throwable $e) {
        error_log('[mautic webhook] ' . $e->getMessage());
        http_response_code(500);
        echo '{"message":"Błąd zapisu."}';
    }
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['message' => 'Użyj POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

[$status, $body] = mautic_api_handle(
    $op,
    (string)file_get_contents('php://input'),
    (string)($_SERVER['HTTP_X_MAUTIC_SIGNATURE'] ?? ''),
    (string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '')
);
http_response_code($status);
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
