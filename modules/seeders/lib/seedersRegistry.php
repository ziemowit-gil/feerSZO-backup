<?php
/**
 * modules/seeders/lib/seedersRegistry.php — rejestr seederów (cli/seed*.php, cli/cleanup_*.php)
 * dostępnych z Admin › Seedery (/seeder-test).
 *
 * Wpis: klucz => [
 *   'group'  => sekcja na stronie, 'title' => nazwa, 'desc' => co tworzy (krótko),
 *   'script' => plik w cli/ (domyślny dla akcji),
 *   'fields' => [nazwa => ['label', 'type' => text|email|password|number|select|check, 'default', 'options', 'help',
 *                           'pos' => true (argument pozycyjny, w kolejności pól) | 'opt' => '--x' (--x=wartość) | 'flag' => '--x']],
 *   'actions'=> [ ['id', 'label', 'kind' => preview|apply|danger, 'args' => [stałe argumenty], 'use' => [pola], 'script' => inny plik, 'req' => [pola wymagane]] ],
 *   'cli_only' => true — skrypt uruchamia osobny proces PHP, więc z przeglądarki tylko polecenie do skopiowania.
 * ]
 * Skrypty muszą obsługiwać tryb in-process (includes/cli_inproc.php: cli_exit, cli_getopt, SZO_CLI_INPROC).
 */

