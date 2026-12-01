<?php
/**
 * modules/eSign/view/verify.php — publiczna weryfikacja dokumentu, układ jak w serwisach e-podpisu: wyszukiwanie po numerze, opcjonalnie
 * sprawdzenie pliku (skrót SHA-256 liczy przeglądarka — plik nie jest wysyłany na serwer), duży wynik ze stanem, osoby jako karty
 * z inicjałami, szczegóły techniczne zwinięte. Bez pełnych e-maili i telefonów (tylko to, co jest na certyfikacie).
 * Zmienne: $code, $env, $signers, $hashCheck, $hashWhich, $chainOk.
 */
require __DIR__ . '/_layout.php';
esignHead('Weryfikacja dokumentu');
$tz = fn($d) => $d ? date('d.m.Y, H:i', (int)strtotime((string)$d)) : '—';
$ini = function (string $n): string {
    $p = preg_split('/\s+/u', trim($n)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '', 0, 1) . mb_substr(count($p) > 1 ? end($p) : '', 0, 1));
};
$state = $env ? [
    'podpisana' => ['ok', 'bi-check-lg', 'Dokument podpisany', 'Wszystkie osoby złożyły podpisy w formie dokumentowej.'],
    'w_toku'    => ['wait', 'bi-hourglass-split', 'Dokument w trakcie podpisywania', 'Nie wszystkie osoby złożyły już podpisy.'],
    'odrzucona' => ['bad', 'bi-x-lg', 'Dokument odrzucony', 'Jedna z osób odrzuciła dokument — nie został zawarty.'],
    'anulowana' => ['bad', 'bi-slash-circle', 'Podpisywanie anulowane', 'Nadawca anulował podpisywanie dokumentu.'],
    'wygasla'   => ['bad', 'bi-clock-history', 'Termin podpisu minął', 'Dokument nie został podpisany w terminie.'],
][$env['status']] ?? ['wait', 'bi-info-lg', (string)$env['status'], ''] : null;
$signedCount = count(array_filter($signers, fn($s) => $s['status'] === 'podpisal'));
?>
<style>
.vf-hero{display:flex;gap:1.1rem;align-items:center;padding:1.4rem 1.5rem;border:1px solid #cfd4dc;background:#fff;border-top:4px solid var(--vf)}
.vf-ok{--vf:#198754}.vf-wait{--vf:#b7791f}.vf-bad{--vf:#b02a37}
.vf-ico{flex:none;width:3.4rem;height:3.4rem;border-radius:50%;display:flex;align-items:center;justify-content:center;background:var(--vf);color:#fff;font-size:1.7rem}
.vf-meta{display:flex;flex-wrap:wrap;gap:.35rem 1.4rem;font-size:.85rem;color:#4a5260}
.vf-meta b{color:#1b1f24;font-weight:600}
.vf-person{display:flex;gap:.9rem;align-items:center;padding:.85rem 1rem;border:1px solid #e1e5eb;background:#fff}
.vf-person + .vf-person{border-top:0}
.vf-av{flex:none;width:2.6rem;height:2.6rem;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.9rem;background:#e8eefb;color:#0B3FA8}
.vf-av.ok{background:#e7f3ec;color:#0f5132}
.vf-drop{border:2px dashed #9aa1ab;padding:1rem;text-align:center;background:#fafbfc;cursor:pointer}
.vf-drop.on{border-color:#0F4FD1;background:#eef4ff}
.vf-hash{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.8rem;word-break:break-all}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
  <div><p class="es-label mb-1">Weryfikacja</p><h1 class="h3 mb-0">Sprawdź dokument</h1></div>
  <p class="small text-body-secondary mb-0">Numer znajdziesz w certyfikacie podpisów (ostatnie strony PDF) albo w kodzie QR.</p>
</div>

<form method="get" action="<?= h(route('esign.verify')) ?>" class="card mb-4" id="vfForm"><div class="card-body">
  <div class="row g-3 align-items-end">
    <div class="col-md-5">
      <label class="form-label fw-semibold" for="kod">Numer weryfikacyjny</label>
      <input class="form-control form-control-lg font-monospace" type="text" id="kod" name="kod" value="<?= h($code) ?>" autocomplete="off" required placeholder="XXXXX-XXXXX" aria-describedby="kodH">
      <div id="kodH" class="form-text">Np. ABCDE-12345.</div>
    </div>
    <div class="col-md-7">
      <span class="form-label fw-semibold d-block" id="fileL">Twój plik PDF (opcjonalnie)</span>
      <label class="vf-drop w-100 mb-0" id="vfDrop" for="vfFile" aria-describedby="fileH">
        <i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i> <span id="vfDropT">Przeciągnij plik tutaj albo kliknij, aby wybrać</span>
      </label>
      <input type="file" id="vfFile" accept="application/pdf,.pdf" class="visually-hidden" aria-labelledby="fileL">
      <div id="fileH" class="form-text">Sprawdzimy, czy Twój plik jest identyczny z dokumentem w systemie. Skrót liczy przeglądarka — plik nie jest nigdzie wysyłany.</div>
      <input type="hidden" name="sha256" id="sha" value="<?= h((string)($_GET['sha256'] ?? '')) ?>">
    </div>
  </div>
  <button class="btn btn-primary btn-lg mt-3" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Sprawdź</button>
</div></form>

<?php if ($code !== '' && !$env): ?>
  <div class="vf-hero vf-bad mb-4" role="alert"><div class="vf-ico" aria-hidden="true"><i class="bi bi-question-lg"></i></div>
    <div><h2 class="h5 mb-1">Nie znaleziono dokumentu</h2><p class="mb-0 small">Sprawdź, czy numer „<?= h($code) ?>” jest przepisany bez błędu (litery i cyfry, z myślnikiem).</p></div></div>
<?php elseif ($env): ?>
  <section class="vf-hero vf-<?= $state[0] ?> mb-3" aria-labelledby="vfState">
    <div class="vf-ico" aria-hidden="true"><i class="bi <?= $state[1] ?>"></i></div>
    <div class="flex-grow-1">
      <h2 id="vfState" class="h4 mb-1"><?= h($state[2]) ?></h2>
      <p class="mb-2 text-body-secondary"><?= h($state[3]) ?></p>
      <div class="vf-meta">
        <span>Dokument: <b><?= h($env['title']) ?></b></span>
        <span>Numer: <b class="font-monospace"><?= h($env['public_code']) ?></b></span>
        <span>Podpisy: <b><?= $signedCount ?> z <?= count($signers) ?></b></span>
        <span><?= $env['completed_at'] ? 'Zakończono: <b>' . h($tz($env['completed_at'])) . '</b>' : 'Wysłano: <b>' . h($tz($env['created_at'])) . '</b>' ?></span>
      </div>
    </div>
  </section>

  <?php if ($hashCheck !== null): ?>
    <div class="alert <?= $hashCheck ? 'alert-success' : 'alert-danger' ?> d-flex gap-2 align-items-start mb-3" role="<?= $hashCheck ? 'status' : 'alert' ?>">
      <i class="bi <?= $hashCheck ? 'bi-patch-check-fill' : 'bi-exclamation-octagon-fill' ?> fs-5" aria-hidden="true"></i>
      <div><?php if ($hashCheck): ?><b>Twój plik jest identyczny z <?= $hashWhich === 'final' ? 'podpisanym dokumentem' : 'oryginałem, na który złożono podpisy' ?>.</b> Nie został zmieniony.
      <?php else: ?><b>Twój plik różni się od dokumentu w systemie.</b> Mógł zostać zmieniony albo to inny plik. Sprawdź podpisany egzemplarz z wiadomości e-mail.<?php endif; ?></div>
    </div>
  <?php endif; ?>

  <section class="mb-3" aria-labelledby="vfWho">
    <h2 id="vfWho" class="es-label">Osoby podpisujące</h2>
    <?php foreach ($signers as $s): $ok = $s['status'] === 'podpisal'; ?>
      <div class="vf-person">
        <div class="vf-av<?= $ok ? ' ok' : '' ?>" aria-hidden="true"><?= h($ini((string)$s['name'])) ?></div>
        <div class="flex-grow-1">
          <div class="fw-semibold"><?= h($s['name']) ?></div>
          <div class="small text-body-secondary"><?= $s['role_label'] !== '' ? h($s['role_label']) . ' · ' : '' ?><?= $ok ? 'podpisano ' . h($tz($s['signed_at'])) . ' · ' . ($s['auth'] === 'sms' ? 'kod SMS' : 'kod e-mailem') : h(mb_strtolower(ESign::SIGNER_STATUSES[$s['status']] ?? $s['status'])) ?></div>
        </div>
        <?= esignTag((string)$s['status']) ?>
      </div>
    <?php endforeach; ?>
  </section>

  <details class="card mb-3"><summary class="card-body py-2 fw-semibold">Szczegóły techniczne</summary>
    <div class="card-body pt-0 small">
      <p class="mb-1">SHA-256 oryginału (treść, na którą złożono podpisy):</p><p class="vf-hash"><?= h($env['original_sha256']) ?></p>
      <?php if ($env['final_sha256']): ?><p class="mb-1">SHA-256 podpisanego pliku (z certyfikatem i pieczęcią):</p><p class="vf-hash"><?= h($env['final_sha256']) ?></p><?php endif; ?>
      <p class="mb-0">Dziennik zdarzeń: <?= $chainOk ? '<span class="text-success fw-semibold">spójny</span> — łańcuch skrótów nienaruszony.' : '<span class="text-danger fw-semibold">niespójny</span> — zgłoś to nadawcy dokumentu.' ?></p>
    </div>
  </details>
<?php endif; ?>

<script>
(function () {
  var inp = document.getElementById('vfFile'), drop = document.getElementById('vfDrop'), out = document.getElementById('sha'), t = document.getElementById('vfDropT');
  if (!inp || !window.crypto || !crypto.subtle) { if (drop) drop.closest('.col-md-7').classList.add('d-none'); return; }
  function take(f) {
    if (!f) return;
    t.textContent = 'Liczę skrót pliku „' + f.name + '”…';
    f.arrayBuffer().then(function (b) { return crypto.subtle.digest('SHA-256', b); }).then(function (d) {
      out.value = Array.prototype.map.call(new Uint8Array(d), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
      t.textContent = 'Plik „' + f.name + '” gotowy do sprawdzenia — kliknij „Sprawdź”.';
    }).catch(function () { t.textContent = 'Nie udało się odczytać pliku.'; });
  }
  inp.addEventListener('change', function () { take(inp.files[0]); });
  drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); inp.click(); } });
  drop.setAttribute('tabindex', '0'); drop.setAttribute('role', 'button');
  ['dragenter', 'dragover'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.add('on'); }); });
  ['dragleave', 'drop'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.remove('on'); }); });
  drop.addEventListener('drop', function (e) { take(e.dataTransfer.files[0]); });
})();
</script>
<?php esignFoot();
