<?php
/** modules/eSign/view/panel/show.php — szczegóły koperty. Zmienne: $e, $signers, $events, $chainOk, $mine, $flash. */
$PAGE_TITLE = mb_strimwidth((string)$e['title'], 0, 38, '…');
include dirname(__DIR__, 4) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i:s', (int)strtotime((string)$d)) : '';
$cls = ['w_toku' => 'primary', 'podpisana' => 'success', 'odrzucona' => 'danger', 'anulowana' => 'secondary', 'wygasla' => 'warning'];
$scls = ['podpisal' => 'success', 'odrzucil' => 'danger', 'zaproszony' => 'primary', 'otworzyl' => 'info', 'czeka' => 'secondary'];
$names = []; foreach ($signers as $s) $names[(int)$s['id']] = $s['name'];
$evLabel = ['utworzono' => 'Utworzono', 'zaproszenie' => 'Wysłano zaproszenie', 'przypomnienie' => 'Wysłano przypomnienie', 'termin_nadawca' => 'Ostrzeżenie nadawcy przed terminem', 'link_dla_zalogowanego' => 'Podpis z panelu SZO', 'otwarto' => 'Otwarto dokument',
            'kod_wyslany' => 'Wysłano kod', 'kod_bledny' => 'Błędny kod', 'zmiana_kanalu' => 'Kod przełączony z SMS na e-mail', 'nowa_wersja' => 'Korekta danych: nowa wersja dokumentu', 'podpis_uniewazniony' => 'Podpis unieważniony po korekcie', 'podpisano' => 'Podpisano', 'odrzucono' => 'Odrzucono', 'anulowano' => 'Anulowano',
            'wygasla' => 'Upłynął termin', 'wszyscy_podpisali' => 'Wszyscy podpisali', 'dokument_koncowy' => 'Dokument końcowy z pieczęcią', 'pieczec_blad' => 'Błąd pieczęci',
            'finalizacja_blad' => 'Błąd składania dokumentu', 'wyslano_egzemplarze' => 'Wysłano egzemplarze'];
