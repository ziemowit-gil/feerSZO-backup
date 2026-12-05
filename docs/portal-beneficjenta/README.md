# Portal beneficjenta: co jest w której sekcji

Zrzuty z 5.12.2026 zrobiono lokalnie na koncie testowym „Ola Kursantka (TEST)”. Jest ona kursantką w instytucji szkoleniowej (grupa SzK.00001.TPI.2026) i uczestniczką działania „TEST — działanie w ramach IS”. Wszystkie dane na zrzutach są testowe. Portal jest pod adresem `/uczestnik/`. Sekcje włącza się i wyłącza w CRM: Ustawienia → Portal beneficjenta.

Na każdej stronie jest ten sam układ. U góry pasek z logo, imieniem i nazwiskiem, przyciskami „Ułatwienia dostępu” i „Wyloguj”. Z lewej menu w grupach, na telefonie chowane pod przyciskiem. Na dole stopka z informacją o pomocy i o automatycznym wylogowaniu po 2 godzinach bez aktywności.

## Start

![Start](01-start.png)

Strona powitalna, `index.php`.
- Krótko o tym, po co jest portal. Kursantowi wyjaśnia, że portal zastępuje Panel Kursanta.
- Niebieski kafelek z najbliższymi zajęciami: data, godzina, grupa.
- Najbliższe zajęcia i link do wszystkich lekcji i zmian terminów.
- Ostatnie komunikaty z działań, z oznaczeniem „Nowy”.
- Otwarte sprawy i link „Napisz do nas”.
- Działania, w których osoba bierze udział.
- Z prawej: „Mój kurs” (grupa, frekwencja, przycisk do kursu) i „Na skróty” (zgody, dane, działania, certyfikaty i zaświadczenia, zapisy).

## Mój kurs

Pojawia się tylko wtedy, gdy osoba ma konto w instytucji szkoleniowej. Zastępuje dawny Panel Kursanta. Strony to `kursant.php?w=…`.

### Mój kurs (strona główna kursu)

![Mój kurs](02-moj-kurs.png)

Najbliższe zajęcia z miejscem i stanem. Można tu odwołać zajęcia (podając powód, prośba trafia do prowadzącego) albo zaproponować inny termin.

### Lekcje i terminy

![Lekcje i terminy](03-lekcje.png)

Lekcje nadchodzące, minione albo wszystkie, z wyszukiwarką. Widok kart albo tabeli, przycisk „Dodaj do kalendarza”. Pasek obecności pokazuje, ile zajęć zaliczono (warto mieć co najmniej 80%). Przy każdej lekcji widać formę (stacjonarnie albo zdalnie) i stan. Są też przyciski: link do zajęć zdalnych, szczegóły, odwołaj, przesuń.

### Zadania domowe

![Zadania domowe](04-zadania.png)

Zadania do zrobienia, oddane i ocenione albo wszystkie. Zadanie oddaje się odpowiedzią tekstową, plikiem do 25 MB albo jednym i drugim. Prowadzący dostaje wtedy powiadomienie.

### Materiały

![Materiały](05-materialy.png)

Pliki i linki dodane przez prowadzących.

### Oceny

![Oceny](06-oceny.png)

Oceny wystawione przez prowadzących.

### Frekwencja

![Frekwencja](07-frekwencja.png)

Obecności na odbytych lekcjach.

### Moje usługi

![Moje usługi](08-uslugi.png)

Domeny, hosting, serwery i licencje uruchomione dla tej osoby przez Fundację.

### Rozliczenia i płatności

![Rozliczenia i płatności](09-rozliczenia.png)

Saldo, kwota wpłacona i suma należności. Przyciski „Zapłać online” i „Historia pobrań za lekcje (PDF)”. Dane do przelewu z tytułem i kodem rozliczeń. Rozliczenia miesięczne.

### Testy i egzaminy

Otwiera zakładkę starego panelu kursanta w ramce portalu (`panel.php?tab=egzaminy`). Tylko przy pełnym panelu kursanta, patrz uwaga 1.

## Konto kursanta

### Upoważnione osoby

![Upoważnione osoby](11-upowaznieni.png)

Lista osób, które mogą zaglądać do konta kursanta: lekcje, frekwencja, rozliczenia. Formularz „Poproś o upoważnienie nowej osoby”: imię i nazwisko, e-mail, uwagi. Fundacja przygotowuje oświadczenie do podpisu i odpowiada w „Sprawach i wiadomościach”.

### Ustawienia konta kursanta, Regulaminy, Zgłoś problem

