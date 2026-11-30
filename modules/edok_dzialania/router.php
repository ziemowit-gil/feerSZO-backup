<?php
/**
 * modules/edok_dzialania/router.php — słownik działań EODoK (kategorie, subkategorie i zadania publiczne jak w UEPIK NGO).
 * GET / — lista; POST ?_route=/save | /merge | /spoza. Podgląd: każdy z dostępem do EODoK; zmiany: administrator albo rola „dekretacja”.
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__) . '/router/lib/Router.php';
require_once dirname(__DIR__, 2) . '/includes/edok.php';
require_once __DIR__ . '/logic/edokDzialania.php';

$r = new Router('/modules/edok_dzialania/router.php', 'query');
$r->aliasMiddleware('edok', function () { edok_require_access(); edok_migrate(); edokDzMigrate(); });

$canEdit = fn() => is_admin() || edok_has_role('dekretacja');
$back = fn() => Router::redirect(rtrim(APP_URL, '/') . '/modules/edok_dzialania/router.php');
$deny = function () use ($back) { flash_set('danger', 'Słownik działań zmienia administrator albo osoba z rolą „Dekretacja”.'); return $back(); };

$r->group(['auth', 'edok'], function (Router $r) use ($canEdit, $back, $deny) {
    $r->get('/', function () use ($canEdit) {
        $all = edokDzAll(true);
        $spoza = edokDzSpoza();
        $usage = [];
        foreach (db_all("SELECT COALESCE(rodzaj_dzialalnosci,'') r, LOWER(TRIM(projekt)) p, COUNT(*) n FROM edok_documents WHERE TRIM(projekt) <> '' AND status NOT IN ('odrzucony','wycofany') GROUP BY 1, 2") as $u) $usage[$u['r'] . '|' . $u['p']] = (int)$u['n'];
        $can = $canEdit();
        $PAGE_TITLE = 'Słownik działań — EODoK';
        ob_start();
        require dirname(__DIR__, 2) . '/includes/header.php';
        include __DIR__ . '/view/index.php';
        require dirname(__DIR__, 2) . '/includes/footer.php';
        return (string)ob_get_clean();
    })->name('edokDz.index');

    $r->post('/save', function () use ($canEdit, $back, $deny) {
        if (!$canEdit()) return $deny();
        [$id, $err] = edokDzSave((int)($_POST['id'] ?? 0), $_POST);
        flash_set($err ? 'danger' : 'success', $err ?? 'Zapisano działanie.');
        return $back();
    })->name('edokDz.save');

    $r->post('/merge', function () use ($canEdit, $back, $deny) {
        if (!$canEdit()) return $deny();
        [$n, $err] = edokDzMerge((int)($_POST['from'] ?? 0), (int)($_POST['to'] ?? 0));
        flash_set($err ? 'danger' : 'success', $err ?? 'Scalono działania. Przepięte dokumenty: ' . $n . '.');
        return $back();
    })->name('edokDz.merge');

    $r->post('/spoza', function () use ($canEdit, $back, $deny) {
        if (!$canEdit()) return $deny();
        [$n, $err] = edokDzResolveSpoza((string)($_POST['nazwa'] ?? ''), (string)($_POST['rodzaj'] ?? ''), (int)($_POST['to'] ?? 0));
        flash_set($err ? 'danger' : 'success', $err ?? ((int)($_POST['to'] ?? 0) ? 'Przypięto dokumenty: ' . $n . '.' : 'Dopisano do słownika.'));
        return $back();
    })->name('edokDz.spoza');
});

$r->dispatch();
