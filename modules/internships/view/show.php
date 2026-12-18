<?php
/**
 * Karta praktyki (METRO): kafle stanu, pivot Przebieg | Dziennik | Zadania | Dokumenty | Dostęp WWW | Historia.
 * Zmienne: $i, $logs, $tasks, $docs, $events, $token (jednorazowo po wydaniu), $canWrite.
 */
require __DIR__ . '/_helpers.php';
$PAGE_TITLE = 'Praktyka — ' . $i['person_name'];
$crumb = (string)$i['person_name'];
require __DIR__ . '/_head.php';
$id = (int)$i['id'];
$req = (float)$i['required_hours'];
$done = (float)$i['completed_hours'];
$pct = $req > 0 ? min(100, (int)round($done / $req * 100)) : null;
$pending = array_filter($logs, fn($l) => $l['status'] === 'zgloszony');
$daysLeft = $i['end_date'] ? (int)floor((strtotime($i['end_date']) - strtotime('today')) / 86400) : null;
$next = INTERNSHIP_FLOW[$i['status']] ?? [];
$soon = date('Y-m-d', strtotime('+14 days'));
$exp = static fn(?string $d): string => !$d ? 'mt-no' : ($d < date('Y-m-d') ? 'mt-badge mt-badge--err' : ($d <= $soon ? 'mt-badge mt-badge--warn' : 'mt-yes'));
$sigLabels = ['do_podpisu' => 'Do podpisu', 'podpisany' => 'Podpisany', 'odrzucony' => 'Odrzucony', 'nie_wymaga' => 'Nie wymaga podpisu'];
?>
<header class="mt-head">
  <div>
    <p class="mt-kicker"><?= h(INTERNSHIP_TYPES[$i['type']]) ?> · <?= h(internshipNumber($id)) ?></p>
    <h1 class="mt-title"><?= h($i['person_name']) ?></h1>
    <p class="mt-lead"><?= prkStatus($i['status']) ?> <?= h($i['organization_name'] ?: 'bez instytucji kierującej') ?><?= $i['project_name'] ? ' · ' . h($i['project_name']) : '' ?></p>
  </div>
  <?php if ($canWrite): ?><a class="mt-btn mt-btn--ghost" href="<?= h(route('praktyki.edit', ['id' => $id])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edytuj dane</a><?php endif; ?>
</header>

<h2 class="visually-hidden">Stan praktyki</h2>
<div class="mt-grid mt-grid--sm">
  <?php
  panelMetroTile(['href' => '#dziennik', 'go' => 'dziennik', 'icon' => 'bi-clock-history', 'val' => prkHours($done) . ($req > 0 ? ' / ' . prkHours($req) : ''), 'label' => 'Zatwierdzone godziny', 'sub' => $pct !== null ? $pct . '% wymaganych' : 'bez limitu', 'color' => 'green', 'size' => 'w']);
  panelMetroTile(['href' => '#dziennik', 'go' => 'dziennik', 'icon' => 'bi-journal-check', 'val' => (string)count($pending), 'label' => 'Wpisy do zatwierdzenia', 'color' => count($pending) ? 'orange' : 'grey', 'tag' => count($pending) ? 'do uwagi' : '']);
  panelMetroTile(['href' => '#przebieg', 'go' => 'przebieg', 'icon' => 'bi-calendar-range', 'val' => $daysLeft === null ? '—' : (string)max(0, $daysLeft), 'label' => 'Dni do końca', 'sub' => prkDate($i['end_date']), 'color' => $daysLeft !== null && $daysLeft <= 14 && $daysLeft >= 0 ? 'red' : 'teal']);
  panelMetroTile(['href' => '#zadania', 'go' => 'zadania', 'icon' => 'bi-check2-square', 'val' => (string)count($tasks), 'label' => 'Zadania', 'color' => 'blue']);
  panelMetroTile(['href' => '#dokumenty', 'go' => 'dokumenty', 'icon' => 'bi-file-earmark-richtext', 'val' => (string)count($docs), 'label' => 'Dokumenty', 'color' => 'indigo']);
  panelMetroTile(['href' => '#dostep', 'go' => 'dostep', 'icon' => (int)$i['portal_access'] ? 'bi-unlock' : 'bi-lock', 'label' => 'Panel WWW', 'sub' => (int)$i['portal_access'] ? 'dostęp włączony' : 'dostęp wyłączony', 'color' => (int)$i['portal_access'] ? 'acc' : 'dark']);
  ?>
