<?php
/**
 * modules/selfrepairDB/logic/migrations.php — rejestr migracji JEDNORAZOWYCH.
 *
 * Każda pozycja wykona się raz na zawsze (settings 'selfrepair:<id>'), na
 * końcu żądania, gdy schemat już istnieje — patrz selfRepairDB.php.
 * ZASADY:
 *   - id nigdy się nie zmienia (zmiana = ponowne wykonanie);
 *   - migracja jest idempotentna (drugie wykonanie nic nie psuje) i rzuca
 *     wyjątek przy porażce, żeby nie dostała znacznika;
 *   - potrzebne biblioteki dołącza sama (require_once), bo może ruszyć
 *     w dowolnym module;
 *   - NIE usuwamy starych pozycji — to historia zmian danych.
 * Kolejność = kolejność wykonania.
 *
 * @return array<string, array{desc: string, run: callable}>
 */
$ROOT = dirname(__DIR__, 3);

return [

    // Przeniesione z karty30_migrate() (dawniej przy KAŻDYM żądaniu)
    '2026-06_k30_client_status_keys' => [
        'desc' => 'Beneficjenci: stare statusy ready/to_settle/other → learning/graduated/enrolled',
        'run'  => static function (): void {
            db()->exec("UPDATE k30_clients SET status='learning'  WHERE status='ready'");
            db()->exec("UPDATE k30_clients SET status='graduated' WHERE status='to_settle'");
            db()->exec("UPDATE k30_clients SET status='enrolled'  WHERE status='other'");
        },
    ],

    // Przeniesione z ti_protocols_migrate() — dawna flaga ti_protocols_next_month_backfill
    '2026-09_ti_protocols_next_month_backfill' => [
        'desc' => 'Protokoły TI: zatwierdzone miesięczne bez otwartego następnego miesiąca → otwórz go',
        'run'  => static function () use ($ROOT): void {
            if (org_setting('ti_protocols_next_month_backfill') === '1') return;   // już zrobione starym mechanizmem
            require_once $ROOT . '/includes/karty30.php';
            require_once $ROOT . '/includes/ti_protocols.php';
            ti_protocols_backfill_next_months();
            org_setting_set('ti_protocols_next_month_backfill', '1');
        },
    ],

    // Przeniesione z ti_notices_migrate() — dawne flagi ti_notice_2026_09_szo141_v2/_v3
    '2026-09_ti_notice_141a_naglowek' => [
        'desc' => 'Komunikat 14.1: dopisek o nagłówku, selektorze grupy i menu (już zasiany wpis)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();   // tabela komunikatów istnieje
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Nagłówek panelu:%'"
            )->execute(["\n\n(Uzupełnienie 14.1a)\n• " . TI_NOTICE_141A_NAGLOWEK]);
        },
    ],
    '2026-09_ti_notice_141b_pulpit' => [
        'desc' => 'Komunikat 14.1: dopisek o nowym Pulpicie (już zasiany wpis)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Pulpit:%'"
            )->execute(["\n\n(Uzupełnienie 14.1b)\n• " . TI_NOTICE_141B_PULPIT]);
        },
    ],

    '2026-09_ti_notice_141f' => [
        'desc' => 'Komunikat 14.1: dopisek o zmianach 14.1f (Wydruki, dziennik, widoki Zajęć, PDF, szybkość)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Wersja 14.1f:%'"
            )->execute(["\n\n(Uzupełnienie 14.1f)\n• " . TI_NOTICE_141F]);
        },
    ],

    '2026-09_ti_notice_141g' => [
        'desc' => 'Komunikat 14.1: dopisek o zmianach 14.1g (rozliczenia: tryb FVAT/zestawienie, wycofywanie, przeniesienia, podglądy, Przelicz ceny)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Wersja 14.1g%'"
            )->execute(["\n\n(Uzupełnienie 14.1g)\n• " . TI_NOTICE_141G]);
        },
    ],

    '2026-09_ti_notice_141h' => [
        'desc' => 'Komunikat 14.1: dopisek o zmianach 14.1h (stawka online, cenniki i rabaty, nadpłaty, korekty, panel kursanta)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Wersja 14.1h%'"
            )->execute(["\n\n(Uzupełnienie 14.1h)\n• " . TI_NOTICE_141H]);
        },
    ],

    '2026-09_ti_notice_141i' => [
        'desc' => 'Komunikat 14.1: dopisek o zmianach 14.1i (portal płatności /platnosci, dopasowanie wpłat z wyciągów EdEK)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_notices.php';
            ti_notices_migrate();
            db()->prepare(
                "UPDATE k30_ti_notices SET body = body || ?, updated_at = datetime('now')
                  WHERE title LIKE 'Aktualizacja SZO 14.1%' AND body NOT LIKE '%Wersja 14.1i%'"
            )->execute(["\n\n(Uzupełnienie 14.1i)\n• " . TI_NOTICE_141I]);
        },
    ],

    '2026-10_edok_rachunki_obieg_papierowy' => [
        'desc' => 'EdEK: rachunki do umów zlecenie czekające w obiegu elektronicznym → obieg papierowy (akceptacja na papierze), dokumenty do zapłaty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/auth.php';   // edok_log → current_user() (także przy uruchomieniu z CLI)
            require_once $ROOT . '/includes/edok.php';
            edok_migrate();
            $docs = db_all("SELECT id FROM edok_documents
                             WHERE zlec_rachunek_id IS NOT NULL AND typ_dokumentu = 'rachunek'
                               AND status IN ('draft','w_obiegu') AND COALESCE(obieg_papierowy,0) = 0");
            foreach ($docs as $d) {
                edok_zatwierdz_papierowo((int)$d['id'], 'poprawka: rachunki do umów domyślnie w obiegu papierowym — dokument przeniesiony z obiegu elektronicznego');
            }
        },
    ],

    '2026-10_ti_szk_rename' => [
        'desc' => 'TI: szkolenia krótkie (grupy uproszczone) KON.xxxxx.yyy.rrrr → SzK.xxxxx.yyy.rrrr (KON = odtąd numeracja kart konsultacji)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/karty30.php';
            karty30_migrate();
            foreach (db_all("SELECT id, name FROM k30_ti_courses WHERE simple_mode > 0 AND name LIKE 'KON.%'") as $c) {
                if (!preg_match('/^KON\.(\d{5}\.\p{Lu}{3}\.\d{4})$/u', (string)$c['name'], $m)) continue;
                $new = 'SzK.' . $m[1];
                if (db_one("SELECT 1 FROM k30_ti_courses WHERE name=? AND id<>?", [$new, (int)$c['id']])) continue;
                db()->prepare("UPDATE k30_ti_courses SET name=? WHERE id=?")->execute([$new, (int)$c['id']]);
                ti_course_log((int)$c['id'], 'rename', 'Zmiana prefiksu szkolenia krótkiego: ' . $c['name'] . ' → ' . $new . '.', 0, 'system');
            }
        },
    ],

    '2026-10_ti_consultation_card_no' => [
        'desc' => 'Karty konsultacji: numer KON.XXX.MM.RRRR dla kart sprzed przeniesienia do panelu dydaktyka (kolejność wg daty konsultacji)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/karty30.php';
            require_once $ROOT . '/modules/ti_consultations/logic/consultations.php';
            karty30_migrate();
            foreach (db_all("SELECT id, consultation_datetime FROM k30_consultations WHERE COALESCE(card_no,'') = '' ORDER BY consultation_datetime, id") as $c) {
                db()->prepare("UPDATE k30_consultations SET card_no=? WHERE id=? AND COALESCE(card_no,'') = ''")
                   ->execute([TiConsultations::cardNumber((string)$c['consultation_datetime']), (int)$c['id']]);
            }
        },
    ],

    '2026-10_ti_protocol_numbers' => [
        'desc' => 'Protokoły zajęć TI: numer PRT/kod grupy/MM/RR dla protokołów sprzed wprowadzenia numeracji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/karty30.php';
            require_once $ROOT . '/includes/ti_protocols.php';
            ti_protocols_migrate();
            foreach (db_all("SELECT id FROM k30_ti_protocols WHERE COALESCE(prot_no,'') = '' ORDER BY id") as $p) ti_protocol_get((int)$p['id']);   // nadaje i zapisuje numer
        },
    ],

    '2026-10_ti_terms_audience_defaults' => [
        'desc' => 'Regulaminy TI: vLAB i oświadczenie o poufności licencji — odbiorcy „kursanci szkoleń + uczestnicy SzK” (beneficjenci konsultacji z nich nie korzystają)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_terms.php';
            ti_terms_migrate();
            db()->exec("UPDATE k30_ti_terms SET audience='kursanci,szk' WHERE type IN ('vlab','licencje') AND COALESCE(audience,'') = ''");
        },
    ],

    '2026-10_it_portal_first_login_article' => [
        'desc' => 'Portal Usług IT: instrukcja „Pierwsze logowanie i zgody” (kreator krok po kroku, wariant bez konta M365)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/logic/itPortal.php';
            itPortalMigrate();
            $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'moj-login'");
            if (!$cat || db_one("SELECT 1 FROM itp_articles WHERE category_id = ? AND slug = 'pierwsze-logowanie'", [$cat['id']])) return;
            $app = rtrim(APP_URL, '/');
            $blocks = [
                ['type' => 'text', 'html' => '<p>Przy pierwszym logowaniu panel przeprowadzi Cię przez <strong>zgody i krótki kreator</strong>. Zajmuje to kilka minut. Poniżej wszystko po kolei — łącznie z tym, co zrobić, gdy <strong>nie masz jeszcze konta służbowego Microsoft 365</strong>.</p>'],
                ['type' => 'callout', 'kind' => 'info', 'html' => '<p><strong>Nie masz jeszcze konta służbowego?</strong> To normalne — konto zakłada dział IT i może powstać po Twoim pierwszym wejściu do panelu. Wejdź zwykłym logowaniem, przejdź zgody, a w kroku „Microsoft 365” kliknij <em>Dalej</em>. Konto połączysz później.</p>'],
                ['type' => 'wizard', 'title' => 'Pierwsze logowanie krok po kroku', 'intro' => '<p>Kolejność jest zawsze taka sama.</p>', 'steps' => [
                    ['title' => 'Zaloguj się', 'html' => '<p>Otwórz <a href="' . $app . '/auth/login.php">stronę logowania</a>. Jeśli masz już konto służbowe — wybierz <strong>Zaloguj przez Microsoft</strong>. Jeśli nie — użyj danych z zaproszenia (adres e-mail i hasło lub kod SMS).</p>', 'images' => []],
                    ['title' => 'Zaakceptuj regulamin panelu', 'html' => '<p>Zobaczysz ekran <em>Witaj w panelu</em>. Przeczytaj pouczenie i regulamin, zaznacz <strong>zgodę na dokumentową formę umów i korzystanie z panelu</strong>, a następnie kliknij „Akceptuję — przejdź do panelu”. Bez tej zgody dalsze kroki nie są dostępne.</p><p>Opcjonalnie podaj alternatywny e-mail i telefon do powiadomień.</p>', 'images' => []],
                    ['title' => 'Przejdź kreator pierwszych kroków', 'html' => '<p>Kreator pokazuje tylko kroki, które dotyczą Ciebie: <strong>Telefon</strong> (potwierdzenie kodem SMS), <strong>Microsoft 365 i Outlook</strong>, <strong>Profil w katalogu</strong> oraz <strong>Stopka e-mail</strong>. Każdy krok możesz odłożyć przyciskiem „Później”.</p>', 'images' => []],
                    ['title' => 'Nie masz konta Microsoft 365? Przejdź dalej', 'html' => '<p>W kroku „Microsoft 365 i Outlook” zobaczysz informację, że konta służbowego jeszcze nie ma. Kliknij <strong>Dalej</strong>. Gdy dział IT założy konto, dostaniesz wiadomość z adresem służbowym.</p><p>Jeśli czekasz dłużej niż kilka dni, <a href="' . $app . '/helpdesk/new.php">zgłoś to w Helpdesku</a>.</p>', 'images' => []],
                    ['title' => 'Złóż oświadczenie o ochronie danych (RODO)', 'html' => '<p>Na końcu panel poprosi o <strong>oświadczenie o ochronie danych osobowych</strong>. Przeczytaj treść, zaznacz potwierdzenie i złóż elektroniczny podpis. Zapisujemy datę i adres IP.</p>', 'images' => []],
                    ['title' => 'Gdy dostaniesz konto służbowe — połącz je', 'html' => '<p>Zaloguj się przez Microsoft albo wróć do kreatora (krok „Microsoft 365”) i kliknij <strong>Połącz z kontem Microsoft</strong>. Od tej chwili logujesz się jednym kliknięciem. Zgód nie składasz ponownie.</p>', 'images' => []],
                ]],
                ['type' => 'callout', 'kind' => 'tip', 'html' => '<p>Administracja i koordynatorzy z adresem @feer.org.pl logują się docelowo <strong>wyłącznie przez Microsoft 365</strong>. Gdyby logowanie Microsoft zawiodło, na stronie logowania jest link do hasła awaryjnego.</p>'],
            ];
            itPortalArticleSave(['title' => 'Pierwsze logowanie i zgody', 'slug' => 'pierwsze-logowanie', 'category_id' => $cat['id'],
                'keywords' => 'pierwsze logowanie, zgody, regulamin, RODO, kreator, brak konta, microsoft, konto służbowe',
                'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => 1]);
        },
    ],

    '2026-10_it_portal_seed' => [
        'desc' => 'Portal Usług IT: grupy „Dostępność usługi”, startowe kafle usług i wstęp strony Kontakt (tylko gdy portal jest pusty)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/logic/itPortal.php';
            itPortalMigrate();
            if (!db_one("SELECT 1 FROM itp_audiences LIMIT 1")) {
                foreach ([['Pracownik', 'user'], ['Wolontariusz', 'volunteer'], ['Kursant', 'student'], ['IT', 'it']] as $i => [$name, $icon]) {
                    itPortalAudienceSave(['name' => $name, 'icon' => $icon, 'sort_order' => $i + 1]);
                }
            }
            if (db_one("SELECT 1 FROM itp_categories LIMIT 1")) return;
            $aud = array_column(itPortalAudiences(), 'id', 'name');
            $all = array_values($aud);
            $staff = array_values(array_filter([$aud['Pracownik'] ?? 0, $aud['Wolontariusz'] ?? 0, $aud['IT'] ?? 0]));
            $app = rtrim(APP_URL, '/');
            $seed = [
                ['Mój login', 'moj-login', 'user', '', $all],
                ['Moja poczta', 'moja-poczta', 'mail', '<p>Pocztę służbową odczytasz w przeglądarce: <a href="https://poczta.feer.org.pl">poczta.feer.org.pl</a>.</p>', $staff],
                ['Helpdesk', 'helpdesk', 'help', '', $all, $app . '/helpdesk/new.php'],
                ['Microsoft 365', 'microsoft-365', 'cloud', '', $all],
                ['EZD', 'ezd', 'folder', '', $staff],
                ['VPN', 'vpn', 'lock', '', $staff],
                ['Bezpieczeństwo', 'bezpieczenstwo', 'shield', '', $all],
            ];
            foreach ($seed as $i => $c) {
                itPortalCategorySave(['name' => $c[0], 'slug' => $c[1], 'icon' => $c[2], 'intro_html' => $c[3], 'audiences' => $c[4],
                                      'external_url' => $c[5] ?? '', 'sort_order' => ($i + 1) * 10, 'is_active' => 1]);
            }
            if (org_setting('itp_contact_intro') === '') {
                itPortalSettingSet('contact_intro', '<h2>Helpdesk</h2><p><a href="' . $app . '/helpdesk/new.php">Zgłoś problem w systemie obsługi pomocy</a></p>');
            }
        },
    ],

    // Słownik Centralny: kategoria „Dotacje i granty” + instytucje udzielające dotacji (urzędy marszałkowskie, NIW-CRSO,
    // ministerstwa, PFRON…) — podpowiedzi pola „Organ zlecający” w umowie powierzenia. Import po kodach: nie nadpisze
    // wpisów zmienionych później ręcznie, bo wykonuje się raz.
    '2026-10_dictionary_instytucje_dotujace' => [
        'desc' => 'Słownik Centralny: zasiej instytucje udzielające dotacji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import((string)file_get_contents($ROOT . '/modules/dictionary/lib/seeds/instytucjeDotujace.json'), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Zmiana danych współpracownika (modules/collaborator_data): pola formularza (etykiety, grupa, czy zmiana wymaga
    // akceptacji) i statusy zmian jako słowniki systemowe Słownika Centralnego. Kody używane w CollaboratorDataService.
    '2026-10_collab_data_dictionary' => [
        'desc' => 'Słownik Centralny: pola i statusy modułu Zmiana danych współpracownika',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/collaborator_data/lib/CollaboratorDataService.php';
            $res = dictTransfer()->import(CollaboratorDataService::dictionarySeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // CRM: powody zamknięcia sprawy (panel „Zmień status”, szybkie zamknięcie, historia, eksport) jako słownik
    // systemowy Słownika Centralnego. Kody dotychczasowe (zalatwiona, duplikat… — używane w kodzie i w zapisanych sprawach).
    '2026-10_dictionary_crm_close_reasons' => [
        'desc' => 'Słownik Centralny: powody zamknięcia sprawy CRM',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/crm_case_extras.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(crm_case_close_reasons_seed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // CRM: statusy sprawy (etykiety, kolory, ikony, kolejność, stan aktywna/zamknieta) jako słownik systemowy.
    '2026-10_dictionary_crm_case_statuses' => [
        'desc' => 'Słownik Centralny: statusy sprawy CRM',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/crm.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(crm_case_statuses_seed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Helpdesk: kategorie zgłoszeń jako słownik systemowy; atrybut prefix = przedrostek numeru zgłoszenia per kategoria.
    '2026-10_dictionary_helpdesk_categories' => [
        'desc' => 'Słownik Centralny: kategorie Helpdesku i prefiksy numeracji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/helpdesk.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(hd_categories_dict_seed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Helpdesk: podkategorie (drzewo) w słowniku kategorii — numer wg wzorca {PREFIX}-{YYYY}-{NNNNN}, prefiks dziedziczony.
    '2026-10_dictionary_helpdesk_categories_tree' => [
        'desc' => 'Słownik Centralny: podkategorie Helpdesku (drzewo)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/helpdesk.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(hd_categories_dict_seed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Helpdesk: kategoria „Wnioski AM (licencje)” i własne statusy (podstatusy) zależne od kategorii.
    '2026-10_dictionary_helpdesk_substatuses' => [
        'desc' => 'Słownik Centralny: kategoria wniosków AM i podstatusy Helpdesku',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/helpdesk.php';
            require_once $ROOT . '/modules/helpdeskStatuses/lib/helpdeskStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            foreach ([hd_categories_dict_seed(), hdSubstatusSeed()] as $seed) {
                $res = dictTransfer()->import($seed, 'json');
                foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
            }
        },
    ],

    // Helpdesk: cele SLA wg priorytetu jako słownik systemowy (edytowalne w Słowniku Centralnym).
    '2026-10_dictionary_helpdesk_sla' => [
        'desc' => 'Słownik Centralny: cele SLA Helpdesku wg priorytetu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/helpdesk.php';
            require_once $ROOT . '/modules/helpdeskExtras/lib/helpdeskExtras.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(hdSlaSeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // TERYT: województwa → powiaty → gminy jako słownik systemowy (drzewo, kody TERYT) z tabeli teryt_units
    // (import GUS); bez niej — 16 województw. Kolejne importy TERC (admin/teryt_import.php) aktualizują słownik.
    '2026-10_dictionary_teryt' => [
        'desc' => 'Słownik Centralny: TERYT — województwa, powiaty, gminy',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/teryt.php';
            $r = terytSyncDictionary();
            if ($r['errors']) throw new \RuntimeException('Słownik teryt: ' . implode('; ', array_slice($r['errors'], 0, 5)));
        },
    ],

    // Konsultacje TI: słowniki formularza zgłoszenia (forma kontaktu, kogo dotyczy, wzrok, tematy, systemy, forma)
    // z org_setting ti_consult_dicts do Słownika Centralnego (kategoria ti_konsultacje) — z dotychczasowymi zmianami.
    '2026-10_dictionary_ti_konsultacje' => [
        'desc' => 'Słownik Centralny: słowniki karty konsultacji TI',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/ti_consultations/logic/consultations.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(TiConsultations::dictionarySeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Strategia: formy realizacji celów z § 3 ust. 1 statutu — słownik punktów statutu w Strategii + Słownik Centralny.
    '2026-10_strategy_statute_p3' => [
        'desc' => 'Strategia + Słownik Centralny: § 3 ust. 1 statutu (formy realizacji celów)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/strategy_org.php';
            $r = strat_statute_seed();
            if (!empty($r['dict']['errors'])) throw new \RuntimeException('Słownik statutu: ' . implode('; ', $r['dict']['errors']));
        },
    ],

    // Noclegi (modules/noclegi): słowniki Centralnego Słownika (statusy, role modułu, typy pokoi/obiektów, preferencje, kategorie kosztów,
    // statusy faktur) oraz kolumna umowy „Dop. noclegi” (bramka dostępu do modułu).
    '2026-10_noclegi_dict' => [
        'desc' => 'Noclegi: słowniki modułu i kolumna umowy dop_noclegi',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/noclegi/logic/noclegi.php';
            noclContractFlagMigrate();
            $err = noclDictSeedRun();
            if ($err) throw new \RuntimeException('Słowniki Noclegów: ' . implode('; ', $err));
        },
    ],

    // Przelewy do US (modules/us_przelewy): rodzaje zobowiązań podatkowych (symbol /SFP/, okres, ustawowy termin) jako
    // słownik systemowy Słownika Centralnego oraz rachunek US podany przez użytkownika 2026-10-20 — mikrorachunek NBP
    // dla NIP organizacji. Rachunek zapisywany tylko, gdy w ustawieniach jeszcze go nie ma; dalej edytowalny w module.
    '2026-10_us_przelewy' => [
        'desc' => 'Przelewy do US: słownik formularzy i rachunek urzędu skarbowego',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/us_przelewy/logic/usPrzelewy.php';
            $res = dictTransfer()->import(uspFormularzeSeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
            $nrb = '57101000712222734357053900';
            if (uspRachunek() === '' && edok_nrb_valid($nrb)) org_setting_set('usp_rachunek', $nrb);
        },
    ],

    // Klasyfikacja zawodów i specjalności 2025 (Dz. U. poz. 1534, stan na 27 XI 2025) jako słownik systemowy `kzis`:
    // grupa wielka → duża → średnia → elementarna → zawód (6 cyfr), atrybuty poziom i szkolny (znacznik „s”).
    // Seed wyciągnięty z PDF MRPiPS (psz.praca.gov.pl); używa go pole „Kod zawodu” kreatora oświadczeń zleceniobiorcy.
    '2026-10_dictionary_kzis' => [
        'desc' => 'Słownik Centralny: klasyfikacja zawodów i specjalności 2025 (kody zawodów)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import((string)file_get_contents($ROOT . '/modules/dictionary/lib/seeds/kzis2025.json'), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', array_slice($r['errors'], 0, 5)));
        },
    ],

    // Umowy: statusy wszystkich typów (etykiety, kolory, ikony, grupy, typy, przejścia) jako słownik systemowy.
    '2026-10_dictionary_umowy_statusy' => [
        'desc' => 'Słownik Centralny: statusy umów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $res = dictTransfer()->import(contractStatusesSeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Umowy: ujednolicenie zapisanych statusów do wartości ze słownika umowy_statusy — warianty bez polskich znaków,
    // inna wielkość liter/spacje, statusy spoza zestawu (wypowiedziana, oczekujaca, aktywna…), „obowiązująca” poza
    // umową o pracę. Nieznanych wartości nie zmienia (tylko error_log). Każda zmiana w historii umowy (contract_audit_log).
    '2026-10_umowy_statusy_dane' => [
        'desc' => 'Umowy: stare/niespójne wartości statusów → statusy ze słownika umowy_statusy',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/includes/approval.php';
            $alias = [
                'zakonczona' => 'zakończona', 'rozwiazana' => 'rozwiązana', 'wygasla' => 'wygasła', 'obowiazujaca' => 'obowiązująca',
                'aktywna' => 'w realizacji', 'aktywne' => 'w realizacji', 'w_realizacji' => 'w realizacji', 'w trakcie' => 'w realizacji', 'w_trakcie' => 'w realizacji',
                'wypowiedziana' => 'rozwiązana', 'oczekujaca' => 'do podpisu', 'oczekująca' => 'do podpisu',
                'do_podpisu' => 'do podpisu', 'do_rozliczenia' => 'do rozliczenia', 'w_podpisie_w_instytucji' => 'w podpisie w instytucji',
            ];
            $known = array_keys(CONTRACT_STATUS_DEFAULTS);
            $tables = ['zlecenie', 'dzielo', 'uslugi', 'wolontariat', 'inne', 'praca', 'powierzenie', 'szk'];
            foreach ($tables as $type) {
                $table = 'umowy_' . $type;
                try { $rows = db_all("SELECT id, status FROM {$table}"); } catch (\Throwable $e) { continue; } // brak tabeli
                foreach ($rows as $r) {
                    $old = (string)$r['status'];
                    $v = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $old)));
                    if ($v === '') continue;
                    $new = in_array($v, $known, true) ? $v : ($alias[$v] ?? null);
                    if ($new === 'obowiązująca' && $type !== 'praca') $new = 'w realizacji';
                    if ($new === null) { error_log("[umowy_statusy] {$table}#{$r['id']}: nieznany status „{$old}” — bez zmian"); continue; }
                    if ($new === $old) continue;
                    db()->prepare("UPDATE {$table} SET status = ? WHERE id = ?")->execute([$new, (int)$r['id']]);
                    log_contract_action($type, (int)$r['id'], 0, 'status_change', "Ujednolicenie statusu: {$old} → {$new}");
                }
            }
        },
    ],

    // Umowy: status systemowy „okres do rozliczenia” (zlecenia dłuższe niż miesiąc z niezamkniętym miesiącem w saldzie).
    // Dokłada tylko ten wpis — pozostałych wpisów słownika (i zmian administratora) nie rusza.
    '2026-10_dictionary_umowy_statusy_okres' => [
        'desc' => 'Słownik Centralny: status umowy „okres do rozliczenia”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $seed = json_decode(contractStatusesSeed(), true);
            $seed['dictionaries'][0]['entries'] = array_values(array_filter($seed['dictionaries'][0]['entries'], fn($e) => $e['code'] === 'okres_do_rozliczenia'));
            $res = dictTransfer()->import(json_encode($seed, JSON_UNESCAPED_UNICODE), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Umowy zlecenie: status „Aktywna — z rozliczaniem miesięcznym” (wartość `rozliczanie miesięczne`, grupa active, tylko zlecenie).
    // Dokłada wpis i DOPISUJE go do przejść `next` wpisów podpisana / w_realizacji / zawieszona (inne atrybuty tych wpisów bez zmian).
    '2026-11_dictionary_umowy_statusy_rozliczanie_miesieczne' => [
        'desc' => 'Słownik Centralny: status zlecenia „Aktywna — z rozliczaniem miesięcznym” + przejścia',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $seed = json_decode(contractStatusesSeed(), true);
            $seed['dictionaries'][0]['entries'] = array_values(array_filter($seed['dictionaries'][0]['entries'], fn($e) => $e['code'] === 'rozliczanie_miesieczne'));
            $res = dictTransfer()->import(json_encode($seed, JSON_UNESCAPED_UNICODE), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
            $repo = dictRepository();
            $dict = $repo->findDictionaryByCode(CONTRACT_STATUS_DICT);
            if (!$dict) return;
            foreach (['podpisana', 'w_realizacji', 'zawieszona'] as $code) {
                $e = $repo->findEntryByCode((int)$dict->id, $code);
                if (!$e) continue;
                $attr = (array)$e->attributes;
                $next = is_array($attr['next'] ?? null) ? $attr['next'] : (is_string($attr['next'] ?? null) && $attr['next'] !== '' ? array_map('trim', explode(',', $attr['next'])) : []);
                if (in_array('rozliczanie miesięczne', $next, true)) continue;
                $next[] = 'rozliczanie miesięczne';
                $attr['next'] = array_values($next);
                $repo->updateEntry((int)$e->id, ['attributes' => json_encode($attr, JSON_UNESCAPED_UNICODE)]);
            }
        },
    ],

    '2026-12_dictionary_umowy_statusy_warunki_do_ustalenia' => [
        'desc' => 'Słownik Centralny: status zlecenia „Warunki do ustalenia” + przejście z „Projekt”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $seed = json_decode(contractStatusesSeed(), true);
            $seed['dictionaries'][0]['entries'] = array_values(array_filter($seed['dictionaries'][0]['entries'], fn($e) => $e['code'] === 'warunki_do_ustalenia'));
            $res = dictTransfer()->import(json_encode($seed, JSON_UNESCAPED_UNICODE), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
            $repo = dictRepository();
            $dict = $repo->findDictionaryByCode(CONTRACT_STATUS_DICT);
            if (!$dict) return;
            $e = $repo->findEntryByCode((int)$dict->id, 'projekt');
            if (!$e) return;
            $attr = (array)$e->attributes;
            $next = is_array($attr['next'] ?? null) ? $attr['next'] : (is_string($attr['next'] ?? null) && $attr['next'] !== '' ? array_map('trim', explode(',', $attr['next'])) : []);
            if (in_array('warunki do ustalenia', $next, true)) return;
            array_unshift($next, 'warunki do ustalenia');
            $attr['next'] = array_values($next);
            $repo->updateEntry((int)$e->id, ['attributes' => json_encode($attr, JSON_UNESCAPED_UNICODE)]);
        },
    ],

    // Umowy: status o wartości `w realizacji` („W trakcie”) nazywa się „Aktywna” — zmiana TYLKO etykiety wpisu słownika;
    // wartość w danych i w regułach zostaje. Nie rusza etykiety zmienionej już ręcznie przez administratora na coś innego niż „W realizacji”.
    '2026-11_dictionary_umowy_statusy_w_realizacji_aktywna' => [
        'desc' => 'Słownik Centralny: etykieta statusu umowy „W realizacji” → „Aktywna”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/contract_status/lib/contractStatuses.php';
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            $repo = dictRepository();
            $dict = $repo->findDictionaryByCode(CONTRACT_STATUS_DICT);
            if (!$dict) return;
            $e = $repo->findEntryByCode((int)$dict->id, 'w_realizacji');
            if (!$e || !in_array(trim($e->label), ['W realizacji', 'W trakcie'], true)) return;
            $repo->updateEntry((int)$e->id, ['label' => 'Aktywna', 'updated_at' => date('Y-m-d H:i:s')]);
            $labels = [];
            foreach ($repo->labelsFor([(int)$e->id])[(int)$e->id] ?? [] as $loc => $lab) $labels[$loc] = in_array(trim($lab), ['W realizacji', 'W trakcie'], true) ? 'Aktywna' : $lab;
            if ($labels) $repo->replaceLabels((int)$e->id, $labels);
        },
    ],

    // EODoK: kategorie operacji bankowych (ZUS, Urząd Skarbowy, wynagrodzenia, opłaty banku, faktury FSP) dla
    // operacji zapisanych przed 2026-11-02, które nie mają jeszcze dokumentu ani oznaczenia.
    '2026-11_edok_bank_kategorie_backfill' => [
        'desc' => 'EdEK: rozpoznanie kategorii zapisanych operacji bankowych bez dokumentu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok_bank.php';
            foreach (db_all("SELECT id FROM edok_bank_tx WHERE doc_id IS NULL AND ignored=0 AND COALESCE(transfer_id,0)=0 AND COALESCE(kategoria,'')=''") as $r) {
                try { edok_bank_apply_kategoria((int)$r['id']); } catch (\Throwable $e) { error_log('[edok bank backfill] ' . $e->getMessage()); }
            }
        },
    ],

    // EODoK: dokumenty „Inny” założone z wyciągu PRZED rozpoznawaniem kategorii (2026-11-02), których operacja to
    // opłata/odsetki banku → przerobione na operacje banku (typ, kontrahent PKO), żeby łapał je przycisk
    // „Zatwierdź operacje bankowe”. Tylko dokumenty w obiegu bez żadnej decyzji na etapach.
    '2026-11_edok_bank_docs_backfill' => [
        'desc' => 'EdEK: dokumenty z wyciągu rozpoznane jako operacje banku → typ „Opłata bankowa” / „Odsetki bankowe”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok_bank.php';
            $rows = db_all("SELECT b.id AS tx_id, b.doc_id FROM edok_bank_tx b JOIN edok_documents d ON d.id = b.doc_id
                            WHERE d.status = 'w_obiegu' AND d.typ_dokumentu IN ('inny','wyciag_bankowy','inny_przychod')
                              AND NOT EXISTS (SELECT 1 FROM edok_steps s WHERE s.doc_id = d.id AND s.status IN ('ok','uwagi','odrzucono'))");
            foreach ($rows as $r) {
                try {
                    $tx = db_one("SELECT * FROM edok_bank_tx WHERE id=?", [(int)$r['tx_id']]);
                    $kat = $tx ? edok_bank_kategoria($tx) : null;
                    if (!$kat) continue;
                    db_exec("UPDATE edok_bank_tx SET kategoria=? WHERE id=?", [$kat['kod'], (int)$r['tx_id']]);
                    if (!in_array($kat['kod'], ['oplata_bankowa', 'odsetki_bankowe'], true)) continue;
                    $doc = db_one("SELECT * FROM edok_documents WHERE id=?", [(int)$r['doc_id']]);
                    if ($doc) edok_doc_make_bankowy($doc, 0);
                } catch (\Throwable $e) { error_log('[edok bank docs backfill] ' . $e->getMessage()); }
            }
        },
    ],

    // EODoK: faktury z KSeF — data doręczenia (data_wplywu) = data nadania numeru KSeF
    // (drugi człon numeru). Uzupełnia tylko dokumenty zakupowe bez daty wpływu.
    '2026-11_edok_ksef_data_doreczenia' => [
        'desc' => 'EdEK: data wpływu faktur z KSeF = data nadania numeru KSeF (uzupełnienie wstecz)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok.php';
            $rows = db_all("SELECT id, ksef_reference FROM edok_documents WHERE COALESCE(ksef_reference,'')<>'' AND COALESCE(data_wplywu,'')='' AND COALESCE(kierunek,'wydatek')='wydatek'");
            foreach ($rows as $r) {
                $d = edok_ksef_data_doreczenia($r['ksef_reference']);
                if ($d) db_exec("UPDATE edok_documents SET data_wplywu=? WHERE id=?", [$d, (int)$r['id']]);
            }
        },
    ],


    // Claude: oświadczenie o opłacie — z „25 zł ryczałtem” na 8 USD miesięcznie po kursie PKO BP (abonament, modules/claude_billing).
    // Nowa treść = ti_claude_oplata_body() (includes/ti_terms.php, ta sama co seed); wersja +1, więc osoby, które przyjęły wersję z 25 zł, zaakceptują nową.
    // Własne (zmienione w panelu) szablony e-mail/SMS ti_claude_statement z kwotą 25 zł — usuwane, wraca treść z kodu.
    '2026-11_claude_oplata_8usd' => [
        'desc' => 'Claude: oświadczenie o opłacie — 8 USD miesięcznie zamiast 25 zł (nowa wersja do akceptacji)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_terms.php';
            ti_terms_migrate();
            $t = db_one("SELECT id, body_html FROM k30_ti_terms WHERE type='claude_oplata'");
            if ($t && (str_contains((string)$t['body_html'], '25 zł') || str_contains((string)$t['body_html'], 'zryczałtowan'))) {
                $body_html = ti_claude_oplata_body();
                if (!str_contains($body_html, '8 USD')) throw new RuntimeException('Nowa treść oświadczenia nie zawiera kwoty 8 USD');
                db_exec("UPDATE k30_ti_terms SET title='Oświadczenie o opłacie za dostęp do Claude', body_html=?, version=version+1, updated_at=datetime('now') WHERE id=?", [$body_html, (int)$t['id']]);
            }
            foreach (['email_templates' => 'body_html', 'sms_templates' => 'message'] as $tbl => $col) {
                try { db_exec("DELETE FROM $tbl WHERE key_='ti_claude_statement' AND ($col LIKE '%25 z%' OR $col LIKE '%ryczałt%' OR $col LIKE '%ryczalt%')"); } catch (\Throwable $e) {}
            }
        },
    ],

    // Claude: do oświadczenia (wersja „8 USD”) dopisane 23% VAT od importu usługi i 1,23 zł prowizji — wersja +1 tylko, gdy w bazie jest
    // jeszcze treść bez VAT (gdy wyżej migracja 8 USD ruszyła razem z tą, treść jest już pełna i nic się nie dzieje).
    '2026-11_claude_oplata_vat_prowizja' => [
        'desc' => 'Claude: oświadczenie o opłacie — dopisany 23% VAT i 1,23 zł prowizji (nowa wersja do akceptacji)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_terms.php';
            ti_terms_migrate();
            $t = db_one("SELECT id, body_html FROM k30_ti_terms WHERE type='claude_oplata'");
            if (!$t || !str_contains((string)$t['body_html'], '8 USD') || str_contains((string)$t['body_html'], '23% VAT')) return;
            $body = ti_claude_oplata_body();
            if (!str_contains($body, '23% VAT')) throw new RuntimeException('Treść oświadczenia bez 23% VAT');
            db_exec("UPDATE k30_ti_terms SET body_html=?, version=version+1, updated_at=datetime('now') WHERE id=?", [$body, (int)$t['id']]);
        },
    ],


    // Claude / NordVPN: dokument (proforma) zawsze 1. dnia miesiąca — treść oświadczenia (wersja +1, gdy w bazie jest jeszcze „8. dnia”)
    // i dzień graniczny w ustawieniach produktów z 8 na 1 (gdy ktoś zapisał 8 — domyślnie już 1).
    // Grupa CRM „TI - płatne licencje i oprogramowanie” — jednorazowo dopisuje obecnych użytkowników płatnych licencji i oprogramowania
    // (dalej dodaje ich moduł sam: wniosek, włączenie, CRON). Kontakty bez automatyzacji CRM i bez e-maili.
    '2026-11_crm_grupa_platne_licencje' => [
        'desc' => 'CRM: grupa „TI - płatne licencje i oprogramowanie” z obecnymi użytkownikami płatnych licencji i oprogramowania',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/claude_billing/logic/LicenceCrm.php';
            LicenceCrm::syncAll();
        },
    ],
    '2026-11_claude_oplata_1_dnia' => [
        'desc' => 'Płatne licencje: dokument zawsze 1. dnia miesiąca (oświadczenie Claude — nowa wersja do akceptacji; dzień graniczny 1)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/ti_terms.php';
            ti_terms_migrate();
            $t = db_one("SELECT id, body_html FROM k30_ti_terms WHERE type='claude_oplata'");
            if ($t && str_contains((string)$t['body_html'], '8. dnia')) {
                $body = ti_claude_oplata_body();
                if (!str_contains($body, '1. dnia')) throw new RuntimeException('Treść oświadczenia bez „1. dnia”');
                db_exec("UPDATE k30_ti_terms SET body_html=?, version=version+1, updated_at=datetime('now') WHERE id=?", [$body, (int)$t['id']]);
            }
            foreach (['claude_bill_due_day', 'nordvpn_bill_due_day'] as $k) db_exec("UPDATE settings SET value='1' WHERE key_=? AND value='8'", [$k]);
        },
    ],

    // Migrator poczty M365 → dhosting: data przełączenia (zmiana MX) podana przez użytkownika 2026-11-13 — 14.11.2026.
    // Tylko gdy administrator nie ustawił jeszcze własnej daty (ustawienie na /migracjaadmin).
    '2026-11_dhosting_switch_date' => [
        'desc' => 'Migracja poczty: data przełączenia na dhosting 2026-11-14 (gdy nieustawiona)',
        'run'  => static function (): void {
            if (org_setting('dhosting_switch_date') === '') org_setting_set('dhosting_switch_date', '2026-11-14');
        },
    ],

    // Logowanie jednokrotne: polecenie 2026-11-13 — każdy nowo zalogowany ma być poproszony o konto w chmurze (Nextcloud)
    // i w Logto, więc samodzielne założenie konta zakłada też konto w chmurze. Tylko gdy administrator nic nie wybrał
    // (zapis formularza /ssoadmin wpisuje '0' albo '1', więc świadome wyłączenie zostaje).
    '2026-11_sso_cloud_self_default' => [
        'desc' => 'Logowanie jednokrotne: przy samodzielnym zakładaniu konta także konto w chmurze (gdy nieustawione)',
        'run'  => static function (): void {
            if (org_setting('sso_cloud_self') === '') org_setting_set('sso_cloud_self', '1');
        },
    ],

    // Ekran logowania: „za 7 dni wyłączymy Microsoft” (polecenie 2026-11-13) → 20.11.2026; zmiana na /ssoadmin.
    '2026-11_sso_ms_off_date' => [
        'desc' => 'Ekran logowania: data wyłączenia Microsoft 365 2026-11-20 (gdy nieustawiona)',
        'run'  => static function (): void {
            if (org_setting('sso_ms_off_date') === '') org_setting_set('sso_ms_off_date', '2026-11-20');
        },
    ],

    // Portal Usług IT: poczta przeniesiona z Microsoft 365 na dhosting (13.11.2026) → usługa „Moja poczta” dostaje
    // nowy wstęp i instrukcje webmaila dPoczta.pl (modules/it_portal/lib/itPortalDpocztaSeed.php). Polecenie 2026-11-13:
    // „nadpisz artykuły o których mowa w office365” — artykuły z tym samym adresem są nadpisywane, a dawne artykuły
    // o poczcie w Office 365 / Outlooku ukrywane (is_published = 0, nie kasowane: przywrócisz je w panelu portalu).
    '2026-11_it_portal_dpoczta_articles' => [
        'desc' => 'Portal Usług IT: instrukcje poczty dPoczta.pl w „Moja poczta”, ukrycie dawnych artykułów o poczcie Office 365',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            itPortalDpocztaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_dpoczta_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: usługa „Migracja” z artykułem „migracja” — terminy (14.11 poczta, 20.11 wyłączenie Microsoft 365,
    // 1.12 jedno hasło IAM), powody odejścia od Microsoft 365, co zrobić, loginy i hasła, zmiany z 13.11.2026
    // (polecenie 2026-11-13; modules/it_portal/lib/itPortalMigracjaSeed.php). Nadpisuje tylko własną usługę i artykuł.
    '2026-11_it_portal_migracja_article' => [
        'desc' => 'Portal Usług IT: usługa „Migracja” i artykuł o odejściu od Microsoft 365 (terminy, powody, loginy i hasła)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            itPortalMigracjaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_migracja_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: linki do stron SZO w artykułach i wstępach usług zawsze na https://szo.feer.org.pl (polecenie 2026-11-13:
    // „podmień w artykułach adres na szo.feer.org.pl”). Seedery budowały je z APP_URL — z CLI/CRON to http://localhost, z innej
    // domeny np. ti.feer.org.pl. Zamienia tylko hosta przed ścieżką strony SZO (modules/it_portal/lib/itPortalSzoLinks.php).
    '2026-11_it_portal_szo_links' => [
        'desc' => 'Portal Usług IT: linki do stron SZO w artykułach na https://szo.feer.org.pl',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            itPortalSzoLinksApply();   // to samo ręcznie: php cli/it_portal_szo_links.php [--dry-run]
        },
    ],

    // Portal Usług IT, usługa „Migracja”: artykuły „Dlaczego odchodzimy od Microsoft 365” i „Czym jest IAM, a czym poczta”
    // (limity skrzynek: 5 GB wolontariusz/pracownik, kadra kierownicza bez zmian), krótszy wstęp „Dlaczego” w artykule „migracja”
    // (polecenie 2026-11-13). Seeder nadpisuje tylko własną usługę i artykuły; linki na https://szo.feer.org.pl.
    '2026-11_it_portal_migracja_iam_poczta' => [
        'desc' => 'Portal Usług IT: artykuły „Dlaczego odchodzimy od Microsoft 365” i „Czym jest IAM, a czym poczta” w usłudze „Migracja”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            itPortalMigracjaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_migracja_seed.php [--dry-run]
        },
    ],

    // Migracja poczty: nowe skrzynki dostają 5 GB (polecenie 2026-11-13: „nowe limity poczty 5 GB dla wolontariusza / pracownika,
    // pozostałe konta kadry kierowniczej bez zmian” → „ustaw 5 GB”). dhosting_quota to pojemność NOWEJ skrzynki (createMailbox:
    // migrator, samodzielne założenie, skrzynka przy umowie); istniejących skrzynek, w tym kadry kierowniczej, nie zmienia.
    // Wpisuje 5 także wtedy, gdy było inne ustawienie — tak polecił użytkownik. Zmiana później: /migracjaadmin › ustawienia.
    '2026-11_dhosting_quota_5gb' => [
        'desc' => 'Migracja poczty: pojemność nowych skrzynek 5 GB (wolontariusz, pracownik)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/functions.php';   // cli/migrate.php ładuje tylko config.php
            org_setting_set('dhosting_quota', '5');
        },
    ],

    // Portal Usług IT, „Moja poczta”: artykuł „Bardzo duże pliki: TransferNow i WeTransfer” i rozbudowane „Duże załączniki”
    // (polecenie 2026-11-13: „opisz też artykuł dot. TransferNow i WeTransfer w kontekście dużych załączników”).
    // Wgrywa tylko te dwa artykuły (bez wstępu usługi i bez ukrywania), modules/it_portal/lib/itPortalDpocztaSeed.php.
    '2026-11_it_portal_transfer_article' => [
        'desc' => 'Portal Usług IT: artykuł „Bardzo duże pliki: TransferNow i WeTransfer” i rozbudowane „Duże załączniki” w „Moja poczta”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            if (is_file($ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php')) require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            itPortalDpocztaApply(defined('ITP_SZO_URL') ? ITP_SZO_URL : 'https://szo.feer.org.pl', false, ['duze-zalaczniki', 'transfernow-wetransfer']);
            // seeder nadpisuje artykuł bez sekcji „Pomoc producenta” — dopisz ją z powrotem, jeśli ten moduł już jest
            if (is_file($ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php')) {
                require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
                if (function_exists('itPortalVendorHelpApply')) itPortalVendorHelpApply();
            }
        },
    ],

    // Portal Usług IT, „Moja poczta”: sekcja „Pomoc producenta” (linki do pomocy dhosting.pl) na dole instrukcji poczty
    // (polecenie 2026-11-13; modules/it_portal/lib/itPortalVendorHelp.php). Zmienia tylko artykuły z listy linków.
    // Po ponownym zasiewie artykułów (itPortalDpocztaApply) uruchom: php cli/it_portal_vendor_help.php
    '2026-11_it_portal_vendor_help' => [
        'desc' => 'Portal Usług IT: sekcja „Pomoc producenta” z linkami do pomocy dhosting.pl w instrukcjach „Moja poczta”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
            itPortalVendorHelpApply();   // to samo ręcznie: php cli/it_portal_vendor_help.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Migracja”: sekcja „Pomoc producenta” także w artykułach „migracja” i „iam-i-poczta” (polecenie 2026-11-13:
    // „dodaj też pomoc producenta do artykułu Migracja”). Odświeża wszystkie sekcje z listy, więc naprawia też artykuły
    // nadpisane po migracji 2026-11_it_portal_vendor_help (np. „duze-zalaczniki” z 2026-11_it_portal_transfer_article).
    '2026-11_it_portal_vendor_help_migracja' => [
        'desc' => 'Portal Usług IT: sekcja „Pomoc producenta” w artykułach usługi „Migracja” i odświeżenie w „Moja poczta”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
            itPortalVendorHelpApply();   // to samo ręcznie: php cli/it_portal_vendor_help.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „Pierwsze logowanie” przebudowany po odejściu od Microsoft 365 — logowanie
    // jednokrotne albo e-mail i hasło, kreator, RODO, konto IAM i chmury, dwa hasła (polecenie 2026-11-13: „przebuduj też to”).
    // modules/it_portal/lib/itPortalFirstLoginSeed.php; nadpisuje tylko ten artykuł.
    '2026-11_it_portal_first_login_v2' => [
        'desc' => 'Portal Usług IT: artykuł „Pierwsze logowanie krok po kroku” bez Microsoft 365 (logowanie jednokrotne, dwa hasła)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalFirstLoginSeed.php';
            itPortalFirstLoginApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_first_login_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Migracja”: artykuł „Terminologia: słowniczek pojęć” (polecenie 2026-11-13: „Nowy artykuł - terminologia”;
    // SZO = Panel Współpracownika = System Zarządzania Organizacją). modules/it_portal/lib/itPortalGlossarySeed.php.
    '2026-11_it_portal_glossary' => [
        'desc' => 'Portal Usług IT: artykuł „Terminologia: słowniczek pojęć” w usłudze „Migracja”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalGlossarySeed.php';
            itPortalGlossaryApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_glossary_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: komunikat „Ważne zmiany: odchodzimy od Microsoft 365” w /uslugi-it/komunikaty (polecenie 2026-11-13:
    // „Przygotuj seed na komunikat o ważnych zmianach”, potem „Tak, dodaj migrację”). Publikuje komunikat z datą 2026-11-13;
    // istniejący o tym tytule tylko odświeża (data i publikacja zostają). modules/it_portal/lib/itPortalNoticeSeed.php.
    '2026-11_it_portal_notice_zmiany' => [
        'desc' => 'Portal Usług IT: komunikat „Ważne zmiany: odchodzimy od Microsoft 365”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalNoticeSeed.php';
            itPortalNoticeSeedApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_notice_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: obowiązkowa stopka e-mail — artykuł „Obowiązkowa stopka: jak ją wygenerować”, link w „Jak ustawić podpis”
    // i komunikat „Obowiązkowa stopka w wiadomościach e-mail” (polecenie 2026-11-13). Generator: /pomocne/generatorstopki (modules/stopka/public).
    '2026-11_it_portal_stopka' => [
        'desc' => 'Portal Usług IT: artykuł i komunikat o obowiązkowej stopce e-mail (generator /pomocne/generatorstopki)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalNoticeStopkaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL, false, ['generator-stopki', 'podpis-w-poczcie']);
            if (is_file($ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php')) {   // seeder zdejmuje „Pomoc producenta” — dopisz z powrotem
                require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
                if (function_exists('itPortalVendorHelpApply')) itPortalVendorHelpApply();
            }
            itPortalNoticeStopkaApply(ITP_SZO_URL);   // ręcznie: php cli/it_portal_stopka_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „Logowanie jednokrotne (SSO): jak się zalogować” (polecenie 2026-11-15: strona, na którą
    // Logto przekierowuje kogoś, kto otworzy logto.feer.org.pl bez aplikacji). modules/it_portal/lib/itPortalSsoSeed.php.
    '2026-11_it_portal_sso_article' => [
        'desc' => 'Portal Usług IT: artykuł „Logowanie jednokrotne (SSO): jak się zalogować”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSsoSeed.php';
            itPortalSsoApply(ITP_SZO_URL);   // ręcznie: php cli/it_portal_sso_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: usługa „Chmura plików” z wprowadzeniem i artykułem „Nextcloud: pierwsze kroki w chmurze plików”
    // (polecenie 2026-11-13: „Przygotuj też krótki artykuł o NextCloud + takie wprowadzenie”). modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud' => [
        'desc' => 'Portal Usług IT: usługa „Chmura plików” i artykuł o Nextcloud',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_cloud_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Chmura plików”: artykuł „Instalacja aplikacji Nextcloud na komputerze i telefonie” (układ wg instrukcji CRI AGH,
    // link do niej jako przydatny materiał z adresem chmury Fundacji zamiast AGH) i ramka „Docelowo chmurę obsłuży IAM” w obu artykułach
    // (polecenia 2026-11-13). Odświeża też wstęp usługi i artykuł „nextcloud”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_clients' => [
        'desc' => 'Portal Usług IT: artykuł o instalacji aplikacji Nextcloud i informacja o logowaniu przez IAM w „Chmurze plików”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_cloud_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: usługa „Poczta kursanta” dla grupy „Kursant” — odrębny serwer titan.sdata.net.pl, login i hasło startowe SMS-em,
    // dane IMAP/SMTP, przekierowanie z @edu.feer.org.pl na imienny adres @stud.feer.org.pl, oraz „Dlaczego rezygnujemy z Microsoft 365”
    // (polecenia 2026-11-13). modules/it_portal/lib/itPortalPocztaKursantaSeed.php.
    '2026-11_it_portal_poczta_kursanta' => [
        'desc' => 'Portal Usług IT: usługa „Poczta kursanta” (logowanie, przekierowanie z edu) i artykuł o rezygnacji z Microsoft 365',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPocztaKursantaSeed.php';
            itPortalPocztaKursantaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_poczta_kursanta_seed.php [--dry-run]
        },
    ],

    // „Poczta kursanta” w /uslugi-it: data wyłączenia kont @edu.feer.org.pl (20.11.2026) i lead „po ostatnich awariach Microsoft 365”
    // (polecenie 2026-11-13). Nadpisuje wstęp i artykuły także tam, gdzie poprzednia migracja już się wykonała.
    // Portal Usług IT, „Chmura plików”: logowanie przez IAM już działa (polecenie 2026-11-13 „zaktualizuj, że już obsługuje IAM”) —
    // wstęp usługi i oba artykuły (nextcloud, instalacja-aplikacji): kroki z logowaniem jednokrotnym, ramka „Chmura obsługuje już IAM”.
    // Portal Usług IT: dwa serwery chmury od 2026-11-30 (atlas administracyjny, galaxy projektowy 10 GB, nc.feer.org.pl = strona wyboru).
    // Galaxy wyłączona 2026-11-30 (polecenie „usuwamy galaxy.feer.org.pl -> atlas.feer.org.pl”): atlas przejmuje projekty i wolontariat.
    '2026-11_it_portal_cloud_bez_galaxy' => [
        'desc' => 'Portal Usług IT: chmura tylko na Atlasie (Galaxy wyłączona), biurko bez Galaxy',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBiurkoSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
            itPortalBiurkoApply(ITP_SZO_URL);
        },
    ],

    '2026-11_it_portal_cloud_atlas_galaxy' => [
        'desc' => 'Portal Usług IT: chmura na dwóch serwerach (Atlas i Galaxy), nc.feer.org.pl jako strona wyboru',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
        },
    ],

    '2026-11_it_portal_cloud_iam' => [
        'desc' => 'Portal Usług IT: chmura plików obsługuje logowanie jednokrotne (IAM) — wstęp i artykuły',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_cloud_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: usługa „Konto i hasła” z artykułem „Zmiana haseł” (dwa osobne hasła: poczta oraz logowanie jednokrotne z chmurą;
    // strona /nowehaslo i kafel „Zmiana haseł” w panelu współpracownika; polecenie 2026-11-13). modules/it_portal/lib/itPortalHaslaSeed.php.
    '2026-11_it_portal_hasla' => [
        'desc' => 'Portal Usług IT: usługa „Konto i hasła” i artykuł o samodzielnej zmianie haseł',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalHaslaSeed.php';
            itPortalHaslaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_hasla_seed.php [--dry-run]
        },
    ],

    // „Zmiana haseł” bez tabeli (polecenie 2026-11-13): nadpisuje artykuł także tam, gdzie '2026-11_it_portal_hasla' już się wykonała.
    '2026-11_it_portal_hasla_bez_tabeli' => [
        'desc' => 'Portal Usług IT: artykuł „Zmiana haseł” bez tabeli (akapit na każde hasło)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalHaslaSeed.php';
            itPortalHaslaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_hasla_seed.php [--dry-run]
        },
    ],

    // Gosposia (/pomocne/gosposia) — artykuł jako SZKIC, bo modułu jeszcze nie ma; publikacja: php cli/it_portal_gosposia_seed.php --publish
    '2026-11_it_portal_gosposia_draft' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: szkic artykułu o Gosposi (sprzątanie reklam ze skrzynki)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalGosposiaSeed.php';
            itPortalGosposiaApply(ITP_SZO_URL);
        },
    ],

    // Gosposia gotowa jako samodzielna strona (2026-11-14): artykuł prostym językiem, opublikowany, „Zobacz też” z artykułami o poczcie.
    '2026-11_it_portal_gosposia_publish' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: publikacja artykułu o Gosposi i powiązania z artykułami o poczcie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalGosposiaSeed.php';
            itPortalGosposiaApply(ITP_SZO_URL, false, true);   // to samo ręcznie: php cli/it_portal_gosposia_seed.php --publish
        },
    ],

    // Hasła startowe (2026-11-14): oznacz konta IAM/chmury i skrzynki z hasłem nadanym przez SZO, których osoba sama nie zmieniła.
    // Termin 7 dni liczony od uruchomienia tej migracji; potem panel przekierowuje na /nowehaslo (NoweHasloInitial::enforce).
    '2026-11_password_initial_backfill' => [
        'desc' => 'Hasła startowe: uzupełnienie istniejących kont logowania jednokrotnego, chmury i poczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/nowe_haslo/lib/NoweHasloInitial.php';
            NoweHasloInitial::backfill();
        },
    ],

    // Strona usługi „Microsoft 365”: wyróżnienie „Wycofujemy się z Microsoft 365” nad dotychczasowym wstępem (polecenie 2026-11-14).
    '2026-11_it_portal_ms365_off' => [
        'desc' => 'Portal Usług IT, „Microsoft 365”: informacja o wycofaniu się z Microsoft 365 (data z sso_ms_off_date)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMs365OffSeed.php';
            itPortalMs365OffApply(ITP_SZO_URL);
        },
    ],

    '2026-11_it_portal_poczta_kursanta_edu_off' => [
        'desc' => 'Portal Usług IT, „Poczta kursanta”: wyłączenie kont @edu.feer.org.pl 20.11.2026 i powód (ostatnie awarie Microsoft 365)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPocztaKursantaSeed.php';
            itPortalPocztaKursantaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_poczta_kursanta_seed.php [--dry-run]
        },
    ],

    // Czat Pomocy IT (chatbot /chatbot/ z Pomocą IT, 2026-11-14): artykuł w usłudze „Helpdesk”, przypięty, z „Zobacz też”.
    '2026-11_it_portal_chatbot_article' => [
        'desc' => 'Portal Usług IT, „Helpdesk”: artykuł „Czat Pomocy IT: asystent AI” (link /chatbot/)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalChatbotSeed.php';
            itPortalChatbotApply(ITP_SZO_URL);
        },
    ],

    // Hasła WYŁĄCZNIE w SZO (/nowehaslo), nie w dpoczta.pl — zmiana poza SZO się nie synchronizuje (polecenie 2026-11-14, „to ważne”).
    // Nadpisuje „Jak zmienić hasło do poczty” (dotąd instrukcja w dpoczta.pl), krok w „Jak zalogować się do poczty”, „Zmiana haseł”,
    // artykuły „Migracja” i odświeża „Pomoc producenta” bez linku do zmiany hasła u dostawcy.
    '2026-11_it_portal_hasla_tylko_szo' => [
        'desc' => 'Portal Usług IT: hasło do poczty zmieniamy wyłącznie w SZO (/nowehaslo), nie w dpoczta.pl',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalHaslaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
            itPortalDpocztaApply(ITP_SZO_URL, false, ['zmiana-hasla-poczty', 'logowanie-dpoczta']);
            itPortalHaslaApply(ITP_SZO_URL);
            itPortalMigracjaApply(ITP_SZO_URL);
            itPortalVendorHelpApply();
        },
    ],

    // Canva (2026-11-14): logowanie na razie przez „Kontynuuj z Microsoft” i stare hasło Microsoft 365 — artykuł w usłudze „Microsoft 365”.
    '2026-11_it_portal_canva_article' => [
        'desc' => 'Portal Usług IT, „Microsoft 365”: artykuł „Canva: logowanie kontem Microsoft i starym hasłem”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCanvaSeed.php';
            itPortalCanvaApply(ITP_SZO_URL);
        },
    ],

    // /nowehaslo: zalogowany do SZO zmienia hasło bez kodu (2026-11-14) — opisy kroków w artykułach o zmianie hasła.
    '2026-11_it_portal_nowehaslo_bez_kodu' => [
        'desc' => 'Portal Usług IT: zmiana hasła po zalogowaniu do SZO bez kodu (artykuły „Zmiana haseł” i „Jak zmienić hasło do poczty”)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalHaslaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
            itPortalDpocztaApply(ITP_SZO_URL, false, ['zmiana-hasla-poczty']);
            itPortalHaslaApply(ITP_SZO_URL);
            itPortalVendorHelpApply();
        },
    ],

    // Po migracji: zmiana haseł startowych na /nowehaslo (2026-11-14) — artykuł przypięty na górze usługi „Migracja”.
    '2026-11_it_portal_startowe_article' => [
        'desc' => 'Portal Usług IT, „Migracja”: artykuł „Po migracji: zmień hasła startowe”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalStartoweSeed.php';
            itPortalStartoweApply(ITP_SZO_URL);
        },
    ],

    // Logowanie do CRM przez SZO zamiast Microsoft 365 (73a0c933d, 2026-11-14) — artykuł w usłudze „Mój login”.
    '2026-11_it_portal_crm_login_article' => [
        'desc' => 'Portal Usług IT, „Mój login”: artykuł „Logowanie do CRM” (przez SZO, bez Microsoft 365)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCrmLoginSeed.php';
            itPortalCrmLoginApply(ITP_SZO_URL);
        },
    ],

    // Błąd „AUTHENTICATE PLAIN” w dpoczta.pl po zmianie hasła w SZO bez wylogowania (2026-11-14): nowy artykuł + krok w „Jak zmienić hasło do poczty”.
    // Seeder poczty kasował dotąd „Zobacz też” nadpisywanych artykułów — po poprawce odtwarzamy powiązania z Gosposią, czatem i hasłami startowymi.
    '2026-11_it_portal_authenticate_plain' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: błąd AUTHENTICATE PLAIN po zmianie hasła; odtworzenie „Zobacz też”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            foreach (['Dpoczta', 'VendorHelp', 'Gosposia', 'Chatbot', 'Startowe'] as $n) {
                $f = $ROOT . '/modules/it_portal/lib/itPortal' . ($n === 'VendorHelp' ? 'VendorHelp' : $n . 'Seed') . '.php';
                if (is_file($f)) require_once $f;
            }
            itPortalDpocztaApply(ITP_SZO_URL, false, ['zmiana-hasla-poczty', 'blad-authenticate-plain']);
            if (function_exists('itPortalVendorHelpApply')) itPortalVendorHelpApply();
            if (function_exists('itPortalGosposiaApply')) itPortalGosposiaApply(ITP_SZO_URL, false, true);
            if (function_exists('itPortalChatbotApply')) itPortalChatbotApply(ITP_SZO_URL);
            if (function_exists('itPortalStartoweApply')) itPortalStartoweApply(ITP_SZO_URL);
            // nowy artykuł ↔ „Jak zmienić hasło do poczty”
            $a = db_one("SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'moja-poczta' AND a.slug = 'blad-authenticate-plain'");
            $b = db_one("SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'moja-poczta' AND a.slug = 'zmiana-hasla-poczty'");
            if ($a && $b) {
                foreach ([[$a, (int)$b['id']], [$b, (int)$a['id']]] as [$row, $add]) {
                    $ids = itPortalIds($row['related']);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), (int)$row['id']]); }
                }
            }
        },
    ],

    // Portal Usług IT, „Chmura plików”: artykuł „Grupy w chmurze” (polecenie 2026-11-14 „zrób też o tym artykuł”): grupy zakładane z SZO
    // (zespoły i obszary Zadań, Działania, jednostki; CloudTeamsSync co 2 min) i udostępnianie im plików. Tylko ten artykuł (wstęp
    // i pozostałe bez zmian) + „Zobacz też” w obie strony z „Nextcloud: pierwsze kroki”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_groups' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o grupach w chmurze z SZO',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'grupy');
            $q = "SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['grupy']);
            $b = db_one($q, ['nextcloud']);
            if ($a && $b) {
                foreach ([[$a, (int)$b['id']], [$b, (int)$a['id']]] as [$row, $add]) {
                    $ids = itPortalIds($row['related']);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), (int)$row['id']]); }
                }
            }
        },
    ],

    // Pomoc o chmurze (polecenia 2026-11-14): ramka „instalacja wdrożeniowa, produkcyjna na początku grudnia” we wstępie „Chmury plików”
    // i w jej artykułach; „Grupy w chmurze” przepisany dla użytkowników (pracownicy i wolontariusze); nowa usługa „Koordynatorzy IT”
    // (odbiorcy: IT) z artykułem „Zarządzanie grupami w chmurze”, powiązanym z artykułem dla użytkowników. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_groups_split' => [
        'desc' => 'Portal Usług IT: chmura wdrożeniowa (produkcja w grudniu), grupy osobno dla użytkowników i dla Koordynatorów IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);   // wstęp + wszystkie artykuły „Chmury plików” (powiązania, przypięcie, kolejność zostają)
            itPortalCloudCoordApply(ITP_SZO_URL);
            $q = "SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = ? AND a.slug = ?";
            $coord = db_one($q, ['koordynatorzy-it', 'grupy-w-chmurze']);
            $users = db_one($q, ['chmura-plikow', 'grupy']);
            if ($coord && $users) {   // koordynator → artykuł dla użytkowników (w drugą stronę nie: użytkownik nie potrzebuje instrukcji koordynatora)
                $ids = itPortalIds($coord['related']);
                if (!in_array((int)$users['id'], $ids, true)) { $ids[] = (int)$users['id']; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), (int)$coord['id']]); }
            }
        },
    ],

    // „Chmura plików”: artykuł „Co jest co w menu bocznym aplikacji Pliki” (polecenie 2026-11-14 ze zrzutem Nextcloud: „wyjaśnij to menu boczne
    // i zrób pomoc, co jest co”) + „Zobacz też” w obie strony z „Nextcloud: pierwsze kroki”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_menu' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o menu bocznym aplikacji Pliki',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'menu-plikow');
            $q = "SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['menu-plikow']);
            $b = db_one($q, ['nextcloud']);
            if ($a && $b) {
                foreach ([[$a, (int)$b['id']], [$b, (int)$a['id']]] as [$row, $add]) {
                    $ids = itPortalIds($row['related']);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), (int)$row['id']]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Ekran po zalogowaniu: Pulpit chmury plików” (polecenie 2026-11-14 ze zrzutem Pulpitu Nextcloud: „opisz to i wypchnij
    // na pomoc IT”) + „Zobacz też” w obie strony z „Nextcloud: pierwsze kroki” i „Co jest co w menu bocznym”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_dashboard' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o Pulpicie Nextcloud',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'pulpit');
            $q = "SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['pulpit']);
            if (!$a) return;
            foreach (['nextcloud', 'menu-plikow'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[$a, (int)$b['id']], [$b, (int)$a['id']]] as [$row, $add]) {
                    $row = db_one("SELECT id, related FROM itp_articles WHERE id = ?", [(int)$row['id']]);
                    $ids = itPortalIds($row['related']);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), (int)$row['id']]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Lista plików: przyciski, ikony i udostępnianie” (polecenie 2026-11-14 ze zrzutami aplikacji Pliki:
    // „funkcje listy plików i ikony”) + „Zobacz też” w obie strony z „menu-plikow” i „pulpit”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_filelist' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o liście plików i udostępnianiu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'lista-plikow');
            $q = "SELECT a.id, a.related FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['lista-plikow']);
            if (!$a) return;
            foreach (['menu-plikow', 'pulpit'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: zrzuty ekranu z konta testowego nc.feer.org.pl (polecenie 2026-11-14: „porób screeny”) w artykułach „pulpit”,
    // „lista-plikow” i „menu-plikow” + poprawki tekstu wg zrzutów (menu „Nowy”, Templates, pozycje „Udostępnień”). Zrzuty leżą
    // w modules/it_portal/lib/img/ i itPortalCloudShot() kopiuje je do uploads/it_portal/ (uploads/ nie jest w gicie).
    '2026-11_it_portal_cloud_shots' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: zrzuty ekranu w artykułach o Pulpicie, liście plików i menu bocznym',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            foreach (['pulpit', 'lista-plikow', 'menu-plikow'] as $slug) itPortalCloudArticleApply(ITP_SZO_URL, $slug);
        },
    ],

    // „Chmura plików”, „Lista plików”: foldery „OneDrive”, „Google Drive” i „Kopia konta” = dane z dawnych zewnętrznych serwerów Fundacji
    // (polecenie 2026-11-14). Ponowny zapis artykułu lista-plikow.
    '2026-11_it_portal_cloud_filelist_legacy' => [
        'desc' => 'Portal Usług IT, „Lista plików”: foldery z danymi z dawnych serwerów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'lista-plikow');
        },
    ],

    // „Chmura plików”: artykuł „Logowanie do chmury plików” ze zrzutami stron logowania Nextcloud i IAM (polecenie 2026-11-14:
    // „opisz też ekran logowania”) + „Zobacz też” w obie strony z „nextcloud” i „pulpit”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_login' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o logowaniu do chmury',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'logowanie');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['logowanie']);
            if (!$a) return;
            foreach (['nextcloud', 'pulpit'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: ramka, że z czytnikiem ekranu najwygodniej korzystać z aplikacji Nextcloud (polecenie 2026-11-14). Ponowny zapis
    // wszystkich artykułów usługi oprócz „grupy” (itPortalCloudA11y w modules/it_portal/lib/itPortalCloudSeed.php).
    '2026-11_it_portal_cloud_a11y' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: ramka o czytniku ekranu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            foreach (['nextcloud', 'instalacja-aplikacji', 'logowanie', 'pulpit', 'menu-plikow', 'lista-plikow'] as $slug) itPortalCloudArticleApply(ITP_SZO_URL, $slug);
        },
    ],

    // „Chmura plików”: artykuł „Aplikacja Nextcloud na telefonie: jak z niej korzystać” (polecenie 2026-11-14) + „Zobacz też” w obie strony
    // z „instalacja-aplikacji” i „lista-plikow”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_phone' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o aplikacji Nextcloud na telefonie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'aplikacja-telefon');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['aplikacja-telefon']);
            if (!$a) return;
            foreach (['instalacja-aplikacji', 'lista-plikow'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”, „Logowanie”: na razie najpierw strona Nextcloud, potem IAM; docelowo IAM od razu (polecenie 2026-11-14).
    '2026-11_it_portal_cloud_login_order' => [
        'desc' => 'Portal Usług IT, „Logowanie do chmury”: kolejność stron logowania',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'logowanie');
        },
    ],

    // „Chmura plików”: docelowe adresy nc.feer.org.pl, chmura.feer.org.pl i galaxy.feer.org.pl (polecenie 2026-11-14) we wstępie usługi
    // i w ramce „Ważne” każdego artykułu. Ponowny zapis wstępu i artykułów (przypięcie, publikacja, „Zobacz też” zostają).
    '2026-11_it_portal_cloud_addresses' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: docelowe adresy chmury',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: przyciski pobierania aplikacji Nextcloud (nowy blok „buttons” w itPortalBlocks.php) w „instalacja-aplikacji”
    // i „aplikacja-telefon” (polecenie 2026-11-14: „dodaj też przyciski i linki do pobrania aplikacji”).
    '2026-11_it_portal_cloud_download_buttons' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: przyciski pobierania aplikacji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            foreach (['instalacja-aplikacji', 'aplikacja-telefon'] as $slug) itPortalCloudArticleApply(ITP_SZO_URL, $slug);
        },
    ],

    // „Chmura plików”: artykuł „Aplikacja Nextcloud na komputerze: jak z niej korzystać” (polecenie 2026-11-14) + „Zobacz też” w obie strony
    // z „instalacja-aplikacji”, „aplikacja-telefon” i „lista-plikow”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_desktop' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o aplikacji Nextcloud na komputerze',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'aplikacja-komputer');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['aplikacja-komputer']);
            if (!$a) return;
            foreach (['instalacja-aplikacji', 'aplikacja-telefon', 'lista-plikow'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Powiadomienia w chmurze plików” (polecenie 2026-11-14: „opisz powiadomienia NC”) + „Zobacz też” w obie strony
    // z „pulpit” i „grupy”; przy okazji ponowny zapis „aplikacja-komputer” (encje &lt; &gt; w liście zakazanych znaków).
    '2026-11_it_portal_cloud_notify' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o powiadomieniach',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'powiadomienia');
            itPortalCloudArticleApply(ITP_SZO_URL, 'aplikacja-komputer');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['powiadomienia']);
            if (!$a) return;
            foreach (['pulpit', 'grupy'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Menu aplikacji i poruszanie się po chmurze” (polecenie 2026-11-14: „opisz launcher i menu nawigacyjne”)
    // + „Zobacz też” w obie strony z „pulpit”, „menu-plikow” i „powiadomienia”. modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_nav' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o menu aplikacji i nawigacji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'menu-aplikacji');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['menu-aplikacji']);
            if (!$a) return;
            foreach (['pulpit', 'menu-plikow', 'powiadomienia'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Ustawienia osobiste w chmurze: profil, język, bezpieczeństwo” (polecenie 2026-11-14 ze zrzutem ustawień)
    // + odsyłacz z „menu-aplikacji” i „Zobacz też” w obie strony z „menu-aplikacji” i „powiadomienia”.
    '2026-11_it_portal_cloud_settings' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o ustawieniach osobistych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'ustawienia-osobiste');
            itPortalCloudArticleApply(ITP_SZO_URL, 'menu-aplikacji');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['ustawienia-osobiste']);
            if (!$a) return;
            foreach (['menu-aplikacji', 'powiadomienia'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: uwaga, że chmura może działać wolno, bo to serwer przedwdrożeniowy (polecenie 2026-11-14), we wstępie i w ramce „Ważne”
    // każdego artykułu. Ponowny zapis wstępu i wszystkich artykułów usługi.
    '2026-11_it_portal_cloud_slow' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: uwaga o wolnym działaniu serwera przedwdrożeniowego',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: artykuł „Aktywność: historia zmian w chmurze” (polecenie 2026-11-14 ze zrzutami /apps/activity) + odsyłacz z „menu-aplikacji”
    // i „Zobacz też” w obie strony z „menu-aplikacji”, „powiadomienia” i „pulpit”.
    '2026-11_it_portal_cloud_activity' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o aplikacji Aktywność',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'aktywnosc');
            itPortalCloudArticleApply(ITP_SZO_URL, 'menu-aplikacji');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['aktywnosc']);
            if (!$a) return;
            foreach (['menu-aplikacji', 'powiadomienia', 'pulpit'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Koordynatorzy IT”: ściąga z linkami do instrukcji dla użytkowników i najczęstszymi pytaniami w artykule „Zarządzanie grupami w chmurze”
    // (polecenie 2026-11-14: „dopisz koordynatorom”). itPortalCloudCoordCheatSheet w modules/it_portal/lib/itPortalCloudSeed.php.
    '2026-11_it_portal_cloud_coord_cheatsheet' => [
        'desc' => 'Portal Usług IT, „Koordynatorzy IT”: ściąga o chmurze',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudCoordApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: artykuł „Pulpit z oknami (Desktop Workspace)” (polecenie 2026-11-14) i w „Koordynatorzy IT” artykuł dla Koordynatorów IT
    // „Ustawienia chmury dla Koordynatorów IT” (polecenie „też dla IT”, „chodzi o Koordynatorów IT”, zrzut Default quotas); odsyłacz w „ustawienia-osobiste”.
    '2026-11_it_portal_cloud_workspace_admin' => [
        'desc' => 'Portal Usług IT: Desktop Workspace dla użytkowników i ustawienia chmury dla Koordynatorów IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'pulpit-roboczy');
            itPortalCloudArticleApply(ITP_SZO_URL, 'ustawienia-osobiste');
            itPortalCloudItAdminApply(ITP_SZO_URL);
            itPortalCloudCoordApply(ITP_SZO_URL);
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = ? AND a.slug = ?";
            $pairs = [[['chmura-plikow', 'pulpit-roboczy'], ['chmura-plikow', 'ustawienia-osobiste']],
                      [['chmura-plikow', 'pulpit-roboczy'], ['koordynatorzy-it', 'administracja-chmury']],
                      [['koordynatorzy-it', 'administracja-chmury'], ['koordynatorzy-it', 'grupy-w-chmurze']]];
            foreach ($pairs as [$x, $y]) {
                $a = db_one($q, $x); $b = db_one($q, $y);
                if (!$a || !$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Chmura plików”: artykuł „Biuro: dokumenty, arkusze i prezentacje w chmurze” ze zrzutami z konta testowego (polecenie 2026-11-14: „opisz Biuro w NC”)
    // + odsyłacz z „menu-aplikacji” i „Zobacz też” w obie strony z „menu-aplikacji” i „lista-plikow”.
    '2026-11_it_portal_cloud_office' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o aplikacji Biuro',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'biuro');
            itPortalCloudArticleApply(ITP_SZO_URL, 'menu-aplikacji');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['biuro']);
            if (!$a) return;
            foreach (['menu-aplikacji', 'lista-plikow'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „EZD”: artykuł „Kopie dokumentów EZD w chmurze (zamiast SharePointa)” (polecenie 2026-11-14: „wypchnij to do pomocy IT”) — po zmianie
    // kopii EZD na FTP + Nextcloud (konto ezdmigracja) i migracji z SharePointa (modules/ezdStorage).
    '2026-11_it_portal_ezd_kopie_article' => [
        'desc' => 'Portal Usług IT, „EZD”: artykuł o kopiach dokumentów EZD w chmurze zamiast SharePointa',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEzdKopieSeed.php';
            itPortalEzdKopieApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: limit 10 GB na konto, większy według uznania administracji (polecenie 2026-11-14) we wstępie usługi i w „menu-plikow”.
    '2026-11_it_portal_cloud_quota' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: limit 10 GB na konto',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: artykuł „Linki publiczne i udostępnianie poza Fundację” (polecenie 2026-11-14: „opisz linki publiczne”, „i dodatkowe”)
    // + odsyłacz z „lista-plikow” i „Zobacz też” w obie strony z „lista-plikow”.
    '2026-11_it_portal_cloud_public_links' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o linkach publicznych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'linki-publiczne');
            itPortalCloudArticleApply(ITP_SZO_URL, 'lista-plikow');
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['linki-publiczne']); $b = db_one($q, ['lista-plikow']);
            if (!$a || !$b) return;
            foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                $ids = itPortalIds($row['related'] ?? null);
                if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
            }
        },
    ],

    // „Chmura plików”: powiadomienia e-mail z chmury przychodzą z chmura.feer@dpoczta.pl (polecenie 2026-11-14) we wstępie usługi,
    // w „powiadomienia” i „linki-publiczne”. Ponowny zapis wstępu i artykułów.
    '2026-11_it_portal_cloud_sender' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: adres nadawcy powiadomień chmura.feer@dpoczta.pl',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: rozwijane grupy w menu bocznym usługi (kolumna itp_articles.menu_group, pole „Grupa w menu” w panelu) i grupy dla
    // „Chmury plików” (polecenie 2026-11-14: „zrób menu rozwijane”); adres nadawcy chmura.feer@dpoczta.pl w ramce „Ważne” każdego artykułu („dodaj”).
    '2026-11_it_portal_menu_groups' => [
        'desc' => 'Portal Usług IT: rozwijane grupy w menu bocznym, grupy „Chmury plików”, nadawca w ramce „Ważne”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudApply(ITP_SZO_URL);
            itPortalCloudMenuApply();
        },
    ],

    // Portal Usług IT: usługa „Konto kursanta” tylko dla grupy „Kursant” — instrukcje dla nowych kont (polecenie 2026-11-14:
    // „W kursant zrób też instrukcje dla kursantów i wrzuć do pomoc IT. Chodzi konkretnie o nowe konta”).
    '2026-11_it_portal_konto_kursanta' => [
        'desc' => 'Portal Usług IT: usługa „Konto kursanta” (nowe konta: panel kursanta i poczta @stud.feer.org.pl)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalKontoKursantaApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_konto_kursanta_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT, „Moja poczta”: krótka instrukcja logowania do skrzynki fundacja@stud.feer.org.pl (polecenie 2026-11-14), bez hasła.
    '2026-11_it_portal_fundacja_stud' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: logowanie do skrzynki fundacja@stud.feer.org.pl',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalFundacjaStudApply(ITP_SZO_URL);
        },
    ],

    // „Konto kursanta”: artykuł o darmowym pakiecie biurowym (LibreOffice, ONLYOFFICE) po wyłączeniu kont @edu (polecenie 2026-11-14 „dodaj też info o ooffice”).
    '2026-11_it_portal_konto_kursanta_office' => [
        'desc' => 'Portal Usług IT, „Konto kursanta”: darmowy pakiet biurowy zamiast Microsoft 365',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalKontoKursantaApply(ITP_SZO_URL);
        },
    ],

    // Pomoc IT dla kursantów (polecenia 2026-11-14): zrzuty ekranu Zimbry w instrukcjach, serwer TITAN niezależny od dPoczty, rekomendacja
    // programu pocztowego, konto Microsoft @edu wyłączone ze względów bezpieczeństwa, a adres @edu jest aliasem @stud.
    // Ponowny zapis „Konta kursanta”, „fundacja@stud” i „Poczty kursanta”.
    '2026-11_it_portal_kursant_zimbra_alias' => [
        'desc' => 'Portal Usług IT: zrzuty Zimbry, TITAN ≠ dPoczta, program pocztowy, @edu jako alias @stud',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPocztaKursantaSeed.php';
            itPortalKontoKursantaApply(ITP_SZO_URL);
            itPortalFundacjaStudApply(ITP_SZO_URL);
            itPortalPocztaKursantaApply(ITP_SZO_URL);
        },
    ],

    // „Konto kursanta”, pakiet biurowy: konta office<nr szkolenia>@feer.org.pl „nie do użytku prywatnego” (poprawka 2026-11-14).
    // Ten sam zapis także po zamianie trzykolumnowych tabel na listy w „Nowe konta” i „pakiet-biurowy” (wąska kolumna treści).
    '2026-11_it_portal_konto_kursanta_listy' => [
        'desc' => 'Portal Usług IT, „Konto kursanta”: tabele zamienione na listy',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalKontoKursantaApply(ITP_SZO_URL);
        },
    ],

    '2026-11_it_portal_konto_kursanta_office_prywatne' => [
        'desc' => 'Portal Usług IT, „Konto kursanta”: konta Office szkolenia nie do użytku prywatnego',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalKontoKursantaApply(ITP_SZO_URL);
        },
    ],

    // „Chmura plików”: artykuł „Ustawienia aplikacji Pliki” ze zrzutem okna ustawień (polecenie 2026-11-14) w grupie „Pliki i udostępnianie”;
    // filtry Rodzaj/Zmodyfikowany/Etykiety/Osoby w „lista-plikow”, odsyłacz z „menu-plikow”; „Zobacz też” z „menu-plikow” i „lista-plikow”.
    '2026-11_it_portal_cloud_files_settings' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o ustawieniach aplikacji Pliki',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            foreach (['ustawienia-plikow', 'lista-plikow', 'menu-plikow'] as $slug) itPortalCloudArticleApply(ITP_SZO_URL, $slug);
            itPortalCloudMenuApply();
            $q = "SELECT a.id FROM itp_articles a JOIN itp_categories c ON c.id = a.category_id WHERE c.slug = 'chmura-plikow' AND a.slug = ?";
            $a = db_one($q, ['ustawienia-plikow']);
            if (!$a) return;
            foreach (['menu-plikow', 'lista-plikow'] as $other) {
                $b = db_one($q, [$other]);
                if (!$b) continue;
                foreach ([[(int)$a['id'], (int)$b['id']], [(int)$b['id'], (int)$a['id']]] as [$id, $add]) {
                    $row = db_one("SELECT related FROM itp_articles WHERE id = ?", [$id]);
                    $ids = itPortalIds($row['related'] ?? null);
                    if (!in_array($add, $ids, true)) { $ids[] = $add; db_exec("UPDATE itp_articles SET related = ? WHERE id = ?", [json_encode($ids), $id]); }
                }
            }
        },
    ],

    // „Moja poczta”: artykuł „dPoczta.pl: co jest co” i poprawki „Podpis”, „Autoresponder”, „Weryfikacja dwuetapowa” według zrzutów dPoczta.pl
    // (polecenie 2026-11-14: „szybki opis dpoczta.pl, co jest co, stopka”). Ponowny zasiew wszystkich artykułów usługi (related zostaje).
    '2026-11_it_portal_dpoczta_overview' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: przegląd dPoczta.pl i poprawki według ekranów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
        },
    ],

    // „fundacja@stud.feer.org.pl” dotyczy kursantów (polecenie 2026-11-14): artykuł fundacja-stud przeniesiony z „Mojej poczty” do „Poczty kursanta”.
    '2026-11_it_portal_fundacja_stud_move' => [
        'desc' => 'Portal Usług IT: artykuł o skrzynce fundacja@stud przeniesiony do „Poczty kursanta”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalFundacjaStudApply(ITP_SZO_URL);
        },
    ],

    // „Moja poczta”: pożegnanie z pocztą Outlook w Microsoft 365 we wstępie i w „poczta-w-telefonie” (polecenie 2026-11-14).
    '2026-11_it_portal_dpoczta_outlook_bye' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: pożegnanie z Outlookiem w Microsoft 365',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
        },
    ],

    // „Moja poczta”: brakującą starą wiadomość można znaleźć na office.com, logując się nowym hasłem (polecenie 2026-11-14).
    '2026-11_it_portal_dpoczta_office_old_mail' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: stare wiadomości na office.com',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
        },
    ],

    // „Moja poczta”: artykuł „Ważne i przydatne ustawienia poczty” (Preferencje: Interfejs użytkownika, Tworzenie wiadomości, Opcje podpisów)
    // ze zrzutem dp-tworzenie-wiadomosci.jpg i część „Żeby stopka wstawiała się sama” w „podpis-w-poczcie” (polecenie 2026-11-14: „ważne i fajne ustawienia”).
    '2026-11_it_portal_dpoczta_settings' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: ważne ustawienia dPoczty ze zrzutem',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
        },
    ],

    // „Moja poczta”: CleanBox według ekranów (czułość „Średnia (zalecana)”, zaufane *@feer.org.pl, czarna lista odrzuca przy dostarczaniu,
    // reguły globalne) i „z części Hasło nie korzystamy” w „dpoczta-co-jest-co” (polecenie 2026-11-14 ze zrzutami).
    '2026-11_it_portal_dpoczta_cleanbox' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: CleanBox i część Hasło według ekranów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
        },
    ],

    // „Moja poczta”: zachęta do 2FA (wstęp, artykuł, „co jest co”), Foldery/Odpowiedzi/Pomoc według ekranów i rozwijane grupy menu
    // (polecenia 2026-11-14: „zachęcamy do 2fa”, „też zrób kategorie”).
    '2026-11_it_portal_dpoczta_groups_2fa' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: zachęta do 2FA i grupy w menu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Chmura plików”: zrzut ustawień osobistych (Profile & contact) w „ustawienia-osobiste” (polecenie 2026-11-14: „dodaj screeny mimo danych”).
    '2026-11_it_portal_cloud_settings_shot' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: zrzut ustawień osobistych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'ustawienia-osobiste');
        },
    ],

    // „Moja poczta”: zrzut strony logowania dPoczta.pl w „logowanie-dpoczta” i ostrzeżenie przed linkiem „Nie pamiętasz hasła?” (polecenie 2026-11-14).
    '2026-11_it_portal_dpoczta_login_shot' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: zrzut strony logowania dPoczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: zrzuty dPoczty z sesji 2026-11-14 (skrzynka z zamazaną listą, ustawienia, foldery, preferencje, autoresponder, 2FA, CleanBox,
    // tożsamość, odpowiedzi, PGP), artykuł „Szyfrowanie PGP”, dPoczta = klient dostawcy, filtr spamu łagodniejszy niż w Outlooku, „Odpowiedzi”.
    '2026-11_it_portal_dpoczta_shots_pgp' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: zrzuty dPoczty i artykuł o PGP',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: dPoczta prostsza od Outlooka (polecenie 2026-11-14) we wstępie i w „dpoczta-co-jest-co”.
    '2026-11_it_portal_dpoczta_simpler' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: dPoczta prostsza od Outlooka',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: „Filtry i przekierowanie poczty” przepisane według ekranu dPoczty (Moje filtry dpoczta.pl, Nazwa filtru, Filtr włączony, Zakres,
    // Reguły, Akcje) ze zrzutem formularza (polecenie 2026-11-14: „opisz filtry w dPoczcie”).
    '2026-11_it_portal_dpoczta_filters' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: filtry w dPoczcie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuł „Folder Wysłane w programie pocztowym i w telefonie” z odsyłaczami do bazy wiedzy dhosting (Outlook, iPhone, Thunderbird,
    // Mail na Macu), część o GreyList w „spam-i-zaufani-nadawcy”, źródło wiadomości (eml) w „co jest co”, odsyłacze do instrukcji filtrów i kontaktów; import/eksport kontaktów
    // tylko dla Koordynatorów IT („jeżeli nie jesteś Koordynatorem IT, nie ruszaj”)
    // dostawcy (polecenie 2026-11-14 z linkami i zrzutami pomocy dhosting).
    '2026-11_it_portal_dpoczta_sent_greylist' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: folder Wysłane w programach i GreyList',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuł „Wiadomości nie dochodzą: co sprawdzić” i instrukcje konfiguracji dostawcy w „poczta-w-telefonie” (polecenie 2026-11-14
    // z linkami do kategorii pomocy dhosting: konfiguracja programów pocztowych, problemy z odbiorem wiadomości).
    '2026-11_it_portal_dpoczta_delivery_help' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: problemy z odbiorem i instrukcje dostawcy',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: PGP przeznaczone dla Zarządu (polecenie 2026-11-14: „PGP dla Zarządu jest”), opcje szyfrowania w oknie pisania i odsyłacz
    // do instrukcji dostawcy „Jak mogę wysłać zaszyfrowaną wiadomość?”.
    '2026-11_it_portal_dpoczta_pgp_board' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: PGP dla Zarządu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: kalendarz dPoczty według ekranów (Stwórz, widoki, karty wydarzenia, Udostępnij/Opublikuj/Synchronizacja CalDAV/Import) ze zrzutami
    // i nowy artykuł „dPoczta a Outlook: najważniejsze różnice” (polecenia 2026-11-14: „opisz kalendarz w dPoczcie”, „wypisz różnice między dPoczta a Outlook”).
    '2026-11_it_portal_dpoczta_calendar_diff' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: kalendarz i różnice z Outlookiem',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuł „Kontakty w dPoczcie” (zrzut z zamazaną listą), Zadania w SZO zamiast dPoczty, Seafile dla IT i Zarządu w „Duże załączniki”
    // (polecenia 2026-11-14: „opisz kontakty”, „zadań nie używamy, są od tego /tasks w SZO”, „Seafile to osobna szyfrowana usługa dla IT i Zarządu”).
    '2026-11_it_portal_dpoczta_contacts_tasks' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: kontakty, zadania w SZO, Seafile',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: podstrona „dPoczta: spis funkcji” z linkami do wszystkich instrukcji, pierwsza w grupie „Pierwsze kroki”, przypięta na Start
    // (polecenie 2026-11-14: „zróbmy podstronę dPoczta, spis funkcji”).
    '2026-11_it_portal_dpoczta_features' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: spis funkcji dPoczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuł „Preferencje dPoczty: wszystkie działy po kolei” (odczytane z konta 2026-11-14: Interfejs, Widok skrzynki, Wyświetlanie,
    // Tworzenie, Książka adresowa, Foldery specjalne, Szyfrowanie, Ustawienia serwera, Pasek boczny, Wygląd, Kalendarz) + pozycja w spisie funkcji.
    '2026-11_it_portal_dpoczta_prefs' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: wszystkie Preferencje dPoczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: nowa strona wstępu (dhosting.pl i dPoczta, od czego zacząć) i artykuł „Jaki jest mój adres e-mail i hasło?” (rodzaje kont: osobiste,
    // funkcyjne z pełnomocnictwem, techniczne; wzór loginu; hasło SMS-em po umowie) — polecenia 2026-11-14 z tekstem od użytkownika.
    '2026-11_it_portal_dpoczta_intro_accounts' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: wstęp i rodzaje kont pocztowych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuły „Konta funkcyjne w dPoczcie” i „Szybkie spotkanie online: Jitsi Meet”, odsyłacze w spisie funkcji, kalendarzu
    // i „adres-i-haslo” (polecenia 2026-11-14: „opisz konta funkcyjne w dPoczcie”, „nowa rzecz meet.jit.si, szybko skorzystać, jak potrzebujesz spotkania”;
    // „spotkania ogólnie robimy na Zoom, mamy 2 licencje, więcej info wkrótce”).
    '2026-11_it_portal_dpoczta_functional_jitsi' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: konta funkcyjne i Jitsi Meet',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuły „Wiadomości w dPoczcie” (ze zrzutem okna pisania) i „Fathom: notatki ze spotkań online” (domyślnie podłączony do
    // edukacja@feer.org.pl), pozycje w spisie funkcji (polecenia 2026-11-14: „opisz wiadomości w dPoczcie”, „nowa rzecz fathom.ai”; spotkania
    // szkoleniowe zakładane automatycznie przy dodaniu grupy, stały link, albo z roli dydaktyka w panelu).
    '2026-11_it_portal_dpoczta_messages_fathom' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: wiadomości i Fathom',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // „Moja poczta”: artykuł „Spotkanie na Zoomie: jak je zamówić” (2 licencje, szkoleniowe automatycznie, pozostałe 2 do 3 dni wcześniej mailem
    // na jarek@feer.org.pl albo w Helpdesku) + odsyłacze w Jitsi, Fathom i spisie funkcji (polecenie 2026-11-14).
    '2026-11_it_portal_dpoczta_zoom' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: jak zamówić spotkanie na Zoomie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // Trzy osobne usługi portalu: „Zoom”, „Jitsi Meet”, „Fathom” zamiast artykułów w „Mojej poczcie” (polecenie 2026-11-14, wybór: trzy osobne usługi;
    // edukacja@feer.org.pl = konto techniczne do spotkań edukacyjnych): przeniesienie wierszy, potem zasiew poczty.
    '2026-11_it_portal_meeting_services' => [
        'desc' => 'Portal Usług IT: usługi Zoom, Jitsi Meet i Fathom',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalMeetingServicesApply(ITP_SZO_URL);
            itPortalDpocztaApply(ITP_SZO_URL);
            itPortalDpocztaMenuApply();
        },
    ],

    // Nowa usługa „Zadania w SZO” z pięcioma artykułami (pierwsze kroki, praca z zadaniem, powiadomienia i iCal, zadania z e-maila, funkcje dla liderów)
    // w grupach „Dla każdego” / „Dla liderów obszarów” (polecenie 2026-11-14: „opisz zadania w SZO”). modules/it_portal/lib/itPortalZadaniaSeed.php.
    '2026-11_it_portal_zadania_szo' => [
        'desc' => 'Portal Usług IT: usługa „Zadania w SZO”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalZadaniaSeed.php';
            itPortalZadaniaApply(ITP_SZO_URL);
        },
    ],

    // „EZD”: artykuł „Drukowanie etykiet w EZD: adresowe i z kodem dokumentu” (książka nadawcza RPW-W i Rejestr dokumentów; polecenie 2026-11-14).
    '2026-11_it_portal_ezd_etykiety' => [
        'desc' => 'Portal Usług IT, „EZD”: drukowanie etykiet',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEzdEtykietySeed.php';
            itPortalEzdEtykietyApply(ITP_SZO_URL);
        },
    ],

    // „EZD”: wstęp usługi i artykuły „Pierwsze kroki”, „Korespondencja: dziennik podawczy i książka nadawcza”, „Koszulki, pisma i dekretacje”;
    // grupy menu Na start / Codzienna praca / Narzędzia (polecenie 2026-11-14: „opisz EZD”). modules/it_portal/lib/itPortalEzdOgolnySeed.php.
    '2026-11_it_portal_ezd_ogolny' => [
        'desc' => 'Portal Usług IT, „EZD”: wstęp i artykuły ogólne',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEzdOgolnySeed.php';
            itPortalEzdOgolnyApply(ITP_SZO_URL);
        },
    ],

    // Nowa usługa „Podpis kwalifikowany (CenCert)” z artykułem o używaniu, odnawianiu i przenoszeniu certyfikatu (polecenie 2026-11-14 z listą instrukcji CenCert).
    '2026-11_it_portal_cencert' => [
        'desc' => 'Portal Usług IT: usługa „Podpis kwalifikowany (CenCert)”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCencertSeed.php';
            itPortalCencertApply(ITP_SZO_URL);
        },
    ],

    // „Helpdesk”: wstęp usługi i artykuły „Jak zgłosić problem w Helpdesku IT” i „Co dzieje się ze zgłoszeniem” (polecenie 2026-11-14: „opisz Helpdesk”).
    '2026-11_it_portal_helpdesk' => [
        'desc' => 'Portal Usług IT, „Helpdesk”: wstęp i instrukcje zgłoszeń',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalHelpdeskSeed.php';
            itPortalHelpdeskApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: grupy kafli na stronie „Usługi” (kolumna itp_categories.tile_group, pole w edycji usługi) i przypisanie obecnych usług
    // (polecenie 2026-11-14: „grupuj” ze zrzutem strony Usługi). Kolejność grup = kolejność usług (sort_order) ustawiana tutaj.
    '2026-11_it_portal_tile_groups' => [
        'desc' => 'Portal Usług IT: grupy kafli na stronie Usługi',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/logic/itPortal.php';
            itPortalMigrate();
            $map = [
                'Konto i logowanie'          => ['moj-login', 'konto-i-hasla', 'migracja'],
                'Poczta'                     => ['moja-poczta', 'microsoft-365'],
                'Spotkania online'           => ['zoom', 'jitsi-meet', 'fathom'],
                'Pliki, dokumenty i zadania' => ['chmura-plikow', 'ezd', 'zadania-szo', '@Zmiana danych'],
                'Bezpieczeństwo i dostęp'    => ['bezpieczenstwo', 'vpn', 'podpis-kwalifikowany'],
                'Dla kursantów'              => ['konto-kursanta', 'poczta-kursanta'],
                'Pomoc i wsparcie'           => ['helpdesk', 'koordynatorzy-it'],
            ];
            $sort = 0;
            foreach ($map as $group => $slugs) {
                foreach ($slugs as $s) {
                    $sort += 10;
                    if ($s[0] === '@') db_exec("UPDATE itp_categories SET tile_group = ?, sort_order = ? WHERE name LIKE ?", [$group, $sort, substr($s, 1) . '%']);
                    else db_exec("UPDATE itp_categories SET tile_group = ?, sort_order = ? WHERE slug = ?", [$group, $sort, $s]);
                }
            }
        },
    ],

    // Nowa usługa „Panel współpracownika” (grupa „Konto i logowanie”) z artykułami „Mój panel w SZO” i „Zmiana swoich danych w SZO” (pola formularza,
    // wniosek SZD podpisywany kodem, akceptacja rachunku, wnioski SZD/SKK/UPO1–3/DYD1) — polecenia 2026-11-14. modules/it_portal/lib/itPortalPanelSeed.php.
    '2026-11_it_portal_panel' => [
        'desc' => 'Portal Usług IT: usługa „Panel współpracownika”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPanelSeed.php';
            itPortalPanelApply(ITP_SZO_URL);
            db_exec("UPDATE itp_categories SET tile_group = 'Konto i logowanie', sort_order = 15 WHERE slug = 'panel-wspolpracownika'");
        },
    ],

    // Ukrycie ręcznie założonej usługi „Zmiana danych w systemie” (is_active = 0, nic nie jest kasowane) — zastępuje ją usługa „Panel współpracownika”
    // z artykułem „Zmiana swoich danych w SZO” (polecenie 2026-11-14: „ukryj starą”). Cofnięcie: is_active = 1 w panelu portalu.
    '2026-11_it_portal_hide_old_data_change' => [
        'desc' => 'Portal Usług IT: ukrycie starej usługi „Zmiana danych w systemie”',
        'run'  => static function (): void {
            db_exec("UPDATE itp_categories SET is_active = 0, updated_at = datetime('now') WHERE name LIKE 'Zmiana danych w systemie%' AND slug <> 'panel-wspolpracownika'");
        },
    ],

    // Portal Usług IT, usługa „VPN”: wstęp i artykuł „Dostęp do VPN: wniosek i połączenie” (NordVPN + OpenVPN, BEZ adresów serwerów, są poufne)
    // — polecenie 2026-11-14. modules/it_portal/lib/itPortalVpnSeed.php.
    '2026-11_it_portal_vpn' => [
        'desc' => 'Portal Usług IT, „VPN”: wstęp i dostęp do VPN',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalVpnSeed.php';
            itPortalVpnApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „Aktywacja konta w SZO” (kod aktywacyjny, Aktywuj konto danymi z umowy + SMS, oświadczenia online
    // TYLKO dla zawierających umowę zlecenie) — polecenia 2026-11-14. modules/it_portal/lib/itPortalAktywacjaSeed.php.
    '2026-11_it_portal_aktywacja' => [
        'desc' => 'Portal Usług IT, „Mój login”: aktywacja konta w SZO',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAktywacjaSeed.php';
            itPortalAktywacjaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „Logowanie do SZO: ekran logowania krok po kroku” (nowy ekran logowania z 2026-11-14, zrzut
    // img/szo-logowanie.jpg) + ramka „stan na 14.11.2026, godz. 5:30, trwa migracja” w artykule o aktywacji konta — polecenia 2026-11-14.
    '2026-11_it_portal_logowanie_szo' => [
        'desc' => 'Portal Usług IT, „Mój login”: logowanie do SZO, ramka „stan na”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalLogowanieSzoSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAktywacjaSeed.php';
            itPortalLogowanieSzoApply(ITP_SZO_URL);
            itPortalAktywacjaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuły „CPL, czyli Centralny Portal Logowania” i „Kod IKA, czyli Indywidualny Kod Autoryzacyjny”
    // (z ramką „stan na 14.11.2026, godz. 5:30”) — polecenie 2026-11-14. modules/it_portal/lib/itPortalCplIkaSeed.php.
    '2026-11_it_portal_cpl_ika' => [
        'desc' => 'Portal Usług IT, „Mój login”: CPL i kod IKA',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCplIkaSeed.php';
            itPortalCplIkaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Kod IKA”: „redaktorzy” → „koordynatorzy” (polecenie 2026-11-14). Ponowne zastosowanie itPortalCplIkaSeed.php.
    '2026-11_it_portal_cpl_ika_koordynatorzy' => [
        'desc' => 'Portal Usług IT, „Kod IKA”: koordynatorzy zamiast redaktorów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCplIkaSeed.php';
            itPortalCplIkaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: zleceniobiorca loguje się prywatnym e-mailem i nadanym hasłem; kursant nie ma dostępu do SZO
    // (CPL, IKA, Logowanie do SZO, Aktywacja konta) — polecenia 2026-11-14. Ponowne zastosowanie seedów.
    '2026-11_it_portal_login_zlecenie_kursant' => [
        'desc' => 'Portal Usług IT, „Mój login”: zleceniobiorcy i kursanci w instrukcjach logowania',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalLogowanieSzoSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAktywacjaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCplIkaSeed.php';
            itPortalLogowanieSzoApply(ITP_SZO_URL);
            itPortalAktywacjaApply(ITP_SZO_URL);
            itPortalCplIkaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „IAM: czym jest i jakie są moje dane logowania” — polecenie 2026-11-14.
    // modules/it_portal/lib/itPortalIamSeed.php.
    '2026-11_it_portal_iam' => [
        'desc' => 'Portal Usług IT, „Mój login”: IAM i moje dane logowania',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalIamSeed.php';
            itPortalIamApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „System Tożsamości: Twoje konto o koncie” (sekcje /tozsamosc) — polecenie 2026-11-14.
    // modules/it_portal/lib/itPortalTozsamoscSeed.php.
    '2026-11_it_portal_tozsamosc' => [
        'desc' => 'Portal Usług IT, „Mój login”: System Tożsamości',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: prosty opis powiązania IAM z Systemem Tożsamości (legitymacja i klucz) w artykułach „IAM”
    // i „System Tożsamości” — polecenie 2026-11-14. Ponowne zastosowanie itPortalIamSeed.php i itPortalTozsamoscSeed.php.
    '2026-11_it_portal_iam_tozsamosc_link' => [
        'desc' => 'Portal Usług IT, „Mój login”: IAM a System Tożsamości',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalIamApply(ITP_SZO_URL);
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Mój login”: artykuł „Logowanie jednokrotne w Systemie Tożsamości: konto IAM i hasło” — polecenie 2026-11-14.
    // modules/it_portal/lib/itPortalSsoSekcjaSeed.php.
    '2026-11_it_portal_sso_sekcja' => [
        'desc' => 'Portal Usług IT, „Mój login”: Logowanie jednokrotne w Systemie Tożsamości',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSsoSekcjaSeed.php';
            itPortalSsoSekcjaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „System Tożsamości”: sekcja „Czym jest Entra ID” — polecenie 2026-11-14. Ponowne zastosowanie itPortalTozsamoscSeed.php.
    '2026-11_it_portal_tozsamosc_entra' => [
        'desc' => 'Portal Usług IT, „System Tożsamości”: Entra ID',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja”: artykuł „IAM i hasła w migracji: co się dzieje krok po kroku” ze ściągawką „Jak się nie pogubić
    // w hasłach i loginach” — polecenia 2026-11-14. modules/it_portal/lib/itPortalMigracjaIamSeed.php.
    '2026-11_it_portal_migracja_iam' => [
        'desc' => 'Portal Usług IT, „Migracja”: IAM i hasła krok po kroku',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaIamSeed.php';
            itPortalMigracjaIamApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: bez kropki po pytajniku w cudzysłowie („Nie pamiętasz hasła?”, nie „…?”.) — polecenie 2026-11-14 „popraw pytajnik
    // w seederach”. Ponownie wgrywa artykuły, których dotyczy poprawka.
    '2026-11_it_portal_question_mark_fix' => [
        'desc' => 'Portal Usług IT: interpunkcja po pytajniku w cudzysłowie',
        'run'  => static function () use ($ROOT): void {
            $L = $ROOT . '/modules/it_portal/lib/';
            require_once $L . 'itPortalSzoLinks.php';
            foreach (['itPortalLogowanieSzoSeed.php', 'itPortalAktywacjaSeed.php', 'itPortalCplIkaSeed.php', 'itPortalChatbotSeed.php', 'itPortalFirstLoginSeed.php', 'itPortalDpocztaSeed.php'] as $f) require_once $L . $f;
            itPortalLogowanieSzoApply(ITP_SZO_URL);
            itPortalAktywacjaApply(ITP_SZO_URL);
            itPortalCplIkaApply(ITP_SZO_URL);
            itPortalChatbotApply(ITP_SZO_URL);
            itPortalFirstLoginApply(ITP_SZO_URL);
            itPortalDpocztaApply(ITP_SZO_URL, false, ['logowanie-dpoczta']);
        },
    ],

    // Portal Usług IT, „IAM i hasła w migracji”: krok „Przenieś pocztę” z odnośnikiem do /migracjapoczty (jak w artykule „Migracja”) — 2026-11-14.
    '2026-11_it_portal_migracja_iam_poczta' => [
        'desc' => 'Portal Usług IT, „IAM i hasła w migracji”: krok „Przenieś pocztę”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaIamSeed.php';
            itPortalMigracjaIamApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja” i „IAM i hasła w migracji”: krok „Przenieś pocztę” — pocztę mógł już przenieść administrator (2026-11-14).
    '2026-11_it_portal_migracja_admin_moved' => [
        'desc' => 'Portal Usług IT, „Migracja”: pocztę mógł przenieść administrator',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaIamSeed.php';
            itPortalMigracjaApply(ITP_SZO_URL);
            itPortalMigracjaIamApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: artykuł „Nowe hasło krok po kroku” (konto-i-hasla) i pojęcia UID, Entra ID, „Identyfikator obiektu Entra ID”
    // w słowniczku — polecenia 2026-11-14. itPortalNoweHasloSeed.php, itPortalGlossarySeed.php.
    '2026-11_it_portal_nowe_haslo' => [
        'desc' => 'Portal Usług IT: Nowe hasło krok po kroku, słowniczek UID i Entra ID',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalNoweHasloSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalGlossarySeed.php';
            itPortalNoweHasloApply(ITP_SZO_URL);
            itPortalGlossaryApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja”: artykuł „Migracja poczty krok po kroku i gdzie są Twoje pliki” — polecenie 2026-11-14.
    // modules/it_portal/lib/itPortalMigracjaPocztySeed.php.
    '2026-11_it_portal_migracja_poczty' => [
        'desc' => 'Portal Usług IT, „Migracja”: migracja poczty krok po kroku, gdzie są pliki',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaPocztySeed.php';
            itPortalMigracjaPocztyApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja poczty krok po kroku”: sekcja „Dlaczego 5 GB, skoro w Microsoft 365 był 1 TB” — polecenie 2026-11-14.
    '2026-11_it_portal_migracja_poczty_quota' => [
        'desc' => 'Portal Usług IT, „Migracja poczty”: 5 GB a 1 TB',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaPocztySeed.php';
            itPortalMigracjaPocztyApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja poczty”: skrzynka w Microsoft 365 miała 50 GB (polecenie 2026-11-14).
    '2026-11_it_portal_migracja_poczty_50gb' => [
        'desc' => 'Portal Usług IT, „Migracja poczty”: skrzynka M365 50 GB',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaPocztySeed.php';
            itPortalMigracjaPocztyApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Migracja” i „Czym jest IAM, a czym poczta”: rozmiar skrzynki (M365 50 GB / OneDrive 1 TB → 5 GB + chmura 10 GB) — 2026-11-14.
    '2026-11_it_portal_migracja_mailbox_size' => [
        'desc' => 'Portal Usług IT, „Migracja”: rozmiar skrzynki',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalMigracjaSeed.php';
            itPortalMigracjaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: wyjaśnienie „404 Nie znaleziono” na logto.feer.org.pl (adres wpisany ręcznie, zakładka, „Wstecz”) w artykułach
    // „Logowanie do SZO”, „IAM”, „Logowanie do chmury plików”, słowniczku i „Czym jest IAM, a czym poczta” — polecenie 2026-11-14.
    '2026-11_it_portal_logto_404' => [
        'desc' => 'Portal Usług IT: błąd 404 na stronie logowania IAM',
        'run'  => static function () use ($ROOT): void {
            $L = $ROOT . '/modules/it_portal/lib/';
            require_once $L . 'itPortalSzoLinks.php';
            foreach (['itPortalLogowanieSzoSeed.php', 'itPortalIamSeed.php', 'itPortalGlossarySeed.php', 'itPortalMigracjaSeed.php', 'itPortalCloudSeed.php'] as $f) require_once $L . $f;
            itPortalLogowanieSzoApply(ITP_SZO_URL);
            itPortalIamApply(ITP_SZO_URL);
            itPortalGlossaryApply(ITP_SZO_URL);
            itPortalMigracjaApply(ITP_SZO_URL);
            itPortalCloudArticleApply(ITP_SZO_URL, 'logowanie');
        },
    ],

    // Portal Usług IT, „Mój login”: logowanie do panelu strony feer.org.pl (CMS) przez logowanie jednokrotne (polecenie 2026-11-14).
    '2026-11_it_portal_cms_login_article' => [
        'desc' => 'Portal Usług IT, „Mój login”: artykuł „Logowanie do panelu strony feer.org.pl (CMS)”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCmsLoginSeed.php';
            itPortalCmsLoginApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Chmura plików”: kalendarz i kontakty z chmury (CalDAV, CardDAV) w dPoczcie, telefonie i programach; strona SZO /kalendarz-kontakty (polecenie 2026-11-14).
    '2026-11_it_portal_cloud_dav_article' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł „Kalendarz i kontakty z chmury w poczcie, telefonie i programie”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDavSeed.php';
            itPortalDavApply(ITP_SZO_URL);
        },
    ],

    // Ten sam artykuł z częścią „Kalendarz i kontakty z Microsoft 365” (import przez Graph, modules/cloudDav/logic/PimImport.php; polecenie 2026-11-14).
    '2026-11_it_portal_cloud_dav_article_m365' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł o kalendarzu i kontaktach z chmury, część o przenoszeniu z Microsoft 365',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDavSeed.php';
            itPortalDavApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „CPL, czyli Centralny Portal Logowania”: opis wyglądu po przebudowie ekranów wejścia (jasna karta, nagłówek
    // „Centralny Portal Logowania” zamiast paska „CPL Portal” z kropkami) — 2026-11-14. Ponowne zastosowanie itPortalCplIkaSeed.php.
    '2026-11_it_portal_cpl_new_look' => [
        'desc' => 'Portal Usług IT, „Mój login”: CPL w nowym wyglądzie ekranów logowania',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCplIkaSeed.php';
            itPortalCplIkaApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: usługa „Ankieter” (formularz.feer.org.pl) z dokumentacją IT, w tym SSO przez Logto (polecenie 2026-11-14).
    '2026-11_it_portal_ankieter' => [
        'desc' => 'Portal Usług IT: usługa „Ankieter” (ankiety i formularze, logowanie jednokrotne przez Logto, serwer, kopie)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAnkieterSeed.php';
            itPortalAnkieterApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_ankieter_seed.php [--dry-run]
        },
    ],

    // Pomoc IT: artykuły Ankietera „Dla IT” tylko dla roli IT (itp_articles.it_only, users.it_staff), SSO już nie przypięte (polecenie 2026-11-14).
    '2026-11_it_portal_ankieter_it_only' => [
        'desc' => 'Portal Usług IT: artykuły Ankietera dla IT widoczne tylko dla administratorów i kont z rolą IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAnkieterSeed.php';
            itPortalAnkieterApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT, „Koordynatorzy IT”: artykuł o roli IT i artykułach „tylko dla IT” (polecenie 2026-11-14).
    '2026-11_it_portal_rola_it_article' => [
        'desc' => 'Portal Usług IT, „Koordynatorzy IT”: artykuł „Rola IT: kto czyta artykuły dla działu IT”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalRolaItSeed.php';
            itPortalRolaItApply(ITP_SZO_URL);
        },
    ],

    // Pomoc IT: usługi z samą grupą „IT” domyślnie tylko dla roli IT; artykuł „Rola IT” otwarty dla wszystkich (it_only = -1) i opisuje to (2026-11-14).
    '2026-11_it_portal_it_services_locked' => [
        'desc' => 'Portal Usług IT: usługi tylko dla grupy IT wymagają roli IT, artykuł „Rola IT” otwarty i zaktualizowany',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalRolaItSeed.php';
            itPortalRolaItApply(ITP_SZO_URL);
        },
    ],

    // Przywrócenie instrukcji kursantów ukrytych 14.11.2026 przez zbyt szeroką regułę seedera dPoczty („Office 365” w treści
    // + „poczta” w tytule w dowolnej usłudze). Zgłoszenie użytkownika: w „Poczcie kursanta” został tylko artykuł o fundacja@stud.
    // Ponowny zapis obu seedów kursanckich ustawia is_published = 1 (nadpisuje ich własne artykuły, innych nie rusza).
    '2026-11_it_portal_kursant_unhide' => [
        'desc' => 'Portal Usług IT: przywrócenie artykułów „Poczta kursanta” i „Konto kursanta” ukrytych przez seeder dPoczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPocztaKursantaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKontoKursantaSeed.php';
            itPortalPocztaKursantaApply(ITP_SZO_URL);   // ręcznie: php cli/it_portal_poczta_kursanta_seed.php
            itPortalKontoKursantaApply(ITP_SZO_URL);    // ręcznie: php cli/it_portal_konto_kursanta_seed.php
        },
    ],

    // Portal Usług IT: usługa „Polecenia administracyjne” tylko dla IT (jedyna grupa „IT”) z poleceniami serwera SZO: foldery Zadań
    // w chmurze, konto API Nextclouda, poczta Zadań, reset haseł, zasiewy Pomocy IT (polecenia 2026-11-14 „dodaj to do /uslugi-it,
    // ogólnie tego typu polecenia dodawaj, tylko dla IT”). Kolejne polecenia: nowy artykuł w seedzie + nowa migracja.
    '2026-11_it_portal_polecenia_it' => [
        'desc' => 'Portal Usług IT: usługa „Polecenia administracyjne” (tylko dla IT) z poleceniami serwera SZO',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);   // ręcznie: php cli/it_portal_polecenia_it_seed.php
        },
    ],

    // Portal Usług IT, „Polecenia administracyjne” (tylko dla IT): artykuł „Skrót mydevil w poleceniach ssh” (skąd się bierze
    // ssh mydevil: własny klucz, wpis w ~/.ssh/config, klucz w authorized_keys, odebranie dostępu) i odnośnik w „Jak uruchamiać”.
    // Polecenie użytkownika 2026-11-14 „Zrób artykuł dla IT: skąd wziąć ten prefix mydevil w ssh”. Seed nadpisuje artykuły usługi.
    '2026-11_it_portal_polecenia_it_ssh' => [
        'desc' => 'Portal Usług IT: artykuł „Skrót mydevil w poleceniach ssh” w usłudze „Polecenia administracyjne”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);   // ręcznie: php cli/it_portal_polecenia_it_seed.php
        },
    ],

    // „Polecenia administracyjne”: artykuł „Tokeny API na komputerze: Mac i Windows” (pęk kluczy macOS, SecretManagement w PowerShellu;
    // token Cloudflare do feer-dns). Polecenie użytkownika 2026-11-14 „dodaj też do pomocy IT info, jak w Windowsie i Maku wgrywać tokeny lokalne”.
    '2026-11_it_portal_polecenia_it_tokeny' => [
        'desc' => 'Portal Usług IT, „Polecenia administracyjne”: artykuł o tokenach API na Macu i Windowsie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);
        },
    ],

    // DNS feer.org.pl (DNSControl w feer-dns), autokonfiguracja poczty dPoczty (autoconfig, autodiscover, SRV) i it.feer.org.pl przez Worker
    // Cloudflare „przekierowanie-it”: artykuł dla IT w „Poleceniach administracyjnych” oraz dopisek w „Poczcie w telefonie” (tylko ten artykuł
    // seeda dPoczty, bez wstępu i ukrywania). Polecenie użytkownika 2026-11-14 „zrób dokumentację na pomoc IT”.
    '2026-11_it_portal_dns_autokonfiguracja' => [
        'desc' => 'Portal Usług IT: artykuł IT o DNS, autokonfiguracji poczty i it.feer.org.pl; autokonfiguracja w „Poczcie w telefonie”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);
            itPortalDpocztaApply(ITP_SZO_URL, false, ['poczta-w-telefonie']);
        },
    ],

    // Dopisek: autowykrywanie poczty skonfigurowane, logowanie zwykłym hasłem, bez OAuth (polecenie użytkownika 2026-11-14
    // „dopisz, że skonfigurowane jest autowykrywanie i nie bawimy się w oauthy”) — „Poczta w telefonie” i artykuł IT o DNS.
    '2026-11_it_portal_autowykrywanie_bez_oauth' => [
        'desc' => 'Portal Usług IT: autowykrywanie poczty i logowanie hasłem bez OAuth w „Poczcie w telefonie” i artykule IT o DNS',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);
            itPortalDpocztaApply(ITP_SZO_URL, false, ['poczta-w-telefonie']);
        },
    ],

    // „Chmura plików”, artykuł „Biuro”: sekcja o programie Nextcloud Office na komputer (Windows, Mac z procesorem Apple, Linux),
    // polecenie użytkownika 2026-11-14. Tylko ten artykuł (wstęp i reszta usługi bez zmian).
    '2026-11_it_portal_cloud_office_desktop' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: Nextcloud Office na komputerze w artykule „Biuro”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCloudSeed.php';
            itPortalCloudArticleApply(ITP_SZO_URL, 'biuro');
        },
    ],

    // „Polecenia administracyjne” (tylko IT): artykuł o migratorze poczty (/migracjaadmin, /migracjapoczty, agenty dhosting_copy
    // i dhosting_suspend, ustawienia dhosting_*). Polecenie użytkownika 2026-11-14 „i opisz do pomocy IT migratora”.
    '2026-11_it_portal_polecenia_it_migrator' => [
        'desc' => 'Portal Usług IT, „Polecenia administracyjne”: artykuł o migratorze poczty',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPoleceniaItSeed.php';
            itPortalPoleceniaItApply(ITP_SZO_URL);
        },
    ],


    // Logto przyjmuje adres e-mail albo login z kreską dolną (jan_kowalski) przy tym samym haśle (polecenie 2026-11-14).
    // Artykuły dla osób: pełne wyjaśnienie „Skąd kreska dolna” w moj-login/iam, odnośniki w logowanie-jednokrotne i chmura-plikow/logowanie,
    // poprawki w migracja/iam-i-hasla, tabeli loginów w usłudze „Migracja” i ściądze koordynatorów. Dla IT artykuł
    // „Logto: strona logowania (metody, podpowiedź, teksty, wygląd)” w „Polecenia administracyjne”.
    '2026-11_it_portal_logto_logowanie' => [
        'desc' => 'Portal Usług IT: logowanie jednokrotne adresem e-mail albo loginem z kreską dolną, artykuł IT o stronie logowania Logto',
        'run'  => static function () use ($ROOT): void {
            $L = $ROOT . '/modules/it_portal/lib/';
            require_once $L . 'itPortalSzoLinks.php';
            foreach (['itPortalLogowanieSzoSeed.php', 'itPortalIamSeed.php', 'itPortalSsoSekcjaSeed.php', 'itPortalMigracjaIamSeed.php',
                      'itPortalMigracjaSeed.php', 'itPortalCloudSeed.php', 'itPortalPoleceniaItSeed.php'] as $f) require_once $L . $f;
            itPortalIamApply(ITP_SZO_URL);
            itPortalSsoSekcjaApply(ITP_SZO_URL);
            itPortalMigracjaIamApply(ITP_SZO_URL);
            itPortalMigracjaApply(ITP_SZO_URL);
            itPortalCloudArticleApply(ITP_SZO_URL, 'logowanie');
            itPortalCloudCoordApply(ITP_SZO_URL);
            itPortalPoleceniaItApply(ITP_SZO_URL);
        },
    ],

    // Ankieter w Pomocy IT (2026-11-15, repozytorium ankieter commit 10b2f19): instrukcja dla prowadzących ankiety ze zrzutami (dla wszystkich),
    // artykuły IT ze zrzutami, przycisk SSO „Logowanie jednokrotne”, stan Logto, nowy objaw w problemach. Zrzuty: lib/img/ank-*.jpg.
    '2026-11_it_portal_ankieter_shots' => [
        'desc' => 'Portal Usług IT, „Ankieter”: instrukcja dla prowadzących ankiety i zaktualizowane artykuły IT ze zrzutami',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAnkieterSeed.php';
            itPortalAnkieterApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_ankieter_seed.php [--dry-run]
        },
    ],

    // Portal Usług IT: „Poczta kursanta” także dla wolontariuszy (2026-11-15) — WYCOFANE tego samego dnia („Tylko Ankieter”), zob. ..._bez_wolontariusza.
    '2026-11_it_portal_poczta_kursanta_wolontariusz' => [
        'desc' => 'Portal Usług IT: usługa „Poczta kursanta” dostępna także dla grupy Wolontariusz (wycofane)',
        'run'  => static function () use ($ROOT): void {
            return;   // wycofane; na bazach, gdzie już się wykonała, grupę zdejmuje 2026-11_it_portal_poczta_kursanta_bez_wolontariusza
            require_once $ROOT . '/modules/it_portal/logic/itPortal.php';
            itPortalMigrate();
            $cat = db_one("SELECT id, audiences FROM itp_categories WHERE slug = 'poczta-kursanta'");
            $wol = db_one("SELECT id FROM itp_audiences WHERE slug = 'wolontariusz' OR name = 'Wolontariusz' ORDER BY slug = 'wolontariusz' DESC LIMIT 1");
            if (!$cat || !$wol) return;
            $ids = itPortalIds($cat['audiences']);
            if (in_array((int)$wol['id'], $ids, true)) return;
            $ids[] = (int)$wol['id'];
            db_exec("UPDATE itp_categories SET audiences = ?, updated_at = datetime('now') WHERE id = ?", [json_encode(array_values($ids)), (int)$cat['id']]);
        },
    ],

    // Ankieter w Pomocy IT (2026-11-15): także dla wolontariuszy + rodzaje pytań, ustawienia pytania, warunki i sekcje w instrukcji dla prowadzących.
    '2026-11_it_portal_ankieter_question_types' => [
        'desc' => 'Portal Usług IT, „Ankieter”: grupa Wolontariusz i opis rodzajów pytań w instrukcji dla prowadzących',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAnkieterSeed.php';
            itPortalAnkieterApply(ITP_SZO_URL);
            $cat = db_one("SELECT id, audiences FROM itp_categories WHERE slug = 'ankieter'");
            $wol = db_one("SELECT id FROM itp_audiences WHERE slug = 'wolontariusz' OR name = 'Wolontariusz' ORDER BY slug = 'wolontariusz' DESC LIMIT 1");
            if (!$cat || !$wol) return;
            $ids = itPortalIds($cat['audiences']);
            if (in_array((int)$wol['id'], $ids, true)) return;
            $ids[] = (int)$wol['id'];
            db_exec("UPDATE itp_categories SET audiences = ?, updated_at = datetime('now') WHERE id = ?", [json_encode(array_values($ids)), (int)$cat['id']]);
        },
    ],

    // Wycofanie: „Poczta kursanta” znowu bez grupy Wolontariusz (polecenie 2026-11-15 „Tylko Ankieter”). Inne grupy bez zmian.
    '2026-11_it_portal_poczta_kursanta_bez_wolontariusza' => [
        'desc' => 'Portal Usług IT: usługa „Poczta kursanta” bez grupy Wolontariusz',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/logic/itPortal.php';
            itPortalMigrate();
            $cat = db_one("SELECT id, audiences FROM itp_categories WHERE slug = 'poczta-kursanta'");
            $wol = db_one("SELECT id FROM itp_audiences WHERE slug = 'wolontariusz' OR name = 'Wolontariusz' ORDER BY slug = 'wolontariusz' DESC LIMIT 1");
            if (!$cat || !$wol) return;
            $ids = itPortalIds($cat['audiences']);
            if (!in_array((int)$wol['id'], $ids, true)) return;
            db_exec("UPDATE itp_categories SET audiences = ?, updated_at = datetime('now') WHERE id = ?",
                    [json_encode(array_values(array_diff($ids, [(int)$wol['id']]))), (int)$cat['id']]);
        },
    ],

    // Staszek (LoginSentry, modules/login_sentry) w Pomocy IT (polecenie 2026-11-15 „dopisz go do usług IT, dokumentacja”):
    // usługa „Bezpieczeństwo”, artykuł dla wszystkich + „Dla IT”, „Zobacz też” ze zmianą haseł i logowaniem jednokrotnym.
    '2026-11_it_portal_staszek' => [
        'desc' => 'Portal Usług IT, „Bezpieczeństwo”: Staszek (strażnik podejrzanych logowań), artykuł dla wszystkich i dla IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalStaszekSeed.php';
            itPortalStaszekApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_staszek_seed.php [--dry-run]
        },
    ],

    // Pozostałe skrypty IT z imieniem w Pomocy IT, opisane jak Staszek (polecenie 2026-11-15 „tak samo opisz pozostałe boty”):
    // Mietek (AccountWarden) w „Bezpieczeństwie”: dla wszystkich + dla IT; Gosposia w „Mojej poczcie”: dla IT.
    '2026-11_it_portal_boty' => [
        'desc' => 'Portal Usług IT: Mietek (dla wszystkich i dla IT) i Gosposia (dla IT), opisani jak Staszek',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBotySeed.php';
            itPortalBotyApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_boty_seed.php [--dry-run]
        },
    ],

    // Staszek i Mietek „dla wszystkich” czytelni dla każdego (it_only = -1, także gdy „Bezpieczeństwo” jest tylko dla IT),
    // a ich „Zobacz też” bez artykułów tylko dla IT. Polecenie 2026-11-15 („…tylko DLA IT, inni tego nie widzą”).
    '2026-11_it_portal_boty_widocznosc' => [
        'desc' => 'Portal Usług IT: artykuły Staszka i Mietka dla wszystkich widoczne dla każdego, bez linków do artykułów IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalStaszekSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBotySeed.php';
            itPortalStaszekApply(ITP_SZO_URL);
            itPortalBotyApply(ITP_SZO_URL);
        },
    ],

    // Ankieter w Pomocy IT (2026-11-15, repozytorium ankieter commit d7f7361): szczegółowa dokumentacja, odpowiednik Microsoft Forms, MySQL,
    // role Respondent/Autor/Administrator; instrukcja dla prowadzących w 4 częściach, IT w 7 artykułach, 28 zrzutów (lib/img/ank-*.jpg).
    '2026-11_it_portal_ankieter_full_docs' => [
        'desc' => 'Portal Usług IT, „Ankieter”: szczegółowa instrukcja dla prowadzących i dokumentacja IT ze zrzutami',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalAnkieterSeed.php';
            itPortalAnkieterApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_ankieter_seed.php [--dry-run]
        },
    ],

    // Pomoc IT: usługa „Strona feer.org.pl (CMS)” — poprawiator dostępności treści, zadanie antyspamowe w formularzach, poczta formularzy przez SMTP
    // (polecenie 2026-11-15, repo feer-web commity 6744bc5d i 53f35d92); 4 zrzuty lib/img/cms-*.jpg.
    '2026-11_it_portal_cms_docs' => [
        'desc' => 'Portal Usług IT: usługa „Strona feer.org.pl (CMS)” (poprawiator, antyspam w formularzach, poczta przez SMTP) ze zrzutami',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCmsSeed.php';
            itPortalCmsApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_cms_seed.php [--dry-run]
        },
    ],

    // Pomoc IT, „Strona feer.org.pl (CMS)”: poprawiator → Autonaprawa (nowy adres artykułu), trzy artykuły „Podstawy CMS” ze zrzutami
    // i „Spis opisanych funkcji CMS” (polecenie 2026-11-15).
    '2026-11_it_portal_cms_basics' => [
        'desc' => 'Portal Usług IT, „Strona feer.org.pl (CMS)”: podstawy CMS, Autonaprawa i spis opisanych funkcji',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCmsSeed.php';
            itPortalCmsApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_cms_seed.php [--dry-run]
        },
    ],

    // Pomoc IT: usługa „Sekrety (przekazywanie haseł)” dla sekrety.feer.org.pl (polecenie 2026-11-15); 3 zrzuty lib/img/sek-*.jpg.
    '2026-11_it_portal_sekrety' => [
        'desc' => 'Portal Usług IT: usługa „Sekrety (przekazywanie haseł)” (sekrety.feer.org.pl) ze zrzutami',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalSekretySeed.php';
            itPortalSekretyApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_sekrety_seed.php [--dry-run]
        },
    ],

    // Pomoc IT: usługa „Menedżer haseł (Kufer)”, aplikacja Passwords w Nextcloudzie, kufer.feer.org.pl (polecenie 2026-11-15). Po Sekretach,
    // bo „Zobacz też” wskazuje artykuł sekrety/wyslij-haslo.
    '2026-11_it_portal_kufer' => [
        'desc' => 'Portal Usług IT: usługa „Menedżer haseł (Kufer)” (aplikacja Passwords w Nextcloudzie)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalKuferSeed.php';
            itPortalKuferApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_kufer_seed.php [--dry-run]
        },
    ],

    // Pomoc IT: artykuł „Kontakty z Outlooka do pliku (VCF albo CSV)” do strony /pomocne/vcardy (polecenie 2026-11-15, wyłączenie M365 20.11).
    '2026-11_it_portal_vcardy' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: artykuł o pobraniu kontaktów z Outlooka do pliku VCF albo CSV (/pomocne/vcardy)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalVcardySeed.php';
            itPortalVcardyApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_vcardy_seed.php [--dry-run]
        },
    ],

    // „Kontakty: import i eksport” dla wszystkich, nie tylko Koordynatorów IT (decyzja 2026-11-15), z odnośnikiem do /pomocne/vcardy;
    // te same poprawki w „dpoczta-funkcje” i „kontakty”. Pomoc dostawcy dopisuje ponownie itPortalVendorHelpApply.
    '2026-11_it_portal_kontakty_import_all' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: import i eksport kontaktów dla wszystkich (bez ograniczenia do Koordynatorów IT)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDpocztaSeed.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalVendorHelp.php';
            itPortalDpocztaApply(ITP_SZO_URL, false, ['dpoczta-funkcje', 'kontakty', 'kontakty-import-eksport']);
            itPortalVendorHelpApply();
        },
    ],

    // Powiadomienia w dzwonku: linki zapisane z CRON-a jako http://localhost/feerSZO/… (APP_URL z CLI) na adres publiczny
    // (polecenie 2026-11-17; na produkcji 134 z 206, głównie admin/backups.php). Nowe poprawia już notif_create().
    '2026-11_notifications_public_links' => [
        'desc' => 'Powiadomienia: linki http://localhost/… na https://szo.feer.org.pl (panele TI na ti.feer.org.pl)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/notifications.php';
            require_once $ROOT . '/inc/publicLinks/publicLinks.php';
            notif_migrate();
            publicLinksFixNotifications();
        },
    ],

    // Portal Usług IT: instrukcja „Pliki w Nextcloud krok po kroku” (autor Ziemowit Gil) jako osobna strona /uslugi-it/instrukcje/nextcloud-pliki
    // ze spisem rozdziałów i PDF; tu artykuł-wejście w „Chmurze plików” (polecenie 2026-11-24). modules/it_portal/lib/itPortalInstrukcjeSeed.php.
    '2026-11_it_portal_instrukcja_nextcloud' => [
        'desc' => 'Portal Usług IT, „Chmura plików”: artykuł z odnośnikiem do instrukcji „Pliki w Nextcloud krok po kroku” i PDF',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalInstrukcjeSeed.php';
            itPortalInstrukcjeApply(ITP_SZO_URL, false, ['nextcloud-pliki']);
        },
    ],

    // Portal Usług IT: instrukcja „Poczta w Zimbrze krok po kroku” (titan.sdata.net.pl, autor Ziemowit Gil) jako strona
    // /uslugi-it/instrukcje/zimbra-poczta z PDF; tu artykuł-wejście w „Poczcie kursanta” (polecenie 2026-11-24).
    '2026-11_it_portal_instrukcja_zimbra' => [
        'desc' => 'Portal Usług IT, „Poczta kursanta”: artykuł z odnośnikiem do instrukcji „Poczta w Zimbrze krok po kroku” i PDF',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalInstrukcjeSeed.php';
            itPortalInstrukcjeApply(ITP_SZO_URL, false, ['zimbra-poczta']);
        },
    ],

    // Artykuł „Certyfikat FEER do podpisu i szyfrowania poczty” z certyfikatem głównym FEER (polecenie 2026-11-26).
    '2026-11_it_portal_certyfikat_feer' => [
        'desc' => 'Portal Usług IT: artykuł „Certyfikat FEER” (S/MIME, certyfikat główny FEER)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalCertFeerSeed.php';
            itPortalCertFeerApply(ITP_SZO_URL);
        },
    ],

    // Biurko FEER (2026-11-30): usługa „Biurko FEER” z instrukcjami (jak zacząć, aplikacje, aktywacja Microsoft 365 z biurka).
    '2026-11_it_portal_biurko' => [
        'desc' => 'Portal Usług IT: usługa „Biurko FEER” (jak zacząć, aplikacje i logowanie, aktywacja Microsoft 365)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBiurkoSeed.php';
            itPortalBiurkoApply(ITP_SZO_URL);
        },
    ],

    // Biurko FEER (2026-11-30): artykuł o Microsoft 365 przepisany na aktywację i reset hasła z biurka (m365.php) i /nowehaslo; bez poczty.
    '2026-11_it_portal_biurko_m365' => [
        'desc' => 'Portal Usług IT, „Biurko FEER”: Microsoft 365 (Office) — aktywacja konta i hasło z biurka',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBiurkoSeed.php';
            itPortalBiurkoApply(ITP_SZO_URL);
        },
    ],

    // EODoK (2026-11-30): usługa „EODoK (dokumenty księgowe)” i artykuł o imporcie faktur z KSeF/PDF z kontrolą duplikatów (modules/edok_import).
    '2026-11_it_portal_edok_import' => [
        'desc' => 'Portal Usług IT: usługa „EdEK” z artykułem „Import faktur z KSeF i PDF z kontrolą duplikatów”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_edok_import_seed.php [--dry-run]
        },
    ],

    // EODoK (2026-11-30): operacje z wyciągów „ZMIANA BANKU” odrzucane w systemie (nowe przy imporcie, te tutaj — zapisane wcześniej).
    '2026-11_edok_bank_zmiana_banku' => [
        'desc' => 'EdEK: odrzucenie zapisanych operacji z wyciągów z „Zmiana banku” w tytule lub nazwie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok.php';
            require_once $ROOT . '/includes/edok_bank.php';
            edok_migrate();
            edok_bank_reject_zmiana_banku();
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): dopisane okienka edycji (karta dokumentu, lista płac) i suma przy filtrze miesiąca.
    '2026-11_it_portal_edok_import_okienka_suma' => [
        'desc' => 'Portal Usług IT: artykuł EdEK uzupełniony o okienka edycji i sumę kwot za miesiąc',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_edok_import_seed.php
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): dopisane podpowiedzi z wyciągu po nazwie i automatyczne wiązanie.
    '2026-11_it_portal_edok_import_wyciag_nazwa' => [
        'desc' => 'Portal Usług IT: artykuł EdEK uzupełniony o podpowiedzi z wyciągu bankowego po nazwie kontrahenta',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_edok_import_seed.php
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): nazwa menu „Import wyciągu (MT940 i Elixir)”.
    '2026-11_it_portal_edok_import_elixir' => [
        'desc' => 'Portal Usług IT: artykuł EdEK z nową nazwą „Import wyciągu (MT940 i Elixir)”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): „Rozlicz miesiąc”, automat KSeF, nowe nazwy („Dodaj dokumenty”, bez menu Import).
    '2026-11_it_portal_edok_rozlicz_miesiac' => [
        'desc' => 'Portal Usług IT: artykuł EdEK „rozliczenie miesiąca, faktury i wyciągi”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): kreator rozliczenia (6 kroków) i „Jedna strona = jedna faktura”.
    '2026-11_it_portal_edok_kreator' => [
        'desc' => 'Portal Usług IT: artykuł EdEK z kreatorem rozliczenia miesiąca',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): powtórzenia w paczce raz, „Wcześniej wycofany” i „Co zrobić?”.
    '2026-11_it_portal_edok_wycofane' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o powtórzeniach i fakturach pasujących do wycofanych dokumentów',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): zakupy z PDF jako dokumenty, dekretacja z historii, zamknięcie miesiąca, przelewy, poranne podsumowanie.
    '2026-11_it_portal_edok_zamkniecie' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o zamknięciu miesiąca, podpowiedzi dekretacji, przelewach i porannym podsumowaniu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // EODoK „sprawdzaj do tyłu” (2026-11-30): darowizny z dotychczasowych wyciągów → dokument + rejestr darowizn CRM;
    // dekretacja z historii kontrahenta dla dokumentów w obiegu bez dekretacji.
    '2026-11_edok_backfill_darowizny_dekretacja' => [
        'desc' => 'EdEK: darowizny z dotychczasowych wyciągów do rejestru i podpowiedź dekretacji dla dokumentów w obiegu',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok.php';
            require_once $ROOT . '/includes/edok_bank.php';
            require_once $ROOT . '/modules/edok_import/logic/edokImport.php';
            require_once $ROOT . '/modules/edok_import/logic/edokChecks.php';
            edokImportMigrate();
            $n = edokDonationsBackfill();
            $d = 0;
            foreach (db_all("SELECT id FROM edok_documents WHERE status = 'w_obiegu' AND rodzaj_dzialalnosci = ''") as $r) if (edokImportSuggestDekretacja((int)$r['id'])) $d++;
            error_log('[edok backfill] darowizny: dokumentów ' . $n['docs'] . ', w rejestrze ' . $n['donations'] . '; dekretacja podpowiedziana: ' . $d);
            org_setting_set('edok_backfill_wynik', date('Y-m-d H:i') . ': darowizny — nowe dokumenty ' . $n['docs'] . ', wpisy w rejestrze ' . $n['donations'] . '; dekretacja podpowiedziana dla ' . $d . ' dok.');
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): biała lista, zmiana konta, terminy, darowizny, projekty, akceptacja zbiorcza, KSeF wstecz.
    '2026-11_it_portal_edok_kontrole' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o kontroli konta, terminach, darowiznach i akceptacji zbiorczej',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // EODoK (2026-11-30, „nie dopisuj”): usunięcie dopisku o źródle z opisu dokumentów z importu PDF/XML i przeliczenie tytułu przelewu.
    '2026-11_edok_opis_bez_dopisku_zrodla' => [
        'desc' => 'EdEK: opis dokumentów z importu PDF bez dopisku „odczytana z pliku PDF (OCR)”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok.php';
            $tails = ['. Faktura sprzedaży odczytana z pliku PDF (OCR) — sprawdź dane z dokumentem', 'Faktura sprzedaży odczytana z pliku PDF (OCR) — sprawdź dane z dokumentem',
                      '. Faktura zakupu odczytana z pliku PDF (OCR), sprawdź dane z dokumentem.', 'Faktura zakupu odczytana z pliku PDF (OCR), sprawdź dane z dokumentem.',
                      '. Faktura zakupu z pliku XML.', 'Faktura zakupu z pliku XML.'];
            foreach (db_all("SELECT * FROM edok_documents WHERE description LIKE '%odczytana z pliku PDF (OCR)%' OR description LIKE '%Faktura zakupu z pliku XML.%'") as $d) {
                $opis = trim(str_replace($tails, '', (string)$d['description']));
                if ($opis === '') $opis = ($d['kierunek'] ?? 'wydatek') === 'przychod' ? 'Faktura sprzedaży' : 'Faktura zakupu';
                $tytul = (string)$d['tytul_przelewu'];
                if ($tytul === '' || str_contains($tytul, 'odczytana z pliku') || str_contains($tytul, 'z pliku XML')) {
                    try { $tytul = edok_generate_tytul_przelewu(['description' => $opis] + $d); } catch (\Throwable $e) {}
                }
                db_exec("UPDATE edok_documents SET description = ?, tytul_przelewu = ?, updated_at = datetime('now') WHERE id = ?", [$opis, $tytul, (int)$d['id']]);
            }
        },
    ],

    // EODoK (2026-11-30): tytuł przelewu tylko przy wydatkach — przy przychodach („sugerowana referencja”) czyścimy.
    '2026-11_edok_przychod_bez_tytulu' => [
        'desc' => 'EdEK: przychody bez tytułu przelewu (sugerowanej referencji)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/edok.php';
            edok_migrate();
            db_exec("UPDATE edok_documents SET tytul_przelewu = '' WHERE kierunek = 'przychod' AND tytul_przelewu <> ''");
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): nowy Preliminarz, nieukończone etapy, akcje masowe, zestawienie wydatków, okienka.
    '2026-11_it_portal_edok_preliminarz' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o Preliminarzu, akcjach masowych, zestawieniu wydatków i okienkach',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): przeniesienie kosztu między działaniami (modules/edok_przeniesienia).
    '2026-11_it_portal_edok_przeniesienia' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o przenoszeniu kosztu między działalnością odpłatną, nieodpłatną i projektami',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): rozliczenie umowy, edycja na karcie, oś czasu, korekta bez kwot, przeniesienia w wydrukach.
    '2026-11_it_portal_edok_rozliczenie_umowy' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o rozliczeniu umowy, szybkiej edycji, osi czasu etapów i korekcie bez kwot',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): kolumny K/P i „Zapłacone”, dokumenty testowe.
    '2026-11_it_portal_edok_kp_testowe' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o kolumnach K/P i „Zapłacone” oraz usuwaniu dokumentów testowych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): słownik działań, kontrola UEPIK, widoki, zestawienie przychodów i wydatków.
    '2026-11_it_portal_edok_uepik' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o słowniku działań, kontroli miesiąca z UEPIK, widokach i zestawieniu przychodów i wydatków',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-11-30): nazwa EdEK w treści (numery dokumentów EODoK/… bez zmian).
    '2026-11_it_portal_edok_nazwa_edek' => [
        'desc' => 'Portal Usług IT: artykuł o EdEK z nową nazwą modułu w treści',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Artykuł eodok/import-faktur (2026-12-01): nagłówek i kolumny, podział i podpowiedzi dekretacji, ZUS i PIT, przelewy własne, reklasyfikacja.
    '2026-12_it_portal_edek_podzial' => [
        'desc' => 'Portal Usług IT: artykuł EdEK o podziale dekretacji, ZUS i PIT, przelewach własnych, reklasyfikacji i kolumnach',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalEdokImportSeed.php';
            itPortalEdokImportApply(ITP_SZO_URL);
        },
    ],

    // Usługa „Podpis dokumentów w SZO” (2026-12-01): wysyłka do podpisu, podpis z linku, umowa o weryfikację, sprawdzenie dokumentu.
    '2026-12_it_portal_podpis' => [
        'desc' => 'Portal Usług IT: usługa i artykuły o podpisie dokumentów w formie dokumentowej (/podpis)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPodpisSeed.php';
            itPortalPodpisApply(ITP_SZO_URL);
        },
    ],

    // Artykuły „Podpis dokumentów w SZO” (2026-12-01, v2): kod e-mailem (SMS wyjątkowo), „Koryguj” dane Beneficjenta, bez poleceń do liczenia skrótu.
    '2026-12_it_portal_podpis_v2' => [
        'desc' => 'Portal Usług IT: artykuły o podpisie dokumentów — kod e-mailem, korekta danych',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalPodpisSeed.php';
            itPortalPodpisApply(ITP_SZO_URL);
        },
    ],

    // Kreator /isbn (2026-12-01): listy wyboru (wydania, języki, postacie, dystrybucja, podstawy i zakresy uprawnienia…) w Słowniku Centralnym.
    '2026-12_dictionary_isbn' => [
        'desc' => 'Słownik Centralny: listy wyboru kreatora pakietu ISBN (/isbn)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            require_once $ROOT . '/modules/isbnPakiet/logic/IsbnController.php';
            $res = dictTransfer()->import(IsbnController::dictionarySeed(), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Kreator /isbn (2026-12-01): klasa JRWA „Wsparcie działalności wydawniczej — wnioski o ISBN” (pod 32, działalność statutowa)
    // i segregator „Rejestr wniosków o wsparcie działalności wydawniczej {rok}”. Idempotentne (szukane po tytule klasy).
    '2026-12_ezd_jrwa_isbn' => [
        'desc' => 'EZD: klasa JRWA i segregator rejestru wniosków o wsparcie działalności wydawniczej (ISBN)',
        'run'  => static function () use ($ROOT): void {
            if (function_exists('module_enabled') && !module_enabled('ezd_enabled')) return;
            require_once $ROOT . '/includes/ezd.php';
            require_once $ROOT . '/modules/isbnPakiet/logic/IsbnController.php';
            $uid = (int)(db_one("SELECT id FROM users WHERE lower(email) = lower(?)", [IsbnController::TO])['id'] ?? db_one("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")['id'] ?? 0);
            IsbnRpw::teczka($uid);
        },
    ],

    // Rejestr wniosków ISBN (2026-12-01): słownik statusów isbn_statusy (Nowy, Weryfikacja, Nadano ISBN, Zakończone, odrzucony).
    '2026-12_dictionary_isbn_statusy' => [
        'desc' => 'Słownik Centralny: statusy wniosków ISBN',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            require_once $ROOT . '/modules/isbnPakiet/logic/IsbnController.php';
            $all = json_decode(IsbnController::dictionarySeed(), true);
            $all['dictionaries'] = array_values(array_filter($all['dictionaries'], fn($d) => in_array($d['code'], ['isbn', 'isbn_statusy'], true)));
            $res = dictTransfer()->import(json_encode($all, JSON_UNESCAPED_UNICODE), 'json');
            foreach ($res as $r) if ($r['errors']) throw new \RuntimeException('Słownik ' . $r['dictionary'] . ': ' . implode('; ', $r['errors']));
        },
    ],

    // Rejestr wniosków ISBN (2026-12-04): status „Dokumentacja w systemie (zweryfikowana)” po „Zakończone” w słowniku isbn_statusy.
    // Dopisuje TYLKO brakujący wpis (bez importu całego słownika, żeby nie nadpisać etykiet zmienionych ręcznie).
    '2026-12_dictionary_isbn_status_dokumentacja' => [
        'desc' => 'Słownik Centralny: status wniosku ISBN „Dokumentacja w systemie (zweryfikowana)”',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/dictionary/lib/dictionaryApi.php';
            require_once $ROOT . '/modules/isbnPakiet/lib/IsbnCase.php';
            $repo = dictRepository();
            $d = $repo->findDictionaryByCode('isbn_statusy', true);
            if (!$d) return;                                   // słownika nie ma: założy go seed 2026-12_dictionary_isbn_statusy (już z tym wpisem)
            if ($repo->findEntryByCode($d->id, 'dokumentacja')) return;
            [$label, $color, $desc] = IsbnCase::STATUSES['dokumentacja'];
            dictService()->createEntry('isbn_statusy', EntryInput::fromArray(['code' => 'dokumentacja', 'label' => $label, 'description' => $desc,
                'attributes' => ['kolor' => $color], 'sort_order' => 45, 'is_active' => true]));
        },
    ],

    // Pomoc IT, „Mój login”: artykuł „System Tożsamości” po uproszczeniu menu i z panelem samoobsługi konta IAM (polecenie 2026-12-11:
    // „napisz dokumentację do nowej Tożsamości i wrzuć na /uslugi-it”). Nadpisuje treść artykułu z itPortalTozsamoscSeed.php.
    '2026-12_it_portal_tozsamosc_v2' => [
        'desc' => 'Portal Usług IT, „Mój login”: System Tożsamości po uproszczeniu, panel konta IAM',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Pomoc IT: „System Tożsamości” z dodawaniem klucza dostępu w panelu konta IAM (polecenie 2026-12-11 „dodaj w panelu dodawanie klucza dostępu”).
    '2026-12_it_portal_tozsamosc_passkey' => [
        'desc' => 'Portal Usług IT, „Mój login”: System Tożsamości, klucz dostępu do konta IAM',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Pomoc IT: „System Tożsamości” — klucz dostępu z kodem e-mailem zamiast hasła, bez hasła przy kodach zapasowych i usuwaniu metod (2026-12-11).
    '2026-12_it_portal_tozsamosc_bez_hasla' => [
        'desc' => 'Portal Usług IT, „Mój login”: System Tożsamości, klucz dostępu z kodem e-mailem',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalTozsamoscSeed.php';
            itPortalTozsamoscApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: usługa „BigBlueButton” (zajęcia online TI w BBB: dołączanie, prowadzenie, zmiana platformy Zoom ↔ BBB) — polecenie 2026-12-11.
    // modules/it_portal/lib/itPortalBbbSeed.php.
    '2026-12_it_portal_bbb' => [
        'desc' => 'Portal Usług IT: usługa BigBlueButton (zajęcia online TI)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBbbSeed.php';
            itPortalBbbApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: zrzuty ekranu w artykułach BBB + „Skróty klawiszowe i czytniki ekranu” + „Moje sale BBB (Greenlight)” — polecenie 2026-12-11.
    '2026-12_it_portal_bbb_zrzuty' => [
        'desc' => 'Portal Usług IT: BBB ze zrzutami, skróty klawiszowe, Greenlight',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBbbSeed.php';
            itPortalBbbApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: artykuł BBB „Jak sprawić, żeby uczestnicy słyszeli Twój czytnik ekranu” — polecenie 2026-12-11.
    '2026-12_it_portal_bbb_dzwiek_czytnika' => [
        'desc' => 'Portal Usług IT: BBB, dźwięk czytnika ekranu dla uczestników',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBbbSeed.php';
            itPortalBbbApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: BBB — czytnik ekranu uczestnika w artykule dla prowadzących, link do instalatora BlackHole — polecenie 2026-12-11.
    '2026-12_it_portal_bbb_czytnik_uczestnika' => [
        'desc' => 'Portal Usług IT: BBB, czytnik ekranu uczestnika (prowadzący) i instalator BlackHole',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalBbbSeed.php';
            itPortalBbbApply(ITP_SZO_URL);
        },
    ],

    // Portal Usług IT: usługa „Pomoc zdalna (RustDesk)” — serwer rd.feer.org.pl (VPS BBB), polecenie 2026-12-11.
    // modules/it_portal/lib/itPortalRustdeskSeed.php.
    '2026-12_it_portal_rustdesk' => [
        'desc' => 'Portal Usług IT: usługa Pomoc zdalna (RustDesk)',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalRustdeskSeed.php';
            itPortalRustdeskApply(ITP_SZO_URL);
        },
    ],
    // Portal Usług IT: usługa „Panel dydaktyka” z artykułem „Zamknięcie roku w grupie” — polecenie 2026-12-12.
    // modules/it_portal/lib/itPortalDydaktykSeed.php.
    '2026-12_it_portal_dydaktyk_zamkniecie_roku' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, zamknięcie roku w grupie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Portal Usług IT: „Zamknięcie roku” — zaplanowana praca asynchroniczna (lista dla prowadzącego, maile do uczestników i rodziców) — 2026-12-12.
    '2026-12_it_portal_dydaktyk_async' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, zamknięcie roku i praca asynchroniczna',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Portal Usług IT: zamknięta grupa pozwala wpisać obecność przy pracy asynchronicznej — 2026-12-12.
    '2026-12_it_portal_dydaktyk_async_obecnosc' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, obecność przy pracy asynchronicznej w zamkniętej grupie',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Praca asynchroniczna jako metoda lekcji: dotychczasowa praca własna bez metody dostaje lesson_method — 2026-12-12.
    '2026-12_ti_lesson_method_asynchroniczna' => [
        'desc' => 'TI: lekcje z pracą własną prowadzącego bez metody oznaczone jako praca asynchroniczna',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/includes/karty30.php';
            foreach (["ALTER TABLE k30_ti_sessions ADD COLUMN async_kind TEXT NOT NULL DEFAULT ''",
                      "ALTER TABLE k30_ti_sessions ADD COLUMN async_scope TEXT NOT NULL DEFAULT ''",
                      "ALTER TABLE k30_ti_sessions ADD COLUMN async_client_id INTEGER"] as $q) {
                try { db()->exec($q); } catch (\Throwable $e) {}
            }
            db()->exec("UPDATE k30_ti_sessions SET lesson_method='asynchroniczna'
                         WHERE COALESCE(self_prep_remote,0)=1 AND COALESCE(lesson_method,'')=''");
        },
    ],
    // Portal Usług IT: artykuł o pracy asynchronicznej — 2026-12-12.
    '2026-12_it_portal_dydaktyk_praca_asynchroniczna' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, artykuł o pracy asynchronicznej',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Portal Usług IT: praca asynchroniczna od razu odbyta — 2026-12-12.
    '2026-12_it_portal_dydaktyk_async_odbyta' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, praca asynchroniczna zapisuje się jako odbyta',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Przenoszenie uczestników między grupami: tabela logu + artykuł /uslugi-it — 2026-12-12.
    '2026-12_ti_enrollment_transfers' => [
        'desc' => 'TI: tabela przeniesień uczestników między grupami oraz artykuł w Portalu Usług IT',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/tiTransfer/logic/transfer.php';
            TiTransfer::migrate();
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Portal Usług IT: „Zamknięcie roku” tylko za rok kalendarzowy (TI nie operuje latami szkolnymi) — 2026-12-13.
    '2026-12_it_portal_dydaktyk_rok_kalendarzowy' => [
        'desc' => 'Portal Usług IT: Panel dydaktyka, zamknięcie roku tylko kalendarzowo',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalDydaktykSeed.php';
            itPortalDydaktykApply(ITP_SZO_URL);
        },
    ],
    // Pomoc IT: artykuł „Thunderbird: konfigurator i dodatek FEER” — konfigurator w poczcie FEER (Roundcube, feer_thunderbird) — 2026-12-12.
    '2026-12_it_portal_thunderbird_rc' => [
        'desc' => 'Portal Usług IT, „Moja poczta”: artykuł o konfiguratorze Thunderbirda w poczcie FEER i dodatku FEER',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/it_portal/lib/itPortalSzoLinks.php';
            require_once $ROOT . '/modules/it_portal/lib/itPortalThunderbirdSeed.php';
            itPortalThunderbirdApply(ITP_SZO_URL);   // to samo ręcznie: php cli/it_portal_thunderbird_seed.php [--dry-run]
        },
    ],
    // Sale Centrum Obywatelskiego Centrum C 10 (c10.krakow.pl, nieodpłatne udostępnianie sal) — 2026-12-16.
    '2026-12_ti_rooms_c10' => [
        'desc' => 'Sale TI: budynek Centrum C10, sala coworkingowa 2 i szkoleniowa 6 ze wzorem C10 i zasobem SRS',
        'run'  => static function () use ($ROOT): void {
            require_once $ROOT . '/modules/ti_room_srs/logic/roomSrs.php';
            ti_planner_ext_migrate();
            tiRoomSrsMigrate();

            $b = db_one("SELECT id FROM k30_pl_buildings WHERE name LIKE '%C10%' OR name LIKE '%C 10%' OR address LIKE '%Centrum C%10%' ORDER BY id LIMIT 1");
            $buildingId = $b ? (int)$b['id'] : pl_building_save([
                'name' => 'Centrum Obywatelskie Centrum C10', 'address' => 'os. Centrum C 10, Kraków',
                'notes' => 'Nieodpłatne udostępnianie sal: https://c10.krakow.pl/244289,artykul,nieodplatne-udostepnianie-sal.html',
            ]);

            $open    = 'Pn 12:00–19:00; Wt 8:00–15:00; Śr 12:00–19:00; Cz 12:00–19:00; Pt 8:00–15:00; III sobota miesiąca 8:00–15:00';
            $reserve = 'Pn 12:30–18:30; Wt 8:30–14:30; Śr 12:30–18:30; Cz 12:30–18:30; Pt 8:30–14:30; III sobota miesiąca 8:30–14:30';
            $sale = [
                ['szukaj' => 'cowork', 'opcja' => '2', 'room' => [
                    'name' => 'Sala coworkingowa 2 — Centrum C10', 'short_label' => 'C10-2', 'operator_label' => 'sala nr 2 (coworkingowa)',
                    'capacity' => 10, 'location' => 'os. Centrum C 10, Kraków',
                    'notes' => 'Ok. 20 m², stanowiska komputerowe, Wi-Fi. Praca indywidualna i zespołowa, konsultacje, kameralne warsztaty.',
                ]],
                ['szukaj' => 'szkol', 'opcja' => '6', 'room' => [
                    'name' => 'Sala szkoleniowa 6 — Centrum C10', 'short_label' => 'C10-6', 'operator_label' => 'sala szkoleniowo-konferencyjna',
                    'capacity' => 30, 'has_projector' => 1, 'location' => 'os. Centrum C 10, Kraków',
                    'notes' => 'Ok. 54 m², projektor, ekran, flipchart, Wi-Fi. Szkolenia, warsztaty, konferencje, spotkania.',
                ]],
            ];
            foreach ($sale as $s) {
                $ex = db_one(
                    "SELECT r.id FROM k30_pl_rooms r LEFT JOIN k30_pl_buildings b ON b.id = r.building_id
                      WHERE (r.name LIKE '%C10%' OR r.name LIKE '%C 10%' OR r.building_id = ?) AND lower(r.name || ' ' || r.operator_label) LIKE ?
                      ORDER BY r.id LIMIT 1",
                    [$buildingId, '%' . $s['szukaj'] . '%']
                );
                $roomId = $ex ? (int)$ex['id'] : pl_room_save($s['room'] + [
                    'building_id' => $buildingId, 'mode_support' => 'onsite', 'open_hours' => $open, 'reserve_hours' => $reserve, 'is_active' => 1,
                ]);
                $m = db_one("SELECT resource_id, template FROM ti_room_srs_rooms WHERE room_id = ?", [$roomId]);
                if (!$m || (string)$m['template'] === '' || (string)$m['template'] === '-') {
                    tiRoomSrsSaveRoom($roomId, $m ? ((int)$m['resource_id'] ?: null) : null, 'c10', $s['opcja']);
                }
                $room = tiRoomSrsRoom($roomId);
                if (!$room) throw new RuntimeException("Sala C10 #$roomId nie zapisała się.");
                if (!(int)($room['resource_id'] ?? 0)) tiRoomSrsCreateResource($roomId, 0);
            }
        },
    ],
];
