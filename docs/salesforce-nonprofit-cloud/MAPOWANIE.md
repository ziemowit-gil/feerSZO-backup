# CRM SZO → Salesforce Nonprofit Cloud

Mapowanie danych i kolejność wczytywania. Eksport robi `php cli/sfExport.php` (tylko czyta bazę, pisze CSV do `storage/sf_export/<data>/`).

## Przed startem (po stronie Salesforce)

1. **Nowa organizacja Nonprofit Cloud.** Organizacji NPSP nie da się przełączyć na Nonprofit Cloud w miejscu, Salesforce zakłada nową. Licencje Power of Us obejmują też Nonprofit Cloud. Jeśli macie już organizację NPSP z danymi, zostaje ona do wygaszenia.
2. Włączone: **Person Accounts**, **Contacts to Multiple Accounts** (AccountContactRelation), **Data Protection and Privacy** (Individual, DataUsePurpose, ContactPointTypeConsent), uprawnienie **Set Audit Fields upon Record Creation** dla osoby wczytującej (żeby zachować `CreatedDate`), waluta PLN jako domyślna.
3. Pola **SZO_Id__c** (Text 40, External ID, Unique) na: Account, Contact (na Person Account widoczne jako `SZO_Id__pc`), Case, Task, Campaign, CampaignMember, AccountContactRelation, GiftTransaction, DataUsePurpose, Individual, ContactPointTypeConsent.
4. Pozostałe pola własne (wszystkie z prefiksem `SZO_`):

| Obiekt | Pola |
|---|---|
| Account | SZO_Status__c (picklist ze statusów CRM), SZO_Kategorie__c (multi-picklist), SZO_Tagi__c (Text 255), SZO_Uslugi__c (multi-picklist), SZO_Krytyczny__c (checkbox), SZO_Zrodlo__c, SZO_Typ__c, SZO_NIP__c, SZO_KRS__c, SZO_REGON__c, SZO_Forma_prawna__c |
| Contact (`__pc` na osobie) | SZO_Organizacja_tekst__c, SZO_Glowna__c, SZO_Adresat__c, opcjonalnie SZO_PESEL__c (szyfrowane Shield, tylko po decyzji RODO) |
| AccountContactRelation | SZO_Stanowisko__c, SZO_Glowna__c, SZO_Adresat__c |
| Case | SZO_Status__c (etykieta statusu z SZO) |
| Task | SZO_Kontakt__c, SZO_Sprawa__c (do kontroli i ponownego dopasowania) |
| GiftTransaction | SZO_Rodzaj__c, SZO_Cel__c, SZO_Anonimowa__c, SZO_Ref_bankowa__c, SZO_Opis__c (Long Text) |
| Pola własne CRM | lista w `00_pola_wlasne.csv`, każde pole jako `SZO_P<id>__c` |

5. Plik `users_map.csv` (`szo_email,sf_user_id`) z użytkownikami Salesforce, żeby zachować opiekunów rekordów (`--users=`).

## Mapowanie

| SZO | Nonprofit Cloud | Uwagi |
|---|---|---|
| `crm_contacts` typu organizacja, kontrahent, partner | Account (organizacja) | typ SZO w SZO_Typ__c |
| `crm_contacts` typu osoba | Account (Person Account) | `kontakt_techniczny` i nieaktywne pomijane, chyba że `--all` |
| `crm_contact_persons` | Contact pod kontem organizacji | osoba podpięta do kartoteki osoby → AccountContactRelation |
| `crm_relations` osoba↔organizacja | AccountContactRelation | duplikaty par łączone |
| `crm_relations` osoba↔osoba, org↔org | `04b_relacje_do_przegladu.csv` | Party Relationship wymaga ról zdefiniowanych w organizacji, do ręcznego wczytania |
| `crm_tags`, `crm_contact_categories`, `crm_contact_services`, `crm_statuses` | pola na Account | |
| `crm_contact_field_values` | pola `SZO_P<id>__c` | |
| `crm_campaigns` + `crm_campaign_recipients` | Campaign (Email) + CampaignMember | otwarcie lub kliknięcie = Responded; organizacje pomijane |
| `crm_groups` + `crm_group_members` | Campaign „Grupa: …” + CampaignMember | listy statyczne |
| `crm_cases` | Case | open→New, in_progress→Working, closed i cancelled→Closed |
| `crm_case_notes` | CaseComment (niepubliczny) | |
| `crm_case_files` | ContentVersion | etap 2 (potrzebne Id spraw) |
| `crm_activities`, `crm_tasks`, `crm_notes`, `crm_communications` | Task | treść maili jako tekst, maks. 32 000 znaków |
| `donations` | GiftTransaction | przelew→ACH, gotówka→Cash, online/karta→Credit Card; darowizny bez kartoteki pomijane |
| `crm_consent_purposes` | DataUsePurpose | |
| `crm_consents` | Individual + ContactPointTypeConsent (stan) | pełna historia w `13b_…` jako archiwum, do załączenia jako plik |

