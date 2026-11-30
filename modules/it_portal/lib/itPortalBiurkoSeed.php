<?php
/**
 * modules/it_portal/lib/itPortalBiurkoSeed.php — usługa „Biurko FEER” w Portalu Usług IT (/uslugi-it/uslugi/biurko).
 * Polecenie 2026-11-30: „przygotuj też instrukcje dla biurka w uslugi-IT”; artykuł microsoft-365 przepisany tego samego dnia
 * na aktywację i reset hasła z biurka (docker/biurko/m365.php) i /nowehaslo (cel m365) — migracja '2026-11_it_portal_biurko_m365'.
 * Biurko: docker/biurko (biurko.feer.org.pl, logowanie Logto, dane z SZO api/internal/nc_pulpit.php?profile=1).
 * Forma wg zasad pomocy: bez tabel i myślników, nazwy przycisków w „cudzysłowie”, tekst wg skilla humanizer.
 * Bezpieczny do ponownego uruchomienia. Używają: migracja '2026-11_it_portal_biurko', cli/it_portal_biurko_seed.php.
 */

/** @return list<string> */
function itPortalBiurkoApply(string $app, bool $dryRun = false): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $b = $app . '/uslugi-it/uslugi/biurko/';
    $intro = itPortalSanitizeHtml('<p><a href="https://biurko.feer.org.pl">biurko.feer.org.pl</a> to od 1 grudnia 2026 r. miejsce startowe Fundacji. '
        . 'Po zalogowaniu widzisz swoje komunikaty, zadania i zespoły z SZO, a kafelki prowadzą do wszystkich aplikacji. '
        . 'Zacznij od artykułu <a href="' . $b . 'jak-zaczac">Biurko FEER: jak zacząć</a>.</p>');

    $rep = [];
    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'biurko'");
    if ($dryRun) {
        $rep[] = 'usługa biurko: ' . ($cat ? 'aktualizacja wstępu' : 'nowa');
        foreach (itPortalBiurkoArticles($app) as $slug => [$title]) $rep[] = "biurko/{$slug} — {$title}";
        return $rep;
    }
    if ($cat) {
        $catId = (int)$cat['id'];
        db_exec("UPDATE itp_categories SET intro_html = ?, intro_blocks = '', intro_plain = ?, is_active = 1, updated_at = datetime('now') WHERE id = ?", [$intro, itPortalPlain($intro), $catId]);
    } else {
        $aud = array_column(itPortalAudiences(), 'id', 'name');
        $catId = itPortalCategorySave(['name' => 'Biurko FEER', 'slug' => 'biurko', 'icon' => 'monitor', 'sort_order' => 5, 'is_active' => 1,
            'tile_group' => 'Konto i logowanie',
            'audiences' => array_values(array_filter([$aud['Pracownik'] ?? 0, $aud['Wolontariusz'] ?? 0, $aud['IT'] ?? 0])), 'intro_html' => $intro]);
    }

    $ids = []; $i = 0;
    foreach (itPortalBiurkoArticles($app) as $slug => [$title, $keywords, $blocks]) {
        $old = db_one("SELECT id, related FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
        $id = itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
            'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => $slug === 'jak-zaczac' ? 1 : 0,
            'sort_order' => (++$i) * 10, 'related' => $old ? itPortalIds($old['related'] ?? '[]') : []], $old ? (int)$old['id'] : 0);
        $ids[$slug] = $id;
        $rep[] = "biurko/{$slug} — {$title} (" . ($old ? 'nadpisany' : 'utworzony') . ", #{$id})";
    }

    // „Zobacz też”: artykuły usługi nawzajem; aktywacja M365 także z Canvą i usługą Microsoft 365, start z logowaniem jednokrotnym
    $ext = static function (string $cs, string $as): int {
        $r = db_one("SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = ? AND a.slug = ?", [$cs, $as]);
        return $r ? (int)$r['id'] : 0;
    };
    $links = [];
    foreach ($ids as $id) $links[$id] = array_values(array_diff($ids, [$id]));
    foreach ([['microsoft-365', 'canva-logowanie', 'microsoft-365'], ['moj-login', 'logowanie-jednokrotne', 'jak-zaczac'],
              ['konto-i-hasla', 'zmiana-hasel', 'aplikacje']] as [$cs, $as, $mine]) {
        $x = $ext($cs, $as);
        if (!$x || empty($ids[$mine])) continue;
        $links[$ids[$mine]][] = $x;
        $links[$x] = array_merge($links[$x] ?? [], [$ids[$mine]]);
    }
    foreach ($links as $id => $add) {
        $r = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
        $rel = array_values(array_unique(array_merge(itPortalIds($r['related'] ?? '[]'), $add)));
        db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($rel), $id]);
    }
    return $rep;
}

