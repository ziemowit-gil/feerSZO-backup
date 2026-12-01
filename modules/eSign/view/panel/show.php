<?php
/**
 * modules/eSign/view/panel/show.php — szczegóły koperty w układzie serwisów e-podpisu: nagłówek ze stanem, postępem i akcjami,
 * odbiorcy jako kroki wg kolejności (stan, kanał kodu, przypomnienia, „Wyślij ponownie”), oś zdarzeń (ESign::EVENT_LABELS),
 * dane dokumentu (skróty, pieczęć, weryfikacja) i anulowanie. Zmienne: $e, $signers, $events, $chainOk, $mine, $flash.
 */
$PAGE_TITLE = mb_strimwidth((string)$e['title'], 0, 38, '…');
include dirname(__DIR__, 4) . '/includes/header.php';
require __DIR__ . '/_ui.php';
require_once dirname(__DIR__, 2) . '/logic/ESignCorrections.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$names = []; foreach ($signers as $s) $names[(int)$s['id']] = $s['name'];
$labels = ESign::EVENT_LABELS + ['anulowano' => 'Anulowano podpisywanie', 'wygasla' => 'Upłynął termin podpisu', 'pieczec_blad' => 'Błąd pieczęci systemowej',
    'finalizacja_blad' => 'Błąd składania dokumentu końcowego', 'wyslano_egzemplarze' => 'Wysłano egzemplarze stronom', 'umowa_blad' => 'Błąd zapisu w karcie umowy', 'hak_blad' => 'Błąd powiązanego modułu'];
$dot = static fn(string $ev) => match (true) {
    in_array($ev, ['podpisano', 'wszyscy_podpisali', 'dokument_koncowy', 'wyslano_egzemplarze'], true) => 'ok',
    in_array($ev, ['odrzucono', 'anulowano', 'wygasla', 'podpis_uniewazniony', 'pieczec_blad', 'finalizacja_blad', 'umowa_blad', 'hak_blad', 'kod_bledny'], true) => 'no',
    default => 'go' };
