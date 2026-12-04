<?php
/**
 * crm/moja_skrzynka.php — hasło do własnej skrzynki (dPoczta), z której CRM wysyła wiadomości „z mojej skrzynki”.
 *
 * Zastępuje „Moją skrzynkę Microsoft 365” (Graph). Hasło do poczty jest inne niż hasło logowania jednokrotnego,
 * więc podaje się je tutaj raz; sprawdzamy je logowaniem do serwera SMTP i zapisujemy zaszyfrowane
 * (modules/userSmtp/lib/UserSmtp.php). Po każdej zmianie hasła do poczty (/nowehaslo albo gdziekolwiek indziej)
 * trzeba je podać ponownie — do tego czasu wysyłka z własnej skrzynki jest wstrzymana (nie przechodzi po cichu
 * na Konto Fundacji).
 *
 * Od 2026-12-04 także stan synchronizacji CRM → chmura (modules/crmCloud: książka „Kontakty CRM” i kalendarz „CRM”
 * w Nextcloudzie, widoczne w poczcie) z przyciskiem „Synchronizuj teraz” dla siebie.
 *
 * WCAG: etykiety powiązane z polami, błąd w role="alert" i aria-invalid/aria-describedby przy polu,
 * stan opisany tekstem (nie tylko kolorem), autocomplete dla menedżerów haseł.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/modules/userSmtp/lib/UserSmtp.php';
require_once __DIR__ . '/includes/connReset.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
crm_require('contacts', 'read');

$PAGE_TITLE = 'Połącz poświadczenia';
$me   = current_user();
$uid  = (int)$me['id'];
$box  = UserSmtp::mailboxOf($me);
$err  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'cloud_sync') {
        @set_time_limit(300);
        try { $r = CrmCloudSync::syncUser($uid, true); } catch (\Throwable $e) { $r = ['status' => 'error', 'message' => 'chwilowy problem z chmurą']; error_log('[moja_skrzynka sync] ' . $e->getMessage()); }
        $msg = ['ok' => 'Kontakty i wydarzenia CRM zapisane w chmurze.', 'no_cloud' => 'Nie masz jeszcze konta w chmurze, więc nie ma gdzie zapisać kontaktów.',
                'skipped' => 'Bez zmian.'][$r['status']] ?? ('Nie udało się zsynchronizować: ' . $r['message']);
        flash_set($r['status'] === 'ok' ? 'success' : ($r['status'] === 'error' ? 'danger' : 'warning'), $msg);
        header('Location: ' . APP_URL . '/crm/moja_skrzynka.php'); exit;
    }
    if (($_POST['action'] ?? '') === 'forget') {
        UserSmtp::forget($uid);
        flash_set('success', 'Usunięto zapisane hasło do poczty. Wiadomości z CRM wyjdą z Konta Fundacji.');
        header('Location: ' . APP_URL . '/crm/moja_skrzynka.php'); exit;
    }
    if ($box === '') {
        $err = 'Twoje konto nie ma skrzynki pocztowej Fundacji.';
    } else {
        try {
            UserSmtp::save($uid, $box, (string)($_POST['password'] ?? ''));
            flash_set('success', 'Hasło do poczty sprawdzone i zapisane. Możesz wysyłać z CRM ze swojej skrzynki.');
            $back = (string)($_POST['back'] ?? '');
            header('Location: ' . ($back !== '' && str_starts_with($back, APP_URL . '/crm/') ? $back : APP_URL . '/crm/moja_skrzynka.php')); exit;
        } catch (\Throwable $e) {
            $err = $e instanceof RuntimeException ? $e->getMessage() : 'Nie udało się zapisać hasła. Spróbuj za kilka minut.';
            if (!($e instanceof RuntimeException)) error_log('[moja_skrzynka] ' . $e->getMessage());
        }
    }
}

$acc  = UserSmtp::get($uid);
$back = (string)($_GET['back'] ?? ($_POST['back'] ?? ($_SERVER['HTTP_REFERER'] ?? '')));
if (!str_starts_with($back, APP_URL . '/crm/') || str_contains($back, 'moja_skrzynka')) $back = '';
[$smtpHost, $smtpPort] = UserSmtp::server();

$status = 'none';
if ($acc) $status = (string)$acc['status'];
$statusText = [
    'none'        => 'Hasło do poczty nie jest zapisane — wiadomości z CRM wychodzą z Konta Fundacji.',
    'ok'          => 'Hasło zapisane i aktualne — możesz wybrać „Moja skrzynka” jako nadawcę.',
    'changed'     => 'Hasło do poczty zostało zmienione — podaj nowe, aby znów wysyłać ze swojej skrzynki.',
    'auth_failed' => 'Serwer poczty odrzucił zapisane hasło (zapewne zostało zmienione) — podaj aktualne hasło.',
][$status] ?? '';
$miss = crm_cred_missing($me);   // bramka CRM (crm_cred_gate): czego jeszcze brakuje
$cloudHost = $miss['cloud'] !== '' ? $miss['cloud'] : 'chmury';
CrmCloudSync::enroll($uid);
$sync = CrmCloudSync::state($uid) ?? [];
$syncOn = CrmCloudSync::enabled();
$syncAt = static fn(?string $d): string => $d ? date('d.m.Y H:i', strtotime($d . ' UTC')) : '';

include __DIR__ . '/includes/header_crm.php';
?>
<div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
  <a href="<?= h($back !== '' ? $back : APP_URL . '/crm/dashboard.php') ?>" class="btn btn-sm btn-outline-secondary" aria-label="Wróć"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
  <h1 class="h4 mb-0"><i class="bi bi-key me-2" aria-hidden="true"></i>Połącz poświadczenia</h1>
</div>

<?php if ($miss['mail'] || $miss['dav']): ?>
<div class="alert alert-warning py-2" role="alert" style="max-width:640px;color:#713F12">
  <strong>Aby pracować w CRM, połącz:</strong>
  <?= h(implode(' oraz ', array_filter([$miss['mail'] ? 'pocztę (hasło do skrzynki)' : '', $miss['dav'] ? 'kalendarz z chmury ' . $cloudHost : '']))) ?>.
  Do tego czasu CRM będzie Cię tu kierować.
</div>
<?php elseif (!empty($_GET['wymagane'])): ?>
<div class="alert alert-success py-2" role="status" style="max-width:640px;color:#14532D">Wszystko połączone. Możesz wrócić do pracy w CRM.</div>
<?php endif; ?>

<h2 class="h6 fw-semibold mb-2"><i class="bi bi-envelope-at me-2" aria-hidden="true"></i>Poczta (Moja skrzynka)</h2>

<div class="card shadow-sm" style="max-width:640px"><div class="card-body">
<?php if ($box === ''): ?>
  <p class="mb-0">Twoje konto nie ma skrzynki pocztowej Fundacji, więc wiadomości z CRM wychodzą z <strong>Konta Fundacji</strong>.
    Jeśli to pomyłka, napisz do Helpdesku IT.</p>
<?php else: ?>
  <p class="mb-2">Aby CRM mógł wysyłać wiadomości z Twojej skrzynki <strong><?= h($box) ?></strong>, podaj hasło do poczty.
    To <strong>inne hasło</strong> niż do logowania jednokrotnego. Po każdej zmianie hasła do poczty trzeba je tu podać ponownie.</p>
  <p class="small mb-3" role="status"><strong>Stan:</strong> <?= h($statusText) ?></p>

  <?php if ($err !== ''): ?>
  <div class="alert alert-danger py-2 small" role="alert" id="ms-pass-err"><?= h($err) ?></div>
  <?php endif; ?>

  <form method="post" class="row g-2" autocomplete="on">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="back" value="<?= h($back) ?>">
    <input type="hidden" name="username" value="<?= h($box) ?>" autocomplete="username">
    <div class="col-12">
      <label for="ms-pass" class="form-label small fw-semibold mb-1">Hasło do poczty <?= h($box) ?></label>
      <input id="ms-pass" type="password" name="password" class="form-control" required autocomplete="current-password"
             aria-describedby="ms-pass-help<?= $err !== '' ? ' ms-pass-err' : '' ?>"<?= $err !== '' ? ' aria-invalid="true" autofocus' : '' ?>>
      <div id="ms-pass-help" class="form-text">Sprawdzimy je logowaniem do serwera poczty (<?= h($smtpHost . ':' . $smtpPort) ?>) i zapiszemy w postaci zaszyfrowanej.</div>
    </div>
    <div class="col-12 d-flex gap-2 flex-wrap mt-2">
      <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Sprawdź i zapisz</button>
    </div>
  </form>

  <?php if ($acc): ?>
  <form method="post" class="mt-3">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="action" value="forget">
    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1" aria-hidden="true"></i>Usuń zapisane hasło</button>
  </form>
  <?php endif; ?>
<?php endif; ?>
</div></div>
<h2 class="h6 fw-semibold mt-4 mb-2"><i class="bi bi-calendar-week me-2" aria-hidden="true"></i>Kalendarz i kontakty z chmury (CalDAV)</h2>
<div class="card shadow-sm" style="max-width:640px"><div class="card-body">
  <p class="small mb-2" role="status"><strong>Stan:</strong>
    <?= $miss['cloud'] === '' ? 'chmura nie jest skonfigurowana w SZO.' : ($miss['dav'] ? 'nie połączono z chmurą ' . h($cloudHost) . '.' : 'połączono z chmurą ' . h($cloudHost) . '.') ?></p>
  <p class="small mb-2">Zaloguj się do chmury <?= h($cloudHost) ?> i potwierdź dostęp. SZO samo odczyta Twoje kalendarze i książki adresowe
    i pokaże gotowe ustawienia do poczty dPoczta, telefonu albo programu na komputerze (dla iPhone'a, iPada i Maca profil instalowany jednym dotknięciem).</p>
  <a class="btn btn-<?= $miss['dav'] ? 'primary' : 'outline-primary' ?> btn-sm" href="<?= APP_URL ?>/kalendarz-kontakty"><i class="bi bi-cloud-check me-1" aria-hidden="true"></i>Zaloguj się do chmury <?= h($cloudHost) ?></a>
</div></div>
<h2 class="h6 fw-semibold mt-4 mb-2"><i class="bi bi-arrow-repeat me-2" aria-hidden="true"></i>Kontakty i wydarzenia CRM w chmurze</h2>
<div class="card shadow-sm" style="max-width:640px"><div class="card-body">
  <p class="small mb-2">CRM zapisuje w Twojej chmurze <?= h($cloudHost) ?> książkę adresową <strong>„<?= h(CrmCloudSync::AB_NAME) ?>”</strong> (aktywne kontakty CRM)
    oraz Twoje wydarzenia z CRM w kalendarzu <strong>„<?= h(CrmCloudSync::CALENDARS[CrmCloudSync::calendarUri()][0]) ?>”</strong>.
    Kalendarz zobaczysz w poczcie dPoczta (gdy kalendarz z chmury jest tam podpięty na stronie „Kalendarz i kontakty z chmury”), w telefonie i w programach połączonych z chmurą.
    Książkę adresową zobaczysz w telefonie, w Thunderbirdzie i w poczcie poczta.feer.org.pl, ale nie w dPoczcie, bo dPoczta nie pobiera kontaktów z chmury. Zmieniaj je w CRM: ręczne zmiany w chmurze nadpisze następna synchronizacja.</p>
  <p class="small mb-2" role="status"><strong>Stan:</strong>
  <?php if (!$syncOn): ?>synchronizacja jest wyłączona przez administratora CRM.
  <?php elseif (!empty($sync['last_error'])): ?><?= h(mb_strimwidth((string)$sync['last_error'], 0, 220, '…')) ?>
  <?php elseif (!empty($sync['last_ok_at'])): ?>zsynchronizowano <?= h($syncAt($sync['last_ok_at'])) ?> (<?= (int)$sync['contacts'] ?> kontaktów, <?= (int)$sync['events'] ?> wydarzeń).
  <?php else: ?>czeka na pierwszą synchronizację (w ciągu 15 minut).
  <?php endif; ?></p>
  <?php if ($syncOn): ?>
  <form method="post" class="m-0">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="action" value="cloud_sync">
    <button type="submit" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Synchronizuj teraz</button>
  </form>
  <?php endif; ?>
</div></div>
<?php if (crm_can('settings', 'write')): ?>
<p class="small mt-3 mb-0" style="max-width:640px">
  <i class="bi bi-plug me-1" aria-hidden="true"></i>Połączenia poczty i kalendarza innych osób odepniesz w
  <a href="<?= APP_URL ?>/crm/settings/connections.php">Ustawienia → Połączenia poczty i kalendarza</a>.
</p>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer_crm.php'; ?>
