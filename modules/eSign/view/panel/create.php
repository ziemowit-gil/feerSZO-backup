<?php
/** modules/eSign/view/panel/create.php — nowa koperta: dokument z generatora albo wgrany PDF. Zmienne: $gen, $me, $flash, $old. */
$PAGE_TITLE = 'Wyślij do podpisu';
include dirname(__DIR__, 4) . '/includes/header.php';
$old = $old ?? [];
$rows = [];
if (!empty($old['signer']['name'])) {
    foreach ($old['signer']['name'] as $i => $n) {
        $rows[] = ['name' => $n, 'email' => $old['signer']['email'][$i] ?? '', 'phone' => $old['signer']['phone'][$i] ?? '', 'auth' => $old['signer']['auth'][$i] ?? 'sms',
                   'ord' => $old['signer']['ord'][$i] ?? 1, 'role' => $old['signer']['role'][$i] ?? '', 'user_id' => $old['signer']['user_id'][$i] ?? ''];
    }
}
?>
<div class="container-fluid py-3" style="max-width:980px">
  <p class="mb-2"><a href="<?= h(route('esign.index')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Podpis dokumentów</a></p>
  <h1 class="h3">Wyślij do podpisu</h1>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?> small" role="alert"><?= h($flash['msg']) ?></div><?php endif; ?>
  <form method="post" action="<?= h(route('esign.store')) ?>" enctype="multipart/form-data">
    <?= Router::csrfField() ?>
    <section class="card mb-3"><div class="card-body">
      <h2 class="h5">Dokument</h2>
      <?php if ($gen): ?>
        <input type="hidden" name="gen_doc" value="<?= (int)$gen['id'] ?>">
        <p class="mb-2">Z generatora: <b><?= h($gen['title'] ?: 'Dokument #' . (int)$gen['id']) ?></b> — PDF powstanie z aktualnych danych dokumentu.</p>
      <?php else: ?>
        <div class="mb-2"><label class="form-label" for="pdf">Plik PDF</label><input class="form-control" type="file" id="pdf" name="pdf" accept="application/pdf,.pdf" required aria-describedby="pdfHelp">
          <div id="pdfHelp" class="form-text">Do 20 MB. Podpis dotyczy dokładnie tego pliku. Umowę z wzoru przygotujesz w <a href="<?= h(APP_URL) ?>/kreator-umow">kreatorze umów</a>.</div></div>
      <?php endif; ?>
      <div class="mb-2"><label class="form-label" for="title">Tytuł (widzą go podpisujący)</label>
        <input class="form-control" id="title" name="title" value="<?= h((string)($old['title'] ?? ($gen['title'] ?? ''))) ?>" maxlength="255"></div>
      <div class="mb-2"><label class="form-label" for="message">Wiadomość do podpisujących (opcjonalnie)</label>
        <textarea class="form-control" id="message" name="message" rows="2"><?= h((string)($old['message'] ?? '')) ?></textarea></div>
      <div class="mb-0" style="max-width:14rem"><label class="form-label" for="exp">Link ważny (dni)</label>
        <input class="form-control" type="number" min="1" max="90" id="exp" name="expires_days" value="<?= (int)($old['expires_days'] ?? 14) ?>"></div>
    </div></section>
    <section class="card mb-3"><div class="card-body">
      <h2 class="h5">Kto podpisuje</h2>
      <?php include __DIR__ . '/_signers.php'; ?>
    </div></section>
    <button class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i> Wyślij do podpisu</button>
  </form>
</div>
<?php include dirname(__DIR__, 4) . '/includes/footer.php';
