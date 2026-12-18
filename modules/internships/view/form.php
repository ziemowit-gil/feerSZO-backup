<?php
/** Formularz praktyki (METRO, WCAG: etykiety, błędy przy polach z aria-describedby, podsumowanie błędów na górze). Zmienne: $i, $errors, $old, $users, $actions, $workspaces. */
require __DIR__ . '/_helpers.php';
$new = (int)$i['id'] === 0;
$PAGE_TITLE = $new ? 'Nowa praktyka' : 'Edycja praktyki — ' . $i['person_name'];
$crumb = $new ? 'Nowa praktyka' : (string)$i['person_name'];
require __DIR__ . '/_head.php';
$v = static fn(string $k, $def = '') => h((string)($old[$k] ?? $i[$k] ?? $def));
$err = static function (string $k) use ($errors): string {
    return isset($errors[$k]) ? '<p class="prk-err" id="err-' . h($k) . '"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> ' . h($errors[$k]) . '</p>' : '';
};
$aria = static fn(string $k, string $hint = ''): string => (isset($errors[$k]) ? ' aria-invalid="true"' : '')
    . (isset($errors[$k]) || $hint !== '' ? ' aria-describedby="' . trim((isset($errors[$k]) ? 'err-' . $k : '') . ' ' . $hint) . '"' : '');
$sel = static fn(string $k, $val): string => (string)($old[$k] ?? $i[$k] ?? '') === (string)$val ? ' selected' : '';
$action = $new ? route('praktyki.store') : route('praktyki.update', ['id' => $i['id']]);
?>
<header class="mt-head"><div><p class="mt-kicker">Praktyki i staże</p><h1 class="mt-title"><?= $new ? 'Nowa praktyka' : 'Edycja danych' ?></h1></div></header>

<?php if ($errors): ?>
  <div class="mt-note" role="alert" tabindex="-1" id="prk-errors" style="border-left-color:#b3261e"><i class="bi bi-exclamation-triangle" aria-hidden="true" style="color:#b3261e"></i>
    <div><strong>Popraw <?= count($errors) ?> <?= count($errors) === 1 ? 'pole' : 'pola' ?>:</strong>
      <ul class="mb-0"><?php foreach ($errors as $k => $m): ?><li><a href="#f-<?= h($k) ?>"><?= h($m) ?></a></li><?php endforeach; ?></ul></div></div>
  <script>document.getElementById('prk-errors').focus();</script>
<?php endif; ?>

