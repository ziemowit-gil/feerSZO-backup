<?php
/**
 * modules/dostep/router.php — „Odzyskaj dostęp” (/dostep): węzeł uwierzytelniania FEER SSO dla osób, które nie mogą wejść
 * (konto zablokowane przez Mietka, brak hasła po migracji, wygasłe hasło startowe, brak konta logowania jednokrotnego).
 * Polecenie 2026-12-01. Opis kroków: logic/DostepController.php, zasady: logic/DostepAuth.php i logic/DostepAccount.php.
 *
 * Adresy (.htaccess: ^dostep(/.*)?$ → ten plik; trasa ze ścieżki żądania, jak /nowehaslo). Bez middleware 'auth' — osoba
 * właśnie nie może się zalogować; potwierdza się danymi + kodem. CSRF dla POST sprawdza Router (sesja działa bez logowania).
 * Bez przepisywania (np. php -S): /modules/dostep/router.php?_route=/dostep.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/DostepController.php';

auth_start();   // sesja przed pierwszym odczytem stanu (osoba nie jest zalogowana, więc nic innego jej nie uruchamia)

$r = new Router('/modules/dostep/router.php', 'path', rtrim(APP_URL, '/'));

$r->get('/dostep',              [DostepController::class, 'index'])->name('ds.index');
$r->post('/dostep/wejscie',     [DostepController::class, 'identPost'])->name('ds.ident');
$r->post('/dostep/kod',         [DostepController::class, 'codePost'])->name('ds.code');
$r->post('/dostep/napraw',      [DostepController::class, 'repairPost'])->name('ds.repair');
$r->post('/dostep/zgloszenie',  [DostepController::class, 'helpdeskPost'])->name('ds.helpdesk');
$r->get('/dostep/link/{token}',  [DostepController::class, 'linkGet'])->name('ds.link');
$r->post('/dostep/zakoncz',     [DostepController::class, 'endPost'])->name('ds.end');

$r->dispatch();