$ok = count(array_filter($signers, fn($s) => $s['status'] === 'podpisal'));
$groups = [];
foreach ($signers as $s) $groups[(int)$s['ord']][] = $s;
$seal = $e['seal_info'] ? json_decode((string)$e['seal_info'], true) : null;
$canFix = ESignCorrections::for($e);
?>
<div class="container-fluid py-3 es-ui" style="max-width:1200px">
  <p class="mb-2 small"><a href="<?= h(route('esign.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wszystkie dokumenty</a></p>

  <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between gap-3">
    <div style="min-width:16rem;max-width:44rem">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><?= esUiStatus((string)$e['status']) ?> <span class="small text-body-secondary">nr <span class="font-monospace"><?= h($e['public_code']) ?></span></span></div>
      <h1 class="h4 mb-1"><?= h($e['title']) ?></h1>
      <p class="small text-body-secondary mb-2">Wysłał(a) <?= h($e['created_by_name'] ?: '—') ?>, <?= h($fmt($e['created_at'])) ?>
        <?php if ($e['status'] === 'w_toku'): ?> · termin <?= h($fmt($e['expires_at'])) ?> (<?= esUiDue($e['expires_at'], 'w_toku') ?>)<?php endif; ?>
        <?php if ($e['completed_at']): ?> · zakończono <?= h($fmt($e['completed_at'])) ?><?php endif; ?>
        <?php if (str_starts_with((string)$e['source_type'], 'contract_') && $e['source_id']): ?> · <a href="<?= h(APP_URL) ?>/contracts/<?= h(substr((string)$e['source_type'], 9)) ?>/view.php?id=<?= (int)$e['source_id'] ?>">karta umowy</a><?php endif; ?>
        <?php if ($e['source_type'] === 'gen_doc' && $e['source_id']): ?> · <a href="<?= h(APP_URL) ?>/generator/view.php?id=<?= (int)$e['source_id'] ?>">dokument w generatorze</a><?php endif; ?></p>
      <div style="max-width:22rem"><?= esUiProgress($ok, count($signers)) ?></div>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-start">
      <?php if ($mine): ?>
        <form method="post" action="<?= h(route('esign.signSelf', ['id' => (int)$e['id']])) ?>"><?= Router::csrfField() ?><button class="btn btn-primary btn-sm"><i class="bi bi-pen" aria-hidden="true"></i> Podpisz teraz</button></form>
      <?php endif; ?>
      <?php if ($e['final_path']): ?>
        <a class="btn btn-primary btn-sm" href="<?= h(route('esign.file', ['id' => (int)$e['id'], 'co' => 'podpisany', 'pobierz' => 1])) ?>"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Pobierz podpisany PDF</a>
      <?php endif; ?>
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(route('esign.file', ['id' => (int)$e['id']])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Podgląd dokumentu</a>
      <?php if ($canFix): ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= h(route('esign.panelCorrect', ['id' => (int)$e['id']])) ?>"><i class="bi bi-pencil-square" aria-hidden="true"></i> Koryguj dane</a>
      <?php endif; ?>
      <?php if ($e['status'] === 'podpisana' && is_admin() && (empty($e['final_path']) || empty($e['seal_info']))): ?>
        <form method="post" action="<?= h(route('esign.rebuild', ['id' => (int)$e['id']])) ?>" onsubmit="return confirm('Złożyć ponownie dokument końcowy i wysłać egzemplarze jeszcze raz?')"><?= Router::csrfField() ?><button class="btn btn-outline-secondary btn-sm"><?= empty($e['final_path']) ? 'Złóż dokument końcowy' : 'Złóż ponownie z pieczęcią' ?></button></form>
      <?php endif; ?>
    </div>
  </div></div>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

  <div class="row g-3">
    <div class="col-lg-7">
      <section class="card mb-3" aria-labelledby="hPpl"><div class="card-body">
        <h2 id="hPpl" class="es-label">Odbiorcy i kolejność podpisów</h2>
        <?php foreach ($groups as $ord => $grp): ?>
          <p class="small text-body-secondary mb-1 mt-2">Krok <?= (int)$ord ?><?= count($grp) > 1 ? ' · podpisują równolegle' : '' ?></p>
          <ul class="list-unstyled mb-0">
          <?php foreach ($grp as $s): $rem = (int)($s['reminders'] ?? 0) + (empty($s['last_call_at']) ? 0 : 1); ?>
            <li class="d-flex flex-wrap gap-2 align-items-start py-2 border-bottom">
              <?= esUiInitials((string)$s['name']) ?>
              <div class="flex-grow-1" style="min-width:12rem">
                <div class="fw-semibold"><?= h($s['name']) ?><?= $s['role_label'] !== '' ? ' <span class="fw-normal small text-body-secondary">· ' . h($s['role_label']) . '</span>' : '' ?></div>
                <div class="small text-body-secondary"><?= h($s['email']) ?><?= $s['phone'] !== '' ? ' · ' . h($s['phone']) : '' ?> · kod <?= $s['auth'] === 'sms' ? 'SMS' : 'e-mailem' ?></div>
                <div class="small text-body-secondary">
                  <?= $s['signed_at'] ? 'podpisano ' . h($fmt($s['signed_at'])) . ' · IP ' . h((string)$s['ip']) : ($s['opened_at'] ? 'otwarto ' . h($fmt($s['opened_at'])) : ($s['invited_at'] ? 'zaproszono ' . h($fmt($s['invited_at'])) : '')) ?>
                  <?= !$s['signed_at'] && $rem > 0 ? ' · przypomnienia: ' . $rem : '' ?></div>
                <?php if ($s['decline_reason']): ?><div class="small text-danger">Powód odrzucenia: <?= h($s['decline_reason']) ?></div><?php endif; ?>
              </div>
              <div class="d-flex flex-column align-items-end gap-1">
                <?= esUiSigner((string)$s['status']) ?>
                <?php if ($e['status'] === 'w_toku' && in_array($s['status'], ['zaproszony', 'otworzyl'], true)): ?>
                  <form method="post" action="<?= h(route('esign.resend', ['id' => (int)$e['id'], 'sid' => (int)$s['id']])) ?>"><?= Router::csrfField() ?>
                    <button class="btn btn-link btn-sm p-0">Wyślij ponownie<span class="visually-hidden"> zaproszenie do: <?= h($s['name']) ?></span></button></form>
                <?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
          </ul>
        <?php endforeach; ?>
      </div></section>

      <section class="card mb-3" aria-labelledby="hDoc"><div class="card-body">
        <h2 id="hDoc" class="es-label">Dokument</h2>
        <dl class="row small mb-0">
          <dt class="col-sm-4 fw-normal text-body-secondary">SHA-256 oryginału</dt><dd class="col-sm-8 font-monospace text-break"><?= h($e['original_sha256']) ?></dd>
          <?php if ($e['final_sha256']): ?><dt class="col-sm-4 fw-normal text-body-secondary">SHA-256 podpisanego</dt><dd class="col-sm-8 font-monospace text-break"><?= h($e['final_sha256']) ?></dd><?php endif; ?>
          <?php if ($seal): ?><dt class="col-sm-4 fw-normal text-body-secondary">Pieczęć systemowa</dt><dd class="col-sm-8"><?= h($seal['cn'] ?? '') ?> (certyfikat <?= h($seal['plik'] ?? '') ?>, ważny do <?= h($seal['valid_to'] ?? '') ?>)</dd><?php endif; ?>
          <dt class="col-sm-4 fw-normal text-body-secondary">Weryfikacja</dt><dd class="col-sm-8"><a href="<?= h(ESign::verifyUrl((string)$e['public_code'])) ?>" target="_blank" rel="noopener">strona weryfikacji dokumentu</a></dd>
        </dl>
      </div></section>

      <?php if ($e['status'] === 'w_toku'): ?>
      <section class="card mb-3 border-danger-subtle" aria-labelledby="hCancel"><div class="card-body">
        <details><summary id="hCancel" class="small fw-semibold link-danger">Anuluj podpisywanie</summary>
          <form method="post" action="<?= h(route('esign.cancel', ['id' => (int)$e['id']])) ?>" class="mt-2"><?= Router::csrfField() ?>
            <label class="form-label small" for="cr">Powód (trafi do historii)</label><input class="form-control form-control-sm mb-2" id="cr" name="reason">
            <button class="btn btn-outline-danger btn-sm">Anuluj — linki przestaną działać</button></form></details>
      </div></section>
      <?php endif; ?>
    </div>

    <div class="col-lg-5">
      <section class="card mb-3" aria-labelledby="hTl"><div class="card-body">
        <h2 id="hTl" class="es-label">Historia dokumentu</h2>
        <p class="small <?= $chainOk ? 'text-success' : 'text-danger' ?>"><i class="bi <?= $chainOk ? 'bi-shield-check' : 'bi-shield-exclamation' ?>" aria-hidden="true"></i>
          <?= $chainOk ? 'Historia spójna: wpisy nie były zmieniane.' : 'Historia NIESPÓJNA: ktoś zmienił wpisy w bazie.' ?></p>
        <ol class="es-tl small">
          <?php foreach (array_reverse($events) as $ev): $d = json_decode((string)$ev['details'], true) ?: []; ?>
            <li><span class="dot <?= $dot((string)$ev['event']) ?>" aria-hidden="true"></span>
              <div class="fw-semibold"><?= h($labels[$ev['event']] ?? $ev['event']) ?><?= $ev['signer_id'] ? ' <span class="fw-normal">· ' . h($names[(int)$ev['signer_id']] ?? '') . '</span>' : '' ?></div>
              <div class="text-body-secondary"><?= h($fmt($ev['at'])) ?><?= $ev['ip'] && $ev['ip'] !== 'cli' ? ' · IP ' . h($ev['ip']) : '' ?></div>
              <?php $show = array_intersect_key($d, array_flip(['kanal', 'do', 'powod', 'blad', 'przez', 'rola', 'adresatow', 'zmiany'])); if ($show): ?>
                <div class="text-body-secondary"><?= h(implode(' · ', array_map(fn($v) => is_scalar($v) ? (string)$v : (is_array($v) && array_is_list($v) ? implode('; ', $v) : json_encode($v, JSON_UNESCAPED_UNICODE)), $show))) ?></div>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
      </div></section>
    </div>
  </div>
</div>
<?php include_once dirname(__DIR__) . '/_busy.php'; ?>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