**Zostaje w SZO (na razie):** beneficjenci (`crm_beneficiary_links`, PESEL), skrzynka CRM i reguły poczty, automatyzacje, oferty, retencja, uprawnienia per pole, szablony Mosaico, powiązania z umowami, EZD i Zadaniami. W Nonprofit Cloud ich odpowiedniki to Program, Program Enrollment, Benefit (beneficjenci), Email-to-Case z Outlook Integration (poczta) i Flow (automatyzacje), każdy do zbudowania osobno.

## Kolejność wczytywania (Data Loader, operacja Upsert po SZO_Id__c)

Etap 1:

| Plik | Obiekt | Operacja |
|---|---|---|
| 01_konta_organizacje | Account | Upsert |
| 02_konta_osoby | Account | Upsert |
| 03_osoby_kontaktowe | Contact | Upsert |
| 04_powiazania_osoba_organizacja | AccountContactRelation | Upsert |
| 05_kampanie | Campaign | Upsert |
| 06_czlonkowie_kampanii | CampaignMember | Upsert |
| 07_sprawy | Case | Upsert |
| 08_komentarze_spraw | CaseComment | Insert |
| 10_darowizny | GiftTransaction | Upsert |
| 11_cele_przetwarzania | DataUsePurpose | Upsert |
| 12_individual | Individual | Upsert |
| 12b_podpiecie_individual | Account | Upsert (PersonIndividualId) |

Kolumny `Obiekt:SZO_Id__c` to wyszukiwanie rodzica po zewnętrznym Id; w mapowaniu Data Loadera wskazuje się je jako pole relacji (np. `Account` → `SZO_Id__c`).

Etap 2: z Salesforce eksportujesz `Id, SZO_Id__c` dla Contact, Account, Case i Individual, potem:

```bash
php cli/sfExport.php --out=storage/sf_export/etap2 --users=users_map.csv --sf-ids=Contact:contact.csv --sf-ids=Account:account.csv --sf-ids=Case:case.csv --sf-ids=Individual:individual.csv
```

i wczytujesz z nowego katalogu: `09_zadania` (Task, Upsert), `13_zgody_stan` (ContactPointTypeConsent, Upsert), `14_pliki_spraw` (ContentVersion, Insert, Data Loader czyta plik ze ścieżki w VersionData).

## Próba i weryfikacja

1. Pierwsze wczytanie do sandboxa z `--limit=50`.
2. Porównaj liczby z `RAPORT.txt` z liczbą rekordów w Salesforce i przejrzyj kilka kartotek w całości (konto, osoby, sprawy, zadania, darowizny, zgody).
3. Pełny eksport, wczytanie do produkcji, CRM w SZO w tryb tylko do odczytu.

## Do decyzji

- PESEL i beneficjenci: DPA z Salesforce, rezydencja danych (Hyperforce UE), Shield Platform Encryption. Do tego czasu eksport bez `--with-pesel`.
- Kto administruje organizacją Salesforce (wewnętrznie czy partner).
- Wartości list wyboru (PaymentMethod, statusy Case, typy Campaign) sprawdzić w nowej organizacji przed wczytaniem.
