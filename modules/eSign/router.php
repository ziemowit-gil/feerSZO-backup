<?php
/**
 * modules/eSign/router.php — podpis w formie dokumentowej (jak Autenti, w SZO). Czyste adresy z .htaccess: /podpis/…
 *
 *   /podpis/{token}                 — strona podpisującego z linku (bez logowania): PDF, kod SMS/e-mail, podpis, odrzucenie;
 *   /podpis/weryfikacja?kod=…       — publiczne sprawdzenie dokumentu po numerze weryfikacyjnym;
 *   /podpis/panel                   — koperty (redaktor, administrator): lista, nowa, szczegóły, ponowienie, anulowanie.
 * CSRF dla POST sprawdza Router. Logika: logic/ESign.php, pieczęć systemowa PDF: lib/PdfSealer.php.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/ESign.php';
require_once __DIR__ . '/logic/ESignPanelController.php';
require_once __DIR__ . '/logic/ESignPublicController.php';
require_once __DIR__ . '/logic/ESignCorrectController.php';

$r = new Router('/modules/eSign/router.php', 'path', rtrim(APP_URL, '/'));

$r->get('/podpis/weryfikacja', [ESignPublicController::class, 'verify'])->name('esign.verify');

$r->group(['auth', 'role:admin,editor'], function (Router $r) {
    $r->get('/podpis/panel',                     [ESignPanelController::class, 'index'])->name('esign.index');
    $r->get('/podpis/panel/nowa',                [ESignPanelController::class, 'create'])->name('esign.create');
    $r->post('/podpis/panel/nowa',               [ESignPanelController::class, 'store'])->name('esign.store');
    $r->get('/podpis/panel/{id}',                [ESignPanelController::class, 'show'])->name('esign.show');
    $r->get('/podpis/panel/{id}/plik',           [ESignPanelController::class, 'file'])->name('esign.file');
    $r->post('/podpis/panel/{id}/ponow/{sid}',   [ESignPanelController::class, 'resend'])->name('esign.resend');
    $r->post('/podpis/panel/{id}/anuluj',        [ESignPanelController::class, 'cancel'])->name('esign.cancel');
    $r->post('/podpis/panel/{id}/podpisz',       [ESignPanelController::class, 'signSelf'])->name('esign.signSelf');
    $r->post('/podpis/panel/{id}/odbuduj',       [ESignPanelController::class, 'rebuild'])->name('esign.rebuild');
    $r->post('/podpis/panel/kody-sms',           [ESignPanelController::class, 'smsToggle'])->name('esign.sms');
    $r->post('/podpis/panel/przypomnienia',      [ESignPanelController::class, 'remindSettings'])->name('esign.remind');
    $r->get('/podpis/panel/{id}/koryguj',        [ESignCorrectController::class, 'panelForm'])->name('esign.panelCorrect');
    $r->post('/podpis/panel/{id}/koryguj',       [ESignCorrectController::class, 'panelSave']);
});

$r->get('/podpis/{token}',           [ESignPublicController::class, 'show'])->name('esign.sign');
$r->get('/podpis/{token}/pdf',       [ESignPublicController::class, 'pdf'])->name('esign.pdf');
$r->post('/podpis/{token}/kod',      [ESignPublicController::class, 'otp'])->name('esign.otp');
$r->post('/podpis/{token}/podpisz',  [ESignPublicController::class, 'sign'])->name('esign.doSign');
$r->post('/podpis/{token}/odrzuc',   [ESignPublicController::class, 'decline'])->name('esign.decline');
$r->get('/podpis/{token}/koryguj',   [ESignCorrectController::class, 'publicForm'])->name('esign.correct');
$r->post('/podpis/{token}/koryguj',  [ESignCorrectController::class, 'publicSave']);

$r->dispatch();
