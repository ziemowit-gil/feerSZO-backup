<?php
/**
 * uczestnik/kursant.php — zakładka „Zajęcia” Portalu beneficjenta (strona kursanta instytucji szkoleniowej).
 * Podstrony (?w=): start (Na dziś), lekcje (najbliższe lekcje, odwołanie i przesunięcie), zadania (zadania domowe
 * z oddawaniem), materialy. Prośby o odwołanie/przesunięcie czekają na prowadzącego (te same funkcje co panel kursanta).
 * Kilku kursantów przy jednym kontakcie (np. rodzic z dziećmi): wybór ?k=client_id.
 * POST op=go {account}: przejście do pełnego panelu kursanta bez ponownego logowania (wspólne logowanie).
 * Do 1.01.2027 cały panel kursanta ma się przenieść do portalu (2026-12-03).
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('kursant')) { header('Location: index.php'); exit; }
$op = (string)($_POST['op'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $op === 'go') {
    crm_portal_csrf_check();
    if (crm_portal_actor()) { portal_flash('err', 'Przy działaniu w imieniu beneficjenta panel kursanta jest niedostępny.'); header('Location: kursant.php'); exit; }
    $root = dirname(__DIR__);
    require_once $root . '/includes/karty30.php';
    require_once $root . '/includes/ti_messages.php';
    require_once $root . '/includes/ti_student_otp.php';
    require_once $root . '/includes/ti_student_reauth.php';
    require_once $root . '/karty30/ti/kursant/auth.php';
    require_once $root . '/modules/ti_login/logic/TiLogin.php';
    $acc = null;
    foreach (crm_portal_student_accounts((int)$c['id']) as $a) if ((int)$a['id'] === (int)($_POST['account'] ?? 0)) $acc = $a;
    if (!$acc) { portal_flash('err', 'Nie znaleziono konta panelu kursanta.'); header('Location: kursant.php'); exit; }
    $client = db_one("SELECT email FROM k30_clients WHERE id=?", [(int)$acc['client_id']]);
    $trusted = (int)($_SESSION['portal_student'] ?? 0) === (int)$acc['id']
        || ($client && mb_strtolower(trim((string)$client['email'])) !== '' && mb_strtolower(trim((string)$client['email'])) === mb_strtolower(trim((string)$c['email'])));
    if (!$trusted || TiLogin::needsReauth($acc)) { header('Location: ' . TiLogin::url(['tab' => 'kursant', 'next' => 'panel'])); exit; }
    crm_portal_log((int)$c['id'], 'to_kursant', (string)$acc['login']);
    session_write_close();
    student_login_user($acc, 'portal', 'wejście z Portalu beneficjenta');
    header('Location: ' . tiPanelUrl('kursant', 'index.php')); exit;
}

require_once __DIR__ . '/_ti.php';
$clients = portal_ti_clients($c);
$accounts = crm_portal_student_accounts((int)$c['id']);
$kid = (int)($_GET['k'] ?? $_POST['k'] ?? 0);
if (!isset($clients[$kid])) $kid = (int)(array_key_first($clients) ?? 0);
// Widoki 1:1 z panelu kursanta linkują ?tab=lekcje / ?tab=zadania — w portalu to ?w=
if (!isset($_GET['w']) && isset($_GET['tab'])) $_GET['w'] = ['lekcje' => 'lekcje', 'zadania' => 'zadania'][(string)$_GET['tab']] ?? 'start';
$w = (string)($_GET['w'] ?? 'start');
if (!in_array($w, ['start', 'lekcje', 'zadania', 'materialy', 'oceny', 'frekwencja', 'rozliczenia', 'uslugi'], true)) $w = 'start';
$self = fn(string $ww) => 'kursant.php?' . http_build_query(array_merge(['w' => $ww], count($clients) > 1 ? ['k' => $kid] : []));

// Oceny w PDF (ten sam wydruk co w panelu kursanta)
if ($w === 'oceny' && isset($_GET['pdf']) && $kid) {
    require_once dirname(__DIR__) . '/includes/ti_grades_pdf.php';
    crm_portal_log((int)$c['id'], 'ti_grades_pdf', (string)$clients[$kid]);
    ti_grades_pdf_student($kid, (string)$clients[$kid]);
    exit;
}

// Rozliczenia i płatności: faktura (podgląd/pobranie), historia pobrań (PDF), przejście do portalu płatności
$billState = ($w === 'rozliczenia' && $kid) ? portal_ti_billing_state($c, $kid) : 'ok';
if ($w === 'rozliczenia' && $kid && $billState === 'ok') {
    if (isset($_GET['inv'])) {
        $b = db_one("SELECT invoice_path, invoice_name FROM k30_ti_billing WHERE id=? AND client_id=? AND status!='cancelled'", [(int)$_GET['inv'], $kid]);
        $path = $b && $b['invoice_path'] !== '' ? rtrim(UPLOAD_DIR, '/') . '/ti_invoices/' . basename((string)$b['invoice_path']) : '';
        if ($path === '' || !is_file($path)) { http_response_code(404); exit('Faktura nie istnieje.'); }
        crm_portal_log((int)$c['id'], 'ti_invoice', (string)(int)$_GET['inv']);
        $name = preg_replace('/[\r\n"]+/', '', (string)($b['invoice_name'] ?: basename($path)));
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path); exit;
    }
    if (isset($_GET['ledger'])) {
        require_once dirname(__DIR__) . '/modules/ti_lesson_ledger/logic/lessonLedger.php';
        $m = (int)date('n'); $from = (($m >= 9) ? date('Y') : (string)((int)date('Y') - 1)) . '-09-01';
        crm_portal_log((int)$c['id'], 'ti_ledger_pdf', (string)$clients[$kid]);
        $pdf = ti_lesson_ledger_pdf($kid, $from, '');
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="historia-pobran.pdf"');
        echo $pdf; exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $op === 'pay') {
        crm_portal_csrf_check();
        if (crm_portal_is_preview()) { portal_flash('err', 'W podglądzie zmiany są wyłączone.'); header('Location: ' . $self('rozliczenia')); exit; }
        require_once dirname(__DIR__) . '/modules/payment_portal/logic/paymentPortal.php';
        crm_portal_log((int)$c['id'], 'to_payments', (string)$clients[$kid]);
        if (pp_portal_login_participant($kid, 'portal beneficjenta')) { header('Location: /platnosci/'); exit; }
        portal_flash('err', 'Nie udało się otworzyć portalu płatności. Spróbuj ponownie albo skontaktuj się z sekretariatem.');
        header('Location: ' . $self('rozliczenia')); exit;
    }
}

// ── Akcje kursanta (tylko własne lekcje i zadania; w podglądzie pracownika wyłączone) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $kid && isset($_POST['_op'])) {
    if (!hash_equals(crm_portal_csrf(), (string)($_POST['_token'] ?? ''))) { http_response_code(403); exit('Sesja wygasła. Odśwież stronę i spróbuj ponownie.'); }
    $_POST['_csrf'] = (string)$_POST['_token'];
    $op = ['cancel_lesson' => 'cancel', 'uncancel_lesson' => 'uncancel', 'propose_reschedule' => 'move', 'submit_homework' => 'homework',
           'excuse_absence' => 'excuse', 'rate_lesson' => 'rate', 'reset_calendar_token' => 'cal_reset'][(string)$_POST['_op']] ?? '';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $kid) {
    crm_portal_csrf_check();
    $_SESSION['portal_ti_k'] = $kid;
    if (crm_portal_is_preview()) { portal_flash('err', 'W podglądzie zmiany są wyłączone.'); header('Location: ' . $self($w)); exit; }
    $by = (string)$c['imie_nazwisko'];
    $sid = (int)($_POST['session_id'] ?? 0);
    if (in_array($op, ['cancel', 'uncancel', 'move'], true)) {
        $s = portal_ti_own_session($kid, $sid);
        if (!$s || (string)$s['status'] !== 'planned') { portal_flash('err', 'Tych zajęć nie można już zmienić. Napisz do prowadzącego.'); header('Location: ' . $self('lekcje')); exit; }
        $label = $s['course_name'] . ', ' . date('d.m.Y', strtotime((string)$s['lesson_date']));
        if ($op === 'cancel') {
            $reason = trim((string)($_POST['reason'] ?? ''));
            if ($reason === '') { portal_flash('err', 'Napisz krótko, dlaczego odwołujesz zajęcia.'); header('Location: ' . $self('lekcje') . '#l' . $sid); exit; }
            k30_ti_request_cancel_attendance($sid, $kid, mb_substr($reason, 0, 1000), 'beneficjent', $by);
            crm_portal_log((int)$c['id'], 'ti_cancel', $label);
            portal_flash('ok', 'Wysłaliśmy prośbę o odwołanie zajęć (' . $label . '). Prowadzący ją potwierdzi.');
        } elseif ($op === 'uncancel') {
            k30_ti_uncancel_attendance($sid, $kid);
            crm_portal_log((int)$c['id'], 'ti_uncancel', $label);
            portal_flash('ok', 'Prośba o odwołanie cofnięta. Zajęcia (' . $label . ') zostają w planie.');
        } else {
            $date = trim((string)($_POST['lesson_date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d')) { portal_flash('err', 'Wybierz nowy dzień zajęć (dziś albo później).'); header('Location: ' . $self('lekcje') . '#l' . $sid); exit; }
            $tf = preg_match('/^\d{2}:\d{2}$/', (string)($_POST['time_from'] ?? '')) ? (string)$_POST['time_from'] : '';
            $tt = preg_match('/^\d{2}:\d{2}$/', (string)($_POST['time_to'] ?? '')) ? (string)$_POST['time_to'] : '';
            k30_ti_request_reschedule($sid, $kid, $date, $tf, $tt, trim((string)($_POST['reason'] ?? '')), 'beneficjent', $by);
            crm_portal_log((int)$c['id'], 'ti_move', $label . ' → ' . $date);
            portal_flash('ok', 'Wysłaliśmy propozycję nowego terminu. Zajęcia przesuną się, gdy prowadzący się zgodzi.');
        }
        header('Location: ' . $self('lekcje')); exit;
    }
    if ($op === 'excuse') {
        $reason = trim((string)($_POST['reason'] ?? ''));
        $own = db_one("SELECT s.status, s.lesson_date, c.name AS course_name, COALESCE(a.attended,0) AS attended, COALESCE(a.cancelled,0) AS cancelled, COALESCE(a.cancel_pending,0) AS pending
             FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id=s.course_id
             JOIN k30_ti_enrollments e ON e.course_id=s.course_id AND e.client_id=? AND e.status='active'
             LEFT JOIN k30_ti_attendance a ON a.session_id=s.id AND a.client_id=? WHERE s.id=?", [$kid, $kid, $sid]);
        if (!$own || !in_array($own['status'], ['held', 'individual_change'], true) || (int)$own['attended'] || (int)$own['cancelled'] || (int)$own['pending']) portal_flash('err', 'Tej nieobecności nie można już usprawiedliwić.');
        elseif ($reason === '') portal_flash('err', 'Napisz powód nieobecności.');
        else {
            k30_ti_request_cancel_attendance($sid, $kid, 'Usprawiedliwienie nieobecności: ' . mb_substr($reason, 0, 1000), 'beneficjent', $by);
            crm_portal_log((int)$c['id'], 'ti_excuse', $own['course_name'] . ', ' . $own['lesson_date']);
            portal_flash('ok', 'Usprawiedliwienie wysłane. Czeka na zatwierdzenie prowadzącego.');
        }
        header('Location: ' . $self('lekcje')); exit;
    }
    if ($op === 'rate') {
        $rating = (int)($_POST['rating'] ?? 0);
        $ok = $sid && $rating >= 1 && $rating <= 5 && portal_ti_own_session($kid, $sid) && k30_ti_rate_lesson($sid, $kid, $rating, (string)($_POST['comment'] ?? ''));
        portal_flash($ok ? 'ok' : 'err', $ok ? 'Dziękujemy za ocenę zajęć.' : 'Nie udało się zapisać oceny.');
        header('Location: ' . $self('lekcje')); exit;
    }
    if ($op === 'cal_reset') {
        foreach ($accounts as $a) if ((int)$a['client_id'] === $kid) k30_ti_calendar_token_reset((int)$a['id']);
        portal_flash('ok', 'Nowy adres kalendarza gotowy. Stary przestał działać.');
        header('Location: ' . $self('lekcje')); exit;
    }
    if ($op === 'homework') {
        $hwid = (int)($_POST['homework_id'] ?? 0);
        $hw = db_one("SELECT h.* FROM k30_ti_homework h WHERE h.id=? AND h.is_active=1
                      AND h.course_id IN (SELECT course_id FROM k30_ti_enrollments WHERE client_id=? AND status='active')", [$hwid, $kid]);
        $back = $self('zadania') . '#z' . $hwid;
        if (!$hw) { portal_flash('err', 'Nie znaleziono zadania.'); header('Location: ' . $self('zadania')); exit; }
        $av = k30_ti_avail_status($hw['open_at'] ?? null, $hw['close_at'] ?? null);
        if ($av['state'] !== 'open') { portal_flash('err', 'Tego zadania nie można teraz oddać (' . $av['label'] . ').'); header('Location: ' . $back); exit; }
        $ex = db_one("SELECT * FROM k30_ti_homework_submissions WHERE homework_id=? AND client_id=?", [$hwid, $kid]);
        if ($ex && trim((string)$ex['grade']) !== '') { portal_flash('err', 'To zadanie jest już ocenione.'); header('Location: ' . $back); exit; }
        $body = trim((string)($_POST['body'] ?? ''));
        try { $up = k30_ti_homework_upload('file', 'sub' . $kid); }
        catch (\Throwable $e) { portal_flash('err', $e->getMessage()); header('Location: ' . $back); exit; }
        if ($body === '' && !$up && !($ex && (string)$ex['file_path'] !== '')) { portal_flash('err', 'Wpisz odpowiedź albo dołącz plik.'); header('Location: ' . $back); exit; }
        if ($ex) {
            $sets = ['body' => mb_substr($body, 0, 5000), 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')];
            if ($up) { if ((string)$ex['file_path'] !== '') k30_ti_homework_delete_file((string)$ex['file_path']); $sets['file_name'] = $up['name']; $sets['file_path'] = $up['stored']; }
            db_update('k30_ti_homework_submissions', $sets, (int)$ex['id']);
        } else {
            db_insert('k30_ti_homework_submissions', ['homework_id' => $hwid, 'client_id' => $kid, 'body' => mb_substr($body, 0, 5000),
                'file_name' => $up['name'] ?? '', 'file_path' => $up['stored'] ?? '', 'status' => 'submitted']);
        }
        crm_portal_log((int)$c['id'], 'ti_homework', (string)$hw['title']);
        portal_flash('ok', 'Zadanie „' . $hw['title'] . '” oddane. Prowadzący je sprawdzi.');
        header('Location: ' . $self('zadania')); exit;
    }
}

$preview = crm_portal_is_preview();
$today = date('Y-m-d');
$lessons = $kid ? portal_ti_lessons($kid, date('Y-m-d', strtotime('-7 days')), date('Y-m-d', strtotime('+60 days'))) : [];
$isUpcoming = fn(array $l) => $l['lesson_date'] > $today
    || ($l['lesson_date'] === $today && (substr((string)(($l['time_to'] ?? '') ?: ($l['time_from'] ?? '')), 0, 5) ?: '23:59') >= date('H:i'));
$upcoming = array_values(array_filter($lessons, $isUpcoming));
$past = array_values(array_filter($lessons, fn($l) => !$isUpcoming($l)));
$active = array_values(array_filter($upcoming, fn($l) => (string)$l['status'] !== 'cancelled' && !(int)$l['att_cancelled']));
[$hwTodo, $hwDone] = $kid ? portal_ti_homework($kid) : [[], []];
$materials = [];
if ($kid) { try { $materials = array_values(array_filter(k30_ti_materials_for_client($kid), fn($m) => k30_ti_is_available($m['open_at'] ?? null, $m['close_at'] ?? null))); } catch (\Throwable $e) {} }
$fileUrl = fn(string $t, int $id) => 'plik.php?' . http_build_query(['t' => $t, 'id' => $id, 'k' => $kid]);
// Zadania i materiały przypięte do lekcji (session_id) — pokazywane przy lekcji
$perLesson = [];
foreach (array_merge($hwTodo, $hwDone) as $h) if (!empty($h['session_id'])) $perLesson[(int)$h['session_id']]['hw'][] = $h;
foreach ($materials as $m) if (!empty($m['session_id'])) $perLesson[(int)$m['session_id']]['mat'][] = $m;

portal_page_start(['start' => 'Mój kurs', 'lekcje' => 'Lekcje i terminy', 'zadania' => 'Zadania domowe', 'materialy' => 'Materiały', 'oceny' => 'Oceny', 'frekwencja' => 'Frekwencja', 'rozliczenia' => 'Rozliczenia i płatności', 'uslugi' => 'Moje usługi'][$w], $c);
?>
<style>
.pu-tabs { display:flex; flex-wrap:wrap; gap:.25rem; list-style:none; padding:0; margin:0 0 1.5rem; border-bottom:1px solid var(--pu-line); }
.pu-tabs a { display:inline-flex; align-items:center; gap:.45rem; min-height:2.75rem; padding:.5rem .9rem; color:var(--pu-ink); text-decoration:none; font-weight:500; border-bottom:3px solid transparent; margin-bottom:-1px; }
.pu-tabs a:hover { color:var(--pu-blue-d); }
.pu-tabs a[aria-current="page"] { color:var(--pu-blue-d); font-weight:700; border-bottom-color:var(--pu-blue); }
.pu-note { background:#EEF3FF; border-left:4px solid var(--pu-blue); border-radius:0 10px 10px 0; padding:.8rem 1.1rem; }
.pu-lesson { background:#fff; border:1px solid var(--pu-line); border-radius:12px; padding:1rem 1.2rem; }
.pu-lesson + .pu-lesson { margin-top:.75rem; }
.pu-lesson h3 { font-size:1.05rem; font-weight:700; margin:0; }
.pu-when { font-weight:700; }
.pu-st { display:inline-block; font-size:.85rem; font-weight:600; padding:.15rem .55rem; border-radius:6px; }
.pu-st-plan { background:#E6EEFF; color:#0B3A99; } .pu-st-wait { background:#FFF1D6; color:#5C3A00; }
.pu-st-off { background:#FDE2E2; color:#7A1111; } .pu-st-done { background:#DDF3E4; color:#0F4D25; }
.pu-lesson details { margin-top:.75rem; }
.pu-lesson summary { cursor:pointer; display:inline-flex; align-items:center; gap:.4rem; min-height:2.75rem; padding:.4rem .9rem; border:1px solid var(--pu-line); border-radius:8px; font-weight:600; list-style:none; }
.pu-lesson summary::-webkit-details-marker { display:none; }
.pu-lesson details[open] > summary { background:#EEF3FF; }
.pu-lesson details form { margin-top:.75rem; padding:1rem; background:#F6F7F9; border-radius:10px; }
.pu-pre { white-space:pre-line; }
html.pu-hc .pu-note, html.pu-hc .pu-lesson, html.pu-hc .pu-lesson details form, html.pu-hc .pu-lesson summary, html.pu-hc .pu-st, html.pu-hc .pu-tabs a { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
</style>

<?php if ($w === 'start'): ?><p class="pu-note mb-4"><strong>Panel kursanta jest teraz tutaj.</strong> Sprawdzisz lekcje, odwołasz lub przesuniesz zajęcia, oddasz zadanie domowe, pobierzesz materiały i zobaczysz oceny oraz rozliczenia.</p><?php endif; ?>

<?php if (!$clients): ?>
  <p>Nie widzimy jeszcze aktywnego konta kursanta połączonego z Twoimi danymi. Jeśli uczysz się u nas, napisz do nas, a połączymy konta.</p>
<?php portal_page_end(); return; endif; ?>

<?php if (count($clients) > 1): ?>
<form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3">
  <input type="hidden" name="w" value="<?= h($w) ?>">
  <div><label class="form-label mb-1" for="puK">Zajęcia osoby</label>
  <select class="form-select" id="puK" name="k"><?php foreach ($clients as $id => $n): ?><option value="<?= (int)$id ?>"<?= $id === $kid ? ' selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></div>
  <button class="btn btn-outline-dark">Pokaż</button>
</form>
<?php endif; ?>


<?php $puSearch = function (string $label, string $target) { ?>
  <div class="pu-search mb-3" role="search" aria-label="<?= h($label) ?>">
    <label class="form-label fw-semibold mb-1" for="puQ"><i class="bi bi-search me-1" aria-hidden="true"></i><?= h($label) ?></label>
    <input class="form-control" type="search" id="puQ" data-pu-filter="<?= h($target) ?>" autocomplete="off" aria-describedby="puQn" placeholder="Wpisz tytuł, temat, kurs albo datę">
    <p class="small pu-muted mb-0 mt-1" id="puQn" aria-live="polite"></p>
  </div>
<?php }; ?>
<?php
/** Karta lekcji z akcjami: odwołaj / przesuń / cofnij prośbę. */
$lessonCard = function (array $l, bool $actions) use ($preview, $kid, $today, $perLesson, $self, $fileUrl) {
    [$st, $cls] = portal_ti_state($l);
    $id = (int)$l['id'];
    $hours = portal_ti_hours($l);
    $planned = (string)$l['status'] === 'planned' && !(int)$l['att_cancelled'];
    ?>
  <article class="pu-lesson" id="l<?= $id ?>" aria-labelledby="lh<?= $id ?>">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <div>
        <p class="pu-when mb-1"><time datetime="<?= h($l['lesson_date'] . ($hours !== '' ? 'T' . substr((string)$l['time_from'], 0, 5) : '')) ?>"><?= h(mb_strtoupper(mb_substr(portal_ti_day($l['lesson_date']), 0, 1)) . mb_substr(portal_ti_day($l['lesson_date']), 1)) ?><?= $hours !== '' ? ', ' . h($hours) : '' ?></time></p>
        <h3 id="lh<?= $id ?>"><?= h($l['course_name']) ?></h3>
        <?php if (trim((string)($l['topic'] ?? '')) !== ''): ?><p class="mb-0 pu-muted">Temat: <?= h($l['topic']) ?></p><?php endif; ?>
        <?php if (($l['lesson_method'] ?? '') === 'stacjonarna'): ?><p class="mb-0 pu-muted">Miejsce: <?= h(trim((string)$l['course_location']) ?: 'do ustalenia z prowadzącym') ?></p><?php endif; ?>
      </div>
      <div><span class="pu-st <?= $cls ?>"><?= h($st) ?></span></div>
    </div>
    <?php $pl = $perLesson[$id] ?? []; if ($pl): ?>
    <div class="mt-2"><p class="fw-semibold mb-1">Do tej lekcji</p><ul class="mb-0 ps-3">
      <?php foreach ($pl['hw'] ?? [] as $h): ?><li>Zadanie: <a href="<?= h($self('zadania')) ?>#z<?= (int)$h['id'] ?>"><?= h($h['title'] ?: 'Zadanie') ?></a><?= !empty($h['sub_id']) ? ' (oddane)' : (!empty($h['due_at']) ? ', oddaj do ' . h(date('d.m, H:i', strtotime((string)$h['due_at']))) : '') ?></li><?php endforeach; ?>
      <?php foreach ($pl['mat'] ?? [] as $m): $u = trim((string)$m['url']); ?><li>Materiał: <?php if ((string)$m['attach_path'] !== ''): ?><a href="<?= h($fileUrl('material', (int)$m['id'])) ?>"><?= h($m['title'] ?: $m['attach_name']) ?></a><?php elseif ($u !== '' && preg_match('~^https?://~i', $u)): ?><a href="<?= h($u) ?>" target="_blank" rel="noopener"><?= h($m['title'] ?: $u) ?><span class="visually-hidden"> (nowa karta)</span></a><?php else: ?><a href="<?= h($self('materialy')) ?>"><?= h($m['title']) ?></a><?php endif; ?></li><?php endforeach; ?>
    </ul></div>
    <?php endif; ?>
    <?php if ($l['link'] !== '' && $planned && $l['lesson_date'] === $today): ?>
      <p class="mt-2 mb-0"><a class="btn btn-primary" href="<?= h($l['link']) ?>" target="_blank" rel="noopener"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz do zajęć<span class="visually-hidden"> <?= h($l['course_name']) ?> (otwiera się w nowej karcie)</span></a></p>
    <?php endif; ?>
    <?php if ($actions && (string)$l['status'] === 'planned'): ?>
      <?php if ((int)$l['att_pending'] === 1): ?>
      <form method="post" class="mt-2"><?= portal_csrf_field() ?><input type="hidden" name="op" value="uncancel"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="session_id" value="<?= $id ?>">
        <button class="btn btn-outline-dark"<?= $preview ? ' disabled' : '' ?>><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Cofnij prośbę o odwołanie</button></form>
      <?php elseif ($planned): ?>
      <?php $lbl = $l['course_name'] . ', ' . portal_date($l['lesson_date']) . ($hours !== '' ? ', ' . $hours : ''); ?>
      <div class="d-flex flex-wrap gap-2 mt-2">
        <button type="button" class="btn btn-outline-dark" data-pu-dialog="dc<?= $id ?>" aria-haspopup="dialog"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Odwołaj<span class="visually-hidden"> zajęcia <?= h($lbl) ?></span></button>
        <?php if (!$l['resch']): ?><button type="button" class="btn btn-outline-dark" data-pu-dialog="dm<?= $id ?>" aria-haspopup="dialog"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Przesuń<span class="visually-hidden"> zajęcia <?= h($lbl) ?></span></button><?php endif; ?>
      </div>
      <dialog class="pu-dialog" id="dc<?= $id ?>" aria-labelledby="dch<?= $id ?>" aria-describedby="dcd<?= $id ?>">
        <form method="post"><?= portal_csrf_field() ?><input type="hidden" name="op" value="cancel"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="session_id" value="<?= $id ?>">
          <h2 class="h4" id="dch<?= $id ?>">Odwołaj zajęcia</h2>
          <p class="fw-semibold mb-1"><?= h($lbl) ?></p>
          <p id="dcd<?= $id ?>">Prośba trafi do prowadzącego. Gdy ją potwierdzi, te zajęcia nie wliczą się do opłat.</p>
          <label class="form-label fw-semibold" for="cr<?= $id ?>">Dlaczego nie możesz przyjść? <span class="pu-muted fw-normal">(wymagane)</span></label>
          <textarea class="form-control" id="cr<?= $id ?>" name="reason" rows="3" required></textarea>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>>Wyślij prośbę o odwołanie</button>
            <button type="button" class="btn btn-outline-dark" data-pu-close>Anuluj</button>
          </div>
        </form>
      </dialog>
      <?php if (!$l['resch']): ?>
      <dialog class="pu-dialog" id="dm<?= $id ?>" aria-labelledby="dmh<?= $id ?>" aria-describedby="dmd<?= $id ?>">
        <form method="post"><?= portal_csrf_field() ?><input type="hidden" name="op" value="move"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="session_id" value="<?= $id ?>">
          <h2 class="h4" id="dmh<?= $id ?>">Przesuń zajęcia</h2>
          <p class="fw-semibold mb-1"><?= h($lbl) ?></p>
          <p id="dmd<?= $id ?>">Zaproponuj nowy termin. Zajęcia przesuną się dopiero, gdy prowadzący się zgodzi.</p>
          <fieldset><legend class="fs-6 fw-semibold">Nowy termin</legend>
          <div class="row g-2">
            <div class="col-sm-6"><label class="form-label" for="md<?= $id ?>">Dzień <span class="pu-muted">(wymagane)</span></label><input class="form-control" type="date" id="md<?= $id ?>" name="lesson_date" min="<?= $today ?>" value="<?= h($l['lesson_date']) ?>" required></div>
            <div class="col-6 col-sm-3"><label class="form-label" for="mf<?= $id ?>">Od</label><input class="form-control" type="time" id="mf<?= $id ?>" name="time_from" value="<?= h(substr((string)$l['time_from'], 0, 5)) ?>"></div>
            <div class="col-6 col-sm-3"><label class="form-label" for="mt<?= $id ?>">Do</label><input class="form-control" type="time" id="mt<?= $id ?>" name="time_to" value="<?= h(substr((string)$l['time_to'], 0, 5)) ?>"></div>
          </div></fieldset>
          <label class="form-label mt-2" for="mr<?= $id ?>">Wiadomość do prowadzącego (nieobowiązkowa)</label>
          <textarea class="form-control" id="mr<?= $id ?>" name="reason" rows="2"></textarea>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>>Wyślij propozycję</button>
            <button type="button" class="btn btn-outline-dark" data-pu-close>Anuluj</button>
          </div>
        </form>
      </dialog>
      <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </article>
<?php };

