<?php
/**
 * crm/contact/add.php — Dodaj / edytuj kontakt CRM.
 * GET ?id=X → tryb edycji; bez id → nowy kontakt.
 */

require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/address.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
if (!can_write('crm') && !is_admin()) {
    flash_set('danger', 'Brak uprawnień do dodawania/edycji kontaktów.');
    header('Location: ' . APP_URL . '/crm/index.php');
    exit;
}
crm_migrate();
crm_require('contacts', 'write');

$edit_id = (int)($_GET['id'] ?? 0);
$is_edit = $edit_id > 0;

// Załaduj istniejący kontakt lub pusta tablica
$row = [];
if ($is_edit) {
    $row = db_one("SELECT * FROM crm_contacts WHERE id=? AND crm_active=1", [$edit_id]);
    if (!$row) {
        flash_set('danger', 'Kontakt nie istnieje.');
        header('Location: ' . APP_URL . '/crm/index.php');
        exit;
    }
}

$PAGE_TITLE = $is_edit ? 'CRM — Edytuj: ' . $row['imie_nazwisko'] : 'CRM — Nowy kontakt';
$errors = [];

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $data = [
        'imie_nazwisko' => trim($_POST['imie_nazwisko'] ?? ''),
        'type'          => in_array($_POST['type'] ?? '', ['osoba','organizacja'], true) ? $_POST['type'] : 'osoba',
        'status'        => array_key_exists($_POST['status'] ?? '', crm_statuses()) ? $_POST['status'] : 'prospect',
        'email'         => trim($_POST['email'] ?? '') ?: null,
        'telefon'       => trim($_POST['telefon'] ?? '') ?: null,
        'addr_street'   => trim($_POST['addr_street']  ?? ''),
        'addr_house'    => trim($_POST['addr_house']   ?? ''),
        'addr_flat'     => trim($_POST['addr_flat']    ?? ''),
        'addr_postal'   => trim($_POST['addr_postal']  ?? ''),
        'addr_city'     => trim($_POST['addr_city']    ?? ''),
        'addr_country'  => trim($_POST['addr_country'] ?? '') ?: 'PL',
        'adres'         => address_format($_POST) ?: (trim($_POST['adres'] ?? '') ?: null),
        'nip'           => trim($_POST['nip'] ?? '') ?: null,
        'krs'           => trim($_POST['krs'] ?? '') ?: null,
        'stanowisko'    => trim($_POST['stanowisko'] ?? '') ?: null,
        'organizacja'   => trim($_POST['organizacja'] ?? '') ?: null,
        'notatka'       => trim($_POST['notatka'] ?? '') ?: null,
        'owner_id'      => (int)($_POST['owner_id'] ?? 0) ?: null,
    ];

    // Walidacja
    if ($data['imie_nazwisko'] === '') {
        $errors[] = 'Imię i nazwisko / nazwa jest wymagana.';
    }
    if ($data['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Podany adres e-mail jest nieprawidłowy.';
    }

    if (!$errors) {
        $user_id = (int)(current_user()['id'] ?? 0);
        if ($is_edit) {
            CrmManager::updateContact($edit_id, $data);
            CrmManager::saveFieldValues($edit_id, crm_post_custom_fields($data['type']));
            flash_set('success', 'Kontakt zaktualizowany pomyślnie.');
            header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $edit_id);
        } else {
            $data['created_by'] = $user_id;
            $new_id = CrmManager::createContact($data);
            CrmManager::saveFieldValues($new_id, crm_post_custom_fields($data['type']));
            // Cel wejścia „Utworzenie kontaktu” zapisany sam (2026-12-04): wpis w dzienniku wejść (modules/crmAccessLog), więc
            // nowa kartoteka otwiera się od razu, bez pytania o cel; osoba widzi go w portalu (Dostęp do moich danych).
            try {
                require_once dirname(dirname(__DIR__)) . '/modules/crmAccessLog/logic/crmAccessLog.php';
                crmAccessMigrate();
                $u = current_user() ?: [];
                $now = date('Y-m-d H:i:s');
                $logId = (int)db_insert('crm_access_log', [
                    'contact_id' => $new_id, 'user_id' => $user_id ?: null,
                    'user_name' => trim((string)($u['first_name'] ?? '') . ' ' . (string)($u['last_name'] ?? '')) ?: (string)($u['name'] ?? ''),
                    'reason_id' => null, 'reason_label' => 'Utworzenie kontaktu', 'reason_text' => '',
                    'visible' => 1, 'views' => 1, 'ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                    'created_at' => $now, 'last_at' => $now,
                ]);
                $_SESSION['crm_access'][$new_id] = ['log_id' => $logId, 'until' => time() + crmAccessTtl() * 60];
                audit_log('crm.contact.access', ['contact_id' => $new_id, 'log_id' => $logId, 'reason' => 'Utworzenie kontaktu', 'visible' => 1]);
            } catch (\Throwable $e) {
                error_log('[crm add] cel wejścia przy utworzeniu: ' . $e->getMessage());
            }
            flash_set('success', 'Kontakt dodany pomyślnie.');
            header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $new_id);
        }
        exit;
    }

    // Zachowaj wartości po błędzie
    $row = array_merge($row, $_POST);
}

