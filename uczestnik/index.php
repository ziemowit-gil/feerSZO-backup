<?php
/** uczestnik/index.php — start Portalu beneficjenta: najważniejsze informacje z CRM i TI w jednym miejscu. */
require __DIR__ . '/_boot.php';
$c = portal_require();
$cid = (int)$c['id'];
$ti = crm_portal_section_on('kursant') ? crm_portal_ti($c) : ['courses' => [], 'upcoming' => [], 'accounts' => []];
$acts = crm_portal_section_on('dzialania') ? array_filter(crm_portal_actions($cid), fn($a) => !$a['data_do'] || $a['data_do'] >= date('Y-m-d')) : [];
$cases = crm_portal_section_on('sprawy') ? db_all("SELECT id FROM crm_cases WHERE contact_id=? AND " . crm_case_active_sql(), [$cid]) : [];
$replies = crm_portal_section_on('sprawy') ? (int)(db_one("SELECT COUNT(*) n FROM crm_case_notes n JOIN crm_cases k ON k.id=n.case_id WHERE k.contact_id=? AND n.portal=2 AND n.created_at >= ?", [$cid, date('Y-m-d', strtotime('-14 days'))])['n'] ?? 0) : 0;
portal_page_start('Dzień dobry' . (trim((string)$c['imie']) !== '' ? ', ' . trim((string)$c['imie']) : ''), $c);
?>
<?php
$intro = trim(crm_setting('crm_portal_intro'));
$caseRows = $cases ? db_all("SELECT id, title, status, updated_at FROM crm_cases WHERE contact_id=? AND " . crm_case_active_sql() . " ORDER BY updated_at DESC LIMIT 3", [$cid]) : [];
$coursesOn = array_values(array_filter($ti['courses'], fn($x) => $x['active']));
$MON = [1 => 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
$DOW = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
$rel = function (string $d): string {
    $n = (int)round((strtotime($d) - strtotime(date('Y-m-d'))) / 86400);
    return $n === 0 ? 'dziś' : ($n === 1 ? 'jutro' : ($n > 1 && $n < 7 ? 'za ' . $n . ' dni' : ''));
};
// najbliższe zajęcia pogrupowane po dniach (najwyżej 4 dni)
$days = [];
foreach ($ti['upcoming'] as $u) { $days[(string)$u['lesson_date']][] = $u; if (count($days) > 4) { array_pop($days); break; } }
?>
<section class="pu-card pu-hello mb-4" aria-label="Wstęp">
<?php if ($intro !== ''): ?>
  <div class="pu-hello-lead"><?= nl2br(h($intro)) ?></div>
<?php else: ?>
  <p class="pu-hello-lead mb-1">Tu sprawdzisz swoje zajęcia, zgody i dane, a gdy coś jest niejasne, napiszesz do nas. Odpowie człowiek.</p>
  <details class="pu-hello-more"><summary>Po co jest ten portal</summary>
    <p class="mb-0 mt-2">Każda osoba, z którą działamy, ma prawo wiedzieć, co o niej zapisaliśmy, i decydować, jak się z nią kontaktujemy. Zgodę możesz zmienić w każdej chwili, a my się do tego zastosujemy. Dane poprawisz sam(a), bez pisania próśb i czekania.</p>
  </details>
<?php endif; ?>
<?php if ($ti['accounts'] || $ti['courses']): ?>
  <p class="pu-hello-ti mb-0 mt-2"><i class="bi bi-mortarboard me-2" aria-hidden="true"></i>Jesteś kursantem albo uczestniczysz w szkoleniu, więc ten portal łączy dla Ciebie Panel Kursanta i inne nasze panele w jeden Portal beneficjenta.</p>
<?php endif; ?>
</section>

<?php
// Dokumenty czekające na podpis albo akceptację: okienko raz na sesję portalu (pierwszeństwo przed okienkiem kursanta)
require_once __DIR__ . '/_sign_pending.php';
$waitDocs = !crm_portal_is_preview() && empty($_SESSION['portal']['sign_asked']) ? portal_docs_waiting($c) : [];
if ($waitDocs) { $_SESSION['portal']['sign_asked'] = 1; ?>
<dialog class="pu-dialog" id="puSignDlg" aria-labelledby="puSignDlgH" aria-describedby="puSignDlgD">
  <h2 class="h4" id="puSignDlgH"><i class="bi bi-pen me-2" aria-hidden="true"></i><?= count($waitDocs) === 1 ? 'Dokument czeka na Ciebie' : 'Dokumenty czekają na Ciebie' ?></h2>
  <p id="puSignDlgD"><?= count($waitDocs) === 1 ? 'Jeden dokument czeka na Twój podpis albo akceptację.' : 'Kilka dokumentów czeka na Twój podpis albo akceptację.' ?> Przeczytaj go spokojnie. Podpiszesz kodem z SMS-a albo e-maila.</p>
  <ul class="mb-3">
    <?php foreach (array_slice($waitDocs, 0, 5) as $wd): ?>
    <li><a href="<?= h($wd['href']) ?>"><?= h($wd['title']) ?></a> <span class="pu-muted">(<?= h($wd['type']) ?><?= $wd['due'] !== '' ? ', do ' . portal_date($wd['due']) : '' ?>)</span></li>
    <?php endforeach; ?>
  </ul>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" href="<?= h(count($waitDocs) === 1 ? $waitDocs[0]['href'] : 'dokumenty.php') ?>" autofocus><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= count($waitDocs) === 1 ? 'Otwórz dokument' : 'Przejdź do dokumentów' ?></a>
    <form method="dialog" class="m-0"><button class="btn btn-outline-secondary">Później</button></form>
  </div>
</dialog>
<script>(function(){ var d=document.getElementById('puSignDlg'); if (d && d.showModal) { d.showModal(); } else if (d) { d.setAttribute('open',''); } })();</script>
<?php }
// Kursant TI: po każdym zalogowaniu propozycja przejścia do panelu kursanta (raz na sesję portalu)
$askTi = !$waitDocs && $ti['accounts'] && !crm_portal_is_preview() && empty($_SESSION['portal']['ti_asked']);
if ($askTi) $_SESSION['portal']['ti_asked'] = 1;
if ($askTi): ?>
<dialog class="pu-dialog" id="puTiDlg" aria-labelledby="puTiDlgH" aria-describedby="puTiDlgD">
  <h2 class="h4" id="puTiDlgH"><i class="bi bi-mortarboard me-2" aria-hidden="true"></i>Przejść do panelu kursanta?</h2>
  <p id="puTiDlgD">Masz konto w naszej instytucji szkoleniowej. Lekcje, zadania domowe i materiały masz już tutaj, w menu „Mój kurs”. Oceny, rozliczenia i wiadomości są jeszcze w panelu kursanta. Do 1 stycznia cały panel przeniesiemy do portalu.</p>
  <div class="d-flex flex-wrap gap-2">
    <form method="post" action="kursant.php" class="m-0"><?= portal_csrf_field() ?><input type="hidden" name="op" value="go"><input type="hidden" name="account" value="<?= (int)$ti['accounts'][0]['id'] ?>">
      <button class="btn btn-primary" autofocus><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Przejdź do panelu kursanta</button></form>
    <form method="dialog" class="m-0"><button class="btn btn-outline-secondary">Zostań w portalu</button></form>
  </div>
</dialog>
<script>(function(){ var d=document.getElementById('puTiDlg'); if (d && d.showModal) { d.showModal(); } else if (d) { d.setAttribute('open',''); } })();</script>
<?php endif; ?>

<div class="pu-home">
  <div class="pu-home-main">
  <?php if ($days): $first = $ti['upcoming'][0]; $r0 = $rel((string)$first['lesson_date']); ?>
    <section class="pu-card pu-next mb-4" aria-labelledby="hNext">
      <p class="pu-next-k mb-1" id="hNext"><i class="bi bi-alarm me-1" aria-hidden="true"></i>Następne zajęcia<?= $r0 !== '' ? ' · ' . h($r0) : '' ?></p>
      <p class="pu-next-t mb-1"><?= h($DOW[(int)date('w', strtotime((string)$first['lesson_date']))]) ?>, <?= portal_date($first['lesson_date']) ?><?= $first['time_from'] ? ', godz. ' . h(substr((string)$first['time_from'], 0, 5)) . (trim((string)($first['time_to'] ?? '')) !== '' ? '–' . h(substr((string)$first['time_to'], 0, 5)) : '') : '' ?></p>
      <p class="mb-0"><?= h(portal_group_name((string)$first['name'], $c)) ?><?= $first['topic'] ? ': <strong>' . h((string)$first['topic']) . '</strong>' : '' ?></p>
    </section>

    <section class="pu-card mb-4" aria-labelledby="hUp">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hUp"><i class="bi bi-calendar3 me-2" aria-hidden="true"></i>Najbliższe zajęcia</h2>
        <a href="kursant.php?w=lekcje">Wszystkie lekcje i zmiany terminów</a></div>
      <ol class="pu-agenda">
      <?php foreach ($days as $d => $list): $ts = strtotime($d); $r = $rel($d); ?>
        <li class="pu-agenda-day">
          <p class="pu-agenda-date" aria-hidden="true"><span class="pu-agenda-dn"><?= date('j', $ts) ?></span><span><?= h($MON[(int)date('n', $ts)]) ?></span></p>
          <div class="pu-agenda-body">
            <h3 class="pu-agenda-dow"><?= h($DOW[(int)date('w', $ts)]) ?><span class="visually-hidden">, <?= portal_date($d) ?></span><?= $r !== '' ? ' <span class="pu-agenda-rel">' . h($r) . '</span>' : '' ?></h3>
            <ul class="list-unstyled mb-0">
            <?php foreach ($list as $u): ?>
              <li><span class="pu-agenda-time"><?= $u['time_from'] ? h(substr((string)$u['time_from'], 0, 5)) : '—' ?></span><span><?= h(portal_group_name((string)$u['name'], $c)) ?><?= $u['topic'] ? '<span class="pu-muted">: ' . h((string)$u['topic']) . '</span>' : '' ?></span></li>
            <?php endforeach; ?>
            </ul>
          </div>
        </li>
      <?php endforeach; ?>
      </ol>
    </section>
  <?php endif; ?>

  <?php
  // Komunikaty: z działań (modules/action_comms) i z panelu kursanta (komunikaty placówki TI) — najnowsze, nowe wyróżnione
  $news = [];
  if (crm_portal_section_on('sprawy')) {
      try {
          require_once dirname(__DIR__) . '/modules/action_comms/logic/actionComms.php';
          foreach (action_comms_for_contact((int)$c['id']) as $x) $news[] = ['href' => 'sprawy.php?m=a' . (int)$x['id'], 'title' => (string)$x['title'], 'from' => (string)$x['action_name'], 'date' => (string)$x['created_at'], 'new' => !$x['read_at']];
      } catch (\Throwable $e) {}
      if ($ti['accounts']) {
          try {
              require_once dirname(__DIR__) . '/includes/ti_notices.php';
              $seenTi = [];
              foreach ($ti['accounts'] as $a) foreach (ti_notices_list_for_student((int)$a['id']) as $n) {
                  $nid = (int)$n['id'];
                  if (isset($seenTi[$nid])) { if (!(int)$n['is_read']) $news[$seenTi[$nid]]['new'] = true; continue; }
                  $seenTi[$nid] = count($news);
                  $news[] = ['href' => 'sprawy.php?m=t' . $nid, 'title' => (string)$n['title'], 'from' => 'Instytucja szkoleniowa', 'date' => (string)$n['created_at'], 'new' => !(int)$n['is_read']];
              }
          } catch (\Throwable $e) {}
      }
      usort($news, fn($a, $b) => [$b['new'], $b['date']] <=> [$a['new'], $a['date']]);
  }
  if ($news): ?>
    <section class="pu-card" aria-labelledby="hNews">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hNews"><i class="bi bi-broadcast me-2" aria-hidden="true"></i>Komunikaty</h2>
        <a href="sprawy.php?karta=komunikaty">Wszystkie komunikaty</a></div>
      <ul class="pu-rows">
        <?php foreach (array_slice($news, 0, 4) as $n): ?>
        <li><a class="<?= $n['new'] ? 'fw-bold' : '' ?>" href="<?= h($n['href']) ?>"><?= h($n['title']) ?></a>
          <span class="pu-muted small"><?= $n['new'] ? '<span class="pu-st pu-st-wait me-1">Nowy</span>' : '' ?><?= h($n['from']) ?> · <?= portal_date($n['date']) ?></span></li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <?php if (crm_portal_section_on('sprawy')): ?>
    <section class="pu-card mb-4" aria-labelledby="hCases">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hCases"><i class="bi bi-chat-left-text me-2" aria-hidden="true"></i>Sprawy i wiadomości</h2>
        <a href="sprawy.php">Napisz do nas</a></div>
      <?php if ($caseRows): ?>
      <ul class="pu-rows">
        <?php foreach ($caseRows as $k): ?>
        <li><a href="sprawy.php?id=<?= (int)$k['id'] ?>"><?= h(preg_replace('/^Portal: /', '', (string)$k['title'])) ?></a>
          <span class="pu-muted small"><?= h(crm_case_status_label((string)$k['status'])) ?> · <?= portal_date($k['updated_at']) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($replies): ?><p class="mt-2 mb-0"><i class="bi bi-envelope-open me-1" aria-hidden="true"></i>Masz nowe odpowiedzi z ostatnich dwóch tygodni.</p><?php endif; ?>
      <?php else: ?><p class="pu-muted mb-0">Nie masz otwartych spraw. Jeśli chcesz o coś zapytać albo coś zgłosić, napisz do nas.</p><?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if ($acts): ?>
    <section class="pu-card mb-4" aria-labelledby="hActs">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hActs"><i class="bi bi-calendar-event me-2" aria-hidden="true"></i>Twoje działania</h2>
        <a href="dzialania.php">Wszystkie działania</a></div>
      <ul class="pu-rows">
        <?php foreach (array_slice($acts, 0, 3) as $a): ?>
        <li><span class="fw-semibold"><?= h((string)$a['nazwa']) ?></span>
          <span class="pu-muted small"><?= $a['data_od'] ? portal_date($a['data_od']) . ($a['data_do'] && $a['data_do'] !== $a['data_od'] ? ' – ' . portal_date($a['data_do']) : '') : 'bez terminu' ?><?= trim((string)$a['lokalizacja']) !== '' ? ' · ' . h((string)$a['lokalizacja']) : '' ?></span></li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  </div>

  <aside class="pu-home-side" aria-label="Kurs i skróty">
  <?php if ($ti['accounts'] || $coursesOn): ?>
    <section class="pu-card pu-course" aria-labelledby="hTi">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hTi"><i class="bi bi-mortarboard me-2" aria-hidden="true"></i>Mój kurs</h2></div>
      <ul class="pu-rows mb-3">
      <?php foreach (array_slice($coursesOn, 0, 3) as $co): ?>
        <li><strong><?= h(portal_group_name((string)$co['name'], $c)) ?></strong><?= $co['pct'] !== null ? '<span class="small pu-muted">frekwencja ' . (int)$co['pct'] . '%</span>' : '' ?></li>
      <?php endforeach; ?>
      </ul>
      <p class="small pu-muted mb-3">Lekcje, zadania, materiały, oceny i rozliczenia są w menu „Mój kurs”.</p>
      <a class="btn btn-primary w-100" href="kursant.php"><i class="bi bi-mortarboard me-1" aria-hidden="true"></i>Przejdź do kursu</a>
    </section>
  <?php endif; ?>
    <nav class="pu-card pu-short" aria-labelledby="hShort">
      <div class="pu-sec-h"><h2 class="h5 mb-0" id="hShort"><i class="bi bi-signpost-2 me-2" aria-hidden="true"></i>Na skróty</h2></div>
      <ul class="list-unstyled mb-0">
<?php
$tiles = [];
if (crm_portal_section_on('zgody')) $tiles[] = ['zgody.php', 'bi-shield-check', 'Moje zgody', 'jak się z Tobą kontaktujemy'];
if (crm_portal_section_on('dane')) $tiles[] = ['dane.php', 'bi-person-vcard', 'Moje dane', 'telefon, adres, e-mail'];
if (crm_portal_section_on('dzialania')) $tiles[] = ['dzialania.php', 'bi-calendar-event', 'Działania i zajęcia', 'w czym bierzesz udział'];
if (crm_portal_section_on('darowizny') && db_one("SELECT 1 FROM donations WHERE contact_id=? AND deleted_at IS NULL LIMIT 1", [$cid])) $tiles[] = ['darowizny.php', 'bi-heart', 'Moje darowizny', 'historia i suma za rok'];
if (crm_portal_section_on('certyfikaty')) $tiles[] = ['certyfikaty.php', 'bi-patch-check', 'Certyfikaty i zaświadczenia', 'pobierz i wydrukuj'];
if (crm_portal_section_on('formularze')) $tiles[] = ['formularze.php', 'bi-ui-checks', 'Zapisy i formularze', 'zgłoś się na zajęcia lub wydarzenie'];
foreach ($tiles as [$href, $ico, $t, $sub]): ?>
        <li><a class="pu-short-a" href="<?= h($href) ?>"><i class="bi <?= $ico ?>" aria-hidden="true"></i><span><strong><?= h($t) ?></strong><small><?= h($sub) ?></small></span><i class="bi bi-chevron-right ms-auto" aria-hidden="true"></i></a></li>
<?php endforeach; ?>
      </ul>
    </nav>
  </aside>
</div>
<style>
.pu-hello-lead { font-size:1.05rem; }
.pu-hello-ti { padding-top:.6rem; border-top:1px solid var(--pu-line); font-weight:500; }
.pu-hello-more summary { cursor:pointer; color:var(--pu-blue-d); font-weight:600; min-height:2.75rem; display:inline-flex; align-items:center; }
.pu-home { display:grid; grid-template-columns:minmax(0,1fr); gap:1.25rem; align-items:start; }
/* Równe odstępy: kolumny jako stos kart z jednym odstępem, nagłówki kart w jednym stylu */
.pu-home-main, .pu-home-side { display:flex; flex-direction:column; gap:1.25rem; min-width:0; }
.pu-home-main > *, .pu-home-side > * { margin:0 !important; }
.pu-home .pu-sec-h h2 { font-size:1.15rem; font-weight:600; display:flex; align-items:center; }
.pu-home .pu-sec-h h2 .bi { color:var(--pu-blue-d); }
@media (min-width:1100px) { .pu-home { grid-template-columns:minmax(0,1fr) 19rem; } .pu-home-side { position:sticky; top:1rem; } }
.pu-sec-h { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:baseline; gap:.4rem 1rem; padding-bottom:.6rem; margin-bottom:.4rem; border-bottom:1px solid var(--pu-line); }
.pu-sec-h a { font-size:.9rem; }
.pu-next { background:#0B4FCC; border-color:#0B4FCC; color:#fff; }
.pu-next-k { font-size:.85rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#fff; }
.pu-next-t { font-size:1.35rem; font-weight:700; line-height:1.3; color:#fff; }
.pu-next strong { color:#fff; }
.pu-agenda { list-style:none; padding:0; margin:0; }
.pu-agenda-day { display:flex; gap:1rem; padding:.75rem 0; border-top:1px solid var(--pu-line); }
.pu-agenda-day:first-child { border-top:0; }
.pu-agenda-date { align-self:flex-start; flex:0 0 3.4rem; margin:0; text-align:center; background:#EEF3FF; border-radius:10px; padding:.35rem 0; line-height:1.1; color:var(--pu-blue-d); font-weight:600; font-size:.8rem; text-transform:uppercase; }
.pu-agenda-dn { display:block; font-size:1.45rem; font-weight:700; color:var(--pu-ink); }
.pu-agenda-body { flex:1; min-width:0; }
.pu-agenda-dow { font-size:1rem; font-weight:700; margin:0 0 .25rem; }
.pu-agenda-rel { font-weight:600; color:var(--pu-blue-d); font-size:.9rem; }
.pu-agenda-body li { display:flex; gap:.5rem; padding:.1rem 0; }
.pu-agenda-body li > :last-child { flex:1; min-width:0; }
.pu-agenda-time { display:inline-block; min-width:3.2rem; font-weight:700; font-variant-numeric:tabular-nums; }
.pu-rows { list-style:none; padding:0; margin:0; }
.pu-rows li { display:flex; flex-direction:column; padding:.6rem 0; border-top:1px solid var(--pu-line); }
.pu-rows li:first-child { border-top:0; }

.pu-short-a { display:flex; align-items:center; gap:.75rem; min-height:2.75rem; padding:.55rem .5rem; margin:0 -.5rem; border-radius:8px; color:var(--pu-ink); text-decoration:none; }
.pu-short-a:hover { background:#EEF3FF; color:var(--pu-ink); }
.pu-short-a > .bi:first-child { font-size:1.25rem; color:var(--pu-blue-d); }
.pu-short-a strong { display:block; font-size:.95rem; }
.pu-short-a small { display:block; color:var(--pu-muted); font-size:.82rem; }
.pu-short-a .bi-chevron-right { color:var(--pu-muted); }
html.pu-hc .pu-next, html.pu-hc .pu-agenda-date, html.pu-hc .pu-short-a { background:#000 !important; color:#FFD400 !important; border-color:#FFD400 !important; }
html.pu-hc .pu-next *, html.pu-hc .pu-agenda-dn, html.pu-hc .pu-short-a * { color:#FFD400 !important; }
</style>
<?php portal_page_end();