</div>

<div class="mt-pivot" data-pvm-pivot role="tablist" aria-label="Sekcje praktyki">
  <?php foreach (['przebieg' => 'Przebieg', 'dziennik' => 'Dziennik', 'zadania' => 'Zadania', 'dokumenty' => 'Dokumenty', 'dostep' => 'Dostęp WWW', 'historia' => 'Historia'] as $k => $l): ?>
    <button type="button" role="tab" id="tab-<?= $k ?>" data-tab="<?= $k ?>" aria-controls="panel-<?= $k ?>" aria-selected="false" tabindex="-1"><?= h($l) ?><?php if ($k === 'dziennik' && $pending): ?> <span class="cnt" aria-label="<?= count($pending) ?> do zatwierdzenia"><?= count($pending) ?></span><?php endif; ?></button>
  <?php endforeach; ?>
</div>

<section data-pvm-panel="przebieg" id="panel-przebieg" role="tabpanel" aria-labelledby="tab-przebieg" tabindex="-1">
  <div class="prk-side">
    <div>
      <div class="mt-group">
        <h2 class="mt-h3">Dane praktyki</h2>
        <dl class="mt-kv">
          <div><dt>Okres</dt><dd><?= h(prkDate($i['start_date'])) ?> – <?= h(prkDate($i['end_date'])) ?></dd></div>
          <div><dt>Tryb</dt><dd><?= h(INTERNSHIP_WORK_MODES[$i['work_mode']] ?? '—') ?></dd></div>
          <div><dt>Opiekun</dt><dd><?= h($i['supervisor_name'] ?: '—') ?></dd></div>
          <div><dt>Kierunek / zawód</dt><dd><?= h($i['field_of_study'] ?: '—') ?></dd></div>
          <div><dt>Nr porozumienia</dt><dd><?= h($i['agreement_number'] ?: '—') ?></dd></div>
          <div><dt>Koszulka EZD</dt><dd><?php if (!empty($i['ezd_sprawa_id'])): $ezdZnak = (string)(db_one("SELECT znak_sprawy FROM ezd_sprawy WHERE id = ?", [(int)$i['ezd_sprawa_id']])['znak_sprawy'] ?? ''); ?><a href="<?= h(InternshipEzd::url((int)$i['ezd_sprawa_id'])) ?>"><?= h($ezdZnak ?: '#' . $i['ezd_sprawa_id']) ?></a><?php elseif ($canWrite): ?><form method="post" action="<?= h(route('praktyki.ezd', ['id' => $id])) ?>" class="prk-inline"><?= Router::csrfField() ?><button class="mt-btn mt-btn--ghost prk-btn-sm" type="submit">Załóż koszulkę (JRWA <?= h(InternshipEzd::jrwa()) ?>)</button></form><?php else: ?>—<?php endif; ?></dd></div>
          <div><dt>Kontakt</dt><dd><a href="<?= h(rtrim(APP_URL, '/') . '/crm/contact/view.php?id=' . (int)$i['crm_contact_id']) ?>"><?= h($i['person_email']) ?></a><?= $i['person_phone'] ? '<br>' . h($i['person_phone']) : '' ?></dd></div>
          <div><dt>Badania lekarskie do</dt><dd><span class="<?= $exp($i['medical_exam_until']) ?>"><?= h(prkDate($i['medical_exam_until'])) ?></span></dd></div>
          <div><dt>Ubezpieczenie NNW do</dt><dd><span class="<?= $exp($i['insurance_until']) ?>"><?= h(prkDate($i['insurance_until'])) ?></span></dd></div>
          <div><dt>Retencja danych do</dt><dd><?= h(prkDate($i['retention_until'])) ?></dd></div>
        </dl>
        <?php if ($pct !== null): ?>
          <div class="mt-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pct ?>" aria-label="Postęp godzin"><span style="width:<?= $pct ?>%"></span></div>
          <div class="mt-progress-lbl"><span><?= h(prkHours($done)) ?> godz. zatwierdzonych</span><span><?= $pct ?>%</span></div>
        <?php endif; ?>
      </div>
      <?php if ($i['accessibility_needs']): ?>
        <div class="mt-note"><i class="bi bi-universal-access" aria-hidden="true"></i><div><strong>Potrzeby w zakresie dostępności</strong> (dane wrażliwe — nie przekazuj dalej)<br><?= nl2br(h($i['accessibility_needs'])) ?></div></div>
      <?php endif; ?>
      <?php if ($i['motivation'] || $i['availability']): ?>
        <div class="mt-group"><h2 class="mt-h3">Ze zgłoszenia</h2>
          <?php if ($i['motivation']): ?><p><strong>Motywacja:</strong> <?= nl2br(h($i['motivation'])) ?></p><?php endif; ?>
          <?php if ($i['availability']): ?><p><strong>Dostępność:</strong> <?= nl2br(h($i['availability'])) ?></p><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php if ($canWrite && $next): ?>
    <aside class="mt-group" aria-labelledby="prk-status-h">
      <h2 class="mt-h3" id="prk-status-h">Zmień status</h2>
      <form method="post" action="<?= h(route('praktyki.status', ['id' => $id])) ?>" class="prk-form">
        <?= Router::csrfField() ?>
        <fieldset><legend class="visually-hidden">Nowy status</legend>
          <?php foreach ($next as $n => $s): ?>
            <div class="form-check"><input class="form-check-input" type="radio" name="status" id="st-<?= h($s) ?>" value="<?= h($s) ?>" <?= $n === 0 ? 'checked' : '' ?> style="width:auto;min-height:0">
              <label class="form-check-label" for="st-<?= h($s) ?>" style="text-transform:none;letter-spacing:0;font-size:.95rem;color:var(--pvm-ink)"><?= h(INTERNSHIP_STATUSES[$s]) ?></label></div>
          <?php endforeach; ?>
        </fieldset>
        <label for="st-note" class="mt-3">Notatka (trafia do historii CRM)</label>
        <textarea id="st-note" name="note" rows="2"></textarea>
        <?php if (InternshipMail::enabled()): ?>
        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="send_mail" id="st-mail" value="1" checked style="width:auto;min-height:0">
          <label class="form-check-label" for="st-mail" style="text-transform:none;letter-spacing:0;font-size:.95rem;color:var(--pvm-ink)">Wyślij e-mail o nowym etapie<?= !empty($i['person_email']) ? ' na ' . h($i['person_email']) : '' ?></label></div>
        <div class="form-check"><input class="form-check-input" type="checkbox" name="note_in_mail" id="st-note-mail" value="1" style="width:auto;min-height:0">
          <label class="form-check-label" for="st-note-mail" style="text-transform:none;letter-spacing:0;font-size:.95rem;color:var(--pvm-ink)">Dołącz notatkę do e-maila jako wiadomość od koordynatora</label></div>
        <?php endif; ?>
        <div class="prk-actions"><button class="mt-btn" type="submit">Zapisz status</button></div>
      </form>
    </aside>
    <?php endif; ?>
  </div>
