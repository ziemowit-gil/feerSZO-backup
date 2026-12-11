<?php
/** Retencja — reguły, wykonanie, blokady prawne, historia, dokumentacja papierowa. Zmienne: $rows, $auto, $holds, $runs, $paper. */
$PAGE_TITLE = 'Retencja danych'; $active = 'rodo.retention';
include __DIR__ . '/_head.php';
?>
<p class="text-muted" style="max-width:52rem">Reguła mówi, jak długo trzymamy dane i co potem: <strong>tylko raport</strong>, <strong>anonimizacja</strong> (czyści dane osobowe według mapy danych, zostawia rekord do statystyk) albo <strong>usunięcie wierszy</strong> (dzienniki techniczne). Zbiorów trzymanych z mocy prawa (umowy, księgowość) nie można usuwać ani anonimizować stąd. Rekordy z blokadą prawną są zawsze pomijane.</p>

<form method="post" action="<?= h(route('rodo.retention.auto')) ?>" class="card card-body mb-3"><?= csrf_field() ?>
  <div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" role="switch" id="ret-auto" name="auto" value="1"<?= $auto ? ' checked' : '' ?> aria-describedby="ret-auto-h">
    <label class="form-check-label fw-semibold" for="ret-auto">Wykonuj automatycznie (raz na dobę, w nocy)</label></div>
  <p class="small text-muted mb-2" id="ret-auto-h">Dotyczy tylko reguł z zaznaczonym „auto”. Wyłączone = nic nie dzieje się samo; „Wykonaj teraz” działa zawsze.</p>
  <div><button class="btn btn-sm btn-outline-primary" type="submit">Zapisz</button></div>
</form>

