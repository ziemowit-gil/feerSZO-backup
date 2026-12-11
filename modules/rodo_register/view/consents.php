<?php
/** Historia zgód. Zmienne: $rows, $f (filtry), $subject (historia jednej osoby lub null), $nowe (dopisane przy tym wejściu). */
$PAGE_TITLE = 'Historia zgód'; $active = 'rodo.consents';
include __DIR__ . '/_head.php';
$stan = fn(int $g) => $g ? '<span class="badge text-bg-success"><i class="bi bi-check-lg" aria-hidden="true"></i> udzielona</span>' : '<span class="badge text-bg-danger"><i class="bi bi-x-lg" aria-hidden="true"></i> odmowa / cofnięta</span>';
$tabela = function (array $rows, bool $osoba) use ($stan) { ?>
  <div class="table-responsive"><table class="table table-sm align-middle"><caption class="visually-hidden">Zdarzenia zgód</caption>
  <thead><tr><th scope="col">Kiedy</th><?php if ($osoba): ?><th scope="col">Osoba</th><?php endif; ?><th scope="col">Zgoda</th><th scope="col">Stan</th><th scope="col">Źródło</th><th scope="col">Kto / IP</th><th scope="col">Uwagi</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr>
    <td class="small text-nowrap"><?= h(substr((string)$r['event_at'], 0, 16)) ?></td>
    <?php if ($osoba): ?><td><a href="<?= h(route('rodo.consents', ['subj' => $r['subject_type'], 'sid' => (int)$r['subject_id']])) ?>"><?= h($r['subject_name'] ?: '#' . $r['subject_id']) ?></a><br><span class="small text-muted"><?= h(ConsentLog::SUBJECTS[$r['subject_type']] ?? $r['subject_type']) ?></span></td><?php endif; ?>
    <td><?= h(ConsentLog::KINDS[$r['kind']] ?? $r['kind']) ?></td><td><?= $stan((int)$r['granted']) ?></td>
    <td class="small"><?= h($r['source']) ?><?= $r['source_ref'] !== '' ? '<br><span class="text-muted">' . h($r['source_ref']) . '</span>' : '' ?></td>
    <td class="small"><?= h($r['actor'] ?: '—') ?><?= $r['ip'] !== '' ? '<br><span class="text-muted">' . h($r['ip']) . '</span>' : '' ?></td>
    <td class="small"><?= h($r['note']) ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="text-muted">Brak zdarzeń.</td></tr><?php endif; ?>
  </tbody></table></div>
<?php };
?>
<p class="text-muted" style="max-width:50rem">Każda zmiana zgody (udzielenie, odmowa, cofnięcie) z naboru, umów szkoleniowych, umów wolontariackich i kont. Wpis powstaje tylko przy zmianie stanu<?= $nowe ? ' · przy tym wejściu dopisano ' . (int)$nowe . ' zdarzeń' : '' ?>.</p>
<?php if ($subject): $nm = $subject['rows'][0]['subject_name'] ?? ''; ?>
  <h2 class="h5">Historia: <?= h($nm ?: '#' . $subject['id']) ?> <span class="small text-muted">(<?= h(ConsentLog::SUBJECTS[$subject['type']]) ?>)</span></h2>
  <?php $tabela($subject['rows'], false); ?>
  <p><a href="<?= h(route('rodo.consents')) ?>">Wszystkie zdarzenia</a></p>
<?php else: ?>
<form method="get" action="<?= h(strtok(route('rodo.consents'), '?')) ?>" class="row g-2 align-items-end mb-3">
  <input type="hidden" name="_route" value="/zgody">
  <div class="col-sm-4"><label class="form-label" for="c-q">Osoba</label><input class="form-control" id="c-q" name="q" value="<?= h($f['q']) ?>"></div>
  <div class="col-sm-3"><label class="form-label" for="c-k">Zgoda</label><select class="form-select" id="c-k" name="kind"><option value="">wszystkie</option><?php foreach (ConsentLog::KINDS as $k => $l): ?><option value="<?= h($k) ?>"<?= $f['kind'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-sm-3"><label class="form-label" for="c-t">Kto</label><select class="form-select" id="c-t" name="type"><option value="">wszyscy</option><?php foreach (ConsentLog::SUBJECTS as $k => $l): ?><option value="<?= h($k) ?>"<?= $f['type'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit">Filtruj</button></div>
</form>
<?php $tabela($rows, true); ?>
<?php endif; ?>
<?php include __DIR__ . '/_foot.php'; ?>
