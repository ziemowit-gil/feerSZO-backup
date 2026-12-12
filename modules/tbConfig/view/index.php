<?php
/**
 * modules/tbConfig/view/index.php — konfigurator Thunderbirda (GET /thunderbird). Szata jak /kalendarz-kontakty.
 * Zmienne: $email, $cloudUid, $cloudUrl, $org, $person, $signature, $result, $code, $left, $hasAddon.
 */
$base    = rtrim(APP_URL, '/');
$tb      = $base . '/thunderbird';
$hasPass = $result !== null;
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Thunderbird: konfigurator · <?= h($org) ?></title>
<style>
:root { --cyan:#1ba1e2; --dark:#1d1d1d; --ok:#006e00; --warn:#a14400; --line:#d9d9d9; --mute:#595959; }
* { box-sizing: border-box; }
body { margin: 0; font-family: "Segoe UI", system-ui, -apple-system, Arial, sans-serif; color: #1d1d1d; background: #f4f4f4; font-size: 15px; line-height: 1.5; }
a { color: #0f6fa8; }
.bar { background: var(--dark); color: #fff; padding: 0 20px; min-height: 52px; display: flex; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 3px solid var(--cyan); flex-wrap: wrap; }
.bar a { color: #fff; }
main { max-width: 820px; margin: 0 auto; padding: 24px 20px 60px; }
h1 { font-weight: 300; font-size: 30px; margin: 8px 0 4px; }
section { background: #fff; border: 1px solid var(--line); padding: 4px 22px 20px; margin: 18px 0; }
h2 { font-weight: 400; font-size: 21px; margin: 16px 0 6px; }
.help { color: var(--mute); font-size: 14px; }
.btn { display: inline-block; background: #0f6fa8; color: #fff; border: 2px solid #0f6fa8; padding: 8px 18px; font: inherit; cursor: pointer; text-decoration: none; }
.btn.ghost { background: #fff; color: #0f6fa8; }
.btn:focus-visible, a:focus-visible, textarea:focus-visible, summary:focus-visible { outline: 3px solid #ffbf47; outline-offset: 2px; }
.row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 12px; }
textarea { width: 100%; min-height: 110px; font: 13px/1.4 ui-monospace, Menlo, Consolas, monospace; border: 1px solid #767676; padding: 8px; word-break: break-all; }
.ok { color: var(--ok); font-weight: 600; }
.imp { border-left: 4px solid var(--warn); background: #fff4e5; padding: 10px 14px; margin: 12px 0; }
.sig { border: 1px dashed var(--line); padding: 14px; margin-top: 10px; overflow-x: auto; }
ol li { margin: 4px 0; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
</head>
<body>
<div class="bar"><b><?= h($org) ?> · Thunderbird</b><a href="<?= h($base . '/uslugi-it') ?>">Pomoc IT</a></div>
<main>
  <h1>Thunderbird i Betterbird: konfigurator</h1>
  <p>Ustawisz tu program pocztowy dla <b><?= h($email) ?></b>: pocztę dPoczta, swoją stopkę, kontakty i kalendarze z chmury oraz wysyłanie dużych załączników przez chmurę.</p>

  <section aria-labelledby="s1">
    <h2 id="s1">1. Zainstaluj dodatek „FEER: Poczta i chmura”</h2>
    <?php if ($hasAddon): ?>
    <div class="row"><a class="btn" href="<?= h($tb . '/dodatek') ?>" download>Pobierz dodatek (.xpi)</a></div>
    <?php else: ?>
    <p class="imp" role="note">Plik dodatku jest chwilowo niedostępny. Napisz do Helpdesku IT.</p>
    <?php endif; ?>
    <ol>
      <li>W Thunderbirdzie otwórz menu ≡ → Dodatki i motywy.</li>
      <li>Kliknij koło zębate → „Zainstaluj dodatek z pliku…” i wybierz pobrany plik.</li>
      <li>Potwierdź „Dodaj”. Otworzy się strona dodatku.</li>
    </ol>
  </section>

  <section aria-labelledby="s2">
    <h2 id="s2">2. Połącz z chmurą (kontakty, kalendarze, duże załączniki)</h2>
    <?php if ($hasPass): ?>
      <p class="ok">Połączono z chmurą jako <?= h($result['login']) ?>.</p>
      <p class="help">Hasło aplikacji jest w kodzie poniżej jeszcze przez <?= (int)$left ?> min. Potem połącz ponownie.</p>
      <form method="post" action="<?= h($tb . '/zakoncz') ?>"><?= Router::csrfField() ?><button type="submit" class="btn ghost">Usuń hasło z kodu</button></form>
    <?php elseif ($cloudUrl !== '' && $cloudUid !== ''): ?>
      <p>Otworzy się strona chmury. Zaloguj się i kliknij „Udziel dostępu”. Wrócisz tu automatycznie. Ten krok możesz pominąć, wtedy kod ustawi tylko pocztę i stopkę.</p>
      <form method="post" action="<?= h($base . '/kalendarz-kontakty/polacz') ?>"><?= Router::csrfField() ?>
        <input type="hidden" name="purpose" value="thunderbird">
        <button type="submit" class="btn">Połącz z chmurą</button>
      </form>
    <?php else: ?>
      <p class="imp" role="note">Nie masz jeszcze konta w chmurze plików. Załóż je w <a href="<?= h($base . '/tozsamosc/index.php#sso') ?>">Tożsamości</a>, a potem wróć tutaj. Bez chmury kod ustawi pocztę i stopkę.</p>
    <?php endif; ?>
  </section>

  <section aria-labelledby="s3">
    <h2 id="s3">3. Skopiuj kod konfiguracji i wklej go w dodatku</h2>
    <label for="tbCode">Kod konfiguracji<?= $hasPass ? ' (poczta, stopka i chmura)' : ' (poczta i stopka)' ?></label>
    <textarea id="tbCode" readonly spellcheck="false" aria-describedby="tbCodeHelp"><?= h($code) ?></textarea>
    <div class="row"><button type="button" class="btn" id="tbCopy">Kopiuj kod</button><span id="tbCopied" role="status" aria-live="polite"></span></div>
    <p class="help" id="tbCodeHelp">W dodatku wklej kod w pole „Kod z SZO” i kliknij „Skonfiguruj”. Hasło do poczty Thunderbird zapyta przy pierwszym pobraniu wiadomości.</p>
    <?php if ($hasPass): ?>
    <p class="imp" role="note">Kod zawiera hasło aplikacji do Twojej chmury. Nie wysyłaj go nikomu i nie zapisuj w dokumentach.</p>
    <?php endif; ?>
  </section>

  <section aria-labelledby="s4">
    <h2 id="s4">Twoja stopka</h2>
    <p class="help">Dodatek ustawi ją dla <?= h($email) ?>. Dane zmienisz w module <a href="<?= h($base . '/modules/stopka/index.php') ?>">Stopka e-mail</a>.</p>
    <div class="sig"><?= $signature ?></div>
    <div class="row"><a class="btn ghost" href="<?= h($tb . '/podpis') ?>" download>Pobierz stopkę (.html)</a></div>
  </section>

  <section aria-labelledby="s5">
    <h2 id="s5">Bez dodatku</h2>
    <details>
      <summary>Pokaż ustawienia ręczne</summary>
      <ol>
        <li>Thunderbird → Nowe konto pocztowe: wpisz imię i nazwisko, <?= h($email) ?> i hasło do poczty. Serwery ustawią się same.</li>
        <li>Jeśli trzeba wpisać ręcznie: IMAP imap.dpoczta.pl, port 993, SSL/TLS; SMTP smtp.dpoczta.pl, port 587, STARTTLS; nazwa użytkownika <?= h($email) ?>.</li>
        <li>Stopka: pobierz plik stopki, potem Ustawienia konta → zaznacz „Dołącz podpis z pliku” i wskaż ten plik.</li>
        <li>Kontakty i kalendarze: <a href="<?= h($base . '/kalendarz-kontakty') ?>">Kalendarz i kontakty z chmury</a>, opcja „Thunderbird albo inny program”.</li>
      </ol>
    </details>
  </section>
</main>
<script>
document.getElementById('tbCopy').addEventListener('click', function () {
  var t = document.getElementById('tbCode'), out = document.getElementById('tbCopied');
  t.select();
  (navigator.clipboard ? navigator.clipboard.writeText(t.value) : Promise.reject())
    .catch(function () { document.execCommand('copy'); })
    .then(function () { out.textContent = 'Skopiowano.'; });
});
</script>
</body>
</html>
