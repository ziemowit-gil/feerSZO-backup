<?php
/**
 * modules/it_portal/lib/itPortalTozsamoscSeed.php — artykuł „System Tożsamości: Twoje konto o koncie” w usłudze „Mój login”
 * (polecenie 2026-11-14: „opisz /tozsamosc”). Źródła: tozsamosc/index.php ($tabs: Przegląd, Dane konta, Zabezpieczenia,
 * Urządzenia i logowania, Usługi, Logowanie jednokrotne, Kod IKA (gdy jest), Moje dane (RODO), Pomoc i informacje, Administracja
 * dla admina; $sec_items: Hasło, Telefon do SMS, Weryfikacja dwuskładnikowa, Klucz bezpieczeństwa), tozsamosc/login.php (osobne
 * logowanie), tozsamosc/mfa.php, modules/account_security (urządzenia, „To nie ja”, powiadomienia), modules/sso_logto/view/userSection.php.
 * 2026-11-14: sekcja „Czym jest Entra ID” („Tożsamość do niedawna obsługiwało Entra od MS, opisz czym jest Entra”).
 * Ramka ITP_STAN_NA. Używa migracja '2026-11_it_portal_tozsamosc'.
 * 2026-12-11 („napisz dokumentację do nowej Tożsamości”): menu po uproszczeniu (Kod IKA w Zabezpieczeniach, pomoc na dole
 * Przeglądu, metody weryfikacji z Zabezpieczeń) i panel samoobsługi konta logowania jednokrotnego (modules/sso_logto,
 * SsoSelfService). Migracja '2026-12_it_portal_tozsamosc_v2'.
 */

require_once __DIR__ . '/itPortalLogowanieSzoSeed.php';
require_once __DIR__ . '/itPortalIamSeed.php';

function itPortalTozsamoscApply(string $app): string {
    require_once dirname(__DIR__) . '/logic/itPortal.php';
    itPortalMigrate();
    $app = rtrim($app, '/');
    $cat = db_one("SELECT id FROM itp_categories WHERE slug = 'moj-login'");
    if (!$cat) return 'brak usługi „Mój login” — pominięto';
    $catId = (int)$cat['id'];
    $slug = 'system-tozsamosci';
    $title = 'System Tożsamości: Twoje konto o koncie';
    $old = db_one("SELECT id, related FROM itp_articles WHERE category_id = ? AND slug = ?", [$catId, $slug]);
    $related = $old ? itPortalIds($old['related'] ?? '[]') : [];
    foreach (db_all("SELECT id FROM itp_articles WHERE category_id = ? AND slug IN ('iam','ika','logowanie-do-szo')", [$catId]) as $r) {
        if (!in_array((int)$r['id'], $related, true)) $related[] = (int)$r['id'];
    }
    itPortalArticleSave(['title' => $title, 'slug' => $slug, 'category_id' => $catId,
        'keywords' => 'klucz dostępu, passkey, odcisk palca, face id, windows hello, klucz usb, konto iam, aplikacja uwierzytelniająca, authenticator, kody zapasowe, zalogowane urządzenia, zaufane urządzenia, aplikacje z dostępem, odbierz dostęp, wyloguj, entra, entra id, azure active directory, azure ad, microsoft entra, identyfikator obiektu entra id, system tożsamości, tożsamość, tozsamosc, moje konto, dane konta, uid, identyfikator sieciowy, zabezpieczenia, hasło, telefon do sms, weryfikacja dwuskładnikowa, mfa, 2fa, klucz bezpieczeństwa, passkey, urządzenia i logowania, to nie ja, wyloguj wszędzie, usługi, logowanie jednokrotne, kod ika, rodo, moje dane, rejestr czynności',
        'blocks' => json_encode(itPortalTozsamoscBlocks($app), JSON_UNESCAPED_UNICODE), 'is_published' => 1, 'is_pinned' => 1, 'sort_order' => 3,
        'related' => $related], $old ? (int)$old['id'] : 0);
    return "moj-login/{$slug} — {$title} (" . ($old ? 'nadpisany' : 'utworzony') . ')';
}

