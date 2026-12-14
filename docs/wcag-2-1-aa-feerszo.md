# WCAG 2.1 A/AA w feerSZO

Lista kryteriów z załącznika do ustawy z 4 kwietnia 2019 r. o dostępności cyfrowej (stan na 2023-08-14), opisana pod ten projekt: co kryterium oznacza w naszym kodzie i gdzie go pilnować. Obowiązuje przy każdym nowym i zmienianym ekranie.

Kryteria z przypisem 1) w ustawie (2.4.1, 2.4.2, 2.4.5, 3.1.2, 3.2.3, 3.2.4, 4.1.3) nie dotyczą aplikacji mobilnych. Nasze PWA (`/mobilna`, panele kursanta i dydaktyka) to strony WWW, więc dotyczą ich wszystkie.

## Wzorce do kopiowania

- Ekrany wejścia: `includes/auth_screen.php` ma skip-link, `<main id tabindex="-1">`, `lang="pl"`, przełącznik rozmiaru tekstu (`data-fs`), czerwony fokus 3 px.
- Pasek ułatwień: `modules/ti/view/portal/_a11y.php` (kontrast, rozmiar tekstu, odstępy, podkreślenie linków, `aria-pressed`, `aria-live`).
- Panel kursanta: `karty30/ti/kursant/_layout_head.php` ma skip-link.
- Style fokusu: `assets/css/crm-module.css`, `dynamics.css`, `directory-module.css`, `ezd-tz-theme.css`.

## Do sprawdzenia w pierwszej kolejności

Wynik szybkiego przeglądu kodu, nie pełnego audytu.

1. Zrobione 2026-12-14: `includes/header.php` ma link „Przejdź do treści” (`.szo-skip`) i region `#szo-main` z `role="main"`, zamykany w `includes/footer.php`. Do sprawdzenia w przeglądarce, zwłaszcza w EZD.
2. `autocomplete="off"` występuje około 416 razy. W polach z danymi osoby wypełniającej (imię, e-mail, telefon, adres) łamie 1.3.5.
3. Skrót „?” (pomoc, `includes/header.php:705`) jest jednoznakowy. Musi być nieaktywny w polach tekstowych albo dać się wyłączyć (2.1.4).
4. Poziom uwierzytelnienia w Tożsamości (`tz_session_timeout_check`, `includes/tz_auth.php:79`) spada bez ostrzeżenia. Jeśli użytkownik traci przez to wpisane dane, potrzebne jest ostrzeżenie i przedłużenie (2.2.1).
5. Kolor FEER `#1E6DFF` na białym daje kontrast 4,48:1. Wystarcza dla ikon, obramowań i dużego tekstu (3:1), ale minimalnie nie spełnia progu 4,5:1 dla zwykłego tekstu, linków w treści i białych napisów na przyciskach w tym kolorze.

## 1. Postrzegalność

### 1.1 Alternatywa tekstowa

- **1.1.1 Treść nietekstowa (A).** Ikony Bootstrap Icons obok tekstu dostają `aria-hidden="true"`. Przycisk z samą ikoną dostaje `aria-label` (tak jak w pasku górnym). Logo, zdjęcia profilowe i skany w EZD mają `alt`. Obrazki ozdobne mają `alt=""`. Wykresy w Analityce mają tabelę lub opis z tymi samymi danymi.

### 1.2 Multimedia

Dotyczy eLearningu TI, materiałów zewnętrznych, nagrań BBB i Zoom udostępnianych kursantom.

- **1.2.1 Tylko audio lub tylko wideo (A).** Nagranie samego dźwięku ma transkrypcję, niemy film ma opis tekstowy.
- **1.2.2 Napisy rozszerzone (A).** Każde nagranie z dźwiękiem publikowane w lekcji ma napisy (VTT), także nagrania zajęć.
- **1.2.3 Audiodeskrypcja lub alternatywa tekstowa (A).** Jeśli obraz niesie treść, której nie słychać (slajdy, pokaz ekranu), obok jest opis tekstowy.
- **1.2.5 Audiodeskrypcja (AA).** Dla nagrań instruktażowych wystarcza lektor, który mówi, co robi na ekranie. Prowadzących trzeba o to prosić przy nagrywaniu.

