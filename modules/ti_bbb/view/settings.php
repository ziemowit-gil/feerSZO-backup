<?php
/** modules/ti_bbb/view/settings.php — ustawienia serwera BigBlueButton. Zmienne: $s, $actor. */
$title = 'Ustawienia BigBlueButton';
include __DIR__ . '/_head.php';
?>
<h1 class="h3 mb-3"><i class="bi bi-camera-video me-2" aria-hidden="true"></i><?= h($title) ?></h1>
<p class="text-body-secondary">BigBlueButton to druga platforma zajęć online obok Zooma. Grupę albo pojedynczą lekcję przenosisz w karcie grupy (sekcja „Platforma zajęć online”) albo przy lekcji.</p>

<div class="card mb-3"><div class="card-body">
<form method="post" action="<?= h(route('bbb.save')) ?>" novalidate>
  <?= Router::csrfField() ?>
  <div class="form-check form-switch mb-3">
    <input class="form-check-input" type="checkbox" role="switch" id="bbb-enabled" name="enabled" value="1"<?= $s['enabled'] ? ' checked' : '' ?>>
    <label class="form-check-label" for="bbb-enabled">BigBlueButton włączony</label>
  </div>
  <div class="mb-3">
    <label class="form-label fw-semibold" for="bbb-url">Adres serwera</label>
    <input type="url" class="form-control" id="bbb-url" name="url" value="<?= h($s['url']) ?>" placeholder="https://bbb.example.org/bigbluebutton/" aria-describedby="bbb-url-help" autocomplete="off">
    <div class="form-text" id="bbb-url-help">Adres z polecenia <code>bbb-conf --secret</code> (pole URL). Końcówkę <code>/bigbluebutton/api</code> system doda sam.</div>
  </div>
  <div class="mb-3">
    <label class="form-label fw-semibold" for="bbb-secret">Sekret API</label>
    <input type="password" class="form-control" id="bbb-secret" name="secret" value="" autocomplete="new-password" aria-describedby="bbb-secret-help">
    <div class="form-text" id="bbb-secret-help"><?= $s['secret'] !== '' ? 'Sekret jest zapisany. Zostaw pole puste, aby go nie zmieniać.' : 'Sekret nie jest jeszcze zapisany.' ?> Podpis wywołań: SHA-256.</div>
  </div>
  <div class="mb-3">
    <label class="form-label fw-semibold" for="bbb-gl">Adres Greenlight</label>
    <input type="url" class="form-control" id="bbb-gl" name="greenlight" value="<?= h($s['greenlight']) ?>" placeholder="https://bbb.example.org/" aria-describedby="bbb-gl-help" autocomplete="off">
    <div class="form-text" id="bbb-gl-help">Własne sale prowadzących z logowaniem FEER (Logto). Link „Moje sale BBB” w menu panelu dydaktyka. Puste = adres serwera BBB.</div>
  </div>
  <button type="submit" class="btn btn-primary">Zapisz</button>
</form>
</div></div>

<form method="post" action="<?= h(route('bbb.test')) ?>">
  <?= Router::csrfField() ?>
  <button type="submit" class="btn btn-outline-secondary"<?= ($s['url'] === '' || $s['secret'] === '') ? ' disabled aria-disabled="true"' : '' ?>>
    <i class="bi bi-plug me-1" aria-hidden="true"></i>Sprawdź połączenie
  </button>
</form>
<?php include __DIR__ . '/_foot.php'; ?>
