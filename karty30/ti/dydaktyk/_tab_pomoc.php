<?php /* ═══════════════════════ TAB: GDZIE CO JEST — przewodnik po panelu ═══════════════════════ */ ?>
<?php
/**
 * Spis wszystkich funkcji panelu: co robi, gdzie jest, jeden klik.
 * Powstał, bo po ujednoliceniu układu trudno było znaleźć rzeczy znane
 * z poprzedniego panelu — dlatego przy pozycjach, które zmieniły miejsce
 * albo nazwę, jest osobna wzmianka „dawniej”.
 *
 * Zmienne z index.php: $cur_course, $course, $me.
 */
$_c = (int)$cur_course;
$_ct = fn(string $tab) => $_c ? 'index.php?course=' . $_c . '&tab=' . $tab : 'index.php?tab=' . $tab;
$_g  = fn(string $tab) => 'index.php?tab=' . $tab;
require_once dirname(__DIR__, 3) . '/modules/it_portal/lib/itPortalLink.php';

// [nazwa, adres, co robi, uwaga] — grupy i kolejność jak w menu po lewej (modules/ti_dyd_menu/logic/dydMenu.php)
$_guide = [
    'Na co dzień' => [
        ['Start',               'start.php',      'Dzisiejsze zajęcia, skróty do najczęstszych rzeczy, najbliższe terminy i Twoje grupy.', ''],
        ['Moje zajęcia i plan', 'zajecia.php',    'Twoje zajęcia we wszystkich grupach i plan tygodnia.', ''],
        ['Lista obecności',     'obecnosc.php',   'Obecność na wybranej lekcji.', ''],
        ['Oceny i zadania',     'oceny.php',      'Oceny bieżące i zadania domowe grupy.', ''],
        ['Materiały',           'materialy.php',  'Pliki i linki dla grupy.', ''],
        ['Komunikaty do grupy', 'komunikaty.php', 'Ogłoszenia, które wysyłasz swojej grupie.', ''],
        ['Wiadomości',          $_g('wiadomosci'), 'Rozmowy z kursantami, opiekunami i administracją.', ''],
    ],
    'Mój panel' => [
        ['Pulpit',              $_g('pulpit'),     'Co czeka na dziś: zajęcia, obecności do uzupełnienia, protokoły bez zatwierdzenia, nieprzeczytane wiadomości.', ''],
        ['Komunikaty placówki', $_g('komunikaty'), 'Ogłoszenia placówki. Nieprzeczytany komunikat pokazuje się na całą stronę przy wejściu do panelu.', 'Dawniej w grupie „Komunikacja”.'],
        ['Moje protokoły',      'protokoly_moje.php' . ($_c ? '?course=' . $_c : ''), 'Zatwierdzanie i podpis protokołów miesięcznych: sprawdzasz listę godzin, podpisujesz certyfikatem albo kluczem bezpieczeństwa. Powstają: protokół zajęć, lista godzin, lista godzin do umowy zlecenie (e-ewidencja — po Twojej zgodzie na przepisanie godzin), lista obecności do umowy i dziennik zajęć za miesiąc. Bez umowy w systemie dokumenty do umowy też się generują — z „----” w polach umowy. Po podpisaniu widać numer sprawy w EZD.', 'Tabelę ocen końcowych grupy prowadzi kierownik.'],
        ['Protokoły zajęć',     'protokoly_zajec.php', 'Protokoły ze spotkań kursu: tworzenie, punkty i zatwierdzenie.', ''],
        ['Moje wpisy',          'kontrolaWpisow.php',  'Twoje lekcje ze statusem kontroli wpisów i uwagami audytora.', ''],
        ['Frekwencja grup',     $_g('frekwencja_grup'), 'Zestawienie frekwencji we wszystkich Twoich grupach.', ''],
        ['Hospitacje',          'hospitacje.php',      'Twoje hospitacje i wizytacje: arkusz do wglądu i potwierdzenie zapoznania się z komentarzem.', ''],
        ['Nowi z naboru',       'nabor.php?_route=/prowadzacy', 'Osoby z naboru przypisane do Twoich grup.', ''],
        ['Wydruki',             $_g('wydruki'),        'Twój plan zajęć (PDF, DOCX, siatka, kalendarz .ics) i wydruki grupy: plan dla ucznia, lista obecności, raport miesięczny.', ''],
        ...(dyd_plan_cykliczny_enabled() ? [['Plan cykliczny', $_g('cykliczne'), 'Zajęcia stałe: reguły powtarzania i generowanie terminów.', '']] : []),
    ],
    'Moje sprawy' => [
        ['Moja dostępność',     $_g('dostepnosc'),    'Twoje okna godzinowe w tygodniu — zajęcia można ustawiać tylko w nich.', ''],
        ['Moje godziny',        'godziny.php',        'Twoje godziny zajęć w miesiącach.', ''],
        ['Moje zgłoszenia',     'mojeZgloszenia.php', 'Zgłoszenia niedostępności i zmiany terminu zajęć.', ''],
        ['Moje noclegi',        'noclegi.php',        'Noclegi przy szkoleniach stacjonarnych: noc przed pierwszą lekcją i po ostatniej.', ''],
        ['Zgłoszenia noclegów', 'mojeNoclegi.php',    'Zgłaszasz nocleg, widzisz status, pokój i instrukcję zameldowania.', 'Dostępne, gdy umowa przewiduje noclegi.'],
        ['Umowa',               'index.php?tab=formalnosci#umowa', 'Twoje umowy i dokumenty związane z prowadzeniem zajęć, a także umowa zlecenie z e-ewidencją godzin.', 'Część zakładki „Formalności”.'],
        ['Mój certyfikat',      'moj_certyfikat.php', 'Certyfikat, którym podpisujesz protokoły.', ''],
    ],
    'Kurs — praca z grupą' => [
        ['Zajęcia',       $_ct('lekcje'),      'Terminy zajęć: dodawanie, edycja, obecność, odwołanie i zmiana terminu. Klik w datę (albo „Wejdź”) otwiera kartę lekcji z listą obecności.', ''],
        ['Uczestnicy',    $_ct('uczestnicy'),  'Kartoteka grupy: kontakt, frekwencja liczona z zajęć odbytych, liczba ocen i średnia.', ''],
        ['Plan zajęć',    $_ct('plan'),        'Siatka tygodnia i wykaz terminów w miesiącu — zestawienie do wglądu, bez edycji.', ''],
        ['Oceny',         $_ct('oceny'),       'E-dziennik: oceny bieżące z kategoriami i wagami, średnia ważona.', 'Ocenę końcową wystawia kierownik w protokole ocen grupy.'],
        ['Zadania',       $_ct('zadania'),     'Zadania domowe: wystawianie, sprawdzanie oddanych prac i ocenianie.', ''],
        ['Materiały',     $_ct('materialy'),   'Materiały dla kursantów (eLearning): pliki i linki.', ''],
        ['Nieobecności',  $_ct('nieobecnosci'),'Usprawiedliwienia i prośby kursantów o odwołanie udziału do rozpatrzenia.', ''],
        ['Sylabus',       $_ct('program'),     'Tematy realizowane w tym kursie i ich powiązanie z zajęciami.', 'Wzorzec przedmiotu prowadzi administracja.'],
        ['Testy',         $_ct('testy'),       'Testy i quizy: budowanie, udostępnianie, wyniki.', ''],
        ['Formalności',   $_g('formalnosci'),  'Twoje umowy i dokumenty związane z prowadzeniem zajęć.', ''],
    ],
    'Zasoby' => [
        ['Mój dysk',              $_g('dysk'), 'Twoje pliki w chmurze organizacji.', ''],
        ['Zajętość Zoom',         $_g('zoom'), 'Kalendarz zajętości konta Zoom i wyjaśnienie, dlaczego termin bywa zablokowany.', ''],
        ['Biblioteka materiałów', '../ext/index.php?as=dyd', 'Wspólne materiały do wykorzystania na zajęciach.', ''],
        ['Sale / lokalizacje',    'sale.php',  'Wykaz sal i lokalizacji; możesz dodać i poprawić salę.', ''],
    ],
    'Pomoc i ustawienia' => [
        ['Gdzie co jest', $_g('pomoc'), 'Ta strona: spis funkcji panelu z opisem i wejściem.', ''],
        ['Usługi IT', itPortalPublicUrl(), 'Instrukcje, awarie i kontakt do IT — otwiera się na osobnej stronie.', ''],
    ],
];

