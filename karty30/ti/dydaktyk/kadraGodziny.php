<?php
/**
 * karty30/ti/dydaktyk/kadraGodziny.php — Liczba dostępnych godzin konsultantów i szkoleniowców (kierownik, planista).
 *
 * Pula godzin per osoba zapisana per miesiąc (k30_sc_month_hours); widok i wpisywanie w podziale
 * na miesiące / kwartały / półrocza / rok (GET g=m|q|h|y, y=rok, domyślnie 2027). Wartość okresu
 * rozkłada się równo na jego miesiące. Do tego: akcje masowe (ta sama pula zaznaczonym, kopiowanie
 * z poprzedniego roku, wyczyszczenie), linki bez logowania (utwórz / nowy adres / wyłącz / wyślij
 * e-mailem lub SMS-em), PDF/Word/CSV. Planista ostrzega przy lekcji ponad pulę miesiąca (sc_validate).
 * Dalej: prośby osób o zmianę puli (akceptuj / odrzuć), wykres planu i wykonania (c=osoba), pula wg rodzajów zajęć (t=osoba),
 * ustawienia przypomnień o kończącej się puli (cron/ti_hours_alerts.php). Logika: modules/ti_scheduler/logic/hoursPlanning.php.
 */
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/schedulerReports.php';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/hoursLinkNotify.php';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/hoursPlanning.php';

