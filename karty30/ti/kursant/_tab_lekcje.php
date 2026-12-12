<?php
/**
 * karty30/ti/kursant/_tab_lekcje.php — zakładka „Moje lekcje” panelu kursanta (wydzielona z index.php 2026-12-03).
 * Ten sam widok włącza Portal beneficjenta (uczestnik/kursant.php?w=lekcje, $KP_PORTAL = true): linki do plików
 * panelu (PDF, Word, Excel, plan tygodniowy) są tam ukryte, formularze wysyłają się na bieżący adres portalu.
 * Zmienne z index.php: $student, $lessons, $homeworks_student, $vlab_token, $KUR_UI, $KUR_SIMPLE, $months_pl,
 * $courses, $total_lessons, $attended_count, $pct, $fr_counts, $active_enroll_count, $cal_https, $cal_webcal, $cal_gcal.
 */
  // ── Mini-kalendarz — dane ────────────────────────────────────────────────
  $cal_month = (int)($_GET['cal_m'] ?? date('n'));
  $cal_year  = (int)($_GET['cal_y'] ?? date('Y'));
  if ($cal_month < 1)  { $cal_month = 12; $cal_year--; }
  if ($cal_month > 12) { $cal_month = 1;  $cal_year++; }
  $cal_first = mktime(0, 0, 0, $cal_month, 1, $cal_year);
  $cal_days  = (int)date('t', $cal_first);
  try {
      $cal_lessons_raw = db_all(
          "SELECT s.lesson_date, CASE WHEN a.attended=1 THEN s.status ELSE 'absent' END AS status
           FROM k30_ti_sessions s
           JOIN k30_ti_enrollments e ON e.course_id=s.course_id AND e.client_id=?
           LEFT JOIN k30_ti_attendance a ON a.session_id=s.id AND a.client_id=?
           WHERE s.lesson_date LIKE ?",
          [(int)$student['client_id'], (int)$student['client_id'], sprintf('%04d-%02d-%%', $cal_year, $cal_month)]
      );
  } catch (\Throwable $e) { $cal_lessons_raw = []; }
  $cal_by_day = [];
  foreach ($cal_lessons_raw as $r) {
      $d = (int)substr($r['lesson_date'], 8, 2);
      $cal_by_day[$d][] = $r['status'];
  }
  // Nawigacja miesiąc poprzedni / następny
  $cal_prev_m = $cal_month - 1; $cal_prev_y = $cal_year;
  if ($cal_prev_m < 1) { $cal_prev_m = 12; $cal_prev_y--; }
  $cal_next_m = $cal_month + 1; $cal_next_y = $cal_year;
  if ($cal_next_m > 12) { $cal_next_m = 1; $cal_next_y++; }
  $months_pl_long = [1=>'Styczeń',2=>'Luty',3=>'Marzec',4=>'Kwiecień',5=>'Maj',6=>'Czerwiec',
                     7=>'Lipiec',8=>'Sierpień',9=>'Wrzesień',10=>'Październik',11=>'Listopad',12=>'Grudzień'];
