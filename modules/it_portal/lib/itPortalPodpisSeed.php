<?php
/**
 * modules/it_portal/lib/itPortalPodpisSeed.php — usługa „Podpis dokumentów w SZO” w Portalu Usług IT
 * (/uslugi-it/uslugi/podpis-dokumentow): wysyłka umowy do podpisu (karta umowy, kreator umów, dowolny PDF), podpis
 * z linku kodem SMS albo e-mail, sprawdzenie podpisanego dokumentu. Polecenie 2026-12-01: „dodaj artykuł o podpisie w /uslugi-it”.
 * Forma wg zasad pomocy: bez tabel i myślników, nazwy przycisków w „cudzysłowie”, tekst wg skilla humanizer.
 * Bezpieczny do ponownego uruchomienia. Używają: migracja '2026-12_it_portal_podpis', cli/it_portal_podpis_seed.php.
 */

/** @return list<string> */
function itPortalPodpisApply(string $app, bool $dryRun = false): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $intro = itPortalSanitizeHtml('<p>W SZO wyślesz umowę albo inny dokument do podpisu w formie dokumentowej. Druga strona dostaje link e-mailem '
        . 'i podpisuje kodem z e-maila. Nie potrzebuje konta ani programu. Po podpisach system dołącza kartę podpisów i pieczęć Fundacji.</p>');

    $rep = [];
    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'podpis-dokumentow'");
    if ($dryRun) {
        $rep[] = 'usługa podpis-dokumentow: ' . ($cat ? 'bez zmian (istnieje)' : 'nowa');
        foreach (itPortalPodpisArticles($app) as $slug => [$title]) $rep[] = "podpis-dokumentow/{$slug} — {$title}";
        return $rep;
    }
    if ($cat) {
        $catId = (int)$cat['id'];
    } else {
        $aud = array_column(itPortalAudiences(), 'id', 'name');
        $catId = itPortalCategorySave(['name' => 'Podpis dokumentów w SZO', 'slug' => 'podpis-dokumentow', 'icon' => 'document', 'sort_order' => 105, 'is_active' => 1,
            'tile_group' => 'Pliki, dokumenty i zadania',
            'audiences' => array_values(array_filter([$aud['Pracownik'] ?? 0, $aud['Wolontariusz'] ?? 0, $aud['Kursant'] ?? 0, $aud['IT'] ?? 0])), 'intro_html' => $intro]);
    }

    $i = 0;
    foreach (itPortalPodpisArticles($app) as $slug => [$title, $keywords, $blocks]) {
        $old = db_one("SELECT id, related, sort_order FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $id = itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => 0,
            'sort_order' => $old ? (int)$old['sort_order'] : (++$i) * 10, 'related' => $old ? itPortalIds($old['related'] ?? '[]') : []], $old ? (int)$old['id'] : 0);
        $rep[] = "podpis-dokumentow/{$slug} — {$title} (" . ($old ? 'nadpisany' : 'utworzony') . ", #{$id})";
    }
    return $rep;
}

