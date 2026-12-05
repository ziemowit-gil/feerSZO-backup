<?php
/**
 * crm/contact/view.php — Karta kontaktu CRM.
 *
 * AJAX: każda sekcja (notatki, tagi, relacje, grupy, działania) odświeżana
 * niezależnie bez przeładowania strony.
 * GET  ?id=X&_section=name  → JSON { ok, html }
 * POST z X-Requested-With: XMLHttpRequest → JSON { ok, section, html }
 */

require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_domains.php';   // crm_email_domain() w strefie usuwania
require_once dirname(dirname(__DIR__)) . '/includes/mime_text.php';    // crm_mail_body_snippet()
require_once dirname(dirname(__DIR__)) . '/includes/crm_consent.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_beneficiary.php';
if (module_enabled('donations_enabled')) { require_once dirname(dirname(__DIR__)) . '/includes/donations.php'; require_once dirname(dirname(__DIR__)) . '/includes/donors.php'; }
require_once dirname(dirname(__DIR__)) . '/includes/address.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_offers.php';
require_once dirname(dirname(__DIR__)) . '/modules/payment_portal/logic/paymentPortal.php'; // pp_vnrb_for_crm()
require_once dirname(dirname(__DIR__)) . '/includes/crm_office.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_sekrety.php';     // „Wyślij sekret” (jednorazowe linki Sekrety FEER)

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
crm_migrate();
crm_require('contacts', 'read');

$crm_can_write  = can_write('crm') || is_admin();
$crm_can_delete = can_delete('crm') || is_admin();

$id      = (int)($_GET['id'] ?? 0);
$contact = CrmManager::getContact($id);

if (!$contact) {
    flash_set('danger', 'Kontakt nie istnieje lub został usunięty.');
    header('Location: ' . APP_URL . '/crm/index.php');
    exit;
}

$PAGE_TITLE = 'CRM — ' . $contact['imie_nazwisko'];

// ── Uzasadnienie wejścia (modules/crmAccessLog): bez ważnego celu kartoteka się nie otwiera ──
// Sekcje AJAX (?_section=, POST XHR) wołane są z już otwartej karty — nie pytają drugi raz.
require_once dirname(dirname(__DIR__)) . '/modules/crmAccessLog/logic/crmAccessLog.php';
crmAccessMigrate();
$gateError = null; $gateOld = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_action'] ?? '') === 'access_reason') {
    csrf_check();
    $gateOld = ['reason_id' => (int)($_POST['reason_id'] ?? 0), 'reason_text' => (string)($_POST['reason_text'] ?? '')];
    $r = crmAccessRecord($id, $gateOld['reason_id'], $gateOld['reason_text']);
    if ($r['ok']) { header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id); exit; }
    $gateError = $r['error'];
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['_section']) && !crmAccessValid($id, true)) $gateError ??= '';
if ($gateError !== null) {
    $gateError = $gateError !== '' ? $gateError : null;
    include dirname(dirname(__DIR__)) . '/modules/crmAccessLog/view/gate.php';
    exit;
}

// ── Funkcje ładowania danych pomocniczych ─────────────────────────────────────
function _cv_load_activities(int $id): array {
    return db_all(
        "SELECT a.*, u.name AS assigned_name,
                u.first_name AS assigned_fn, u.last_name AS assigned_ln
         FROM crm_activities a
         LEFT JOIN users u ON u.id = a.assigned_to
         WHERE a.contact_id = ?
         ORDER BY a.status ASC, a.scheduled_at ASC NULLS LAST, a.created_at DESC
         LIMIT 20",
        [$id]
    );
}

function _cv_activity_cfg(): array {
    return [
        'call'    => ['label' => 'Telefon',   'color' => '#2E844A', 'bg' => '#EFF7ED', 'icon' => 'bi-telephone-fill'],
        'email'   => ['label' => 'E-mail',    'color' => '#0176D3', 'bg' => '#EEF4FF', 'icon' => 'bi-envelope-fill'],
        'meeting' => ['label' => 'Spotkanie', 'color' => '#7C3AED', 'bg' => '#F5F3FF', 'icon' => 'bi-people-fill'],
        'task'    => ['label' => 'Zadanie',   'color' => '#D97706', 'bg' => '#FEF3E2', 'icon' => 'bi-check2-square'],
        'demo'    => ['label' => 'Demo',      'color' => '#0891B2', 'bg' => '#ECFEFF', 'icon' => 'bi-display'],
        'lunch'   => ['label' => 'Lunch',     'color' => '#BE185D', 'bg' => '#FDF2F8', 'icon' => 'bi-cup-hot'],
        'other'   => ['label' => 'Inne',      'color' => '#6B7280', 'bg' => '#F3F4F6', 'icon' => 'bi-three-dots'],
    ];
}

// ── Renderery sekcji (używane zarówno przez pełną stronę jak i AJAX) ──────────

