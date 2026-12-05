# Panel prowadzącego TI, widok „portal”: co jest w której sekcji

Zrzuty z 5.12.2026 zrobiono lokalnie na koncie testowym „Dydaktyk (TEST)” z grupą „Grupa testowa portalu prowadzącego”. Grupa ma jednego kursanta i dwie lekcje: dzisiejszą (zdalną) i za tydzień. Wszystkie dane na zrzutach są testowe, w bazie nic nie zostaje. Panel jest pod adresem `/karty30/ti/dydaktyk/`.

Widok włącza się w menu „Moje konto” → „Wygląd panelu” albo adresem `?menu=portal`. Do klasycznego panelu wraca `?menu=top`. Wybór zapamiętuje się dla każdego prowadzącego, a domyślny widok dla wszystkich ustawia `settings.dyd_menu_layout`.

Na każdej stronie jest ten sam układ co w Portalu beneficjenta. U góry pasek z logo, nazwą „Panel prowadzącego”, imieniem i nazwiskiem, dzwonkiem powiadomień, przyciskami „Ułatwienia dostępu” (rozmiar tekstu, wysoki kontrast), „Moje konto” (tryb pracy, wygląd panelu, ustawienia) i „Wyloguj”. Z lewej menu, na telefonie chowane pod przyciskiem. Na dole stopka z informacją, gdzie zgłosić problem i jak zmienić wygląd panelu.

## Menu

Na górze menu jest grupa na co dzień, bez nagłówka: Start, Moje zajęcia i plan, Lista obecności, Oceny i zadania, Materiały, Komunikaty do grupy, Wiadomości. Pierwsze sześć to nowe strony w stylu portalu, opisane niżej.

Pod nią są rozwijane grupy ze wszystkimi ekranami starego panelu, przeniesionymi 1:1 (ta sama treść i działanie, nowy wygląd):
- **Mój panel:** Pulpit, Moja dostępność, Moje protokoły, Moje wpisy, Nowi z naboru, Protokoły zajęć, Moje godziny, Moje noclegi, Zgłoszenia noclegów, Frekwencja grup, Wydruki, Moje zgłoszenia, Hospitacje, Umowa, Mój certyfikat, Gdzie co jest, Usługi IT, Powiadomienia, Tour powitalny. Liczba przy nazwie grupy mówi, ile spraw czeka, np. protokołów do zatwierdzenia.
- **Kurs** (dla wybranej grupy): Lekcje, Uczestnicy, Plan zajęć, Protokoły, Zadania, Materiały, Nieobecności, Oceny, Sylabus, Testy i egzaminy, Formalności.
- **Komunikacja:** Wiadomości (rozmowy z kierownictwem i kursantami), Komunikaty (ogłoszenia placówki).
- **Zasoby:** Mój dysk, Zajętość Zoom, Biblioteka materiałów, Sale i lokalizacje, PFR1 (informacja PFRON), a gdy są włączone, rezerwacja przestrzeni i konsultacje.

Kierownik widzi pod spodem swoje grupy: Grupy i zajęcia, Uczestnicy, Finanse, Kontrola i raporty, Planowanie, Kadra, Komunikacja z kursantami, System.

## Start

![Start](01-start.png)

Strona powitalna, `start.php`. Wejście do panelu bez parametrów prowadzi tutaj.
- Powitanie z dzisiejszą datą.
- Ramka „Dziś prowadzisz zajęcia”: godzina, grupa, temat, przycisk „Dołącz do zajęć” (przy zajęciach zdalnych) i „Lekcja i obecność”.
- „Na skróty”: kafelki do najczęstszych rzeczy, od zajęć i planu po protokoły, dostępność i pulpit. Kafelek z liczbą pokazuje, że coś czeka.
- Niżej najbliższe zajęcia i lista moich grup (na zrzucie poniżej krawędzi).

## Moje zajęcia i plan

![Moje zajęcia i plan](02-zajecia.png)

`zajecia.php`. Lekcje moich grup, ułożone jak „Lekcje i terminy” w portalu kursanta.
- Wybór grupy albo „Wszystkie moje grupy”.
- Przełącznik Nadchodzące / Odbyte / Odwołane / Wszystkie i wyszukiwarka (temat, grupa, data).
- Karty lekcji według miesięcy: data i godziny, stan (Dziś, Zaplanowane, Odbyte, Odwołane), temat, grupa, forma (stacjonarnie lub zdalnie), przy odbytych liczba obecnych.
- Przyciski: „Dołącz” (link do zajęć zdalnych), „Obecność” (lekcje do dziś), „Karta lekcji” (zmiana tematu, przełożenie, odwołanie w klasycznej karcie lekcji).
- „Plan w tygodniach” otwiera zakładkę Plan zajęć.