?>

  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <h1 class="h5 fw-bold mb-0">Moje lekcje</h1>
    <?php if ($KUR_UI === 'alt'): /* widok alternatywny: pobieranie i drukowanie w jednym rozwijanym przycisku */ ?>
    <div class="kp-mikrokafle w-100" role="group" aria-label="Statystyki, pobieranie i drukowanie">
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#kpStatyModal">
        <i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i>Statystyki
      </button>
    <?php else: ?>
    <div class="ms-auto d-flex gap-2">
    <?php endif; ?>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#kpCalSubModal">
        <i class="bi bi-calendar-check me-1" aria-hidden="true"></i>Subskrybuj / pobierz
      </button>
      <?php if (empty($KP_PORTAL)): /* w Portalu beneficjenta bez plików panelu (wymagają sesji panelu kursanta) */ ?>
      <a href="lessons_pdf.php" class="btn btn-sm btn-outline-secondary" target="_blank">
        <i class="bi bi-printer me-1" aria-hidden="true"></i>Drukuj
      </a>
      <a href="lessons_pdf.php?all=1" class="btn btn-sm btn-outline-secondary" target="_blank">
        <i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Wszystkie (PDF)
      </a>
      <a href="lessons_export.php?format=docx&amp;all=1" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-file-earmark-word me-1" aria-hidden="true"></i>Harmonogram (Word)
      </a>
      <a href="lessons_export.php?format=xlsx&amp;all=1" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-file-earmark-excel me-1" aria-hidden="true"></i>Harmonogram (Excel)
      </a>
      <a href="plan_librus.php" class="btn btn-sm btn-outline-secondary" target="_blank">
        <i class="bi bi-grid-3x3 me-1" aria-hidden="true"></i>Plan tygodniowy
      </a>
      <?php endif; ?>
    <?php if ($KUR_UI === 'alt'): ?></div><?php else: ?></div><?php endif; ?>
  </div>
  <?php if ($KUR_UI === 'alt'): ?>
  <script>
  // Moje lekcje: lekcje po lewej, przyciski (mikrokafle) i mini-kalendarz po prawej. Przenosi elementy w DOM,
  // więc czytnik ekranu czyta w tej samej kolejności, co widać. Bez JS — układ jednokolumnowy.
  document.addEventListener('DOMContentLoaded', function () {
    var main = document.querySelector('main.kp-lekcje-uklad');
    if (!main || main.querySelector('.kp-lekcje-kolumny')) return;
    var mk = main.querySelector('.kp-mikrokafle');
    if (!mk) return;
    var head = mk.parentElement;
    var reszta = [], n = head.nextElementSibling;
    while (n) { reszta.push(n); n = n.nextElementSibling; }
    var box = document.createElement('div'); box.className = 'kp-lekcje-kolumny';
    var lewa = document.createElement('aside'); lewa.className = 'kp-lekcje-lewa'; lewa.setAttribute('aria-label', 'Narzędzia: statystyki, pobieranie, kalendarz');
    var prawa = document.createElement('div'); prawa.className = 'kp-lekcje-prawa';
    head.after(box); box.appendChild(prawa); box.appendChild(lewa);
    lewa.appendChild(mk);
    var cal = document.getElementById('kpCalCard');
    if (cal) lewa.appendChild(cal);
    reszta.forEach(function (el) { if (el !== cal && el.tagName !== 'SCRIPT') prawa.appendChild(el); });
  });
  </script>
  <?php endif; ?>

  <?php if (isset($_GET['rated'])): ?>
  <div class="alert alert-success alert-dismissible fade show" role="alert">
    <i class="bi bi-check-circle me-1" aria-hidden="true"></i>Dziękujemy za ocenę zajęć!
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php endif; ?>
  <?php if (($_GET['excuse'] ?? '') === 'requested'): ?>
  <div class="alert alert-info alert-dismissible fade show" role="alert">
    <i class="bi bi-file-earmark-medical me-1" aria-hidden="true"></i>Usprawiedliwienie nieobecności zostało wysłane do prowadzącego i czeka na zatwierdzenie.
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php elseif (($_GET['excuse'] ?? '') === 'need_reason'): ?>
  <div class="alert alert-warning alert-dismissible fade show" role="alert">
    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Podaj powód usprawiedliwienia, aby wysłać zgłoszenie.
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php endif; ?>
  <?php if (($_GET['cancel'] ?? '') === 'requested'): ?>
  <div class="alert alert-info alert-dismissible fade show" role="alert">
    <i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Prośba o odwołanie została wysłana do prowadzącego i czeka na potwierdzenie.
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php elseif (($_GET['cancel'] ?? '') === 'withdrawn'): ?>
  <div class="alert alert-secondary alert-dismissible fade show" role="alert">
    <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Prośba o odwołanie została wycofana.
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php elseif (($_GET['cancel'] ?? '') === 'reschedule'): ?>
  <div class="alert alert-info alert-dismissible fade show" role="alert">
    <i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Propozycja nowego terminu została wysłana do prowadzącego i czeka na jego decyzję.
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Zamknij"></button>
  </div>
  <?php endif; ?>

  <?php if ($KUR_UI === 'alt'): /* widok alternatywny: statystyki i wykres w oknie „Statystyki” */ ?>
  <div class="modal fade" id="kpStatyModal" tabindex="-1" aria-labelledby="kpStatyTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title fs-5" id="kpStatyTitle"><i class="bi bi-bar-chart-line me-2" aria-hidden="true"></i>Statystyki zajęć</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij okno"></button>
        </div>
        <div class="modal-body">
  <?php endif; ?>
  <!-- Statystyki -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
      <div class="card h-100"><div class="card-body">
        <div class="fs-3 fw-bold lh-1"><?= $total_lessons ?></div>
        <div class="text-body-secondary small mt-1">Wszystkich lekcji</div>
      </div></div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card h-100"><div class="card-body">
        <div class="fs-3 fw-bold lh-1 text-success"><?= $attended_count ?></div>
        <div class="text-body-secondary small mt-1">Obecności</div>
      </div></div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card h-100"><div class="card-body">
        <div class="fs-3 fw-bold lh-1"><?= $pct ?>%</div>
        <div class="text-body-secondary small mt-1 mb-1">Frekwencja</div>
        <div class="progress" role="progressbar" aria-label="Frekwencja"
             aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" style="height:6px">
          <div class="progress-bar" style="width:<?= $pct ?>%"></div>
        </div>
      </div></div>
    </div>
    <div class="col-6 col-lg-3">
      <div class="card h-100"><div class="card-body">
        <div class="fs-3 fw-bold lh-1"><?= count($courses) ?></div>
        <div class="text-body-secondary small mt-1">Kursów/grup</div>
      </div></div>
    </div>
  </div>

  <?php
  // ── Wykres frekwencji miesięcznej ────────────────────────────────────────
  $_kp_mon_lbl = [1=>'sty',2=>'lut',3=>'mar',4=>'kwi',5=>'maj',6=>'cze',7=>'lip',8=>'sie',9=>'wrz',10=>'paź',11=>'lis',12=>'gru'];
  $_kp_cdata = [];
  foreach ($lessons as $_kl) {
      if (!$fr_counts($_kl)) continue;
      $_kym = substr((string)$_kl['lesson_date'], 0, 7);
      if (!isset($_kp_cdata[$_kym])) $_kp_cdata[$_kym] = ['t' => 0, 'p' => 0];
      $_kp_cdata[$_kym]['t']++;
      if (!empty($_kl['attended'])) $_kp_cdata[$_kym]['p']++;
  }
  ksort($_kp_cdata);
  if (count($_kp_cdata) > 6) $_kp_cdata = array_slice($_kp_cdata, -6, 6, true);
  if ($_kp_cdata):
      $_kn = count($_kp_cdata);
      $kW = 300; $kH = 150;
      $kpL = 30; $kpR = 6; $kpT = 14; $kpB = 26;
      $kaW = $kW - $kpL - $kpR;
      $kaH = $kH - $kpT - $kpB;
      $kbW = ($kaW / $_kn) - 5;
      $kGap = ($kaW - $kbW * $_kn) / ($_kn + 1);
  ?>
  <div class="card mb-4">
    <div class="card-header bg-transparent d-flex align-items-center gap-2 py-2">
      <i class="bi bi-bar-chart-line text-primary" aria-hidden="true"></i>
      <span class="fw-semibold">Frekwencja miesięczna</span>
    </div>
    <div class="card-body py-3 px-3">
      <svg viewBox="0 0 <?= $kW ?> <?= $kH ?>" aria-hidden="true"
           class="w-100 d-block" style="max-height:150px">
        <?php foreach ([0, 50, 100] as $_kg): ?>
        <?php $_kgY = $kpT + $kaH - ($_kg * $kaH / 100); ?>
        <line x1="<?= $kpL ?>" y1="<?= number_format($_kgY,1) ?>" x2="<?= $kW - $kpR ?>" y2="<?= number_format($_kgY,1) ?>"
              stroke="currentColor" stroke-opacity="<?= $_kg === 50 ? '.1' : '.2' ?>" stroke-dasharray="<?= $_kg === 50 ? '3,3' : '0' ?>"/>
        <text x="<?= $kpL - 3 ?>" y="<?= number_format($_kgY + 3.5, 1) ?>" text-anchor="end"
              font-size="8.5" fill="currentColor" opacity=".55"><?= $_kg ?>%</text>
        <?php endforeach; ?>
        <?php $ki = 0; foreach ($_kp_cdata as $_kym => $_km): ?>
        <?php
            $_kpct = $_km['t'] > 0 ? round($_km['p'] / $_km['t'] * 100) : 0;
            $_kbh  = max($_kpct * $kaH / 100, $_kpct > 0 ? 3 : 0);
            $_kbx  = $kpL + $kGap + $ki * ($kbW + $kGap);
            $_kby  = $kpT + $kaH - $_kbh;
            $_kbc  = $_kpct >= 80 ? '#22c55e' : ($_kpct >= 60 ? '#f59e0b' : '#ef4444');
            $_klx  = $_kbx + $kbW / 2;
            $_kymp = explode('-', $_kym);
            $_kml  = ($_kp_mon_lbl[(int)$_kymp[1]] ?? '') . ' \'' . substr($_kymp[0], 2);
        ?>
        <?php if ($_kbh > 0): ?>
        <rect x="<?= number_format($_kbx,1) ?>" y="<?= number_format($_kby,1) ?>"
              width="<?= number_format($kbW,1) ?>" height="<?= number_format($_kbh,1) ?>"
              fill="<?= $_kbc ?>" rx="3" opacity=".85"/>
        <?php endif; ?>
        <text x="<?= number_format($_klx,1) ?>" y="<?= number_format($_kby - 3,1) ?>"
              text-anchor="middle" font-size="9" font-weight="600"
              fill="<?= $_kbc ?>"><?= $_kpct > 0 ? $_kpct . '%' : '' ?></text>
        <text x="<?= number_format($_klx,1) ?>" y="<?= $kH - $kpB + 12 ?>"
              text-anchor="middle" font-size="8.5" fill="currentColor" opacity=".65"><?= h($_kml) ?></text>
        <?php $ki++; endforeach; ?>
      </svg>
      <table class="visually-hidden">
        <caption>Frekwencja miesięczna — dane</caption>
        <thead><tr><th scope="col">Miesiąc</th><th scope="col">Lekcji</th><th scope="col">Obecności</th><th scope="col">Frekwencja</th></tr></thead>
        <tbody>
          <?php foreach ($_kp_cdata as $_kym => $_km): ?>
          <?php $_kpct2 = $_km['t'] > 0 ? round($_km['p'] / $_km['t'] * 100) : 0;
                $_kymp2 = explode('-', $_kym);
                $_kfull = ($_kp_mon_lbl[(int)$_kymp2[1]] ?? '') . ' ' . $_kymp2[0]; ?>
          <tr><th scope="row"><?= h($_kfull) ?></th><td><?= (int)$_km['t'] ?></td><td><?= (int)$_km['p'] ?></td><td><?= $_kpct2 ?>%</td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($KUR_UI === 'alt'): ?>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ── Mini-kalendarz lekcji ──────────────────────────────────────────── -->
  <div class="card mb-4" id="kpCalCard">
    <div class="card-header d-flex align-items-center gap-2 py-2">
      <i class="bi bi-calendar3 text-primary" aria-hidden="true"></i>
      <span class="fw-semibold flex-grow-1"><?= h($months_pl_long[$cal_month]) ?> <?= $cal_year ?></span>
      <a href="?tab=lekcje&cal_m=<?= $cal_prev_m ?>&cal_y=<?= $cal_prev_y ?>" class="btn btn-sm btn-outline-secondary py-0 px-2 kp-cal-nav" aria-label="Poprzedni miesiąc">
        <i class="bi bi-chevron-left" aria-hidden="true"></i>
      </a>
      <a href="?tab=lekcje&cal_m=<?= $cal_next_m ?>&cal_y=<?= $cal_next_y ?>" class="btn btn-sm btn-outline-secondary py-0 px-2 kp-cal-nav" aria-label="Następny miesiąc">
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
      </a>
      <button type="button" id="kpCalToggle" class="btn btn-sm btn-outline-secondary py-0 px-2" aria-expanded="true" aria-controls="kpCalBody" title="Schowaj/pokaż kalendarz">
        <i class="bi bi-chevron-up kp-cal-icon" aria-hidden="true"></i>
      </button>
    </div>
    <div class="card-body p-2" id="kpCalBody">
      <?php
        $cal_dow_first = (int)date('N', $cal_first); // 1=Pon .. 7=Nd
        $today_d = (int)date('d'); $today_m = (int)date('n'); $today_y = (int)date('Y');
        $cal_dow_names = ['Pn','Wt','Śr','Cz','Pt','Sb','Nd'];
        $col = 0;
      ?>
      <table class="kp-mini-cal" aria-label="Kalendarz <?= h($months_pl_long[$cal_month]) ?> <?= $cal_year ?>">
        <thead>
          <tr><?php foreach ($cal_dow_names as $dn): ?><th><?= h($dn) ?></th><?php endforeach; ?></tr>
        </thead>
        <tbody>
          <tr>
          <?php
          // Puste komórki przed pierwszym dniem
          for ($i = 1; $i < $cal_dow_first; $i++, $col++) { echo '<td></td>'; }
          for ($day = 1; $day <= $cal_days; $day++, $col++) {
              if ($col > 0 && $col % 7 === 0) echo '</tr><tr>';
              $is_today = ($day === $today_d && $cal_month === $today_m && $cal_year === $today_y);
              $statuses = $cal_by_day[$day] ?? [];
              echo '<td' . ($is_today ? ' class="cal-today"' : '') . '>';
              echo '<span>' . $day . '</span>';
              if ($statuses) {
                  echo '<div class="d-flex justify-content-center flex-wrap" style="gap:1px;margin-top:2px">';
                  foreach (array_slice($statuses, 0, 3) as $st) {
                      $dotcls = in_array($st, ['held','remote_material'], true) ? 'cal-dot-held'
                              : (in_array($st, ['cancelled','removed','excused'], true) ? 'cal-dot-cancelled' : 'cal-dot-planned');
                      echo '<span class="cal-dot ' . $dotcls . '" aria-hidden="true"></span>';
                  }
                  echo '</div>';
              }
              echo '</td>';
          }
          // Puste komórki do końca wiersza
          $remaining = 7 - ($col % 7);
          if ($remaining < 7) for ($i = 0; $i < $remaining; $i++) echo '<td></td>';
          ?>
          </tr>
        </tbody>
      </table>
      <div class="d-flex gap-3 mt-2 px-1" style="font-size:.72rem">
        <span class="d-flex align-items-center gap-1"><span class="cal-dot cal-dot-held"></span>odbyta</span>
        <span class="d-flex align-items-center gap-1"><span class="cal-dot cal-dot-planned"></span>zaplanowana</span>
        <span class="d-flex align-items-center gap-1"><span class="cal-dot cal-dot-cancelled"></span>odwołana</span>
      </div>
    </div>
  </div>