<div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Reguły retencji</caption>
<thead><tr><th scope="col">Zbiór</th><th scope="col">Tabela.kolumna daty</th><th scope="col">Okres (mies.)</th><th scope="col">Akcja</th><th scope="col" class="text-end">Wierszy</th><th scope="col" class="text-end">Po terminie</th><th scope="col">Ostatnio</th><th scope="col">Wykonaj</th></tr></thead><tbody>
<?php foreach ($rows as $r): $fid = 'rr-' . (int)$r['id']; ?><tr>
  <td><?= h($r['zbior']) ?><?php if ($r['uwagi'] !== ''): ?><br><span class="small text-muted"><?= h($r['uwagi']) ?></span><?php endif; ?></td>
  <td><code><?= h($r['tabela'] . '.' . $r['kolumna_daty']) ?></code><?= $r['blokad'] ? '<br><span class="badge text-bg-secondary">blokad: ' . (int)$r['blokad'] . '</span>' : '' ?></td>
  <td><form method="post" action="<?= h(route('rodo.retention.rule', ['id' => (int)$r['id']])) ?>" id="<?= $fid ?>"><?= csrf_field() ?></form>
    <input form="<?= $fid ?>" class="form-control form-control-sm" style="width:5.5rem" type="number" min="1" max="1200" name="miesiecy" value="<?= (int)$r['miesiecy'] ?>" aria-label="Okres w miesiącach — <?= h($r['zbior']) ?>"></td>
  <td><select form="<?= $fid ?>" class="form-select form-select-sm" name="akcja" aria-label="Akcja po terminie — <?= h($r['zbior']) ?>"><?php foreach (RODO_RET_AKCJE as $k => $l): if (!in_array($k, $r['dozwolone'], true)) continue; ?><option value="<?= $k ?>"<?= $r['akcja'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
    <div class="form-check form-check-inline mt-1"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="auto" value="1" id="<?= $fid ?>-a"<?= !empty($r['auto']) ? ' checked' : '' ?>><label class="form-check-label small" for="<?= $fid ?>-a">auto</label></div>
    <div class="form-check form-check-inline mt-1"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="wylacz" value="1" id="<?= $fid ?>-w"><label class="form-check-label small" for="<?= $fid ?>-w">wyłącz regułę</label></div>
    <button form="<?= $fid ?>" class="btn btn-sm btn-outline-secondary mt-1" type="submit">Zapisz<span class="visually-hidden"> — <?= h($r['zbior']) ?></span></button></td>
  <?php if ($r['blad']): ?><td colspan="2" class="text-danger"><?= h($r['blad']) ?></td><?php else: ?><td class="text-end"><?= (int)$r['razem'] ?></td><td class="text-end <?= $r['kandydatow'] ? 'fw-bold' : '' ?>"><?= (int)$r['kandydatow'] ?></td><?php endif; ?>
  <td class="small"><?= h($r['ostatnio_at'] ?: '—') ?></td>
  <td><?php if ($r['akcja'] !== 'raport' && !$r['blad'] && $r['kandydatow']): ?>
    <form method="post" action="<?= h(route('rodo.retention.run', ['id' => (int)$r['id']])) ?>" class="d-flex gap-1"><?= csrf_field() ?>
      <label class="visually-hidden" for="<?= $fid ?>-t">Wpisz TAK, aby <?= $r['akcja'] === 'anonimizuj' ? 'zanonimizować' : 'usunąć' ?> <?= (int)$r['kandydatow'] ?> wierszy — <?= h($r['zbior']) ?></label>
      <input class="form-control form-control-sm" style="width:4.5rem" id="<?= $fid ?>-t" name="potwierdz" placeholder="TAK" autocomplete="off">
      <button class="btn btn-sm btn-outline-danger" type="submit"><?= $r['akcja'] === 'anonimizuj' ? 'Anonimizuj' : 'Usuń' ?></button></form>
  <?php else: ?><span class="small text-muted">—</span><?php endif; ?></td>
</tr><?php endforeach; ?></tbody></table></div>

<details class="mb-4"><summary class="fw-semibold">Dodaj regułę</summary>
<form method="post" action="<?= h(route('rodo.retention.save')) ?>" class="row g-2 align-items-end mt-1"><?= csrf_field() ?>
  <div class="col-md-2"><label class="form-label" for="r-z">Zbiór</label><input id="r-z" name="zbior" class="form-control form-control-sm"></div>
  <div class="col-md-3"><label class="form-label" for="r-t">Tabela</label><input id="r-t" name="tabela" class="form-control form-control-sm" required></div>
  <div class="col-md-2"><label class="form-label" for="r-c">Kolumna daty</label><input id="r-c" name="kolumna_daty" class="form-control form-control-sm" value="created_at" required></div>
  <div class="col-md-1"><label class="form-label" for="r-m">Mies.</label><input id="r-m" type="number" min="1" name="miesiecy" class="form-control form-control-sm" value="12"></div>
  <div class="col-md-3"><label class="form-label" for="r-u">Uwagi</label><input id="r-u" name="uwagi" class="form-control form-control-sm"></div>
  <div class="col-md-1"><button class="btn btn-sm btn-primary" type="submit">Dodaj</button></div>
</form></details>

<section class="mb-4" aria-labelledby="h-holds">
  <h2 class="h5" id="h-holds">Blokady prawne (legal hold)</h2>
  <p class="small text-muted">Rekord pod blokadą (np. toczące się postępowanie, roszczenie, kontrola) nie zostanie usunięty ani zanonimizowany — ani przez retencję, ani na wniosek osoby.</p>
  <div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Aktywne blokady prawne</caption>
  <thead><tr><th scope="col">Rekord</th><th scope="col">Powód</th><th scope="col">Do</th><th scope="col">Założył(a)</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead><tbody>
  <?php foreach ($holds as $hd): ?><tr><td><code><?= h($hd['tabela']) ?> #<?= (int)$hd['row_id'] ?></code></td><td><?= h($hd['powod']) ?></td><td><?= h($hd['do_dnia'] ?: 'do odwołania') ?></td>
    <td class="small"><?= h(($hd['autor'] ?: '—') . ', ' . substr((string)$hd['created_at'], 0, 10)) ?></td>
    <td><form method="post" action="<?= h(route('rodo.hold.release', ['id' => (int)$hd['id']])) ?>" onsubmit="return confirm('Zdjąć blokadę? Rekord wróci do zwykłej retencji.')"><?= csrf_field() ?><button class="btn btn-sm btn-outline-secondary" type="submit">Zdejmij<span class="visually-hidden"> blokadę <?= h($hd['tabela']) ?> #<?= (int)$hd['row_id'] ?></span></button></form></td></tr><?php endforeach; ?>
  <?php if (!$holds): ?><tr><td colspan="5" class="text-muted">Brak aktywnych blokad.</td></tr><?php endif; ?>
  </tbody></table></div>
  <form method="post" action="<?= h(route('rodo.hold.add')) ?>" class="row g-2 align-items-end"><?= csrf_field() ?>
    <div class="col-md-3"><label class="form-label" for="h-t">Tabela *</label><input class="form-control form-control-sm" id="h-t" name="tabela" required aria-required="true" placeholder="np. crm_contacts"></div>
    <div class="col-md-2"><label class="form-label" for="h-r">Nr rekordu (id) *</label><input class="form-control form-control-sm" type="number" min="1" id="h-r" name="row_id" required aria-required="true"></div>
    <div class="col-md-4"><label class="form-label" for="h-p">Powód *</label><input class="form-control form-control-sm" id="h-p" name="powod" required aria-required="true" maxlength="500"></div>
    <div class="col-md-2"><label class="form-label" for="h-d">Do dnia</label><input class="form-control form-control-sm" type="date" id="h-d" name="do_dnia"></div>
    <div class="col-md-1"><button class="btn btn-sm btn-primary" type="submit">Załóż</button></div>
  </form>
</section>

<section class="mb-4" aria-labelledby="h-paper">
  <h2 class="h5" id="h-paper">Dokumentacja papierowa do brakowania</h2>
  <p class="small text-muted">Segregatory z archiwum EZD, którym minął okres przechowywania (kategoria B). Brakowanie przez protokół brakowania w archiwum zakładowym.</p>
  <?php if ($paper): ?><ul class="small"><?php foreach ($paper as $t): ?><li><?= h(($t['symbol'] ?? '') . ' ' . ($t['title'] ?? '')) ?> — kat. <?= h($t['kat_arch'] ?? '') ?>, rok brakowania <?= h((string)($t['rok_brakowania'] ?? '')) ?><?= ezd_teczka_lok($t) !== '' ? ' · miejsce: ' . h(ezd_teczka_lok($t)) : ' · <span class="text-muted">miejsce nieuzupełnione</span>' ?></li><?php endforeach; ?></ul>
  <a class="btn btn-sm btn-outline-primary" href="<?= h(APP_URL . '/ezd/archiwum/') ?>">Przejdź do archiwum zakładowego (protokół brakowania)</a>
  <?php else: ?><p class="small mb-0">Brak segregatorów do brakowania.</p><?php endif; ?>
</section>

<section aria-labelledby="h-runs">
  <h2 class="h5" id="h-runs">Historia wykonań</h2>
  <div class="table-responsive"><table class="table table-sm"><caption class="visually-hidden">Ostatnie wykonania retencji</caption>
  <thead><tr><th scope="col">Kiedy</th><th scope="col">Tabela</th><th scope="col">Akcja</th><th scope="col" class="text-end">Wierszy</th><th scope="col" class="text-end">Pominięto (blokada)</th><th scope="col">Tryb</th></tr></thead><tbody>
  <?php foreach ($runs as $x): ?><tr><td class="small"><?= h(substr((string)$x['at'], 0, 16)) ?></td><td><code><?= h($x['tabela']) ?></code></td><td><?= h(RODO_RET_AKCJE[$x['akcja']] ?? $x['akcja']) ?></td><td class="text-end"><?= (int)$x['liczba'] ?></td><td class="text-end"><?= (int)$x['pominieto_blokada'] ?></td>
    <td class="small"><?= $x['tryb'] === 'cron' ? 'automatycznie' : h('ręcznie' . ($x['kto'] ? ' — ' . $x['kto'] : '')) ?></td></tr><?php endforeach; ?>
  <?php if (!$runs): ?><tr><td colspan="6" class="text-muted">Jeszcze nic nie wykonano.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<?php include __DIR__ . '/_foot.php'; ?>
