<?php
/**
 * crm/paths.php — Ścieżki komunikacji (kampanie Mautica) z poziomu CRM.
 *
 * Scenariusz ścieżki (np. 3 maile po zapisie na newsletter, „kliknął link o wolontariacie
 * → tag + zadanie dla koordynatora”) buduje się w Mauticu. Tu: zapisywanie ludzi z SZO
 * do ścieżki (grupa, tag), historia zapisów i konfiguracja połączenia/webhooka.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm_perms.php';
require_once dirname(__DIR__) . '/includes/mautic_paths.php';

require_login();
crm_require('campaigns', 'read');
mautic_paths_migrate();

$PAGE_TITLE = 'Ścieżki komunikacji';
$self       = APP_URL . '/crm/paths.php';
$can_write  = crm_can('campaigns', 'write');
$can_admin  = crm_can('settings', 'write') || is_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['_op'] ?? '');
    if ($op === 'config' && $can_admin) {
        mautic_cfg_save((string)($_POST['url'] ?? ''), (string)($_POST['user'] ?? ''),
                        (string)($_POST['pass'] ?? ''), (string)($_POST['webhook_secret'] ?? ''));
        flash_set('success', 'Zapisano połączenie z Mautikiem.');
    } elseif ($op === 'enroll' && $can_write) {
        $type   = ($_POST['type'] ?? '') === 'segment' ? 'segment' : 'campaign';
        $target = (int)($_POST['target_id'] ?? 0);
        $kind   = ($_POST['source_kind'] ?? '') === 'tag' ? 'tag' : 'group';
        $value  = trim((string)($_POST[$kind === 'tag' ? 'tag' : 'group_id'] ?? ''));
        if (!$target || $value === '') {
            flash_set('danger', 'Wybierz ścieżkę i źródło (grupę albo tag).');
        } else {
            @set_time_limit(600);
            $ids = mautic_source_contacts($kind, $value);
            $src = $kind === 'tag' ? 'tag: ' . $value
                 : 'grupa: ' . (string)(crm_one("SELECT name FROM crm_groups WHERE id=?", [(int)$value])['name'] ?? $value);
            $r = mautic_enroll($ids, $type, $target, (string)($_POST['target_name'] ?? ''), $src);
            $msg = "Dopisano {$r['added']} os. Pominięto {$r['skipped']} (bez e-maila, wypisani albo bez dostępu).";
            if ($r['failed']) $msg .= " Błędy: {$r['failed']} — " . implode('; ', $r['problems']);
            flash_set($r['failed'] ? 'warning' : 'success', $msg);
        }
    }
    header('Location: ' . $self);
    exit;
}

$cfg        = mautic_cfg();
$configured = mautic_configured();
$campaigns  = $configured ? mautic_campaigns() : [];
$segments   = $configured ? mautic_segments() : [];
$api_error  = $campaigns['error'] ?? ($segments['error'] ?? '');
if ($api_error) { $campaigns = []; $segments = []; }
$groups     = crm_all("SELECT g.id, g.name, pg.name AS parent FROM crm_groups g LEFT JOIN crm_groups pg ON pg.id=g.parent_id ORDER BY COALESCE(pg.name, g.name), g.parent_id IS NOT NULL, g.name");
$tags       = crm_all("SELECT tag, COUNT(*) n FROM crm_tags GROUP BY tag ORDER BY tag");
$history    = crm_all("SELECT * FROM mautic_enrollments ORDER BY id DESC LIMIT 20");
foreach ($history as &$_h) $_h['user_name'] = $_h['user_id'] ? (string)(db_one("SELECT name FROM users WHERE id=?", [(int)$_h['user_id']])['name'] ?? '') : '';
unset($_h);
$events_7d  = crm_all("SELECT kind, COUNT(*) n FROM mautic_events WHERE occurred_at >= ? GROUP BY kind", [date('Y-m-d H:i:s', strtotime('-7 days'))]);
$ev_labels  = ['open' => 'otwarcia', 'click' => 'kliknięcia', 'visit' => 'odwiedziny', 'form' => 'formularze', 'tag' => 'nowe tagi'];
$webhook    = rtrim(APP_URL, '/') . '/api/mautic/webhook';

include __DIR__ . '/includes/header_crm.php';
?>
<div class="container-fluid px-0" style="max-width:64rem">
  <h1 class="h5 mb-1"><i class="bi bi-signpost-split me-2" aria-hidden="true"></i>Ścieżki komunikacji</h1>
  <p class="text-body-secondary small mb-3">Serie wiadomości i reakcje na zachowanie odbiorców działają w Mauticu
    (<a href="<?= h($cfg['url']) ?>/s/campaigns" target="_blank" rel="noopener">kampanie Mautica<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>).
    Tu zapisujesz do nich ludzi z kartoteki, a otwarcia, kliknięcia i tagi wracają na kartę kontaktu.</p>
  <?php if (is_admin()): $_camp_off = crm_campaigns_off(); ?>
  <form method="post" action="<?= APP_URL ?>/crm/campaign/toggle.php" class="d-flex flex-wrap align-items-center gap-2 small mb-3 p-2 border rounded">
    <?= csrf_field() ?><input type="hidden" name="off" value="<?= $_camp_off ? '0' : '1' ?>">
    <span class="me-auto"><?= $_camp_off ? '<i class="bi bi-check-circle me-1" aria-hidden="true"></i>Kampanie mailowe w CRM są wyłączone — realizuje je Mautic.' : 'Kampanie mailowe w CRM są nadal włączone (osobna wysyłka newsletterów z SZO).' ?></span>
    <button class="btn btn-sm <?= $_camp_off ? 'btn-outline-secondary' : 'btn-outline-danger' ?>"><?= $_camp_off ? 'Włącz kampanie mailowe w CRM' : 'Wyłącz kampanie mailowe — realizuje je Mautic' ?></button>
  </form>
  <?php endif; ?>
  <?= flash_get() ?>

  <?php if (!$configured): ?>
  <div class="alert alert-warning">Brak połączenia z Mautikiem. <?= $can_admin ? 'Uzupełnij dane poniżej.' : 'Poproś administratora o konfigurację.' ?></div>
  <?php elseif ($api_error): ?>
  <div class="alert alert-danger">Mautic odpowiedział błędem: <?= h($api_error) ?></div>
  <?php endif; ?>

  <?php if ($configured && !$api_error && $can_write): ?>
  <section class="card mb-3" aria-labelledby="p_enroll"><div class="card-body">
    <h2 id="p_enroll" class="h6">Zapisz ludzi do ścieżki</h2>
    <form method="post" class="row g-2 align-items-end" id="p_form"><?= csrf_field() ?>
      <input type="hidden" name="_op" value="enroll">
      <input type="hidden" name="type" id="p_type" value="campaign">
      <input type="hidden" name="target_name" id="p_tname" value="">
      <div class="col-md-5">
        <label for="p_target" class="form-label small mb-1">Ścieżka (kampania) albo segment Mautica</label>
        <select id="p_target" name="target_id" class="form-select form-select-sm" required>
          <option value="">— wybierz —</option>
          <?php if ($campaigns): ?><optgroup label="Kampanie (ścieżki)">
            <?php foreach ($campaigns as $c): ?>
            <option value="<?= (int)$c['id'] ?>" data-type="campaign"><?= h($c['name']) ?><?= $c['published'] ? '' : ' (nieopublikowana)' ?></option>
            <?php endforeach; ?></optgroup><?php endif; ?>
          <?php if ($segments): ?><optgroup label="Segmenty">
            <?php foreach ($segments as $s): ?>
            <option value="<?= (int)$s['id'] ?>" data-type="segment"><?= h($s['name']) ?></option>
            <?php endforeach; ?></optgroup><?php endif; ?>
        </select>
      </div>
      <fieldset class="col-md-7">
        <legend class="form-label small mb-1">Kogo zapisać</legend>
        <div class="d-flex gap-2 flex-wrap">
          <select name="source_kind" id="p_kind" class="form-select form-select-sm w-auto" aria-label="Rodzaj źródła">
            <option value="group">Grupa</option><option value="tag">Tag</option>
          </select>
          <select name="group_id" id="p_group" class="form-select form-select-sm w-auto" aria-label="Grupa">
            <?php foreach ($groups as $g): ?>
            <option value="<?= (int)$g['id'] ?>"><?= h(($g['parent'] ? $g['parent'] . ' › ' : '') . $g['name']) ?></option>
            <?php endforeach; ?>
          </select>
          <select name="tag" id="p_tag" class="form-select form-select-sm w-auto" aria-label="Tag" hidden>
            <?php foreach ($tags as $t): ?>
            <option value="<?= h($t['tag']) ?>"><?= h($t['tag']) ?> (<?= (int)$t['n'] ?>)</option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-primary btn-sm">Zapisz do ścieżki</button>
        </div>
      </fieldset>
      <p class="small text-body-secondary mb-0 mt-2">Pomijamy kontakty bez e-maila i adresy wypisane z wysyłek. Kontakt trafia do Mautica z tagami z SZO; jeśli już tam jest, dane się uzupełniają.</p>
    </form>
  </div></section>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-lg-7">
      <section class="card h-100" aria-labelledby="p_hist"><div class="card-body">
        <h2 id="p_hist" class="h6">Ostatnie zapisy</h2>
        <?php if (!$history): ?><p class="small text-body-secondary mb-0">Jeszcze nikogo nie zapisano.</p><?php else: ?>
        <div class="table-responsive"><table class="table table-sm small mb-0">
          <thead><tr><th scope="col">Kiedy</th><th scope="col">Dokąd</th><th scope="col">Źródło</th><th scope="col" class="text-end">Dopisano</th><th scope="col" class="text-end">Pominięto / błędy</th></tr></thead>
          <tbody><?php foreach ($history as $e): ?>
            <tr><td><?= h(date('d.m.Y H:i', strtotime((string)$e['created_at']))) ?><br><span class="text-body-secondary"><?= h((string)$e['user_name']) ?></span></td>
              <td><?= $e['target_type'] === 'segment' ? 'segment' : 'ścieżka' ?>: <?= h((string)($e['target_name'] ?: '#' . $e['target_id'])) ?></td>
              <td><?= h((string)$e['source']) ?></td>
              <td class="text-end"><?= (int)$e['added'] ?></td>
              <td class="text-end"><?= (int)$e['skipped'] ?> / <?= (int)$e['failed'] ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
      </div></section>
    </div>
    <div class="col-lg-5">
      <section class="card h-100" aria-labelledby="p_ev"><div class="card-body">
        <h2 id="p_ev" class="h6">Z Mautica w ostatnich 7 dniach</h2>
        <?php if (!$events_7d): ?>
        <p class="small text-body-secondary mb-0">Brak zdarzeń. Sprawdź, czy webhook jest ustawiony w Mauticu.</p>
        <?php else: ?><ul class="list-unstyled small mb-0">
          <?php foreach ($events_7d as $e): ?><li><strong><?= (int)$e['n'] ?></strong> <?= h($ev_labels[$e['kind']] ?? $e['kind']) ?></li><?php endforeach; ?>
        </ul><?php endif; ?>
      </div></section>
    </div>
  </div>

  <?php if ($can_admin): ?>
  <section class="card mt-3" aria-labelledby="p_cfg"><div class="card-body">
    <h2 id="p_cfg" class="h6">Połączenie z Mautikiem</h2>
    <form method="post" class="row g-2" autocomplete="off"><?= csrf_field() ?>
      <input type="hidden" name="_op" value="config">
      <div class="col-md-6"><label for="c_url" class="form-label small mb-1">Adres Mautica</label>
        <input id="c_url" name="url" class="form-control form-control-sm" value="<?= h($cfg['url']) ?>"></div>
      <div class="col-md-6"><label for="c_user" class="form-label small mb-1">Użytkownik API (Basic Auth)</label>
        <input id="c_user" name="user" class="form-control form-control-sm" value="<?= h($cfg['user']) ?>"></div>
      <div class="col-md-6"><label for="c_pass" class="form-label small mb-1">Hasło API <?= $cfg['pass'] !== '' ? '(zapisane — wpisz, by zmienić)' : '' ?></label>
        <input id="c_pass" name="pass" type="password" class="form-control form-control-sm" autocomplete="new-password"></div>
      <div class="col-md-6"><label for="c_ws" class="form-label small mb-1">Sekret webhooka <?= $cfg['webhook_secret'] !== '' ? '(zapisany — wpisz, by zmienić)' : '' ?></label>
        <input id="c_ws" name="webhook_secret" type="password" class="form-control form-control-sm" autocomplete="new-password"></div>
      <div class="col-12"><button class="btn btn-outline-primary btn-sm">Zapisz</button></div>
    </form>
    <details class="mt-3 small"><summary>Jak ustawić Mautica</summary>
      <ol class="mt-2 mb-0">
        <li>Mautic → Ustawienia → Konfiguracja → API: włącz API i uwierzytelnianie HTTP Basic. Załóż osobnego użytkownika z rolą do kontaktów, kampanii i segmentów.</li>
        <li>Mautic → Ustawienia → Webhooki → Nowy: adres <code><?= h($webhook) ?></code>, zdarzenia: otwarcie e-maila, odwiedziny strony, wysłanie formularza, aktualizacja kontaktu. Sekret z Mautica wpisz wyżej.</li>
        <li>Ścieżkę buduj w kampanii Mautica: źródło „segment”, akcje „wyślij e-mail”, warunek „kliknął link w e-mailu”, akcja „zmień tagi”. Powiadomienie koordynatora: akcja „SZO: utwórz zadanie” z wtyczki FeerCampaignBundle.</li>
      </ol>
    </details>
  </div></section>
  <?php endif; ?>
</div>
<script>
(function () {
  var t = document.getElementById('p_target'); if (!t) return;
  t.addEventListener('change', function () {
    var o = t.options[t.selectedIndex];
    document.getElementById('p_type').value = o.dataset.type || 'campaign';
    document.getElementById('p_tname').value = o.value ? o.textContent.trim() : '';
  });
  var k = document.getElementById('p_kind');
  k.addEventListener('change', function () {
    document.getElementById('p_group').hidden = k.value !== 'group';
    document.getElementById('p_tag').hidden = k.value !== 'tag';
  });
})();
</script>
<?php include __DIR__ . '/includes/footer_crm.php'; ?>
