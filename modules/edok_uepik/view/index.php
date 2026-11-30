<?php
/**
 * modules/edok_uepik/view/index.php — kontrola miesiąca: blokady, uwagi, do wpisania w UEPIK, import wydruku z UEPIK.
 * Zmienne: $ym, $analiza, $pending, $podglad, $closed, $can, $self.
 */
$fmt = fn(float $v) => number_format($v, 2, ',', ' ');
$blok = array_values(array_filter($analiza, fn($p) => $p['waga'] === 'blok'));
$uwagi = array_values(array_filter($analiza, fn($p) => $p['waga'] !== 'blok'));
$prev = date('Y-m', strtotime($ym . '-01 -1 month')); $next = date('Y-m', strtotime($ym . '-01 +1 month'));
$mLabel = function_exists('edokMonthLabel') ? edokMonthLabel($ym) : $ym;
$grp = function (array $lista): array { $g = []; foreach ($lista as $p) $g[$p['kind']][] = $p; return $g; };
?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
  <h1 class="h4 mb-0"><i class="bi bi-clipboard-check" aria-hidden="true"></i> Kontrola miesiąca: UEPIK i wyciągi</h1>
  <div class="d-flex gap-2 align-items-center">
    <div class="btn-group btn-group-sm" role="group" aria-label="Miesiąc">
      <a class="btn btn-outline-secondary" href="<?= h($self . '?ym=' . $prev) ?>" aria-label="Poprzedni miesiąc">‹</a>
      <span class="btn btn-outline-secondary disabled fw-semibold" aria-current="true"><?= h($mLabel) ?></span>
      <a class="btn btn-outline-secondary" href="<?= h($self . '?ym=' . $next) ?>" aria-label="Następny miesiąc">›</a>
    </div>
    <a href="<?= APP_URL ?>/modules/edok_import/router.php?_route=/miesiac&amp;ym=<?= h($ym) ?>" class="btn btn-sm btn-outline-primary">Rozlicz miesiąc</a>
    <a href="<?= APP_URL ?>/edok/index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left" aria-hidden="true"></i> EdEK</a>
  </div>
</div>
<?= flash_html() ?>
<p class="small text-muted">Wpisanie do UEPIK sprawdzam dla dokumentów od <?= h(date('m.Y', strtotime(EDOK_UEPIK_OD . '-01'))) ?>.</p>

<div class="p-3 mb-3 border-start border-5 bg-white <?= $blok ? 'border-danger' : 'border-success' ?>" role="status">
  <?php if ($blok): ?>
  <strong class="text-danger"><i class="bi bi-lock-fill" aria-hidden="true"></i> Miesiąca nie da się zamknąć: <?= count($blok) ?> do zrobienia.</strong>
  <div class="small">Zamknięcie odblokuje się, gdy każdy zaakceptowany dokument będzie wpisany do UEPIK, akceptacje będą dokończone, a każda operacja z wyciągu będzie miała dokument.</div>
  <?php else: ?>
  <strong class="text-success"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> Wszystko się zgadza<?= $uwagi ? ', ale sprawdź uwagi niżej' : '' ?>.</strong>
  <?php endif; ?>
  <?php if ($closed): ?><div class="small mt-1">Miesiąc zamknięty <?= h(date('d.m.Y H:i', strtotime($closed['closed_at']))) ?> (<?= h($closed['closed_name']) ?>).</div><?php endif; ?>
</div>

<!-- Import wydruku z UEPIK -->
<?php if ($can): ?>
<section class="border bg-light p-3 mb-4" aria-labelledby="uepImpH">
  <h2 class="h6" id="uepImpH"><i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i> Sprawdź wydrukiem z UEPIK</h2>
  <p class="small mb-2">Wgraj wydruk ewidencji z UEPIK NGO (PDF albo zdjęcie). Claude odczyta pozycje, a system dopasuje je do dokumentów EdEK. Przed oznaczeniem zobaczysz podgląd.</p>
  <form method="post" action="<?= h($self . '?_route=/import') ?>" enctype="multipart/form-data" class="d-flex gap-2 flex-wrap align-items-end" id="uepImpForm">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="ym" value="<?= h($ym) ?>">
    <div><label class="form-label small fw-semibold mb-1" for="uep_file">Wydruk z UEPIK</label><input type="file" class="form-control form-control-sm" id="uep_file" name="wydruk" accept=".pdf,.jpg,.jpeg,.png" required></div>
    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-magic" aria-hidden="true"></i> Odczytaj i porównaj</button>
    <span class="small text-muted" id="uepImpWait" hidden role="status"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Claude czyta wydruk, to może potrwać do 2 minut…</span>
  </form>