$seal = $e['seal_info'] ? json_decode((string)$e['seal_info'], true) : null;
?>
<div class="container-fluid py-3" style="max-width:1100px">
  <p class="mb-2"><a href="<?= h(route('esign.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Podpis dokumentów</a></p>
  <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
    <div>
      <h1 class="h4 mb-1"><?= h($e['title']) ?></h1>
      <div class="small text-secondary d-flex flex-wrap gap-2 align-items-center">
        <span class="badge text-bg-<?= $cls[$e['status']] ?? 'secondary' ?>"><?= h(ESign::STATUSES[$e['status']] ?? $e['status']) ?></span>
        <span>Numer <b class="font-monospace"><?= h($e['public_code']) ?></b></span>
        <span>wysłał(a) <?= h($e['created_by_name']) ?>, <?= h($fmt($e['created_at'])) ?></span>
        <?php if ($e['status'] === 'w_toku'): ?><span>termin: <?= h($fmt($e['expires_at'])) ?></span><?php endif; ?>
        <?php if (str_starts_with((string)$e['source_type'], 'contract_') && $e['source_id']): ?><a href="<?= h(APP_URL) ?>/contracts/<?= h(substr((string)$e['source_type'], 9)) ?>/view.php?id=<?= (int)$e['source_id'] ?>">karta umowy</a><?php endif; ?>
        <?php if ($e['source_type'] === 'gen_doc' && $e['source_id']): ?><a href="<?= h(APP_URL) ?>/generator/view.php?id=<?= (int)$e['source_id'] ?>">dokument w generatorze</a><?php endif; ?>
      </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php require_once dirname(__DIR__, 2) . '/logic/ESignCorrections.php'; if (ESignCorrections::for($e)): ?>
        <a class="btn btn-outline-primary btn-sm" href="<?= h(route('esign.panelCorrect', ['id' => (int)$e['id']])) ?>"><i class="bi bi-pencil-square" aria-hidden="true"></i> Koryguj dane</a>
      <?php endif; ?>
      <?php if ($mine): ?>
        <form method="post" action="<?= h(route('esign.signSelf', ['id' => (int)$e['id']])) ?>"><?= Router::csrfField() ?><button class="btn btn-primary btn-sm"><i class="bi bi-pen" aria-hidden="true"></i> Podpisz teraz</button></form>
      <?php endif; ?>
      <?php if ($e['final_path']): ?>
        <a class="btn btn-success btn-sm" href="<?= h(route('esign.file', ['id' => (int)$e['id'], 'co' => 'podpisany', 'pobierz' => 1])) ?>"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Podpisany PDF</a>
      <?php endif; ?>
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(route('esign.file', ['id' => (int)$e['id']])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Oryginał</a>
      <?php if ($e['status'] === 'podpisana' && is_admin()): ?>
        <form method="post" action="<?= h(route('esign.rebuild', ['id' => (int)$e['id']])) ?>" onsubmit="return confirm('Złożyć ponownie dokument końcowy i wysłać egzemplarze jeszcze raz?')"><?= Router::csrfField() ?><button class="btn btn-outline-secondary btn-sm">Złóż ponownie</button></form>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small mt-3" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

  <h2 class="h5 mt-4">Podpisujący</h2>
  <div class="table-responsive"><table class="table table-sm align-middle">
    <thead><tr><th scope="col">Kol.</th><th scope="col">Osoba</th><th scope="col">Kod</th><th scope="col">Stan</th><th scope="col">Podpis</th><th scope="col"><span class="visually-hidden">Akcje</span></th></tr></thead>
    <tbody>
    <?php foreach ($signers as $s): ?>
      <tr>
        <td><?= (int)$s['ord'] ?></td>
        <td><b><?= h($s['name']) ?></b><?= $s['role_label'] !== '' ? ' <span class="small text-secondary">· ' . h($s['role_label']) . '</span>' : '' ?><div class="small text-secondary"><?= h($s['email']) ?><?= $s['phone'] !== '' ? ' · ' . h($s['phone']) : '' ?></div></td>
        <td><?= $s['auth'] === 'sms' ? 'SMS' : 'e-mail' ?></td>
        <td><span class="badge text-bg-<?= $scls[$s['status']] ?? 'secondary' ?>"><?= h(ESign::SIGNER_STATUSES[$s['status']] ?? $s['status']) ?></span>
          <?php if ($s['decline_reason']): ?><div class="small text-danger">Powód: <?= h($s['decline_reason']) ?></div><?php endif; ?></td>
        <td class="small"><?= $s['signed_at'] ? h($fmt($s['signed_at'])) . '<br>IP ' . h((string)$s['ip']) : '' ?><?= !$s['signed_at'] && (int)($s['reminders'] ?? 0) + (empty($s['last_call_at']) ? 0 : 1) > 0 ? '<span class="text-body-secondary">przypomnienia: ' . ((int)$s['reminders'] + (empty($s['last_call_at']) ? 0 : 1)) . ', ostatnie ' . h($fmt($s['reminded_at'])) . '</span>' : '' ?></td>
        <td class="text-end"><?php if ($e['status'] === 'w_toku' && in_array($s['status'], ['zaproszony', 'otworzyl'], true)): ?>
          <form method="post" action="<?= h(route('esign.resend', ['id' => (int)$e['id'], 'sid' => (int)$s['id']])) ?>"><?= Router::csrfField() ?>
            <button class="btn btn-outline-primary btn-sm" aria-label="Wyślij ponownie zaproszenie do: <?= h($s['name']) ?>">Wyślij ponownie</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>

  <div class="row g-3">
    <div class="col-lg-7">
      <h2 class="h5">Dziennik zdarzeń</h2>
      <p class="small <?= $chainOk ? 'text-success' : 'text-danger' ?>"><i class="bi <?= $chainOk ? 'bi-shield-check' : 'bi-shield-exclamation' ?>" aria-hidden="true"></i>
        <?= $chainOk ? 'Łańcuch skrótów spójny — wpisy nie były zmieniane.' : 'Łańcuch skrótów NIESPÓJNY — ktoś zmienił wpisy w bazie.' ?></p>
      <ol class="list-unstyled small">
        <?php foreach ($events as $ev): $d = json_decode((string)$ev['details'], true) ?: []; ?>
          <li class="border-start border-2 ps-2 mb-2"><b><?= h($evLabel[$ev['event']] ?? $ev['event']) ?></b><?= $ev['signer_id'] ? ' — ' . h($names[(int)$ev['signer_id']] ?? '') : '' ?>
            <span class="text-secondary"><?= h($fmt($ev['at'])) ?><?= $ev['ip'] && $ev['ip'] !== 'cli' ? ' · IP ' . h($ev['ip']) : '' ?></span>
            <?php $show = array_intersect_key($d, array_flip(['kanal', 'do', 'powod', 'blad', 'przez', 'rola', 'adresatow', 'zmiany'])); if ($show): ?><div class="text-secondary"><?= h(implode(' · ', array_map(fn($k, $v) => $k . ': ' . (is_scalar($v) ? $v : (is_array($v) && array_is_list($v) ? implode('; ', $v) : json_encode($v, JSON_UNESCAPED_UNICODE))), array_keys($show), $show))) ?></div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    </div>
    <div class="col-lg-5">
      <h2 class="h5">Skróty i pieczęć</h2>
      <dl class="small">
        <dt>SHA-256 oryginału</dt><dd class="font-monospace text-break"><?= h($e['original_sha256']) ?></dd>
        <?php if ($e['final_sha256']): ?><dt>SHA-256 pliku podpisanego</dt><dd class="font-monospace text-break"><?= h($e['final_sha256']) ?></dd><?php endif; ?>
        <?php if ($seal): ?><dt>Pieczęć systemowa</dt><dd><?= h($seal['cn'] ?? '') ?> (certyfikat <?= h($seal['plik'] ?? '') ?>, ważny do <?= h($seal['valid_to'] ?? '') ?>)</dd><?php endif; ?>
        <dt>Weryfikacja publiczna</dt><dd><a href="<?= h(ESign::verifyUrl((string)$e['public_code'])) ?>" target="_blank" rel="noopener"><?= h(ESign::verifyUrl((string)$e['public_code'])) ?></a></dd>
      </dl>
      <?php if ($e['status'] === 'w_toku'): ?>
        <details class="mt-3"><summary class="text-danger">Anuluj podpisywanie</summary>
          <form method="post" action="<?= h(route('esign.cancel', ['id' => (int)$e['id']])) ?>" class="mt-2"><?= Router::csrfField() ?>
            <label class="form-label small" for="cr">Powód (do dziennika)</label><input class="form-control form-control-sm mb-2" id="cr" name="reason">
            <button class="btn btn-outline-danger btn-sm">Anuluj — linki przestaną działać</button></form></details>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
