<?php
/**
 * modules/it_portal/lib/itPortalEdokImportSeed.php — usługa „EODoK (dokumenty księgowe)” w Portalu Usług IT
 * (/uslugi-it/uslugi/eodok) z artykułem o imporcie faktur z KSeF i PDF z kontrolą duplikatów i opisem po kolei
 * (modules/edok_import). Polecenie 2026-11-30: „dodaj artykuł w /uslugi-it jak tego używać”.
 * Forma wg zasad pomocy: bez tabel i myślników, nazwy przycisków w „cudzysłowie”, tekst wg skilla humanizer.
 * Bezpieczny do ponownego uruchomienia. Używają: migracja '2026-11_it_portal_edok_import', cli/it_portal_edok_import_seed.php.
 */

/** @return list<string> */
function itPortalEdokImportApply(string $app, bool $dryRun = false): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $intro = itPortalSanitizeHtml('<p>EdEK to obieg akceptacji dokumentów księgowych w SZO: faktur zakupu i sprzedaży, rachunków i list płac. '
        . 'Otwierasz go w SZO z menu Finanse.</p>');

    $rep = [];
    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'eodok'");
    if ($dryRun) {
        $rep[] = 'usługa eodok: ' . ($cat ? 'bez zmian (istnieje)' : 'nowa');
        foreach (itPortalEdokImportArticles($app) as $slug => [$title]) $rep[] = "eodok/{$slug} — {$title}";
        return $rep;
    }
    if ($cat) {
        $catId = (int)$cat['id'];
    } else {
        $aud = array_column(itPortalAudiences(), 'id', 'name');
        $catId = itPortalCategorySave(['name' => 'EdEK (dokumenty księgowe)', 'slug' => 'eodok', 'icon' => 'document', 'sort_order' => 170, 'is_active' => 1,
            'tile_group' => 'Pliki, dokumenty i zadania',
            'audiences' => array_values(array_filter([$aud['Pracownik'] ?? 0, $aud['IT'] ?? 0])), 'intro_html' => $intro]);
    }

    $i = 0;
    foreach (itPortalEdokImportArticles($app) as $slug => [$title, $keywords, $blocks]) {
        $old = db_one("SELECT id, related, sort_order FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $id = itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => 0,
            'sort_order' => $old ? (int)$old['sort_order'] : (++$i) * 10, 'related' => $old ? itPortalIds($old['related'] ?? '[]') : []], $old ? (int)$old['id'] : 0);
        $rep[] = "eodok/{$slug} — {$title} (" . ($old ? 'nadpisany' : 'utworzony') . ", #{$id})";
    }
    return $rep;
}

