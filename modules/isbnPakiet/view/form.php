<?php
/**
 * modules/isbnPakiet/view/form.php — publiczny kreator pakietu ISBN (Bootstrap 5.3.3).
 * Zmienne: $raw (wartości/kody), $errors (klucz => komunikat), $start (krok startowy), $sent, $sendErr, $sv (pola wysyłki).
 * Bez JavaScriptu wszystkie kroki są widoczne jeden pod drugim, a walidację robi serwer (błędy przy polach).
 * Listy wyboru: IsbnController::options() (Słownik Centralny), „Inne” = pole {klucz}_inne.
 */
$C = IsbnController::class;
$O = IsbnController::OTHER;
$inv = fn(string $k) => isset($errors[$k]) ? ' is-invalid" aria-invalid="true' : '';
$err = fn(string $k) => '<div class="invalid-feedback d-block" id="e-' . $k . '">' . h($errors[$k] ?? '') . '</div>';
$lab = function (string $k, bool $legend = false) use ($C): string {
    [$label, $req] = $C::FIELDS[$k];
    $mark = $req ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span>' : ' <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span>';
    return $legend ? '<legend class="form-label fw-semibold fs-6">' . h($label) . $mark . '</legend>' : '<label class="form-label fw-semibold" for="f-' . $k . '">' . h($label) . $mark . '</label>';
};
$hint = fn(string $k, ?string $t) => $t ? '<div class="form-text" id="h-' . $k . '">' . h($t) . '</div>' : '';
$desc = fn(string $k, ?string $t) => trim(($t ? 'h-' . $k . ' ' : '') . 'e-' . $k);

/** Pole tekstowe. */
$text = function (string $k, array $o = []) use ($C, $raw, $inv, $err, $lab, $hint, $desc): string {
    $req = $C::FIELDS[$k][1];
    return '<div class="mb-3' . (isset($o['wrap']) ? ' ' . $o['wrap'] : '') . '" data-f="' . $k . '">' . $lab($k)
        . '<input class="form-control' . $inv($k) . '" type="' . ($o['type'] ?? 'text') . '" id="f-' . $k . '" name="' . $k . '" value="' . h((string)($raw[$k] ?? '')) . '" maxlength="300"'
        . ($req ? ' data-req' : '') . (isset($o['ac']) ? ' autocomplete="' . $o['ac'] . '"' : '') . (isset($o['check']) ? ' data-check="' . $o['check'] . '"' : '')
        . ' aria-describedby="' . $desc($k, $o['hint'] ?? null) . '">' . $hint($k, $o['hint'] ?? null) . $err($k) . '</div>';
};

/** Pole wyboru: radio / select / checks, z „Inne”. */
$choice = function (string $k, array $o = []) use ($C, $O, $raw, $inv, $err, $lab, $hint, $desc): string {
    $type = $C::type($k);
    $opts = $C::options($k);
    $other = !in_array($k, ['plec', 'rok'], true);
    $req = $C::FIELDS[$k][1];
    $cur = $raw[$k] ?? ($type === 'checks' ? [] : '');
    foreach ($o['labels'] ?? [] as $c => $l) if (isset($opts[$c])) $opts[$c] = $l;   // etykieta w kreatorze ≠ tekst w PDF
    $otherVal = h((string)($raw[$k . '_inne'] ?? ''));
    $otherPh = h($o['other'] ?? 'Wpisz własną odpowiedź');
    $otherInput = fn(string $id) => '<input class="form-control form-control-sm mt-1" type="text" id="' . $id . '" name="' . $k . '_inne" value="' . $otherVal . '" maxlength="600" aria-label="'
        . h($C::FIELDS[$k][0]) . ' — inne" placeholder="' . $otherPh . '" data-other-for="' . $k . '">';
    $wrap = '<div class="mb-3' . (isset($o['wrap']) ? ' ' . $o['wrap'] : '') . '" data-f="' . $k . '" data-type="' . $type . '"' . ($req ? ' data-req' : '') . '>';
    if ($type === 'select') {
        $h = $wrap . $lab($k) . '<select class="form-select' . $inv($k) . '" id="f-' . $k . '" name="' . $k . '" aria-describedby="' . $desc($k, $o['hint'] ?? null) . '">';
        foreach ($opts as $c => $l) $h .= '<option value="' . h((string)$c) . '"' . ((string)$cur === (string)$c ? ' selected' : '') . '>' . h($l) . '</option>';
        if ($other) $h .= '<option value="' . $O . '"' . ($cur === $O ? ' selected' : '') . '>Inne…</option>';
        $h .= '</select>' . ($other ? '<div data-other-box="' . $k . '">' . $otherInput('f-' . $k . '-inne') . '</div>' : '');
        return $h . $hint($k, $o['hint'] ?? null) . $err($k) . '</div>';
    }
    $multi = $type === 'checks';
    $h = $wrap . '<fieldset aria-describedby="' . $desc($k, $o['hint'] ?? null) . '">' . $lab($k, true);
    $i = 0;
    $inline = !empty($o['inline']);
    foreach ($opts as $c => $l) {
        $id = $i++ === 0 ? 'f-' . $k : 'f-' . $k . '-' . $i;
        $on = $multi ? in_array((string)$c, (array)$cur, true) : (string)$cur === (string)$c;
        $h .= '<div class="form-check' . ($inline ? ' form-check-inline' : '') . '"><input class="form-check-input" type="' . ($multi ? 'checkbox' : 'radio') . '" name="' . $k . ($multi ? '[]' : '') . '" id="' . $id
            . '" value="' . h((string)$c) . '"' . ($on ? ' checked' : '') . '><label class="form-check-label" for="' . $id . '">' . h($l) . '</label></div>';
    }
    if ($other) {
        $on = $multi ? in_array($O, (array)$cur, true) : $cur === $O;
        $h .= '<div class="form-check"><input class="form-check-input" type="' . ($multi ? 'checkbox' : 'radio') . '" name="' . $k . ($multi ? '[]' : '') . '" id="f-' . $k . '-o" value="' . $O . '"'
            . ($on ? ' checked' : '') . '><label class="form-check-label" for="f-' . $k . '-o">' . h($o['otherLabel'] ?? 'Inne') . '</label>'
            . '<div data-other-box="' . $k . '">' . $otherInput('f-' . $k . '-inne') . '</div></div>';
    }
    return $h . '</fieldset>' . $hint($k, $o['hint'] ?? null) . $err($k) . '</div>';
};

