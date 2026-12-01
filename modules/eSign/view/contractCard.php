<?php
/**
 * modules/eSign/view/contractCard.php — „Podpis w SZO” w karcie umowy (zlecenie, usługi, dzieło, wolontariat).
 * Zmienne z widoku umowy: $TYPE, $id, $row; $esMode = 'tab' (zakładka, tab-pane #tab-epodpis) albo 'card' (sama treść).
 * Wysyłka idzie przez /podpis/panel/nowa?umowa=…&id=… (druga strona z danych umowy, PDF z pliku umowy albo wydruku).
 */
require_once dirname(__DIR__) . '/logic/ESign.php';
require_once dirname(__DIR__) . '/logic/ESignContracts.php';
$esMode = $esMode ?? 'tab';
$esList = [];
try { $esList = ESignContracts::envelopes((string)$TYPE, (int)$id); } catch (\Throwable $e) {}
$esApp = rtrim(APP_URL, '/');
$esCls = ['w_toku' => 'primary', 'podpisana' => 'success', 'odrzucona' => 'danger', 'anulowana' => 'secondary', 'wygasla' => 'warning'];
$esActive = (bool)array_filter($esList, fn($e) => $e['status'] === 'w_toku');
$esFmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
?>
<?php if ($esMode === 'tab'): ?><div class="tab-pane fade" id="tab-epodpis" role="tabpanel" aria-labelledby="tab-epodpis-btn"><?php endif; ?>
<div class="card shadow-sm mb-3"><div class="card-body">
  <h3 class="h6 mb-1"><i class="bi bi-pen" aria-hidden="true"></i> Podpis w SZO (forma dokumentowa)</h3>
  <p class="small text-secondary mb-2">Druga strona dostaje link e-mailem i podpisuje kodem z e-maila, bez konta i bez opłat za usługę zewnętrzną. Po podpisach system dołącza kartę podpisów i pieczęć, a podpisany PDF trafia do tej umowy jako plik potwierdzenia.
    <a href="<?= h($esApp) ?>/uslugi-it/uslugi/podpis-dokumentow">Jak to działa</a></p>
  <?php if ($TYPE === 'praca'): ?>
    <div class="alert alert-warning small py-2" role="note">Umowę o pracę zawiera się w formie pisemnej albo elektronicznej (podpis kwalifikowany). Forma dokumentowa jej nie zastępuje. Tu używaj jej do potwierdzeń i dokumentów towarzyszących, np. zapoznania z regulaminem.</div>
  <?php endif; ?>
  <?php if ($esList): ?>
    <ul class="list-group list-group-flush mb-2">
      <?php foreach ($esList as $e): ?>
        <li class="list-group-item px-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span><span class="badge text-bg-<?= $esCls[$e['status']] ?? 'secondary' ?>"><?= h(ESign::STATUSES[$e['status']] ?? $e['status']) ?></span>
            <span class="small ms-1"><?= (int)$e['ok'] ?> z <?= (int)$e['n'] ?> podpisów · wysłano <?= h($esFmt($e['created_at'])) ?> · nr <span class="font-monospace"><?= h($e['public_code']) ?></span></span></span>
          <span class="d-flex gap-2">
            <?php if ($e['final_path']): ?><a class="btn btn-success btn-sm" href="<?= h($esApp) ?>/podpis/panel/<?= (int)$e['id'] ?>/plik?co=podpisany&amp;pobierz=1"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Podpisany PDF</a><?php endif; ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= h($esApp) ?>/podpis/panel/<?= (int)$e['id'] ?>">Szczegóły<span class="visually-hidden"> wysyłki <?= h($e['public_code']) ?></span></a>
          </span>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if (can_edit()): ?>
    <?php if ($esActive): ?>
      <p class="small mb-0">Umowa jest w trakcie podpisywania. Nową wysyłkę zrobisz po zakończeniu albo anulowaniu bieżącej.</p>
    <?php else: ?>
      <a class="btn btn-primary btn-sm" href="<?= h($esApp) ?>/podpis/panel/nowa?umowa=<?= h(rawurlencode((string)$TYPE)) ?>&amp;id=<?= (int)$id ?>"><i class="bi bi-send" aria-hidden="true"></i> Wyślij do podpisu w SZO</a>
      <span class="small text-secondary ms-2"><?= ESignContracts::pdfSource($row) === 'plik' ? 'Pójdzie wgrany PDF umowy.' : 'Pójdzie wydruk umowy z aktualnych danych.' ?></span>
    <?php endif; ?>
  <?php endif; ?>
</div></div>
<?php if ($esMode === 'tab'): ?></div><?php endif; ?>
