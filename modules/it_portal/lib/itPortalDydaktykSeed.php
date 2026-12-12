<?php
/**
 * modules/it_portal/lib/itPortalDydaktykSeed.php — usługa „Panel dydaktyka” w Portalu Usług IT (/uslugi-it/uslugi/panel-dydaktyka).
 * Polecenie 2026-12-12 „dodaj artykuł o zamykaniu roku w /uslugi-it”. Tekst prostym językiem (skill humanizer).
 * Źródła faktów: modules/tiCloseYear/logic/closeYear.php (TiCloseYear::run/runMany/sendThanks), karty30/ti/dydaktyk/_tab_kursy.php
 * (op close_year, okno #closeYearModal), _tab_grupy.php (akcja zbiorcza close_year), includes/karty30.php (ti_course_close, ti_course_reopen).
 * Używa migracja '2026-12_it_portal_dydaktyk_zamkniecie_roku'.
 */

function itPortalDydaktykApply(string $app): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $rep = ['category' => '', 'created' => [], 'updated' => []];
    $intro = itPortalSanitizeHtml('<p>Panel dydaktyka to miejsce pracy prowadzących i kierowników zajęć TI: lekcje, obecności, oceny, protokoły i grupy. '
        . 'Otwierasz go z <a href="' . $app . '/karty30/ti/dydaktyk/index.php">tego adresu</a> albo z kafla „Panel dydaktyka” w SZO.</p>');
    $aud = array_column(itPortalAudiences(), 'id', 'name');
    $audIds = array_values(array_filter(array_map(fn($n) => (int)($aud[$n] ?? 0), ['Pracownik', 'IT'])));

    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'panel-dydaktyka'");
    if ($cat) {
        $catId = (int)$cat['id'];
        $rep['category'] = 'wstęp nadpisany';
        db_exec("UPDATE itp_categories SET intro_html = ?, intro_blocks = '', intro_plain = ?, audiences = ?, is_active = 1, updated_at = datetime('now') WHERE id = ?",
                [$intro, itPortalPlain($intro), json_encode($audIds), $catId]);
    } else {
        $rep['category'] = 'usługa utworzona';
        $catId = itPortalCategorySave(['name' => 'Panel dydaktyka', 'slug' => 'panel-dydaktyka', 'icon' => 'graduation', 'sort_order' => 64, 'is_active' => 1,
            'audiences' => $audIds, 'intro_html' => $intro]);
    }

    $i = 0;
    foreach (itPortalDydaktykArticles($app) as $slug => [$title, $keywords, $blocks, $pinned]) {
        $old = db_one("SELECT id FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $rep[$old ? 'updated' : 'created'][] = "panel-dydaktyka/{$slug}: {$title}";
        itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => $pinned ? 1 : 0,
            'sort_order' => (++$i) * 10], $old ? (int)$old['id'] : 0);
    }
    return $rep;
}