function seedersRegistry(): array
{
    $dom = ['label' => 'Domena e-maili', 'type' => 'text', 'default' => 'feer.test', 'pos' => true, 'help' => 'konta lokalne @domena'];
    $pw  = ['label' => 'Hasło kont', 'type' => 'password', 'pos' => true, 'help' => 'nie jest nigdzie zapisywane poza kontami'];
    return [
        // ── Konta testowe ─────────────────────────────────────────────────
        'test_accounts' => [
            'group' => 'Konta testowe', 'title' => 'Konta QA (SZO + panel TI)', 'script' => 'seed_test_accounts.php',
            'desc'  => 'admin/editor/viewer@domena, kursant pełnoletni i małoletni z rodzicem, dydaktyk oraz „Kurs testowy (TEST)” z zapisami. Idempotentne.',
            'fields'  => ['password' => $pw, 'domain' => $dom],
            'actions' => [
                ['id' => 'seed',  'label' => 'Załóż konta', 'kind' => 'apply',  'use' => ['password', 'domain'], 'req' => ['password']],
                ['id' => 'clean', 'label' => 'Usuń konta',  'kind' => 'danger', 'use' => ['domain'], 'script' => 'cleanup_test_accounts.php'],
            ],
        ],
        'wol_zmiana_danych' => [
            'group' => 'Konta testowe', 'title' => 'Wolontariusze do scenariuszy „Zmiana danych” (3 konta)', 'script' => 'seedWolontariuszeZmianaDanych.php',
            'desc'  => 'wol1 — komplet danych (zmiana adresu od razu, rachunku z akceptacją i kodem SMS), wol2 — osoba bez adresu i rachunku (kod e-mailem), wol3 — umowa bez rekordu Osoby (pierwsza zmiana go zakłada). Idempotentne.',
            'fields'  => [
                'haslo'   => ['label' => 'Hasło kont', 'type' => 'password', 'opt' => '--haslo', 'help' => 'nie jest nigdzie zapisywane poza kontami'],
                'email'   => ['label' => 'Twoja skrzynka (opcjonalnie)', 'type' => 'email', 'opt' => '--email', 'help' => 'konta dostaną adresy +wol1/+wol2/+wol3 i kody przyjdą do Ciebie; puste = @feer.test (bez poczty); nie @feer.org.pl'],
                'telefon' => ['label' => 'Telefon dla wol1 (48…)', 'type' => 'text', 'opt' => '--telefon', 'help' => 'opcjonalnie — kod SMS przy zmianie rachunku'],
            ],
            'actions' => [
                ['id' => 'prev',    'label' => 'Podgląd',          'kind' => 'preview', 'use' => ['email', 'telefon']],
                ['id' => 'seed',    'label' => 'Załóż konta',      'kind' => 'apply',   'args' => ['--apply'], 'use' => ['haslo', 'email', 'telefon'], 'req' => ['haslo']],
                ['id' => 'delprev', 'label' => 'Do usunięcia (podgląd)', 'kind' => 'preview', 'args' => ['--delete'], 'use' => ['email']],
                ['id' => 'delete',  'label' => 'Usuń konta',       'kind' => 'danger',  'args' => ['--delete', '--apply'], 'use' => ['email']],
            ],
        ],
        'noclegi_test' => [
            'group' => 'Konta testowe', 'title' => 'Moduł Noclegi (konta, budżet, obiekt, zgłoszenia)', 'script' => 'seedNoclegiTest.php',
            'desc'  => '3 konta @domena (użytkownik z umową „Dop. noclegi”, Koordynator Projektu, Logistyk), budżet TEST-NOCL z limitami, obiekt z 3 pokojami (w tym dostępnym) i zgłoszenia we wszystkich statusach (jedno z kodem widocznym). Bez wysyłek e-mail. Idempotentne.',
            'fields'  => ['password' => $pw, 'domain' => $dom],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',     'kind' => 'preview', 'args' => ['status'], 'use' => ['domain']],
                ['id' => 'create', 'label' => 'Załóż',    'kind' => 'apply',   'args' => ['create'], 'use' => ['password', 'domain'], 'req' => ['password']],
                ['id' => 'delete', 'label' => 'Usuń',     'kind' => 'danger',  'args' => ['delete'], 'use' => ['domain']],
            ],
        ],
        'rola_metro' => [
            'group' => 'Konta testowe', 'title' => 'Użytkownik rolaMetroTest', 'script' => 'seedRolaMetroTest.php',
            'desc'  => 'Jedno konto lokalne w wybranej roli — do oglądania widoków Metro tak, jak widzi je dana rola.',
            'fields'  => [
                'password' => $pw,
                'role'     => ['label' => 'Rola', 'type' => 'select', 'options' => ['viewer' => 'viewer', 'editor' => 'editor', 'admin' => 'admin'], 'default' => 'viewer', 'pos' => true],
                'domain'   => $dom,
            ],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',        'kind' => 'preview', 'args' => ['status'], 'use' => ['domain']],
                ['id' => 'create', 'label' => 'Załóż',       'kind' => 'apply',   'args' => ['create'], 'use' => ['password', 'role', 'domain'], 'req' => ['password']],
                ['id' => 'delete', 'label' => 'Usuń',        'kind' => 'danger',  'args' => ['delete'], 'use' => ['domain']],
            ],
        ],
        'kursant_poczta' => [
            'group' => 'Konta testowe', 'title' => 'Kursant do testów poczty kursanta (@stud.feer.org.pl)', 'script' => 'seedKursantPoczta.php',
            'desc'  => '„Kursant Poczty (TEST)” z PRAWDZIWYM e-mailem i telefonem (e-maile i SMS-y naprawdę wychodzą), konto panelu kursant.poczta, zapis do grupy TEST-POCZTA (jest w XLSX loginów). Opcjonalnie wpis poczty kursanta (zgłoszenie MIG-ST) i wysyłka danych: e-mail z loginem, SMS z hasłem startowym. Idempotentne; Usuń kasuje tylko tego kursanta.',
            'fields'  => [
                'haslo'   => ['label' => 'Hasło panelu kursanta', 'type' => 'password', 'opt' => '--haslo', 'help' => 'login kursant.poczta; min. 8 znaków; puste przy nowym koncie = losowe, wypisane raz'],
                'email'   => ['label' => 'E-mail kontaktowy', 'type' => 'email', 'default' => 'ziemowit.gil@gmail.com', 'opt' => '--email', 'help' => 'tu przyjdzie e-mail z loginem poczty'],
                'telefon' => ['label' => 'Telefon', 'type' => 'text', 'default' => '535 231 923', 'opt' => '--telefon', 'help' => 'tu przyjdą SMS z hasłem startowym i kody do odsłonięcia hasła'],
                'plogin'  => ['label' => 'Login poczty kursanta (opcjonalnie)', 'type' => 'text', 'opt' => '--poczta-login', 'help' => 'np. k.poczty — domenę @stud.feer.org.pl dopiszemy; puste = bez wpisu poczty'],
                'phaslo'  => ['label' => 'Hasło startowe poczty (opcjonalnie)', 'type' => 'password', 'opt' => '--poczta-haslo', 'help' => 'min. 8 znaków; w bazie tylko zaszyfrowane'],
                'wyslij'  => ['label' => 'Wyślij dane: e-mail z loginem + SMS z hasłem', 'type' => 'check', 'flag' => '--wyslij'],
            ],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',                'kind' => 'preview', 'args' => ['status']],
                ['id' => 'create', 'label' => 'Załóż / zaktualizuj', 'kind' => 'apply',   'args' => ['create'], 'use' => ['haslo', 'email', 'telefon', 'plogin', 'phaslo', 'wyslij']],
                ['id' => 'delete', 'label' => 'Usuń',                'kind' => 'danger',  'args' => ['delete']],
            ],
        ],
        'panel_test' => [
            'group' => 'Konta testowe', 'title' => 'Panel z ukrytą umową (test@local)', 'script' => 'seedPanelTest.php',
            'desc'  => 'Konto test@local (viewer) z umową wolontariacką oznaczoną jako UKRYTA: właściciel widzi ją w swoim panelu, a dla personelu i systemu jest niewidoczna (listy, rejestr, liczniki, raporty, wyszukiwarki, wysyłki, API). Istniejące konto o tym adresie zostaje — hasło zmienia się tylko po wpisaniu go poniżej. Puste hasło przy nowym koncie = losowe, wypisane raz.',
            'fields'  => [
                'haslo' => ['label' => 'Hasło konta', 'type' => 'password', 'opt' => '--haslo', 'help' => 'min. 8 znaków; nie jest nigdzie zapisywane poza kontem'],
                'email' => ['label' => 'E-mail konta', 'type' => 'text', 'default' => 'test@local', 'opt' => '--email', 'help' => 'nie @feer.org.pl (te logują się przez Microsoft)'],
            ],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',   'kind' => 'preview', 'args' => ['status'], 'use' => ['email']],
                ['id' => 'create', 'label' => 'Załóż',  'kind' => 'apply',   'args' => ['create'], 'use' => ['haslo', 'email']],
                ['id' => 'delete', 'label' => 'Usuń',   'kind' => 'danger',  'args' => ['delete'], 'use' => ['email']],
            ],
        ],
        'portal_test' => [
            'group' => 'Konta testowe', 'title' => 'Portal beneficjenta: uczestnik IS i uczestnik zwykłego działania', 'script' => 'seedPortalTest.php',
            'desc'  => 'Dwa konta do testów Portalu beneficjenta. „Ola Kursantka (TEST)”: uczestniczka działania w ramach Instytucji Szkoleniowej z kontem panelu kursanta (login i hasło wypisane po założeniu; pierwsze logowanie kodem SMS na telefon testowy z ustawienia ti_test_phone) i krótkim szkoleniem testowym. „Adam Uczestnik (TEST)”: uczestnik zwykłego działania, loguje się adresem e-mail (link i kod przychodzą na podany adres). W obu działaniach jest komunikat testowy. „Załóż” nadaje kursantce nowe hasło; „Wyłącz” zostawia dane.',
            'fields'  => [
                'email_is' => ['label' => 'E-mail uczestniczki IS', 'type' => 'text', 'opt' => '--email-is', 'help' => 'puste = test.kursantka@example.org'],
                'email_dz' => ['label' => 'E-mail uczestnika zwykłego działania', 'type' => 'text', 'opt' => '--email-dz', 'help' => 'na ten adres przyjdzie link i kod logowania; puste = adres przykładowy (wtedy tylko podgląd pracownika)'],
            ],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',               'kind' => 'preview', 'args' => ['status']],
                ['id' => 'create', 'label' => 'Załóż / odśwież',    'kind' => 'apply',   'args' => ['create'], 'use' => ['email_is', 'email_dz']],
                ['id' => 'delete', 'label' => 'Wyłącz',             'kind' => 'danger',  'args' => ['delete']],
            ],
        ],
        'licencje_test' => [
            'group' => 'Konta testowe', 'title' => 'Uczestnik z licencjami (Claude, NordVPN, Office, usługi)', 'script' => 'seedLicencjeTest.php',
            'desc'  => '„Uczestnik Licencje (TEST)” z kontem w panelu (kursant wirtualny — bez e-maili i SMS-ów) do testów kursant.feer.org.pl/licencje: licencje Claude Team, NordVPN i program z kluczem, licencja na Office (AM7, przyznana), login do panelu licencji „l” + 8 cyfr (to samo hasło), przykładowe konto @edu.feer.org.pl (wpis w SZO), domena i hosting refakturowane przez FEER. Abonamentu nie włącza — robi się to w panelu. „Konto rzeczywiste” przełącza je na prawdziwe: SMS-y i e-maile wychodzą, przy pierwszym logowaniu podajesz własny e-mail i telefon, dokumenty idą do Fakturowni (faktura VAT z Helpdesku to prawdziwy dokument księgowy); abonamenty z symulacji są czyszczone. „Konto testowe (symulacja)” wraca. Hasło serwisowe: puste pole = stałe hasło zapisane w ustawieniach (losowane przy pierwszym „Załóż”, widoczne w „Stan”); wpisane = nowe hasło serwisowe.',
            'fields'  => [
                'haslo' => ['label' => 'Hasło serwisowe', 'type' => 'password', 'opt' => '--haslo', 'help' => 'min. 8 znaków; puste = dotychczasowe hasło serwisowe'],
                'login' => ['label' => 'Login w panelu', 'type' => 'text', 'default' => 'kursant.licencje', 'opt' => '--login'],
            ],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',   'kind' => 'preview', 'args' => ['status'], 'use' => ['login']],
                ['id' => 'create', 'label' => 'Załóż',  'kind' => 'apply',   'args' => ['create'], 'use' => ['haslo', 'login']],
                ['id' => 'haslo',  'label' => 'Nowe losowe hasło', 'kind' => 'apply', 'args' => ['haslo'], 'use' => ['login']],
                ['id' => 'rzeczywiste', 'label' => 'Konto rzeczywiste (Fakturownia, SMS)', 'kind' => 'danger', 'args' => ['rzeczywiste'], 'use' => ['login']],
                ['id' => 'wirtualne',   'label' => 'Konto testowe (symulacja)', 'kind' => 'apply', 'args' => ['wirtualne'], 'use' => ['login']],
                ['id' => 'delete', 'label' => 'Usuń',   'kind' => 'danger',  'args' => ['delete'], 'use' => ['login']],
            ],
        ],
        'dok_dydaktyk' => [
            'group' => 'Konta testowe', 'title' => 'Dydaktyk + zleceniobiorca do dokumentacji', 'script' => 'seedDokumentacjaDydaktyk.php',
            'desc'  => '„Anna Przykładowa” — dydaktyk w panelu TI i jednocześnie osoba na umowie zlecenie DOK/TEST/1 (w realizacji), z kartą w rejestrze Osób i „Kursem przykładowym (DOK)”. Dane fikcyjne, bez SMS i e-maili. Do zrzutów ekranu.',
            'fields'  => ['password' => $pw, 'domain' => $dom],
            'actions' => [
                ['id' => 'status', 'label' => 'Stan',  'kind' => 'preview', 'args' => ['status'], 'use' => ['domain']],
                ['id' => 'create', 'label' => 'Załóż', 'kind' => 'apply',   'args' => ['create'], 'use' => ['password', 'domain'], 'req' => ['password']],
                ['id' => 'delete', 'label' => 'Usuń dane', 'kind' => 'danger', 'args' => ['delete'], 'use' => ['domain']],
            ],
        ],
        'edok_kontrahent' => [
            'group' => 'Konta testowe', 'title' => 'Kontrahent Portalu Kontrahenta (EdEK)', 'script' => 'seed_edok_kontrahent_test.php',
            'desc'  => 'Kontrahent testowy z aktywnym kontem (NIP + e-mail) i kilka dokumentów EdEK w różnych stanach.',
            'fields'  => ['password' => $pw, 'domain' => $dom],
            'actions' => [
                ['id' => 'seed',  'label' => 'Załóż',  'kind' => 'apply',  'use' => ['password', 'domain'], 'req' => ['password']],
                ['id' => 'clean', 'label' => 'Usuń',   'kind' => 'danger', 'use' => ['domain'], 'script' => 'cleanup_edok_kontrahent_test.php'],
            ],
        ],

        // ── Dydaktyka TI ──────────────────────────────────────────────────
        'demo_lessons' => [
            'group' => 'Dydaktyka TI', 'title' => 'Grupa DEMO z zajęciami dla kursanta', 'script' => 'seed_demo_lessons.php',
            'desc'  => '„Pracownia komputerowa (DEMO)” i 8 zajęć (minione, dziś, jutro, za tydzień i dwa) dla konta kursanta. Bez SMS i e-maili.',
            'fields'  => [
                'login'      => ['label' => 'Login kursanta', 'type' => 'text', 'default' => 'test2', 'opt' => '--login'],
                'instructor' => ['label' => 'E-mail prowadzącego', 'type' => 'email', 'opt' => '--instructor', 'help' => 'opcjonalnie'],
            ],
            'actions' => [
                ['id' => 'dry',    'label' => 'Podgląd',          'kind' => 'preview', 'args' => ['--dry-run'], 'use' => ['login', 'instructor']],
                ['id' => 'seed',   'label' => 'Utwórz',           'kind' => 'apply',   'use' => ['login', 'instructor']],
                ['id' => 'reset',  'label' => 'Odśwież (od nowa)', 'kind' => 'apply',  'args' => ['--reset'], 'use' => ['login', 'instructor']],
                ['id' => 'remove', 'label' => 'Usuń dane demo',   'kind' => 'danger',  'args' => ['--remove'], 'use' => ['login']],
            ],
        ],
        'ti_protocols' => [
            'group' => 'Dydaktyka TI', 'title' => 'Grupa TEST z 4 protokołami', 'script' => 'tiTestProtocols.php',
            'desc'  => 'Grupa „TEST — 4 protokoły…” dla prowadzącego: zatwierdzony, zaległy, 0 godzin i bieżący miesiąc. Bez SMS i e-maili.',
            'fields'  => ['who' => ['label' => 'Prowadzący (e-mail albo ID)', 'type' => 'text', 'pos' => true]],
            'actions' => [['id' => 'seed', 'label' => 'Utwórz grupę', 'kind' => 'apply', 'use' => ['who'], 'req' => ['who']]],
        ],
        'ti_faktury' => [
            'group' => 'Dydaktyka TI', 'title' => 'Dane do faktur TI', 'script' => 'seed_ti_faktury.php',
            'desc'  => 'Kursant → dwie grupy (stawka godzinowa i opłata stała) → lekcje z obecnością → rozliczenie miesiąca. Wszystkie e-maile na jeden adres.',
            'fields'  => [
                'email' => ['label' => 'Adres na wszystkie e-maile', 'type' => 'email', 'opt' => '--email'],
                'month' => ['label' => 'Miesiąc', 'type' => 'number', 'opt' => '--month', 'default' => date('n')],
                'year'  => ['label' => 'Rok', 'type' => 'number', 'opt' => '--year', 'default' => date('Y')],
            ],
            'actions' => [
                ['id' => 'seed',  'label' => 'Utwórz',             'kind' => 'apply',  'use' => ['email', 'month', 'year']],
                ['id' => 'clean', 'label' => 'Usuń i utwórz od nowa', 'kind' => 'danger', 'args' => ['--clean'], 'use' => ['email', 'month', 'year']],
            ],
        ],
        'umowa_szkolenia' => [
            'group' => 'Dydaktyka TI', 'title' => 'Umowy szkoleniowe TI (testowe)', 'script' => 'seedUmowaSzkolenia.php',
            'desc'  => 'Dwie umowy SZK/TEST (projekt i zarejestrowana) — poza prawdziwą numeracją RU.',
            'fields'  => [],
            'actions' => [
                ['id' => 'state',   'label' => 'Stan',              'kind' => 'preview'],
                ['id' => 'seed',    'label' => 'Dodaj 2 umowy',     'kind' => 'apply',  'args' => ['--apply']],
                ['id' => 'delprev', 'label' => 'Do usunięcia (podgląd)', 'kind' => 'preview', 'args' => ['--delete']],
                ['id' => 'delete',  'label' => 'Usuń testowe',      'kind' => 'danger', 'args' => ['--delete', '--apply']],
            ],
        ],
        'pfron' => [
            'group' => 'Dydaktyka TI', 'title' => 'Klienci PFRON (4 osoby)', 'script' => 'seed_pfron_test_clients.php',
            'desc'  => 'Czterech klientów TEST z aktywną umową PFRON (bez numeru dokumentu — nie zużywa numeracji).',
            'fields'  => [],
            'actions' => [
                ['id' => 'seed',  'label' => 'Załóż', 'kind' => 'apply'],
                ['id' => 'clean', 'label' => 'Usuń',  'kind' => 'danger', 'script' => 'cleanup_pfron_test_clients.php'],
            ],
        ],
        'nabor' => [
            'group' => 'Dydaktyka TI', 'title' => 'Zgłoszenie z naboru do grup', 'script' => 'seedNaborZgloszenie.php',
            'desc'  => 'Przykładowe zgłoszenie z pełnym obiegiem (konto kandydata, PDF, koszulka EZD, CRM, e-mail). Każde --apply = nowe zgłoszenie.',
            'fields'  => [
                'email'  => ['label' => 'E-mail kandydata', 'type' => 'email', 'opt' => '--email'],
                'phone'  => ['label' => 'Telefon (48…)', 'type' => 'text', 'opt' => '--phone', 'help' => 'opcjonalnie, do SMS-ów statusów'],
                'course' => ['label' => 'ID grupy', 'type' => 'number', 'opt' => '--course', 'help' => 'opcjonalnie'],
            ],
            'actions' => [
                ['id' => 'prev',    'label' => 'Podgląd',          'kind' => 'preview', 'use' => ['email', 'phone', 'course'], 'req' => ['email']],
                ['id' => 'seed',    'label' => 'Utwórz zgłoszenie', 'kind' => 'apply',  'args' => ['--apply'], 'use' => ['email', 'phone', 'course'], 'req' => ['email']],
                ['id' => 'delprev', 'label' => 'Do usunięcia (podgląd)', 'kind' => 'preview', 'args' => ['--delete'], 'use' => ['email']],
                ['id' => 'delete',  'label' => 'Usuń przykładowe', 'kind' => 'danger',  'args' => ['--delete', '--apply'], 'use' => ['email']],
            ],
        ],

        // ── Umowy, wolontariat i CRM ──────────────────────────────────────
        'zlecenie_tech' => [
            'group' => 'Umowy, wolontariat i CRM', 'title' => 'Umowa zlecenie techniczna („---”)', 'script' => 'seedZlecenieTechniczna.php',
            'desc'  => 'Umowa techniczna dla prowadzącego bez zwykłej umowy — bez RU, PDF, M365 i CRM.',
            'fields'  => [
                'osoba' => ['label' => 'Osoba (z rejestru osób)', 'type' => 'text', 'opt' => '--osoba', 'help' => 'domyślnie „Ziemowit Gil”'],
                'email' => ['label' => 'E-mail', 'type' => 'email', 'opt' => '--email'],
                'od'    => ['label' => 'Obowiązuje od', 'type' => 'date', 'opt' => '--od'],
            ],
            'actions' => [
                ['id' => 'prev', 'label' => 'Podgląd', 'kind' => 'preview', 'use' => ['osoba', 'email', 'od']],
                ['id' => 'seed', 'label' => 'Zapisz',  'kind' => 'apply', 'args' => ['--apply'], 'use' => ['osoba', 'email', 'od']],
            ],
        ],
        'oferta_redaktor' => [
            'group' => 'Umowy, wolontariat i CRM', 'title' => 'Ogłoszenie wolontariatu „Redaktor/ka”', 'script' => 'seedOfertaRedaktor.php',
            'desc'  => 'Ogłoszenie w Wolontariat › Zgłoszenia. Ponowne uruchomienie aktualizuje to samo ogłoszenie.',
            'fields'  => [],
            'actions' => [
                ['id' => 'prev',    'label' => 'Podgląd',           'kind' => 'preview'],
                ['id' => 'seed',    'label' => 'Zapisz jako szkic', 'kind' => 'apply', 'args' => ['--apply']],
                ['id' => 'publish', 'label' => 'Zapisz i opublikuj', 'kind' => 'apply', 'args' => ['--apply', '--publish']],
            ],
        ],
        'formularz_redaktor' => [
            'group' => 'Umowy, wolontariat i CRM', 'title' => 'Formularz CRM „Redaktor/ka”', 'script' => 'seedFormularzRedaktor.php',
            'desc'  => 'Formularz webowy CRM /crm/form/redaktor-www (lead capture z polami dodatkowymi i tagami).',
            'fields'  => ['notify' => ['label' => 'Powiadomienie o zgłoszeniu na', 'type' => 'email', 'opt' => '--notify', 'help' => 'opcjonalnie']],
            'actions' => [
                ['id' => 'prev', 'label' => 'Podgląd', 'kind' => 'preview'],
                ['id' => 'seed', 'label' => 'Zapisz',  'kind' => 'apply', 'args' => ['--apply'], 'use' => ['notify']],
            ],
        ],

        // ── Konta techniczne ──────────────────────────────────────────────
        'cloud_tech_account' => [
            'group' => 'Konta techniczne', 'title' => 'Konto techniczne SZO w chmurze plików (administrator API)', 'script' => 'seedCloudTechAccount.php',
            'desc'  => 'Administrator Nextcloud, na którym SZO zakłada konta i grupy zespołów (naprawia błąd 403 „at least a sub admin”). Konto jest tylko w chmurze: w SZO zostają login i zaszyfrowane hasło w ustawieniach, bez użytkownika SZO, więc nie ma go na żadnej liście. Gdy obecne konto API nie jest administratorem, „Załóż” podaje polecenie occ, a „Aktywuj” przełącza SZO po jego wykonaniu.',
            'fields'  => [
                'uid'   => ['label' => 'Login w chmurze', 'type' => 'text', 'default' => 'szo-api', 'opt' => '--uid'],
                'haslo' => ['label' => 'Hasło konta', 'type' => 'password', 'opt' => '--haslo', 'help' => 'co najmniej 16 znaków; puste = wygenerowane (tylko gdy obecne konto API jest administratorem albo z terminala)'],
            ],
            'actions' => [
                ['id' => 'status',   'label' => 'Stan',      'kind' => 'preview', 'args' => ['--status']],
                ['id' => 'create',   'label' => 'Załóż',     'kind' => 'apply',   'args' => ['--create'], 'use' => ['uid', 'haslo']],
                ['id' => 'activate', 'label' => 'Aktywuj',   'kind' => 'apply',   'args' => ['--activate']],
                ['id' => 'forget',   'label' => 'Porzuć oczekujące', 'kind' => 'danger', 'args' => ['--forget']],
            ],
        ],

        // ── Poczta ────────────────────────────────────────────────────────
        'mail_read_all' => [
            'group' => 'Poczta', 'title' => 'Oznacz całą pocztę jako przeczytaną', 'script' => 'mailMarkAllRead.php',
            'desc'  => 'Nieprzeczytane przychodzące w obsłudze (Skrzynka CRM i Poczta EZD — ta sama tabela) → przeczytane; liczniki wątków EZD przeliczone. Spam, ukryte i załatwione bez zmian.',
            'fields'  => ['mailbox' => ['label' => 'Skrzynka (adres albo ID)', 'type' => 'text', 'opt' => '--mailbox', 'help' => 'puste = wszystkie skrzynki']],
            'actions' => [
                ['id' => 'preview', 'label' => 'Ile jest nieprzeczytanych', 'kind' => 'preview', 'use' => ['mailbox']],
                ['id' => 'apply',   'label' => 'Oznacz jako przeczytane',   'kind' => 'danger',  'args' => ['--apply'], 'use' => ['mailbox']],
            ],
        ],

        // ── EODoK i Zadania ───────────────────────────────────────────────
        'edok_docs' => [
            'group' => 'EdEK i Zadania', 'title' => '20 dokumentów testowych EdEK', 'script' => 'seed_edok_test_docs.php',
            'desc'  => '10 wydatków i 10 przychodów (EODoK-TEST/…), większość zaakceptowana. Każde uruchomienie dokłada kolejne 20. Usuwanie: EdEK › „Usuń testowe”.',
            'fields'  => [],
            'actions' => [['id' => 'seed', 'label' => 'Dodaj 20 dokumentów', 'kind' => 'apply']],
        ],
        'tasks' => [
            'group' => 'EdEK i Zadania', 'title' => 'Dane testowe modułu Zadania', 'script' => 'seed_tasks.php',
            'desc'  => '3 konta testowe, 2 obszary, listy i zadania.',
            'fields'  => [],
            'actions' => [
                ['id' => 'seed',  'label' => 'Utwórz',                'kind' => 'apply'],
                ['id' => 'clean', 'label' => 'Usuń i utwórz od nowa', 'kind' => 'danger', 'args' => ['--clean']],
            ],
        ],
        'zadania_powiadomienia' => [
            'group' => 'EdEK i Zadania', 'title' => '3 zadania z powiadomieniami', 'script' => 'seedZadaniaPowiadomienia.php',
            'cli_only' => true,
            'desc'  => 'Zadania przez to samo API co formularz (powiadomienia jak od użytkownika). Uruchamia osobny proces PHP — tylko z terminala.',
            'fields'  => [
                'as'     => ['label' => 'Autor (e-mail)', 'type' => 'email', 'opt' => '--as'],
                'assign' => ['label' => 'Przypisz do (e-maile po przecinku)', 'type' => 'text', 'opt' => '--assign'],
                'ws'     => ['label' => 'ID obszaru', 'type' => 'number', 'opt' => '--ws'],
            ],
            'actions' => [
                ['id' => 'prev', 'label' => 'Podgląd', 'kind' => 'preview', 'use' => ['as', 'assign', 'ws']],
                ['id' => 'seed', 'label' => 'Utwórz',  'kind' => 'apply', 'args' => ['--apply'], 'use' => ['as', 'assign', 'ws']],
            ],
        ],
    ];
}

