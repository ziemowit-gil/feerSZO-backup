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
 * Używa migracja '2026-12_it_portal_bbb'.
 */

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
    $step    = static fn(string $t, string $h): array => ['title' => $t, 'html' => $h, 'images' => []];

    return [
        'dolaczanie' => ['Jak dołączyć do zajęć w BBB',
            'bbb, bigbluebutton, big blue button, zajęcia online, dołącz, dołączyć, link do zajęć, kursant, uczestnik, mikrofon, kamera, przeglądarka, prowadzący jeszcze nie rozpoczął, spróbuj ponownie, link nieaktualny, telefon, zoom', [
            ['type' => 'text', 'html' => '<p>Zajęcia w BBB otwierasz w przeglądarce. Nie zakładasz konta i nie instalujesz programu. '
                . 'Link do zajęć jest przy każdej lekcji w <a href="' . $kursant . '">panelu kursanta</a>. Dostajesz go też e-mailem, gdy grupa przechodzi z Zooma do BBB.</p>'
                . '<p>Grupa ma jeden stały link do wszystkich zajęć. Możesz go zapisać w zakładkach przeglądarki.</p>'],
            ['type' => 'wizard', 'title' => 'Dołączanie krok po kroku', 'intro' => '<p>Wejdź kilka minut przed zajęciami. Przydadzą się słuchawki z mikrofonem.</p>', 'steps' => [
                $step('Otwórz link do zajęć', '<p>Kliknij link przy lekcji w panelu kursanta albo w e-mailu. Otworzy się strona z nazwą grupy.</p>'),
                $step('Wpisz imię i nazwisko', '<p>Tak zobaczą Cię prowadzący i inni uczestnicy. Potem kliknij „Dołącz”.</p>'),
                $step('Zaczekaj na prowadzącego', '<p>Jeśli zobaczysz komunikat „Prowadzący jeszcze nie rozpoczął zajęć”, odczekaj chwilę i kliknij „Spróbuj ponownie”. Wpisane imię zostaje.</p>'),
                $step('Włącz dźwięk', '<p>BBB zapyta, jak chcesz dołączyć do dźwięku. Wybierz mikrofon, jeśli chcesz mówić, albo samo słuchanie. '
                    . 'Przeglądarka zapyta o dostęp do mikrofonu i kamery. Zezwól na niego, inaczej nikt Cię nie usłyszy.</p>'),
            ]],
            ['type' => 'text', 'html' => '<h2>Telefon i tablet</h2>'
                . '<p>BBB działa też w przeglądarce telefonu. Na Androidzie użyj Chrome, na iPhonie i iPadzie Safari. Wygodniej jest jednak na komputerze, zwłaszcza gdy prowadzący pokazuje ekran.</p>'
                . '<h2>Gdy coś nie działa</h2><ul>'
                . '<li>Nie słychać Cię: kliknij ikonę kłódki obok adresu strony i zezwól na mikrofon, a potem odśwież stronę.</li>'
                . '<li>Strona mówi, że link jest nieaktualny: otwórz zajęcia z panelu kursanta, bo grupa mogła dostać nowy link.</li>'
                . '<li>Obraz się zacina: wyłącz kamerę i zamknij inne karty z filmami. Dźwięk zwykle działa dalej.</li>'
                . '<li>Najlepiej działa Chrome, Edge albo Firefox w aktualnej wersji.</li></ul>'
                . '<p>Gdy nic nie pomaga, napisz do prowadzącego albo przez zakładkę Pomoc w panelu kursanta.</p>'],
        ], true],

        'prowadzenie' => ['Jak poprowadzić zajęcia w BBB',
            'bbb, bigbluebutton, prowadzący, moderator, rozpocznij zajęcia, otwórz pokój, panel dydaktyka, zajęcia online, link, pokój grupy, nagrywanie, zakończ spotkanie', [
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