if (dyd_is_staff()) {
    $_guide['Kierownik — najważniejsze'] = [
        ['Przegląd grup',           $_g('grupy'),        'Wszystkie grupy w placówce z podstawowymi liczbami.', ''],
        ['Rozliczenia grupy',       $_ct('rozliczenia'),          'Rozliczenia kursantów wybranej grupy.', ''],
        ['Rozliczenia kursantów',   'billing.php',      'Rozliczenia wszystkich kursantów, niezależnie od grupy.', ''],
        ['Protokoły ocen grupy',    $_ct('protokol'),    'Oceny końcowe całej grupy w jednej tabeli, zatwierdzenie i wydruk z ewidencją godzin oraz naliczeniem wypłaty.', 'Dawniej widoczne też dla prowadzących.'],
        ['Zaległe protokoły',       'protokoly.php',     'Protokoły za zakończone okresy, których prowadzący nie zdążył zatwierdzić — do zatwierdzenia pojedynczo albo wszystkie naraz.', ''],
        ['Program poleceń',        'polecenia.php',     'Ustawienia rabatu za polecenie (X%/Y%/Z okresów) i lista wszystkich poleceń.', ''],
        ['Zarządzanie kursami',     $_g('kursy'),        'Zakładanie i edycja kursów oraz przypisywanie prowadzących.', ''],
        ['Wypłaty prowadzących',    $_g('wypłaty'),      'Naliczenia wypłat za zajęcia — te same liczby, które trafiają na protokół.', ''],
        ['Praca własna',            $_g('praca_wlasna'), 'Zajęcia typu „praca własna prowadzącego” i ich rozliczenie.', ''],
        ['SMS i mailing',           $_g('komunikacja'),  'Masowa wysyłka e-mail i SMS do grup i prowadzących.', ''],
        ['Pełny panel TI',          '../index.php',               'Moduł administracyjny Zajęć TI: sylabusy, okresy nauczania, dziennik ocen, raporty.', 'Tam zamyka się okres nauczania — wymaga zatwierdzonych protokołów.'],
    ];
}
?>