## Lista obecności

![Lista obecności](03-obecnosc.png)

`obecnosc.php`. Sprawdzenie obecności bez otwierania karty lekcji.
- Wybór grupy i lekcji (lekcje do dziś, bez odwołanych). Domyślnie dzisiejsza albo ostatnia.
- Informacja, czy obecność jest już zapisana.
- Lista kursantów z polami „obecny” i przyciskami „Zaznacz wszystkich”, „Odznacz wszystkich”. Przy osobie, która odwołała udział, pole jest wyłączone.
- „Zapisz obecność” działa jak w karcie lekcji: te same blokady (lekcja z przyszłości, zamknięty okres, zamknięta grupa) i ta sama zmiana stanu lekcji na odbytą.
- „Karta lekcji” prowadzi do odwołań i usprawiedliwień.

## Oceny i zadania

### Oceny

![Oceny](04-oceny.png)

`oceny.php`.
- „Wystaw ocenę”: kursant, za co (kategoria z wagą, waga podpowiada się sama), ocena (np. 5, 4+, np), opis, „Powiadom kursanta”.
- „Oceny grupy”: każdy kursant, jego oceny (po najechaniu widać kategorię i wagę) i średnia ważona.
- Poprawianie i usuwanie ocen oraz oceny końcowe są w zakładce Oceny klasycznego panelu (link pod tabelą). Gdy oceny w grupie są wyłączone, strona o tym mówi.

### Zadania domowe

![Zadania domowe](05-zadania.png)

`oceny.php?karta=zadania`. Zadania grupy z terminem, liczbą oddanych i ocenionych prac oraz oznaczeniem „Do sprawdzenia”. „Dodaj zadanie” i „Sprawdź prace i edytuj” otwierają zakładkę Zadania klasycznego panelu. Grupa testowa nie ma zadań.

## Materiały

![Materiały](06-materialy.png)

`materialy.php`.
- „Dodaj materiał”: tytuł, rodzaj, opis, plik albo link, opcjonalnie lekcja, „Powiadom kursantów”. Obowiązują te same limity plików co w klasycznym panelu.
- Lista materiałów grupy z wyszukiwarką: rodzaj, lekcja, data dodania, „Pobierz”, „Otwórz link”, „Edytuj” (edycja i usuwanie w zakładce Materiały). Materiał ukryty przed kursantami ma oznaczenie.

## Komunikaty do grupy

![Komunikaty do grupy](07-komunikaty.png)

`komunikaty.php`. Jedna wiadomość do całej grupy.
- „Nowy komunikat”: temat, treść, lista odbiorców do rozwinięcia i pole „Wyślij do całej grupy (N osób)”, które trzeba zaznaczyć.
- Każdy aktywny kursant z kontem w panelu dostaje komunikat w swoich Wiadomościach, z powiadomieniem. Odpowiedzi wracają jako zwykłe rozmowy w zakładce Wiadomości.
- „Wysłane komunikaty”: data, liczba odbiorców, temat i treść.
- Na zrzucie nie ma formularza, bo kursant testowy nie ma konta w panelu.

## Zakładki klasycznego panelu w nowym wyglądzie

### Lekcje

![Lekcje](08-lekcje-1do1.png)

`index.php?tab=lekcje`. Pełna lista lekcji grupy: widoki Sekcje, Tabela, Kalendarz, Oś czasu, wydruki, masowa zmiana terminów, dodawanie lekcji, wejście do karty lekcji, legenda stanów. W menu rozwija się grupa Kurs z zakładkami grupy. Okienko w rogu („Dodaj lekcje do kalendarza”) pokazuje się też w starym panelu.

### Wiadomości

![Wiadomości](09-wiadomosci-1do1.png)

`index.php?tab=wiadomosci`. Rozmowy w dwóch częściach: z kierownictwem i z kursantami, z datą ostatniej wiadomości i liczbą nowych. „Nowa wiadomość” zaczyna rozmowę.

### Plan zajęć

![Plan zajęć](10-plan-1do1.png)

`index.php?tab=plan`. Tydzień grupy w siatce dni z przewijaniem tygodni i lista terminów w miesiącu.

## Jak zrobiono zrzuty

Strony renderuje php-cgi z `cli/test_dyd_portal_cgi.php` jako `auto_prepend_file` (logowanie prowadzącego testowego, grupa testowa, transakcja z ROLLBACK), a zrzuty robi headless Chrome w oknie 1440 px. Test widoku: `zsh cli/test_dyd_portal_cgi.sh`.