/**
 * Argumenty dla akcji z danych formularza. Zwraca [skrypt, argumenty, błąd|null].
 * @return array{0:string,1:string[],2:?string}
 */
function seedersBuildArgs(array $entry, array $action, array $input): array
{
    $script = (string)($action['script'] ?? $entry['script']);
    $args = array_map('strval', $action['args'] ?? []);
    $pos = [];
    $opt = [];
    foreach ($action['use'] ?? [] as $name) {
        $f = $entry['fields'][$name] ?? null;
        if (!$f) continue;
        $type = $f['type'] ?? 'text';
        $v = $type === 'check' ? !empty($input[$name]) : trim((string)($input[$name] ?? ''));
        if (in_array($name, $action['req'] ?? [], true) && ($v === '' || $v === false)) {
            return [$script, [], 'Uzupełnij pole: ' . $f['label'] . '.'];
        }
        if ($type === 'email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            return [$script, [], 'Niepoprawny adres w polu: ' . $f['label'] . '.'];
        }
        if ($type === 'select' && $v !== '' && !isset($f['options'][$v])) {
            return [$script, [], 'Niedozwolona wartość w polu: ' . $f['label'] . '.'];
        }
        if (!empty($f['pos'])) {
            // argumenty pozycyjne muszą zachować kolejność — pusty w środku zastępuje wartość domyślna
            $pos[] = $v !== '' ? $v : (string)($f['default'] ?? '');
        } elseif (!empty($f['flag'])) {
            if ($v) $opt[] = $f['flag'];
        } elseif (!empty($f['opt']) && $v !== '') {
            $opt[] = $f['opt'] . '=' . $v;
        }
    }
    while ($pos && end($pos) === '') array_pop($pos);
    return [$script, array_merge($args, $pos, $opt), null];
}

