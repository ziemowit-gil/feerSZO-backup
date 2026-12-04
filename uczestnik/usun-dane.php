<?php
/**
 * uczestnik/usun-dane.php — potwierdzenie wniosku o usunięcie danych (link z maila, 2026-12-04).
 *
 * GET  ?t=TOKEN — co się stanie i przycisk „Potwierdzam”; samo otwarcie linku niczego nie usuwa
 *                 (skanery poczty otwierają linki same).
 * POST t=TOKEN, email, understand — anonimizacja (crm_privacy_request_confirm), token jednorazowy.
 *                 Żeby nie dało się tego zrobić przypadkiem: trzeba wpisać swój adres e-mail i zaznaczyć „Rozumiem”.
 * Strona celowo nie korzysta z _boot.php: działa także przy wyłączonym Portalu beneficjenta,
 * bo wniosek może złożyć pracownik w CRM.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_once dirname(__DIR__) . '/includes/crm_portal.php';
require_once dirname(__DIR__) . '/includes/crm_privacy.php';
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$token = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$org   = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
$state = 'ask';
$msg   = '';

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $req = crm_privacy_request_by_token($token);
    // Zabezpieczenie przed przypadkiem: osoba wpisuje swój adres e-mail i zaznacza, że rozumie skutki
    $mail = $req ? mb_strtolower(trim((string)(db_one("SELECT email FROM crm_contacts WHERE id=?", [(int)$req['contact_id']])['email'] ?? ''))) : '';
    if ($req && (empty($_POST['understand']) || $mail === '' || mb_strtolower(trim((string)($_POST['email'] ?? ''))) !== $mail)) {
        $err = empty($_POST['understand'])
            ? 'Zaznacz pole „Rozumiem, że tego nie da się cofnąć”.'
            : 'Wpisany adres e-mail nie zgadza się z adresem, na który wysłaliśmy wiadomość.';
        $res = ['status' => 'ask', 'error' => ''];
    } else {
        $res = crm_privacy_request_confirm($token);
    }
    $state = $res['status'];
    $msg   = $res['error'];
    // osoba zalogowana w portalu na tę kartotekę: sesja kończy się razem z danymi
    if ($req && $state === 'done') {
        try { crm_portal_session(); if ((int)($_SESSION['portal']['cid'] ?? 0) === (int)$req['contact_id']) crm_portal_logout(); } catch (\Throwable $e) {}
    }
} elseif (!crm_privacy_request_by_token($token)) {
    $state = 'invalid';
}
http_response_code($state === 'invalid' ? 410 : 200);
?><!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Usunięcie danych — <?= h($org) ?></title>
<style>
  body { margin:0; font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; font-size:1.125rem; line-height:1.6; color:#111827; background:#F3F4F6; }
  main { max-width:40rem; margin:2rem auto; padding:1.75rem; background:#fff; border-radius:14px; border:1px solid #D1D5DB; }
  h1 { font-size:1.6rem; margin:0 0 1rem; }
  h2 { font-size:1.15rem; margin:1.25rem 0 .25rem; }
  ul { padding-left:1.25rem; margin:.25rem 0 0; }
  .muted { color:#4B5563; }
  .btn { display:inline-block; min-height:44px; padding:.7rem 1.3rem; border-radius:8px; font:inherit; font-weight:600; cursor:pointer; border:2px solid #B42318; background:#B42318; color:#fff; }
  .btn:focus-visible, a:focus-visible { outline:3px solid #1E6DFF; outline-offset:2px; }
  .ok  { border-left:4px solid #067647; padding:.5rem 1rem; background:#ECFDF3; }
  .bad { border-left:4px solid #B42318; padding:.5rem 1rem; background:#FEF3F2; }
  a { color:#1D4ED8; }
</style>
</head>
<body>
<main id="main" tabindex="-1">
<?php if ($state === 'ask'): ?>
  <h1>Potwierdź usunięcie swoich danych</h1>
  <p>Po kliknięciu przycisku usuniemy Twoje dane z bazy kontaktów <?= h($org) ?>. Tego nie da się cofnąć.</p>
  <h2>Co usuniemy</h2>
  <ul><li>imię i nazwisko, e-mail, telefon i adres</li><li>notatki i treść korespondencji z nami</li><li>zapisy na wydarzenia, tagi i dostęp do Portalu beneficjenta</li></ul>
  <h2>Co musi zostać</h2>
  <ul><li>umowy i dokumenty, które musimy przechowywać z mocy prawa (np. księgowe)</li><li>dane w systemie Fundacji poza bazą kontaktów, np. kadry i ewidencja szkoleń</li><li>informacja, że nie chcesz dostawać od nas wiadomości</li><li>Twój wniosek w rejestrze spraw (to dowód, że go wykonaliśmy)</li></ul>
  <h2>Potwierdzenie</h2>
  <?php if ($err !== ''): ?><p class="bad" role="alert" id="errMsg"><?= h($err) ?></p><?php endif; ?>
  <form method="post" style="margin-top:.5rem">
    <input type="hidden" name="t" value="<?= h($token) ?>">
    <label for="em" style="display:block;font-weight:600">Wpisz adres e-mail, na który dostałeś(-aś) tę wiadomość</label>
    <input type="email" id="em" name="email" required autocomplete="off" spellcheck="false"
           style="width:100%;max-width:24rem;min-height:44px;font:inherit;padding:.4rem .6rem;border:2px solid #6B7280;border-radius:8px;margin:.25rem 0 1rem"
           <?= $err !== '' ? 'aria-describedby="errMsg" aria-invalid="true"' : '' ?>>
    <div style="display:flex;gap:.6rem;align-items:flex-start;margin-bottom:1.25rem">
      <input type="checkbox" id="und" name="understand" value="1" required style="width:1.4rem;height:1.4rem;margin-top:.2rem">
      <label for="und">Rozumiem, że tego nie da się cofnąć. Chcę, żeby moje dane zostały usunięte.</label>
    </div>
    <button class="btn">Potwierdzam usunięcie danych</button>
  </form>
  <p class="muted" style="margin-top:1rem">Jeśli nie chcesz usuwać danych, po prostu zamknij tę stronę.</p>
<?php elseif ($state === 'done'): ?>
  <h1>Usunęliśmy Twoje dane</h1>
  <p class="ok" role="status">Twoje dane zniknęły z naszej bazy kontaktów. Na adres e-mail wyślemy jeszcze jedno, krótkie potwierdzenie.</p>
<?php elseif ($state === 'blocked'): ?>
  <h1>Przyjęliśmy potwierdzenie</h1>
  <p class="bad" role="status">Części Twoich danych nie możemy usunąć od razu, bo łączą się z umową albo dokumentami, które musimy przechowywać. Zespół sprawdzi wniosek i odpowie Ci w ciągu miesiąca.</p>
<?php elseif ($state === 'failed'): ?>
  <h1>Coś poszło nie tak</h1>
  <p class="bad" role="alert"><?= h($msg) ?></p>
<?php else: ?>
  <h1>Link nie działa</h1>
  <p class="bad" role="alert">Link jest nieważny, wygasł albo został już użyty. Jeśli nadal chcesz usunąć swoje dane, poproś o to jeszcze raz w Portalu beneficjenta albo napisz do nas.</p>
<?php endif; ?>
</main>
<script>document.getElementById('main').focus();</script>
</body>
</html>
