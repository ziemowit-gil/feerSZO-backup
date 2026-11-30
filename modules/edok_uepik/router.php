<?php
/**
 * modules/edok_uepik/router.php — „Kontrola miesiąca: UEPIK i wyciągi”.
 * GET / ?ym= — analiza (blokady i uwagi), lista do wpisania w UEPIK, import wydruku z UEPIK.
 * POST ?_route=/mark (zaznaczone: wpisane do UEPIK / cofnij), /import (PDF z UEPIK → Claude → podgląd), /import-confirm (oznacz dopasowane).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once __DIR__ . '/logic/edokUepik.php';

$r = new Router('/modules/edok_uepik/router.php', 'query');
$r->aliasMiddleware('edok', function () { edok_require_access(); edok_migrate(); edokUepikMigrate(); });

$self = rtrim(APP_URL, '/') . '/modules/edok_uepik/router.php';
$canMark = fn() => is_admin() || edok_has_role('upload') || edok_has_role('dekretacja') || edok_has_role('zatwierdza');
$ymOk = fn($v) => preg_match('/^\d{4}-\d{2}$/', (string)$v) ? (string)$v : date('Y-m', strtotime('first day of last month'));

$r->group(['auth', 'edok'], function (Router $r) use ($self, $canMark, $ymOk) {
    $r->get('/', function () use ($self, $canMark, $ymOk) {
        auth_start();
        $ym = $ymOk($_GET['ym'] ?? '');
        $analiza = edokUepikAnaliza($ym);
        $pending = edokUepikPending($ym);
        $podglad = !empty($_GET['podglad']) ? ($_SESSION['edok_uepik_import'] ?? null) : null;
        $closed = null;
        try { require_once dirname(__DIR__) . '/edok_import/logic/edokMonth.php'; $closed = edokMonthClosed($ym); } catch (\Throwable $e) {}
        $can = $canMark();
        $PAGE_TITLE = 'Kontrola miesiąca: UEPIK i wyciągi — EODoK';
        ob_start();
        require dirname(__DIR__, 2) . '/includes/header.php';
        include __DIR__ . '/view/index.php';
        require dirname(__DIR__, 2) . '/includes/footer.php';
        return (string)ob_get_clean();
    })->name('edokUepik.index');

    $r->post('/mark', function () use ($self, $canMark, $ymOk) {
        if (!$canMark()) { flash_set('danger', 'Brak uprawnień.'); return Router::redirect($self); }
        $on = ($_POST['on'] ?? '1') === '1';
        $n = edokUepikMark((array)($_POST['ids'] ?? []), $on);
        flash_set('success', ($on ? 'Oznaczono jako wpisane do UEPIK: ' : 'Cofnięto oznaczenie: ') . $n . '.');
        $back = (string)($_POST['back'] ?? '');
        if ($back !== '' && str_starts_with($back, '/') && !str_starts_with($back, '//')) return Router::redirect($back);
        return Router::redirect($self . '?ym=' . $ymOk($_POST['ym'] ?? ''));
    })->name('edokUepik.mark');

    $r->post('/import', function () use ($self, $canMark, $ymOk) {
        $ym = $ymOk($_POST['ym'] ?? '');
        if (!$canMark()) { flash_set('danger', 'Brak uprawnień.'); return Router::redirect($self . '?ym=' . $ym); }
        @set_time_limit(300);
        $f = $_FILES['wydruk'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) { flash_set('warning', 'Wybierz plik z wydrukiem z UEPIK.'); return Router::redirect($self . '?ym=' . $ym); }
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        $tmp = sys_get_temp_dir() . '/uepik_' . bin2hex(random_bytes(6)) . '.' . preg_replace('/[^a-z]/', '', $ext);
        move_uploaded_file($f['tmp_name'], $tmp);
        $res = edokUepikOcr($tmp);
        @unlink($tmp);
        if (!$res['ok']) { flash_set('danger', 'Nie odczytano wydruku: ' . $res['error']); return Router::redirect($self . '?ym=' . $ym); }
        auth_start();
        $_SESSION['edok_uepik_import'] = ['plik' => (string)$f['name'], 'at' => date('Y-m-d H:i'), 'm' => edokUepikMatch($res['rows']), 'n' => count($res['rows'])];
        return Router::redirect($self . '?ym=' . $ym . '&podglad=1#podglad');
    })->name('edokUepik.import');

    $r->post('/import-confirm', function () use ($self, $canMark, $ymOk) {
        $ym = $ymOk($_POST['ym'] ?? '');
        if (!$canMark()) { flash_set('danger', 'Brak uprawnień.'); return Router::redirect($self . '?ym=' . $ym); }
        $n = edokUepikMark((array)($_POST['ids'] ?? []), true);
        auth_start(); unset($_SESSION['edok_uepik_import']);
        flash_set('success', 'Na podstawie wydruku z UEPIK oznaczono jako wpisane: ' . $n . ' dok.');
        return Router::redirect($self . '?ym=' . $ym);
    })->name('edokUepik.importConfirm');
});

$r->dispatch();
