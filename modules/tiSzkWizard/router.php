<?php
/**
 * modules/tiSzkWizard/router.php — publiczny kreator umowy szkoleniowej SZK. Czysty adres z .htaccess: /umowa-szkoleniowa
 *
 *   GET  /umowa-szkoleniowa       — kreator krok po kroku (Ty → Kto płaci → Szkolenie → Podsumowanie);
 *   POST /umowa-szkoleniowa/pdf   — walidacja i PDF do pobrania (bez zapisu danych na serwerze).
 * Bez logowania; CSRF dla POST sprawdza Router (sesja anonimowa).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/SzkWizardController.php';

$r = new Router('/modules/tiSzkWizard/router.php', 'path', rtrim(APP_URL, '/'));
$r->get('/umowa-szkoleniowa',      [SzkWizardController::class, 'form'])->name('szkw.form');
$r->post('/umowa-szkoleniowa/pdf', [SzkWizardController::class, 'pdf'])->name('szkw.pdf');
$r->dispatch();