$me = dyd_require();
if (!dyd_is_staff()) { header('Location: index.php'); exit; }
ti_sched_migrate();
$uid  = (int)$me['user_id'];
$year = (int)($_GET['y'] ?? $_POST['year'] ?? max(2027, (int)date('Y')));
if ($year < 2020 || $year > 2100) $year = max(2027, (int)date('Y'));
$g    = sc_gran((string)($_GET['g'] ?? $_POST['g'] ?? 'q'));
$fq   = trim((string)($_GET['f'] ?? ''));
$only = (string)($_GET['only'] ?? '');
$periods = sc_gran_periods($g);
$cIid = (int)($_GET['c'] ?? 0); $tIid = (int)($_GET['t'] ?? $_POST['t'] ?? 0);
$self = fn(array $x = []) => 'kadraGodziny.php?' . http_build_query(array_merge(['y' => $year, 'g' => $g, 'f' => $fq ?: null, 'only' => $only ?: null, 'c' => $cIid ?: null, 't' => $tIid ?: null], $x));
$to_min = fn($h) => max(0, (int)round((float)str_replace(',', '.', (string)$h) * 60));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op  = (string)($_POST['_op'] ?? '');
    $iid = (int)($_POST['instructor_id'] ?? 0);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    if ($op === 'save' && $iid) {
        foreach ($periods as $k => $per) {
            $raw = trim((string)($_POST['p'][$k] ?? ''));
            $old = trim((string)($_POST['o'][$k] ?? ''));
            if ($raw === $old) continue;   // bez zmian — nie rozkładamy na nowo ręcznie ustawionych miesięcy
            sc_month_hours_save($iid, $year, $per['months'], $raw === '' ? null : $to_min($raw), $uid);
        }
        pl_audit('sc_month_hours', $iid, 'save', [], ['year' => $year, 'g' => $g, 'p' => $_POST['p'] ?? []], $uid);
        flash_set('success', 'Zapisano liczbę dostępnych godzin na ' . $year . ' r.');
    } elseif ($op === 'bulk') {
        $act = (string)($_POST['bulk_action'] ?? '');
        if (!$ids) flash_set('warning', 'Nie zaznaczono żadnej osoby.');
        elseif ($act === 'set') {
            $raw = trim((string)($_POST['bulk_value'] ?? ''));
            $sel = array_map('intval', (array)($_POST['bulk_periods'] ?? []));
            if ($raw === '' || !$sel) flash_set('warning', 'Podaj liczbę godzin i wybierz okresy.');
            else {
                foreach ($ids as $i) foreach ($sel as $k) if (isset($periods[$k])) sc_month_hours_save($i, $year, $periods[$k]['months'], $to_min($raw), $uid);
                flash_set('success', 'Ustawiono ' . h($raw) . ' h na okres dla ' . count($ids) . ' os.');
            }
        } elseif ($act === 'copy') {
            $from = (int)($_POST['from_year'] ?? $year - 1); $n = 0;
            foreach ($ids as $i) foreach (db_all("SELECT month, avail_min FROM k30_sc_month_hours WHERE instructor_id=? AND year=?", [$i, $from]) as $r) {
                sc_month_hours_save($i, $year, [(int)$r['month']], (int)$r['avail_min'], $uid); $n++;
            }
            flash_set($n ? 'success' : 'warning', $n ? 'Skopiowano pulę z ' . $from . ' r. (' . $n . ' mies.).' : 'Zaznaczone osoby nie mają puli w ' . $from . ' r.');
        } elseif ($act === 'clear') {
            foreach ($ids as $i) db_exec("DELETE FROM k30_sc_month_hours WHERE instructor_id=? AND year=?", [$i, $year]);
            flash_set('success', 'Wyczyszczono pulę na ' . $year . ' r. dla ' . count($ids) . ' os.');
        } elseif ($act === 'email' || $act === 'sms') {
            $ok = 0; $err = [];
            foreach ($ids as $i) { $r = sc_hours_link_send($i, $act, $year, trim((string)($_POST['note'] ?? '')), $uid); $r['ok'] ? $ok++ : $err[] = (string)(db_one("SELECT name FROM users WHERE id=?", [$i])['name'] ?? $i) . ': ' . $r['msg']; }
            flash_set($err ? 'warning' : 'success', 'Wysłano: ' . $ok . '.' . ($err ? ' Nie wysłano: ' . implode(' · ', $err) : ''));
        }
        if ($act !== '') pl_audit('sc_month_hours', 0, 'bulk_' . $act, [], ['ids' => $ids, 'year' => $year], $uid);
    } elseif (($op === 'hlink_new' || $op === 'hlink_off') && $iid) {
        if ($op === 'hlink_new') { sc_hours_link_issue($iid, $uid); flash_set('success', 'Utworzono link do godzin.'); }
        else { db_exec("UPDATE k30_sc_hours_links SET enabled=0 WHERE instructor_id=?", [$iid]); flash_set('success', 'Wyłączono link do godzin.'); }
        pl_audit('sc_hours_link', $iid, $op, [], [], $uid);
    } elseif ($op === 'hreq_decide') {
        $ok = sc_hreq_decide((int)($_POST['id'] ?? 0), ($_POST['decision'] ?? '') === 'approve', (string)($_POST['note'] ?? ''), $uid);
        flash_set($ok ? 'success' : 'warning', $ok ? (($_POST['decision'] ?? '') === 'approve' ? 'Zaakceptowano prośbę i zapisano pulę.' : 'Odrzucono prośbę.') . ' Osoba dostanie e-mail.' : 'Prośba była już rozpatrzona.');
        header('Location: ' . $self() . '#prosby'); exit;
    } elseif ($op === 'types' && $tIid) {
        foreach ((array)($_POST['tp'] ?? []) as $tid => $raw) {
            $raw = trim((string)$raw); $old = trim((string)($_POST['to'][$tid] ?? ''));
            if ($raw !== $old) sc_type_hours_save($tIid, $year, (int)$tid, $raw === '' ? null : $to_min($raw), $uid);
        }
        pl_audit('sc_type_hours', $tIid, 'save', [], ['year' => $year, 'tp' => $_POST['tp'] ?? []], $uid);
        flash_set('success', 'Zapisano pulę wg rodzajów zajęć.');
        header('Location: ' . $self() . '#rodzaje'); exit;
    } elseif ($op === 'alerts') {
        sc_hours_alert_save($_POST, $uid);
        flash_set('success', 'Zapisano ustawienia przypomnień.');
        header('Location: ' . $self() . '#przypomnienia'); exit;
    } elseif (($op === 'send_email' || $op === 'send_sms') && $iid) {
        $r = sc_hours_link_send($iid, $op === 'send_email' ? 'email' : 'sms', $year, trim((string)($_POST['note'] ?? '')), $uid);
        flash_set($r['ok'] ? 'success' : 'danger', $r['msg']);
    }
    header('Location: ' . $self() . '#p' . $iid); exit;
}