</section>
<script>document.getElementById('uepImpForm').addEventListener('submit', function () { document.getElementById('uepImpWait').hidden = false; });</script>
<?php endif; ?>

<?php if ($podglad): $m = $podglad['m']; ?>
<section class="border border-primary bg-white p-3 mb-4" id="podglad" aria-labelledby="uepPodH">
  <h2 class="h6" id="uepPodH">Wynik porównania: <?= h($podglad['plik']) ?> (<?= (int)$podglad['n'] ?> pozycji, <?= h(date('d.m.Y', strtotime($m['od']))) ?>–<?= h(date('d.m.Y', strtotime($m['do']))) ?>)</h2>
  <form method="post" action="<?= h($self . '?_route=/import-confirm') ?>">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="ym" value="<?= h($ym) ?>">
    <h3 class="h6 mt-3">Znalezione w EdEK (<?= count($m['matched']) ?>)</h3>
    <?php if ($m['matched']): ?>
    <div class="table-responsive"><table class="table table-sm align-middle">
      <thead><tr><th><span class="visually-hidden">Oznacz</span></th><th>UEPIK</th><th>EdEK</th><th class="text-end">Kwota</th><th>Dopasowanie</th><th>Uwagi</th></tr></thead><tbody>
      <?php foreach ($m['matched'] as $i => $x): $d = $x['doc']; $juz = !empty($d['uepik_at']); ?>
      <tr>
        <td><input type="checkbox" class="form-check-input" name="ids[]" value="<?= (int)$d['id'] ?>" <?= $juz || $d['status'] !== 'zaakceptowany' ? '' : 'checked' ?> <?= $juz ? 'disabled' : '' ?> aria-label="Oznacz <?= h($d['number']) ?> jako wpisany do UEPIK"></td>
        <td class="small"><?= h($x['row']['data']) ?> · <?= h($x['row']['nr']) ?><div class="text-muted"><?= h($x['row']['kontrahent']) ?><?= $x['row']['kategoria'] !== '' ? ' · ' . h($x['row']['kategoria']) : '' ?></div></td>
        <td class="small"><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$d['id'] ?>"><?= h($d['number']) ?></a> · <?= h($d['nr_faktury']) ?><div class="text-muted"><?= h($d['kontrahent_nazwa']) ?></div></td>
        <td class="text-end font-monospace"><?= $fmt($x['row']['kwota']) ?></td>
        <td class="small"><?= $x['how'] === 'nr' ? 'numer i kwota' : 'kwota i data (sprawdź)' ?></td>
        <td class="small"><?= $juz ? '<span class="badge text-bg-success">już oznaczony</span> ' : '' ?><?= $d['status'] !== 'zaakceptowany' ? '<span class="badge text-bg-warning">w EdEK: ' . h(mb_strtolower(EDOK_STATUSES[$d['status']]['label'] ?? $d['status'])) . '</span> ' : '' ?><?= $x['kat_eodok'] !== '' ? '<span class="text-danger">Inna kategoria: w EdEK „' . h($x['kat_eodok']) . '”</span>' : '' ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check2-square" aria-hidden="true"></i> Oznacz zaznaczone jako wpisane do UEPIK</button>
    <?php else: ?><p class="small text-muted">Żadna pozycja nie pasuje do dokumentów EdEK.</p><?php endif; ?>
  </form>
  <?php if ($m['brak_w_eodok']): ?>
  <h3 class="h6 mt-4 text-danger">Są w UEPIK, nie ma ich w EdEK (<?= count($m['brak_w_eodok']) ?>)</h3>
  <p class="small">Dodaj dokument w EdEK albo sprawdź w UEPIK, czy pozycja nie jest pomyłką lub dublem.</p>
  <ul class="small"><?php foreach ($m['brak_w_eodok'] as $r): ?><li><?= h($r['data']) ?> · <?= h($r['nr'] ?: 'bez numeru') ?> · <?= h($r['kontrahent']) ?> · <strong><?= $fmt($r['kwota']) ?> zł</strong><?= $r['kategoria'] !== '' ? ' · ' . h($r['kategoria']) : '' ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if ($m['brak_w_uepik']): ?>
  <h3 class="h6 mt-4 text-danger">Zaakceptowane w EdEK, brak ich na wydruku z UEPIK (<?= count($m['brak_w_uepik']) ?>)</h3>
  <p class="small">Te dokumenty trzeba wpisać do UEPIK.</p>
  <ul class="small"><?php foreach ($m['brak_w_uepik'] as $d): ?><li><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$d['id'] ?>"><?= h($d['number']) ?></a> · <?= h($d['nr_faktury']) ?> · <?= h($d['kontrahent_nazwa']) ?> · <strong><?= h($d['kwota_brutto']) ?> zł</strong> · <?= h(edok_transfer_label_klasyfikacja((string)$d['rodzaj_dzialalnosci'], (string)$d['projekt'])) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php foreach (['blok' => [$blok, 'Do zrobienia przed zamknięciem miesiąca', 'danger'], 'uwaga' => [$uwagi, 'Uwagi do sprawdzenia', 'warning']] as $w => [$lista, $tyt, $kol]): if (!$lista) continue; ?>
