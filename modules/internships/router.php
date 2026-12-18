<?php
/**
 * modules/internships/router.php — panel SZO „Praktyki i Staże” (widoki METRO). Adresy: …/router.php?_route=/, /nowa, /{id}, /{id}/edycja …
 * REST API dla panelu praktyki.feer.org.pl: modules/internships/api.php (wejście api/v1/internships.php).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/permissions.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once dirname(__DIR__) . '/panel_metro/lib/panelMetro.php';
require_once __DIR__ . '/logic/InternshipsController.php';

$r = new Router('/modules/internships/router.php');
$r->aliasMiddleware('praktyki.staff', function (): void {
    require_login();
    internshipsMigrate();
    if (is_admin() || can_read('internships')) return;
    if (db_one("SELECT 1 AS x FROM internships WHERE supervisor_id = ? LIMIT 1", [(int)(current_user()['id'] ?? 0)])) return;   // opiekun praktyki
    http_response_code(403);
    require_once dirname(__DIR__, 2) . '/includes/header.php';
    echo '<div class="container-xl py-4"><div class="alert alert-danger" role="alert">Praktyki i staże: brak uprawnień. Poproś administratora o dostęp do modułu.</div></div>';
    require_once dirname(__DIR__, 2) . '/includes/footer.php';
    exit;
});

$C = InternshipsController::class;
$r->group(['praktyki.staff'], function (Router $r) use ($C) {
    $r->get('/',                                [$C, 'index'])->name('praktyki.index');
    $r->get('/nowa',                            [$C, 'form'])->name('praktyki.create');
    $r->post('/nowa',                           [$C, 'save'])->name('praktyki.store');
    $r->get('/{id}',                            [$C, 'show'])->name('praktyki.show');
    $r->get('/{id}/edycja',                     [$C, 'form'])->name('praktyki.edit');
    $r->post('/{id}/edycja',                    [$C, 'save'])->name('praktyki.update');
    $r->post('/{id}/status',                    [$C, 'status'])->name('praktyki.status');
    $r->post('/{id}/dziennik',                  [$C, 'logAdd'])->name('praktyki.log.add');
    $r->post('/{id}/dziennik/{logId}',          [$C, 'logReview'])->name('praktyki.log.review');
    $r->post('/{id}/dokumenty',                 [$C, 'docGenerate'])->name('praktyki.doc.generate');
    $r->post('/{id}/dokumenty/{docId}',         [$C, 'docUpdate'])->name('praktyki.doc.update');
    $r->get('/{id}/dokumenty/{docId}/pobierz',  [$C, 'docDownload'])->name('praktyki.doc.download');
    $r->post('/{id}/dokumenty/{docId}/skan',    [$C, 'docScan'])->name('praktyki.doc.scan');
    $r->get('/{id}/dokumenty/{docId}/skan',     [$C, 'docScanDownload'])->name('praktyki.doc.scan.download');
    $r->post('/{id}/dokumenty/{docId}/oryginal', [$C, 'docOriginal'])->name('praktyki.doc.original');
    $r->post('/{id}/ezd',                       [$C, 'ezdCase'])->name('praktyki.ezd');
    $r->post('/{id}/dostep',                    [$C, 'token'])->name('praktyki.token');
    $r->post('/{id}/dostep/cofnij',             [$C, 'tokenRevoke'])->name('praktyki.token.revoke');
    $r->post('/{id}/zadania',                   [$C, 'task'])->name('praktyki.task');
});

$r->dispatch();
