<?php
/**
 * modules/tbConfig/router.php — konfigurator Thunderbirda i Betterbirda (/thunderbird), tylko dla zalogowanych.
 *   GET  /thunderbird          — kroki: dodatek, kod konfiguracji (poczta dPoczta, stopka, chmura), ręcznie bez dodatku;
 *   GET  /thunderbird/dodatek  — plik dodatku „FEER: Poczta i chmura” (.xpi);
 *   GET  /thunderbird/podpis   — stopka jako plik .html (Thunderbird: „Dołącz podpis z pliku”);
 *   POST /thunderbird/zakoncz  — usuń hasło aplikacji chmury z sesji.
 * Hasło aplikacji daje Login Flow z modules/cloudDav (cel „thunderbird”); po potwierdzeniu /kalendarz-kontakty wraca tutaj.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once dirname(__DIR__) . '/cloudDav/logic/CloudDavController.php';
require_once dirname(__DIR__) . '/stopka/logic/stopka.php';
require_once __DIR__ . '/logic/TbConfigController.php';

$r = new Router('/modules/tbConfig/router.php', 'path', rtrim(APP_URL, '/'));

$r->group(['auth'], function (Router $r) {
    $r->get('/thunderbird',          [TbConfigController::class, 'index'])->name('tb.index');
    $r->get('/thunderbird/dodatek',  [TbConfigController::class, 'addon'])->name('tb.addon');
    $r->get('/thunderbird/podpis',   [TbConfigController::class, 'signature'])->name('tb.signature');
    $r->post('/thunderbird/zakoncz', [TbConfigController::class, 'forget'])->name('tb.forget');
});

$r->dispatch();