/** Artykuły: slug => [tytuł, słowa kluczowe, bloki]. */
function itPortalBiurkoArticles(string $app): array {
    $app  = rtrim($app, '/');
    $hd   = $app . '/helpdesk/new.php';
    $bu   = '<a href="https://biurko.feer.org.pl">biurko.feer.org.pl</a>';
    $b    = $app . '/uslugi-it/uslugi/biurko/';
    $a    = static fn(string $slug, string $title): string => '<a href="' . $b . $slug . '">' . $title . '</a>';
    $t    = static fn(string $h): array => ['type' => 'text', 'html' => $h];
    $box  = static fn(string $kind, string $h): array => ['type' => 'callout', 'kind' => $kind, 'html' => $h];
    $ul   = static fn(array $items): string => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
    $step = static fn(string $title, string $h): array => ['title' => $title, 'html' => $h, 'images' => []];

    return [
        'jak-zaczac' => ['Biurko FEER: jak zacząć',
            'biurko, biurko feer, biurko.feer.org.pl, strona startowa, start, logowanie, logowanie jednokrotne, sso, komunikaty, zadania, zespoły, '
            . 'aplikacje, kafelki, ułatwienia dostępu, wyloguj',
            [
                $t('<p>' . $bu . ' to strona, od której zaczynasz pracę w Fundacji. Logujesz się raz i masz pod ręką komunikaty, zadania, zespoły '
                    . 'oraz kafelki wszystkich aplikacji. Głównym systemem jest nadal SZO, biurko tylko do niego prowadzi.</p>'),

                ['type' => 'wizard', 'title' => 'Jak zalogować się do biurka', 'intro' => '', 'steps' => [
                    $step('Otwórz biurko', '<p>Wejdź na ' . $bu . '. Warto dodać tę stronę do zakładek albo ustawić jako stronę startową przeglądarki.</p>'),
                    $step('Kliknij „Zaloguj się”', '<p>Kliknij „Zaloguj się przez logowanie jednokrotne FEER”.</p>'),
                    $step('Wpisz login i hasło', '<p>Login to Twój adres e-mail w Fundacji. Hasło jest to samo co do SZO, chmury i CRM. '
                        . 'Jeśli masz już otwartą jedną z tych aplikacji, ten krok minie bez pytania o hasło.</p>'),
                    $step('Gotowe', '<p>Wracasz na biurko. Na górze zobaczysz powitanie z imieniem, a pod nim swoje komunikaty, zadania i zespoły.</p>'),
                ]],

                $t('<h2>Co jest na biurku</h2>' . $ul([
                    'Komunikaty z SZO. Nieprzeczytane są pogrubione, a liczba nowych stoi przy nagłówku.',
                    'Moje zadania, czyli otwarte zadania z terminami. Zadanie po terminie ma dopisek „po terminie”.',
                    'Moje zespoły ze Struktury w SZO.',
                    'Duża karta SZO z przyciskiem „Przejdź do SZO”.',
                    'Kafelki aplikacji wspomagających. Opisuje je artykuł ' . $a('aplikacje', 'Aplikacje na biurku i logowanie do nich') . '.',
                ]) . '<p>Każda lista kończy się linkiem do pełnego widoku w SZO.</p>'),

                $t('<h2>Ułatwienia dostępu</h2><p>Przycisk „Ułatwienia dostępu” w prawym górnym rogu otwiera ustawienia: większy tekst (125% albo 150%), '
                    . 'wysoki kontrast, tło bez zdjęć, podkreślone linki i większe odstępy w tekście. Biurko zapamięta je w tej przeglądarce. '
                    . '„Przywróć domyślne” cofa wszystkie zmiany.</p>'),

                $t('<h2>Gdy coś nie działa</h2>' . $ul([
                    'Biurko pisze, że nie znalazło Twojego konta w SZO. Szuka go po adresie e-mail, którym się logujesz. '
                        . 'Napisz do <a href="' . $hd . '">Helpdesku IT</a>, sprawdzimy, czy w SZO masz ten sam adres.',
                    'Nie pamiętasz hasła. Ustaw nowe na stronie <a href="' . $app . '/nowehaslo">Nowe hasło</a> w SZO.',
                    'Komunikat „Sesja logowania wygasła”. Kliknij „Zaloguj się” jeszcze raz.',
                    'Nie widzisz nowego zadania albo komunikatu. Biurko odświeża dane z SZO co 5 minut, więc chwilę poczekaj albo otwórz listę w SZO.',
                    'Biurko poprosiło o logowanie w trakcie dnia. Po 12 godzinach trzeba zalogować się ponownie.',
                ])),

                $box('info', '<p>Na wspólnym komputerze kliknij „Wyloguj” w prawym górnym rogu. Wylogujesz się wtedy także z logowania jednokrotnego, '
                    . 'więc nikt po Tobie nie wejdzie do Twoich aplikacji.</p>'),
            ]],

        'aplikacje' => ['Aplikacje na biurku i logowanie do nich',
            'biurko, aplikacje, kafelki, logowanie jednokrotne, osobne hasło, konto microsoft, poczta, sea, canva, atlas, galaxy, ezd, crm, ti, '
            . 'sekrety, ankieter, audytor, marketing, zadania',
            [
                $t('<p>Na każdym kafelku jest etykieta, która mówi, jak się zalogujesz: „Logowanie jednokrotne”, „Osobne hasło” albo „Konto Microsoft”.</p>'),

                $t('<h2>Logowanie jednokrotne</h2><p>Login i hasło takie jak do biurka. Po zalogowaniu się na biurku te aplikacje zwykle wpuszczą Cię bez pytania.</p>'
                    . $ul([
                        'SZO i Zadania (moduł SZO)',
                        'TI, panel prowadzącego',
                        'CRM',
                        'Atlas, chmura administracyjna z dokumentami biura i folderami zespołów',
                        'Galaxy, chmura projektów i wolontariatu',
                        'EZD, pisma i sprawy',
                        'Sekrety, Ankieter, Audytor i Marketing',
                    ])),

                $t('<h2>Osobne hasło</h2>' . $ul([
                    'Poczta @feer.org.pl. Hasło do poczty jest inne niż hasło logowania jednokrotnego. Jak je zmienić, opisuje artykuł '
                        . '<a href="' . $app . '/uslugi-it/uslugi/moja-poczta/zmiana-hasla-poczty">Jak zmienić hasło do poczty</a>.',
                    'Sea, archiwum dokumentacji EZD. Ma osobne konto Seafile, które zakłada dział IT.',
                ])),

                $t('<h2>Konto Microsoft</h2>' . $ul([
                    'Microsoft 365 (Office), czyli Word, Excel, PowerPoint, Teams i OneDrive, bez poczty. Hasło ustawisz na biurku, zob. ' . $a('microsoft-365', 'Microsoft 365 (Office): aktywacja konta i hasło z biurka') . '.',
                    'Canva. Na stronie Canvy wybierz „Kontynuuj z Microsoft” i podaj adres @feer.org.pl, zob. '
                        . '<a href="' . $app . '/uslugi-it/uslugi/microsoft-365/canva-logowanie">Canva: logowanie kontem Microsoft</a>.',
                ]) . '<p>Hasło do konta Microsoft może być inne niż hasło logowania jednokrotnego.</p>'),

                $box('warn', '<p>Ważne: nikt z Fundacji nie poprosi Cię o hasło, ani mailem, ani telefonicznie. '
                    . 'Jeśli musisz komuś przekazać dane logowania, użyj <a href="' . $app . '/uslugi-it/uslugi/sekrety">Sekretów</a>.</p>'),
            ]],

        'microsoft-365' => ['Microsoft 365 (Office): aktywacja konta i hasło z biurka',
            'microsoft 365, m365, office 365, office, teams, word, excel, powerpoint, onedrive, aktywacja, aktywuj konto, włącz konto, konto microsoft, '
            . 'hasło microsoft, reset hasła microsoft, zapomniałem hasła, office.com, biurko, poczta',
            [
                $box('warn', '<p>Ważne: w Microsoft 365 Fundacji są Word, Excel, PowerPoint, Teams i OneDrive. Poczty tam nie ma. '
                    . 'Poczta @feer.org.pl działa na <a href="https://poczta.feer.org.pl">poczta.feer.org.pl</a> i ma osobne hasło.</p>'),

                $t('<p>Hasło do konta Microsoft 365 ustawisz samodzielnie na ' . $bu . ', bez zgłoszenia do IT. Tak samo zresetujesz zapomniane hasło. '
                    . 'Jeśli konto jest wyłączone, a Twoja umowa trwa, włączymy je przy okazji.</p>'),

                ['type' => 'wizard', 'title' => 'Jak ustawić hasło na biurku', 'intro' => '', 'steps' => [
                    $step('Otwórz stronę Microsoft 365', '<p>Na biurku, w grupie „Narzędzia”, pod kafelkiem „Microsoft 365 (Office)” kliknij „Ustaw albo zresetuj hasło Microsoft 365”.</p>'),
                    $step('Sprawdź login', '<p>Zobaczysz login do Microsoft 365 i stan konta. Jeśli biurko poprosi o ponowne zalogowanie, zaloguj się. '
                        . 'Tak sprawdzamy, że to Ty, zanim zmienisz hasło.</p>'),
                    $step('Wpisz nowe hasło', '<p>Wpisz hasło dwa razy. Musi mieć co najmniej 12 znaków, małe i wielkie litery oraz cyfrę. '
                        . 'Musi też być inne niż hasło do poczty i hasło logowania jednokrotnego. Możesz zamiast tego wybrać „Wyślij mi losowe SMS-em”.</p>'),
                    $step('Zaloguj się do Office', '<p>Kliknij „Ustaw nowe hasło” (albo „Włącz konto i ustaw hasło”). Dostaniesz SMS i e-mail z potwierdzeniem. '
                        . 'Potem wejdź na <a href="https://www.office.com">office.com</a> i zaloguj się loginem z biurka i nowym hasłem.</p>'),
                ]],

                $t('<h2>Bez biurka</h2><p>To samo zrobisz na stronie <a href="' . $app . '/nowehaslo">Nowe hasło</a> w SZO. Wybierz „Microsoft 365 (Office)”. '
                    . 'Jeśli nie możesz się zalogować, wpisz tam prywatny e-mail albo PESEL i adres w domenie feer.org.pl. Potwierdzisz to kodem SMS '
                    . 'na numer z SZO albo z umowy.</p>'),

                $t('<h2>Gdy się nie udaje</h2>' . $ul([
                    '„Nie masz konta Microsoft 365 w Fundacji”. Konta nie założysz samodzielnie. Jeśli go potrzebujesz, napisz do <a href="' . $hd . '">Helpdesku IT</a>.',
                    '„Konto jest wyłączone i nie możemy go włączyć samodzielnie”. Zwykle umowa się skończyła albo jeszcze się nie zaczęła. Napisz do Helpdesku IT.',
                    '„Konto administratora”. Administratorzy zmieniają hasło na <a href="https://myaccount.microsoft.com">myaccount.microsoft.com</a> albo przez Helpdesk IT.',
                    '„Brak licencji”. Hasło działa, ale Word czy Teams jeszcze się nie uruchomią. Helpdesk IT dostaje o tym informację sam.',
                    '„Microsoft 365 nie przyjął hasła”. Wpisz dłuższe hasło, niepodobne do poprzedniego, albo wybierz losowe.',
                ])),
            ]],
    ];
}
