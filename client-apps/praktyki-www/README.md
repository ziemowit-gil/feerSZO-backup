# praktyki.feer.org.pl

Statyczny panel dla kandydatów i praktykantów. Działa jako cienki klient REST API SZO (`modules/internships/api.php`). Nie ma bazy danych, PHP ani kroku budowania.

## Pliki

- `index.html` to szkielet strony.
- `assets/app.js` zawiera całą logikę: trasy w `#hash`, klienta API i logowanie.
- `assets/app.css` to style w stylu METRO (kafle, kanciaste elementy, jak w panelu SZO).
- `config.js` to **jedyny plik do zmiany przy wdrożeniu**. Są w nim adres API, dane Logto i e-mail kontaktowy.
- `.htaccess` ustawia nagłówki bezpieczeństwa i ścisłą politykę CSP: bez skryptów i stylów inline, połączenia tylko do SZO i Logto.

## Wdrożenie

1. Skopiuj katalog na hosting domeny `praktyki.feer.org.pl` (wymagane HTTPS).
2. W SZO, w tabeli `settings`, wpisz `praktyki_cors_origins = https://praktyki.feer.org.pl`. To wartość domyślna.
3. Logowanie przez FEER SSO (opcjonalne; bez niego działa logowanie kodem `ipk_…` od opiekuna):
   - W Logto utwórz aplikację typu **Single Page App**.
   - Jako adres przekierowania i adres po wylogowaniu ustaw `https://praktyki.feer.org.pl/`.
   - Przypisz do aplikacji zasób API `https://szo.feer.org.pl/api/praktyki`.
   - Utwórz rolę „praktykant” z uprawnieniem `praktyki:self`.
   - Wpisz identyfikator aplikacji w `config.js` → `logto.appId`.
4. Jeśli zmieniasz domenę API albo Logto, popraw ją także w `connect-src` i `form-action` w `.htaccess`.

## Dostępność (WCAG 2.2 AA)

- Po zmianie widoku zmienia się tytuł karty, a fokus przechodzi na `<h1>`. Komunikaty trafiają do regionu `aria-live`.
- Błędy formularza są zebrane na górze w podsumowaniu z linkami do pól i powtórzone przy każdym polu (`aria-invalid` i `aria-describedby`).
- Elementy do kliknięcia mają co najmniej 44 px wysokości, a fokus jest widoczny (3 px).
- Kontrast tekstu wynosi co najmniej 4,5:1.
- Strona obsługuje tryb ciemny, tryb wymuszonych kolorów (wysoki kontrast) i ustawienie ograniczonego ruchu.
- Godziny w dzienniku można wpisać z przecinkiem (np. „1,5”).

Token dostępu jest przechowywany tylko w `sessionStorage` i znika po zamknięciu karty. Linki do dokumentów są ważne przez 10 minut, dlatego przy każdym kliknięciu „Pobierz” panel pobiera świeży link.
