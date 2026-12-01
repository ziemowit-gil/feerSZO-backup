<?php
/** modules/umowyWeryfikacja/view/show.php — karta umowy. Zmienne: $row, $env (koperta podpisu albo null), $signers, $tplId. */
$PAGE_TITLE = (string)$row['numer_umowy'] ?: 'Umowa wycofana';
$wd = !empty($row['withdrawn_at']);
$canWd = WeryfikacjaRegistry::canWithdraw($row, (int)((current_user() ?? [])['id'] ?? 0));
include dirname(__DIR__, 3) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
?>
<div class="container-fluid py-3" style="max-width:1000px">
  <p class="mb-2"><a href="<?= h(route('wu.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Weryfikacja ulg i uprawnień</a></p>
  <?php if (!empty($flash)): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="<?= $flash['type'] === 'danger' ? 'alert' : 'status' ?>" tabindex="-1" id="wuFlash"><?= h($flash['msg']) ?></div>
  <script>document.getElementById('wuFlash').focus();</script><?php endif; ?>
  <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
    <div>
      <h1 class="h4 mb-1"><?= $wd ? 'Umowa wycofana (bez numeru)' : 'Umowa ' . h($row['numer_umowy']) ?></h1>
      <div class="small text-secondary d-flex flex-wrap gap-2 align-items-center"><?= $wd ? '<span class="badge text-bg-secondary">Wycofana</span>' : status_badge((string)$row['status']) ?>
        <?php if (!$wd): ?><span>RU <b class="font-monospace"><?= h((string)$row['nr_rejestru']) ?></b></span><?php endif; ?><span>opiekun: <?= h($row['opiekun']) ?></span></div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?php if ($env && $env['final_path']): ?><a class="btn btn-success btn-sm" href="<?= h(APP_URL) ?>/podpis/panel/<?= (int)$env['id'] ?>/plik?co=podpisany&amp;pobierz=1"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Podpisany PDF</a><?php endif; ?>
      <?php if ($env): ?><a class="btn btn-outline-primary btn-sm" href="<?= h(APP_URL) ?>/podpis/panel/<?= (int)$env['id'] ?>"><i class="bi bi-pen" aria-hidden="true"></i> Podpis i dziennik</a><?php endif; ?>
      <?php if ($row['gen_doc_id']): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h(APP_URL) ?>/generator/view.php?id=<?= (int)$row['gen_doc_id'] ?>"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> Treść umowy</a><?php endif; ?>
      <?php if ($tplId && in_array($row['status'], ['anulowana', 'wygasła'], true) && $row['gen_doc_id']): ?>
        <a class="btn btn-outline-primary btn-sm" href="<?= h(APP_URL) ?>/kreator-umow/<?= (int)$tplId ?>?doc=<?= (int)$row['gen_doc_id'] ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Popraw i wyślij ponownie</a>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($wd): ?><div class="alert alert-secondary small" role="status"><?= h((string)$row['withdrawn_note']) ?> Możesz poprawić treść i wysłać umowę ponownie — dostanie nowy numer.</div><?php endif; ?>
  <?php if ($canWd): ?>
  <details class="mb-3 border rounded p-2"><summary class="small fw-semibold link-danger">Wycofaj umowę</summary>
    <form method="post" action="<?= h(route('wu.withdraw', ['id' => (int)$row['id']])) ?>" class="mt-2"><?= Router::csrfField() ?>
      <p class="small mb-2">Wycofanie anuluje podpisywanie (linki przestaną działać) i <b>zwalnia numer <?= h($row['numer_umowy']) ?> oraz <?= h((string)$row['nr_rejestru']) ?></b> — umowa zniknie z Rejestru Umów, a numer WU dostanie kolejna umowa. Treść zostaje w generatorze jako szkic. Zawartej umowy nie można wycofać.</p>
      <label class="form-label small" for="wd-r">Powód wycofania (wymagany)</label>
      <input class="form-control form-control-sm mb-2" id="wd-r" name="reason" required maxlength="500" aria-describedby="wd-h">
      <div id="wd-h" class="form-text mb-2">Widoczny w historii umowy i w dzienniku podpisu. Przycisk widzi tylko osoba, która utworzyła umowę.</div>
      <button class="btn btn-outline-danger btn-sm"><i class="bi bi-x-octagon" aria-hidden="true"></i> Wycofaj umowę i zwolnij numer</button>
    </form>
  </details>
  <?php endif; ?>
  <dl class="row">
    <dt class="col-sm-4">Strona umowy</dt><dd class="col-sm-8"><?= h($row['strona_umowy']) ?> — wariant <?= h($row['wariant']) ?> (<?= $row['wariant'] === 'B' ? 'rodzic albo opiekun prawny małoletniego' : 'pełnoletni Beneficjent' ?>)</dd>
    <dt class="col-sm-4">Kontakt</dt><dd class="col-sm-8"><?= h($row['email']) ?><?= $row['telefon'] !== '' ? ' · ' . h($row['telefon']) : '' ?></dd>
    <dt class="col-sm-4">Beneficjent</dt><dd class="col-sm-8"><?= h($row['beneficjent']) ?></dd>
    <dt class="col-sm-4">Oferta</dt><dd class="col-sm-8"><?= h($row['program'] ?: '—') ?><?= $row['partner'] !== '' ? ' · Partner: ' . h($row['partner']) : '' ?></dd>
    <dt class="col-sm-4">Data zawarcia</dt><dd class="col-sm-8"><?= $row['data_zawarcia'] ? h(date('d.m.Y', (int)strtotime((string)$row['data_zawarcia']))) : '—' ?></dd>
  </dl>
  <?php if ($env): ?>
    <h2 class="h5">Podpisy</h2>
    <ul class="list-group mb-3">
      <?php foreach ($signers as $s): ?>
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2"><span><?= (int)$s['ord'] ?>. <?= h($s['name']) ?><?= $s['role_label'] !== '' ? ' <span class="small text-secondary">· ' . h($s['role_label']) . '</span>' : '' ?></span>
          <span class="small"><?= h(ESign::SIGNER_STATUSES[$s['status']] ?? $s['status']) ?><?= $s['signed_at'] ? ' · ' . h($fmt($s['signed_at'])) : '' ?></span></li>
      <?php endforeach; ?>
    </ul>
    <p class="small text-secondary">Koperta <?= h($env['public_code']) ?>: <?= h(ESign::STATUSES[$env['status']] ?? $env['status']) ?>.</p>
  <?php else: ?>
    <p class="text-secondary">Umowa nie została jeszcze wysłana do podpisu.</p>
  <?php endif; ?>

  <?php require_once dirname(__DIR__) . '/lib/WeryfikacjaCorrection.php'; $kor = WeryfikacjaCorrection::history((int)$row['id']); if ($kor): ?>
  <section class="mb-3" aria-labelledby="hKor">
    <h2 class="h5" id="hKor">Historia korekt danych</h2>
    <ul class="list-group">
      <?php foreach ($kor as $k): ?>
        <li class="list-group-item"><div class="small"><b><?= h($k['kto']) ?></b> (<?= h($k['kto_rola']) ?>), <?= h($fmt($k['created_at'])) ?><?= $k['ip'] ? ' · IP ' . h($k['ip']) : '' ?></div>
          <ul class="small mb-0"><?php foreach ((json_decode((string)$k['zmiany'], true) ?: []) as $z): ?><li><?= h($z['etykieta']) ?>: „<?= h($z['bylo']) ?>” → „<?= h($z['jest']) ?>”</li><?php endforeach; ?></ul></li>
      <?php endforeach; ?>
    </ul>
    <p class="small text-secondary mt-1">Po każdej korekcie powstaje nowa wersja dokumentu, a wcześniejsze podpisy tracą ważność.</p>
  </section>
  <?php endif; ?>

  <?php if ($row['status'] === 'podpisana'):
    $old = $_SESSION['wuOld'] ?? []; unset($_SESSION['wuOld']);
    $aCls = ['aktywne' => 'success', 'do podpisu' => 'primary', 'odwolane' => 'secondary', 'anulowane' => 'secondary']; ?>
  <section class="card mb-3" aria-labelledby="hZest"><div class="card-body">
    <h2 class="h5" id="hZest">Zestawienie dostępów i danych z umowy</h2>
    <p class="small text-secondary">Wystawiane automatycznie po zawarciu umowy i po każdej zmianie upoważnień, z pieczęcią systemową; wysyłane e-mailem Stronie Umowy.</p>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <?php if (!empty($row['zestawienie_path'])): ?>
        <a class="btn btn-outline-primary btn-sm" href="<?= h(route('wu.summary', ['id' => (int)$row['id']])) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Zestawienie z <?= h(date('d.m.Y H:i', (int)strtotime((string)$row['zestawienie_at']))) ?></a>
      <?php else: ?><span class="small text-secondary">Jeszcze nie wystawiono.</span><?php endif; ?>
      <form method="post" action="<?= h(route('wu.summary.issue', ['id' => (int)$row['id']])) ?>"><?= Router::csrfField() ?>
        <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Wystaw i wyślij ponownie</button></form>
    </div>
  </div></section>

  <section class="card mb-3" aria-labelledby="hUpow"><div class="card-body">
    <h2 class="h5" id="hUpow">Osoby upoważnione przez Stronę Umowy</h2>
    <?php if ($auth): ?>
      <ul class="list-group mb-3">
      <?php foreach ($auth as $a): $sc = json_decode((string)$a['zakres'], true) ?: []; ?>
        <li class="list-group-item">
          <div class="d-flex flex-wrap justify-content-between gap-2">
            <span><b><?= h($a['imie_nazwisko']) ?></b> <span class="small text-secondary"><?= h($a['email']) ?><?= $a['telefon'] !== '' ? ' · ' . h($a['telefon']) : '' ?></span></span>
            <span class="badge text-bg-<?= $aCls[$a['status']] ?? 'secondary' ?>"><?= h(WeryfikacjaAccess::STATUSES[$a['status']] ?? $a['status']) ?></span>
          </div>
          <ul class="small mb-1 mt-1"><?php foreach ($sc as $k): ?><li><?= h(WeryfikacjaAccess::SCOPES[$k] ?? $k) ?></li><?php endforeach; ?></ul>
          <?php if ($a['status'] === 'odwolane'): ?><div class="small text-secondary">Odwołane <?= h(date('d.m.Y', (int)strtotime((string)$a['revoked_at']))) ?>: <?= h((string)$a['revoke_note']) ?></div><?php endif; ?>
          <?php if ($a['esign_id']): ?><a class="small" href="<?= h(APP_URL) ?>/podpis/panel/<?= (int)$a['esign_id'] ?>">Podpis upoważnienia</a><?php endif; ?>
          <?php if (in_array($a['status'], ['aktywne', 'do podpisu'], true)): ?>
            <details class="mt-1"><summary class="small link-danger"><?= $a['status'] === 'aktywne' ? 'Odwołaj (na prośbę Strony)' : 'Wycofaj przed podpisem' ?></summary>
              <form method="post" action="<?= h(route('wu.auth.revoke', ['id' => (int)$row['id'], 'aid' => (int)$a['id']])) ?>" class="mt-2"><?= Router::csrfField() ?>
                <label class="form-label small" for="rn<?= (int)$a['id'] ?>">Kiedy i jak Strona odwołała upoważnienie<?= $a['status'] === 'aktywne' ? ' (wymagane)' : '' ?></label>
                <input class="form-control form-control-sm mb-2" id="rn<?= (int)$a['id'] ?>" name="note" placeholder="np. e-mail z 2.12.2026"<?= $a['status'] === 'aktywne' ? ' required' : '' ?>>
                <button class="btn btn-outline-danger btn-sm"><?= $a['status'] === 'aktywne' ? 'Odwołaj upoważnienie' : 'Wycofaj' ?></button></form></details>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php else: ?><p class="small text-secondary">Strona nikogo jeszcze nie upoważniła.</p><?php endif; ?>

    <details<?= $old ? ' open' : '' ?>><summary class="fw-semibold">Dodaj upoważnienie</summary>
      <form method="post" action="<?= h(route('wu.auth.add', ['id' => (int)$row['id']])) ?>" class="mt-2" novalidate><?= Router::csrfField() ?>
        <p class="small text-secondary">Upoważnienie trafi do <?= h($row['strona_umowy']) ?> (<?= h($row['email']) ?>) do podpisu kodem <?= ESign::smsEnabled() && preg_replace('/\D/', '', (string)$row['telefon']) !== '' ? 'SMS' : 'e-mailem' ?>. Aktywne będzie dopiero po podpisie.</p>
        <div class="row g-2">
          <div class="col-md-4"><label class="form-label small mb-0" for="ua-n">Imię i nazwisko osoby upoważnionej</label><input class="form-control form-control-sm" id="ua-n" name="imie_nazwisko" value="<?= h((string)($old['imie_nazwisko'] ?? '')) ?>" required></div>
          <div class="col-md-4"><label class="form-label small mb-0" for="ua-e">E-mail</label><input type="email" class="form-control form-control-sm" id="ua-e" name="email" value="<?= h((string)($old['email'] ?? '')) ?>" aria-describedby="ua-c"></div>
          <div class="col-md-4"><label class="form-label small mb-0" for="ua-t">Telefon</label><input type="tel" class="form-control form-control-sm" id="ua-t" name="telefon" value="<?= h((string)($old['telefon'] ?? '')) ?>" aria-describedby="ua-c"></div>
        </div>
        <div id="ua-c" class="form-text">Podaj e-mail albo telefon.</div>
        <fieldset class="mt-2"><legend class="form-label small fw-semibold mb-1">Zakres upoważnienia</legend>
          <?php foreach (WeryfikacjaAccess::SCOPES as $k => $l): $on = $old ? in_array($k, (array)($old['zakres'] ?? []), true) : in_array($k, ['kontakt', 'wynik'], true); ?>
            <div class="form-check"><input class="form-check-input" type="checkbox" name="zakres[]" value="<?= h($k) ?>" id="ua-z-<?= h($k) ?>"<?= $on ? ' checked' : '' ?>><label class="form-check-label small" for="ua-z-<?= h($k) ?>"><?= h($l) ?></label></div>
          <?php endforeach; ?>
        </fieldset>
        <button class="btn btn-primary btn-sm mt-2"><i class="bi bi-send" aria-hidden="true"></i> Wyślij Stronie do podpisu</button>
      </form>
    </details>
  </div></section>
  <?php endif; ?>
</div>
<?php include_once dirname(__DIR__, 2) . '/eSign/view/_busy.php'; ?>
<?php include dirname(__DIR__, 3) . '/includes/footer.php';