// Typ kontaktu, pod który renderujemy formularz: z POST-a po błędzie walidacji,
// z bazy w edycji, „osoba” dla nowego. $cur_key sprowadza cztery typy do dwóch
// zestawów pól (podmioty dzielą pola organizacji).
$cur_type = (string)($row['type'] ?? 'osoba');
if (!isset(CRM_CONTACT_TYPES[$cur_type])) $cur_type = 'osoba';
$cur_key  = crm_field_applies_key($cur_type);

// Kandydaci na opiekuna — ci, którzy w ogóle pracują w CRM.
$_crm_owner_users = db_all(
    "SELECT id, CASE WHEN first_name<>'' AND last_name<>'' THEN first_name||' '||last_name ELSE name END AS n
       FROM users WHERE is_active=1 ORDER BY n"
);

// Mapa typ → zestaw pól, żeby skrypt formularza nie musiał znać CRM_CONTACT_TYPES.
$_type_keys = [];
foreach (CRM_CONTACT_TYPES as $_tk => $_tv) $_type_keys[$_tk] = crm_field_applies_key($_tk);

// Definicje pól dodatkowych — WSZYSTKIE (oba typy), bo formularz przełącza je
// na żywo przy zmianie typu kontaktu. Filtr po typie robi JS + zapis niżej.
$_field_defs_all = CrmManager::getFieldDefs();
$_field_defs     = array_filter($_field_defs_all, 'crm_field_visible');
$_field_values   = $is_edit ? CrmManager::getFieldValues($edit_id) : [];

// Widoczność i edytowalność pól systemowych w formularzu
$_sfe = [];
foreach (['email','telefon','adres','stanowisko','organizacja','nip','krs','notatka'] as $_sfk) {
    $_sfe[$_sfk] = [
        'vis'  => crm_sys_field_visible($_sfk),
        'edit' => crm_sys_field_editable($_sfk),
    ];
}

include __DIR__ . '/../includes/header_crm.php';
?>

<!-- Breadcrumb -->
<nav aria-label="Ścieżka nawigacji" class="mb-2">
  <ol class="breadcrumb mb-0" style="font-size:.82rem">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/index.php"><i class="bi bi-diagram-2-fill me-1" style="color:var(--crm-primary)"></i>CRM</a></li>
    <?php if ($is_edit): ?>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= $edit_id ?>"><?= h($row['imie_nazwisko']) ?></a></li>
    <li class="breadcrumb-item active" aria-current="page">Edytuj</li>
    <?php else: ?>
    <li class="breadcrumb-item active" aria-current="page">Nowy kontakt</li>
    <?php endif; ?>
  </ol>
</nav>

