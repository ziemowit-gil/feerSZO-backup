<?php
/**
 * edok/mt940_import.php — Import wyciągu bankowego (MT940, iPKO biznes) jako
 * dokumentów przychodowych EODoK. Tylko operacje uznaniowe (wpływy) — dokumenty
 * powstają jako "w obiegu", bez skanu źródłowego (trzeba dołączyć ręcznie przed
 * kontrolą merytoryczną, patrz edok_mt940_create_doc()).
 */
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edok_bank.php';

edok_require_role('upload');
edok_migrate();

$user = current_user();
$errors = [];
$parsed = null;
$raw_b64 = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'parse') {
    csrf_check();
    // Kilka plików naraz (input multiple): każdy osobno sprawdzany i parsowany, wynik scalony.
    $raws = [];
    $tmp_names = (array)($_FILES['file']['tmp_name'] ?? []);
    foreach ($tmp_names as $k => $tmp) {
        if ($tmp === '' || !is_uploaded_file($tmp)) continue;
        if ((int)($_FILES['file']['size'][$k] ?? 0) > 5 * 1024 * 1024) { $errors[] = 'Plik ' . h((string)($_FILES['file']['name'][$k] ?? '')) . ' jest za duży (max 5 MB).'; continue; }
        $raws[] = file_get_contents($tmp);
    }
    if (!$raws && !$errors) {
        $errors[] = 'Wybierz plik wyciągu (MT940 lub Elixir, .txt/.sta) do wgrania.';
    } elseif ($raws) {
        $parsed = edok_bank_parse_files($raws);
        if (!$parsed['transactions']) {
            $errors[] = 'Nie znaleziono żadnych operacji (:61:) w plikach — sprawdź, czy to prawidłowe pliki MT940 albo Elixir-0.';
            $parsed = null;
        } else {
            $raw_b64 = base64_encode(json_encode(array_map('base64_encode', $raws)));
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    csrf_check();
    $raw = base64_decode((string)($_POST['raw_b64'] ?? ''), true);
    // raw_b64 = JSON listy plików (base64 każdy) — odtwarzamy tę samą scaloną strukturę co w podglądzie
    $raws = $raw !== false ? json_decode($raw, true) : null;
    $raws = is_array($raws) ? array_map(fn($x) => (string)base64_decode((string)$x, true), $raws) : null;
    if ($raws === null) $raw = false;
    $selected = array_map('intval', $_POST['idx'] ?? []);
    if ($raw !== false && ($_POST['do'] ?? '') === 'save') {
        // Zapis WSZYSTKICH operacji (wpływy i wypływy) do przypisywania do dokumentów — bez tworzenia dokumentów.
        $saved = edok_bank_import(edok_bank_parse_files($raws), (int)$user['id']);
        // Powiązania z dokumentami wybrane w podglądzie (idx → id dokumentu albo numer EODoK)
        $lnk_n = 0; $lnk_err = [];
        foreach ((array)($_POST['link'] ?? []) as $i => $docref) {
            $docref = trim((string)$docref); $extra = trim((string)($_POST['link_num'][$i] ?? '')); $tid = $saved['ids'][(int)$i] ?? null;
            if ($extra !== '') { $d = db_one("SELECT id FROM edok_documents WHERE number = ?", [$extra]); $docref = $d ? (string)$d['id'] : ''; if (!$d) $lnk_err[] = "brak dokumentu {$extra}"; }
            if ($docref === '' || !$tid) continue;
            $e = edok_bank_assign((int)$tid, (int)$docref);
            if ($e === null) $lnk_n++; else $lnk_err[] = $e;
        }
        // Przelewy własne zaznaczone w podglądzie (idx → rachunek drugiej strony)
        $own_n = 0; $own_err = [];
        foreach ((array)($_POST['own'] ?? []) as $i => $nrb) {
            $nrb = trim((string)$nrb); $tid = $saved['ids'][(int)$i] ?? null;
            if ($nrb === '' || !$tid) continue;
            $e = edok_bank_register_own_transfer((int)$tid, $nrb, trim((string)($_POST['own_reason'] ?? '')), (int)$user['id']);
            if ($e === null) $own_n++; else $own_err[] = $e;
        }
        $auto  = edok_bank_auto_match();
        $auto_docs = !empty($_POST['auto_docs']) ? edok_bank_auto_create_docs($saved['new_ids'], (int)$user['id']) : 0;
        // Wpływy za płatności z portalu /platnosci (kod w tytule / rachunek wirtualny) — rozliczane od razu
        $pp = ['matched' => 0];
        try { require_once dirname(__DIR__) . '/modules/payment_portal/logic/paymentPortal.php'; $pp = pp_bank_auto_match((string)($user['name'] ?? 'EODoK'), (int)$user['id']); }
        catch (\Throwable $e) { error_log('[platnosci] ' . $e->getMessage()); }
        flash_set('success', "Zapisano operacji: {$saved['added']}" . ($lnk_n ? ", powiązano z dokumentami: {$lnk_n}" : '') . ($lnk_err ? ' [' . implode('; ', array_unique($lnk_err)) . ']' : '') . ($own_n ? ", zarejestrowano przelewów własnych: {$own_n}" : '') . ($own_err ? ' (błędy: ' . implode('; ', array_unique($own_err)) . ')' : '') . ($saved['duplicates'] ? ", pominięto już zaimportowane: {$saved['duplicates']}" : '') . ". Dopasowano automatycznie: {$auto}." . ($auto_docs ? " Utworzono dokumentów do opisania: {$auto_docs}." : '')
            . ($pp['matched'] ? " Rozliczono płatności z portalu /platnosci: {$pp['matched']}." : ''));
        header('Location: ' . APP_URL . '/edok/wyciag.php');
        exit;
    }
    if ($raw === false || !$selected) {
        flash_set('warning', 'Nie zaznaczono żadnych operacji do importu.');
    } else {
        $parsed_import = edok_bank_parse_files($raws);
        $saved_ids = edok_bank_import($parsed_import, (int)$user['id'])['ids']; // transakcje trafiają też na ekran przypisywania
        $n = 0;
        foreach ($selected as $idx) {
            $tx = $parsed_import['transactions'][$idx] ?? null;
            if (!$tx || $tx['znak'] !== 'C') continue;
            if (edok_zawsze_wydatek((string)$tx['kontrahent_nazwa'])) { $pominiete_zw = ($pominiete_zw ?? 0) + 1; continue; }
            $new_id = edok_mt940_create_doc($tx, (int)$user['id']);
            if (!empty($saved_ids[$idx])) edok_bank_assign((int)$saved_ids[$idx], $new_id, 'auto');
            $n++;
        }
        $auto_rest = edok_bank_auto_match();   // pozostałe zapisane operacje (np. wypływy) — też wiązane automatycznie
        flash_set('success', "Utworzono dokumentów przychodowych: {$n}" . (!empty($pominiete_zw) ? " (pominięto wpływy od kontrahentów „zawsze wydatek”, np. sdata.net.pl: {$pominiete_zw}; przypisz je ręcznie)" : '') . ($auto_rest ? ", dopasowano automatycznie pozostałych operacji: {$auto_rest}" : '') . ". Uzupełnij każdy o skan wyciągu i dekretację przed kontrolą merytoryczną.");
        header('Location: ' . APP_URL . '/edok/index.php?kierunek=przychod');
        exit;
    }
}

$own_accounts = edok_rachunki_list();
$PAGE_TITLE = 'Import wyciągu bankowego (MT940 i Elixir) — EODoK';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="d-flex align-items-center gap-2 mb-3">
  <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i></a>
  <h4 class="mb-0"><i class="bi bi-bank2"></i> Import wyciągu bankowego (MT940 i Elixir)</h4>
</div>
<p class="text-muted small">Wgraj plik MT940 lub Elixir-0 wyeksportowany z iPKO biznes (PKO BP) — pojedynczy wyciąg albo <strong>raport zbiorczy</strong> (wiele wyciągów za kilka dni lub z kilku rachunków w jednym pliku; każda operacja zachowuje swój rachunek i numer wyciągu). Format jest rozpoznawany automatycznie, a ta sama operacja z obu formatów nie zostanie zapisana dwa razy. Możesz zapisać cały wyciąg i przypisać każdą transakcję do dokumentu EODoK (<a href="<?= APP_URL ?>/edok/wyciag.php">ekran przypisywania</a>) albo — z operacji uznaniowych (wpływów) można od razu utworzyć dokumenty przychodowe EODoK. Każdy z nich trzeba potem uzupełnić o skan wyciągu i dekretację, zanim przejdzie kontrolę merytoryczną.</p>

<?php if ($errors): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if (!$parsed): ?>
<div class="card shadow-sm" style="max-width:520px">
  <div class="card-body">
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="parse">
      <div class="mb-3">
        <label class="form-label" for="bank_files">Pliki wyciągu / raportu (MT940 lub Elixir-0)</label>
        <input type="file" name="file[]" id="bank_files" class="form-control" accept=".txt,.sta,.mt940,.exp,.pli,.csv" multiple required>
        <div class="form-text">Można zaznaczyć kilka plików naraz (raport zbiorczy w częściach, wyciągi z kilku rachunków, różne formaty) — zostaną scalone w jeden podgląd.</div>
      </div>
      <button type="submit" class="btn btn-primary"><i class="bi bi-upload"></i> Wczytaj i pokaż operacje</button>
    </form>
  </div>
</div>
<?php else: ?>

<?php $stmts = $parsed['statements'] ?? []; $wiele_rachunkow = count(edok_bank_parsed_accounts($parsed)) > 1; ?>
<div class="card shadow-sm mb-3">
  <div class="card-body py-2 small text-muted">
    <?php if (count($stmts) > 1): ?>
    <div class="mb-1"><strong>Raport zbiorczy:</strong> plików: <?= (int)($parsed['files'] ?? 1) ?>, wyciągów: <?= count($stmts) ?>, rachunków: <?= count(edok_bank_parsed_accounts($parsed)) ?>, operacji: <?= count($parsed['transactions']) ?>. Każda operacja jest zapisywana z rachunkiem i numerem wyciągu, z którego pochodzi.</div>
    <ul class="mb-0 ps-3">
      <?php foreach ($stmts as $s): ?>
      <li>Rachunek <span class="font-monospace"><?= h($s['account_nrb'] ?: '—') ?></span> · wyciąg nr <?= h($s['statement_no'] ?: '—') ?> · operacji: <?= (int)$s['count'] ?>
        <?php if ($s['opening']): ?> · saldo pocz. <?= h($s['opening']['kwota']) ?> <?= h($s['opening']['waluta']) ?><?php endif; ?>
        <?php if ($s['closing']): ?> · saldo końc. <?= h($s['closing']['kwota']) ?> <?= h($s['closing']['waluta']) ?><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
    Rachunek: <span class="font-monospace"><?= h($parsed['account_nrb'] ?: '—') ?></span>
    · Wyciąg nr <?= h($parsed['statement_no'] ?: '—') ?>
    <?php if ($parsed['opening']): ?> · Saldo początkowe: <?= h($parsed['opening']['kwota']) ?> <?= h($parsed['opening']['waluta']) ?><?php endif; ?>
    <?php if ($parsed['closing']): ?> · Saldo końcowe: <?= h($parsed['closing']['kwota']) ?> <?= h($parsed['closing']['waluta']) ?><?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<form method="post">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="import">
  <input type="hidden" name="raw_b64" value="<?= h($raw_b64) ?>">

  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle">
      <thead class="table-light">
        <tr>
          <th style="width:2rem"><input type="checkbox" id="mt940-select-all"></th>
          <th>Data waluty</th>
          <?php if ($wiele_rachunkow): ?><th>Rachunek</th><?php endif; ?>
          <th>Typ</th>
          <th class="text-end">Kwota</th>
          <th>Kontrahent</th>
          <th>Tytuł</th>
          <th>Referencja / nr operacji</th>
          <th>Powiąż z dokumentem</th>
          <th>Przelew własny fundacji</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($parsed['transactions'] as $i => $t): $jest_wplyw = $t['znak'] === 'C'; ?>
        <tr>
          <td><?php if ($jest_wplyw): ?><input type="checkbox" name="idx[]" value="<?= $i ?>" class="mt940-check" checked><?php endif; ?></td>
          <td><?= h(date_pl($t['data_waluty'])) ?></td>
          <?php $t_acc = (string)($t['account_nrb'] ?? '') !== '' ? (string)$t['account_nrb'] : (string)$parsed['account_nrb']; ?>
          <?php if ($wiele_rachunkow): ?><td class="font-monospace small">…<?= h(substr(_edok_nrb_digits($t_acc), -4)) ?><?= ($t['statement_no'] ?? '') !== '' ? ' <span class="text-muted">/ ' . h($t['statement_no']) . '</span>' : '' ?></td><?php endif; ?>
          <td><?= $jest_wplyw ? '<span class="badge bg-success">Wpływ</span>' : '<span class="badge bg-danger">Wypływ</span>' ?><?php $kat_p = edok_bank_kategoria($t); ?><?= $kat_p ? ' ' . edok_bank_kategoria_badge($kat_p['kod']) : '' ?></td>
          <td class="text-end font-monospace text-nowrap fw-semibold <?= $jest_wplyw ? 'text-success' : 'text-danger' ?>"><?= $jest_wplyw ? '+' : '−' ?><?= h(number_format((float)$t['kwota'], 2, ',', ' ')) ?></td>
          <td><?= h($t['kontrahent_nazwa'] ?: '—') ?></td>
          <td class="small"><?= h($t['tytul'] ?: '—') ?></td>
          <td class="font-monospace small"><?= h($t['referencja'] ?: $t['numer_operacji']) ?></td>
          <td style="min-width:260px">
            <div data-doc-picker data-kierunek="<?= $jest_wplyw ? 'przychod' : 'wydatek' ?>">
            <?php
              // Podpowiedzi po kwocie, nazwie kontrahenta, numerach, rachunku, NIP i dacie; pewne dopasowanie zaznaczone od razu (edok_bank_pick).
              $txc   = $t + ['id' => 0, 'waluta' => 'PLN'];
              $cands = edok_bank_candidates($txc, 10, true);
              $pick  = edok_bank_pick($cands, $txc);
              $cands = array_slice($cands, 0, 6);
              if ($pick && !in_array((int)$pick['doc']['id'], array_map(fn($c) => (int)$c['doc']['id'], $cands), true)) array_unshift($cands, $pick);
              $pick_id = $pick ? (int)$pick['doc']['id'] : 0;
            ?>
            <select name="link[<?= $i ?>]" class="form-select form-select-sm<?= $pick_id ? ' border-success' : '' ?>" aria-label="Dokument EODoK do powiązania z operacją">
              <option value="">— nie —</option>
              <?php foreach ($cands as $c): $d = $c['doc']; $hint = edok_bank_doc_hint($d); $hint['title'] = edok_bank_doc_title($hint); ?>
              <option value="<?= (int)$d['id'] ?>"<?= (int)$d['id'] === $pick_id ? ' selected' : '' ?> title="<?= h($hint['title']) ?>" data-hint="<?= h(json_encode($hint, JSON_UNESCAPED_UNICODE)) ?>"><?= h(((int)$d['id'] === $pick_id ? '✓ ' : '') . $d['number'] . ' · ' . mb_substr((string)$d['kontrahent_nazwa'], 0, 24) . ' · ' . $d['kwota_brutto']) ?> (<?= h(implode(', ', $c['reasons'])) ?>)</option>
              <?php endforeach; ?>
            </select>
            <?php if ($pick_id): ?><div class="small text-success mt-1">Dopasowano automatycznie: <?= h(implode(', ', $pick['reasons'])) ?></div><?php elseif ($cands): ?><div class="small text-muted mt-1">Podpowiedzi: <?= count($cands) ?>, wybierz właściwą</div><?php endif; ?>
            <div class="doc-picker-card border rounded px-2 py-1 mt-1 bg-light" hidden aria-live="polite"></div>
            <input type="search" class="form-control form-control-sm mt-1 doc-picker-q" placeholder="Szukaj: numer, kontrahent, nr faktury, kwota" aria-label="Szukaj dokumentu EODoK do powiązania" autocomplete="off">
            <div class="list-group doc-picker-res mt-1"></div>
            </div>
          </td>
          <td>
            <?php $det = edok_bank_detect_own_counter(['account_nrb' => $t_acc] + $t); ?>
            <select name="own[<?= $i ?>]" class="form-select form-select-sm" style="min-width:210px" aria-label="Przelew własny fundacji — rachunek drugiej strony">
              <option value="">— nie —</option>
              <?php foreach ($own_accounts as $r): if (_edok_nrb_digits((string)$r['nrb']) === _edok_nrb_digits($t_acc)) continue; ?>
              <option value="<?= h($r['nrb']) ?>"<?= $det === $r['nrb'] ? ' selected' : '' ?>><?= $jest_wplyw ? 'z: ' : 'na: ' ?><?= h(edok_rachunek_etykieta($r) . ' …' . substr(_edok_nrb_digits((string)$r['nrb']), -4)) ?></option>
              <?php endforeach; ?>
            </select>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="mb-3" style="max-width:640px">
    <label class="form-label small mb-1" for="own_reason">Uzasadnienie przelewów własnych fundacji (dla operacji oznaczonych w ostatniej kolumnie)</label>
    <input id="own_reason" name="own_reason" class="form-control form-control-sm" value="Przelew własny fundacji między rachunkami organizacji (import wyciągu)">
    <div class="form-text">Oznaczona operacja trafia do rejestru „Przelewy własne fundacji" (jedna para wypływ+wpływ = jeden wpis) i nie wymaga przypisania do dokumentu. Rozpoznane automatycznie po rachunku kontrahenta są już zaznaczone.</div>
    <div class="form-text">Plakietki przy typie (ZUS, Urząd Skarbowy, Wynagrodzenie, PKO Bankowa, Przychód — faktura) to kategorie rozpoznane automatycznie: ZUS, podatek i wynagrodzenia wynikają z rachunków i umów — nie wymagają zatwierdzania; opłaty bankowe i wpłaty za faktury dostają dokument do zatwierdzenia.</div>
  </div>
  <div class="form-check mb-3">
    <input class="form-check-input" type="checkbox" name="auto_docs" value="1" id="auto_docs" checked>
    <label class="form-check-label" for="auto_docs">Nierozpoznane operacje (bez dokumentu, nie pominięte, nie przelew własny fundacji) dodaj automatycznie do EODoK jako dokumenty <strong>do opisania</strong></label>
    <div class="form-text">Wpływ → dokument przychodowy, wypływ → dokument wydatkowy „Inny". Każdy trafia do obiegu z przypisaną operacją i wymaga uzupełnienia opisu, skanu i dekretacji. Odznacz, jeśli chcesz przypisać część operacji ręcznie (np. opłaty bankowe → „Pomiń").</div>
  </div>
  <p class="text-muted small">Tylko operacje uznaniowe (wpływy) można zaimportować jako dokumenty przychodowe — wypływy nie są zaznaczalne (EODoK dla wydatków zaczyna się od faktury/rachunku, nie od wyciągu).</p>
  <button type="submit" name="do" value="save" class="btn btn-primary"><i class="bi bi-link-45deg"></i> Zapisz wyciąg i przypisz transakcje do dokumentów</button>
  <button type="submit" class="btn btn-success"><i class="bi bi-check2-all"></i> Importuj zaznaczone jako dokumenty przychodowe (projekty)</button>
  <a href="<?= APP_URL ?>/edok/mt940_import.php" class="btn btn-outline-secondary">Wgraj inny plik</a>
</form>

<script>
document.getElementById('mt940-select-all').addEventListener('change', function () {
  var checked = this.checked;
  document.querySelectorAll('.mt940-check').forEach(function (c) { c.checked = checked; });
});
</script>
<?php endif; ?>

<script src="<?= APP_URL ?>/modules/edok_import/view/docPicker.js?v=1" data-url="<?= h(APP_URL . '/modules/edok_import/router.php?_route=/docs') ?>"></script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
