<?php
/**
 * modules/edok_views/router.php — zapis, usuwanie i ustawianie domyślnego widoku listy EODoK.
 * Adresy (tryb query): ?_route=/save | /delete | /default. Tylko POST z CSRF; powrót na listę.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once dirname(__DIR__, 2) . '/includes/edok.php';
require_once __DIR__ . '/logic/edokViews.php';

$r = new Router('/modules/edok_views/router.php', 'query');

$r->aliasMiddleware('edok', function () {
    edok_require_access();
    edokViewsMigrate();
});

$uid = fn() => (int)(current_user()['id'] ?? 0);
$list = fn(string $q = '') => Router::redirect(rtrim(APP_URL, '/') . '/edok/index.php' . ($q !== '' ? '?' . $q : ''));

$r->group(['auth', 'edok'], function (Router $r) use ($uid, $list) {
    $r->post('/save', function () use ($uid, $list) {
        $hidden = array_keys(array_diff_key(EDOK_VIEW_COLS, array_flip((array)($_POST['cols'] ?? []))));
        [$id, $err] = edokViewSave($uid(), (int)($_POST['overwrite'] ?? 0) > 0 ? (int)$_POST['id'] : 0, (string)($_POST['name'] ?? ''),
            (string)($_POST['query'] ?? ''), $hidden, !empty($_POST['shared']), !empty($_POST['is_default']));
        if ($err) { flash_set('danger', $err); return $list(edokViewCleanQuery((string)($_POST['query'] ?? ''))); }
        flash_set('success', 'Zapisano widok „' . trim((string)$_POST['name']) . '”.');
        $v = edokViewGet($id, $uid());
        return Router::redirect(edokViewUrl($v));
    })->name('edokViews.save');

    $r->post('/cols', function () use ($uid) {
        header('Content-Type: application/json; charset=utf-8');
        $hidden = array_keys(array_diff_key(EDOK_VIEW_COLS, array_flip((array)($_POST['cols'] ?? []))));
        $err = edokViewSaveCols($uid(), (int)($_POST['view'] ?? 0), $hidden);
        echo json_encode(['ok' => $err === null, 'msg' => $err], JSON_UNESCAPED_UNICODE);
        return null;
    })->name('edokViews.cols');

    $r->post('/delete', function () use ($uid, $list) {
        $err = edokViewDelete($uid(), (int)($_POST['id'] ?? 0));
        flash_set($err ? 'danger' : 'success', $err ?? 'Usunięto widok.');
        return $list('v=0');
    })->name('edokViews.delete');

    $r->post('/default', function () use ($uid, $list) {
        $id = (int)($_POST['id'] ?? 0);
        $err = edokViewSetDefault($uid(), $id);
        flash_set($err ? 'danger' : 'success', $err ?? ($id ? 'Ten widok otwiera się teraz domyślnie.' : 'Lista otwiera się bez domyślnego widoku.'));
        $v = $id ? edokViewGet($id, $uid()) : null;
        return $v ? Router::redirect(edokViewUrl($v)) : $list('v=0');
    })->name('edokViews.default');
});

$r->dispatch();
