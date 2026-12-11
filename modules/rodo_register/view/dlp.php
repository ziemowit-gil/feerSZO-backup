<?php
/** Poczta: DLP — kontrola widocznych adresatów zewnętrznych. Zmienne: $s, $events, $total. */
$PAGE_TITLE = 'Poczta: kontrola adresatów'; $active = 'rodo.dlp';
include __DIR__ . '/_head.php';
?>
<p class="text-muted" style="max-width:52rem">Każda wiadomość z systemu (kolejka poczty) jest sprawdzana przed zapisaniem i przed wysłaniem. Jeśli w polach DO i DW jest więcej niż jeden adres spoza domen wewnętrznych, adresaci zobaczyliby swoje adresy nawzajem — to ujawnienie danych osobowych. Wtedy system przenosi zewnętrznych adresatów z DW do UDW albo blokuje wysyłkę.</p>
<form method="post" action="<?= h(route('rodo.dlp.save')) ?>" class="card card-body mb-4" style="max-width:44rem"><?= csrf_field() ?>
  <fieldset class="mb-3"><legend class="form-label fw-semibold fs-6">Gdy kilku zewnętrznych adresatów jest widocznych</legend>
    <?php foreach (MAIL_DLP_MODES as $k => $l): ?><div class="form-check"><input class="form-check-input" type="radio" name="mode" id="dlp-<?= $k ?>" value="<?= $k ?>"<?= $s['mode'] === $k ? ' checked' : '' ?>><label class="form-check-label" for="dlp-<?= $k ?>"><?= h(mb_strtoupper(mb_substr($l, 0, 1)) . mb_substr($l, 1)) ?><?= $k === 'udw' ? ' (zalecane — wiadomość dochodzi, ale „odpowiedz wszystkim” nie obejmie ukrytych)' : '' ?></label></div><?php endforeach; ?>
  </fieldset>
  <div class="mb-3"><label class="form-label fw-semibold" for="dlp-dom">Domeny wewnętrzne</label>
    <input class="form-control" id="dlp-dom" name="internal" value="<?= h(implode(', ', $s['internal'])) ?>" aria-describedby="dlp-dom-h" required aria-required="true">
    <div class="form-text" id="dlp-dom-h">Po przecinku. Liczy się dokładna domena — subdomeny (np. stud.feer.org.pl, konta kursantów) są traktowane jak zewnętrzne.</div></div>
  <div><button class="btn btn-primary btn-sm" type="submit">Zapisz</button></div>
</form>
<h2 class="h5">Zadziałania z ostatnich 90 dni (<?= (int)$total ?>)</h2>
<div class="table-responsive"><table class="table table-sm"><caption class="visually-hidden">Zadziałania kontroli adresatów</caption>
<thead><tr><th scope="col">Kiedy</th><th scope="col">Skutek</th><th scope="col">Kontekst</th><th scope="col" class="text-end">Zewn. widocznych</th><th scope="col" class="text-end">Do UDW</th><th scope="col">Domeny</th></tr></thead><tbody>
<?php foreach ($events as $e): $d = json_decode((string)($e['details'] ?? ''), true) ?: []; ?><tr>
  <td class="small"><?= h(substr((string)$e['created_at'], 0, 16)) ?></td>
  <td><?= ($d['tryb'] ?? '') === 'blokuj' ? '<span class="badge text-bg-danger">zablokowano</span>' : '<span class="badge text-bg-warning">przeniesiono do UDW</span>' ?></td>
  <td><code><?= h($d['kontekst'] ?? '') ?></code></td><td class="text-end"><?= (int)($d['zewn_widocznych'] ?? 0) ?></td><td class="text-end"><?= (int)($d['przeniesiono_do_udw'] ?? 0) ?></td>
  <td class="small"><?= h(implode(', ', (array)($d['domeny'] ?? []))) ?></td></tr><?php endforeach; ?>
<?php if (!$events): ?><tr><td colspan="6" class="text-muted">Brak zadziałań.</td></tr><?php endif; ?>
</tbody></table></div>
<?php include __DIR__ . '/_foot.php'; ?>
