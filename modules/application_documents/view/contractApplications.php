<?php
/**
 * modules/application_documents/view/contractApplications.php — sekcja „Wnioski i zmiany danych” na karcie umowy (tylko admin).
 * Lista wniosków osoby (także złożonych z urzędu): przypięte do tej umowy albo złożone z konta SZO o adresie z umowy.
 * Podgląd: szczegóły w admin/application.php, druk wniosku, PDF, potwierdzenie UPZ, przesyłka w EZD.
 *
 * Użycie: echo appDocsContractPanelHtml('wolontariat', $id, (string)$row['email']);
 */
require_once dirname(__DIR__) . '/logic/applicationDocuments.php';

function appDocsContractPanelHtml(string $type, int $contractId, string $email): string {
    if (!function_exists('is_admin') || !is_admin()) return '';
    if (function_exists('_applications_init')) _applications_init();
    appDocsMigrateUpz();
    $email = strtolower(trim($email));
    $apps = db_all("SELECT a.id, a.tytul, a.status, a.doc_number, a.created_at, a.ex_officio_by, a.ezd_rpw_id, t.label AS type_label
                    FROM user_applications a
                    LEFT JOIN application_types t ON t.id = a.type_id
                    LEFT JOIN users u ON u.id = a.user_id
                    WHERE (a.contract_type = ? AND a.contract_id = ?) OR (? <> '' AND LOWER(u.email) = ?)
                    ORDER BY a.created_at DESC LIMIT 100", [$type, $contractId, $email, $email]);
    $st = ['nowy' => ['Nowy', 'primary'], 'w_trakcie' => ['W trakcie', 'warning'], 'rozpatrzony' => ['Rozpatrzony', 'success'], 'odrzucony' => ['Odrzucony', 'danger']];
    ob_start(); ?>
  <div class="cv-section" id="wnioski">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F1F5F9;color:#334155"><i class="bi bi-inbox" aria-hidden="true"></i></div>
      <h2 class="cv-section-title h6 mb-0">Wnioski i zmiany danych</h2>
      <div class="cv-section-action"><a class="btn btn-sm btn-outline-secondary" href="<?= h(APP_URL . '/admin/applications.php') ?>">Wszystkie wnioski</a></div>
    </div>
    <?php if (!$apps): ?>
    <p class="text-muted small mb-0">Ta osoba nie ma wniosków.</p>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0">
        <caption class="visually-hidden">Wnioski osoby</caption>
        <thead><tr><th scope="col">Numer</th><th scope="col">Wniosek</th><th scope="col">Złożono</th><th scope="col">Status</th><th scope="col">Podgląd</th></tr></thead>
        <tbody>
        <?php foreach ($apps as $a): $s = $st[$a['status']] ?? [$a['status'], 'secondary']; $by = trim((string)$a['ex_officio_by']); ?>
          <tr>
            <td class="text-nowrap"><a href="<?= h(APP_URL . '/admin/application.php?id=' . (int)$a['id']) ?>"><?= h($a['doc_number'] ?: '#' . $a['id']) ?></a></td>
            <td><?= h($a['tytul']) ?><?php if ($by !== ''): ?> <span class="badge text-bg-dark" title="Złożony z urzędu przez <?= h($by) ?>">z urzędu</span><?php endif; ?>
              <?php if ($a['type_label']): ?><div class="small text-muted"><?= h($a['type_label']) ?></div><?php endif; ?></td>
            <td class="text-nowrap small"><?= h(date('d.m.Y H:i', strtotime((string)$a['created_at']))) ?><?= $by !== '' ? '<div class="text-muted">' . h($by) . '</div>' : '' ?></td>
            <td><span class="badge text-bg-<?= h($s[1]) ?>"><?= h($s[0]) ?></span></td>
            <td class="text-nowrap">
              <a class="btn btn-sm btn-outline-primary" href="<?= h(appDocsUrl((int)$a['id'])) ?>" target="_blank" rel="noopener">Wniosek<span class="visually-hidden"> <?= h($a['doc_number']) ?></span></a>
              <a class="btn btn-sm btn-outline-secondary" href="<?= h(appDocsUrl((int)$a['id'], true)) ?>" target="_blank" rel="noopener">PDF<span class="visually-hidden"> wniosku <?= h($a['doc_number']) ?></span></a>
              <a class="btn btn-sm btn-outline-secondary" href="<?= h(appDocsReceiptUrl((int)$a['id'], true)) ?>" target="_blank" rel="noopener">UPZ<span class="visually-hidden"> <?= h($a['doc_number']) ?></span></a>
              <?php if ((int)$a['ezd_rpw_id']): ?><a class="btn btn-sm btn-outline-dark" href="<?= h(APP_URL . '/ezd/rpw/view.php?id=' . (int)$a['ezd_rpw_id']) ?>">EZD</a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
<?php
    return (string)ob_get_clean();
}
