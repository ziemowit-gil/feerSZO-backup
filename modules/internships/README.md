# Praktyki i Staże (`modules/internships`)

Moduł SZO do rekrutacji i obsługi praktykantów i stażystów. Panel WWW `praktyki.feer.org.pl` to cienki klient bez bazy, łączy się tylko z REST API opisanym niżej.

## Gdzie co jest

| Element | Plik |
|---|---|
| Migracja SQLite | `sql/001_internships.sql` (uruchamia `internshipsMigrate()`) |
| Logika domenowa | `lib/InternshipService.php` |
| Uwierzytelnianie API, JWKS Logto, podpisane linki, CORS | `lib/InternshipAuth.php` |
| Dokumenty (Generator, DocRegistry, SHA-256, EZD) | `lib/InternshipDocs.php` + wzory `modules/doc_generator/templates/praktyka*.php` |
| Automaty Mietek / Gosposia | `lib/InternshipAutomation.php`, agent `cron/agents/internships.php` (rejestr: `cron_dispatcher/logic/registry.php`) |
| Panel SZO (Metro UI) | `router.php`, `logic/InternshipsController.php`, `view/*` |
| REST API | `api.php`, wejście `api/v1/internships.php`, czyste adresy w `.htaccess` |

Powiązania z istniejącymi modułami:

- CRM: osoba i uczelnia/szkoła/PUP to `crm_contacts` (w CRM nie ma osobnej tabeli organizacji), relacja `powiazany`, notatki i `crm_activities`.
- Projekt to `actions` (Działania), bo w SZO nie ma tabeli `projects`.
- Zadania: `task_links.entity_type = 'internship'`.
- RODO: wpis w `rodoDataMap()`, zapis retencji w `AuditLogger`, anonimizacja kartoteki przez `crm_privacy_execute`.

## REST API v1

Baza: `https://szo.feer.org.pl/api/v1/internships`. Odpowiedź ma postać `{"data": …}` albo `{"error": {"code", "message", "fields"?}}`.

| Metoda i ścieżka | Dostęp | Opis |
|---|---|---|
| `POST /apply` | publiczne: CORS, limit 5 zgłoszeń na godzinę z jednego IP, pułapka na boty w polu `website`; klucz API z `internships:apply` zdejmuje limit | Zgłoszenie. Pola: `first_name`, `last_name`, `email`, `phone`, `type`, `organization_name`, `field_of_study`, `start_date`, `end_date`, `required_hours`, `accessibility_needs`, `motivation`, `availability`, `consent_rodo` |
| `GET /me` | Bearer | Praktyka: daty, opiekun, status, godziny (`required`, `approved`, `pending`, `percent`) |
| `GET /me/tasks` | Bearer | Zadania z modułu Zadania |
| `GET /me/logs` | Bearer | Dziennik praktyk |
| `POST /me/logs` | Bearer | Pola `log_date`, `hours` (0,25–12, najwyżej 12 na dzień), `work_mode`, `description`, opcjonalnie `task_id`. Działa tylko przy statusie `w_trakcie` |
| `GET /me/documents` | Bearer | Udostępnione dokumenty z `download_url` (podpis HMAC, ważny 10 minut) |
| `GET /documents/{id}/download?i=&exp=&sig=` | podpisany link | Pobranie DOCX. Przed wydaniem pliku sprawdzana jest suma SHA-256 |

Kody błędów: 401 (brak lub zły token), 403 (brak roli albo wyłączony dostęp), 409 (zły stan praktyki), 422 (błędy przy polach, `fields`), 429 (limit), 503 (Logto niedostępne).

## Uwierzytelnianie

1. **Logto (zalecane).** W Logto utwórz zasób API o wskaźniku z ustawienia `praktyki_api_resource` (domyślnie `https://szo.feer.org.pl/api/praktyki`) z uprawnieniem `praktyki:self`. Utwórz rolę „praktykant”, która ma to uprawnienie. Panel WWW (SPA, PKCE) prosi o token dla tego zasobu. SZO sprawdza podpis kluczami JWKS (ES256/384/512 i RS256) oraz pola `iss`, `aud`, `exp` i `scope`. Przy pierwszym logowaniu konto łączy się z praktyką po adresie e-mail.
2. **Osobisty token `ipk_…`.** Opiekun wydaje go w karcie praktyki, w zakładce „Dostęp WWW”. W bazie zapisywany jest tylko skrót SHA-256 tokenu.

Ustawienia (tabela `settings`):

- `praktyki_cors_origins` (domyślnie `https://praktyki.feer.org.pl`)
- `praktyki_logto_role_id`: identyfikator roli, którą Mietek odbiera po zakończeniu praktyki
- `praktyki_access_grace_days` (domyślnie 7)
- `praktyki_retention_mode`: `preview` (domyślnie) albo `live`

## Automaty (agent `internships`, codziennie 9–12)

- Mietek wysyła alerty 14 i 3 dni przed `end_date` do praktykanta i opiekuna. Ostrzega też o badaniach i NNW 14 dni przed wygaśnięciem. Po `end_date` z karencją wyłącza panel WWW: unieważnia tokeny i odbiera rolę w Logto.
- Gosposia obsługuje kandydatów odrzuconych i anulowanych po `retention_until`. Czyści ich pola, usuwa pliki i anonimizuje kartotekę CRM utworzoną przez formularz, z poszanowaniem blokad prawnych. Każdą operację zapisuje w rejestrze RODO. Dopóki tryb to `preview`, tylko liczy rekordy do anonimizacji.

Ręczne uruchomienie: `php cron/agents/internships.php`.

## Zgłoszenie → podanie → skan → oryginał (2026-12)

- **Numer** `PRAKT/0001` (z id rekordu, `internshipNumber()`) nadawany przy zgłoszeniu: odpowiedź API, maile, podanie, karta i wyszukiwarka w SZO.
- Przy zgłoszeniu system:
  - zakłada **koszulkę EZD** w segregatorze rocznym JRWA 143 (`InternshipEzd`, `settings.praktyki_ezd_jrwa`), z `ref_type = internship`;
  - generuje **podanie do Zarządu FEER** (wzór `praktyka-podanie`), udostępnia je w panelu i wydaje kod `ipk_` na 30 dni;
  - wysyła jeden mail z numerem, kodem i krokami. `settings.praktyki_auto_podanie = 0` wyłącza automatyczne podanie.
- Panel WWW działa od statusu `nowe` (`INTERNSHIP_PORTAL`). Przed startem praktyki dziennik zwraca 409.
- Kandydat wgrywa skan (`POST /me/documents/{id}/scan`, PDF/JPG/PNG do 20 MB). Status zmienia się na „podpisany”, a oryginał ma dotrzeć w **7 dni** na adres `INTERNSHIP_POSTAL_ADDRESS`. Skan trafia do koszulki EZD, koordynatorzy dostają powiadomienie, kandydat mail.
- W karcie praktyki:
  - **Oryginał otrzymany** zapisuje `original_received_at`;
  - po terminie cron wysyła jednorazowo alert do koordynatorów i przypomnienie do kandydata.
- E-maile o etapach (`InternshipMail`): przy każdej zmianie statusu, z opcją dołączenia notatki. `settings.praktyki_mail_stages = 0` je wyłącza.
- Uczelnie, szkoły i urzędy pracy pochodzą ze słownika `szkoly_uczelnie` (`InternshipOrgs`, `GET /organizations?type=`).