function _cv_tags_html(array $contact, int $id, bool $can_w, bool $can_d): string {
    require_once dirname(__DIR__, 2) . '/includes/crmCategories.php';
    $cats = crm_contact_categories($id);
    $have = array_column($cats, 'slug');
    $prim = crm_primary_map([$id])[$id] ?? null;
    $st   = crm_statuses()[$contact['status'] ?? ''] ?? ['label' => (string)($contact['status'] ?? ''), 'color' => '#939393'];
    $avail = array_values(array_filter(crm_categories(), fn($c) => !in_array($c['slug'], $have, true)));
    ob_start(); ?>
    <div id="crm-section-tags">
      <div class="mb-2" aria-label="Kategorie kontaktu">
        <div class="small fw-semibold mb-1" style="color:#374151">Kategorie
          <?php if ($prim): ?><span class="fw-normal" style="color:#4B5563"> · status: <strong style="color:#111827"><?= h($prim['label']) ?> + <?= h($st['label']) ?></strong></span><?php endif; ?></div>
        <?php if ($cats): foreach ($cats as $c): ?>
        <span class="d-inline-flex align-items-center gap-1 me-1 mb-1" style="background:<?= h($c['color']) ?>;color:#fff;padding:.1rem .5rem;font-size:.76rem;font-weight:600"
              title="<?= $c['source'] === 'auto' ? 'Nadana automatycznie z danych (umowy, darowizny, faktury…)' : 'Nadana ręcznie' ?>">
          <?= h($c['label']) ?><?= $c['source'] === 'auto' ? ' <i class="bi bi-magic" style="font-size:.65rem" aria-hidden="true"></i>' : '' ?>
          <?php if ($prim && $prim['slug'] === $c['slug']): ?><i class="bi bi-star-fill" style="font-size:.65rem" title="Kategoria główna" aria-label="Kategoria główna"></i>
          <?php elseif ($can_w && count($cats) > 1): ?>
          <form method="post" class="d-inline" data-ajax-section="tags">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="set_primary_category"><input type="hidden" name="category" value="<?= h($c['slug']) ?>">
            <button type="submit" class="border-0 p-0 bg-transparent text-white" style="line-height:1;cursor:pointer;opacity:.85" title="Ustaw jako główną" aria-label="Ustaw kategorię <?= h($c['label']) ?> jako główną"><i class="bi bi-star" style="font-size:.65rem" aria-hidden="true"></i></button>
          </form><?php endif; ?>
          <?php if ($can_w && $c['source'] === 'manual'): ?>
          <form method="post" class="d-inline" data-ajax-section="tags">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="unset_category"><input type="hidden" name="category" value="<?= h($c['slug']) ?>">
            <button type="submit" class="border-0 p-0 bg-transparent text-white" style="line-height:1;cursor:pointer" aria-label="Zdejmij kategorię <?= h($c['label']) ?>">&times;</button>
          </form>
          <?php endif; ?>
        </span>
        <?php endforeach; else: ?><span class="text-muted small">Brak kategorii.</span><?php endif; ?>
        <?php if ($can_w && $avail): ?>
        <form method="post" class="d-flex gap-2 mt-1" data-ajax-section="tags">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_action" value="set_category">
          <select name="category" class="form-select form-select-sm" aria-label="Dodaj kategorię" style="border-radius:0">
            <?php foreach ($avail as $c): ?><option value="<?= h($c['slug']) ?>"><?= h($c['label']) ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn-sm btn-crm-outline flex-shrink-0" type="submit" aria-label="Dodaj kategorię"><i class="bi bi-plus" aria-hidden="true"></i></button>
        </form>
        <?php endif; ?>
      </div>
      <?php if ($contact['tags']): ?>
      <div class="crm-tags-list mb-2" aria-label="Tagi kontaktu">
        <?php foreach ($contact['tags'] as $t): ?>
        <span class="crm-tag d-inline-flex align-items-center gap-1">
          <?= h($t['tag']) ?>
          <?php if ($can_w): ?>
          <form method="post" class="d-inline" data-ajax-section="tags">
            <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
            <input type="hidden" name="_action" value="remove_tag">
            <input type="hidden" name="tag"     value="<?= h($t['tag']) ?>">
            <button type="submit"
                    class="border-0 p-0 bg-transparent text-danger"
                    style="font-size:.7rem;line-height:1;cursor:pointer"
                    aria-label="Usuń tag <?= h($t['tag']) ?>">&times;</button>
          </form>
          <?php endif; ?>
        </span>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <p class="text-muted small mb-2" id="cv-tags-empty">Brak tagów.</p>
      <?php endif; ?>
      <?php if ($can_w): ?>
      <form method="post" class="d-flex gap-2" data-ajax-section="tags">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="add_tag">
        <input type="text" name="tag" class="form-control form-control-sm"
               placeholder="Nowy tag…" aria-label="Dodaj tag"
               pattern="[a-zA-Z0-9ąćęłńóśźżĄĆĘŁŃÓŚŹŻ\-_]{1,30}" maxlength="30"
               autocomplete="off">
        <button class="btn btn-sm btn-crm-outline flex-shrink-0" type="submit" aria-label="Dodaj tag">
          <i class="bi bi-plus" aria-hidden="true"></i>
        </button>
      </form>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function _cv_notes_html(array $contact, int $id, bool $can_w, bool $can_d): string {
    ob_start(); ?>
    <div id="crm-section-notes" aria-live="polite">
      <?php if ($can_w): ?>
      <form method="post" class="mb-3" data-ajax-section="notes" id="cv-note-form">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="add_note">
        <label for="cv_note_body" class="visually-hidden">Treść notatki</label>
        <textarea id="cv_note_body" name="note_body"
                  class="form-control form-control-sm mb-2 cv-growing-textarea"
                  rows="2" placeholder="Dodaj notatkę…"
                  aria-label="Treść notatki" required></textarea>
        <div class="d-flex align-items-center justify-content-between">
          <div class="form-check mb-0">
            <input type="checkbox" name="note_pinned" id="cv_note_pinned"
                   class="form-check-input" value="1">
            <label class="form-check-label small" for="cv_note_pinned" style="font-size:.8rem">
              <i class="bi bi-pin-angle me-1" aria-hidden="true"></i>Przypnij
            </label>
          </div>
          <button class="btn btn-sm btn-crm-primary" type="submit">
            <i class="bi bi-sticky me-1" aria-hidden="true"></i>Zapisz
          </button>
        </div>
      </form>
      <?php endif; ?>
      <?php if ($contact['notes']): ?>
        <?php foreach ($contact['notes'] as $note): ?>
        <div class="crm-note-item <?= $note['is_pinned'] ? 'pinned' : '' ?>" role="article"
             aria-label="Notatka<?= $note['is_pinned'] ? ' (przypięta)' : '' ?>">
          <?php if ($note['is_pinned']): ?>
          <i class="bi bi-pin-angle-fill text-success me-1" aria-hidden="true"></i>
          <?php endif; ?>
          <?= nl2br(h($note['body'])) ?>
          <div class="crm-note-meta d-flex align-items-center justify-content-between mt-1">
            <span>
              <i class="bi bi-person me-1" aria-hidden="true"></i><?= h($note['author_name'] ?? '—') ?>
              · <?= date_pl($note['created_at']) ?>
            </span>
            <?php if ($can_d): ?>
            <form method="post" class="d-inline" data-ajax-section="notes">
              <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
              <input type="hidden" name="_action" value="delete_note">
              <input type="hidden" name="note_id" value="<?= (int)$note['id'] ?>">
              <button class="btn btn-link p-0 text-danger" style="font-size:.75rem"
                      aria-label="Usuń tę notatkę">Usuń</button>
            </form>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      <?php else: ?>
      <p class="text-muted small mb-0">Brak notatek.</p>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function _cv_relations_html(array $contact, int $id, bool $can_w, bool $can_d, array $all_contacts): string {
    require_once dirname(dirname(__DIR__)) . '/includes/crm_households.php';
    $hh = crm_household_for_contact($id);
    ob_start(); ?>
    <div id="crm-section-relations" aria-live="polite">
      <div class="d-flex flex-wrap align-items-center gap-2 small mb-2 pb-2 border-bottom">
        <i class="bi bi-house-heart" aria-hidden="true"></i>
        <?php if ($hh): $others = array_filter($hh['members'], fn($m) => (int)$m['id'] !== $id); ?>
          <span>Gospodarstwo: <a href="<?= APP_URL ?>/crm/households.php?id=<?= (int)$hh['id'] ?>"><?= h((string)$hh['name']) ?></a><?php if ($others): ?> — z: <?= implode(', ', array_map(fn($m) => '<a href="' . APP_URL . '/crm/contact/view.php?id=' . (int)$m['id'] . '">' . h((string)$m['imie_nazwisko']) . '</a>', $others)) ?><?php endif; ?></span>
          <?php if ((int)$hh['primary_contact_id'] === $id): ?><span class="text-body-secondary">(adresat główny)</span><?php endif; ?>
        <?php else: ?>
          <span class="text-body-secondary">Bez gospodarstwa domowego.</span>
          <?php if ($can_w): ?>
          <form method="post" action="<?= APP_URL ?>/crm/households.php" class="d-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="_op" value="create">
            <input type="hidden" name="ids[]" value="<?= $id ?>">
            <input type="hidden" name="name" value="<?= h('Gospodarstwo: ' . crm_household_surname((string)$contact['imie_nazwisko'])) ?>">
            <button class="btn btn-link btn-sm p-0">Załóż gospodarstwo</button>
          </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php return ob_get_clean();
}

/** Osoby kontaktowe podmiotu — dowolna liczba osób do jednej firmy/organizacji. */
function _cv_persons_html(array $contact, int $id, bool $can_w, bool $can_d): string {
    $persons = $contact['persons'] ?? [];
    ob_start(); ?>
    <div id="crm-section-persons" aria-live="polite">
      <?php if ($persons): ?>
      <ul class="list-unstyled mb-2">
        <?php foreach ($persons as $p): ?>
        <li class="crm-relation-item align-items-start">
          <div class="crm-avatar sm" aria-hidden="true" style="background:var(--crm-primary)">
            <?= h(CrmManager::makeInitials($p['imie_nazwisko'])) ?>
          </div>
          <div class="flex-grow-1 overflow-hidden">
            <div style="font-size:.83rem;font-weight:600">
              <?= h($p['imie_nazwisko']) ?>
              <?php if (!empty($p['is_primary'])): ?>
              <span class="cv-chip" title="Osoba główna — jej nazwisko trafia na listy i do eksportu">główna</span>
              <?php endif; ?>
              <?php if (!empty($p['is_default_recipient'])): ?>
              <span class="cv-chip" style="background:var(--crm-accent-bg);color:var(--crm-accent)"
                    title="Domyślny adresat — na ten adres idzie korespondencja i wysyłka masowa">adresat</span>
              <?php endif; ?>
              <?php /* Dwa różne byty w jednej liście: osoba MAJĄCA własną kartotekę
                       (powiązanie, dane w jednym miejscu) i osoba wpisana tylko tutaj
                       (dane żyją przy podmiocie). Bez oznaczenia nikt tego nie odróżni. */ ?>
              <?php if (!empty($p['linked_contact_id'])): ?>
              <a class="cv-chip" style="background:#EFF6FF;color:#1D4ED8;text-decoration:none"
                 href="<?= APP_URL ?>/crm/contact/view.php?id=<?= (int)$p['linked_contact_id'] ?>"
                 title="Ma własną kartotekę — kliknij, aby ją otworzyć. Dane trzymamy w jednym miejscu.">
                <i class="bi bi-link-45deg" aria-hidden="true"></i>z kartoteki
              </a>
              <?php else: ?>
              <span class="cv-chip" style="background:#F3F4F6;color:#6B7280"
                    title="Dane wpisane tylko przy tym podmiocie — bez osobnej kartoteki w CRM">
                <i class="bi bi-pencil" aria-hidden="true"></i>wpisana ręcznie
              </span>
              <?php endif; ?>
            </div>
            <?php if (!empty($p['stanowisko'])): ?>
            <div class="crm-name-sub"><?= h($p['stanowisko']) ?></div>
            <?php endif; ?>
            <?php if (!empty($p['email'])): ?>
            <div style="font-size:.78rem"><a href="mailto:<?= h($p['email']) ?>"><?= h($p['email']) ?></a></div>
            <?php endif; ?>
            <?php if (!empty($p['telefon'])): ?>
            <div style="font-size:.78rem"><a href="tel:<?= h($p['telefon']) ?>"><?= h($p['telefon']) ?></a></div>
            <?php endif; ?>
            <?php if (!empty($p['notatka'])): ?>
            <div class="cv-meta" style="white-space:pre-line"><?= h($p['notatka']) ?></div>
            <?php endif; ?>
          </div>
          <div class="d-flex flex-column gap-1 align-items-end">
            <?php if ($can_w && ($p['email'] ?? '') . ($p['telefon'] ?? '') !== ''): ?>
            <?php $_is_rcp = !empty($p['is_default_recipient']); ?>
            <form method="post" class="d-inline" data-ajax-section="persons">
              <input type="hidden" name="_csrf"     value="<?= csrf_token() ?>">
              <input type="hidden" name="_action"   value="set_default_recipient">
              <input type="hidden" name="person_id" value="<?= $_is_rcp ? 0 : (int)$p['id'] ?>">
              <button type="submit" class="border-0 p-0 bg-transparent" style="font-size:.85rem;cursor:pointer;<?= $_is_rcp ? 'color:var(--crm-accent)' : '' ?>"
                      aria-pressed="<?= $_is_rcp ? 'true' : 'false' ?>"
                      aria-label="<?= $_is_rcp ? 'Odznacz' : 'Oznacz' ?> <?= h($p['imie_nazwisko']) ?> jako domyślnego adresata korespondencji"
                      title="<?= $_is_rcp ? 'Domyślny adresat korespondencji — kliknij, aby odznaczyć' : 'Oznacz jako domyślnego adresata korespondencji' ?>">
                <i class="bi <?= $_is_rcp ? 'bi-envelope-check-fill' : 'bi-envelope' ?>" aria-hidden="true"></i>
              </button>
            </form>
            <?php endif; ?>
            <?php if ($can_w && empty($p['is_primary'])): ?>
            <form method="post" class="d-inline" data-ajax-section="persons">
              <input type="hidden" name="_csrf"     value="<?= csrf_token() ?>">
              <input type="hidden" name="_action"   value="set_primary_person">
              <input type="hidden" name="person_id" value="<?= (int)$p['id'] ?>">
              <button type="submit" class="border-0 p-0 bg-transparent cv-muted" style="font-size:.85rem;cursor:pointer"
                      aria-label="Ustaw <?= h($p['imie_nazwisko']) ?> jako osobę główną" title="Ustaw jako główną">
                <i class="bi bi-star" aria-hidden="true"></i>
              </button>
            </form>
            <?php endif; ?>
            <?php if ($can_d): ?>
            <form method="post" class="d-inline" data-ajax-section="persons">
              <input type="hidden" name="_csrf"     value="<?= csrf_token() ?>">
              <input type="hidden" name="_action"   value="delete_person">
              <input type="hidden" name="person_id" value="<?= (int)$p['id'] ?>">
              <button type="submit" class="border-0 p-0 bg-transparent text-danger" style="font-size:.85rem;cursor:pointer"
                      aria-label="Usuń osobę kontaktową <?= h($p['imie_nazwisko']) ?>" title="Usuń">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
              </button>
            </form>
            <?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php else: ?>
      <p class="cv-meta mb-2">Brak osób kontaktowych.</p>
      <?php endif; ?>

      <?php if ($can_w): ?>
      <?php /* Najpierw droga „z kartoteki": jeśli osoba już jest w CRM, nie ma
               powodu przepisywać jej danych — powiązanie utrzymuje jedno źródło. */ ?>
      <details class="mt-1">
        <summary style="cursor:pointer;font-size:.8rem;color:var(--crm-primary)">
          <i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Dodaj z kartoteki CRM
        </summary>
        <form method="post" class="mt-2 border-top pt-2">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="_action" value="link_person">
          <input type="hidden" name="person_contact_id" id="lpTarget_<?= $id ?>" value="">
          <div class="position-relative mb-2">
            <label class="visually-hidden" for="lpSearch_<?= $id ?>">Szukaj osoby w CRM</label>
            <input type="text" class="form-control form-control-sm" id="lpSearch_<?= $id ?>"
                   placeholder="Szukaj osoby w kartotece CRM…" autocomplete="off">
            <div id="lpDrop_<?= $id ?>" class="list-group shadow-sm"
                 style="display:none;position:absolute;z-index:1050;width:100%;max-height:200px;overflow-y:auto"></div>
            <div class="cv-meta" id="lpPicked_<?= $id ?>"></div>
          </div>
          <input type="text" name="person_role" maxlength="120"
                 class="form-control form-control-sm mb-2" placeholder="Stanowisko / rola (opcjonalnie)">
          <button class="btn btn-sm btn-crm-outline w-100" type="submit" id="lpSave_<?= $id ?>" disabled>
            <i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Powiąż jako osobę kontaktową
          </button>
        </form>
        <script>
        (function () {
          var inp = document.getElementById('lpSearch_<?= $id ?>');
          if (!inp || inp.dataset.bound) return;
          inp.dataset.bound = '1';
          var drop = document.getElementById('lpDrop_<?= $id ?>');
          var hid  = document.getElementById('lpTarget_<?= $id ?>');
          var pick = document.getElementById('lpPicked_<?= $id ?>');
          var save = document.getElementById('lpSave_<?= $id ?>');
          var t = null;
          function esc(x) { return String(x == null ? '' : x).replace(/[&<>"]/g, function (c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
          inp.addEventListener('input', function () {
            hid.value = ''; pick.textContent = ''; save.disabled = true;
            var q = this.value.trim();
            clearTimeout(t);
            if (q.length < 2) { drop.style.display = 'none'; return; }
            t = setTimeout(function () {
              fetch('<?= APP_URL ?>/crm/api/contacts_search.php?q=' + encodeURIComponent(q) + '&limit=8&exclude=<?= (int)$id ?>')
                .then(function (r) { return r.json(); })
                .then(function (rows) {
                  drop.innerHTML = (rows || []).map(function (c) {
                    return '<button type="button" class="list-group-item list-group-item-action py-1" ' +
                           'data-id="' + c.id + '" data-name="' + esc(c.name) + '">' + esc(c.name) +
                           (c.email ? ' <span class="text-muted small">' + esc(c.email) + '</span>' : '') + '</button>';
                  }).join('') || '<div class="list-group-item text-muted small">Brak wyników</div>';
                  drop.style.display = '';
                  drop.querySelectorAll('button').forEach(function (b) {
                    b.addEventListener('click', function () {
                      hid.value = this.dataset.id;
                      pick.textContent = 'Wybrano: ' + this.dataset.name;
                      inp.value = this.dataset.name;
                      drop.style.display = 'none';
                      save.disabled = false;
                    });
                  });
                })
                .catch(function () { drop.style.display = 'none'; });
            }, 220);
          });
          document.addEventListener('click', function (e) {
            if (!e.target.closest('#lpDrop_<?= $id ?>') && e.target !== inp) drop.style.display = 'none';
          });
        })();
        </script>
      </details>

      <details class="mt-1"<?= $persons ? '' : ' open' ?>>
        <summary style="cursor:pointer;font-size:.8rem;color:var(--crm-primary)">
          <i class="bi bi-person-plus me-1" aria-hidden="true"></i>Dodaj osobę spoza kartoteki
        </summary>
        <form method="post" class="mt-2 border-top pt-2" data-ajax-section="persons">
          <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
          <input type="hidden" name="_action" value="add_person">
          <label class="visually-hidden" for="cv_p_name_<?= $id ?>">Imię i nazwisko</label>
          <input type="text" name="person_name" id="cv_p_name_<?= $id ?>" required maxlength="160"
                 class="form-control form-control-sm mb-2" placeholder="Imię i nazwisko *">
          <label class="visually-hidden" for="cv_p_role_<?= $id ?>">Stanowisko / rola</label>
          <input type="text" name="person_role" id="cv_p_role_<?= $id ?>" maxlength="120"
                 class="form-control form-control-sm mb-2" placeholder="Stanowisko / rola">
          <label class="visually-hidden" for="cv_p_mail_<?= $id ?>">E-mail</label>
          <input type="email" name="person_email" id="cv_p_mail_<?= $id ?>" maxlength="190"
                 class="form-control form-control-sm mb-2" placeholder="E-mail">
          <label class="visually-hidden" for="cv_p_tel_<?= $id ?>">Telefon</label>
          <input type="text" name="person_phone" id="cv_p_tel_<?= $id ?>" maxlength="40"
                 class="form-control form-control-sm mb-2" placeholder="Telefon">
          <label class="visually-hidden" for="cv_p_note_<?= $id ?>">Notatka</label>
          <textarea name="person_note" id="cv_p_note_<?= $id ?>" rows="2"
                    class="form-control form-control-sm mb-2" placeholder="Notatka (opcjonalnie)"></textarea>
          <button class="btn btn-sm btn-crm-outline w-100" type="submit">
            <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Dodaj osobę
          </button>
        </form>
      </details>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/**
 * Umowy i zlecenia powiązane z kontaktem.
 *
 * Panel jest tylko do ODCZYTU — umowy prowadzi się w swoich modułach, a kartoteka
 * ma pokazywać, co z tym kontaktem już podpisano, żeby nie trzeba było przeszukiwać
 * rejestrów. Statusy wypisujemy dosłownie z rejestru, bez tłumaczenia na własny
 * słownik: inaczej kartoteka mówiłaby coś innego niż moduł umów.
 */
function _cv_contracts_html(array $contact, array $rows): string {
    // Rejestry mają widok per typ: /contracts/{typ}/view.php
    $href = fn(array $r) => APP_URL . '/contracts/' . rawurlencode($r['type']) . '/view.php?id=' . (int)$r['id'];

    ob_start(); ?>
    <div id="crm-section-contracts">
      <?php if (!$rows): ?>
      <p class="cv-meta mb-0">
        Brak powiązanych umów.
        <?php if (empty($contact['pesel']) && empty($contact['nip']) && empty($contact['person_id'])): ?>
        <br>Powiązanie ustala się przez PESEL (osoby) albo NIP (podmioty) — uzupełnij je w kartotece.
        <?php endif; ?>
      </p>
      <?php else: ?>
      <ul class="list-unstyled mb-0">
        <?php foreach ($rows as $r): ?>
        <li class="d-flex align-items-start gap-2 py-1" style="border-bottom:1px solid var(--crm-border)">
          <i class="bi bi-file-earmark-text cv-shead__icon mt-1" aria-hidden="true"></i>
          <div class="flex-grow-1 overflow-hidden">
            <div style="font-size:.83rem;font-weight:600">
              <a href="<?= h($href($r)) ?>" class="text-decoration-none">
                <?= h($r['number'] !== '' ? $r['number'] : '(bez numeru)') ?>
              </a>
            </div>
            <div class="crm-name-sub"><?= h($r['label']) ?><?= $r['party'] !== '' ? ' · ' . h($r['party']) : '' ?></div>
          </div>
          <div class="text-end flex-shrink-0">
            <?php if ($r['status'] !== ''): ?><span class="cv-chip"><?= h($r['status']) ?></span><?php endif; ?>
            <?php if (!empty($r['date'])): ?>
            <div class="cv-meta" style="font-size:.72rem"><?= h(date('d.m.Y', strtotime((string)$r['date']))) ?></div>
            <?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/**
 * Kategoria „świadczy usługi na rzecz FEER" + rodzaje usług z otwartego katalogu.
 *
 * Dopisywanie usług jest dostępne tylko dla kontaktów o statusie „Partner"
 * (crm_services_allowed()). Kontakt, który partnerem być przestał, nie traci
 * danych — widzi je w trybie tylko do odczytu i może je posprzątać.
 */
function _cv_services_html(array $contact, int $id, bool $can_w, bool $can_d): string {
    $services = $contact['services'] ?? [];
    $on       = !empty($contact['swiadczy_uslugi']);
    $used_ids = array_map('intval', array_column($services, 'service_type_id'));
    $catalog  = array_filter(crm_service_types(true), fn($t) => !in_array((int)$t['id'], $used_ids, true));

    $allowed   = crm_services_allowed($contact);
    $can_add   = $can_w && $allowed;      // dopisywanie / włączanie kategorii
    $statuses  = crm_statuses();
    $cur_label = (string)($statuses[$contact['status'] ?? '']['label'] ?? ($contact['status'] ?? '—'));
    ob_start(); ?>
    <div id="crm-section-services" aria-live="polite">
      <?php if (!$allowed): ?>
      <div class="alert alert-warning py-2 px-2 mb-2" style="font-size:.8rem" role="note">
        <i class="bi bi-info-circle-fill me-1" aria-hidden="true"></i>
        Usługi na rzecz <?= h(org_setting('org_short_name') ?: 'FEER') ?> są dostępne tylko przy statusie
        <strong><?= h(crm_services_status_label()) ?></strong>. Ten kontakt ma status
        <strong><?= h($cur_label) ?></strong><?= $services || $on ? ', więc poniższe dane są tylko do odczytu' : '' ?>.
        <?php if ($can_w): ?>
        <a href="<?= APP_URL ?>/crm/contact/<?= !empty(CRM_CONTACT_TYPES[$contact['type']]['org_like']) ? 'add_org' : 'add_person' ?>.php?id=<?= $id ?>">Zmień status</a>,
        aby móc je edytować<?= $services ? ', albo usuń wpisy poniżej' : '' ?>.
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($can_add || ($can_w && $on)): ?>
      <form method="post" class="mb-2" data-ajax-section="services">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="toggle_services">
        <input type="hidden" name="on"      value="<?= $on ? 0 : 1 ?>">
        <?php
          // Bez statusu partnera zostaje tylko wyłączenie kategorii — etykieta
          // musi to mówić wprost, bo przycisk „Świadczy…" sugerowałby edycję.
          if (!$allowed) { $btn_cls = 'btn-outline-secondary'; $btn_ico = 'bi-slash-circle'; $btn_txt = 'Wyłącz kategorię usług'; }
          elseif ($on)   { $btn_cls = 'btn-success';           $btn_ico = 'bi-check-circle-fill'; $btn_txt = 'Świadczy usługi na rzecz FEER'; }
          else           { $btn_cls = 'btn-crm-outline';       $btn_ico = 'bi-circle'; $btn_txt = 'Oznacz: świadczy usługi na rzecz FEER'; }
        ?>
        <button type="submit" class="btn btn-sm w-100 <?= $btn_cls ?>">
          <i class="bi <?= $btn_ico ?> me-1" aria-hidden="true"></i><?= h($btn_txt) ?>
        </button>
      </form>
      <?php elseif ($on): ?>
      <p class="mb-2"><span class="cv-chip"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Świadczy usługi na rzecz FEER</span></p>
      <?php endif; ?>

      <?php if ($services): ?>
      <ul class="list-unstyled mb-2">
        <?php foreach ($services as $sv): ?>
        <li class="d-flex align-items-start gap-2 py-1" style="border-bottom:1px solid var(--crm-border)">
          <i class="bi bi-tools cv-shead__icon mt-1" aria-hidden="true"></i>
          <div class="flex-grow-1 overflow-hidden">
            <div style="font-size:.83rem;font-weight:600"><?= h($sv['nazwa']) ?>
              <?php if (empty($sv['type_active'])): ?>
              <span class="cv-meta">(pozycja wycofana z katalogu)</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($sv['uwagi'])): ?>
            <div class="cv-meta" style="white-space:pre-line"><?= h($sv['uwagi']) ?></div>
            <?php endif; ?>
          </div>
          <?php if ($can_d): ?>
          <form method="post" class="d-inline" data-ajax-section="services">
            <input type="hidden" name="_csrf"    value="<?= csrf_token() ?>">
            <input type="hidden" name="_action"  value="remove_service">
            <input type="hidden" name="link_id"  value="<?= (int)$sv['id'] ?>">
            <button type="submit" class="border-0 p-0 bg-transparent text-danger" style="font-size:.85rem;cursor:pointer"
                    aria-label="Usuń rodzaj usługi <?= h($sv['nazwa']) ?>" title="Usuń">
              <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
          </form>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php else: ?>
      <p class="cv-meta mb-2">Nie wskazano rodzajów usług.</p>
      <?php endif; ?>

      <?php if ($can_add): ?>
      <form method="post" class="border-top pt-2" data-ajax-section="services">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="add_service">
        <label class="visually-hidden" for="cv_sv_type_<?= $id ?>">Rodzaj usługi z katalogu</label>
        <select name="service_type_id" id="cv_sv_type_<?= $id ?>" class="form-select form-select-sm mb-2">
          <option value="">— wybierz rodzaj usługi —</option>
          <?php foreach ($catalog as $t): ?>
          <option value="<?= (int)$t['id'] ?>"><?= h($t['nazwa']) ?></option>
          <?php endforeach; ?>
        </select>
        <label class="visually-hidden" for="cv_sv_new_<?= $id ?>">Nowy rodzaj usługi</label>
        <input type="text" name="service_new" id="cv_sv_new_<?= $id ?>" maxlength="120"
               class="form-control form-control-sm mb-1" placeholder="…lub wpisz nowy rodzaj">
        <div class="cv-meta mb-2">Katalog jest otwarty — wpisany rodzaj zostanie do niego dopisany.</div>
        <label class="visually-hidden" for="cv_sv_note_<?= $id ?>">Uwagi do usługi</label>
        <input type="text" name="service_note" id="cv_sv_note_<?= $id ?>" maxlength="255"
               class="form-control form-control-sm mb-2" placeholder="Uwagi (opcjonalnie)">
        <button class="btn btn-sm btn-crm-outline w-100" type="submit">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Dodaj rodzaj usługi
        </button>
      </form>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/**
 * Zgody na komunikację — stan per cel + rejestr zdarzeń.
 *
 * Pokazujemy WSZYSTKIE aktywne cele, także te bez zapisu: „brak zapisu" to
 * informacja operacyjna („nie wiemy, czy wolno"), a nie puste miejsce. Stan
 * bierze się z najnowszego zdarzenia — historia zostaje nietknięta.
 */
function _cv_consents_html(array $contact, int $id, bool $can_w): string {
    $purposes = crm_consent_purposes(true);
    $states   = crm_consent_states($id);
    $history  = crm_consent_history($id, null, 60);
    $persons  = $contact['persons'] ?? [];
    $opt_out  = !empty($contact['email_opt_out']);
    // Licznik i chip w nagłówku żyją POZA tą sekcją, a AJAX podmienia tylko ją.
    // Stan przekazujemy atrybutami, żeby po zapisie nie zostawały nieaktualne.
    $granted  = count(array_filter($states, fn($e) => (int)$e['granted'] === 1));

    ob_start(); ?>
    <div id="crm-section-consents" data-granted="<?= $granted ?>" data-optout="<?= $opt_out ? 1 : 0 ?>">

      <?php if ($opt_out): ?>
      <div class="alert alert-warning py-2 px-3 mb-3 d-flex align-items-start gap-2" style="font-size:.8rem">
        <i class="bi bi-slash-circle-fill flex-shrink-0 mt-1" aria-hidden="true"></i>
        <div class="flex-grow-1">
          <strong>Wypisany ze wszystkich wysyłek</strong>
          <?php if (!empty($contact['email_opt_out_at'])): ?>
            — <?= h(date('d.m.Y', strtotime((string)$contact['email_opt_out_at']))) ?>
          <?php endif; ?>
          <div class="cv-meta">Kampanie i automatyzacje pomijają ten kontakt niezależnie od zgód poniżej.</div>
        </div>
        <?php if ($can_w): ?>
        <form method="post" data-ajax-section="consents" class="flex-shrink-0"
              onsubmit="return confirm('Cofnąć globalne wypisanie? Nie tworzy to zgody — te zapisuje się osobno, per cel.')">
          <?= csrf_field() ?>
          <input type="hidden" name="_action" value="clear_opt_out">
          <button class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:.72rem">Cofnij wypisanie</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (!$purposes): ?>
      <p class="cv-meta mb-0">
        Katalog celów jest pusty.
        <a href="<?= APP_URL ?>/crm/settings/consents.php">Zdefiniuj cele zgód</a>, aby móc je tu zapisywać.
      </p>
      <?php else: ?>
      <ul class="list-unstyled mb-0">
        <?php foreach ($purposes as $p):
          $pid   = (int)$p['id'];
          $st    = $states[$pid] ?? null;
          [$lbl, $cls, $ico] = crm_consent_state_label($st, $p);
          $cons_exp = crm_consent_expires_at($st, $p);
          $form_id = 'cv_cons_form_' . $pid;
        ?>
        <li class="py-2" style="border-bottom:1px solid var(--crm-border)">
          <div class="d-flex align-items-start gap-2">
            <i class="bi <?= h($ico) ?> mt-1 text-<?= h($cls) ?>" aria-hidden="true"></i>
            <div class="flex-grow-1 overflow-hidden">
              <div style="font-size:.83rem;font-weight:600"><?= h($p['nazwa']) ?></div>
              <div class="crm-name-sub">
                <?= h($lbl) ?>
                <?php if ($st): ?>
                  · <?= h(date('d.m.Y', strtotime((string)$st['event_at']))) ?>
                  · <?= h(crm_consent_source_label($st['source'])) ?>
                  <?php if (!empty($st['source_detail'])): ?> · <?= h($st['source_detail']) ?><?php endif; ?>
                  <?php if ($cons_exp): ?>
                  · <span class="<?= strtotime($cons_exp) < time() ? 'text-danger fw-semibold' : '' ?>"
                          title="Ważność zgody: <?= (int)$p['valid_months'] ?> mies. od udzielenia">
                      <?= strtotime($cons_exp) < time() ? 'wygasła' : 'ważna do' ?>
                      <?= h(date('d.m.Y', strtotime($cons_exp))) ?>
                    </span>
                  <?php endif; ?>
                <?php endif; ?>
                <?php if (($p['channel'] ?? '') !== 'email'): ?>
                  · <?= h(CRM_CONSENT_CHANNELS[$p['channel']] ?? $p['channel']) ?>
                <?php endif; ?>
              </div>
            </div>
            <?php if ($can_w): ?>
            <div class="d-flex gap-1 flex-shrink-0">
              <?php if (!$st || (int)$st['granted'] === 0): ?>
              <button type="button" class="btn btn-sm btn-outline-success py-0 px-2" style="font-size:.72rem"
                      aria-expanded="false" aria-controls="<?= $form_id ?>"
                      onclick="cvConsentForm('<?= $form_id ?>', this)">Zapisz zgodę</button>
              <?php else: ?>
              <form method="post" data-ajax-section="consents"
                    onsubmit="return confirm('Zapisać wycofanie zgody: <?= h(addslashes($p['nazwa'])) ?>?')">
                <?= csrf_field() ?>
                <input type="hidden" name="_action" value="consent_withdraw">
                <input type="hidden" name="purpose_id" value="<?= $pid ?>">
                <button class="btn btn-sm btn-outline-danger py-0 px-2" style="font-size:.72rem">Wycofaj</button>
              </form>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>

          <?php if ($can_w): ?>
          <!-- Sposób pozyskania jest obowiązkowy: bez niego zapis zgody nic nie dowodzi. -->
          <form method="post" data-ajax-section="consents" id="<?= $form_id ?>"
                class="mt-2 ps-4" style="display:none">
            <?= csrf_field() ?>
            <input type="hidden" name="_action" value="consent_grant">
            <input type="hidden" name="purpose_id" value="<?= $pid ?>">
            <div class="row g-2">
              <div class="col-sm-4">
                <label class="cv-meta d-block mb-1" for="cv_cs_src_<?= $pid ?>">Sposób pozyskania *</label>
                <select name="source" id="cv_cs_src_<?= $pid ?>" class="form-select form-select-sm" required>
                  <option value="">— wybierz —</option>
                  <?php foreach (CRM_CONSENT_SOURCES as $sk => $sl): ?>
                  <option value="<?= h($sk) ?>"><?= h($sl) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-sm-3">
                <label class="cv-meta d-block mb-1" for="cv_cs_date_<?= $pid ?>">Data zgody</label>
                <input type="date" name="event_date" id="cv_cs_date_<?= $pid ?>"
                       class="form-control form-control-sm" value="<?= h(date('Y-m-d')) ?>"
                       max="<?= h(date('Y-m-d')) ?>">
              </div>
              <?php if ($persons): ?>
              <div class="col-sm-5">
                <label class="cv-meta d-block mb-1" for="cv_cs_pers_<?= $pid ?>">Kto udzielił</label>
                <select name="person_id" id="cv_cs_pers_<?= $pid ?>" class="form-select form-select-sm">
                  <option value="0">Podmiot / osoba główna</option>
                  <?php foreach ($persons as $pp): ?>
                  <option value="<?= (int)$pp['id'] ?>"><?= h($pp['imie_nazwisko']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>
              <div class="col-12">
                <label class="cv-meta d-block mb-1" for="cv_cs_note_<?= $pid ?>">Skąd dokładnie (np. nazwa formularza, numer umowy)</label>
                <input type="text" name="source_detail" id="cv_cs_note_<?= $pid ?>" maxlength="255"
                       class="form-control form-control-sm" placeholder="Opcjonalnie, ale bardzo pomaga przy weryfikacji">
              </div>
              <div class="col-12">
                <button class="btn btn-sm btn-crm-primary py-0 px-2" style="font-size:.72rem">Zapisz zgodę</button>
                <button type="button" class="btn btn-sm btn-link py-0 px-1" style="font-size:.72rem"
                        onclick="cvConsentForm('<?= $form_id ?>', null, true)">Anuluj</button>
              </div>
            </div>
          </form>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>

      <?php if ($history): ?>
      <details class="mt-3">
        <summary class="cv-meta" style="cursor:pointer">Rejestr zdarzeń (<?= count($history) ?>)</summary>
        <ul class="list-unstyled mb-0 mt-2">
          <?php foreach ($history as $ev): ?>
          <li class="d-flex gap-2 py-1" style="font-size:.78rem;border-bottom:1px solid var(--crm-border)">
            <span class="flex-shrink-0" style="width:5.5rem"><?= h(date('d.m.Y H:i', strtotime((string)$ev['event_at']))) ?></span>
            <span class="flex-shrink-0 fw-semibold text-<?= (int)$ev['granted'] === 1 ? 'success' : 'danger' ?>"
                  style="width:5rem"><?= (int)$ev['granted'] === 1 ? 'udzielona' : 'wycofana' ?></span>
            <span class="flex-grow-1 overflow-hidden">
              <?= h($ev['purpose_nazwa']) ?>
              <span class="cv-meta">
                · <?= h(crm_consent_source_label($ev['source'])) ?>
                <?php if (!empty($ev['source_detail'])): ?> · <?= h($ev['source_detail']) ?><?php endif; ?>
                <?php if (!empty($ev['user_name'])): ?> · wpisał: <?= h($ev['user_name']) ?><?php endif; ?>
              </span>
            </span>
          </li>
          <?php endforeach; ?>
        </ul>
      </details>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/**
 * Beneficjent działań — udział w działaniach prowadzonych w Dydaktyce 3.
 *
 * Panel jest widoczny tylko dla osób z dostępem do modułu (crm_beneficiary_can_view())
 * i pokazuje wyłącznie fakt udziału: grupy, godziny, liczniki. Dane wrażliwe
 * zostają w module, gdzie obowiązuje jego audyt dostępu.
 */
function _cv_beneficiaries_html(array $contact, int $id, bool $can_w): string {
    $data      = crm_contact_beneficiaries($contact);
    $linked    = $data['linked'];
    $suggested = $data['suggested'];
    $card      = fn(int $cid) => APP_URL . '/karty30/clients/view.php?id=' . $cid;

    $hours = function (array $b): string {
        if ($b['hours_total'] <= 0 && $b['hours_used'] <= 0) return '';
        $fmt = fn(float $v) => rtrim(rtrim(number_format($v, 1, ',', ' '), '0'), ',');
        return 'Godziny: ' . $fmt($b['hours_used']) . ' z ' . $fmt($b['hours_total']);
    };

    ob_start(); ?>
    <div id="crm-section-beneficiaries">

      <?php if (!$linked && !$suggested): ?>
      <p class="cv-meta mb-0">
        Ta osoba nie jest powiązana z kartoteką beneficjenta.
        <?php if (empty($contact['pesel'])): ?>
        <br>Powiązanie zakłada się automatycznie po numerze PESEL — uzupełnij go w kartotece,
        albo dopisz adres e-mail, żeby system zaproponował dopasowanie.
        <?php endif; ?>
      </p>
      <?php endif; ?>

      <?php if ($linked): ?>
      <ul class="list-unstyled mb-0">
        <?php foreach ($linked as $b): ?>
        <li class="d-flex align-items-start gap-2 py-2" style="border-bottom:1px solid var(--crm-border)">
          <i class="bi bi-mortarboard-fill cv-shead__icon mt-1" aria-hidden="true"></i>
          <div class="flex-grow-1 overflow-hidden">
            <div style="font-size:.83rem;font-weight:600">
              <a href="<?= h($card($b['id'])) ?>" class="text-decoration-none"><?= h($b['name']) ?></a>
            </div>
            <div class="crm-name-sub">
              <?= h(crm_beneficiary_status_label($b['status'])) ?>
              <?php if ($h = $hours($b)): ?> · <?= h($h) ?><?php endif; ?>
              <?php if ($b['consultations'] > 0): ?> · konsultacje: <?= (int)$b['consultations'] ?><?php endif; ?>
              <?php if (!empty($b['last_activity'])): ?>
                · ostatnio: <?= h(date('d.m.Y', strtotime((string)$b['last_activity']))) ?>
              <?php endif; ?>
              <?php if ($b['match'] === 'pesel'): ?> · dopasowano po numerze PESEL<?php endif; ?>
            </div>
            <?php if ($b['groups']): ?>
            <div class="mt-1 d-flex flex-wrap gap-1">
              <?php foreach ($b['groups'] as $g): ?>
              <span class="cv-chip" style="font-size:.7rem">
                <?= h($g['name'] !== '' ? $g['name'] : '(grupa usunięta)') ?><?php if ($g['code'] !== ''): ?> · <?= h($g['code']) ?><?php endif; ?>
                <?php if ($g['status'] !== 'active'): ?> · <?= h($g['status']) ?><?php endif; ?>
              </span>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php if ($can_w && $b['match'] === 'manual'): ?>
          <form method="post" data-ajax-section="beneficiaries" class="flex-shrink-0"
                onsubmit="return confirm('Odłączyć kartotekę beneficjenta od tego kontaktu?')">
            <?= csrf_field() ?>
            <input type="hidden" name="_action" value="beneficiary_unlink">
            <input type="hidden" name="client_id" value="<?= (int)$b['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:.72rem">Odłącz</button>
          </form>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>

      <?php if ($suggested): ?>
      <!-- Propozycje wymagają decyzji człowieka: sam e-mail albo samo nazwisko
           to nie tożsamość (rodzeństwo z adresu rodzica, imienniczki). -->
      <div class="mt-3">
        <div class="cv-meta mb-1">
          Możliwe dopasowania (<?= count($suggested) ?>) — wymagają potwierdzenia:
        </div>
        <ul class="list-unstyled mb-0">
          <?php foreach ($suggested as $b): ?>
          <li class="d-flex align-items-start gap-2 py-2" style="border-bottom:1px solid var(--crm-border)">
            <i class="bi bi-question-circle cv-shead__icon mt-1" aria-hidden="true"></i>
            <div class="flex-grow-1 overflow-hidden">
              <div style="font-size:.83rem;font-weight:600"><?= h($b['name']) ?></div>
              <div class="crm-name-sub">
                zgodne: <?= h($b['match']) ?>
                · <?= h(crm_beneficiary_status_label($b['status'])) ?>
                <?php if ($b['groups']): ?> · grup: <?= count($b['groups']) ?><?php endif; ?>
              </div>
            </div>
            <?php if ($can_w): ?>
            <div class="d-flex gap-1 flex-shrink-0">
              <form method="post" data-ajax-section="beneficiaries">
                <?= csrf_field() ?>
                <input type="hidden" name="_action" value="beneficiary_confirm">
                <input type="hidden" name="client_id" value="<?= (int)$b['id'] ?>">
                <button class="btn btn-sm btn-outline-success py-0 px-2" style="font-size:.72rem">To ta osoba</button>
              </form>
              <form method="post" data-ajax-section="beneficiaries">
                <?= csrf_field() ?>
                <input type="hidden" name="_action" value="beneficiary_reject">
                <input type="hidden" name="client_id" value="<?= (int)$b['id'] ?>">
                <button class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:.72rem">To nie ta</button>
              </form>
            </div>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

/**
 * Darowizny kontaktu — z podziałem na lata i przyciskiem potwierdzenia do PIT.
 *
 * Lutowe pytanie darczyńcy („poproszę potwierdzenie za zeszły rok") ma tu
 * odpowiedź w jednym kliknięciu, bez wchodzenia w rejestr i filtrowania.
 */
function _cv_donations_html(array $contact, int $id, bool $can_w): string {
    $rows = donations_for_contact($id);
    $m    = fn(float $v) => number_format($v, 2, ',', ' ');

    // Grupowanie po roku: sumy roczne są tym, o co pytają i darczyńcy, i księgowość.
    $by_year = [];
    foreach ($rows as $d) {
        $y = (int)substr((string)$d['donation_date'], 0, 4);
        $by_year[$y][] = $d;
    }
    krsort($by_year);

    $sum = $rows ? donor_summary_for_contact($id) : null;   // osobno — karta pokazuje wpłaty tej osoby
    $seg = $sum && $sum['segment'] ? (DONOR_SEGMENTS[$sum['segment']] ?? null) : null;

    ob_start(); ?>
    <div id="crm-section-donations">
      <?php if ($sum): ?>
      <dl class="row g-0 small mb-2 py-2 px-2 rounded" style="background:var(--crm-bg-soft, #F3F4F6)">
        <dt class="col-6 col-md-3 fw-normal text-body-secondary">Łącznie</dt>
        <dd class="col-6 col-md-3 mb-1 fw-semibold"><?= h($m($sum['total'])) ?> zł · <?= (int)$sum['count'] ?> wpł.</dd>
        <dt class="col-6 col-md-3 fw-normal text-body-secondary">Segment</dt>
        <dd class="col-6 col-md-3 mb-1"><?= $seg ? '<span title="' . h($seg['hint']) . '">' . h($seg['label']) . '</span>' : '—' ?><?= $sum['recurring'] ? ' · <i class="bi bi-arrow-repeat" aria-hidden="true"></i> cykliczny' : '' ?></dd>
        <dt class="col-6 col-md-3 fw-normal text-body-secondary">Pierwsza / ostatnia</dt>
        <dd class="col-6 col-md-3 mb-1"><?= h(date('d.m.Y', strtotime($sum['first']))) ?> / <?= h(date('d.m.Y', strtotime($sum['last']))) ?></dd>
        <dt class="col-6 col-md-3 fw-normal text-body-secondary">Największa / średnia</dt>
        <dd class="col-6 col-md-3 mb-1"><?= h($m($sum['largest'])) ?> / <?= h($m($sum['avg'])) ?> zł</dd>
        <dt class="col-6 col-md-3 fw-normal text-body-secondary">Podziękowanie</dt>
        <dd class="col-6 col-md-9 mb-0">
          <?php if ($sum['unthanked']): ?>
          <span class="text-danger-emphasis">brak za <?= (int)$sum['unthanked'] ?> wpł.</span>
          <?php if ($can_w): ?>
          <form method="post" action="<?= APP_URL ?>/crm/donations/donors.php" class="d-inline-flex gap-1 align-items-center ms-2">
            <?= csrf_field() ?>
            <input type="hidden" name="_op" value="thank">
            <input type="hidden" name="keys[]" value="<?= h($sum['key']) ?>">
            <input type="hidden" name="hh" value="0">
            <input type="hidden" name="back" value="/crm/contact/view.php?id=<?= $id ?>#crm-section-donations">
            <label for="cv_thank_how" class="visually-hidden">Sposób podziękowania</label>
            <select name="how" id="cv_thank_how" class="form-select form-select-sm py-0" style="width:auto;font-size:.75rem">
              <?php foreach (DONOR_THANK_METHODS as $k => $l): ?><option value="<?= h($k) ?>"><?= h($l) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:.72rem">Podziękowano</button>
          </form>
          <?php endif; ?>
          <?php else: ?><span class="text-success-emphasis"><i class="bi bi-check2" aria-hidden="true"></i> za wszystkie wpłaty</span><?php endif; ?>
        </dd>
      </dl>
      <?php endif; ?>
      <?php if (!$rows): ?>
      <p class="cv-meta mb-0">
        Brak zapisanych darowizn.
        <?php if ($can_w): ?>
        <a href="<?= APP_URL ?>/crm/donations/form.php?contact=<?= $id ?>">Dopisz darowiznę</a>.
        <?php endif; ?>
      </p>
      <?php else: ?>
      <?php foreach ($by_year as $year => $items):
        // Sumy ROZDZIELNE, bo potwierdzenie do PIT obejmuje wyłącznie darowizny
        // pieniężne. Jedna suma łączna sugerowałaby, że dokument potwierdza
        // także rzeczowe — a te mają własne oświadczenie o przyjęciu.
        $money    = array_filter($items, fn($d) => ($d['kind'] ?? '') === 'pieniezna');
        $sum_cash = array_sum(array_map(fn($d) => (float)$d['amount'], $money));
        $sum_kind = array_sum(array_map(fn($d) => (float)$d['amount'],
                        array_filter($items, fn($d) => ($d['kind'] ?? '') !== 'pieniezna')));
      ?>
      <div class="mb-2">
        <div class="d-flex align-items-center gap-2 py-1">
          <span style="font-size:.83rem;font-weight:600"><?= (int)$year ?></span>
          <span class="cv-meta">
            <?= count($items) ?> ×
            <?php if ($money): ?> · pieniężne <?= h($m($sum_cash)) ?> zł<?php endif; ?>
            <?php if ($sum_kind > 0): ?> · rzeczowe <?= h($m($sum_kind)) ?> zł<?php endif; ?>
          </span>
          <?php if ($money): ?>
          <a href="<?= APP_URL ?>/crm/donations/pdf.php?contact=<?= $id ?>&year=<?= (int)$year ?>"
             target="_blank" class="btn btn-sm btn-outline-primary py-0 px-2 ms-auto" style="font-size:.72rem"
             title="Potwierdzenie darowizn pieniężnych za <?= (int)$year ?> r. — dokument pomocniczy do PIT">
            <i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Potwierdzenie do PIT
          </a>
          <?php endif; ?>
        </div>
        <ul class="list-unstyled mb-0">
          <?php foreach ($items as $d): $rzecz = ($d['kind'] ?? '') === 'pieniezna' ? false : true; ?>
          <li class="d-flex align-items-start gap-2 py-1" style="border-bottom:1px solid var(--crm-border)">
            <i class="bi <?= $rzecz ? 'bi-box-seam' : 'bi-cash-coin' ?> cv-shead__icon mt-1" aria-hidden="true"></i>
            <div class="flex-grow-1 overflow-hidden">
              <div style="font-size:.82rem">
                <?= h($m((float)$d['amount'])) ?> <?= h((string)$d['currency']) ?>
                <span class="cv-meta">· <?= h(date('d.m.Y', strtotime((string)$d['donation_date']))) ?></span>
              </div>
              <div class="crm-name-sub">
                <?= h((string)($rzecz ? ($d['description'] ?: 'darowizna rzeczowa') : ($d['purpose'] ?: 'cele statutowe'))) ?>
                <?php if (!$rzecz): ?> · <?= h(donation_channel_label((string)$d['channel'])) ?><?php endif; ?>
              </div>
            </div>
            <?php if ($rzecz): ?>
            <a href="<?= APP_URL ?>/crm/donations/pdf.php?id=<?= (int)$d['id'] ?>" target="_blank"
               class="btn btn-sm btn-outline-secondary py-0 px-2 flex-shrink-0" style="font-size:.7rem"
               title="Oświadczenie o przyjęciu darowizny rzeczowej">Oświadczenie</a>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
      <?php if ($can_w): ?>
      <div class="mt-2">
        <a href="<?= APP_URL ?>/crm/donations/form.php?contact=<?= $id ?>" class="cv-meta">Dopisz darowiznę</a>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function _cv_groups_html(array $contact, int $id, bool $can_w): string {
    $all_groups = CrmManager::getGroups();
    $current_group_ids = array_column($contact['groups'], 'id');
    $available_groups = array_filter($all_groups, fn($g) => !in_array($g['id'], $current_group_ids));
    ob_start(); ?>
    <div id="crm-section-groups" aria-live="polite">
      <?php if ($contact['groups']): ?>
      <div class="d-flex flex-wrap gap-1 mb-2">
        <?php foreach ($contact['groups'] as $cg): ?>
        <span class="d-inline-flex align-items-center gap-1"
              style="background:<?= h($cg['color']) ?>22;border:1px solid <?= h($cg['color']) ?>55;
                     border-radius:999px;padding:.2rem .6rem;font-size:.78rem;color:<?= h($cg['color']) ?>">
          <i class="bi <?= h($cg['icon']) ?>" aria-hidden="true"></i>
          <a href="<?= APP_URL ?>/crm/group/view.php?id=<?= (int)$cg['id'] ?>"
             style="color:inherit;text-decoration:none;font-weight:600">
            <?= h($cg['name']) ?>
          </a>
          <?php if ($can_w): ?>
          <form method="post" class="d-inline" data-ajax-section="groups">
            <input type="hidden" name="_csrf"    value="<?= csrf_token() ?>">
            <input type="hidden" name="_action"  value="remove_from_group">
            <input type="hidden" name="group_id" value="<?= (int)$cg['id'] ?>">
            <button type="submit" class="border-0 p-0 bg-transparent text-danger"
                    style="font-size:.65rem;line-height:1;cursor:pointer"
                    aria-label="Usuń z grupy <?= h($cg['name']) ?>">&times;</button>
          </form>
          <?php endif; ?>
        </span>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <p class="text-muted small mb-2">Brak grup.</p>
      <?php endif; ?>
      <?php if ($can_w && $available_groups): ?>
      <form method="post" class="d-flex gap-2" data-ajax-section="groups">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="add_to_group">
        <label class="visually-hidden" for="cv_group_sel">Dodaj do grupy</label>
        <select name="group_id" id="cv_group_sel" class="form-select form-select-sm" required>
          <option value="">Dodaj do grupy…</option>
          <?php foreach ($available_groups as $ag): ?>
          <option value="<?= (int)$ag['id'] ?>"><?= h($ag['name']) ?> (<?= (int)$ag['member_count'] ?>)</option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-crm-outline flex-shrink-0" type="submit" aria-label="Dodaj">
          <i class="bi bi-plus" aria-hidden="true"></i>
        </button>
      </form>
      <?php elseif ($can_w && !$all_groups): ?>
      <a href="<?= APP_URL ?>/crm/groups.php" class="btn btn-sm btn-crm-outline w-100 mt-1">
        <i class="bi bi-plus me-1" aria-hidden="true"></i>Utwórz grupę
      </a>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function _cv_action_links_html(array $contact_actions, int $id, bool $can_w, array $available_actions, bool $has_any): string {
    $action_statuses_v = [
        'planowane'       => ['color' => '#64748b'],
        'w_przygotowaniu' => ['color' => '#0176D3'],
        'w_trakcie'       => ['color' => '#2E844A'],
        'zawieszone'      => ['color' => '#FE9339'],
        'zakończone'      => ['color' => '#032D60'],
        'anulowane'       => ['color' => '#E31010'],
    ];
    ob_start(); ?>
    <div id="crm-section-action-links" aria-live="polite">
      <?php if ($contact_actions): ?>
      <div class="d-flex flex-column gap-1 mb-2">
        <?php foreach ($contact_actions as $ca):
          $ast = $action_statuses_v[$ca['status']] ?? ['color' => '#939393'];
        ?>
        <div class="d-flex align-items-start gap-2 p-2 border rounded" style="font-size:.82rem;border-radius:.4rem!important">
          <i class="bi bi-calendar-event mt-1 flex-shrink-0" style="color:<?= h($ast['color']) ?>" aria-hidden="true"></i>
          <div class="flex-grow-1 overflow-hidden">
            <a href="<?= APP_URL ?>/strategy/actions/view.php?id=<?= (int)$ca['id'] ?>"
               class="fw-semibold text-dark text-decoration-none d-block"
               style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis"
               title="<?= h($ca['nazwa']) ?>"><?= h($ca['nazwa']) ?></a>
            <div class="text-muted" style="font-size:.72rem">
              <span style="color:<?= h($ast['color']) ?>;font-weight:600"><?= h($ca['status']) ?></span>
              <?php if ($ca['data_od']): ?> · <?= date('d.m.Y', strtotime($ca['data_od'])) ?><?php endif; ?>
              <?php if (($ca['rola'] ?? '') !== 'uczestnik'): ?> · <em><?= h($ca['rola']) ?></em><?php endif; ?>
            </div>
          </div>
          <?php if ($can_w): ?>
          <form method="post" class="flex-shrink-0" data-ajax-section="action-links">
            <input type="hidden" name="_csrf"     value="<?= csrf_token() ?>">
            <input type="hidden" name="_action"   value="unlink_from_action">
            <input type="hidden" name="action_id" value="<?= (int)$ca['id'] ?>">
            <button type="submit" class="border-0 p-0 bg-transparent text-danger"
                    style="font-size:.75rem;cursor:pointer"
                    aria-label="Usuń z działania <?= h($ca['nazwa']) ?>">&times;</button>
          </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <p class="text-muted small mb-2">Brak powiązanych działań.</p>
      <?php endif; ?>
      <?php if ($can_w && $available_actions): ?>
      <form method="post" data-ajax-section="action-links">
        <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="link_to_action">
        <label class="visually-hidden" for="cv_act_sel">Działanie</label>
        <select name="action_id" id="cv_act_sel" class="form-select form-select-sm mb-1" required>
          <option value="">Dodaj do działania…</option>
          <?php foreach ($available_actions as $av):
            $lbl = $av['data_od'] ? date('Y', strtotime($av['data_od'])) . ' · ' : '';
          ?>
          <option value="<?= (int)$av['id'] ?>"><?= h($lbl . $av['nazwa']) ?></option>
          <?php endforeach; ?>
        </select>
        <label class="visually-hidden" for="cv_act_role">Rola</label>
        <select name="rola" id="cv_act_role" class="form-select form-select-sm mb-1">
          <?php foreach (['uczestnik','wolontariusz','prelegent','koordynator','beneficjent','inny'] as $r): ?>
          <option value="<?= $r ?>"><?= ucfirst($r) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-crm-outline w-100" type="submit">
          <i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Dodaj do działania
        </button>
      </form>
      <?php elseif ($can_w && !$has_any): ?>
      <a href="<?= APP_URL ?>/strategy/actions/add.php" class="btn btn-sm btn-crm-outline w-100">
        <i class="bi bi-plus me-1" aria-hidden="true"></i>Utwórz działanie
      </a>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function _cv_activities_html(int $id, bool $can_w, bool $can_d): string {
    $activities  = _cv_load_activities($id);
    $cfg         = _cv_activity_cfg();
    $pending     = array_filter($activities, fn($a) => $a['status'] === 'planned');
    $done        = array_filter($activities, fn($a) => $a['status'] === 'done');
    $editors     = db_all("SELECT id, CASE WHEN first_name!='' AND last_name!='' THEN first_name||' '||last_name ELSE name END AS n FROM users WHERE role IN ('admin','editor','crm_user') AND is_active=1 ORDER BY n");
    ob_start(); ?>
    <div id="crm-section-activities" aria-live="polite">
      <div class="d-flex align-items-center justify-content-between mb-2">
        <span class="text-muted" style="font-size:.78rem"><?= count($pending) ?> oczekuje</span>
        <?php if ($can_w): ?>
        <button class="btn btn-sm py-0 px-2"
                style="background:#D97706;color:#fff;font-size:.72rem;border-radius:6px"
                onclick="ActivityUI.openNew()" type="button">
          <i class="bi bi-plus me-1" aria-hidden="true"></i>Dodaj
        </button>
        <?php endif; ?>
      </div>
      <?php if ($pending): ?>
      <div id="activity-list-pending">
        <?php foreach ($pending as $act):
          $atc = $cfg[$act['type']] ?? $cfg['other'];
          $an  = trim(($act['assigned_fn']??'').' '.($act['assigned_ln']??'')) ?: ($act['assigned_name']??'');
        ?>
        <div class="act-row" data-id="<?= (int)$act['id'] ?>">
          <div class="act-type-icon" style="background:<?= $atc['bg'] ?>;color:<?= $atc['color'] ?>">
            <i class="bi <?= $atc['icon'] ?>" aria-hidden="true"></i>
          </div>
          <div class="act-info">
            <div class="act-title"><?= h($act['title']) ?></div>
            <div class="act-meta">
              <?= $atc['label'] ?>
              <?php if ($act['scheduled_at']): ?> · <i class="bi bi-clock me-1" aria-hidden="true"></i><?= date('d.m.Y H:i', strtotime($act['scheduled_at'])) ?><?php endif; ?>
              <?php if ($an): ?> · <?= h($an) ?><?php endif; ?>
            </div>
            <?php if ($act['description']): ?>
            <div class="act-desc"><?= h($act['description']) ?></div>
            <?php endif; ?>
          </div>
          <?php if ($can_w): ?>
          <div class="act-actions">
            <button class="btn btn-xs btn-success py-0 px-2" style="font-size:.7rem"
                    onclick="ActivityUI.complete(<?= (int)$act['id'] ?>)"
                    aria-label="Oznacz jako wykonane">
              <i class="bi bi-check-lg" aria-hidden="true"></i>
            </button>
            <button class="btn btn-xs btn-outline-danger py-0 px-1" style="font-size:.7rem"
                    onclick="ActivityUI.del(<?= (int)$act['id'] ?>)"
                    aria-label="Usuń działanie">
              <i class="bi bi-trash" aria-hidden="true"></i>
            </button>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="text-muted text-center py-2" style="font-size:.8rem">
        <i class="bi bi-check-circle me-1 text-success" aria-hidden="true"></i>Brak zaplanowanych działań
      </div>
      <?php endif; ?>
      <?php if ($done): ?>
      <details class="mt-2">
        <summary style="font-size:.8rem;color:#5E6470;cursor:pointer;list-style:none;display:flex;align-items:center;gap:.4rem">
          <i class="bi bi-chevron-right" style="font-size:.65rem;transition:transform .2s" id="done-chevron" aria-hidden="true"></i>
          Wykonane (<?= count($done) ?>)
        </summary>
        <?php foreach ($done as $act):
          $atc = $cfg[$act['type']] ?? $cfg['other'];
        ?>
        <div class="act-row done mt-1">
          <div class="act-type-icon" style="background:#F3F4F6;color:#6B7280">
            <i class="bi <?= $atc['icon'] ?>" aria-hidden="true"></i>
          </div>
          <div class="act-info">
            <div class="act-title" style="text-decoration:line-through;color:#6B7280"><?= h($act['title']) ?></div>
            <?php if ($act['outcome']): ?><div class="act-desc"><?= h($act['outcome']) ?></div><?php endif; ?>
            <div class="act-meta"><?= $act['completed_at'] ? date('d.m.Y', strtotime($act['completed_at'])) : '' ?></div>
          </div>
          <?php if ($can_w): ?>
          <div class="act-actions">
            <button class="btn btn-xs btn-outline-secondary py-0 px-1" style="font-size:.7rem"
                    onclick="ActivityUI.reopen(<?= (int)$act['id'] ?>)"
                    aria-label="Wróć do zaplanowanych">
              <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </details>
      <?php endif; ?>
    </div>
    <?php
    // Przechowujemy editors do modalu aktywności (dostępny przez data-attr)
    $editors_json = htmlspecialchars(json_encode($editors), ENT_QUOTES);
    echo '<div id="cv-act-editors-data" data-editors="' . $editors_json . '" style="display:none"></div>';
    return ob_get_clean();
}

function _cv_comm_item_html(array $comm): string {
    $ch_info = CRM_CHANNELS[$comm['channel']] ?? ['label' => $comm['channel'], 'icon' => 'bi-chat'];
    $is_out  = in_array($comm['direction'] ?? '', ['out', 'outgoing'], true);
    ob_start(); ?>
        <div class="crm-comm-item cv-comm-open" role="button" tabindex="0"
             data-comm-id="<?= (int)$comm['id'] ?>"
             data-comm-title="<?= h(mb_strimwidth((string)($comm['subject'] ?: $ch_info['label']), 0, 80, '…')) ?>"
             style="cursor:pointer"
             aria-label="Podgląd wiadomości: <?= h((string)($comm['subject'] ?: $ch_info['label'])) ?>">
          <div class="crm-comm-icon <?= h($comm['channel']) ?>" aria-hidden="true">
            <i class="bi <?= h($ch_info['icon']) ?>"></i>
          </div>
          <div class="flex-grow-1">
            <div style="font-size:.82rem">
              <i class="bi bi-arrow-<?= $is_out ? 'up-right text-primary' : 'down-left text-success' ?> me-1"
                 title="<?= $is_out ? 'Wychodząca' : 'Przychodząca' ?>" aria-hidden="true"></i>
              <span class="fw-semibold"><?= h($ch_info['label']) ?></span>
              <span class="visually-hidden"><?= $is_out ? 'wychodząca' : 'przychodząca' ?></span>
              <?php if ($comm['subject']): ?>
              — <span class="text-muted"><?= h($comm['subject']) ?></span>
              <?php endif; ?>
            </div>
            <div class="text-muted" style="font-size:.78rem;margin-top:2px">
              <?php /* strip_tags samo nie wystarczy: „<p>a</p><p>b</p>" sklejało się
                       w „ab", a encje zostawały jako &amp;. crm_mail_body_snippet()
                       zamienia znaczniki na odstępy i dekoduje encje. */ ?>
              <?= h(crm_mail_body_snippet($comm, 120)) ?>
            </div>
            <div class="crm-note-meta">
              <i class="bi bi-person me-1" aria-hidden="true"></i><?= h($comm['sender_name'] ?? '—') ?>
              · <?= date_pl($comm['sent_at']) ?>
              <?php if (!empty($comm['mailbox_name'])): ?>
              · <span class="font-monospace" style="font-size:.7rem"><?= h((string)$comm['mailbox_name']) ?></span>
              <?php endif; ?>
              <span class="badge ms-1" style="font-size:.65rem;background:<?= in_array($comm['status'], ['wysłana','zsynchronizowana','odebrana'], true)?'#EFF7ED;color:#2E844A':'#fef2f2;color:#dc2626' ?>">
                <?= h($comm['status']) ?>
              </span>
            </div>
          </div>
        </div>
    <?php return ob_get_clean();
}

/** Na karcie 5 ostatnich wiadomości; reszta w okienku „Cała historia komunikacji”. */
const CV_COMM_SHORT = 5;

function _cv_communications_html(array $contact, int $id): string {
    $all   = $contact['communications'] ?: [];
    $short = array_slice($all, 0, CV_COMM_SHORT);
    $rest  = count($all) - count($short);
    ob_start(); ?>
    <div id="crm-section-comms">
      <?php if ($all): ?>
        <?php foreach ($short as $comm) echo _cv_comm_item_html($comm); ?>
        <?php if ($rest > 0): ?>
        <button type="button" class="btn btn-sm btn-link px-0 mt-1" data-cv-comm-all aria-haspopup="dialog">
          Pokaż wszystkie (<?= count($all) ?>)<?= count($all) >= 50 ? ' — ostatnie 50' : '' ?>
        </button>
        <template id="cvCommAllTpl"><?php foreach ($all as $comm) echo _cv_comm_item_html($comm); ?></template>
        <?php endif; ?>
      <?php else: ?>
      <p class="text-muted small mb-0">Brak historii komunikacji.</p>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

// ── POST handler ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $crm_can_write) {
    csrf_check();
    $action  = $_POST['_action'] ?? '';
    $user_id = (int)(current_user()['id'] ?? 0);
    $xhr     = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
               && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    $affected_section = null;

    // Wyłączenie kartoteki z retencji — dla przypadków, o których system nie wie
    if ($action === 'ret_hold') {
        require_once dirname(dirname(__DIR__)) . '/includes/crm_retention.php';
        crm_retention_set_hold($id, !empty($_POST['on']));
        flash_set('success', !empty($_POST['on'])
            ? 'Kartoteka wyłączona z retencji — reguły jej nie ruszą.'
            : 'Wyłączenie z retencji cofnięte.');
        header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id . '#cv-tab-data'); exit;
    }

    // ── Powiązania między kartotekami ────────────────────────────────────────
    if ($action === 'rel_add' || $action === 'rel_del') {
        require_once dirname(dirname(__DIR__)) . '/includes/crm_relations.php';
        if ($action === 'rel_add') {
            $r = crm_relation_add($id, (int)($_POST['rel_other'] ?? 0),
                                  (string)($_POST['rel_type'] ?? 'powiazany'),
                                  (string)($_POST['rel_notes'] ?? ''));
            flash_set($r['ok'] ? 'success' : 'error',
                $r['ok'] ? 'Powiązanie dodane.' : $r['error']);
        } else {
            crm_relation_delete((int)($_POST['rel_id'] ?? 0));
            flash_set('success', 'Powiązanie usunięte.');
        }
        header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id . '#cv-tab-data'); exit;
    }

    // Usunięcie kartoteki. Przycisk w „Strefie zagrożenia" wysyłał _action=delete,
    // którego NIC nie obsługiwało — klikanie go nie robiło zupełnie nic.
    if (($action === 'delete_contact' || $action === 'delete') && $crm_can_delete) {
        $reason_key  = (string)($_POST['delete_reason'] ?? '');
        $reason_note = trim((string)($_POST['delete_note'] ?? ''));

        if (!isset(CRM_DELETE_REASONS[$reason_key])) {
            flash_set('error', 'Wybierz powód usunięcia kartoteki.');
            header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id); exit;
        }
        if ($reason_key === 'inny' && $reason_note === '') {
            flash_set('error', 'Przy powodzie „Inny” trzeba go opisać.');
            header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id); exit;
        }

        $label = CRM_DELETE_REASONS[$reason_key];
        $who   = crm_user_display(current_user());

        // Ślad zostaje w dwóch miejscach: notatka (widoczna) i historia zmian
        // (nieusuwalna z poziomu interfejsu).
        CrmManager::addNote($id, sprintf(
            'Kartoteka usunięta. Powód: %s.%s %s, %s.',
            $label, $reason_note !== '' ? ' ' . $reason_note : '', $who, date('Y-m-d H:i')
        ), $user_id ?: null);
        try {
            db_insert('crm_contact_audit', [
                'contact_id' => $id,
                'field'      => 'crm_active',
                'old_value'  => '1',
                'new_value'  => '0 — ' . $label . ($reason_note !== '' ? ' (' . $reason_note . ')' : ''),
                'user_id'    => $user_id ?: null,
                'user_name'  => $who,
            ]);
        } catch (\Throwable $e) {}

        // SPAM ZAWSZE blokuje nadawcę — to nie jest opcja do rozważenia. Bez wpisu
        // w filtrze auto-kartoteka założy ten sam rekord przy najbliższym
        // skanowaniu poczty i usuwanie staje się syzyfowe. Wyborem operatora
        // jest tylko ZAKRES: sam adres czy cała domena.
        $blocked = '';
        if ($reason_key === 'spam' && !empty($contact['email'])) {
            require_once dirname(dirname(__DIR__)) . '/includes/crm_contact_analyzer.php';
            $what = ($_POST['block_scope'] ?? 'email') === 'domain'
                ? '@' . crm_email_domain((string)$contact['email'])
                : (string)$contact['email'];
            $err  = crm_sender_block_add($what, 'SPAM — usunięto kartotekę #' . $id, $user_id ?: null);
            $blocked = $err
                ? ' UWAGA: nadawcy nie udało się zablokować (' . $err . ').'
                : ' Nadawca ' . $what . ' nie trafi już do CRM.';
        }

        CrmManager::deleteContact($id);
        flash_set('success', 'Kartoteka usunięta. Powód: ' . $label . '.' . $blocked);
        header('Location: ' . APP_URL . '/crm/index.php'); exit;
    }

    if ($action === 'add_note') {
        $body   = trim($_POST['note_body'] ?? '');
        $pinned = !empty($_POST['note_pinned']);
        if ($body !== '') { CrmManager::addNote($id, $body, $user_id, $pinned); }
        $affected_section = 'notes';
    }
    if ($action === 'delete_note' && $crm_can_delete) {
        CrmManager::deleteNote((int)($_POST['note_id'] ?? 0));
        $affected_section = 'notes';
    }
    if ($action === 'add_tag') {
        $tag = trim($_POST['tag'] ?? '');
        if ($tag !== '') CrmManager::addTag($id, $tag);
        $affected_section = 'tags';
    }
    if ($action === 'remove_tag') {
        CrmManager::removeTag($id, trim($_POST['tag'] ?? ''));
        $affected_section = 'tags';
    }
    if ($action === 'set_category' || $action === 'unset_category') {
        require_once dirname(__DIR__, 2) . '/includes/crmCategories.php';
        crm_contact_category_set($id, trim($_POST['category'] ?? ''), $action === 'set_category');
        $affected_section = 'tags';
    }
    if ($action === 'set_primary_category') {
        require_once dirname(__DIR__, 2) . '/includes/crmCategories.php';
        crm_contact_primary_set($id, trim($_POST['category'] ?? ''));
        $affected_section = 'tags';
    }
    if ($action === 'add_relation') {
        $target = (int)($_POST['relation_target'] ?? 0);
        $type   = trim($_POST['relation_type'] ?? 'powiązany');
        // Stary formularz „Powiązane konta” scalony z „Powiązanymi kartotekami” — zapis już tylko przez crm_relation_add
        require_once dirname(dirname(__DIR__)) . '/includes/crm_relations.php';
        if ($target > 0 && $target !== $id) crm_relation_add($id, $target, ['powiązany' => 'powiazany', 'przełożony' => 'przelozony', 'współpracuje' => 'wspolpraca'][$type] ?? $type);
        $affected_section = 'relations';
    }
    if ($action === 'remove_relation' && $crm_can_delete) {
        CrmManager::removeRelation((int)($_POST['relation_id'] ?? 0));
        $affected_section = 'relations';
    }
    if ($action === 'add_person') {
        CrmManager::addContactPerson($id, [
            'imie_nazwisko' => $_POST['person_name']  ?? '',
            'stanowisko'    => $_POST['person_role']  ?? '',
            'email'         => $_POST['person_email'] ?? '',
            'telefon'       => $_POST['person_phone'] ?? '',
            'notatka'       => $_POST['person_note']  ?? '',
        ], $user_id);
        $affected_section = 'persons';
    }
    // Ta sama osoba bywa i samodzielną kartoteką, i osobą kontaktową przy firmie.
    // Zamiast przepisywać dane ręcznie — jedno kliknięcie, z powiązaniem
    // linked_contact_id, żeby dało się wrócić do kartoteki źródłowej.
    if ($action === 'assign_as_person') {
        $target = (int)($_POST['target_contact_id'] ?? 0);
        if ($target <= 0 || $target === $id) {
            flash_set('warning', 'Wskaż kartotekę, przy której ma być ta osoba kontaktowa.');
        } elseif (!crm_can_access_contact($target)) {
            flash_set('danger', 'Brak dostępu do wskazanej kartoteki.');
        } else {
            $dup = null;
            try {
                $dup = crm_one("SELECT id FROM crm_contact_persons WHERE contact_id=? AND linked_contact_id=?",
                    [$target, $id]);
            } catch (\Throwable $e) {}

            if ($dup) {
                flash_set('info', 'Ta osoba jest już przypisana do wskazanej kartoteki.');
            } else {
                $pid = CrmManager::addContactPerson($target, [
                    'imie_nazwisko'     => (string)$contact['imie_nazwisko'],
                    'stanowisko'        => trim((string)($_POST['person_role'] ?? '')) ?: (string)($contact['stanowisko'] ?? ''),
                    'email'             => (string)($contact['email'] ?? ''),
                    'telefon'           => (string)($contact['telefon'] ?? ''),
                    'is_primary'        => !empty($_POST['as_primary']),
                    'linked_contact_id' => $id,
                ], $user_id);
                flash_set($pid ? 'success' : 'danger', $pid
                    ? 'Osoba dopisana jako kontaktowa przy wskazanej kartotece.'
                    : 'Nie udało się dopisać osoby kontaktowej.');
            }
        }
        header('Location: view.php?id=' . $id); exit;
    }

    // Odwrotność „Przypisz jako osobę kontaktową": tu jesteśmy przy PODMIOCIE
    // i wskazujemy osobę, która już ma kartotekę w CRM.
    if ($action === 'link_person') {
        $src = (int)($_POST['person_contact_id'] ?? 0);
        if ($src <= 0 || $src === $id) {
            flash_set('warning', 'Wskaż osobę z kartoteki CRM.');
        } elseif (!crm_can_access_contact($src)) {
            flash_set('danger', 'Brak dostępu do wskazanej kartoteki.');
        } else {
            $dup = null;
            try {
                $dup = crm_one("SELECT id FROM crm_contact_persons WHERE contact_id=? AND linked_contact_id=?",
                    [$id, $src]);
            } catch (\Throwable $e) {}

            if ($dup) {
                flash_set('info', 'Ta osoba jest już osobą kontaktową tego podmiotu.');
            } else {
                $src_c = CrmManager::getContact($src);
                $pid = $src_c ? CrmManager::addContactPerson($id, [
                    'imie_nazwisko'     => (string)$src_c['imie_nazwisko'],
                    'stanowisko'        => trim((string)($_POST['person_role'] ?? '')) ?: (string)($src_c['stanowisko'] ?? ''),
                    'email'             => (string)($src_c['email'] ?? ''),
                    'telefon'           => (string)($src_c['telefon'] ?? ''),
                    'linked_contact_id' => $src,
                ], $user_id) : 0;
                flash_set($pid ? 'success' : 'danger', $pid
                    ? 'Powiązano osobę z kartoteki jako osobę kontaktową.'
                    : 'Nie udało się powiązać osoby.');
            }
        }
        header('Location: view.php?id=' . $id . '#persons'); exit;
    }

    if ($action === 'delete_person' && $crm_can_delete) {
        $pid = (int)($_POST['person_id'] ?? 0);
        $p   = $pid ? CrmManager::getContactPerson($pid) : null;
        if ($p && (int)$p['contact_id'] === $id) CrmManager::deleteContactPerson($pid);
        $affected_section = 'persons';
    }
    if ($action === 'set_default_recipient') {
        // person_id = 0 czyści wskazanie (wraca osoba główna / adres podmiotu).
        $pid = (int)($_POST['person_id'] ?? 0);
        if ($pid === 0) {
            CrmManager::setDefaultRecipient($id, 0);
        } else {
            $p = CrmManager::getContactPerson($pid);
            if ($p && (int)$p['contact_id'] === $id) CrmManager::setDefaultRecipient($id, $pid);
        }
        $affected_section = 'persons';
    }
    if ($action === 'set_primary_person') {
        $pid = (int)($_POST['person_id'] ?? 0);
        $p   = $pid ? CrmManager::getContactPerson($pid) : null;
        if ($p && (int)$p['contact_id'] === $id) CrmManager::setPrimaryContactPerson($id, $pid);
        $affected_section = 'persons';
    }
    // Kontakt krytyczny operacyjnie — bank, dostawca łącza, hosting, prąd.
    // Osobna flaga obok statusu: status mówi, na jakim etapie jest relacja,
    // ta flaga mówi, co się stanie, gdy tego kontaktu zabraknie.
    if ($action === 'toggle_critical') {
        CrmManager::updateContact($id, [
            'is_critical'   => !empty($_POST['on']) ? 1 : 0,
            'critical_note' => !empty($_POST['on']) ? trim((string)($_POST['critical_note'] ?? '')) : null,
        ]);
        flash_set('success', !empty($_POST['on'])
            ? 'Kontakt oznaczony jako krytyczny operacyjnie.'
            : 'Zdjęto oznaczenie krytyczności.');
        header('Location: view.php?id=' . $id); exit;
    }

    if ($action === 'toggle_services') {
        // setProvidesServices() sam odrzuca włączenie dla nie-partnera;
        // wyłączenie przechodzi zawsze (porządki po zmianie statusu).
        CrmManager::setProvidesServices($id, !empty($_POST['on']));
        if (!empty($_POST['on']) && !crm_services_allowed($contact)) {
            flash_set('error', 'Usługi na rzecz organizacji można oznaczyć tylko przy statusie „'
                             . crm_services_status_label() . '".');
        }
        $affected_section = 'services';
    }
    if ($action === 'add_service' && !crm_services_allowed($contact)) {
        // Sprawdzamy PRZED find_or_create — inaczej próba dopisania usługi
        // nie-partnerowi zaśmiecałaby katalog nowym rodzajem bez efektu.
        flash_set('error', 'Usługi na rzecz organizacji można przypisać tylko przy statusie „'
                         . crm_services_status_label() . '".');
        $affected_section = 'services';
    }
    elseif ($action === 'add_service') {
        // Katalog otwarty: wpisany ręcznie rodzaj ma pierwszeństwo przed wyborem z listy.
        $new  = trim($_POST['service_new'] ?? '');
        $stid = $new !== ''
            ? crm_service_type_find_or_create($new, $user_id)
            : (int)($_POST['service_type_id'] ?? 0);
        if ($stid > 0) CrmManager::addContactService($id, $stid, $_POST['service_note'] ?? null, $user_id);
        $affected_section = 'services';
    }
    if ($action === 'remove_service' && $crm_can_delete) {
        CrmManager::removeContactService((int)($_POST['link_id'] ?? 0));
        $affected_section = 'services';
    }
    if ($action === 'consent_grant') {
        // Data z pola, ale godzina z „teraz" — sam dzień wystarcza do wykazania
        // zgody, a sztuczna 00:00 gubiłaby kolejność kilku zapisów tego samego dnia.
        $pid  = (int)($_POST['purpose_id'] ?? 0);
        $date = trim($_POST['event_date'] ?? '');
        $at   = ($date !== '' && $date <= date('Y-m-d'))
              ? $date . ' ' . date('H:i:s')
              : date('Y-m-d H:i:s');
        if ($pid > 0) {
            crm_consent_record($id, $pid, true, [
                'source'        => $_POST['source'] ?? 'import',
                'source_detail' => trim($_POST['source_detail'] ?? ''),
                'person_id'     => (int)($_POST['person_id'] ?? 0),
                'event_at'      => $at,
                'user_id'       => $user_id,
            ]);
        }
        $affected_section = 'consents';
    }
    if ($action === 'consent_withdraw') {
        $pid = (int)($_POST['purpose_id'] ?? 0);
        if ($pid > 0) {
            crm_consent_withdraw($id, $pid, [
                'source'        => 'osobiscie',
                'source_detail' => 'Wycofanie zapisane w kartotece',
                'user_id'       => $user_id,
            ]);
        }
        $affected_section = 'consents';
    }
    if ($action === 'assign_vnrb') {
        $av = pp_vnrb_assign_crm_one($id, (string)(current_user()['name'] ?? ''), $user_id);
        if (is_string($av)) flash_set('danger', $av);
        else {
            CrmManager::addNote($id, 'Nadano indywidualny numer rachunku do wpłat: ' . $av['fmt'] . ' (z puli banku).', $user_id);
            flash_set('success', 'Nadano numer rachunku: ' . $av['fmt']);
        }
        $contact = CrmManager::getContact($id);
    }
    if ($action === 'clear_opt_out') {
        // Cofnięcie globalnego wypisania NIE tworzy zgody — te są per cel.
        // Zostawiamy ślad w notatkach, bo to decyzja operatora o cudzej woli.
        crm_db()->prepare("UPDATE crm_contacts SET email_opt_out=0, email_opt_out_at=NULL WHERE id=?")->execute([$id]);
        CrmManager::addNote($id, 'Cofnięto globalne wypisanie z wysyłek mailowych.', $user_id);
        $contact = CrmManager::getContact($id);
        $affected_section = 'consents';
    }
    if (in_array($action, ['beneficiary_confirm', 'beneficiary_reject', 'beneficiary_unlink'], true)) {
        // Uprawnienie do CRM nie wystarcza — powiązanie dotyczy danych z modułu
        // Dydaktyka 3 i podlega jego zasadom dostępu.
        if (crm_beneficiary_can_view()) {
            $cli = (int)($_POST['client_id'] ?? 0);
            if ($action === 'beneficiary_unlink') {
                crm_beneficiary_unlink($id, $cli);
            } else {
                crm_beneficiary_decide($id, $cli,
                    $action === 'beneficiary_confirm' ? 'confirmed' : 'rejected', $user_id);
            }
        } else {
            flash_set('error', 'Brak uprawnień do kartotek beneficjentów.');
        }
        $affected_section = 'beneficiaries';
    }
    if ($action === 'add_to_group') {
        $gid = (int)($_POST['group_id'] ?? 0);
        if ($gid) CrmManager::addToGroup($gid, $id);
        $affected_section = 'groups';
    }
    if ($action === 'remove_from_group') {
        $gid = (int)($_POST['group_id'] ?? 0);
        if ($gid) CrmManager::removeFromGroup($gid, $id);
        $affected_section = 'groups';
    }
    if ($action === 'link_to_action') {
        $aid  = (int)($_POST['action_id'] ?? 0);
        $rola = trim($_POST['rola'] ?? 'uczestnik');
        if ($aid) CrmManager::linkToAction($id, $aid, $rola, null);
        $affected_section = 'action-links';
    }
    if ($action === 'unlink_from_action') {
        $aid = (int)($_POST['action_id'] ?? 0);
        if ($aid) CrmManager::unlinkFromAction($id, $aid);
        $affected_section = 'action-links';
    }
    if ($action === 'convert_type') {
        $current_type = $contact['type'];
        $target_type  = trim($_POST['target_type'] ?? '');
        if (!array_key_exists($target_type, CRM_CONTACT_TYPES) || $target_type === $current_type) {
            flash_set('danger', 'Nieprawidłowy typ docelowy.');
            header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id);
            exit;
        }
        $target_meta = CRM_CONTACT_TYPES[$target_type];
        $update = ['type' => $target_type];
        if ($target_meta['org_like']) {
            // org-like: usuń pola tylko dla osoby fizycznej
            $update['imie'] = null; $update['nazwisko'] = null;
            $update['pesel'] = null; $update['data_urodzenia'] = null;
        } else {
            // osoba: usuń pola org
            $update['nip'] = null; $update['krs'] = null; $update['regon'] = null;
            $update['osoba_kontaktowa'] = null; $update['forma_prawna'] = null;
        }
        CrmManager::updateContact($id, $update);
        $from_label = CRM_CONTACT_TYPES[$current_type]['label'] ?? $current_type;
        $to_label   = $target_meta['label'];
        CrmManager::addNote($id, 'Konwersja typu kontaktu: ' . $from_label . ' → ' . $to_label . '.', $user_id);
        flash_set('success', 'Typ kontaktu zmieniony na: ' . $to_label . '.');
        header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id);
        exit;
    }

    if ($xhr && $affected_section) {
        $contact = CrmManager::getContact($id);
        $all_contacts = db_all(
            "SELECT id, imie_nazwisko, organizacja FROM crm_contacts WHERE crm_active=1 AND id != ? ORDER BY imie_nazwisko",
            [$id]
        );
        $contact_actions    = CrmManager::getContactActions($id);
        $linked_action_ids  = array_column($contact_actions, 'id');
        $all_actions_raw    = db_all("SELECT id, nazwa, typ, status, data_od FROM actions ORDER BY data_od DESC, nazwa");
        $available_actions  = array_filter($all_actions_raw, fn($a) => !in_array($a['id'], $linked_action_ids));

        $html = match ($affected_section) {
            'notes'        => _cv_notes_html($contact, $id, $crm_can_write, $crm_can_delete),
            'tags'         => _cv_tags_html($contact, $id, $crm_can_write, $crm_can_delete),
            'relations'    => _cv_relations_html($contact, $id, $crm_can_write, $crm_can_delete, $all_contacts),
            'groups'       => _cv_groups_html($contact, $id, $crm_can_write),
            'persons'      => _cv_persons_html($contact, $id, $crm_can_write, $crm_can_delete),
            'services'     => _cv_services_html($contact, $id, $crm_can_write, $crm_can_delete),
            'consents'     => _cv_consents_html($contact, $id, $crm_can_write),
            'beneficiaries'=> _cv_beneficiaries_html($contact, $id, $crm_can_write),
            'donations'    => _cv_donations_html($contact, $id, $crm_can_write),
            'action-links' => _cv_action_links_html($contact_actions, $id, $crm_can_write, $available_actions, !empty($all_actions_raw)),
            'activities'   => _cv_activities_html($id, $crm_can_write, $crm_can_delete),
            default        => '',
        };
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'section' => $affected_section, 'html' => $html]);
        exit;
    }

    if (!$xhr) {
        flash_set('success', 'Zapisano.');
        header('Location: ' . APP_URL . '/crm/contact/view.php?id=' . $id);
        exit;
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => false, 'error' => 'Nieznana akcja']);
    exit;
}

// ── GET: fragment sekcji ──────────────────────────────────────────────────────
if (isset($_GET['_section'])) {
    $sec     = $_GET['_section'];
    // Pola zamknięte dla roli nie mogą wyciec przez fragment ładowany AJAX-em
    $contact = crm_mask_contact((array)CrmManager::getContact($id));
    if (!$contact) { header('Content-Type: application/json'); echo json_encode(['ok'=>false]); exit; }

    $all_contacts  = db_all("SELECT id, imie_nazwisko, organizacja FROM crm_contacts WHERE crm_active=1 AND id != ? ORDER BY imie_nazwisko", [$id]);
    $contact_actions    = CrmManager::getContactActions($id);
    $linked_action_ids  = array_column($contact_actions, 'id');
    $all_actions_raw    = db_all("SELECT id, nazwa, typ, status, data_od FROM actions ORDER BY data_od DESC, nazwa");
    $available_actions  = array_filter($all_actions_raw, fn($a) => !in_array($a['id'], $linked_action_ids));

    $html = match ($sec) {
        'notes'        => _cv_notes_html($contact, $id, $crm_can_write, $crm_can_delete),
        'tags'         => _cv_tags_html($contact, $id, $crm_can_write, $crm_can_delete),
        'relations'    => _cv_relations_html($contact, $id, $crm_can_write, $crm_can_delete, $all_contacts),
        'groups'       => _cv_groups_html($contact, $id, $crm_can_write),
        'persons'      => _cv_persons_html($contact, $id, $crm_can_write, $crm_can_delete),
        'services'     => _cv_services_html($contact, $id, $crm_can_write, $crm_can_delete),
        'consents'     => _cv_consents_html($contact, $id, $crm_can_write),
        'beneficiaries'=> _cv_beneficiaries_html($contact, $id, $crm_can_write),
        'donations'    => _cv_donations_html($contact, $id, $crm_can_write),
        'action-links' => _cv_action_links_html($contact_actions, $id, $crm_can_write, $available_actions, !empty($all_actions_raw)),
        'activities'   => _cv_activities_html($id, $crm_can_write, $crm_can_delete),
        'comms'        => _cv_communications_html($contact, $id),
        default        => '',
    };
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'html' => $html]);
    exit;
}

// ── Załaduj dane do pełnej strony ─────────────────────────────────────────────
$contact = crm_mask_contact((array)CrmManager::getContact($id));  // podgląd wg uprawnień per pole

// Kontakt techniczny (adres automatyczny — noreply/system) to rekord bez
// żadnych "ludzkich" opcji CRM: bez tagów, spraw, ofert, konwersji typu itd.
// Jedyne, co ma sens przy takim wpisie, to podgląd historii komunikacji.
$_is_tech = ($contact['type'] ?? '') === 'kontakt_techniczny';

$contact_actions   = CrmManager::getContactActions($id);
$linked_action_ids = array_column($contact_actions, 'id');
$all_actions_raw   = db_all("SELECT id, nazwa, typ, status, data_od FROM actions ORDER BY data_od DESC, nazwa");
$available_actions = array_filter($all_actions_raw, fn($a) => !in_array($a['id'], $linked_action_ids));

$all_contacts_for_relation = db_all(
    "SELECT id, imie_nazwisko, organizacja FROM crm_contacts
     WHERE crm_active=1 AND id != ? ORDER BY imie_nazwisko",
    [$id]
);

$volunteer_contracts    = CrmManager::getContactVolunteerContracts($contact['email'] ?? '');
$volunteer_recruitments = CrmManager::getContactRecruitments($contact['email'] ?? '');

// Dane osobowe z umów dostępne do zaciągnięcia na kartę (tylko osoby fizyczne)
$contract_import_data = (($contact['type'] ?? '') === 'osoba')
    ? CrmManager::getContractDataForContact($contact)
    : [];

// Pola dodatkowe filtrujemy przez crm_field_applies_key(): typ „kontrahent”
// i „partner” to podmioty, więc mają dostać pola organizacji.
$_custom_field_defs   = array_filter(
    CrmManager::getFieldDefs(crm_field_applies_key($contact['type'] ?? 'osoba')),
    'crm_field_visible'
);
$_custom_field_values = CrmManager::getFieldValues($id);
// Pola podsumowujące i wyliczane (includes/crm_computed_fields.php) — liczone przy każdym otwarciu karty
require_once dirname(__DIR__, 2) . '/includes/crm_computed_fields.php';
$_custom_computed = array_filter($_custom_field_defs, 'crm_field_is_computed')
    ? crm_computed_values($contact, CrmManager::getFieldDefs(), $_custom_field_values) : [];
foreach ($_custom_computed as $_cfid => $_cv) $_custom_field_values[$_cfid] = $_cv['text'];

// Widoczność pól systemowych dla bieżącego użytkownika
$_sfv = [
    'email'       => crm_sys_field_visible('email'),
    'telefon'     => crm_sys_field_visible('telefon'),
    'adres'       => crm_sys_field_visible('adres'),
    'nip'         => crm_sys_field_visible('nip'),
    'stanowisko'  => crm_sys_field_visible('stanowisko'),
    'organizacja' => crm_sys_field_visible('organizacja'),
    'notatka'     => crm_sys_field_visible('notatka'),
];

// Sprawy kontaktu: jako kontakt główny albo wpięty podmiot sprawy (crm_case_parties)
try {
    require_once dirname(dirname(__DIR__)) . '/includes/crm_case_parties.php';
    crm_case_parties_schema();
    $contact_cases = db_all(
        "SELECT * FROM crm_cases WHERE contact_id=? OR id IN (SELECT case_id FROM crm_case_parties WHERE contact_id=?) ORDER BY updated_at DESC LIMIT 10",
        [(int)$id, (int)$id]
    );
} catch (\Throwable $e) {
    $contact_cases = db_all("SELECT * FROM crm_cases WHERE contact_id=? ORDER BY updated_at DESC LIMIT 10", [(int)$id]);
}

// ── Integracja Microsoft 365 (książka adresowa + korespondencja) ─────────────
crm_office_migrate();
$office_st  = crm_office_status();
$office_row = crm_one(
    "SELECT outlook_id, office_pushed_at, office_push_error, office_mail_pulled_at
     FROM crm_contacts WHERE id=?", [(int)$id]
) ?: [];

// ── Oferty kontaktu (moduł działalności odpłatnej) ───────────────────────────
crm_offers_migrate();
$contact_offers  = crm_offer_history((int)$id, 25);
$offers_summary  = crm_offer_contact_summary((int)$id);
$offers_can_write = crm_offer_can_write();

// Roundcube URL (ustawiane w CRM → Ustawienia)
$roundcube_url = crm_setting('roundcube_url');

include __DIR__ . '/../includes/header_crm.php';
require_once dirname(__DIR__, 2) . '/includes/dynRecord.php';
?>

<!-- Breadcrumb + przełącznik widoku -->
<div class="d-flex align-items-center justify-content-between mb-3">
  <nav aria-label="Ścieżka nawigacji">
    <ol class="breadcrumb mb-0" style="font-size:.82rem">
      <li class="breadcrumb-item">
        <a href="<?= APP_URL ?>/crm/index.php">
          <i class="bi bi-diagram-2-fill me-1" style="color:var(--crm-primary)" aria-hidden="true"></i>CRM
        </a>
      </li>
      <li class="breadcrumb-item active" aria-current="page"><?= h($contact['imie_nazwisko']) ?></li>
    </ol>
  </nav>
  <button type="button"
          id="crm-fullscreen-btn"
          class="btn btn-outline-secondary btn-sm"
          onclick="crmToggleFullscreen()"
          title="Przełącz widok pełnoekranowy (bez menu bocznego)"
          aria-label="Przełącz widok pełnoekranowy">
    <i class="bi bi-layout-sidebar-reverse" id="crm-fs-icon"></i>
  </button>
</div>

<script>
(function () {
  const LS_KEY = 'crm_contact_fullscreen';
  const body   = document.body;
  const icon   = document.getElementById('crm-fs-icon');

  function apply(full) {
    body.classList.toggle('crm-fullscreen', full);
    if (icon) icon.className = full ? 'bi bi-layout-sidebar' : 'bi bi-layout-sidebar-reverse';
  }

  // Przywróć stan z localStorage
  apply(localStorage.getItem(LS_KEY) === '1');

  window.crmToggleFullscreen = function () {
    const next = !body.classList.contains('crm-fullscreen');
    localStorage.setItem(LS_KEY, next ? '1' : '0');
    apply(next);
  };
})();
</script>

<?php
  // Fakty o kliencie w jednym pasku — żeby nie trzeba było ich szukać po zakładkach
  $_open_cases = count(array_filter($contact_cases, static fn($c) => !crm_case_is_closed($c['status'] ?? '')));
  $_last_comm  = null;
  try {
      $_last_comm = db_one("SELECT sent_at, direction FROM crm_communications WHERE contact_id=? ORDER BY sent_at DESC LIMIT 1", [(int)$id]);
  } catch (\Throwable $e) {}
  ?>
  <?php
  /* Pasek faktów pokazuje TYLKO to, co niesie informację. „0 ofert w toku"
     i „0 zł wygranych ofert" zajmowały dwa z pięciu miejsc przy kartotece,
     która ofert nigdy nie miała — a zero w tym miejscu nie mówi nic poza tym,
     że sekcja istnieje. Zera odpadają; ostatni kontakt zostaje zawsze, bo jego
     brak („—") jest sam w sobie odpowiedzią na pytanie „czy z tym kimś
     rozmawialiśmy". */
  $_facts = [];
  if ($_open_cases > 0) {
      $_facts[] = [(string)(int)$_open_cases, 'sprawy otwarte', ''];
  }
  if ((int)($offers_summary['open'] ?? 0) > 0) {
      $_facts[] = [(string)(int)$offers_summary['open'], 'oferty w toku', ''];
  }
  if ((float)($offers_summary['won_value'] ?? 0) > 0) {
      $_facts[] = [
          number_format((float)$offers_summary['won_value'], 0, ',', ' ') . ' zł',
          'wygrane oferty', '',
      ];
  }
  $_facts[] = [
      $_last_comm ? date_pl($_last_comm['sent_at']) : '—',
      'ostatni kontakt' . ($_last_comm ? ($_last_comm['direction'] === 'in' ? ' (od klienta)' : ' (od nas)') : ''),
      '',
  ];
  if (count($contact['notes']) > 0) {
      $_facts[] = [(string)count($contact['notes']), 'notatki', ''];
  }
  ?>

<!-- Pasek poleceń (układ Dynamics 365 — assets/css/dynamics.css). Porządek (2026-12-04): na wierzchu edycja, wiadomości
     i zadanie; portal beneficjenta w jednym menu (podgląd, działanie w imieniu beneficjenta); rzadsze polecenia w „Więcej”. -->
<?php
  $_cb_w = $crm_can_write && !$_is_tech;
  $_ss_can = !$_is_tech && crm_can('contacts', 'write') && crm_sekrety_enabled();
  $_cb_imp = $crm_can_write && !$_is_tech && $contract_import_data;
  $_cb_asg = $_cb_w && empty(CRM_CONTACT_TYPES[$contact['type']]['org_like']);
  $_cb_lay = !$_is_tech && (is_admin() || crm_can('settings', 'write'));
  $_cb_rc  = $roundcube_url && $contact['email'];
  $_cb_crit = !empty($contact['is_critical']);
?>
<div class="dyn-cmdbar" role="toolbar" aria-label="Polecenia kontaktu">
  <a href="<?= APP_URL ?>/crm/index.php" class="dyn-cmd"><i class="bi bi-arrow-left" aria-hidden="true"></i><span>Kontakty</span></a>
  <span class="dyn-sep" aria-hidden="true"></span>
    <?php if ($_cb_w): ?>
    <a href="<?= APP_URL ?>/crm/contact/add.php?id=<?= $id ?>" class="btn btn-sm btn-crm-primary">
      <i class="bi bi-pencil-fill me-1" aria-hidden="true"></i>Edytuj dane
    </a>
    <?php endif; ?>
    <button type="button" class="btn btn-sm btn-crm-outline" onclick="openCommModal(<?= $id ?>,'email')">
      <i class="bi bi-envelope-fill me-1" aria-hidden="true"></i>Wyślij e-mail
    </button>
    <button type="button" class="btn btn-sm btn-crm-outline" onclick="openCommModal(<?= $id ?>,'sms')">
      <i class="bi bi-phone-fill me-1" aria-hidden="true"></i>Wyślij SMS
    </button>
    <?php if ($_ss_can): ?>
    <button type="button" class="btn btn-sm btn-crm-outline" data-bs-toggle="modal" data-bs-target="#secretSendModal"
            title="Wyślij hasło albo dane dostępowe jednorazowym linkiem Sekrety FEER">
      <i class="bi bi-key-fill me-1" aria-hidden="true"></i>Wyślij sekret
    </button>
    <?php endif; ?>
    <?php if ($crm_can_write): ?>
    <button type="button" class="btn btn-sm btn-crm-outline" data-bs-toggle="modal" data-bs-target="#crmTaskModal"
            title="Zadanie CRM przy tej kartotece: dla siebie albo zlecone komuś z zespołu">
      <i class="bi bi-check2-square me-1" aria-hidden="true"></i>Dodaj zadanie
    </button>
    <?php endif; ?>
    <?php if (!$_is_tech):
      require_once dirname(dirname(__DIR__)) . '/includes/crm_portal.php';
      $_pu_mail = trim((string)($contact['email'] ?? '')); $_pu_ok = filter_var($_pu_mail, FILTER_VALIDATE_EMAIL);
      $_pu_glob = crm_portal_enabled();
      $_pu_on = $_pu_glob && crm_portal_is_active($id); $_pu_auto = $_pu_on && crm_portal_is_auto($id); ?>
    <?php if ($_pu_on || $crm_can_write): ?>
    <div class="dropdown d-inline-block">
      <button type="button" class="btn btn-sm btn-crm-outline dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
        <i class="bi bi-person-badge me-1" aria-hidden="true"></i><?= $_pu_on ? 'Portal aktywny' : 'Portal beneficjenta' ?>
      </button>
      <div class="dropdown-menu p-2" style="min-width:19rem">
        <?php if (!$_pu_on && $crm_can_write): ?>
        <form method="post" action="<?= APP_URL ?>/crm/api/portal.php" onsubmit="return confirm(this.dataset.q)"
              data-q="<?= h($_pu_ok ? 'Aktywować portal beneficjenta i wysłać zaproszenie na ' . $_pu_mail . '?' : 'Aktywować portal beneficjenta? Kontakt nie ma adresu e-mail, więc zaproszenie nie pójdzie. Dopisz e-mail, żeby mógł się logować kodem.') ?>">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="op" value="activate"><input type="hidden" name="invite" value="1">
          <button class="dropdown-item"><i class="bi bi-person-check me-2" aria-hidden="true"></i>Aktywuj portal i wyślij zaproszenie</button>
        </form>
        <?php elseif ($crm_can_write): ?>
        <form method="post" action="<?= APP_URL ?>/crm/api/portal.php" onsubmit="return confirm(this.dataset.q)" data-q="<?= h('Wysłać zaproszenie do portalu na adres ' . $_pu_mail . '?') ?>">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="op" value="invite">
          <button class="dropdown-item"<?= $_pu_ok ? '' : ' disabled' ?>><i class="bi bi-envelope-paper me-2" aria-hidden="true"></i>Wyślij zaproszenie jeszcze raz</button>
        </form>
        <?php endif; ?>
        <?php if ($_pu_glob): ?>
        <form method="post" action="<?= APP_URL ?>/crm/api/portal.php" target="_blank">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="op" value="preview">
          <button class="dropdown-item"><i class="bi bi-eye me-2" aria-hidden="true"></i>Podgląd oczami beneficjenta <span class="visually-hidden">(otwiera się w nowej karcie)</span></button>
        </form>
        <?php if ($crm_can_write): ?>
        <div class="dropdown-divider"></div>
        <form method="post" action="<?= APP_URL ?>/crm/api/portal.php" target="_blank" class="px-2 pb-1">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="op" value="act">
          <p class="fw-semibold small mb-1"><i class="bi bi-person-workspace me-1" aria-hidden="true"></i>Wykonaj akcje w imieniu beneficjenta</p>
          <p class="small mb-2" style="color:#4A4A4A">Wejdziesz do portalu jako ta osoba, ze zmianami włączonymi. Każda zmiana zapisze się z Twoim nazwiskiem.</p>
          <label class="form-label small mb-1" for="cbActReason">Powód</label>
          <input type="text" class="form-control form-control-sm mb-2" id="cbActReason" name="reason" required minlength="3" maxlength="200" placeholder="np. rozmowa telefoniczna, zmiana zgód"
                 autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore="true" data-protonpass-ignore="true" data-form-type="other">
          <button class="btn btn-sm btn-crm-primary w-100">Wejdź w imieniu beneficjenta <span class="visually-hidden">(otwiera się w nowej karcie)</span></button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($_pu_auto): ?>
        <div class="dropdown-divider"></div>
        <p class="small px-2 mb-0" style="color:#4A4A4A">Portal jest włączony obowiązkowo dla grupy tej osoby (CRM → Ustawienia → Portal beneficjenta).</p>
        <?php elseif ($_pu_on && $crm_can_write): ?>
        <div class="dropdown-divider"></div>
        <form method="post" action="<?= APP_URL ?>/crm/api/portal.php" onsubmit="return confirm('Wyłączyć portal dla tej osoby? Nie zaloguje się do niego, dane zostaną.')">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="op" value="deactivate">
          <button class="dropdown-item text-danger"><i class="bi bi-slash-circle me-2" aria-hidden="true"></i>Wyłącz portal</button>
        </form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; endif; ?>
    <?php if ($_cb_crit && $_cb_w): ?>
    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#criticalModal"
            title="Kontakt krytyczny operacyjnie: zmień albo zdejmij oznaczenie">
      <i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>Krytyczny operacyjnie
    </button>
    <?php endif; ?>
    <?php if ($_cb_w || $_cb_imp || $_cb_lay || $_cb_rc): ?>
    <div class="dropdown d-inline-block">
      <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="bi bi-three-dots me-1" aria-hidden="true"></i>Więcej
      </button>
      <ul class="dropdown-menu dropdown-menu-end">
        <?php if ($_cb_w || $_cb_imp): ?>
        <li><h2 class="dropdown-header">Dane kontaktu</h2></li>
        <?php if ($_cb_imp): ?>
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#importContractModal"><i class="bi bi-file-earmark-arrow-down me-2" aria-hidden="true"></i>Zaciągnij dane z umowy</button></li>
        <?php endif; ?>
        <?php if ($_cb_asg): ?>
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#assignPersonModal"><i class="bi bi-person-plus me-2" aria-hidden="true"></i>Przypisz jako osobę kontaktową</button></li>
        <?php endif; ?>
        <?php if ($_cb_w): ?>
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#convertTypeModal"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Konwertuj typ (osoba ↔ organizacja)</button></li>
        <?php if (!$_cb_crit): ?>
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#criticalModal"><i class="bi bi-exclamation-octagon me-2" aria-hidden="true"></i>Oznacz jako krytyczny operacyjnie</button></li>
        <?php endif; ?>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($_cb_rc): ?>
        <li><h2 class="dropdown-header">Poczta</h2></li>
        <li><a class="dropdown-item" href="<?= APP_URL ?>/crm/webmail.php?compose_to=<?= urlencode($contact['email']) ?>"><i class="bi bi-envelope-at me-2" aria-hidden="true"></i>Napisz przez Roundcube</a></li>
        <?php endif; ?>
        <?php if ($_cb_lay): ?>
        <li><h2 class="dropdown-header">Karta</h2></li>
        <li><button type="button" class="dropdown-item" id="cvLayoutBtn" aria-expanded="false"><i class="bi bi-layout-text-window-reverse me-2" aria-hidden="true"></i>Układ karty (dla wszystkich)</button></li>
        <?php endif; ?>
      </ul>
    </div>
    <?php endif; ?>
  </div>


<!-- ══ NAGŁÓWEK REKORDU ═══════════════════════════════════════════════════════ -->
<div class="cv-panel" style="overflow:hidden">
  <div class="crm-contact-header">
    <div class="crm-contact-avatar-lg" aria-hidden="true">
      <?= h($contact['avatar_initials'] ?: CrmManager::makeInitials($contact['imie_nazwisko'])) ?>
    </div>
    <div class="flex-grow-1 min-w-0">
      <?php $_ct_meta = CRM_CONTACT_TYPES[$contact['type']] ?? CRM_CONTACT_TYPES['osoba']; ?>
      <?= dynEntity('Kontakt', (string)$_ct_meta['label']) ?>
      <h1 class="crm-contact-name"><?= h($contact['imie_nazwisko']) ?></h1>
      <?php /* rodzaj kontaktu jest w etykiecie nad nazwą (dynEntity) — tu tylko stanowisko i organizacja */
        $_sub = [];
        if ($_sfv['stanowisko'] && $contact['stanowisko']) $_sub[] = h($contact['stanowisko']);
        if ($_sfv['organizacja'] && $contact['organizacja'] && $contact['type'] !== 'organizacja') $_sub[] = '<i class="bi bi-building me-1" aria-hidden="true"></i>' . h($contact['organizacja']);
      ?>
      <?php if ($_sub): ?><div class="crm-contact-sub"><?= implode(' · ', $_sub) ?></div><?php endif; ?>
    </div>
    <?php
      $sc = crm_statuses()[$contact['status']] ?? ['label' => $contact['status'], 'color' => '#939393'];
      $_dyn_owner = !empty($contact['owner_id']) ? (string)(db_one("SELECT name FROM users WHERE id = ?", [(int)$contact['owner_id']])['name'] ?? '') : '';
      $_dyn_f = [['Status', (string)$sc['label'], (string)($sc['color'] ?? '')]];
      if ($_dyn_owner !== '') $_dyn_f[] = ['Opiekun', $_dyn_owner];
      foreach ($_facts as [$_fv, $_fl]) $_dyn_f[] = [mb_strtoupper(mb_substr($_fl, 0, 1)) . mb_substr($_fl, 1), (string)$_fv];
    ?>
    <div class="flex-shrink-0"><?= dynHFields($_dyn_f) ?></div>
  </div>

  <!-- Pasek danych kontaktowych -->
  <div class="cv-panel__body cv-quickbar" style="background:#F9FAFB;border-top:1px solid var(--crm-border)">
    <?php if ($_sfv['email'] && $contact['email']): ?>
    <?php /* Rodzaj adresu decyduje o zwrocie w wysyłce ({zwrot}) — pokazujemy go
             przy adresie, bo to cecha, którą warto móc poprawić okiem.
             Zob. includes/crm_email_kind.php. */ ?>
    <?php require_once dirname(dirname(__DIR__)) . '/includes/crm_email_kind.php';
          $_ek = crm_contact_email_kind($contact);
          $_ekm = CRM_EMAIL_KINDS[$_ek['kind']] ?? CRM_EMAIL_KINDS['unknown']; ?>
    <a href="mailto:<?= h($contact['email']) ?>" class="cv-chip">
      <i class="bi bi-envelope-fill" aria-hidden="true"></i><span><?= h($contact['email']) ?></span>
      <span class="cv-ekind" style="color:<?= h($_ekm['color']) ?>"
            title="Adres <?= h($_ekm['label']) ?><?= $_ek['why'] ? ' — ' . h($_ek['why']) : '' ?>">
        <i class="bi <?= h($_ekm['icon']) ?>" aria-hidden="true"></i><?= h($_ekm['label']) ?>
      </span>
    </a>
    <?php endif; ?>
    <?php if ($_sfv['telefon'] && $contact['telefon']): ?>
    <?php require_once dirname(dirname(__DIR__)) . '/includes/sms.php';
          $_mob = sms_is_mobile($contact['telefon']); ?>
    <a href="tel:<?= h($contact['telefon']) ?>" class="cv-chip">
      <i class="bi bi-telephone-fill" aria-hidden="true"></i><span><?= h($contact['telefon']) ?></span>
      <?php if ($_mob): ?>
      <span class="cv-ekind" style="color:#2E844A" title="Numer komórkowy — można wysłać SMS">
        <i class="bi bi-phone-vibrate" aria-hidden="true"></i>SMS
      </span>
      <?php endif; ?>
    </a>
    <?php
    // „Zadzwoń”: jeden przycisk z rozwijaną listą numerów VoIP, z których można dzwonić (telefonia: modules/spikon).
    // Dzwoni wybrany numer VoIP, po odebraniu łączy z kontaktem; połączenie ląduje w historii komunikacji.
    require_once dirname(dirname(__DIR__)) . '/modules/spikon/logic/SpikonService.php';
    $_voip = []; $_voipDef = 0;
    if (SpikonService::isEnabled() && SpikonService::normalizeNumber((string)$contact['telefon']) !== null) {
        $_voip    = SpikonService::accounts();
        $_voipDef = (int)SpikonService::accountFor((int)current_user()['id']);
    }
    if ($_voip):
        $_voipDefNum = '';
        foreach ($_voip as $_a) if ((int)$_a['id'] === $_voipDef) $_voipDefNum = SpikonService::accountNumber($_a);
    ?>
    <div class="btn-group" id="voip-call" data-contact="<?= (int)$contact['id'] ?>" data-default="<?= $_voipDef ?>">
      <button type="button" class="cv-chip border-0 rounded-end-0" id="voip-call-main"
              style="background:#EFF6FF;color:#1D4ED8;cursor:pointer"
              title="<?= $_voipDefNum !== '' ? 'Zadzwoń z numeru ' . h($_voipDefNum) : 'Wybierz numer, z którego zadzwonić' ?>">
        <i class="bi bi-telephone-outbound-fill" aria-hidden="true"></i><span>Zadzwoń</span>
      </button>
      <button type="button" class="cv-chip border-0 rounded-start-0 dropdown-toggle dropdown-toggle-split" id="voip-call-toggle"
              data-bs-toggle="dropdown" aria-expanded="false"
              style="background:#EFF6FF;color:#1D4ED8;cursor:pointer;border-left:1px solid #BFDBFE !important">
        <span class="visually-hidden">Wybierz numer, z którego zadzwonić</span>
      </button>
      <ul class="dropdown-menu" aria-label="Zadzwoń z numeru">
        <li><h6 class="dropdown-header">Zadzwoń z numeru</h6></li>
        <?php foreach ($_voip as $_a): $_n = SpikonService::accountNumber($_a); ?>
        <li>
          <button type="button" class="dropdown-item font-monospace" data-voip-account="<?= (int)$_a['id'] ?>" data-voip-number="<?= h($_n) ?>">
            <?= h($_n) ?><?php if ((int)$_a['id'] === $_voipDef): ?> <span class="small text-body-secondary font-sans-serif" style="font-family:inherit">(domyślny)</span><?php endif; ?>
          </button>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
    <span id="voip-call-status" class="small" role="status" aria-live="polite"></span>
    <script>
    (function () {
      var box = document.getElementById('voip-call'), out = document.getElementById('voip-call-status');
      var main = document.getElementById('voip-call-main'), toggle = document.getElementById('voip-call-toggle');
      function addToHistory(msg) {
        var wrap = document.getElementById('crm-section-comms');
        if (!wrap) return;
        var empty = wrap.querySelector('p.text-muted'); if (empty) empty.remove();
        var d = document.createElement('div'); d.className = 'crm-comm-item';
        d.innerHTML = '<div class="crm-comm-icon telefon" aria-hidden="true"><i class="bi bi-telephone-fill"></i></div>' +
          '<div class="flex-grow-1"><div style="font-size:.82rem"><i class="bi bi-arrow-up-right text-primary me-1" aria-hidden="true"></i>' +
          '<span class="fw-semibold">Telefon</span> — <span class="text-muted">Połączenie wychodzące</span></div>' +
          '<div class="text-muted" style="font-size:.78rem;margin-top:2px"></div><div class="crm-note-meta">Przed chwilą</div></div>';
        d.querySelector('.text-muted[style]').textContent = msg;
        wrap.insertBefore(d, wrap.firstChild);
      }
      function call(accountId) {
        var fd = new FormData();
        fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
        fd.append('contact_id', box.getAttribute('data-contact'));
        if (accountId) fd.append('account_id', accountId);
        main.disabled = toggle.disabled = true; out.className = 'small text-muted'; out.textContent = 'Łączenie…';
        fetch('<?= APP_URL ?>/modules/spikon/router.php?_route=%2Fzadzwon', {method: 'POST', body: fd, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
          .then(function (r) { return r.json().catch(function () { return {ok: false, error: 'Nieczytelna odpowiedź serwera.'}; }); })
          .then(function (j) {
            out.className = 'small ' + (j.ok ? 'text-success' : 'text-danger');
            out.textContent = j.ok ? j.message : (j.error || 'Nie udało się zestawić połączenia.');
            if (j.ok && j.history) addToHistory(j.history);
          })
          .catch(function () { out.className = 'small text-danger'; out.textContent = 'Brak połączenia z serwerem.'; })
          .then(function () { setTimeout(function () { main.disabled = toggle.disabled = false; }, 4000); });
      }
      main.addEventListener('click', function () {
        var def = parseInt(box.getAttribute('data-default'), 10);
        if (def) call(def); else bootstrap.Dropdown.getOrCreateInstance(toggle).show();   // brak numeru domyślnego — wybór z listy
      });
      box.addEventListener('click', function (ev) {
        var it = ev.target.closest('[data-voip-account]');
        if (it) call(parseInt(it.getAttribute('data-voip-account'), 10));
      });
    })();
    </script>
    <?php endif; ?>
    <?php endif; ?>
    <?php $addr_display = address_format($contact); if ($_sfv['adres'] && $addr_display): ?>
    <span class="cv-chip">
      <i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span><?= h($addr_display) ?></span>
    </span>
    <?php endif; ?>
    <?php if ($_sfv['nip'] && $contact['nip']): ?>
    <span class="cv-chip">
      <i class="bi bi-hash" aria-hidden="true"></i><span>NIP: <?= h($contact['nip']) ?></span>
    </span>
    <?php endif; ?>
    <?php if ($_vnrb = pp_vnrb_for_crm((int)$id)): ?>
    <span class="cv-chip" title="Indywidualny rachunek do wpłat od tego kontrahenta (nadany z puli banku)">
      <i class="bi bi-bank" aria-hidden="true"></i><span class="font-monospace user-select-all"><?= h($_vnrb) ?></span>
    </span>
    <?php elseif ($_vnrb_k = pp_vnrb_for_crm_participant((int)$id)): ?>
    <span class="cv-chip" title="Indywidualny rachunek do wpłat nadany temu kursantowi w Instytucji Szkoleniowej (TI)">
      <i class="bi bi-bank" aria-hidden="true"></i><span class="visually-hidden">Rachunek kursanta: </span><span class="font-monospace user-select-all"><?= h($_vnrb_k) ?></span>
      <span class="small text-body-secondary">kursant</span>
    </span>
    <?php elseif ($crm_can_write && mb_strtolower(trim((string)($contact['status'] ?? ''))) === 'klient'): ?>
    <form method="post" class="d-inline" onsubmit="return confirm('Wygenerować rachunek do wpłat — nadać temu klientowi kolejny wolny numer z puli banku?')">
      <?= csrf_field() ?>
      <input type="hidden" name="_action" value="assign_vnrb">
      <button class="cv-chip border-0" style="cursor:pointer" title="Generuje indywidualny numer rachunku do wpłat z puli banku (seria „inni”) — dostępne tylko dla statusu Klient">
        <i class="bi bi-bank" aria-hidden="true"></i><span>Generuj rachunek do wpłat</span>
      </button>
    </form>
    <?php endif; ?>
    <?php
      // Stan zgód trzymamy w pasku pod ręką: przy pisaniu do kogoś to pierwsza
      // rzecz, którą trzeba wiedzieć, a nie coś do wyszukiwania w zakładkach.
      $_qb_states = crm_consent_states($id);
      $_qb_yes    = count(array_filter($_qb_states, fn($e) => (int)$e['granted'] === 1));
    ?>
    <?php
      if (!empty($contact['email_opt_out'])) {
          $_qb_chip = ['bi-slash-circle-fill', 'Wypisany z wysyłek',
                       'Kontakt wypisał się z wysyłek mailowych',
                       'color:#B45309;border-color:#FCD34D;background:#FFFBEB'];
      } elseif ($_qb_yes > 0) {
          $_qb_chip = ['bi-shield-check', 'Zgody: ' . $_qb_yes,
                       'Zgody na komunikację — szczegóły w zakładce Dane', ''];
      } else {
          $_qb_chip = ['bi-shield-slash', 'Brak zgód',
                       'Brak zapisanych zgód na komunikację marketingową', ''];
      }
    ?>
    <a href="#cv-panel-consents" class="cv-chip" id="cv-consents-chip" onclick="cvGoConsents(event)"
       title="<?= h($_qb_chip[2]) ?>"<?= $_qb_chip[3] !== '' ? ' style="' . h($_qb_chip[3]) . '"' : '' ?>>
      <i class="bi <?= h($_qb_chip[0]) ?>" aria-hidden="true"></i><span><?= h($_qb_chip[1]) ?></span>
    </a>
    <?php if (!empty($contact['is_critical'])): ?>
    <span class="cv-chip" style="background:#FEF2F2;color:#B91C1C;border:1px solid #FECACA"
          title="<?= h($contact['critical_note'] ?: 'Kontakt krytyczny operacyjnie — bez niego staje część działalności') ?>">
      <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>krytyczny operacyjnie
    </span>
    <?php endif; ?>
    <span class="ms-auto cv-meta">
      Dodano: <?= date_pl($contact['created_at']) ?>
      <?php if (($contact['source'] ?? '') !== 'manual'): ?>· Źródło: <?= h($contact['source'] ?? '') ?><?php endif; ?>
    </span>
  </div>

</div>

<!-- ══ TREŚĆ: aside referencyjny + główna z zakładkami ════════════════════════ -->
<!-- Live region dla ogłoszeń AJAX -->
<div id="cv-live" role="status" aria-live="polite" aria-atomic="true" class="visually-hidden"></div>

<?php
// Konfiguracja statusów spraw (mini-lista w zakładce „Sprawy") — Słownik Centralny (crm_sprawy_statusy)
$case_status_cfg = crm_case_statuses();
?>

<?php /* Umowy dostają własną zakładkę — dotąd były schowane w „Dane i powiązania”,
         a przy kliencie to jedna z pierwszych rzeczy, o które ktoś pyta. */
  $_contracts = crm_contact_contracts($contact);
  require_once dirname(__DIR__, 2) . '/includes/crm_360.php';
  $c360 = ['participant' => false, 'timeline' => []];
  if (!$_is_tech) { try { $c360 = crm_360_for_contact($contact); } catch (\Throwable $e) { error_log('[crm_360] ' . $e->getMessage()); } }
  // Kursant (powiązany z kartoteką TI) → karta otwiera się na zakładce „Instytucja szkoleniowa”
  $_cv_is_kursant  = !$_is_tech && !empty($c360['clients']);
  $_cv_default_ti  = $_cv_is_kursant;
  // „Ewidencja IS”: karta uczestnika z Ewidencji TI — własne konta kursanta i konta dzieci / osób pod opieką (2026-12-04)
  require_once dirname(__DIR__, 2) . '/includes/crm_ewidencja.php';
  $_cv_ewid_accs = [];
  if (!$_is_tech) { try { $_cv_ewid_accs = crm_ewidencja_accounts($contact); } catch (\Throwable $e) { error_log('[crm_ewidencja] ' . $e->getMessage()); } }
  $_cv_ewid_prof = $_cv_ewid_accs ? crm_ewidencja_profile() : null;
  $_can_link  = !empty($contact['pesel']) || !empty($contact['nip']) || !empty($contact['person_id']);
  // Kursant: alerty i szybkie akcje nad zakładkami (includes/crm_kursant.php, 2026-12-05)
  $_cv_k_alerts = [];
  if ($_cv_is_kursant) { require_once dirname(__DIR__, 2) . '/includes/crm_kursant.php'; $_cv_k_alerts = crm_kursant_alerts($c360['clients']); }
?>
<?php if ($_cv_is_kursant): include __DIR__ . '/../includes/cv/kursant_bar.php'; endif; ?>
<div class="cv-single">

    <?php if ($_is_tech): ?>
    <ul class="nav cv-tabs cv-tabs--sticky mb-3" id="cvTabs" role="tablist">
      <li class="nav-item" role="presentation">
        <button class="nav-link active" id="cv-tab-activity-btn" data-bs-toggle="tab"
                data-bs-target="#cv-tab-activity" type="button" role="tab"
                aria-controls="cv-tab-activity" aria-selected="true">
          <i class="bi bi-chat-left-text" aria-hidden="true"></i>Historia komunikacji
        </button>
      </li>
    </ul>
    <?php else:
      $_tab = function (string $key, string $icon, string $label, bool $active = false, $count = null) {
          $c = ''; // bez liczb na zakładkach (2026-12-03)
          return '<li class="nav-item" role="presentation"><button class="nav-link' . ($active ? ' active' : '') . '" id="cv-tab-' . $key . '-btn" data-bs-toggle="tab"'
               . ' data-bs-target="#cv-tab-' . $key . '" type="button" role="tab" aria-controls="cv-tab-' . $key . '" aria-selected="' . ($active ? 'true' : 'false') . '">'
               . '<i class="bi ' . $icon . '" aria-hidden="true"></i>' . $label . $c . '</button></li>';
      };
      $_n_cases_offers = count($contact_cases) + count($contact_offers);
    ?>
    <?php /* Podział zakładek (2026-12): Przegląd · Instytucja szkoleniowa (kursant) · Aktywność (z notatkami
             i zadaniami) · Sprawy i oferty · Umowy · Osoby kontaktowe (firmy) · Zaangażowanie · Dane. */ ?>
    <ul class="nav cv-tabs cv-tabs--sticky mb-3" id="cvTabs" role="tablist">
      <?= $_tab('360', 'bi-bullseye', 'Przegląd') ?>
      <?php if ($_cv_is_kursant): ?><?= $_tab('ti', 'bi-mortarboard', 'Instytucja szkoleniowa', true, count($c360['clients']) > 1 ? count($c360['clients']) : null) ?><?php endif; ?>
      <?php if ($_cv_ewid_accs): ?><?= $_tab('ewidencja', 'bi-person-vcard', 'Ewidencja IS') ?><?php endif; ?>
      <?= $_tab('activity', 'bi-activity', 'Aktywność', !$_cv_default_ti, count($contact['notes']) ?: null) ?>
      <?= $_tab('cases', 'bi-briefcase', 'Sprawy i oferty', false, $_n_cases_offers) ?>
      <?= $_tab('docs', 'bi-folder2-open', 'Dokumenty') ?>
      <?php if ($_contracts || $_can_link): ?><?= $_tab('contracts', 'bi-file-earmark-text', 'Umowy', false, $_contracts ? count($_contracts) : null) ?><?php endif; ?>
      <?php if (!empty(CRM_CONTACT_TYPES[$contact['type']]['org_like'])): ?><?= $_tab('persons', 'bi-people-fill', 'Osoby kontaktowe', false, !empty($contact['persons']) ? count($contact['persons']) : null) ?><?php endif; ?>
      <?= $_tab('engage', 'bi-people', 'Zaangażowanie') ?>
      <?= $_tab('data', 'bi-card-list', 'Dane i powiązania') ?>
    </ul>
    <?php endif; ?>

    <div class="tab-content">

      <!-- ZAKŁADKA: Aktywność -->
      <div class="tab-pane fade<?= empty($_cv_default_ti) ? ' show active' : '' ?> cv-2col" id="cv-tab-activity" role="tabpanel"
           aria-labelledby="cv-tab-activity-btn" tabindex="0">

        <?php /* Zadania CRM przy kartotece — przypomnienia „oddzwonić", „wysłać
                 ofertę". To NIE są zadania modułu Zadań: nie mają obszaru ani
                 tablicy, mają osobę i termin. Zob. includes/crm_tasks.php.
                 Kontakt techniczny nie ma tu żadnych opcji poza historią komunikacji. */ ?>
        <?php if (!$_is_tech): ?>
        <?php require_once dirname(dirname(__DIR__)) . '/includes/crm_tasks.php';
              $cv_tasks = crm_tasks_for_contact($id); ?>
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-list-check cv-shead__icon" style="color:var(--crm-primary)" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Do zrobienia</h2>
            <div class="cv-shead__aside">
              <?php if ($cv_tasks): ?><span class="cv-count"><?= count($cv_tasks) ?></span><?php endif; ?>
              <?php if ($crm_can_write): ?>
              <button type="button" class="btn btn-sm btn-crm-outline"
                      data-bs-toggle="modal" data-bs-target="#crmTaskModal">
                <i class="bi bi-person-up me-1" aria-hidden="true"></i>Zleć zadanie
              </button>
              <?php endif; ?>
            </div>
          </div>

          <?php if (!$cv_tasks): ?>
          <p class="cv-meta mb-0">Brak zadań przy tej kartotece.</p>
          <?php else: ?>
          <div class="list-group list-group-flush">
            <?php foreach ($cv_tasks as $t):
              $done = ($t['status'] ?? '') === 'done';
              [$due_txt, $late] = crm_task_due_label($t['due_date'] ?? null); ?>
            <div class="list-group-item px-0 d-flex align-items-center gap-2">
              <?php if ($crm_can_write): ?>
              <form method="post" action="<?= APP_URL ?>/crm/tasks.php" class="d-inline">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="_op" value="<?= $done ? 'undone' : 'done' ?>">
                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                <input type="hidden" name="back" value="<?= h($_SERVER['REQUEST_URI'] ?? '') ?>">
                <button class="btn btn-link p-0 border-0" style="line-height:1"
                        title="<?= $done ? 'Cofnij odhaczenie' : 'Odhacz zadanie' ?>"
                        aria-label="<?= $done ? 'Cofnij odhaczenie' : 'Odhacz' ?>: <?= h($t['title']) ?>">
                  <i class="bi <?= $done ? 'bi-check-circle-fill text-success' : 'bi-circle text-muted' ?>" aria-hidden="true"></i>
                </button>
              </form>
              <?php else: ?>
              <i class="bi <?= $done ? 'bi-check-circle-fill text-success' : 'bi-circle text-muted' ?>" aria-hidden="true"></i>
              <?php endif; ?>

              <span style="font-size:.86rem<?= $done ? ';text-decoration:line-through;color:#9CA3AF' : '' ?>">
                <?= h($t['title']) ?>
              </span>
              <?php if (!empty($t['case_id'])): ?>
              <a class="cv-meta" href="<?= APP_URL ?>/crm/cases/view.php?id=<?= (int)$t['case_id'] ?>"
                 title="Zadanie przy sprawie"><i class="bi bi-briefcase" aria-hidden="true"></i></a>
              <?php endif; ?>

              <span class="cv-meta ms-auto d-flex gap-2">
                <?php if (!empty($t['owner_name'])): ?>
                <span title="Kto ma to zrobić"><i class="bi bi-person me-1" aria-hidden="true"></i><?= h($t['owner_name']) ?></span>
                <?php endif; ?>
                <?php if ($due_txt !== ''): ?>
                <span class="<?= $late ? 'text-danger fw-semibold' : '' ?>"><?= h($due_txt) ?></span>
                <?php endif; ?>
              </span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

          <?php /* Działania (telefon, spotkanie) i zadania to dla pracującego to samo:
                   rzeczy z terminem. Osobne sekcje znaczyły dwa miejsca do sprawdzenia
                   przy jednej kartotece — stąd jedna sekcja, dwa rodzaje wpisów.
                   Wspólną kolejkę wszystkich kartotek pokazuje crm/activities.php. */ ?>
          <div id="activities-section" class="mt-3 pt-3" style="border-top:1px solid var(--crm-border)">
            <div class="cv-meta mb-2">
              <i class="bi bi-lightning-charge-fill me-1" style="color:#B45309" aria-hidden="true"></i>
              Planowane działania
            </div>
            <?= _cv_activities_html($id, $crm_can_write, $crm_can_delete) ?>
          </div>
        </div></div>
        <?php endif; ?>

        <div class="cv-panel cv-col-right"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-chat-left-text cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Historia komunikacji</h2>
            <div class="cv-shead__aside">
              <button type="button" class="btn btn-sm btn-crm-outline" onclick="openCommModal(<?= $id ?>,'email')">
                <i class="bi bi-send me-1" aria-hidden="true"></i>Wyślij
              </button>
            </div>
          </div>
          <?= _cv_communications_html($contact, $id) ?>
        </div></div>

        <?php if (!$_is_tech): ?>
        <div class="cv-panel" id="cv-tab-notes"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-sticky cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Notatki</h2>
            <div class="cv-shead__aside"><span class="cv-count"><?= count($contact['notes']) ?></span></div>
          </div>
          <?= _cv_notes_html($contact, $id, $crm_can_write, $crm_can_delete) ?>
        </div></div>

        <?php if (module_enabled('tasks_enabled')): ?>
        <div class="cv-panel" id="cv-tab-tasks"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-kanban cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Zadania (moduł Zadań)</h2>
          </div>
          <?php require_once dirname(dirname(__DIR__)) . '/tasks/includes/linked_tasks_box.php';
                echo tasksLinksBox('crm_contact', (string)$id, (int)current_user()['id'], 'bs', APP_URL . '/crm/contact/view.php?id=' . (int)$id); ?>
        </div></div>
        <?php endif; ?>
        <?php endif; ?>

      </div>

      <?php if (!$_is_tech): ?>
      <!-- ZAKŁADKA: Notatki -->
      <!-- ZAKŁADKA: Osoby kontaktowe (tylko organizacje, firmy, partnerzy) -->
      <?php if (!empty(CRM_CONTACT_TYPES[$contact['type']]['org_like'])): ?>
      <div class="tab-pane fade" id="cv-tab-persons" role="tabpanel"
           aria-labelledby="cv-tab-persons-btn" tabindex="0">
        <div class="cv-panel" id="persons"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-people cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Osoby kontaktowe</h2>
            <div class="cv-shead__aside"><span class="cv-count"><?= count($contact['persons'] ?? []) ?></span></div>
          </div>
          <?= _cv_persons_html($contact, $id, $crm_can_write, $crm_can_delete) ?>
        </div></div>
      </div>
      <?php endif; ?>

      <!-- ZAKŁADKA: Umowy (odczyt; powiązanie przez person_id/PESEL albo NIP) -->
      <?php if ($_contracts || $_can_link): ?>
      <div class="tab-pane fade" id="cv-tab-contracts" role="tabpanel"
           aria-labelledby="cv-tab-contracts-btn" tabindex="0">
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-file-earmark-text cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Umowy i zlecenia</h2>
            <?php if ($_contracts): ?>
            <div class="cv-shead__aside"><span class="cv-count"><?= count($_contracts) ?></span></div>
            <?php endif; ?>
          </div>
          <?= _cv_contracts_html($contact, $_contracts) ?>
        </div></div>
      </div>
      <?php endif; ?>

      <?php $CV_MERGE_OFFERS = true; include dirname(__DIR__) . '/includes/cv/tab_cases.php'; ?>
      <?php include dirname(__DIR__) . '/includes/cv/tab_docs.php'; ?>
      <?php include dirname(__DIR__) . '/includes/cv/tab_data.php'; ?>

      <?php include dirname(__DIR__) . '/includes/cv/tab_engage.php'; ?>
      <?php include dirname(__DIR__) . '/includes/cv/tab_360.php'; ?>
      <?php if ($_cv_is_kursant) include dirname(__DIR__) . '/includes/cv/tab_ti.php'; ?>
      <?php if ($_cv_ewid_accs) include dirname(__DIR__) . '/includes/cv/tab_ewidencja.php'; ?>
      <?php endif; ?>
    </div><!-- /tab-content -->
</div><!-- /cv-single -->

<?php /* Okno „Zleć zadanie" — wspólne dla kartoteki, sprawy i ekranu zadań */ ?>
<?php if ($crm_can_write):
        $tm_contact_id = $id;
        $tm_title_hint = 'np. Oddzwonić w sprawie oferty';
        include dirname(__DIR__) . '/includes/task_modal.php';
      endif; ?>

<!-- ══ MODALS: Planowane działania ═══════════════════════════════════════════ -->
<?php if ($crm_can_write): ?>
<div class="modal fade" id="activityModal" tabindex="-1" aria-labelledby="actModalLabel" aria-modal="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title" id="actModalLabel" style="font-size:.95rem">
          <i class="bi bi-lightning-charge-fill me-2" style="color:#D97706" aria-hidden="true"></i>Nowe działanie
        </h5>
        <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Zamknij modal"></button>
      </div>
      <div class="modal-body">
        <div class="d-flex flex-wrap gap-2 mb-3" id="actTypePicker" role="group" aria-label="Typ działania">
          <?php foreach (_cv_activity_cfg() as $tv => $tc): ?>
          <button type="button" class="act-type-pill <?= $tv==='call'?'active':'' ?>"
                  data-type="<?= $tv ?>"
                  style="--at-color:<?= $tc['color'] ?>;--at-bg:<?= $tc['bg'] ?>"
                  onclick="ActivityUI.pickType(this)"
                  aria-pressed="<?= $tv==='call'?'true':'false' ?>">
            <i class="bi <?= $tc['icon'] ?>" aria-hidden="true"></i>
            <span><?= $tc['label'] ?></span>
          </button>
          <?php endforeach; ?>
        </div>
        <input type="hidden" id="actType" value="call">
        <div class="mb-2">
          <label class="form-label fw-semibold small" for="actTitle">Tytuł <span class="text-danger" aria-hidden="true">*</span></label>
          <input id="actTitle" type="text" class="form-control form-control-sm"
                 placeholder="np. Rozmowa, Ustalenie warunków…"
                 aria-required="true">
        </div>
        <div class="row g-2 mb-2">
          <div class="col-sm-7">
            <label class="form-label fw-semibold small" for="actDate">Termin</label>
            <input id="actDate" type="datetime-local" class="form-control form-control-sm">
          </div>
          <div class="col-sm-5">
            <label class="form-label fw-semibold small" for="actDuration">Czas (min)</label>
            <select id="actDuration" class="form-select form-select-sm">
              <option value="">— —</option>
              <option value="15">15 min</option>
              <option value="30">30 min</option>
              <option value="60" selected>1 godz.</option>
              <option value="90">1,5 godz.</option>
              <option value="120">2 godz.</option>
            </select>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold small" for="actAssignee">Przypisz do</label>
          <select id="actAssignee" class="form-select form-select-sm">
            <option value="">— aktualny użytkownik —</option>
          </select>
        </div>
        <div>
          <label class="form-label fw-semibold small" for="actDesc">Notatka</label>
          <textarea id="actDesc" class="form-control form-control-sm" rows="2"
                    placeholder="Cel działania, szczegóły…"></textarea>
        </div>
        <div id="actError" class="alert alert-danger py-1 mt-2" style="display:none;font-size:.8rem" role="alert"></div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-sm" id="actSaveBtn"
                style="background:#D97706;color:#fff;border:none"
                onclick="ActivityUI.save()">
          <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Zaplanuj
        </button>
      </div>
    </div>
  </div>
</div>
<div class="modal fade" id="actCompleteModal" tabindex="-1" aria-modal="true">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title" style="font-size:.9rem">
          <i class="bi bi-check-circle-fill text-success me-2" aria-hidden="true"></i>Wykonano działanie
        </h5>
        <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="completeActId" value="">
        <label class="form-label fw-semibold small" for="actOutcome">Wynik / notatka (opcjonalnie)</label>
        <textarea id="actOutcome" class="form-control form-control-sm" rows="3"
                  placeholder="Efekt rozmowy, następny krok…"></textarea>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-success btn-sm" onclick="ActivityUI.confirmComplete()">
          <i class="bi bi-check-lg me-1" aria-hidden="true"></i>Oznacz jako wykonane
        </button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<style>
/* ── Stylizacja komponentów view.php ─────────────────────────────── */
.act-row { display:flex;align-items:flex-start;gap:.6rem;padding:.55rem .5rem;border-radius:8px;margin-bottom:.3rem;transition:background .1s }
.act-row:hover { background:#F9FAFB }
.act-row.done  { opacity:.6 }
.act-type-icon { width:30px;height:30px;border-radius:7px;display:flex;align-items:center;justify-content:center;font-size:.8rem;flex-shrink:0;margin-top:.05rem }
.act-info { flex:1;min-width:0 }
.act-title { font-size:.84rem;font-weight:600;color:#111827;overflow:hidden;text-overflow:ellipsis;white-space:nowrap }
.act-meta  { font-size:.76rem;color:#5E6470;margin-top:1px }
.act-desc  { font-size:.76rem;color:#6B7280;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap }
.act-actions { display:flex;gap:.25rem;flex-shrink:0;align-items:flex-start;margin-top:.05rem }
.act-type-pill { display:flex;align-items:center;gap:.35rem;padding:.3rem .65rem;border-radius:2rem;border:1.5px solid #E5E7EB;font-size:.74rem;font-weight:600;color:#6B7280;background:#fff;cursor:pointer;transition:all .12s }
.act-type-pill:hover { border-color:#9CA3AF;color:#374151 }
.act-type-pill.active { border-color:var(--at-color);background:var(--at-bg);color:var(--at-color) }
.act-type-pill i { font-size:.85rem }
details summary::-webkit-details-marker { display:none }
details[open] #done-chevron { transform:rotate(90deg) }

/* Sekcje AJAX — loading state */
[data-loading="true"] { opacity:.5;pointer-events:none;transition:opacity .15s }

/* Growing textarea */
.cv-growing-textarea { resize:none;overflow:hidden;min-height:56px }

/* Quick contact chips */
.cv-contact-chip:hover { color:var(--crm-primary) !important }
</style>

<script>
/* ══ AJAX sekcji ══════════════════════════════════════════════════════════════ */
(function () {
  'use strict';

  var CONTACT_ID = <?= (int)$id ?>;
  var BASE_URL   = '<?= APP_URL ?>/crm/contact/view.php';
  var liveEl     = document.getElementById('cv-live');

  function announce(msg) {
    if (!liveEl) return;
    liveEl.textContent = '';
    setTimeout(function () { liveEl.textContent = msg; }, 50);
  }

  /* Odświeża jedną sekcję z serwera (GET ?_section=name) */
  function refreshSection(name) {
    return fetch(BASE_URL + '?id=' + CONTACT_ID + '&_section=' + encodeURIComponent(name))
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.ok || !data.html) return;
        var target = document.getElementById('crm-section-' + name);
        if (!target) {
          // Obsługa aliasów (activities, comms)
          target = document.getElementById('crm-section-' +
            (name === 'action-links' ? 'action-links' : name));
        }
        if (target) {
          target.innerHTML = data.html;
          // Zastąp innerHTML (inner wrapping div)
          target.removeAttribute('data-loading');
        }
        rebindSection(name);
      })
      .catch(function () {});
  }

  /* Wysyła POST z XHR i po odpowiedzi aktualizuje wskazaną sekcję */
  function postSection(form, sectionEl) {
    var fd = new FormData(form);
    sectionEl.setAttribute('data-loading', 'true');

    fetch(BASE_URL + '?id=' + CONTACT_ID, {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: fd,
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        sectionEl.removeAttribute('data-loading');
        if (data.ok && data.html && data.section) {
          // Znajdź kontener tej sekcji
          var wrapId = 'crm-section-' + data.section;
          var wrap = document.getElementById(wrapId);
          if (wrap) {
            wrap.outerHTML = data.html;
            rebindSection(data.section);
          }
          announce('Zapisano.');
          // Wyczyść textarea po dodaniu notatki
          if (data.section === 'notes') {
            var ta = document.getElementById('cv_note_body');
            if (ta) { ta.value = ''; ta.style.height = ''; }
            var cb = document.getElementById('cv_note_pinned');
            if (cb) cb.checked = false;
          }
          // Wyczyść input tagu
          if (data.section === 'tags') {
            var ti = document.querySelector('#crm-section-tags input[name="tag"]');
            if (ti) ti.value = '';
          }
        }
      })
      .catch(function () { sectionEl.removeAttribute('data-loading'); });
  }

  /* Delegacja zdarzeń — formularz wewnątrz sekcji AJAX */
  function bindForms(root) {
    root = root || document;
    root.querySelectorAll('form[data-ajax-section]').forEach(function (form) {
      if (form._cvBound) return;
      form._cvBound = true;
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var secName = form.dataset.ajaxSection;
        // Znajdź wrapping div sekcji
        var sectionDiv = document.getElementById('crm-section-' + secName);
        // Fallback: szukaj rodziców
        if (!sectionDiv) sectionDiv = form.closest('.card');
        if (!sectionDiv) return;
        postSection(form, sectionDiv);
      });
    });
  }

  function rebindSection(name) {
    var root = document.getElementById('crm-section-' + name);
    if (root) bindForms(root);
    // Licznik zgód i chip w pasku są poza podmienianą sekcją — dociągamy je
    // ze stanu, który sekcja podaje w atrybutach.
    if (name === 'consents' && root) {
      var g  = parseInt(root.dataset.granted, 10) || 0;
      var oo = root.dataset.optout === '1';
      var cnt = document.getElementById('cv-consents-count');
      if (cnt) cnt.textContent = g;
      var chip = document.getElementById('cv-consents-chip');
      if (chip) {
        chip.removeAttribute('style');
        if (oo) {
          chip.style.color = '#B45309'; chip.style.borderColor = '#FCD34D'; chip.style.background = '#FFFBEB';
          chip.innerHTML = '<i class="bi bi-slash-circle-fill" aria-hidden="true"></i><span>Wypisany z wysyłek</span>';
        } else if (g > 0) {
          chip.innerHTML = '<i class="bi bi-shield-check" aria-hidden="true"></i><span>Zgody: ' + g + '</span>';
        } else {
          chip.innerHTML = '<i class="bi bi-shield-slash" aria-hidden="true"></i><span>Brak zgód</span>';
        }
      }
    }
    // Dla activities — rebind ActivityUI
    if (name === 'activities') {
      // editors
      var edEl = document.getElementById('cv-act-editors-data');
      if (edEl) {
        try {
          var eds = JSON.parse(edEl.dataset.editors || '[]');
          var sel = document.getElementById('actAssignee');
          if (sel && eds.length) {
            sel.innerHTML = '<option value="">— aktualny użytkownik —</option>';
            eds.forEach(function (e) {
              var o = document.createElement('option');
              o.value = e.id; o.textContent = e.n;
              sel.appendChild(o);
            });
          }
        } catch(ex) {}
      }
    }
  }

  /* Przycisk usunięcia kontaktu — confirm */
  var delBtn = document.getElementById('cv-delete-btn');
  var delSel = document.getElementById('cv_del_reason');
  var delSpam= document.getElementById('cv_del_spam');
  if (delSel && delSpam) {
    delSel.addEventListener('change', function () { delSpam.hidden = delSel.value !== 'spam'; });
  }
  if (delBtn) {
    delBtn.addEventListener('click', function (e) {
      var name = delBtn.dataset.contactName || 'kontakt';
      if (delSel && !delSel.value) return;          // walidację robi `required`
      var why  = delSel ? delSel.options[delSel.selectedIndex].text : '';
      if (!confirm('Usunąć rekord ' + name + '?\n\nPowód: ' + why)) e.preventDefault();
    });
  }

  /* Growing textarea */
  document.querySelectorAll('.cv-growing-textarea').forEach(function (ta) {
    ta.addEventListener('input', function () {
      ta.style.height = 'auto';
      ta.style.height = (ta.scrollHeight) + 'px';
    });
  });

  /* Rozwijanie formularza zapisu zgody */
  window.cvConsentForm = function (formId, btn, hide) {
    var f = document.getElementById(formId);
    if (!f) return;
    var show = hide ? false : (f.style.display === 'none');
    f.style.display = show ? '' : 'none';
    if (btn) btn.setAttribute('aria-expanded', show ? 'true' : 'false');
    if (show) f.querySelector('select,input')?.focus();
  };

  /* Chip „Zgody" prowadzi do panelu — panel leży w zakładce Dane, więc
     najpierw ją otwieramy, inaczej kliknięcie nie robiłoby nic widocznego. */
  window.cvGoConsents = function (ev) {
    if (ev) ev.preventDefault();
    var tabBtn = document.getElementById('cv-tab-data-btn');
    if (tabBtn && window.bootstrap) bootstrap.Tab.getOrCreateInstance(tabBtn).show();
    var panel = document.getElementById('cv-panel-consents');
    if (panel) setTimeout(function () { panel.scrollIntoView({behavior: 'smooth', block: 'center'}); }, 60);
  };

  /* Inicjalizacja */
  bindForms(document);
})();
</script>

<script>
/* ══ ActivityUI ═══════════════════════════════════════════════════════════════ */
const ActivityUI = (function () {
  const API        = '<?= APP_URL ?>/crm/api/activities.php';
  const CONTACT_ID = <?= (int)$id ?>;

  function req(payload) {
    return fetch(API, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    }).then(r => r.json());
  }

  function refreshActivities() {
    return fetch('<?= APP_URL ?>/crm/contact/view.php?id=' + CONTACT_ID + '&_section=activities')
      .then(r => r.json())
      .then(data => {
        if (!data.ok) return;
        var target = document.getElementById('crm-section-activities');
        if (target) target.outerHTML = data.html;
      });
  }

  function openNew() {
    document.getElementById('actTitle').value   = '';
    document.getElementById('actDate').value    = '';
    document.getElementById('actOutcome').value = '';
    document.getElementById('actError').style.display = 'none';
    document.getElementById('actDuration').value = '60';
    document.getElementById('actAssignee').value = '';
    document.getElementById('actDesc').value    = '';

    // Załaduj listę edytorów z data-attr (wyrenderowanych przez PHP w sekcji)
    var edEl = document.getElementById('cv-act-editors-data');
    if (edEl) {
      try {
        var eds = JSON.parse(edEl.dataset.editors || '[]');
        var sel = document.getElementById('actAssignee');
        if (sel) {
          sel.innerHTML = '<option value="">— aktualny użytkownik —</option>';
          eds.forEach(e => {
            var o = document.createElement('option');
            o.value = e.id; o.textContent = e.n;
            sel.appendChild(o);
          });
        }
      } catch(ex) {}
    }

    var pill = document.querySelector('.act-type-pill[data-type="call"]');
    if (pill) pickType(pill);
    new bootstrap.Modal(document.getElementById('activityModal')).show();
    setTimeout(() => document.getElementById('actTitle').focus(), 200);
  }

  function pickType(btn) {
    document.querySelectorAll('.act-type-pill').forEach(p => {
      p.classList.remove('active');
      p.setAttribute('aria-pressed', 'false');
    });
    btn.classList.add('active');
    btn.setAttribute('aria-pressed', 'true');
    document.getElementById('actType').value = btn.dataset.type;
  }

  function save() {
    const title = document.getElementById('actTitle').value.trim();
    if (!title) {
      const er = document.getElementById('actError');
      er.textContent = 'Wpisz tytuł działania.';
      er.style.display = '';
      document.getElementById('actTitle').focus();
      return;
    }
    const btn = document.getElementById('actSaveBtn');
    btn.disabled = true;
    req({
      action: 'create', contact_id: CONTACT_ID,
      type:         document.getElementById('actType').value,
      title,
      description:  document.getElementById('actDesc').value.trim() || null,
      scheduled_at: document.getElementById('actDate').value || null,
      duration_min: document.getElementById('actDuration').value || null,
      assigned_to:  document.getElementById('actAssignee').value || null,
    }).then(res => {
      btn.disabled = false;
      if (res.ok) {
        bootstrap.Modal.getInstance(document.getElementById('activityModal'))?.hide();
        refreshActivities();
      } else {
        document.getElementById('actError').textContent = res.error || 'Błąd.';
        document.getElementById('actError').style.display = '';
      }
    }).catch(() => { btn.disabled = false; });
  }

  function complete(id) {
    document.getElementById('completeActId').value = id;
    document.getElementById('actOutcome').value    = '';
    new bootstrap.Modal(document.getElementById('actCompleteModal')).show();
    setTimeout(() => document.getElementById('actOutcome').focus(), 200);
  }

  function confirmComplete() {
    const id = parseInt(document.getElementById('completeActId').value);
    req({ action: 'complete', id, outcome: document.getElementById('actOutcome').value.trim() })
      .then(res => {
        if (res.ok) {
          bootstrap.Modal.getInstance(document.getElementById('actCompleteModal'))?.hide();
          refreshActivities();
        }
      });
  }

  function reopen(id) {
    req({ action: 'reopen', id }).then(res => { if (res.ok) refreshActivities(); });
  }

  function del(id) {
    if (!confirm('Usunąć to działanie?')) return;
    req({ action: 'delete', id }).then(res => { if (res.ok) refreshActivities(); });
  }

  return { openNew, pickType, save, complete, confirmComplete, reopen, del };
})();
</script>

<?php if ($crm_can_write): ?>
<!-- Modal: konwersja typu kontaktu -->
<?php if ($crm_can_write && empty(CRM_CONTACT_TYPES[$contact['type']]['org_like'])): ?>
<!-- ══ Przypisanie jako osoba kontaktowa przy innej kartotece ═════════════ -->
<div class="modal fade" id="assignPersonModal" tabindex="-1" aria-labelledby="assignPersonTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="assign_as_person">
        <input type="hidden" name="target_contact_id" id="apTarget" value="">
        <div class="modal-header py-2">
          <h2 class="modal-title h6 fw-bold" id="assignPersonTitle">
            <i class="bi bi-person-plus me-2 text-primary" aria-hidden="true"></i>Przypisz jako osobę kontaktową
          </h2>
          <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="text-muted small">
            <strong><?= h($contact['imie_nazwisko']) ?></strong> zostanie dopisana jako osoba kontaktowa
            przy wskazanej kartotece (zwykle firmie albo instytucji). Kartoteka tej osoby zostaje —
            powstaje tylko powiązanie, więc dane nie rozjadą się na dwie kopie.
          </p>

          <div class="mb-2 position-relative">
            <label class="form-label small fw-semibold" for="apSearch">Kartoteka docelowa</label>
            <input type="text" class="form-control form-control-sm" id="apSearch" autocomplete="off"
                   placeholder="Wpisz nazwę firmy albo instytucji…" role="combobox" aria-expanded="false">
            <div id="apDrop" class="list-group shadow-sm"
                 style="display:none;position:absolute;z-index:1060;width:100%;max-height:220px;overflow-y:auto"></div>
            <div class="form-text" id="apPicked" style="font-size:.76rem"></div>
          </div>

          <div class="mb-2">
            <label class="form-label small fw-semibold" for="apRole">Stanowisko / rola (opcjonalnie)</label>
            <input type="text" class="form-control form-control-sm" id="apRole" name="person_role"
                   value="<?= h($contact['stanowisko'] ?? '') ?>" placeholder="np. koordynatorka projektów">
          </div>

          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="as_primary" id="apPrimary" value="1">
            <label class="form-check-label small" for="apPrimary">
              Ustaw jako osobę główną tej kartoteki
            </label>
          </div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-crm-primary btn-sm" id="apSave" disabled>
            <i class="bi bi-check-lg me-1"></i>Przypisz
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
/* Wyszukiwarka kartoteki docelowej — ten sam endpoint co reszta CRM-a. */
(function () {
  var inp = document.getElementById('apSearch');
  if (!inp) return;
  var drop = document.getElementById('apDrop'), hid = document.getElementById('apTarget');
  var picked = document.getElementById('apPicked'), save = document.getElementById('apSave');
  var timer = null;

  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) {
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

  inp.addEventListener('input', function () {
    hid.value = ''; picked.textContent = ''; save.disabled = true;
    var q = this.value.trim();
    clearTimeout(timer);
    if (q.length < 2) { drop.style.display = 'none'; return; }
    timer = setTimeout(function () {
      fetch('<?= APP_URL ?>/crm/api/contacts_search.php?q=' + encodeURIComponent(q) + '&limit=8&exclude=<?= (int)$id ?>')
        .then(function (r) { return r.json(); })
        .then(function (rows) {
          drop.innerHTML = (rows || []).map(function (c) {
            return '<button type="button" class="list-group-item list-group-item-action py-1" ' +
                   'data-id="' + c.id + '" data-name="' + esc(c.name) + '">' + esc(c.name) +
                   (c.organizacja ? ' <span class="text-muted small">' + esc(c.organizacja) + '</span>' : '') +
                   '</button>';
          }).join('') || '<div class="list-group-item text-muted small">Brak wyników</div>';
          drop.style.display = '';
          drop.querySelectorAll('button').forEach(function (b) {
            b.addEventListener('click', function () {
              hid.value = this.dataset.id;
              picked.textContent = 'Wybrano: ' + this.dataset.name;
              inp.value = this.dataset.name;
              drop.style.display = 'none';
              save.disabled = false;
            });
          });
        })
        .catch(function () { drop.style.display = 'none'; });
    }, 220);
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('#apDrop') && e.target !== inp) drop.style.display = 'none';
  });
})();
</script>
<?php endif; ?>

<?php if ($crm_can_write): ?>
<!-- ══ Krytyczność operacyjna ═════════════════════════════════════════════ -->
<div class="modal fade" id="criticalModal" tabindex="-1" aria-labelledby="criticalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="_action" value="toggle_critical">
        <div class="modal-header py-2">
          <h2 class="modal-title h6 fw-bold" id="criticalTitle">
            <i class="bi bi-exclamation-octagon-fill me-2 text-danger" aria-hidden="true"></i>Kontakt krytyczny operacyjnie
          </h2>
          <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
          <p class="text-muted small">
            Oznaczenie dla kontaktów, bez których staje część działalności: bank, dostawca internetu,
            hosting, operator telefonii, dostawca prądu, firma księgowa. To <strong>nie jest status</strong>
            — status opisuje etap relacji, a ta flaga mówi, co się stanie, gdy kontaktu zabraknie.
            Oba działają obok siebie.
          </p>

          <div class="mb-2">
            <label class="form-label small fw-semibold" for="critNote">Co od niego zależy</label>
            <textarea class="form-control form-control-sm" id="critNote" name="critical_note" rows="3"
                      placeholder="np. rachunek główny fundacji i karty płatnicze; awaria blokuje wypłaty"><?= h($contact['critical_note'] ?? '') ?></textarea>
            <div class="form-text" style="font-size:.74rem">
              Widoczne w podpowiedzi przy plakietce — żeby dyżurny wiedział, czym to grozi,
              bez szukania po dokumentach.
            </div>
          </div>
        </div>
        <div class="modal-footer py-2">
          <?php if (!empty($contact['is_critical'])): ?>
          <button type="submit" name="on" value="0" class="btn btn-outline-secondary btn-sm me-auto">
            Zdejmij oznaczenie
          </button>
          <?php endif; ?>
          <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" name="on" value="1" class="btn btn-danger btn-sm">
            <i class="bi bi-check-lg me-1"></i><?= !empty($contact['is_critical']) ? 'Zapisz' : 'Oznacz jako krytyczny' ?>
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="convertTypeModal" tabindex="-1"
     aria-labelledby="convertTypeModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title fs-6" id="convertTypeModalLabel">
          <i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Zmień typ kontaktu
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <form method="post">
        <div class="modal-body">
          <input type="hidden" name="_csrf"       value="<?= csrf_token() ?>">
          <input type="hidden" name="_action"     value="convert_type">
          <?php $ct_cur = CRM_CONTACT_TYPES[$contact['type']] ?? CRM_CONTACT_TYPES['osoba']; ?>
          <p class="mb-2" style="font-size:.88rem">
            Aktualny typ: <strong><?= h($ct_cur['label']) ?></strong>
          </p>
          <div class="mb-2">
            <label class="form-label small mb-1">Zmień na:</label>
            <select name="target_type" class="form-select form-select-sm">
              <?php foreach (CRM_CONTACT_TYPES as $tkey => $tmeta): ?>
              <?php if ($tkey === $contact['type']) continue; ?>
              <option value="<?= $tkey ?>">
                <?= h($tmeta['label']) ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="alert alert-warning py-2 mb-0" style="font-size:.8rem" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>
            <?php if ($ct_cur['org_like']): ?>
            Jeśli zmieniasz na Osobę fizyczną — zostaną wyczyszczone: NIP, KRS, REGON.
            <?php else: ?>
            Jeśli zmieniasz na typ org-podobny — zostaną wyczyszczone: Imię, Nazwisko, PESEL.
            <?php endif; ?>
          </div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-warning btn-sm">
            <i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Zmień typ
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($crm_can_write && $contract_import_data):
  $_imp_labels = [
      'imie_nazwisko'  => 'Imię i nazwisko',
      'pesel'          => 'PESEL',
      'adres'          => 'Adres',
      'telefon'        => 'Telefon',
      'email'          => 'E-mail',
      'data_urodzenia' => 'Data urodzenia',
  ];
?>
<!-- Modal: import danych z umowy -->
<div class="modal fade" id="importContractModal" tabindex="-1"
     aria-labelledby="importContractModalLabel" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title fs-6" id="importContractModalLabel">
          <i class="bi bi-file-earmark-arrow-down me-2" aria-hidden="true"></i>Zaciągnij dane z umowy
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <form id="importContractForm">
        <div class="modal-body">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="id"    value="<?= (int)$id ?>">
          <p class="text-muted mb-2" style="font-size:.85rem">
            Zaznacz pola, które chcesz nadpisać danymi z umów tej osoby. Domyślnie zaznaczone są tylko puste pola.
          </p>
          <div class="table-responsive">
            <table class="table table-sm align-middle mb-0" style="font-size:.85rem">
              <thead>
                <tr>
                  <th style="width:2rem"></th>
                  <th>Pole</th>
                  <th>Z umowy</th>
                  <th class="text-muted">Obecnie</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($contract_import_data as $f => $info):
                  $cur = trim((string)($contact[$f] ?? '')); ?>
                <tr>
                  <td>
                    <input class="form-check-input" type="checkbox" name="fields[]"
                           value="<?= h($f) ?>" id="imp_<?= h($f) ?>"
                           <?= $cur === '' ? 'checked' : '' ?>>
                  </td>
                  <td><label for="imp_<?= h($f) ?>" class="mb-0"><?= h($_imp_labels[$f] ?? $f) ?></label></td>
                  <td>
                    <strong><?= h($info['value']) ?></strong>
                    <div class="text-muted" style="font-size:.72rem">
                      <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= h($info['source']) ?>
                    </div>
                  </td>
                  <td class="text-muted"><?= $cur !== '' ? h($cur) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-primary btn-sm" id="importContractSubmit">
            <i class="bi bi-download me-1" aria-hidden="true"></i>Zaciągnij zaznaczone
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
(function () {
  const form = document.getElementById('importContractForm');
  if (!form) return;
  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    const btn = document.getElementById('importContractSubmit');
    btn.disabled = true;
    try {
      const res = await fetch('<?= APP_URL ?>/crm/contact/import_contract.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new FormData(form),
      });
      const data = await res.json();
      if (data.ok) {
        window.location.reload();
      } else {
        alert(data.error || 'Nie udało się zaciągnąć danych.');
        btn.disabled = false;
      }
    } catch (err) {
      alert('Błąd połączenia. Spróbuj ponownie.');
      btn.disabled = false;
    }
  });
})();
</script>
<?php endif; ?>
<!-- Cała historia komunikacji — lista z <template id="cvCommAllTpl"> (fragment bywa przeładowywany AJAX-em) -->
<div class="modal fade" id="cvCommAllModal" tabindex="-1" aria-labelledby="cvCommAllLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title fw-bold" id="cvCommAllLabel" style="font-size:1rem">
          <i class="bi bi-chat-left-text me-2 text-primary" aria-hidden="true"></i>Cała historia komunikacji
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body" id="cvCommAllBody"></div>
    </div>
  </div>
