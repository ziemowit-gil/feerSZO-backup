<?php
/**
 * modules/it_portal/lib/itPortalRustdeskSeed.php — usługa „Pomoc zdalna (RustDesk)” w Portalu Usług IT (/uslugi-it/uslugi/rustdesk):
 * własny serwer RustDesk Fundacji rd.feer.org.pl (VPS BBB, docker/bbb/rustdesk), polecenie 2026-12-11 „przygotuj instrukcje jak połączyć się
 * z BBB i rustdeskiem”. Odbiorcy: Pracownik, Wolontariusz, IT. Tekst prostym językiem (skill humanizer), bez tabel.
 *
 * Fakty: serwer ID i przekaźnik rd.feer.org.pl, porty 21115-21117/tcp i 21116/udp, klient webowy wyłączony, serwer przyjmuje tylko klientów
 * z kluczem (hbbs -k _). Klucz publiczny = /opt/rustdesk/data/id_ed25519.pub (stała RUSTDESK_KEY niżej; przy wymianie klucza zmień też tu).
 * Etykiety okna podane po polsku z angielskim odpowiednikiem w nawiasie, bo tłumaczenie RustDesk różni się między wersjami.
 * Zrzutów ekranu klienta brak: okno RustDesk pokazuje ID i hasło komputera. Używa migracja '2026-12_it_portal_rustdesk'.
 */

const ITP_RUSTDESK_HOST = 'rd.feer.org.pl';
const ITP_RUSTDESK_KEY  = 'l1oluJjC4oJGoL1vZtq8nG2apxZQnveCFJM7GgWjBtA=';

function itPortalRustdeskApply(string $app): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $rep = ['category' => '', 'created' => [], 'updated' => []];
    $intro = itPortalSanitizeHtml(itPortalRustdeskIntro($app));
    $aud = array_column(itPortalAudiences(), 'id', 'name');
    $audIds = array_values(array_filter(array_map(fn($n) => (int)($aud[$n] ?? 0), ['Pracownik', 'Wolontariusz', 'IT'])));

    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'rustdesk'");
    if ($cat) {
        $catId = (int)$cat['id'];
        $rep['category'] = 'wstęp nadpisany';
        db_exec("UPDATE itp_categories SET intro_html = ?, intro_blocks = '', intro_plain = ?, audiences = ?, is_active = 1, updated_at = datetime('now') WHERE id = ?",
                [$intro, itPortalPlain($intro), json_encode($audIds), $catId]);
    } else {
        $rep['category'] = 'usługa utworzona';
        $catId = itPortalCategorySave(['name' => 'Pomoc zdalna (RustDesk)', 'slug' => 'rustdesk', 'icon' => 'monitor', 'sort_order' => 66, 'is_active' => 1,
            'audiences' => $audIds, 'intro_html' => $intro]);
    }

    $i = 0;
    foreach (itPortalRustdeskArticles($app) as $slug => [$title, $keywords, $blocks, $pinned]) {
        $old = db_one("SELECT id FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $rep[$old ? 'updated' : 'created'][] = "rustdesk/{$slug}: {$title}";
        itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => $pinned ? 1 : 0,
            'sort_order' => (++$i) * 10], $old ? (int)$old['id'] : 0);
    }
    return $rep;
}

function itPortalRustdeskIntro(string $app): string {
    $u = $app . '/uslugi-it/uslugi/rustdesk/';
    return '<p>RustDesk to program do pomocy zdalnej. Informatyk widzi Twój ekran i może poruszać myszą, ale tylko wtedy, gdy na to pozwolisz. '
         . 'Fundacja ma własny serwer RustDesk, więc połączenie nie przechodzi przez obce serwery.</p>'
         . '<p>Zacznij od artykułu <a href="' . $u . 'konfiguracja">Instalacja i ustawienie serwera FEER</a>. '
         . 'Gdy informatyk poprosi o połączenie, zajrzyj do <a href="' . $u . 'udostepnij-ekran">Jak pozwolić na pomoc zdalną</a>.</p>';
}