<script>
(function(){
  var body = document.getElementById('kpCalBody');
  var btn  = document.getElementById('kpCalToggle');
  var icon = btn ? btn.querySelector('.kp-cal-icon') : null;
  var KEY  = 'kp_cal_collapsed';
  function applyState(collapsed){
    if (!body || !btn) return;
    if (collapsed) {
      body.style.display = 'none';
      btn.setAttribute('aria-expanded','false');
      if (icon) { icon.classList.remove('bi-chevron-up'); icon.classList.add('bi-chevron-down'); }
    } else {
      body.style.display = '';
      btn.setAttribute('aria-expanded','true');
      if (icon) { icon.classList.remove('bi-chevron-down'); icon.classList.add('bi-chevron-up'); }
    }
  }
  // Widok alternatywny: kalendarz domyślnie zwinięty (na żądanie), dopóki kursant nie zmieni stanu
  var ZWINIETY_DOMYSLNIE = <?= $KUR_UI === 'alt' ? 'true' : 'false' ?>;
  var zapis = localStorage.getItem(KEY);
  applyState(zapis === null ? ZWINIETY_DOMYSLNIE : zapis === '1');
  if (btn) btn.addEventListener('click', function(){
    var collapsed = localStorage.getItem(KEY) !== '1';
    localStorage.setItem(KEY, collapsed ? '1' : '0');
    applyState(collapsed);
  });
})();
</script>

  <!-- Lista lekcji — zwijane grupy: nadchodzące / minione -->
  <?php
    // Podział lekcji względem dziś (okno ±7 dni):
    //   near     – ostatnie i najbliższe (±7 dni) → zawsze widoczne
    //   up_far   – nadchodzące dalej niż 7 dni → zwinięte
    //   past_far – minione wcześniej niż 7 dni → zwinięte
    $today_ymd = date('Y-m-d');
    $d_soon = date('Y-m-d', strtotime('+7 days'));
    $d_ago  = date('Y-m-d', strtotime('-7 days'));
    $near = $up_far = $past_far = [];
    $cal_by_date = [];                       // widok kalendarza: 'Y-m-d' => [lekcje]
    foreach ($lessons as $l) {
        $ld = (string)($l['lesson_date'] ?? '');
        $cal_by_date[$ld][] = $l;
        if ($ld >= $d_ago && $ld <= $d_soon) $near[] = $l;
        elseif ($ld > $d_soon)               $up_far[] = $l;
        else                                 $past_far[] = $l;
    }
    usort($near,   fn($a, $b) => strcmp((string)$b['lesson_date'], (string)$a['lesson_date'])); // najnowsze na górze
    // Przyszłe lekcje dalej niż 7 dni — najbliższa nadchodząca na górze (rosnąco),
    // nie najdalsza w przyszłości (poprzednia wersja sortowała malejąco jak "near"/"past_far",
    // co dla listy przyszłych zajęć pokazywało najpierw najdalszy termin zamiast najbliższego).
    usort($up_far, fn($a, $b) => strcmp((string)$a['lesson_date'], (string)$b['lesson_date']));
    // $past_far zostaje malejąco (z zapytania) — od najnowszej

    // Zadania domowe podpięte pod konkretną lekcję (session_id => [zadania])
    $hw_by_session = [];
    foreach ($homeworks_student as $hw) { $sid = (int)($hw['session_id'] ?? 0); if ($sid) $hw_by_session[$sid][] = $hw; }

    // Lekcje z oczekującą propozycją zmiany terminu (od tego kursanta) → badge + ukrycie przycisku
    $resch_pending = [];
    foreach (db_all(
        "SELECT session_id, proposed_date, proposed_from FROM k30_ti_reschedule_requests
         WHERE client_id=? AND status='pending'", [(int)$student['client_id']]) as $rp) {
        $resch_pending[(int)$rp['session_id']] = $rp;
    }

    // Wiersz pojedynczej lekcji — współdzielony przez obie grupy
    $lessonRow = function(array $l) use ($months_pl, $vlab_token, $hw_by_session, $resch_pending, $KUR_UI, $KUR_SIMPLE) {
            $d   = new DateTime($l['lesson_date']);
            $dow = ['Nd','Pn','Wt','Śr','Czw','Pt','Sb'][(int)$d->format('w')];
            $enroll_link = trim((string)($l['enrollment_meeting_url'] ?? ''));
            $eff_link = ($l['lesson_method'] ?? '') === 'stacjonarna' ? ''
                      : (trim((string)($l['meeting_url'] ?? '')) !== '' ? $l['meeting_url']
                      : ($enroll_link !== '' ? $enroll_link
                      : (string)($l['course_meeting_url'] ?? '')));
          ?>
          <tr>
            <td class="text-nowrap">
              <span class="text-body-secondary small"><?= $dow ?></span>
              <span class="fw-semibold"><?= $d->format('d') ?></span>
              <span class="text-body-secondary small"><?= $months_pl[(int)$d->format('n')] ?> <?= $d->format('Y') ?></span>
            </td>
            <td class="text-body-secondary small"><?= h($l['course_name']) ?></td>
            <td class="text-nowrap small">
              <?= $l['time_from'] ? h($l['time_from']).'–'.h($l['time_to']) : ((int)$l['duration_min']).' min' ?>
            </td>
            <td style="max-width:240px">
              <?php if ($l['topic']): ?>
              <?= h($l['topic']) ?>
              <?php else: ?><span class="text-body-secondary">—</span><?php endif; ?>
            </td>
            <?php if (!$KUR_SIMPLE): /* kursant uproszczony nie ma zakładki zadań — bez kolumny „Zadanie” */ ?>
            <td style="max-width:220px">
              <?php $lesson_hws = $hw_by_session[(int)$l['id']] ?? [];
                if ($lesson_hws): ?>
              <div class="d-flex flex-column gap-1">
                <?php foreach ($lesson_hws as $lh):
                  $hdone = !empty($lh['sub_id']); $hgraded = ($lh['sub_status'] ?? '') === 'graded';
                  $hcls  = $hgraded ? 'text-bg-success' : ($hdone ? 'text-bg-secondary' : 'text-bg-warning');
                  $hlbl  = $hgraded ? 'ocenione' : ($hdone ? 'oddane' : 'do oddania'); ?>
                <a href="?tab=zadania" class="text-decoration-none small d-flex align-items-center gap-1 flex-wrap" title="<?= h($lh['title']) ?>">
                  <span class="text-body text-break"><?= h($lh['title']) ?></span>
                  <span class="badge <?= $hcls ?>"><?= $hlbl ?></span>
                </a>
                <?php endforeach; ?>
              </div>
              <?php elseif ($l['has_homework'] ?? 0): ?>
              <a href="?tab=zadania" class="badge text-bg-warning text-decoration-none">do oddania</a>
              <?php else: ?><span class="text-body-secondary">—</span><?php endif; ?>
            </td>
            <?php endif; ?>
            <td class="kp-kol-typ">
              <?php if (!empty($l['self_prep_remote'])): ?>
              <span class="badge text-bg-info"><i class="bi bi-laptop me-1" aria-hidden="true"></i>Praca asynchroniczna</span>
              <?php else: ?>
              <span class="badge text-bg-secondary"><i class="bi bi-person-video3 me-1" aria-hidden="true"></i>Lekcja z uczestnikiem</span>
              <?php endif; ?>
              <?php $_sl = $l['lesson_method'] ?? '';
                if ($_sl === 'stacjonarna'): ?>
              <br><small class="text-success"><i class="bi bi-geo-alt-fill me-1" aria-hidden="true"></i>Stacjonarna</small>
              <?php elseif ($_sl === 'zdalna_zoom'): ?>
              <br><small class="text-primary"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Zdalna — Zoom</small>
              <?php elseif ($_sl === 'zdalna_bbb'): ?>
              <br><small class="text-primary"><i class="bi bi-camera-video me-1" aria-hidden="true"></i>Zdalna — BigBlueButton</small>
              <?php elseif ($_sl === 'zdalna_inne'): ?>
              <br><small style="color:#6B21A8"><i class="bi bi-display me-1" aria-hidden="true"></i>Zdalna — Inne</small>
              <?php elseif ($_sl === 'asynchroniczna'): ?>
              <br><small style="color:#0E7490"><i class="bi bi-laptop me-1" aria-hidden="true"></i>We własnym czasie</small>
              <?php endif; ?>
            </td>
            <?php $att_cancelled = (int)($l['att_cancelled'] ?? 0) === 1; $att_pending = (int)($l['att_cancel_pending'] ?? 0) === 1; ?>
            <td class="text-center">
              <?php if ($att_pending): ?>
              <span class="badge kp-st kp-st-czeka" title="<?= h($l['att_cancel_reason'] ?? '') ?>"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Czeka na potwierdzenie</span>
              <?php elseif ($att_cancelled): ?>
              <span class="badge kp-st kp-st-odwolana" title="<?= h($l['att_cancel_reason'] ?? '') ?>"><i class="bi bi-x-octagon me-1" aria-hidden="true"></i>Odwołana</span>
              <?php elseif ((int)($l['course_track_attendance'] ?? 1) === 0): ?>
              <span class="badge kp-st kp-st-szara" title="Kurs bez liczenia frekwencji"><i class="bi bi-dash-circle me-1" aria-hidden="true"></i>Bez frekwencji</span>
              <?php elseif ($l['status'] !== 'held'):
                // Spójne etykiety: wielka litera, ikona + tekst (stan nie tylko kolorem), delikatne tło
                [$lbl, $lcls, $lico] = match ((string)$l['status']) {
                    'planned', 'reserved', 'draft' => ['Planowana', 'kp-st-planowana', 'calendar-event'],
                    'done', 'individual_change'    => ['Zakończona', 'kp-st-zakonczona', 'check2-circle'],
                    'remote_material'              => ['Praca prowadzącego', 'kp-st-szara', 'laptop'],
                    'cancelled', 'removed'         => ['Odwołana', 'kp-st-odwolana', 'x-octagon'],
                    default => [K30_TI_SESSION_STATUSES[$l['status']]['label'] ?? mb_convert_case((string)$l['status'], MB_CASE_TITLE), 'kp-st-szara', 'info-circle'],
                };
              ?>
              <span class="badge kp-st <?= $lcls ?>"><i class="bi bi-<?= $lico ?> me-1" aria-hidden="true"></i><?= h($lbl) ?></span>
              <?php elseif ($l['attended']): ?>
              <span class="badge kp-st kp-st-zakonczona"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Obecny</span>
              <?php else: ?>
              <span class="badge kp-st kp-st-odwolana"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Nieobecny</span>
              <?php endif; ?>
            </td>
            <td class="small text-body-secondary">
              <?php if ($att_cancelled && !empty($l['att_cancel_reason'])): ?>
              <span class="text-danger">Powód odwołania: <?= h(mb_substr($l['att_cancel_reason'],0,60)) ?></span>
              <?php else: ?>
              <?= $l['ind_notes'] ? h(mb_substr($l['ind_notes'],0,60)) : '' ?>
              <?php endif; ?>
            </td>
            <td class="text-end">
              <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
              <?php if ($eff_link !== '' && !$att_cancelled && in_array($l['status'], ['planned','held'], true)): ?>
              <a href="<?= h($eff_link) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-success"
                 title="Dołącz do lekcji online">
                <i class="bi bi-camera-video me-1" aria-hidden="true"></i>Dołącz
              </a>
              <?php endif; ?>
              <?php if ($l['status'] === 'held' && $l['attended'] && !$att_cancelled):
                $has_rating = !empty($l['my_rating']); ?>
              <button type="button" class="btn btn-sm <?= $has_rating ? 'btn-outline-warning' : 'btn-warning' ?>"
                      data-rate-session="<?= (int)$l['id'] ?>"
                      data-rate-value="<?= (int)($l['my_rating'] ?? 0) ?>"
                      data-rate-comment="<?= h($l['my_comment'] ?? '') ?>"
                      data-lesson-label="<?= h($l['course_name'].' — '.$d->format('d.m.Y')) ?>"
                      title="Oceń zajęcia">
                <?php if ($has_rating): ?>
                <i class="bi bi-star-fill me-1" aria-hidden="true"></i><?= (int)$l['my_rating'] ?>/5
                <?php else: ?>
                <i class="bi bi-star me-1" aria-hidden="true"></i>Oceń
                <?php endif; ?>
              </button>
              <?php endif; ?>
              <?php
                $rp = $resch_pending[(int)$l['id']] ?? null;
                if ($l['status'] === 'planned' && $att_pending): ?>
              <!-- Czeka na potwierdzenie odwołania → tylko „Cofnij prośbę" -->
              <form method="post" class="d-inline" onsubmit="return confirm('Wycofać prośbę o odwołanie i potwierdzić udział?')">
                <input type="hidden" name="_token"    value="<?= h($vlab_token) ?>">
                <input type="hidden" name="_op"        value="uncancel_lesson">
                <input type="hidden" name="session_id" value="<?= (int)$l['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary">
                  <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Cofnij prośbę
                </button>
              </form>
              <?php elseif ($l['status'] === 'planned' && !$att_cancelled): ?>
              <!-- Dropdown: Odwołaj / Zaproponuj termin -->
              <?php if ($rp): ?>
              <span class="badge text-bg-info align-self-center" title="Czeka na decyzję prowadzącego">
                <i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Termin: <?= h(date('d.m.Y', strtotime($rp['proposed_date'])) . ($rp['proposed_from'] ? ' '.substr((string)$rp['proposed_from'],0,5) : '')) ?>
              </span>
              <?php endif; ?>
              <?php if ($KUR_UI === 'alt'): /* widok alternatywny: dwa widoczne przyciski zamiast menu „⋯” */ ?>
              <span class="d-inline-flex flex-wrap gap-1 kp-lekcja-akcje">
                <button type="button" class="btn btn-sm btn-outline-danger"
                        data-cancel-session="<?= (int)$l['id'] ?>"
                        data-lesson-label="<?= h($l['course_name'].' — '.$d->format('d.m.Y')) ?>"
                        aria-label="Odwołaj zajęcia: <?= h($l['course_name'].', '.$d->format('d.m.Y')) ?>">
                  <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Odwołaj
                </button>
                <?php if (!$rp): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        data-reschedule-session="<?= (int)$l['id'] ?>"
                        data-lesson-label="<?= h($l['course_name'].' — '.$d->format('d.m.Y')) ?>"
                        data-lesson-date="<?= h((string)$l['lesson_date']) ?>"
                        data-lesson-from="<?= h((string)($l['time_from'] ?? '')) ?>"
                        data-lesson-to="<?= h((string)($l['time_to'] ?? '')) ?>"
                        aria-label="Przesuń zajęcia — zaproponuj inny termin: <?= h($l['course_name'].', '.$d->format('d.m.Y')) ?>">
                  <i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Przesuń
                </button>
                <?php endif; ?>
              </span>
              <?php else: ?>
              <div class="dropdown d-inline-block">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                        data-bs-toggle="dropdown" aria-expanded="false" aria-label="Akcje lekcji">
                  <i class="bi bi-three-dots" aria-hidden="true"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li>
                    <button type="button" class="dropdown-item text-danger"
                            data-cancel-session="<?= (int)$l['id'] ?>"
                            data-lesson-label="<?= h($l['course_name'].' — '.$d->format('d.m.Y')) ?>">
                      <i class="bi bi-x-circle me-2" aria-hidden="true"></i>Odwołaj lekcję
                    </button>
                  </li>
                  <?php if (!$rp): ?>
                  <li>
                    <button type="button" class="dropdown-item"
                            data-reschedule-session="<?= (int)$l['id'] ?>"
                            data-lesson-label="<?= h($l['course_name'].' — '.$d->format('d.m.Y')) ?>"
                            data-lesson-date="<?= h((string)$l['lesson_date']) ?>"
                            data-lesson-from="<?= h((string)($l['time_from'] ?? '')) ?>"
                            data-lesson-to="<?= h((string)($l['time_to'] ?? '')) ?>">
                      <i class="bi bi-calendar2-range me-2" aria-hidden="true"></i>Zaproponuj termin
                    </button>
                  </li>
                  <?php endif; ?>
                </ul>
              </div>
              <?php endif; ?>
              <?php elseif (in_array($l['status'], ['held','individual_change'], true) && !$l['attended'] && !$att_cancelled): ?>
              <?php if ($att_pending): ?>
              <span class="badge text-bg-info align-self-center" title="Usprawiedliwienie oczekuje na decyzję prowadzącego">
                <i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Usprawiedliwienie: czeka
              </span>
              <?php else: ?>
              <form method="post" class="d-inline js-excuse">
                <input type="hidden" name="_token"     value="<?= h($vlab_token) ?>">
                <input type="hidden" name="_op"         value="excuse_absence">
                <input type="hidden" name="session_id"  value="<?= (int)$l['id'] ?>">
                <input type="hidden" name="reason"      class="js-excuse-reason" value="">
                <button type="submit" class="btn btn-sm btn-outline-warning" title="Zgłoś usprawiedliwienie nieobecności">
                  <i class="bi bi-file-earmark-medical me-1" aria-hidden="true"></i>Usprawiedliw
                </button>
              </form>
              <?php endif; ?>
              <?php endif; ?>
              </div>
            </td>
          </tr>
    <?php }; // $lessonRow

    // Tabela lekcji z nagłówkiem — współdzielona przez obie grupy
    $lessonTable = function(array $rows) use ($lessonRow, $KUR_SIMPLE) { ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <caption class="visually-hidden">Lista lekcji z obecnością</caption>
        <thead>
          <tr>
            <th scope="col">Data</th><th scope="col">Kurs</th><th scope="col">Godziny</th>
            <th scope="col">Temat</th><?php if (!$KUR_SIMPLE): ?><th scope="col">Zadanie</th><?php endif; ?><th scope="col" class="kp-kol-typ">Typ lekcji</th>
            <th scope="col" class="text-center">Obecność</th><th scope="col">Uwagi</th>
            <th scope="col" class="text-end">Akcje</th>
          </tr>
        </thead>
        <tbody><?php foreach ($rows as $l) $lessonRow($l); ?></tbody>
      </table>
    </div>
    <?php }; ?>

  <?php if (!$lessons): ?>
  <div class="card"><div class="card-body text-center text-body-secondary py-4">
    <?php if ($active_enroll_count === 0): ?>
    <i class="bi bi-person-x me-1" aria-hidden="true"></i>Nie masz aktywnego zapisu na żaden kurs, dlatego nie ma jeszcze lekcji.
    <span class="d-block mt-1">Jeśli to pomyłka — skontaktuj się z prowadzącym.</span>
    <?php else: ?>
    <i class="bi bi-calendar-x me-1" aria-hidden="true"></i>Twój kurs nie ma jeszcze zaplanowanych lekcji. Pojawią się tutaj, gdy prowadzący je doda.
    <?php endif; ?>
  </div></div>
  <?php else: ?>

  <!-- Pasek narzedzi: widok kalendarza + iCal -->
  <div class="d-flex flex-wrap justify-content-end gap-2 mb-2">
    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#lessonsCalModal">
      <i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Widok kalendarza
    </button>
    <div class="dropdown">
      <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Subskrybuj
      </button>
      <ul class="dropdown-menu dropdown-menu-end" style="min-width:22rem">
        <li><h6 class="dropdown-header">Subskrypcja kalendarza lekcji</h6></li>
        <li>
          <a class="dropdown-item" href="<?= h($cal_gcal) ?>" target="_blank" rel="noopener">
            <i class="bi bi-google me-2" aria-hidden="true"></i>Dodaj do Google Calendar
          </a>
        </li>
        <li>
          <a class="dropdown-item" href="<?= h($cal_webcal) ?>">
            <i class="bi bi-apple me-2" aria-hidden="true"></i>Apple Calendar / Outlook (webcal://)
          </a>
        </li>
        <li><hr class="dropdown-divider"></li>
        <li class="px-3 py-1">
          <label class="form-label small mb-1 text-body-secondary">Adres URL (skopiuj recznie)</label>
          <div class="input-group input-group-sm">
            <input type="text" class="form-control form-control-sm" id="kp-ical-url" value="<?= h($cal_https) ?>" readonly style="font-size:.72rem">
            <button class="btn btn-outline-secondary" type="button" id="kp-ical-copy" title="Kopiuj">
              <i class="bi bi-clipboard" aria-hidden="true"></i>
            </button>
          </div>
        </li>
        <li class="px-3 py-1">
          <form method="post" class="d-inline">
            <input type="hidden" name="_token" value="<?= h($vlab_token) ?>">
            <input type="hidden" name="_op" value="reset_calendar_token">
            <button type="submit" class="btn btn-link btn-sm p-0 text-danger" style="font-size:.78rem"
                    onclick="return confirm('Zresetowac token? Stary link przestanie dzialac.')">
              <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Zresetuj token (uniewa??nij stary link)
            </button>
          </form>
        </li>
      </ul>
    </div>
  </div>
  <script>
  document.getElementById('kp-ical-copy')?.addEventListener('click',function(){
    var inp = document.getElementById('kp-ical-url');
    if (!inp) return;
    navigator.clipboard?.writeText(inp.value).then(function(){
      var btn = document.getElementById('kp-ical-copy');
      if (btn) { btn.innerHTML='<i class="bi bi-check"></i>'; setTimeout(function(){ btn.innerHTML='<i class="bi bi-clipboard"></i>'; },1500); }
    }).catch(function(){ inp.select(); document.execCommand('copy'); });
  });
  </script>

  <!-- Najbliższe (±7 dni) — zawsze widoczne -->
  <?php if (($_GET['akcja'] ?? '') === 'zmien'): ?>
  <div class="alert alert-info d-flex gap-2 mb-2" role="status">
    <i class="bi bi-info-circle flex-shrink-0 mt-1" aria-hidden="true"></i>
    <span>Przy wybranych zajęciach kliknij „Odwołaj” albo „Przesuń”. Prośba trafi do prowadzącego — termin zmieni się dopiero po jego akceptacji. Dalsze terminy znajdziesz w „Nadchodzące później”.</span>
  </div>
  <?php endif; ?>
  <div class="card mb-3" id="najblizsze-lekcje" tabindex="-1">
    <div class="card-header fw-semibold d-flex align-items-center gap-2">
      <i class="bi bi-calendar2-week text-primary" aria-hidden="true"></i><span>Najbliższe lekcje</span>
      <span class="text-body-secondary fw-normal small">(ostatnie i nadchodzące 7 dni)</span>
      <?php if ($near): ?><span class="badge text-bg-secondary ms-auto"><?= count($near) ?></span><?php endif; ?>
    </div>
    <?php if ($near) { $lessonTable($near); } else { ?>
    <div class="card-body text-body-secondary small">Brak lekcji w oknie ±7 dni — rozwiń sekcje poniżej, aby zobaczyć dalsze terminy.</div>
    <?php } ?>
  </div>

  <!-- Nadchodzące dalej niż 7 dni — zwinięte -->
  <?php if ($up_far): ?>
  <details class="card dyd-hw mb-3">
    <summary class="card-header fw-semibold dyd-hw-summary d-flex align-items-center gap-2">
      <i class="bi bi-calendar-plus text-primary" aria-hidden="true"></i><span>Nadchodzące później (ponad 7 dni)</span>
      <span class="badge text-bg-secondary"><?= count($up_far) ?></span>
      <i class="bi bi-chevron-down dyd-hw-chevron ms-auto text-body-secondary" aria-hidden="true"></i>
    </summary>
    <?php $lessonTable($up_far); ?>
  </details>
  <?php endif; ?>

  <!-- Minione wcześniej niż 7 dni — zwinięte -->
  <?php if ($past_far): ?>
  <details class="card dyd-hw">
    <summary class="card-header fw-semibold dyd-hw-summary d-flex align-items-center gap-2">
      <i class="bi bi-clock-history text-body-secondary" aria-hidden="true"></i><span>Minione (wcześniej niż 7 dni)</span>
      <span class="badge text-bg-secondary"><?= count($past_far) ?></span>
      <i class="bi bi-chevron-down dyd-hw-chevron ms-auto text-body-secondary" aria-hidden="true"></i>
    </summary>
    <?php $lessonTable($past_far); ?>
  </details>
  <?php endif; ?>

  <?php
    // ── Widok kalendarza (popup) — miesiące z lekcjami ──────────────────────
    $cal_months = [];
    foreach (array_keys($cal_by_date) as $ld) { if ($ld !== '') $cal_months[substr($ld, 0, 7)] = true; }
    $cal_months = array_keys($cal_months); sort($cal_months);
    $months_full = [1=>'Styczeń',2=>'Luty',3=>'Marzec',4=>'Kwiecień',5=>'Maj',6=>'Czerwiec',
                    7=>'Lipiec',8=>'Sierpień',9=>'Wrzesień',10=>'Październik',11=>'Listopad',12=>'Grudzień'];
    $wd_short = ['Pn','Wt','Śr','Cz','Pt','So','Nd'];
    $wd_full  = ['Poniedziałek','Wtorek','Środa','Czwartek','Piątek','Sobota','Niedziela'];
  ?>
  <div class="modal fade" id="lessonsCalModal" tabindex="-1" aria-labelledby="lessonsCalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title h5" id="lessonsCalTitle"><i class="bi bi-calendar3 me-2" aria-hidden="true"></i>Kalendarz lekcji</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <?php foreach ($cal_months as $ym):
            $year = (int)substr($ym, 0, 4); $mon = (int)substr($ym, 5, 2);
            $first = mktime(0, 0, 0, $mon, 1, $year);
            $daysIn = (int)date('t', $first);
            $startDow = (int)date('N', $first);   // 1=Pn … 7=Nd
          ?>
          <table class="table table-bordered kp-cal mb-4">
            <caption class="fw-semibold text-body mb-1"><?= $months_full[$mon] ?> <?= $year ?></caption>
            <thead><tr>
              <?php foreach ($wd_short as $i => $w): ?><th scope="col" class="text-center small text-body-secondary" abbr="<?= h($wd_full[$i]) ?>"><?= $w ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody><tr>
              <?php
                for ($i = 1; $i < $startDow; $i++) echo '<td class="kp-cal-empty" aria-hidden="true"></td>';
                $col = $startDow - 1;
                for ($day = 1; $day <= $daysIn; $day++):
                    $ymd = sprintf('%04d-%02d-%02d', $year, $mon, $day);
                    $dayLessons = $cal_by_date[$ymd] ?? [];
                    $isToday = $ymd === $today_ymd;
              ?>
              <td class="kp-cal-day<?= $dayLessons ? ' has-lesson' : '' ?><?= $isToday ? ' is-today' : '' ?>"<?= $isToday ? ' aria-current="date"' : '' ?>>
                <div class="kp-cal-num <?= $isToday ? 'fw-bold' : '' ?>"><?= $day ?></div>
                <?php foreach ($dayLessons as $dl):
                  $canc = (string)($dl['status'] ?? '') === 'cancelled' || (int)($dl['att_cancelled'] ?? 0) === 1; ?>
                <div class="kp-cal-ev<?= $canc ? ' cancelled' : '' ?>" title="<?= h(($dl['time_from'] ? substr($dl['time_from'],0,5).' ' : '').($dl['topic'] ?: $dl['course_name'])) ?>">
                  <?php if ($dl['time_from']): ?><span class="fw-semibold"><?= h(substr($dl['time_from'],0,5)) ?></span> <?php endif; ?><?= h($dl['topic'] ?: $dl['course_name']) ?>
                </div>
                <?php endforeach; ?>
              </td>
              <?php
                  $col++;
                  if ($col % 7 === 0 && $day < $daysIn) echo '</tr><tr>';
                endfor;
                while ($col % 7 !== 0) { echo '<td class="kp-cal-empty" aria-hidden="true"></td>'; $col++; }
              ?>
            </tr></tbody>
          </table>
          <?php endforeach; ?>
          <p class="text-body-secondary small mb-0"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Widoczne są miesiące z zaplanowanymi lekcjami; dzisiejszy dzień jest wyróżniony.</p>
        </div>
      </div>
    </div>
  </div>

  <?php endif; ?>

  <p class="text-body-secondary small mt-2">
    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
    Zaplanowaną lekcję możesz poprosić o odwołanie, podając powód — prośba czeka na potwierdzenie prowadzącego. Po potwierdzeniu udział nie jest liczony do ceny.
  </p>

  <!-- Modal: prośba o odwołanie udziału przez beneficjenta -->
  <div class="modal fade" id="cancelLessonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
      <form method="post" class="modal-content">
        <input type="hidden" name="_token"      value="<?= h($vlab_token) ?>">
        <input type="hidden" name="_op"          value="cancel_lesson">
        <input type="hidden" name="session_id"   id="cl_session_id" value="">
        <div class="modal-header">
          <h2 class="modal-title h5"><i class="bi bi-hourglass-split text-warning me-2" aria-hidden="true"></i>Prośba o odwołanie lekcji</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="mb-2">Lekcja: <strong id="cl_lesson_label"></strong></p>
          <p class="text-body-secondary small mb-2">Prośba zostanie wysłana do prowadzącego i będzie czekać na jego potwierdzenie. Po potwierdzeniu udział nie zostanie policzony do ceny. Podaj powód.</p>
          <label class="form-label fw-semibold" for="cl_reason">Powód odwołania</label>
          <textarea class="form-control" id="cl_reason" name="reason" rows="3" required
                    placeholder="np. choroba, kolizja z innymi obowiązkami…"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-warning"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij prośbę o odwołanie</button>
        </div>
      </form>
    </div>
  </div>

  <script>
  (function(){
    var modalEl = document.getElementById('cancelLessonModal');
    if (!modalEl) return;
    document.querySelectorAll('[data-cancel-session]').forEach(function(btn){
      btn.addEventListener('click', function(){
        document.getElementById('cl_session_id').value = btn.getAttribute('data-cancel-session');
        document.getElementById('cl_lesson_label').textContent = btn.getAttribute('data-lesson-label') || '';
        document.getElementById('cl_reason').value = '';
        new bootstrap.Modal(modalEl).show();
      });
    });
  })();
  </script>

  <script>
  // Usprawiedliwienie nieobecności — zapytaj o powód przed wysłaniem
  (function(){
    document.querySelectorAll('form.js-excuse').forEach(function(f){
      f.addEventListener('submit', function(e){
        var input = f.querySelector('.js-excuse-reason');
        if (input && input.value.trim() !== '') return; // powód ustawiony — wyślij
        e.preventDefault();
        var r = window.prompt('Podaj powód usprawiedliwienia nieobecności (np. choroba, wizyta lekarska):');
        if (r === null || r.trim() === '') return;
        input.value = r.trim();
        f.submit();
      });
    });
  })();
  </script>

  <!-- Modal: propozycja nowego terminu lekcji -->
  <div class="modal fade" id="reschedLessonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
      <form method="post" class="modal-content">
        <input type="hidden" name="_token"     value="<?= h($vlab_token) ?>">
        <input type="hidden" name="_op"          value="propose_reschedule">
        <input type="hidden" name="session_id"   id="rs_session_id" value="">
        <div class="modal-header">
          <h2 class="modal-title h5"><i class="bi bi-calendar2-range text-primary me-2" aria-hidden="true"></i>Zaproponuj nowy termin</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="mb-2">Lekcja: <strong id="rs_lesson_label"></strong></p>
          <p class="text-body-secondary small mb-3">Propozycja zostanie wysłana do prowadzącego. Termin zmieni się dopiero po jego akceptacji.</p>
          <div class="mb-3">
            <label class="form-label fw-semibold d-block">Proponowana data</label>
            <input type="hidden" id="rs_date" name="lesson_date" required>
            <div id="rs_calendar" class="ti-term-calendar border rounded"></div>
            <div class="form-text mt-1" id="rs_date_display">Kliknij dzień w kalendarzu, aby wybrać termin.</div>
          </div>
          <div class="row g-2">
            <div class="col-6 mb-2">
              <label class="form-label" for="rs_from">Od <span class="text-body-secondary fw-normal">(opc.)</span></label>
              <input type="time" class="form-control" id="rs_from" name="time_from">
            </div>
            <div class="col-6 mb-2">
              <label class="form-label" for="rs_to">Do <span class="text-body-secondary fw-normal">(opc.)</span></label>
              <input type="time" class="form-control" id="rs_to" name="time_to">
            </div>
          </div>
          <label class="form-label fw-semibold" for="rs_reason">Uzasadnienie <span class="text-body-secondary fw-normal">(opc.)</span></label>
          <textarea class="form-control" id="rs_reason" name="reason" rows="2" maxlength="1000"
                    placeholder="np. kolizja z innymi zajęciami, wizyta lekarska…"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij propozycję</button>
        </div>
      </form>
    </div>
  </div>

  <script>
  (function(){
    var modalEl = document.getElementById('reschedLessonModal');
    if (!modalEl) return;
    var calEl = document.getElementById('rs_calendar');
    var cal = null, pendingDate = '';

    function ensureCalendar() {
      if (cal) return cal;
      cal = new FullCalendar.Calendar(calEl, {
        locale: 'pl', initialView: 'dayGridMonth', height: 'auto', firstDay: 1,
        headerToolbar: { left: 'prev,next today', center: 'title', right: '' },
        buttonText: { today: 'Dziś' },
        dateClick: function (info) { selectDate(info.dateStr); }
      });
      cal.render();
      return cal;
    }

    function selectDate(dateStr) {
      document.getElementById('rs_date').value = dateStr;
      calEl.querySelectorAll('.ti-selected-day').forEach(function (d) { d.classList.remove('ti-selected-day'); });
      var cell = calEl.querySelector('[data-date="' + dateStr + '"]');
      if (cell) cell.classList.add('ti-selected-day');
      var disp = document.getElementById('rs_date_display');
      if (disp) {
        var d = new Date(dateStr + 'T00:00:00');
        disp.textContent = 'Wybrano: ' + d.toLocaleDateString('pl-PL', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
      }
    }

    modalEl.addEventListener('shown.bs.modal', function () {
      var c = ensureCalendar();
      c.updateSize();
      if (pendingDate) { c.gotoDate(pendingDate); selectDate(pendingDate); }
    });

    document.querySelectorAll('[data-reschedule-session]').forEach(function(btn){
      btn.addEventListener('click', function(){
        document.getElementById('rs_session_id').value = btn.getAttribute('data-reschedule-session');
        document.getElementById('rs_lesson_label').textContent = btn.getAttribute('data-lesson-label') || '';
        pendingDate = btn.getAttribute('data-lesson-date') || '';
        document.getElementById('rs_date').value = pendingDate;
        var disp0 = document.getElementById('rs_date_display');
        if (disp0) disp0.textContent = 'Kliknij dzień w kalendarzu, aby wybrać termin.';
        document.getElementById('rs_from').value = (btn.getAttribute('data-lesson-from') || '').slice(0,5);
        document.getElementById('rs_to').value   = (btn.getAttribute('data-lesson-to') || '').slice(0,5);
        document.getElementById('rs_reason').value = '';
        new bootstrap.Modal(modalEl).show();
      });
    });

    modalEl.querySelector('form').addEventListener('submit', function (e) {
      if (!document.getElementById('rs_date').value) {
        e.preventDefault();
        alert('Wybierz proponowaną datę w kalendarzu.');
      }
    });
  })();
  </script>

  <!-- Modal: ocena zajęć (1–5) -->
  <div class="modal fade" id="rateLessonModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
      <form method="post" class="modal-content">
        <input type="hidden" name="_token"     value="<?= h($vlab_token) ?>">
        <input type="hidden" name="_op"         value="rate_lesson">
        <input type="hidden" name="session_id"  id="rl_session_id" value="">
        <input type="hidden" name="rating"      id="rl_rating" value="0">
        <div class="modal-header">
          <h2 class="modal-title h5"><i class="bi bi-star-fill text-warning me-2" aria-hidden="true"></i>Oceń zajęcia</h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="mb-2">Lekcja: <strong id="rl_lesson_label"></strong></p>
          <p class="text-body-secondary small mb-2">Jak oceniasz te zajęcia w skali od 1 do 5?</p>
          <div class="d-flex gap-1 mb-3 fs-2" id="rl_stars" role="radiogroup" aria-label="Ocena w gwiazdkach">
            <?php for ($i=1;$i<=5;$i++): ?>
            <button type="button" class="btn btn-link p-0 text-warning" data-star="<?= $i ?>"
                    aria-label="<?= $i ?> z 5" style="line-height:1;text-decoration:none">
              <i class="bi bi-star" aria-hidden="true"></i>
            </button>
            <?php endfor; ?>
          </div>
          <label class="form-label fw-semibold" for="rl_comment">Komentarz <span class="text-body-secondary fw-normal">(opcjonalnie)</span></label>
          <textarea class="form-control" id="rl_comment" name="comment" rows="3" maxlength="1000"
                    placeholder="Co było dobre, co można poprawić…"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-warning" id="rl_submit" disabled><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zapisz ocenę</button>
        </div>
      </form>
    </div>
  </div>

  <script>
  (function(){
    var modalEl = document.getElementById('rateLessonModal');
    if (!modalEl) return;
    var stars  = modalEl.querySelectorAll('#rl_stars [data-star]');
    var field  = document.getElementById('rl_rating');
    var submit = document.getElementById('rl_submit');
    function paint(v){
      stars.forEach(function(b){
        var on = parseInt(b.getAttribute('data-star'),10) <= v;
        b.querySelector('i').className = on ? 'bi bi-star-fill' : 'bi bi-star';
      });
      field.value = v;
      submit.disabled = !(v >= 1 && v <= 5);
    }
    stars.forEach(function(b){
      b.addEventListener('click', function(){ paint(parseInt(b.getAttribute('data-star'),10)); });
    });
    document.querySelectorAll('[data-rate-session]').forEach(function(btn){
      btn.addEventListener('click', function(){
        document.getElementById('rl_session_id').value = btn.getAttribute('data-rate-session');
        document.getElementById('rl_lesson_label').textContent = btn.getAttribute('data-lesson-label') || '';
        document.getElementById('rl_comment').value = btn.getAttribute('data-rate-comment') || '';
        paint(parseInt(btn.getAttribute('data-rate-value'),10) || 0);
        new bootstrap.Modal(modalEl).show();
      });
    });
  })();
  </script>