<form method="post" action="<?= h($action) ?>" class="prk-form" novalidate>
  <?= Router::csrfField() ?>
  <?php if ($new): ?>
  <fieldset class="mt-group"><legend class="mt-h3">Osoba (kartoteka CRM)</legend>
    <div class="prk-grid">
      <div><label for="f-person_name">Imię i nazwisko <span aria-hidden="true">*</span></label><input id="f-person_name" name="person_name" required autocomplete="name" value="<?= $v('person_name') ?>"></div>
      <div><label for="f-email">E-mail <span aria-hidden="true">*</span></label><input id="f-email" type="email" name="email" required autocomplete="email" value="<?= $v('email') ?>"<?= $aria('email', 'h-email') ?>>
        <p class="prk-hint" id="h-email">Istniejący kontakt CRM z tym adresem zostanie użyty; inaczej powstanie nowy.</p><?= $err('email') ?></div>
      <div><label for="f-phone">Telefon</label><input id="f-phone" type="tel" name="phone" autocomplete="tel" value="<?= $v('phone') ?>"></div>
    </div>
  </fieldset>
  <?php endif; ?>

  <fieldset class="mt-group"><legend class="mt-h3">Praktyka</legend>
    <div class="prk-grid prk-grid--3">
      <div><label for="f-type">Rodzaj <span aria-hidden="true">*</span></label><select id="f-type" name="type" required<?= $aria('type') ?>><?php foreach (INTERNSHIP_TYPES as $k => $l): ?><option value="<?= h($k) ?>"<?= $sel('type', $k) ?>><?= h($l) ?></option><?php endforeach; ?></select><?= $err('type') ?></div>
      <div><label for="f-organization_name">Uczelnia / szkoła / urząd pracy</label><input id="f-organization_name" name="organization_name" list="dl-prk-org" autocomplete="off" value="<?= h((string)($old['organization_name'] ?? $i['organization_name'] ?? '')) ?>" aria-describedby="h-org"><datalist id="dl-prk-org"><?php foreach (InternshipOrgs::options() as $o): ?><option value="<?= h($o['name']) ?>"><?= h($o['group_label'] . ($o['city'] !== '' ? ' · ' . $o['city'] : '')) ?></option><?php endforeach; ?></datalist><p class="prk-hint" id="h-org">Wybierz z listy (słownik „Szkoły / uczelnie”). Nowa nazwa trafi do słownika i do CRM jako organizacja.</p></div>
      <div><label for="f-field_of_study">Kierunek / zawód</label><input id="f-field_of_study" name="field_of_study" value="<?= $v('field_of_study') ?>"></div>
      <div><label for="f-start_date">Rozpoczęcie</label><input id="f-start_date" type="date" name="start_date" value="<?= $v('start_date') ?>"<?= $aria('start_date') ?>><?= $err('start_date') ?></div>
      <div><label for="f-end_date">Zakończenie</label><input id="f-end_date" type="date" name="end_date" value="<?= $v('end_date') ?>"<?= $aria('end_date') ?>><?= $err('end_date') ?></div>
      <div><label for="f-required_hours">Wymagane godziny</label><input id="f-required_hours" type="number" name="required_hours" min="0" step="0.5" value="<?= $v('required_hours', '0') ?>"></div>
      <div><label for="f-work_mode">Tryb</label><select id="f-work_mode" name="work_mode"><?php foreach (INTERNSHIP_WORK_MODES as $k => $l): ?><option value="<?= h($k) ?>"<?= $sel('work_mode', $k) ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
      <div><label for="f-agreement_number">Nr porozumienia / umowy</label><input id="f-agreement_number" name="agreement_number" value="<?= $v('agreement_number') ?>"></div>
    </div>
  </fieldset>

  <fieldset class="mt-group"><legend class="mt-h3">Opieka i powiązania</legend>
    <div class="prk-grid prk-grid--3">
      <div><label for="f-supervisor_id">Opiekun</label><select id="f-supervisor_id" name="supervisor_id"><option value="">— wybierz —</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $sel('supervisor_id', $u['id']) ?>><?= h($u['name']) ?></option><?php endforeach; ?></select></div>
      <div><label for="f-project_id">Projekt (Działanie)</label><select id="f-project_id" name="project_id"><option value="">— brak —</option><?php foreach ($actions as $a): ?><option value="<?= (int)$a['id'] ?>"<?= $sel('project_id', $a['id']) ?>><?= h($a['nazwa']) ?></option><?php endforeach; ?></select></div>
      <div><label for="f-task_workspace_id">Obszar w module Zadania</label><select id="f-task_workspace_id" name="task_workspace_id"><option value="">— brak —</option><?php foreach ($workspaces as $w): ?><option value="<?= (int)$w['id'] ?>"<?= $sel('task_workspace_id', $w['id']) ?>><?= h($w['name']) ?></option><?php endforeach; ?></select></div>
    </div>
  </fieldset>

  <fieldset class="mt-group"><legend class="mt-h3">Formalności i RODO</legend>
    <div class="prk-grid prk-grid--3">
      <div><label for="f-medical_exam_until">Badania lekarskie ważne do</label><input id="f-medical_exam_until" type="date" name="medical_exam_until" value="<?= $v('medical_exam_until') ?>"<?= $aria('medical_exam_until') ?>><?= $err('medical_exam_until') ?></div>
      <div><label for="f-insurance_until">Ubezpieczenie NNW do</label><input id="f-insurance_until" type="date" name="insurance_until" value="<?= $v('insurance_until') ?>"<?= $aria('insurance_until') ?>><?= $err('insurance_until') ?></div>
      <div><label for="f-retention_until">Przechowywanie danych do</label><input id="f-retention_until" type="date" name="retention_until" value="<?= $v('retention_until') ?>" aria-describedby="h-ret"><p class="prk-hint" id="h-ret">Po tej dacie dane odrzuconych i anulowanych są anonimizowane.</p></div>
      <div class="full"><label for="f-accessibility_needs">Potrzeby w zakresie dostępności</label><textarea id="f-accessibility_needs" name="accessibility_needs" rows="2" aria-describedby="h-acc"><?= $v('accessibility_needs') ?></textarea><p class="prk-hint" id="h-acc">Dane szczególnej kategorii — widzą je tylko opiekun i administrator.</p></div>
      <div class="full"><label for="f-availability">Dostępność czasowa</label><textarea id="f-availability" name="availability" rows="2"><?= $v('availability') ?></textarea></div>
    </div>
  </fieldset>

  <div class="prk-actions">
    <button class="mt-btn" type="submit"><i class="bi bi-check-lg" aria-hidden="true"></i> Zapisz</button>
    <a class="mt-btn mt-btn--ghost" href="<?= h($new ? route('praktyki.index') : route('praktyki.show', ['id' => $i['id']])) ?>">Anuluj</a>
  </div>
</form>
<?php require __DIR__ . '/_foot.php';