function itPortalTozsamoscBlocks(string $app): array {
    $tz = $app . '/tozsamosc/';
    $s = static fn(string $hash): string => $app . '/tozsamosc/index.php#' . $hash;
    $b = $app . '/uslugi-it/uslugi/moj-login/';
    $hd = $app . '/helpdesk/new.php';
    return [
        itPortalStanNaBlock(),
        ['type' => 'text', 'html' => '<p>System Tożsamości to Twoje konto o koncie. W jednym miejscu sprawdzasz swoje dane w organizacji, ustawiasz hasła i zabezpieczenia, widzisz, gdzie jesteś zalogowany, i z czego korzystasz. '
            . 'Nie służy do codziennej pracy. Zaglądasz tu, gdy chcesz coś zmienić albo sprawdzić.</p>'
            . '<p>Otworzysz go pod adresem <a href="' . $tz . '">System Tożsamości</a> albo z menu SZO, pozycja „System Tożsamości”. Logujesz się tym samym kontem co do SZO. '
            . 'Strona ma własny wygląd, podobny do ustawień konta Microsoft. Z lewej jest menu sekcji, a u góry odnośnik „Wróć do SZO”.</p>'],

        itPortalIamTozsamoscBlock($app),

        ['type' => 'text', 'html' => '<h2>Sekcje w menu</h2>'
            . '<p>Menu ma siedem pozycji. Rzadziej używane rzeczy są w środku sekcji, do których pasują.</p><ul>'
            . '<li><a href="' . $s('przeglad') . '">Przegląd</a>: kafle z najważniejszymi informacjami i skrótami, na przykład stan zabezpieczeń i Twoje usługi. Na dole strony jest krótki opis, do czego służy System Tożsamości.</li>'
            . '<li><a href="' . $s('podstawowe') . '">Dane konta</a>: imię i nazwisko, numer UID, identyfikator sieciowy, czyli login do panelu, typ konta i uprawnienia wynikające z roli. Numer UID dostajesz przy zawarciu umowy i zostaje z Tobą na stałe.</li>'
            . '<li><a href="' . $s('bezpieczenstwo') . '">Zabezpieczenia</a>: hasło do SZO, telefon do SMS-ów, weryfikacja dwuskładnikowa, klucz bezpieczeństwa i Kod IKA.</li>'
            . '<li><a href="' . $s('sso') . '">Logowanie jednokrotne</a>: Twoje konto IAM i chmury plików. Opis jest niżej.</li>'
            . '<li><a href="' . $s('urzadzenia') . '">Urządzenia i logowania</a>: gdzie i kiedy logowałeś się do SZO, znane urządzenia i powiadomienia o nowych logowaniach.</li>'
            . '<li><a href="' . $s('uslugi') . '">Usługi</a>: systemy, do których logujesz się tym kontem, z informacją, co jest włączone, a co czeka na konfigurację.</li>'
            . '<li><a href="' . $s('rejestr') . '">Moje dane (RODO)</a>: co dzieje się z Twoimi danymi osobowymi, kto ma upoważnienie do ich przetwarzania i jakie czynności wykonano na Twojej umowie.</li></ul>'
            . '<p>Administratorzy widzą jeszcze sekcję Administracja z narzędziami do zarządzania kontami. Stare odnośniki do sekcji Kod IKA i Pomoc dalej działają i prowadzą w nowe miejsca.</p>'],

        ['type' => 'text', 'html' => '<h2>Zabezpieczenia</h2>'
            . '<p>Każde ustawienie rozwijasz osobno. Przy każdym widać, czy jest gotowe, czy czegoś brakuje.</p><ul>'
            . '<li>Hasło: hasło do SZO przy logowaniu e-mailem i hasłem. Hasło IAM i chmury plików zmieniasz w sekcji Logowanie jednokrotne, a hasło do poczty na stronie Nowe hasło.</li>'
            . '<li>Telefon do SMS: numer, na który wysyłamy kody i hasła startowe. Potwierdzasz go kodem z SMS-a.</li>'
            . '<li>Weryfikacja dwuskładnikowa i klucz bezpieczeństwa: drugi składnik przy logowaniu do SZO. Przycisk „Zarządzaj metodami weryfikacji” otwiera osobną stronę, na której dodasz aplikację z kodami, kody zapasowe albo klucz.</li>'
            . '<li>Kod IKA: sześć cyfr, którymi potwierdzasz dostęp do chronionych danych, na przykład umów. Widzą go tylko osoby, które mają Kod IKA. Zmieniasz go na dole tej sekcji: wpisujesz obecny kod i dwa razy nowy.</li></ul>'],

        ['type' => 'text', 'html' => '<h2>Logowanie jednokrotne: Twoje konto IAM</h2>'
            . '<p>Konto IAM to jedno konto do chmury plików i kolejnych aplikacji Fundacji. Logujesz się nim na stronie logowania jednokrotnego. '
            . 'Wszystko, co dotyczy tego konta, zmienisz w SZO, w sekcji <a href="' . $s('sso') . '">Logowanie jednokrotne</a>. Nie musisz otwierać osobnej strony z ustawieniami konta.</p><ul>'
            . '<li>Konto: login, imię i nazwisko widoczne w aplikacjach, data ustawienia hasła i ostatniego logowania, konto w chmurze plików. Imię i nazwisko poprawisz od razu w polu i klikniesz „Zapisz”.</li>'
            . '<li>Hasło: nowe hasło do konta IAM. Zmienia się też w chmurze plików. Hasła do poczty i do SZO zostają bez zmian.</li>'
            . '<li>Weryfikacja dwuetapowa: lista Twoich metod z datą dodania i ostatniego użycia. Możesz dodać aplikację uwierzytelniającą albo klucz dostępu, utworzyć kody zapasowe i usunąć metodę, której już nie używasz.</li>'
            . '<li>Gdzie jesteś zalogowany: aktywne logowania z datą i aplikacjami. Przyciskiem „Wyloguj” zamkniesz logowanie, którego nie rozpoznajesz. Niżej są zaufane urządzenia, na których nie pytamy o drugi składnik.</li>'
            . '<li>Aplikacje z dostępem do konta: aplikacje, którym pozwoliłeś korzystać z konta. „Odbierz dostęp” sprawi, że przy następnym wejściu aplikacja zapyta o zgodę.</li></ul>'],

        ['type' => 'wizard', 'title' => 'Aplikacja uwierzytelniająca do konta IAM', 'intro' => '<p>Potrzebujesz telefonu z aplikacją, na przykład Microsoft Authenticator albo Google Authenticator.</p>', 'steps' => [
            ['title' => 'Zacznij', 'html' => '<p>W sekcji <a href="' . $s('sso') . '">Logowanie jednokrotne</a> kliknij „Dodaj aplikację uwierzytelniającą”.</p>', 'images' => []],
            ['title' => 'Zeskanuj kod', 'html' => '<p>W aplikacji w telefonie dodaj nowe konto i zeskanuj kod QR ze strony. Jeśli nie możesz zeskanować, wpisz ręcznie klucz pokazany pod kodem.</p>', 'images' => []],
            ['title' => 'Potwierdź', 'html' => '<p>Wpisz sześć cyfr, które pokazuje aplikacja, i kliknij „Potwierdź”. Dopiero wtedy zapisujemy aplikację. Od teraz przy logowaniu po haśle podasz kod z telefonu.</p>', 'images' => []],
        ]],

        ['type' => 'callout', 'kind' => 'important', 'html' => '<p>Utwórz też kody zapasowe. Przydadzą się, gdy zgubisz telefon. Pokażemy je tylko raz, więc zapisz je albo wydrukuj i trzymaj w bezpiecznym miejscu. '
            . 'Nie zostawiaj otwartego SZO na cudzym komputerze: kto ma Twoją sesję, może zmienić te ustawienia bez hasła.</p>'],

        ['type' => 'wizard', 'title' => 'Klucz dostępu do konta IAM', 'intro' => '<p>Klucz dostępu to logowanie odciskiem palca, Face ID, kodem PIN komputera albo kluczem USB. Działa też jako drugi składnik. Potrzebujesz przeglądarki Chrome, Edge albo Safari.</p>', 'steps' => [
            ['title' => 'Nazwij klucz', 'html' => '<p>W sekcji <a href="' . $s('sso') . '">Logowanie jednokrotne</a>, pod weryfikacją dwuetapową, wpisz nazwę klucza, na przykład „Laptop służbowy”, i kliknij „Dodaj klucz dostępu”.</p>', 'images' => []],
            ['title' => 'Wpisz kod z e-maila', 'html' => '<p>Na adres Twojego konta przyjdzie kod. Wpisz go i kliknij „Dalej”. Kod zastępuje hasło i potwierdza, że to Ty.</p>', 'images' => []],
            ['title' => 'Potwierdź w przeglądarce', 'html' => '<p>Przeglądarka otworzy okienko. Dotknij czytnika palca, spójrz w kamerę, wpisz PIN komputera albo włóż klucz USB.</p>', 'images' => []],
            ['title' => 'Gotowe', 'html' => '<p>Klucz pojawi się na liście metod weryfikacji. Jeśli przeglądarka nie pozwoli dodać klucza, użyj odnośnika do strony logowania jednokrotnego pod przyciskiem.</p>', 'images' => []],
        ]],

        ['type' => 'text', 'html' => '<h2>Urządzenia i logowania</h2>'
            . '<p>Sekcja pokazuje ostatnie logowania do SZO i zapamiętane urządzenia. Jeśli nie rozpoznajesz jakiegoś logowania, kliknij „To nie ja”. Wylogujemy wtedy wszystkie inne urządzenia, a zgłoszenie potwierdzimy e-mailem. Potem zmień hasło. '
            . 'Przyciskiem „Wyloguj wszystkie inne” zamkniesz sesje na pozostałych urządzeniach także bez zgłoszenia. W tej samej sekcji ustawisz, kiedy wysyłamy Ci powiadomienie o nowym logowaniu. '
            . 'Logowania do konta IAM są w sekcji Logowanie jednokrotne.</p>'],

        ['type' => 'text', 'html' => '<h2>Czym jest Entra ID i co ma wspólnego z Systemem Tożsamości</h2>'
            . '<p>Entra ID to usługa firmy Microsoft, która przechowuje konta i hasła do Microsoft 365. Wcześniej nazywała się Azure Active Directory. '
            . 'Dzięki niej jednym kontem logowałeś się do Outlooka, Teams i OneDrive.</p>'
            . '<p>Do niedawna System Tożsamości działał właśnie na Entra ID. Gdy zmieniałeś tu hasło, zmieniało się ono też w Microsoft 365. '
            . 'Teraz odchodzimy od Microsoft 365, więc tę rolę przejmuje nasze własne konto IAM. Entra ID zostaje tylko dla administratorów, dopóki Microsoft 365 całkiem nie zniknie.</p>'
            . '<p>Dlatego w danych konta możesz jeszcze zobaczyć pola „Login Microsoft 365” i „Identyfikator obiektu Entra ID”. To ślad po starym systemie. Nie musisz nic z nimi robić.</p>'],

        ['type' => 'callout', 'kind' => 'warn', 'html' => '<p>Widzisz w Systemie Tożsamości błędne dane, na przykład złe imię albo rolę? Nie zmieniaj ich na własną rękę, tylko <a href="' . $hd . '">napisz do Helpdesku IT</a>. '
            . 'Dane osobowe, takie jak telefon, adres i rachunek, zmieniasz w Panelu współpracownika.</p>'],
    ];
}
