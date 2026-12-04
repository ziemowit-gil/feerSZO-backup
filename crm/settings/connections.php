<?php
/**
 * crm/settings/connections.php — „Połączenia poczty i kalendarza”: wymuś ponowne połączenie poczty i CalDAV.
 *
 * Lista osób z zapamiętanym połączeniem: hasło do własnej skrzynki dPoczta (wysyłka z CRM, Moja skrzynka) i kalendarz
 * z chmury podpięty w dPoczcie (CalDAV, /kalendarz-kontakty). Przycisk „Wymuś ponowne połączenie” odpina oba
 * (crm/includes/connReset.php) dla jednej osoby albo dla wszystkich; wiadomości i wydarzenia zostają.
 * SZO nie synchronizuje skrzynki ani kalendarza w tle, więc nie ma czego uruchomić od razu: osoba łączy się od nowa
 * przy najbliższej wysyłce z własnej skrzynki i po najbliższym zalogowaniu (okienko „Podepnij kalendarz”).
 *
 * Uprawnienia: crm_require('settings','write'). CSRF, potwierdzenie przed wysłaniem, wpis audit_log, komunikat flash.
 * WCAG: tabela z nagłówkami i podpisem, stan opisany tekstem (nie kolorem), przyciski z nazwą osoby w aria-label,
 * kolory tekstu o kontraście co najmniej 4,5:1.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/modules/audit_logs/logic/audit_logs.php';
require_once dirname(__DIR__) . '/includes/connReset.php';

require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
crm_migrate();
crm_require('settings', 'write');

$PAGE_TITLE = 'CRM — Połączenia poczty i kalendarza';
$self = APP_URL . '/crm/settings/connections.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $target = (string)($_POST['user'] ?? '');
    $ids = $target === 'all' ? array_column(crm_conn_list(), 'id') : [(int)$target];
    $ids = array_values(array_filter($ids, fn($i) => $i > 0));
    if (!$ids) {
        flash_set('warning', 'Nie wybrano osoby.');
        header('Location: ' . $self); exit;
    }
    $mail = $dav = 0;
    $done = [];
    foreach ($ids as $id) {
        try {
            $r = crm_conn_reset($id);
        } catch (\Throwable $e) {
            error_log('[crm connections] reset ' . $id . ': ' . $e->getMessage());
            flash_set('danger', 'Nie udało się odpiąć połączeń: ' . $e->getMessage());
            header('Location: ' . $self); exit;
        }
        $mail += (int)$r['mail'];
        $dav  += (int)$r['dav'];
        if ($r['mail'] || $r['dav']) $done[] = ['user_id' => $id, 'mail' => $r['mail'], 'dav' => $r['dav']];
    }
    audit_log('crm_conn_reset', [
        'target' => $target === 'all' ? 'all' : (int)$target,
        'mail'   => $mail,
        'caldav' => $dav,
        'users'  => $done,
    ]);
    if ($mail + $dav === 0) {
        flash_set('info', 'Nie było czego odpinać: ' . ($target === 'all' ? 'nikt nie ma' : 'ta osoba nie ma') . ' zapamiętanego połączenia poczty ani kalendarza.');
    } else {
        $many = $target === 'all';
        flash_set('success', 'Odpięto połączenia. Poczta: ' . $mail . ', kalendarz CalDAV: ' . $dav . '. '
            . ($many ? 'Osoby z odpiętym połączeniem przy najbliższej wysyłce z własnej skrzynki podadzą' : 'Ta osoba przy najbliższej wysyłce z własnej skrzynki poda')
            . ' hasło do poczty ponownie (CRM → Moja skrzynka), a po najbliższym zalogowaniu ' . ($many ? 'zobaczą' : 'zobaczy')
            . ' prośbę o ponowne podpięcie kalendarza. Wiadomości i wydarzenia zostały bez zmian.');
    }
    header('Location: ' . $self); exit;
}

$list = crm_conn_list();
$mailLabel = [
    ''            => 'brak',
    'ok'          => 'połączona',
    'changed'     => 'odpięta, czeka na nowe hasło',
    'auth_failed' => 'serwer odrzucił hasło',
];
$davLabel = [
    ''          => 'brak',
    'connected' => 'podpięty w dPoczcie',
    'cloud'     => 'połączony z chmurą',
    'dismissed' => 'oznaczony jako podpięty',
];
$fmt = static fn(string $d): string => $d !== '' ? date('d.m.Y H:i', strtotime($d)) : '';

include __DIR__ . '/../includes/header_crm.php';
?>

<?php require_once __DIR__ . '/_nav.php'; ?>

<nav aria-label="Ścieżka nawigacji" class="mb-2">
  <ol class="breadcrumb mb-0" style="font-size:.82rem">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/index.php"><i class="bi bi-diagram-2-fill me-1" style="color:var(--crm-primary)" aria-hidden="true"></i>CRM</a></li>
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/settings/">Ustawienia</a></li>
    <li class="breadcrumb-item active" aria-current="page">Połączenia poczty i kalendarza</li>
  </ol>
</nav>

<h1 class="fw-bold mb-3" style="font-size:1.25rem">
  <i class="bi bi-plug-fill me-2" style="color:var(--crm-primary)" aria-hidden="true"></i>Połączenia poczty i kalendarza
</h1>

<?= flash_html() ?>

<style>
.cc-muted { color:#4B5563; }                 /* 7,6:1 na białym */
.cc-state { display:inline-block; font-size:.78rem; font-weight:600; padding:.1rem .45rem; border-radius:4px; border:1px solid currentColor; }
.cc-ok   { color:#14532D; background:#F0FDF4; } /* 9,5:1 */
.cc-warn { color:#7C2D12; background:#FFF7ED; } /* 8,9:1 */
.cc-none { color:#374151; background:#F9FAFB; } /* 10:1 */
</style>

<div class="card mb-3">
  <div class="card-body">
    <div class="crm-section-title">Wymuś ponowne połączenie</div>
    <p class="small mb-2">Odpina zapamiętane połączenie <strong>poczty</strong> (hasło do własnej skrzynki dPoczta, z której CRM wysyła wiadomości)
      i <strong>kalendarza CalDAV</strong> z chmury podpiętego w dPoczcie. Wiadomości i wydarzenia zostają.</p>
    <ul class="small mb-2">
      <li>Poczta: zapisane hasło jest usuwane. Do czasu podania nowego hasła w CRM → Moja skrzynka wiadomości „z mojej skrzynki” nie wychodzą (nie wyjdą też z innego konta).</li>
      <li>Kalendarz: po najbliższym zalogowaniu osoba zobaczy prośbę o ponowne podpięcie kalendarza i połączy się od nowa w „Kalendarz i kontakty z chmury”.</li>
    </ul>
    <p class="small cc-muted mb-3">SZO nie synchronizuje skrzynki ani kalendarza w tle, więc nie ma synchronizacji do uruchomienia od razu.
      Hasła aplikacji wpisane już w urządzeniach są w chmurze: unieważnia je właściciel konta w ustawieniach chmury (Bezpieczeństwo → Urządzenia i sesje).</p>

    <?php if ($list): ?>
    <form method="post" class="cc-reset" data-confirm="Odpiąć połączenia poczty i kalendarza CalDAV u wszystkich osób z listy (<?= count($list) ?>)? Każda z nich będzie musiała połączyć się od nowa.">
      <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="user" value="all">
      <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-plug me-1" aria-hidden="true"></i>Wymuś ponowne połączenie u wszystkich</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-body">
    <?php if (!$list): ?>
      <p class="mb-0" role="status">Nikt nie ma teraz zapamiętanego połączenia poczty ani kalendarza.</p>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
        <caption class="cc-muted small">Osoby z zapamiętanym połączeniem poczty albo kalendarza (<?= count($list) ?>)</caption>
        <thead><tr>
          <th scope="col">Osoba</th>
          <th scope="col">Poczta (Moja skrzynka)</th>
          <th scope="col">Kalendarz CalDAV</th>
          <th scope="col"><span class="visually-hidden">Akcje</span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($list as $r):
            $name = $r['name'] !== '' ? $r['name'] : ('Konto #' . $r['id']);
            $mc = $r['mail'] === 'ok' ? 'cc-ok' : ($r['mail'] === '' ? 'cc-none' : 'cc-warn');
            $dc = $r['dav'] === '' ? 'cc-none' : 'cc-ok';
            $hasAny = $r['mail'] === 'ok' || $r['mail'] === 'auth_failed' || $r['dav'] !== ''; ?>
          <tr>
            <th scope="row" class="fw-semibold"><?= h($name) ?><?php if ($r['email'] !== ''): ?><div class="small cc-muted fw-normal"><?= h($r['email']) ?></div><?php endif; ?></th>
            <td><span class="cc-state <?= $mc ?>"><?= h($mailLabel[$r['mail']] ?? $r['mail']) ?></span>
              <?php if ($r['mail_at'] !== ''): ?><div class="small cc-muted"><?= h($fmt($r['mail_at'])) ?></div><?php endif; ?></td>
            <td><span class="cc-state <?= $dc ?>"><?= h($davLabel[$r['dav']] ?? $r['dav']) ?></span>
              <?php if ($r['dav_at'] !== ''): ?><div class="small cc-muted"><?= h($fmt($r['dav_at'])) ?></div><?php endif; ?></td>
            <td class="text-end">
              <?php if ($hasAny): ?>
              <form method="post" class="cc-reset m-0" data-confirm="<?= h('Odpiąć połączenia poczty i kalendarza CalDAV: ' . $name . '? Ta osoba będzie musiała połączyć się od nowa.') ?>">
                <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="user" value="<?= (int)$r['id'] ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="<?= h('Wymuś ponowne połączenie: ' . $name) ?>"><i class="bi bi-plug me-1" aria-hidden="true"></i>Wymuś ponowne połączenie</button>
              </form>
              <?php else: ?>
              <span class="small cc-muted">Już odpięte</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<script>
document.querySelectorAll('form.cc-reset').forEach(function (f) {
  f.addEventListener('submit', function (e) {
    if (!confirm(f.getAttribute('data-confirm') || 'Na pewno?')) e.preventDefault();
  });
});
</script>

<?php require_once __DIR__ . '/_nav_end.php'; ?>
<?php include __DIR__ . '/../includes/footer_crm.php'; ?>
