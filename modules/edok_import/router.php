<?php
/**
 * modules/edok_import/router.php — import faktur do EODoK z kontrolą duplikatów i opisem po kolei.
 *
 * Adresy: …/router.php?_route=/ (poczekalnia), /ksef (POST: pobierz z KSeF), /pdf (POST AJAX: jeden plik + OCR),
 * /commit (POST: importuj zaznaczone), /discard (POST: usuń z poczekalni), /dups (GET: duplikaty już w EODoK),
 * /seq/start (POST: opis po kolei dla wskazanych dokumentów), /seq/end (POST),
 * /miesiac (Rozlicz miesiąc: /miesiac/ksef, /commit, /wyciag, /match, /assign, /ignore — POST),
 * /docs (GET JSON: wyszukiwarka dokumentów do powiązania z operacją z wyciągu; wystarczy dostęp do EODoK).
 * Wymaga roli EODoK „upload” (jak synchronizacja KSeF i kolejka do opisu).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/EdokImportController.php';

$r = new Router('/modules/edok_import/router.php', 'query');

$r->aliasMiddleware('edokUpload', function () {
    edok_require_role('upload');
    edokImportMigrate();
});

$r->group(['auth', 'edokUpload'], function (Router $r) {
    $r->get('/', [EdokImportController::class, 'index'])->name('edokImport.index');
    $r->get('/dups', [EdokImportController::class, 'dups'])->name('edokImport.dups');
    $r->post('/ksef', [EdokImportController::class, 'ksef'])->name('edokImport.ksef');
    $r->post('/pdf', [EdokImportController::class, 'pdf'])->name('edokImport.pdf');
    $r->post('/ocr', [EdokImportController::class, 'ocr'])->name('edokImport.ocr');
    $r->post('/commit', [EdokImportController::class, 'commit'])->name('edokImport.commit');
    $r->post('/discard', [EdokImportController::class, 'discard'])->name('edokImport.discard');
    $r->post('/discard-repeated', [EdokImportController::class, 'discardRepeated'])->name('edokImport.discardRepeated');
    $r->post('/seq/start', [EdokImportController::class, 'seqStart'])->name('edokImport.seqStart');
    // Rozlicz miesiąc: zbieranie dokumentów, wyciągi, dopasowanie
    $r->get('/miesiac', [EdokImportController::class, 'month'])->name('edokMonth.index');
    $r->post('/miesiac/ksef', [EdokImportController::class, 'monthKsef'])->name('edokMonth.ksef');
    $r->post('/miesiac/plik', [EdokImportController::class, 'monthFile'])->name('edokMonth.file');
    $r->post('/miesiac/commit', [EdokImportController::class, 'monthCommit'])->name('edokMonth.commit');
    $r->post('/miesiac/wyciag', [EdokImportController::class, 'monthStatements'])->name('edokMonth.statements');
    $r->post('/miesiac/match', [EdokImportController::class, 'monthMatch'])->name('edokMonth.match');
    $r->post('/miesiac/assign', [EdokImportController::class, 'monthAssign'])->name('edokMonth.assign');
    $r->post('/miesiac/ignore', [EdokImportController::class, 'monthIgnore'])->name('edokMonth.ignore');
    $r->post('/miesiac/zamknij', [EdokImportController::class, 'monthClose'])->name('edokMonth.close');
    $r->post('/miesiac/dekretacja', [EdokImportController::class, 'monthDekretacja'])->name('edokMonth.dekretacja');
    $r->post('/miesiac/zatwierdz', [EdokImportController::class, 'monthApprove'])->name('edokMonth.approve');
    $r->post('/miesiac/otworz', [EdokImportController::class, 'monthReopen'])->name('edokMonth.reopen');
    $r->get('/miesiac/pdf', [EdokImportController::class, 'monthPdf'])->name('edokMonth.pdf');
    $r->post('/miesiac/wyslij', [EdokImportController::class, 'monthSend'])->name('edokMonth.send');
    $r->post('/miesiac/ustawienia', [EdokImportController::class, 'monthSettings'])->name('edokMonth.settings');
});
// Wyszukiwarka dokumentów do powiązania z operacją z wyciągu (podgląd importu, strona wyciągów) — JSON.
$r->aliasMiddleware('edokAccess', function () { edok_require_access(); edok_migrate(); });
$r->group(['auth', 'edokAccess'], function (Router $r) {
    $r->get('/docs', function () {
        require_once dirname(__DIR__, 2) . '/includes/edok_bank.php';
        return ['ok' => true, 'items' => edok_bank_doc_search((string)($_GET['q'] ?? ''), (string)($_GET['kierunek'] ?? ''))];
    })->name('edokImport.docs');
});
// Zakończenie serii — każdy, kto ją prowadzi (pasek na karcie dokumentu).
$r->group(['auth'], function (Router $r) {
    $r->post('/seq/end', [EdokImportController::class, 'seqEnd'])->name('edokImport.seqEnd');
});

$r->dispatch();
