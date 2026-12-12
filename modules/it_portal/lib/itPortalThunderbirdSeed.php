<?php
/**
 * modules/it_portal/lib/itPortalThunderbirdSeed.php — artykuł „Thunderbird: konfigurator i dodatek FEER” w usłudze „Moja poczta”
 * (/uslugi-it/uslugi/moja-poczta/thunderbird), opis konfiguratora w poczcie FEER (Roundcube, wtyczka feer_thunderbird,
 * Ustawienia → „Thunderbird”) i dodatku „FEER: Poczta i chmura”. Od 2026-12-12 konfigurator jest w poczcie, nie w SZO.
 * „Zobacz też” w obie strony z artykułami o poczcie w programach, stopce, dużych załącznikach i kalendarzu z chmury.
 * Uruchamiają: migracja '2026-12_it_portal_thunderbird' i cli/it_portal_thunderbird_seed.php. Ponowne uruchomienie nadpisuje treść.
 */

const ITP_TB_RELATED = [['moja-poczta', 'poczta-w-telefonie'], ['moja-poczta', 'podpis-w-poczcie'], ['moja-poczta', 'duze-zalaczniki'], ['chmura-plikow', 'kontakty-i-kalendarz']];

/** @return array{category:string, saved:string, linked:list<string>} */
function itPortalThunderbirdApply(string $app, bool $dryRun = false): array {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $rep = ['category' => '', 'saved' => '', 'linked' => []];
    $cat = db_one("SELECT id, name FROM itp_categories WHERE slug = 'moja-poczta'");
    if (!$cat) { $rep['category'] = 'brak usługi „Moja poczta” (najpierw php cli/it_portal_dpoczta_seed.php)'; return $rep; }
    $catId = (int)$cat['id'];
    $rep['category'] = (string)$cat['name'];
    $slug = 'thunderbird';
    [$title, $keywords, $blocks] = itPortalThunderbirdArticle($app);
    $old = db_one("SELECT id, sort_order, related, is_published, is_pinned FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
    $rep['saved'] = ($old ? 'nadpisany' : 'nowy') . ": moja-poczta/{$slug} — {$title}";

    $find = static fn(string $c, string $a) => db_one("SELECT a.id, a.title, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = ? AND a.slug = ?", [$c, $a]);
    $rel = [];
    foreach (ITP_TB_RELATED as [$c, $a]) if ($r = $find($c, $a)) $rel[(int)$r['id']] = $r;
    if ($dryRun) { foreach ($rel as $r) $rep['linked'][] = (string)$r['title']; return $rep; }

    $id = itPortalArticleSave([
        'title' => $title, 'slug' => $slug, 'category_id' => $catId, 'keywords' => $keywords,
        'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE),
        'is_published' => $old ? (int)$old['is_published'] : 1, 'is_pinned' => $old ? (int)$old['is_pinned'] : 0,
        'sort_order' => $old ? (int)$old['sort_order'] : 15, 'menu_group' => 'Telefon, programy, kontakty i kalendarz',
        'related' => array_values(array_unique(array_merge(itPortalIds($old['related'] ?? '[]'), array_keys($rel)))),
    ], $old ? (int)$old['id'] : 0);
    foreach ($rel as $rid => $r) {
        $ids = itPortalIds($r['related']);
        if (in_array($id, $ids, true)) continue;
        $ids[] = $id;
        db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode(array_values(array_unique($ids))), $rid]);
        $rep['linked'][] = (string)$r['title'];
    }
    return $rep;
}

/** @return array{0:string,1:string,2:array} tytuł, słowa kluczowe, bloki */
function itPortalThunderbirdArticle(string $app): array {
    $page = 'https://poczta.feer.org.pl/?_task=settings&_action=plugin.feer_thunderbird';
    $step = static fn(string $t, string $h): array => ['title' => $t, 'html' => $h, 'images' => []];
    $blocks = [
        ['type' => 'text', 'html' => '<p>Thunderbird (i jego odmianę Betterbird) ustawisz w kilka minut w <a href="' . $page . '">poczcie FEER</a>, w Ustawieniach, w części „Thunderbird”. '
            . 'Strona daje dodatek „FEER: Poczta i chmura” i kod, który ustawia pocztę dPoczta, Twoją stopkę, kontakty i kalendarze z chmury Fundacji '
            . 'oraz wysyłanie dużych załączników jako link do chmury.</p>'],
        ['type' => 'callout', 'kind' => 'info', 'html' => '<p><a href="' . $page . '">Otwórz konfigurator Thunderbirda</a>. Zaloguj się do poczty poczta.feer.org.pl jak zwykle. Konfigurator działa dla skrzynek @feer.org.pl.</p>'],
        ['type' => 'wizard', 'title' => 'Konfiguracja krok po kroku', 'intro' => '', 'steps' => [
            $step('Pobierz i zainstaluj dodatek', '<p>Na stronie konfiguratora kliknij „Pobierz dodatek”. W Thunderbirdzie otwórz menu ≡, potem „Dodatki i motywy”. '
                . 'Kliknij koło zębate, wybierz „Zainstaluj dodatek z pliku…”, wskaż pobrany plik i potwierdź „Dodaj”.</p>'),
            $step('Połącz z chmurą', '<p>Ten krok jest potrzebny do kontaktów, kalendarzy i dużych załączników. Kliknij „Połącz z chmurą”, zaloguj się w chmurze i kliknij „Udziel dostępu”. '
                . 'Strona konfiguratora odświeży się sama. Jeśli chcesz tylko pocztę i stopkę, pomiń ten krok.</p>'),
            $step('Skopiuj kod', '<p>Kliknij „Kopiuj kod”. Kod jest ważny 30 minut, potem hasło do chmury znika z niego i trzeba połączyć ponownie.</p>'),
            $step('Wklej kod w dodatku', '<p>Na stronie dodatku wklej kod w pole „Kod z poczty FEER” i kliknij „Skonfiguruj”. Dodatek pokaże, co ustawił. '
                . 'Przy pierwszym pobraniu poczty Thunderbird zapyta o hasło do poczty.</p>'),
        ]],
        ['type' => 'callout', 'kind' => 'important', 'html' => '<p>Kod po połączeniu z chmurą zawiera hasło aplikacji do Twojej chmury. Nie wysyłaj go nikomu. '
            . 'Hasło aplikacji możesz w każdej chwili usunąć w ustawieniach chmury, w części Bezpieczeństwo.</p>'],
        ['type' => 'text', 'html' => '<h2>Duże załączniki</h2><p>Po konfiguracji włącz je w Thunderbirdzie: Ustawienia, Tworzenie, Załączniki, „Dodaj”, „Chmura FEER”. '
            . 'Gdy dołączysz duży plik, Thunderbird zaproponuje wysłanie go przez chmurę. Odbiorca dostanie link, domyślnie ważny 30 dni.</p>'],
        ['type' => 'text', 'html' => '<h2>Bez dodatku</h2><p>Konfigurator pokazuje też ustawienia ręczne i pozwala pobrać stopkę jako plik. '
            . 'Serwery poczty: IMAP imap.dpoczta.pl, port 993, SSL/TLS; SMTP smtp.dpoczta.pl, port 587, STARTTLS; nazwa użytkownika to pełny adres e-mail.</p>'],
    ];
    return ['Thunderbird: konfigurator i dodatek FEER',
        'thunderbird, betterbird, konfigurator, dodatek, rozszerzenie, xpi, program pocztowy, konfiguracja poczty, stopka, podpis, kontakty, kalendarz, caldav, carddav, chmura, duże załączniki, filelink, dpoczta',
        $blocks];
}