<section class="mb-4" aria-labelledby="uep_<?= $w ?>">
  <h2 class="h6 text-<?= $kol ?>" id="uep_<?= $w ?>"><?= h($tyt) ?> (<?= count($lista) ?>)</h2>
  <?php foreach ($grp($lista) as $kind => $items): ?>
  <?php if ($kind === 'uepik' && $can): ?>
  <form method="post" action="<?= h($self . '?_route=/mark') ?>" class="mb-3 border bg-white">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="on" value="1">
    <div class="d-flex justify-content-between align-items-center px-2 py-1 bg-light border-bottom"><strong class="small"><?= h(EDOK_UEPIK_KIND[$kind]) ?> (<?= count($items) ?>)</strong>
      <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check2-square" aria-hidden="true"></i> Zaznaczone: wpisane do UEPIK</button></div>
    <ul class="list-unstyled mb-0 small">
      <?php foreach ($items as $i => $p): ?>
      <li class="px-2 py-1 border-bottom d-flex gap-2"><input type="checkbox" class="form-check-input mt-1" name="ids[]" value="<?= (int)$p['doc'] ?>" id="uepm_<?= $i ?>"><label for="uepm_<?= $i ?>"><a href="<?= h($p['link']) ?>"><?= h($p['tytul']) ?></a><div class="text-muted"><?= h($p['todo']) ?></div></label></li>
      <?php endforeach; ?>
    </ul>
  </form>
  <?php else: ?>
  <div class="mb-3 border bg-white">
    <div class="px-2 py-1 bg-light border-bottom"><strong class="small"><?= h(EDOK_UEPIK_KIND[$kind] ?? $kind) ?> (<?= count($items) ?>)</strong></div>
    <ul class="list-unstyled mb-0 small">
      <?php foreach ($items as $p): ?>
      <li class="px-2 py-1 border-bottom"><a href="<?= h($p['link']) ?>" class="fw-semibold"><?= h($p['tytul']) ?></a>
        <div><span class="text-muted">Dlaczego:</span> <?= h($p['why']) ?></div>
        <div><span class="text-muted">Co zrobić:</span> <?= h($p['todo']) ?></div></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
  <?php endforeach; ?>
</section>
<?php endforeach; ?>

<?php if ($blok && is_admin() && !$closed): ?>
<details class="mb-4">
  <summary class="small text-danger" style="cursor:pointer">Zamknij miesiąc mimo braków (administrator)</summary>
  <form method="post" action="<?= APP_URL ?>/modules/edok_import/router.php?_route=/miesiac/zamknij" class="mt-2 p-2 border border-danger bg-white" onsubmit="return confirm('Zamknąć miesiąc mimo <?= count($blok) ?> braków? Powód trafi do dziennika zamknięcia.');">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="ym" value="<?= h($ym) ?>"><input type="hidden" name="override" value="1">
    <label class="form-label small fw-semibold" for="uep_pow">Powód (min. 10 znaków)</label>
    <textarea class="form-control form-control-sm mb-2" id="uep_pow" name="powod" rows="2" minlength="10" required></textarea>
    <button type="submit" class="btn btn-sm btn-danger">Zamknij mimo braków</button>
  </form>
</details>
<?php endif; ?>
