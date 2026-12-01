<?php
/**
 * modules/umowyWeryfikacja/router.php — umowy „Weryfikacja ulg i uprawnień” (wzór generatora + kreator + podpis w formie dokumentowej).
 *
 *   /umowy-weryfikacja        — lista (numer WU, RU, strona, beneficjent, oferta, status), „Nowa umowa” → kreator;
 *   /umowy-weryfikacja/{id}   — karta umowy: dane, numer RU, dokument w generatorze, koperta podpisu, podpisany PDF;
 *   …/{id}/zestawienie        — GET: ostatnie zestawienie dostępów i danych (PDF), POST: wystaw ponownie i wyślij Stronie;
 *   …/{id}/wycofaj            — POST: wycofanie przez twórcę (anuluje podpis, zwalnia numery WU i RU);
 *   …/{id}/upowaznienia       — POST: nowe upoważnienie (do podpisu przez Stronę), …/upowaznienia/{aid}/odwolaj — POST: odwołanie.
 * Wpis w Rejestrze Umów: CONTRACT_REGISTRY_EXTRA['weryfikacja'] (includes/functions.php).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/lib/WeryfikacjaRegistry.php';
require_once __DIR__ . '/lib/WeryfikacjaAccess.php';
require_once dirname(__DIR__) . '/eSign/logic/ESign.php';
require_once dirname(__DIR__) . '/eSign/logic/ESignPublicController.php';

$r = new Router('/modules/umowyWeryfikacja/router.php', 'path', rtrim(APP_URL, '/'));

$r->group(['auth', 'role:admin,editor'], function (Router $r) {
    $r->get('/umowy-weryfikacja', function () {
        $q = trim((string)($_GET['q'] ?? ''));
        $status = (string)($_GET['status'] ?? '');
        return Router::view(__DIR__ . '/view/index.php', ['list' => WeryfikacjaRegistry::all($q, $status), 'q' => $q, 'status' => $status,
                                                         'tplId' => WeryfikacjaRegistry::templateId()]);
    })->name('wu.index');
    $r->get('/umowy-weryfikacja/{id}', function (int $id) {
        WeryfikacjaAccess::migrate();
        $row = WeryfikacjaRegistry::find($id);
        if (!$row) { http_response_code(404); return 'Nie ma takiej umowy.'; }
        $env = $row['esign_id'] ? ESign::envelope((int)$row['esign_id']) : null;
        if ($env) $row = WeryfikacjaRegistry::find($id);   // ESign::envelope() mogło zsynchronizować status (wygaśnięcie)
        $flash = $_SESSION['wuFlash'] ?? null; unset($_SESSION['wuFlash']);
        return Router::view(__DIR__ . '/view/show.php', ['row' => $row, 'env' => $env, 'signers' => $env ? ESign::signers((int)$env['id']) : [],
                                                        'tplId' => WeryfikacjaRegistry::templateId(), 'auth' => WeryfikacjaAccess::authorizations($id), 'flash' => $flash]);
    })->name('wu.show');

    $back = function (int $id, string $type, string $msg): ?string {
        $_SESSION['wuFlash'] = ['type' => $type, 'msg' => $msg];
        header('Location: ' . route('wu.show', ['id' => $id]), true, 303);
        return null;
    };
    $by = function (): array { $u = current_user() ?? []; return ['id' => (int)($u['id'] ?? 0), 'name' => (string)($u['name'] ?? '')]; };

    $r->get('/umowy-weryfikacja/{id}/zestawienie', function (int $id) {
        WeryfikacjaAccess::migrate();
        $row = WeryfikacjaRegistry::find($id);
        if (!$row || empty($row['zestawienie_path'])) { http_response_code(404); return 'Zestawienie nie zostało jeszcze wystawione.'; }
        ESignPublicController::sendPdfFile(UPLOAD_DIR . $row['zestawienie_path'], 'zestawienie_' . ESign::fileName((string)$row['numer_umowy']) . '.pdf', isset($_GET['pobierz']));
        return null;
    })->name('wu.summary');
    $r->post('/umowy-weryfikacja/{id}/zestawienie', function (int $id) use ($back) {
        try { WeryfikacjaAccess::issueSummary($id); return $back($id, 'success', 'Wystawiono zestawienie i wysłano je Stronie Umowy.'); }
        catch (\Throwable $e) { return $back($id, 'danger', $e->getMessage()); }
    })->name('wu.summary.issue');
    $r->post('/umowy-weryfikacja/{id}/upowaznienia', function (int $id) use ($back, $by) {
        try { WeryfikacjaAccess::createAuthorization($id, $_POST, $by()); return $back($id, 'success', 'Upoważnienie wysłano Stronie Umowy do podpisu. Po podpisie wejdzie do zestawienia.'); }
        catch (\Throwable $e) { $_SESSION['wuOld'] = $_POST; return $back($id, 'danger', $e->getMessage()); }
    })->name('wu.auth.add');
    $r->post('/umowy-weryfikacja/{id}/wycofaj', function (int $id) use ($back, $by) {
        try { WeryfikacjaRegistry::withdraw($id, $by(), (string)($_POST['reason'] ?? '')); return $back($id, 'success', 'Umowa wycofana. Numery zwolnione, podpisywanie anulowane, treść wróciła do szkicu.'); }
        catch (\Throwable $e) { return $back($id, 'danger', $e->getMessage()); }
    })->name('wu.withdraw');
    $r->post('/umowy-weryfikacja/{id}/upowaznienia/{aid}/odwolaj', function (int $id, int $aid) use ($back, $by) {
        try { WeryfikacjaAccess::revoke($id, $aid, trim((string)($_POST['note'] ?? '')), $by()); return $back($id, 'success', 'Upoważnienie odwołane. Zestawienie wystawiono ponownie.'); }
        catch (\Throwable $e) { return $back($id, 'danger', $e->getMessage()); }
    })->name('wu.auth.revoke');
});

$r->dispatch();
