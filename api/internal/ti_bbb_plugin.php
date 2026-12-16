<?php
/**
 * api/internal/ti_bbb_plugin.php — dane dla wtyczki BBB „FeerLekcja” (modules/ti_bbb/lib/TiBbbPlugin.php).
 *  GET  ?a=room&c=ID&s=…          materiały grupy (pobiera serwer BBB, dla wszystkich uczestników)
 *  GET  ?a=staff&c=ID&s=…         testy z pytaniami zamkniętymi + adres zapisu (pobiera serwer BBB, tylko moderatorzy)
 *  GET  ?a=file&m=ID&e=TS&s=…     plik materiału (link podpisany, ważny 12 h)
 *  POST ?a=results&c=ID&e=TS&s=…  wyniki quizu JSON {"test_id":…, "answers":[{question_id, responses:[{ext_id, option_ids}]}]}
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/karty30.php';
require_once dirname(__DIR__, 2) . '/includes/owncloud.php';
require_once dirname(__DIR__, 2) . '/modules/ti_bbb/lib/TiBbbPlugin.php';

header('Cache-Control: no-store');
$origin = TiBbbPlugin::bbbOrigin();
if ($origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Vary: Origin');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

$out = function (int $code, array $body) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    karty30_migrate();
    $a = (string)($_GET['a'] ?? '');
    $s = (string)($_GET['s'] ?? '');
    $c = (int)($_GET['c'] ?? 0);
    $e = (int)($_GET['e'] ?? 0);

    if ($a === 'room' || $a === 'staff') {
        if (!TiBbbPlugin::check("$a:$c", $s)) $out(403, ['ok' => false, 'error' => 'sig']);
        $out(200, $a === 'room' ? TiBbbPlugin::room($c) : TiBbbPlugin::staff($c));
    }
    if ($a === 'file') {
        $m = (int)($_GET['m'] ?? 0);
        if ($e < time() || !TiBbbPlugin::check("file:$m:$e", $s)) { http_response_code(403); exit('Link wygasł.'); }
        TiBbbPlugin::sendFile($m);
    }
    if ($a === 'results') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(405, ['ok' => false, 'error' => 'method']);
        if ($e < time() || !TiBbbPlugin::check("results:$c:$e", $s)) $out(403, ['ok' => false, 'error' => 'sig']);
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 500000), true);
        if (!is_array($in)) $out(400, ['ok' => false, 'error' => 'json']);
        $out(200, ['ok' => true] + TiBbbPlugin::saveResults($c, (int)($in['test_id'] ?? 0), (array)($in['answers'] ?? [])));
    }
    $out(404, ['ok' => false, 'error' => 'action']);
} catch (DomainException $ex) {
    $out(422, ['ok' => false, 'error' => $ex->getMessage()]);
} catch (Throwable $ex) {
    error_log('ti_bbb_plugin: ' . $ex->getMessage());
    $out(500, ['ok' => false, 'error' => 'server']);
}
