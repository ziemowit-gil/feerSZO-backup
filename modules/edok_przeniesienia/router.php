<?php
/**
 * modules/edok_przeniesienia/router.php — przeniesienia kosztów EODoK między działalnością odpłatną,
 * nieodpłatną i projektami (źródłami finansowania).
 *
 * Adresy (tryb query): …/router.php — rejestr przeniesień (GET), ?_route=/add (z karty dokumentu),
 * /cancel (anulowanie wpisu), /bulk (zaznaczone dokumenty z listy EODoK). Zapis tylko POST z CSRF i PIN-em EODoK.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/EdokPrzeniesieniaController.php';

$r = new Router('/modules/edok_przeniesienia/router.php', 'query');

$r->aliasMiddleware('edok', function () {
    edok_require_access();
    edok_migrate();
    edokPrzMigrate();
});

$r->group(['auth', 'edok'], function (Router $r) {
    $r->get('/',        [EdokPrzeniesieniaController::class, 'index'])->name('edokPrz.index');
    $r->post('/add',    [EdokPrzeniesieniaController::class, 'add'])->name('edokPrz.add');
    $r->post('/cancel', [EdokPrzeniesieniaController::class, 'cancel'])->name('edokPrz.cancel');
    $r->post('/bulk',   [EdokPrzeniesieniaController::class, 'bulk'])->name('edokPrz.bulk');
});

$r->dispatch();