### 1.3 Możliwość adaptacji

- **1.3.1 Informacje i relacje (A).** Nagłówki `h1` do `h3` w kolejności, jeden `h1` na ekran. Tabele danych z `<th scope>`, listy jako `ul`/`ol`. Pola z `<label for>`, grupy opcji w `fieldset` z `legend`. Kafle Metro i układy Tailwind nie mogą udawać nagłówków samą wielkością czcionki.
- **1.3.2 Zrozumiała kolejność (A).** Kolejność w DOM zgodna z kolejnością czytania. Bez przestawiania treści przez `order` i pozycjonowanie absolutne. Modale poza `tab-pane`.
- **1.3.3 Właściwości zmysłowe (A).** W instrukcjach i artykułach `/uslugi-it` nie piszemy „kliknij zielony przycisk po prawej”, tylko podajemy nazwę przycisku.
- **1.3.4 Orientacja (AA).** Żaden ekran nie wymusza pionu ani poziomu, także PWA i dialer.
- **1.3.5 Określenie pożądanej wartości (AA).** Pola z danymi osoby wypełniającej mają właściwe `autocomplete` (`given-name`, `family-name`, `email`, `tel`, `postal-code`, `username`, `current-password`, `one-time-code`). `autocomplete="off"` zostaje tylko tam, gdzie pracownik wpisuje dane innej osoby.

### 1.4 Rozróżnialność

- **1.4.1 Użycie koloru (A).** Statusy umów, zadań, płatności i obecności mają tekst lub ikonę, nie sam kolor plakietki. Linki w treści są podkreślone. Błąd pola to komunikat, nie tylko czerwona ramka.
- **1.4.2 Kontrola odtwarzania dźwięku (A).** Nic nie gra samo. Dzwonki powiadomień i dialera trwają poniżej 3 sekund albo dają się wyciszyć.
- **1.4.3 Kontrast, minimum (AA).** Tekst 4,5:1, duży tekst 3:1. Kolorów tła nie bierzemy z ustawień brandingu bez sprawdzenia. Uwaga na szary tekst pomocniczy (`text-muted`, `tw-text-gray-400`) i tekst na kaflach.
- **1.4.4 Zmiana rozmiaru tekstu (AA).** Powiększenie do 200% bez utraty treści. Rozmiary w `rem`, bez stałych wysokości w `px` na kontenerach z tekstem. Viewport bez `user-scalable=no`.
- **1.4.5 Obrazy tekstu (AA).** Nagłówki, przyciski i banery jako tekst HTML, nie grafika z napisem. Wyjątek: logo.
- **1.4.10 Dopasowanie do ekranu (AA).** Przy szerokości 320 px bez przewijania w poziomie. Szerokie tabele (listy umów, EZD, rozliczenia TI) w `table-responsive` albo w widoku kart.
- **1.4.11 Kontrast elementów nietekstowych (AA).** Obramowania pól, przełączniki, ikony bez podpisu i obrys fokusu mają 3:1 do tła. Jasnoszara ramka pola na białym zwykle nie wystarcza.
- **1.4.12 Odstępy w tekście (AA).** Po zwiększeniu interlinii do 1,5 i odstępów między literami tekst się nie ucina. Bez `overflow:hidden` i stałej wysokości na elementach z tekstem.
- **1.4.13 Treść spod kursora lub fokusu (AA).** Tooltipy, dropdowny i podpowiedzi da się zamknąć klawiszem Esc, da się na nie najechać i nie znikają same. Istotnej informacji nie chowamy tylko w atrybucie `title`.

## 2. Funkcjonalność

### 2.1 Dostępność z klawiatury