$steps = $C::STEPS;
$n = count($steps);
$no = array_flip(array_keys($steps));
$nav = function (string $id, ?string $prev, ?string $next, string $nextLabel = 'Dalej') use ($steps): string {
    return '<div class="d-flex justify-content-between gap-2 mt-2 sw-stepnav d-none">'
        . ($prev ? '<button type="button" class="btn btn-outline-secondary" data-go="s-' . $prev . '"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>' : '<span></span>')
        . ($next ? '<button type="button" class="btn btn-primary" data-go="s-' . $next . '" data-next>' . h($nextLabel) . ' <i class="bi bi-arrow-right" aria-hidden="true"></i></button>' : '')
        . '</div>';
};
$head = fn(string $id) => '<h2 class="h5" id="s-' . $id . '-h" tabindex="-1">Krok ' . ($no[$id] + 1) . ' z ' . $n . ': ' . h($steps[$id]) . '</h2>';
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Wniosek o ISBN — kreator · Fundacja FEER</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
dialog::backdrop{background:rgba(20,24,31,.55)}
.btn-primary{--bs-btn-bg:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0B3FA8;--bs-btn-hover-border-color:#0B3FA8;--bs-btn-active-bg:#093487}   /* #1E6DFF przyciemniony do kontrastu ≥ 4,5:1 */
.btn-outline-primary{--bs-btn-color:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0F4FD1;--bs-btn-hover-border-color:#0F4FD1}
.bg-primary{background-color:#0F4FD1!important}
.nav-pills{--bs-nav-pills-link-active-bg:#0F4FD1}.nav-link{color:#0F4FD1}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.sw-js .sw-step:not(.sw-on){display:none}
.sw-nav .nav-link.sw-done::before{content:"\2713\00a0"}
.sw-js [data-other-box][hidden]{display:none}
.sw-choose #swWizard{display:none}
</style></head><body class="bg-body-tertiary">
<header class="bg-primary text-white py-2 px-3"><b>Fundacja FEER</b> <span class="opacity-75 small">· wniosek o nadanie ISBN</span></header>
<main id="main" class="container py-4" style="max-width:860px">
  <h1 class="h3 mb-1">Wniosek o numer ISBN</h1>
  <p class="mb-2">Odpowiesz na kilka pytań, a kreator przygotuje komplet dokumentów do podpisu. Zajmie to około 5 minut.</p>
  <?php $account = $account ?? null; $choose = !$account && !$sent && !$errors && $sendErr === '' && $start === 'ty'; ?>
  <p class="small text-body-secondary mb-3">Masz już podpisane dokumenty? <a href="#s-wyslij" data-go="s-wyslij">Przejdź od razu do wysyłki skanu</a>.</p>
  <?php if ($account): ?>
    <div class="alert alert-light border small d-flex flex-wrap align-items-center gap-2" role="status">
      <i class="bi bi-person-check-fill text-success fs-5" aria-hidden="true"></i>
      <span>Zalogowano jako <b><?= h($account['imie_nazwisko'] ?: $account['email']) ?></b>. <a href="<?= h(route('isbn.mine')) ?>">Moje wnioski</a>. Dane z Twojego konta i umowy z Fundacją są już wpisane. Sprawdź je i popraw, jeśli coś się zmieniło.</span>
    </div>
  <?php elseif ($choose): ?>
    <section class="card mb-4 border-primary" id="swChoice" aria-labelledby="swChoice-h"><div class="card-body">
      <h2 class="h5" id="swChoice-h">Czy współpracujesz już z Fundacją?</h2>
      <p class="small text-body-secondary">Jeśli masz konto w SZO (np. jako wolontariusz, współpracownik albo uczestnik), zaloguj się. Wpiszemy Twoje dane za Ciebie, a zgłoszenie połączymy z Twoim kontem.</p>
      <div class="row g-2">
        <div class="col-md-6"><a class="btn btn-primary w-100 py-3 text-start" href="<?= h(IsbnController::loginUrl()) ?>">
          <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> <b>Tak, zaloguj mnie do SZO</b><span class="d-block small opacity-75">Mam konto i współpracuję z Fundacją</span></a></div>
        <div class="col-md-6"><a class="btn btn-outline-primary w-100 py-3 text-start" href="#s-ty" id="swGuest">
          <i class="bi bi-pencil-square me-1" aria-hidden="true"></i> <b>Nie, wypełnię bez logowania</b><span class="d-block small">Zgłaszam się jednorazowo</span></a></div>
      </div>
    </div></section>
  <?php endif; ?>
  <div id="swWizard">

  <?php if ($errors): ?>
    <div class="alert alert-danger" role="alert" id="swErrors" tabindex="-1"><b>Popraw zaznaczone pola:</b>
      <ul class="mb-0"><?php foreach ($errors as $k => $m): ?><li><a href="#f-<?= h($k) ?>" class="alert-link"><?= h($C::FIELDS[$k][0] ?? $k) ?></a>: <?= h($m) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <nav aria-label="Kroki kreatora" class="mb-3">
    <ol class="nav nav-pills sw-nav flex-wrap gap-1 list-unstyled mb-0" id="swNav">
      <?php $i = 0; foreach ($steps as $id => $label): $i++; ?><li class="nav-item"><a class="nav-link border" href="#s-<?= $id ?>" data-step="s-<?= $id ?>"><?= $i ?>. <?= h($label) ?></a></li><?php endforeach; ?>
    </ol>
  </nav>

  <form method="post" action="<?= h(route('isbn.pdf')) ?>" id="swForm" novalidate>
    <?= Router::csrfField() ?>

    <section class="card mb-3 sw-step" id="s-ty" aria-labelledby="s-ty-h"><div class="card-body">
      <?= $head('ty') ?>
      <p class="small text-body-secondary">Wpiszesz je raz, a my wstawimy je do wszystkich dokumentów.</p>
      <?= $choice('plec', ['inline' => 1, 'hint' => 'Od tego zależy, czy w dokumentach będzie „autorka” czy „autor”.']) ?>
      <?= $text('imie_nazwisko', ['ac' => 'name']) ?>
      <?= $text('adres', ['ac' => 'street-address', 'hint' => 'Ulica, numer, kod pocztowy, miejscowość.']) ?>
      <div class="row">
        <?= $text('email', ['type' => 'email', 'ac' => 'email', 'check' => 'email', 'wrap' => 'col-md-6']) ?>
        <?= $text('telefon', ['type' => 'tel', 'ac' => 'tel', 'check' => 'phone', 'wrap' => 'col-md-6']) ?>
      </div>
      <?= $text('miejscowosc', ['wrap' => 'col-md-6', 'hint' => 'Wpiszemy ją obok daty. Datą będzie dzień pobrania PDF.']) ?>
      <?= $nav('ty', null, 'pub') ?>
    </div></section>

    <section class="card mb-3 sw-step" id="s-pub" aria-labelledby="s-pub-h"><div class="card-body">
      <?= $head('pub') ?>
      <p class="small text-body-secondary">Dane książki, dla której chcesz numer ISBN.</p>
      <?= $text('tytul') ?>
      <?= $text('podtytul') ?>
      <?= $text('autorzy', ['hint' => 'Wpisz tylko pozostałe osoby, po przecinku. Ciebie dopiszemy sami. Jeśli piszesz sama lub sam, zostaw puste.']) ?>
      <div class="row">
        <?= $choice('wydanie', ['wrap' => 'col-md-6', 'other' => 'Np. Wydanie IV']) ?>
        <?= $choice('jezyk', ['wrap' => 'col-md-6', 'other' => 'Np. hiszpański']) ?>
        <?= $choice('rok', ['wrap' => 'col-md-6']) ?>
        <?= $text('miejsce', ['wrap' => 'col-md-6']) ?>
      </div>
      <?= $choice('postacie', ['hint' => 'Możesz zaznaczyć kilka. Każda wersja dostaje osobny numer ISBN.', 'otherLabel' => 'Inna', 'other' => 'Np. e-book DOCX']) ?>
      <?= $choice('dystrybucja', ['hint' => 'Możesz zaznaczyć kilka.']) ?>
      <?= $nav('pub', 'ty', 'prawa') ?>
    </div></section>

    <section class="card mb-3 sw-step" id="s-prawa" aria-labelledby="s-prawa-h"><div class="card-body">
      <?= $head('prawa') ?>
      <p class="small text-body-secondary">Te odpowiedzi trafią do oświadczenia o prawach autorskich. Najczęstsze odpowiedzi są już zaznaczone. Jeśli masz wątpliwości, napisz o nich w uwagach przy wysyłce skanu.</p>
      <?= $choice('podstawa') ?>
      <?= $choice('zakres') ?>
      <?= $choice('wyjatki', ['inline' => 1, 'labels' => ['brak' => 'Nie'], 'otherLabel' => 'Tak, opiszę', 'other' => 'Co i dlaczego?']) ?>
      <?= $choice('cudze') ?>
      <?= $choice('zastrzezenie', ['inline' => 1, 'labels' => ['brak' => 'Nie'], 'otherLabel' => 'Tak, opiszę', 'other' => 'Np. e-book ma już ISBN od innego wydawcy']) ?>
      <?= $text('zalacznik', ['hint' => 'Np. umowa wydawnicza albo zgody współautorów. Jeśli nic nie dołączasz, zostaw puste.']) ?>
      <?= $nav('prawa', 'pub', 'pdf', 'Sprawdź i pobierz') ?>
    </div></section>

    <section class="card mb-3 sw-step" id="s-pdf" aria-labelledby="s-pdf-h"><div class="card-body">
      <?= $head('pdf') ?>
      <p class="small text-body-secondary mb-2">Sprawdź, czy wszystko się zgadza. Błąd poprawisz przyciskiem „Zmień”.</p>
      <div id="swSummary" class="mb-3"><p class="text-body-secondary">Podsumowanie pojawi się po przejściu kroków.</p></div>
      <h3 class="h6">Co dalej</h3>
      <ol class="small mb-3">
        <li>Pobierz PDF i wydrukuj go.</li>
        <li>Czytelnie podpisz Część I (oświadczenie) i Część II (prośbę). Części III nie podpisujesz, zrobi to Fundacja.</li>
        <li>Zeskanuj podpisane strony albo zrób im zdjęcia telefonem i odeślij je w kroku 5.</li>
        <li>Oryginały wyślij pocztą.</li>
      </ol>
      <div class="alert alert-warning border-2 small mb-3" role="note"><b><i class="bi bi-envelope-paper" aria-hidden="true"></i> Ważne: wyślij też oryginały pocztą.</b> Dzięki skanowi zaczniemy od razu, ale podpisane dokumenty na papierze musimy mieć w archiwum Fundacji. Wyślij je na adres:<br>
        <span class="d-inline-block mt-1 fw-semibold">Fundacja Edukacji Empatii Rozwoju „FEER”<br>ul. Zamknięta 10/1.5<br>30-554 Kraków</span></div>
      <p class="small text-body-secondary">Danych z kreatora nie przechowujemy. PDF tworzy się od razu i pobierasz go tylko Ty.</p>
      <div class="d-flex flex-wrap justify-content-between gap-2">
        <button type="button" class="btn btn-outline-secondary sw-stepnav d-none" data-go="s-prawa"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="submit" class="btn btn-primary btn-lg"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Pobierz PDF do podpisu</button>
      </div>
      <p class="mt-3 mb-0 sw-stepnav d-none"><button type="button" class="btn btn-link p-0" data-go="s-wyslij">Mam już podpisane dokumenty, przejdź do wysyłki</button></p>
    </div></section>
  </form>

  <form method="post" action="<?= h(route('isbn.send')) ?>" enctype="multipart/form-data" class="card mb-3 sw-step" id="s-wyslij" aria-labelledby="s-wyslij-h">
    <?= Router::csrfField() ?>
    <div class="card-body">
      <?= $head('wyslij') ?>
      <?php if ($sent): ?>
        <div class="alert alert-success" role="status" tabindex="-1" id="sentOk"><b>Dziękujemy, skan dotarł do Fundacji.</b>
          <?php foreach ([['nr', 'Numer sprawy w EZD'], ['reg', 'Numer w Rejestrze wniosków'], ['kro', 'Numer KRO']] as [$k, $l]): if (($sentInfo[$k] ?? '') === '') continue; ?>
            <span class="d-block mt-1"><?= h($l) ?>: <b class="font-monospace"><?= h($sentInfo[$k]) ?></b></span>
          <?php endforeach; ?>
          <span class="d-block mt-2">Potwierdzenie wysłaliśmy na Twój e-mail. Napiszemy do Ciebie, gdy złożymy wniosek o ISBN.</span></div>
        <?= str_replace('Ważne: wyślij też oryginały pocztą.', 'Nie zapomnij o oryginałach.', '<div class="alert alert-warning border-2 small mb-3" role="note"><b><i class="bi bi-envelope-paper" aria-hidden="true"></i> Ważne: wyślij też oryginały pocztą.</b> Dzięki skanowi zaczniemy od razu, ale podpisane dokumenty na papierze musimy mieć w archiwum Fundacji. Wyślij je na adres:<br>
        <span class="d-inline-block mt-1 fw-semibold">Fundacja Edukacji Empatii Rozwoju „FEER”<br>ul. Zamknięta 10/1.5<br>30-554 Kraków</span></div>') ?>
      <?php endif; ?>
      <?php if ($sendErr !== ''): ?>
        <div class="alert alert-danger" role="alert" tabindex="-1" id="sendErr"><?= h($sendErr) ?></div>
      <?php endif; ?>
      <div class="alert alert-info small" id="swAfterPdf" role="status" hidden><b>PDF się pobiera.</b> Wydrukuj go i podpisz Część I i II. Skan możesz wysłać od razu albo później: wróć wtedy na tę stronę i kliknij „Masz już podpisane dokumenty?”.</div>
      <?php if (!$sent): ?><p class="small text-body-secondary">Dodaj skan albo zdjęcia podpisanych Części I i II. Imię, e-mail i tytuł uzupełnimy z kreatora, jeśli wypełniasz go w tej przeglądarce.</p><?php endif; ?>
      <div class="s-fields"<?= $sent ? ' hidden' : '' ?>>
      <input type="hidden" name="s_dane" id="s-dane" value="">
      <div class="row">
        <div class="mb-3 col-md-6"><label class="form-label fw-semibold" for="s-imie">Imię i nazwisko <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
          <input class="form-control" id="s-imie" name="s_imie" required maxlength="200" autocomplete="name" value="<?= h((string)($sv['s_imie'] ?? '')) ?>"></div>
        <div class="mb-3 col-md-6"><label class="form-label fw-semibold" for="s-email">E-mail <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
          <input class="form-control" type="email" id="s-email" name="s_email" required maxlength="200" autocomplete="email" value="<?= h((string)($sv['s_email'] ?? '')) ?>"></div>
      </div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-tytul">Tytuł publikacji <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span></label>
        <input class="form-control" id="s-tytul" name="s_tytul" maxlength="300" value="<?= h((string)($sv['s_tytul'] ?? '')) ?>"></div>
      <div class="mb-3 col-md-6"><label class="form-label fw-semibold" for="s-znak">Znak pakietu <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span></label>
        <input class="form-control font-monospace" id="s-znak" name="s_znak" maxlength="60" value="<?= h((string)($sv['s_znak'] ?? $znak)) ?>" aria-describedby="h-znak">
        <div class="form-text" id="h-znak">Znajdziesz go w stopce PDF pod kodem kreskowym. Jeśli pobierałeś PDF w tej przeglądarce, wpisze się sam.</div></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-skan">Skan albo zdjęcia podpisanych stron <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (wymagane)</span></label>
        <input class="form-control" type="file" id="s-skan" name="skan[]" multiple required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-describedby="h-skan">
        <div class="form-text" id="h-skan">PDF, JPG albo PNG. Do 5 plików, razem najwyżej 15 MB. Zdjęcia z telefonu też się nadają.</div></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="s-uwagi">Uwagi <span class="fw-normal text-body-secondary small">(nieobowiązkowe)</span></label>
        <textarea class="form-control" id="s-uwagi" name="s_uwagi" rows="2" maxlength="2000"><?= h((string)($sv['s_uwagi'] ?? '')) ?></textarea></div>
      <div class="d-none" aria-hidden="true"><label for="s-www">Nie wypełniaj</label><input id="s-www" name="s_www" tabindex="-1" autocomplete="off"></div>
      <div class="d-flex justify-content-between gap-2">
        <button type="button" class="btn btn-outline-secondary sw-stepnav d-none" data-go="s-pdf"><i class="bi bi-arrow-left" aria-hidden="true"></i> Wstecz</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i> Wyślij skan do Fundacji</button>
      </div>
      </div>
      <?php if ($sent): ?><a class="btn btn-outline-primary" href="<?= h(route('isbn.form')) ?>">Nowy wniosek o ISBN</a><?php endif; ?>
    </div>
  </form>
  </div>
</main>
<footer class="container pb-4 small text-body-secondary" style="max-width:860px">Fundacja Edukacji Empatii Rozwoju „FEER” · ul. Zamknięta 10/1.5, 30-554 Kraków</footer>
<script>
(function () {
  var OTHER = <?= json_encode($O) ?>;
  var form = document.getElementById('swForm'), send = document.getElementById('s-wyslij'), nav = document.getElementById('swNav');
  var steps = Array.prototype.slice.call(document.querySelectorAll('.sw-step'));
  document.documentElement.classList.add('sw-js');
  var choice = document.getElementById('swChoice');   // wybór na starcie: konto SZO albo bez logowania
  if (choice && location.hash !== '#s-wyslij') {
    document.documentElement.classList.add('sw-choose');
    document.getElementById('swGuest').addEventListener('click', function (ev) {
      ev.preventDefault();
      document.documentElement.classList.remove('sw-choose');
      choice.hidden = true;
      var h = document.getElementById('s-ty-h'); if (h) h.focus();
    });
  }
  document.querySelectorAll('.sw-stepnav').forEach(function (n) { n.classList.remove('d-none'); });

  // „Inne”: pole tekstowe widoczne i aktywne tylko po wybraniu
  function otherOn(f) {
    var w = form.querySelector('[data-f="' + f + '"]');
    if (w.dataset.type === 'select') return w.querySelector('select').value === OTHER;
    var o = w.querySelector('input[value="' + OTHER + '"]'); return !!(o && o.checked);
  }
  function syncOther() {
    form.querySelectorAll('[data-other-box]').forEach(function (b) {
      var on = otherOn(b.dataset.otherBox); b.hidden = !on; b.querySelector('input').disabled = !on;
    });
  }
  form.addEventListener('change', function (ev) {
    syncOther();
    var t = ev.target;
    if (t.value === OTHER && (t.checked || t.tagName === 'SELECT')) { var i = form.querySelector('[data-other-for="' + t.name.replace('[]', '') + '"]'); if (i) i.focus(); }
  });
  syncOther();

  // walidacja pola (wrapper [data-f])
  function value(w) {
    var t = w.dataset.type, other = w.querySelector('[data-other-for]'), ov = other && !other.disabled ? other.value.trim() : '';
    if (t === 'select') { var s = w.querySelector('select'); return s.value === OTHER ? ov : s.options[s.selectedIndex].text; }
    if (t === 'radio' || t === 'checks') {
      var out = [];
      w.querySelectorAll('input.form-check-input:checked').forEach(function (i) {
        if (i.value === OTHER) { if (ov) out.push(ov); } else out.push(w.querySelector('label[for="' + i.id + '"]').textContent);
      });
      return out.join(t === 'checks' ? '; ' : '');
    }
    return w.querySelector('input').value.trim();
  }
  function check(w) {
    var v = value(w), msg = '', inp = w.querySelector('input.form-control,select');
    if (w.hasAttribute('data-req') || (inp && inp.hasAttribute('data-req'))) { if (v === '') msg = w.dataset.type && w.dataset.type !== 'text' ? 'Wybierz odpowiedź albo wpisz własną.' : 'To pole jest wymagane.'; }
    if (!msg && v !== '' && inp && inp.dataset.check === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) msg = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
    if (!msg && v !== '' && inp && inp.dataset.check === 'phone' && v.replace(/\D/g, '').length < 9) msg = 'Numer telefonu ma co najmniej 9 cyfr.';
    if (!msg && w.dataset.f === 'imie_nazwisko' && v !== '' && !/\S+\s+\S+/.test(v)) msg = 'Wpisz imię i nazwisko (dwa wyrazy).';
    var e = document.getElementById('e-' + w.dataset.f);
    if (inp && !w.dataset.type || w.dataset.type === 'select') { inp.classList.toggle('is-invalid', msg !== ''); inp.setAttribute('aria-invalid', msg ? 'true' : 'false'); }
    if (e) e.textContent = msg;
    return msg === '';
  }
  function focusField(w) { var el = w.querySelector('[data-other-for]:not(:disabled)') || w.querySelector('input,select'); if (el) el.focus(); }
  function validStep(sec) {
    var bad = null;
    sec.querySelectorAll('[data-f]').forEach(function (w) { if (!check(w) && !bad) bad = w; });
    if (bad) focusField(bad);
    return !bad;
  }
  function idx(id) { return steps.findIndex(function (s) { return s.id === id; }); }
  function show(id, focus) {
    steps.forEach(function (s) { s.classList.toggle('sw-on', s.id === id); });
    var cur = idx(id);
    nav.querySelectorAll('[data-step]').forEach(function (a, i) {
      a.classList.toggle('active', a.dataset.step === id); a.classList.toggle('sw-done', i < cur);
      if (a.dataset.step === id) a.setAttribute('aria-current', 'step'); else a.removeAttribute('aria-current');
    });
    if (id === 's-pdf') summary();
    if (id === 's-wyslij') prefill();
    if (focus !== false) { var h = document.getElementById(id + '-h'); if (h) h.focus(); }
  }
  function label(w) { var l = w.querySelector('label.form-label,legend'); return l ? l.firstChild.textContent.trim() : w.dataset.f; }
  function summary() {   // pogrupowane wg kroków, z przyciskiem „Zmień”
    var box = document.getElementById('swSummary'); box.innerHTML = '';
    steps.slice(0, 3).forEach(function (sec) {
      var card = document.createElement('div'); card.className = 'border rounded p-3 mb-2 bg-body';
      var top = document.createElement('div'); top.className = 'd-flex justify-content-between align-items-center mb-2';
      var h = document.createElement('h3'); h.className = 'h6 mb-0'; h.textContent = nav.querySelector('[data-step="' + sec.id + '"]').textContent.replace(/^\d+\.\s*/, '');
      var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-sm btn-outline-primary'; btn.dataset.go = sec.id;
      btn.innerHTML = '<i class="bi bi-pencil" aria-hidden="true"></i> Zmień<span class="visually-hidden"> — ' + h.textContent + '</span>';
      top.appendChild(h); top.appendChild(btn); card.appendChild(top);
      var dl = document.createElement('dl'); dl.className = 'row mb-0 small';
      sec.querySelectorAll('[data-f]').forEach(function (w) {
        var v = value(w); if (!v) return;
        var dt = document.createElement('dt'); dt.className = 'col-sm-5 fw-normal text-body-secondary'; dt.textContent = label(w);
        var dd = document.createElement('dd'); dd.className = 'col-sm-7 mb-1'; dd.textContent = v;
        dl.appendChild(dt); dl.appendChild(dd);
      });
      card.appendChild(dl); box.appendChild(card);
    });
  }
  function dataText() {   // dane z kreatora jako tekst do e-maila dla Fundacji (dane do e-ISBN)
    var out = [];
    steps.slice(0, 3).forEach(function (sec) {
      out.push('— ' + nav.querySelector('[data-step="' + sec.id + '"]').textContent.replace(/^\d+\.\s*/, '').toUpperCase());
      sec.querySelectorAll('[data-f]').forEach(function (w) { var v = value(w); if (v) out.push(label(w) + ' ' + v); });
    });
    return document.getElementById('f-tytul').value.trim() ? out.join('\n') : '';
  }
  function prefill() {   // dane z kreatora do formularza wysyłki (puste pola)
    [['s-imie', 'f-imie_nazwisko'], ['s-email', 'f-email'], ['s-tytul', 'f-tytul']].forEach(function (p) {
      var a = document.getElementById(p[0]), b = document.getElementById(p[1]);
      if (a && b && !a.value) a.value = b.value;
    });
    document.getElementById('s-dane').value = dataText();
  }
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-go]'); if (!b) return;
    if (b.tagName === 'A') ev.preventDefault();
    if (choice) { document.documentElement.classList.remove('sw-choose'); choice.hidden = true; }
    if (b.hasAttribute('data-next') && !validStep(b.closest('.sw-step'))) return;
    show(b.dataset.go);
  });
  nav.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-step]'); if (!a) return;
    ev.preventDefault();
    var target = idx(a.dataset.step), cur = steps.findIndex(function (s) { return s.classList.contains('sw-on'); });
    for (var i = cur; i < target && i < 3; i++) { if (!validStep(steps[i])) { show(steps[i].id, false); return; } }
    show(a.dataset.step);
  });
  form.addEventListener('keydown', function (ev) {   // Enter w polu = „Dalej”, nie pobieranie PDF z pierwszego kroku
    if (ev.key !== 'Enter' || ev.target.tagName === 'TEXTAREA' || ev.target.type === 'submit' || ev.target.tagName === 'BUTTON') return;
    var sec = ev.target.closest('.sw-step'); if (!sec || sec.id === 's-pdf') return;
    ev.preventDefault();
    var nx = sec.querySelector('[data-next]'); if (nx) nx.click();
  });
  form.addEventListener('input', function (ev) { var w = ev.target.closest('[data-f]'); if (w && w.querySelector('.is-invalid,[aria-invalid="true"]')) check(w); });
  form.addEventListener('submit', function (ev) {
    for (var i = 0; i < 3; i++) { if (!validStep(steps[i])) { ev.preventDefault(); show(steps[i].id, false); return; } }
    setTimeout(function () {   // PDF się pobiera, strona zostaje — przechodzimy do wysyłki z podpowiedzią
      show('s-wyslij');
      var info = document.getElementById('swAfterPdf'); if (info) info.hidden = false;
    }, 1200);
  });
  show(location.hash === '#s-wyslij' ? 's-wyslij' : <?= json_encode('s-' . $start) ?>, false);
  var first = document.getElementById('swErrors') || document.getElementById('sendErr') || (document.getElementById('sentDlg') ? null : document.getElementById('sentOk'));
  if (first) {
    first.focus();
    first.addEventListener('click', function (ev) {   // link z listy błędów: pokaż krok z tym polem
      var a = ev.target.closest('a[href^="#f-"]'); if (!a) return;
      var el = document.querySelector(a.getAttribute('href')); if (!el) return;
      ev.preventDefault(); show(el.closest('.sw-step').id, false); el.focus();
    });
  }
})();
</script>
<?php
$nums = $sent ? array_filter(['nr' => (string)($sentInfo['nr'] ?? ''), 'reg' => (string)($sentInfo['reg'] ?? ''), 'kro' => (string)($sentInfo['kro'] ?? '')], 'strlen') : [];
if ($nums): $j = $sentInfo['jrwa'] ?? null;
  $copy = implode("\n", array_filter(['Numer sprawy w EZD: ' . ($nums['nr'] ?? ''), 'Numer w Rejestrze wniosków: ' . ($nums['reg'] ?? ''), 'Numer KRO: ' . ($nums['kro'] ?? '')], fn($x) => !str_ends_with($x, ': ')));
