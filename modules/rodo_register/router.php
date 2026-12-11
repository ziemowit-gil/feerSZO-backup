<?php
/**
 * modules/rodo_register/router.php — jedyne wejście modułu Obsługa RODO (rejestr czynności, podmioty, wnioski osób,
 * naruszenia, retencja). Adresy: /modules/rodo_register/router.php, …?_route=/wnioski, …?_route=/naruszenia itd.
 * Dostęp: administrator.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/RodoRegisterController.php';

$r = new Router('/modules/rodo_register/router.php');
$r->aliasMiddleware('rodo.access', function (): void {
    require_login();
    if (is_admin()) return;
    http_response_code(403);
    require_once dirname(__DIR__, 2) . '/includes/header.php';
    echo '<div class="alert alert-danger m-4">Obsługa RODO: dostęp ma administrator.</div>';
    require_once dirname(__DIR__, 2) . '/includes/footer.php';
    exit;
});

$C = RodoRegisterController::class;
$r->group(['rodo.access'], function (Router $r) use ($C) {
    $r->get('/',                      [$C, 'index'])->name('rodo.index');
    $r->get('/czynnosci',             [$C, 'activities'])->name('rodo.activities');
    $r->get('/czynnosci/eksport',     [$C, 'activitiesCsv'])->name('rodo.activities.csv');
    $r->get('/czynnosci/{id}',        [$C, 'activityShow'])->name('rodo.activity');
    $r->post('/czynnosci/{id}',       [$C, 'activitySave'])->name('rodo.activity.save');
    $r->get('/raporty',               [$C, 'reports'])->name('rodo.reports');
    $r->post('/raporty/paczka',       [$C, 'auditPackage'])->name('rodo.audit.package');
    $r->get('/raporty/kreator',       [$C, 'templateForm'])->name('rodo.template.form');
    $r->post('/raporty/kreator',      [$C, 'templateSave'])->name('rodo.template.save');
    $r->post('/raporty/wzory/{id}/usun', [$C, 'templateDelete'])->name('rodo.template.delete');
    $r->get('/raporty/{typ}/csv',     [$C, 'reportCsv'])->name('rodo.report.csv');
    $r->get('/raporty/{typ}/pdf',     [$C, 'reportPdf'])->name('rodo.report.pdf');
    $r->get('/raporty/{typ}/docx',    [$C, 'reportDocx'])->name('rodo.report.docx');
    $r->get('/raporty/{typ}',         [$C, 'report'])->name('rodo.report');
    $r->get('/dziennik',              [$C, 'auditLog'])->name('rodo.audit');
    $r->get('/polityka',              [$C, 'policies'])->name('rodo.policies');
    $r->post('/polityka/{id}',        [$C, 'policySave'])->name('rodo.policy.save');
    $r->get('/zgody',                 [$C, 'consents'])->name('rodo.consents');
    $r->get('/srodki',                [$C, 'toms'])->name('rodo.toms');
    $r->get('/srodki/{id}',           [$C, 'tomShow'])->name('rodo.tom');
    $r->post('/srodki/{id}',          [$C, 'tomSave'])->name('rodo.tom.save');
    $r->post('/srodki/{id}/usun',     [$C, 'tomDelete'])->name('rodo.tom.delete');
    $r->get('/podmioty',              [$C, 'processors'])->name('rodo.processors');
    $r->post('/podmioty/{id}',        [$C, 'processorSave'])->name('rodo.processor.save');
    $r->get('/wnioski',               [$C, 'requests'])->name('rodo.requests');
    $r->get('/wnioski/nowy',          [$C, 'requestNew'])->name('rodo.request.new');
    $r->post('/wnioski/nowy',         [$C, 'requestCreate'])->name('rodo.request.create');
    $r->get('/wnioski/{id}',          [$C, 'requestShow'])->name('rodo.request');
    $r->post('/wnioski/{id}',         [$C, 'requestUpdate'])->name('rodo.request.update');
    $r->get('/wnioski/{id}/eksport',  [$C, 'requestExport'])->name('rodo.request.export');
    $r->get('/wnioski/{id}/paczka',   [$C, 'requestPackage'])->name('rodo.request.package');
    $r->post('/wnioski/{id}/usun',    [$C, 'requestErase'])->name('rodo.request.erase');
    $r->get('/naruszenia',            [$C, 'breaches'])->name('rodo.breaches');
    $r->get('/naruszenia/{id}',       [$C, 'breachShow'])->name('rodo.breach');
    $r->post('/naruszenia/{id}',      [$C, 'breachSave'])->name('rodo.breach.save');
    $r->post('/naruszenia/{id}/dzialania', [$C, 'breachAction'])->name('rodo.breach.action');
    $r->get('/retencja',              [$C, 'retention'])->name('rodo.retention');
    $r->post('/retencja',             [$C, 'retentionSave'])->name('rodo.retention.save');
    $r->get('/dlp',                   [$C, 'dlp'])->name('rodo.dlp');
    $r->post('/dlp',                  [$C, 'dlpSave'])->name('rodo.dlp.save');
    $r->post('/retencja/auto',        [$C, 'retentionAuto'])->name('rodo.retention.auto');
    $r->post('/retencja/blokady',     [$C, 'holdAdd'])->name('rodo.hold.add');
    $r->post('/retencja/blokady/{id}/zdejmij', [$C, 'holdRelease'])->name('rodo.hold.release');
    $r->post('/retencja/{id}',        [$C, 'retentionRule'])->name('rodo.retention.rule');
    $r->post('/retencja/{id}/wykonaj', [$C, 'retentionRun'])->name('rodo.retention.run');
});

$r->dispatch();
