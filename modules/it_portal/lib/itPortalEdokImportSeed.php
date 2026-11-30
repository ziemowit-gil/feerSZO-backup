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
    $intro = itPortalSanitizeHtml('<p>EODoK to obieg akceptacji dokumentów księgowych w SZO: faktur zakupu i sprzedaży, rachunków i list płac. '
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
        $catId = itPortalCategorySave(['name' => 'EODoK (dokumenty księgowe)', 'slug' => 'eodok', 'icon' => 'document', 'sort_order' => 170, 'is_active' => 1,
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
    $imp  = '<a href="' . $app . '/modules/edok_import/router.php">Import z kontrolą duplikatów</a>';
    $hd   = $app . '/helpdesk/new.php';
    $t    = static fn(string $h): array => ['type' => 'text', 'html' => $h];
    $box  = static fn(string $kind, string $h): array => ['type' => 'callout', 'kind' => $kind, 'html' => $h];
    $ul   = static fn(array $items): string => '<ul><li>' . implode('</li><li>', $items) . '</li></ul>';
    $step = static fn(string $title, string $h): array => ['title' => $title, 'html' => $h, 'images' => []];

    return [
        'import-faktur' => ['Import faktur z KSeF i PDF z kontrolą duplikatów',
            'eodok, edok, import faktur, faktury sprzedaży, sprzedaż, faktury zakupu, ksef, pdf, ocr, claude, skan faktury, duplikat, duplikaty, podwójna faktura, '
            . 'opis po kolei, opisywanie faktur, zapisz i następny, poczekalnia, księgowość, dokumenty księgowe', [
            $t('<p>Faktury z KSeF i z plików PDF możesz wgrać do EODoK hurtem. Najpierw trafiają na listę do sprawdzenia, '
                . 'gdzie system pokazuje, które już są w EODoK. Importujesz tylko zaznaczone, a potem opisujesz je jedna po drugiej.</p>'
                . '<p>Strona: ' . $imp . '. W SZO znajdziesz ją też na liście EODoK pod przyciskiem „Import”. '
                . 'Potrzebujesz roli EODoK „Może dodawać dokumenty”.</p>'),

            ['type' => 'wizard', 'title' => 'Faktury z KSeF', 'intro' => '', 'steps' => [
                $step('Wybierz rodzaj i daty', '<p>W ramce „Pobierz z KSeF” wybierz „sprzedaży” albo „zakupowe”, wpisz daty wystawienia i kliknij „Sprawdź”.</p>'),
                $step('Poczekaj na listę', '<p>Pobranie kilkudziesięciu faktur trwa do kilku minut. Faktur, których numer KSeF już jest w EODoK, system nie pobiera drugi raz '
                    . 'i podaje tylko ich liczbę.</p>'),
            ]],

            ['type' => 'wizard', 'title' => 'Faktury z plików PDF', 'intro' => '', 'steps' => [
                $step('Wybierz pliki', '<p>W ramce „Pliki PDF” wybierz pliki. Możesz zaznaczyć wiele naraz. Działają też zdjęcia JPG i PNG.</p>'),
                $step('Wskaż rodzaj', '<p>W polu „To są faktury” zostaw „rozpoznaj po NIP”. System sprawdzi, czy sprzedawcą albo nabywcą jest Fundacja. '
                    . 'Jeśli wszystkie pliki to sprzedaż, możesz od razu wybrać „sprzedaży”.</p>'),
                $step('Kliknij „Odczytaj”', '<p>Claude czyta pliki po kolei, kilkanaście sekund każdy. Pod przyciskiem widać, który plik jest gotowy. '
                    . 'Nie zamykaj strony, dopóki nie skończy. Potem lista odświeży się sama.</p>'),
            ]],
            $box('warn', '<p>Odczyt z PDF może mieć błędy. Przy opisie porównaj numer faktury, daty i kwoty z plikiem.</p>'
                . '<p>Faktury zakupu z PDF trafiają do kolejki „do opisu”, bo formularz zakupu wymaga numeru konta i danych płatności. '
                . 'Opisujesz je tam przyciskiem „Opisz”.</p>'),

            $t('<h2>Co oznaczają znaczniki na liście</h2>'
                . $ul([
                    '„Nowa”: tej faktury nie ma w EODoK. Jest zaznaczona do importu.',
                    '„Duplikat”: w EODoK jest już dokument z tym samym numerem KSeF albo numerem faktury. Kliknij numer dokumentu obok, żeby go obejrzeć.',
                    '„Możliwy duplikat”: numer jest inny, ale zgadza się kontrahent, data wystawienia i kwota brutto.',
                    '„Powtórzona”: ta sama faktura jest na liście drugi raz, na przykład dwa pliki z jedną fakturą.',
                    '„Błąd odczytu”: Claude nie odczytał pliku. Usuń go z listy i dodaj fakturę w kolejce do opisu.',
                ])
                . '<p>Duplikaty nie są zaznaczone. Możesz je zaznaczyć ręcznie. Wtedy system zapyta, czy na pewno, i zapisze ostrzeżenie w historii nowego dokumentu.</p>'
                . '<p>„Usuń zaznaczone z poczekalni” kasuje pozycje z listy. Do EODoK nic z nich nie trafia.</p>'),

            ['type' => 'wizard', 'title' => 'Import i opis po kolei', 'intro' => '', 'steps' => [
                $step('Zaimportuj', '<p>Kliknij „Importuj zaznaczone i opisuj po kolei”. Każda faktura dostaje numer EODoK i wchodzi do obiegu.</p>'
                    . '<p>„Tylko importuj” zakłada dokumenty i zostawia Cię na liście.</p>'),
                $step('Opisz pierwszy dokument', '<p>Otworzy się karta pierwszego dokumentu z rozwiniętą edycją. Wpisz opis, wybierz rodzaj działalności i projekt.</p>'),
                $step('Przejdź dalej', '<p>Kliknij „Zapisz i następny”. Na górze karty widzisz, który to dokument z ilu. '
                    . '„Pomiń, następny” przechodzi dalej bez zapisu, a „Zakończ” kończy opisywanie. Po ostatnim dokumencie wrócisz na listę EODoK.</p>'),
            ]],
            $t('<p>Jeśli przerwiesz, wróć na stronę importu. Przy dokumentach zaimportowanych w ostatnich dwóch dniach jest przycisk „Opisz je po kolei”.</p>'
                . '<p>Opis po kolei otwiera się też po „Pobierz sprzedaż z KSeF” i „Import sprzedaży z plików XML” w menu „Import” na liście EODoK.</p>'),

            $t('<h2>Duplikaty, które już są w EODoK</h2>'
                . '<p>Na stronie importu kliknij „Duplikaty już w EODoK”. Zobaczysz grupy dokumentów, które wyglądają na tę samą fakturę, osobno dla sprzedaży i zakupów. '
                . 'Zbędny dokument wycofaj na jego karcie.</p>'),

            $t('<h2>Coś nie działa</h2>'
                . '<p>Przycisk „Sprawdź” zgłasza błąd KSeF albo pliki PDF się nie odczytują? Napisz do <a href="' . $hd . '">Helpdesku IT</a> i dołącz treść komunikatu.</p>'),
        ]],
    ];
}