/** Polecenie do terminala; wartości z $secrets (hasła) zastąpione gwiazdkami. */
function seedersCommand(string $script, array $args, array $secrets = []): string
{
    $parts = ['php', 'cli/' . $script];
    foreach ($args as $a) $parts[] = in_array($a, $secrets, true) ? "'********'" : escapeshellarg($a);
    return implode(' ', $parts);
}

/**
 * Gotowe polecenia terminala dla akcji seedera (do karty w Admin › Seedery): pola z wartością domyślną,
 * hasło jako '<hasło>', pozostałe wymagane jako <etykieta>. @return list<array{0:string,1:string}> [akcja, polecenie]
 */
function seedersCliExamples(array $entry): array
{
    $out = [];
    foreach ($entry['actions'] ?? [] as $a) {
        $input = [];
        foreach ($entry['fields'] ?? [] as $name => $f) {
            $t = $f['type'] ?? 'text';
            $def = (string)($f['default'] ?? '');
            if ($t === 'password') $input[$name] = '<hasło>';
            elseif ($def !== '') $input[$name] = $def;
            elseif (in_array($name, $a['req'] ?? [], true)) $input[$name] = $t === 'email' ? 'adres@example.org' : '<' . mb_strtolower((string)$f['label']) . '>';
        }
        [$script, $args, $err] = seedersBuildArgs($entry, $a, $input);
        if ($err === null) $out[] = [(string)$a['label'], seedersCommand($script, $args)];
    }
    return $out;
}

/** Wartości pól, które są hasłami — do zamaskowania w wyświetlanym poleceniu. */
function seedersSecrets(array $entry, array $input): array
{
    $out = [];
    foreach ($entry['fields'] ?? [] as $name => $f) {
        if (($f['type'] ?? '') === 'password' && ($input[$name] ?? '') !== '') $out[] = (string)$input[$name];
    }
    return $out;
}