/** @return array<string, array{0:string,1:string,2:array,3:bool}> */
function itPortalDydaktykArticles(string $app): array {
    $dyd   = $app . '/karty30/ti/dydaktyk/index.php';
    $step  = static fn(string $t, string $h): array => ['title' => $t, 'html' => $h, 'images' => []];

    return [
        'zamkniecie-roku' => ['Zamknięcie roku w grupie',
            'zamknij rok, zamknięcie roku, koniec roku, rok szkolny, rok kalendarzowy, archiwizacja grupy, zamknij grupę, protokoły, zatwierdzenie protokołów, zestawienie godzin, godziny, kwartały, półrocza, statusy lekcji, podziękowania, uczestnicy, rodzice, prowadzący, kierownik, przegląd grup, zarządzanie kursami, przywróć z archiwum', [
            ['type' => 'text', 'html' => '<p>Na koniec roku zamykasz grupę jednym przyciskiem „Zamknij rok”. System wtedy:</p><ul>'
                . '<li>zatwierdza otwarte protokoły grupy z tego roku,</li>'
                . '<li>wysyła Tobie i prowadzącemu zestawienie godzin z plikiem Excel,</li>'
                . '<li>wysyła uczestnikom i rodzicom niepełnoletnich podziękowanie z podsumowaniem roku,</li>'
                . '<li>zamyka i archiwizuje grupę.</li></ul>'
                . '<p>Przycisk widzi kierownik. Prowadzący go nie ma.</p>'],
            ['type' => 'callout', 'kind' => 'important', 'html' => '<p>Zamknięta grupa jest zablokowana. Nie zmienisz w niej lekcji, obecności, ocen, protokołów ani listy uczestników. Wyjątkiem jest obecność przy zaplanowanej pracy asynchronicznej. '
                . 'Grupę da się zamknąć także wtedy, gdy ma zaplanowane przyszłe lekcje. System ich nie odwołuje, ale nie da się już ich zmienić.</p>'
                . '<p>Maile wychodzą od razu po zatwierdzeniu, więc tego kroku nie cofniesz.</p>'],
            ['type' => 'wizard', 'title' => 'Jedna grupa', 'intro' => '', 'steps' => [
                $step('Otwórz Zarządzanie kursami', '<p>W <a href="' . $dyd . '?tab=kursy">panelu dydaktyka</a> wybierz w menu Kierownik pozycję „Zarządzanie kursami”.</p>'),
                $step('Kliknij „Zamknij rok” przy grupie', '<p>Przycisk z ikoną kalendarza jest przy każdej aktywnej grupie, obok „Archiwizuj” i „Zamknij”.</p>'),
                $step('Wybierz rok', '<p>Rok szkolny trwa od września do sierpnia, kalendarzowy od stycznia do grudnia. W polu „Rok” wybierasz rok, w którym się zaczyna. Domyślnie ustawiony jest bieżący rok szkolny.</p>'),
                $step('Zdecyduj o podziękowaniach', '<p>Pole „Wyślij uczestnikom i rodzicom…” jest zaznaczone. Odznacz je, jeśli uczestnicy i rodzice nie mają dostać maili.</p>'),
                $step('Zatwierdź', '<p>Kliknij „Zamknij rok”. Komunikat na górze strony poda, ile protokołów zatwierdzono, do kogo poszło zestawienie i ile podziękowań wysłano.</p>'),
            ]],
            ['type' => 'wizard', 'title' => 'Wiele grup naraz', 'intro' => '', 'steps' => [
                $step('Otwórz Przegląd grup', '<p>W <a href="' . $dyd . '?tab=grupy">panelu dydaktyka</a> wybierz w menu Kierownik pozycję „Przegląd grup”.</p>'),
                $step('Zaznacz grupy', '<p>Zaznacz pole wyboru przy nazwie każdej grupy albo „zaznacz wszystkie”.</p>'),
                $step('Wybierz akcję „Zamknij rok”', '<p>W polu „Akcja dla zaznaczonych” wybierz „Zamknij rok”. Pojawią się pola rodzaju roku, roku i maili do uczestników, takie same jak przy jednej grupie.</p>'),
                $step('Kliknij „Wykonaj”', '<p>Potwierdź w okienku. Grupy już zamknięte system pominie i wymieni w komunikacie.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Kto dostaje maile</h2>'
                . '<p>Ty dostajesz zestawienie godzin z plikiem Excel. Gdy zamykasz kilka grup naraz, przychodzi jeden mail z podsumowaniem wszystkich grup i plikami każdej z nich.</p>'
                . '<p>Prowadzący grupy dostaje podziękowanie z liczbami z roku i pełne zestawienie godzin swojej grupy.</p>'
                . '<p>Uczestnicy zapisani do grupy dostają podziękowanie z liczbą godzin zajęć, spotkań, które się odbyły, odwołanych zajęć i ze średnią obecnością w grupie. '
                . 'Rodzic niepełnoletniego uczestnika dostaje to samo na adres opiekuna z konta kursanta, tylko zamiast średniej grupy widzi obecność dziecka.</p>'
                . '<p>Grupa, która w tym roku nie miała żadnej odbytej lekcji, nie wysyła podziękowań.</p>'],
            ['type' => 'text', 'html' => '<h2>Zaplanowana praca asynchroniczna</h2>'
                . '<p>Gdy grupa ma jeszcze zaplanowaną pracę własną prowadzącego (zajęcia asynchroniczne), system przygotowuje listę tych zajęć z datami, godzinami i tematami. '
                . 'Prowadzący, który ma je wykonać, dostaje ją mailem w pliku Excel i PDF.</p>'
                . '<p>Uczestnicy dostają wtedy dodatkowy mail, że spotkania na żywo się skończyły, a do końca roku przyjdą jeszcze zadania do pracy we własnym czasie. '
                . 'Rodzice niepełnoletnich dostają swoją wersję, z informacją, że te zadania zostaną rozliczone zgodnie z wcześniejszymi ustaleniami. '
                . 'Te maile wychodzą razem z podziękowaniami, więc odznaczenie pola maili do uczestników wyłącza też je. Lista dla prowadzącego wychodzi zawsze.</p>'
                . '<p>Zamknięta grupa nie blokuje tych zajęć. Gdy termin minie, prowadzący wpisuje przy nich obecność jak zwykle i lekcja zapisuje się jako odbyta, więc liczy się do frekwencji i wypłaty. Pozostałe zmiany w grupie zostają zablokowane.</p>'
                . '<p>W grupie bez zaplanowanej pracy asynchronicznej nic z tego się nie dzieje.</p>'],
            ['type' => 'text', 'html' => '<h2>Co jest w zestawieniu godzin</h2>'
                . '<p>Zestawienie pokazuje godziny zegarowe lekcji w podziale na miesiące, kwartały, półrocza i cały rok. Każdy status lekcji ma swoją kolumnę: odbyła się, zajęcia indywidualne, odwołana i pozostałe, które wystąpiły w grupie. '
                . 'Osobna kolumna „Razem odbyte” sumuje lekcje liczone do rozliczeń.</p>'
                . '<p>Kwartały i półrocza liczą się od początku wybranego roku. W roku szkolnym pierwszy kwartał to wrzesień, październik i listopad, a pierwsze półrocze trwa od września do lutego. '
                . 'Plik Excel ma osobny arkusz na miesiące, kwartały, półrocza i cały rok.</p>'],
            ['type' => 'text', 'html' => '<h2>Protokoły</h2>'
                . '<p>System zatwierdza protokoły miesięczne za miesiące z odbytymi lekcjami oraz protokoły za okresy przypadające na ten rok. W protokole zapisuje się, że zatwierdziła je osoba zamykająca rok. '
                . 'Jeśli któregoś protokołu nie da się zatwierdzić, na przykład gdy okres protokołów jest już zamknięty, komunikat poda który i dlaczego. Pozostałe protokoły i zamknięcie grupy przechodzą normalnie.</p>'],
            ['type' => 'text', 'html' => '<h2>Jak odblokować grupę</h2>'
                . '<p>W „Zarządzaniu kursami”, w sekcji „Zarchiwizowane”, kliknij przy grupie „Przywróć z archiwum”. W „Przeglądzie grup” jest też akcja „Przywróć z archiwum” dla zaznaczonych. '
                . 'Grupa wraca do aktywnych i znowu można ją zmieniać. Zatwierdzone protokoły zostają zatwierdzone, a każdy z nich odblokowuje się osobno.</p>'],
        ], true],
        'praca-asynchroniczna' => ['Praca asynchroniczna',
            'praca asynchroniczna, asynchronicznie, praca własna, praca własna prowadzącego, przygotowanie materiałów, prace domowe, sprawdzanie zadań, konsultacje mailowe, nagrania, bez spotkania, rodzaj zajęć, nowa lekcja, formularz lekcji',
            [
            ['type' => 'text', 'html' => '<p>Pracę asynchroniczną dodajesz tak jak lekcję. To czas, w którym prowadzący pracuje dla grupy bez spotkania na żywo, na przykład przygotowuje materiały albo sprawdza zadania. '
                . 'Liczy się do godzin, wypłaty i frekwencji tak samo jak lekcja, a uczestnik widzi ją w planie i w kalendarzu jako pracę asynchroniczną.</p>'],
            ['type' => 'wizard', 'title' => 'Dodanie pracy asynchronicznej', 'intro' => '', 'steps' => [
                $step('Otwórz formularz', '<p>W <a href="' . htmlspecialchars($dyd, ENT_QUOTES) . '">panelu dydaktyka</a> wybierz grupę, przejdź do zakładki „Lekcje” i kliknij „Dodaj lekcję”.</p>'),
                $step('Wybierz rodzaj zajęć', '<p>Na górze formularza kliknij kafel „Praca asynchroniczna”. Pole sali i linku do spotkania znika.</p>'),
                $step('Opisz pracę', '<p>W polu „Co robisz” wybierz rodzaj pracy: przygotowanie materiałów dydaktycznych, przygotowanie prac domowych, sprawdzanie zadań uczestników, konsultacje mailowe lub tekstowe, nagrania instruktażowe albo inną pracę. '
                    . 'W „Zakresie pracy” wpisz krótko, co zrobisz. W polu „Dla kogo” zostaw „Cała grupa” albo wybierz jednego uczestnika.</p>'),
                $step('Ustal czas', '<p>Wybierz dzień i godziny. Godziny wyznaczają tylko czas do rozliczenia, więc system nie sprawdza Twojej dostępności ani kolizji z innymi zajęciami.</p>'),
                $step('Zapisz', '<p>Kliknij „Dodaj lekcję”. Praca od razu zapisuje się jako odbyta, a uczestnicy z listy obecności dostają obecność. Nie musisz jej wpisywać ręcznie.</p>'),
            ]],
            ['type' => 'callout', 'kind' => 'info', 'html' => '<p>Praca dla jednego uczestnika ma na liście obecności tylko tę osobę. Pozostali uczestnicy grupy nie dostają wtedy nieobecności.</p>'],
            ['type' => 'text', 'html' => '<h2>Rozliczenie</h2>'
                . '<p>Pracę asynchroniczną rozlicza się według stawki za zajęcia online, w wypłacie bez składek ZUS i podatku, tak jak dotychczasową pracę własną prowadzącego. Wlicza się do miesięcznych, tygodniowych i dziennych limitów godzin z planisty.</p>'
                . '<p>W raporcie „Moje godziny” w zestawieniu grup praca asynchroniczna ma osobną kolumnę obok zajęć stacjonarnych i online na żywo, a w „Formach zajęć” osobny wiersz.</p>'],
            ['type' => 'text', 'html' => '<h2>Pozostałe opcje formularza</h2>'
                . '<p>Rzadziej używane pola, czyli notatki, przedmiot, punkty planu nauczania, pewność terminu, rezerwacja, wersja robocza, zastępstwo i indywidualna stawka, są w części „Więcej opcji” na dole formularza.</p>'],
        ], false],
        'przenoszenie-uczestnikow' => ['Przenoszenie uczestników między grupami',
            'przeniesienie, przenieś, przepisz, przepisanie, zmiana grupy, nowa grupa, nowy rok, przenoszenie uczestników, przenoszenie kursantów, kopiowanie zajęć, limit miejsc',
            [
            ['type' => 'text', 'html' => '<p>Uczestników przenosisz na stronie „Przenoszenie uczestników” w menu kierownika, w sekcji „Grupy i kursy”. Jedną osobę przeniesiesz też z listy uczestników grupy przyciskiem „Przenieś” przy jej nazwisku.</p>'],
            ['type' => 'wizard', 'title' => 'Przeniesienie kilku osób', 'intro' => '', 'steps' => [
                $step('Wybierz grupę źródłową', '<p>Wybierz grupę, z której przenosisz, i kliknij „Pokaż uczestników”. Może to być także grupa już zamknięta.</p>'),
                $step('Zaznacz osoby', '<p>Zaznacz uczestników albo użyj „Zaznacz wszystkich aktywnych”.</p>'),
                $step('Wybierz grupę docelową i rodzaj', '<p>„Przepisz z zamknięciem w starej grupie” kończy udział w starej grupie w wybranym dniu, na przykład 31.12, i zapisuje do nowej od dnia startu, na przykład 01.01. „Przenieś całkowicie” służy do poprawki przed startem zajęć i działa tylko dla osób bez obecności, ocen i rozliczeń w starej grupie.</p>'),
                $step('Zajęcia', '<p>Zostaw zaznaczone „Skopiuj zajęcia starej grupy od daty startu”, jeśli nowa grupa ma mieć ten sam plan. Zajęcia trafią do niej jako zaplanowane.</p>'),
                $step('Sprawdź i przenieś', '<p>Kliknij „Sprawdź”, żeby zobaczyć błędy i ostrzeżenia, a potem „Przenieś”.</p>'),
            ]],
            ['type' => 'callout', 'kind' => 'important', 'html' => '<p>Obecności, oceny, notatki i rozliczenia zostają w starej grupie. Stawki i sposób rozliczania przechodzą do nowej grupy bez zmian.</p>'
                . '<p>Gdy dzień startu jest w przyszłości, przeniesienie jest zaplanowane i wykona się samo rano w dniu startu. Do tego czasu możesz je anulować w tabeli „Ostatnie przeniesienia”.</p>'],
            ['type' => 'text', 'html' => '<h2>Limit miejsc i powtórzenia</h2>'
                . '<p>Osoby, która jest już aktywnym uczestnikiem grupy docelowej, nie da się zapisać drugi raz. Gdy grupa docelowa przekroczy limit miejsc, zobaczysz ostrzeżenie i musisz je potwierdzić.</p>'
                . '<h2>Powiadomienie</h2>'
                . '<p>Po przeniesieniu podsumowanie pokazuje listę osób i treść wiadomości. Przyciskiem „Wyślij powiadomienie” wyślesz ją e-mailem, SMS-em albo na oba sposoby, a przy osobie niepełnoletniej także do opiekuna.</p>'
                . '<p>Każde przeniesienie zapisuje się w dzienniku obu grup („Log operacji na grupach”) razem z tym, kto i kiedy je zrobił.</p>'],
        ], false],
    ];
}