?>
<dialog id="sentDlg" class="border-0 rounded-3 shadow p-0" aria-labelledby="sentDlg-h" aria-describedby="sentDlg-d" style="max-width:560px;width:calc(100% - 2rem)">
  <div class="p-4">
    <h2 class="h4 mb-1" id="sentDlg-h"><i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i> Zgłoszenie przyjęte</h2>
    <p class="small text-body-secondary mb-3" id="sentDlg-d">Twoje zgłoszenie dostało trzy numery. Zapisz je, przydadzą się w kontakcie z Fundacją.</p>
    <ol class="list-unstyled mb-3">
      <?php foreach ([['nr', '1', 'Numer sprawy w EZD', $j ? 'Klasa JRWA ' . $j['symbol'] . ' — ' . $j['title'] . ' (kat. ' . $j['kat'] . ')' : ''],
                      ['reg', '2', 'Numer w Rejestrze wniosków', 'Rejestr wniosków o wsparcie działalności wydawniczej' . ($j && $j['teczka'] !== '' ? '' : '')],
                      ['kro', '3', 'Numer KRO', '']] as [$k, $no, $label, $sub]): if (!isset($nums[$k])) continue; ?>
        <li class="border rounded p-3 mb-2 d-flex gap-3 align-items-start">
          <span class="badge rounded-pill bg-primary fs-6" aria-hidden="true"><?= $no ?></span>
          <span class="flex-grow-1"><span class="d-block small text-body-secondary"><?= h($label) ?></span>
            <b class="d-block fs-4 font-monospace text-break"><?= h($nums[$k]) ?></b>
            <?php if ($sub !== ''): ?><span class="d-block small text-body-secondary"><?= h($sub) ?></span><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
    <dl class="row small mb-3">
      <?php if (($sentInfo['rpw'] ?? '') !== '' && ($sentInfo['rpw'] ?? '') !== ($nums['nr'] ?? '')): ?><dt class="col-sm-4 fw-normal text-body-secondary">Przesyłka</dt><dd class="col-sm-8"><?= h($sentInfo['rpw']) ?></dd><?php endif; ?>
      <?php if (($sentInfo['email'] ?? '') !== ''): ?><dt class="col-sm-4 fw-normal text-body-secondary">Potwierdzenie</dt><dd class="col-sm-8">wysłaliśmy na <?= h($sentInfo['email']) ?></dd><?php endif; ?>
    </dl>
    <p class="small mb-3">Potwierdzenie złożenia (UPZ) wysłaliśmy na Twój e-mail. Status wniosku i wiadomości od Fundacji zobaczysz pod prywatnym linkiem z e-maila. Pamiętaj o wysłaniu oryginałów pocztą na adres Fundacji.</p>
    <div class="d-flex flex-wrap gap-2 justify-content-end">
      <?php if (!empty($sentInfo['upz'])): ?><a class="btn btn-outline-primary" href="<?= h($sentInfo['upz']) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> Pobierz UPZ</a><?php endif; ?>
      <?php if (!empty($sentInfo['link'])): ?><a class="btn btn-outline-primary" href="<?= h($sentInfo['link']) ?>"><i class="bi bi-eye" aria-hidden="true"></i> Śledź wniosek</a><?php endif; ?>
      <button type="button" class="btn btn-outline-secondary" id="sentDlgCopy"><i class="bi bi-clipboard" aria-hidden="true"></i> Kopiuj numery</button>
      <button type="button" class="btn btn-primary" id="sentDlgClose" autofocus>OK</button>
    </div>
  </div>
</dialog>
<script>
(function () {
  var d = document.getElementById('sentDlg'); if (!d || !d.showModal) return;
  d.showModal();
  document.getElementById('sentDlgClose').addEventListener('click', function () { d.close(); });
  d.addEventListener('close', function () { var ok = document.getElementById('sentOk'); if (ok) ok.focus(); });
  document.getElementById('sentDlgCopy').addEventListener('click', function () {
    var b = this; try { navigator.clipboard.writeText(<?= json_encode($copy) ?>).then(function () { b.textContent = 'Skopiowano'; }); } catch (e) {}
  });
})();
</script>
<?php endif; ?>
</body></html>
