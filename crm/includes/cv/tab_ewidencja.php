<?php
/**
 * crm/includes/cv/tab_ewidencja.php — zakładka „Ewidencja IS” kartoteki kontaktu (2026-12-04).
 * Karta uczestnika z Ewidencji TI (konta.php w trybie CRM): te same dane i czynności co w TI. Rodzic / opiekun prawny
 * przełącza się między swoim kontem a kontami dzieci i osób pod opieką (relacje w „Powiązanych kartotekach”).
 * Włączany w crm/contact/view.php; potrzebuje $id, $_cv_ewid_accs, $_cv_ewid_prof.
 */
if (!isset($id, $_cv_ewid_accs)) { http_response_code(400); exit; }
$_ew_cur = (int)($_GET['ewid'] ?? 0);
if (!isset($_cv_ewid_accs[$_ew_cur])) $_ew_cur = (int)array_key_first($_cv_ewid_accs);
$_ew_ptab = preg_replace('/[^a-z]/', '', (string)($_GET['ptab'] ?? ''));
?>
      <div class="tab-pane fade" id="cv-tab-ewidencja" role="tabpanel" aria-labelledby="cv-tab-ewidencja-btn" tabindex="0">
        <?php $_ew_msg = $_SESSION['crm_ewid_msg'] ?? null; unset($_SESSION['crm_ewid_msg']);
        if ($_ew_msg): $_ew_err = in_array($_ew_msg['type'], ['danger', 'error'], true); ?>
        <div id="cvEwidMsg" class="alert <?= $_ew_err ? 'alert-danger' : ($_ew_msg['type'] === 'warning' ? 'alert-warning' : 'alert-success') ?> d-flex gap-2 align-items-start" role="<?= $_ew_err ? 'alert' : 'status' ?>" tabindex="-1">
          <i class="bi <?= $_ew_err ? 'bi-x-circle-fill' : 'bi-check-circle-fill' ?>" aria-hidden="true"></i>
          <div class="flex-grow-1"><span class="visually-hidden"><?= $_ew_err ? 'Błąd: ' : 'Gotowe: ' ?></span><?= h((string)$_ew_msg['msg']) ?></div>
          <button type="button" class="btn-close" aria-label="Zamknij komunikat" onclick="this.parentNode.remove()"></button>
        </div>
        <script>
        /* Po akcji: otwórz zakładkę i przenieś fokus na komunikat, żeby czytnik ekranu go odczytał */
        document.addEventListener('DOMContentLoaded', function () {
          var b = document.getElementById('cv-tab-ewidencja-btn'), m = document.getElementById('cvEwidMsg');
          if (b && window.bootstrap) bootstrap.Tab.getOrCreateInstance(b).show();
          if (m) setTimeout(function () { m.focus(); m.scrollIntoView({block: 'center'}); }, 200);
        });
        </script>
        <?php endif; ?>
        <?php if (count($_cv_ewid_accs) > 1): ?>
        <nav class="cv-ewid-switch mb-3" aria-label="Konto uczestnika">
          <span class="cv-meta me-1">Konto:</span>
          <?php foreach ($_cv_ewid_accs as $_a): $_on = (int)$_a['id'] === $_ew_cur; ?>
          <a class="btn btn-sm <?= $_on ? 'btn-crm' : 'btn-crm-outline' ?>" href="<?= h(crm_ewidencja_url($id, (int)$_a['id'])) ?>"<?= $_on ? ' aria-current="page"' : '' ?>>
            <i class="bi <?= $_a['ward'] !== '' ? 'bi-person-hearts' : 'bi-person' ?> me-1" aria-hidden="true"></i><?= h($_a['client_name']) ?><?php if ($_a['ward'] !== ''): ?><span class="cv-ewid-sub"> · podopieczny</span><?php endif; ?><?php if (!$_a['active']): ?><span class="cv-ewid-sub"> · konto nieaktywne</span><?php endif; ?>
          </a>
          <?php endforeach; ?>
        </nav>
        <?php endif; ?>
        <?php if (!$_cv_ewid_prof): ?>
        <p class="cv-meta">Kartę uczestnika z Ewidencji widzi i zmienia kierownik lub zastępca instytucji szkoleniowej.</p>
        <?php else: ?>
        <div class="cv-ewid"><?= crm_ewidencja_render($_cv_ewid_prof, $id, $_ew_cur, $_ew_ptab) ?></div>
        <?php endif; ?>

        <?php /* Zgody z TI (te same co „Zgody” w panelu kursanta i rodzica): zapis, umowa, regulaminy, dokumenty do akceptacji */
          require_once dirname(__DIR__, 3) . '/modules/ti_consents/logic/tiConsents.php';
          $_ew_zg = [];
          try { $_ew_zg = TiConsents::forClient((int)$_cv_ewid_accs[$_ew_cur]['client_id'], $_ew_cur); } catch (\Throwable $e) { error_log('[crm_ewidencja zgody] ' . $e->getMessage()); }
          $_ew_st = ['granted' => ['bi-check-circle-fill', '#1E7A3C'], 'none' => ['bi-dash-circle', '#5B6472'], 'declined' => ['bi-x-circle-fill', '#B42318'], 'pending' => ['bi-hourglass-split', '#8A5300']]; ?>
        <div class="cv-panel mt-3" data-panel-key="ewidencja:zgody"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-shield-check cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Zgody: <?= h($_cv_ewid_accs[$_ew_cur]['client_name']) ?></h2>
          </div>
          <?php if (!$_ew_zg): ?>
          <p class="cv-meta mb-0">Nie ma jeszcze zapisanych zgód ani akceptacji. Pojawią się po zapisie na zajęcia, zawarciu umowy albo akceptacji regulaminu.</p>
          <?php else: foreach ($_ew_zg as $gi => $g): ?>
          <section class="cv-ewid-zg" aria-labelledby="ewZg<?= (int)$gi ?>">
            <h3 class="h6 fw-semibold mb-1 mt-2" id="ewZg<?= (int)$gi ?>"><i class="bi bi-<?= h($g['icon']) ?> me-1" aria-hidden="true"></i><?= h($g['title']) ?><?php if ($g['subtitle'] !== ''): ?> <span class="cv-meta fw-normal">· <?= h($g['subtitle']) ?></span><?php endif; ?></h3>
            <ul class="list-unstyled mb-0">
              <?php foreach ($g['items'] as $it): [$ic, $col] = $_ew_st[$it['state']] ?? $_ew_st['none']; ?>
              <li class="cv-ewid-zg-row">
                <i class="bi <?= $ic ?>" style="color:<?= $col ?>" aria-hidden="true"></i>
                <span class="flex-grow-1"><?= h($it['text']) ?><?php if ($it['hint'] !== ''): ?><span class="d-block cv-meta"><?= h($it['hint']) ?></span><?php endif; ?></span>
                <span class="text-end fw-semibold" style="color:<?= $col ?>"><?= h(TiConsents::STATE_LABELS[$it['state']] ?? $it['state']) ?><?php if ($it['date'] !== '' || $it['by'] !== ''): ?><span class="d-block cv-meta fw-normal"><?= h(trim($it['date'] . ($it['by'] !== '' ? ' · ' . $it['by'] : ''), ' ·')) ?></span><?php endif; ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
          </section>
          <?php endforeach; endif; ?>
        </div></div>
      </div>
<style>
.cv-ewid-zg-row { display:flex; align-items:flex-start; gap:.6rem; padding:.45rem 0; border-top:1px solid var(--crm-border, #DDE1E6); font-size:.88rem; }
.cv-ewid-zg-row > .bi { margin-top:.15rem; }
.cv-ewid-switch { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; }
.cv-ewid-sub { font-weight:400; }
.cv-ewid #detail-panel { box-shadow:none !important; border:1px solid var(--crm-border, #DDE1E6) !important; }
</style>