- **2.1.1 Klawiatura (A).** Wszystko da się zrobić bez myszy. Klikalne są `button` i `a`, nie `div onclick`. Dotyczy zwłaszcza kafli, wierszy tabel z `onclick`, przeciągania w Zadaniach i kalendarzu (potrzebna alternatywa w menu), podpisu odręcznego (alternatywa: podpis wpisany) oraz TinyMCE.
- **2.1.2 Bez pułapki na klawiaturę (A).** Z modala, offcanvasu, wyszukiwarki Ctrl+K, edytora i osadzonych ramek (BBB, Zoom, Mosaico) da się wyjść klawiaturą.
- **2.1.4 Jednoznakowe skróty klawiaturowe (A).** Skróty z modyfikatorem (Ctrl+K) są w porządku. Skróty jednoznakowe działają tylko poza polami tekstowymi albo dają się wyłączyć.

### 2.2 Wystarczający czas

- **2.2.1 Dostosowanie czasu (A).** Przed wygaśnięciem sesji lub formularza użytkownik dostaje ostrzeżenie i możliwość przedłużenia. Dotyczy sesji SZO, poziomów Tożsamości, testów i quizów TI z limitem czasu (możliwość wydłużenia czasu dla uczestnika), kodów SMS i linków jednorazowych.
- **2.2.2 Pauza, zatrzymanie, ukrycie (A).** Karuzele, automatyczne odświeżanie list i animacje dłuższe niż 5 sekund mają przycisk zatrzymania. Szanujemy `prefers-reduced-motion`.

### 2.3 Ataki padaczki

- **2.3.1 Trzy błyski (A).** Nic nie miga częściej niż 3 razy na sekundę. Dotyczy też pulsujących plakietek powiadomień i materiałów wideo.

### 2.4 Możliwość nawigacji

- **2.4.1 Możliwość pominięcia bloków (A).** Pierwszy element fokusowalny to link „Przejdź do treści” prowadzący do `<main id tabindex="-1">`. Wzorzec w `auth_screen.php`.
- **2.4.2 Tytuł strony (A).** `$_page_title` ustawiony na każdym ekranie, konkretny („Umowa 12/2026”, nie „Szczegóły”). Format „Tytuł, nazwa organizacji” robi `header.php`.
- **2.4.3 Kolejność fokusu (A).** Fokus idzie zgodnie z układem. Po otwarciu modala trafia do środka, po zamknięciu wraca na przycisk, który go otworzył. Bez dodatnich wartości `tabindex`. Po podmianie treści przez AJAX fokus nie ginie.
- **2.4.4 Cel linku (A).** Zamiast „więcej”, „tutaj”, „pobierz” piszemy, co i skąd. W tabelach powtarzalne akcje dostają `aria-label` z nazwą wiersza („Edytuj umowę 12/2026”).
- **2.4.5 Wiele dróg (AA).** Do każdego ekranu prowadzą co najmniej dwie drogi. U nas to menu, wyszukiwarka Ctrl+K i launcher. Nowy ekran trzeba dodać do menu i do wyników wyszukiwarki.
- **2.4.6 Nagłówki i etykiety (AA).** Nagłówki i etykiety mówią, co jest pod nimi. Krótko, bez zapychaczy.
- **2.4.7 Widoczny fokus (AA).** Nigdy `outline:none` bez zamiennika. Gruby obrys `:focus-visible` o kontraście 3:1, na ekranach wejścia czerwony `#c50f1f` 3 px z odstępem.

### 2.5 Metody obsługi

- **2.5.1 Gesty dotykowe (A).** Przesuwanie palcem i szczypanie mają odpowiednik w przycisku (PWA, dialer, kalendarz).
- **2.5.2 Rezygnacja ze wskazania (A).** Akcje uruchamiamy na `click`, nie na `mousedown` ani `touchstart`, żeby dało się zsunąć palec i zrezygnować.
- **2.5.3 Etykieta w nazwie (A).** `aria-label` zawiera widoczny tekst przycisku. Przycisk „Zapisz” nie może mieć `aria-label="Zatwierdź formularz"`.
- **2.5.4 Aktywowanie ruchem (A).** Nie używamy potrząsania ani przechylania telefonu.

## 3. Zrozumiałość

### 3.1 Możliwość odczytania

