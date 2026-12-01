<?php
/**
 * modules/isbnPakiet/router.php — publiczny formularz „Pakiet dokumentów w sprawie nadania ISBN”. Czysty adres z .htaccess: /isbn
 *
 *   GET  /isbn          — formularz (dane autora i publikacji) + wgrywanie skanu podpisanych dokumentów;
 *   POST /isbn/pdf      — PDF do podpisu (Część I oświadczenie, II prośba do Fundacji, III wniosek do BN), bez zapisu danych;
 *   POST /isbn/wyslij   — skan podpisanego pakietu (PDF/JPG/PNG) idzie e-mailem do IsbnController::TO.
 * Bez logowania; CSRF dla POST sprawdza Router (sesja anonimowa).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/IsbnController.php';

$r = new Router('/modules/isbnPakiet/router.php', 'path', rtrim(APP_URL, '/'));
$r->get('/isbn',         [IsbnController::class, 'form'])->name('isbn.form');
$r->post('/isbn/pdf',    [IsbnController::class, 'pdf'])->name('isbn.pdf');
$r->post('/isbn/wyslij', [IsbnController::class, 'send'])->name('isbn.send');
$r->dispatch();
