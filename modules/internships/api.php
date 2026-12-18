<?php
/**
 * modules/internships/api.php — trasy REST API „Praktyki i Staże” (v1) dla cienkiego klienta praktyki.feer.org.pl.
 * Wejście: api/v1/internships.php; czyste adresy /api/v1/internships/… z .htaccess (→ ?_route=…).
 *
 *   POST /apply                     publiczne (CORS + limit 5/h na IP + pułapka „website”) lub klucz API internships:apply
 *   GET  /me                        Bearer: token Logto (zakres praktyki:self) albo osobisty „ipk_…”
 *   GET  /me/tasks | /me/logs | /me/documents
 *   POST /me/logs                   {log_date, hours, work_mode, description, task_id?}
 *   GET  /documents/{id}/download   link podpisany HMAC (exp ≤ 10 min) z /me/documents
 * Błędy: JSON {"error": {"code", "message", "fields"?}} z kodem 400/401/403/404/405/409/422/429/500/503.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/api_auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/InternshipsApiController.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
InternshipAuth::cors();

set_exception_handler(static function (\Throwable $e): void {
    if ($e instanceof InternshipAuthException) {
        if ($e->getCode() === 401) header('WWW-Authenticate: Bearer realm="praktyki", error="invalid_token"');
        InternshipsApiController::fail(in_array($e->getCode(), [401, 403, 503], true) ? $e->getCode() : 401,
            $e->getCode() === 403 ? 'forbidden' : ($e->getCode() === 503 ? 'unavailable' : 'unauthorized'), $e->getMessage());
    }
    if ($e instanceof InternshipValidationException) InternshipsApiController::fail(422, 'validation', $e->getMessage(), $e->errors);
    error_log('internships api: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    InternshipsApiController::fail(500, 'server_error', 'Wystąpił błąd serwera. Spróbuj ponownie później.');
});

internshipsMigrate();

$r = new Router('/api/v1/internships.php');
$r->aliasMiddleware('praktyki.auth', static function (): void { InternshipAuth::authenticate(); });
$C = InternshipsApiController::class;

$r->get('/', [$C, 'index']);
$r->post('/apply', [$C, 'apply'])->withoutCsrf();
$r->get('/documents/{id}/download', [$C, 'download']);
$r->get('/organizations', [$C, 'organizations']);
$r->group(['praktyki.auth'], function (Router $r) use ($C) {
    $r->get('/me', [$C, 'show']);
    $r->get('/me/tasks', [$C, 'tasks']);
    $r->get('/me/logs', [$C, 'logs']);
    $r->post('/me/logs', [$C, 'addLog'])->withoutCsrf();   // Bearer bez ciasteczek — CSRF nie dotyczy
    $r->get('/me/documents', [$C, 'documents']);
    $r->post('/me/documents/{id}/scan', [$C, 'uploadScan'])->withoutCsrf();
});

// Router odpowiada na 404/405 tekstem — zamieniamy na JSON kontraktu API.
ob_start();
$r->dispatch();
$out = (string)ob_get_clean();
$code = http_response_code();
if (in_array($code, [404, 405], true) && !str_starts_with(ltrim($out), '{')) {
    InternshipsApiController::fail($code, $code === 404 ? 'not_found' : 'method_not_allowed', $code === 404 ? 'Nie ma takiego zasobu.' : 'Metoda niedozwolona.');
}
echo $out;