- **3.1.1 Język strony (A).** `<html lang="pl">` w każdym układzie, także w samodzielnych stronach publicznych, wydrukach HTML i szablonach maili.
- **3.1.2 Język części (AA).** Fragmenty w innym języku dostają `lang` (materiały kursów językowych, angielskie nazwy usług czytane przez syntezator, treści dla wolontariuszy z zagranicy).

### 3.2 Przewidywalność

- **3.2.1 Po otrzymaniu fokusu (A).** Samo wejście fokusem w pole niczego nie wysyła, nie otwiera modala i nie przenosi na inną stronę.
- **3.2.2 Podczas wprowadzania danych (A).** `select onchange` nie przeładowuje strony bez uprzedzenia. Filtry list mają przycisk „Filtruj” albo opis przy polu, że lista odświeża się sama.
- **3.2.3 Spójna nawigacja (AA).** Menu z `includes/menu.php` i pasek górny w tej samej kolejności na każdym ekranie modułu.
- **3.2.4 Spójna identyfikacja (AA).** Ta sama funkcja ma wszędzie tę samą nazwę i ikonę (Zapisz, Usuń, Drukuj, Eksport). W TI piszemy „uczestnik”, nie „kursant”.

### 3.3 Pomoc przy wprowadzaniu informacji

- **3.3.1 Identyfikacja błędu (A).** Błąd opisany tekstem przy polu, pole z `aria-invalid="true"` i `aria-describedby`, podsumowanie błędów z `role="alert"`.
- **3.3.2 Etykiety lub instrukcje (A).** Każde pole ma widoczną etykietę. Placeholder nie zastępuje etykiety. Format podajemy z góry (PESEL 11 cyfr, data DD.MM.RRRR), pola wymagane oznaczamy tekstem. Wymagalność ustawia `formFieldsAttach()`.
- **3.3.3 Sugestie korekty błędów (AA).** Komunikat mówi, jak poprawić („Numer konta ma 26 cyfr, wpisano 24”), nie tylko „Błędna wartość”.
- **3.3.4 Zapobieganie błędom prawnym i finansowym (AA).** Przed nieodwracalną operacją jest podsumowanie do sprawdzenia, potwierdzenie albo możliwość cofnięcia. Dotyczy podpisywania umów i oświadczeń, paczek przelewów (iPKO, US), płatności Stripe i PayU, zgód RODO, zamknięcia grupy i roku, wysyłek masowych, usuwania.

## 4. Kompatybilność

- **4.1.1 Poprawność kodu (A).** Unikalne `id` (szczególnie w modalach i wierszach generowanych w pętli oraz w treści doładowanej przez AJAX), zamknięte znaczniki. Polski cudzysłów w atrybutach zapisujemy jako „ i ”, bo znak ASCII `"` rozbija atrybut.
- **4.1.2 Nazwa, rola, wartość (A).** Własne kontrolki mają rolę i stan: `aria-expanded` na rozwijanych, `aria-pressed` na przełącznikach, `aria-selected` na zakładkach, `aria-current="page"` w menu. Modal z `role="dialog"`, `aria-modal` i `aria-labelledby`. Najpierw natywny element HTML, ARIA dopiero gdy go brakuje.
- **4.1.3 Komunikaty o stanie (AA).** Toasty, „Zapisano”, liczniki wyników, postęp importu i błędy z AJAX trafiają do regionu `role="status"` lub `aria-live="polite"`, a błędy do `role="alert"`. Region musi istnieć w DOM przed wstawieniem treści.

## Jak sprawdzać ekran przed commitem

1. Przejść cały ekran samym klawiszem Tab i Shift+Tab, uruchomić każdą akcję Enterem lub spacją.
2. Powiększyć stronę do 200% i zwęzić okno do 320 px.
3. Sprawdzić kontrast tekstu, ramek i fokusu (DevTools, zakładka Accessibility).
4. Wywołać błąd formularza i sprawdzić, czy komunikat jest przy polu i czy czytnik go ogłosi.
5. Przeczytać ekran VoiceOverem (Cmd+F5): tytuł, nagłówki, etykiety, komunikaty.