/** Artykuły: slug => [tytuł, słowa kluczowe, bloki]. */
function itPortalPodpisArticles(string $app): array {
    $app   = rtrim($app, '/');
    $panel = '<a href="' . $app . '/podpis/panel">Podpis dokumentów</a>';
    $kreat = '<a href="' . $app . '/kreator-umow">Kreator umów</a>';
    $wer   = '<a href="' . $app . '/podpis/weryfikacja">' . $app . '/podpis/weryfikacja</a>';
    $hd    = '<a href="' . $app . '/helpdesk/new.php">Helpdesk</a>';
    $t     = static fn(string $h): array => ['type' => 'text', 'html' => $h];
    $box   = static fn(string $kind, string $h): array => ['type' => 'callout', 'kind' => $kind, 'html' => $h];
    $ul    = static fn(array $items): string => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
    $step  = static fn(string $title, string $h): array => ['title' => $title, 'html' => $h, 'images' => []];

    return [
        'wyslij-do-podpisu' => ['Jak wysłać umowę albo dokument do podpisu',
            'podpis, podpis elektroniczny, forma dokumentowa, epodpis, e-podpis, autenti, docusign, wyślij do podpisu, umowa, umowa zlecenie, umowa o dzieło, '
            . 'umowa o świadczenie usług, porozumienie wolontariackie, kreator umów, generator dokumentów, pdf, kod sms, kod e-mail, podpisujący, kolejność, '
            . 'dodaj mnie, reprezentant, koperta, wyślij ponownie, anuluj, pieczęć, karta podpisów, plik potwierdzenia, podpis w szo', [
            $t('<p>Podpis w SZO zastępuje Autenti przy umowach, które można zawrzeć w formie dokumentowej, na przykład umowie zlecenia, o dzieło, '
                . 'o świadczenie usług albo porozumieniu wolontariackim. Każda osoba potwierdza podpis jednorazowym kodem wysłanym na jej telefon albo e-mail.</p>'
                . '<p>Dokument do podpisu wyślesz na trzy sposoby:</p>'
                . $ul(['z karty umowy, w zakładce „Podpis w SZO” (przy porozumieniu wolontariackim to ramka pod danymi umowy),',
                       'z ' . $kreat . ', gdy przygotowujesz nową umowę z wzoru,',
                       'ze strony ' . $panel . ' przyciskiem „Wyślij PDF do podpisu”, gdy masz gotowy plik PDF.'])
                . '<p>Wysyłać mogą osoby z rolą redaktora albo administratora.</p>'),

            ['type' => 'wizard', 'title' => 'Wysyłka do podpisu krok po kroku', 'intro' => '', 'steps' => [
                $step('Dokument', '<p>W karcie umowy kliknij „Wyślij do podpisu w SZO”. Jeśli umowa ma wgrany plik PDF, do podpisu pójdzie ten plik. '
                    . 'Jeśli nie ma, system przygotuje wydruk z danych umowy. Sprawdź tytuł, który zobaczą podpisujący, i w razie potrzeby dopisz krótką wiadomość.</p>'),
                $step('Kto podpisuje', '<p>Pierwsza osoba to druga strona umowy. Jej imię, e-mail i telefon wpisują się z umowy. Druga to Ty, jako podpis za Fundację.</p>'
                    . '<p>Kolejność decyduje, kto dostaje link pierwszy. Osoby z tym samym numerem podpisują w tym samym czasie. Osoba z wyższym numerem dostanie link, '
                    . 'gdy podpiszą wszystkie wcześniejsze. Przycisk „Dodaj osobę” dodaje kolejnego podpisującego, a „Dodaj mnie” wpisuje Ciebie.</p>'
                    . '<p>Kod przychodzi e-mailem. SMS da się wybrać przy osobie tylko wyjątkowo, gdy administrator włączy kody SMS w ' . $panel . '.</p>'),
                $step('Wysyłka', '<p>Kliknij „Wyślij do podpisu”. Osoby z pierwszej kolejności od razu dostają e-mail z linkiem. Link jest ważny tyle dni, ile wpiszesz w polu „Link ważny (dni)”, domyślnie 14.</p>'),
                $step('Śledzenie', '<p>Na stronie dokumentu w ' . $panel . ' widzisz, kto otworzył dokument, kto podpisał i kiedy. Jeśli ktoś zgubił wiadomość, kliknij przy nim „Wyślij ponownie”. '
                    . 'Stary link przestaje wtedy działać. Gdy trzeba coś zmienić w treści, kliknij „Anuluj podpisywanie” i wyślij dokument jeszcze raz.</p>'
                    . '<p>Jeśli sam jesteś na liście podpisujących, przycisk „Podpisz teraz” otworzy Twój podpis bez czekania na e-mail.</p>'),
                $step('Po podpisach', '<p>Gdy podpiszą wszyscy, system dokleja do PDF kartę podpisów i opatruje plik pieczęcią Fundacji. Każda osoba dostaje e-mailem swój egzemplarz. '
                    . 'Przy umowie podpisany plik trafia do karty umowy jako plik potwierdzenia, a w historii umowy pojawia się wpis.</p>'),
            ]],

            $box('warn', '<p>Po wysłaniu treść dokumentu jest zamrożona. Podpis dotyczy dokładnie tego pliku. Poprawka w umowie oznacza anulowanie i nową wysyłkę.</p>'),
            $box('info', '<p>Formy dokumentowej nie używaj tam, gdzie prawo wymaga formy pisemnej albo podpisu kwalifikowanego, na przykład przy umowie o pracę. '
                . 'W razie wątpliwości zapytaj przez ' . $hd . '.</p>'),
        ]],

        'jak-podpisac' => ['Dostałem prośbę o podpis: jak podpisać dokument',
            'jak podpisać, prośba o podpis, link do podpisu, kod sms, kod e-mail, nie dostałem kodu, link nieważny, odrzuć dokument, podpisuję, przeczytaj i podpisz, '
            . 'forma dokumentowa, umowa, wolontariusz, uczestnik, kursant, rodzic', [
            $t('<p>Prośba o podpis przychodzi e-mailem z tematem „Prośba o podpisanie dokumentu”. Nie potrzebujesz konta w SZO ani żadnego programu. '
                . 'Wystarczy przeglądarka i telefon albo skrzynka e-mail, na które przyjdzie kod.</p>'),

            ['type' => 'wizard', 'title' => 'Podpis krok po kroku', 'intro' => '', 'steps' => [
                $step('Otwórz link', '<p>Kliknij w wiadomości przycisk „Przeczytaj i podpisz”. Otworzy się strona z dokumentem. Możesz go też otworzyć w nowej karcie albo pobrać jako PDF.</p>'),
                $step('Przeczytaj', '<p>Przeczytaj cały dokument. Na dole strony widać listę osób, które go podpisują, i stan ich podpisów.</p>'),
                $step('Kod', '<p>Kliknij „Wyślij kod”. Kod ma 6 cyfr, przychodzi e-mailem i jest ważny 10 minut.</p>'),
                $step('Podpis', '<p>Zaznacz pole z oświadczeniem, że znasz treść dokumentu, wpisz kod i kliknij „Podpisuję”. Gotowe. '
                    . 'Gdy podpiszą wszyscy, dostaniesz e-mailem podpisany dokument. Zachowaj go, to Twój egzemplarz.</p>'),
            ]],

            $t('<p>Jeśli w umowie są błędne dane Beneficjenta, kliknij „Koryguj” w panelu po prawej, popraw je i zapisz. Powstanie nowa wersja dokumentu: '
                . 'złożone już podpisy stracą ważność, a wszyscy dostaną nowe zaproszenia. Korekta trafia do historii dokumentu z imieniem osoby i datą.</p>'
                . '<p>Jeśli nie zgadzasz się z treścią, rozwiń „Odrzuć dokument” w panelu po prawej, napisz krótko dlaczego i kliknij „Odrzuć dokument”. Osoba wysyłająca dostanie Twoje uzasadnienie.</p>'
                . '<p>Gdy kod nie przychodzi, po minucie kliknij „Nie dostałem(-am) kodu, wyślij ponownie”. Sprawdź też folder spam. '
                . 'Komunikat „Ten link jest nieważny” znaczy zwykle, że dostałeś nowszy link albo dokument został anulowany. Otwórz najnowszą wiadomość.</p>'),
            $box('warn', '<p>Nikt z Fundacji nie zapyta Cię o kod przez telefon ani e-mail. Kod wpisujesz tylko na stronie dokumentu. Jeśli nie spodziewasz się prośby o podpis, zignoruj wiadomość.</p>'),
        ]],

        'umowa-weryfikacja' => ['Umowa o weryfikację ulg i uprawnień: wysyłka, podpis i upoważnienia',
            'weryfikacja ulg i uprawnień, weryfikacja uprawnień, umowa o weryfikację, wu, numer wu, oferty zniżkowe, oprogramowanie, goodstack, techsoup, beneficjent, '
            . 'małoletni, rodzic, opiekun prawny, wariant a, wariant b, zestawienie dostępów, upoważnienie, osoba upoważniona, odwołanie upoważnienia, rejestr umów, ru', [
            $t('<p>Umowa o weryfikację uprawnienia i dostęp do ofert zniżkowych na oprogramowanie ma w SZO własną listę: menu Umowy, pozycja '
                . '<a href="' . $app . '/umowy-weryfikacja">Weryfikacja ulg i uprawnień</a>. Treść umowy przygotowujesz w kreatorze umów, a podpis idzie przez Podpis w SZO.</p>'),

            ['type' => 'wizard', 'title' => 'Od kreatora do podpisanej umowy', 'intro' => '', 'steps' => [
                $step('Nowa umowa', '<p>Na liście kliknij „Nowa umowa”. Otworzy się kreator z wzorem tej umowy.</p>'),
                $step('Strona umowy', '<p>Wybierz wariant. Wariant A to pełnoletni Beneficjent, który podpisuje sam. Wariant B to rodzic albo opiekun prawny małoletniego Beneficjenta. '
                    . 'Kreator pokaże pola dla wybranego wariantu i zaznaczy go w treści umowy. Przy wariancie B wpisz też dane Beneficjenta.</p>'),
                $step('Podpisujący', '<p>W kroku „Kto podpisuje” dodaj Stronę Umowy przyciskiem „Dodaj drugą stronę z pól umowy”, a siebie przyciskiem „Dodaj mnie”. '
                    . 'Strona dostanie link jako pierwsza, Ty po niej.</p>'),
                $step('Wysyłka', '<p>Kliknij „Zapisz i wyślij do podpisu”. System nada numer WU i numer w Rejestrze Umów, wpisze numer do treści PDF i wyśle zaproszenie.</p>'),
                $step('Po podpisie', '<p>Status umowy na liście i w Rejestrze Umów zmienia się sam: podpisana, anulowana albo wygasła. '
                    . 'Po podpisie system wystawia zestawienie dostępów i danych z umowy z pieczęcią i wysyła je e-mailem Stronie Umowy.</p>'),
            ]],

            $t('<p>W karcie podpisanej umowy dodasz upoważnienie, jeśli Strona chce, żeby w sprawach umowy kontaktowała się z nami inna osoba. '
                . 'Rozwiń „Dodaj upoważnienie”, wpisz dane osoby, zaznacz zakres i kliknij „Wyślij Stronie do podpisu”. Upoważnienie działa dopiero po podpisie Strony. '
                . 'Odwołanie robisz w tej samej karcie na prośbę Strony, z krótką notatką, kiedy i jak o nie poprosiła. Po każdej zmianie upoważnień Strona dostaje nowe zestawienie.</p>'
                . '<p>Błędne dane Beneficjenta poprawisz w trakcie podpisywania przyciskiem „Koryguj dane” na stronie dokumentu w Podpisie dokumentów. Może to zrobić też każda osoba podpisująca '
                . 'na swojej stronie podpisu. Po korekcie wcześniejsze podpisy tracą ważność, zaproszenia idą od nowa, a w karcie umowy widać historię korekt: kto, kiedy i co zmienił.</p>'
                . '<p>Jeśli umowa została anulowana albo wygasła, w karcie jest przycisk „Popraw i wyślij ponownie”, który otwiera kreator z danymi poprzedniej wersji.</p>'),
        ]],

        'sprawdz-podpisany-dokument' => ['Jak sprawdzić podpisany dokument',
            'weryfikacja, sprawdź dokument, numer weryfikacyjny, karta podpisów, pieczęć, pieczęć systemowa, certyfikat, sha-256, skrót pliku, adobe reader, panel podpisów, koryguj, korekta danych, '
            . 'niezaufany wystawca, issuer not trusted, czy dokument był zmieniany', [
            $t('<p>Na ostatniej stronie podpisanego PDF jest karta podpisów. Znajdziesz na niej osoby, które podpisały, czas każdego podpisu i numer weryfikacyjny, na przykład ABCDE-12345.</p>'
                . '<p>Numer wpisz na stronie ' . $wer . '. Zobaczysz tam stan dokumentu, osoby i daty podpisów oraz informację, czy dziennik zdarzeń jest spójny. '
                . 'Możesz też wkleić skrót SHA-256 swojego pliku. Strona powie, czy plik zgadza się z dokumentem zapisanym w SZO.</p>'),
            $t('<p>Pieczęć Fundacji zobaczysz w czytniku PDF, na przykład w Adobe Acrobat Reader, w panelu podpisów. Jeśli ktoś zmienił plik po podpisaniu, czytnik pokaże, że podpis jest nieważny.</p>'),
            $box('info', '<p>Czytnik może napisać, że wystawca certyfikatu nie jest zaufany. To znaczy tylko, że pieczęć wystawiła sama Fundacja, a nie zewnętrzne centrum certyfikacji. '
                . 'Ważne jest, czy podpis jest prawidłowy i czy dokument nie był zmieniany.</p>'),
        ]],
    ];
}
