<?php
/**
 * crm/api/comm_view.php — treść jednej wiadomości do okna podglądu w kartotece.
 *
 * Osobny endpoint, a nie 50 modali w stronie: historia kontaktu ma do 50 pozycji,
 * a treści maili bywają duże — osadzanie wszystkiego rozdmuchałoby stronę.
 *
 * Zwraca gotowy fragment HTML. Treść wiadomości pochodzi od dowolnego nadawcy,
 * więc HTML jest CZYSZCZONY z elementów wykonywalnych, a nie wstawiany surowo.
 */

declare(strict_types=1);

require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';
require_once dirname(dirname(__DIR__)) . '/includes/mime_text.php';   // crm_mail_display_body()

require_login();

crm_require_json('inbox', 'read');
require_module_enabled('crm_enabled', 'Moduł CRM');
if (!can_read('crm') && !is_admin()) { http_response_code(403); exit('Brak uprawnień.'); }

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');

$id = (int)($_GET['id'] ?? 0);
$m  = $id ? db_one(
    "SELECT cc.*, u.name AS sender_name, mb.mailbox AS mailbox_name,
            c.imie_nazwisko AS contact_name, p.imie_nazwisko AS person_name
       FROM crm_communications cc
       LEFT JOIN users            u  ON u.id  = cc.sent_by
       LEFT JOIN poczta_mailboxes mb ON mb.id = cc.mailbox_id
       LEFT JOIN crm_contacts     c  ON c.id  = cc.contact_id
       LEFT JOIN crm_contact_persons p ON p.id = cc.person_id
      WHERE cc.id = ?", [$id]
) : null;

if (!$m) { http_response_code(404); exit('<div class="p-3 text-danger">Nie znaleziono wiadomości.</div>'); }

$is_out = in_array((string)($m['direction'] ?? ''), ['out', 'outgoing'], true);
$from   = trim((string)($m['from_name'] ?? '')) ?: (string)($m['from_email'] ?? '');

// Załączniki — jeśli wiadomość pochodzi ze skanowanej skrzynki.
$att = [];
try {
    $att = db_all("SELECT id, original_name, size_bytes, stored_path, graph_attachment_id
                     FROM poczta_attachments WHERE communication_id=? ORDER BY id", [$id]);
} catch (\Throwable $e) {}

$fmt = static function (int $b): string {
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024) . ' kB';
    return round($b / 1048576, 1) . ' MB';
};
?>
<dl class="row mb-3" style="font-size:.85rem;row-gap:.25rem">
  <dt class="col-sm-3 text-muted fw-normal">Kierunek</dt>
  <dd class="col-sm-9 mb-0">
    <span class="badge bg-<?= $is_out ? 'primary' : 'success' ?>"><?= $is_out ? 'wychodząca' : 'przychodząca' ?></span>
    <?php if (!empty($m['mailbox_name'])): ?>
    <span class="font-monospace text-muted ms-1" style="font-size:.78rem"><?= h((string)$m['mailbox_name']) ?></span>
    <?php endif; ?>
  </dd>

  <?php if ($from !== ''): ?>
  <dt class="col-sm-3 text-muted fw-normal">Od</dt>
  <dd class="col-sm-9 mb-0">
    <?= h($from) ?>
    <?php if (!empty($m['from_name']) && !empty($m['from_email'])): ?>
    <span class="text-muted">&lt;<?= h((string)$m['from_email']) ?>&gt;</span>
    <?php endif; ?>
  </dd>
  <?php endif; ?>

  <?php if (!empty($m['sender_name'])): ?>
  <dt class="col-sm-3 text-muted fw-normal">Wysłał</dt>
  <dd class="col-sm-9 mb-0"><?= h((string)$m['sender_name']) ?></dd>
  <?php endif; ?>

  <?php if (!empty($m['person_name'])): ?>
  <dt class="col-sm-3 text-muted fw-normal">Osoba kontaktowa</dt>
  <dd class="col-sm-9 mb-0"><?= h((string)$m['person_name']) ?></dd>
  <?php endif; ?>

  <dt class="col-sm-3 text-muted fw-normal">Data</dt>
  <dd class="col-sm-9 mb-0"><?= h(!empty($m['sent_at']) ? date('d.m.Y H:i', strtotime((string)$m['sent_at'])) : '—') ?></dd>

  <?php if (!empty($m['subject'])): ?>
  <dt class="col-sm-3 text-muted fw-normal">Temat</dt>
  <dd class="col-sm-9 mb-0 fw-semibold"><?= h((string)$m['subject']) ?></dd>
  <?php endif; ?>
