<?php
/**
 * modules/contractWizard/router.php — uniwersalny kreator umów z dowolnego wzoru generatora dokumentów. Czyste adresy: /kreator-umow/…
 *
 *   /kreator-umow                 — wybór wzoru (wzory z /generator/templates.php, każdy z własnymi polami);
 *   /kreator-umow/{wzór}          — kreator krok po kroku: grupy pól wzoru → podpisujący → podsumowanie z podglądem (?doc= — kontynuacja szkicu);
 *   /kreator-umow/{wzór}/podglad  — POST: podgląd treści (JSON) z bieżących wartości;
 *   POST /kreator-umow/{wzór}     — zapis dokumentu w generatorze i (opcjonalnie) wysyłka do podpisu w formie dokumentowej (modules/eSign).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/ContractWizardController.php';

$r = new Router('/modules/contractWizard/router.php', 'path', rtrim(APP_URL, '/'));

$r->group(['auth', 'role:admin,editor'], function (Router $r) {
    $r->get('/kreator-umow',                 [ContractWizardController::class, 'index'])->name('cw.index');
    $r->get('/kreator-umow/{tpl}',           [ContractWizardController::class, 'form'])->name('cw.form');
    $r->post('/kreator-umow/{tpl}/podglad',  [ContractWizardController::class, 'preview'])->name('cw.preview');
    $r->post('/kreator-umow/{tpl}',          [ContractWizardController::class, 'save'])->name('cw.save');
});

$r->dispatch();