/** @return array<string, array{0:string,1:string,2:array,3:bool}> */
function itPortalRustdeskArticles(string $app): array {
    $hd   = $app . '/helpdesk/new.php';
    $host = ITP_RUSTDESK_HOST;
    $key  = ITP_RUSTDESK_KEY;
    $step = static fn(string $t, string $h): array => ['title' => $t, 'html' => $h, 'images' => []];

    return [
        'konfiguracja' => ['Instalacja RustDesk i ustawienie serwera FEER',
            'rustdesk, rust desk, pomoc zdalna, zdalny pulpit, teamviewer, anydesk, instalacja, serwer id, relay, przekaźnik, klucz, rd.feer.org.pl, konfiguracja', [
            ['type' => 'text', 'html' => '<p>Program instalujesz raz. Potem wpisujesz adres serwera Fundacji i klucz. Bez klucza serwer FEER odrzuci połączenie.</p>'],
            ['type' => 'wizard', 'title' => 'Instalacja i ustawienie', 'intro' => '<p>Na komputerze służbowym instalację zrobi informatyk. Na własnym komputerze zrobisz ją sam.</p>', 'steps' => [
                $step('Pobierz program', '<p>Wejdź na <a href="https://rustdesk.com/">rustdesk.com</a> i kliknij przycisk pobierania. Wybierz wersję dla swojego systemu: Windows, macOS albo Linux. '
                    . 'Pobieraj tylko z tej strony albo z <a href="https://github.com/rustdesk/rustdesk/releases">github.com/rustdesk</a>.</p>'),
                $step('Zainstaluj', '<p>Na Windowsie uruchom pobrany plik i wybierz „Zainstaluj” (Install). Na Macu przeciągnij RustDesk do folderu Programy.</p>'),
                $step('Otwórz ustawienia sieci', '<p>W oknie RustDesk kliknij „Ustawienia” (Settings), potem „Sieć” (Network). Kliknij „Odblokuj ustawienia sieciowe” (Unlock network settings) i potwierdź hasłem komputera. '
                    . 'Potem kliknij „Serwer ID/przekaźnika” (ID/Relay server).</p>'),
                $step('Wpisz dane serwera FEER', '<p>Wypełnij trzy pola, a pole serwera API zostaw puste:</p><ul>'
                    . '<li>Serwer ID (ID server): <code>' . $host . '</code></li>'
                    . '<li>Serwer przekaźnika (Relay server): <code>' . $host . '</code></li>'
                    . '<li>Klucz (Key): <code>' . $key . '</code></li></ul>'
                    . '<p>Kliknij OK. Klucz najlepiej skopiuj stąd i wklej, bo łatwo pomylić litery.</p>'),
                $step('Sprawdź połączenie', '<p>Na dole okna RustDesk powinna pojawić się zielona kropka i napis „Gotowe” (Ready). '
                    . 'Czerwona kropka oznacza, że program nie łączy się z serwerem. Sprawdź wtedy, czy adres i klucz są wpisane bez spacji.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Mac: uprawnienia</h2>'
                . '<p>Na Macu RustDesk przy pierwszym połączeniu poprosi o dwa uprawnienia. Otwórz Ustawienia systemowe, wejdź w „Prywatność i ochrona” i włącz RustDesk w „Nagrywanie ekranu” oraz w „Dostępność”. '
                . 'Bez nich informatyk zobaczy czarny ekran albo nie poruszy myszą.</p>'
                . '<h2>Gdy coś nie działa</h2><ul>'
                . '<li>Czerwona kropka mimo dobrych danych: sieć może blokować porty 21115 do 21117. Spróbuj z innej sieci, na przykład z telefonu.</li>'
                . '<li>Komunikat o złym kluczu: wpisz klucz ponownie, w całości, ze znakiem = na końcu.</li></ul>'
                . '<p>Gdy nic nie pomaga, <a href="' . $hd . '">zgłoś sprawę w Helpdesku</a>.</p>'],
        ], true],

        'udostepnij-ekran' => ['Jak pozwolić na pomoc zdalną',
            'rustdesk, pomoc zdalna, udostępnij ekran, id, hasło jednorazowe, akceptuj, zezwól, połączenie, informatyk, helpdesk, rozłącz, czytnik ekranu', [
            ['type' => 'text', 'html' => '<p>Informatyk połączy się z Twoim komputerem tylko za Twoją zgodą. W każdej chwili możesz przerwać połączenie.</p>'],
            ['type' => 'wizard', 'title' => 'Połączenie krok po kroku', 'intro' => '', 'steps' => [
                $step('Otwórz RustDesk', '<p>Po lewej stronie okna widzisz swoje ID (dziewięć cyfr) i hasło jednorazowe.</p>'),
                $step('Podaj ID informatykowi', '<p>Podaj ID przez telefon albo w zgłoszeniu w Helpdesku. Hasła nie podawaj, chyba że informatyk o nie poprosi w trakcie rozmowy telefonicznej.</p>'),
                $step('Zaakceptuj połączenie', '<p>Pojawi się okno z prośbą o dostęp i nazwą osoby, która się łączy. Sprawdź nazwę i kliknij „Akceptuj” (Accept). '
                    . 'Jeśli nie spodziewasz się połączenia, kliknij „Anuluj” (Dismiss).</p>'),
                $step('Zakończ', '<p>Po pomocy kliknij „Rozłącz” (Disconnect) w małym oknie RustDesk albo zamknij program.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Bezpieczeństwo</h2><ul>'
                . '<li>Informatyk Fundacji nigdy nie łączy się bez uprzedzenia. Gdy ktoś nieznajomy prosi o ID z RustDesk, nie podawaj go i zgłoś to w Helpdesku.</li>'
                . '<li>W oknie zgody możesz wyłączyć klawiaturę, schowek albo przesyłanie plików. Kliknięta ikona oznacza, że to uprawnienie jest wyłączone.</li>'
                . '<li>Hasło jednorazowe zmienia się po każdym połączeniu.</li></ul>'
                . '<h2>Czytnik ekranu</h2>'
                . '<p>Jeśli korzystasz z czytnika ekranu i nie możesz odczytać ID albo okna zgody, napisz o tym w zgłoszeniu. Informatyk przeprowadzi Cię przez połączenie przez telefon.</p>'],
        ], false],
    ];
}
