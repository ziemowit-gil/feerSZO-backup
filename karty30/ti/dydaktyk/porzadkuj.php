<?php
/**
 * karty30/ti/dydaktyk/porzadkuj.php — „Uporządkuj zaległości” dla kierownika (2026-12-05).
 * Jednym zatwierdzeniem:
 *  1) przesuwa początek kontroli wpisów (settings.ti_lc_start_date) na 1. dzień bieżącego miesiąca — zaległe wpisy
 *     sprzed tej daty znikają z liczników i list (nic nie jest kasowane; datę zmienisz w Kontroli wpisów → Ustawienia);
 *  2) zamyka (status approved) protokoły miesięczne za poprzednie miesiące w otwartych grupach, także te, których
 *     nikt nie otworzył; zapisuje kopię danych i otwiera następny miesiąc jak zwykłe zatwierdzenie, bez rejestracji w EZD.
 * Zamknięty protokół kierownik może odblokować na karcie protokołu (ti_protocol_unlock).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
require_once dirname(__DIR__, 3) . '/includes/ti_protocols.php';
require_once dirname(__DIR__, 3) . '/modules/ti_lesson_control/logic/lessonControl.php';
[$me, $uid] = dyd_pf_boot('pulpit');
if (!dyd_is_staff()) { http_response_code(403); exit('Ta strona jest tylko dla kierownika.'); }

ti_protocols_migrate();
ti_course_close_migrate();
$curYm = date('Y-m');
$newStart = date('Y-m-01');
$oldStart = LessonControlSettings::startDate();

/** Protokoły miesięczne za poprzednie miesiące do zamknięcia: kurs × miesiąc z odbytą lekcją, otwarta grupa, brak zatwierdzonego. */
function dyd_porz_months(string $curYm): array {
    return db_all(
        "SELECT x.course_id, x.course_name, x.ym, p.id AS protocol_id
           FROM (SELECT s.course_id, c.name AS course_name, strftime('%Y-%m', s.lesson_date) AS ym
                   FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id = s.course_id
                  WHERE s.status IN ('held','individual_change','remote_material')
                    AND (c.closed_at IS NULL OR c.closed_at = '')
                  GROUP BY s.course_id, strftime('%Y-%m', s.lesson_date)) x
           LEFT JOIN k30_ti_protocols p ON p.course_id = x.course_id AND p.year_month = x.ym
          WHERE x.ym < ? AND (p.id IS NULL OR p.status <> 'approved')
          ORDER BY x.ym, x.course_name", [$curYm]);
}
$lcCount = function (string $floor, string $to): int {
    try {
        return (int)(db_one("SELECT COUNT(*) AS n FROM k30_ti_lc_checks WHERE lesson_date >= ? AND lesson_date < ?
            AND (auto_status IN ('BRAK_WPISU','NIEPELNY_WPIS') OR review_status IN ('DO_POPRAWY','ZAKWESTIONOWANY'))", [$floor ?: '0000-01-01', $to])['n'] ?? 0);
    } catch (\Throwable $e) { return 0; }
};

$months = dyd_porz_months($curYm);
$lcHide = ($oldStart === '' || $oldStart < $newStart) ? $lcCount($oldStart, $newStart) : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    dyd_token_check();
    if (empty($_POST['confirm'])) { flash_set('danger', 'Zaznacz potwierdzenie, żeby uporządkować zaległości.'); header('Location: porzadkuj.php'); exit; }
    $byName = (string)($me['name'] ?? 'Kierownik');
    $closed = 0; $skipped = [];
    if ($oldStart === '' || $oldStart < $newStart) LessonControlSettings::set('ti_lc_start_date', $newStart);
    foreach ($months as $m) {
        try {
            $prot = ti_protocol_get_or_create_for_month((int)$m['course_id'], (string)$m['ym']);
            db()->prepare("UPDATE k30_ti_protocols SET status='approved', approved_by=?, approved_name=?, approved_at=datetime('now'),
                note=CASE WHEN note='' THEN ? ELSE note END, updated_at=datetime('now') WHERE id=? AND status<>'approved'")
                ->execute([$uid, $byName, 'Zamknięty przy porządkowaniu zaległości', (int)$prot['id']]);
            $full = ti_protocol_get((int)$prot['id']) ?? $prot;
            try { ti_protocol_snapshot_save($full); } catch (\Throwable $e) { error_log('porzadkuj snapshot: ' . $e->getMessage()); }
            try { ti_protocol_open_next_month($full); } catch (\Throwable $e) { error_log('porzadkuj next month: ' . $e->getMessage()); }
            $closed++;
        } catch (\Throwable $e) {
            $skipped[] = $m['course_name'] . ' ' . $m['ym'] . ': ' . $e->getMessage();
        }
    }
    if (function_exists('audit_log')) audit_log('ti.backlog_cleanup', ['lc_start_old' => $oldStart, 'lc_start_new' => $newStart, 'protocols_closed' => $closed, 'skipped' => $skipped], $uid ?: null);
    flash_set($skipped ? 'warning' : 'success', 'Zaległości uporządkowane: zamknięte protokoły ' . $closed . ', kontrola wpisów od ' . date('d.m.Y', strtotime($newStart)) . '.'
        . ($skipped ? ' Pominięte: ' . implode('; ', array_slice($skipped, 0, 5)) : ''));
    header('Location: index.php?tab=pulpit'); exit;
}

$byYm = [];
foreach ($months as $m) $byYm[$m['ym']][] = $m;
dyd_pf_begin($me, 'Uporządkuj zaległości');
?>
<section class="pu-card mb-4" aria-labelledby="pz-h">
  <h2 class="h5 fw-bold" id="pz-h">Co się stanie</h2>
  <ul>
    <li><strong>Zaległe wpisy:</strong> kontrola wpisów będzie liczona od <?= h(date('d.m.Y', strtotime($newStart))) ?><?= $oldStart ? ' (teraz od ' . h(date('d.m.Y', strtotime($oldStart))) . ')' : '' ?>.
      Z liczników i list zniknie <?= $lcHide ?> <?= $lcHide === 1 ? 'zaległy wpis' : 'zaległych wpisów' ?> sprzed tej daty, u wszystkich prowadzących. Wpisy zostają w dziennikach, a datę zmienisz w <a href="kontrolaWpisow.php">Kontroli wpisów</a>.</li>
    <li><strong>Protokoły:</strong> zostanie zamkniętych <?= count($months) ?> <?= count($months) === 1 ? 'protokół' : 'protokołów' ?> miesięcznych za poprzednie miesiące w otwartych grupach, także tych, których nikt nie otworzył. Protokół za bieżący miesiąc zostaje otwarty. Zamknięty protokół możesz odblokować na jego karcie.</li>
  </ul>
  <?php if (!$months && !$lcHide): ?>
  <p class="mb-0">Nie ma nic do uporządkowania.</p>
  <?php else: ?>
  <form method="post" action="porzadkuj.php">
    <input type="hidden" name="_token" value="<?= h(dyd_token()) ?>">
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="pz-c" required>
      <label class="form-check-label" for="pz-c">Rozumiem: protokoły zostaną zamknięte bez podpisu prowadzących</label></div>
    <button class="btn btn-primary"><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Uporządkuj zaległości</button>
    <a class="btn btn-outline-dark ms-2" href="index.php?tab=pulpit">Anuluj</a>
  </form>
  <?php endif; ?>
</section>
<?php if ($byYm): ?>
<h2 class="h5 fw-bold">Protokoły do zamknięcia</h2>
<?php foreach ($byYm as $ym => $rows): ?>
<details class="pu-card mb-2"><summary class="fw-semibold"><?= h(ti_pdf_month_label($ym)) ?> (<?= count($rows) ?>)</summary>
  <ul class="mt-2 mb-0"><?php foreach ($rows as $r): ?><li><?= h($r['course_name']) ?><?= $r['protocol_id'] ? '' : ' <span class="pu-muted">(nieotwarty)</span>' ?></li><?php endforeach; ?></ul>
</details>
<?php endforeach; endif; ?>
<?php dyd_pf_end();
