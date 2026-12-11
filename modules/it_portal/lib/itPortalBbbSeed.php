<?php
/**
 * modules/it_portal/lib/itPortalBbbSeed.php — usługa „BigBlueButton” w Portalu Usług IT (/uslugi-it/uslugi/bigbluebutton):
 * zajęcia online TI w BBB obok Zooma (polecenie 2026-12-11 „dopisz artykuł w /uslugi-it o zajęciach w BBB”).
 * Odbiorcy: Pracownik, Wolontariusz, Kursant, IT. Tekst prostym językiem (skill humanizer).
 *
 * Źródła faktów: modules/ti_bbb (view/public/join.php: imię i nazwisko, „Dołącz”, „Prowadzący jeszcze nie rozpoczął zajęć”,
 * „Spróbuj ponownie”, link nieaktualny; BbbController: wejście prowadzącego jako moderator, konwersja z podglądem i potwierdzeniem;
 * TiBbb: stały pokój grupy, bez nagrywania, powrót na Zoom przywraca poprzedni link, osobne e-maile do kursanta, opiekuna i prowadzącego),
 * karty30/ti/dydaktyk/kurs.php (karta „Platforma zajęć online”), _tab_lekcje.php (przycisk przeniesienia przy lekcji).
 * Używa migracja '2026-12_it_portal_bbb'; zrzuty ekranu i artykuły „Skróty klawiszowe” oraz „Greenlight” — migracja '2026-12_it_portal_bbb_zrzuty'
 * (polecenie 2026-12-11 „przygotuj ze screenami instrukcje”, „skróty klawiszowe dla czytników”). Zrzuty w lib/img/bbb-*.jpg
 * (bbb.feer.org.pl, testowe spotkanie, przeglądarka bez okna); skróty odczytane z okna Ustawienia → Keyboard shortcuts (BBB 4.0.7).
 */
require_once __DIR__ . '/itPortalCloudSeed.php';

function itPortalBbbApply(string $app): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $rep = ['category' => '', 'created' => [], 'updated' => []];
    $intro = itPortalSanitizeHtml(itPortalBbbIntro($app));
    $aud = array_column(itPortalAudiences(), 'id', 'name');
    $audIds = array_values(array_filter(array_map(fn($n) => (int)($aud[$n] ?? 0), ['Pracownik', 'Wolontariusz', 'Kursant', 'IT'])));

    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'bigbluebutton'");
    if ($cat) {
        $catId = (int)$cat['id'];
        $rep['category'] = 'wstęp nadpisany';
        db_exec("UPDATE itp_categories SET intro_html = ?, intro_blocks = '', intro_plain = ?, audiences = ?, is_active = 1, updated_at = datetime('now') WHERE id = ?",
                [$intro, itPortalPlain($intro), json_encode($audIds), $catId]);
    } else {
        $rep['category'] = 'usługa utworzona';
        $catId = itPortalCategorySave(['name' => 'BigBlueButton', 'slug' => 'bigbluebutton', 'icon' => 'graduation', 'sort_order' => 65, 'is_active' => 1,
            'audiences' => $audIds, 'intro_html' => $intro]);
    }

    $i = 0;
    foreach (itPortalBbbArticles($app) as $slug => [$title, $keywords, $blocks, $pinned]) {
        $old = db_one("SELECT id FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $rep[$old ? 'updated' : 'created'][] = "bigbluebutton/{$slug}: {$title}";
        itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => $pinned ? 1 : 0,
            'sort_order' => (++$i) * 10], $old ? (int)$old['id'] : 0);
    }
    return $rep;
}

function itPortalBbbIntro(string $app): string {
    $u = $app . '/uslugi-it/uslugi/bigbluebutton/';
    return '<p>BigBlueButton (w skrócie BBB) to druga platforma zajęć online w Fundacji, obok Zooma. Działa w przeglądarce, więc nie trzeba niczego instalować. '
         . 'Grupa może mieć zajęcia na Zoomie albo w BBB, a pojedynczą lekcję da się przenieść na drugą platformę.</p>'
         . '<p>Uczestnik zajęć zaczyna od artykułu <a href="' . $u . 'dolaczanie">Jak dołączyć do zajęć w BBB</a>. '
         . 'Prowadzący zajrzy do <a href="' . $u . 'prowadzenie">Jak poprowadzić zajęcia w BBB</a>, a kierownik do <a href="' . $u . 'zmiana-platformy">Przeniesienie zajęć z Zooma do BBB i z powrotem</a>.</p>';
}

