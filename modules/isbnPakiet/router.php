<?php
/**
 * modules/isbnPakiet/router.php — pakiet dokumentów ISBN. Czysty adres z .htaccess: /isbn
 *
 *   GET  /isbn                          — kreator (dane autora i publikacji) + wgrywanie skanu podpisanych dokumentów;
 *   POST /isbn/pdf                      — PDF do podpisu (Część I oświadczenie, II prośba do Fundacji, III wniosek do BN), bez zapisu danych;
 *   POST /isbn/wyslij                   — skan → e-mail do Fundacji, RPW + sprawa w EZD, wpis w Rejestrze wniosków (isbn_wnioski);
 *   GET  /isbn/wniosek/{token}          — prywatna strona wnioskodawcy: status, numery, wiadomości (link z e-maila);
 *   POST /isbn/wniosek/{token}/wiadomosc — odpowiedź wnioskodawcy;
 *   GET  /isbn/wniosek/{token}/upz      — UPZ (potwierdzenie złożenia) wnioskodawcy; /isbn/rejestr/{id}/upz — to samo dla Fundacji;
 *   GET  /isbn/moje                     — „Moje wnioski” (zalogowani);
 *   GET  /isbn/rejestr[/{id}]           — Rejestr wniosków o wsparcie działalności wydawniczej (Fundacja, rola admin),
 *   GET  /isbn/rejestr/{id}/notatka     — notatka do akt po zakończeniu sprawy (PDF do druku, do wersji papierowej);
 *   POST /isbn/rejestr/{id}/status|wiadomosc — zmiana statusu i wiadomość do wnioskodawcy.
 * CSRF dla POST sprawdza Router (także sesja anonimowa).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/IsbnController.php';
require_once __DIR__ . '/logic/IsbnCaseController.php';

$r = new Router('/modules/isbnPakiet/router.php', 'path', rtrim(APP_URL, '/'));
$r->get('/isbn',         [IsbnController::class, 'form'])->name('isbn.form');
$r->post('/isbn/pdf',    [IsbnController::class, 'pdf'])->name('isbn.pdf');
$r->post('/isbn/wyslij', [IsbnController::class, 'send'])->name('isbn.send');
$r->get('/isbn/wniosek/{token}',            [IsbnCaseController::class, 'applicant'])->name('isbn.applicant');
$r->post('/isbn/wniosek/{token}/wiadomosc', [IsbnCaseController::class, 'applicantMessage'])->name('isbn.applicant.msg');
$r->get('/isbn/wniosek/{token}/upz',        [IsbnCaseController::class, 'applicantUpz'])->name('isbn.applicant.upz');
$r->group(['auth'], function (Router $r) {
    $r->get('/isbn/moje', [IsbnCaseController::class, 'mine'])->name('isbn.mine');
});
$r->group(['auth', 'role:admin'], function (Router $r) {
    $r->get('/isbn/rejestr',                 [IsbnCaseController::class, 'index'])->name('isbn.reg');
    $r->get('/isbn/rejestr/{id}',            [IsbnCaseController::class, 'show'])->name('isbn.case');
    $r->get('/isbn/rejestr/{id}/upz',        [IsbnCaseController::class, 'upz'])->name('isbn.case.upz');
    $r->get('/isbn/rejestr/{id}/notatka',    [IsbnCaseController::class, 'notatka'])->name('isbn.case.note');
    $r->post('/isbn/rejestr/{id}/status',    [IsbnCaseController::class, 'status'])->name('isbn.case.status');
    $r->post('/isbn/rejestr/{id}/wiadomosc', [IsbnCaseController::class, 'message'])->name('isbn.case.msg');
});
$r->dispatch();
