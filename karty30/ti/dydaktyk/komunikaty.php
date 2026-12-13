<?php
/**
 * karty30/ti/dydaktyk/komunikaty.php — „Komunikaty do grupy” w widoku „portal” (2026-12-05).
 * Jedna wiadomość do wszystkich aktywnych kursantów grupy: każdy dostaje ją w Wiadomościach (panel kursanta / Portal
 * beneficjenta) z powiadomieniem jak przy zwykłej wiadomości (ti_msg_broadcast → ti_msg_post_to_student) oraz SMS
 * do każdego beneficjenta (szablon ti_group_message, niezależnie od jego ustawień powiadomień). Odpowiedzi
 * wracają jako osobne rozmowy w zakładce Wiadomości. Wysyłka wymaga potwierdzenia. Pod formularzem — wysłane komunikaty.
 * Nie korzysta z ogłoszeń placówki (k30_ti_notices): te idą e-mailem do wszystkich, a portal pokazuje tylko ogólne.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
require_once dirname(__DIR__, 3) . '/includes/ti_messages.php';
[$me, $uid, $courses, $cur] = dyd_pf_boot('wiadomosci');

/** Aktywne konta kursantów grupy (do nich idzie komunikat). */
function dyd_pf_group_accounts(int $courseId): array {
    return db_all(
        "SELECT DISTINCT a.id, COALESCE(cl.name, a.login) AS name FROM k30_ti_student_accounts a
         JOIN k30_ti_enrollments e ON e.client_id=a.client_id AND e.course_id=? AND e.status='active'
         LEFT JOIN k30_clients cl ON cl.id=a.client_id
         WHERE COALESCE(a.is_active,1)=1 ORDER BY name", [$courseId]);
}

/** Aktywni prowadzący (kierownik → wszyscy): konto aktywne, prowadzi otwartą grupę, bez prowadzących zastępczych (wakat/DUU). */
function dyd_pf_active_instructors(int $exceptUid): array {
    return db_all(
        "SELECT DISTINCT u.id, u.name FROM users u JOIN k30_ti_courses c ON c.instructor_id=u.id
          WHERE COALESCE(u.is_active,1)=1 AND COALESCE(u.ti_placeholder_instructor,'')='' AND u.id<>?
            AND COALESCE(c.status,'') NOT IN ('cancelled','archived') AND (c.closed_at IS NULL OR c.closed_at='')
          ORDER BY u.name COLLATE NOCASE", [$exceptUid]);
}
$isStaff = dyd_is_staff();
$errI = '';
if ($isStaff && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_target'] ?? '') === 'instructors') {
    dyd_token_check();
    $sI = trim((string)($_POST['subject'] ?? '')); $bI = trim((string)($_POST['body'] ?? ''));
    $ins = dyd_pf_active_instructors($uid);
    if ($sI === '' || $bI === '') $errI = 'Wpisz temat i treść wiadomości.';
    elseif (empty($_POST['confirm'])) $errI = 'Zaznacz potwierdzenie, że wiadomość ma trafić do wszystkich prowadzących.';
    elseif (!$ins) $errI = 'Nie ma aktywnych prowadzących.';
    else {
        $n = ti_admin_msg_broadcast_to_instructors(array_column($ins, 'id'), mb_substr($sI, 0, 200), nl2br(h($bI)), (string)($me['name'] ?? 'Kierownik'));
        if (function_exists('audit_log')) audit_log('ti.instructors_message', ['recipients' => $n, 'subject' => $sI], $uid ?: null);
        flash_set('success', 'Wiadomość wysłana do ' . $n . ' ' . ($n === 1 ? 'prowadzącego' : 'prowadzących') . '.');
        header('Location: komunikaty.php'); exit;
    }
}

$err = '';
$subject = trim((string)($_POST['subject'] ?? ''));
$body = trim((string)($_POST['body'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_target'] ?? '') !== 'instructors') {
    dyd_token_check();
    $cid = (int)($_POST['course_id'] ?? 0);
    $ownIds = array_map(fn($c) => (int)$c['id'], $courses);
    if (!in_array($cid, $ownIds, true)) { http_response_code(403); exit('Brak uprawnień do tej grupy.'); }
    if (function_exists('ti_course_closed') && ti_course_closed($cid)) $err = 'Grupa jest zamknięta — nie można do niej pisać.';
    elseif ($subject === '' || $body === '') $err = 'Wpisz temat i treść komunikatu.';
    elseif (empty($_POST['confirm'])) $err = 'Zaznacz potwierdzenie, że komunikat ma trafić do całej grupy.';
    else {
        $acc = dyd_pf_group_accounts($cid);
        if (!$acc) $err = 'W grupie nie ma kursantów z kontem w panelu.';
        else {
            $n = ti_msg_broadcast(array_column($acc, 'id'), mb_substr($subject, 0, 200), nl2br(h($body)), $uid, (string)($me['name'] ?? 'Prowadzący'),
                (string)(array_column($courses, 'name', 'id')[$cid] ?? ''));   // nazwa grupy → SMS do każdego beneficjenta
            if (function_exists('audit_log')) audit_log('ti.group_message', ['course_id' => $cid, 'recipients' => $n, 'subject' => $subject], $uid ?: null);
            flash_set('success', 'Komunikat wysłany do ' . $n . ' ' . ($n === 1 ? 'kursanta' : 'kursantów') . '.');
            header('Location: komunikaty.php?course=' . $cid); exit;
        }
    }
    $cur = $cid;
}

$acc = $cur ? dyd_pf_group_accounts($cur) : [];
$history = [];
if ($cur && $acc) {
    $in = implode(',', array_map('intval', array_column($acc, 'id')));
    $history = db_all(
        "SELECT subject, substr(created_at,1,16) AS at, MIN(body) AS body, COUNT(*) AS n FROM k30_ti_messages
         WHERE sender='staff' AND sender_user_id=? AND student_id IN ($in)
         GROUP BY subject, substr(created_at,1,16) HAVING COUNT(*) > 1 ORDER BY at DESC LIMIT 20", [$uid]);
}

dyd_pf_begin($me, 'Komunikaty do grupy');
if ($isStaff): $insAll = dyd_pf_active_instructors($uid); ?>
<details class="pu-card mb-4"<?= $errI !== '' ? ' open' : '' ?>>
  <summary class="h5 fw-bold mb-0"><i class="bi bi-people me-2" aria-hidden="true"></i>Wiadomość do wszystkich prowadzących (<?= count($insAll) ?>)</summary>
  <?php if ($errI !== ''): ?><div class="alert alert-danger mt-3" role="alert"><?= h($errI) ?></div><?php endif; ?>
  <p class="pu-muted mt-3">Każdy prowadzący aktywnej grupy dostanie wiadomość w Wiadomościach (rozmowa z kierownikiem) i e-mailem. Odpowiedzi przyjdą do kierownictwa jak zwykłe wiadomości od prowadzących.</p>
  <?php if ($insAll): ?>
  <form method="post" action="komunikaty.php">
    <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>">
    <input type="hidden" name="_target" value="instructors">
    <div class="mb-3"><label class="form-label fw-semibold" for="pf-i-s">Temat</label>
      <input class="form-control" id="pf-i-s" name="subject" required maxlength="200" value="<?= $errI !== '' ? h($_POST['subject'] ?? '') : '' ?>"></div>
    <div class="mb-3"><label class="form-label fw-semibold" for="pf-i-b">Treść</label>
      <textarea class="form-control" id="pf-i-b" name="body" rows="5" required><?= $errI !== '' ? h($_POST['body'] ?? '') : '' ?></textarea></div>
    <details class="mb-3"><summary>Kto dostanie wiadomość (<?= count($insAll) ?>)</summary>
      <ul class="mt-2 mb-0"><?php foreach ($insAll as $a): ?><li><?= h($a['name']) ?></li><?php endforeach; ?></ul></details>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="pf-i-c" required>
      <label class="form-check-label" for="pf-i-c">Wyślij do wszystkich prowadzących (<?= count($insAll) ?>)</label></div>
    <button class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij do prowadzących</button>
  </form>
  <?php else: ?><p class="mb-0">Nie ma aktywnych prowadzących.</p><?php endif; ?>
</details>
<?php endif;
if (!$courses) { echo dyd_pf_no_courses(); dyd_pf_end(); exit; }
echo dyd_pf_course_form($courses, $cur, 'komunikaty.php');
if ($err !== ''): ?><div class="alert alert-danger" role="alert"><?= h($err) ?></div><?php endif; ?>
<section class="pu-card mb-4" aria-labelledby="pf-k-h">
  <h2 class="h5 fw-bold" id="pf-k-h">Nowy komunikat</h2>
  <?php if (!$acc): ?>
  <p class="mb-0">W tej grupie nie ma kursantów z kontem w panelu, więc nie ma do kogo wysłać komunikatu.</p>
  <?php else: ?>
  <p class="pu-muted">Komunikat dostanie <?= count($acc) ?> <?= count($acc) === 1 ? 'osoba' : 'osób' ?> z grupy, każda w swoich Wiadomościach, a do tego SMS-em informację o nowym komunikacie. Odpowiedzi zobaczysz w zakładce <a href="index.php?tab=wiadomosci">Wiadomości</a>.</p>
  <form method="post" action="komunikaty.php?course=<?= (int)$cur ?>">
    <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>">
    <input type="hidden" name="course_id" value="<?= (int)$cur ?>">
    <div class="mb-3"><label class="form-label fw-semibold" for="pf-k-s">Temat</label>
      <input class="form-control" id="pf-k-s" name="subject" required maxlength="200" value="<?= h($subject) ?>"></div>
    <div class="mb-3"><label class="form-label fw-semibold" for="pf-k-b">Treść</label>
      <textarea class="form-control" id="pf-k-b" name="body" rows="6" required><?= h($body) ?></textarea></div>
    <details class="mb-3"><summary>Kto dostanie komunikat (<?= count($acc) ?>)</summary>
      <ul class="mt-2 mb-0"><?php foreach ($acc as $a): ?><li><?= h($a['name']) ?></li><?php endforeach; ?></ul></details>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="pf-k-c" required>
      <label class="form-check-label" for="pf-k-c">Wyślij do całej grupy (<?= count($acc) ?> <?= count($acc) === 1 ? 'osoba' : 'osób' ?>)</label></div>
    <button class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij komunikat</button>
  </form>
  <?php endif; ?>
</section>
<h2 class="h5 fw-bold">Wysłane komunikaty</h2>
<?php if (!$history): ?>
<div class="pu-card"><p class="mb-0">Do tej grupy nie wysłano jeszcze komunikatów.</p></div>
<?php else: foreach ($history as $m): ?>
<article class="pu-lcard pu-l-done">
  <div class="pu-lcard-main">
    <div class="pu-lcard-date"><?= h(date('d.m.Y H:i', strtotime((string)$m['at']))) ?> · do <?= (int)$m['n'] ?> osób</div>
    <h3 class="pu-lcard-title"><?= h($m['subject'] !== '' ? $m['subject'] : 'Bez tematu') ?></h3>
    <div class="pu-clip-on"><?= ti_msg_sanitize_html((string)$m['body']) ?></div>
  </div>
</article>
<?php endforeach; endif; ?>
<?php dyd_pf_end();
