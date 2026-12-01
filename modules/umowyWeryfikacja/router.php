<?php
/**
 * modules/umowyWeryfikacja/router.php — umowy „Weryfikacja ulg i uprawnień” (wzór generatora + kreator + podpis w formie dokumentowej).
 *
 *   /umowy-weryfikacja        — lista (numer WU, RU, strona, beneficjent, oferta, status), „Nowa umowa” → kreator;
 *   /umowy-weryfikacja/{id}   — karta umowy: dane, numer RU, dokument w generatorze, koperta podpisu, podpisany PDF.
 * Wpis w Rejestrze Umów: CONTRACT_REGISTRY_EXTRA['weryfikacja'] (includes/functions.php).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/lib/WeryfikacjaRegistry.php';
require_once dirname(__DIR__) . '/eSign/logic/ESign.php';

$r = new Router('/modules/umowyWeryfikacja/router.php', 'path', rtrim(APP_URL, '/'));

$r->group(['auth', 'role:admin,editor'], function (Router $r) {
    $r->get('/umowy-weryfikacja', function () {
        $q = trim((string)($_GET['q'] ?? ''));
        $status = (string)($_GET['status'] ?? '');
        return Router::view(__DIR__ . '/view/index.php', ['list' => WeryfikacjaRegistry::all($q, $status), 'q' => $q, 'status' => $status,
                                                         'tplId' => WeryfikacjaRegistry::templateId()]);
    })->name('wu.index');
    $r->get('/umowy-weryfikacja/{id}', function (int $id) {
        $row = WeryfikacjaRegistry::find($id);
        if (!$row) { http_response_code(404); return 'Nie ma takiej umowy.'; }
        $env = $row['esign_id'] ? ESign::envelope((int)$row['esign_id']) : null;
        if ($env) $row = WeryfikacjaRegistry::find($id);   // ESign::envelope() mogło zsynchronizować status (wygaśnięcie)
        return Router::view(__DIR__ . '/view/show.php', ['row' => $row, 'env' => $env, 'signers' => $env ? ESign::signers((int)$env['id']) : [],
                                                        'tplId' => WeryfikacjaRegistry::templateId()]);
    })->name('wu.show');
});

$r->dispatch();