/** Formularz oddania / poprawy zadania. */
$hwForm = function (array $h, bool $fix) use ($preview, $kid) {
    $hid = (int)$h['id']; ?>
      <details><summary><i class="bi bi-<?= $fix ? 'pencil' : 'upload' ?>" aria-hidden="true"></i><?= $fix ? 'Popraw odpowiedź' : 'Oddaj zadanie' ?><span class="visually-hidden">: <?= h($h['title']) ?></span></summary>
        <form method="post" enctype="multipart/form-data"><?= portal_csrf_field() ?><input type="hidden" name="op" value="homework"><input type="hidden" name="k" value="<?= $kid ?>"><input type="hidden" name="homework_id" value="<?= $hid ?>">
          <label class="form-label fw-semibold" for="hb<?= $hid ?>">Twoja odpowiedź</label>
          <textarea class="form-control" id="hb<?= $hid ?>" name="body" rows="4"><?= $fix ? h($h['sub_body']) : '' ?></textarea>
          <label class="form-label fw-semibold mt-2" for="hf<?= $hid ?>"><?= $fix ? 'Nowy plik (zastąpi poprzedni)' : 'Plik (nieobowiązkowy, do 25 MB)' ?></label>
          <input class="form-control" type="file" id="hf<?= $hid ?>" name="file" accept=".<?= h(implode(',.', k30_ti_homework_allowed_ext())) ?>" aria-describedby="hd<?= $hid ?>">
          <p class="form-text" id="hd<?= $hid ?>">Wpisz odpowiedź, dołącz plik albo jedno i drugie.</p>
          <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?>><?= $fix ? 'Zapisz poprawkę' : 'Oddaj zadanie' ?></button></form>
      </details>
<?php };