/** Artykuły: slug => [tytuł, słowa kluczowe, bloki]. */
function itPortalEdokImportArticles(string $app): array {
    $app  = rtrim($app, '/');
    $imp  = '<a href="' . $app . '/modules/edok_import/router.php">Dodaj dokumenty</a>';
    $mies = '<a href="' . $app . '/modules/edok_import/router.php?_route=/miesiac">Rozlicz miesiąc</a>';
    $hd   = $app . '/helpdesk/new.php';
    $t    = static fn(string $h): array => ['type' => 'text', 'html' => $h];
    $box  = static fn(string $kind, string $h): array => ['type' => 'callout', 'kind' => $kind, 'html' => $h];
    $ul   = static fn(array $items): string => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
    $step = static fn(string $title, string $h): array => ['title' => $title, 'html' => $h, 'images' => []];

    return [
        'import-faktur' => ['EdEK (dawniej EODoK): rozliczenie miesiąca, faktury i wyciągi',
            'eodok, edok, import faktur, faktury sprzedaży, sprzedaż, faktury zakupu, ksef, pdf, ocr, claude, skan faktury, duplikat, duplikaty, podwójna faktura, '
            . 'opis po kolei, opisywanie faktur, zapisz i następny, poczekalnia, księgowość, dokumenty księgowe, okienko, edycja dokumentu, lista płac, wypłacono, '
            . 'ten miesiąc, przychody za miesiąc, wydatki za miesiąc, suma, suma kwot, filtr miesiąca, miesiąc dokumentu, '
            . 'wyciąg, wyciąg bankowy, mt940, elixir, elixir-0, import wyciągu, powiąż z dokumentem, podpowiedzi, nazwa kontrahenta, dopasowanie, inna kwota, pewne, odepnij, '
            . 'biała lista, rachunek, zmiana konta, termin płatności, po terminie, darowizna, darczyńca, projekt, akceptacja zbiorcza, zamknij miesiąc, zamknięcie miesiąca, księgowa, podsumowanie, przelewy, plik przelewów, dekretacja podpowiedziana, powtórzona, wcześniej wycofany, przywróć, co zrobić, oryginał i kopia, rozlicz miesiąc, rozliczenie miesiąca, kreator, kreator rozliczenia, dodaj dokumenty, automat, pomiń, xml, wielostronicowy pdf, jedna strona jedna faktura, preliminarz, preliminarz płatności, do zapłaty, plik przelewów, nieukończone etapy, w obiegu, czeka na etap, akcje masowe, zmień parametry, wycofaj zbiorczo, umowa, mpk, zestawienie wydatków, działanie, wydruk, przeniesienie kosztu, przenieś koszt, rozliczenie umowy, wpływy i wydatki, podział kwoty, podziel kwotę, podpowiedź dekretacji, rozrachunek, nie koszt, pit-4r, zus, składowa rachunku, reklasyfikacja, przelew własny, wpłata własna, kolumny, klasyfikacja, menu, słownik działań, subkategoria, zadanie publiczne, kod działania, uepik, uepik ngo, wpisane do uepik, kontrola miesiąca, blokada zamknięcia, widoki, widok, zapisz widok, bilans działań, edek, edekretacja, k/p, koszt, czy zapłacone, zapłacone, dokument testowy, usuń dokument testowy, test, dotacja, niw, pozostało do wydania, edycja inline, szybka edycja, oś czasu, etapy, korekta bez kwot, korekta danych, fko, odpłatna, nieodpłatna, źródło finansowania, przeksięgowanie, okienko, potwierdzenie', [
            $t('<p>Cały miesiąc rozliczysz w kreatorze ' . $mies . ': wrzucasz wyciągi i faktury, a system zakłada dokumenty i łączy je z operacjami. '
                . 'Pojedyncze faktury dodasz na stronie ' . $imp . '. Oba przyciski są na górze listy EdEK. Potrzebujesz roli EdEK „Może dodawać dokumenty”.</p>'
                . '<p>Kreator ma sześć kroków. Na górze widać pasek kroków, a przy każdym jego stan, na przykład „3 do opisania” albo „gotowe”. '
                . 'Między krokami przechodzisz przyciskami „Dalej” i „Wstecz” na dole albo klikając krok na pasku.</p>'),

            ['type' => 'wizard', 'title' => 'Kreator rozliczenia miesiąca', 'intro' => '', 'steps' => [
                $step('Miesiąc', '<p>Wybierz miesiąc strzałkami albo w polu miesiąca. Do 15. dnia otwiera się poprzedni miesiąc, potem bieżący. '
                    . 'Pod spodem widać liczbę dokumentów, sumy przychodów i wydatków oraz ile operacji z wyciągów jest rozliczonych.</p>'),
                $step('Pliki', '<p>W polu plików zaznacz naraz wyciągi (MT940, Elixir) i faktury (PDF, zdjęcia, XML), potem kliknij „Wgraj i rozlicz”. '
                    . 'System sam rozpozna, co jest wyciągiem, a co fakturą. Nie zamykaj strony, dopóki nie skończy.</p>'
                    . '<p>Przy zaznaczonej opcji „Jedna strona = jedna faktura” wielostronicowy PDF jest dzielony na strony i każda strona staje się osobną fakturą. '
                    . 'Odznacz ją, jeśli faktura zajmuje kilka stron.</p>'
                    . '<p>Przycisk „Pobierz faktury z KSeF za …” pobierze faktury z wybranego miesiąca od razu.</p>'),
                $step('Opis', '<p>Lista dokumentów z miesiąca, które nie mają jeszcze opisu i dekretacji. Kliknij „Opisz po kolei”: otworzy się pierwszy dokument '
                    . 'z okienkiem edycji, a „Zapisz i następny” przeprowadzi Cię przez wszystkie.</p>'
                    . '<p>Jeśli ten sam kontrahent był już zadekretowany, system wpisze rodzaj działalności, projekt i MPK z jego ostatniego dokumentu. '
                    . 'Taki dokument ma plakietkę „dekretacja podpowiedziana”. Sprawdź ją i popraw, jeśli trzeba.</p>'),
                $step('Dopasowanie', '<p>Operacje z wyciągów bez dokumentu. Kliknij przycisk przy właściwej podpowiedzi, wyszukaj dokument albo kliknij „Pomiń”, '
                    . 'gdy operacja nie wymaga dokumentu, na przykład przelew między kontami Fundacji. „Dopasuj automatycznie” powiąże pewne dopasowania.</p>'),
                $step('Braki', '<p>Dokumenty z miesiąca, do których nie ma operacji z wyciągu. Wydatek zwykle czeka na zapłatę, przychód na wpłatę.</p>'
                    . '<p>Zaakceptowane wydatki do zapłaty zaznaczysz tu od razu: wybierz rachunek i format, kliknij „Utwórz plik przelewów” i wgraj plik w banku.</p>'),
                $step('Zakończenie', '<p>Doprowadź dokumenty do akceptacji i zapłać zaakceptowane wydatki. Potem kliknij „Zamknij miesiąc”: system zapisze, kto i kiedy zamknął, '
                    . 'i przygotuje PDF z podsumowaniem. Dokument dodany później do zamkniętego miesiąca dostanie ostrzeżenie.</p>'
                    . '<p>W polu „Wyślij podsumowanie księgowej” widzisz adres i treść e-maila. Zaznacz potwierdzenie i kliknij „Wyślij”. '
                    . 'Ponownie otworzyć miesiąc może administrator albo księgowy.</p>'),
            ]],
            $box('info', '<p>Faktury z KSeF z ostatnich 30 dni system pobiera sam co 3 godziny. Przycisk „Pobierz faktury z KSeF za …” na stronie miesiąca pobierze je od razu.</p>'
                . '<p>Rano przychodzi krótki e-mail z podsumowaniem: nowe dokumenty, ile czeka na opis i akceptację, ile operacji z wyciągów nie ma dokumentu. '
                . 'Adresy ustawia administrator w kroku 6 kreatora, w części „Ustawienia”.</p>'),

            $t('<h2>Dodaj dokumenty</h2>'
                . '<p>Na stronie ' . $imp . ' faktury najpierw trafiają na listę do sprawdzenia, gdzie system pokazuje, które już są w EdEK. '
                . 'Importujesz tylko zaznaczone, a potem opisujesz je jedna po drugiej.</p>'),

            ['type' => 'wizard', 'title' => 'Faktury z KSeF', 'intro' => '', 'steps' => [
                $step('Wybierz rodzaj i daty', '<p>W ramce „Pobierz z KSeF” wybierz „sprzedaży” albo „zakupowe”, wpisz daty wystawienia i kliknij „Sprawdź”.</p>'),
                $step('Poczekaj na listę', '<p>Pobranie kilkudziesięciu faktur trwa do kilku minut. Faktur, których numer KSeF już jest w EdEK, system nie pobiera drugi raz '
                    . 'i podaje tylko ich liczbę.</p>'),
            ]],

            ['type' => 'wizard', 'title' => 'Faktury z plików', 'intro' => '', 'steps' => [
                $step('Wybierz pliki', '<p>W ramce „Pliki: PDF, zdjęcia, XML” wybierz pliki. Możesz zaznaczyć wiele naraz. Pliki XML system odczytuje sam, bez Claude.</p>'
                    . '<p>Opcja „Jedna strona = jedna faktura” dzieli wielostronicowy PDF na strony. Strony, których odczyt przerwiesz, system dokończy przy następnym otwarciu strony.</p>'),
                $step('Wskaż rodzaj', '<p>W polu „To są faktury” zostaw „rozpoznaj po NIP”. System sprawdzi, czy sprzedawcą albo nabywcą jest Fundacja. '
                    . 'Jeśli wszystkie pliki to sprzedaż, możesz od razu wybrać „sprzedaży”.</p>'),
                $step('Kliknij „Odczytaj”', '<p>Claude czyta pliki po kolei, kilkanaście sekund każdy. Pod przyciskiem widać, który plik jest gotowy. '
                    . 'Nie zamykaj strony, dopóki nie skończy. Potem lista odświeży się sama.</p>'),
            ]],
            $box('warn', '<p>Odczyt z PDF może mieć błędy. Przy opisie porównaj numer faktury, daty i kwoty z plikiem.</p>'
                . '<p>Faktury zakupu z PDF i XML od razu stają się dokumentami wydatków z numerem konta, kwotami i terminem odczytanymi z faktury. '
                . 'Opiszesz je razem z resztą przyciskiem „Opisz po kolei”.</p>'),

            $t('<h2>Co oznaczają znaczniki na liście</h2>'
                . $ul([
                    '„Nowa”: tej faktury nie ma w EdEK. Jest zaznaczona do importu.',
                    '„Duplikat”: w EdEK jest już dokument z tym samym numerem KSeF albo numerem faktury. Kliknij numer dokumentu obok, żeby go obejrzeć.',
                    '„Możliwy duplikat”: numer jest inny, ale zgadza się kontrahent, data wystawienia i kwota brutto.',
                    '„Powtórzona”: ta sama faktura jest na liście drugi raz, na przykład oryginał i kopia na sąsiednich stronach PDF. Przy imporcie system weźmie ją tylko raz, a powtórzenie usunie z listy.',
                    '„Wcześniej wycofany”: w EdEK jest ta faktura, ale jej dokument wycofano albo odrzucono. Taka pozycja czeka na Twoją decyzję w polu „Co zrobić?”.',
                    '„Czeka na odczyt”: strona wielostronicowego PDF, której Claude jeszcze nie odczytał. System dokończy odczyt po otwarciu strony.',
                    '„Błąd odczytu”: Claude nie odczytał pliku. Usuń go z listy i dodaj fakturę w kolejce do opisu.',
                ])
                . '<p>Duplikaty nie są zaznaczone. Możesz je zaznaczyć ręcznie. Wtedy system zapyta, czy na pewno, i zapisze ostrzeżenie w historii nowego dokumentu.</p>'
                . '<p>W polu „Co zrobić?” przy fakturze „Wcześniej wycofany” wybierasz jedną z trzech możliwości. „Zaimportuj jako nowy dokument” zakłada nowy dokument. '
                . '„Przywróć … do obiegu” przywraca wycofany dokument do obiegu od pierwszego etapu, bez nowego dokumentu. „Pomiń” usuwa fakturę z listy. '
                . 'Dopóki nie wybierzesz, faktura czeka na liście, a automaty jej nie importują.</p>'
                . '<p>Powtórzenia możesz też usunąć od razu przyciskiem „Usuń powtórzone” pod listą.</p>'
                . '<p>„Usuń zaznaczone z poczekalni” kasuje pozycje z listy. Do EdEK nic z nich nie trafia.</p>'),

            ['type' => 'wizard', 'title' => 'Import i opis po kolei', 'intro' => '', 'steps' => [
                $step('Zaimportuj', '<p>Kliknij „Importuj zaznaczone i opisuj po kolei”. Każda faktura dostaje numer EdEK i wchodzi do obiegu.</p>'
                    . '<p>„Tylko importuj” zakłada dokumenty i zostawia Cię na liście.</p>'),
                $step('Opisz pierwszy dokument', '<p>Otworzy się karta pierwszego dokumentu, a na niej okienko „Edytuj dane dokumentu”. Wpisz opis, wybierz rodzaj działalności i projekt.</p>'),
                $step('Przejdź dalej', '<p>Kliknij „Zapisz i następny”. Na górze karty widzisz, który to dokument z ilu. '
                    . '„Pomiń, następny” przechodzi dalej bez zapisu, a „Zakończ” kończy opisywanie. Po ostatnim dokumencie wrócisz na listę EdEK.</p>'),
            ]],
            $t('<p>Jeśli przerwiesz, wróć na stronę importu. Przy dokumentach zaimportowanych w ostatnich dwóch dniach jest przycisk „Opisz je po kolei”.</p>'
),

            $t('<h2>Duplikaty, które już są w EdEK</h2>'
                . '<p>Na stronie importu kliknij „Duplikaty już w EdEK”. Zobaczysz grupy dokumentów, które wyglądają na tę samą fakturę, osobno dla sprzedaży i zakupów. '
                . 'Zbędny dokument wycofaj na jego karcie.</p>'),

            $t('<h2>Kontrola konta, terminy i darowizny</h2>'
                . '<p>Przy wydatku z numerem konta system sprawdza, czy rachunek jest na białej liście podatników VAT, i porównuje go z kontem z poprzednich faktur '
                . 'tego kontrahenta. Wynik widać na karcie dokumentu i w kroku 5 kreatora. Czerwony komunikat o innym numerze konta potwierdź telefonicznie, nie e-mailem.</p>'
                . '<p>Wydatek, którego termin płatności mija w ciągu 3 dni albo już minął, ma na liście EdEK plakietkę z datą. Te same dokumenty są w porannym podsumowaniu.</p>'
                . '<p>Wpłata z „darowizna” w tytule przelewu staje się dokumentem „Darowizna” i trafia do rejestru darowizn w CRM. Jeśli w CRM jest karta osoby '
                . 'o tym imieniu i nazwisku, wpis zostaje do niej dopięty. Kartę nowego darczyńcy zakładasz w rejestrze sam.</p>'
                . '<p>W pierwszym kroku kreatora widać sumy przychodów i wydatków według rodzaju działalności i projektu. To samo zestawienie jest w PDF dla księgowej. '
                . 'W ostatnim kroku są dokumenty z miesiąca czekające na Twój podpis: zaakceptujesz je razem jednym PIN-em.</p>'
                . '<p>Faktury z KSeF system pobiera też wstecz, od września 2026 r., po jednym miesiącu przy każdym przebiegu. '
                . 'Wynik ostatniego pobrania widać na stronie „Dodaj dokumenty”.</p>'),

            $t('<h2>Kolumny K/P i „Zapłacone” na liście</h2>'
                . '<p>Na liście EdEK zaraz po polu zaznaczenia jest kolumna K/P. K na czerwonym tle to koszt (wydatek), P na zielonym to przychód.</p>'
                . '<p>Za kwotą brutto jest kolumna „Zapłacone”, wypełniona tylko przy kosztach. „Tak” oznacza, że do dokumentu przypięto operację z wyciągu, ma status „Opłacony” albo zapłacono go przed akceptacją. '
                . '„Nie” jest szare, a po terminie płatności czerwone. „Zlecone” to przelew wysłany do banku, a „Do zwrotu” oznacza, że ktoś zapłacił z prywatnych pieniędzy. '
                . 'Po najechaniu na stan widać szczegóły, na przykład datę operacji z wyciągu albo termin płatności.</p>'),

            $t('<h2>Dokumenty testowe</h2>'
                . '<p>Administrator może dodać dokument testowy, zaznaczając przy dodawaniu opcję „Dokument testowy”. Taki dokument ma numer EODoK-TEST/… i plakietkę TEST na liście, a do wydruków dla księgowej nie trafia.</p>'
                . '<p>Po teście usuniesz go przyciskiem „Usuń dokument testowy” na karcie dokumentu. Wszystkie testowe naraz usuniesz w menu „Więcej” na liście, pozycją „Usuń dokumenty testowe”. Znikną ich etapy, historia, przeniesienia kosztu i pliki. '
                . 'Operacje z wyciągów zostają, tracą tylko powiązanie z dokumentem. Prawdziwego dokumentu tak usunąć się nie da.</p>'),
            $box('warn', '<p>Usunięcia dokumentu testowego nie można cofnąć. W dzienniku systemowym zostaje tylko informacja, który numer usunięto.</p>'),

            $t('<h2>Nagłówek listy i kolumny</h2>'
                . '<p>Na górze listy są trzy przyciski: „Rozlicz miesiąc”, „Nowy dokument” i „Menu”. Strzałka przy „Nowym dokumencie” rozwija import z KSeF i PDF, kolejkę skanów i wyciąg bankowy. W „Menu” są płatności, raporty, zestawienia, słownik działań, kontrola miesiąca i pomoc.</p>'
                . '<p>Pod nagłówkiem jest pasek liczników: czeka na Ciebie, w obiegu, do zapłaty, do opisu, operacje z wyciągu bez dokumentu, do wpisania w UEPIK. Liczniki z zerem są wyszarzone, a każdy prowadzi do swojej listy.</p>'
                . '<p>Przycisk „Kolumny” na pasku widoków ukrywa i pokazuje kolumny. Wybór zapisuje się w otwartym widoku albo jako Twoje ustawienie widoku standardowego. Kolumna „Klasyfikacja” pokazuje rodzaj działalności z działaniem, podział kwoty albo rozrachunek.</p>'),

            $t('<h2>Dekretacja: podpowiedzi i podział kwoty</h2>'
                . '<p>Na karcie dokumentu w obiegu rodzaj działalności i działanie ustawiasz jednym polem „Rodzaj i działanie”. Gdy dokument nie ma dekretacji, system podpowiada ją z ostatniego dokumentu tego samego kontrahenta, z umowy albo z nazwy działania w opisie.</p>'
                . '<p>Kwotę dokumentu podzielisz na kilka działań: na karcie przyciskiem „Podziel kwotę na kilka działań”, przy dodawaniu dokumentu polem o tej samej nazwie albo w kreatorze. Wpisz kwotę każdej części. Wiersz bez kwoty dostanie resztę, a suma musi równać się kwocie brutto. Raporty liczą każdą część w jej działaniu.</p>'
                . '<p>W pierwszym kroku „Rozlicz miesiąc” jest ramka „Uzupełnij dekretację” z dokumentami, które jej nie mają. Brak dekretacji blokuje zamknięcie miesiąca.</p>'),

            $t('<h2>ZUS i PIT</h2>'
                . '<p>Przelew PIT-4R do urzędu skarbowego powstaje z rachunków i jest ich składową. System oznacza go sam jako „rozrachunek, nie koszt”, więc nie liczy się drugi raz w kosztach i nie wymaga osobnej dekretacji. Na karcie widać, z których rachunków pochodzi zaliczka.</p>'
                . '<p>Przelew ZUS system dzieli według rachunków z okresu. Składka Fundacji to koszt w działaniach, na które zadekretowano rachunki, a składka pracownika to rozrachunek. Podział jest podpowiedziany w kreatorze i w okienku podziału. Sprawdź go i zapisz.</p>'
                . '<p>Oznaczenie „rozrachunek, nie koszt” zmienisz na karcie dokumentu. Jeśli klikniesz „licz jako koszt”, system to zapamięta.</p>'),

            $t('<h2>Przelewy i wpłaty własne</h2>'
                . '<p>Przelew między rachunkami Fundacji nie jest przychodem ani kosztem. Gdy dokument z wyciągu jest takim przelewem, na karcie pojawia się ramka „To przelew własny Fundacji” z przyciskiem „Przenieś do przelewów własnych (bez obiegu)”. Operacja trafia do rejestru przelewów własnych, a dokument wycofuje się z obiegu. Dotychczasowe decyzje zostają w historii.</p>'
                . '<p>Dokumenty typu „Przelew własny” i „Wpłata własna” mają akceptację uproszczoną: bez skanu, jednym PIN-em. Na wydruku karty jest wtedy jedna linia zamiast pięciu etapów.</p>'),

            $t('<h2>Reklasyfikacja</h2>'
                . '<p>Po zatwierdzonej dekretacji działań nie da się zmienić zwykłą edycją. Administrator może to zrobić w drodze wyjątku: na karcie przyciskiem „Reklasyfikacja”, a dla wielu dokumentów przyciskiem „Reklasyfikacja” na pasku zaznaczenia. Trzeba wpisać powód i PIN.</p>'
                . '<p>Każda reklasyfikacja trafia do historii dokumentu z powodem, jest widoczna na wydruku karty akceptacji i w dzienniku systemowym.</p>'),

            $t('<h2>Szybka edycja na karcie dokumentu</h2>'
                . '<p>Większość danych poprawisz bez otwierania okienka. Na karcie dokumentu kliknij wartość z przerywanym podkreśleniem i ołówkiem, na przykład kontrahenta, numer dokumentu, datę, kwotę, rodzaj działalności albo projekt. '
                . 'W jej miejscu pojawi się pole. Enter albo „✓” zapisuje, Esc albo „✗” anuluje. Opis zapiszesz klawiszami Ctrl+Enter.</p>'
                . '<p>Puste pole ma napis „uzupełnij”. Z klawiatury przejdziesz do wartości klawiszem Tab i otworzysz ją Enterem.</p>'
                . '<p>Pole zamyka się po decyzji na swoim etapie, tak samo jak w okienku edycji: opis po kontroli merytorycznej, dane kontrahenta i daty po formalnej, kwoty po rachunkowej, dekretacja po dekretacji. '
                . 'Kwoty list płac i rachunków do umów zmieniasz w okienku „Edytuj dane dokumentu”.</p>'
                . '<p>Każda zmiana trafia do historii dokumentu. Gdy zmiana wpływa na komunikaty o brakach albo na kwoty, strona sama się odświeża.</p>'),

            $t('<h2>Etapy obiegu</h2>'
                . '<p>Etapy są na górze karty jako oś czasu. Zielone kółko z ptaszkiem to etap zaakceptowany, pomarańczowe to akceptacja z uwagami, czerwone to odrzucenie, niebieskie to etap, który czeka teraz na decyzję. '
                . 'Pod kółkiem widać, kto i kiedy zdecydował, oraz uwagi. Na telefonie oś jest pionowa.</p>'),

            $t('<h2>Faktura korygująca bez kwot</h2>'
                . '<p>Korekta, która zmienia tylko dane, na przykład numer umowy albo nazwę, nie ma kwot. Zostaw kwotę pustą albo wpisz 0. '
                . 'Kontrola merytoryczna jej nie zablokuje, a na karcie zamiast kwoty jest napis „bez zmiany kwot (korekta danych)”. '
                . 'Tak samo działa przychód z numerem dokumentu zaczynającym się od FK, na przykład FKO/2/26.</p>'),

            $t('<h2>Edycja w okienkach</h2>'
                . '<p>Na karcie dokumentu przycisk „Edytuj dane dokumentu” otwiera okienko z formularzem. Przyciski „Anuluj” i „Zapisz” są zawsze na dole okienka, '
                . 'nawet gdy formularz jest długi. Kursor od razu stoi w polu „Opis”.</p>'
                . '<p>Przy przychodzie możesz zaznaczyć „Wpływ na podstawie umowy”. Wtedy okienko edycji na chwilę się chowa i otwiera się wybór umowy. '
                . 'Po wybraniu umowy wracasz do edycji, a wpisane dane zostają.</p>'
                . '<p>Na liście płac okienka otwierają przyciski pod tabelą wypłat: „Dodaj z rachunków do umów zlecenie” i „Dodaj pozycję ręcznie”. '
                . 'Przycisk „Wypłacono” przy pozycji pokazuje osobę i kwotę. Możesz dopisać uwagi, na przykład z którego rachunku poszedł przelew, i potwierdzić.</p>'),

            $t('<h2>Przychody i wydatki za miesiąc</h2>'
                . '<p>Na liście EdEK, obok przycisków „Wszystkie”, „Wydatki” i „Przychody”, są skróty „Ten miesiąc: Przychody” i „Ten miesiąc: Wydatki”. '
                . 'Pokazują dokumenty z bieżącego miesiąca. Kliknij zaznaczony skrót jeszcze raz, żeby wyłączyć filtr.</p>'
                . '<p>Inny miesiąc wybierzesz w „Filtrach szczegółowych”, w polu „Miesiąc dokumentu”. '
                . 'Miesiąc liczy się od daty wpływu, a gdy jej nie ma, od daty wystawienia.</p>'
                . '<p>Przy filtrze miesiąca nad tabelą jest suma kwot brutto. Netto widać tylko wtedy, gdy mają je wszystkie dokumenty z listy. '
                . 'Suma obejmuje wszystkie pasujące dokumenty, a nie tylko bieżącą stronę, i uwzględnia pozostałe filtry, na przykład zakładkę „Zaakceptowane”. '
                . 'Każda waluta ma osobną sumę. Korekty wchodzą ze swoim znakiem.</p>'
                . '<p>„Eksport listy (CSV)” w menu „Raporty i eksport” bierze te same filtry.</p>'),
            $box('important', '<p>Do sumy nie wchodzą dokumenty odrzucone i wycofane.</p>'),

            $t('<h2>Wyciąg bankowy: podpowiedzi po nazwie</h2>'
                . '<p>Wyciąg wgrywasz na stronie „Rozlicz miesiąc” albo przez „Bank i płatności” → „Import wyciągu (MT940 i Elixir)” na liście EdEK. Przy każdej operacji jest pole „Powiąż z dokumentem” z podpowiedziami. '
                . 'System szuka dokumentów po kwocie, po nazwie kontrahenta, po numerze EdEK albo numerze faktury w tytule przelewu, po rachunku, po NIP i po dacie. '
                . 'Przy każdej podpowiedzi w nawiasie widać, co się zgadza.</p>'
                . '<p>Podpowiedź z dopiskiem „inna kwota” pasuje tylko po nazwie. Tak bywa, gdy ktoś zapłacił część faktury albo kilka faktur jednym przelewem. '
                . 'System jej nie wybiera, sprawdź ją i wybierz sam.</p>'
                . '<p>Pewne dopasowanie jest już wybrane i oznaczone „✓”, a pod polem widać, dlaczego. Pewne jest wtedy, gdy zgadza się kwota i coś jeszcze, '
                . 'na przykład nazwa kontrahenta albo numer faktury w tytule. Pewny jest też jedyny dokument z taką kwotą, jeśli jego data jest bliska dacie przelewu. '
                . 'Gdy dwa dokumenty pasują tak samo dobrze, nic nie jest wybrane.</p>'
                . '<p>Po zapisie wyciągu system wiąże w ten sam sposób resztę operacji. Operacje bez dokumentu znajdziesz na liście EdEK w menu „Bank i płatności” → „Wyciągi bankowe”. Pewna podpowiedź ma tam plakietkę „pewne”.</p>'),
            $box('tip', '<p>Złe powiązanie odepniesz na karcie dokumentu, przyciskiem „odepnij” przy wpłacie z wyciągu.</p>'),

            $t('<h2>Preliminarz płatności</h2>'
                . '<p>Preliminarz otworzysz z listy EdEK, z menu „Bank i płatności”, albo z menu Finanse. Pokazuje zaakceptowane wydatki, które trzeba zapłacić.</p>'
                . '<p>Na górze są kafle: „Do zapłaty razem”, „Po terminie”, „Termin w ciągu 7 dni”, „Termin później”, „Bez terminu” i „Zlecone do banku”. '
                . 'Każdy pokazuje liczbę dokumentów i kwotę. Kliknięcie kafla przewija stronę do tej grupy.</p>'
                . '<p>Pod filtrami dokumenty są pogrupowane w tej samej kolejności, od najpilniejszych. Każda grupa ma swoją sumę. '
                . 'Przy dokumencie widać termin i ile dni zostało albo minęło, odbiorcę z NIP, tytuł przelewu z przyciskiem kopiowania, kwotę, status płatności i rachunek, z którego pójdzie przelew.</p>'
                . '<p>Dokumenty bez terminu płatności też są na liście, w grupie „Bez terminu płatności”. Opłacone są ukryte. Pokażesz je, wybierając w polu „Pokaż” opcję „Wszystkie, także opłacone”.</p>'),
            ['type' => 'wizard', 'title' => 'Plik przelewów z Preliminarza', 'intro' => '', 'steps' => [
                $step('Zaznacz dokumenty', '<p>Zaznacz pola przy dokumentach. Pole w nagłówku grupy zaznacza całą grupę. Na dole ekranu pojawi się pasek z liczbą zaznaczonych i ich sumą.</p>'),
                $step('Wybierz rachunek i format', '<p>Na pasku wybierz rachunek Fundacji i format pliku. Rachunek możesz też zmienić przy pojedynczym dokumencie, w kolumnie „Z rachunku”.</p>'),
                $step('Kliknij „Eksportuj przelewy”', '<p>Przy pierwszym przelewie do kontrahenta otworzy się okienko z jego NIP i numerem konta. Porównaj je z fakturą i potwierdź. '
                    . 'Plik wgraj w bankowości. Dokumenty przejdą do grupy „Zlecone do banku”, a po realizacji przelewu ustaw im status „Opłacony”.</p>'),
            ]],
            $t('<p>Przycisk „Pokaż nieukończone etapy” w nagłówku Preliminarza otwiera listę wydatków, które są jeszcze w obiegu. '
                . 'Przy każdym widać pasek postępu, liczbę zakończonych etapów z pięciu i etap, na który dokument czeka, na przykład „czeka: merytoryczna”. '
                . 'Dokument skierowany do poprawy ma plakietkę „z uwagami”. Przycisk „Zamknij” chowa tę listę.</p>'
                . '<p>Kontrola składek ZUS i zaliczek PIT za trzy poprzednie miesiące jest na dole strony. Gdy brakuje przelewu, otwiera się sama, a na górze pojawia się czerwony komunikat.</p>'),

            $t('<h2>Akcje na wielu dokumentach</h2>'
                . '<p>Na liście EdEK zaznacz dokumenty polami po lewej. Na dole pojawi się pasek z przyciskami „Akceptuj (PIN)”, „Pobierz PDF-y (ZIP)”, „Oznacz jako opłacone”, „Zmień parametry” i „Wycofaj”.</p>'
                . '<p>„Zmień parametry” otwiera okienko. Zaznacz tylko to, co chcesz zmienić: rodzaj działalności, projekt, MPK albo umowę. '
                . 'Umowę wybierasz z Rejestru Umów, a „usuń powiązanie z umową” ją odpina. Opcja „Data wpływu = data wystawienia” przenosi dokumenty do miesiąca, w którym je wystawiono.</p>'
                . '<p>„Wycofaj” wymaga powodu, który trafi do historii każdego dokumentu. Wycofać może autor dokumentu albo administrator.</p>'
                . '<p>Po akcji otwiera się okienko z wynikiem: co zrobiono i co pominięto, z powodem przy każdym pominiętym dokumencie.</p>'),
            $box('important', '<p>System pomija dokumenty zaakceptowane, wycofane i odrzucone. Rodzaju działalności, projektu i MPK nie zmieni, gdy dekretacja jest już zatwierdzona, a umowy, gdy zatwierdzono kontrolę formalną.</p>'),

            $t('<h2>Przeniesienie kosztu między działaniami</h2>'
                . '<p>Koszt wydatku przeniesiesz między działalnością odpłatną, nieodpłatną i projektami albo innymi źródłami finansowania. '
                . 'Na karcie dokumentu, w ramce „Przeniesienia kosztu”, kliknij „Przenieś koszt”. Wybierz, skąd i dokąd, wpisz kwotę brutto albo zostaw puste pole dla całej kwoty, '
                . 'dopisz uzasadnienie i potwierdź PIN-em EdEK.</p>'
                . '<p>Dla wielu dokumentów naraz zaznacz je na liście EdEK i kliknij „Przenieś koszt” na pasku na dole. Wtedy cały koszt każdego dokumentu trafia do jednego działania.</p>'
                . '<p>Dekretacja i podpisy na dokumencie się nie zmieniają, więc przeniesienie działa też przy dokumentach zaakceptowanych. '
                . 'Na karcie widać, jak koszt jest teraz podzielony, a Zestawienie wydatków wg działania liczy go według przeniesień. '
                . 'Wszystkie wpisy są w menu „Raporty i eksport”, w „Przeniesieniach kosztów”.</p>'
                . '<p>Przeniesienia nie usuniesz. Możesz je anulować na karcie dokumentu z powodem i PIN-em, a anulowany wpis zostaje w historii.</p>'
                . '<p>Przeniesienia są też w wydrukach dla księgowej. W „Dla księgowego” przy wydatku jest dopisek „Po przeniesieniu” z podziałem kwoty, a na końcu tabela „Przeniesienia kosztów w okresie”. '
                . 'W Excelu jest osobny arkusz „Przeniesienia kosztów”. PDF z rozliczenia miesiąca ma tę samą tabelę, a sumy według projektu liczy po przeniesieniach.</p>'),
            $box('important', '<p>Przenosić koszty może administrator albo osoba z rolą „Dekretacja” w EdEK.</p>'),

            $t('<h2>Zestawienie przychodów i wydatków wg działania</h2>'
                . '<p>Zestawienie otworzysz z listy EdEK, z menu „Raporty i eksport”. Na górze jest bilans działań: przychody, wydatki i saldo każdego działania. '
                . 'Niżej są dwie tabele, osobno przychody i wydatki, pogrupowane według działań, z sumami. Dokumenty bez dekretacji są na końcu, w grupie „Bez działania”.</p>'
                . '<p>W polu „Pokaż” wybierzesz same wydatki albo same przychody. Miesiąc zmieniasz strzałkami, a dowolny okres wpiszesz w polach dat. '
                . 'W polu „Dokumenty” wybierasz tylko zaakceptowane albo wszystkie, także te w obiegu. Możesz też pokazać jedno działanie. '
                . 'Wydruk pobierzesz przyciskami „Drukuj”, „PDF” i „Excel”. Excel ma osobne arkusze bilansu, przychodów i wydatków.</p>'),

            $t('<h2>Słownik działań</h2>'
                . '<p>Działania w EdEK mają ten sam podział co w UEPIK NGO. Słownik otworzysz z menu „Raporty i eksport”, pozycją „Słownik działań (jak w UEPIK)”.</p>'
                . '<p>Rodzaj działalności to kategoria: działalność nieodpłatna, odpłatna, pozostała działalność albo projekt. Pod nieodpłatną i odpłatną są subkategorie z kodem, na przykład N-002 „Darowizny” albo O-001 „Szkolenia tyfloinformatyka PFRON”. '
                . 'Zadania publiczne mają kod z UEPIK, numer umowy, okres realizacji i stan, na przykład 19A-GMK-ADNGO-1 „Akademia Dostępności w NGO”.</p>'
                . '<p>W dekretacji dokumentu pole projektu jest listą ze słownika. Wybór działania sam ustawia rodzaj działalności. Kod działania widać w raportach, w Preliminarzu i na karcie dokumentu.</p>'
                . '<p>Nazwy z dokumentów, których nie ma w słowniku, są na górze strony słownika. Przy każdej wybierzesz „przypnij do” działania ze słownika albo „dopisz jako nowe działanie”. '
                . 'Dwa działania, które oznaczają to samo, połączysz przyciskiem „Scal z…”. Zmiana nazwy działania przepisuje ją we wszystkich jego dokumentach, a każda zmiana trafia do historii dokumentu.</p>'),
            $box('important', '<p>Słownik zmienia administrator albo osoba z rolą „Dekretacja”. Pozostali widzą go bez możliwości zmian.</p>'),

            $t('<h2>Kontrola miesiąca: UEPIK i wyciągi</h2>'
                . '<p>Każdy zaakceptowany dokument trzeba wpisać do UEPIK NGO. Po wpisaniu kliknij na karcie dokumentu „Wpisane do UEPIK”. Kilka dokumentów naraz oznaczysz na liście: zaznacz je i kliknij „Wpisane do UEPIK” na pasku na dole.</p>'
                . '<p>Wpisanie do UEPIK sprawdzam dla dokumentów od listopada 2026. Na liście jest kolumna UEPIK: „Nie” na czerwono oznacza dokument zaakceptowany, ale niewpisany. Liczba takich dokumentów jest na pasku liczników pod nagłówkiem listy i w porannym e-mailu.</p>'
                . '<p>Stronę „Kontrola miesiąca: UEPIK i wyciągi” otworzysz z menu „Raporty i eksport”. Pokazuje, co blokuje zamknięcie miesiąca i co warto sprawdzić. Przy każdej pozycji jest przyczyna i podpowiedź, co zrobić. '
                . 'Przykłady: operacja z wyciągu nie ma dokumentu, ale kwotą pasuje dokument X; dokument na tę kwotę ma już inną operację, więc to może być podwójna płatność; na wyciągu jest inna kwota niż w dokumencie; dokument ma status „Opłacony”, a na wyciągu nie ma płatności.</p>'),
            ['type' => 'wizard', 'title' => 'Sprawdzenie wydrukiem z UEPIK', 'intro' => '', 'steps' => [
                $step('Pobierz wydruk', '<p>W UEPIK NGO wydrukuj do PDF ewidencję za miesiąc. Może to też być zdjęcie wydruku.</p>'),
                $step('Wgraj go w EdEK', '<p>Na stronie „Kontrola miesiąca” wybierz plik w ramce „Sprawdź wydrukiem z UEPIK” i kliknij „Odczytaj i porównaj”. Claude czyta wydruk do 2 minut.</p>'),
                $step('Sprawdź wynik', '<p>Zobaczysz trzy listy: pozycje znalezione w EdEK, pozycje tylko w UEPIK i zaakceptowane dokumenty, których brakuje w UEPIK. '
                    . 'Przy znalezionych system pokazuje, czy dopasował je po numerze, czy tylko po kwocie i dacie, oraz czy kategoria w UEPIK różni się od dekretacji.</p>'),
                $step('Oznacz', '<p>Odznacz pozycje, co do których masz wątpliwość, i kliknij „Oznacz zaznaczone jako wpisane do UEPIK”.</p>'),
            ]],
            $box('warn', '<p>Miesiąca nie zamkniesz, dopóki są dokumenty niewpisane do UEPIK, niedokończone akceptacje albo operacje z wyciągu bez dokumentu. '
                . 'Administrator może zamknąć miesiąc mimo braków, ale musi wpisać powód. Powód trafia do dziennika zamknięcia.</p>'),

            $t('<h2>Własne widoki listy</h2>'
                . '<p>Nad tabelą dokumentów jest pasek „Widoki”. Ustaw filtry, na przykład zakładkę „Zaakceptowane” i „Wydatki”, i kliknij „Nowy widok”. '
                . 'Wpisz nazwę i odznacz kolumny, których nie potrzebujesz. Widok możesz ustawić jako domyślny, wtedy lista otwiera się od razu z nim. Administrator może udostępnić widok wszystkim.</p>'
                . '<p>„Standardowy” wraca do zwykłej listy. Gdy zmienisz filtry w otwartym widoku, pod paskiem pojawi się informacja o zmianie. Zmiany zapiszesz przyciskiem „Zapisz widok”, a widok usuniesz w tym samym okienku.</p>'),

            $t('<h2>Rozliczenie umowy: wpływy i wydatki</h2>'
                . '<p>Przy umowie, z której przyszedł wpływ, na przykład dotacji na projekt, porównasz wpływy z wydatkami. Otwórz menu „Raporty i eksport” i wybierz „Rozliczenie umowy: wpływy i wydatki”.</p>'
                . '<p>Na liście są umowy, z których są wpływy w EdEK. Inną umowę wybierzesz przyciskiem „inna umowa z Rejestru Umów”. '
                . 'System sam zaznaczy projekty, na które zadekretowano dokumenty tej umowy. Inny projekt dopiszesz w polu „Dodaj projekt”.</p>'
                . '<p>Do wydatków wchodzą dokumenty z kosztem na zaznaczonych projektach i dokumenty „w ramach umowy”. Przy przeniesionym koszcie liczy się tylko część przypisana do projektu.</p>'
                . '<p>Na górze widać, ile zostało do wydania albo o ile wydatki przekraczają wpływy. Niżej jest podsumowanie, zestawienie według miesięcy oraz tabele wpływów i wydatków. '
                . 'Okres i zakres dokumentów zmienisz w polach nad raportem. Raport pobierzesz przyciskami „Drukuj”, „PDF” i „Excel”.</p>'),
            $box('tip', '<p>Wpływ wiążesz z umową na karcie przychodu, polem „Wpływ na podstawie umowy”. Wydatki oznaczysz „w ramach umowy” zbiorczo, przyciskiem „Zmień parametry” na liście EdEK.</p>'),

            $t('<h2>Okienka z potwierdzeniem</h2>'
                . '<p>W całym EdEK komunikaty po zapisie, błędy i pytania „Czy na pewno?” pokazują się w okienku na środku ekranu. Zamkniesz je przyciskiem „OK”. '
                . 'Przy pytaniu wybierasz „Anuluj” albo „Tak”. Przy usuwaniu i wycofaniu przycisk „Tak” jest czerwony.</p>'),

            $t('<h2>Coś nie działa</h2>'
                . '<p>Przycisk „Sprawdź” zgłasza błąd KSeF albo pliki PDF się nie odczytują? Napisz do <a href="' . $hd . '">Helpdesku IT</a> i dołącz treść komunikatu.</p>'),
        ]],
    ];
}