</section>

<section data-pvm-panel="dziennik" id="panel-dziennik" role="tabpanel" aria-labelledby="tab-dziennik" tabindex="-1" hidden>
  <?php if (!$logs): ?><p class="mt-empty">Brak wpisów w dzienniku praktyk.</p><?php else: ?>
  <div class="table-responsive"><table class="prk-table">
    <caption>Dziennik praktyk — <?= h(prkHours($done)) ?> godz. zatwierdzonych</caption>
    <thead><tr><th scope="col">Data</th><th scope="col">Godz.</th><th scope="col">Tryb</th><th scope="col">Opis</th><th scope="col">Status</th><?php if ($canWrite): ?><th scope="col">Decyzja</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($logs as $l): ?>
      <tr>
        <td><?= h(prkDate($l['log_date'])) ?></td>
        <td><?= h(prkHours((float)$l['hours'])) ?></td>
        <td><?= h(INTERNSHIP_WORK_MODES[$l['work_mode']] ?? $l['work_mode']) ?></td>
        <td><?= nl2br(h($l['description'])) ?><?= $l['task_title'] ? '<br><span class="mt-no">Zadanie: ' . h($l['task_title']) . '</span>' : '' ?><?= $l['review_note'] ? '<br><em>' . h($l['review_note']) . '</em>' : '' ?></td>
        <td><span class="mt-badge <?= $l['status'] === 'zatwierdzony' ? 'mt-badge--ok' : ($l['status'] === 'odrzucony' ? 'mt-badge--err' : 'mt-badge--warn') ?>"><?= h($l['status']) ?></span></td>
        <?php if ($canWrite): ?><td>
          <form method="post" action="<?= h(route('praktyki.log.review', ['id' => $id, 'logId' => $l['id']])) ?>" class="prk-inline">
            <?= Router::csrfField() ?>
            <label class="visually-hidden" for="ln-<?= (int)$l['id'] ?>">Uwaga do wpisu z <?= h(prkDate($l['log_date'])) ?></label>
            <input id="ln-<?= (int)$l['id'] ?>" name="note" placeholder="Uwaga" size="10">
            <?php if ($l['status'] !== 'zatwierdzony'): ?><button class="mt-btn prk-btn-sm" name="decision" value="approve" aria-label="Zatwierdź wpis z <?= h(prkDate($l['log_date'])) ?>">Zatwierdź</button><?php endif; ?>
            <?php if ($l['status'] !== 'odrzucony'): ?><button class="mt-btn mt-btn--ghost prk-btn-sm" name="decision" value="reject" aria-label="Odrzuć wpis z <?= h(prkDate($l['log_date'])) ?>">Odrzuć</button><?php endif; ?>
          </form></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php if ($canWrite && $i['status'] === 'w_trakcie'): ?>
  <details class="mt-group mt-3"><summary class="mt-h3" style="cursor:pointer">Dodaj wpis w imieniu praktykanta (od razu zatwierdzony)</summary>
    <form method="post" action="<?= h(route('praktyki.log.add', ['id' => $id])) ?>" class="prk-form prk-grid prk-grid--3 mt-2">
      <?= Router::csrfField() ?>
      <div><label for="lg-date">Data</label><input id="lg-date" type="date" name="log_date" required max="<?= date('Y-m-d') ?>"></div>
      <div><label for="lg-hours">Godziny</label><input id="lg-hours" type="number" name="hours" min="0.25" max="12" step="0.25" required></div>
      <div><label for="lg-mode">Tryb</label><select id="lg-mode" name="work_mode"><?php foreach (INTERNSHIP_WORK_MODES as $k => $v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?></select></div>
      <div class="full"><label for="lg-desc">Opis prac</label><textarea id="lg-desc" name="description" rows="2" required minlength="10"></textarea></div>
      <div class="full"><button class="mt-btn" type="submit">Dodaj wpis</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>

<section data-pvm-panel="zadania" id="panel-zadania" role="tabpanel" aria-labelledby="tab-zadania" tabindex="-1" hidden>
  <?php if (!$tasks): ?><p class="mt-empty">Brak zadań powiązanych z tą praktyką.</p><?php endif; ?>
  <?php foreach ($tasks as $t): $isDone = $t['completed_at'] || (int)($t['is_done_state'] ?? 0); ?>
    <div class="mt-svc" style="--c:<?= h(panelMetroColor($isDone ? 'green' : 'blue')) ?>">
      <i class="bi <?= $isDone ? 'bi-check2-circle' : 'bi-circle' ?> ic" aria-hidden="true"></i>
      <div class="mt-svc__bd"><h3><?= h($t['title']) ?> <span class="mt-badge <?= $isDone ? 'mt-badge--ok' : 'mt-badge--info' ?>"><?= h($isDone ? 'zrobione' : ($t['list_name'] ?: 'otwarte')) ?></span></h3>
        <p><?= $t['due_date'] ? 'Termin: ' . h(prkDate($t['due_date'])) : 'Bez terminu' ?></p>
        <div class="mt-links"><a href="<?= h(rtrim(APP_URL, '/') . '/tasks/detail.php?id=' . (int)$t['id']) ?>">Otwórz w Zadaniach <span class="visually-hidden"><?= h($t['title']) ?></span></a></div>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if ($canWrite): ?>
  <div class="mt-group mt-3"><h2 class="mt-h3">Nowe zadanie dla praktykanta</h2>
    <?php if (!$i['task_workspace_id']): ?><p class="mt-no">Najpierw wybierz obszar Zadań w <a href="<?= h(route('praktyki.edit', ['id' => $id])) ?>">danych praktyki</a>.</p><?php else: ?>
    <form method="post" action="<?= h(route('praktyki.task', ['id' => $id])) ?>" class="prk-form prk-grid">
      <?= Router::csrfField() ?>
      <div><label for="tk-title">Tytuł</label><input id="tk-title" name="title" required maxlength="200"></div>
      <div><label for="tk-due">Termin</label><input id="tk-due" type="date" name="due_date"></div>
      <div class="full"><button class="mt-btn" type="submit">Dodaj zadanie</button><p class="prk-hint">Zadanie trafi do opiekuna w module Zadania i będzie widoczne w panelu praktykanta.</p></div>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<section data-pvm-panel="dokumenty" id="panel-dokumenty" role="tabpanel" aria-labelledby="tab-dokumenty" tabindex="-1" hidden>
  <?php if (!$docs): ?><p class="mt-empty">Brak dokumentów.</p><?php endif; ?>
  <?php foreach ($docs as $d): ?>
    <div class="mt-svc" style="--c:<?= h(panelMetroColor($d['signature_status'] === 'podpisany' ? 'green' : 'indigo')) ?>">
      <i class="bi bi-file-earmark-word ic" aria-hidden="true"></i>
      <div class="mt-svc__bd">
        <h3><?= h($d['title']) ?> <span class="mt-badge"><?= h($sigLabels[$d['signature_status']] ?? $d['signature_status']) ?></span><?php if ((int)$d['shared']): ?> <span class="mt-badge mt-badge--info">w panelu WWW</span><?php endif; ?></h3>
        <p><?= h(date('d.m.Y H:i', strtotime($d['created_at']))) ?><?= $d['registry_code'] ? ' · kod ' . h($d['registry_code']) : '' ?><?= $d['sha256'] ? ' · SHA-256 <code>' . h(substr($d['sha256'], 0, 16)) . '…</code>' : '' ?></p>
        <div class="mt-links">
          <?php if ($d['file_path']): ?><a href="<?= h(route('praktyki.doc.download', ['id' => $id, 'docId' => $d['id']])) ?>"><i class="bi bi-download" aria-hidden="true"></i> Pobierz DOCX <span class="visually-hidden"><?= h($d['title']) ?></span></a><?php endif; ?>
          <?php if ($d['gen_document_id']): ?><a href="<?= h(rtrim(APP_URL, '/') . '/generator/view.php?id=' . (int)$d['gen_document_id']) ?>"><i class="bi bi-pencil-square" aria-hidden="true"></i> Otwórz w Generatorze</a><?php endif; ?>
          <?php if (!empty($d['scan_path'])): ?><a href="<?= h(route('praktyki.doc.scan.download', ['id' => $id, 'docId' => $d['id']])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Skan podpisanego <span class="visually-hidden"><?= h($d['title']) ?></span> (<?= h(strtoupper(pathinfo((string)$d['scan_path'], PATHINFO_EXTENSION))) ?>, <?= h(date('d.m.Y', strtotime((string)$d['scan_uploaded_at']))) ?>; otwiera się w nowej karcie)</a><?php endif; ?>
        </div>
        <?php if (!empty($d['original_due']) || !empty($d['original_received_at'])):
          $late = empty($d['original_received_at']) && $d['original_due'] < date('Y-m-d'); ?>
        <p class="mt-2">Oryginał: <?php if (!empty($d['original_received_at'])): ?><span class="mt-badge mt-badge--ok">otrzymany <?= h(date('d.m.Y', strtotime((string)$d['original_received_at']))) ?></span><?php else: ?><span class="mt-badge <?= $late ? 'mt-badge--err' : 'mt-badge--warn' ?>"><?= $late ? 'po terminie' : 'czekamy' ?> — termin <?= h(date('d.m.Y', strtotime((string)$d['original_due']))) ?></span><?php endif; ?>
          <?php if (($d['scan_source'] ?? '') === 'www'): ?> · skan wgrał kandydat<?php endif; ?></p>
        <?php endif; ?>
        <?php if ($canWrite && ($d['kind'] === 'podanie' || !empty($d['original_due']))): ?>
        <form method="post" action="<?= h(route('praktyki.doc.original', ['id' => $id, 'docId' => $d['id']])) ?>" class="prk-inline mt-2">
          <?= Router::csrfField() ?>
          <input type="hidden" name="received" value="<?= empty($d['original_received_at']) ? '1' : '0' ?>">
          <button class="mt-btn <?= empty($d['original_received_at']) ? '' : 'mt-btn--ghost' ?> prk-btn-sm" type="submit"><?= empty($d['original_received_at']) ? 'Oryginał otrzymany' : 'Cofnij „oryginał otrzymany”' ?><span class="visually-hidden">: <?= h($d['title']) ?></span></button>
        </form>
        <?php endif; ?>
        <?php if ($canWrite): ?>
        <form method="post" enctype="multipart/form-data" action="<?= h(route('praktyki.doc.scan', ['id' => $id, 'docId' => $d['id']])) ?>" class="prk-inline mt-2">
          <?= Router::csrfField() ?>
          <label for="sc-<?= (int)$d['id'] ?>" style="font-size:.85rem;text-transform:none;letter-spacing:0"><?= empty($d['scan_path']) ? 'Wgraj skan podpisanego dokumentu' : 'Zastąp skan' ?><span class="visually-hidden">: <?= h($d['title']) ?></span></label>
          <input id="sc-<?= (int)$d['id'] ?>" type="file" name="scan" accept="application/pdf,image/jpeg,image/png" required aria-describedby="sc-h-<?= (int)$d['id'] ?>">
          <button class="mt-btn mt-btn--ghost prk-btn-sm" type="submit">Wgraj skan</button>
          <span class="prk-hint" id="sc-h-<?= (int)$d['id'] ?>">PDF, JPG albo PNG do 20 MB. Status zmieni się na „podpisany”.</span>
        </form>
        <?php endif; ?>
        <?php if ($canWrite): ?>
        <form method="post" action="<?= h(route('praktyki.doc.update', ['id' => $id, 'docId' => $d['id']])) ?>" class="prk-inline mt-2">
          <?= Router::csrfField() ?>
          <label class="visually-hidden" for="sg-<?= (int)$d['id'] ?>">Status podpisu: <?= h($d['title']) ?></label>
          <select id="sg-<?= (int)$d['id'] ?>" name="signature_status"><?php foreach ($sigLabels as $k => $v): ?><option value="<?= $k ?>" <?= $d['signature_status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
          <label style="font-size:.85rem;display:inline-flex;gap:.3rem;align-items:center"><input type="checkbox" name="shared" value="1" <?= (int)$d['shared'] ? 'checked' : '' ?>> udostępnij praktykantowi</label>
          <button class="mt-btn mt-btn--ghost prk-btn-sm" type="submit">Zapisz</button>
        </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if ($canWrite): ?>
  <div class="mt-group mt-3"><h2 class="mt-h3">Wygeneruj dokument (Generator EODoK/EZD)</h2>
    <form method="post" action="<?= h(route('praktyki.doc.generate', ['id' => $id])) ?>" class="prk-form prk-grid prk-grid--3">
      <?= Router::csrfField() ?>
      <div><label for="dk-kind">Rodzaj</label><select id="dk-kind" name="kind"><?php foreach (INTERNSHIP_DOC_KINDS as $k => [$l]): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div><label for="dk-ezd">Inna koszulka EZD (id, opcjonalnie)</label><input id="dk-ezd" type="number" name="ezd_sprawa_id" min="0" aria-describedby="dk-ezd-h"><p class="prk-hint" id="dk-ezd-h">Puste = koszulka tej praktyki (JRWA <?= h(InternshipEzd::jrwa()) ?>).</p></div>
      <div style="align-self:center"><label style="display:inline-flex;gap:.4rem;align-items:center;text-transform:none;letter-spacing:0;font-size:.95rem;color:var(--pvm-ink)"><input type="checkbox" name="share" value="1" style="width:auto;min-height:0"> Udostępnij od razu w panelu WWW</label></div>
      <div class="full"><label style="display:inline-flex;gap:.4rem;align-items:center;text-transform:none;letter-spacing:0;font-size:.95rem;color:var(--pvm-ink)"><input type="checkbox" name="send_podanie" value="1" checked style="width:auto;min-height:0"> Przy podaniu: wyślij kandydatowi e-mail z instrukcją i nowym kodem dostępu</label></div>
      <div class="full"><button class="mt-btn" type="submit">Wygeneruj DOCX</button>
        <p class="prk-hint">Zaświadczenie podstawia sumę godzin zatwierdzonych w dzienniku. Dokument dostaje numer i kod QR z rejestru dokumentów oraz sumę SHA-256.</p></div>
    </form>
  </div>
  <?php endif; ?>
</section>

<section data-pvm-panel="dostep" id="panel-dostep" role="tabpanel" aria-labelledby="tab-dostep" tabindex="-1" hidden>
  <div class="mt-group">
    <h2 class="mt-h3">Panel praktyki.feer.org.pl</h2>
    <dl class="mt-kv">
      <div><dt>Dostęp</dt><dd class="<?= (int)$i['portal_access'] ? 'mt-yes' : 'mt-no' ?>"><?= (int)$i['portal_access'] ? 'włączony' : 'wyłączony' ?></dd></div>
      <div><dt>Konto Logto</dt><dd><?= $i['logto_user_id'] ? 'powiązane' : 'jeszcze nie logował(a) się' ?></dd></div>
    </dl>
    <p class="prk-hint mt-2">Logowanie przez FEER SSO wymaga roli „praktykant” w Logto. Mietek wyłącza dostęp po zakończeniu praktyki (z karencją na uzupełnienie dziennika).</p>
    <?php if ($token): ?>
      <div class="mt-note" role="alert"><i class="bi bi-key" aria-hidden="true"></i><div><strong>Token dostępu — skopiuj teraz, nie pokażemy go ponownie.</strong>
        <div class="prk-token mt-2"><code><?= h($token) ?></code><button type="button" class="mt-copy" data-copy="<?= h($token) ?>" aria-label="Kopiuj token"><i class="bi bi-clipboard" aria-hidden="true"></i></button></div></div></div>
    <?php endif; ?>
    <?php if ($canWrite): ?>
    <div class="prk-actions">
      <?php if (in_array($i['status'], INTERNSHIP_ACTIVE, true)): ?>
      <form method="post" action="<?= h(route('praktyki.token', ['id' => $id])) ?>" class="prk-inline">
        <?= Router::csrfField() ?>
        <label for="tk-days" style="font-size:.85rem">Ważność (dni)</label><input id="tk-days" type="number" name="days" value="30" min="1" max="180" style="width:5rem">
        <button class="mt-btn prk-btn-sm" type="submit"><i class="bi bi-key" aria-hidden="true"></i> Wydaj token dostępu</button>
      </form>
      <?php endif; ?>
      <?php if ((int)$i['portal_access']): ?>
      <form method="post" action="<?= h(route('praktyki.token.revoke', ['id' => $id])) ?>" class="prk-inline">
        <?= Router::csrfField() ?><button class="mt-btn mt-btn--ghost prk-btn-sm" type="submit"><i class="bi bi-lock" aria-hidden="true"></i> Wyłącz dostęp</button>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</section>

<section data-pvm-panel="historia" id="panel-historia" role="tabpanel" aria-labelledby="tab-historia" tabindex="-1" hidden>
  <?php if (!$events): ?><p class="mt-empty">Brak zdarzeń.</p><?php else: ?>
  <ul class="mt-feed">
    <?php foreach ($events as $e): ?>
      <li><span class="av" aria-hidden="true"><i class="bi bi-clock"></i></span><div style="flex:1;min-width:0">
        <div class="meta"><strong><?= h($e['event']) ?></strong><span><?= h(date('d.m.Y H:i', strtotime($e['created_at']))) ?> · <?= h($e['user_name'] ?: 'system') ?></span></div>
        <div class="txt"><?= h($e['details']) ?></div></div></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/_foot.php';
