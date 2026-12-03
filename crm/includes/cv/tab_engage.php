<?php
/**
 * crm/includes/cv/tab_engage.php — Zakładka „Zaangażowanie" kartoteki kontaktu (działania i wolontariat).
 *
 * Wydzielone z crm/contact/view.php: plik miał 3562 wiersze i każda zmiana
 * w jednej zakładce wymagała przewijania przez wszystkie pozostałe.
 *
 * Włączany przez include w zakresie crm/contact/view.php — korzysta z jego
 * zmiennych ($contact, $id, $crm_can_write, ...). Nie wywołuj samodzielnie.
 */
if (!isset($contact)) { http_response_code(400); exit; }
?>
      <!-- ZAKŁADKA: Zaangażowanie (działania + wolontariat) -->
      <div class="tab-pane fade" id="cv-tab-engage" role="tabpanel"
           aria-labelledby="cv-tab-engage-btn" tabindex="0">

        <!-- Działania powiązane -->
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-calendar-event cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Działania</h2>
            <div class="cv-shead__aside">
              <a href="<?= APP_URL ?>/strategy/actions/index.php" class="cv-meta" style="text-decoration:none">Wszystkie</a>
            </div>
          </div>
          <?= _cv_action_links_html($contact_actions, $id, $crm_can_write, $available_actions, !empty($all_actions_raw)) ?>
        </div></div>

        <!-- Wskaźniki rezultatu (crm/outcomes.php) -->
        <?php
        require_once dirname(__DIR__, 3) . '/includes/crm_outcomes.php';
        crm_outcomes_migrate();
        $_oc_meas = db_all("SELECT m.*, i.name AS ind_name, i.unit FROM crm_outcome_measures m JOIN crm_outcome_indicators i ON i.id=m.indicator_id
                             WHERE m.contact_id=? ORDER BY i.name, m.measured_at DESC, m.id DESC", [(int)$id]);
        $_oc_inds = db_all("SELECT id, name, unit, scale_min, scale_max FROM crm_outcome_indicators WHERE is_active=1 ORDER BY name");
        if ($_oc_meas || $_oc_inds):
        ?>
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-graph-up-arrow cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Wskaźniki rezultatu</h2>
            <div class="cv-shead__aside"><a href="<?= APP_URL ?>/crm/outcomes.php" class="cv-meta" style="text-decoration:none">Efekty</a></div>
          </div>
          <?php if ($_oc_meas): ?>
          <ul class="list-unstyled small mb-2">
            <?php foreach ($_oc_meas as $_m): ?>
            <li class="d-flex align-items-center gap-2 py-1 border-bottom">
              <a href="<?= APP_URL ?>/crm/outcomes.php?id=<?= (int)$_m['indicator_id'] ?>" class="flex-grow-1 text-truncate"><?= h($_m['ind_name']) ?></a>
              <span class="cv-meta"><?= h(CRM_OUTCOME_PHASES[$_m['phase']] ?? $_m['phase']) ?> · <?= h(date('d.m.Y', strtotime((string)$_m['measured_at']))) ?></span>
              <b><?= h(crm_outcome_num((float)$_m['value'], 2)) ?><?= $_m['unit'] !== '' ? ' ' . h($_m['unit']) : '' ?></b>
              <?php if ($crm_can_write): ?>
              <form method="post" action="<?= APP_URL ?>/crm/outcomes.php" onsubmit="return confirm('Usunąć ten pomiar?')"><?= csrf_field() ?>
                <input type="hidden" name="_op" value="del_measure"><input type="hidden" name="measure_id" value="<?= (int)$_m['id'] ?>"><input type="hidden" name="back" value="contact">
                <button class="btn btn-link btn-sm p-0 text-body-secondary" aria-label="Usuń pomiar <?= h($_m['ind_name']) ?> z <?= h(date('d.m.Y', strtotime((string)$_m['measured_at']))) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button></form>
              <?php endif; ?>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php else: ?><p class="cv-meta mb-2">Brak pomiarów.</p><?php endif; ?>
          <?php if ($crm_can_write && $_oc_inds): ?>
          <form method="post" action="<?= APP_URL ?>/crm/outcomes.php" class="row g-2 align-items-end">
            <?= csrf_field() ?><input type="hidden" name="_op" value="measure"><input type="hidden" name="contact_id" value="<?= (int)$id ?>">
            <div class="col-12 col-md-5"><label class="form-label small mb-0" for="oc_ind">Wskaźnik</label>
              <select class="form-select form-select-sm" id="oc_ind" name="id"><?php foreach ($_oc_inds as $_i): ?><option value="<?= (int)$_i['id'] ?>"><?= h($_i['name']) ?><?= $_i['scale_min'] !== null && $_i['scale_max'] !== null ? ' (' . h(crm_outcome_num((float)$_i['scale_min'])) . '–' . h(crm_outcome_num((float)$_i['scale_max'])) . ')' : '' ?></option><?php endforeach; ?></select></div>
            <div class="col-4 col-md-2"><label class="form-label small mb-0" for="oc_ph">Etap</label>
              <select class="form-select form-select-sm" id="oc_ph" name="phase"><?php foreach (CRM_OUTCOME_PHASES as $_k => $_l): ?><option value="<?= h($_k) ?>"><?= h($_l) ?></option><?php endforeach; ?></select></div>
            <div class="col-4 col-md-2"><label class="form-label small mb-0" for="oc_val">Wynik</label>
              <input class="form-control form-control-sm" id="oc_val" name="value" inputmode="decimal" required></div>
            <div class="col-4 col-md-3"><label class="form-label small mb-0" for="oc_dt">Data</label>
              <input type="date" class="form-control form-control-sm" id="oc_dt" name="measured_at" value="<?= date('Y-m-d') ?>"></div>
            <div class="col-12"><button class="btn btn-sm btn-crm-outline">Dodaj pomiar</button></div>
          </form>
          <?php endif; ?>
        </div></div>
        <?php endif; ?>

        <!-- Wolontariat -->
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-people-fill cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Wolontariat</h2>
            <div class="cv-shead__aside">
              <a href="<?= APP_URL ?>/contracts/wolontariat/list.php" class="cv-meta" style="text-decoration:none">Wszystkie</a>
            </div>
          </div>
          <?php if (!($contact['email'] ?? '')): ?>
          <p class="cv-meta mb-0">Brak e-mail — nie można dopasować.</p>
          <?php else: ?>

          <!-- Rekrutacje -->
          <?php if ($volunteer_recruitments):
            $app_statuses = [
              'new'=>['label'=>'Nowa','color'=>'#1D4ED8'],'reviewing'=>['label'=>'W ocenie','color'=>'#B45309'],
              'interview'=>['label'=>'Rozmowa','color'=>'#7F2B8B'],'accepted'=>['label'=>'Przyjęta','color'=>'#2E844A'],
              'rejected'=>['label'=>'Odrzucona','color'=>'#DC2626'],'withdrawn'=>['label'=>'Wycofana','color'=>'#5E6470'],
            ];
            foreach ($volunteer_recruitments as $app):
              $ast = $app_statuses[$app['status']] ?? ['label'=>$app['status'],'color'=>'#5E6470'];
          ?>
          <div class="d-flex align-items-start gap-2 p-2 border rounded mb-1" style="font-size:.86rem">
            <i class="bi bi-person-check mt-1 flex-shrink-0" style="color:<?= h($ast['color']) ?>" aria-hidden="true"></i>
            <div class="flex-grow-1 overflow-hidden">
              <a href="<?= APP_URL ?>/contracts/rekrutacja/view.php?id=<?= (int)$app['offer_id'] ?>"
                 class="fw-semibold text-dark text-decoration-none d-block text-truncate">
                <?= h($app['offer_title'] ?: '—') ?>
              </a>
              <div class="cv-meta">
                <span style="color:<?= h($ast['color']) ?>;font-weight:600"><?= h($ast['label']) ?></span>
                <?php if ($app['created_at']): ?> · <?= date('d.m.Y', strtotime($app['created_at'])) ?><?php endif; ?>
              </div>
            </div>
          </div>
          <?php endforeach;
          else: ?><p class="cv-meta mb-1">Brak rekrutacji.</p><?php endif; ?>

          <!-- Umowy wolontariackie -->
          <div class="border-top pt-2 mt-2">
            <?php if ($volunteer_contracts):
              foreach ($volunteer_contracts as $wol):
                $wst = contractStatusCfg($wol['status']); // słownik umowy_statusy
            ?>
            <div class="d-flex align-items-start gap-2 p-2 border rounded mb-1" style="font-size:.86rem">
              <i class="bi bi-file-earmark-text mt-1 flex-shrink-0" style="color:<?= h($wst['color']) ?>" aria-hidden="true"></i>
              <div class="flex-grow-1 overflow-hidden">
                <a href="<?= APP_URL ?>/contracts/wolontariat/view.php?id=<?= (int)$wol['id'] ?>"
                   class="fw-semibold text-dark text-decoration-none d-block text-truncate">
                  <?= h($wol['numer_umowy'] ?: '#' . $wol['id']) ?>
                </a>
                <div class="cv-meta">
                  <span style="color:<?= h($wst['color']) ?>;font-weight:600"><?= h($wst['label']) ?></span>
                  <?php if ($wol['data_od']): ?> · <?= date('d.m.Y', strtotime($wol['data_od'])) ?><?php endif; ?>
                </div>
              </div>
            </div>
            <?php endforeach;
            else: ?><p class="cv-meta mb-0">Brak umów wolontariackich.</p><?php endif; ?>
          </div>
          <?php endif; ?>
        </div></div>

              <!-- Ścieżki komunikacji (Mautic): otwarcia, kliknięcia, formularze, tagi -->
        <?php
          require_once dirname(__DIR__, 3) . '/includes/mautic_paths.php';
          $_mtc_events = [];
          try { $_mtc_events = mautic_events_for_contact((int)$id, 15); } catch (\Throwable $e) {}
        ?>
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-signpost-split cv-shead__icon" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Ścieżki komunikacji (Mautic)</h2>
            <div class="cv-shead__aside">
              <a href="<?= APP_URL ?>/crm/paths.php" class="cv-meta" style="text-decoration:none">Ścieżki</a>
            </div>
          </div>
          <?php if (!$_mtc_events): ?>
          <p class="cv-meta mb-0">Brak zdarzeń z Mautica dla tej osoby.</p>
          <?php else: ?>
          <ul class="list-unstyled mb-0" style="font-size:.86rem">
            <?php foreach ($_mtc_events as $_ev): ?>
            <li class="d-flex gap-2 py-1 border-bottom">
              <i class="bi <?= h(MAUTIC_EVENT_ICONS[$_ev['kind']] ?? 'bi-dot') ?> mt-1" aria-hidden="true"></i>
              <div class="flex-grow-1 overflow-hidden">
                <div class="text-truncate"><?= h((string)$_ev['title']) ?></div>
                <div class="cv-meta"><?= h(date('d.m.Y H:i', strtotime((string)$_ev['occurred_at']))) ?>
                  <?php if (!empty($_ev['url'])): ?> · <span class="text-break"><?= h(mb_strimwidth((string)$_ev['url'], 0, 70, '…')) ?></span><?php endif; ?></div>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </div></div>

</div>