$people = db_all(
    "SELECT u.id, u.name, u.email, u.phone_number FROM users u
      WHERE COALESCE(u.k30_consultant,0)=1
         OR u.id IN (SELECT instructor_id FROM k30_ti_courses WHERE instructor_id IS NOT NULL)
         OR u.id IN (SELECT user_id FROM k30_ti_panel_roles)
         OR u.id IN (SELECT instructor_id FROM k30_sc_month_hours)
      ORDER BY u.name");
$data = []; foreach (sc_report_period_free($year, $g) as $r) $data[$r['instructor_id']] = $r;
$hlinks = []; foreach (db_all("SELECT * FROM k30_sc_hours_links") as $l) $hlinks[(int)$l['instructor_id']] = $l;
if ($fq !== '') $people = array_values(array_filter($people, fn($p) => mb_stripos((string)$p['name'], $fq) !== false));
if ($only === 'pula')  $people = array_values(array_filter($people, fn($p) => !empty($data[(int)$p['id']]['has_avail'])));
if ($only === 'brak')  $people = array_values(array_filter($people, fn($p) => empty($data[(int)$p['id']]['has_avail'])));
if ($only === 'ponad') $people = array_values(array_filter($people, function ($p) use ($data) { foreach ($data[(int)$p['id']]['p'] ?? [] as $x) if ($x['has'] && $x['free'] < 0) return true; return false; }));

$tot = ['avail' => 0, 'planned' => 0, 'free' => 0, 'over' => 0, 'none' => 0];
foreach ($people as $p) {
    $r = $data[(int)$p['id']] ?? null;
    if (!$r || !$r['has_avail']) { $tot['none']++; if ($r) $tot['planned'] += $r['planned']; continue; }
    $tot['avail'] += $r['avail']; $tot['planned'] += $r['planned']; $tot['free'] += $r['free'];
    foreach ($r['p'] as $x) if ($x['has'] && $x['free'] < 0) { $tot['over']++; break; }
}
$pending = sc_hreq_list('pending');
$alertS = sc_hours_alert_settings();
$alertPlan = sc_hours_alert_plan();
$hf  = fn(int $m) => rtrim(rtrim(number_format($m / 60, 2, '.', ''), '0'), '.');
$fmt = 'sc_hours_fmt';
require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/ui/hoursTable.php';
$exp = fn(string $k, string $fmtx) => 'raportyPlanistyExport.php?' . http_build_query(['r' => $k, 'ym' => $year . '-01', 'g' => $g, 'fmt' => $fmtx]);

$KP_TITLE  = 'Liczba dostępnych godzin — Panel dydaktyka';
$KP_TOPBAR = ['brand' => 'Panel dydaktyka', 'icon' => 'easel2', 'user' => (string)($me['name'] ?? ''), 'logout' => 'logout.php'];
$KP_BODY_CLASS = 'dyd-usos ti-skin';
include dirname(__DIR__) . '/kursant/_layout_head.php';
$_skin_css = __DIR__ . '/../assets/ti_skin.css';
?>
<link rel="stylesheet" href="../assets/ti_skin.css?v=<?= is_file($_skin_css) ? (int)filemtime($_skin_css) : 1 ?>">
<style>
  .kg-in { width: 5.2rem; } .kg-in-m { width: 4.2rem; }
  .kg-kpi { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: .6rem; margin: 0 0 1rem; padding: 0; list-style: none; }
  .kg-kpi li { border: 1px solid #adb5bd; border-left: 6px solid #1E6DFF; border-radius: 4px; background: #fff; padding: .5rem .75rem; }
  .kg-kpi .n { display: block; font-size: 1.4rem; font-weight: 800; line-height: 1.1; } .kg-kpi .l { font-size: .8rem; }
  .kg-kpi li.warn { border-left-color: #b02a37; }
  .kg-table th.sticky, .kg-table td.sticky { position: sticky; left: 0; background: #fff; z-index: 1; }
</style>
<?php $PL_CUR = 'kadraGodziny.php'; $PL_LABEL = 'Liczba dostępnych godzin'; include __DIR__ . '/_planista_bar.php'; ?>
<main id="main" class="dyd-wrap">
<?= flash_html() ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
  <h1 class="h4 mb-0"><i class="bi bi-hourglass-split me-2 text-primary" aria-hidden="true"></i>Liczba dostępnych godzin — <?= $year ?></h1>
  <span class="btn-group btn-group-sm">
    <a class="btn btn-outline-secondary" href="<?= h($self(['y' => $year - 1])) ?>" aria-label="Rok <?= $year - 1 ?>"><i class="bi bi-chevron-left"></i></a>
    <span class="btn btn-outline-secondary disabled text-body fw-semibold"><?= $year ?></span>
    <a class="btn btn-outline-secondary" href="<?= h($self(['y' => $year + 1])) ?>" aria-label="Rok <?= $year + 1 ?>"><i class="bi bi-chevron-right"></i></a>
  </span>
  <?= sc_gran_switch_html(fn($k) => $self(['g' => $k]), $g) ?>
  <span class="ms-auto small">Lista:</span>
  <span class="btn-group btn-group-sm"><a class="btn btn-outline-secondary" href="<?= h($exp('free', 'pdf')) ?>" target="_blank" rel="noopener">PDF</a><a class="btn btn-outline-secondary" href="<?= h($exp('free', 'docx')) ?>">Word</a><a class="btn btn-outline-secondary" href="<?= h($exp('free', 'csv')) ?>">CSV</a></span>
  <span class="small">Podsumowanie osób:</span>
  <span class="btn-group btn-group-sm"><a class="btn btn-outline-secondary" href="<?= h($exp('freesum', 'pdf')) ?>" target="_blank" rel="noopener">PDF</a><a class="btn btn-outline-secondary" href="<?= h($exp('freesum', 'docx')) ?>">Word</a><a class="btn btn-outline-secondary" href="<?= h($exp('freesum', 'csv')) ?>">CSV</a></span>
</div>
<p class="text-body-secondary small">Wpisz, ile godzin osoba ma do dyspozycji w okresie. Wartość okresu dzieli się równo na jego miesiące, więc możesz planować na rok, a potem poprawić pojedyncze miesiące.
  Zaplanowane = lekcje zaplanowane i odbyte oraz konsultacje. Planista ostrzega, gdy nowa lekcja wychodzi ponad pulę miesiąca.</p>

<ul class="kg-kpi" aria-label="Podsumowanie">
  <li><span class="n"><?= h($fmt($tot['avail'])) ?> h</span><span class="l">Pula razem</span></li>
  <li><span class="n"><?= h($fmt($tot['planned'])) ?> h</span><span class="l">Zaplanowane razem</span></li>
  <li><span class="n"><?= h($fmt($tot['free'])) ?> h</span><span class="l">Wolne razem (osoby z pulą)</span></li>
  <li class="<?= $tot['over'] ? 'warn' : '' ?>"><span class="n"><?= (int)$tot['over'] ?></span><span class="l">Osoby ponad pulę w jakimś okresie</span></li>
  <li><span class="n"><?= (int)$tot['none'] ?></span><span class="l">Osoby bez puli</span></li>
</ul>

<form method="get" class="row g-2 align-items-end mb-2" role="search" aria-label="Filtr osób">
  <input type="hidden" name="y" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
  <div class="col-sm-4 col-lg-3"><label class="form-label small mb-0" for="kg-f">Osoba</label><input class="form-control form-control-sm" id="kg-f" name="f" value="<?= h($fq) ?>"></div>
  <div class="col-sm-4 col-lg-3"><label class="form-label small mb-0" for="kg-o">Pokaż</label>
    <select class="form-select form-select-sm" id="kg-o" name="only"><?php foreach (['' => 'Wszystkie osoby', 'pula' => 'Z pulą', 'brak' => 'Bez puli', 'ponad' => 'Ponad pulę'] as $k => $l): ?><option value="<?= h($k) ?>" <?= $k === $only ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><button class="btn btn-sm btn-outline-primary">Filtruj</button></div>
</form>

<form method="post" id="kg-bulk" class="card border-0 shadow-sm mb-3" action="<?= h($self()) ?>"><?= csrf_field() ?>
  <input type="hidden" name="_op" value="bulk"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
  <div class="card-body row g-2 align-items-end">
    <div class="col-12 small fw-semibold" id="kg-bulk-n" aria-live="polite">Zaznaczone: 0</div>
    <div class="col-sm-3 col-lg-2"><label class="form-label small mb-0" for="kg-ba">Akcja dla zaznaczonych</label>
      <select class="form-select form-select-sm" id="kg-ba" name="bulk_action">
        <option value="set">Ustaw tę samą pulę</option><option value="copy">Kopiuj pulę z innego roku</option>
        <option value="email">Wyślij link e-mailem</option><option value="sms">Wyślij link SMS-em</option><option value="clear">Wyczyść pulę roku</option>
      </select></div>
    <div class="col-sm-2 col-lg-1" data-for="set"><label class="form-label small mb-0" for="kg-bv">Godzin na okres</label><input class="form-control form-control-sm" id="kg-bv" name="bulk_value" inputmode="decimal"></div>
    <fieldset class="col-sm-7 col-lg-5" data-for="set"><legend class="form-label small mb-0">Okresy</legend>
      <div class="d-flex flex-wrap gap-2"><?php foreach ($periods as $k => $per): ?><label class="form-check-label small"><input type="checkbox" class="form-check-input" name="bulk_periods[]" value="<?= $k ?>" checked> <?= h($per['short']) ?></label><?php endforeach; ?></div></fieldset>
    <div class="col-sm-2 col-lg-1 d-none" data-for="copy"><label class="form-label small mb-0" for="kg-fy">Z roku</label><input type="number" class="form-control form-control-sm" id="kg-fy" name="from_year" value="<?= $year - 1 ?>" min="2020" max="2100"></div>
    <div class="col-sm-5 col-lg-4 d-none" data-for="email"><label class="form-label small mb-0" for="kg-note">Uwaga w e-mailu (opcjonalnie)</label><input class="form-control form-control-sm" id="kg-note" name="note" maxlength="500"></div>
    <div class="col-auto"><button class="btn btn-sm btn-primary" onclick="return document.getElementById('kg-ba').value!=='clear' || confirm('Wyczyścić pulę <?= $year ?> r. zaznaczonym osobom?')">Wykonaj</button></div>
  </div>
</form>

<?php if ($pending): ?>
<section class="card border-warning shadow-sm mb-3" id="prosby" aria-labelledby="kg-pr-h">
  <div class="card-header bg-warning-subtle fw-semibold" id="kg-pr-h"><i class="bi bi-inbox me-1" aria-hidden="true"></i>Prośby o zmianę puli (<?= count($pending) ?>)</div>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead class="table-light"><tr><th scope="col">Osoba</th><th scope="col">Okres</th><th scope="col" class="text-end">Obecna pula</th><th scope="col" class="text-end">Prośba</th><th scope="col">Uzasadnienie</th><th scope="col">Decyzja</th></tr></thead><tbody>
    <?php $mh = sc_month_hours_map($year); foreach ($pending as $rq): $cur = 0; $curHas = false; foreach (explode(',', (string)$rq['months']) as $mm) if (isset($mh[(int)$rq['instructor_id']][(int)$mm]) && (int)$rq['year'] === $year) { $cur += $mh[(int)$rq['instructor_id']][(int)$mm]; $curHas = true; } ?>
      <tr><td class="fw-semibold"><?= h($rq['uname']) ?></td><td><?= h($rq['period_label']) ?></td>
        <td class="text-end"><?= (int)$rq['year'] !== $year ? '<span class="small text-body-secondary">inny rok</span>' : ($curHas ? h($fmt($cur)) . ' h' : '—') ?></td>
        <td class="text-end fw-bold"><?= h($fmt((int)$rq['hours_min'])) ?> h</td><td class="small"><?= nl2br(h($rq['reason'])) ?><div class="text-body-secondary"><?= h(date('d.m.Y H:i', strtotime((string)$rq['created_at'] . ' UTC'))) ?></div></td>
        <td><form method="post" action="<?= h($self()) ?>" class="d-flex flex-wrap gap-1 align-items-center"><?= csrf_field() ?><input type="hidden" name="_op" value="hreq_decide"><input type="hidden" name="id" value="<?= (int)$rq['id'] ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
          <input class="form-control form-control-sm" style="width:11rem" name="note" maxlength="500" placeholder="Uwaga (opcjonalnie)" aria-label="Uwaga do decyzji: <?= h($rq['uname']) ?>">
          <button class="btn btn-success btn-sm" name="decision" value="approve">Akceptuj</button><button class="btn btn-outline-danger btn-sm" name="decision" value="reject">Odrzuć</button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <div class="card-footer small text-body-secondary">Akceptacja zapisuje nową pulę okresu (równo na jego miesiące). Osoba dostaje e-mail z decyzją.</div>
</section>
<?php endif; ?>

<div class="row g-3 mb-3">
  <section class="col-lg-7" aria-labelledby="kg-ch-h"><div class="card border-0 shadow-sm h-100">
    <div class="card-header bg-body-tertiary d-flex flex-wrap align-items-center gap-2"><h2 class="h6 mb-0 fw-semibold" id="kg-ch-h">Plan i wykonanie w miesiącach — <?= $year ?></h2>
      <form method="get" class="ms-auto d-flex gap-1 align-items-center"><input type="hidden" name="y" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>"><?php if ($tIid): ?><input type="hidden" name="t" value="<?= $tIid ?>"><?php endif; ?>
        <label class="small mb-0" for="kg-c">Kto:</label><select class="form-select form-select-sm" id="kg-c" name="c" style="width:auto" onchange="this.form.submit()"><option value="0">Wszyscy</option><?php foreach ($people as $pp): ?><option value="<?= (int)$pp['id'] ?>" <?= (int)$pp['id'] === $cIid ? 'selected' : '' ?>><?= h($pp['name']) ?></option><?php endforeach; ?></select></form></div>
    <div class="card-body"><?= sc_month_chart_html(sc_month_series($year, $cIid), $year) ?></div>
  </div></section>
  <section class="col-lg-5" id="przypomnienia" aria-labelledby="kg-al-h"><div class="card border-0 shadow-sm h-100">
    <div class="card-header bg-body-tertiary"><h2 class="h6 mb-0 fw-semibold" id="kg-al-h"><i class="bi bi-bell me-1" aria-hidden="true"></i>Przypomnienia o kończącej się puli</h2></div>
    <form method="post" action="<?= h($self()) ?>" class="card-body"><?= csrf_field() ?><input type="hidden" name="_op" value="alerts"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="al-on" name="enabled" value="1" <?= $alertS['enabled'] ? 'checked' : '' ?>><label class="form-check-label" for="al-on">Wysyłaj codziennie o 7:00</label></div>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0" for="al-t">Próg wolnych godzin (%)</label><input type="number" class="form-control form-control-sm" id="al-t" name="threshold" min="1" max="90" value="<?= (int)$alertS['threshold'] ?>" aria-describedby="al-th"></div>
        <div class="col-6"><label class="form-label small mb-0" for="al-m">Zbiorczo do (e-mail)</label><input type="email" class="form-control form-control-sm" id="al-m" name="manager" value="<?= h($alertS['manager']) ?>"></div></div>
      <div id="al-th" class="small text-body-secondary mb-2">Przypomnienie, gdy w bieżącym miesiącu albo kwartale zostało tyle procent puli lub mniej, a także gdy zaplanowano ponad pulę. Każdy okres przypomina się raz.</div>
      <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="al-p" name="person" value="1" <?= $alertS['person'] ? 'checked' : '' ?>><label class="form-check-label" for="al-p">E-mail także do osoby</label></div>
      <button class="btn btn-primary btn-sm">Zapisz</button>
      <p class="small mt-2 mb-0"><?= $alertPlan ? 'Dziś przypomnienie dotyczyłoby: ' . h(implode(', ', array_unique(array_column($alertPlan, 'name')))) . '.' : 'Dziś nikt nie jest blisko końca puli.' ?></p>
    </form>
  </div></section>
</div>

<section class="card border-0 shadow-sm mb-3" id="rodzaje" aria-labelledby="kg-ty-h">
  <div class="card-header bg-body-tertiary d-flex flex-wrap align-items-center gap-2"><h2 class="h6 mb-0 fw-semibold" id="kg-ty-h">Pula wg rodzajów zajęć — <?= $year ?></h2>
    <form method="get" class="ms-auto d-flex gap-1 align-items-center"><input type="hidden" name="y" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>"><?php if ($cIid): ?><input type="hidden" name="c" value="<?= $cIid ?>"><?php endif; ?>
      <label class="small mb-0" for="kg-t">Osoba:</label><select class="form-select form-select-sm" id="kg-t" name="t" style="width:auto" onchange="this.form.submit()"><option value="0">— wybierz —</option><?php foreach ($people as $pp): ?><option value="<?= (int)$pp['id'] ?>" <?= (int)$pp['id'] === $tIid ? 'selected' : '' ?>><?= h($pp['name']) ?></option><?php endforeach; ?></select></form></div>
  <?php if (!$tIid): ?><div class="card-body small text-body-secondary">Wybierz osobę, żeby rozpisać jej roczną pulę na rodzaje zajęć (np. ile godzin konsultacji, ile zajęć grupowych). Zaplanowane godziny liczą się wg rodzaju zajęć grupy.</div>
  <?php else: $tt = sc_type_hours($tIid, $year); $tsum = array_sum(array_column($tt, 'avail')); $tot0 = (int)($data[$tIid]['avail'] ?? 0); ?>
  <form method="post" action="<?= h($self()) ?>"><?= csrf_field() ?><input type="hidden" name="_op" value="types"><input type="hidden" name="t" value="<?= $tIid ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
  <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead class="table-light"><tr><th scope="col">Rodzaj zajęć</th><th scope="col">Pula na rok (h)</th><th scope="col" class="text-end">Zaplanowane</th><th scope="col" class="text-end">Odbyte</th><th scope="col" class="text-end">Wolne</th></tr></thead><tbody>
    <?php foreach (db_all("SELECT id, name FROM k30_ti_subject_types ORDER BY name") as $st): $x = $tt[(int)$st['id']] ?? ['has' => false, 'avail' => 0, 'planned' => 0, 'held' => 0, 'free' => 0]; $v = $x['has'] ? ($hf($x['avail']) ?: '0') : ''; ?>
      <tr><th scope="row" class="fw-normal"><?= h($st['name']) ?></th>
        <td><input type="hidden" name="to[<?= (int)$st['id'] ?>]" value="<?= h($v) ?>"><input class="form-control form-control-sm kg-in" name="tp[<?= (int)$st['id'] ?>]" inputmode="decimal" value="<?= h($v) ?>" aria-label="Pula na rok: <?= h($st['name']) ?>"></td>
        <td class="text-end"><?= h($fmt($x['planned'])) ?> h</td><td class="text-end"><?= h($fmt($x['held'])) ?> h</td><td class="text-end <?= $x['has'] && $x['free'] < 0 ? 'text-danger fw-bold' : '' ?>"><?= $x['has'] ? h($fmt($x['free'])) . ' h' : '—' ?></td></tr>
    <?php endforeach; if (isset($tt[0])): ?><tr><th scope="row" class="fw-normal text-body-secondary">Grupy bez rodzaju zajęć</th><td>—</td><td class="text-end"><?= h($fmt($tt[0]['planned'])) ?> h</td><td class="text-end"><?= h($fmt($tt[0]['held'])) ?> h</td><td></td></tr><?php endif; ?>
  </tbody></table></div>
  <div class="card-body d-flex flex-wrap align-items-center gap-2"><button class="btn btn-primary btn-sm">Zapisz</button>
    <span class="small <?= $tot0 && $tsum > $tot0 ? 'text-danger fw-semibold' : 'text-body-secondary' ?>">Suma wg rodzajów: <?= h($fmt($tsum)) ?> h · pula ogólna na rok: <?= $tot0 ? h($fmt($tot0)) . ' h' : 'nie ustalona' ?><?= $tot0 && $tsum > $tot0 ? ' — suma rodzajów przekracza pulę ogólną' : '' ?></span></div>
  </form>
  <?php endif; ?>
</section>

<div class="card border-0 shadow-sm">
  <div class="table-responsive"><table class="table table-sm align-middle mb-0 kg-table">
    <thead class="table-light"><tr>
      <th scope="col"><input type="checkbox" class="form-check-input" id="kg-all" aria-label="Zaznacz wszystkie osoby"></th>
      <th scope="col" class="sticky">Osoba</th>
      <?php foreach ($periods as $per): ?><th scope="col"><?= h($per['short']) ?> (h)</th><?php endforeach; ?>
      <th scope="col">Rok: pula / zapl. / wolne</th><th scope="col"></th><th scope="col">Link bez logowania</th>
    </tr></thead>
    <tbody>
    <?php foreach ($people as $u): $iid = (int)$u['id']; $fid = 'kf' . $iid; $r = $data[$iid] ?? null; $hl = $hlinks[$iid] ?? null; $hon = $hl && (int)$hl['enabled'] === 1; ?>
      <tr id="p<?= $iid ?>">
        <td><input type="checkbox" class="form-check-input" name="ids[]" value="<?= $iid ?>" form="kg-bulk" aria-label="Zaznacz: <?= h($u['name']) ?>"></td>
        <th scope="row" class="sticky fw-semibold"><?= h($u['name']) ?></th>
        <?php foreach ($periods as $k => $per): $x = $r['p'][$k] ?? ['has' => false, 'avail' => 0, 'planned' => 0, 'free' => 0]; $v = $x['has'] ? ($hf($x['avail']) ?: '0') : ''; ?>
        <td>
          <input form="<?= $fid ?>" type="hidden" name="o[<?= $k ?>]" value="<?= h($v) ?>">
          <input form="<?= $fid ?>" name="p[<?= $k ?>]" class="form-control form-control-sm <?= $g === 'm' ? 'kg-in-m' : 'kg-in' ?>" inputmode="decimal" value="<?= h($v) ?>" aria-label="<?= h($u['name']) ?>: dostępne godziny, <?= h($per['label']) ?>" aria-describedby="<?= $fid ?>d<?= $k ?>">
          <div id="<?= $fid ?>d<?= $k ?>" class="small <?= $x['has'] && $x['free'] < 0 ? 'text-danger fw-semibold' : 'text-body-secondary' ?>">z. <?= h($fmt($x['planned'])) ?><?= $x['has'] ? ' · w. ' . h($fmt($x['free'])) : '' ?></div>
        </td>
        <?php endforeach; ?>
        <td class="small text-nowrap"><?= $r && $r['has_avail'] ? h($fmt($r['avail'])) . ' / ' . h($fmt($r['planned'])) . ' / <span class="' . ($r['free'] < 0 ? 'text-danger fw-semibold' : 'fw-semibold') . '">' . h($fmt($r['free'])) . '</span>' : ($r ? 'brak puli · zapl. ' . h($fmt($r['planned'])) : '—') ?></td>
        <td class="text-nowrap">
          <form id="<?= $fid ?>" method="post" action="<?= h($self()) ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="_op" value="save"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="g" value="<?= h($g) ?>"><input type="hidden" name="instructor_id" value="<?= $iid ?>"><button class="btn btn-primary btn-sm">Zapisz</button></form>
          <?php if ($r): ?><a class="btn btn-outline-secondary btn-sm" href="raportyPlanistyExport.php?<?= h(http_build_query(['r' => 'freesum', 'ym' => $year . '-01', 'g' => $g, 'iid' => $iid, 'fmt' => 'pdf'])) ?>" target="_blank" rel="noopener" aria-label="PDF z liczbą godzin: <?= h($u['name']) ?>"><i class="bi bi-file-earmark-pdf"></i></a><?php endif; ?>
          <a class="btn btn-outline-secondary btn-sm" href="godziny.php?i=<?= $iid ?>&amp;y=<?= $year ?>" aria-label="Godziny osoby: <?= h($u['name']) ?>"><i class="bi bi-box-arrow-up-right"></i></a>
        </td>
        <td style="min-width:17rem">
          <?php if ($hon): $hurl = sc_hours_link_url((string)$hl['token']); ?>
          <div class="input-group input-group-sm"><input class="form-control" readonly value="<?= h($hurl) ?>" id="hl<?= $iid ?>" aria-label="Link do godzin: <?= h($u['name']) ?>" onfocus="this.select()">
            <button type="button" class="btn btn-outline-secondary" data-hl-copy="hl<?= $iid ?>" aria-label="Kopiuj link: <?= h($u['name']) ?>"><i class="bi bi-clipboard"></i></button></div>
          <?php if (!empty($hl['last_seen_at'])): ?><div class="small text-body-secondary">otwarty: <?= h(date('d.m.Y H:i', strtotime((string)$hl['last_seen_at'] . ' UTC'))) ?></div><?php endif; ?>
          <?php endif; ?>
          <div class="d-flex flex-wrap gap-1 mt-1">
            <?php $hid = '<input type="hidden" name="year" value="' . $year . '"><input type="hidden" name="g" value="' . h($g) . '"><input type="hidden" name="instructor_id" value="' . $iid . '">'; ?>
            <form method="post" action="<?= h($self()) ?>" <?= $hon ? 'onsubmit="return confirm(\'Wygenerować nowy adres? Stary link przestanie działać.\')"' : '' ?>><?= csrf_field() ?><input type="hidden" name="_op" value="hlink_new"><?= $hid ?><button class="btn btn-outline-primary btn-sm py-0"><?= $hon ? 'Nowy adres' : 'Utwórz link' ?></button></form>
            <form method="post" action="<?= h($self()) ?>"><?= csrf_field() ?><input type="hidden" name="_op" value="send_email"><?= $hid ?><button class="btn btn-outline-secondary btn-sm py-0" <?= filter_var((string)$u['email'], FILTER_VALIDATE_EMAIL) ? '' : 'disabled title="Brak adresu e-mail"' ?> aria-label="Wyślij link e-mailem: <?= h($u['name']) ?>"><i class="bi bi-envelope"></i> E-mail</button></form>
            <form method="post" action="<?= h($self()) ?>"><?= csrf_field() ?><input type="hidden" name="_op" value="send_sms"><?= $hid ?><button class="btn btn-outline-secondary btn-sm py-0" <?= strlen((string)preg_replace('/\D/', '', (string)$u['phone_number'])) >= 9 ? '' : 'disabled title="Brak numeru telefonu"' ?> aria-label="Wyślij link SMS-em: <?= h($u['name']) ?>"><i class="bi bi-phone"></i> SMS</button></form>
            <?php if ($hon): ?><form method="post" action="<?= h($self()) ?>"><?= csrf_field() ?><input type="hidden" name="_op" value="hlink_off"><?= $hid ?><button class="btn btn-outline-danger btn-sm py-0">Wyłącz</button></form><?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; if (!$people): ?><tr><td colspan="<?= count($periods) + 5 ?>" class="text-body-secondary p-3">Brak osób dla tego filtra.</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="card-footer small text-body-secondary">„z.” = zaplanowane, „w.” = wolne (czerwone = ponad pulę). E-mail i SMS wysyłają link do strony z godzinami osoby — bez logowania, z PDF. Gdy osoba nie ma jeszcze linku, zostanie utworzony.</div>
</div>
</main>
<script>
(() => {
  const all = document.getElementById('kg-all'), n = document.getElementById('kg-bulk-n');
  const boxes = () => document.querySelectorAll('input[name="ids[]"][form=kg-bulk]');
  const count = () => { n.textContent = 'Zaznaczone: ' + [...boxes()].filter(b => b.checked).length; };
  all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); count(); });
  document.addEventListener('change', e => { if (e.target.matches('input[name="ids[]"]')) count(); });
  const ba = document.getElementById('kg-ba');
  const sync = () => document.querySelectorAll('[data-for]').forEach(el => el.classList.toggle('d-none', el.dataset.for !== ba.value && !(el.dataset.for === 'email' && ba.value === 'email')));
  ba.addEventListener('change', sync); sync();
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-hl-copy]'); if (!b) return;
    const i = document.getElementById(b.dataset.hlCopy); i.select();
    (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).catch(() => document.execCommand('copy'));
    b.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => { b.innerHTML = '<i class="bi bi-clipboard"></i>'; }, 1500);
  });
})();
</script>
<?php include dirname(__DIR__) . '/kursant/_layout_foot.php'; ?>
