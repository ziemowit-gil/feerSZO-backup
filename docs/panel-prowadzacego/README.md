# Panel prowadzącego TI — widok „portal”

Zrzuty z 5.12.2026, zrobione lokalnie na koncie testowym „Dydaktyk (TEST)” z grupą testową (dane testowe, w bazie nic nie zostaje).
Widok włącza się w „Moje konto” → „Wygląd panelu” albo `?menu=portal` (`?menu=top` wraca do klasycznego).

| Plik | Co pokazuje |
|---|---|
| 01-start.png | Start: dzisiejsze zajęcia (Dołącz, Lekcja i obecność), kafelki „Na skróty” |
| 02-zajecia.png | Moje zajęcia i plan: lekcje wg miesięcy, filtr Nadchodzące / Odbyte / Odwołane / Wszystkie, wyszukiwarka |
| 03-obecnosc.png | Lista obecności: wybór lekcji, zaznaczanie obecnych, zapis |
| 04-oceny.png | Oceny i zadania → Oceny: wystawienie oceny, oceny grupy ze średnią ważoną |
| 05-zadania.png | Oceny i zadania → Zadania domowe: oddane i ocenione prace |
| 06-materialy.png | Materiały: dodanie pliku lub linku, lista materiałów grupy |
| 07-komunikaty.png | Komunikaty do grupy: wiadomość do wszystkich kursantów grupy, wysłane komunikaty |
| 08-lekcje-1do1.png | Zakładka Lekcje starego panelu 1:1 w nowym wyglądzie |
| 09-wiadomosci-1do1.png | Zakładka Wiadomości 1:1 |
| 10-plan-1do1.png | Zakładka Plan zajęć 1:1 |

Zrzuty robi się przez php-cgi z `cli/test_dyd_portal_cgi.php` (transakcja z ROLLBACK) i headless Chrome.