if ($w === 'start'): ?>
  <section class="mb-4" aria-labelledby="hNext"><h2 class="h5" id="hNext">Najbliższe zajęcia</h2>
  <?php if ($active): $lessonCard($active[0], true); ?>
    <p class="mt-2"><a href="<?= h($self('lekcje')) ?>">Wszystkie lekcje i zmiany terminów</a></p>
  <?php else: ?><p class="pu-muted">Nie masz zaplanowanych zajęć w najbliższych dwóch miesiącach.</p><?php endif; ?>
  </section>

  <section class="mb-4" aria-labelledby="hTodo"><h2 class="h5" id="hTodo">Zadania do oddania</h2>
  <?php if ($hwTodo): ?>
    <ul class="list-unstyled mb-2">
    <?php foreach (array_slice($hwTodo, 0, 3) as $h): ?>
      <li class="pu-card mb-2"><a href="<?= h($self('zadania')) ?>#z<?= (int)$h['id'] ?>"><strong><?= h($h['title'] ?: 'Zadanie') ?></strong></a>
        <span class="d-block pu-muted small"><?= h($h['course_name']) ?><?= !empty($h['due_at']) ? ' · oddaj do ' . h(date('d.m.Y, H:i', strtotime((string)$h['due_at']))) : '' ?></span></li>
    <?php endforeach; ?>
    </ul>
    <?php if (count($hwTodo) > 3): ?><p><a href="<?= h($self('zadania')) ?>">Wszystkie zadania domowe</a></p><?php endif; ?>
  <?php else: ?><p class="pu-muted">Wszystko oddane. Nie masz zadań do zrobienia.</p><?php endif; ?>
  </section>

  <section aria-labelledby="hMore"><h2 class="h5" id="hMore">Na skróty</h2>
  <ul class="pu-tiles">
    <li><a class="pu-tile" href="<?= h($self('lekcje')) ?>"><i class="bi bi-calendar2-x" aria-hidden="true"></i><span><strong>Odwołaj lub przesuń zajęcia</strong><small>Prośba trafi do prowadzącego.</small></span></a></li>
    <li><a class="pu-tile" href="<?= h($self('materialy')) ?>"><i class="bi bi-folder2-open" aria-hidden="true"></i><span><strong>Materiały</strong><small>Pliki i linki od prowadzących.</small></span></a></li>
    <?php // Dysk w chmurze dla kursantów (ownCloud): aktywacja i dostęp w zakładce panel.php?tab=dysk
    $_ocAcc = null; foreach ($accounts as $_a) if ((int)$_a['client_id'] === $kid) { $_ocAcc = $_a; break; }
    try { require_once dirname(__DIR__) . '/includes/owncloud.php'; $_ocOn = $_ocAcc && owncloud_enabled() && owncloud_admin_configured(); } catch (\Throwable $e) { $_ocOn = false; }
    if ($_ocOn): $_ocUser = (string)(db_one("SELECT owncloud_username FROM k30_ti_student_accounts WHERE id=?", [(int)$_ocAcc['id']])['owncloud_username'] ?? ''); ?>
    <li><a class="pu-tile" href="<?= h(crm_portal_url('panel.php?tab=dysk&a=' . (int)$_ocAcc['id'])) ?>"><i class="bi bi-cloud<?= $_ocUser === '' ? '-plus' : '' ?>" aria-hidden="true"></i><span>
      <?php if ($_ocUser === ''): ?><strong>Aktywuj dysk w chmurze</strong><small>Miejsce na Twoje pliki. Konto założysz jednym przyciskiem.</small>
      <?php else: ?><strong>Mój dysk w chmurze</strong><small>Login: <?= h($_ocUser) ?>. Tu zresetujesz też hasło.</small><?php endif; ?>
    </span></a></li>
    <?php endif; ?>
  </ul>
  </section>