</div>
<!-- Podgląd wiadomości — modal POZA panelami kartoteki, treść doładowywana
     z crm/api/comm_view.php (50 wpisów historii nie może siedzieć w stronie). -->
<div class="modal fade" id="cvCommModal" tabindex="-1" aria-labelledby="cvCommModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title fw-bold" id="cvCommModalLabel" style="font-size:1rem">
          <i class="bi bi-envelope-open me-2 text-primary" aria-hidden="true"></i>
          <span id="cvCommTitle">Wiadomość</span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body" id="cvCommBody">
        <div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm" role="status"></span></div>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var mEl = document.getElementById('cvCommModal');
  if (!mEl) return;
  var body = document.getElementById('cvCommBody');
  var ttl  = document.getElementById('cvCommTitle');

  function open(el) {
    ttl.textContent = el.dataset.commTitle || 'Wiadomość';
    body.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm" role="status"></span></div>';
    bootstrap.Modal.getOrCreateInstance(mEl).show();
    fetch('<?= APP_URL ?>/crm/api/comm_view.php?id=' + encodeURIComponent(el.dataset.commId), { credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (html) { body.innerHTML = html; })
      .catch(function () { body.innerHTML = '<div class="text-danger p-3">Nie udało się pobrać treści wiadomości.</div>'; });
  }

  var allEl = document.getElementById('cvCommAllModal');
  var reopenAll = false;
  // Po zamknięciu podglądu wracamy do listy, z której go otwarto.
  mEl.addEventListener('hidden.bs.modal', function () {
    if (reopenAll) { reopenAll = false; bootstrap.Modal.getOrCreateInstance(allEl).show(); }
  });

  // Delegacja — historia jest przeładowywana fragmentem po akcjach AJAX.
  document.addEventListener('click', function (ev) {
    var more = ev.target.closest('[data-cv-comm-all]');
    if (more) {
      var tpl = document.getElementById('cvCommAllTpl');
      var b = document.getElementById('cvCommAllBody');
      b.textContent = '';
      if (tpl) b.appendChild(tpl.content.cloneNode(true));
      bootstrap.Modal.getOrCreateInstance(allEl).show();
      return;
    }
    var el = ev.target.closest('.cv-comm-open');
    if (!el) return;
    if (allEl.contains(el)) {
      reopenAll = true;
      allEl.addEventListener('hidden.bs.modal', function h() { allEl.removeEventListener('hidden.bs.modal', h); open(el); });
      bootstrap.Modal.getOrCreateInstance(allEl).hide();
      return;
    }
    open(el);
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' && ev.key !== ' ') return;
    var el = ev.target.closest('.cv-comm-open');
    if (el) { ev.preventDefault(); open(el); }
  });
})();
</script>

