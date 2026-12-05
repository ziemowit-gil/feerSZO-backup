<?php
/**
 * _wizard.php — Kreator zajęć (1-2 ekrany: [wybór lekcji] → obecność + temat/notatki razem).
 * Wymaga: $dyd_wizard_sessions (array lekcji z dziś), $cur_course, $uid, dyd_token().
 * Dołączany z index.php tuż przed </body>.
 */
// Wizard renderuje się zawsze — może być otwarty przez wizOpenExt() z przeszłych lekcji
// nawet gdy dziś nie ma zaplanowanych zajęć.
?>
<style>
  .wiz-step { display:none; }
  .wiz-step.active { display:block; }
  #dydWizardModal .modal-content { border:0; border-radius:14px; }
  #dydWizardModal .modal-header { border-bottom:1px solid #E5E7EB; padding:1rem 1.25rem; }
  #dydWizardModal .modal-title { font-weight:700; font-size:1.15rem; color:#1D1D1A; }
  #dydWizardModal .modal-body { padding:1.25rem; }
  #dydWizardModal .modal-footer { border-top:1px solid #E5E7EB; padding:.75rem 1.25rem; gap:.5rem; }
  #dydWizardModal .btn { display:inline-flex; align-items:center; justify-content:center; gap:.35rem; }
  .wiz-when { display:inline-flex; align-items:center; gap:.4rem; background:#EEF4FF; color:#0B3FA8; border-radius:999px; padding:.2rem .7rem; font-size:.85rem; font-weight:600; margin-top:.35rem; }
  .wiz-when:empty { display:none; }
  .wiz-box { background:#F8FAFC; border-radius:12px; padding:1rem; height:100%; }
  .wiz-box-h { display:flex; align-items:center; justify-content:space-between; gap:.5rem; margin-bottom:.5rem; }
  .wiz-box-h h3 { font-size:1rem; font-weight:700; margin:0; color:#1D1D1A; }
  .wiz-cnt { font-weight:700; color:#166534; }
  .wiz-sess-card { border:2px solid #E5E7EB; border-radius:12px; padding:.75rem 1rem; cursor:pointer; margin-bottom:.5rem; background:#fff; }
  .wiz-sess-card:hover, .wiz-sess-card.selected { border-color:#1E6DFF; background:#EEF4FF; }
  #wiz_att_list { display:flex; flex-direction:column; gap:.4rem; max-height:46vh; overflow:auto; }
  .wiz-att-row { display:flex; align-items:center; gap:.65rem; padding:.55rem .75rem; border-radius:10px; background:#fff; border:1px solid #E5E7EB; }
  .wiz-att-row label { cursor:pointer; flex-grow:1; margin:0; font-weight:500; }
  .wiz-att-cb { width:1.3rem; height:1.3rem; cursor:pointer; flex-shrink:0; margin:0; }
  .wiz-att-row-present { border-color:#86C9A0; background:#F0FAF3; }
  .wiz-att-st { font-size:.8rem; font-weight:600; display:inline-flex; align-items:center; gap:.35rem; color:#8A1C1C; }
  .wiz-att-st::before { content:""; width:.55rem; height:.55rem; border-radius:50%; background:currentColor; }
  .wiz-att-row-present .wiz-att-st { color:#166534; }
</style>

<div class="modal fade" id="dydWizardModal" tabindex="-1" aria-labelledby="dydWizardTitle" aria-hidden="true" data-bs-backdrop="static">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <form method="post" id="dyd-wizard-form">
        <input type="hidden" name="_token"  value="<?= h(dyd_token()) ?>">
        <input type="hidden" name="_op"     value="wizard_save">
        <input type="hidden" name="course_id" value="<?= $cur_course ?>">
        <input type="hidden" name="session_id" id="wiz_sid" value="">

        <div class="modal-header pb-2">
          <div class="flex-grow-1">
            <h2 class="modal-title mb-0" id="dydWizardTitle">Uzupełnij zajęcia</h2>
            <div class="wiz-when" id="wiz_sess_label"></div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>

        <div class="modal-body">
          <?php if (count($dyd_wizard_sessions) > 1): ?>
          <!-- Ekran wyboru lekcji (tylko gdy dziś jest więcej niż jedna) -->
          <div class="wiz-step active" id="wiz_step0">
            <div class="fw-semibold mb-2"><i class="bi bi-calendar-event me-1 text-primary"></i>Wybierz lekcję</div>
            <p class="text-body-secondary small mb-3">Dzisiaj masz kilka zaplanowanych lekcji. Wybierz, którą chcesz teraz uzupełnić.</p>
            <?php foreach ($dyd_wizard_sessions as $_ws):
              $tf = substr((string)($_ws['time_from']??''),0,5);
              $tt = substr((string)($_ws['time_to']??''),0,5);
            ?>
            <div class="wiz-sess-card" data-sid="<?= (int)$_ws['id'] ?>"
                 data-label="<?= h(($tf ? $tf.'–'.$tt.' · ' : '') . $_ws['course_name']) ?>"
                 onclick="wizSelectSess(this)">
              <div class="fw-semibold"><?= h($_ws['course_name']) ?></div>
              <?php if ($tf): ?>
              <div class="small text-body-secondary"><?= h($tf) ?>–<?= h($tt) ?></div>
              <?php endif; ?>
              <?php if (!empty($_ws['topic'])): ?>
              <div class="small text-body-secondary"><?= h($_ws['topic']) ?></div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <button type="button" class="btn btn-primary mt-2" onclick="wizGoStep(1)" id="wiz_next0" disabled>
              Dalej <i class="bi bi-arrow-right ms-1"></i>
            </button>
          </div>
          <?php elseif (count($dyd_wizard_sessions) === 1): $_ws0 = $dyd_wizard_sessions[0]; ?>
          <input type="hidden" id="wiz_sid_init" value="<?= (int)$_ws0['id'] ?>">
          <?php endif; ?>

          <!-- Ekran wypełniania: obecność + temat + notatki razem -->
          <div class="wiz-step <?= count($dyd_wizard_sessions) === 1 ? 'active' : '' ?>" id="wiz_step1">
            <?php if (count($dyd_wizard_sessions) > 1): ?>
            <button type="button" class="btn btn-link btn-sm p-0 mb-2 text-decoration-none" onclick="wizGoStep(0)">
              <i class="bi bi-arrow-left me-1"></i>Zmień lekcję
            </button>
            <?php endif; ?>

            <div class="row g-3">
              <div class="col-md-6">
                <section class="wiz-box" aria-labelledby="wiz_att_h">
                  <div class="wiz-box-h">
                    <h3 id="wiz_att_h">Obecność</h3>
                    <span class="small"><span class="wiz-cnt"><span id="wiz_cnt">0</span>/<span id="wiz_tot">0</span></span> obecnych</span>
                  </div>
                  <p class="text-body-secondary small mb-2" id="wiz_att_hint">Niezaznaczeni zostaną odnotowani jako nieobecni.</p>
                  <div class="d-flex gap-2 mb-2">
                    <button type="button" class="btn btn-sm btn-outline-dark flex-fill" onclick="wizAllPresent()"><i class="bi bi-check-all" aria-hidden="true"></i>Wszyscy obecni</button>
                    <button type="button" class="btn btn-sm btn-outline-dark flex-fill" onclick="wizNone()"><i class="bi bi-x-lg" aria-hidden="true"></i>Nikt</button>
                  </div>
                  <div id="wiz_att_list" aria-live="polite">
                    <div class="text-body-secondary small text-center py-3">Ładowanie listy kursantów…</div>
                  </div>
                </section>
              </div>
              <div class="col-md-6">
                <section class="wiz-box" aria-labelledby="wiz_topic_h">
                  <div class="wiz-box-h"><h3 id="wiz_topic_h">Przebieg zajęć</h3></div>
                  <div class="mb-3">
                    <label for="wiz_topic" class="form-label fw-semibold">Temat lekcji</label>
                    <input type="text" class="form-control" id="wiz_topic" name="topic"
                           placeholder="np. Wprowadzenie do zmiennych" maxlength="300">
                  </div>
                  <div>
                    <label for="wiz_notes" class="form-label fw-semibold">Notatki prowadzącego <span class="text-body-secondary fw-normal">(opcjonalne)</span></label>
                    <textarea class="form-control" id="wiz_notes" name="notes" rows="5"
                              placeholder="np. uwagi o przebiegu zajęć, materiały do uzupełnienia"></textarea>
                  </div>
                </section>
              </div>
            </div>
          </div>
        </div><!-- /modal-body -->
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-dark" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-success" id="wiz_submit"><i class="bi bi-check2-square" aria-hidden="true"></i>Zapisz zajęcia</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
(function(){
  // Dane kursantów per sesja (z PHP)
  var SESSIONS = <?= json_encode(array_map(function($s) {
      $att = db_all(
          "SELECT a.client_id AS id, COALESCE(cl.name, '') AS name,
                  COALESCE(a.attended,0) AS attended,
                  COALESCE(a.cancelled,0) AS cancelled,
                  COALESCE(a.cancel_pending,0) AS pending,
                  COALESCE(a.no_show,0) AS no_show
           FROM k30_ti_attendance a
           LEFT JOIN k30_clients cl ON cl.id=a.client_id
           WHERE a.session_id=?
           ORDER BY cl.name",
          [(int)$s['id']]
      );
      return [
          'id'      => (int)$s['id'],
          'label'   => ($s['time_from'] ? substr($s['time_from'],0,5).'–'.substr($s['time_to']??'',0,5).' · ' : '') . $s['course_name'],
          'topic'   => $s['topic'] ?? '',
          'status'  => (string)($s['status'] ?? 'planned'),
          'attendees' => $att,
      ];
  }, $dyd_wizard_sessions)) ?>;

  var curSid   = <?= count($dyd_wizard_sessions) === 1 ? (int)$dyd_wizard_sessions[0]['id'] : 0 ?>;
  var curStep  = <?= count($dyd_wizard_sessions) > 1 ? 0 : 1 ?>;

  // Inicjalizuj sid gdy pojedyncza sesja
  <?php if (count($dyd_wizard_sessions) === 1): ?>
  document.getElementById('wiz_sid').value = <?= (int)$dyd_wizard_sessions[0]['id'] ?>;
  <?php endif; ?>

  function sessData(sid) {
    return SESSIONS.find(function(s){ return s.id === sid; }) || null;
  }

  window.wizSelectSess = function(card) {
    document.querySelectorAll('.wiz-sess-card').forEach(function(c){ c.classList.remove('selected'); });
    card.classList.add('selected');
    curSid = parseInt(card.getAttribute('data-sid'), 10);
    document.getElementById('wiz_sid').value = curSid;
    document.getElementById('wiz_next0').disabled = false;
  };

  function renderAttList(sid) {
    var s = sessData(sid); if (!s) return;
    var list = document.getElementById('wiz_att_list'); if (!list) return;
    var cnt  = document.getElementById('wiz_cnt');
    var tot  = document.getElementById('wiz_tot');

    // Pre-fill topic if existing
    var topicInp = document.getElementById('wiz_topic');
    if (topicInp && !topicInp.value && s.topic) topicInp.value = s.topic;

    var active = s.attendees.filter(function(a){ return !a.cancelled && !a.no_show; });
    if (!active.length) {
      list.innerHTML = '<div class="text-body-secondary small text-center py-3"><i class="bi bi-person-x me-1"></i>Brak aktywnych kursantów.</div>';
      if (cnt) cnt.textContent = '0'; if (tot) tot.textContent = '0';
      return;
    }
    if (tot) tot.textContent = active.length;

    // Lekcja jeszcze nieuzupełniona ("planned") — domyślnie wszyscy obecni,
    // odznacz wyjątki. Lekcja już odbyta (dopisujemy tylko brakujący temat)
    // pokazuje rzeczywisty zapisany stan obecności, żeby nic nie nadpisać.
    var defaultPresent = s.status === 'planned';
    var hint = document.getElementById('wiz_att_hint');
    if (hint) hint.textContent = defaultPresent
      ? 'Domyślnie wszyscy obecni — odznacz nieobecnych.'
      : 'Niezaznaczeni zostaną odnotowani jako nieobecni.';

    var html = '';
    active.forEach(function(a) {
      var present = defaultPresent ? true : !!a.attended;
      var checked = present ? 'checked' : '';
      html += '<div class="wiz-att-row' + (present ? ' wiz-att-row-present' : '') + '" id="wiz_row_' + a.id + '">' +
              '<input class="wiz-att-cb form-check-input" type="checkbox" name="attended[]" value="' + a.id + '" id="wiz_cb_' + a.id + '" ' + checked + ' onchange="wizAttChange()">' +
              '<label for="wiz_cb_' + a.id + '">' + escHtml(a.name) + '</label>' +
              '<span class="wiz-att-st" id="wiz_st_' + a.id + '">' + (present ? 'obecny' : 'nieobecny') + '</span>' +
              '</div>';
    });
    list.innerHTML = html;
    wizAttChange();
  }

  function escHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  window.wizAttChange = function() {
    var boxes = document.querySelectorAll('#wiz_att_list input[name="attended[]"]');
    var cnt   = 0;
    boxes.forEach(function(cb) {
      var row = document.getElementById('wiz_row_' + cb.value);
      var st = document.getElementById('wiz_st_' + cb.value);
      if (cb.checked) { cnt++; if (row) row.classList.add('wiz-att-row-present'); }
      else { if (row) row.classList.remove('wiz-att-row-present'); }
      if (st) st.textContent = cb.checked ? 'obecny' : 'nieobecny';
    });
    var cntEl = document.getElementById('wiz_cnt'); if (cntEl) cntEl.textContent = cnt;
  };

  window.wizAllPresent = function() {
    document.querySelectorAll('#wiz_att_list input[name="attended[]"]').forEach(function(cb){ cb.checked = true; });
    wizAttChange();
  };

  window.wizNone = function() {
    document.querySelectorAll('#wiz_att_list input[name="attended[]"]').forEach(function(cb){ cb.checked = false; });
    wizAttChange();
  };

  window.wizGoStep = function(step) {
    // Schowaj aktualny krok
    var from = document.getElementById('wiz_step' + curStep);
    if (from) from.classList.remove('active');

    // Pokaż nowy
    curStep = step;
    var to = document.getElementById('wiz_step' + curStep);
    if (to) to.classList.add('active');
    var sb = document.getElementById('wiz_submit'); if (sb) sb.hidden = step !== 1;

    // Przy przejściu na ekran wypełniania — załaduj listę kursantów
    if (step === 1 && curSid) {
      renderAttList(curSid);
      var lbl = document.getElementById('wiz_sess_label');
      var s = sessData(curSid);
      if (lbl && s) lbl.textContent = s.label;
    }
  };

  // Otwarcie modalu z zewnątrz z danymi z listy lekcji
  window.wizOpenExt = function(sid) {
    var ext = (window.DYD_EXT_SESSIONS || {})[String(sid)];
    if (!ext) return;
    if (!SESSIONS.find(function(s){ return s.id === sid; })) {
      SESSIONS.push({ id: sid, label: ext.label, topic: ext.topic, status: ext.status, attendees: ext.attendees });
    }
    wizOpen(sid);
  };

  // Otwarcie modalu z zewnątrz: wizOpen(sid)
  window.wizOpen = function(sid) {
    if (sid) {
      curSid = sid;
      document.getElementById('wiz_sid').value = sid;
      curStep = -1; // wymusi przejście
      wizGoStep(1);
    } else {
      curStep = -1;
      wizGoStep(<?= count($dyd_wizard_sessions) > 1 ? 0 : 1 ?>);
    }
    new bootstrap.Modal(document.getElementById('dydWizardModal')).show();
  };

  // Auto-otwórz przy ?wizard=1
  document.addEventListener('DOMContentLoaded', function(){
    if ((new URLSearchParams(window.location.search)).get('wizard') === '1') {
      wizOpen(<?= count($dyd_wizard_sessions) === 1 ? (int)$dyd_wizard_sessions[0]['id'] : 'null' ?>);
    }
  });
})();
</script>