<!-- Object header -->
<div class="crm-object-header shadow-sm mb-3">
  <div class="crm-object-icon" aria-hidden="true">
    <i class="bi bi-person-plus-fill"></i>
  </div>
  <div>
    <h1 class="crm-object-title"><?= $is_edit ? 'Edytuj kontakt' : 'Nowy kontakt CRM' ?></h1>
    <div class="crm-object-count"><?= $is_edit ? h($row['imie_nazwisko']) : 'Wystarczy imię i nazwisko, resztę możesz dodać później' ?></div>
  </div>
  <div class="crm-object-actions">
    <?php if ($is_edit): ?>
    <a href="<?= APP_URL ?>/crm/contact/view.php?id=<?= $edit_id ?>" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-x-lg me-1"></i>Anuluj
    </a>
    <?php else: ?>
    <a href="<?= APP_URL ?>/crm/index.php" class="btn btn-sm btn-outline-secondary">
      <i class="bi bi-arrow-left me-1"></i>Lista kontaktów
    </a>
    <?php endif; ?>
  </div>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger d-flex align-items-start gap-2 mb-3" role="alert">
  <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1" aria-hidden="true"></i>
  <ul class="mb-0 ps-2">
    <?php foreach ($errors as $e): ?>
    <li><?= h($e) ?></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<!-- ══ FORMULARZ ════════════════════════════════════════════════════════════
     Uproszczony 2026-12-04: na górze tylko najważniejsze (nazwa, typ, e-mail, telefon) i przycisk zapisu;
     reszta w zwijanej sekcji „Więcej danych (opcjonalnie)”, rozwiniętej przy edycji i gdy coś w niej wpisano. -->
<?php
$_lock = static fn(string $k): string => !$_sfe[$k]['edit'] ? '<span class="badge bg-secondary ms-1" style="font-size:.65rem" title="Brak uprawnień do edycji"><i class="bi bi-lock-fill" aria-hidden="true"></i><span class="visually-hidden">tylko do odczytu</span></span>' : '';
$_ro   = static fn(string $k): string => !$_sfe[$k]['edit'] ? ' readonly disabled' : '';
$_rocl = static fn(string $k): string => !$_sfe[$k]['edit'] ? ' bg-light text-muted' : '';
$_more_open = $is_edit || $errors;
if (!$_more_open) {
    foreach (['stanowisko','organizacja','addr_street','addr_city','addr_postal','nip','krs','notatka','owner_id'] as $_mk) {
        if (trim((string)($row[$_mk] ?? '')) !== '') { $_more_open = true; break; }
    }
}
?>
<form method="post" novalidate data-dupcheck="<?= APP_URL ?>/crm/api/dup_check.php" aria-label="Formularz kontaktu CRM" class="ck-form">
<input type="hidden" name="_csrf" value="<?= csrf_token() ?>">

