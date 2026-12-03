<?php
/**
 * uczestnik/_zadania_view.php — „Zadania domowe” w Portalu beneficjenta (Alpine.js, 2026-12-03).
 * Te same stany co panel kursanta (_alt_zadania.php): Po terminie, Do oddania, Wkrótce, Zamknięte, Oddane, Ocenione.
 * Karty z rozwijanym opisem, plikami prowadzącego, oddaną odpowiedzią, oceną i uwagami; oddawanie i poprawa w oknie dialogowym.
 * Zmienne z kursant.php: $kid, $homeworks_student, $preview, $fileUrl.
 */
$now = date('Y-m-d H:i:s');
$rows = [];
foreach ($homeworks_student as $h) {
    $av = k30_ti_avail_status($h['open_at'] ?? null, $h['close_at'] ?? null, $now);
    if (($h['sub_status'] ?? '') === 'graded') $s = ['graded', 'Ocenione', 'done', 6];
    elseif (!empty($h['sub_id'])) $s = ['done', 'Oddane', 'plan', 5];
    elseif ($av['state'] === 'upcoming') $s = ['upcoming', 'Wkrótce: ' . $av['label'], 'wait', 3];
    elseif ($av['state'] === 'closed') $s = ['closed', 'Zamknięte', 'off', 4];
    elseif (!empty($h['due_at']) && $h['due_at'] < $now) $s = ['overdue', 'Po terminie', 'off', 1];
    else $s = ['todo', 'Do oddania', 'wait', 2];
    $rows[] = ['h' => $h, 's' => $s, 'open' => $av['state'] === 'open' && ($h['sub_status'] ?? '') !== 'graded'];
}
usort($rows, fn($a, $b) => [$a['s'][3], (string)($a['h']['due_at'] ?: '9999')] <=> [$b['s'][3], (string)($b['h']['due_at'] ?: '9999')]);
$cnt = ['todo' => 0, 'done' => 0, 'all' => count($rows)];
foreach ($rows as $r) { if (in_array($r['s'][0], ['todo', 'overdue'], true)) $cnt['todo']++; if (in_array($r['s'][0], ['done', 'graded'], true)) $cnt['done']++; }
$dt = fn(?string $t) => trim((string)$t) === '' ? '' : date('d.m.Y, H:i', strtotime((string)$t));
?>
<?php
$hwBtn = function (array $h) { $hid = (int)$h['id']; ?>
<button type="button" class="btn <?= empty($h['sub_id']) ? 'btn-primary' : 'btn-outline-dark' ?>" @click="$dispatch('pu-hw', { id: <?= $hid ?>, title: <?= h(json_encode($h['title'] ?: 'Zadanie', JSON_UNESCAPED_UNICODE)) ?>, fix: <?= empty($h['sub_id']) ? 'false' : 'true' ?>, body: <?= h(json_encode((string)($h['sub_body'] ?? ''), JSON_UNESCAPED_UNICODE)) ?>, el: $el })" aria-haspopup="dialog"><i class="bi bi-<?= empty($h['sub_id']) ? 'upload' : 'pencil' ?> me-1" aria-hidden="true"></i><span class="pu-bt"><?= empty($h['sub_id']) ? 'Oddaj zadanie' : 'Popraw odpowiedź' ?></span><span class="visually-hidden">: <?= h($h['title']) ?></span></button>
<?php }; ?>
<div class="pu-lv" x-data="puHomework(<?= $cnt['todo'] ? "'todo'" : "'all'" ?>)">
  <div class="pu-toolbar">
    <div class="pu-seg-tabs" role="group" aria-label="Które zadania pokazać">
      <button type="button" :aria-pressed="(tab==='todo').toString()" @click="tab='todo'" aria-pressed="<?= $cnt['todo'] ? 'true' : 'false' ?>">Do zrobienia</button>
      <button type="button" :aria-pressed="(tab==='done').toString()" @click="tab='done'" aria-pressed="false">Oddane i ocenione</button>
      <button type="button" :aria-pressed="(tab==='all').toString()" @click="tab='all'" aria-pressed="<?= $cnt['todo'] ? 'false' : 'true' ?>">Wszystkie</button>
    </div>
    <div class="pu-toolbar-search" role="search" aria-label="Szukaj zadania">
      <label class="visually-hidden" for="puHq">Szukaj zadania</label>
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="puHq" class="form-control" placeholder="Szukaj: tytuł, kurs, temat lekcji" x-model.debounce.150ms="q" @keydown.escape="q=''" autocomplete="off" aria-describedby="puHn">
    </div>
    <div class="pu-seg-tabs" role="group" aria-label="Wygląd listy">
      <button type="button" :aria-pressed="(view==='cards').toString()" @click="setView('cards')" aria-pressed="true"><i class="bi bi-view-stacked me-1" aria-hidden="true"></i>Karty</button>
      <button type="button" :aria-pressed="(view==='table').toString()" @click="setView('table')" aria-pressed="false"><i class="bi bi-table me-1" aria-hidden="true"></i>Tabela</button>
    </div>
  </div>
  <p class="small pu-muted mb-3" id="puHn" aria-live="polite" x-text="info()"></p>

  <?php if (!$rows): ?><p class="pu-muted">Prowadzący nie zadali jeszcze żadnych zadań.</p><?php endif; ?>
  <p class="pu-muted" x-show="tab==='todo' && !q && <?= $cnt['todo'] ?>===0"<?= $cnt['todo'] ? ' style="display:none"' : '' ?>>Wszystko oddane. Nie masz zadań do zrobienia.</p>

  <div x-show="view==='cards'">
  <?php foreach ($rows as $r): $h = $r['h']; $hid = (int)$h['id']; [$key, $label, $cls] = $r['s'];
    $grp = in_array($key, ['todo', 'overdue'], true) ? 'todo' : (in_array($key, ['done', 'graded'], true) ? 'done' : 'other');
    $search = mb_strtolower($h['title'] . ' ' . $h['course_name'] . ' ' . $h['session_topic'] . ' ' . $label . ' ' . $dt($h['due_at']));
    $desc = trim((string)$h['description']); ?>
  <article class="pu-lcard pu-l-<?= $cls ?>" id="z<?= $hid ?>" data-grp="<?= $grp ?>" data-s="<?= h($search) ?>" aria-labelledby="zt<?= $hid ?>" x-data="{ exp:false }">
    <div class="pu-lcard-main">
      <p class="mb-1"><span class="pu-st pu-st-<?= $cls ?>"><?= h($label) ?></span></p>
      <h3 class="pu-lcard-title" id="zt<?= $hid ?>"><?= h($h['title'] ?: 'Zadanie') ?></h3>
      <p class="pu-lcard-meta mb-1"><?= h($h['course_name']) ?><?= !empty($h['session_date']) ? ' · lekcja ' . h(date('d.m.Y', strtotime((string)$h['session_date']))) . (trim((string)$h['session_topic']) !== '' ? ': ' . h($h['session_topic']) : '') : '' ?></p>
      <?php if (!empty($h['due_at'])): ?><p class="mb-1"><strong>Termin:</strong> <time datetime="<?= h(str_replace(' ', 'T', substr((string)$h['due_at'], 0, 16))) ?>"><?= h($dt($h['due_at'])) ?></time></p><?php endif; ?>
      <?php if ($desc !== ''): ?>
        <div class="pu-pre pu-clip" :class="exp ? '' : 'pu-clip-on'" id="zd<?= $hid ?>"><?= h($desc) ?></div>
        <?php if (mb_strlen($desc) > 220 || substr_count($desc, "\n") > 3): ?><button type="button" class="pu-linkbtn" @click="exp=!exp" :aria-expanded="exp.toString()" aria-expanded="false" aria-controls="zd<?= $hid ?>" x-text="exp ? 'Zwiń opis' : 'Pokaż cały opis'">Pokaż cały opis</button><?php endif; ?>
      <?php endif; ?>
      <?php if ((string)($h['attach_path'] ?? '') !== ''): ?><p class="mt-2 mb-0"><a href="<?= h($fileUrl('zadanie', $hid)) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Plik od prowadzącego: <?= h($h['attach_name']) ?></a></p><?php endif; ?>

      <?php if (!empty($h['sub_id'])): ?>
      <div class="pu-sub mt-3">
        <p class="fw-semibold mb-1">Twoja odpowiedź<?= !empty($h['sub_at']) ? ' <span class="pu-muted fw-normal">(' . h($dt($h['sub_at'])) . ')</span>' : '' ?></p>
        <?php if (trim((string)$h['sub_body']) !== ''): ?><p class="pu-pre mb-1"><?= h($h['sub_body']) ?></p><?php endif; ?>
        <?php if ((string)$h['sub_file_path'] !== ''): ?><p class="mb-1"><a href="<?= h($fileUrl('oddane', (int)$h['sub_id'])) ?>"><i class="bi bi-paperclip me-1" aria-hidden="true"></i><?= h($h['sub_file_name']) ?></a></p><?php endif; ?>
        <?php if (trim((string)$h['sub_grade']) !== '' || trim((string)$h['sub_feedback']) !== ''): ?>
          <p class="mb-0 mt-2"><strong>Ocena:</strong> <?= h(trim((string)$h['sub_grade']) ?: '—') ?></p>
          <?php if (trim((string)$h['sub_feedback']) !== ''): ?><p class="mb-0 pu-pre"><strong>Uwagi prowadzącego:</strong> <?= h($h['sub_feedback']) ?></p><?php endif; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($r['open']): ?>
      <div class="pu-lcard-actions">
        <?php $hwBtn($h); ?>
      </div>
      <?php endif; ?>
    </div>
  </article>
  <?php endforeach; ?>
  </div>
  <?php if ($rows): ?>
  <div class="table-responsive pu-card p-0 pu-ltable" x-show="view==='table'" style="display:none">
  <table class="table mb-0">
    <caption class="visually-hidden">Zadania domowe</caption>
    <thead><tr><th scope="col">Zadanie</th><th scope="col">Termin</th><th scope="col">Stan</th><th scope="col">Ocena</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $h = $r['h']; $hid = (int)$h['id']; [$key, $label, $cls] = $r['s'];
      $grp = in_array($key, ['todo', 'overdue'], true) ? 'todo' : (in_array($key, ['done', 'graded'], true) ? 'done' : 'other');
      $search = mb_strtolower($h['title'] . ' ' . $h['course_name'] . ' ' . $h['session_topic'] . ' ' . $label . ' ' . $dt($h['due_at'])); ?>
      <tr data-grp="<?= $grp ?>" data-s="<?= h($search) ?>">
        <th scope="row" data-l="Zadanie" class="fw-normal"><a class="fw-semibold" href="#z<?= $hid ?>" @click.prevent="setView('cards'); $nextTick(() => document.getElementById('z<?= $hid ?>').scrollIntoView())"><?= h($h['title'] ?: 'Zadanie') ?></a><span class="d-block small pu-muted"><?= h($h['course_name']) ?><?= !empty($h['session_date']) ? ' · lekcja ' . h(date('d.m', strtotime((string)$h['session_date']))) : '' ?></span></th>
        <td data-l="Termin" class="text-nowrap"><?= !empty($h['due_at']) ? h($dt($h['due_at'])) : '<span class="pu-muted">—</span>' ?></td>
        <td data-l="Stan"><span class="pu-st pu-st-<?= $cls ?>"><?= h($label) ?></span></td>
        <td data-l="Ocena"><?= trim((string)$h['sub_grade']) !== '' ? h($h['sub_grade']) : '<span class="pu-muted">—</span>' ?></td>
        <td data-l="Akcje"><div class="pu-lcard-actions pu-tacts"><?php if ($r['open']) $hwBtn($h); ?></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>

  <div x-ref="more" class="text-center my-3" x-show="more" style="display:none"><button type="button" class="btn btn-outline-dark" @click="limit += 15">Pokaż więcej zadań</button></div>

  <dialog class="pu-dialog" id="dHw" aria-labelledby="dHwH" aria-describedby="dHwD" @pu-hw.window="open($event.detail)" @close="back()">
    <form method="post" action="kursant.php?w=zadania" enctype="multipart/form-data"><?= portal_csrf_field() ?><input type="hidden" name="op" value="homework"><input type="hidden" name="k" value="<?= (int)$kid ?>"><input type="hidden" name="homework_id" :value="id">
      <h2 class="h4" id="dHwH" x-text="fix ? 'Popraw odpowiedź' : 'Oddaj zadanie'">Oddaj zadanie</h2>
      <p class="fw-semibold mb-1" x-text="title"></p>
      <p id="dHwD">Wpisz odpowiedź, dołącz plik albo jedno i drugie. Prowadzący dostanie powiadomienie.</p>
      <label class="form-label fw-semibold" for="dHwB">Twoja odpowiedź</label>
      <textarea class="form-control" id="dHwB" name="body" rows="5" x-model="body"></textarea>
      <label class="form-label fw-semibold mt-2" for="dHwF" x-text="fix ? 'Nowy plik (zastąpi poprzedni)' : 'Plik (nieobowiązkowy, do 25 MB)'">Plik (nieobowiązkowy, do 25 MB)</label>
      <input class="form-control" type="file" id="dHwF" name="file" accept=".<?= h(implode(',.', k30_ti_homework_allowed_ext())) ?>">
      <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary"<?= $preview ? ' disabled' : '' ?> x-text="fix ? 'Zapisz poprawkę' : 'Oddaj zadanie'">Oddaj zadanie</button>
        <button type="button" class="btn btn-outline-dark" @click="$el.closest('dialog').close()">Anuluj</button>
      </div>
    </form>
  </dialog>
