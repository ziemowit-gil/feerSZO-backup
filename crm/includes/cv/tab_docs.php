<?php
/**
 * crm/includes/cv/tab_docs.php — zakładka „Dokumenty” kartoteki kontaktu (2026-12-04, „zakładka Dokumenty na dokumenty osoby
 * spisywane też ze spraw”). Jedna lista dokumentów osoby z kilku miejsc, najnowsze na górze:
 *  • pliki spraw tej osoby (crm_case_files → crm/cases/download.php), gdy rola widzi sprawy;
 *  • załączniki jej e-maili (poczta_attachments przez crm_communications → crm/api/attachment.php, który sprawdza dostęp
 *    do skrzynki), gdy rola widzi Skrzynkę; wiadomości ukryte w CRM pomijamy;
 *  • dokumenty e-podpisu (esign_envelopes, w których podpisuje e-mail z kartoteki) — oryginał albo podpisany PDF
 *    (/podpis/panel/{id}/plik; dostęp sprawdza panel e-podpisu).
 * Włączany w zakresie crm/contact/view.php ($contact, $id). WCAG: tabela z podpisem i nagłówkami, źródło opisane tekstem,
 * przyciski z nazwą pliku w aria-label, kolory tekstu ≥ 4,5:1.
 */
if (!isset($contact)) { http_response_code(400); exit; }