<?php elseif ($w === 'lekcje' || $w === 'zadania'):
  // Te same dane co panel kursanta (portal_ti_env), własny układ kart z Alpine.js: _lekcje_view.php, _zadania_view.php
  $_acc = null; foreach ($accounts as $_a) if ((int)$_a['client_id'] === $kid) { $_acc = $_a; break; }
  $_SESSION['portal_ti_k'] = $kid;
  if ($_acc) {
      extract(portal_ti_env($kid, $_acc, $w));
      include __DIR__ . ($w === 'lekcje' ? '/_lekcje_view.php' : '/_zadania_view.php');
  }
?>
<?php elseif ($w === 'oceny'): include __DIR__ . '/_oceny_view.php'; ?>
<?php elseif ($w === 'frekwencja'): include __DIR__ . '/_frekwencja_view.php'; ?>
<?php elseif ($w === 'rozliczenia'): include __DIR__ . '/_rozliczenia_view.php'; ?>
<?php elseif ($w === 'uslugi'): include __DIR__ . '/_uslugi_view.php'; ?>
<?php else: /* materialy */
  $byCourse = [];
  foreach ($materials as $m) $byCourse[(string)$m['course_name']][] = $m;
  if (!$materials): ?><p class="pu-muted">Prowadzący nie dodali jeszcze materiałów.</p><?php else: $puSearch('Szukaj w materiałach', '#puMat li.pu-card'); endif; ?>
  <div id="puMat">
  <?php foreach ($byCourse as $course => $list): $hid = 'm' . substr(md5($course), 0, 8); ?>
  <section class="mb-4" data-pu-group aria-labelledby="<?= $hid ?>"><h2 class="h5" id="<?= $hid ?>"><?= h($course) ?></h2>
    <ul class="list-unstyled">
    <?php foreach ($list as $m): $url = trim((string)$m['url']); ?>
      <li class="pu-card mb-2"><div class="d-flex gap-3 align-items-start">
        <i class="bi bi-<?= h(k30_ti_material_type_icon((string)$m['type'])) ?> fs-4" style="color:var(--pu-blue-d)" aria-hidden="true"></i>
        <div><strong><?= h($m['title'] ?: k30_ti_material_type_label((string)$m['type'])) ?></strong>
          <span class="d-block pu-muted small"><?= h(k30_ti_material_type_label((string)$m['type'])) ?><?= !empty($m['session_date']) ? ' · lekcja ' . h(portal_date($m['session_date'])) . (trim((string)$m['session_topic']) !== '' ? ', ' . h($m['session_topic']) : '') : '' ?></span>
          <?php if (trim((string)$m['description']) !== ''): ?><p class="mb-1 mt-1 pu-pre"><?= h($m['description']) ?></p><?php endif; ?>
          <?php if ($url !== '' && preg_match('~^https?://~i', $url)): ?><a class="me-3" href="<?= h($url) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Otwórz<span class="visually-hidden"> <?= h($m['title']) ?> (nowa karta)</span></a><?php endif; ?>
          <?php if ((string)$m['attach_path'] !== ''): ?><a href="<?= h($fileUrl('material', (int)$m['id'])) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz: <?= h($m['attach_name']) ?></a><?php endif; ?>
        </div></div></li>
    <?php endforeach; ?>
    </ul>
  </section>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php portal_page_end();
