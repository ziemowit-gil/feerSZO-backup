<?php
/**
 * karty30/ti/dydaktyk/materialy.php — „Materiały” w widoku „portal” (2026-12-05).
 * Materiały grupy (pliki, linki) i dodawanie nowego: zapis idzie do index.php (_op=save_material, ten sam upload i limity,
 * powiadomienie kursantów), po zapisie powrót tutaj. Edycja, usuwanie i chmura — w zakładce Materiały klasycznego panelu.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/_portal_frame.php';
[$me, $uid, $courses, $cur] = dyd_pf_boot('materialy');

$TYPES = k30_ti_material_types();
$list = $cur ? k30_ti_materials_list($cur) : [];
$lessons = $cur ? db_all("SELECT id, lesson_date, topic FROM k30_ti_sessions WHERE course_id=? AND status NOT LIKE 'cancel%' ORDER BY lesson_date DESC LIMIT 40", [$cur]) : [];

dyd_pf_begin($me, 'Materiały');
if (!$courses) { echo dyd_pf_no_courses(); dyd_pf_end(); exit; }
echo dyd_pf_course_form($courses, $cur, 'materialy.php');
?>
<details class="pu-card mb-4"<?= !$list ? ' open' : '' ?>>
  <summary class="fw-bold"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Dodaj materiał</summary>
  <form method="post" action="index.php" enctype="multipart/form-data" class="row g-3 mt-1">
    <?= dyd_pf_hidden($cur, 'materialy.php?course=' . $cur, 'save_material') ?>
    <input type="hidden" name="_tab" value="materialy">
    <div class="col-md-8"><label class="form-label fw-semibold" for="pf-m-t">Tytuł</label><input class="form-control" id="pf-m-t" name="title" required maxlength="200"></div>
    <div class="col-md-4"><label class="form-label fw-semibold" for="pf-m-ty">Rodzaj</label>
      <select class="form-select" id="pf-m-ty" name="type"><?php foreach ($TYPES as $k => $t): ?><option value="<?= h($k) ?>"<?= $k === 'plik' ? ' selected' : '' ?>><?= h($t['label']) ?></option><?php endforeach; ?></select></div>
    <div class="col-12"><label class="form-label fw-semibold" for="pf-m-d">Opis <span class="fw-normal">(nieobowiązkowo)</span></label><textarea class="form-control" id="pf-m-d" name="description" rows="2"></textarea></div>
    <div class="col-md-6"><label class="form-label fw-semibold" for="pf-m-f">Plik</label><input class="form-control" type="file" id="pf-m-f" name="attach"></div>
    <div class="col-md-6"><label class="form-label fw-semibold" for="pf-m-u">albo link</label><input class="form-control" type="url" id="pf-m-u" name="url" placeholder="https://"></div>
    <div class="col-md-6"><label class="form-label fw-semibold" for="pf-m-s">Do lekcji <span class="fw-normal">(nieobowiązkowo)</span></label>
      <select class="form-select" id="pf-m-s" name="session_id"><option value="">Bez lekcji</option>
        <?php foreach ($lessons as $l): ?><option value="<?= (int)$l['id'] ?>"><?= h(date('d.m.Y', strtotime((string)$l['lesson_date'])) . (trim((string)$l['topic']) !== '' ? ' — ' . $l['topic'] : '')) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-6 d-flex flex-wrap align-items-end gap-3">
      <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="notify" value="1" id="pf-m-n" checked><label class="form-check-label" for="pf-m-n">Powiadom kursantów</label></div>
      <button class="btn btn-primary ms-auto">Dodaj materiał</button>
    </div>
  </form>
</details>

<?php if (!$list): ?>
<div class="pu-card"><p class="mb-0">W tej grupie nie ma jeszcze materiałów.</p></div>
<?php else: ?>
<div class="pu-toolbar"><div class="pu-toolbar-search"><i class="bi bi-search" aria-hidden="true"></i>
  <label class="visually-hidden" for="pf-mq">Szukaj w materiałach</label>
  <input type="search" class="form-control" id="pf-mq" placeholder="Szukaj w materiałach" data-pu-filter=".pu-lcard" aria-describedby="pf-mq-out"></div></div>
<p id="pf-mq-out" class="pu-muted small" aria-live="polite"></p>
<?php foreach ($list as $m): ?>
<article class="pu-lcard<?= empty($m['is_active']) ? ' pu-l-off' : '' ?>">
  <div class="pu-lcard-main">
    <div class="pu-lcard-date"><i class="bi bi-<?= h(k30_ti_material_type_icon((string)$m['type'])) ?> me-1" aria-hidden="true"></i><?= h(k30_ti_material_type_label((string)$m['type'])) ?>
      <?= empty($m['is_active']) ? ' <span class="pu-st pu-st-off">Ukryty przed kursantami</span>' : '' ?></div>
    <h3 class="pu-lcard-title"><?= h($m['title']) ?></h3>
    <div class="pu-lcard-meta"><?= !empty($m['session_date']) ? 'Lekcja ' . date('d.m.Y', strtotime((string)$m['session_date'])) . ' · ' : '' ?>dodano <?= h(date('d.m.Y', strtotime((string)$m['created_at']))) ?></div>
    <?php if (trim((string)$m['description']) !== ''): ?><p class="pu-pre mb-1"><?= h($m['description']) ?></p><?php endif; ?>
    <div class="pu-lcard-actions">
      <?php if ((string)$m['attach_path'] !== ''): ?><a class="btn btn-outline-dark" href="index.php?dl=mat&amp;id=<?= (int)$m['id'] ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz<span class="visually-hidden"> <?= h($m['attach_name']) ?></span></a><?php endif; ?>
      <?php if (preg_match('~^https?://~i', (string)$m['url'])): ?><a class="btn btn-outline-dark" href="<?= h($m['url']) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Otwórz link<span class="visually-hidden"> (nowa karta)</span></a><?php endif; ?>
      <a class="btn btn-outline-dark" href="index.php?course=<?= (int)$cur ?>&amp;tab=materialy">Edytuj<span class="visually-hidden">: <?= h($m['title']) ?></span></a>
    </div>
  </div>
</article>
<?php endforeach; endif; ?>
<?php dyd_pf_end();
