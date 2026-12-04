<?php
/**
 * modules/isbnPakiet/view/rejestrWniosek.php — karta wniosku w Rejestrze (Fundacja): numery, zmiana statusu, historia, wiadomości.
 * Zmienne: $w, $history, $messages, $flash, $justClosed (sprawa właśnie zakończona → przypomnienie o wydruku notatki).
 */
$PAGE_TITLE = 'Wniosek ' . $w['nr'];
include dirname(__DIR__, 3) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
$st = (string)$w['status'];
$next = IsbnCase::FLOW[$st] ?? [];
?>
<style>.isbn-msg{max-width:85%}.isbn-msg.me{margin-left:auto;background:#e8effc}.isbn-msg.them{background:#fff}</style>
<div class="container-fluid py-3" style="max-width:1100px">
  <p class="mb-1"><a href="<?= h(route('isbn.reg')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Rejestr wniosków</a></p>
  <h1 class="h3 mb-1">Wniosek <span class="font-monospace"><?= h($w['nr']) ?></span> <?= IsbnCase::badge($st) ?></h1>
  <p class="text-secondary mb-3"><?= h($w['autor']) ?><?= $w['tytul'] !== '' ? ' · „' . h($w['tytul']) . '”' : '' ?></p>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?>" role="<?= $flash[0] === 'danger' ? 'alert' : 'status' ?>"><?= h($flash[1]) ?></div><?php endif; ?>
  <?php $noteUrl = route('isbn.case.note', ['id' => (int)$w['id']]); ?>
  <?php if (IsbnNotatka::available($w)): ?>
    <div class="alert alert-<?= !empty($justClosed) ? 'warning' : 'light border' ?> d-flex flex-wrap align-items-center gap-2" role="<?= !empty($justClosed) ? 'status' : 'note' ?>">
      <i class="bi bi-printer fs-5" aria-hidden="true"></i>
      <span class="me-auto"><?= !empty($justClosed) ? '<b>Sprawa zakończona.</b> Wydrukuj notatkę do akt i dołącz ją do wersji papierowej.' : 'Notatka do akt (do wersji papierowej)' ?></span>
      <a class="btn btn-<?= !empty($justClosed) ? 'primary' : 'outline-primary' ?> btn-sm" href="<?= h($noteUrl) ?>" target="_blank" rel="noopener" id="isbnNoteBtn">Drukuj notatkę<span class="visually-hidden"> (PDF, nowa karta)</span></a>
    </div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-lg-5">
      <section class="card mb-3" aria-labelledby="nums-h"><div class="card-body">
        <h2 class="h6" id="nums-h">Numery i dane</h2>
        <dl class="row small mb-0">
          <dt class="col-5 fw-normal text-secondary">EZD</dt><dd class="col-7 font-monospace"><?= $w['ezd_sprawa_id'] ? '<a href="' . h(rtrim(APP_URL, '/') . '/ezd/sprawy/view.php?id=' . (int)$w['ezd_sprawa_id']) . '">' . h($w['ezd_znak']) . '</a>' : '—' ?></dd>
          <dt class="col-5 fw-normal text-secondary">Rejestr</dt><dd class="col-7 font-monospace"><?= h($w['nr']) ?></dd>
          <dt class="col-5 fw-normal text-secondary">KRO</dt><dd class="col-7 font-monospace"><?= h($w['kro']) ?></dd>
          <dt class="col-5 fw-normal text-secondary">Znak pakietu (PDF)</dt><dd class="col-7 font-monospace"><?= h($w['znak_pakietu'] ?: '—') ?></dd>
          <?php if ($w['ezd_rpw_id']): ?><dt class="col-5 fw-normal text-secondary">Przesyłka RPW</dt><dd class="col-7"><a href="<?= h(rtrim(APP_URL, '/') . '/ezd/rpw/view.php?id=' . (int)$w['ezd_rpw_id']) ?>">otwórz</a></dd><?php endif; ?>
          <dt class="col-5 fw-normal text-secondary">E-mail</dt><dd class="col-7"><a href="mailto:<?= h($w['email']) ?>"><?= h($w['email']) ?></a></dd>
          <dt class="col-5 fw-normal text-secondary">Konto SZO</dt><dd class="col-7"><?= $w['user_id'] ? '#' . (int)$w['user_id'] : 'bez logowania' ?></dd>
          <dt class="col-5 fw-normal text-secondary">Złożono</dt><dd class="col-7"><?= h($fmt($w['created_at'])) ?></dd>
          <?php if (trim((string)$w['isbn_numery']) !== ''): ?><dt class="col-5 fw-normal text-secondary">Nadane ISBN</dt><dd class="col-7 font-monospace" style="white-space:pre-wrap"><?= h($w['isbn_numery']) ?></dd><?php endif; ?>
          <dt class="col-5 fw-normal text-secondary">UPZ</dt><dd class="col-7"><?= IsbnUpz::path($w) ? '<a href="' . h(route('isbn.case.upz', ['id' => (int)$w['id']])) . '" target="_blank" rel="noopener">pobierz PDF</a>' : 'brak' ?></dd>
          <dt class="col-5 fw-normal text-secondary">Link wnioskodawcy</dt><dd class="col-7"><a href="<?= h(IsbnCase::applicantUrl($w)) ?>" target="_blank" rel="noopener">podgląd</a></dd>
        </dl>
      </div></section>

      <section class="card mb-3" id="status" aria-labelledby="st-h"><div class="card-body">
        <h2 class="h6" id="st-h">Zmień status</h2>
        <?php if (!$next): ?>
          <p class="small text-secondary mb-0">Status „<?= h(IsbnCase::label($st)) ?>” jest końcowy.</p>
        <?php else: ?>
          <form method="post" action="<?= h(route('isbn.case.status', ['id' => (int)$w['id']])) ?>" id="stForm" enctype="multipart/form-data">
            <?= Router::csrfField() ?>
            <fieldset class="mb-2"><legend class="form-label fw-semibold fs-6">Nowy status</legend>
              <?php foreach ($next as $i => $k): ?>
                <div class="form-check"><input class="form-check-input" type="radio" name="status" id="st-<?= h($k) ?>" value="<?= h($k) ?>"<?= $i === 0 ? ' checked' : '' ?>>
                  <label class="form-check-label" for="st-<?= h($k) ?>"><?= IsbnCase::badge($k) ?></label></div>
              <?php endforeach; ?>
            </fieldset>
            <?php if (in_array('nadano_isbn', $next, true)): ?>
              <div class="mb-2" data-for="nadano_isbn"><label class="form-label fw-semibold" for="st-isbn">Nadane numery ISBN</label>
                <textarea class="form-control font-monospace" id="st-isbn" name="isbn" rows="3" placeholder="978-83-…  (każdy w osobnym wierszu, z postacią, np. „PDF: 978-83-…”)" aria-describedby="st-isbn-h"></textarea>
                <div class="form-text" id="st-isbn-h">Wymagane przy „Nadano ISBN”. Wnioskodawca zobaczy je w e-mailu i na swojej stronie.</div></div>
            <?php endif; ?>
            <?php if (in_array(IsbnDokumentacja::STATUS, $next, true)): ?>
              <div data-for="<?= h(IsbnDokumentacja::STATUS) ?>">
                <p class="small text-secondary mb-2">Skany trafią do koszulki EZD, a wnioskodawca dostanie e-mail z dostępem tylko do nich (link + kod SMS).</p>
                <div class="mb-2"><label class="form-label fw-semibold" for="st-skany">Skany potwierdzone za zgodność z oryginałem</label>
                  <input class="form-control" type="file" id="st-skany" name="skany[]" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-describedby="st-skany-h">
                  <div class="form-text" id="st-skany-h">Wymagane. PDF, JPG albo PNG, do 25 MB każdy.</div></div>
                <div class="row g-2 mb-2">
                  <div class="col-sm-7"><label class="form-label fw-semibold" for="st-tel">Telefon wnioskodawcy</label>
                    <input class="form-control" type="tel" id="st-tel" name="telefon" autocomplete="off" value="<?= h(IsbnDokumentacja::phoneHint($w)) ?>" aria-describedby="st-tel-h">
                    <div class="form-text" id="st-tel-h">Na ten numer przyjdzie kod SMS do otwarcia plików.</div></div>
                  <div class="col-sm-5"><label class="form-label fw-semibold" for="st-waz">Dostęp ważny</label>
                    <select class="form-select" id="st-waz" name="waznosc">
                      <?php require_once dirname(__DIR__, 3) . '/includes/ezd.php'; foreach (EZD_EXT_SHARE_VALID_HOURS as $hh => $lab): ?>
                        <option value="<?= (int)$hh ?>"<?= $hh === IsbnDokumentacja::HOURS_DEFAULT ? ' selected' : '' ?>><?= h($lab) ?></option>
                      <?php endforeach; ?>
                    </select></div>
                </div>
              </div>
            <?php endif; ?>
            <div class="mb-2"><label class="form-label fw-semibold" for="st-uwaga">Wiadomość do wnioskodawcy</label>
              <textarea class="form-control" id="st-uwaga" name="uwaga" rows="3" aria-describedby="st-uwaga-h"></textarea>
              <div class="form-text" id="st-uwaga-h"><?= in_array('odrzucony', $next, true) ? 'Przy odrzuceniu wymagana: napisz, dlaczego.' : 'Nieobowiązkowa. Trafi do e-maila o zmianie statusu.' ?></div></div>
            <button class="btn btn-primary" type="submit">Zmień status i powiadom</button>
          </form>
        <?php endif; ?>
      </div></section>

      <section class="card mb-3" aria-labelledby="hist-h"><div class="card-body">
        <h2 class="h6" id="hist-h">Historia</h2>
        <ol class="small mb-0">
          <?php foreach ($history as $h): ?>
            <li><?= h($fmt($h['created_at'])) ?> — <b><?= h(IsbnCase::label((string)$h['status'])) ?></b><?= $h['user_name'] ? ' (' . h($h['user_name']) . ')' : '' ?><?= $h['uwaga'] !== '' ? ': ' . h($h['uwaga']) : '' ?></li>
          <?php endforeach; ?>
        </ol>
      </div></section>
    </div>
    <div class="col-lg-7">
      <?php $me = 'fundacja'; $action = route('isbn.case.msg', ['id' => (int)$w['id']]); $closed = false; include __DIR__ . '/_messages.php'; ?>
    </div>
  </div>
</div>
<script>
(function () {   // pole ISBN tylko przy „Nadano ISBN”
  var f = document.getElementById('stForm'); if (!f) return;
  function sync() { var v = (f.querySelector('input[name="status"]:checked') || {}).value; f.querySelectorAll('[data-for]').forEach(function (b) { b.hidden = b.dataset.for !== v; }); }
  f.addEventListener('change', sync); sync();
})();
</script>
<?php include dirname(__DIR__, 3) . '/includes/footer.php'; ?>