/** @return array<string, array{0:string,1:string,2:array,3:bool}> */
function itPortalBbbArticles(string $app): array {
    $kursant = $app . '/karty30/ti/kursant/index.php';
    $dyd     = $app . '/karty30/ti/dydaktyk/index.php';
    $lekcje  = $dyd . '?tab=lekcje';
    $hd      = $app . '/helpdesk/new.php';
    $step    = static fn(string $t, string $h, array $img = []): array => ['title' => $t, 'html' => $h, 'images' => $img];
    $shot    = static fn(string $f, string $alt, string $cap = ''): array => itPortalCloudShot($f, $alt, $cap);
    $u       = $app . '/uslugi-it/uslugi/bigbluebutton/';

    return [
        'dolaczanie' => ['Jak dołączyć do zajęć w BBB',
            'bbb, bigbluebutton, big blue button, zajęcia online, dołącz, dołączyć, link do zajęć, kursant, uczestnik, mikrofon, kamera, przeglądarka, prowadzący jeszcze nie rozpoczął, spróbuj ponownie, link nieaktualny, telefon, zoom', [
            ['type' => 'text', 'html' => '<p>Zajęcia w BBB otwierasz w przeglądarce. Nie zakładasz konta i nie instalujesz programu. '
                . 'Link do zajęć jest przy każdej lekcji w <a href="' . $kursant . '">panelu kursanta</a>. Dostajesz go też e-mailem, gdy grupa przechodzi z Zooma do BBB.</p>'
                . '<p>Grupa ma jeden stały link do wszystkich zajęć. Możesz go zapisać w zakładkach przeglądarki.</p>'],
            ['type' => 'wizard', 'title' => 'Dołączanie krok po kroku', 'intro' => '<p>Wejdź kilka minut przed zajęciami. Przydadzą się słuchawki z mikrofonem.</p>', 'steps' => [
                $step('Otwórz link do zajęć', '<p>Kliknij link przy lekcji w panelu kursanta albo w e-mailu. Otworzy się strona z nazwą grupy.</p>'),
                $step('Wpisz imię i nazwisko', '<p>Tak zobaczą Cię prowadzący i inni uczestnicy. Potem kliknij „Dołącz”.</p>',
                    $shot('bbb-01-wejscie.jpg', 'Strona Zajęcia online z nazwą grupy, polem Imię i nazwisko i niebieskim przyciskiem Dołącz')),
                $step('Zaczekaj na prowadzącego', '<p>Jeśli zobaczysz komunikat „Prowadzący jeszcze nie rozpoczął zajęć”, odczekaj chwilę i kliknij „Spróbuj ponownie”. Wpisane imię zostaje.</p>',
                    $shot('bbb-02-czekaj.jpg', 'Żółta ramka z napisem Prowadzący jeszcze nie rozpoczął zajęć i przycisk Spróbuj ponownie')),
                $step('Włącz dźwięk', '<p>Przeglądarka zapyta o dostęp do mikrofonu i kamery. Zezwól na niego, inaczej nikt Cię nie usłyszy. '
                    . 'Potem BBB pokaże okno „Wybierz ustawienia dźwięku”. Sprawdź, czy wybrany jest właściwy mikrofon i głośniki, i kliknij „Dołącz dźwięk”.</p>',
                    $shot('bbb-03-audio.jpg', 'Okno Wybierz ustawienia dźwięku: listy Mikrofon i Głośniki, pasek Głośność, przyciski Cancel i Dołącz dźwięk')),
                $step('Jesteś na zajęciach', '<p>Na dole ekranu są przyciski mikrofonu, kamery, udostępniania ekranu, reakcji i podniesienia ręki. '
                    . 'Po lewej otwierasz listę uczestników i czat. Czerwony przycisk w prawym górnym rogu to wyjście z zajęć.</p>',
                    $shot('bbb-04-sala.jpg', 'Sala zajęć BBB: po lewej pasek z ikonami i panel Wiadomości, w środku prezentacja, na dole przyciski mikrofonu, kamery, ekranu, reakcji i ręki, w prawym górnym rogu czerwony przycisk wyjścia')),
            ]],
            ['type' => 'text', 'html' => '<h2>Telefon i tablet</h2>'
                . '<p>BBB działa też w przeglądarce telefonu. Na Androidzie użyj Chrome, na iPhonie i iPadzie Safari. Wygodniej jest jednak na komputerze, zwłaszcza gdy prowadzący pokazuje ekran.</p>'
                . '<h2>Gdy coś nie działa</h2><ul>'
                . '<li>Nie słychać Cię: kliknij ikonę kłódki obok adresu strony i zezwól na mikrofon, a potem odśwież stronę.</li>'
                . '<li>Strona mówi, że link jest nieaktualny: otwórz zajęcia z panelu kursanta, bo grupa mogła dostać nowy link.</li>'
                . '<li>Obraz się zacina: wyłącz kamerę i zamknij inne karty z filmami. Dźwięk zwykle działa dalej.</li>'
                . '<li>Najlepiej działa Chrome, Edge albo Firefox w aktualnej wersji.</li></ul>'
                . '<p>Gdy nic nie pomaga, napisz do prowadzącego albo przez zakładkę Pomoc w panelu kursanta.</p>'
                . '<p>Korzystasz z czytnika ekranu albo samej klawiatury? Zajrzyj do artykułu <a href="' . $u . 'skroty-klawiszowe">Skróty klawiszowe i czytniki ekranu w BBB</a>.</p>'],
        ], true],

        'prowadzenie' => ['Jak poprowadzić zajęcia w BBB',
            'bbb, bigbluebutton, prowadzący, moderator, rozpocznij zajęcia, otwórz pokój, panel dydaktyka, zajęcia online, link, pokój grupy, nagrywanie, zakończ spotkanie, czytnik ekranu, nvda, voiceover, prelegent, wyznacz na prelegenta, dźwięk systemu', [
            ['type' => 'text', 'html' => '<p>Każda grupa w BBB ma stały pokój. Kursanci wchodzą do niego z linku przy lekcji, a Ty otwierasz go z panelu dydaktyka. '
                . 'Dopóki nie wejdziesz, kursanci widzą prośbę, żeby chwilę poczekać.</p>'],
            ['type' => 'wizard', 'title' => 'Rozpoczęcie zajęć', 'intro' => '', 'steps' => [
                $step('Zaloguj się do panelu dydaktyka', '<p>Otwórz <a href="' . $lekcje . '">zakładkę Lekcje</a> w panelu dydaktyka.</p>'),
                $step('Kliknij ikonę kamery przy lekcji', '<p>Przy zajęciach w BBB ikona kamery otwiera pokój grupy w nowej karcie. Wchodzisz jako prowadzący, czyli moderator. '
                    . 'Ten sam link jest w e-mailu „Zmiana platformy zajęć online”, pod przyciskiem „Rozpocznij zajęcia w BBB”.</p>'),
                $step('Włącz dźwięk i obraz', '<p>Zezwól przeglądarce na mikrofon i kamerę. Kursanci mogą już dołączać.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Dobrze wiedzieć</h2><ul>'
                . '<li>Nie przekazuj kursantom linku z panelu dydaktyka. Działa tylko po zalogowaniu do panelu. Kursanci mają swój link przy lekcji.</li>'
                . '<li>Jako moderator możesz wyciszać uczestników, udostępniać ekran i prezentację oraz nadać komuś prawa prezentera.</li>'
                . '<li>Zajęcia nie są nagrywane.</li>'
                . '<li>Po zajęciach zakończ spotkanie z menu BBB. Wtedy pokój zamyka się dla wszystkich.</li>'
                . '<li>Obecność wpisujesz w panelu dydaktyka tak samo jak przy Zoomie.</li></ul>'
                . '<p>Kierownik otworzy pokój także z karty grupy, przyciskiem „Otwórz pokój jako prowadzący”.</p>'],
            ['type' => 'text', 'html' => '<h2>Gdy chcesz słyszeć czytnik ekranu uczestnika</h2>'
                . '<p>Na przykład na lekcji obsługi NVDA albo VoiceOver. BBB przenosi głos z mikrofonu, a nie dźwięki z komputera uczestnika. '
                . 'Mowę czytnika usłyszysz tylko wtedy, gdy uczestnik ustawi to u siebie. Wyślij mu przed zajęciami link do artykułu '
                . '<a href="' . $u . 'dzwiek-czytnika">Jak sprawić, żeby uczestnicy słyszeli Twój czytnik ekranu</a>.</p>'
                . '<p>To, co robisz Ty, zależy od komputera uczestnika:</p><ul>'
                . '<li>Windows: uczestnik udostępnia cały ekran z dźwiękiem systemu, więc potrzebuje roli prelegenta. Na liście uczestników kliknij jego nazwisko i wybierz „Wyznacz na prelegenta”. '
                . 'Usłyszysz wtedy wszystkie dźwięki z jego komputera, nie tylko czytnik. Po pokazie wyznacz na prelegenta z powrotem siebie.</li>'
                . '<li>Mac: uczestnik ustawia u siebie wirtualny kabel BlackHole, a mowa czytnika idzie razem z jego mikrofonem. Ty nic nie zmieniasz, wystarczy, że uczestnik ma włączony mikrofon.</li>'
                . '<li>Bez ustawień: uczestnik zdejmuje słuchawki i mówi przy głośnikach. Czytnik będzie słychać cicho i niewyraźnie, ale na krótki pokaz wystarczy.</li></ul>'
                . '<p>Najlepiej sprawdźcie to razem kilka minut przed zajęciami.</p>'],
        ], false],

        'skroty-klawiszowe' => ['Skróty klawiszowe i czytniki ekranu w BBB',
            'bbb, bigbluebutton, skróty klawiszowe, skrót, klawiatura, czytnik ekranu, nvda, jaws, voiceover, niewidomy, słabowidzący, dostępność, wcag, accesskey, wycisz, mikrofon, podnieś rękę, czat', [
            ['type' => 'text', 'html' => '<p>BBB da się obsłużyć samą klawiaturą i z czytnikiem ekranu, na przykład NVDA, JAWS albo VoiceOver. '
                . 'Przyciski mają opisy, a najważniejsze funkcje mają skróty klawiszowe.</p>'
                . '<p>Pełną listę skrótów zobaczysz w BBB: kliknij koło zębate w lewym dolnym rogu (Ustawienia) i wybierz „Keyboard shortcuts”. '
                . 'Lista ma trzy części: Ogólne, Prezentacja i Wspólna tablica.</p>'],
            ...$shot('bbb-05-skroty.jpg', 'Okno Ustawienia, zakładka Keyboard shortcuts, część Ogólne: tabela Funkcja i Skrót, na przykład Dołącz dźwięk Control + Option + J',
                'Lista skrótów na komputerze Mac. Na Windowsie zamiast Control + Option naciskasz Alt.'),
            ['type' => 'text', 'html' => '<h2>Jak naciskać skróty</h2>'
                . '<p>Każdy skrót to klawisz modyfikujący i litera. Modyfikator zależy od systemu i przeglądarki:</p><ul>'
                . '<li>Windows, Chrome albo Edge: Alt i litera, na przykład Alt+M.</li>'
                . '<li>Windows, Firefox: Alt, Shift i litera, na przykład Alt+Shift+M.</li>'
                . '<li>Mac, każda przeglądarka: Control, Option i litera, na przykład Control+Option+M.</li></ul>'
                . '<h2>Najważniejsze skróty</h2><ul>'
                . '<li>M: wyciszenie i włączenie mikrofonu.</li>'
                . '<li>J: dołączenie do dźwięku.</li>'
                . '<li>L: odłączenie dźwięku.</li>'
                . '<li>R: podniesienie i opuszczenie ręki.</li>'
                . '<li>U: lista uczestników.</li>'
                . '<li>P: czat publiczny (lista uczestników musi być otwarta).</li>'
                . '<li>H: ukrycie czatu prywatnego, G: zamknięcie czatu prywatnego.</li>'
                . '<li>A: menu akcji.</li>'
                . '<li>O: ustawienia.</li>'
                . '<li>X: menu wyjścia z zajęć.</li></ul>'
                . '<p>Podczas prezentacji prowadzący przechodzi do następnego slajdu strzałką w prawo, a do poprzedniego strzałką w lewo.</p>'],
            ['type' => 'text', 'html' => '<h2>Wskazówki dla czytnika ekranu</h2><ul>'
                . '<li>Na stronie dołączania jest jedno pole „Imię i nazwisko” i przycisk „Dołącz”. Strona nie wymaga logowania.</li>'
                . '<li>W NVDA i JAWS skróty BBB działają też w trybie przeglądania. Jeśli któryś nie reaguje, przełącz czytnik w tryb formularza (NVDA+Spacja) i spróbuj ponownie.</li>'
                . '<li>Klawiszem Tab przechodzisz między przyciskami na dole ekranu: mikrofon, kamera, udostępnianie ekranu, reakcje i ręka. Czytnik odczyta stan przycisku, na przykład czy mikrofon jest wyciszony.</li>'
                . '<li>Nowe wiadomości na czacie BBB ogłasza jako powiadomienia. Czat otworzysz skrótem P.</li>'
                . '<li>Treść slajdów czytnik odczyta między znacznikami „Początek zawartości slajdu” i „Koniec zawartości slajdu”, jeśli prezentacja ma tekst (PDF z tekstem, nie skan).</li>'
                . '<li>W Ustawieniach, w zakładce Aplikacja, powiększysz czcionkę przyciskami „Zwiększ rozmiar czcionki” i „Zmniejsz rozmiar czcionki”.</li></ul>'
                . '<p>Prowadzący: jeśli w grupie jest osoba z czytnikiem ekranu, wgrywaj prezentacje jako PDF z tekstem i czytaj na głos to, co pokazujesz na tablicy.</p>'
                . '<p>Chcesz, żeby uczestnicy słyszeli Twój czytnik ekranu, na przykład na lekcji obsługi NVDA? Zobacz artykuł <a href="' . $u . 'dzwiek-czytnika">Jak sprawić, żeby uczestnicy słyszeli Twój czytnik ekranu</a>.</p>'],
        ], false],

        'dzwiek-czytnika' => ['Jak sprawić, żeby uczestnicy słyszeli Twój czytnik ekranu',
            'bbb, bigbluebutton, czytnik ekranu, nvda, jaws, voiceover, dźwięk, dźwięk systemu, udostępnianie ekranu, udostępnij dźwięk, blackhole, wirtualny kabel, mowa czytnika, pokaz, nauka czytnika, niewidomy', [
            ['type' => 'text', 'html' => '<p>Mikrofon w BBB przenosi Twój głos, a nie dźwięki z komputera. Gdy uczysz obsługi czytnika ekranu albo pokazujesz, jak brzmi strona w NVDA czy VoiceOver, '
                . 'uczestnicy domyślnie tego nie usłyszą. Poniżej są trzy sposoby, od najprostszego.</p>'],
            ['type' => 'text', 'html' => '<h2>Sposób 1. Głośniki zamiast słuchawek</h2>'
                . '<p>Zdejmij słuchawki i włącz głośniki. Mikrofon złapie mowę czytnika razem z Twoim głosem. Działa od razu na każdym komputerze.</p>'
                . '<p>Jakość jest słaba: mowa czytnika brzmi ciszej i czasem BBB ucina ją jako szum. Pomaga wolniejsza mowa czytnika i głośniki ustawione blisko mikrofonu. '
                . 'Na krótki pokaz to wystarczy, na całe zajęcia lepszy jest sposób 2 albo 3.</p>'],
            ['type' => 'text', 'html' => '<h2>Sposób 2. Windows: udostępnij ekran z dźwiękiem systemu</h2>'
                . '<p>Ten sposób działa w Chrome i Edge na Windowsie. Uczestnicy słyszą wtedy wszystko, co gra komputer, także NVDA albo JAWS.</p><ol>'
                . '<li>W BBB kliknij przycisk „Udostępnij ekran” na dolnym pasku. Udostępniać ekran może tylko prelegent. Jeśli nie widzisz tego przycisku, poproś prowadzącego, żeby wyznaczył Cię na prelegenta.</li>'
                . '<li>W oknie przeglądarki wybierz kartę „Cały ekran”.</li>'
                . '<li>Zaznacz pole „Udostępnij też dźwięk systemu” w lewym dolnym rogu okna.</li>'
                . '<li>Kliknij „Udostępnij”.</li></ol>'
                . '<p>Pole z dźwiękiem pojawia się tylko przy całym ekranie. Przy udostępnianiu jednego okna dźwięku nie ma. '
                . 'Gdy skończysz pokaz, zatrzymaj udostępnianie, a dźwięk systemu wyłączy się razem z nim.</p>'
                . '<p>Na Macu Chrome nie przenosi dźwięku całego systemu, tylko dźwięk jednej karty przeglądarki. Mowy VoiceOver w ten sposób nie udostępnisz, więc użyj sposobu 3.</p>'],
            ['type' => 'text', 'html' => '<h2>Sposób 3. Mac: wirtualny kabel audio BlackHole</h2>'
                . '<p>BlackHole to bezpłatny program, który tworzy wirtualne urządzenie dźwiękowe. Kierujesz do niego mowę VoiceOver, a BBB bierze ją jako część mikrofonu. '
                . 'Instalację na komputerze służbowym uzgodnij z IT przez Helpdesk.</p><ol>'
                . '<li>Pobierz instalator <a href="https://existential.audio/downloads/BlackHole2ch-0.7.1.pkg">BlackHole 2ch (wersja 0.7.1, plik .pkg, 100 KB)</a> ze strony autora. '
                . 'Otwórz pobrany plik i przejdź przez kolejne kroki instalatora. Gdy system poprosi o hasło, wpisz hasło do swojego Maca. Potem uruchom ponownie komputer.</li>'
                . '<li>Otwórz program „Konfiguracja audio MIDI” (znajdziesz go w Spotlight). Kliknij plus w lewym dolnym rogu i wybierz „Utwórz urządzenie z wieloma wyjściami”. '
                . 'Zaznacz w nim swoje słuchawki i BlackHole 2ch.</li>'
                . '<li>W Ustawieniach systemowych, w części Dźwięk, ustaw to urządzenie z wieloma wyjściami jako wyjście. VoiceOver słyszysz dalej w słuchawkach, a jego kopia trafia do BlackHole.</li>'
                . '<li>W Konfiguracji audio MIDI kliknij plus jeszcze raz i wybierz „Utwórz urządzenie zagregowane”. Zaznacz w nim swój mikrofon i BlackHole 2ch.</li>'
                . '<li>W BBB otwórz ustawienia dźwięku (strzałka przy przycisku mikrofonu). Jako mikrofon wybierz urządzenie zagregowane, a jako głośniki wybierz bezpośrednio swoje słuchawki.</li></ol>'
                . '<p>Ostatni krok jest ważny. Gdyby głosy uczestników też szły do BlackHole, wracałyby do nich jako echo. '
                . 'Po zajęciach przywróć w Ustawieniach systemowych zwykłe wyjście dźwięku.</p>'],
            ['type' => 'text', 'html' => '<h2>Sprawdź przed zajęciami</h2>'
                . '<p>Załóż w <a href="https://bbb.feer.org.pl/">Greenlight</a> własną salę, wejdź do niej z komputera i z telefonu, a na telefonie posłuchaj, jak brzmi czytnik. '
                . 'Gdy coś nie działa, <a href="' . $hd . '">zgłoś to w Helpdesku</a>.</p>'],
        ], false],

        'greenlight' => ['Moje sale BBB (Greenlight) dla prowadzących',
            'bbb, bigbluebutton, greenlight, moje sale, własna sala, pokój, spotkanie, prowadzący, logowanie, feer sso, logto, zatwierdzenie konta, konsultacje, zebranie', [
            ['type' => 'text', 'html' => '<p>Zajęcia grup prowadzisz z panelu dydaktyka. Gdy potrzebujesz własnej sali, na przykład na konsultacje albo zebranie, użyj Greenlight pod adresem '
                . '<a href="https://bbb.feer.org.pl/">bbb.feer.org.pl</a>. Link „Moje sale BBB (Greenlight)” jest też w menu panelu dydaktyka, w części Zasoby.</p>'],
            ['type' => 'wizard', 'title' => 'Pierwsze logowanie', 'intro' => '', 'steps' => [
                $step('Otwórz bbb.feer.org.pl', '<p>Kliknij przycisk w prawym górnym rogu. Przy pierwszej wizycie nazywa się „Zarejestruj się”, potem „Zaloguj się”. Obie drogi prowadzą do logowania FEER SSO.</p>',
                    $shot('bbb-07-greenlight.jpg', 'Strona startowa Greenlight: logo BigBlueButton, napis Witaj w BigBlueButton i przycisk w prawym górnym rogu')),
                $step('Zaloguj się kontem FEER', '<p>Otworzy się logowanie FEER SSO. Wpisz ten sam e-mail i hasło, którymi logujesz się do chmury plików.</p>'),
                $step('Poczekaj na zatwierdzenie', '<p>Konta prowadzących TI zatwierdzają się same w ciągu kilku minut. Inne konta zatwierdza administrator. '
                    . 'Gdy po godzinie nadal nie masz dostępu, <a href="' . $hd . '">zgłoś to w Helpdesku</a>.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Własna sala</h2>'
                . '<p>Po zalogowaniu kliknij „+ Nowy Pokój”, wpisz nazwę i kliknij „Utwórz Pokój”. Potem otwórz pokój i kliknij „Rozpocznij Spotkanie”. Link do sali skopiujesz z karty pokoju i wyślesz uczestnikom. '
                . 'Uczestnicy nie potrzebują konta.</p>'
                . '<p>Sal z Greenlight nie używaj do zajęć grup TI. Obecność z BBB liczy się tylko w pokojach grup otwieranych z panelu dydaktyka.</p>'],
        ], false],

        'zmiana-platformy' => ['Przeniesienie zajęć z Zooma do BBB i z powrotem',
            'bbb, bigbluebutton, zoom, zmiana platformy, przenieś, przeniesienie, konwersja, grupa, lekcja, platforma zajęć online, powiadomienia, e-mail, kierownik, prowadzący, zajętość zoom, zdalna bigbluebutton', [
            ['type' => 'text', 'html' => '<p>Zajęcia przenosisz na drugą platformę na dwa sposoby: jedną lekcję albo całą grupę. '
                . 'Zmiana dotyczy tylko przyszłych zajęć online. Terminy i godziny zostają, a zajęcia odbyte, odwołane i stacjonarne się nie zmieniają.</p>'],
            ['type' => 'text', 'html' => '<h2>Jedna lekcja</h2>'
                . '<p>W <a href="' . $lekcje . '">zakładce Lekcje</a> przy przyszłej lekcji na Zoomie albo w BBB jest przycisk ze strzałkami i nazwą platformy docelowej. '
                . 'Może go użyć prowadzący przy swoich lekcjach.</p>'
                . '<h2>Cała grupa</h2>'
                . '<p>Kierownik otwiera kartę grupy i w sekcji „Platforma zajęć online” klika „Przenieś grupę na BigBlueButton” albo „Przenieś grupę na Zoom”. '
                . 'Zmienia się wtedy stały link grupy i wszystkie przyszłe zajęcia online.</p>'],
            ['type' => 'wizard', 'title' => 'Podgląd i potwierdzenie', 'intro' => '<p>Przed zmianą zobaczysz podgląd. Nic się nie zapisze, dopóki nie potwierdzisz.</p>', 'steps' => [
                $step('Sprawdź listę zajęć', '<p>Podgląd pokazuje, które zajęcia zmienią platformę i jaki będzie nowy link.</p>'),
                $step('Sprawdź pominięte', '<p>Przy przejściu na Zoom system pomija lekcje, w których konto Zoom jest zajęte innymi zajęciami. Powód jest przy każdej pominiętej lekcji.</p>'),
                $step('Sprawdź adresatów i treść e-maila', '<p>E-mail dostaną kursanci grupy, opiekunowie małoletnich i prowadzący, każdy osobno. Podgląd wiadomości rozwiniesz pod listą adresatów.</p>'),
                $step('Potwierdź', '<p>Zaznacz potwierdzenie i kliknij „Zmień platformę”. Jeśli nie chcesz wysyłać e-maili, odznacz „Wyślij powiadomienia e-mail”.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Powrót na Zoom</h2>'
                . '<p>Lekcja przeniesiona z BBB z powrotem na Zoom dostaje link, który miała wcześniej. Link Zoom grupy też się zachowuje. '
                . 'Gdy grupa nigdy nie miała linku Zoom, system utworzy nowy.</p>'
                . '<h2>Nowe lekcje w BBB</h2>'
                . '<p>Przy dodawaniu lekcji albo serii wybierz z listy metod pozycję z nazwą BigBlueButton. Pole linku zostaw puste, link pokoju grupy dopisze się sam.</p>'
                . '<p>Przycisków przeniesienia nie widać, gdy BBB nie jest włączony w ustawieniach panelu dydaktyka. Wtedy <a href="' . $hd . '">zgłoś sprawę w Helpdesku</a>.</p>'],
        ], false],
    ];
}