</dl>

<?php
// Załączniki na górze, z wyraźnym „Pobierz” (2026-12-04). Gdy wiadomość ma albo zapowiada załącznik, a CRM go nie zapisał
// (stara droga przez Microsoft 365 zapisywała tylko podgląd treści), mówimy to wprost zamiast milczeć.
$att_missing = !$att && (!empty($m['has_attachments'])
    || preg_match('/za[łl][aą]cz(nik|am|eniu|onym|ony|one)/iu', (string)($m['body'] ?? '') . ' ' . (string)($m['subject'] ?? '')));
?>
<?php if ($att): ?>
<section class="mb-3" aria-labelledby="cv-att-h">
  <h3 id="cv-att-h" class="mb-2" style="font-size:.85rem;font-weight:600;color:#1F2937">
    <i class="bi bi-paperclip me-1" aria-hidden="true"></i>Załączniki (<?= count($att) ?>)
  </h3>
  <ul class="list-unstyled mb-0 d-grid gap-1">
  <?php foreach ($att as $a):
        // Wydanie przez crm/api/attachment.php — sprawdza dostęp do skrzynki i dociąga plik, gdy nie ma go na dysku.
        $has = !empty($a['stored_path']) || !empty($a['graph_attachment_id']);
        $nm  = (string)$a['original_name']; ?>
    <li class="d-flex align-items-center gap-2 border rounded px-2 py-1" style="font-size:.85rem;background:#fff">
      <i class="bi bi-file-earmark text-secondary" aria-hidden="true"></i>
      <?php if ($has): ?>
      <a class="text-truncate flex-grow-1" target="_blank" rel="noopener"
         href="<?= APP_URL ?>/crm/api/attachment.php?id=<?= (int)$a['id'] ?>"><?= h($nm) ?><span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
      <?php else: ?>
      <span class="text-truncate flex-grow-1"><?= h($nm) ?></span>
      <?php endif; ?>
      <?php if (!empty($a['size_bytes'])): ?>
      <span style="font-size:.76rem;color:#4B5563"><?= h($fmt((int)$a['size_bytes'])) ?></span>
      <?php endif; ?>
      <?php if ($has): ?>
      <a class="btn btn-sm btn-primary py-0" href="<?= APP_URL ?>/crm/api/attachment.php?id=<?= (int)$a['id'] ?>&amp;dl=1"
         aria-label="<?= h('Pobierz: ' . $nm) ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Pobierz</a>
      <?php else: ?>
      <span style="font-size:.76rem;color:#7C2D12">plik niedostępny</span>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
</section>
<?php elseif ($att_missing): ?>
<div class="alert alert-warning py-2 mb-3" role="note" style="font-size:.82rem;color:#713F12">
  <i class="bi bi-paperclip me-1" aria-hidden="true"></i>
  Ta wiadomość <?= !empty($m['has_attachments']) ? 'ma' : 'może mieć' ?> załącznik, ale CRM go nie zapisał<?= !empty($m['external_id']) || !empty($m['outlook_message_id']) ? ' (wiadomość przyszła przez Microsoft 365, z którego CRM brał tylko treść)' : '' ?>.
  Pobierz go z poczty<?= !empty($m['mailbox_name']) ? ' ' . h((string)$m['mailbox_name']) : '' ?>, np. w <a href="https://poczta.feer.org.pl" target="_blank" rel="noopener">poczta.feer.org.pl<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>.
</div>
<?php endif; ?>

<?php // Jedno miejsce na rozpoznanie i oczyszczenie treści — zob. includes/mime_text.php
      $html = crm_mail_display_body($m); ?>
<div class="border rounded p-3 bg-light" style="font-size:.88rem;line-height:1.6;overflow-wrap:anywhere;max-height:55vh;overflow-y:auto">
  <?= $html !== '' ? $html : '<span class="text-muted">Wiadomość bez treści.</span>' ?>
</div>