$_docs = [];
$_dfmt = static function (int $b): string {
    if ($b <= 0) return '';
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024) . ' kB';
    return round($b / 1048576, 1) . ' MB';
};
if (crm_can('cases', 'read')) {
    try {
        foreach (db_all("SELECT f.id, f.original_name, f.display_name, f.file_size, f.created_at, c.id AS case_id, c.title, c.case_number
                           FROM crm_case_files f JOIN crm_cases c ON c.id = f.case_id
                          WHERE c.contact_id = ? ORDER BY f.created_at DESC LIMIT 300", [(int)$id]) as $r) {
            $_docs[] = ['name' => (string)($r['display_name'] ?: $r['original_name']), 'at' => (string)$r['created_at'], 'size' => (int)$r['file_size'],
                'src' => 'Sprawa' . ($r['case_number'] ? ' ' . $r['case_number'] : ''), 'src_title' => (string)$r['title'],
                'src_url' => APP_URL . '/crm/cases/view.php?id=' . (int)$r['case_id'],
                'open' => APP_URL . '/crm/cases/download.php?id=' . (int)$r['id'], 'dl' => APP_URL . '/crm/cases/download.php?id=' . (int)$r['id'] . '&dl=1'];
        }
    } catch (\Throwable $e) { error_log('[cv docs] sprawy: ' . $e->getMessage()); }
}
if (crm_can('inbox', 'read')) {
    try {
        foreach (db_all("SELECT a.id, a.original_name, a.size_bytes, a.stored_path, a.graph_attachment_id, cc.id AS comm_id, cc.subject, cc.sent_at, cc.direction
                           FROM poczta_attachments a JOIN crm_communications cc ON cc.id = a.communication_id
                          WHERE cc.contact_id = ? AND COALESCE(cc.crm_hidden, 0) = 0 ORDER BY cc.sent_at DESC LIMIT 300", [(int)$id]) as $r) {
            $ok = !empty($r['stored_path']) || !empty($r['graph_attachment_id']);
            $_docs[] = ['name' => (string)$r['original_name'], 'at' => (string)$r['sent_at'], 'size' => (int)$r['size_bytes'],
                'src' => in_array($r['direction'], ['out', 'outgoing'], true) ? 'E-mail wysłany' : 'E-mail odebrany', 'src_title' => (string)($r['subject'] ?: '(bez tematu)'),
                'src_url' => '', 'comm_id' => (int)$r['comm_id'],
                'open' => $ok ? APP_URL . '/crm/api/attachment.php?id=' . (int)$r['id'] : '', 'dl' => $ok ? APP_URL . '/crm/api/attachment.php?id=' . (int)$r['id'] . '&dl=1' : ''];
        }
    } catch (\Throwable $e) { error_log('[cv docs] poczta: ' . $e->getMessage()); }
}
$_mail = strtolower(trim((string)($contact['email'] ?? '')));
if ($_mail !== '' && filter_var($_mail, FILTER_VALIDATE_EMAIL)) {
    try {
        foreach (db_all("SELECT DISTINCT e.id, e.title, e.status, e.created_at, e.completed_at, e.final_path
                           FROM esign_signers s JOIN esign_envelopes e ON e.id = s.envelope_id
                          WHERE LOWER(TRIM(s.email)) = ? AND e.status IN ('w_toku','podpisana','odrzucona','wygasla')
                          ORDER BY e.created_at DESC LIMIT 100", [$_mail]) as $r) {
            $signed = !empty($r['final_path']);
            $base = APP_URL . '/podpis/panel/' . (int)$r['id'] . '/plik' . ($signed ? '?co=podpisany' : '');
            $_docs[] = ['name' => (string)$r['title'] . ($signed ? ' (podpisany)' : ''), 'at' => (string)($r['completed_at'] ?: $r['created_at']), 'size' => 0,
                'src' => 'E-podpis', 'src_title' => ['w_toku' => 'w toku', 'podpisana' => 'podpisany', 'odrzucona' => 'odrzucony', 'wygasla' => 'wygasł'][$r['status']] ?? (string)$r['status'],
                'src_url' => APP_URL . '/podpis/panel/' . (int)$r['id'],
                'open' => $base, 'dl' => $base . ($signed ? '&' : '?') . 'pobierz=1'];
        }
    } catch (\Throwable $e) { /* e-podpis nie musi być zainstalowany */ }
}
usort($_docs, static fn($a, $b) => strcmp($b['at'], $a['at']));
?>
      <!-- ZAKŁADKA: Dokumenty -->
      <div class="tab-pane fade" id="cv-tab-docs" role="tabpanel" aria-labelledby="cv-tab-docs-btn" tabindex="0">
        <div class="cv-panel"><div class="cv-panel__body">
          <div class="cv-shead">
            <i class="bi bi-folder2-open cv-shead__icon" style="color:#1D4ED8" aria-hidden="true"></i>
            <h2 class="cv-shead__title">Dokumenty</h2>
            <div class="cv-shead__aside"><span class="cv-count"><?= count($_docs) ?></span></div>
          </div>
          <p class="small mb-2" style="color:#4B5563">Pliki ze spraw, załączniki e-maili i dokumenty e-podpisu tej osoby w jednym miejscu. Nowe pliki dodasz w sprawie.</p>
          <?php if (!$_docs): ?>
          <p class="mb-0" role="status">Ta osoba nie ma jeszcze dokumentów w sprawach, e-mailach ani e-podpisie.</p>
          <?php else: ?>
          <div class="table-responsive">
            <table class="table table-sm align-middle mb-0" style="font-size:.86rem">
              <caption class="visually-hidden">Dokumenty osoby (<?= count($_docs) ?>), od najnowszych</caption>
              <thead><tr>
                <th scope="col">Dokument</th>
                <th scope="col">Skąd</th>
                <th scope="col">Data</th>
                <th scope="col" class="text-end">Rozmiar</th>
                <th scope="col"><span class="visually-hidden">Pobierz</span></th>
              </tr></thead>
              <tbody>
              <?php foreach ($_docs as $d): ?>
                <tr>
                  <th scope="row" class="fw-semibold" style="max-width:22rem;overflow-wrap:anywhere">
                    <i class="bi bi-file-earmark me-1" style="color:#4B5563" aria-hidden="true"></i>
                    <?php if ($d['open'] !== ''): ?>
                    <a href="<?= h($d['open']) ?>" target="_blank" rel="noopener"><?= h($d['name']) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
                    <?php else: ?><?= h($d['name']) ?><?php endif; ?>
                  </th>
                  <td>
                    <span class="fw-semibold" style="color:#1F2937"><?= h($d['src']) ?></span>
                    <div class="small" style="color:#4B5563;overflow-wrap:anywhere">
                      <?php if ($d['src_url'] !== ''): ?><a href="<?= h($d['src_url']) ?>"><?= h($d['src_title']) ?></a>
                      <?php elseif (!empty($d['comm_id'])): ?><a href="#" class="cv-comm-open" data-comm-id="<?= (int)$d['comm_id'] ?>" data-comm-title="<?= h($d['src_title']) ?>"><?= h($d['src_title']) ?></a>
                      <?php else: ?><?= h($d['src_title']) ?><?php endif; ?>
                    </div>
                  </td>
                  <td class="text-nowrap"><?= $d['at'] !== '' ? h(date('d.m.Y', strtotime($d['at']))) : '—' ?></td>
                  <td class="text-end text-nowrap" style="color:#4B5563"><?= h($_dfmt($d['size'])) ?></td>
                  <td class="text-end">
                    <?php if ($d['dl'] !== ''): ?>
                    <a class="btn btn-sm btn-crm-outline py-0" href="<?= h($d['dl']) ?>" aria-label="<?= h('Pobierz: ' . $d['name']) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz</a>
                    <?php else: ?><span class="small" style="color:#7C2D12">plik niedostępny</span><?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div></div>
      </div>
