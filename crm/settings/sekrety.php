<?php
/**
 * crm/settings/sekrety.php — konfiguracja wysyłania sekretów (haseł, danych dostępowych) do kontaktów
 * jednorazowym linkiem Sekrety FEER (includes/crm_sekrety.php). Tylko administrator.
 * Klucz API zapisujemy zaszyfrowany (APP_KEY); formularz nigdy go nie pokazuje — puste pole = bez zmian.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_perms.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm_sekrety.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
if (!is_admin()) { flash_set('danger', 'Ustawienia Sekretów FEER zmienia tylko administrator.'); header('Location: ' . APP_URL . '/crm/dashboard.php'); exit; }
crm_migrate();
crm_require('settings', 'write');
crm_sekrety_migrate();

$self = APP_URL . '/crm/settings/sekrety.php';
$PAGE_TITLE = 'CRM — Sekrety FEER';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['_op'] ?? 'save');
    if ($op === 'save') {
        $url = rtrim(trim((string)($_POST['crm_sekrety_url'] ?? '')), '/');
        if ($url === '') $url = CRM_SEKRETY_DEFAULT_URL;
        if (!crm_sekrety_url_valid($url)) { flash_set('danger', 'Adres musi zaczynać się od https:// i nie może mieć parametrów.'); header('Location: ' . $self); exit; }
        crm_setting_save('crm_sekrety_url', $url);
        $key = trim((string)($_POST['crm_sekrety_key'] ?? ''));
        $changed = [];
        if ($key !== '') {
            if (strlen($key) < 24 || strlen($key) > 200 || preg_match('/\s/', $key)) { flash_set('danger', 'Klucz API musi mieć od 24 do 200 znaków, bez spacji.'); header('Location: ' . $self); exit; }
            crm_setting_save('crm_sekrety_key_enc', crm_sekrety_key_encrypt($key));
            $changed[] = 'klucz';
        }
        unset($key, $_POST['crm_sekrety_key']);
        if (!empty($_POST['crm_sekrety_key_clear'])) { crm_setting_save('crm_sekrety_key_enc', ''); $changed[] = 'klucz usunięty'; }
        crm_sekrety_audit('crm.secret_settings', ['url' => $url, 'changed' => $changed], (int)(current_user()['id'] ?? 0));
        flash_set('success', 'Zapisano ustawienia Sekretów FEER.');
    } elseif ($op === 'check') {
        try {
            // Nieistniejący sekret: 404 = klucz przyjęty, 401 = zły klucz.
            $r = crm_sekrety_request('GET', '/api/v1/secrets/00000000-0000-0000-0000-000000000000');
            if ($r['status'] === 404) flash_set('success', 'Połączenie działa, Sekrety FEER przyjmują klucz API.');
            elseif ($r['status'] === 401) flash_set('danger', 'Sekrety FEER odrzuciły klucz API (HTTP 401). Sprawdź API_KEYS w .env Sekretów.');
            else flash_set('warning', 'Nieoczekiwana odpowiedź Sekretów: HTTP ' . $r['status'] . '.');
        } catch (\Throwable $e) {
            flash_set('danger', $e->getMessage());
        }
    }
    header('Location: ' . $self); exit;
}

$hasKey = crm_setting('crm_sekrety_key_enc') !== '';
$keyOk  = crm_sekrety_key() !== null;
$recent = crm_all("SELECT s.*, c.imie_nazwisko FROM crm_secret_shares s LEFT JOIN crm_contacts c ON c.id = s.contact_id ORDER BY s.id DESC LIMIT 25");

include __DIR__ . '/../includes/header_crm.php';
require_once __DIR__ . '/_nav.php';
?>
<nav aria-label="Ścieżka nawigacji" class="mb-3">
  <ol class="breadcrumb mb-0">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/dashboard.php">CRM</a></li>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/">Ustawienia</a></li>
    <li class="breadcrumb-item active" aria-current="page">Sekrety FEER</li>
  </ol>
</nav>

<h1 class="h4 fw-light mb-2">Sekrety FEER: wysyłanie haseł jednorazowym linkiem</h1>
<p style="color:#4A4A4A;max-width:48rem">Na karcie kontaktu przycisk „Wyślij sekret” szyfruje hasło albo dane dostępowe, zakłada jednorazowy link w Sekretach FEER i wysyła go kontaktowi mailem lub SMS-em. W SZO zostaje tylko link bez klucza, termin ważności oraz informacja, kto, komu i kiedy wysłał. Treści sekretu SZO nie zapisuje.</p>

<?= flash_html() ?>

<form method="post" class="card mb-4" style="max-width:48rem" autocomplete="off">
  <div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="_op" value="save">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="skUrl">Adres Sekretów FEER</label>
      <input type="url" class="form-control" id="skUrl" name="crm_sekrety_url" value="<?= h(crm_sekrety_url()) ?>" required aria-describedby="skUrlHelp">
      <div id="skUrlHelp" class="form-text" style="color:#4A4A4A">Zwykle <?= h(CRM_SEKRETY_DEFAULT_URL) ?>.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="skKey">Klucz API</label>
      <input type="password" class="form-control" id="skKey" name="crm_sekrety_key" value="" autocomplete="new-password" spellcheck="false" aria-describedby="skKeyHelp">
      <div id="skKeyHelp" class="form-text" style="color:#4A4A4A">
        Stan: <strong><?= $keyOk ? 'klucz zapisany' : ($hasKey ? 'zapisany klucz nie daje się odczytać (zmienił się APP_KEY), wpisz go ponownie' : 'brak klucza') ?></strong>.
        Puste pole zostawia obecny klucz. Klucz jest przechowywany zaszyfrowany i nie wraca do przeglądarki.
        Po stronie Sekretów dopisz w <code>.env</code> do <code>API_KEYS</code> wpis <code>szo:&lt;sha256 klucza&gt;</code> (tylko skrót, nie klucz).
      </div>
    </div>
    <?php if ($hasKey): ?>
    <div class="form-check mb-3">
      <input class="form-check-input" type="checkbox" id="skClear" name="crm_sekrety_key_clear" value="1">
      <label class="form-check-label" for="skClear">Usuń zapisany klucz (wysyłanie sekretów przestanie działać)</label>
    </div>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary">Zapisz</button>
  </div>
</form>

<?php if ($keyOk): ?>
<form method="post" class="mb-4"><?= csrf_field() ?><input type="hidden" name="_op" value="check">
  <button type="submit" class="btn btn-outline-primary"><i class="bi bi-plug me-1" aria-hidden="true"></i>Sprawdź połączenie</button>
</form>
<?php endif; ?>

<h2 class="h5 fw-light">Ostatnie wysyłki</h2>
<?php if (!$recent): ?>
<p style="color:#4A4A4A">Jeszcze nikt nie wysłał sekretu.</p>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption class="visually-hidden">Ostatnie wysyłki sekretów do kontaktów</caption>
  <thead><tr><th scope="col">Kiedy</th><th scope="col">Komu</th><th scope="col">Kanał</th><th scope="col">Kto wysłał</th><th scope="col">Ważny do</th><th scope="col">Stan</th></tr></thead>
  <tbody>
  <?php foreach ($recent as $r): ?>
    <tr>
      <td><?= h(date('d.m.Y H:i', strtotime((string)$r['created_at']))) ?></td>
      <td><a href="<?= h(APP_URL . '/crm/contact/view.php?id=' . (int)$r['contact_id']) ?>"><?= h((string)($r['imie_nazwisko'] ?? 'Kontakt usunięty')) ?></a></td>
      <td><?= $r['channel'] === 'sms' ? 'SMS' : 'e-mail' ?></td>
      <td><?= h((string)$r['sent_by_name']) ?></td>
      <td><?= h(date('d.m.Y H:i', strtotime((string)$r['expires_at']))) ?></td>
      <td><?= h((string)$r['status']) ?><?= $r['error'] !== '' ? '<span class="d-block small" style="color:#9B1C1C">' . h((string)$r['error']) . '</span>' : '' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php require __DIR__ . '/_nav_end.php'; include __DIR__ . '/../includes/footer_crm.php'; ?>