<div class="d-flex align-items-center mb-3 gap-2 flex-wrap">
  <h1 class="h5 fw-bold mb-0"><i class="bi bi-compass me-2" aria-hidden="true"></i>Gdzie co jest</h1>
  <span class="badge bg-secondary"><?= array_sum(array_map('count', $_guide)) ?> funkcji</span>
</div>

<div class="card">
  <div class="card-body py-2">
    <p class="small mb-1">
      Menu jest <strong>po lewej</strong> (na telefonie pod przyciskiem „Menu panelu”). Na górze są rzeczy na co dzień,
      niżej rozwijane grupy: Mój panel, Moje sprawy, Kurs, Zasoby, Pomoc i ustawienia<?= dyd_is_staff() ? ' oraz Kierownik z podgrupami' : '' ?>.
      Otwarta jest jedna grupa naraz.
    </p>
    <p class="small mb-0">
      Pozycje grupy <strong>Kurs</strong> dotyczą grupy wybranej w pasku u góry
      <?= !empty($course['name']) ? '(teraz: <strong>' . h($course['name']) . '</strong>)' : '(żadna nie jest wybrana)' ?>.
      Liczby przy pozycjach to liczniki — np. nieprzeczytane wiadomości albo nieobecności do rozpatrzenia.
    </p>
  </div>
</div>

<?php foreach ($_guide as $_sec => $_items): ?>
<div class="card">
  <div class="card-header"><?= h($_sec) ?></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0">
      <caption class="visually-hidden">Funkcje w sekcji <?= h($_sec) ?> z opisem i odnośnikiem</caption>
      <thead><tr>
        <th scope="col" style="width:14rem">Funkcja</th>
        <th scope="col">Co robi</th>
        <th scope="col" style="width:6rem" class="text-end">Wejście</th>
      </tr></thead>
      <tbody>
        <?php foreach ($_items as [$_name, $_href, $_what, $_note]): ?>
        <tr>
          <th scope="row" class="fw-semibold small"><?= h($_name) ?></th>
          <td class="small">
            <?= h($_what) ?>
            <?php if ($_note !== ''): ?>
            <div class="text-body-secondary"><i class="bi bi-arrow-return-right me-1" aria-hidden="true"></i><?= h($_note) ?></div>
            <?php endif; ?>
          </td>
          <td class="text-end">
            <a href="<?= h($_href) ?>" class="btn btn-sm btn-outline-primary" aria-label="Otwórz: <?= h($_name) ?>">Otwórz</a>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endforeach; ?>

<?php if (dyd_is_staff() && function_exists('dydMenuSections')):
  $_kier = array_values(array_filter(dydMenuSections(), fn($_s) => !empty($_s['staff']))); ?>
<div class="card">
  <div class="card-header">Kierownik — całe menu</div>
  <div class="card-body">
    <div class="row g-3">
      <?php foreach ($_kier as $_s): ?>
      <div class="col-sm-6 col-lg-4">
        <h2 class="h6 fw-bold mb-1"><?= h($_s['label']) ?></h2>
        <ul class="list-unstyled small mb-0">
          <?php foreach ($_s['items'] as $_i): if ($_i['js'] !== '' || $_i['href'] === '#') continue; ?>
          <li><a href="<?= h($_i['href']) ?>"<?= $_i['blank'] ? ' target="_blank" rel="noopener"' : '' ?>><?= h($_i['label']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">Czego tu nie ma</div>
  <div class="card-body">
    <ul class="small mb-0">
      <li><strong>Wybór wyglądu panelu</strong> — panel ma jeden układ; przełącznik widoku został wycofany.</li>
      <li><strong>Grupa „Komunikacja”</strong> — „Wiadomości” są na górze menu, a ogłoszenia placówki w „Moim panelu”.</li>
      <li><strong>Sylabusy przedmiotów i okresy nauczania</strong> — prowadzi je administracja w module Zajęć TI. W panelu widzisz tematy tego kursu (zakładka Sylabus) i protokoły za okresy.</li>
      <li><strong>Zakładanie kont kursantom</strong> — po stronie administracji.</li>
    </ul>
    <p class="small text-body-secondary mb-0 mt-2">
      Czegoś brakuje albo coś działa niezrozumiale? Napisz przez
      <a href="index.php?tab=wiadomosci">Wiadomości</a> — trafi do administracji.
    </p>
  </div>
</div>