<section class="card ck-key" aria-labelledby="ck-key-h">
  <div class="card-body">
    <h2 id="ck-key-h" class="ck-key-title">Najważniejsze</h2>

    <div class="row g-3">
      <div class="col-md-8">
        <label class="form-label fw-semibold" for="imie_nazwisko">
          <span data-crm-label="osoba"<?= $cur_key === 'osoba' ? '' : ' hidden' ?>>Imię i nazwisko</span>
          <span data-crm-label="organizacja"<?= $cur_key === 'organizacja' ? '' : ' hidden' ?>>Nazwa podmiotu</span>
          <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(wymagane)</span>
        </label>
        <input type="text" name="imie_nazwisko" id="imie_nazwisko"
               class="form-control form-control-lg"
               value="<?= h($row['imie_nazwisko'] ?? '') ?>"
               required aria-required="true"
               <?= $errors && trim((string)($row['imie_nazwisko'] ?? '')) === '' ? 'aria-invalid="true" autofocus' : (!$is_edit ? 'autofocus' : '') ?>
               data-ph-osoba="np. Jan Kowalski"
               data-ph-organizacja="np. Fundacja Edukacji XYZ"
               placeholder="<?= $cur_key === 'organizacja' ? 'np. Fundacja Edukacji XYZ' : 'np. Jan Kowalski' ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold" for="type">Typ</label>
        <?php /* Wszystkie typy ze słownika — edycja kontrahenta czy partnera nie może go przestawić na „osobę”. */ ?>
        <select name="type" id="type" class="form-select form-select-lg">
          <?php foreach (CRM_CONTACT_TYPES as $tk => $tv): ?>
          <option value="<?= h($tk) ?>" <?= $cur_type === $tk ? 'selected' : '' ?>><?= h($tv['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <?php if ($_sfe['email']['vis']): ?>
      <div class="col-sm-6">
        <label class="form-label fw-semibold" for="email">E-mail<?= $_lock('email') ?></label>
        <input type="email" name="email" id="email"
               class="form-control form-control-lg<?= $_rocl('email') ?>"
               value="<?= h($row['email'] ?? '') ?>"
               placeholder="email@domena.pl" autocomplete="email"
               <?= $errors && ($row['email'] ?? '') !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL) ? 'aria-invalid="true"' : '' ?><?= $_ro('email') ?>>
      </div>
      <?php endif; ?>
      <?php if ($_sfe['telefon']['vis']): ?>
      <div class="col-sm-6">
        <label class="form-label fw-semibold" for="telefon">Telefon<?= $_lock('telefon') ?></label>
        <input type="tel" name="telefon" id="telefon"
               class="form-control form-control-lg phone-48<?= $_rocl('telefon') ?>"
               value="<?= h($row['telefon'] ?? '') ?>"
               placeholder="123 456 789" autocomplete="tel"<?= $_ro('telefon') ?>>
      </div>
      <?php endif; ?>
    </div>

    <div class="d-flex flex-wrap gap-2 align-items-center mt-4">
      <button type="submit" class="btn btn-crm-primary btn-lg">
        <i class="bi bi-check-lg me-1" aria-hidden="true"></i><?= $is_edit ? 'Zapisz zmiany' : 'Utwórz kontakt' ?>
      </button>
      <a href="<?= $is_edit ? APP_URL . '/crm/contact/view.php?id=' . $edit_id : APP_URL . '/crm/index.php' ?>" class="btn btn-outline-secondary">Anuluj</a>
      <span class="ck-hint">Wymagane jest tylko <span data-crm-label="osoba"<?= $cur_key === 'osoba' ? '' : ' hidden' ?>>imię i nazwisko</span><span data-crm-label="organizacja"<?= $cur_key === 'organizacja' ? '' : ' hidden' ?>>nazwa podmiotu</span>.</span>
    </div>
  </div>
</section>

<details class="card ck-more mt-3"<?= $_more_open ? ' open' : '' ?>>
  <summary class="ck-more-sum">
    <span class="ck-more-title">Więcej danych <span class="fw-normal">(opcjonalnie)</span></span>
    <span class="ck-more-list">stanowisko, firma, adres, status, opiekun, notatka</span>
  </summary>
  <div class="card-body pt-0">

    <div class="row g-3">
      <?php if ($_sfe['stanowisko']['vis']): ?>
      <div class="col-sm-6">
        <label class="form-label" for="stanowisko">Stanowisko / rola<?= $_lock('stanowisko') ?></label>
        <input type="text" name="stanowisko" id="stanowisko"
               class="form-control<?= $_rocl('stanowisko') ?>"
               value="<?= h($row['stanowisko'] ?? '') ?>"
               placeholder="np. Prezes, Wolontariusz"<?= $_ro('stanowisko') ?>>
      </div>
      <?php endif; ?>
      <?php if ($_sfe['organizacja']['vis']): ?>
      <?php /* Pracodawca osoby; dla podmiotu nazwa jest w polu głównym. */ ?>
      <div class="col-sm-6" data-crm-only="osoba"<?= $cur_key === 'osoba' ? '' : ' hidden' ?>>
        <label class="form-label" for="organizacja">Firma / organizacja<?= $_lock('organizacja') ?></label>
        <input type="text" name="organizacja" id="organizacja"
               class="form-control<?= $_rocl('organizacja') ?>"
               value="<?= h($row['organizacja'] ?? '') ?>"
               placeholder="Nazwa firmy lub organizacji"<?= $_ro('organizacja') ?>>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($_sfe['nip']['vis'] || $_sfe['krs']['vis']): ?>
    <div class="row g-3 mt-0" data-crm-only="organizacja"<?= $cur_key === 'organizacja' ? '' : ' hidden' ?>>
      <?php if ($_sfe['nip']['vis']): ?>
      <div class="col-sm-6">
        <label class="form-label" for="nip">NIP<?= $_lock('nip') ?></label>
        <input type="text" name="nip" id="nip"
               class="form-control font-monospace<?= $_rocl('nip') ?>"
               value="<?= h($row['nip'] ?? '') ?>"
               placeholder="0000000000" maxlength="13" pattern="[\d\-]{9,13}" inputmode="numeric"<?= $_ro('nip') ?>>
      </div>
      <?php endif; ?>
      <?php if ($_sfe['krs']['vis']): ?>
      <div class="col-sm-6">
        <label class="form-label" for="krs">KRS<?= $_lock('krs') ?></label>
        <input type="text" name="krs" id="krs"
               class="form-control font-monospace<?= $_rocl('krs') ?>"
               value="<?= h($row['krs'] ?? '') ?>"
               placeholder="0000000000" maxlength="10" pattern="\d{10}" inputmode="numeric"<?= $_ro('krs') ?>>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($_sfe['adres']['vis']): ?>
    <div class="mt-3">
      <?php echo address_widget($row, ['label'=>'Adres korespondencyjny', 'autocomplete'=>true, 'readonly' => !$_sfe['adres']['edit']]); ?>
    </div>
    <?php endif; ?>

    <div class="row g-3 mt-1">
      <div class="col-sm-6">
        <label class="form-label" for="status">Status</label>
        <select name="status" id="status" class="form-select" aria-describedby="status-help">
          <?php foreach (crm_statuses_with((string)($row["status"] ?? crm_status_default())) as $sk => $sv): ?>
          <option value="<?= h($sk) ?>" <?= ($row['status'] ?? 'prospect') === $sk ? 'selected' : '' ?>><?= h($sv['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <div id="status-help" class="form-text">Etap relacji z kontaktem.</div>
      </div>
      <div class="col-sm-6">
        <?php /* Opiekun = kto prowadzi relację; nie autor wpisu i nie dostęp z grup. */ ?>
        <label class="form-label" for="owner_id">Opiekun</label>
        <select name="owner_id" id="owner_id" class="form-select" aria-describedby="owner-help">
          <option value="">— nieprzypisany —</option>
          <?php foreach ($_crm_owner_users as $ou): ?>
          <option value="<?= (int)$ou['id'] ?>" <?= (int)($row['owner_id'] ?? 0) === (int)$ou['id'] ? 'selected' : '' ?>><?= h($ou['n']) ?></option>
          <?php endforeach; ?>
        </select>
        <div id="owner-help" class="form-text">Kto prowadzi ten kontakt. Nie zmienia dostępu.</div>
      </div>
    </div>

    <?php if ($_sfe['notatka']['vis']): ?>
    <div class="mt-3">
      <label class="form-label" for="notatka">Notatka<?= $_lock('notatka') ?></label>
      <textarea name="notatka" id="notatka"
                class="form-control<?= $_rocl('notatka') ?>" rows="3"
                placeholder="Opcjonalna notatka o kontakcie…"<?= $_ro('notatka') ?>><?= h($row['notatka'] ?? '') ?></textarea>
    </div>
    <?php endif; ?>

  <?php
  // Renderujemy definicje OBU typów. Te nietrafione w bieżący typ idą z atrybutem
  // hidden i wyłączonymi polami — przełącznik typu odsłania je bez przeładowania,
  // a zapis i tak filtruje po stronie serwera (crm_post_custom_fields).
  $visible_defs = array_filter($_field_defs, fn($fd) => !in_array($fd['field_type'] ?? '', ['rollup', 'formula'], true));
  if ($visible_defs):
  ?>
  <!-- Dodatkowe pola -->
  <div class="mt-4" id="cf-section">
    <div>
      <div>
        <h3 class="ck-sub">Dodatkowe informacje</h3>
        <div class="row g-3">
          <?php foreach ($visible_defs as $fd):
            $fid      = (int)$fd['id'];
            $fname    = "custom_fields[$fid]";
            $can_edit = crm_field_editable($fd);
            // Wartość: z POST przy błędzie, z bazy w edycji, pusta dla nowych
            $fval  = $_POST['custom_fields'][$fid]
                     ?? $_field_values[$fid]
                     ?? '';
            $col   = in_array($fd['field_type'], ['textarea']) ? 'col-12' : 'col-sm-6';
            $ro    = $can_edit ? '' : ' readonly disabled';
            $ro_cls= $can_edit ? '' : ' bg-light text-muted';
          ?>
          <?php
            $f_on  = crm_field_applies_to_type($fd, $cur_type);
            $f_off = $f_on ? '' : ' disabled';   // ukryte pole nie ma trafiać do POST-a
          ?>
          <div class="<?= $col ?>" data-crm-only="<?= h($fd['applies_to']) ?>"<?= $f_on ? '' : ' hidden' ?>>
            <label class="form-label" for="cf_<?= $fid ?>">
              <?= h($fd['label']) ?>
              <?php if (!$can_edit): ?>
              <span class="badge bg-secondary ms-1" style="font-size:.65rem" title="Brak uprawnień do edycji">
                <i class="bi bi-lock-fill"></i>
              </span>
              <?php endif; ?>
            </label>
            <?php if ($fd['field_type'] === 'textarea'): ?>
              <textarea class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" rows="3"<?= $ro ?><?= $f_off ?>><?= h($fval) ?></textarea>
            <?php elseif ($fd['field_type'] === 'select'):
              $opts = json_decode($fd['options'], true) ?: [];
            ?>
              <select class="form-select<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>"<?= $can_edit ? '' : ' disabled' ?><?= $f_off ?>>
                <option value="">— wybierz —</option>
                <?php foreach ($opts as $opt): ?>
                <option value="<?= h($opt) ?>" <?= $fval === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                <?php endforeach; ?>
              </select>
            <?php elseif ($fd['field_type'] === 'checkbox'): ?>
              <div class="form-check mt-1">
                <?php /* Ukryty bliźniak — bez niego odznaczenie pola nigdy nie
                         docierałoby do zapisu (przeglądarka nie wysyła pustych checkboxów). */ ?>
                <input type="hidden" name="<?= $fname ?>" value=""<?= $can_edit ? '' : ' disabled' ?><?= $f_off ?>>
                <input class="form-check-input" type="checkbox" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="1"
                       <?= $fval ? 'checked' : '' ?><?= $can_edit ? '' : ' disabled' ?><?= $f_off ?>>
                <label class="form-check-label" for="cf_<?= $fid ?>">Tak</label>
              </div>
            <?php elseif ($fd['field_type'] === 'date'): ?>
              <input type="date" class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>"<?= $ro ?><?= $f_off ?>>
            <?php elseif ($fd['field_type'] === 'number'): ?>
              <input type="number" class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>"<?= $ro ?><?= $f_off ?>>
            <?php elseif ($fd['field_type'] === 'url'): ?>
              <input type="url" class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>" placeholder="https://"<?= $ro ?><?= $f_off ?>>
            <?php elseif ($fd['field_type'] === 'email'): ?>
              <input type="email" class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>"<?= $ro ?><?= $f_off ?>>
            <?php else: ?>
              <input type="text" class="form-control<?= $ro_cls ?>" id="cf_<?= $fid ?>" name="<?= $fname ?>" value="<?= h($fval) ?>"<?= $ro ?><?= $f_off ?>>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>


    <div class="d-flex flex-wrap gap-2 mt-4">
      <button type="submit" class="btn btn-crm-primary">
        <i class="bi bi-check-lg me-1" aria-hidden="true"></i><?= $is_edit ? 'Zapisz zmiany' : 'Utwórz kontakt' ?>
      </button>
    </div>
  </div>
</details>
</form>

<style>
/* Bootstrap ustawia .card { display:flex }, co bije domyślne [hidden] przeglądarki.
   Bez tej reguły karta „Dane rejestrowe” nie chowałaby się przy typie „osoba”. */
[data-crm-only][hidden], [data-crm-label][hidden], #cf-section[hidden] { display:none !important }
/* Uproszczony formularz: wyróżnione najważniejsze, reszta zwinięta. Kontrast tekstu ≥ 4,5:1. */
.ck-form { max-width: 880px; }
.ck-key { border: 2px solid #1E6DFF; border-left-width: 6px; }
.ck-key-title { font-size: 1.05rem; font-weight: 700; color: #1F2937; margin-bottom: 1rem; }   /* 14,7:1 */
.ck-hint { font-size: .85rem; color: #4B5563; }                                                  /* 7,6:1 */
.ck-more-sum { cursor: pointer; padding: .9rem 1rem; display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; list-style: none; }
.ck-more-sum::-webkit-details-marker { display: none; }
.ck-more-sum::before { content: "▸"; color: #1E3A8A; font-size: .9rem; }                       /* 10,4:1 */
.ck-more[open] > .ck-more-sum::before { content: "▾"; }
.ck-more-title { font-weight: 600; color: #1E3A8A; }
.ck-more-list { font-size: .82rem; color: #4B5563; }
.ck-more-sum:focus-visible { outline: 3px solid #1E6DFF; outline-offset: 2px; border-radius: 4px; }
.ck-sub { font-size: .95rem; font-weight: 600; color: #1F2937; margin-bottom: .75rem; }
</style>
<script>
/**
 * Pola zależne od typu kontaktu.
 *
 * Formularz zawiera pola OBU zestawów; przełącznik „Typ kontaktu” odsłania
 * właściwy bez przeładowania strony. Ukryte pola są dodatkowo `disabled`, żeby
 * nie trafiały do POST-a — dzięki temu przestawienie typu nie kasuje wartości
 * drugiego zestawu (serwer ich po prostu nie dostaje i zostawia w bazie).
 */
(function() {
    'use strict';
    var sel = document.getElementById('type');
    if (!sel) return;
    var KEYS = <?= json_encode($_type_keys, JSON_UNESCAPED_UNICODE) ?>;

    function apply() {
        var key = KEYS[sel.value] || 'osoba';

        document.querySelectorAll('[data-crm-only]').forEach(function(el) {
            var on = el.dataset.crmOnly === 'both' || el.dataset.crmOnly === key;
            el.hidden = !on;
            el.querySelectorAll('input, select, textarea').forEach(function(f) {
                // Pole zablokowane uprawnieniami jest już `disabled`, więc nie dostanie
                // znacznika typeOff i nie zostanie odblokowane przy powrocie typu.
                if (!on && !f.disabled) { f.dataset.typeOff = '1'; f.disabled = true; }
                else if (on && f.dataset.typeOff === '1') { delete f.dataset.typeOff; f.disabled = false; }
            });
        });

        document.querySelectorAll('[data-crm-label]').forEach(function(el) {
            el.hidden = el.dataset.crmLabel !== key;
        });

        var name = document.getElementById('imie_nazwisko');
        if (name && name.dataset['ph' + key.charAt(0).toUpperCase() + key.slice(1)]) {
            name.placeholder = name.dataset['ph' + key.charAt(0).toUpperCase() + key.slice(1)];
        }

        // Sekcja pól dodatkowych znika, gdy dla tego typu nie ma czego pokazać.
        var sec = document.getElementById('cf-section');
        if (sec) {
            var any = Array.prototype.some.call(
                sec.querySelectorAll('[data-crm-only]'), function(el) { return !el.hidden; });
            sec.hidden = !any;
        }
    }

    sel.addEventListener('change', apply);
    apply();
})();
</script>

<script src="<?= APP_URL ?>/assets/js/crm-dupcheck.js?v=1" defer></script>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