</div>
<script>
function puHomework(start) {
  var norm = function (t) { return (t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ł/g, 'l'); };
  return {
    tab: start, q: '', view: (function(){ try { return localStorage.getItem('pu_hview') || 'cards'; } catch (e) { return 'cards'; } })(), id: 0, title: '', fix: false, body: '', opener: null,
    limit: 15, more: false, found: 0,
    init: function () {
      var self = this, reset = function () { self.limit = 15; self.apply(); };
      this.$watch('tab', reset); this.$watch('q', reset); this.$watch('view', reset); this.$watch('limit', function () { self.apply(); });
      this.apply();
      if ('IntersectionObserver' in window) new IntersectionObserver(function (es) { if (es[0].isIntersecting && self.more) self.limit += 15; }, { rootMargin: '300px' }).observe(this.$refs.more);
    },
    match: function (el) { var g = el.dataset.grp; if (!this.q && this.tab !== 'all' && g !== this.tab) return false; return !this.q || norm(el.dataset.s).indexOf(norm(this.q)) > -1; },
    apply: function () {
      var self = this, n = 0, more = false;
      this.$root.querySelectorAll(this.view === 'table' ? '.pu-ltable tr[data-grp]' : '.pu-lcard[data-grp]').forEach(function (el) {
        var m = self.match(el), show = m && n < self.limit;
        if (m) n++; if (m && !show) more = true;
        el.style.display = show ? '' : 'none';
      });
      this.found = n; this.more = more;
    },
    info: function () {
      if (!this.q) return '';
      return this.found ? 'Znaleziono zadań: ' + this.found + ' (szukam we wszystkich).' : 'Nic nie pasuje. Spróbuj innego słowa.';
    },
    open: function (d) {
      this.id = d.id; this.title = d.title; this.fix = d.fix; this.body = d.fix ? d.body : ''; this.opener = d.el;
      var dl = document.getElementById('dHw'); dl.showModal(); setTimeout(function () { document.getElementById('dHwB').focus(); }, 30);
    },
    setView: function (v) { this.view = v; try { localStorage.setItem('pu_hview', v); } catch (e) {} },
    back: function () { if (this.opener) this.opener.focus(); }
  };
}
</script>
