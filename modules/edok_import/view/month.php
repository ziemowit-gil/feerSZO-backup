<?php
/**
 * Kreator rozliczenia miesiąca (jeden krok na ekranie):
 *   1 Miesiąc · 2 Pliki (wyciągi + faktury, KSeF) · 3 Opis nowych dokumentów · 4 Dopasowanie operacji · 5 Braki · 6 Zakończenie.
 * @var string $ym   RRRR-MM
 * @var int    $krok 1–6
 * @var array  $st   edokMonthState()
 * @var bool   $ksefOn
 * @var bool   $ocrOn
 */
require_once __DIR__ . '/../logic/edokChecks.php';
$prev = date('Y-m', strtotime($ym . '-01 -1 month'));
$next = date('Y-m', strtotime($ym . '-01 +1 month'));
$fmt = fn(float $v) => number_format(round($v, 2), 2, ',', "\u{00A0}");
$fmtDate = fn($d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$d, $m) ? "{$m[3]}.{$m[2]}.{$m[1]}" : (string)$d;
$listUrl = fn(string $kier) => APP_URL . '/edok/index.php?' . http_build_query(array_filter(['mies' => $ym, 'kierunek' => $kier]));
$stepUrl = fn(int $k, ?string $m = null) => route('edokMonth.index', ['ym' => $m ?? $ym, 'krok' => $k]);
$open = count($st['tx_open']);
$kroki = [
    1 => ['Miesiąc', ''],
    2 => ['Pliki', $st['staging'] ? $st['staging'] . ' w poczekalni' : ''],
    3 => ['Opis', count($st['to_describe']) ? count($st['to_describe']) . ' do opisania' : 'gotowe'],
    4 => ['Dopasowanie', $st['tx'] ? ($open ? $open . ' bez dokumentu' : 'gotowe') : 'brak wyciągów'],
    5 => ['Braki', count($st['docs_open']) ? count($st['docs_open']) . ' bez operacji' : 'gotowe'],
    6 => ['Zakończenie', edokMonthClosed($ym) ? 'zamknięty' : ($st['in_flow'] ? $st['in_flow'] . ' w obiegu' : '')],
];
$done = fn(int $k) => in_array($kroki[$k][1], ['gotowe', 'zamknięty'], true);
?>
<style>
.mk-steps { display: flex; flex-wrap: wrap; gap: .25rem; list-style: none; padding: 0; margin: 0 0 1rem; }
.mk-steps li { flex: 1 1 9rem; }
.mk-steps a { display: block; height: 100%; padding: .5rem .75rem; border: 2px solid #ced4da; background: #fff; color: #212529; text-decoration: none; }
.mk-steps a:hover { background: #f1f5f9; }
.mk-steps a:focus-visible { outline: 3px solid #0072c6; outline-offset: 1px; }
.mk-steps a[aria-current="step"] { border-color: #0072c6; background: #e6f1fa; }
.mk-steps .mk-n { font-weight: 700; margin-right: .35rem; }
.mk-steps .mk-s { display: block; font-size: .8125rem; color: #495057; }
.mk-steps .mk-ok .mk-s { color: #146c43; }
.mk-nav { display: flex; justify-content: space-between; gap: .5rem; margin: 1rem 0 2rem; }
</style>

<div class="d-flex align-items-center flex-wrap mb-3 gap-2">
  <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary" aria-label="Wróć do listy EdEK"><i class="bi bi-arrow-left" aria-hidden="true"></i></a>
  <h1 class="h4 mb-0"><i class="bi bi-calendar2-check" aria-hidden="true"></i> Kreator rozliczenia: <?= h(edokMonthLabel($ym)) ?></h1>
  <nav class="ms-auto btn-group" aria-label="Przełącznik miesiąca">
    <a class="btn btn-sm btn-outline-secondary" href="<?= h($stepUrl($krok, $prev)) ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i> <?= h(edokMonthLabel($prev)) ?></a>
    <a class="btn btn-sm btn-outline-secondary" href="<?= h($stepUrl($krok, $next)) ?>"><?= h(edokMonthLabel($next)) ?> <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
  </nav>
</div>

<?= flash_html() ?>
<?php include dirname(__DIR__, 2) . '/edok_bulk/view/result.php'; // wynik akceptacji zbiorczej z kroku 6 ?>
<?php if (($zamTop = edokMonthClosed($ym)) && $krok !== 6): ?>
<div class="alert alert-secondary py-2"><i class="bi bi-lock" aria-hidden="true"></i> <?= h(edokMonthLabel($ym)) ?> jest zamknięty (<?= h(date('d.m.Y', strtotime($zamTop['closed_at']))) ?><?= $zamTop['closed_name'] !== '' ? ', ' . h($zamTop['closed_name']) : '' ?>). Zmiany w dokumentach z tego miesiąca uzgodnij z księgowością.</div>
<?php endif; ?>

<nav aria-label="Kroki rozliczenia">
  <ol class="mk-steps">
    <?php foreach ($kroki as $k => [$nazwa, $stan]): ?>
    <li class="<?= $done($k) ? 'mk-ok' : '' ?>"><a href="<?= h($stepUrl($k)) ?>"<?= $k === $krok ? ' aria-current="step"' : '' ?>>
      <span class="mk-n"><?= $k ?>.</span><?= h($nazwa) ?><?= $done($k) ? ' <i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i>' : '' ?>
      <?php if ($stan !== ''): ?><span class="mk-s"><?= h($stan) ?></span><?php endif; ?></a></li>
    <?php endforeach; ?>
  </ol>
</nav>

<?php if ($krok === 1): ?>
<section class="card shadow-sm" aria-labelledby="k1">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k1">1. Który miesiąc rozliczasz?</h2></div>
  <div class="card-body">
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
      <a class="btn btn-sm btn-outline-secondary" href="<?= h($stepUrl(1, $prev)) ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i> <?= h(edokMonthLabel($prev)) ?></a>
      <form method="get" action="<?= h(route('edokMonth.index')) ?>" class="d-flex gap-1 align-items-center">
        <?= route_field('edokMonth.index') ?><input type="hidden" name="krok" value="1">
        <label for="m_ym" class="small">Miesiąc</label>
        <input type="month" id="m_ym" name="ym" value="<?= h($ym) ?>" class="form-control form-control-sm" onchange="this.form.submit()">
        <noscript><button class="btn btn-sm btn-outline-secondary">Pokaż</button></noscript>
      </form>
      <a class="btn btn-sm btn-outline-secondary" href="<?= h($stepUrl(1, $next)) ?>"><?= h(edokMonthLabel($next)) ?> <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    </div>
    <ul class="list-unstyled row g-2 mb-0" aria-label="Stan miesiąca">
      <li class="col-6 col-lg-3"><a class="d-block border rounded p-2 h-100 text-decoration-none text-body" href="<?= h($listUrl('')) ?>"><span class="h4 d-block mb-0"><?= (int)$st['docs'] ?></span>dokumentów w miesiącu</a></li>
      <li class="col-6 col-lg-3"><div class="border rounded p-2 h-100"><a class="d-block text-success fw-semibold text-decoration-none" href="<?= h($listUrl('przychod')) ?>">+<?= h($fmt($st['in'])) ?> zł przychody</a><a class="d-block text-danger fw-semibold text-decoration-none" href="<?= h($listUrl('wydatek')) ?>">−<?= h($fmt($st['out'])) ?> zł wydatki</a></div></li>
      <li class="col-6 col-lg-3"><div class="border rounded p-2 h-100"><span class="h4 d-block mb-0"><?= (int)$st['tx_done'] ?> / <?= (int)$st['tx'] ?></span>operacji z wyciągów rozliczonych</div></li>
      <li class="col-6 col-lg-3"><div class="border rounded p-2 h-100"><span class="h4 d-block mb-0"><?= (int)$st['in_flow'] ?></span>dokumentów w obiegu</div></li>
    </ul>
    <?php $proj = edokMonthByProject($ym); if ($proj): ?>
    <h3 class="h6 mt-3">Według rodzaju działalności i projektu</h3>
    <div class="table-responsive"><table class="table table-sm small mb-0" style="max-width:52rem">
      <caption class="visually-hidden">Sumy miesiąca według rodzaju działalności i projektu</caption>
      <thead class="table-light"><tr><th scope="col">Kierunek</th><th scope="col">Rodzaj działalności</th><th scope="col">Projekt</th><th scope="col" class="text-end">Dok.</th><th scope="col" class="text-end">Suma brutto</th></tr></thead>
      <tbody>
      <?php foreach ($proj as $p): $in = $p['kierunek'] === 'przychod'; ?>
        <tr><td><?= $in ? 'przychody' : 'wydatki' ?></td><td><?= h($p['rodzaj']) ?></td><td><?= h($p['projekt'] ?: '—') ?></td><td class="text-end"><?= (int)$p['n'] ?></td>
          <td class="text-end text-nowrap fw-semibold <?= $in ? 'text-success' : 'text-danger' ?>"><?= $in ? '+' : '−' ?><?= h($fmt($p['suma'])) ?> zł</td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <?php $bezDek = edokMonthBezDekretacji($ym); if ($bezDek):
      require_once dirname(__DIR__, 2) . '/edok_dzialania/logic/edokDzialania.php';
      $dzOpts = edokDzAll(); $pinNeed = edok_pin_session_until((int)(current_user()['id'] ?? 0)) <= 0; ?>
    <div class="mt-3 p-3 border border-warning bg-warning-subtle" role="region" aria-labelledby="bezDekH">
      <h3 class="h6" id="bezDekH"><i class="bi bi-exclamation-triangle-fill text-warning" aria-hidden="true"></i> Uzupełnij dekretację: <?= count($bezDek) ?> dok.</h3>
      <p class="small mb-2">Tych dokumentów nie da się przypisać do działania w raportach, w UEPIK ani w rozliczeniu projektów. Wybierz rodzaj działalności i działanie.<?= $pinNeed ? ' Przy dokumencie już zaakceptowanym potwierdzisz to PIN-em.' : '' ?></p>
      <ul class="list-unstyled mb-0">
      <?php foreach ($bezDek as $i => $d): $akc = $d['status'] === 'zaakceptowany'; $sug = edokDekretacjaPodpowiedz($d); $sugV = $sug ? $sug['r'] . '|' . $sug['p'] : ''; ?>
        <li class="py-2 border-top">
          <form method="post" action="<?= h(APP_URL . '/modules/edok_import/router.php?_route=/miesiac/dekretacja') ?>" class="d-flex flex-wrap gap-2 align-items-center">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="doc_id" value="<?= (int)$d['id'] ?>">
            <span class="small" style="min-width:18rem"><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$d['id'] ?>" class="fw-semibold"><?= h($d['number']) ?></a> · <?= h(mb_strimwidth((string)$d['kontrahent_nazwa'], 0, 40, '…')) ?> · <strong><?= h($d['kwota_brutto']) ?> zł</strong> <span class="text-muted">(<?= h(mb_strtolower(EDOK_STATUSES[$d['status']]['label'] ?? $d['status'])) ?>)</span></span>
            <label class="visually-hidden" for="bd_<?= $i ?>">Rodzaj i działanie dla <?= h($d['number']) ?></label>
            <select class="form-select form-select-sm" style="width:auto;max-width:26rem" id="bd_<?= $i ?>" name="dzialanie" required>
              <option value="">wybierz rodzaj i działanie</option>
              <?php foreach (['nieodplatna', 'odplatna', 'pozostala', 'projekt'] as $g): if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$g])) continue; ?>
              <optgroup label="<?= h($g === 'projekt' ? 'Zadania publiczne / projekty' : EDOK_RODZAJ_DZIALALNOSCI[$g]) ?>">
                <?php if ($g !== 'projekt'): ?><option value="<?= h($g) ?>|"<?= $sugV === $g . '|' ? ' selected' : '' ?>><?= h(EDOK_RODZAJ_DZIALALNOSCI[$g]) ?> (bez subkategorii)</option><?php endif; ?>
                <?php foreach ($dzOpts as $o): if ($o['rodzaj'] !== $g) continue; $ov = $g . '|' . $o['nazwa']; ?><option value="<?= h($ov) ?>"<?= mb_strtolower($sugV) === mb_strtolower($ov) ? ' selected' : '' ?>><?= h($o['kod'] . ' ' . $o['nazwa']) ?></option><?php endforeach; ?>
              </optgroup>
              <?php endforeach; ?>
            </select>
            <?php if ($akc && $pinNeed): ?><label class="visually-hidden" for="bdp_<?= $i ?>">PIN EdEK</label><input type="password" class="form-control form-control-sm" style="width:7rem" id="bdp_<?= $i ?>" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="PIN" autocomplete="off" required><?php endif; ?>
            <button type="submit" class="btn btn-sm btn-primary">Zapisz</button>
            <?php if ($sug): ?><span class="small text-success"><i class="bi bi-lightbulb" aria-hidden="true"></i> Podpowiedź: <?= h(edok_transfer_label_klasyfikacja($sug['r'], $sug['p'])) ?> (<?= h($sug['why']) ?>)</span><?php endif; ?>
          </form>
        </li>
      <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php elseif ($krok === 2): ?>
<section class="card shadow-sm" aria-labelledby="k2">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k2">2. Wrzuć pliki za <?= h(edokMonthLabel($ym)) ?>: wyciągi i faktury</h2></div>
  <div class="card-body">
    <form id="mFiles" class="d-flex flex-wrap gap-2 align-items-end">
      <div class="flex-grow-1">
        <label class="form-label small mb-1" for="m_files">Wyciągi (MT940, Elixir) i faktury (PDF, zdjęcia, XML), wszystko naraz</label>
        <input type="file" id="m_files" class="form-control" multiple required accept=".sta,.txt,.mt940,.exp,.pli,.csv,.pdf,.jpg,.jpeg,.png,.xml" aria-describedby="m_files_h">
      </div>
      <button class="btn btn-primary" id="m_btn"><i class="bi bi-upload" aria-hidden="true"></i> Wgraj i rozlicz</button>
      <div class="w-100"><div class="form-check mb-0">
        <input type="checkbox" class="form-check-input" id="m_split" checked>
        <label class="form-check-label small" for="m_split">Jedna strona = jedna faktura (wielostronicowy PDF dzielony na strony)</label>
      </div></div>
    </form>
    <p class="form-text mb-0" id="m_files_h">System sam rozpozna wyciąg i fakturę. Faktury bez duplikatu staną się dokumentami, a operacje z wyciągów połączą się z nimi automatycznie.<?= $ocrOn ? '' : ' Brak klucza Anthropic API, więc PDF-y nie zostaną odczytane.' ?></p>
    <div class="d-flex flex-wrap gap-2 mt-3">
      <?php if ($ksefOn): ?>
      <form method="post" action="<?= h(route('edokMonth.ksef')) ?>" data-busy="Pobieram z KSeF, to może potrwać kilka minut…"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
        <button class="btn btn-sm btn-outline-primary"><i class="bi bi-cloud-download" aria-hidden="true"></i> Pobierz faktury z KSeF za <?= h(edokMonthLabel($ym)) ?></button></form>
      <?php endif; ?>
      <?php if ($st['staging']): ?>
      <a class="btn btn-sm btn-outline-warning" href="<?= h(route('edokImport.index')) ?>"><i class="bi bi-files" aria-hidden="true"></i> Do sprawdzenia w poczekalni: <?= (int)$st['staging'] ?></a>
      <?php endif; ?>
    </div>
    <form method="post" action="<?= h(route('edokMonth.commit')) ?>" id="mCommit" class="d-none"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>"></form>
  </div>
</section>

<?php elseif ($krok === 3): ?>
<section class="card shadow-sm" aria-labelledby="k3">
  <div class="card-header py-2 d-flex align-items-center gap-2 flex-wrap">
    <h2 class="h6 mb-0" id="k3">3. Opisz nowe dokumenty</h2>
    <?php if ($st['to_describe']): ?>
    <form method="post" action="<?= h(route('edokImport.seqStart')) ?>" class="ms-auto"><?= Router::csrfField() ?>
      <input type="hidden" name="label" value="Rozliczenie <?= h(edokMonthLabel($ym)) ?>">
      <?php foreach ($st['to_describe'] as $d): ?><input type="hidden" name="ids[]" value="<?= (int)$d['id'] ?>"><?php endforeach; ?>
      <button class="btn btn-sm btn-primary"><i class="bi bi-play-fill" aria-hidden="true"></i> Opisz po kolei (<?= count($st['to_describe']) ?>)</button>
    </form>
    <?php endif; ?>
  </div>
  <?php if (!$st['to_describe']): ?>
  <p class="text-success small m-3"><i class="bi bi-check-circle" aria-hidden="true"></i> Wszystkie dokumenty w obiegu z tego miesiąca mają sprawdzoną dekretację.<?= $st['queue'] ? ' W kolejce do opisu czekają jeszcze skany: <a href="' . APP_URL . '/edok/queue.php">' . (int)$st['queue'] . '</a>.' : '' ?></p>
  <?php else: ?>
  <p class="small text-muted mx-3 mt-2 mb-1">Dokumenty w obiegu bez dekretacji albo z dekretacją podpowiedzianą z poprzednich dokumentów tego kontrahenta (do sprawdzenia). „Opisz po kolei” otwiera je jeden po drugim z okienkiem edycji.<?= $st['queue'] ? ' Skany zakupów czekają w <a href="' . APP_URL . '/edok/queue.php">kolejce do opisu</a> (' . (int)$st['queue'] . ').' : '' ?></p>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <caption class="visually-hidden">Dokumenty do opisania</caption>
      <thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col">Kontrahent</th><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th></tr></thead>
      <tbody>
      <?php foreach ($st['to_describe'] as $d): $hint = edok_bank_doc_hint($d); $in = ($d['kierunek'] ?? 'wydatek') === 'przychod'; ?>
        <tr>
          <td><a href="<?= h($hint['url']) ?>" data-doc-tip title="<?= h(edok_bank_doc_title($hint)) ?>"><?= h($hint['number']) ?></a><div class="text-muted"><?= h($hint['typ']) ?><?= $hint['nr_faktury'] !== '' ? ' ' . h($hint['nr_faktury']) : '' ?></div><?= !empty($d['_dekretacja_auto']) ? '<span class="badge bg-info text-dark">dekretacja podpowiedziana</span>' : '' ?></td>
          <td><?= h($hint['kontrahent']) ?></td>
          <td class="text-nowrap"><?= h($hint['data']) ?></td>
          <td class="text-end text-nowrap fw-semibold <?= $in ? 'text-success' : 'text-danger' ?>"><?= $in ? '+' : '−' ?><?= h($hint['kwota']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php elseif ($krok === 4): ?>
<section class="card shadow-sm" aria-labelledby="k4">
  <div class="card-header py-2 d-flex align-items-center gap-2 flex-wrap">
    <h2 class="h6 mb-0" id="k4">4. Dopasuj operacje z wyciągów</h2>
    <span class="badge <?= $open ? 'bg-warning text-dark' : 'bg-success' ?>"><?= $open ? $open . ' bez dokumentu' : 'wszystkie rozliczone' ?></span>
    <form method="post" action="<?= h(route('edokMonth.match')) ?>" class="ms-auto"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
      <button class="btn btn-sm btn-outline-success"><i class="bi bi-magic" aria-hidden="true"></i> Dopasuj automatycznie</button></form>
  </div>
  <?php if (!$st['tx']): ?>
  <p class="text-muted small m-3">Brak operacji z wyciągów za ten miesiąc. Wrzuć wyciągi w <a href="<?= h($stepUrl(2)) ?>">kroku 2</a>.</p>
  <?php elseif (!$open): ?>
  <p class="text-success small m-3"><i class="bi bi-check-circle" aria-hidden="true"></i> Każda operacja ma dokument albo jest pominięta.</p>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <caption class="visually-hidden">Operacje z wyciągów bez dokumentu</caption>
      <thead class="table-light"><tr><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th><th scope="col">Kontrahent i tytuł</th><th scope="col" style="min-width:22rem">Dokument</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($st['tx_open'] as $t):
          $wplyw = $t['znak'] === 'C';
          $cands = edok_bank_candidates($t, 10, true);
          $pick = edok_bank_pick($cands, $t);
          $cands = array_slice($cands, 0, 4);
      ?>
        <tr>
          <td class="text-nowrap"><?= h($fmtDate($t['data_waluty'])) ?></td>
          <td class="text-end text-nowrap fw-semibold font-monospace <?= $wplyw ? 'text-success' : 'text-danger' ?>"><?= $wplyw ? '+' : '−' ?><?= h($fmt((float)$t['kwota'])) ?></td>
          <td><?= h($t['kontrahent_nazwa'] ?: '—') ?><div class="text-muted"><?= h(mb_substr((string)$t['tytul'], 0, 90)) ?></div></td>
          <td>
            <?php foreach ($cands as $c): $hint = edok_bank_doc_hint($c['doc']); $isPick = $pick && (int)$pick['doc']['id'] === (int)$c['doc']['id']; ?>
            <form method="post" action="<?= h(route('edokMonth.assign')) ?>" class="d-flex align-items-center gap-1 mb-1"><?= Router::csrfField() ?>
              <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="doc_id" value="<?= (int)$c['doc']['id'] ?>">
              <button class="btn btn-sm py-0 <?= $isPick ? 'btn-success' : 'btn-outline-success' ?>" aria-label="Powiąż z <?= h($hint['number']) ?>"><i class="bi bi-link-45deg" aria-hidden="true"></i></button>
              <span><a href="<?= h($hint['url']) ?>" target="_blank" rel="noopener" data-doc-tip title="<?= h(edok_bank_doc_title($hint)) ?>"><?= h($hint['number']) ?></a> · <?= h(mb_substr($hint['kontrahent'], 0, 28)) ?> · <?= h($hint['kwota']) ?>
                <span class="text-muted">(<?= h(implode(', ', $c['reasons'])) ?>)</span><?= $isPick ? ' <span class="badge text-bg-success">pewne</span>' : '' ?></span>
            </form>
            <?php endforeach; ?>
            <div data-doc-picker data-kierunek="<?= $wplyw ? 'przychod' : 'wydatek' ?>">
              <input type="search" class="form-control form-control-sm doc-picker-q" placeholder="Szukaj: numer, kontrahent, nr faktury, kwota" aria-label="Szukaj dokumentu do operacji z <?= h($fmtDate($t['data_waluty'])) ?>" autocomplete="off">
              <div class="list-group doc-picker-res mt-1"></div>
              <form method="post" action="<?= h(route('edokMonth.assign')) ?>" class="d-flex gap-1 mt-1"><?= Router::csrfField() ?>
                <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>">
                <input type="text" name="doc_number" data-doc-fill class="form-control form-control-sm" placeholder="Nr EdEK" aria-label="Numer dokumentu EdEK" style="max-width:12rem">
                <button class="btn btn-sm btn-outline-primary">Powiąż</button>
              </form>
              <div class="doc-picker-card border rounded px-2 py-1 mt-1 bg-light" hidden aria-live="polite"></div>
            </div>
          </td>
          <td>
            <form method="post" action="<?= h(route('edokMonth.ignore')) ?>"><?= Router::csrfField() ?>
              <input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="tx_id" value="<?= (int)$t['id'] ?>">
              <button class="btn btn-sm btn-outline-secondary text-nowrap" title="Operacja nie wymaga dokumentu (np. przelew między kontami)">Pomiń</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php elseif ($krok === 5): ?>
<section class="card shadow-sm" aria-labelledby="k5">
  <div class="card-header py-2"><h2 class="h6 mb-0" id="k5">5. Dokumenty bez operacji z wyciągu <span class="badge <?= $st['docs_open'] ? 'bg-warning text-dark' : 'bg-success' ?>"><?= count($st['docs_open']) ?></span></h2></div>
  <?php if (!$st['docs_open']): ?>
  <p class="text-success small m-3"><i class="bi bi-check-circle" aria-hidden="true"></i> Każdy dokument z tego miesiąca ma operację z wyciągu albo jest opłacony inaczej.</p>
  <?php else: ?>
  <p class="small text-muted mx-3 mt-2 mb-1">Wydatek bez operacji zwykle czeka na zapłatę albo był zapłacony gotówką lub kartą, co zaznaczysz na karcie dokumentu. Przychód bez operacji czeka na wpłatę.</p>
  <?php
    $rachunki = edok_rachunki_list();
    $canPay = $rachunki && (is_admin() || edok_has_role('zatwierdza'));
    $doZaplaty = $canPay ? array_filter($st['docs_open'], fn($d) => edok_przelew_exportable($d)) : [];
  ?>
  <?php if ($doZaplaty): ?>
  <form method="post" action="<?= APP_URL ?>/edok/preliminarz.php" id="mPay" class="border rounded mx-3 my-2 p-2 bg-light">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="export_przelewy">
    <input type="hidden" name="pakiet_ids" id="mPayIds"><input type="hidden" name="rachunek_map" value="{}">
    <div class="d-flex flex-wrap gap-2 align-items-center small">
      <span>Zaznacz wydatki poniżej i utwórz plik przelewów do banku (<?= count($doZaplaty) ?> do zapłaty):</span>
      <label for="mPayAcc" class="visually-hidden">Rachunek, z którego mają pójść przelewy</label>
      <select name="rachunek_zlecen" id="mPayAcc" class="form-select form-select-sm" style="width:auto" required>
        <?php foreach ($rachunki as $ra): ?><option value="<?= h($ra['nrb']) ?>"><?= h(edok_rachunek_etykieta($ra)) ?> (…<?= h(substr(preg_replace('/\D/', '', $ra['nrb']), -4)) ?>)</option><?php endforeach; ?>
      </select>
      <label for="mPayFmt" class="visually-hidden">Format pliku przelewów</label>
      <select name="format" id="mPayFmt" class="form-select form-select-sm" style="width:auto">
        <?php foreach (EDOK_PRZELEWY_FORMATY as $fk => $fl): ?><option value="<?= h($fk) ?>"><?= h($fl) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-success"><i class="bi bi-bank" aria-hidden="true"></i> Utwórz plik przelewów</button>
    </div>
  </form>
  <?php endif; ?>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0 small">
      <caption class="visually-hidden">Dokumenty miesiąca bez operacji z wyciągu</caption>
      <thead class="table-light"><tr><?php if ($doZaplaty): ?><th scope="col"><span class="visually-hidden">Zapłać</span></th><?php endif; ?><th scope="col">Dokument</th><th scope="col">Kontrahent</th><th scope="col">Data</th><th scope="col" class="text-end">Kwota</th><th scope="col">Status</th></tr></thead>
      <tbody>
      <?php foreach ($st['docs_open'] as $d): $hint = edok_bank_doc_hint($d); $in = ($d['kierunek'] ?? 'wydatek') === 'przychod'; $pay = isset($doZaplaty) && in_array($d, $doZaplaty, true); ?>
        <tr>
          <?php if (!empty($doZaplaty)): ?><td><?php if ($pay): ?><input type="checkbox" class="form-check-input m-pay" value="<?= (int)$d['id'] ?>" aria-label="Zapłać <?= h($hint['number']) ?>"><?php endif; ?></td><?php endif; ?>
          <td><a href="<?= h($hint['url']) ?>" data-doc-tip title="<?= h(edok_bank_doc_title($hint)) ?>"><?= h($hint['number']) ?></a><div class="text-muted"><?= h($hint['typ']) ?><?= $hint['nr_faktury'] !== '' ? ' ' . h($hint['nr_faktury']) : '' ?></div></td>
          <td><?= h($hint['kontrahent']) ?></td>
          <td class="text-nowrap"><?= h($hint['data']) ?></td>
          <td class="text-end text-nowrap fw-semibold <?= $in ? 'text-success' : 'text-danger' ?>"><?= $in ? '+' : '−' ?><?= h($hint['kwota']) ?></td>
          <td><?= h($hint['status']) ?>
            <?php if ($pay): foreach (edokPayChecks($d) as $pc): ?>
            <div class="<?= $pc['level'] === 'ok' ? 'text-success' : ($pc['level'] === 'danger' ? 'text-danger fw-semibold' : 'text-warning-emphasis') ?>"><i class="bi bi-<?= $pc['level'] === 'ok' ? 'shield-check' : 'exclamation-octagon' ?>" aria-hidden="true"></i> <?= h($pc['msg']) ?></div>
            <?php endforeach; endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php else: $zam = edokMonthClosed($ym); $ksiegowa = (string)org_setting('edok_ksiegowa_email'); ?>
<section class="card shadow-sm" aria-labelledby="k6">
  <div class="card-header py-2 d-flex align-items-center gap-2 flex-wrap">
    <h2 class="h6 mb-0" id="k6">6. Zakończenie</h2>
    <?php if ($zam): ?><span class="badge bg-success">Zamknięty <?= h(date('d.m.Y H:i', strtotime($zam['closed_at']))) ?><?= $zam['closed_name'] !== '' ? ' · ' . h($zam['closed_name']) : '' ?></span><?php endif; ?>
  </div>
  <div class="card-body small">
    <ol class="mb-3">
      <li>Doprowadź dokumenty do akceptacji: w obiegu jest <?= (int)$st['in_flow'] ?> dok. z tego miesiąca.
        <a href="<?= APP_URL ?>/edok/pending.php">Czeka na Twoją akceptację</a> · <a href="<?= h(APP_URL . '/edok/index.php?' . http_build_query(['status' => 'w_obiegu', 'mies' => $ym])) ?>">w obiegu z <?= h(edokMonthLabel($ym)) ?></a>.</li>
      <li>Zapłać zaakceptowane wydatki: plik przelewów utworzysz w <a href="<?= h($stepUrl(5)) ?>">kroku 5</a> albo w <a href="<?= APP_URL ?>/edok/preliminarz.php">Preliminarzu</a> (tam też ZUS).</li>
      <li>Zamknij miesiąc i wyślij podsumowanie księgowej.</li>
    </ol>
    <?php
      $uid = (int)(current_user()['id'] ?? 0);
      $rp = edokReconcilePlan($ym, $uid);
      $pinOk = edok_pin_is_set($uid);
      $doPodpisu = array_filter($rp['sign'], fn($x) => $x['steps']);
      $maCoRobic = $doPodpisu || $rp['relink'] || $rp['own'] || $rp['date'];
    ?>
    <?php if ($maCoRobic): ?>
    <p><button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#mApprove"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Zaksięguj i zatwierdź <?= h(edokMonthLabel($ym)) ?></button></p>
    <div class="modal fade" id="mApprove" tabindex="-1" aria-labelledby="mApproveTitle" aria-hidden="true" data-edok-modal>
     <div class="modal-dialog modal-lg modal-dialog-scrollable">
      <form method="post" action="<?= h(route('edokMonth.approve')) ?>" class="modal-content"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
        <div class="modal-header"><h5 class="modal-title" id="mApproveTitle">Podsumowanie: <?= h(edokMonthLabel($ym)) ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button></div>
        <div class="modal-body small">
          <?php $pv = edokMonthPivot($ym); ?>
          <h6>Zestawienie miesiąca (tabela przestawna)</h6>
          <div class="table-responsive"><table class="table table-sm table-bordered mb-3">
            <caption class="visually-hidden">Przychody i wydatki według rodzaju działalności i projektu</caption>
            <thead class="table-light"><tr><th scope="col">Rodzaj działalności</th><th scope="col">Projekt</th><th scope="col" class="text-end">Przychody</th><th scope="col" class="text-end">Wydatki</th><th scope="col" class="text-end">Saldo</th><th scope="col" class="text-end">Dok.</th></tr></thead>
            <tbody>
            <?php foreach ($pv['rows'] as $r): $saldo = $r['in'] - $r['out']; ?>
              <tr><th scope="row" class="fw-normal"><?= h($r['rodzaj']) ?></th><td><?= h($r['projekt'] ?: '—') ?></td>
                <td class="text-end text-success text-nowrap"><?= $r['in'] ? h($fmt($r['in'])) : '' ?></td><td class="text-end text-danger text-nowrap"><?= $r['out'] ? h($fmt($r['out'])) : '' ?></td>
                <td class="text-end text-nowrap fw-semibold <?= $saldo < 0 ? 'text-danger' : 'text-success' ?>"><?= h($fmt($saldo)) ?></td><td class="text-end"><?= (int)$r['n'] ?></td></tr>
            <?php endforeach; $saldoAll = $pv['sum']['in'] - $pv['sum']['out']; ?>
            </tbody>
            <tfoot class="table-light"><tr><th scope="row" colspan="2">Razem</th><td class="text-end text-success fw-semibold text-nowrap"><?= h($fmt($pv['sum']['in'])) ?></td><td class="text-end text-danger fw-semibold text-nowrap"><?= h($fmt($pv['sum']['out'])) ?></td>
              <td class="text-end fw-bold text-nowrap <?= $saldoAll < 0 ? 'text-danger' : 'text-success' ?>"><?= h($fmt($saldoAll)) ?></td><td class="text-end"><?= (int)$pv['sum']['n'] ?></td></tr></tfoot>
          </table></div>

          <?php if ($rp['relink']): ?>
          <h6>Płatności przepięte na faktury (zdublowany dokument z wyciągu zostanie wycofany)</h6>
          <div class="table-responsive"><table class="table table-sm mb-3"><thead class="table-light"><tr><th scope="col">Dokument z wyciągu</th><th scope="col">Wpłata</th><th scope="col">Faktura</th><th scope="col">Dopasowanie</th></tr></thead><tbody>
          <?php foreach ($rp['relink'] as $x): ?><tr><td><?= h($x['doc']['number']) ?></td><td class="text-nowrap"><?= h(number_format((float)$x['tx']['kwota'], 2, ',', ' ')) ?> zł, <?= h(date('d.m.Y', strtotime($x['tx']['data_waluty']))) ?></td><td><strong><?= h($x['invoice']['number']) ?></strong> <?= h($x['invoice']['nr_faktury']) ?></td><td><?= h($x['why']) ?></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php endif; ?>
          <?php if ($rp['own']): ?>
          <h6>Przelewy własne wycofane z przychodów</h6>
          <div class="table-responsive"><table class="table table-sm mb-3"><thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col" class="text-end">Kwota</th><th scope="col">Tytuł</th></tr></thead><tbody>
          <?php foreach ($rp['own'] as $x): ?><tr><td><?= h($x['doc']['number']) ?></td><td class="text-end text-nowrap"><?= h(number_format((float)$x['tx']['kwota'], 2, ',', ' ')) ?> zł</td><td><?= h(mb_substr((string)$x['tx']['tytul'], 0, 70)) ?></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php endif; ?>
          <?php if ($rp['date']): ?>
          <h6>Data wpływu = data wystawienia</h6>
          <div class="table-responsive"><table class="table table-sm mb-3"><thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col">Faktura</th><th scope="col">Było</th><th scope="col">Będzie</th></tr></thead><tbody>
          <?php foreach ($rp['date'] as $x): ?><tr><td><?= h($x['number']) ?></td><td><?= h($x['nr_faktury']) ?></td><td><?= h($x['data_wplywu'] ?: '—') ?></td><td><?= h($x['data_wystawienia']) ?></td></tr><?php endforeach; ?>
          </tbody></table></div>
          <?php endif; ?>
          <h6>Dokumenty do zatwierdzenia (<?= count($doPodpisu) ?>)</h6>
          <?php if (!$doPodpisu): ?><p class="text-muted">Brak dokumentów, które możesz teraz podpisać.</p><?php else: ?>
          <div class="table-responsive"><table class="table table-sm mb-3"><thead class="table-light"><tr><th scope="col">Dokument</th><th scope="col">Kontrahent</th><th scope="col">Wystawiona</th><th scope="col" class="text-end">Kwota</th><th scope="col">Co się stanie</th></tr></thead><tbody>
          <?php foreach ($doPodpisu as $x): $hint = edok_bank_doc_hint($x['doc']); $err = $x['steps'][0]['errors'] ?? []; $last = end($x['steps']); ?>
            <tr><td><?= h($hint['number']) ?></td><td><?= h($hint['kontrahent']) ?></td><td class="text-nowrap"><?= h($hint['data']) ?></td><td class="text-end text-nowrap"><?= h($hint['kwota']) ?></td>
              <td><?= $err ? '<span class="text-danger">nie zostanie podpisany: ' . h(implode(' ', $err)) . '</span>'
                : '<span class="text-success">' . h(implode(' → ', array_map(fn($p) => $p['label'], array_filter($x['steps'], fn($p) => !$p['errors'])))) . '</span>' . ($last['errors'] ? '<br><span class="text-warning-emphasis">zatrzyma się na „' . h($last['label']) . '”: ' . h(implode(' ', $last['errors'])) . '</span>' : '') ?></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
          <?php endif; ?>
          <p class="text-muted mb-0">Miesiąc dokumentu liczy się od daty wystawienia (dla faktur sprzedaży). Decyzje akceptacji zapiszą się z dzisiejszą datą i Twoim podpisem PIN, a każda zmiana trafi do historii dokumentu.</p>
        </div>
        <div class="modal-footer flex-wrap">
          <?php if ($pinOk): ?>
          <label class="form-label mb-0 me-1" for="ma_pin">PIN</label>
          <input type="password" id="ma_pin" name="pin" class="form-control form-control-sm" style="width:8rem" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" <?= $doPodpisu ? 'required' : '' ?>>
          <?php else: ?><span class="me-auto">Do podpisu potrzebny jest PIN: <a href="<?= APP_URL ?>/edok/ustaw_pin.php">ustaw PIN</a>.</span><?php endif; ?>
          <div class="form-check me-auto ms-2"><input type="checkbox" class="form-check-input" id="ma_chk" name="checked" value="1" required><label class="form-check-label" for="ma_chk">Sprawdziłem podsumowanie</label></div>
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button class="btn btn-success"<?= $pinOk || !$doPodpisu ? '' : ' disabled' ?>><i class="bi bi-check2-all" aria-hidden="true"></i> Sprawdziłem</button>
        </div>
      </form>
     </div>
    </div>
    <script>document.addEventListener('DOMContentLoaded', function () { var m = document.getElementById('mApprove'); if (m) document.body.appendChild(m); });</script>
    <?php endif; ?>
    <p>Stan miesiąca: <?= (int)$st['docs'] ?> dokumentów, <span class="text-success fw-semibold">+<?= h($fmt($st['in'])) ?> zł</span>, <span class="text-danger fw-semibold">−<?= h($fmt($st['out'])) ?> zł</span>, operacje z wyciągów rozliczone <?= (int)$st['tx_done'] ?> z <?= (int)$st['tx'] ?>.</p>

    <?php if (!$zam): ?>
    <?php $braki = array_filter([count($st['to_describe']) ? count($st['to_describe']) . ' do opisania' : '', $open ? $open . ' operacji bez dokumentu' : '', $st['in_flow'] ? $st['in_flow'] . ' w obiegu' : '']); ?>
    <?php if ($braki): ?><div class="alert alert-warning py-2">Zostało: <?= h(implode(', ', $braki)) ?>. Miesiąc możesz zamknąć mimo to, a braki trafią do podsumowania.</div><?php endif; ?>
    <form method="post" action="<?= h(route('edokMonth.close')) ?>" data-busy="Zamykam i tworzę PDF…" onsubmit="return confirm('Zamknąć <?= h(edokMonthLabel($ym)) ?>? Dokumenty dodane później do tego miesiąca dostaną ostrzeżenie.');"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
      <button class="btn btn-primary"><i class="bi bi-lock" aria-hidden="true"></i> Zamknij miesiąc</button>
    </form>
    <?php else: ?>
    <div class="d-flex flex-wrap gap-2 mb-3">
      <a class="btn btn-sm btn-outline-primary" href="<?= h(route('edokMonth.pdf', ['ym' => $ym])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF podsumowania<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
      <?php if (is_admin() || edok_has_role('ksiegowy')): ?>
      <form method="post" action="<?= h(route('edokMonth.reopen')) ?>" onsubmit="return confirm('Otworzyć <?= h(edokMonthLabel($ym)) ?> ponownie?');"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-unlock" aria-hidden="true"></i> Otwórz ponownie</button></form>
      <?php endif; ?>
    </div>
    <?php if ($zam['sent_at'] !== ''): ?><p class="text-success">Wysłano na <?= h($zam['sent_to']) ?>, <?= h(date('d.m.Y H:i', strtotime($zam['sent_at']))) ?>.</p><?php endif; ?>
    <form method="post" action="<?= h(route('edokMonth.send')) ?>" class="border rounded p-2" style="max-width:40rem"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
      <label class="form-label fw-semibold mb-1" for="m_mail">Wyślij podsumowanie księgowej</label>
      <input type="email" id="m_mail" name="email" class="form-control form-control-sm mb-2" value="<?= h($ksiegowa) ?>" required>
      <div class="text-muted mb-1">Temat: Rozliczenie miesiąca <?= h(edokMonthLabel($ym)) ?> (EdEK)</div>
      <div class="border bg-white p-2 mb-2"><?= edokMonthMailText($ym) ?><br><?= h((string)(current_user()['name'] ?? '')) ?><br><?= h(ORG_NAME) ?><br><span class="text-muted">Załącznik: rozliczenie_<?= h($ym) ?>.pdf</span></div>
      <div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="m_conf" name="confirm" value="1" required><label class="form-check-label" for="m_conf">Sprawdziłem treść i adres, wyślij</label></div>
      <button class="btn btn-sm btn-success"><i class="bi bi-send" aria-hidden="true"></i> Wyślij</button>
    </form>
    <?php endif; ?>

    <?php if (is_admin()): ?>
    <details class="mt-3"><summary>Ustawienia: adresy księgowej i codziennego podsumowania</summary>
      <form method="post" action="<?= h(route('edokMonth.settings')) ?>" class="mt-2" style="max-width:40rem"><?= Router::csrfField() ?><input type="hidden" name="ym" value="<?= h($ym) ?>">
        <label class="form-label mb-1" for="s_k">E-mail księgowej (podpowiadany przy wysyłce)</label>
        <input type="text" id="s_k" name="ksiegowa" class="form-control form-control-sm mb-2" value="<?= h($ksiegowa) ?>">
        <label class="form-label mb-1" for="s_d">Codzienne podsumowanie EdEK o 7:00 (adresy po przecinku, puste = wyłączone)</label>
        <input type="text" id="s_d" name="digest" class="form-control form-control-sm mb-2" value="<?= h((string)org_setting('edok_digest_emails')) ?>">
        <button class="btn btn-sm btn-outline-primary">Zapisz</button>
      </form>
    </details>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<nav class="mk-nav" aria-label="Nawigacja kreatora">
  <?php if ($krok > 1): ?><a class="btn btn-outline-secondary" href="<?= h($stepUrl($krok - 1)) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz: <?= h($kroki[$krok - 1][0]) ?></a><?php else: ?><span></span><?php endif; ?>
  <?php if ($krok < 6): ?><a class="btn btn-primary" href="<?= h($stepUrl($krok + 1)) ?>">Dalej: <?= h($kroki[$krok + 1][0]) ?> <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
  <?php else: ?><a class="btn btn-primary" href="<?= APP_URL ?>/edok/index.php">Wróć do listy EdEK</a><?php endif; ?>
</nav>

<script src="<?= APP_URL ?>/modules/edok_import/view/docPicker.js?v=1" data-url="<?= h(APP_URL . '/modules/edok_import/router.php?_route=/docs') ?>"></script>
<div class="modal fade" id="mOcrModal" tabindex="-1" aria-labelledby="mOcrModalT" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
 <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="mOcrModalT">Odczyt plików</h5></div>
  <div class="modal-body">
    <div class="progress mb-2" style="height:1.4rem"><div class="progress-bar" id="mOcrModalBar" role="progressbar" aria-label="Postęp odczytu" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width:0%">0%</div></div>
    <p class="small mb-2" id="mOcrModalCount" aria-live="polite"></p>
    <ol id="m_progress" class="small mb-0 ps-3"></ol>
  </div>
  <div class="modal-footer"><span id="mOcrModalSum" class="me-auto small" role="status"></span><button type="button" class="btn btn-primary" id="mOcrModalClose" disabled>Trwa odczyt…</button></div>
 </div></div></div>
<script>
function strony(n) { return n === 1 ? 'strona' : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14) ? 'strony' : 'stron'); }
var mPay = document.getElementById('mPay');
if (mPay) mPay.addEventListener('submit', function (e) {
  var ids = Array.prototype.map.call(document.querySelectorAll('.m-pay:checked'), function (c) { return c.value; });
  if (!ids.length) { e.preventDefault(); alert('Zaznacz wydatki do zapłaty.'); return; }
  document.getElementById('mPayIds').value = ids.join(',');
});
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button');
    if (b) { b.disabled = true; b.textContent = f.dataset.busy; }
  });
});
(function () {
  var form = document.getElementById('mFiles');
  if (!form) return;
  // Okienko postępu odczytu (polecenie 2026-11-30: „informacje o odczycie w okienku”)
  function prog(mid) {
    var m = document.getElementById(mid); if (!m) return null;
    if (m.parentNode !== document.body) document.body.appendChild(m);
    var inst = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(m) : null;
    var bar = document.getElementById(mid + 'Bar'), cnt = document.getElementById(mid + 'Count'), sum = document.getElementById(mid + 'Sum'), cls = document.getElementById(mid + 'Close');
    return {
      open: function (total) { if (inst) inst.show(); this.step(0, total); sum.textContent = ''; cls.disabled = true; cls.textContent = 'Trwa odczyt…'; },
      step: function (done, total, what) { var p = total ? Math.round(done * 100 / total) : 0; bar.style.width = p + '%'; bar.textContent = p + '%'; bar.setAttribute('aria-valuenow', p); cnt.textContent = done + ' z ' + total + (what ? ': ' + what : ''); },
      finish: function (text, label, onClose) { sum.textContent = text; cls.disabled = false; cls.textContent = label; cls.onclick = onClose; cls.focus(); }
    };
  }
  var url = <?= json_encode(route('edokMonth.file')) ?>, ocrUrl = <?= json_encode(route('edokImport.ocr')) ?>, csrf = <?= json_encode(Router::csrfToken()) ?>;
  async function post(u, fd) {
    var res = await fetch(u, { method: 'POST', body: fd, credentials: 'same-origin' });
    var txt = await res.text();
    try { return JSON.parse(txt); }
    catch (pe) { return { ok: false, msg: 'serwer zwrócił ' + res.status + ': ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) }; }
  }
  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    var files = Array.prototype.slice.call(document.getElementById('m_files').files);
    if (!files.length) return;
    var btn = document.getElementById('m_btn'), list = document.getElementById('m_progress');
    btn.disabled = true; list.innerHTML = '';
    var okN = 0, bad = 0, pr = prog('mOcrModal');
    if (pr) pr.open(files.length);
    // wyciągi najpierw: faktury założone potem dopasują się do już zapisanych operacji
    files.sort(function (a, b) { var s = /\.(sta|txt|mt940|exp|pli|csv)$/i; return (s.test(b.name) ? 1 : 0) - (s.test(a.name) ? 1 : 0); });
    for (var i = 0; i < files.length; i++) {
      var li = document.createElement('li');
      li.textContent = files[i].name + ': wczytuję…';
      list.appendChild(li);
      if (pr) pr.step(i, files.length, files[i].name);
      var fd = new FormData();
      fd.append('_csrf', csrf); fd.append('file', files[i]); fd.append('split', document.getElementById('m_split').checked ? '1' : '0');
      try {
        var j = await post(url, fd);
        if (j.ok && j.pending && j.pending.length) {
          var pb = 0;
          for (var k = 0; k < j.pending.length; k++) {
            li.textContent = files[i].name + ': ' + j.msg + ', odczyt strony ' + (k + 1) + ' z ' + j.pending.length + '…';
            var f2 = new FormData(); f2.append('_csrf', csrf); f2.append('id', j.pending[k]);
            try { var r2 = await post(ocrUrl, f2); if (!r2.ok) pb++; } catch (e2) { pb++; }
          }
          li.textContent = files[i].name + ': ' + j.pending.length + ' ' + strony(j.pending.length) + ', odczytano ' + (j.pending.length - pb) + (pb ? ', z błędem ' + pb : '');
          if (pb === j.pending.length) { li.className = 'text-danger'; bad++; } else okN++;
        } else {
          li.textContent = files[i].name + ': ' + (j.ok ? j.msg : 'błąd: ' + (j.msg || j.error || 'nieznany'));
          if (j.ok) okN++; else { li.className = 'text-danger'; bad++; }
        }
      } catch (err) { li.textContent = files[i].name + ': błąd połączenia'; li.className = 'text-danger'; bad++; }
    }
    btn.disabled = false;
    if (pr) pr.step(files.length, files.length);
    if (!okN) { if (pr) pr.finish('Żaden plik się nie wczytał, nic nie zostało zapisane.', 'Zamknij', function () { bootstrap.Modal.getInstance(document.getElementById('mOcrModal')).hide(); }); return; }
    var go = function () { document.getElementById('mCommit').submit(); };
    if (pr) pr.finish('Wczytano ' + okN + ' z ' + files.length + (bad ? '. Pliki z błędem są na czerwono, wrzuć je jeszcze raz.' : '.') + ' Dalej system założy dokumenty i dopasuje wyciągi.', 'Załóż dokumenty i dopasuj', go);
    else go();
  });
})();
</script>