To zakładki starego panelu kursanta w ramce portalu (`panel.php?tab=ustawienia|regulaminy|problem`). Służą do zmiany hasła i zabezpieczeń logowania, akceptacji regulaminów i zgłoszenia problemu. Przy panelu uproszczonym zostają tylko Regulaminy, patrz uwaga 1.

## Ty

### Zgody na kontakt

![Zgody na kontakt](15-zgody.png)

Każda zgoda osobno: newsletter, prośby o wsparcie, zaproszenia na wydarzenia i szkolenia, informacje o ofercie odpłatnej, SMS i telefon. Przy każdej jest jej obecny stan. Wiadomości o zajęciach i sprawach przychodzą niezależnie od zgód.

### Moje dane

![Moje dane](16-moje-dane.png)

- Dane, które zmienia zespół (imię i nazwisko, e-mail do logowania). Można wysłać prośbę o poprawkę.
- Dane, które osoba zmienia sama: telefon i adres.
- „Usuń moje dane”: prośba o usunięcie z bazy kontaktów, potwierdzana linkiem w e-mailu. Strona wymienia, co zostanie usunięte, a co musi zostać z mocy prawa.

### Dostęp do moich danych

![Dostęp do moich danych](17-dostep.png)

Dziennik wejść pracowników w kartotekę: kto, kiedy i w jakim celu. Pokazuje tylko wejścia związane z obsługą tej osoby.

## Twój udział

### Działania

![Działania](18-dzialania.png)

Działania i zajęcia, teraz i wcześniej, z datami, formą i opisem.

### Sprawy i wiadomości

![Sprawy i wiadomości](19-sprawy.png)

Karty: Sprawy (rozmowy z Fundacją), Komunikaty z działań, Z panelu kursanta, E-maile, SMS-y. Nowe rzeczy są oznaczone. Tu też trafiają prośby o zaświadczenie i o upoważnienie.

### Dokumenty

![Dokumenty](20-dokumenty.png)

Karty: Do podpisu, Dokumenty, Instytucja szkoleniowa (teczka kursanta: umowy, orzeczenia, potwierdzenia). Przycisk „Wyślij dokument”: plik PDF, JPG, PNG, DOCX albo ODT do 15 MB, z rodzajem, datą ważności i uwagami. Organizator sprawdza plik i go zatwierdza.

### Certyfikaty i zaświadczenia

![Certyfikaty i zaświadczenia](21-certyfikaty.png)

Nowa sekcja z 5.12.2026 (`certyfikaty.php`).
- **Zaświadczenia od Fundacji** (wydane): nazwa, cel, numer, data wydania. Można je podejrzeć, pobrać, wydrukować i zobaczyć szczegóły z kodem weryfikacji.
- **Twoje wnioski o zaświadczenie**: wnioski w przygotowaniu i odrzucone, przy odrzuconych powód.
- Pliki z teczki kursanta z rodzaju zaświadczenie i certyfikat.
- Certyfikaty cyfrowe z kursów: ważny, wygasł albo odwołany.
- Przycisk „Poproś o zaświadczenie” prowadzi do formularza w Sprawach i wiadomościach.

Gdy sekcja jest wyłączona w ustawieniach, zaświadczenia zostają w karcie „Zaświadczenia” w Dokumentach.

## Więcej

### Zapisy

![Zapisy](22-zapisy.png)

Otwarte zapisy i formularze na wydarzenia i zajęcia.

### Pozostałe sekcje, których nie ma na zrzutach

- **Sekrety**: bezpieczne przekazanie hasła albo dokumentu. Widoczne, gdy jest skonfigurowany serwis sekretów.
- **Darowizny**: historia wpłat. Widoczne, gdy osoba ma darowizny.
- **Poczta kursanta i Claude**: tylko przy koncie @stud.

## Uwagi

1. **Tryb uproszczony panelu kursanta.** Konto ma tryb uproszczony, gdy ustawiono go na koncie albo gdy wszystkie grupy kursanta są uproszczone (SzK). Taki panel otwiera tylko Lekcje i Regulaminy. Od 5.12.2026 portal pokazuje mu w menu tylko Regulaminy, bez Testów i egzaminów, Ustawień konta kursanta i Zgłoś problem. Wejście w taką zakładkę z adresu prowadzi do „Mój kurs”. Konto testowe ma tryb uproszczony, dlatego tych zakładek nie ma na zrzutach.
2. Przy pierwszym wejściu do zakładek panelu kursanta portal prosi o potwierdzenie logowania do konta kursanta, jeśli konto nie ma ustawionych zabezpieczeń logowania albo e-mail w kartotece nie zgadza się z e-mailem w portalu.