<style>
/* Układ dwukolumnowy na szerokim ekranie: lewa kolumna — praca (do zrobienia, notatki, zadania / podsumowanie),
   prawa — przebieg (historia komunikacji / oś czasu). Węższe ekrany: jedna kolumna jak dotąd. */
@media (min-width: 1200px) {
  .tab-content > .cv-2col.active { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 1rem; row-gap: 0; align-items: start; grid-auto-flow: row dense; }
  .tab-content > .cv-2col.active > * { grid-column: 1; min-width: 0; }
  .tab-content > .cv-2col.active > .cv-hidden-bar { grid-column: 1 / -1; }
  .tab-content > .cv-2col.active > .cv-col-right { grid-column: 2; grid-row: 1 / span 30; }
  .tab-content > .cv-2col.active > .cv-hidden-bar ~ .cv-col-right { grid-row: 2 / span 30; }
}
</style>
<script>
/* Zakładka z adresu (#cv-tab-ti, #cv-tab-data…) — także stare adresy #cv-tab-notes / #cv-tab-tasks / #cv-tab-offers. */
(function () {
  var h = (location.hash || '').replace('#', ''); if (!h) return;
  var map = {'cv-tab-notes': 'cv-tab-activity', 'cv-tab-tasks': 'cv-tab-activity', 'cv-tab-offers': 'cv-tab-cases'};
  var btn = document.getElementById((map[h] || h) + '-btn');
  if (btn && window.bootstrap) bootstrap.Tab.getOrCreateInstance(btn).show();
  if (map[h]) { var el = document.getElementById(h); if (el) setTimeout(function () { el.scrollIntoView({block: 'start'}); }, 150); }
})();
</script>
<?php /* Zwijanie i ukrywanie paneli karty — stan per użytkownik (crm/api/cv_panels.php) */
  require_once dirname(__DIR__, 2) . '/includes/crm_sender.php'; ?>
<script>window.CV_PANELS_CFG = <?= json_encode(['state' => json_decode(user_pref('cv_panels', '{}'), true) ?: new stdClass(), 'csrf' => csrf_token(), 'url' => APP_URL . '/crm/api/cv_panels.php'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= APP_URL ?>/assets/js/crm-panels.js?v=1" defer></script>
<?php if (!$_is_tech):
  require_once dirname(__DIR__, 2) . '/includes/crm_card_layout.php';
  $_cv_variant = crm_card_layout_variant($contact); ?>
<script>window.CV_LAYOUT_CFG = <?= json_encode(['variant' => $_cv_variant, 'variantLabel' => CRM_CARD_VARIANTS[$_cv_variant],
  'layout' => crm_card_layout_get($_cv_variant), 'canEdit' => crm_card_layout_can_edit(), 'csrf' => csrf_token(),
  'url' => APP_URL . '/crm/api/card_layout.php'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= APP_URL ?>/assets/js/crm-card-layout.js?v=1" defer></script>
<?php endif; ?>
<?php if (!empty($_ss_can)) include __DIR__ . '/../includes/secret_send_modal.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
