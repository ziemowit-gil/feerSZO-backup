<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/router.php — BigBlueButton w TI.
 *
 *   • panel     — /karty30/ti/dydaktyk/bbb.php?_route=<trasa> (TI_BBB_PANEL; sesja i CSRF panelu dydaktyka):
 *                 ustawienia (kadra), wejście prowadzącego jako moderator, konwersja Zoom ↔ BBB lekcji i grupy;
 *   • publiczne — /karty30/ti/bbb.php?_route=/wejdz/{klucz} (TI_BBB_PUBLIC; wejście kursanta po linku grupy).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/lib/TiBbb.php';

if (defined('TI_BBB_PUBLIC')) {
    require_once __DIR__ . '/logic/BbbJoinController.php';
    $r = new Router('/karty30/ti/bbb.php', 'query');
    $r->aliasMiddleware('pub', function () {
        auth_start();
        header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store, private'); header('X-Frame-Options: DENY');
    });
    $r->group(['pub'], function (Router $r) {
        $r->get('/wejdz/{key}',  [BbbJoinController::class, 'form'])->name('bbb.join');
        $r->post('/wejdz/{key}', [BbbJoinController::class, 'join']);
    });
    $r->dispatch();
    return;
}

if (!defined('TI_BBB_PANEL')) { http_response_code(404); exit('Nie znaleziono strony.'); }

require_once __DIR__ . '/logic/BbbController.php';
$r = new Router('/karty30/ti/dydaktyk/bbb.php', 'query');
$r->csrfUsing(fn() => dyd_token_check(), fn() => dyd_token(), '_token');
$r->aliasMiddleware('dyd.staff', function () {
    dyd_require();
    if (!dyd_is_staff()) { http_response_code(403); exit('Ustawienia BigBlueButton są dostępne dla kierownika, zastępcy i administratora panelu.'); }
});
$r->aliasMiddleware('dyd.any', function () { dyd_require(); });
$r->group(['dyd.staff'], function (Router $r) {
    $r->get('/',            [BbbController::class, 'settings'])->name('bbb.settings');
    $r->post('/ustawienia', [BbbController::class, 'save'])->name('bbb.save');
    $r->post('/test',       [BbbController::class, 'test'])->name('bbb.test');
});
$r->group(['dyd.any'], function (Router $r) {
    $r->get('/prowadz/{key}',          [BbbController::class, 'moderator'])->name('bbb.moderator');
    $r->get('/grupa/{id}/platforma',   [BbbController::class, 'groupPreview'])->name('bbb.group');
    $r->post('/grupa/{id}/platforma',  [BbbController::class, 'groupApply']);
    $r->get('/lekcja/{id}/platforma',  [BbbController::class, 'lessonPreview'])->name('bbb.lesson');
    $r->post('/lekcja/{id}/platforma', [BbbController::class, 'lessonApply']);
});
$r->dispatch();
