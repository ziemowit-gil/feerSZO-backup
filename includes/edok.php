<?php
/**
 * EODoK — Elektroniczny Obieg Dokumentów Księgowych.
 *
 * Osobny moduł (NIE część EOD Dokumentów Księgowych / KDOK w includes/ksiegowosc.php).
 * Skrót kodowy w kodzie/tabelach pozostaje „edok" (jak „kdok" dla KDOK) — nazwa
 * widoczna dla użytkowników to EODoK.
 * Realizuje pełny, 5-etapowy proces akceptacji dokumentu księgowego wymagany
 * ustawą o rachunkowości (art. 21): kontrola merytoryczna → formalno-prawna →
 * rachunkowa → dekretacja i alokacja kosztów → zatwierdzenie końcowe.
 *
 * Etapy są SEKWENCYJNE: edok_step_blocked_reason() blokuje decyzję na etapie N,
 * dopóki etap N-1 nie ma statusu 'ok'. edok_step_validation_errors() blokuje
 * samo "Tak/OK" (nie blokuje "Z uwagami"/"Odrzuć"), gdy brakuje wymaganych
 * danych na danym etapie.
 *
 * Audyt zastępuje fizyczne pieczątki: każda decyzja i zmiana statusu zapisuje
 * się w edok_events (insert-only) z identyfikatorem osoby, snapshotem jej roli
 * i stemplem czasowym serwera.
 *
 * Role (tabela edok_user_roles):
 *   upload     – może dodawać dokumenty
 *   meryt      – kontrola merytoryczna (etap 1)
 *   formal     – kontrola formalno-prawna (etap 2)
 *   rachunkowa – kontrola rachunkowa (etap 3)
 *   dekretacja – dekretacja i alokacja kosztów (etap 4)
 *   zatwierdza – zatwierdzenie końcowe do zapłaty i księgowania (etap 5)
 *   ksiegowy   – Główny Księgowy: cofanie decyzji (odblokowanie obiegu)
 * Admin ma wszystkie uprawnienia automatycznie.
 */

// ── Stałe ─────────────────────────────────────────────────────────────────────

const EDOK_TYPES = [
    // Wydatki / dokumenty kosztowe
    'faktura_vat'        => 'Faktura VAT',
    'faktura_korygujaca' => 'Faktura korygująca',
    // Proforma nie jest dokumentem księgowym — przechodzi obieg jako podstawa zapłaty
    // (przedpłaty), a faktura końcowa wskazuje ją w proforma_id i jest wtedy traktowana
    // jako zapłacona przed akceptacją (patrz edok_proforma_*).
    'proforma'           => 'Faktura proforma',
    'rachunek'           => 'Rachunek',
    // Rachunek do umowy zlecenie importowany z rejestru rachunków umów (zlecenie_rachunki) — od 1.10.2026.
    'rachunek_zlecenie'  => 'Rachunek do umowy zlecenie',
    'nota_ksiegowa'      => 'Nota księgowa',
    'lista_plac'         => 'Lista płac',
    'skladki_zus'        => 'ZUS — składki',
    'podatek_us'         => 'Urząd Skarbowy — podatek',
    'oplata_bankowa'     => 'Opłata bankowa',
    // Przelew między rachunkami organizacji — akceptacja uproszczona (EDOK_TYPY_UPROSZCZONE), polecenie 2026-11-30.
    'przelew_wlasny'     => 'Przelew własny (przeniesienie między rachunkami)',
    'inny'               => 'Inny dokument księgowy',
    // Przychody (Uchwała 5/2026 §1 pkt 2 — obowiązkowo od 1.10.2026, patrz EDOK_TYPES_PRZYCHOD)
    'wyciag_bankowy'      => 'Wyciąg bankowy',
    'potwierdzenie_wplaty' => 'Potwierdzenie wpłaty',
    'faktura_sprzedazy'   => 'Faktura sprzedaży',
    'korekta_sprzedazy'   => 'Faktura korygująca sprzedaży',
    'darowizna'           => 'Darowizna',
    'dotacja_grant'       => 'Dotacja / grant',
    'inny_przychod'       => 'Inny dokument przychodowy',
    'wplata_wlasna'       => 'Wpłata własna',
];

/** Typy dokumentów klasyfikowane jako przychodowe (edok_documents.kierunek = 'przychod'). */
const EDOK_TYPES_PRZYCHOD = ['wyciag_bankowy', 'potwierdzenie_wplaty', 'faktura_sprzedazy', 'korekta_sprzedazy', 'darowizna', 'dotacja_grant', 'inny_przychod', 'wplata_wlasna'];

/** Przychody z rozbiciem VAT (nasza sprzedaż) — tylko one potrzebują netto/stawki/VAT i daty sprzedaży. */
const EDOK_TYPES_PRZYCHOD_VAT = ['faktura_sprzedazy', 'korekta_sprzedazy'];

/**
 * „Prosty wpływ” — przychód bez faktury sprzedaży (wyciąg, wpłata, darowizna, grant…):
 * liczy się tylko kwota, waluta i data wpływu; netto/VAT/data sprzedaży nie mają sensu.
 */
function edok_przychod_prosty(array $doc): bool {
    return ($doc['kierunek'] ?? 'wydatek') === 'przychod' && !in_array((string)($doc['typ_dokumentu'] ?? ''), EDOK_TYPES_PRZYCHOD_VAT, true);
}

/**
 * Normalizuje kwoty prostego wpływu: gdy podano tylko kwotę (brutto), netto = kwota,
 * VAT = 0 — dzięki temu kontrola rachunkowa (netto + VAT = brutto) przechodzi bez
 * sztucznego wpisywania zer. Zwraca [netto, vat, brutto].
 */
function edok_przychod_prosty_kwoty(array $doc, string $netto, string $vat, string $brutto): array {
    if (!edok_przychod_prosty($doc)) return [$netto, $vat, $brutto];
    if (trim($netto) === '' && trim($brutto) !== '') $netto = $brutto;
    if (trim($vat) === '') $vat = '0,00';
    return [$netto, $vat, $brutto];
}

/** Faktura korygująca (kosztowa lub sprzedaży) — kwoty mogą być ujemne. */
function edok_typ_korekta(string $typ): bool { return in_array($typ, ['faktura_korygujaca', 'korekta_sprzedazy'], true); }

/** Korekta danych (merytoryczna, bez kwot): faktura korygująca z kwotą brutto 0 albo pustą, np. zmiana numeru umowy czy nazwy. */
function edok_korekta_danych(array $d): bool {
    return edok_jest_korekta($d) && abs((float)str_replace([' ', ','], ['', '.'], (string)($d['kwota_brutto'] ?? ''))) < 0.005;
}

/** Czy dokument jest korektą: typ korygujący albo przychód z numerem FKO/FK… (faktura korygująca sprzedaży), decyzja 2026-11-30. */
function edok_jest_korekta(array $d): bool {
    if (edok_typ_korekta((string)($d['typ_dokumentu'] ?? ''))) return true;
    return ($d['kierunek'] ?? 'wydatek') === 'przychod' && preg_match('/^\s*FK/i', (string)($d['nr_faktury'] ?? ''));
}

// Daty graniczne wprowadzenia EODoK dla dokumentów historycznych — faktury
// i rachunki wystawione przed tymi datami idą dotychczasowym obiegiem (KDOK),
// nie przez EODoK (patrz edok_typ_data_graniczna(), sprawdzane w edok/add.php).
const EDOK_CUTOFF_FAKTURA  = '2026-09-01'; // faktury VAT / korygujące
const EDOK_CUTOFF_RACHUNEK = '2026-10-01'; // rachunki
const EDOK_CUTOFF_RACHUNEK_ZLECENIE = '2026-10-01'; // rachunki do umów zlecenie (typ rachunek_zlecenie; import z systemu od 10/2026)

/** Typy „rachunku” (zwykły i do umowy zlecenie) — wspólna logika wynagrodzeń/przelewów. */
const EDOK_TYPES_RACHUNEK = ['rachunek', 'rachunek_zlecenie'];
function edok_typ_rachunek(string $typ): bool { return in_array($typ, EDOK_TYPES_RACHUNEK, true); }

/** Data graniczna dla typu dokumentu (faktury/rachunki) — null, jeśli typ nie ma granicy. */
function edok_typ_data_graniczna(string $typ_dokumentu): ?string {
    if (in_array($typ_dokumentu, ['faktura_vat', 'faktura_korygujaca'], true)) return EDOK_CUTOFF_FAKTURA;
    if ($typ_dokumentu === 'rachunek') return EDOK_CUTOFF_RACHUNEK;
    if ($typ_dokumentu === 'rachunek_zlecenie') return EDOK_CUTOFF_RACHUNEK_ZLECENIE;
    return null;
}

const EDOK_STATUSES = [
    'draft'         => ['label' => 'Projekt (wersja robocza)',              'class' => 'secondary'],
    'w_obiegu'      => ['label' => 'W obiegu',                              'class' => 'warning'],
    'zaakceptowany' => ['label' => 'Zaakceptowany do zapłaty i księgowania','class' => 'success'],
    'odrzucony'     => ['label' => 'Odrzucony',                             'class' => 'danger'],
    'wycofany'      => ['label' => 'Wycofany',                              'class' => 'dark'],
];

const EDOK_STEPS = [
    'meryt'      => 'Zaakceptowano pod względem merytorycznym',
    'formal'     => 'Zaakceptowano pod względem formalnym',
    'rachunkowa' => 'Zaakceptowano pod względem rachunkowym',
    'dekretacja' => 'Dekretacja i alokacja kosztów lub przychodu',
    'zatwierdza' => 'Zatwierdzam do zapłaty / wypłaty',
];

const EDOK_ROLES = [
    'upload'     => 'Może dodawać dokumenty',
    'meryt'      => 'Kontrola merytoryczna (etap 1)',
    'formal'     => 'Kontrola formalno-prawna (etap 2)',
    'rachunkowa' => 'Kontrola rachunkowa (etap 3)',
    'dekretacja' => 'Dekretacja i alokacja kosztów lub przychodu (etap 4)',
    'zatwierdza' => 'Zatwierdzenie końcowe do wypłaty i księgowania (etap 5)',
    'ksiegowy'   => 'Główny Księgowy – cofanie decyzji (odblokowanie obiegu)',
];

// Klasyfikacja kosztu na etapie dekretacji — zgodna z podziałem działalności
// organizacji: projekty/działania oraz statutowa odpłatna/nieodpłatna.
const EDOK_RODZAJ_DZIALALNOSCI = [
    'projekt'     => 'Projekt / działanie',
    'odplatna'    => 'Działalność statutowa odpłatna',
    'nieodplatna' => 'Działalność statutowa nieodpłatna',
    'pozostala'   => 'Pozostała działalność',   // jak kategoria systemowa w UEPIK NGO: np. odsetki bankowe, różnice kursowe (2026-11-30)
];

// ── Schemat (samonaprawa, jak w innych modułach: CREATE TABLE + ALTER ADD COLUMN) ─

function edok_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS edok_documents (
        id     INTEGER PRIMARY KEY AUTOINCREMENT,
        number TEXT    NOT NULL DEFAULT '',
        title  TEXT    NOT NULL DEFAULT ''
    )");
    _edok_add_columns($db, 'edok_documents', [
        'typ_dokumentu'       => "TEXT NOT NULL DEFAULT ''",
        'description'         => "TEXT NOT NULL DEFAULT ''",
        'kontrahent_nazwa'    => "TEXT NOT NULL DEFAULT ''",
        'kontrahent_nip'      => "TEXT NOT NULL DEFAULT ''",
        'nr_faktury'          => "TEXT NOT NULL DEFAULT ''",
        'data_wystawienia'    => "TEXT",
        'data_sprzedazy'      => "TEXT",
        'data_wplywu'         => "TEXT",
        'kwota_netto'         => "TEXT NOT NULL DEFAULT ''",
        'kwota_vat'           => "TEXT NOT NULL DEFAULT ''",
        'kwota_brutto'        => "TEXT NOT NULL DEFAULT ''",
        'waluta'              => "TEXT NOT NULL DEFAULT 'PLN'",
        'rodzaj_dzialalnosci' => "TEXT NOT NULL DEFAULT ''",
        'projekt'             => "TEXT NOT NULL DEFAULT ''",
        'mpk'                 => "TEXT NOT NULL DEFAULT ''",
        'contract_type'       => "TEXT",
        'contract_id'         => "INTEGER",
        'file_path'           => "TEXT NOT NULL DEFAULT ''",
        'file_size'           => "INTEGER",
        'status'              => "TEXT NOT NULL DEFAULT 'draft'",
        'created_by'          => "INTEGER",
        'creator_name'        => "TEXT NOT NULL DEFAULT ''",
        'created_at'          => "TEXT",
        'updated_at'          => "TEXT",
        // Preliminarz Płatności (przeniesiony z KDOK — patrz edok_preliminarz_query())
        'termin_platnosci'       => "TEXT",
        'rachunek_bankowy'       => "TEXT NOT NULL DEFAULT ''",
        'status_platnosci'       => "TEXT NOT NULL DEFAULT 'nowy'",
        'wymaga_mpp'             => "INTEGER NOT NULL DEFAULT 0",
        'wyklucz_z_preliminarza' => "INTEGER NOT NULL DEFAULT 0",
        'tytul_przelewu'         => "TEXT NOT NULL DEFAULT ''",
        // Stawka VAT — kod z CRM_OFFER_VAT_RATES (includes/crm_offers.php): 23/8/5/0/zw/np
        'stawka_vat'             => "TEXT NOT NULL DEFAULT ''",
        // Numer referencyjny KSeF, gdy dokument pochodzi z synchronizacji
        'ksef_reference'         => "TEXT NOT NULL DEFAULT ''",
        // Dokumenty przychodowe (Uchwała 5/2026 §1 pkt 2) — kierunek odróżnia je od
        // wydatków (inny etap 5, inna walidacja formalna, pomijane w tytule przelewu
        // i Preliminarzu Płatności — patrz edok_step_label()/edok_preliminarz_query()).
        'kierunek'               => "TEXT NOT NULL DEFAULT 'wydatek'",
        'zrodlo_przychodu'       => "TEXT NOT NULL DEFAULT ''",
        // Faktura zapłacona PRZED akceptacją (karta, gotówka, pilny przelew…) — obieg
        // przebiega normalnie, ale po akceptacji status płatności od razu = 'oplacony'
        // i dokument nie trafia do eksportu przelewów. Patrz edok_decide_step().
        'zaplacono_przed'        => "INTEGER NOT NULL DEFAULT 0",
        // Numer transakcji z bramki płatności (DotPay/PayU/Przelewy24…) — do wiązania z wyciągiem i kontroli zapłaty
        'nr_transakcji_bramki'   => "TEXT NOT NULL DEFAULT ''",
        'data_zaplaty'           => "TEXT",
        'forma_zaplaty'          => "TEXT NOT NULL DEFAULT ''",
        // Kto zapłacił: 'organizacja' (rachunek/karta służbowa → od razu „Opłacony”)
        // albo 'osoba' (z prywatnych środków → po akceptacji zwrot przelewem na
        // zwrot_rachunek, eksportowany zamiast przelewu do kontrahenta).
        'zaplacil'               => "TEXT NOT NULL DEFAULT 'organizacja'",
        'zwrot_osoba'            => "TEXT NOT NULL DEFAULT ''",
        'zwrot_rachunek'         => "TEXT NOT NULL DEFAULT ''",
        // Faktura końcowa rozliczająca zapłaconą proformę (edok_documents.id proformy).
        'proforma_id'            => "INTEGER",
        // Dowód zapłaty (potwierdzenie z terminala, KP, wyciąg) — wymagany przy zwrocie
        // kosztów, opcjonalny przy zapłacie przez organizację. Doklejany do dokumentu końcowego.
        'dowod_zaplaty_path'     => "TEXT NOT NULL DEFAULT ''",
        // Wynagrodzenia (rachunki do umów, listy płac): okres rozliczeniowy RRRR-MM,
        // kwota do wypłaty po potrąceniach (przelew idzie na nią zamiast na brutto),
        // numer umowy do tytułu przelewu i powiązanie z rejestrem rachunków umowy zlecenie.
        'okres'                  => "TEXT NOT NULL DEFAULT ''",
        'kwota_do_wyplaty'       => "TEXT NOT NULL DEFAULT ''",
        'umowa_numer'            => "TEXT NOT NULL DEFAULT ''",
        'zlec_rachunek_id'       => "INTEGER",
        // Obieg papierowy (domyślnie dla rachunków do umów): akceptacja na papierze, w EODoK tylko
        // ewidencja i płatność — bez 5 etapów elektronicznych, decyzje i edycja danych zablokowane.
        'obieg_papierowy'        => "INTEGER NOT NULL DEFAULT 0",
        // Zobowiązanie podatkowe (modules/us_przelewy) przekazane do zatwierdzenia wydatku — dokument przechodzi
        // 5 etapów, ale zapłata idzie przelewem podatkowym z modułu Przelewy do US (kod 71), nie z Preliminarza.
        'us_zob_id'              => "INTEGER",
    ]);

    // Rejestr przelewów składek ZUS (bez obiegu akceptacji — kwota wynika z rozliczonych
    // rachunków i umów). Historia + ostrzeżenie przed drugim przelewem za ten sam okres.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_zus_przelewy (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        okres       TEXT    NOT NULL,
        kwota       TEXT    NOT NULL,
        nrs         TEXT    NOT NULL,
        rachunek_z  TEXT    NOT NULL DEFAULT '',
        format      TEXT    NOT NULL DEFAULT '',
        tytul       TEXT    NOT NULL DEFAULT '',
        user_id     INTEGER,
        user_name   TEXT    NOT NULL DEFAULT '',
        created_at  TEXT
    )");
    _edok_add_columns($db, 'edok_zus_przelewy', ['bank_tx_id' => 'INTEGER', 'zaplacono_at' => 'TEXT']);   // potwierdzenie wyciągiem

    // Pozycje listy płac — każda to osobny przelew (osoba, rachunek, kwota do wypłaty).
    $db->exec("CREATE TABLE IF NOT EXISTS edok_wyplaty (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id           INTEGER NOT NULL,
        osoba            TEXT    NOT NULL DEFAULT '',
        rachunek         TEXT    NOT NULL DEFAULT '',
        kwota            TEXT    NOT NULL DEFAULT '',
        contract_type    TEXT,
        contract_id      INTEGER,
        umowa_numer      TEXT    NOT NULL DEFAULT '',
        zlec_rachunek_id INTEGER,
        opis             TEXT    NOT NULL DEFAULT '',
        created_at       TEXT
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_edok_wyplaty_doc ON edok_wyplaty(doc_id)");
    // Ręczna wypłata pozycji (wynagrodzenia wypłacane poza bankowością online): kiedy i kto
    // odnotował wypłatę. Pusty paid_at = pozycja jeszcze do wypłaty.
    _edok_add_columns($db, 'edok_wyplaty', [
        'paid_at'      => "TEXT",
        'paid_by'      => "INTEGER",
        'paid_comment' => "TEXT NOT NULL DEFAULT ''",
        // Okres pozycji (RRRR-MM) — może różnić się od okresu listy, np. rachunek za 2–3 miesiące.
        'okres_od'     => "TEXT NOT NULL DEFAULT ''",
        'okres_do'     => "TEXT NOT NULL DEFAULT ''",
    ]);

    $db->exec("CREATE TABLE IF NOT EXISTS edok_steps (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id     INTEGER NOT NULL,
        step_key   TEXT    NOT NULL,
        status     TEXT    NOT NULL DEFAULT 'oczekuje',
        user_id    INTEGER,
        user_name  TEXT    NOT NULL DEFAULT '',
        user_role  TEXT    NOT NULL DEFAULT '',
        decided_at TEXT,
        notes      TEXT    NOT NULL DEFAULT ''
    )");
    _edok_add_columns($db, 'edok_steps', [
        // Weryfikacja tożsamości przy akceptacji (Uchwała 5/2026, §1 pkt 4) — tylko dla
        // decyzji "Tak/OK": metoda ('pin'), wynik ('ok') i czas weryfikacji.
        'verify_method' => "TEXT NOT NULL DEFAULT ''",
        'verify_result' => "TEXT NOT NULL DEFAULT ''",
        'verified_at'   => "TEXT",
    ]);

    // PIN EODoK — osobny sekret od hasła logowania, wymagany do potwierdzenia decyzji
    // "Tak/OK" na każdym z 5 etapów (Uchwała 5/2026, §1 pkt 4). Blokada po zbyt wielu
    // nieudanych próbach, jak w edok_kontrahent_accounts (includes/edok_portal_auth.php).
    $db->exec("CREATE TABLE IF NOT EXISTS edok_user_pins (
        user_id         INTEGER PRIMARY KEY,
        pin_hash        TEXT    NOT NULL DEFAULT '',
        failed_attempts INTEGER NOT NULL DEFAULT 0,
        locked_until    TEXT,
        created_at      TEXT    NOT NULL DEFAULT '',
        updated_at      TEXT    NOT NULL DEFAULT ''
    )");

    // Audyt — insert-only, zastępuje fizyczne pieczątki (identyfikator + stempel czasowy).
    $db->exec("CREATE TABLE IF NOT EXISTS edok_events (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id      INTEGER NOT NULL,
        event_type  TEXT    NOT NULL,
        step_key    TEXT    NOT NULL DEFAULT '',
        step_label  TEXT    NOT NULL DEFAULT '',
        from_status TEXT    NOT NULL DEFAULT '',
        to_status   TEXT    NOT NULL DEFAULT '',
        actor_id    INTEGER NOT NULL,
        actor_name  TEXT    NOT NULL DEFAULT '',
        actor_role  TEXT    NOT NULL DEFAULT '',
        comment     TEXT    NOT NULL DEFAULT '',
        created_at  TEXT    NOT NULL DEFAULT ''
    )");

    // Transakcje z wyciągów bankowych (MT940 PKO BP) — każda może zostać przypisana do dokumentu EODoK
    // (edok/wyciag.php, includes/edok_bank.php). dedup_key chroni przed ponownym importem tego samego wyciągu.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_bank_tx (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        dedup_key        TEXT    NOT NULL UNIQUE,
        account_nrb      TEXT    NOT NULL DEFAULT '',
        statement_no     TEXT    NOT NULL DEFAULT '',
        data_waluty      TEXT    NOT NULL DEFAULT '',
        znak             TEXT    NOT NULL DEFAULT 'D',
        kwota            REAL    NOT NULL DEFAULT 0,
        waluta           TEXT    NOT NULL DEFAULT 'PLN',
        kontrahent_nazwa TEXT    NOT NULL DEFAULT '',
        kontrahent_konto TEXT    NOT NULL DEFAULT '',
        tytul            TEXT    NOT NULL DEFAULT '',
        referencja       TEXT    NOT NULL DEFAULT '',
        numer_operacji   TEXT    NOT NULL DEFAULT '',
        doc_id           INTEGER,
        matched_how      TEXT    NOT NULL DEFAULT '',
        matched_by       INTEGER,
        matched_by_name  TEXT    NOT NULL DEFAULT '',
        matched_at       TEXT,
        paid_prev        TEXT,
        ignored          INTEGER NOT NULL DEFAULT 0,
        ignore_note      TEXT    NOT NULL DEFAULT '',
        imported_by      INTEGER,
        imported_at      TEXT    NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_edok_bank_tx_doc ON edok_bank_tx(doc_id)");
    _edok_add_columns($db, 'edok_bank_tx', ['transfer_id' => 'INTEGER']);   // przelew własny fundacji (edok_transfers.id)
    // Kategoria rozpoznana automatycznie (edok_bank_kategoria): zus / podatek_us / oplata_bankowa / wynagrodzenie / faktura_sprzedazy
    _edok_add_columns($db, 'edok_bank_tx', ['kategoria' => "TEXT NOT NULL DEFAULT ''"]);

    // Kolejka do opisu — pliki wgrane zbiorczo (edok/bulk_upload.php), czekające na opisanie
    // i złożenie do obiegu (edok/add.php?queue=ID). To NIE są dokumenty EODoK: numer dostają
    // dopiero po opisaniu, a wpis znika z kolejki w momencie złożenia dokumentu.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_queue (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        file_path     TEXT    NOT NULL DEFAULT '',
        orig_name     TEXT    NOT NULL DEFAULT '',
        file_size     INTEGER,
        note          TEXT    NOT NULL DEFAULT '',
        uploaded_by   INTEGER NOT NULL DEFAULT 0,
        uploader_name TEXT    NOT NULL DEFAULT '',
        created_at    TEXT    NOT NULL DEFAULT ''
    )");

    _edok_add_columns($db, 'edok_queue', [
        'source'       => "TEXT NOT NULL DEFAULT 'upload'",  // upload | mail
        'mail_from'    => "TEXT NOT NULL DEFAULT ''",
        'mail_subject' => "TEXT NOT NULL DEFAULT ''",
        'mail_msg_id'  => "TEXT NOT NULL DEFAULT ''",
        'mail_att_id'  => "TEXT NOT NULL DEFAULT ''",
    ]);

    // Przelewy własne / przesunięcia między rachunkami bankowymi organizacji —
    // "z jakiego na jakie i dlaczego", razem z klasyfikacją (rodzaj działalności/projekt)
    // źródłową i docelową. To zestawienie, nie obieg akceptacji — jeden wpis = jeden fakt.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_transfers (
        id                     INTEGER PRIMARY KEY AUTOINCREMENT,
        data_przelewu          TEXT    NOT NULL DEFAULT '',
        rachunek_z_nrb         TEXT    NOT NULL DEFAULT '',
        rachunek_z_nazwa       TEXT    NOT NULL DEFAULT '',
        rachunek_do_nrb        TEXT    NOT NULL DEFAULT '',
        rachunek_do_nazwa      TEXT    NOT NULL DEFAULT '',
        kwota                  TEXT    NOT NULL DEFAULT '',
        waluta                 TEXT    NOT NULL DEFAULT 'PLN',
        rodzaj_dzialalnosci_z  TEXT    NOT NULL DEFAULT '',
        projekt_z              TEXT    NOT NULL DEFAULT '',
        rodzaj_dzialalnosci_do TEXT    NOT NULL DEFAULT '',
        projekt_do             TEXT    NOT NULL DEFAULT '',
        uzasadnienie           TEXT    NOT NULL DEFAULT '',
        created_by             INTEGER,
        creator_name           TEXT    NOT NULL DEFAULT '',
        created_at             TEXT    NOT NULL DEFAULT ''
    )");

    // Potwierdzone pary NIP + rachunek kontrahenta — przy PIERWSZYM eksporcie
    // przelewu na daną parę (w tym na nowy rachunek znanego NIP-u) eksport
    // wymaga ręcznego potwierdzenia poprawności. Patrz edok_ipko_unverified_pairs().
    $db->exec("CREATE TABLE IF NOT EXISTS edok_kontrahent_verified (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        nip              TEXT    NOT NULL DEFAULT '',
        nrb              TEXT    NOT NULL DEFAULT '',
        kontrahent_nazwa TEXT    NOT NULL DEFAULT '',
        verified_by      INTEGER,
        verifier_name    TEXT    NOT NULL DEFAULT '',
        verified_at      TEXT    NOT NULL DEFAULT ''
    )");
    try { $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_edok_kontrahent_verified ON edok_kontrahent_verified(nip, nrb)"); } catch (\Throwable $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS edok_user_roles (
        id      INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        role    TEXT    NOT NULL
    )");
    try { $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_edok_user_roles ON edok_user_roles(user_id, role)"); } catch (\Throwable $e) {}

    // Kolejka dedup KSeF (przeniesiona z KDOK) — reużywa kdok_ksef_sync_export()/
    // kdok_ksef_sync_range() z includes/kdok_ksef.php, wskazując tę tabelę i
    // edok_ksef_create_doc() jako cel importu. Ten sam kształt co kdok_ksef_queue.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_ksef_queue (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        ksef_reference TEXT    NOT NULL UNIQUE,
        invoice_number TEXT    NOT NULL DEFAULT '',
        seller_name    TEXT    NOT NULL DEFAULT '',
        seller_nip     TEXT    NOT NULL DEFAULT '',
        gross_value    TEXT    NOT NULL DEFAULT '',
        currency       TEXT    NOT NULL DEFAULT 'PLN',
        issue_date     TEXT    NOT NULL DEFAULT '',
        ksef_date      TEXT    NOT NULL DEFAULT '',
        doc_id         INTEGER DEFAULT NULL,
        created_at     TEXT    NOT NULL DEFAULT ''
    )");

    // Dokumenty końcowe (źródło + karta akceptacji) wygenerowane przez edok_generate_final_pdf()
    $db->exec("CREATE TABLE IF NOT EXISTS edok_generated_pdf (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id        INTEGER NOT NULL,
        file_path     TEXT    NOT NULL DEFAULT '',
        file_sha256   TEXT    NOT NULL DEFAULT '',
        file_size     INTEGER,
        generated_by  INTEGER,
        gen_name      TEXT    NOT NULL DEFAULT '',
        created_at    TEXT    NOT NULL DEFAULT ''
    )");
    // kind: 'final' = dokument końcowy po 5/5 (edok_latest_generated_pdf), 'print' = wydruk PDF na żądanie (edok/print_pdf.php).
    _edok_add_columns($db, 'edok_generated_pdf', ['kind' => "TEXT NOT NULL DEFAULT 'final'"]);

    // Rejestr zapisanych eksportów zbiorczych (zestawienie dla księgowego PDF/Excel, PDF miesięczny) — z sumą SHA-256.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_exports (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        kind       TEXT    NOT NULL DEFAULT '',
        label      TEXT    NOT NULL DEFAULT '',
        file_path  TEXT    NOT NULL DEFAULT '',
        file_sha256 TEXT   NOT NULL DEFAULT '',
        file_size  INTEGER,
        created_by INTEGER,
        creator_name TEXT  NOT NULL DEFAULT '',
        created_at TEXT    NOT NULL DEFAULT ''
    )");

    // Archiwum miesięczne (Uchwała 5/2026 §7) — wydruk kart akceptacji + automatyczne
    // zestawienie dokument→karta→akceptant za dany miesiąc. generated_by NULL = cron.
    $db->exec("CREATE TABLE IF NOT EXISTS edok_monthly_archive (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        year          INTEGER NOT NULL,
        month         INTEGER NOT NULL,
        pdf_path      TEXT    NOT NULL DEFAULT '',
        csv_path      TEXT    NOT NULL DEFAULT '',
        doc_count     INTEGER NOT NULL DEFAULT 0,
        generated_by  INTEGER,
        gen_name      TEXT    NOT NULL DEFAULT '',
        generated_at  TEXT    NOT NULL DEFAULT '',
        verified_by   INTEGER,
        verified_name TEXT    NOT NULL DEFAULT '',
        verified_at   TEXT
    )");
    try { $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_edok_monthly_archive ON edok_monthly_archive(year, month)"); } catch (\Throwable $e) {}
}

function _edok_add_columns(PDO $db, string $table, array $cols): void {
    foreach ($cols as $col => $def) {
        try { $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}"); }
        catch (\Throwable $e) {} // kolumna już istnieje
    }
}

// ── Role ──────────────────────────────────────────────────────────────────────

function edok_has_role(string $role, ?int $user_id = null): bool {
    if (is_admin()) return true;
    $uid = $user_id ?? (current_user()['id'] ?? 0);
    if (!$uid) return false;
    return (bool) db_one("SELECT 1 FROM edok_user_roles WHERE user_id = ? AND role = ?", [$uid, $role]);
}

function edok_has_any_role(?int $user_id = null): bool {
    if (is_admin()) return true;
    $uid = $user_id ?? (current_user()['id'] ?? 0);
    if (!$uid) return false;
    return (bool) db_one("SELECT 1 FROM edok_user_roles WHERE user_id = ?", [$uid]);
}

function edok_require_role(string $role): void {
    require_login();
    if (!edok_has_role($role)) {
        http_response_code(403);
        require_once __DIR__ . '/header.php';
        echo '<div class="alert alert-danger m-4">Brak uprawnień do tej operacji.</div>';
        require_once __DIR__ . '/footer.php';
        exit;
    }
}

function edok_require_access(): void {
    require_login();
    if (!edok_has_any_role()) {
        http_response_code(403);
        require_once __DIR__ . '/header.php';
        echo '<div class="alert alert-danger m-4">Brak dostępu do modułu EdEK — Elektroniczny Obieg Dokumentów Księgowych.</div>';
        require_once __DIR__ . '/footer.php';
        exit;
    }
}

function edok_has_unlock_perm(): bool {
    return is_admin() || edok_has_role('ksiegowy');
}

function edok_user_roles(int $user_id): array {
    return array_column(db_all("SELECT role FROM edok_user_roles WHERE user_id = ?", [$user_id]), 'role');
}

// ── PIN — weryfikacja tożsamości przy akceptacji etapu (Uchwała 5/2026, §1 pkt 4) ─
// Osobny sekret dla EODoK, NIE hasło logowania. Wymagany tylko przy decyzji
// "Tak/OK" (akceptacja) — "Z uwagami"/"Odrzuć" nie są aktem akceptacji dokumentu.

const EDOK_PIN_MAX_ATTEMPTS = 5;
const EDOK_PIN_LOCKOUT_MIN  = 15;

function edok_pin_is_set(int $user_id): bool {
    return (bool) db_one("SELECT 1 FROM edok_user_pins WHERE user_id = ? AND pin_hash != ''", [$user_id]);
}

/** Ustawia/zmienia PIN. Rzuca wyjątek przy nieprawidłowym formacie (musi być walidowane wcześniej po stronie wywołującej co do potwierdzenia hasła). */
function edok_pin_set(int $user_id, string $pin): void {
    if (!preg_match('/^\d{6}$/', $pin)) throw new RuntimeException('PIN musi składać się z dokładnie 6 cyfr.');
    $hash = password_hash($pin, PASSWORD_BCRYPT);
    if (db_one("SELECT user_id FROM edok_user_pins WHERE user_id = ?", [$user_id])) {
        db_exec("UPDATE edok_user_pins SET pin_hash=?, failed_attempts=0, locked_until=NULL, updated_at=datetime('now') WHERE user_id=?", [$hash, $user_id]);
    } else {
        db_insert('edok_user_pins', [
            'user_id'         => $user_id,
            'pin_hash'        => $hash,
            'failed_attempts' => 0,
            'locked_until'    => null,
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
    }
}

/**
 * Weryfikuje PIN przy próbie akceptacji ("Tak/OK") etapu $step_key dokumentu $doc_id.
 * Blokuje na EDOK_PIN_LOCKOUT_MIN minut po EDOK_PIN_MAX_ATTEMPTS nieudanych próbach.
 * Każda próba (udana i nieudana) o wyniku negatywnym trafia do audytu (edok_events).
 * Zwraca null przy sukcesie, albo komunikat błędu do pokazania użytkownikowi.
 */
/** Domyślny czas sesji PIN w minutach (0 = wyłączona; ustawienie org: edok_pin_session_min, max 30). */
const EDOK_PIN_SESSION_DEFAULT_MIN = 10;
function edok_pin_session_minutes(): int {
    $v = trim((string)org_setting('edok_pin_session_min'));
    return max(0, min(30, $v === '' ? EDOK_PIN_SESSION_DEFAULT_MIN : (int)$v));
}
/** Do kiedy (timestamp) trwa sesja PIN tego użytkownika w bieżącej sesji przeglądarki; 0 = brak/wygasła. Czas stały od ostatniego wpisania PIN-u (nie przesuwa się). */
function edok_pin_session_until(int $user_id): int {
    $s = $_SESSION['edok_pin_session'] ?? null;
    return (is_array($s) && (int)($s['uid'] ?? 0) === $user_id && (int)($s['until'] ?? 0) > time() && edok_pin_session_minutes() > 0) ? (int)$s['until'] : 0;
}
function edok_pin_session_start(int $user_id): void {
    $m = edok_pin_session_minutes();
    if ($m > 0 && isset($_SESSION)) $_SESSION['edok_pin_session'] = ['uid' => $user_id, 'until' => time() + $m * 60];
}
function edok_pin_session_end(): void { unset($_SESSION['edok_pin_session']); }

function edok_pin_verify_for_decision(int $user_id, string $pin, int $doc_id, string $step_key): ?string {
    $row = db_one("SELECT * FROM edok_user_pins WHERE user_id = ?", [$user_id]);
    if (!$row || $row['pin_hash'] === '') {
        return 'Nie masz jeszcze ustawionego PIN-u EdEK — ustaw go, aby móc akceptować dokumenty.';
    }
    if (!empty($row['locked_until']) && strtotime($row['locked_until']) > time()) {
        return 'PIN zablokowany po zbyt wielu nieudanych próbach — spróbuj ponownie po ' . date('H:i', strtotime($row['locked_until'])) . '.';
    }
    if (!preg_match('/^\d{6}$/', $pin) || !password_verify($pin, $row['pin_hash'])) {
        $attempts     = (int)$row['failed_attempts'] + 1;
        $locked_until = $attempts >= EDOK_PIN_MAX_ATTEMPTS
            ? date('Y-m-d H:i:s', strtotime('+' . EDOK_PIN_LOCKOUT_MIN . ' minutes'))
            : null;
        db_exec("UPDATE edok_user_pins SET failed_attempts=?, locked_until=? WHERE user_id=?", [$attempts, $locked_until, $user_id]);
        edok_log($doc_id, 'pin_failed', $step_key, '', '',
            'Błędny PIN przy próbie akceptacji etapu „' . (EDOK_STEPS[$step_key] ?? $step_key) . '”'
            . ($locked_until ? ' — PIN zablokowany do ' . date('H:i', strtotime($locked_until)) . '.' : '.'));
        return $locked_until
            ? 'Błędny PIN. PIN zablokowany na ' . EDOK_PIN_LOCKOUT_MIN . ' minut po ' . EDOK_PIN_MAX_ATTEMPTS . ' nieudanych próbach.'
            : 'Błędny PIN.';
    }
    db_exec("UPDATE edok_user_pins SET failed_attempts=0, locked_until=NULL WHERE user_id=?", [$user_id]);
    edok_pin_session_start($user_id);   // poprawny PIN otwiera krótką sesję PIN (kolejne akceptacje bez ponownego PIN-u)
    return null;
}

// ── Numeracja ─────────────────────────────────────────────────────────────────

function edok_next_number(): string {
    $year = date('Y');
    $row  = db_one("SELECT number FROM edok_documents WHERE number LIKE ? ORDER BY id DESC LIMIT 1", ["EODoK/%/$year"]);
    $next = 1;
    if ($row) {
        preg_match('/EODoK\/(\d+)\//', $row['number'], $m);
        $next = (int)($m[1] ?? 0) + 1;
    }
    return sprintf('EODoK/%04d/%s', $next, $year);
}

/**
 * Numer dla dokumentu TESTOWEGO — osobny prefiks "EODoK-TEST/" (nigdy nie pasuje
 * do wzorca "EODoK/NNNN/RRRR" z edok_next_number()), żeby dokumenty demo/testowe
 * nigdy nie zużywały realnej sekwencji numerów akceptacji ani nie mieszały się
 * z prawdziwymi dokumentami w Preliminarzu/archiwizacji. Numeracja literowa:
 * A, B, C… Z, AA, AB… (kolejna wolna litera wg już istniejących numerów testowych).
 */
function edok_next_test_number(): string {
    $rows = db_all("SELECT number FROM edok_documents WHERE number LIKE 'EODoK-TEST/%'");
    $used = 0;
    foreach ($rows as $r) {
        if (preg_match('/^EODoK-TEST\/([A-Z]+)$/', $r['number'], $m)) {
            $val = 0;
            foreach (str_split($m[1]) as $ch) $val = $val * 26 + (ord($ch) - 64);
            $used = max($used, $val);
        }
    }
    $n = $used + 1;
    $letters = '';
    while ($n > 0) {
        $n--;
        $letters = chr(65 + ($n % 26)) . $letters;
        $n = intdiv($n, 26);
    }
    return 'EODoK-TEST/' . $letters;
}

/** Czy numer dokumentu jest numerem testowym (edok_next_test_number()) — do masowego czyszczenia demo/testów. */
function edok_is_test_number(string $number): bool {
    return str_starts_with($number, 'EODoK-TEST/');
}

/**
 * Trwałe usunięcie dokumentu TESTOWEGO (numer EODoK-TEST/…) razem z etapami, historią, wypłatami, przeniesieniami
 * i wygenerowanymi PDF-ami; powiązania z operacjami banku, importem i kolejkami są zdejmowane (operacje zostają).
 * Tylko administrator. Prawdziwych dokumentów nie usuwa nigdy. Pliki z uploads/ znikają, gdy nie używa ich inny dokument.
 * W dzienniku systemowym (audit_logs) zostaje jedna linia „usunięto dokument testowy”. Zwraca komunikat błędu albo null.
 */
function edok_delete_test_doc(int $id): ?string {
    if (!is_admin()) return 'Dokumenty testowe usuwa tylko administrator.';
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$id]);
    if (!$doc) return 'Nie ma takiego dokumentu.';
    if (!edok_is_test_number((string)$doc['number'])) return 'Usunąć można tylko dokument testowy (numer EODoK-TEST/…).';
    $files = array_filter([(string)$doc['file_path'], (string)($doc['dowod_zaplaty_path'] ?? '')]);
    try { foreach (db_all("SELECT file_path FROM edok_generated_pdf WHERE doc_id = ?", [$id]) as $g) if ($g['file_path'] !== '') $files[] = $g['file_path']; } catch (\Throwable $e) {}
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach (['edok_steps', 'edok_events', 'edok_wyplaty', 'edok_generated_pdf', 'edok_przeniesienia'] as $t) {
            try { db_exec("DELETE FROM {$t} WHERE doc_id = ?", [$id]); } catch (\Throwable $e) { if (!str_contains($e->getMessage(), 'no such table')) throw $e; }
        }
        foreach (['edok_bank_tx', 'edok_import_staging', 'edok_ksef_queue', 'edok_zus_przelewy', 'edok_mailbox_log'] as $t) {
            try { db_exec("UPDATE {$t} SET doc_id = NULL WHERE doc_id = ?", [$id]); } catch (\Throwable $e) { if (!str_contains($e->getMessage(), 'no such')) throw $e; }
        }
        db_exec("UPDATE edok_documents SET proforma_id = NULL WHERE proforma_id = ?", [$id]);
        db_exec("DELETE FROM edok_documents WHERE id = ?", [$id]);
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        return 'Nie usunięto: ' . $e->getMessage();
    }
    foreach (array_unique($files) as $f) {
        $used = db_one("SELECT 1 FROM edok_documents WHERE file_path = ? OR dowod_zaplaty_path = ? LIMIT 1", [$f, $f]);
        $abs = rtrim(UPLOAD_DIR, '/') . '/' . ltrim($f, '/');
        if (!$used && !str_contains($f, '..') && is_file($abs)) @unlink($abs);
    }
    try {
        require_once dirname(__DIR__) . '/modules/audit_logs/logic/audit_logs.php';
        audit_log('edok.test_delete', ['number' => $doc['number']]);
    } catch (\Throwable $e) {}
    return null;
}

/**
 * Usuwa wszystkie dokumenty testowe (i powiązane etapy/audyt/wygenerowane PDF-y,
 * łącznie z plikami na dysku, best-effort). Zwraca liczbę usuniętych dokumentów.
 */
function edok_delete_test_documents(): int {
    $rows = db_all("SELECT id FROM edok_documents WHERE number LIKE 'EODoK-TEST/%'");
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        foreach (db_all("SELECT file_path FROM edok_generated_pdf WHERE doc_id = ?", [$id]) as $g) {
            if ($g['file_path']) @unlink(UPLOAD_DIR . ltrim($g['file_path'], '/'));
        }
        db_exec("DELETE FROM edok_generated_pdf WHERE doc_id = ?", [$id]);
        db_exec("DELETE FROM edok_steps WHERE doc_id = ?", [$id]);
        db_exec("DELETE FROM edok_events WHERE doc_id = ?", [$id]);
        db_exec("DELETE FROM edok_documents WHERE id = ?", [$id]);
    }
    return count($rows);
}

/** Czy typ dokumentu jest fakturą (tytuł przelewu używa wtedy oznaczenia FAK, nie DOK). */
function edok_tytul_jest_faktura(string $typ_dokumentu): bool {
    return in_array($typ_dokumentu, ['faktura_vat', 'faktura_korygujaca'], true);
}

/**
 * Tytuł przelewu (dla wydatku) albo sugerowana referencja wpłaty (dla przychodu),
 * oparty na formatach z Uchwały 5/2026 §2 pkt 8-9, w kolejności ustalonej z
 * użytkownikiem: 1) opis, 2) numer dokumentu źródłowego (FAK/DOK), 3) numer
 * akceptacji (AKC), 4) kwota:
 *   faktura:     "PŁATNOŚĆ: {opis} - FAK: {nr faktury} - AKC: {numer akceptacji} - {kwota} {waluta}"
 *   bez faktury: "PŁATNOŚĆ: {opis} - DOK: {typ dokumentu} {nr} - AKC: {numer akceptacji} - {kwota} {waluta}"
 * Dla dokumentów przychodowych (kierunek=przychod) prefiks to "PRZYCHÓD:" zamiast
 * "PŁATNOŚĆ:", zawsze z identyfikatorem "DOK:" — nie ma tu wychodzącej płatności do
 * zlecenia, ale wartość i tak jest użyteczna jako sugerowana referencja, którą
 * wpłacający może podać w tytule swojego przelewu, albo do ręcznego dopasowania
 * wpływu na wyciągu bankowym do tego dokumentu (etap 5/5 — patrz edok/view.php).
 * Separator " - " (nie "|") — pionowa kreska bywa odrzucana lub obcinana przez
 * systemy bankowości elektronicznej (np. PKO) w polu tytułu przelewu; uchwała
 * używa "|" tylko jako wizualny separator w treści dokumentu, nie jako wymóg co do
 * znaku w samym przelewie. Z tego samego powodu wielokropek to zwykłe trzy kropki,
 * nie znak „…” (U+2026). Numerem akceptacji jest numer EODoK (nadawany przy intake,
 * patrz edok_next_number()) — jedyny numer, jaki dokument ma od początku obiegu.
 * Opis to pierwsze 60 znaków pola "description"; gdy pusty, używana jest nazwa typu
 * dokumentu. Przy przekroczeniu limitu 140 znaków (typowy limit pola tytułu w
 * bankowości elektronicznej — ten sam co w KDOK, ksiegowosc/add.php) tytuł skraca
 * się do formatu wprost z uchwały (§2 pkt 11) "AKC:{numer} FAK:{nr}" /
 * "AKC:{numer} DOK:{identyfikator}" — ta kolejność skrótu (AKC pierwsze) jest
 * cytatem z treści uchwały i NIE zmienia się razem z kolejnością pól pełnego
 * formatu powyżej; kwota jest w skrócie pomijana jako pierwsza (§2 pkt 11:
 * odrzuca się najpierw opis celu płatności, kwota nie jest wymieniona w ogóle,
 * więc traktowana jest jako równie zbywalna przy braku miejsca).
 * $z_akc = false — tytuł BEZ numeru akceptacji (pliki dla PKO BP: numer idzie do
 * pola „Referencje własne”, patrz edok_ipko_biznes_export()/edok_ipko_iso20022_export()).
 */
function edok_generate_tytul_przelewu(array $doc, bool $z_akc = true): string {
    // Tytuł narzucony z zewnątrz (np. przelew składek ZUS) — bez generowania.
    if (!empty($doc['_tytul'])) return mb_substr((string)$doc['_tytul'], 0, 140);
    // Tytuł przelewu tylko przy wydatkach — przy wpływach go nie ma (polecenie 2026-11-30).
    if (($doc['kierunek'] ?? 'wydatek') === 'przychod') return '';
    $jest_przychod = false;

    $numer         = trim((string)($doc['number'] ?? ''));
    $typ_dokumentu = (string)($doc['typ_dokumentu'] ?? '');
    $typ_label     = EDOK_TYPES[$typ_dokumentu] ?? 'Dokument księgowy';
    $nr_dok        = trim((string)($doc['nr_faktury'] ?? ''));
    $jest_faktura  = !$jest_przychod && edok_tytul_jest_faktura($typ_dokumentu) && $nr_dok !== '';
    $kwota         = trim((string)($doc['kwota_brutto'] ?? ''));
    $waluta        = trim((string)($doc['waluta'] ?? '')) ?: 'PLN';

    // Kwota przelewu: pozycja listy płac albo kwota do wypłaty (po potrąceniach), jeśli podana.
    if (!$jest_przychod && empty($doc['_zwrot']) && trim((string)($doc['kwota_do_wyplaty'] ?? '')) !== '') {
        $kwota = trim((string)$doc['kwota_do_wyplaty']);
    }
    $okres = edok_okres_label((string)($doc['okres'] ?? ''));
    $umowa = trim((string)($doc['umowa_numer'] ?? ''));

    // Wynagrodzenia (pozycja listy płac / rachunek do umowy / lista płac) — format ustalony
    // z użytkownikiem: „WYNAGRODZENIE MM/RRRR - umowa nr {nr z Rejestru Umów}” (umowa_numer = nr_rejestru,
    // awaryjnie numer umowy). Lista płac jako całość (bez pozycji): „WYNAGRODZENIA MM/RRRR”.
    if (!$jest_przychod && empty($doc['_zwrot']) && (!empty($doc['_wyplata']) || (edok_typ_rachunek($typ_dokumentu) && ($umowa !== '' || ($doc['contract_type'] ?? '') === 'zlecenie')) || $typ_dokumentu === 'lista_plac')) {
        $cala_lista = $typ_dokumentu === 'lista_plac' && empty($doc['_wyplata']);
        $t = trim(($cala_lista ? 'WYNAGRODZENIA' : 'WYNAGRODZENIE') . ' ' . $okres)
            . (!$cala_lista && $umowa !== '' ? ' - umowa nr ' . $umowa : '');
        return mb_substr(preg_replace('/\s+/', ' ', $t), 0, 140);
    }

    $opis = preg_replace('/\s+/', ' ', trim((string)($doc['description'] ?? '')));
    $opis_krotki = $typ_label;
    if ($opis !== '') {
        $opis_krotki = mb_substr($opis, 0, 60);
        if (mb_strlen($opis) > 60) $opis_krotki .= '...';
    }

    $jest_proforma = $typ_dokumentu === 'proforma' && $nr_dok !== '';
    $ident = $jest_faktura
        ? 'FAK: ' . $nr_dok
        : ($jest_proforma ? 'PROFORMA: ' . $nr_dok : 'DOK: ' . trim($typ_label . ($nr_dok !== '' ? ' ' . $nr_dok : '')));

    $prefix = $jest_przychod ? 'PRZYCHÓD: ' : (!empty($doc['_zwrot']) ? 'ZWROT KOSZTÓW: ' : 'PŁATNOŚĆ: ');
    $parts = [$prefix . $opis_krotki, $ident];
    if ($numer !== '' && $z_akc) $parts[] = 'AKC: ' . $numer;
    if ($kwota !== '') $parts[] = $kwota . ' ' . $waluta;
    $t = implode(' - ', $parts);

    if (mb_strlen($t) <= 140) return $t;

    // Format skrócony (§2 pkt 11): zachowuje numer akceptacji i identyfikator
    // dokumentu, odrzuca opis celu płatności jako pierwszy.
    $short_akc   = $numer !== '' && $z_akc ? 'AKC:' . $numer : '';
    $short_ident = $jest_faktura ? 'FAK:' . $nr_dok : ($jest_proforma ? 'PROFORMA:' . $nr_dok : 'DOK:' . ($nr_dok !== '' ? $nr_dok : ($z_akc ? $numer : $typ_label)));
    $short = trim((!empty($doc['_zwrot']) ? 'ZWROT ' : '') . $short_akc . ' ' . $short_ident);
    return mb_substr($short, 0, 140);
}

/**
 * Klucz „paczki” wynagrodzeń dla dokumentu (do rozdzielania eksportu na osobne paczki):
 *  - pozycja listy płac → „LP:{id listy}” (paczka „WYNAGRODZENIA MM/RRRR”),
 *  - rachunek do umowy z numerem z Rejestru Umów → „UM:{RU}|{okres}”
 *    (paczka „WYNAGRODZENIE Z TYT. UMOWY NR {RU} MM/RRRR”),
 *  - pozostałe dokumenty → '' (bez własnej paczki).
 */
function edok_paczka_klucz(array $doc): string {
    if (!empty($doc['_zwrot']) || ($doc['kierunek'] ?? 'wydatek') !== 'wydatek') return '';
    // _wyplata jako tablica = pozycja listy płac; _wyplata === true = rachunek do umowy z rejestru (Przelewy za rachunki).
    if (!empty($doc['_wyplata']) && is_array($doc['_wyplata'])) return 'LP:' . (int)($doc['id'] ?? 0);
    $umowa = trim((string)($doc['umowa_numer'] ?? ''));
    // Rachunki do umów (zlecenie): jedna paczka na miesiąc — „WYNAGRODZENIA MM/RRRR” (nie osobna na każdą umowę).
    if (edok_typ_rachunek((string)($doc['typ_dokumentu'] ?? '')) && $umowa !== '') return 'RZ:' . (string)($doc['okres'] ?? '');
    return '';
}

/**
 * Tytuł paczki przelewów (nazwa folderu/paczki w bankowości) dla zestawu dokumentów jednej paczki:
 *  - lista płac: „WYNAGRODZENIA MM/RRRR”,
 *  - rachunek do umowy: „WYNAGRODZENIE Z TYT. UMOWY NR {nr RU} MM/RRRR”.
 * Zestaw mieszany albo bez wynagrodzeń → '' (eksport użyje nazwy domyślnej).
 */
function edok_paczka_tytul(array $docs): string {
    $klucze = array_values(array_unique(array_map('edok_paczka_klucz', $docs)));
    if (count($klucze) !== 1 || $klucze[0] === '') return '';
    $d = $docs[0];
    $okres = edok_okres_label((string)($d['okres'] ?? ''));
    if (str_starts_with($klucze[0], 'LP:') || str_starts_with($klucze[0], 'RZ:')) $t = 'WYNAGRODZENIA ' . $okres;
    else $t = 'WYNAGRODZENIE Z TYT. UMOWY NR ' . trim((string)$d['umowa_numer']) . ' ' . $okres;
    // Nazwa paczki nie może zawierać „/” (bank) — zamiast niego podwójny podkreślnik: 10__2026, RU__12__2026.
    return str_replace('/', '__', trim(preg_replace('/\s+/', ' ', $t)));
}

/**
 * Tytuł zbiorczy dla płatności obejmującej kilka dokumentów jednym przelewem
 * (§2 pkt 10-11). Gdy pełna lista numerów faktur/dokumentów nie mieści się
 * w limicie 140 znaków, używa oznaczenia PAKIET — pełna lista pozostaje
 * w dokumentacji przelewu (edok_documents/edok_transfers), nie w samym tytule.
 */
function edok_generate_tytul_pakiet(array $docs, string $opis_celu = ''): string {
    $docs = array_values($docs);
    if (count($docs) === 1) return edok_generate_tytul_przelewu($docs[0]);
    if (count($docs) === 0) return '';

    $numery  = array_values(array_unique(array_filter(array_map(fn($d) => trim((string)($d['number'] ?? '')), $docs))));
    $faktury = array_values(array_unique(array_filter(array_map(fn($d) => trim((string)($d['nr_faktury'] ?? '')), $docs))));
    $waluta  = trim((string)($docs[0]['waluta'] ?? '')) ?: 'PLN';
    $suma    = array_sum(array_map(fn($d) => _edok_kwota_float((string)($d['kwota_brutto'] ?? '0')), $docs));

    $opis = $opis_celu !== '' ? preg_replace('/\s+/', ' ', trim($opis_celu)) : ('zbiorcza płatność za ' . count($docs) . ' dokumentów');
    $opis_krotki = mb_substr($opis, 0, 60);
    if (mb_strlen($opis) > 60) $opis_krotki .= '...';

    $akc = 'AKC: ' . implode(', ', $numery);
    $fak = $faktury ? 'FAK: ' . implode(', ', $faktury) : 'DOK: ' . implode(', ', $numery);

    $t = 'PŁATNOŚĆ: ' . $opis_krotki . ' - ' . $fak . ' - ' . $akc . ' - ' . number_format($suma, 2, ',', '') . ' ' . $waluta;
    if (mb_strlen($t) <= 140) return $t;

    $pierwszy  = $numery[0] ?? '';
    $short_akc = count($numery) > 1 ? 'AKC:' . $pierwszy . '+' . (count($numery) - 1) : 'AKC:' . $pierwszy;
    return mb_substr(trim($short_akc . ' PAKIET'), 0, 140);
}

// ── Pobieranie dokumentu ──────────────────────────────────────────────────────

function edok_get(int $id): ?array {
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$id]);
    if (!$doc) return null;

    $doc['steps'] = [];
    foreach (db_all(
        "SELECT * FROM edok_steps WHERE doc_id = ?
         ORDER BY CASE step_key WHEN 'meryt' THEN 1 WHEN 'formal' THEN 2 WHEN 'rachunkowa' THEN 3 WHEN 'dekretacja' THEN 4 WHEN 'zatwierdza' THEN 5 END",
        [$id]
    ) as $s) {
        $doc['steps'][$s['step_key']] = $s;
    }
    return $doc;
}

/**
 * Historia obiegu dokumentu. Wpisy techniczne (migracje danych: „migracja”, „migracje”…)
 * są domyślnie ukryte — zostają w bazie (audyt insert-only), ale nie zaśmiecają historii.
 */
function edok_events(int $doc_id, bool $z_technicznymi = false): array {
    $rows = db_all("SELECT * FROM edok_events WHERE doc_id = ? ORDER BY id ASC", [$doc_id]);
    if ($z_technicznymi) return $rows;
    return array_values(array_filter($rows, fn($e) => !preg_match('/migracj/iu', (string)($e['comment'] ?? '') . ' ' . (string)($e['event_type'] ?? ''))));
}

// ── Kolejność i walidacje etapów ───────────────────────────────────────────────

/** Kolejność ustawowa etapów obiegu (indeks 0 = brak poprzednika). */
function edok_step_order(): array {
    return array_keys(EDOK_STEPS);
}

/**
 * Etykieta etapu — zależna od kierunku dokumentu. Uchwała 5/2026 §1 pkt 2 obejmuje
 * też dokumenty przychodowe, dla których etap 5 nie jest "zatwierdzeniem do zapłaty"
 * (nie ma wychodzącej płatności), tylko zatwierdzeniem do ujęcia przychodu w
 * ewidencji. Pozostałe etapy nazywają się tak samo niezależnie od kierunku.
 */
function edok_step_label(string $step_key, ?array $doc = null): string {
    if ($step_key === 'zatwierdza' && ($doc['kierunek'] ?? 'wydatek') === 'przychod') {
        return 'Zatwierdzenie do ujęcia przychodu w ewidencji';
    }
    return EDOK_STEPS[$step_key] ?? $step_key;
}

/**
 * Zwraca powód blokady, jeśli etap $step_key nie może być jeszcze decydowany,
 * bo poprzedzający go etap nie ma statusu 'ok' — albo null, gdy droga jest wolna.
 */
function edok_step_blocked_reason(array $doc, string $step_key): ?string {
    $order = edok_step_order();
    $idx   = array_search($step_key, $order, true);
    if ($idx === false || $idx === 0) return null;

    $prev_key    = $order[$idx - 1];
    $prev_status = $doc['steps'][$prev_key]['status'] ?? null;
    if ($prev_status !== 'ok') {
        return 'Etap „' . edok_step_label($prev_key, $doc) . '” musi być zakończony (Tak/OK), zanim można zdecydować o etapie „' . edok_step_label($step_key, $doc) . '”.';
    }
    return null;
}

/**
 * Walidacje merytoryczne wymagane PRZED zaakceptowaniem („Tak/OK") danego etapu.
 * Nie blokują decyzji „Z uwagami"/„Odrzuć" — te muszą dać się zapisać zawsze,
 * żeby dokument dało się skierować do poprawy.
 */
function edok_step_validation_errors(array $doc, string $step_key): array {
    $errors = [];

    if ($step_key === 'meryt') {
        if (trim((string)($doc['description'] ?? '')) === '') $errors[] = 'Kontrola merytoryczna: uzupełnij opis wydatku (cel, powiązanie z zamówieniem/umową).';
        // Operacje banku (opłaty, odsetki) nie mają osobnego dokumentu źródłowego — źródłem jest wyciąg (operacja
        // przypisana w edok_bank_tx), więc skanu nie wymagamy (decyzja użytkownika 2026-11-02).
        if (trim((string)($doc['file_path']   ?? '')) === '' && edok_doc_wymaga_skanu($doc)) $errors[] = 'Kontrola merytoryczna: dołącz skan dokumentu źródłowego.';
        $brutto = (float) str_replace(',', '.', str_replace(' ', '', (string)($doc['kwota_brutto'] ?? '')));
        // Faktura korygująca: kwota ujemna (obniżenie), dodatnia albo zero / brak, gdy to korekta danych bez kwot
        // (np. zmiana numeru umowy) — decyzja użytkownika 2026-11-30. Pozostałe dokumenty: kwota większa od zera.
        if (!edok_jest_korekta($doc) && $brutto <= 0) {
            $errors[] = 'Kontrola merytoryczna: podaj kwotę brutto większą od zera.';
        }
    }

    if ($step_key === 'formal') {
        $nip = preg_replace('/\D/', '', (string)($doc['kontrahent_nip'] ?? ''));
        if ($nip !== '' && !edok_nip_valid($nip)) $errors[] = 'Kontrola formalno-prawna: NIP kontrahenta ma nieprawidłową sumę kontrolną.';
        if (trim((string)($doc['nr_faktury'] ?? '')) === '') $errors[] = 'Kontrola formalno-prawna: podaj numer dokumentu.';
        // Dokumenty przychodowe (Uchwała 5/2026 §2 ostatni punkt): źródło i data wpływu
        // muszą być ustalone, żeby powiązać wpływ z zapisem w ewidencji.
        if (($doc['kierunek'] ?? 'wydatek') === 'przychod') {
            if (trim((string)($doc['zrodlo_przychodu'] ?? '')) === '') $errors[] = 'Kontrola formalno-prawna: wskaż źródło przychodu (darczyńca, kontrahent albo tytuł wpływu).';
            if (trim((string)($doc['data_wplywu'] ?? '')) === '') $errors[] = 'Kontrola formalno-prawna: podaj datę wpływu środków.';
        }
    }

    if ($step_key === 'rachunkowa') {
        $netto  = (float) str_replace(',', '.', str_replace(' ', '', (string)($doc['kwota_netto']  ?? '')));
        $vat    = (float) str_replace(',', '.', str_replace(' ', '', (string)($doc['kwota_vat']    ?? '')));
        $brutto = (float) str_replace(',', '.', str_replace(' ', '', (string)($doc['kwota_brutto'] ?? '')));
        if (abs($brutto) >= 0.005 && abs(($netto + $vat) - $brutto) > 0.01) {
            $errors[] = 'Kontrola rachunkowa: suma netto + VAT (' . number_format($netto + $vat, 2, ',', ' ')
                      . ' PLN) nie zgadza się z kwotą brutto (' . number_format($brutto, 2, ',', ' ') . ' PLN). Popraw dane finansowe dokumentu.';
        }
    }

    // Rozrachunek (np. PIT-4R — składowa rachunków): dekretacja wynika z rachunków, osobna nie jest wymagana.
    if ($step_key === 'dekretacja' && (int)($doc['rozrachunek'] ?? 0) !== 1) {
        $rodzaj = trim((string)($doc['rodzaj_dzialalnosci'] ?? ''));
        if ($rodzaj === '' || !isset(EDOK_RODZAJ_DZIALALNOSCI[$rodzaj])) {
            $errors[] = 'Dekretacja: wskaż rodzaj działalności (projekt/działanie, statutowa odpłatna lub nieodpłatna).';
        } elseif ($rodzaj === 'projekt' && trim((string)($doc['projekt'] ?? '')) === '') {
            $errors[] = 'Dekretacja: przy rodzaju „Projekt / działanie” wskaż nazwę projektu.';
        }
    }

    return $errors;
}

function edok_nip_valid(string $nip): bool {
    if (!preg_match('/^\d{10}$/', $nip)) return false;
    $w = [6, 5, 7, 2, 3, 4, 5, 6, 7];
    $sum = 0;
    for ($i = 0; $i < 9; $i++) $sum += $w[$i] * (int)$nip[$i];
    return ($sum % 11) === (int)$nip[9];
}

// ── Audyt ─────────────────────────────────────────────────────────────────────

/** Zapisuje jedno zdarzenie audytu — identyfikator + rola + stempel czasowy zastępują pieczątkę. $doc (opcjonalnie) daje etykiecie etapu właściwy kierunek (patrz edok_step_label()). */
function edok_log(int $doc_id, string $event_type, string $step_key, string $from_status, string $to_status, string $comment, ?array $doc = null): void {
    $user = current_user();
    $uid  = (int)($user['id'] ?? 0);
    db_insert('edok_events', [
        'doc_id'      => $doc_id,
        'event_type'  => $event_type,
        'step_key'    => $step_key,
        'step_label'  => $step_key !== '' ? edok_step_label($step_key, $doc) : '',
        'from_status' => $from_status,
        'to_status'   => $to_status,
        'actor_id'    => $uid,
        'actor_name'  => $user['name'] ?? ('uid:' . $uid),
        'actor_role'  => is_admin() ? 'admin' : implode(',', edok_user_roles($uid)),
        'comment'     => $comment,
        'created_at'  => date('Y-m-d H:i:s'),
    ]);
}

// ── Cykl życia dokumentu ────────────────────────────────────────────────────────

function edok_is_complete(array $doc): bool {
    foreach (array_keys(EDOK_STEPS) as $step) {
        if (($doc['steps'][$step]['status'] ?? null) !== 'ok') return false;
    }
    return true;
}

/**
 * Dokumenty gotowe do akceptacji "Tak/OK" przez $user_id, pogrupowane wg etapu
 * (edok/pending.php — "podpisywanie zbiorcze": jeden wpisany PIN potwierdza
 * wiele dokumentów naraz zamiast osobno dla każdego). Zwraca tylko dokumenty,
 * dla których dany etap NIE jest jeszcze zdecydowany, NIE jest zablokowany
 * poprzednim etapem, user ma do niego rolę, i walidacja "OK" przechodzi bez
 * błędów (niekompletne dane wymagają ręcznej uwagi, nie nadają się do
 * zbiorczego podpisu). Każdy dokument czeka najwyżej na JEDEN aktywny etap
 * naraz — sekwencyjność obiegu (edok_step_blocked_reason()) to gwarantuje.
 *
 * @return array<string, array> step_key => lista dokumentów (edok_get())
 */
function edok_pending_for_user(int $user_id): array {
    $out = [];
    foreach (db_all("SELECT id FROM edok_documents WHERE status = 'w_obiegu'") as $row) {
        $doc = edok_get((int)$row['id']);
        if (!$doc) continue;
        foreach (edok_step_order() as $step_key) {
            $step = $doc['steps'][$step_key] ?? null;
            if ($step && in_array($step['status'], ['ok', 'uwagi', 'odrzucono'], true)) continue;
            if (edok_step_blocked_reason($doc, $step_key) !== null) continue;
            if (!edok_has_role($step_key, $user_id)) continue;
            if (edok_step_validation_errors($doc, $step_key)) continue;
            $out[$step_key][] = $doc;
            break; // znaleziono jedyny aktywny etap tego dokumentu — reszta nieistotna
        }
    }
    return $out;
}

/**
 * Zapisuje decyzję jednego etapu obiegu dla dokumentu.
 * Zwraca ['status' => string edok_documents.status po zapisie, 'rejected' => bool].
 */
function edok_decide_step(array $doc, string $step_key, string $status, int $user_id, string $notes, bool $pin_verified = false, string $verify_kind = 'pin'): array {
    if (edok_is_papierowy($doc)) throw new RuntimeException('Dokument w obiegu papierowym — akceptacja odbyła się na papierze, decyzje elektroniczne są zablokowane.');
    $id    = (int)$doc['id'];
    $user  = current_user();
    $who   = $user['name'] ?? ('uid:' . $user_id);
    $role  = is_admin() ? 'admin' : (in_array($step_key, edok_user_roles($user_id), true) ? $step_key : implode(',', edok_user_roles($user_id)));
    $step_row  = $doc['steps'][$step_key] ?? null;
    $dec_label = match($status) { 'ok' => 'TAK', 'uwagi' => 'Z uwagami', 'odrzucono' => 'ODRZUCONO', default => $status };

    // Weryfikacja PIN wymagana i sprawdzona wcześniej (edok_pin_verify_for_decision) tylko
    // dla decyzji "Tak/OK" — to jedyna, którą uchwała nazywa "akceptacją dokumentu".
    $verify_method = ($status === 'ok' && $pin_verified) ? ($verify_kind === 'pin_session' ? 'pin_session' : 'pin') : '';
    $verify_result = ($status === 'ok' && $pin_verified) ? 'ok'  : '';
    $verified_at   = ($status === 'ok' && $pin_verified) ? date('Y-m-d H:i:s') : null;

    if ($step_row) {
        db_exec(
            "UPDATE edok_steps SET status=?, user_id=?, user_name=?, user_role=?, decided_at=?, notes=?, verify_method=?, verify_result=?, verified_at=? WHERE id=?",
            [$status, $user_id, $who, $role, date('Y-m-d H:i:s'), $notes, $verify_method, $verify_result, $verified_at, $step_row['id']]
        );
    } else {
        db_insert('edok_steps', [
            'doc_id'        => $id,
            'step_key'      => $step_key,
            'status'        => $status,
            'user_id'       => $user_id,
            'user_name'     => $who,
            'user_role'     => $role,
            'decided_at'    => date('Y-m-d H:i:s'),
            'notes'         => $notes,
            'verify_method' => $verify_method,
            'verify_result' => $verify_result,
            'verified_at'   => $verified_at,
        ]);
    }

    edok_log($id, 'decision', $step_key, $doc['status'], $doc['status'], edok_step_label($step_key, $doc) . ' → ' . $dec_label . ($notes !== '' ? (': ' . $notes) : '') . ($verify_method === 'pin' ? ' (tożsamość zweryfikowana PIN-em)' : ($verify_method === 'pin_session' ? ' (tożsamość: sesja PIN — PIN wpisany wcześniej w tej sesji)' : '')), $doc);

    if ($status === 'odrzucono') {
        db_exec("UPDATE edok_documents SET status='odrzucony', updated_at=datetime('now') WHERE id=?", [$id]);
        edok_log($id, 'status_change', $step_key, $doc['status'], 'odrzucony', 'Dokument odrzucony na etapie: ' . edok_step_label($step_key, $doc), $doc);
        edok_sync_rachunki_umow($id); // rachunek do umowy wraca do poprawy
        return ['status' => 'odrzucony', 'rejected' => true];
    }

    $fresh      = edok_get($id);
    $new_status = edok_is_complete($fresh) ? 'zaakceptowany' : 'w_obiegu';
    db_exec("UPDATE edok_documents SET status=?, updated_at=datetime('now') WHERE id=?", [$new_status, $id]);
    if ($new_status === 'zaakceptowany') {
        $koncowy_opis = ($doc['kierunek'] ?? 'wydatek') === 'przychod'
            ? 'Obieg zakończony — przychód zaakceptowany do ujęcia w ewidencji (5/5 etapów).'
            : 'Obieg zakończony — dokument zaakceptowany do zapłaty i księgowania (5/5 etapów).';
        edok_log($id, 'status_change', '', $doc['status'], 'zaakceptowany', $koncowy_opis, $doc);
        // Faktura zapłacona przed akceptacją przez organizację (albo na podstawie proformy)
        // — od razu „Opłacony”. Zapłacona prywatnie — zostaje do zapłaty jako zwrot kosztów.
        if (!empty($fresh['zaplacono_przed']) && !edok_zaplata_do_zwrotu($fresh) && ($fresh['status_platnosci'] ?: 'nowy') !== 'oplacony') {
            db_exec("UPDATE edok_documents SET status_platnosci='oplacony', updated_at=datetime('now') WHERE id=?", [$id]);
            edok_log($id, 'status_platnosci', '', $fresh['status_platnosci'] ?: 'nowy', 'oplacony',
                'Status płatności: Opłacony — faktura zapłacona przed akceptacją (' . edok_zaplata_opis($fresh) . ').');
        }
        edok_sync_rachunki_umow($id);
        if (edok_zaplata_do_zwrotu($fresh)) {
            edok_log($id, 'status_platnosci', '', $fresh['status_platnosci'] ?: 'nowy', $fresh['status_platnosci'] ?: 'nowy',
                'Do zwrotu kosztów: ' . $fresh['zwrot_osoba'] . ', rachunek ' . edok_nrb_format($fresh['zwrot_rachunek']) . '.');
        }
        // Dokument końcowy (źródło + karta akceptacji) — best-effort, błąd generowania
        // PDF nie może cofnąć już zapisanej akceptacji.
        try {
            edok_generate_final_pdf($id);
        } catch (\Throwable $e) {
            edok_log($id, 'generate_pdf_error', '', 'zaakceptowany', 'zaakceptowany', 'Nie udało się wygenerować dokumentu końcowego: ' . $e->getMessage());
        }
        // Integracja Comarch Betterfly — po finalnej akceptacji zatwierdź powiązaną
        // fakturę sprzedaży (lub oznacz zakup do zapłaty). Best-effort: błąd
        // integracji nie może cofnąć zapisanej akceptacji obiegu.
        try {
            if (is_file(__DIR__ . '/betterfly_invoices.php')) {
                require_once __DIR__ . '/betterfly_invoices.php';
                if (function_exists('betterfly_on_edok_approved')) {
                    betterfly_on_edok_approved($id);
                }
            }
        } catch (\Throwable $e) {
            edok_log($id, 'betterfly_error', '', 'zaakceptowany', 'zaakceptowany', 'Integracja Betterfly: ' . $e->getMessage());
        }
    }
    return ['status' => $new_status, 'rejected' => false];
}

/**
 * „Weryfikuj i podpisz wszystkie etapy” — plan: kolejne etapy od bieżącego, które $user_id
 * może zaakceptować (ma rolę). Zatrzymuje się na pierwszym etapie bez roli. Każda pozycja:
 * ['key', 'label', 'errors' => walidacje blokujące „Tak/OK”]. Etap z błędami kończy plan
 * (dalsze i tak byłyby zablokowane sekwencją).
 */
function edok_sign_all_plan(array $doc, int $user_id): array {
    if (in_array($doc['status'] ?? '', ['zaakceptowany', 'odrzucony', 'wycofany', 'draft'], true)) return [];
    $plan = [];
    foreach (edok_step_order() as $sk) {
        $st = $doc['steps'][$sk]['status'] ?? null;
        if (in_array($st, ['ok', 'uwagi', 'odrzucono'], true)) {
            if ($st === 'ok') continue;
            break;                      // „Z uwagami” / „Odrzucono” — dalej tylko pojedyncza decyzja
        }
        if (!edok_has_role($sk, $user_id)) break;
        $errors = edok_step_validation_errors($doc, $sk);
        $plan[] = ['key' => $sk, 'label' => edok_step_label($sk, $doc), 'errors' => $errors];
        if ($errors) break;
    }
    return $plan;
}

/**
 * Akceptuje („Tak/OK”) po kolei wszystkie etapy z edok_sign_all_plan() — tożsamość
 * weryfikowana JEDNYM PIN-em (Uchwała 5/2026 §1 pkt 4), każdy etap zapisany osobno
 * przez edok_decide_step() z verify_method='pin' (osobne wpisy w historii i na karcie).
 * Przed każdym etapem ponownie: blokada sekwencji, rola, walidacja — na pierwszym
 * problemie przerywa. Zwraca ['signed' => [etykiety], 'stopped' => ?powód, 'error' => ?błąd PIN].
 */
function edok_sign_all(int $doc_id, int $user_id, string $pin, string $notes = ''): array {
    $doc  = edok_get($doc_id);
    $out  = ['signed' => [], 'stopped' => null, 'error' => null];
    $plan = $doc ? edok_sign_all_plan($doc, $user_id) : [];
    if (!$plan) { $out['error'] = 'Brak etapów, które możesz teraz zaakceptować.'; return $out; }
    if ($plan[0]['errors']) { $out['error'] = implode(' ', $plan[0]['errors']); return $out; }

    $use_session = ($pin === '' && edok_pin_session_until($user_id) > 0);
    if (!$use_session) {
        $pin_error = edok_pin_verify_for_decision($user_id, $pin, $doc_id, $plan[0]['key']);
        if ($pin_error !== null) { $out['error'] = $pin_error; return $out; }
    }

    foreach ($plan as $p) {
        $doc = edok_get($doc_id);
        // Dokument zmienił stan w międzyczasie (np. wycofany) — nie kontynuujemy
        if (in_array($doc['status'], ['zaakceptowany', 'odrzucony', 'wycofany', 'draft'], true)) break;
        $st = $doc['steps'][$p['key']]['status'] ?? null;
        if (in_array($st, ['ok', 'uwagi', 'odrzucono'], true)) {
            $out['stopped'] = 'Etap „' . $p['label'] . '” ma już decyzję (podjętą w międzyczasie).';
            break;
        }
        $reason = edok_step_blocked_reason($doc, $p['key'])
            ?? (!edok_has_role($p['key'], $user_id) ? 'Brak uprawnienia do etapu „' . $p['label'] . '”.' : null);
        $errors = $reason ? [] : edok_step_validation_errors($doc, $p['key']);
        if ($reason || $errors) {
            $out['stopped'] = $reason ?? implode(' ', $errors);
            break;
        }
        edok_decide_step($doc, $p['key'], 'ok', $user_id,
            trim($notes . ($notes !== '' ? ' ' : '') . '[Weryfikacja zbiorcza: ' . count($plan) . ' etapy jednym PIN-em]'), true, $use_session ? 'pin_session' : 'pin');
        $out['signed'][] = $p['label'];
    }
    if (count($out['signed']) > 1) {
        edok_log($doc_id, 'sign_all', '', '', '',
            'Weryfikacja i podpis zbiorczy (' . count($out['signed']) . ' etapy, jeden PIN): ' . implode(' → ', $out['signed']) . '.');
    }
    return $out;
}

/** Cofnięcie decyzji (tylko admin/ksiegowy) — resetuje wszystkie etapy, wznawia obieg od etapu 1. */
/** Dokument w obiegu papierowym (rachunek do umowy zatwierdzony na papierze). */
function edok_is_papierowy(?array $doc): bool {
    return $doc !== null && !empty($doc['obieg_papierowy']);
}

/**
 * Obieg papierowy: dokument zatwierdzony na papierze → od razu „Zaakceptowany” (do zapłaty), bez etapów
 * elektronicznych. Wołane przy przekazaniu rachunku (domyślnie) albo przyciskiem na karcie dokumentu
 * w obiegu. Rachunek w rejestrze umowy → „Zaakceptowany”.
 */
function edok_zatwierdz_papierowo(int $doc_id, string $note = ''): void {
    $doc = edok_get($doc_id);
    if (!$doc) throw new RuntimeException('Dokument nie istnieje.');
    if (!in_array($doc['status'], ['draft', 'w_obiegu'], true)) throw new RuntimeException('Na papierowy można przełączyć tylko dokument w obiegu.');
    $u = current_user();
    db_exec("UPDATE edok_documents SET obieg_papierowy = 1, status = 'zaakceptowany', updated_at = datetime('now') WHERE id = ?", [$doc_id]);
    edok_log($doc_id, 'status_change', '', $doc['status'], 'zaakceptowany',
        'Obieg papierowy — dokument zatwierdzony na papierze' . ($note !== '' ? ' (' . $note . ')' : '') . '; potwierdził w systemie: ' . ($u['name'] ?? '—')
        . '. Etapy elektroniczne pominięte, dokument do zapłaty.');
    edok_sync_rachunki_umow($doc_id);
}

function edok_unlock(int $doc_id, string $reason): void {
    $doc = edok_get($doc_id);
    if (!$doc) throw new RuntimeException('Dokument nie istnieje.');
    if (edok_is_papierowy($doc)) throw new RuntimeException('Dokument w obiegu papierowym — decyzje zapadają na papierze. Korekty: administrator w rejestrze rachunków umowy.');
    if (!in_array($doc['status'], ['zaakceptowany', 'odrzucony'], true)) {
        throw new RuntimeException('Cofnięcie jest możliwe tylko dla dokumentu zaakceptowanego lub odrzuconego.');
    }
    db_exec("DELETE FROM edok_steps WHERE doc_id = ?", [$doc_id]);
    db_exec("UPDATE edok_documents SET status='w_obiegu', updated_at=datetime('now') WHERE id=?", [$doc_id]);
    edok_log($doc_id, 'unlock', '', $doc['status'], 'w_obiegu', 'Cofnięto decyzję, obieg wznowiony od etapu 1. Powód: ' . $reason);
    edok_sync_rachunki_umow($doc_id);
}

/** Wycofanie dokumentu przez wnioskodawcę/admina — kończy obieg bez decyzji merytorycznej. */
function edok_withdraw(int $doc_id, string $reason): void {
    $doc = edok_get($doc_id);
    if (!$doc) throw new RuntimeException('Dokument nie istnieje.');
    if (in_array($doc['status'], ['zaakceptowany', 'wycofany'], true)) {
        throw new RuntimeException('Nie można wycofać dokumentu w tym stanie.');
    }
    db_exec("UPDATE edok_documents SET status='wycofany', updated_at=datetime('now') WHERE id=?", [$doc_id]);
    edok_log($doc_id, 'withdraw', '', $doc['status'], 'wycofany', $reason);
    edok_sync_rachunki_umow($doc_id); // rachunek do umowy wraca do poprawy
}

/** Przywrócenie wycofanego dokumentu do obiegu (od etapu 1), np. gdy ta sama faktura wraca przy imporcie. */
function edok_restore_withdrawn(int $doc_id, string $reason): void {
    $doc = edok_get($doc_id);
    if (!$doc) throw new RuntimeException('Dokument nie istnieje.');
    if ($doc['status'] !== 'wycofany') throw new RuntimeException('Przywrócić można tylko dokument wycofany.');
    db_exec("DELETE FROM edok_steps WHERE doc_id = ?", [$doc_id]);
    db_exec("UPDATE edok_documents SET status='w_obiegu', updated_at=datetime('now') WHERE id=?", [$doc_id]);
    edok_log($doc_id, 'restore', '', 'wycofany', 'w_obiegu', 'Przywrócono wycofany dokument do obiegu (od etapu 1). Powód: ' . $reason);
    edok_sync_rachunki_umow($doc_id);
}

// ── Przelewy własne / przesunięcia po rachunkach i klasyfikacjach ─────────────

/** Lista rachunków bankowych organizacji (settings.org_rachunki_bankowe, JSON). */
/** Etykieta rachunku organizacji na listach wyboru: nazwa własna → nazwa właściciela → bank. */
function edok_rachunek_etykieta(array $r): string {
    return trim((string)($r['nazwa_wlasna'] ?? '')) ?: (trim((string)($r['nazwa'] ?? '')) ?: (string)($r['bank'] ?? ''));
}

function edok_rachunki_list(): array {
    return json_decode(org_setting('org_rachunki_bankowe') ?: '[]', true) ?: [];
}

function edok_transfer_add(array $d, int $user_id): int {
    $user = current_user();
    $id = db_insert('edok_transfers', [
        'data_przelewu'          => $d['data_przelewu'],
        'rachunek_z_nrb'         => $d['rachunek_z_nrb'],
        'rachunek_z_nazwa'       => $d['rachunek_z_nazwa'],
        'rachunek_do_nrb'        => $d['rachunek_do_nrb'],
        'rachunek_do_nazwa'      => $d['rachunek_do_nazwa'],
        'kwota'                  => $d['kwota'],
        'waluta'                 => $d['waluta'] ?: 'PLN',
        'rodzaj_dzialalnosci_z'  => $d['rodzaj_dzialalnosci_z'],
        'projekt_z'              => $d['projekt_z'],
        'rodzaj_dzialalnosci_do' => $d['rodzaj_dzialalnosci_do'],
        'projekt_do'             => $d['projekt_do'],
        'uzasadnienie'           => $d['uzasadnienie'],
        'created_by'             => $user_id,
        'creator_name'           => $user['name'] ?? ('uid:' . $user_id),
        'created_at'             => date('Y-m-d H:i:s'),
    ]);
    return $id;
}

function edok_transfer_label_klasyfikacja(string $rodzaj, string $projekt): string {
    if ($rodzaj === '') return '—';
    if ($rodzaj === 'rozrachunek') return 'Rozrachunek (składowa rachunków, nie koszt)';
    $label = EDOK_RODZAJ_DZIALALNOSCI[$rodzaj] ?? $rodzaj;
    if (trim($projekt) === '') return $label;
    // Działanie ze słownika z kodem (modules/edok_dzialania); przy projekcie sam projekt, przy pozostałych rodzaj + subkategoria.
    try { require_once dirname(__DIR__) . '/modules/edok_dzialania/logic/edokDzialania.php'; $projekt = edokDzLabel($projekt, $rodzaj); } catch (\Throwable $e) {}
    return $label . ': ' . $projekt;
}

// ── Helpery UI ────────────────────────────────────────────────────────────────

function edok_status_badge(string $status, ?array $doc = null): string {
    $s = EDOK_STATUSES[$status] ?? ['label' => $status, 'class' => 'secondary'];
    return '<span class="badge bg-' . $s['class'] . '">' . h($doc ? edok_status_label($doc) : $s['label']) . '</span>'
        . (edok_is_papierowy($doc) ? ' <span class="badge bg-light text-dark border" title="Zatwierdzony na papierze — w EdEK tylko ewidencja i płatność"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> papierowy</span>' : '');
}

// ── Karta akceptacji — HTML współdzielony między edok/print.php (przeglądarka) ─
// i edok_generate_final_pdf() (mPDF). Jedno źródło prawdy dla wyglądu karty.

function edok_print_decision_label(?array $step): string {
    if (!$step || !in_array($step['status'], ['ok', 'uwagi', 'odrzucono'], true)) return 'OCZEKUJE';
    return match($step['status']) { 'ok' => 'TAK', 'uwagi' => 'Z UWAGAMI', 'odrzucono' => 'ODRZUCONO', default => $step['status'] };
}

function edok_print_who(?array $step): string {
    if (!$step || !$step['decided_at']) return '—';
    $vm = (string)($step['verify_method'] ?? '');
    $verify = in_array($vm, ['pin', 'pin_session'], true) && ($step['verify_result'] ?? '') === 'ok'
        ? '<br><span style="font-size:8.5px">Tożsamość zweryfikowana: PIN' . ($vm === 'pin_session' ? ' (sesja PIN)' : '') . '</span>' : '';
    return h($step['user_name']) . ($step['user_role'] ? ' (' . h($step['user_role']) . ')' : '')
        . '<br>' . date_pl($step['decided_at']) . ' ' . date('H:i', strtotime($step['decided_at'])) . $verify;
}

/** Styl karty — bez @page/@media print (nieistotne dla mPDF, dodawane osobno w print.php dla przeglądarki). */
function edok_print_css(): string {
    return '
  * { box-sizing: border-box; }
  body { font-family: Arial, Helvetica, sans-serif; color: #000; margin: 0; padding: 14px; background: #fff; font-size: 11px; line-height: 1.3; }
  .sheet { max-width: 700px; margin: 0 auto; }
  h1 { font-size: 13px; margin: 0 0 2px; font-weight: 700; }
  .sub { font-size: 10px; margin-bottom: 8px; }
  h2 { font-size: 10px; text-transform: uppercase; letter-spacing: .3px; margin: 8px 0 2px; border-bottom: 1px solid #000; padding-bottom: 1px; }
  table { width: 100%; border-collapse: collapse; }
  td, th { padding: 2px 4px; vertical-align: top; }
  .head-table td { border: none; padding: 1px 4px; }
  .head-table td.l { width: 15%; }
  .kwoty td { border-top: 1px solid #000; border-bottom: 1px solid #000; font-weight: 700; }
  .kwoty td.lbl { font-weight: 400; width: 12%; }
  .desc { border: 1px solid #000; padding: 3px 5px; margin: 2px 0 4px; min-height: 12px; }
  .steps { border-collapse: collapse; margin-top: 2px; }
  .steps th, .steps td { border: 1px solid #000; font-size: 10px; }
  .steps th { text-transform: uppercase; font-size: 8.5px; font-weight: 700; text-align: left; }
  .steps td.dec { text-align: center; font-weight: 700; white-space: nowrap; }
  .stamp { margin-top: 8px; padding-top: 4px; border-top: 1px solid #000; font-size: 8.5px; line-height: 1.35; }
';
}

/** Fragment HTML karty akceptacji (bez <html>/<head>/<body>) — dla przeglądarki i dla mPDF. */
function edok_print_html(array $doc): string {
    $org = defined('ORG_NAME') ? ORG_NAME : '';
    $jest_przychod = ($doc['kierunek'] ?? 'wydatek') === 'przychod';
    $html = '<div class="sheet">';
    $html .= '<h1>' . h($org ?: 'EdEK') . ' — Karta akceptacji dokumentu' . ($jest_przychod ? ' przychodowego' : '') . '</h1>';
    $html .= '<div class="sub">Dokument <strong>' . h($doc['number']) . '</strong> · '
        . h(EDOK_TYPES[$doc['typ_dokumentu']] ?? $doc['typ_dokumentu']) . ' · nr ' . h($doc['nr_faktury'])
        // Na wydruku bez dopisku „zapłacony przed akceptacją” — to informacja robocza z listy, nie treść karty.
        . ' · status: ' . h(!empty($doc['zaplacono_przed']) && ($doc['status'] ?? '') === 'zaakceptowany' && !edok_zaplata_do_zwrotu($doc) && ($doc['typ_dokumentu'] ?? '') !== 'proforma' ? (EDOK_STATUSES[$doc['status']]['label'] ?? $doc['status']) : edok_status_label($doc)) . '</div>';

    // Adnotacja o sposobie akceptacji — drukowana na stronie po dokumencie źródłowym (np. rachunku).
    if (edok_is_papierowy($doc)) {
        $kto = db_one("SELECT actor_name AS user_name, created_at FROM edok_events WHERE doc_id = ? AND to_status = 'zaakceptowany' ORDER BY id DESC LIMIT 1", [(int)$doc['id']]);
        $html .= '<div class="desc" style="font-weight:700">OBIEG PAPIEROWY — dokument zatwierdzony na papierze. W systemie EdEK ujęty do zapłaty'
            . ($kto ? ' (potwierdził: ' . h(str_starts_with((string)$kto['user_name'], 'uid:') ? 'system (poprawka obiegu)' : (string)$kto['user_name']) . ', ' . date('d.m.Y H:i', strtotime((string)$kto['created_at'])) . ')' : '') . '.</div>';
    } elseif (($doc['status'] ?? '') === 'zaakceptowany') {
        $ost = db_one("SELECT MAX(decided_at) AS t FROM edok_steps WHERE doc_id = ? AND status IN ('ok','uwagi')", [(int)$doc['id']]);
        $html .= '<div class="desc" style="font-weight:700">ZAAKCEPTOWANO ELEKTRONICZNIE w systemie EdEK'
            . (edok_typ_rachunek((string)($doc['typ_dokumentu'] ?? '')) ? ' (eObieg rachunku)' : '')
            . (edok_doc_wlasny($doc) ? ' (akceptacja uproszczona: ' . mb_strtolower(EDOK_TYPES[$doc['typ_dokumentu']]) . ')' : '')
            . (!empty($ost['t']) ? ' — ' . date('d.m.Y H:i', strtotime((string)$ost['t'])) : '')
            . '. Akceptacja wszystkich etapów z weryfikacją tożsamości (PIN / klucz) — wydruk nie wymaga podpisów odręcznych.</div>';
    }

    $html .= '<table class="head-table"><tr><td class="l">' . ($jest_przychod ? 'Kontrahent / darczyńca' : 'Kontrahent') . '</td><td>' . h($doc['kontrahent_nazwa'])
        . '</td><td class="l">NIP</td><td>' . h($doc['kontrahent_nip'] ?: '—') . '</td></tr>'
        . (!empty($doc['zaplacono_przed']) ? '<tr><td class="l">Zapłacono</td><td colspan="3">' . h(edok_zaplata_opis($doc))
            . (($doc['forma_zaplaty'] ?? '') !== EDOK_FORMA_PROFORMA && !empty($doc['dowod_zaplaty_path']) ? ' · dowód zapłaty dołączony' : '') . '</td></tr>' : '')
        . '</table>';

    $html .= '<table class="kwoty"><tr>'
        . (edok_przychod_prosty($doc)
            ? '<td class="lbl">Kwota</td><td>' . h($doc['kwota_brutto'] ?: '—') . ' ' . h($doc['waluta']) . '</td>'
            : '<td class="lbl">Netto</td><td>' . h($doc['kwota_netto'] ?: '—') . '</td>'
            . '<td class="lbl">VAT</td><td>' . h($doc['kwota_vat'] ?: '—') . '</td>'
            . '<td class="lbl">Brutto</td><td>' . h($doc['kwota_brutto'] ?: '—') . ' ' . h($doc['waluta']) . '</td>')
        . '</tr></table>';

    $html .= '<h2>' . ($jest_przychod ? 'Opis przychodu' : 'Opis wydatku') . '</h2><div class="desc">' . (trim($doc['description']) !== '' ? nl2br(h($doc['description'])) : '—') . '</div>';

    if ($jest_przychod) {
        $html .= '<h2>Źródło przychodu</h2><table class="head-table"><tr>'
            . '<td class="l">Źródło</td><td>' . h($doc['zrodlo_przychodu'] ?: '—') . '</td>'
            . '<td class="l">Data wpływu</td><td>' . h($doc['data_wplywu'] ? date_pl($doc['data_wplywu']) : '—') . '</td>'
            . '</tr></table>';
    }

    $html .= '<h2>' . ($jest_przychod ? 'Klasyfikacja przychodu' : 'Dekretacja i alokacja kosztów') . '</h2><table class="head-table"><tr>'
        . '<td class="l">Rodzaj działalności</td><td>' . h(EDOK_RODZAJ_DZIALALNOSCI[$doc['rodzaj_dzialalnosci']] ?? '—') . '</td>'
        . '<td class="l">Projekt / MPK</td><td>' . h($doc['projekt'] ?: $doc['mpk'] ?: '—') . '</td>'
        . '</tr></table>';
    // Podział kwoty na działania i reklasyfikacje (modules/edok_podzial).
    try {
        require_once dirname(__DIR__) . '/modules/edok_podzial/logic/edokPodzial.php';
        if ($pdz = edokPodzialGet((int)$doc['id'])) {
            $html .= '<table class="head-table"><tr><td class="l">Podział kwoty</td><td>' . implode('<br>', array_map(fn($c) => h(edok_transfer_label_klasyfikacja((string)$c['rodzaj'], (string)$c['projekt'])) . ': ' . number_format((float)$c['kwota'], 2, ',', ' '), $pdz)) . '</td></tr></table>';
        }
        if ((int)(db_one("SELECT rozrachunek FROM edok_documents WHERE id = ?", [(int)$doc['id']])['rozrachunek'] ?? 0) === 1) {
            $html .= '<div class="desc" style="margin-top:4px"><strong>Rozrachunek, nie koszt.</strong> ' . edokRozrachunekHtml($doc, false) . '</div>';
        }
        foreach (db_all("SELECT actor_name, created_at, comment FROM edok_events WHERE doc_id = ? AND event_type = 'reklasyfikacja' ORDER BY id", [(int)$doc['id']]) as $rk) {
            $html .= '<div class="desc" style="border:1px solid #a20025;padding:3px 5px;margin-top:4px"><strong>Reklasyfikacja</strong> ' . h(date('d.m.Y H:i', strtotime((string)$rk['created_at']))) . ', ' . h((string)$rk['actor_name']) . ': ' . h(preg_replace('/^REKLASYFIKACJA \\([^)]*\\): /', '', (string)$rk['comment'])) . '</div>';
        }
    } catch (\Throwable $e) {}

    // Przelew / wpłata własna: jedna linia akceptacji uproszczonej zamiast tabeli pięciu etapów.
    $uproszczona = edok_doc_wlasny($doc) && !edok_is_papierowy($doc);
    if ($uproszczona) {
        $ost = null;
        foreach (array_keys(EDOK_STEPS) as $sk) { $s = $doc['steps'][$sk] ?? null; if ($s && in_array($s['status'] ?? '', ['ok', 'uwagi'], true)) $ost = $s; }
        $html .= '<h2>Akceptacja uproszczona</h2><table class="steps"><thead><tr><th style="width:32%">Rodzaj</th><th style="width:14%">Decyzja</th><th style="width:22%">Kto / kiedy</th><th>Opis</th></tr></thead><tbody>'
            . '<tr><td>' . h(EDOK_TYPES[$doc['typ_dokumentu']]) . '</td><td class="dec">' . h($ost ? edok_print_decision_label($ost) : 'w toku') . '</td><td>' . ($ost ? edok_print_who($ost) : '—') . '</td>'
            . '<td>Przeniesienie środków w ramach organizacji: bez kosztu i bez przychodu z działalności. Wszystkie etapy zatwierdzone jedną decyzją z weryfikacją PIN.</td></tr></tbody></table>';
    }
    if (!$uproszczona) $html .= '<h2>Etapy akceptacji</h2><table class="steps"><thead><tr>'
        . '<th style="width:32%">Etap</th><th style="width:14%">Rodzaj akceptacji</th><th style="width:22%">Kto / kiedy</th><th>Opis / uwagi</th>'
        . '</tr></thead><tbody>';
    if (!$uproszczona) foreach (array_keys(EDOK_STEPS) as $sk) {
        $s = $doc['steps'][$sk] ?? null;
        if (edok_is_papierowy($doc)) {
            $html .= '<tr><td>' . h(edok_step_label($sk, $doc)) . '</td><td class="dec">PAPIEROWA</td>'
                . '<td>akceptacja na papierze</td><td>na oryginale dokumentu</td></tr>';
            continue;
        }
        $html .= '<tr><td>' . h(edok_step_label($sk, $doc)) . '</td>'
            . '<td class="dec">' . h(edok_print_decision_label($s)) . '</td>'
            . '<td>' . edok_print_who($s) . '</td>'
            . '<td>' . ($s && trim((string)$s['notes']) !== '' ? nl2br(h($s['notes'])) : '—') . '</td></tr>';
    }
    if (!$uproszczona) $html .= '</tbody></table>';

    // current_user()/sesja web mogą nie istnieć poza kontekstem przeglądarki (np. cron
    // archiwizacji miesięcznej nie ładuje includes/auth.php celowo — patrz
    // cron/edok_monthly_archive.php) — wtedy karta jest oznaczona jako wygenerowana automatycznie.
    $stamp_user = function_exists('current_user') ? current_user() : null;
    $html .= '<div class="stamp">Karta wygenerowana elektronicznie z systemu EdEK dnia ' . date('d.m.Y H:i')
        . ' przez ' . h($stamp_user['name'] ?? 'system (archiwizacja automatyczna)') . '. Identyfikatory osób decydujących, stemple czasowe '
        . 'i historia decyzji zastępują w pełni tradycyjne pieczątki dekretacyjne.</div>';

    $html .= '</div>';
    return $html;
}

// ── Dokument końcowy (źródłowy + karta obiegu) — FPDI (import) + mPDF (karta) ──

/**
 * Dokleja plik źródłowy (ścieżka względna w uploads/) do PDF-a składanego przez FPDI: PDF stronami,
 * obraz całostronicowo, faktura XML (KSeF) jako strona z podsumowaniem danych faktury. DOCX pomijany.
 */
/** Dopiski o KSeF (nagłówek, numer, QR) tylko przy fakturach zakupu; sprzedaż wczytana z pliku XML jest pokazywana bez nich. */
function edok_ksef_show_ksef(array $doc): bool { return ($doc['kierunek'] ?? 'wydatek') !== 'przychod'; }

function edok_fpdi_import_file(\setasign\Fpdi\Fpdi $pdf, string $rel, bool $ksef = true, string $ksef_ref = ''): void {
    $path = $rel !== '' ? UPLOAD_DIR . ltrim($rel, '/') : '';
    if ($path === '' || !is_file($path)) return;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        try {
            $count = $pdf->setSourceFile($path);
            for ($i = 1; $i <= $count; $i++) {
                $tpl  = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($tpl);
                $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl);
            }
        } catch (\Throwable $e) {}
    } elseif (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        $pdf->AddPage('P', 'A4');
        try { $pdf->Image($path, 10, 10, 190); } catch (\Throwable $e) {}
    } elseif ($ext === 'xml') {
        require_once __DIR__ . '/edok_ksef_view.php';
        $html = edok_ksef_visualization_html((string)file_get_contents($path), $ksef_ref, $ksef);
        if ($html === '') return;
        $tmp_dir = rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp';
        if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);
        $mp = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 10, 'margin_bottom' => 10,
                               'default_font' => 'dejavusans', 'tempDir' => $tmp_dir]);
        $mp->SetHTMLFooter('<div style="text-align:right;font-size:7px;color:#444">{PAGENO} z {nbpg}</div>');
        $mp->WriteHTML('<style>' . edok_ksef_css() . '</style>' . $html);
        $xp = $tmp_dir . '/xml_' . bin2hex(random_bytes(4)) . '.pdf';
        $mp->Output($xp, \Mpdf\Output\Destination::FILE);
        try {
            $count = $pdf->setSourceFile($xp);
            for ($i = 1; $i <= $count; $i++) { $pdf->AddPage('P', [210, 297]); $pdf->useTemplate($pdf->importPage($i)); }
        } catch (\Throwable $e) {}
        @unlink($xp);
    }
    // DOCX — nie da się zaimportować jako strony PDF, pomijany.
}

/**
 * Składa jeden PDF z dokumentów EODoK dodanych w miesiącu: dla każdego dokumentu źródło (faktura),
 * dowód zapłaty (jeśli był) i karta akceptacji — jak w dokumencie końcowym. Zapisuje do $dest,
 * zwraca liczbę dokumentów.
 */
function edok_build_monthly_combined(int $year, int $month, string $dest): int {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    require_once __DIR__ . '/fpdf/fpdf.php';
    require_once __DIR__ . '/fpdi/autoload_fpdi.php';
    $rows = db_all(
        "SELECT id FROM edok_documents
         WHERE CAST(SUBSTR(created_at, 6, 2) AS INTEGER) = ? AND CAST(SUBSTR(created_at, 1, 4) AS INTEGER) = ?
         ORDER BY id ASC",
        [$month, $year]
    );
    $tmp_dir = rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp';
    if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);
    $pdf = new \setasign\Fpdi\Fpdi();
    $pdf->SetAutoPageBreak(true, 10);
    $n = 0;
    foreach ($rows as $r) {
        $doc = edok_get((int)$r['id']);
        if (!$doc) continue;
        $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 8, 'margin_bottom' => 8,
            'default_font' => 'dejavusans', 'tempDir' => $tmp_dir]);
        $mpdf->WriteHTML('<style>' . edok_print_css() . '</style>' . edok_print_html($doc));
        $card = $tmp_dir . '/mkarta_' . (int)$doc['id'] . '_' . bin2hex(random_bytes(4)) . '.pdf';
        $mpdf->Output($card, \Mpdf\Output\Destination::FILE);
        edok_fpdi_import_file($pdf, (string)$doc['file_path'], edok_ksef_show_ksef($doc), (string)($doc['ksef_reference'] ?? ''));
        if (!empty($doc['zaplacono_przed'])) edok_fpdi_import_file($pdf, (string)($doc['dowod_zaplaty_path'] ?? ''));
        $cnt = $pdf->setSourceFile($card);
        for ($i = 1; $i <= $cnt; $i++) {
            $tpl = $pdf->importPage($i); $size = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl);
        }
        @unlink($card);
        $n++;
    }
    if ($n) $pdf->Output($dest, 'F');
    return $n;
}

/**
 * Składa jeden PDF: oryginalny dokument źródłowy (PDF-y strona po stronie,
 * albo obraz JPG/PNG na całej stronie; XML/DOCX pomijane — nie da się ich
 * "zaimportować" jako strony) + doklejona karta akceptacji (edok_print_html(),
 * wyrenderowana przez mPDF, doklejona przez FPDI jak zwykły import PDF).
 * Zapisuje do uploads/edok_generated/, rejestruje w edok_generated_pdf.
 * Zwraca względną ścieżkę pliku.
 */
/**
 * Składa PDF „dokument źródłowy + dowód zapłaty + karta akceptacji” do pliku $dest.
 * Wspólne dla dokumentu końcowego (edok_generate_final_pdf) i wydruku na żądanie (edok/print_pdf.php).
 */
function edok_build_source_card_pdf(array $doc, string $dest): void {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    // 1) Karta akceptacji jako osobny PDF (mPDF, z gotowego HTML-a).
    $tmp_dir = rtrim(UPLOAD_DIR, '/') . '/mpdf_tmp';
    if (!is_dir($tmp_dir)) @mkdir($tmp_dir, 0755, true);
    $mpdf = new \Mpdf\Mpdf([
        'mode' => 'utf-8', 'format' => 'A4',
        'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 8, 'margin_bottom' => 8,
        'default_font' => 'dejavusans', 'tempDir' => $tmp_dir,
    ]);
    $mpdf->SetTitle('Karta akceptacji ' . $doc['number']);
    $mpdf->WriteHTML('<style>' . edok_print_css() . '</style>' . edok_print_html($doc));
    $card_path = $tmp_dir . '/karta_' . (int)$doc['id'] . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $mpdf->Output($card_path, \Mpdf\Output\Destination::FILE);

    // 2) Złożenie: źródło (PDF/obraz/XML) + dowód zapłaty + karta (import stron przez FPDI).
    require_once __DIR__ . '/fpdf/fpdf.php';
    require_once __DIR__ . '/fpdi/autoload_fpdi.php';
    $pdf = new \setasign\Fpdi\Fpdi();
    $pdf->SetAutoPageBreak(true, 10);
    edok_fpdi_import_file($pdf, (string)$doc['file_path'], edok_ksef_show_ksef($doc), (string)($doc['ksef_reference'] ?? ''));
    if (!empty($doc['zaplacono_przed'])) edok_fpdi_import_file($pdf, (string)($doc['dowod_zaplaty_path'] ?? ''));
    $card_count = $pdf->setSourceFile($card_path);
    for ($i = 1; $i <= $card_count; $i++) {
        $tpl  = $pdf->importPage($i);
        $size = $pdf->getTemplateSize($tpl);
        $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
        $pdf->useTemplate($tpl);
    }
    @unlink($card_path);
    $pdf->Output($dest, 'F');
}

function edok_generate_final_pdf(int $doc_id): string {
    $doc = edok_get($doc_id);
    if (!$doc) throw new RuntimeException('Dokument nie istnieje.');

    $out_dir = UPLOAD_DIR . 'edok_generated/';
    if (!is_dir($out_dir)) mkdir($out_dir, 0755, true);
    $filename = preg_replace('/[^a-zA-Z0-9_.\-]/', '_', 'final_' . $doc['number'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf');
    $full_path = $out_dir . $filename;
    edok_build_source_card_pdf($doc, $full_path);

    $rel   = 'edok_generated/' . $filename;
    $user  = current_user();
    db_insert('edok_generated_pdf', [
        'doc_id'       => $doc_id,
        'file_path'    => $rel,
        'file_sha256'  => hash_file('sha256', $full_path),
        'file_size'    => filesize($full_path),
        'generated_by' => $user['id'] ?? null,
        'gen_name'     => $user['name'] ?? '',
        'created_at'   => date('Y-m-d H:i:s'),
    ]);

    edok_log($doc_id, 'generate_pdf', '', $doc['status'], $doc['status'], 'Wygenerowano dokument końcowy (źródło + karta akceptacji).');

    return $rel;
}

function edok_latest_generated_pdf(int $doc_id): ?array {
    return db_one("SELECT * FROM edok_generated_pdf WHERE doc_id = ? AND kind = 'final' ORDER BY id DESC LIMIT 1", [$doc_id]);
}

// ── Archiwizacja miesięczna (Uchwała 5/2026 §7) ────────────────────────────────
// Wydruk kart akceptacji wszystkich dokumentów dodanych w danym miesiącu (wg
// created_at — ta sama definicja "miesiąca" co dotychczasowy ręczny przycisk
// w edok/monthly_pdf.php, teraz współdzielona z automatyczną archiwizacją) +
// zestawienie powiązań dokument→karta akceptacji→akceptant.

/** HTML wszystkich kart akceptacji z danego miesiąca (jedna karta = jedna strona, <pagebreak /> między nimi). Współdzielone przez edok/monthly_pdf.php (ręczny przycisk) i edok_build_monthly_pdf_file() (cron). */
function edok_monthly_cards_html(int $year, int $month): array {
    $rows = db_all(
        "SELECT id FROM edok_documents
         WHERE CAST(SUBSTR(created_at, 6, 2) AS INTEGER) = ? AND CAST(SUBSTR(created_at, 1, 4) AS INTEGER) = ?
         ORDER BY id ASC",
        [$month, $year]
    );
    $html = '<style>' . edok_print_css() . '</style>';
    $n = 0;
    foreach ($rows as $r) {
        $doc = edok_get((int)$r['id']);
        if (!$doc) continue;
        if ($n > 0) $html .= '<pagebreak />';
        $html .= edok_print_html($doc);
        $n++;
    }
    return ['html' => $html, 'count' => $n];
}

const EDOK_MONTHS_PL = ['', 'Styczeń', 'Luty', 'Marzec', 'Kwiecień', 'Maj', 'Czerwiec', 'Lipiec', 'Sierpień', 'Wrzesień', 'Październik', 'Listopad', 'Grudzień'];

/** Buduje i zapisuje na dysk PDF kart akceptacji za dany miesiąc. Zwraca ścieżkę względną albo null, gdy brak dokumentów. */
function edok_build_monthly_pdf_file(int $year, int $month): ?string {
    $out_dir = UPLOAD_DIR . 'edok_generated/monthly/';
    if (!is_dir($out_dir)) mkdir($out_dir, 0755, true);
    $filename = sprintf('EdEK_%04d_%02d.pdf', $year, $month);
    // Faktury (źródła) + karty akceptacji — jak w dokumencie końcowym.
    if (edok_build_monthly_combined($year, $month, $out_dir . $filename) === 0) return null;
    return 'edok_generated/monthly/' . $filename;
}

/**
 * Zestawienie powiązań dokument→karta akceptacji→akceptant za dany miesiąc
 * (Uchwała 5/2026 §7 ostatni akapit) — jeden wiersz na (dokument, etap).
 * Kolumny: identyfikator dokumentu źródłowego, identyfikator karty akceptacji,
 * dane akceptanta, etap, status, data i czas akceptacji, numer faktury/numer
 * akceptacji wykorzystany w tytule przelewu. Zapisuje CSV na dysk, zwraca
 * ścieżkę względną albo null, gdy brak dokumentów w tym miesiącu.
 */
function edok_build_monthly_zestawienie_csv(int $year, int $month): ?string {
    $rows = db_all(
        "SELECT d.id AS doc_id, d.number, d.nr_faktury, d.tytul_przelewu,
                s.step_key, s.status AS step_status, s.user_name, s.user_role, s.decided_at, s.verify_method,
                g.id AS karta_id
         FROM edok_documents d
         JOIN edok_steps s ON s.doc_id = d.id
         LEFT JOIN edok_generated_pdf g ON g.doc_id = d.id AND g.kind = 'final'
         WHERE CAST(SUBSTR(d.created_at, 6, 2) AS INTEGER) = ? AND CAST(SUBSTR(d.created_at, 1, 4) AS INTEGER) = ?
         ORDER BY d.id, CASE s.step_key WHEN 'meryt' THEN 1 WHEN 'formal' THEN 2 WHEN 'rachunkowa' THEN 3 WHEN 'dekretacja' THEN 4 WHEN 'zatwierdza' THEN 5 END",
        [$month, $year]
    );
    if (!$rows) return null;

    $out_dir = UPLOAD_DIR . 'edok_generated/monthly/';
    if (!is_dir($out_dir)) mkdir($out_dir, 0755, true);
    $filename = sprintf('zestawienie_%04d_%02d.csv', $year, $month);
    $full_path = $out_dir . $filename;
    $f = fopen($full_path, 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Dokument', 'Karta akceptacji (id)', 'Etap', 'Status etapu', 'Akceptant', 'Metoda weryfikacji', 'Data i czas', 'Nr faktury / nr akceptacji'], ';', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($f, [
            $r['number'],
            $r['karta_id'] ?: '—',
            EDOK_STEPS[$r['step_key']] ?? $r['step_key'],
            $r['step_status'],
            $r['user_name'] . ($r['user_role'] ? ' (' . $r['user_role'] . ')' : ''),
            $r['verify_method'] ?: '—',
            $r['decided_at'] ?: '—',
            $r['nr_faktury'] ?: $r['number'],
        ], ';', '"', '\\');
    }
    fclose($f);
    return 'edok_generated/monthly/' . $filename;
}

/**
 * Orkiestruje archiwizację miesięczną: buduje PDF + zestawienie, zapisuje/
 * aktualizuje wiersz w edok_monthly_archive (jeden na miesiąc — kolejne
 * wywołanie nadpisuje pliki i wiersz, np. przy ręcznym powtórzeniu po
 * uzupełnieniu dokumentów). $user_id = null → wywołanie z crona.
 * Zwraca wiersz edok_monthly_archive albo null, gdy brak dokumentów.
 */
function edok_run_monthly_archive(int $year, int $month, ?int $user_id = null): ?array {
    $pdf_path = edok_build_monthly_pdf_file($year, $month);
    if ($pdf_path === null) return null;
    $csv_path = edok_build_monthly_zestawienie_csv($year, $month);

    $doc_count = (int) (db_one(
        "SELECT COUNT(*) c FROM edok_documents WHERE CAST(SUBSTR(created_at,6,2) AS INTEGER)=? AND CAST(SUBSTR(created_at,1,4) AS INTEGER)=?",
        [$month, $year]
    )['c'] ?? 0);

    $user = $user_id ? db_one("SELECT name FROM users WHERE id = ?", [$user_id]) : null;
    $data = [
        'year'         => $year,
        'month'        => $month,
        'pdf_path'     => $pdf_path,
        'csv_path'     => $csv_path ?: '',
        'doc_count'    => $doc_count,
        'generated_by' => $user_id,
        'gen_name'     => $user_id ? ($user['name'] ?? ('uid:' . $user_id)) : 'cron/edok_monthly_archive.php',
        'generated_at' => date('Y-m-d H:i:s'),
    ];

    $existing = db_one("SELECT id FROM edok_monthly_archive WHERE year = ? AND month = ?", [$year, $month]);
    if ($existing) {
        db_exec(
            "UPDATE edok_monthly_archive SET pdf_path=?, csv_path=?, doc_count=?, generated_by=?, gen_name=?, generated_at=? WHERE id=?",
            [$data['pdf_path'], $data['csv_path'], $data['doc_count'], $data['generated_by'], $data['gen_name'], $data['generated_at'], $existing['id']]
        );
        $id = (int)$existing['id'];
    } else {
        $id = db_insert('edok_monthly_archive', $data);
    }
    return db_one("SELECT * FROM edok_monthly_archive WHERE id = ?", [$id]);
}

// ── Eksport przelewów zbiorczych — iPKO biznes (ELIXIR-O) ─────────────────────
// Wg oficjalnej specyfikacji PKO BP „Struktura pliku wejściowego – iPKO biznes
// – ELIXIR-O": plik CSV BEZ nagłówka/stopki, jeden wiersz = jedno zlecenie,
// pola rozdzielone przecinkiem, wiersze zakończone <CR><LF>, max 5000 rekordów
// w pliku, strona kodowa CP852 albo ISO-8859-2 — bank WPROST ODRADZA UTF-8 i
// Windows-1250 (błędy Ą/Ć/Ę/Ł/Ń/Ó/Ś/Ź/Ż). Znak "," rozdziela pola, znak "|"
// rozdziela WIERSZE WEWNĄTRZ pola złożonego (nazwa/adres/tytuł — patrz
// edok_ipko_name_address_field()) — żaden z tych znaków nie może występować
// w treści samego pola (edok_ipko_sanitize() je usuwa). To dokładnie dlatego
// edok_generate_tytul_przelewu() (Faza B) nie używa już "|" jako separatora
// w tytule przelewu — ten sam znak jest zastrzeżony przez format importu banku.
//
// UWAGA: to generator PLIKU IMPORTU, nie zlecenie płatności — wygenerowany
// plik trzeba samodzielnie zaimportować i zweryfikować w iPKO biznes przed
// skierowaniem do realizacji. Adres kontrahenta nie jest przechowywany
// w EODoK, więc pole nazwy/adresu kontrahenta zawiera samą nazwę. Przykłady
// w oficjalnym dokumencie PKO nie pokazują pól w cudzysłowach mimo że opis
// tekstowy specyfikacji tego wymaga — ten eksporter podąża za przykładami
// (bez cudzysłowów), bo to one odzwierciedlają format faktycznie akceptowany
// przez system banku.

/** Dzieli tekst na $max_lines wierszy po maksymalnie $len znaków (pola nazwa/adres/tytuł w Elixir-O). */
function edok_ipko_wrap_lines(string $text, int $len, int $max_lines): array {
    $text = preg_replace('/\s+/', ' ', trim($text));
    $lines = [];
    while ($text !== '' && count($lines) < $max_lines) {
        $lines[] = mb_substr($text, 0, $len);
        $text = mb_substr($text, $len);
    }
    while (count($lines) < $max_lines) $lines[] = '';
    return $lines;
}

/** Usuwa znaki zastrzeżone dla struktury pliku Elixir-O (",", "|", cudzysłów) z treści pola. */
function edok_ipko_sanitize(string $s): string {
    return str_replace([',', '|', '"'], [' ', '/', "'"], $s);
}

/**
 * Pole 12 ELIXIR-O (szczegóły płatności, 4×35 znaków złączone "|"). Zwykle tytuł przelewu
 * zawijany co 35 znaków; przelew podatkowy podaje gotowe wiersze w '_tytul_linie'
 * (/TI/…/OKR/… | /SFP/… | /TXT/…), żeby żaden znacznik nie został rozcięty między wierszami.
 */
function edok_elixir_tytul(array $doc, bool $z_akc = true): string {
    if (!empty($doc['_tytul_linie'])) {
        $l = array_map(fn($x) => mb_substr(edok_ipko_sanitize((string)$x), 0, 35), array_slice(array_values((array)$doc['_tytul_linie']), 0, 4));
        return implode('|', array_pad($l, 4, ''));
    }
    return implode('|', edok_ipko_wrap_lines(edok_ipko_sanitize(edok_generate_tytul_przelewu($doc, $z_akc)), 35, 4));
}

/**
 * Czy numer akceptacji (EODoK) mieści się w całości w referencji przelewu — wtedy pliki dla
 * PKO BP pomijają „AKC: …” w tytule. Gdy numer nie mieści się w limicie pola referencji albo
 * traci znaki przy oczyszczaniu, zostaje w tytule, żeby nie zgubić go z przelewu.
 */
function edok_akc_w_referencji(array $doc, string $referencja): bool {
    $numer = trim((string)($doc['number'] ?? ''));
    return $numer !== '' && $referencja === $numer;
}

/** Pole 15 ELIXIR-O (klasyfikacja polecenia): 51 = przelew zwykły, 71 = przelew do urzędu skarbowego ('_kod'). */
function edok_elixir_kod(array $doc): string {
    return ($doc['_kod'] ?? '') === '71' ? '71' : '51';
}

/**
 * Pole "nazwa i adres" (4*35 znaków, wiersze 1-2 = nazwa, 3-4 = adres, złączone "|").
 * Tabela pól w oficjalnym PDF PKO opisowo podaje separator "?", ale rzeczywiste
 * przykłady pliku w tym samym dokumencie (sekcja 3.2, zweryfikowane wizualnie
 * na renderze strony — pdftotext w tabeli myli "|" z "?") konsekwentnie używają
 * "|" — zgodnie też z ogólną zasadą z sekcji 2 dokumentu ("do oddzielenia
 * wykorzystywany jest znak pionowej kreski"). Ten eksporter podąża za
 * przykładami/zasadą ogólną, nie za opisem tabeli pól.
 */
function edok_ipko_name_address_field(string $nazwa, string $adres): string {
    return implode('|', array_merge(
        edok_ipko_wrap_lines(edok_ipko_sanitize($nazwa), 35, 2),
        edok_ipko_wrap_lines(edok_ipko_sanitize($adres), 35, 2)
    ));
}

/**
 * Pary NIP + rachunek z dokumentów do eksportu, których nikt jeszcze nie
 * potwierdził — pierwszy przelew do kontrahenta albo NOWY rachunek znanego
 * kontrahenta (typowy scenariusz podmiany rachunku na fakturze).
 * Zwraca [klucz => [nip, nrb, nazwa, known_nip, docs[]]]; dokumenty bez
 * 26-cyfrowego rachunku pomija (i tak nie trafią do pliku).
 */
function edok_ipko_unverified_pairs(array $docs): array {
    $out = [];
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek') continue;
        $nrb = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb) !== 26) continue;
        $nip = preg_replace('/\D/', '', (string)($doc['kontrahent_nip'] ?? ''));
        $key = $nip . ':' . $nrb;
        if (!isset($out[$key])) {
            if (db_one("SELECT id FROM edok_kontrahent_verified WHERE nip = ? AND nrb = ?", [$nip, $nrb])) continue;
            $out[$key] = [
                'nip'       => $nip,
                'nrb'       => $nrb,
                'nazwa'     => (string)($doc['kontrahent_nazwa'] ?? ''),
                'known_nip' => $nip !== '' && (bool) db_one("SELECT id FROM edok_kontrahent_verified WHERE nip = ?", [$nip]),
                'docs'      => [],
            ];
        }
        $out[$key]['docs'][] = (string)($doc['number'] ?? ('#' . $doc['id']));
    }
    return $out;
}

/** Zapisuje potwierdzenie poprawności pary NIP + rachunek. */
function edok_kontrahent_verify(string $nip, string $nrb, string $nazwa): void {
    $user = current_user();
    db_exec(
        "INSERT OR IGNORE INTO edok_kontrahent_verified (nip, nrb, kontrahent_nazwa, verified_by, verifier_name, verified_at) VALUES (?, ?, ?, ?, ?, ?)",
        [preg_replace('/\D/', '', $nip), preg_replace('/\D/', '', $nrb), $nazwa, (int)($user['id'] ?? 0) ?: null, $user['name'] ?? '', date('Y-m-d H:i:s')]
    );
}

/** Formatuje NRB w grupach 2+4×6 (czytelne do porównania z fakturą). */
function edok_nrb_format(string $nrb): string {
    $d = preg_replace('/\D/', '', $nrb);
    return strlen($d) === 26 ? substr($d, 0, 2) . ' ' . trim(chunk_split(substr($d, 2), 4, ' ')) : $nrb;
}

/**
 * Generuje plik przelewów zbiorczych ELIXIR-O dla podanych dokumentów EODoK
 * (tylko kierunek=wydatek — przychody nie generują wychodzącej płatności;
 * dokumenty bez prawidłowego 26-cyfrowego rachunku kontrahenta są pomijane).
 * $rachunek_zlecen_nrb — NRB rachunku organizacji, z którego mają pójść
 * przelewy (musi występować na liście edok_rachunki_list(), żeby dociągnąć
 * nazwę/adres nadawcy zapisane przy tym rachunku).
 * Zwraca gotowy content pliku w ISO-8859-2 (do zapisu/pobrania jako .txt).
 */
function edok_ipko_biznes_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $bank_z = substr($nrb_z, 2, 8);

    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : '');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');

    $rows = [];
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue; // brak/nieprawidłowy rachunek kontrahenta — nie da się ułożyć wiersza

        // Data realizacji i tytuł przelewu liczone na bieżąco w momencie eksportu
        // (nie z zapisanych w dokumencie termin_platnosci/tytul_przelewu, które mogą
        // być nieaktualne, np. gdy dokument czekał w Preliminarzu kilka dni) — tak
        // samo jak przy generowaniu/odświeżaniu tytułu przy nadawaniu do zapłaty.
        $data_fmt     = str_replace('-', '', date('Y-m-d'));
        $kwota_groszy = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        $bank_k       = substr($nrb_k, 2, 8);
        // Referencja własna zleceniodawcy: max 16 znaków, bez polskich liter/znaków specjalnych poza / - ? : ( ) . , ' + spacja.
        // To w niej jest numer akceptacji (EODoK) — tytuł przelewu już go nie powtarza („AKC: …”).
        $referencja   = mb_substr(preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', '', (string)($doc['number'] ?? '')), 0, 16);
        $tytul        = edok_elixir_tytul($doc, !edok_akc_w_referencji($doc, $referencja));

        $fields = [
            '110', $data_fmt, (string)$kwota_groszy, $bank_z, '0',
            $nrb_z, $nrb_k,
            edok_ipko_name_address_field($nazwa_zlec, $adres_zlec),
            edok_ipko_name_address_field((string)($doc['kontrahent_nazwa'] ?? ''), ''),
            '0', $bank_k,
            $tytul,
            '', '',
            edok_elixir_kod($doc),
        ];
        // Pole 16 (referencja) pojawia się w przykładach TYLKO gdy ma wartość —
        // bez referencji wiersz kończy się od razu po polu 15 ("51"), bez
        // dodatkowego pustego przecinka na końcu.
        if ($referencja !== '') $fields[] = $referencja;
        $rows[] = implode(',', $fields);
    }

    $content = $rows ? implode("\r\n", $rows) . "\r\n" : '';
    $encoded = @iconv('UTF-8', 'ISO-8859-2//TRANSLIT', $content);
    return edok_ipko_suma_dopisz($encoded !== false ? $encoded : $content);
}

/** Algorytm sumy kontrolnej w plikach iPKO biznes (ustawienie organizacji „edok_ipko_suma”). */
const EDOK_IPKO_SUMA_ALGO = [
    ''     => 'Bez sumy kontrolnej',
    'sha1' => 'SHA1',
    'md5'  => 'MD5',
];

function edok_ipko_suma_algo(): string {
    $a = (string) org_setting('edok_ipko_suma');
    return isset(EDOK_IPKO_SUMA_ALGO[$a]) ? $a : '';
}

/**
 * Dopisuje ostatnią linię z sumą kontrolną pliku — wymagana, gdy w iPKO biznes włączono
 * „Weryfikację sumy kontrolnej importowanych plików” (Zarządzanie dostępem; bez niej import
 * kończy się błędem „plik nie został podpisany właściwym algorytmem”). Wg Przewodnika
 * Administratora iPKO: suma SHA1 albo MD5, dołączona jako ostatnia linia. Liczona z bajtów
 * pliku (już w ISO-8859-2) sprzed tej linii, łącznie z CRLF ostatniego rekordu; zapis
 * szesnastkowy małymi literami, bez CRLF na końcu. Pusty plik zostaje pusty.
 * Format potwierdzony importem w iPKO biznes FEER 2026-11-12 (SHA1; warianty z wielkimi literami,
 * CRLF po sumie i sumą bez ostatniego CRLF nie były potrzebne).
 */
function edok_ipko_suma_dopisz(string $bytes, ?string $algo = null): string {
    $algo ??= edok_ipko_suma_algo();
    if ($algo === '' || $bytes === '') return $bytes;
    return $bytes . hash($algo, $bytes);
}

/**
 * Eksport przelewów zbiorczych — Bank Millennium (Millenet), format ELIXIR-O.
 * Wg oficjalnej specyfikacji „Opis formatu pliku płatności krajowych do
 * importu w systemie Millenet" (wer. 2020-08-14): plik CSV bez nagłówka/
 * stopki, CRLF, pola rozdzielone przecinkiem, ale — inaczej niż w pliku iPKO
 * biznes (edok_ipko_biznes_export()) — WYBRANE pola ("Pole w „ "" w
 * specyfikacji: rachunki, nazwa/adres, tytuł, kod klasyfikacji, adnotacje)
 * muszą być w cudzysłowach; potwierdzone wprost oficjalnym przykładem w
 * dokumencie. To realna różnica między bankami we wspólnym standardzie
 * ELIXIR-O (Rada Bankowości Elektronicznej) — obie funkcje są osobno
 * zweryfikowane wobec swoich oficjalnych przykładów, nie kopiują się
 * bezkrytycznie. Podpola łączone "|", jak w iPKO biznes. Millennium wprost
 * akceptuje też UTF-8 (obok CP852/CP1250/ISO-8859-2) — bez wymuszonej
 * konwersji kodowania, w przeciwieństwie do PKO.
 */
function edok_millenet_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $bank_z = substr($nrb_z, 2, 8);

    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : '');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');
    $q = fn(string $s): string => '"' . $s . '"';

    $rows = [];
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue;

        // Data realizacji i tytuł przelewu liczone na bieżąco w momencie eksportu — patrz komentarz w edok_ipko_biznes_export().
        $data_fmt     = str_replace('-', '', date('Y-m-d'));
        $kwota_groszy = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        $bank_k       = substr($nrb_k, 2, 8);
        $tytul        = edok_elixir_tytul($doc);
        // Adnotacje: kod rekoncyliacyjny do 16 znaków, umieszczony między "$$$...$$$" (§3.1 pozycja 16).
        $referencja = mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string)($doc['number'] ?? '')), 0, 16);
        $adnotacje  = $referencja !== '' ? '$$$' . $referencja . '$$$' : '';

        $fields = [
            '110', $data_fmt, (string)$kwota_groszy, $bank_z, '0',
            $q($nrb_z), $q($nrb_k),
            $q(edok_ipko_name_address_field($nazwa_zlec, $adres_zlec)),
            $q(edok_ipko_name_address_field((string)($doc['kontrahent_nazwa'] ?? ''), '')),
            '0', $bank_k,
            $q($tytul),
            $q(''), $q(''),
            $q(edok_elixir_kod($doc)),
            $q($adnotacje),
        ];
        $rows[] = implode(',', $fields);
    }

    return $rows ? implode("\r\n", $rows) . "\r\n" : '';
}

/**
 * Uniwersalny plik przelewów ELIXIR-O (standard KIR / Rady Bankowości
 * Elektronicznej) dla banków bez dedykowanej funkcji — typowy układ
 * akceptowany m.in. przez mBank, ING, Santander, Pekao: 16 pól, pola
 * tekstowe (rachunki, nazwa/adres, tytuł, klasyfikacja, referencja)
 * w cudzysłowach, podpola łączone "|", CRLF, kodowanie Windows-1250.
 * Różni się od edok_millenet_export() tylko referencją (zwykły tekst zamiast
 * "$$$...$$$") i kodowaniem.
 */
function edok_elixir_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $bank_z = substr($nrb_z, 2, 8);

    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : '');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');
    $q = fn(string $s): string => '"' . str_replace('"', '', $s) . '"';

    $rows = [];
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue;

        // Data realizacji i tytuł przelewu liczone na bieżąco w momencie eksportu — patrz komentarz w edok_ipko_biznes_export().
        $data_fmt     = date('Ymd');
        $kwota_groszy = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        $tytul        = edok_elixir_tytul($doc);
        $referencja   = mb_substr(preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', '', (string)($doc['number'] ?? '')), 0, 16);

        $rows[] = implode(',', [
            '110', $data_fmt, (string)$kwota_groszy, $bank_z, '0',
            $q($nrb_z), $q($nrb_k),
            $q(edok_ipko_name_address_field($nazwa_zlec, $adres_zlec)),
            $q(edok_ipko_name_address_field((string)($doc['kontrahent_nazwa'] ?? ''), '')),
            '0', substr($nrb_k, 2, 8),
            $q($tytul),
            $q(''), $q(''),
            $q(edok_elixir_kod($doc)),
            $q($referencja),
        ]);
    }

    $content = $rows ? implode("\r\n", $rows) . "\r\n" : '';
    $encoded = @iconv('UTF-8', 'CP1250//TRANSLIT', $content);
    return $encoded !== false ? $encoded : $content;
}

/**
 * Eksport przelewów krajowych w PLN do XML ISO 20022 — komunikat pain.001.001.03 (Customer Credit Transfer
 * Initiation), jeden PmtInf z rachunku zleceniodawcy. Dokumenty w innej walucie niż PLN i bez poprawnego
 * NRB kontrahenta są pomijane (jak w pozostałych formatach). Tytuł jak w ELIXIR-O (max 140 znaków wg pain.001).
 * Uwaga: przelewy z mechanizmem podzielonej płatności (MPP) wymagają w bankowości oznaczenia ręcznie — plik
 * tego nie koduje (wymagałoby rozszerzenia specyficznego dla banku).
 */
function edok_iso20022_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : 'Zleceniodawca');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');
    // Tekst do XML: bez znaków sterujących, przycięty do limitu pola.
    $t = fn(string $s, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/u', '', preg_replace('/\s+/u', ' ', $s))), 0, $max);

    $tx = []; $sum = 0;
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek' || strtoupper((string)($doc['waluta'] ?: 'PLN')) !== 'PLN') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue;
        $kwota = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        if ($kwota <= 0) continue;
        $sum += $kwota;
        $tx[] = ['nazwa' => $t((string)($doc['kontrahent_nazwa'] ?? ''), 70) ?: 'Odbiorca', 'nrb' => $nrb_k, 'kwota' => $kwota,
                 'tytul' => $t(edok_generate_tytul_przelewu($doc), 140),
                 'ref' => preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', '', (string)($doc['number'] ?? '')) ?: 'NOTPROVIDED'];
    }
    if (!$tx) return '';

    $fmt = fn(int $g): string => sprintf('%d.%02d', intdiv($g, 100), $g % 100);
    $w = new XMLWriter();
    $w->openMemory(); $w->setIndent(true); $w->setIndentString('  ');
    $w->startDocument('1.0', 'UTF-8');
    $w->startElementNs(null, 'Document', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03');
    $w->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
    $w->startElement('CstmrCdtTrfInitn');
      $msg = 'EDOK' . date('YmdHis') . bin2hex(random_bytes(2));
      $w->startElement('GrpHdr');
        $w->writeElement('MsgId', $msg); $w->writeElement('CreDtTm', date('Y-m-d\TH:i:s'));
        $w->writeElement('NbOfTxs', (string)count($tx)); $w->writeElement('CtrlSum', $fmt($sum));
        $w->startElement('InitgPty'); $w->writeElement('Nm', $t($nazwa_zlec, 70)); $w->endElement();
      $w->endElement();
      $w->startElement('PmtInf');
        $w->writeElement('PmtInfId', ($paczka = edok_paczka_tytul($docs)) !== '' ? $t($paczka, 35) : $msg . '-1'); $w->writeElement('PmtMtd', 'TRF'); $w->writeElement('BtchBookg', 'true');
        $w->writeElement('NbOfTxs', (string)count($tx)); $w->writeElement('CtrlSum', $fmt($sum));
        $w->writeElement('ReqdExctnDt', date('Y-m-d'));
        $w->startElement('Dbtr'); $w->writeElement('Nm', $t($nazwa_zlec, 70));
          if (trim($adres_zlec) !== '') { $w->startElement('PstlAdr'); $w->writeElement('Ctry', 'PL'); $w->writeElement('AdrLine', $t($adres_zlec, 70)); $w->endElement(); }
        $w->endElement();
        $w->startElement('DbtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $nrb_z); $w->endElement(); $w->writeElement('Ccy', 'PLN'); $w->endElement();
        $w->startElement('DbtrAgt'); $w->startElement('FinInstnId'); $w->startElement('Othr'); $w->writeElement('Id', 'NOTPROVIDED'); $w->endElement(); $w->endElement(); $w->endElement();
        $w->writeElement('ChrgBr', 'SLEV');
        foreach ($tx as $i => $x) {
            $w->startElement('CdtTrfTxInf');
              $w->startElement('PmtId'); $w->writeElement('InstrId', $msg . '-' . ($i + 1)); $w->writeElement('EndToEndId', mb_substr($x['ref'], 0, 35)); $w->endElement();
              $w->startElement('Amt'); $w->startElement('InstdAmt'); $w->writeAttribute('Ccy', 'PLN'); $w->text($fmt($x['kwota'])); $w->endElement(); $w->endElement();
              $w->startElement('Cdtr'); $w->writeElement('Nm', $x['nazwa']); $w->endElement();
              $w->startElement('CdtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $x['nrb']); $w->endElement(); $w->endElement();
              if ($x['tytul'] !== '') { $w->startElement('RmtInf'); $w->writeElement('Ustrd', $x['tytul']); $w->endElement(); }
            $w->endElement();
        }
      $w->endElement();
    $w->endElement();
    $w->endElement();
    $w->endDocument();
    return $w->outputMemory();
}

/**
 * Eksport przelewów do XML ISO 20022 wg specyfikacji importu Millenet dla Przedsiębiorstw
 * („Specyfikacja importu zleceń w formacie XML”, pain.001.001.03 + rozszerzenia BmOptions*):
 * DbtrAgt z ClrSysId=PLKNR i numerem rozliczeniowym banku, kanał STAN, Purp/Prtry=PLKR,
 * identyfikator banku beneficjenta (8 cyfr z NRB), EndToEndId do 16 znaków, NIP odbiorcy do
 * sprawdzenia na Białej Liście (Strd/Invcr). Dokumenty z flagą MPP i kwotą VAT idą jako przelew
 * z podzieloną płatnością (Purp=SPKR, tytuł ze słowami /VAT/…/IDC/…/INV/…/TXT/…).
 * Import bez przekazania do autoryzacji — zlecenia lądują jako wersje robocze w folderze.
 * Pomija dokumenty w walucie innej niż PLN i bez poprawnego NRB kontrahenta.
 */
function edok_millennium_iso20022_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : 'Zleceniodawca');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');
    $t = fn(string $s, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/u', '', preg_replace('/\s+/u', ' ', $s))), 0, $max);
    $fmt = fn(int $g): string => sprintf('%d.%02d', intdiv($g, 100), $g % 100);

    $tx = []; $sum = 0;
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek' || strtoupper((string)($doc['waluta'] ?: 'PLN')) !== 'PLN') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue;
        $kwota = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        if ($kwota <= 0) continue;
        $nip = preg_replace('/\D/', '', (string)($doc['kontrahent_nip'] ?? ''));
        $vat = (int) round(abs(_edok_kwota_float((string)($doc['kwota_vat'] ?? '0'))) * 100);
        $mpp = !empty($doc['wymaga_mpp']) && $vat >= 1 && $vat <= $kwota && strlen($nip) === 10 && trim((string)($doc['nr_faktury'] ?? '')) !== '';
        if ($mpp) {
            // Płatność podzielona: /VAT/kwota,gr/IDC/NIP/INV/nr faktury/TXT/opis (kolejność obowiązkowa, ≤140 znaków).
            $tytul = '/VAT/' . intdiv($vat, 100) . ',' . sprintf('%02d', $vat % 100) . '/IDC/' . $nip . '/INV/' . $t((string)$doc['nr_faktury'], 35) . '/TXT/' . $t((string)($doc['number'] ?? ''), 33);
            $tytul = mb_substr($tytul, 0, 140);
        } else {
            $tytul = $t(edok_generate_tytul_przelewu($doc), 140);
        }
        $sum += $kwota;
        $tx[] = ['nazwa' => $t((string)($doc['kontrahent_nazwa'] ?? ''), 70) ?: 'Odbiorca', 'nrb' => $nrb_k, 'kwota' => $kwota, 'tytul' => $tytul ?: 'Przelew',
                 'ref' => mb_substr(preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', '', (string)($doc['number'] ?? '')), 0, 16) ?: 'NOTPROVIDED',
                 'nip' => (!$mpp && strlen($nip) === 10) ? $nip : '', 'mpp' => $mpp];
    }
    if (!$tx) return '';

    $today = date('Y-m-d');
    $msg = mb_substr('EDOK' . date('YmdHis') . bin2hex(random_bytes(2)), 0, 35);
    $w = new XMLWriter();
    $w->openMemory(); $w->setIndent(true); $w->setIndentString('  ');
    $w->startDocument('1.0', 'UTF-8');
    $w->startElementNs(null, 'Document', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.03');
    $w->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
    $w->startElement('CstmrCdtTrfInitn');
      $w->startElement('GrpHdr');
        $w->writeElement('MsgId', $msg); $w->writeElement('CreDtTm', date('Y-m-d\TH:i:s'));
        $w->writeElement('NbOfTxs', (string)count($tx)); $w->writeElement('CtrlSum', $fmt($sum));
        $w->startElement('InitgPty'); $w->writeElement('Nm', $t($nazwa_zlec, 140)); $w->endElement();
        $w->startElement('BmOptionsFile'); $w->writeElement('ExecutionDate', $today); $w->endElement();
      $w->endElement();
      $w->startElement('PmtInf');
        $w->writeElement('PmtInfId', ($paczka = edok_paczka_tytul($docs)) !== '' ? $t($paczka, 45) : $t('EODoK ' . $today, 45)); // nazwa folderu w Millenet
        $w->writeElement('PmtMtd', 'TRF');
        $w->writeElement('ReqdExctnDt', $today);
        $w->startElement('Dbtr'); $w->writeElement('Nm', $t($nazwa_zlec, 78));
          if (trim($adres_zlec) !== '') { $w->startElement('PstlAdr'); $w->writeElement('Ctry', 'PL'); $w->writeElement('AdrLine', $t($adres_zlec, 35)); $w->endElement(); }
        $w->endElement();
        $w->startElement('DbtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $nrb_z); $w->endElement(); $w->endElement();
        $w->startElement('DbtrAgt'); $w->startElement('FinInstnId'); $w->startElement('ClrSysMmbId');
          $w->startElement('ClrSysId'); $w->writeElement('Cd', 'PLKNR'); $w->endElement();
          $w->writeElement('MmbId', substr($nrb_z, 2, 8));
        $w->endElement(); $w->endElement(); $w->endElement();
        foreach ($tx as $x) {
            $w->startElement('CdtTrfTxInf');
              $w->startElement('PmtId'); $w->writeElement('EndToEndId', $x['ref']); $w->endElement();
              $w->startElement('PmtTpInf'); $w->startElement('SvcLvl'); $w->writeElement('Cd', 'STAN'); $w->endElement(); $w->endElement();
              $w->startElement('Amt'); $w->startElement('InstdAmt'); $w->writeAttribute('Ccy', 'PLN'); $w->text($fmt($x['kwota'])); $w->endElement(); $w->endElement();
              $w->startElement('CdtrAgt'); $w->startElement('FinInstnId'); $w->startElement('ClrSysMmbId'); $w->writeElement('MmbId', substr($x['nrb'], 2, 8)); $w->endElement(); $w->endElement(); $w->endElement();
              $w->startElement('Cdtr'); $w->writeElement('Nm', $x['nazwa']); $w->endElement();
              $w->startElement('CdtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $x['nrb']); $w->endElement(); $w->endElement();
              $w->startElement('Purp'); $w->writeElement('Prtry', $x['mpp'] ? 'SPKR' : 'PLKR'); $w->endElement();
              $w->startElement('RmtInf'); $w->writeElement('Ustrd', $x['tytul']);
                if ($x['nip'] !== '') { // NIP odbiorcy → sprawdzenie rachunku na Białej Liście podczas importu
                    $w->startElement('Strd'); $w->startElement('Invcr'); $w->startElement('Id'); $w->startElement('OrgId'); $w->startElement('Othr'); $w->writeElement('Id', $x['nip']);
                    $w->endElement(); $w->endElement(); $w->endElement(); $w->endElement(); $w->endElement();
                }
              $w->endElement();
            $w->endElement();
        }
      $w->endElement();
    $w->endElement();
    $w->endElement();
    $w->endDocument();
    return $w->outputMemory();
}

/**
 * Rozbija polski adres „ul. Przykładowa 28/18, 33-300 Nowy Sącz” na pola strukturalne ISO 20022
 * (StrtNm, BldgNb, PstCd, TwnNm). Zwraca [] gdy adres nie pasuje do wzorca — wtedy używamy AdrLine.
 */
function edok_iso_split_address(string $adres): array {
    if (!preg_match('/^\s*(.+?)\s+(\d+[A-Za-z]?(?:\/\d+[A-Za-z]?)?)\s*,\s*(\d{2}-\d{3})\s+(.+?)\s*$/u', $adres, $m)) return [];
    return ['StrtNm' => mb_substr($m[1], 0, 70), 'BldgNb' => mb_substr($m[2], 0, 16), 'PstCd' => $m[3], 'TwnNm' => mb_substr($m[4], 0, 35)];
}

/**
 * Eksport przelewów krajowych PLN do XML ISO 20022 pain.001.001.09 — format zalecany przez PKO BP
 * dla importu w iPKO biznes (pain.001.001.07 i starsze są wygaszane). Różnice względem .03:
 * ReqdExctnDt/Dt, adres strukturalny (StrtNm/BldgNb/PstCd/TwnNm/Ctry), unikalny InstrId (1–35 znaków,
 * potrzebny do zapytań o status transakcji). Dbtr Agt bez BIC (Othr/NOTPROVIDED), ChrgBr SLEV.
 * UWAGA: pełna specyfikacja iPKO leży za logowaniem (Pomoc → Przewodniki) — plik jest zgodny ze standardem
 * ISO 20022 i tym, co PKO publikuje; szczegóły specyficzne dla banku trzeba potwierdzić próbnym importem.
 */
function edok_ipko_iso20022_export(array $docs, string $rachunek_zlecen_nrb): string {
    $nrb_z = preg_replace('/\D/', '', $rachunek_zlecen_nrb);
    if (strlen($nrb_z) !== 26) throw new RuntimeException('Rachunek zleceniodawcy musi mieć 26 cyfr (NRB).');
    $konto = null;
    foreach (edok_rachunki_list() as $r) if (preg_replace('/\D/', '', (string) $r['nrb']) === $nrb_z) { $konto = $r; break; }
    $nazwa_zlec = (($konto['nazwa'] ?? '') !== '') ? $konto['nazwa'] : (defined('ORG_NAME') ? ORG_NAME : 'Zleceniodawca');
    $adres_zlec = (($konto['adres'] ?? '') !== '') ? $konto['adres'] : (string) org_setting('org_adres');
    $t = fn(string $s, int $max): string => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/u', '', preg_replace('/\s+/u', ' ', $s))), 0, $max);
    $fmt = fn(int $g): string => sprintf('%d.%02d', intdiv($g, 100), $g % 100);

    $tx = []; $sum = 0;
    foreach ($docs as $doc) {
        if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek' || strtoupper((string)($doc['waluta'] ?: 'PLN')) !== 'PLN') continue;
        $nrb_k = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
        if (strlen($nrb_k) !== 26) continue;
        $kwota = (int) round(_edok_kwota_float((string)($doc['kwota_brutto'] ?? '0')) * 100);
        if ($kwota <= 0) continue;
        $sum += $kwota;
        $num = preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', '', (string)($doc['number'] ?? ''));
        // EndToEndId = „Referencje własne” w iPKO biznes — tam jest numer akceptacji, tytuł go nie powtarza.
        $e2e = mb_substr($num, 0, 35);
        $tx[] = ['nazwa' => $t((string)($doc['kontrahent_nazwa'] ?? ''), 70) ?: 'Odbiorca', 'nrb' => $nrb_k, 'kwota' => $kwota,
                 'tytul' => $t(edok_generate_tytul_przelewu($doc, !edok_akc_w_referencji($doc, $e2e)), 140), 'e2e' => $e2e ?: 'NOTPROVIDED',
                 'instr' => mb_substr(($num !== '' ? $num : 'DOC' . (int)($doc['id'] ?? 0)) . '-' . (int)($doc['id'] ?? 0) . '-' . count($tx), 0, 35)];
    }
    if (!$tx) return '';

    $today = date('Y-m-d');
    $msg = mb_substr('EDOK' . date('YmdHis') . bin2hex(random_bytes(2)), 0, 35);
    $addr = edok_iso_split_address($adres_zlec);
    $w = new XMLWriter();
    $w->openMemory(); $w->setIndent(true); $w->setIndentString('  ');
    $w->startDocument('1.0', 'UTF-8');
    $w->startElementNs(null, 'Document', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09');
    $w->writeAttributeNs('xmlns', 'xsi', null, 'http://www.w3.org/2001/XMLSchema-instance');
    $w->startElement('CstmrCdtTrfInitn');
      $w->startElement('GrpHdr');
        $w->writeElement('MsgId', $msg); $w->writeElement('CreDtTm', date('Y-m-d\TH:i:s'));
        $w->writeElement('NbOfTxs', (string)count($tx)); $w->writeElement('CtrlSum', $fmt($sum));
        $w->startElement('InitgPty'); $w->writeElement('Nm', $t($nazwa_zlec, 140)); $w->endElement();
      $w->endElement();
      $w->startElement('PmtInf');
        $w->writeElement('PmtInfId', ($paczka = edok_paczka_tytul($docs)) !== '' ? $t($paczka, 35) : $msg . '-1'); $w->writeElement('PmtMtd', 'TRF'); $w->writeElement('BtchBookg', 'true');
        $w->writeElement('NbOfTxs', (string)count($tx)); $w->writeElement('CtrlSum', $fmt($sum));
        $w->startElement('ReqdExctnDt'); $w->writeElement('Dt', $today); $w->endElement();
        $w->startElement('Dbtr'); $w->writeElement('Nm', $t($nazwa_zlec, 140));
          if ($addr || trim($adres_zlec) !== '') {
              $w->startElement('PstlAdr');
              if ($addr) { foreach ($addr as $k => $v) $w->writeElement($k, $v); $w->writeElement('Ctry', 'PL'); }
              else { $w->writeElement('Ctry', 'PL'); $w->writeElement('AdrLine', $t($adres_zlec, 70)); }
              $w->endElement();
          }
        $w->endElement();
        $w->startElement('DbtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $nrb_z); $w->endElement(); $w->writeElement('Ccy', 'PLN'); $w->endElement();
        $w->startElement('DbtrAgt'); $w->startElement('FinInstnId'); $w->startElement('Othr'); $w->writeElement('Id', 'NOTPROVIDED'); $w->endElement(); $w->endElement(); $w->endElement();
        $w->writeElement('ChrgBr', 'SLEV');
        foreach ($tx as $x) {
            $w->startElement('CdtTrfTxInf');
              $w->startElement('PmtId'); $w->writeElement('InstrId', $x['instr']); $w->writeElement('EndToEndId', $x['e2e']); $w->endElement();
              $w->startElement('Amt'); $w->startElement('InstdAmt'); $w->writeAttribute('Ccy', 'PLN'); $w->text($fmt($x['kwota'])); $w->endElement(); $w->endElement();
              $w->startElement('Cdtr'); $w->writeElement('Nm', $x['nazwa']); $w->endElement();
              $w->startElement('CdtrAcct'); $w->startElement('Id'); $w->writeElement('IBAN', 'PL' . $x['nrb']); $w->endElement(); $w->endElement();
              if ($x['tytul'] !== '') { $w->startElement('RmtInf'); $w->writeElement('Ustrd', $x['tytul']); $w->endElement(); }
            $w->endElement();
        }
      $w->endElement();
    $w->endElement();
    $w->endElement();
    $w->endDocument();
    return $w->outputMemory();
}

/** Formy zapłaty faktury opłaconej przed akceptacją (edok_documents.forma_zaplaty). */
const EDOK_FORMY_ZAPLATY = [
    'przelew'    => 'Przelew',
    'karta'      => 'Karta płatnicza',
    'gotowka'    => 'Gotówka',
    'potracenie' => 'Kompensata / potrącenie',
    'inna'       => 'Inna',
];
/** forma_zaplaty ustawiana automatycznie dla faktury końcowej rozliczającej proformę (nie do ręcznego wyboru). */
const EDOK_FORMA_PROFORMA = 'proforma';

/** NRB: 26 cyfr + suma kontrolna IBAN (mod 97) dla prefiksu PL. */
function edok_nrb_valid(string $nrb): bool {
    $d = preg_replace('/\D/', '', $nrb);
    if (strlen($d) !== 26) return false;
    $num = substr($d, 2) . '2521' . substr($d, 0, 2); // PL = 25 21
    $mod = 0;
    foreach (str_split($num, 7) as $chunk) $mod = (int)(($mod . $chunk) % 97);
    return $mod === 1;
}

/**
 * Data doręczenia faktury z KSeF = data nadania numeru KSeF (art. 106na ust. 1 i 3
 * ustawy o VAT: faktura ustrukturyzowana jest otrzymana w dniu przydzielenia numeru).
 * Numer KSeF ma postać NIP-RRRRMMDD-XXXXXXXXXXXX-XX — data siedzi w drugim członie,
 * więc nie trzeba osobnego zapytania o metadane. Zwraca YYYY-MM-DD albo null.
 */
function edok_ksef_data_doreczenia(?string $ksef_reference): ?string {
    if (!preg_match('/^\d{10}-(\d{4})(\d{2})(\d{2})-[0-9A-Fa-f]{12}-[0-9A-Fa-f]{2}$/', trim((string)$ksef_reference), $m)) return null;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
}

/**
 * Obsługa pliku „dowód zapłaty” z formularza (pole dowod_zaplaty). Zwraca
 * [ścieżka|'' , błędy]. $obecna — już zapisany plik (edycja); zwrot kosztów
 * wymaga dowodu, zapłata przez organizację — nie. Proforma go nie potrzebuje.
 * $ksef — faktura ustrukturyzowana z KSeF: sama jest dowodem w systemie
 * MF, więc dowód zapłaty jest tylko opcjonalny (także przy zwrocie kosztów).
 */
function edok_dowod_zaplaty_upload(array $zaplata, string $obecna = '', bool $ksef = false): array {
    if (empty($zaplata['zaplacono_przed']) || $zaplata['forma_zaplaty'] === EDOK_FORMA_PROFORMA) return ['', []];
    if (!empty($_FILES['dowod_zaplaty']['tmp_name'])) {
        $path = handle_upload('dowod_zaplaty', 'edok_docs');
        if (!$path) return [$obecna, ['Nie udało się zapisać dowodu zapłaty (dozwolone: PDF, JPG, PNG, DOCX, max 20 MB).']];
        return [$path, []];
    }
    if ($obecna === '' && ($zaplata['zaplacil'] ?? '') === 'osoba' && !$ksef) {
        return ['', ['Dołącz dowód zapłaty — przy zwrocie kosztów jest wymagany (potwierdzenie z terminala, paragon, wyciąg).']];
    }
    return [$obecna, []];
}

/** Faktura korygująca o kwocie ujemnej lub zerowej — brak dopłaty, więc nie generuje przelewu. */
function edok_korekta_bez_doplaty(array $d): bool {
    if (($d['typ_dokumentu'] ?? '') !== 'faktura_korygujaca') return false;
    return (float) str_replace(',', '.', str_replace(' ', '', (string)($d['kwota_brutto'] ?? ''))) <= 0;
}

/** Czy dokument był zapłacony z prywatnych środków i czeka na zwrot kosztów. */
function edok_zaplata_do_zwrotu(array $doc): bool {
    return !empty($doc['zaplacono_przed']) && ($doc['zaplacil'] ?? 'organizacja') === 'osoba';
}

/** Opis zapłaty przed akceptacją do wydruków/widoków, np. „12.09.2026, karta płatnicza — Jan Kowalski (do zwrotu)”. */
function edok_zaplata_opis(array $doc): string {
    if (empty($doc['zaplacono_przed'])) return '';
    if (($doc['forma_zaplaty'] ?? '') === EDOK_FORMA_PROFORMA) {
        $pf = !empty($doc['proforma_id']) ? db_one("SELECT number FROM edok_documents WHERE id=?", [(int)$doc['proforma_id']]) : null;
        return 'na podstawie proformy' . ($pf ? ' ' . $pf['number'] : '');
    }
    $parts = [];
    if (!empty($doc['data_zaplaty'])) $parts[] = date('d.m.Y', strtotime($doc['data_zaplaty']));
    if (!empty($doc['forma_zaplaty'])) $parts[] = mb_strtolower(EDOK_FORMY_ZAPLATY[$doc['forma_zaplaty']] ?? $doc['forma_zaplaty']);
    $opis = $parts ? implode(', ', $parts) : 'tak';
    if (edok_zaplata_do_zwrotu($doc)) $opis .= ' — ' . ($doc['zwrot_osoba'] ?: 'osoba prywatna') . ' (do zwrotu)';
    return $opis;
}

/**
 * Walidacja pól „zapłacono przed akceptacją” z formularza. Zwraca [pola do zapisu, błędy].
 * Faktura rozliczająca proformę ($proforma_id) jest zawsze „zapłacona na podstawie
 * proformy” — pozostałe pola zapłaty są wtedy ignorowane.
 */
function edok_zaplata_from_post(array $post, ?int $proforma_id = null): array {
    $f = ['zaplacono_przed' => 0, 'data_zaplaty' => null, 'forma_zaplaty' => '', 'zaplacil' => 'organizacja', 'zwrot_osoba' => '', 'zwrot_rachunek' => ''];
    // Bez wskazanej proformy (np. proforma opłacona poza EODoK) opcja też oznacza „zapłacona
    // na podstawie proformy” — w obu wariantach dokument NIE trafia do paczki przelewów.
    if ($proforma_id || !empty($post['na_proformie'])) {
        $pf = $proforma_id ? db_one("SELECT data_zaplaty FROM edok_documents WHERE id=?", [$proforma_id]) : null;
        return [array_merge($f, ['zaplacono_przed' => 1, 'forma_zaplaty' => EDOK_FORMA_PROFORMA, 'data_zaplaty' => $pf['data_zaplaty'] ?? null]), []];
    }
    if (empty($post['zaplacono_przed'])) return [$f, []];

    $errors = [];
    $f['zaplacono_przed'] = 1;
    $f['data_zaplaty']    = trim((string)($post['data_zaplaty'] ?? '')) ?: null;
    $f['forma_zaplaty']   = (string)($post['forma_zaplaty'] ?? '');
    $f['zaplacil']        = ($post['zaplacil'] ?? '') === 'osoba' ? 'osoba' : 'organizacja';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['data_zaplaty'])) $errors[] = 'Podaj datę zapłaty faktury.';
    elseif ($f['data_zaplaty'] > date('Y-m-d'))                            $errors[] = 'Data zapłaty nie może być z przyszłości.';
    if (!isset(EDOK_FORMY_ZAPLATY[$f['forma_zaplaty']]))                   $errors[] = 'Wybierz formę zapłaty.';
    if ($f['zaplacil'] === 'osoba') {
        $f['zwrot_osoba']    = trim((string)($post['zwrot_osoba'] ?? ''));
        $f['zwrot_rachunek'] = preg_replace('/\D/', '', (string)($post['zwrot_rachunek'] ?? ''));
        if ($f['zwrot_osoba'] === '')               $errors[] = 'Podaj, kto zapłacił z prywatnych środków (odbiorca zwrotu).';
        if (!edok_nrb_valid($f['zwrot_rachunek']))  $errors[] = 'Podaj prawidłowy 26-cyfrowy numer rachunku do zwrotu kosztów.';
    }
    return [$f, $errors];
}

/**
 * Dokument w postaci „do przelewu”: przy zwrocie kosztów odbiorcą jest osoba, która
 * zapłaciła (jej rachunek i nazwisko zamiast kontrahenta), a tytuł dostaje prefiks
 * ZWROT KOSZTÓW. Używane przez eksport przelewów, potwierdzanie rachunków i Preliminarz.
 */
function edok_przelew_doc(array $doc): array {
    if (!edok_zaplata_do_zwrotu($doc)) return $doc;
    $doc['rachunek_bankowy'] = $doc['zwrot_rachunek'];
    $doc['kontrahent_nazwa'] = $doc['zwrot_osoba'];
    $doc['kontrahent_nip']   = '';
    $doc['_zwrot']           = true;
    return $doc;
}

/** Czy dokument można wyeksportować do pliku przelewów (zaakceptowany, nieopłacony wydatek — do kontrahenta albo zwrot kosztów). */
function edok_przelew_exportable(array $d): bool {
    if (edok_korekta_bez_doplaty($d)) return false;
    if (($d['status'] ?? '') !== 'zaakceptowany' || ($d['kierunek'] ?? 'wydatek') !== 'wydatek') return false;
    if (($d['status_platnosci'] ?? 'nowy') === 'oplacony') return false;
    if (!empty($d['zaplacono_przed']) && !edok_zaplata_do_zwrotu($d)) return false;
    // Listy płac nie eksportują się online: wynagrodzenia są wypłacane ręcznie (tytuł do
    // skopiowania przy każdej pozycji, wypłatę odnotowuje się przyciskiem „Wypłacono”).
    if (($d['typ_dokumentu'] ?? '') === 'lista_plac') return false;
    // Zobowiązanie podatkowe: plik przelewu (kod 71, tytuł /TI/…/SFP/…) generuje moduł Przelewy do US.
    if (!empty($d['us_zob_id'])) return false;
    $d = edok_przelew_doc($d);
    return strlen(preg_replace('/\D/', '', (string)($d['rachunek_bankowy'] ?? ''))) === 26;
}

// ── Wynagrodzenia: rachunki do umów i listy płac ─────────────────────────────

/** „2026-09” → „09/2026” (pusty, gdy brak/niepoprawny). */
function edok_okres_label(string $okres): string {
    return preg_match('/^(\d{4})-(\d{2})$/', $okres, $m) ? $m[2] . '/' . $m[1] : '';
}

/**
 * Umowy osobowe z Rejestru Umów (zlecenie, dzieło, praca) do podpowiedzi przy pozycjach
 * listy płac: nr rejestru, osoba, rachunek bankowy (jeśli tabela go ma).
 */
function edok_umowy_do_wyplat(): array {
    $out = [];
    foreach (['zlecenie', 'dzielo', 'praca'] as $typ) {
        $table = function_exists('table_for_type') ? table_for_type($typ) : 'umowy_' . $typ;
        try {
            $rows = db_all("SELECT id, nr_rejestru, numer_umowy, imie_nazwisko, rachunek_bankowy FROM {$table}
                             WHERE nr_rejestru IS NOT NULL AND nr_rejestru != '' ORDER BY nr_rejestru DESC LIMIT 500");
        } catch (\Throwable $e) {
            try {
                $rows = db_all("SELECT id, nr_rejestru, numer_umowy, imie_nazwisko, '' AS rachunek_bankowy FROM {$table}
                                 WHERE nr_rejestru IS NOT NULL AND nr_rejestru != '' ORDER BY nr_rejestru DESC LIMIT 500");
            } catch (\Throwable $e2) { continue; }
        }
        foreach ($rows as $r) $out[] = $r + ['contract_type' => $typ];
    }
    return $out;
}

/** Lista okresów wynagrodzenia do wyboru: od następnego miesiąca 24 miesiące wstecz (+ bieżąca wartość, gdyby była spoza zakresu). */
function edok_okres_options(string $current = ''): array {
    $out = [];
    $t = strtotime(date('Y-m-01') . ' +1 month');
    for ($i = 0; $i < 26; $i++) {
        $ym = date('Y-m', strtotime("-$i month", $t));
        $out[$ym] = edok_okres_label($ym);
    }
    if ($current !== '' && !isset($out[$current]) && edok_okres_label($current) !== '') $out[$current] = edok_okres_label($current);
    return $out;
}

/** <select> okresu wynagrodzenia (MM/RRRR). */
function edok_okres_select_html(string $name, string $id, string $value, string $attrs = ''): string {
    $h = '<select name="' . h($name) . '" id="' . h($id) . '" class="form-select form-select-sm" ' . $attrs . '><option value="">— wybierz —</option>';
    foreach (edok_okres_options($value) as $ym => $label) {
        $h .= '<option value="' . h($ym) . '"' . ($ym === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    return $h . '</select>';
}

/**
 * <select> umowy z Rejestru Umów (zlecenie/dzieło/praca): wartość = nr rejestru, opcje
 * niosą osobę, rachunek i id umowy w data-* (JS może podpowiedzieć odbiorcę przelewu).
 */
function edok_umowa_select_html(string $name, string $id, string $value, string $attrs = ''): string {
    $labels = ['zlecenie' => 'zlecenie', 'dzielo' => 'dzieło', 'praca' => 'praca'];
    $h = '<select name="' . h($name) . '" id="' . h($id) . '" class="form-select form-select-sm" ' . $attrs . '><option value="">— wybierz umowę —</option>';
    $found = false;
    foreach (edok_umowy_do_wyplat() as $u) {
        $sel = $u['nr_rejestru'] === $value;
        $found = $found || $sel;
        $h .= '<option value="' . h($u['nr_rejestru']) . '"' . ($sel ? ' selected' : '')
            . ' data-osoba="' . h($u['imie_nazwisko']) . '" data-rachunek="' . h(preg_replace('/\s+/', '', (string)$u['rachunek_bankowy'])) . '"'
            . ' data-type="' . h($u['contract_type']) . '" data-id="' . (int)$u['id'] . '">'
            . h($u['nr_rejestru'] . ' — ' . $u['imie_nazwisko'] . ' (' . ($labels[$u['contract_type']] ?? $u['contract_type']) . ')') . '</option>';
    }
    if ($value !== '' && !$found) $h .= '<option value="' . h($value) . '" selected>' . h($value) . '</option>';
    return $h . '</select>';
}

/** Pozycje listy płac dokumentu. */
function edok_wyplaty(int $doc_id): array {
    return db_all("SELECT * FROM edok_wyplaty WHERE doc_id = ? ORDER BY id", [$doc_id]);
}

/** Dodaje pozycję listy płac. Zwraca [id|null, błędy]. */
function edok_wyplata_add(int $doc_id, array $d): array {
    $osoba = trim((string)($d['osoba'] ?? ''));
    $nrb   = preg_replace('/\D/', '', (string)($d['rachunek'] ?? ''));
    $kwota = trim((string)($d['kwota'] ?? ''));
    // Okres pozycji: domyślnie okres listy płac; „do” tylko gdy wypłata obejmuje kilka miesięcy.
    $doc = db_one("SELECT okres FROM edok_documents WHERE id = ?", [$doc_id]);
    $od  = trim((string)($d['okres_od'] ?? '')) ?: (string)($doc['okres'] ?? '');
    $do  = trim((string)($d['okres_do'] ?? ''));
    $errors = [];
    if ($osoba === '')                  $errors[] = 'Podaj osobę (odbiorcę wypłaty).';
    if (!edok_nrb_valid($nrb))          $errors[] = 'Nieprawidłowy numer rachunku odbiorcy (' . ($osoba ?: 'pozycja') . ').';
    if (_edok_kwota_float($kwota) <= 0) $errors[] = 'Podaj kwotę do wypłaty większą od zera (' . ($osoba ?: 'pozycja') . ').';
    if (!preg_match('/^\d{4}-\d{2}$/', $od)) $errors[] = 'Podaj okres wypłaty (miesiąc od), np. za 09/2026 (' . ($osoba ?: 'pozycja') . ').';
    if ($do !== '' && (!preg_match('/^\d{4}-\d{2}$/', $do) || $do < $od)) $errors[] = 'Okres „do” musi być poprawnym miesiącem nie wcześniejszym niż „od" (' . ($osoba ?: 'pozycja') . ').';
    if ($errors) return [null, $errors];
    $id = db_insert('edok_wyplaty', [
        'doc_id'           => $doc_id,
        'osoba'            => $osoba,
        'rachunek'         => $nrb,
        'kwota'            => number_format(_edok_kwota_float($kwota), 2, ',', ''),
        'contract_type'    => $d['contract_type'] ?? null,
        'contract_id'      => !empty($d['contract_id']) ? (int)$d['contract_id'] : null,
        'umowa_numer'      => trim((string)($d['umowa_numer'] ?? '')),
        'zlec_rachunek_id' => !empty($d['zlec_rachunek_id']) ? (int)$d['zlec_rachunek_id'] : null,
        'opis'             => trim((string)($d['opis'] ?? '')),
        'okres_od'         => $od,
        'okres_do'         => ($do !== '' && $do !== $od) ? $do : '',
        'created_at'       => date('Y-m-d H:i:s'),
    ]);
    return [$id, []];
}

/** Usuwa pozycję listy płac (i zwalnia powiązany rachunek umowy, żeby można go było ująć ponownie). */
function edok_wyplata_delete(int $id, int $doc_id): void {
    $w = db_one("SELECT * FROM edok_wyplaty WHERE id = ? AND doc_id = ?", [$id, $doc_id]);
    if (!$w) return;
    db_exec("DELETE FROM edok_wyplaty WHERE id = ?", [$id]);
    if (!empty($w['zlec_rachunek_id'])) {
        try { db_exec("UPDATE zlecenie_rachunki SET edok_doc_id = NULL, edok_number = NULL WHERE id = ? AND edok_doc_id = ?", [(int)$w['zlec_rachunek_id'], $doc_id]); } catch (\Throwable $e) {}
    }
}

/** Tytuł przelewu jednej pozycji listy płac („WYNAGRODZENIE MM/RRRR - umowa nr …") — do skopiowania w bankowości. */
function edok_wyplata_tytul(array $doc, array $w): string {
    // Okres pozycji, a gdy brak — okres listy. Zakres: „07/2026-09/2026”.
    $od    = (string)($w['okres_od'] ?? '') ?: (string)($doc['okres'] ?? '');
    $do    = (string)($w['okres_do'] ?? '');
    $okres = edok_okres_label($od);
    if ($do !== '' && $do !== $od) $okres .= '-' . edok_okres_label($do);
    $umowa = trim((string)($w['umowa_numer'] ?? ''));
    $t = trim('WYNAGRODZENIE ' . $okres) . ($umowa !== '' ? ' - umowa nr ' . $umowa : '');
    return mb_substr(preg_replace('/\s+/', ' ', $t), 0, 140);
}

/** Pozycje listy płac powiązane z umową zlecenie (wszystkie listy), najnowsze pierwsze. */
function edok_wyplaty_umowy(int $contract_id): array {
    return db_all(
        "SELECT w.*, d.number AS doc_number, d.okres AS doc_okres, d.status AS doc_status
           FROM edok_wyplaty w JOIN edok_documents d ON d.id = w.doc_id
          WHERE w.contract_type = 'zlecenie' AND w.contract_id = ?
          ORDER BY w.id DESC",
        [$contract_id]
    );
}

/**
 * Alarm pozycji listy płac: pozycja wynagrodzenia jest, a skanu podpisanego rachunku nie ma.
 * Sprawdzane tylko pozycje umów zlecenie (rejestr rachunków): po powiązanym rachunku
 * (zlec_rachunek_id), a bez powiązania — po rachunkach umowy za okres pozycji.
 * null = w porządku albo nie ma czego sprawdzać (pozycja bez umowy zlecenie).
 *
 * @return ?array{kod:string, tekst:string, rachunek_id:?int, contract_id:?int}
 */
function edok_wyplata_alarm_skanu(array $w, string $doc_okres = ''): ?array {
    if (!function_exists('rachunek_ma_skan')) require_once __DIR__ . '/zlecenie_rachunki.php';
    $cid = (int)($w['contract_id'] ?? 0) ?: null;
    $rid = (int)($w['zlec_rachunek_id'] ?? 0);
    if ($rid > 0) {
        $r = db_one("SELECT * FROM zlecenie_rachunki WHERE id = ?", [$rid]);
        if (!$r) return ['kod' => 'brak_rachunku', 'tekst' => 'Rachunek #' . $rid . ' nie istnieje w rejestrze rachunków', 'rachunek_id' => null, 'contract_id' => $cid];
        if (rachunek_ma_skan($r)) return null;
        return ['kod' => 'brak_skanu', 'tekst' => 'Brak skanu podpisanego rachunku ' . ($r['numer'] ?: '#' . $rid), 'rachunek_id' => $rid, 'contract_id' => $cid ?: (int)$r['contract_id']];
    }
    if (($w['contract_type'] ?? '') !== 'zlecenie' || !$cid) return null;
    $od = (string)($w['okres_od'] ?? '') ?: $doc_okres;
    $do = (string)($w['okres_do'] ?? '') ?: $od;
    try {
        $rach = db_all("SELECT * FROM zlecenie_rachunki WHERE contract_type = 'zlecenie' AND contract_id = ?
                          AND COALESCE(test_mode,0) = 0 AND status <> 'odrzucony' ORDER BY id", [$cid]);
    } catch (\Throwable $e) { return null; }
    if ($od !== '') {
        // Rachunek za okres pozycji: jego okres od–do (bez okresu — miesiąc wystawienia) zachodzi na okres pozycji.
        $rach = array_values(array_filter($rach, function (array $r) use ($od, $do): bool {
            $rod = (string)($r['okres_od'] ?? '') ?: substr((string)($r['data_wystawienia'] ?? ''), 0, 7);
            $rdo = (string)($r['okres_do'] ?? '') ?: $rod;
            if ($rod === '') return true;
            return $rod <= $do && $od <= $rdo;
        }));
    }
    $okres_lbl = $od !== '' ? ' za ' . edok_okres_label($od) . ($do !== $od ? '–' . edok_okres_label($do) : '') : '';
    if (!$rach) return ['kod' => 'brak_rachunku', 'tekst' => 'Brak rachunku do umowy' . $okres_lbl, 'rachunek_id' => null, 'contract_id' => $cid];
    foreach ($rach as $r) if (rachunek_ma_skan($r)) return null;
    $nr = $rach[0]['numer'] ?: '#' . $rach[0]['id'];
    return ['kod' => 'brak_skanu', 'tekst' => 'Brak skanu podpisanego rachunku ' . $nr . $okres_lbl, 'rachunek_id' => (int)$rach[0]['id'], 'contract_id' => $cid];
}

/** Czerwona etykieta alarmu pozycji (link do zakładki Rachunki umowy); '' gdy brak alarmu. */
function edok_wyplata_alarm_badge(?array $alarm): string {
    if (!$alarm) return '';
    $txt = h($alarm['tekst']);
    $ico = '<i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i> ';
    if (!empty($alarm['contract_id'])) {
        $url = APP_URL . '/contracts/zlecenie/view.php?id=' . (int)$alarm['contract_id'] . '&tab=rachunki' . (!empty($alarm['rachunek_id']) ? '#rach-row-' . (int)$alarm['rachunek_id'] : '');
        return '<a class="badge bg-danger text-decoration-none" href="' . h($url) . '" title="Otwórz rachunki umowy">' . $ico . $txt . '</a>';
    }
    return '<span class="badge bg-danger">' . $ico . $txt . '</span>';
}

/**
 * Odnotowuje ręczną wypłatę pozycji listy płac (wypłata poza bankowością online). Powiązany
 * rachunek umowy → „Zapłacony”; gdy wypłacone są wszystkie pozycje, lista → „Opłacony”.
 * Zwraca komunikat błędu albo null.
 */
function edok_wyplata_mark_paid(int $wid, int $doc_id, string $comment): ?string {
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$doc_id]);
    if (!$doc || $doc['status'] !== 'zaakceptowany') return 'Wypłatę można odnotować dopiero po zaakceptowaniu listy płac.';
    $w = db_one("SELECT * FROM edok_wyplaty WHERE id = ? AND doc_id = ?", [$wid, $doc_id]);
    if (!$w) return 'Nie ma takiej pozycji.';
    if (!empty($w['paid_at'])) return 'Ta pozycja jest już odnotowana jako wypłacona.';

    $u = current_user();
    db_exec("UPDATE edok_wyplaty SET paid_at = ?, paid_by = ?, paid_comment = ? WHERE id = ?",
        [date('Y-m-d H:i:s'), (int)($u['id'] ?? 0), $comment, $wid]);
    edok_log($doc_id, 'edit', '', $doc['status'], $doc['status'],
        'Wypłata ręczna: ' . $w['osoba'] . ' — ' . $w['kwota'] . ($comment !== '' ? ' (' . $comment . ')' : ''));
    if (!empty($w['zlec_rachunek_id'])) {
        db_exec("UPDATE zlecenie_rachunki SET status='zaplacony', paid_at=COALESCE(paid_at, datetime('now')), updated_at=datetime('now') WHERE id = ? AND status <> 'zaplacony'", [(int)$w['zlec_rachunek_id']]);
    }

    $pozostale = (int)db_one("SELECT COUNT(*) AS n FROM edok_wyplaty WHERE doc_id = ? AND paid_at IS NULL", [$doc_id])['n'];
    $prev = $doc['status_platnosci'] ?: 'nowy';
    if ($pozostale === 0 && $prev !== 'oplacony') {
        db_exec("UPDATE edok_documents SET status_platnosci='oplacony', updated_at=datetime('now') WHERE id=?", [$doc_id]);
        edok_log($doc_id, 'status_platnosci', '', $prev, 'oplacony', 'Status płatności: wszystkie pozycje wypłacone ręcznie');
    }
    return null;
}

/** Cofa ręczne odnotowanie wypłaty pozycji (rachunek wraca do „Zaakceptowany”, lista do „Nowy”, gdy była opłacona). */
function edok_wyplata_unmark(int $wid, int $doc_id): ?string {
    $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$doc_id]);
    $w   = db_one("SELECT * FROM edok_wyplaty WHERE id = ? AND doc_id = ?", [$wid, $doc_id]);
    if (!$doc || !$w) return 'Nie ma takiej pozycji.';
    if (empty($w['paid_at'])) return 'Ta pozycja nie jest odnotowana jako wypłacona.';

    db_exec("UPDATE edok_wyplaty SET paid_at = NULL, paid_by = NULL, paid_comment = '' WHERE id = ?", [$wid]);
    edok_log($doc_id, 'edit', '', $doc['status'], $doc['status'], 'Cofnięto ręczną wypłatę: ' . $w['osoba'] . ' — ' . $w['kwota']);
    if (!empty($w['zlec_rachunek_id'])) {
        db_exec("UPDATE zlecenie_rachunki SET status='zaakceptowany', paid_at=NULL, updated_at=datetime('now') WHERE id = ? AND status = 'zaplacony'", [(int)$w['zlec_rachunek_id']]);
    }
    if (($doc['status_platnosci'] ?? '') === 'oplacony') {
        db_exec("UPDATE edok_documents SET status_platnosci='nowy', updated_at=datetime('now') WHERE id=?", [$doc_id]);
        edok_log($doc_id, 'status_platnosci', '', 'oplacony', 'nowy', 'Status płatności: cofnięto wypłatę pozycji listy płac');
    }
    return null;
}

/**
 * Rachunki do umów zlecenie, które można ująć na liście płac: nietestowe, nieodrzucone,
 * niezapłacone i jeszcze w żadnym obiegu (EODoK ani KDOK). $okres = RRRR-MM (opcjonalnie).
 */
function edok_rachunki_umow_do_wyplaty(string $okres = ''): array {
    if (!function_exists('get_rachunek')) require_once __DIR__ . '/zlecenie_rachunki.php';
    $where  = ["COALESCE(r.test_mode,0) = 0", "r.status NOT IN ('odrzucony','zaplacony')", "r.edok_doc_id IS NULL", "r.kdok_doc_id IS NULL", "r.contract_type = 'zlecenie'"];
    $params = [];
    if (preg_match('/^(\d{4})-(\d{2})$/', $okres, $m)) {
        // Pole okres w rejestrze rachunków jest opisowe — dopasuj po dacie wystawienia albo po wpisanym miesiącu.
        $where[] = "(substr(r.data_wystawienia,1,7) = ? OR r.okres LIKE ? OR r.okres LIKE ?)";
        array_push($params, $okres, '%' . $m[2] . '/' . $m[1] . '%', '%' . $okres . '%');
    }
    return db_all(
        "SELECT r.*, u.imie_nazwisko, COALESCE(NULLIF(u.nr_rejestru,''), u.numer_umowy) AS umowa_rejestr, u.rachunek_bankowy AS umowa_rachunek
           FROM zlecenie_rachunki r JOIN umowy_zlecenie u ON u.id = r.contract_id
          WHERE " . implode(' AND ', $where) . " ORDER BY u.imie_nazwisko, r.id",
        $params
    );
}

/** Ujmuje wskazane rachunki umów na liście płac. Zwraca [liczba dodanych, błędy]. */
function edok_wyplaty_z_rachunkow(array $doc, array $rids, array $nr_map = []): array {
    $dostepne = [];
    foreach (edok_rachunki_umow_do_wyplaty() as $r) $dostepne[(int)$r['id']] = $r;
    $n = 0; $errors = [];
    foreach (array_unique(array_map('intval', $rids)) as $rid) {
        $r = $dostepne[$rid] ?? null;
        if (!$r) { $errors[] = "Rachunek #$rid nie jest dostępny (już w obiegu, zapłacony albo testowy)."; continue; }
        // Numer rachunku: z umowy; gdy umowa go nie ma — wpisany przy pozycji (nr_map[rid]).
        $nrb = strlen(preg_replace('/\D/', '', (string)$r['umowa_rachunek'])) === 26 ? $r['umowa_rachunek'] : ($nr_map[$rid] ?? '');
        [$id, $e] = edok_wyplata_add((int)$doc['id'], [
            'osoba'            => $r['imie_nazwisko'],
            'rachunek'         => $nrb,
            // Przelew na kwotę do wypłaty (netto z rachunku), a gdy jej nie podano — na brutto.
            'kwota'            => (string)(($r['kwota_netto'] ?? null) !== null ? $r['kwota_netto'] : ($r['kwota_brutto'] ?? '')),
            'contract_type'    => 'zlecenie',
            'contract_id'      => $r['contract_id'],
            'umowa_numer'      => $r['umowa_rejestr'],
            'zlec_rachunek_id' => $rid,
            // Okres pozycji = okres rachunku (także za kilka miesięcy); bez okresu → okres listy.
            'okres_od'         => (string)($r['okres_od'] ?? ''),
            'okres_do'         => (string)($r['okres_do'] ?? ''),
            'opis'             => trim('Rachunek ' . ($r['numer'] ?? '') . ($r['okres'] ? ' za ' . $r['okres'] : '')),
        ]);
        if (!$id) { $errors = array_merge($errors, $e); continue; }
        db_exec("UPDATE zlecenie_rachunki SET edok_doc_id = ?, edok_number = ?, updated_at = datetime('now') WHERE id = ?", [(int)$doc['id'], $doc['number'], $rid]);
        $n++;
    }
    return [$n, $errors];
}

/**
 * Wiersze przelewów dla dokumentu: lista płac → jeden przelew na pozycję; zwrot kosztów
 * → przelew do osoby; pozostałe → jeden przelew do kontrahenta, na kwotę do wypłaty,
 * jeśli podana (rachunek do umowy po potrąceniach), inaczej na brutto.
 */
function edok_przelew_rows(array $doc): array {
    if (($doc['typ_dokumentu'] ?? '') === 'lista_plac') {
        $rows = [];
        foreach (edok_wyplaty((int)$doc['id']) as $w) {
            $rows[] = array_merge($doc, [
                'rachunek_bankowy' => $w['rachunek'],
                'kontrahent_nazwa' => $w['osoba'],
                'kontrahent_nip'   => '',
                'kwota_brutto'     => $w['kwota'],
                'kwota_do_wyplaty' => '',
                'umowa_numer'      => $w['umowa_numer'],
                '_wyplata'         => $w,
            ]);
        }
        return $rows;
    }
    $d = edok_przelew_doc($doc);
    if (empty($d['_zwrot']) && trim((string)($d['kwota_do_wyplaty'] ?? '')) !== '') $d['kwota_brutto'] = $d['kwota_do_wyplaty'];
    return [$d];
}

/**
 * Synchronizacja z rejestrem rachunków umowy zlecenie — w obie strony, wołana po każdej zmianie
 * stanu dokumentu (decyzja, odrzucenie, wycofanie, cofnięcie decyzji, płatność, wyciąg bankowy):
 *  - odrzucony / wycofany → rachunek wraca do umowy (zwolnione powiązanie z EODoK, status sprzed
 *    akceptacji) — można go poprawić i przekazać ponownie;
 *  - w obiegu (np. po cofnięciu decyzji) → rachunek znów powiązany (jeśli w międzyczasie nie trafił
 *    gdzie indziej), „Zaakceptowany/Zapłacony” cofnięte;
 *  - zaakceptowany → „Zaakceptowany”; zapłacony → „Zapłacony” (pozycja listy płac — wg jej wypłaty).
 * Best-effort: błąd nie przerywa operacji na dokumencie.
 */
function edok_sync_rachunki_umow(int $doc_id): void {
    try {
        $doc = db_one("SELECT * FROM edok_documents WHERE id = ?", [$doc_id]);
        if (!$doc) return;
        // rid => czy zapłacony (pojedynczy rachunek — wg dokumentu; lista płac — wg pozycji)
        $rids = [];
        if (!empty($doc['zlec_rachunek_id'])) $rids[(int)$doc['zlec_rachunek_id']] = ($doc['status_platnosci'] ?: 'nowy') === 'oplacony';
        foreach (edok_wyplaty($doc_id) as $w) {
            if (!empty($w['zlec_rachunek_id'])) $rids[(int)$w['zlec_rachunek_id']] = !empty($w['paid_at']);
        }
        if (!$rids) return;
        // Status sprzed akceptacji: podpisany (jest skan podpisanego) albo nowy.
        $przed = "CASE WHEN COALESCE(plik_podpisany,'') <> '' THEN 'podpisany' ELSE 'nowy' END";
        foreach ($rids as $rid => $zaplacony) {
            if (in_array($doc['status'], ['odrzucony', 'wycofany'], true)) {
                db_exec("UPDATE zlecenie_rachunki SET edok_doc_id = NULL, edok_number = NULL,
                            status = CASE WHEN status IN ('zaakceptowany','zaplacony') THEN $przed ELSE status END,
                            accepted_at = NULL, paid_at = NULL, updated_at = datetime('now')
                          WHERE id = ? AND edok_doc_id = ?", [$rid, $doc_id]);
                continue;
            }
            // Powiązanie (np. po cofnięciu decyzji odrzucenia) — tylko gdy rachunek nie trafił gdzie indziej.
            db_exec("UPDATE zlecenie_rachunki SET edok_doc_id = ?, edok_number = ?, updated_at = datetime('now')
                      WHERE id = ? AND edok_doc_id IS NULL AND kdok_doc_id IS NULL", [$doc_id, $doc['number'], $rid]);
            if ($doc['status'] === 'zaakceptowany' && $zaplacony) {
                db_exec("UPDATE zlecenie_rachunki SET status='zaplacony', paid_at=COALESCE(paid_at, datetime('now')), updated_at=datetime('now') WHERE id = ? AND edok_doc_id = ? AND status <> 'zaplacony'", [$rid, $doc_id]);
            } elseif ($doc['status'] === 'zaakceptowany') {
                db_exec("UPDATE zlecenie_rachunki SET status='zaakceptowany', accepted_at=COALESCE(accepted_at, datetime('now')), paid_at=NULL, updated_at=datetime('now') WHERE id = ? AND edok_doc_id = ? AND status <> 'zaakceptowany'", [$rid, $doc_id]);
            } else {
                db_exec("UPDATE zlecenie_rachunki SET status = $przed, accepted_at = NULL, paid_at = NULL, updated_at = datetime('now')
                          WHERE id = ? AND edok_doc_id = ? AND status IN ('zaakceptowany','zaplacony')", [$rid, $doc_id]);
            }
        }
    } catch (\Throwable $e) {
        error_log('[edok_sync_rachunki_umow] ' . $e->getMessage());
    }
}

/**
 * Lista płac w Preliminarzu oznaczona jako „Opłacona” → wszystkie jeszcze niewypłacone pozycje
 * odnotowane jako wypłacone (z adnotacją); cofnięcie „Opłacony” cofa tylko te odnotowania.
 */
function edok_lista_plac_oplacona(int $doc_id, bool $oplacona): void {
    $u = current_user();
    if ($oplacona) {
        db_exec("UPDATE edok_wyplaty SET paid_at = datetime('now'), paid_by = ?, paid_comment = 'Preliminarz: lista opłacona' WHERE doc_id = ? AND paid_at IS NULL",
            [(int)($u['id'] ?? 0), $doc_id]);
    } else {
        db_exec("UPDATE edok_wyplaty SET paid_at = NULL, paid_by = NULL, paid_comment = '' WHERE doc_id = ? AND paid_comment = 'Preliminarz: lista opłacona'", [$doc_id]);
    }
}

// ── Składki ZUS ───────────────────────────────────────────────────────────────
// Przelew na numer rachunku składkowego (NRS — jeden, indywidualny rachunek płatnika
// dla wszystkich składek). Bez obiegu akceptacji: kwota wynika z rozliczonych rachunków
// i umów (deklaracja DRA). NRS w konfiguracji organizacji (org_setting 'zus_nrs');
// dopóki jej nie ma, używany jest numer domyślny podany przez użytkownika, ale przed
// pierwszym przelewem trzeba go potwierdzić — potwierdzenie zapisuje go w konfiguracji.

const EDOK_ZUS_ODBIORCA    = 'ZAKŁAD UBEZPIECZEŃ SPOŁECZNYCH';
const EDOK_ZUS_NRS_DOMYSLNY = '90600000020260017343570539';

/** NRS z konfiguracji ('' = nieskonfigurowany). */
function edok_zus_nrs_config(): string {
    return preg_replace('/\D/', '', (string) org_setting('zus_nrs'));
}

/** NRS do użycia: z konfiguracji, a gdy brak — domyślny (wymaga potwierdzenia). */
function edok_zus_nrs(): string {
    return edok_zus_nrs_config() ?: EDOK_ZUS_NRS_DOMYSLNY;
}

/** Okres składek domyślnie: poprzedni miesiąc (RRRR-MM). */
function edok_zus_okres_domyslny(): string {
    return date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
}

/** Tytuł przelewu składek: „Składki ZUS za MM/RRRR”. */
function edok_zus_tytul(string $okres): string {
    return 'Składki ZUS za ' . edok_okres_label($okres);
}

/** Wiersz przelewu ZUS w kształcie dokumentu EODoK (dla edok_przelewy_export()). */
function edok_zus_row(string $okres, string $kwota, string $nrs): array {
    return [
        'id'               => 0,
        'number'           => 'ZUS-' . str_replace('-', '', $okres),
        'kierunek'         => 'wydatek',
        'typ_dokumentu'    => 'skladki_zus',
        'kontrahent_nazwa' => EDOK_ZUS_ODBIORCA,
        'kontrahent_nip'   => '',
        'rachunek_bankowy' => preg_replace('/\D/', '', $nrs),
        'kwota_brutto'     => number_format(_edok_kwota_float($kwota), 2, ',', ''),
        'waluta'           => 'PLN',
        '_tytul'           => edok_zus_tytul($okres),
    ];
}

/**
 * Wysyła przeglądarce wygenerowane pliki przelewów: jeden plik bezpośrednio
 * (z kodowaniem wg formatu), kilka — spakowane w ZIP. Kończy żądanie (exit).
 */
function edok_send_przelew_files(array $pliki, string $zip_name): void {
    if (count($pliki) === 1) {
        $fn = array_key_first($pliki);
        header(match (true) {
            str_starts_with($fn, 'Millenet') => 'Content-Type: text/csv; charset=UTF-8',
            str_starts_with($fn, 'ELIXIR-O') => 'Content-Type: text/plain; charset=windows-1250',
            default                          => 'Content-Type: text/plain; charset=ISO-8859-2',
        });
        header('Content-Disposition: attachment; filename="' . $fn . '"');
        header('Content-Length: ' . strlen(reset($pliki)));
        echo reset($pliki);
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'przel');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Nie udało się utworzyć archiwum ZIP.');
    foreach ($pliki as $fn => $c) $zip->addFromString($fn, $c);
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $zip_name . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/**
 * Obsługa formularza „Przelew składek ZUS” (edok/add.php?tryb=zus): walidacja,
 * potwierdzenie NRS przy pierwszym przelewie (zapis do konfiguracji), ostrzeżenie
 * o drugim przelewie za ten sam okres, płatność mieszana (plik na rachunek), wpis
 * do rejestru edok_zus_przelewy i pobranie pliku (exit). Przy błędach zwraca stan
 * formularza do ponownego wyświetlenia (komunikat we flash).
 */
function edok_zus_handle_post(): array {
    $rachunki_ok = [];
    foreach (edok_rachunki_list() as $r) $rachunki_ok[preg_replace('/\D/', '', $r['nrb'])] = $r;
    $okres    = (string)($_POST['okres'] ?? '');
    $mieszana = !empty($_POST['mieszana']);
    $format   = isset(EDOK_PRZELEWY_FORMATY[$_POST['format'] ?? '']) ? $_POST['format'] : 'auto';
    $czesci   = [];
    $rach_in  = $mieszana ? (array)($_POST['m_rachunek'] ?? []) : [(string)($_POST['rachunek'] ?? '')];
    $kw_in    = $mieszana ? (array)($_POST['m_kwota'] ?? [])    : [(string)($_POST['kwota'] ?? '')];
    foreach ($rach_in as $i => $nrb) {
        $nrb = preg_replace('/\D/', '', (string)$nrb);
        $kw  = trim((string)($kw_in[$i] ?? ''));
        if ($nrb === '' && $kw === '') continue;
        $czesci[] = ['nrb' => $nrb, 'kwota' => $kw];
    }
    $zus_form = ['okres' => $okres, 'mieszana' => $mieszana, 'format' => $format, 'czesci' => $czesci,
                 'kwota' => (string)($_POST['kwota'] ?? ''), 'rachunek' => (string)($_POST['rachunek'] ?? ''),
                 'zus_nrs' => (string)($_POST['zus_nrs'] ?? ''), 'dup' => []];

    $errors = [];
    if (edok_okres_label($okres) === '') $errors[] = 'Wybierz okres składek.';
    if (!$czesci) $errors[] = 'Podaj kwotę i rachunek, z którego ma pójść przelew.';
    foreach ($czesci as $c) {
        if (!isset($rachunki_ok[$c['nrb']]))   $errors[] = 'Wybierz rachunek organizacji dla każdej części płatności.';
        if (_edok_kwota_float($c['kwota']) <= 0) $errors[] = 'Każda część płatności musi mieć kwotę większą od zera.';
    }
    // NRS: z konfiguracji, a przy pierwszym przelewie z formularza (domyślnie numer organizacji) — zapisywany bez
    // osobnego potwierdzania: składki wynikają z rozliczonych rachunków i umów (decyzja użytkownika 2026-11-02).
    $nrs = edok_zus_nrs_config();
    if ($nrs === '') {
        $nrs = preg_replace('/\D/', '', (string)($_POST['zus_nrs'] ?? '')) ?: EDOK_ZUS_NRS_DOMYSLNY;
        if (!edok_nrb_valid($nrs)) $errors[] = 'Podaj prawidłowy numer rachunku składkowego ZUS.';
    }
    // Drugi przelew za ten sam okres: tylko informacja na formularzu (np. wyrównanie), nie blokada.
    $zus_form['dup'] = edok_okres_label($okres) !== '' ? edok_zus_przelewy($okres) : [];
    if ($errors) {
        flash_set('warning', implode(' ', array_unique($errors)));
    } else {
        try {
            if (!edok_zus_nrs_config()) {
                org_setting_set('zus_nrs', $nrs);
            }
            $grupy = [];
            foreach ($czesci as $c) $grupy[$c['nrb']] = ($grupy[$c['nrb']] ?? 0) + _edok_kwota_float($c['kwota']);
            $stamp = date('Y-m-d_His');
            $pliki = [];
            $user  = current_user();
            foreach ($grupy as $nrb => $kw) {
                $kwota = number_format($kw, 2, ',', '');
                $plik  = edok_przelewy_export([edok_zus_row($okres, $kwota, $nrs)], (string)$nrb, $format);
                if ($plik['content'] === '') continue;
                $pliki[edok_przelewy_nazwa_pliku($plik, (string)$nrb, 'ZUS_' . str_replace('-', '', $okres) . '_' . $plik['prefix'] . '_' . substr((string)$nrb, -4) . '_' . $stamp . '.' . $plik['ext'])] = $plik['content'];
                db_insert('edok_zus_przelewy', [
                    'okres' => $okres, 'kwota' => $kwota, 'nrs' => $nrs, 'rachunek_z' => (string)$nrb,
                    'format' => $plik['prefix'], 'tytul' => edok_zus_tytul($okres),
                    'user_id' => (int)($user['id'] ?? 0) ?: null, 'user_name' => (string)($user['name'] ?? ''),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
            if (!$pliki) throw new RuntimeException('Nie udało się wygenerować pliku przelewu.');
            edok_send_przelew_files($pliki, 'ZUS_' . str_replace('-', '', $okres) . '_' . $stamp . '.zip');
        } catch (\Throwable $e) {
            flash_set('danger', 'Błąd eksportu przelewu ZUS: ' . $e->getMessage());
        }
    }
    return $zus_form;
}

// ── Szybka akceptacja operacji banku (opłaty, odsetki) ─────────────────────────
// Decyzja użytkownika 2026-11-02: dokumenty z wyciągu rozpoznane jako operacje banku zatwierdza się
// JEDNYM przyciskiem — użytkownik wskazuje tylko rodzaj działalności (i projekt, gdy „projekt”);
// kwoty dopełnia system (netto = brutto, VAT 0), a wszystkie etapy podpisuje edok_sign_all()
// (PIN albo aktywna sesja PIN). ZUS i podatek nie trafiają do obiegu w ogóle (pomijane na wyciągu).

const EDOK_TYPY_BANKOWE = ['oplata_bankowa'];

/** Typy, dla których skan dokumentu źródłowego NIE jest wymagany: darowizna i wyciąg (dowodem jest wpływ na rachunek), operacje banku. */
const EDOK_TYPY_BEZ_SKANU = ['darowizna', 'wyciag_bankowy', 'oplata_bankowa', 'przelew_wlasny', 'wplata_wlasna'];

/** Przelewy i wpłaty własne: akceptacja uproszczona (jeden PIN, dane dopełnia system) i skrócona karta na wydruku. */
const EDOK_TYPY_UPROSZCZONE = ['przelew_wlasny', 'wplata_wlasna'];

function edok_doc_wlasny(array $doc): bool {
    return in_array((string)($doc['typ_dokumentu'] ?? ''), EDOK_TYPY_UPROSZCZONE, true);
}

/** Dokument z szybką akceptacją wszystkich etapów: operacja banku albo przelew / wpłata własna. */
function edok_doc_uproszczony(array $doc): bool {
    return edok_doc_bankowy($doc) || edok_doc_wlasny($doc);
}

/** Zmiana typu dokumentu w obiegu na przelew własny albo wpłatę własną (bez decyzji na etapach). Zwraca błąd albo null. */
function edok_doc_make_wlasny(array $doc, string $typ): ?string {
    if (!in_array($typ, EDOK_TYPY_UPROSZCZONE, true)) return 'Nieznany typ.';
    if (($doc['status'] ?? '') !== 'w_obiegu') return 'Typ zmienisz tylko w dokumencie w obiegu.';
    foreach (($doc['steps'] ?? []) as $st) if (in_array($st['status'] ?? null, ['ok', 'uwagi', 'odrzucono'], true)) return 'Dokument ma już decyzje na etapach — zmień typ po cofnięciu decyzji.';
    $kier = $typ === 'wplata_wlasna' ? 'przychod' : (string)($doc['kierunek'] ?: 'wydatek');
    db_update('edok_documents', ['typ_dokumentu' => $typ, 'kierunek' => $kier, 'updated_at' => date('Y-m-d H:i:s')], (int)$doc['id']);
    edok_log((int)$doc['id'], 'edit', '', $doc['status'], $doc['status'], 'Typ dokumentu: „' . (EDOK_TYPES[$doc['typ_dokumentu']] ?? $doc['typ_dokumentu']) . '” → „' . EDOK_TYPES[$typ] . '” (akceptacja uproszczona).');
    return null;
}

/**
 * Czy dokument wymaga skanu dokumentu źródłowego (decyzje użytkownika 2026-11-02): nie dla darowizn, wyciągów,
 * operacji banku ani dokumentów powstałych z operacji na wyciągu (operacja w edok_bank_tx jest dowodem źródłowym).
 */
function edok_doc_wymaga_skanu(array $doc): bool {
    if (in_array((string)($doc['typ_dokumentu'] ?? ''), EDOK_TYPY_BEZ_SKANU, true)) return false;
    if (($doc['kierunek'] ?? 'wydatek') === 'przychod') return false;   // dowodem wpływu jest wyciąg
    if (edok_doc_bankowy($doc)) return false;
    if (!empty($doc['id'])) { try { if (db_one("SELECT id FROM edok_bank_tx WHERE doc_id = ?", [(int)$doc['id']])) return false; } catch (\Throwable $e) {} }
    return true;
}

function edok_doc_bankowy(array $doc): bool {
    return in_array((string)($doc['typ_dokumentu'] ?? ''), EDOK_TYPY_BANKOWE, true)
        || (($doc['kierunek'] ?? 'wydatek') === 'przychod' && str_starts_with((string)($doc['description'] ?? ''), 'Odsetki bankowe'));
}

/** @return array{signed: string[], stopped: ?string, error: ?string} */
function edok_bank_quick_accept(int $doc_id, int $user_id, string $rodzaj, string $projekt, string $pin): array {
    $doc = edok_get($doc_id);
    if (!$doc) return ['signed' => [], 'stopped' => null, 'error' => 'Nie znaleziono dokumentu.'];
    if (!edok_doc_uproszczony($doc)) return ['signed' => [], 'stopped' => null, 'error' => 'Szybka akceptacja dotyczy operacji banku oraz przelewów i wpłat własnych.'];
    $wlasny = edok_doc_wlasny($doc);
    if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$rodzaj])) return ['signed' => [], 'stopped' => null, 'error' => 'Wskaż rodzaj działalności.'];
    if ($rodzaj === 'projekt' && trim($projekt) === '') return ['signed' => [], 'stopped' => null, 'error' => 'Przy rodzaju „Projekt / działanie” podaj nazwę projektu.'];
    $brutto = trim((string)$doc['kwota_brutto']);
    $upd = ['rodzaj_dzialalnosci' => $rodzaj, 'projekt' => $rodzaj === 'projekt' ? trim($projekt) : '', 'updated_at' => date('Y-m-d H:i:s')];
    if (trim((string)$doc['kwota_netto']) === '' && $brutto !== '') $upd['kwota_netto'] = $brutto;
    if (trim((string)$doc['kwota_vat']) === '')   $upd['kwota_vat'] = '0,00';
    if (trim((string)$doc['description']) === '') $upd['description'] = ($wlasny ? EDOK_TYPES[$doc['typ_dokumentu']] : 'Operacja banku') . ' (' . ($doc['title'] ?? '') . ')';
    if ($wlasny && trim((string)$doc['kontrahent_nazwa']) === '') $upd['kontrahent_nazwa'] = defined('ORG_NAME') ? ORG_NAME : 'Fundacja';
    if (trim((string)$doc['nr_faktury']) === '')  $upd['nr_faktury'] = 'wyciąg';
    if (($doc['kierunek'] ?? 'wydatek') === 'przychod' && trim((string)($doc['zrodlo_przychodu'] ?? '')) === '') $upd['zrodlo_przychodu'] = $wlasny ? (trim((string)$doc['kontrahent_nazwa']) ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja')) . ' — ' . mb_strtolower(EDOK_TYPES[$doc['typ_dokumentu']]) : 'PKO Bank Polski S.A. — odsetki';
    if (trim((string)$doc['data_wplywu'] ?? '') === '' && !empty($doc['data_wystawienia'])) $upd['data_wplywu'] = $doc['data_wystawienia'];
    db_update('edok_documents', $upd, $doc_id);
    edok_log($doc_id, 'bank_quick', '', '', '', ($wlasny ? 'Akceptacja uproszczona (' . mb_strtolower(EDOK_TYPES[$doc['typ_dokumentu']]) . ')' : 'Szybka akceptacja operacji banku') . ': rodzaj działalności „' . EDOK_RODZAJ_DZIALALNOSCI[$rodzaj] . '”' . ($rodzaj === 'projekt' ? ' (' . trim($projekt) . ')' : '') . '; dane dopełnione automatycznie.');
    return edok_sign_all($doc_id, $user_id, $pin, $wlasny ? 'Akceptacja uproszczona: ' . mb_strtolower(EDOK_TYPES[$doc['typ_dokumentu']]) . '.' : 'Operacja banku — szybka akceptacja.');
}

/** Operacje banku czekające w obiegu (opłaty, odsetki) — do zbiorczego przycisku „Zatwierdź operacje bankowe”. */
function edok_bank_docs_pending(): array {
    $out = [];
    foreach (db_all("SELECT * FROM edok_documents WHERE status = 'w_obiegu' AND (typ_dokumentu IN ('" . implode("','", EDOK_TYPY_BANKOWE) . "') OR description LIKE 'Odsetki bankowe%') ORDER BY id") as $d) {
        if (edok_doc_bankowy($d)) $out[] = $d;
    }
    return $out;
}

/**
 * Oznacza dokument z listy jako operację banku (zaznaczenie ręczne): wydatek → typ „Opłata bankowa”,
 * przychód → „Odsetki bankowe”; nieznany kontrahent → PKO Bank Polski S.A. Uczy wzorzec tytułu
 * (edok_bank_wzorzec_learn), żeby następny import rozpoznał taką operację sam. Zwraca true, gdy zmieniono.
 */
function edok_doc_make_bankowy(array $doc, int $user_id): bool {
    if (edok_doc_bankowy($doc)) return false;
    $jest_przychod = ($doc['kierunek'] ?? 'wydatek') === 'przychod';
    $tytul = trim((string)($doc['title'] ?? ''));
    $upd = ['updated_at' => date('Y-m-d H:i:s')];
    if ($jest_przychod) { $upd['typ_dokumentu'] = 'inny_przychod'; $upd['description'] = 'Odsetki bankowe — ' . (trim((string)$doc['description']) !== '' ? trim((string)$doc['description']) : $tytul); }
    else { $upd['typ_dokumentu'] = 'oplata_bankowa'; if (!str_starts_with((string)$doc['description'], 'Opłata bankowa')) $upd['description'] = 'Opłata bankowa PKO — ' . (trim((string)$doc['description']) !== '' ? trim((string)$doc['description']) : $tytul); }
    $k = trim((string)($doc['kontrahent_nazwa'] ?? ''));
    if ($k === '' || str_starts_with($k, '(nieznany')) $upd['kontrahent_nazwa'] = 'PKO Bank Polski S.A.';
    db_update('edok_documents', $upd, (int)$doc['id']);
    $wz = null;
    if (function_exists('edok_bank_wzorzec_learn')) {
        // tytuł operacji = część przed „ — wpłacający/odbiorca” (edok_mt940_create_doc)
        $op = trim((string)preg_split('/\s+—\s+(wpłacający|odbiorca):/u', $tytul)[0]);
        $wz = edok_bank_wzorzec_learn($jest_przychod ? 'odsetki_bankowe' : 'oplata_bankowa', $op);
        $tx = db_one("SELECT id FROM edok_bank_tx WHERE doc_id = ?", [(int)$doc['id']]);
        if ($tx) db_exec("UPDATE edok_bank_tx SET kategoria=? WHERE id=?", [$jest_przychod ? 'odsetki_bankowe' : 'oplata_bankowa', (int)$tx['id']]);
    }
    edok_log((int)$doc['id'], 'bank_mark', '', '', '', 'Oznaczono ręcznie jako operację banku (' . ($jest_przychod ? 'odsetki' : 'opłata bankowa') . ')' . ($wz ? '; zapamiętano wzorzec „' . $wz . '”' : '') . '.');
    return true;
}

/**
 * Zbiorcza akceptacja operacji banku jednym PIN-em (albo sesją PIN): ten sam rodzaj działalności dla wszystkich.
 * Bez $ids — wszystkie rozpoznane operacje banku w obiegu; z $ids — zaznaczone na liście dokumenty w obiegu,
 * które najpierw są oznaczane jako operacje banku (edok_doc_make_bankowy), nawet gdy import ich nie rozpoznał.
 * @return array{ok: string[], stopped: array<string,string>, error: ?string}
 */
function edok_bank_quick_accept_all(int $user_id, string $rodzaj, string $projekt, string $pin, array $ids = []): array {
    $out = ['ok' => [], 'stopped' => [], 'error' => null];
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($ids) {
        $docs = db_all("SELECT * FROM edok_documents WHERE status = 'w_obiegu' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id", $ids);
        foreach ($docs as $d) edok_doc_make_bankowy($d, $user_id);
        $docs = $docs ? db_all("SELECT * FROM edok_documents WHERE id IN (" . implode(',', array_fill(0, count($docs), '?')) . ") ORDER BY id", array_map(fn($d) => (int)$d['id'], $docs)) : [];
    } else {
        $docs = edok_bank_docs_pending();
    }
    if (!$docs) { $out['error'] = $ids ? 'Żaden z zaznaczonych dokumentów nie jest w obiegu.' : 'Brak operacji banku do zatwierdzenia.'; return $out; }
    foreach ($docs as $i => $d) {
        // pierwszy dokument weryfikuje PIN i otwiera sesję PIN (edok_sign_all), kolejne idą na sesji
        $res = edok_bank_quick_accept((int)$d['id'], $user_id, $rodzaj, $projekt, $i === 0 ? $pin : '');
        if ($res['error'] !== null) { if ($i === 0) { $out['error'] = $res['error']; return $out; } $out['stopped'][$d['number']] = $res['error']; continue; }
        if ($res['stopped']) $out['stopped'][$d['number']] = $res['stopped']; else $out['ok'][] = $d['number'];
    }
    return $out;
}

// ── Kontrola składek ZUS i zaliczek PIT per okres (Preliminarz) ───────────────
// Oczekiwane kwoty to SZACUNEK z rachunków umów zlecenie za okres (zlecenie_rachunki.okres_od/do):
//   ZUS = część organizacji 23,14 % + część zleceniobiorcy 13,71 % + zdrowotna 9 % od (brutto − 13,71 %), gdy umowa
//         ma zus_skladki; bez ZUS — 0 (umowa bez tytułu do ubezpieczeń, np. student do 26 lat);
//   PIT = zaliczka_podatek z umowy (gdy wpisana), inaczej 12 % od (brutto − składki społeczne − 20 % KUP);
//         zwolnienie_wiek (ulga dla młodych) → 0.
// Stawki jak w includes/oplacalnosc.php (OPLACALNOSC_TAX_MODELS['zlecenie']). To podpowiedź do porównania
// z przelewem, nie deklaracja — DRA/PIT-4R liczy księgowość.

function edok_zus_us_stawki(): array {
    if (!defined('OPLACALNOSC_TAX_MODELS')) { $f = __DIR__ . '/oplacalnosc.php'; if (is_file($f)) require_once $f; }
    $t = defined('OPLACALNOSC_TAX_MODELS') ? (OPLACALNOSC_TAX_MODELS['zlecenie'] ?? []) : [];
    return ['org_zus' => (float)($t['org_zus'] ?? 0.2314), 'emp_social' => (float)($t['emp_social'] ?? 0.1371), 'emp_health' => (float)($t['emp_health'] ?? 0.09), 'emp_kup' => (float)($t['emp_kup'] ?? 0.20), 'emp_it' => (float)($t['emp_it'] ?? 0.12)];
}

/**
 * Szacunek ZUS i PIT z rachunków za okres RRRR-MM.
 * @return array{okres: string, rachunki: int, brutto: float, zus: float, pit: float, pozycje: list<array>}
 */
function edok_zus_us_oczekiwane(string $okres): array {
    require_once __DIR__ . '/zlecenie_rachunki.php';
    $st  = edok_zus_us_stawki();
    $out = ['okres' => $okres, 'rachunki' => 0, 'brutto' => 0.0, 'zus' => 0.0, 'pit' => 0.0, 'pozycje' => []];
    if (!preg_match('/^\d{4}-\d{2}$/', $okres)) return $out;
    $rows = db_all("SELECT r.*, c.numer_umowy, c.imie_nazwisko, c.zus_skladki, c.zwolnienie_wiek, c.zaliczka_podatek, c.tytul_ubezpieczenia
                    FROM zlecenie_rachunki r JOIN umowy_zlecenie c ON c.id = r.contract_id
                    WHERE r.contract_type = 'zlecenie' AND COALESCE(r.status,'') NOT IN ('odrzucony') AND COALESCE(r.test_mode,0) = 0");
    foreach ($rows as $r) {
        $months = rachunek_okres_months($r);
        if (!in_array($okres, $months, true)) continue;
        $brutto = _edok_kwota_float((string)$r['kwota_brutto']) / max(1, count($months));   // rachunek za kilka miesięcy: po równo
        $zus = 0.0; $social = 0.0;
        if (!empty($r['zus_skladki'])) {
            $social = round($brutto * $st['emp_social'], 2);
            $zus = round($brutto * $st['org_zus'] + $social + ($brutto - $social) * $st['emp_health'], 2);
        }
        $pit = 0.0;
        if (empty($r['zwolnienie_wiek'])) {
            $pit = (float)str_replace(',', '.', (string)($r['zaliczka_podatek'] ?? '')) > 0 && count($months) === 1
                 ? round((float)str_replace(',', '.', (string)$r['zaliczka_podatek']), 2)
                 : round(max(0.0, $brutto - $social - round($brutto * $st['emp_kup'], 2)) * $st['emp_it'], 2);
        }
        $out['rachunki']++; $out['brutto'] += $brutto; $out['zus'] += $zus; $out['pit'] += $pit;
        $out['pozycje'][] = ['rachunek' => (string)$r['numer'], 'umowa' => (string)$r['numer_umowy'], 'osoba' => (string)$r['imie_nazwisko'], 'brutto' => round($brutto, 2), 'zus' => $zus, 'pit' => $pit, 'zus_on' => !empty($r['zus_skladki']), 'ulga' => !empty($r['zwolnienie_wiek'])];
    }
    foreach (['brutto', 'zus', 'pit'] as $k) $out[$k] = round($out[$k], 2);
    return $out;
}

/** Okres (RRRR-MM) z tytułu/adnotacji operacji: „za MM/RRRR”, „MM/RRRR”, „RRRR-MM”; null = brak. */
function edok_bank_okres_z_tytulu(string $tytul): ?string {
    if (preg_match('/(\d{2})\/(\d{4})/', $tytul, $m)) return $m[2] . '-' . $m[1];
    if (preg_match('/(\d{4})-(\d{2})\b/', $tytul, $m)) return $m[1] . '-' . $m[2];
    return null;
}

/**
 * Operacje z wyciągu kategorii zus / podatek_us dla okresu: po okresie w tytule, a gdy go nie ma — po dacie
 * (przelew za okres idzie zwykle w następnym miesiącu, do 15./20.). @return array{suma: float, tx: list<array>}
 */
function edok_bank_tx_dla_okresu(string $kod, string $okres): array {
    $out = ['suma' => 0.0, 'tx' => []];
    try { $rows = db_all("SELECT * FROM edok_bank_tx WHERE kategoria = ? AND znak = 'D' ORDER BY data_waluty", [$kod]); } catch (\Throwable $e) { return $out; }
    $next = date('Y-m', strtotime($okres . '-01 +1 month'));
    foreach ($rows as $t) {
        $ot = edok_bank_okres_z_tytulu((string)$t['tytul']);
        $hit = $ot !== null ? $ot === $okres : (substr((string)$t['data_waluty'], 0, 7) === $next);
        if (!$hit) continue;
        $out['suma'] += (float)$t['kwota']; $out['tx'][] = $t;
    }
    $out['suma'] = round($out['suma'], 2);
    return $out;
}

/**
 * Pełna kontrola okresu: szacunek z rachunków, przelewy ZUS z rejestru (edok_zus_przelewy), zobowiązania US
 * (us_zobowiazania PIT-4R), operacje z wyciągu i wynik: 'ok' / 'brak' / 'roznica' / 'brak_rachunkow'.
 */
function edok_zus_us_kontrola(string $okres): array {
    $exp = edok_zus_us_oczekiwane($okres);
    $zus_reg = db_all("SELECT * FROM edok_zus_przelewy WHERE okres = ? ORDER BY id", [$okres]);
    $zus_reg_suma = round(array_sum(array_map(fn($r) => _edok_kwota_float((string)$r['kwota']), $zus_reg)), 2);
    $zus_bank = edok_bank_tx_dla_okresu('zus', $okres);
    $us_zob = []; $us_zob_suma = 0.0;
    try {
        [$y, $m] = array_map('intval', explode('-', $okres));
        $us_zob = db_all("SELECT * FROM us_zobowiazania WHERE formularz IN ('pit4r','pit8ar') AND okres_typ = 'M' AND okres_rok = ? AND okres_nr = ? AND status <> 'anulowany' ORDER BY id", [$y, $m]);
        $us_zob_suma = round(array_sum(array_map(fn($z) => _edok_kwota_float((string)$z['kwota']), $us_zob)), 2);
    } catch (\Throwable $e) {}
    $us_bank = edok_bank_tx_dla_okresu('podatek_us', $okres);
    $ocena = function (float $exp, float $bank, float $reg) {
        if ($exp < 0.005 && $bank < 0.005 && $reg < 0.005) return 'nd';
        if ($bank < 0.005) return $reg > 0.005 ? 'zlecony' : 'brak';
        return abs($bank - ($reg > 0.005 ? $reg : $exp)) <= max(1.0, 0.02 * max($exp, $reg)) ? 'ok' : 'roznica';
    };
    return [
        'okres' => $okres, 'label' => edok_okres_label($okres), 'szacunek' => $exp,
        'zus' => ['oczekiwane' => $exp['zus'], 'rejestr' => $zus_reg, 'rejestr_suma' => $zus_reg_suma, 'bank' => $zus_bank, 'stan' => $exp['rachunki'] ? $ocena($exp['zus'], $zus_bank['suma'], $zus_reg_suma) : ($zus_bank['suma'] > 0.005 ? 'ok' : 'brak_rachunkow')],
        'us'  => ['oczekiwane' => $exp['pit'], 'rejestr' => $us_zob, 'rejestr_suma' => $us_zob_suma, 'bank' => $us_bank, 'stan' => $exp['rachunki'] ? $ocena($exp['pit'], $us_bank['suma'], $us_zob_suma) : ($us_bank['suma'] > 0.005 ? 'ok' : 'brak_rachunkow')],
    ];
}

const EDOK_ZUS_US_STANY = [
    'ok'             => ['label' => 'zgodne z wyciągiem',      'class' => 'text-bg-success'],
    'zlecony'        => ['label' => 'zlecony, brak na wyciągu', 'class' => 'text-bg-info'],
    'brak'           => ['label' => 'BRAK przelewu',            'class' => 'text-bg-danger'],
    'roznica'        => ['label' => 'różnica kwot',             'class' => 'text-bg-warning'],
    'brak_rachunkow' => ['label' => 'brak rachunków',           'class' => 'text-bg-secondary'],
    'nd'             => ['label' => 'nie dotyczy',              'class' => 'text-bg-light border'],
];

/**
 * Operacja z wyciągu (zus / podatek_us) → rejestr: przelew ZUS za okres dostaje bank_tx_id i zaplacono_at,
 * zobowiązanie US (ta sama kwota, otwarte) przechodzi na „zapłacony” z datą operacji. Zwraca opis albo null.
 */
function edok_bank_tx_rozlicz_rejestr(array $tx): ?string {
    $kw = abs((float)$tx['kwota']);
    $okres = edok_bank_okres_z_tytulu((string)$tx['tytul']);
    if (($tx['kategoria'] ?? '') === 'zus') {
        $cand = db_all("SELECT * FROM edok_zus_przelewy WHERE COALESCE(bank_tx_id,0) = 0 ORDER BY id DESC LIMIT 50");
        foreach ($cand as $z) {
            if (abs(_edok_kwota_float((string)$z['kwota']) - $kw) > 0.01) continue;
            if ($okres !== null && $z['okres'] !== $okres) continue;
            db_update('edok_zus_przelewy', ['bank_tx_id' => (int)$tx['id'], 'zaplacono_at' => (string)$tx['data_waluty']], (int)$z['id']);
            return 'ZUS za ' . edok_okres_label($z['okres']) . ' — przelew z rejestru potwierdzony wyciągiem';
        }
        return null;
    }
    if (($tx['kategoria'] ?? '') === 'podatek_us') {
        try {
            $cand = db_all("SELECT * FROM us_zobowiazania WHERE status IN ('do_zaplaty','zlecony') ORDER BY termin, id");
        } catch (\Throwable $e) { return null; }
        foreach ($cand as $z) {
            if (abs(_edok_kwota_float((string)$z['kwota']) - $kw) > 0.01) continue;
            if ($okres !== null && (string)$z['okres_typ'] === 'M' && sprintf('%04d-%02d', (int)$z['okres_rok'], (int)$z['okres_nr']) !== $okres) continue;
            $f = dirname(__DIR__) . '/modules/us_przelewy/logic/usPrzelewy.php';
            if (is_file($f)) { require_once $f; $e = uspSetStatus((int)$z['id'], 'zaplacony', (string)$tx['data_waluty']); if ($e === null) { try { uspLog((int)$z['id'], 'bank', 'Zapłata potwierdzona wyciągiem (operacja ' . $tx['numer_operacji'] . ')'); } catch (\Throwable $x) {} return 'US ' . strtoupper((string)$z['sfp']) . ' — zobowiązanie oznaczone jako zapłacone'; } }
            return null;
        }
    }
    return null;
}

/**
 * WSZYSTKIE umowy (także bez numeru w Rejestrze Umów) — do popupu „Wpływ na podstawie umowy”. Pola jak w
 * all_contracts_registry() + 'numer' (nr RU, a gdy go nie ma — numer umowy albo #id). Umowy ukryte pomijane.
 */
function edok_umowy_wszystkie(): array {
    $rows = [];
    foreach (CONTRACT_TYPES as $slug => $label) {
        $table  = table_for_type($slug);
        $fields = CONTRACT_REGISTRY_FIELDS[$slug] ?? ['name_col' => 'numer_umowy', 'opiekun_col' => 'opiekun'];
        $hidden = function_exists('contractHiddenSql') ? contractHiddenSql($table) : '';   // zaczyna się od „ AND”
        try {
            $r = db_all("SELECT id, nr_rejestru, numer_umowy, status, data_zawarcia, {$fields['name_col']} AS strona FROM {$table} WHERE 1=1{$hidden} ORDER BY id DESC");
        } catch (\Throwable $e) {
            try { $r = db_all("SELECT id, nr_rejestru, numer_umowy, status, data_zawarcia, {$fields['name_col']} AS strona FROM {$table} ORDER BY id DESC"); } catch (\Throwable $e2) { continue; }
        }
        foreach ($r as $row) {
            $row['contract_type'] = $slug; $row['contract_type_label'] = $label;
            $row['numer'] = trim((string)$row['nr_rejestru']) ?: (trim((string)$row['numer_umowy']) ?: ('#' . (int)$row['id']));
            $rows[] = $row;
        }
    }
    return $rows;
}

/** Umowa po typie i id (wszystkie umowy, patrz edok_umowy_wszystkie()); null = brak. */
function edok_umowa_find(string $type, int $id): ?array {
    if ($type === '' || $id <= 0 || !isset(CONTRACT_TYPES[$type])) return null;
    $fields = CONTRACT_REGISTRY_FIELDS[$type] ?? ['name_col' => 'numer_umowy'];
    try { $row = db_one("SELECT id, nr_rejestru, numer_umowy, status, data_zawarcia, {$fields['name_col']} AS strona FROM " . table_for_type($type) . " WHERE id = ?", [$id]); } catch (\Throwable $e) { return null; }
    if (!$row) return null;
    $row['contract_type'] = $type; $row['contract_type_label'] = CONTRACT_TYPES[$type];
    $row['numer'] = trim((string)$row['nr_rejestru']) ?: (trim((string)$row['numer_umowy']) ?: ('#' . $id));
    return $row;
}

/** Przelewy ZUS wygenerowane za dany okres (albo ostatnie 12). */
function edok_zus_przelewy(string $okres = ''): array {
    return $okres !== ''
        ? db_all("SELECT * FROM edok_zus_przelewy WHERE okres = ? ORDER BY id DESC", [$okres])
        : db_all("SELECT * FROM edok_zus_przelewy ORDER BY id DESC LIMIT 12");
}

// ── Proformy ──────────────────────────────────────────────────────────────────

/** Proformy, które można wskazać w fakturze końcowej (nieodrzucone, jeszcze bez faktury). $keep_id — aktualnie wybrana, zawsze na liście. */
function edok_proformy_do_rozliczenia(?int $keep_id = null, ?int $exclude_doc_id = null): array {
    return db_all(
        "SELECT p.id, p.number, p.nr_faktury, p.kontrahent_nazwa, p.kontrahent_nip, p.kwota_brutto, p.waluta, p.status, p.status_platnosci
           FROM edok_documents p
          WHERE p.typ_dokumentu = 'proforma' AND p.status NOT IN ('odrzucony','wycofany')
            AND (p.id = ? OR NOT EXISTS (
                SELECT 1 FROM edok_documents f WHERE f.proforma_id = p.id AND f.status NOT IN ('odrzucony','wycofany') AND f.id <> ?))
          ORDER BY p.id DESC LIMIT 300",
        [$keep_id ?? 0, $exclude_doc_id ?? 0]
    );
}

/** Faktura końcowa powiązana z proformą (albo null). */
function edok_proforma_faktura(int $proforma_id): ?array {
    return db_one("SELECT * FROM edok_documents WHERE proforma_id = ? AND status NOT IN ('odrzucony','wycofany') ORDER BY id DESC LIMIT 1", [$proforma_id]) ?: null;
}

/** Walidacja wskazanej proformy dla faktury końcowej — zwraca [id|null, błędy]. */
function edok_proforma_from_post(array $post, string $typ_dokumentu, ?int $doc_id = null): array {
    if (empty($post['na_proformie'])) return [null, []]; // opcja „Już opłacona na podstawie proformy” niezaznaczona
    $id = (int)($post['proforma_id'] ?? 0);
    if (!$id) return [null, []];
    if (!in_array($typ_dokumentu, ['faktura_vat', 'rachunek'], true)) return [null, ['Proformę może rozliczać tylko faktura VAT lub rachunek.']];
    foreach (edok_proformy_do_rozliczenia(null, $doc_id) as $p) if ((int)$p['id'] === $id) return [$id, []];
    return [null, ['Wybrana proforma nie istnieje albo ma już fakturę końcową.']];
}

/** Etykieta statusu z uwzględnieniem proformy i zapłaty przed akceptacją. */
function edok_status_label(array $doc): string {
    $label = EDOK_STATUSES[$doc['status']]['label'] ?? $doc['status'];
    if (($doc['status'] ?? '') !== 'zaakceptowany' || ($doc['kierunek'] ?? 'wydatek') !== 'wydatek') return $label;
    if (($doc['typ_dokumentu'] ?? '') === 'proforma') {
        return edok_proforma_faktura((int)$doc['id']) ? 'Zaakceptowana do zapłaty (proforma rozliczona fakturą)' : 'Zaakceptowana do zapłaty (proforma — czeka na fakturę końcową)';
    }
    if (edok_zaplata_do_zwrotu($doc))     return 'Zaakceptowany do zwrotu kosztów i księgowania';
    if (!empty($doc['zaplacono_przed']))  return 'Zaakceptowany do księgowania (zapłacony przed akceptacją)';
    return $label;
}

/** Formaty pliku przelewów zbiorczych dostępne w Preliminarzu i na karcie dokumentu. */
const EDOK_PRZELEWY_FORMATY = [
    'auto'     => 'Automatycznie (wg banku rachunku nadawcy)',
    'elixir'   => 'ELIXIR-O — uniwersalny (inne banki)',
    'iso20022' => 'XML ISO 20022 (pain.001.001.03)',
    'ipko_xml' => 'XML ISO 20022 — iPKO biznes (pain.001.001.09)',
    'millennium_xml' => 'XML ISO 20022 — Millennium (Millenet dla Przedsiębiorstw)',
    'ipko'     => 'ELIXIR-O — iPKO biznes (PKO BP)',
    'millenet' => 'ELIXIR-O — Millenet (Bank Millennium)',
];

/**
 * Format pliku dla rachunku nadawcy przy wyborze „auto": numer rozliczeniowy
 * banku w NRB (cyfry 3–6) — 1020 = PKO BP, 1160 = Bank Millennium. Inne banki
 * dostają uniwersalny ELIXIR-O (edok_elixir_export()).
 */
function edok_przelewy_format_for_nrb(string $nrb, string $format = 'auto'): string {
    if ($format !== 'auto' && isset(EDOK_PRZELEWY_FORMATY[$format])) return $format;
    return match (substr(preg_replace('/\D/', '', $nrb), 2, 4)) {
        '1020'  => 'ipko',
        '1160'  => 'millenet',
        default => 'elixir',
    };
}

/**
 * Generuje plik przelewów dla jednego rachunku nadawcy w wybranym formacie.
 * Zwraca ['content' => …, 'prefix' => część nazwy pliku, 'ext' => …] — content
 * pusty, gdy żaden dokument nie nadaje się do eksportu.
 */
function edok_przelewy_export(array $docs, string $rachunek_zlecen_nrb, string $format = 'auto'): array {
    $format = edok_przelewy_format_for_nrb($rachunek_zlecen_nrb, $format);
    if ($format === 'millenet') {
        return ['content' => edok_millenet_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'Millenet', 'ext' => 'csv'];
    }
    if ($format === 'ipko_xml') {
        return ['content' => edok_ipko_iso20022_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'iPKO_ISO20022', 'ext' => 'xml'];
    }
    if ($format === 'millennium_xml') {
        return ['content' => edok_millennium_iso20022_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'Millennium_ISO20022', 'ext' => 'xml'];
    }
    if ($format === 'iso20022') {
        return ['content' => edok_iso20022_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'ISO20022', 'ext' => 'xml'];
    }
    if ($format === 'elixir') {
        return ['content' => edok_elixir_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'ELIXIR-O', 'ext' => 'pli'];
    }
    return ['content' => edok_ipko_biznes_export($docs, $rachunek_zlecen_nrb), 'prefix' => 'iPKO_biznes', 'ext' => 'txt'];
}

/**
 * Kolejny numer pliku przelewów dla PKO BP w bieżącym miesiącu (od 1 co miesiąc), zapisany
 * w ustawieniu „edok_pko_plik_nr” jako {"ym":"RRRR-MM","nr":N}. Czytane wprost z bazy, nie przez
 * org_setting() (ta trzyma wartość w pamięci — przy kilku plikach w jednym ZIP numery by się powtórzyły).
 */
function edok_pko_plik_nr(): int {
    $ym  = date('Y-m');
    $st  = json_decode((string)(db_one("SELECT value FROM settings WHERE key_ = 'edok_pko_plik_nr'")['value'] ?? ''), true);
    $nr  = (is_array($st) && ($st['ym'] ?? '') === $ym) ? (int)($st['nr'] ?? 0) + 1 : 1;
    org_setting_set('edok_pko_plik_nr', json_encode(['ym' => $ym, 'nr' => $nr]));
    return $nr;
}

/**
 * Nazwa pobieranego pliku przelewów. Dla PKO BP (formaty iPKO biznes .txt i XML):
 * „FEER-PKO_{nr kolejny w miesiącu, 3 cyfry}_{DD}_{MM}_{RR}_{GG}_{MM}_{SS}_{4 ostatnie cyfry rachunku nadawcy}.{ext}”,
 * np. FEER-PKO_003_12_11_26_14_30_05_7480.txt (12.11.2026, 14:30:05). Inne banki zachowują dotychczasową nazwę $domyslna.
 * Numer jest zużywany przy każdym wywołaniu — wołać tylko dla pliku, który naprawdę trafia do pobrania.
 */
function edok_przelewy_nazwa_pliku(array $plik, string $rachunek_zlecen_nrb, string $domyslna): string {
    if (!in_array($plik['prefix'] ?? '', ['iPKO_biznes', 'iPKO_ISO20022'], true)) return $domyslna;
    return sprintf('FEER-PKO_%03d_%s_%s.%s', edok_pko_plik_nr(), date('d_m_y_H_i_s'),
        substr(preg_replace('/\D/', '', $rachunek_zlecen_nrb), -4), $plik['ext']);
}

// ── Import wyciągu bankowego — MT940 (iPKO biznes) ─────────────────────────────
// Wg oficjalnej specyfikacji PKO BP „Struktura pliku wyjściowego – Raport MT940":
// pole :61: (jedna operacja) + następujące po nim :86: z podpolami ~20..~63.
// Pole "puste" oznacza bajt ASCII 255 — zamieniany na sentinel PRZED konwersją
// kodowania (żeby nie zależeć od tego, jak 0xFF zmapuje się po iconv). Parser
// wyciąga tylko operacje UZNANIOWE ('C' — wpływy), bo tylko one kwalifikują się
// jako dokumenty przychodowe EODoK (Uchwała 5/2026 §1 pkt 2); operacje obciążeniowe
// ('D' — wypływy) są zwracane informacyjnie, ale nie są celem tego importu — EODoK
// dla wydatków ma własny obieg zaczynający się od faktury/rachunku, nie od wyciągu.

const EDOK_MT940_EMPTY = "\x02EMPTY\x02";

/**
 * Plik z banku (MT940, Elixir-0) → UTF-8. iPKO zapisuje polskie litery w różnych stronach kodowych (CP852, CP1250,
 * ISO-8859-2), a pomyłka daje „FR¤CZEK”, „KRAK ŕW” albo znika „Ł”. Próbujemy każdej i bierzemy tę, która daje
 * najwięcej polskich liter i najmniej znaków typowych dla złego dekodowania (¤ ¨ ŕ ˘ ˝ ´ ¸ ť i kody sterujące 0x80–0x9F).
 */
function edok_bank_text_decode(string $raw, array $encodings = ['CP852', 'CP1250', 'ISO-8859-2']): string {
    if (mb_check_encoding($raw, 'UTF-8')) return $raw;
    $best = null; $bestScore = null;
    foreach ($encodings as $enc) {
        $c = @iconv($enc, 'UTF-8//IGNORE', $raw);
        if ($c === false || $c === '') continue;
        $score = preg_match_all('/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/u', $c) - 5 * preg_match_all('/[\x{80}-\x{9F}¤¨ŕ˘˝´¸ťĺ˙ţ]/u', $c);
        if ($bestScore === null || $score > $bestScore) { $best = $c; $bestScore = $score; }
    }
    return $best ?? $raw;
}

/** Normalizuje kodowanie pliku MT940 do UTF-8, chroniąc marker "pole puste" (ASCII 255) przed konwersją. */
function edok_mt940_normalize(string $raw): string {
    $raw = str_replace("\xFF", EDOK_MT940_EMPTY, $raw);
    return edok_bank_text_decode($raw);
}

/** Saldo (:60F:/:62F:/:64:): znak D/C + data RRMMDD + waluta + kwota (przecinek dziesiętny). */
function edok_mt940_parse_saldo(string $s): array {
    if (!preg_match('/^([CD])(\d{6})([A-Z]{3})([\d,]+)$/', trim($s), $m)) return [];
    return [
        'znak'   => $m[1],
        'data'   => '20' . substr($m[2], 0, 2) . '-' . substr($m[2], 2, 2) . '-' . substr($m[2], 4, 2),
        'waluta' => $m[3],
        'kwota'  => str_replace(',', '.', $m[4]),
    ];
}

/**
 * Pierwsza linia pola :61: — data waluty/operacji, znak C/D, kwota, referencja
 * własna (jeśli nie 'NONREF'), numer operacji (zawsze ostatnie 16 znaków linii —
 * to jedyny niezawodny sposób oddzielenia zmiennej długości pola referencji
 * od stałej długości numeru operacji, bez zgadywania czy referencja jest pełna).
 */
function edok_mt940_parse_61(string $line): ?array {
    if (!preg_match('/^(\d{6})(\d{4})([CD])([\d,]+)N([A-Z0-9]{3})(.*)$/', trim($line), $m)) return null;
    $rest           = $m[6];
    $numer_operacji = mb_substr($rest, -16);
    $referencja_raw = rtrim(mb_substr($rest, 0, -16), '/');
    return [
        'data_waluty'    => '20' . substr($m[1], 0, 2) . '-' . substr($m[1], 2, 2) . '-' . substr($m[1], 4, 2),
        'znak'           => $m[3],
        'kwota'          => str_replace(',', '.', $m[4]),
        'kod_ozsi'       => $m[5],
        'referencja'     => ($referencja_raw === '' || $referencja_raw === 'NONREF') ? null : $referencja_raw,
        'numer_operacji' => $numer_operacji,
    ];
}

/**
 * Parsuje cały plik MT940. Plik może być RAPORTEM ZBIORCZYM z iPKO biznes — wiele
 * wyciągów (bloków :20:…:62F:) za kilka dni i/lub z kilku rachunków w jednym pliku.
 * Zwraca ['account_nrb', 'statement_no', 'opening', 'closing' (= pierwszy wyciąg,
 * zgodność wsteczna), 'statements' => [[account_nrb, statement_no, opening, closing,
 * count], …], 'transactions' => [...]]; każda transakcja niesie własne account_nrb
 * i statement_no (z bloku, w którym wystąpiła) oraz: data_waluty, znak (C/D), kwota,
 * referencja, numer_operacji, tytul (podpola ~20-~25), kontrahent_bank (~30),
 * kontrahent_konto (~31), kontrahent_nazwa (~32+~33), kontrahent_iban (~38),
 * data_dokumentu (~60), swrk (~63).
 */
function edok_mt940_parse(string $raw): array {
    $content = edok_mt940_normalize($raw);
    $lines   = preg_split('/\r\n|\r|\n/', $content);

    $out = ['account_nrb' => '', 'statement_no' => '', 'opening' => null, 'closing' => null, 'statements' => [], 'transactions' => []];
    $tx  = null;
    $sub = [];
    // bieżący wyciąg (blok) — nowy zaczyna się od :20: albo od :25:/:28C: po zamkniętym :62F:
    $cur = ['account_nrb' => '', 'statement_no' => '', 'opening' => null, 'closing' => null, 'count' => 0];
    $cur_open = false;
    $close_stmt = function () use (&$cur, &$cur_open, &$out) {
        if (!$cur_open) return;
        $out['statements'][] = $cur;
        if ($out['account_nrb'] === '' && $out['statement_no'] === '' && $out['opening'] === null) {
            $out['account_nrb']  = $cur['account_nrb'];
            $out['statement_no'] = $cur['statement_no'];
            $out['opening']      = $cur['opening'];
            $out['closing']      = $cur['closing'];
        }
        $cur = ['account_nrb' => '', 'statement_no' => '', 'opening' => null, 'closing' => null, 'count' => 0];
        $cur_open = false;
    };

    $get = function (int $n) use (&$sub): string {
        $v = trim($sub[$n] ?? '');
        return $v === EDOK_MT940_EMPTY ? '' : $v;
    };
    $flush = function () use (&$tx, &$sub, &$out, &$cur, $get) {
        if ($tx === null) return;
        $tx['tytul']            = trim(implode(' ', array_filter([$get(20), $get(21), $get(22), $get(23), $get(24), $get(25)], fn($s) => $s !== '')));
        $tx['kontrahent_bank']  = $get(30);
        $tx['kontrahent_konto'] = $get(31);
        $tx['kontrahent_nazwa'] = trim(($get(32) . ' ' . $get(33)));
        $tx['kontrahent_iban']  = $get(38);
        $tx['data_dokumentu']   = $get(60);
        $tx['swrk']             = $get(63);
        $tx['account_nrb']      = $cur['account_nrb'];
        $tx['statement_no']     = $cur['statement_no'];
        $out['transactions'][]  = $tx;
        $cur['count']++;
        $tx = null; $sub = [];
    };

    foreach ($lines as $line) {
        $line = rtrim($line, "\r\n");
        if ($line === '') continue;
        if (str_starts_with($line, ':20:')) { $flush(); $close_stmt(); $cur_open = true; continue; }
        if (str_starts_with($line, ':25:')) { $flush(); if ($cur['closing'] !== null) $close_stmt(); $cur_open = true; $cur['account_nrb'] = ltrim(substr($line, 4), '/'); continue; }
        if (str_starts_with($line, ':28C:')) { $cur_open = true; $cur['statement_no'] = trim(substr($line, 5)); continue; }
        if (str_starts_with($line, ':60F:')) { $cur_open = true; $cur['opening'] = edok_mt940_parse_saldo(substr($line, 5)); continue; }
        if (str_starts_with($line, ':61:')) { $flush(); $cur_open = true; $parsed = edok_mt940_parse_61(substr($line, 4)); if ($parsed) $tx = $parsed; continue; }
        if (str_starts_with($line, ':62F:')) { $flush(); $cur['closing'] = edok_mt940_parse_saldo(substr($line, 5)); continue; }
        if (str_starts_with($line, ':64:') || $line === '-') continue;
        if (preg_match('/^~(\d{2})(.*)$/', $line, $m)) { $sub[(int)$m[1]] = $m[2]; continue; }
        // inne linie (np. druga linia :61: z kodem O-ZSI, albo pierwsza linia :86:) — nieistotne dla importu
    }
    $flush();
    $close_stmt();

    return $out;
}

/** Rachunki występujące w sparsowanym pliku (raport zbiorczy może mieć kilka). */
function edok_bank_parsed_accounts(array $parsed): array {
    $acc = [];   // klucz = same cyfry (MT940 daje „PL…”, Elixir bez prefiksu — to ten sam rachunek)
    foreach ($parsed['transactions'] as $t) { $a = (string)($t['account_nrb'] ?? $parsed['account_nrb'] ?? ''); $d = _edok_nrb_digits($a); if ($d !== '' && !isset($acc[$d])) $acc[$d] = $a; }
    return array_values($acc);
}

// ── Kontrahenci „zawsze wydatek” ───────────────────────────────────────────────
// Polecenie 2026-11-30: „sdata.net.pl to zawsze wydatek” (dostawca poczty kursantów @stud). Dokumenty od/do takiego
// kontrahenta nie mogą być przychodem: import PDF ustawia wydatek, faktura sprzedaży jest odrzucana, formularz
// „Nowy dokument” zgłasza błąd, a wpływ z wyciągu nie tworzy sam dokumentu przychodowego. Dodatkowe nazwy lub NIP-y:
// org_setting('edok_zawsze_wydatek'), po przecinku.
const EDOK_ZAWSZE_WYDATEK_DOMYSLNE = ['sdata.net.pl', 'sdata'];

/** Dopasowany wpis z listy „zawsze wydatek” (do komunikatu) albo null. */
function edok_zawsze_wydatek(string $nazwa, string $nip = ''): ?string {
    $nazwa = mb_strtolower(trim($nazwa));
    $nip   = preg_replace('/\D/', '', $nip);
    $lista = array_merge(EDOK_ZAWSZE_WYDATEK_DOMYSLNE, array_map('trim', explode(',', (string)org_setting('edok_zawsze_wydatek'))));
    foreach ($lista as $w) {
        $w = mb_strtolower(trim($w));
        if ($w === '') continue;
        $wNip = preg_replace('/\D/', '', $w);
        if (strlen($wNip) === 10 && $wNip === preg_replace('/\D/', '', $w) && $nip === $wNip) return $w;
        if ($nazwa !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $nazwa)) return $w;
    }
    return null;
}

/**
 * Tworzy dokument EODoK typu "wyciąg_bankowy" (kierunek=przychod, status=w_obiegu,
 * bez pliku źródłowego — kontrola merytoryczna i tak wymaga jego dołączenia, więc
 * import nie omija tego wymogu) z jednej operacji uznaniowej z edok_mt940_parse().
 * Zwraca id nowego dokumentu.
 */
function edok_mt940_create_doc(array $tx, int $user_id): int {
    $user  = current_user();
    $number = edok_next_number();
    $tytul  = trim((string)($tx['tytul'] ?? ''));
    $nazwa  = trim((string)($tx['kontrahent_nazwa'] ?? ''));
    $iban   = trim((string)($tx['kontrahent_iban'] ?? ''));
    // Tytuł i opis dokumentu: tytuł operacji + nazwa wpłacającego (odbiorcy) — żeby na liście
    // i w karcie od razu było widać, OD KOGO wpływ, nie tylko „darowizna”.
    $opis   = ($tytul !== '' ? $tytul : ($tx['znak'] === 'D' ? 'Wypływ z rachunku bankowego' : 'Wpływ na rachunek bankowy'))
            . ($nazwa !== '' ? ' — ' . ($tx['znak'] === 'D' ? 'odbiorca: ' : 'wpłacający: ') . $nazwa : '');
    $typ    = $tx['znak'] === 'D' ? 'inny' : (preg_match('/DAROWIZN/iu', $tytul) ? 'darowizna' : 'wyciag_bankowy');
    $nr_dok = ($tx['referencja'] ?? '') ?: $tx['numer_operacji'];
    // Kategorie rozpoznane na wyciągu (edok_bank_kategoria): dokument od razu z właściwym typem i kontrahentem.
    $kat = function_exists('edok_bank_kategoria') ? edok_bank_kategoria($tx) : null;
    if ($kat) {
        switch ($kat['kod']) {
            case 'oplata_bankowa':   $typ = 'oplata_bankowa'; $nazwa = $nazwa !== '' ? $nazwa : 'PKO Bank Polski S.A.'; $opis = 'Opłata bankowa PKO — ' . ($tytul !== '' ? $tytul : 'prowizja'); break;
            case 'odsetki_bankowe':  if ($tx['znak'] === 'C') { $typ = 'inny_przychod'; $nazwa = $nazwa !== '' ? $nazwa : 'PKO Bank Polski S.A.'; $opis = 'Odsetki bankowe — ' . ($tytul !== '' ? $tytul : 'kapitalizacja'); } break;
            case 'zus':              $typ = 'skladki_zus';    $nazwa = EDOK_ZUS_ODBIORCA; break;
            case 'podatek_us':       $typ = 'podatek_us';     $nazwa = $nazwa !== '' ? $nazwa : 'Urząd Skarbowy'; break;
            case 'faktura_sprzedazy':
                if ($tx['znak'] === 'C') { $typ = 'faktura_sprzedazy'; if (!empty($kat['nr_faktury'])) $nr_dok = $kat['nr_faktury']; $opis = 'Wpłata za fakturę sprzedaży ' . ($kat['nr_faktury'] ?? '') . ($nazwa !== '' ? ' — wpłacający: ' . $nazwa : ''); }
                break;
        }
    }
    $doc = [
        'number'              => $number,
        'title'               => $opis,
        'kierunek'            => $tx['znak'] === 'D' ? 'wydatek' : 'przychod',
        'typ_dokumentu'       => $typ,
        'description'         => $opis,
        'kontrahent_nazwa'    => $nazwa !== '' ? $nazwa : ($tx['znak'] === 'D' ? '(nieznany odbiorca)' : '(nieznany wpłacający)'),
        'kontrahent_nip'      => '',
        'nr_faktury'          => $nr_dok,
        'data_wystawienia'    => $tx['data_waluty'],
        'data_wplywu'         => $tx['data_waluty'],
        'kwota_netto'         => number_format((float)$tx['kwota'], 2, ',', ''),
        'kwota_vat'           => '0,00',
        'kwota_brutto'        => number_format((float)$tx['kwota'], 2, ',', ''),
        'waluta'              => 'PLN',
        'rodzaj_dzialalnosci' => '',
        'zrodlo_przychodu'    => $tx['znak'] === 'C' ? trim($nazwa . ($iban !== '' ? ' (' . $iban . ')' : '')) : '',
        'status'              => 'w_obiegu',
        'created_by'          => $user_id,
        'creator_name'        => ($user['name'] ?? ('uid:' . $user_id)) . ' (import MT940)',
        'created_at'          => date('Y-m-d H:i:s'),
        'updated_at'          => date('Y-m-d H:i:s'),
    ];
    $doc['tytul_przelewu'] = edok_generate_tytul_przelewu($doc);
    $doc_id = db_insert('edok_documents', $doc);
    edok_log($doc_id, 'submit', '', 'draft', 'w_obiegu', 'Utworzono z importu wyciągu bankowego MT940 (operacja ' . $tx['numer_operacji'] . '). Wymaga dołączenia skanu wyciągu i uzupełnienia dekretacji przed kontrolą merytoryczną.', $doc);
    return $doc_id;
}

// ── Tabela analityczna przychody/koszty ────────────────────────────────────────
// Zestawienie zaakceptowanych dokumentów (przychody i wydatki) w wybranym okresie,
// pogrupowane wg klasyfikacji (rodzaj działalności / projekt), z wynikiem
// (przychody - wydatki). Kwoty w polach edok_documents są tekstem z przecinkiem
// dziesiętnym (format PL) — sumowane w PHP, NIE przez SQL CAST (który dla SQLite
// obcina "123,00" do 123, gubiąc grosze).

function _edok_kwota_float(string $s): float {
    return (float) str_replace(',', '.', str_replace(' ', '', $s));
}

/**
 * @param array $f data_od, data_do (YYYY-MM-DD, filtr po data_wplywu — ustawiane
 *                 dla każdego dokumentu, patrz edok/add.php)
 * @return array{groups: array, totals: array}
 */
function edok_analityczny_query(array $f = []): array {
    $where  = ["status = 'zaakceptowany'"];
    $params = [];
    if (!empty($f['data_od'])) { $where[] = "COALESCE(data_wplywu, data_wystawienia, created_at) >= ?"; $params[] = $f['data_od']; }
    if (!empty($f['data_do'])) { $where[] = "COALESCE(data_wplywu, data_wystawienia, created_at) <= ?"; $params[] = $f['data_do']; }

    $rows = db_all(
        "SELECT kierunek, rodzaj_dzialalnosci, projekt, kwota_netto, kwota_vat, kwota_brutto
         FROM edok_documents WHERE " . implode(' AND ', $where),
        $params
    );

    $groups = [];
    $totals = ['przychod_netto' => 0.0, 'przychod_brutto' => 0.0, 'wydatek_netto' => 0.0, 'wydatek_brutto' => 0.0];

    foreach ($rows as $r) {
        $kierunek = ($r['kierunek'] ?: 'wydatek') === 'przychod' ? 'przychod' : 'wydatek';
        $rodzaj   = $r['rodzaj_dzialalnosci'] ?: '';
        $projekt  = $rodzaj === 'projekt' ? trim((string)$r['projekt']) : '';
        $key      = $rodzaj . '|' . $projekt;

        if (!isset($groups[$key])) {
            $groups[$key] = [
                'label'           => $rodzaj !== '' ? edok_transfer_label_klasyfikacja($rodzaj, $projekt) : '(bez klasyfikacji)',
                'przychod_netto'  => 0.0, 'przychod_brutto' => 0.0,
                'wydatek_netto'   => 0.0, 'wydatek_brutto'  => 0.0,
            ];
        }

        $netto  = _edok_kwota_float((string)$r['kwota_netto']);
        $brutto = _edok_kwota_float((string)$r['kwota_brutto']);
        $groups[$key][$kierunek . '_netto']  += $netto;
        $groups[$key][$kierunek . '_brutto'] += $brutto;
        $totals[$kierunek . '_netto']  += $netto;
        $totals[$kierunek . '_brutto'] += $brutto;
    }

    ksort($groups);
    $totals['wynik_brutto'] = $totals['przychod_brutto'] - $totals['wydatek_brutto'];
    $totals['wynik_netto']  = $totals['przychod_netto']  - $totals['wydatek_netto'];
    foreach ($groups as &$g) {
        $g['wynik_brutto'] = $g['przychod_brutto'] - $g['wydatek_brutto'];
        $g['wynik_netto']  = $g['przychod_netto']  - $g['wydatek_netto'];
    }
    unset($g);

    return ['groups' => array_values($groups), 'totals' => $totals];
}

// ── Preliminarz Płatności (przeniesiony z KDOK, ujednolicony z KDOK) ──────────
// EODoK jest docelowym miejscem dla NOWYCH dokumentów, ale istniejące
// dokumenty zaakceptowane jeszcze w KDOK (includes/ksiegowosc.php) też czekają
// na zapłatę — dlatego zapytanie łączy obie tabele w jedną listę zamiast
// zostawiać dwa osobne, rozjeżdżające się widoki „co trzeba zapłacić".

const EDOK_STATUS_PLATNOSCI = [
    'nowy'          => ['label' => 'Nowy',             'class' => 'secondary'],
    'do_realizacji' => ['label' => 'Do realizacji',    'class' => 'warning'],
    'zlecony'       => ['label' => 'Zlecony do banku', 'class' => 'info'],
    'oplacony'      => ['label' => 'Opłacony',         'class' => 'success'],
    'wstrzymany'    => ['label' => 'Wstrzymany',       'class' => 'danger'],
    'anulowany'     => ['label' => 'Anulowany',        'class' => 'dark'],
];

function edok_status_platnosci_badge(string $status): string {
    $s = EDOK_STATUS_PLATNOSCI[$status] ?? ['label' => $status, 'class' => 'secondary'];
    return '<span class="badge bg-' . $s['class'] . '">' . h($s['label']) . '</span>';
}

/** Priorytet P1 (krytyczny) – P5 (oczekujący) na podstawie terminu i MPP. */
function edok_platnosc_priorytet(array $row): int {
    $termin = $row['termin_platnosci'] ?? '';
    if (!$termin) return 5;
    $diff = (int) round((strtotime(substr($termin, 0, 10)) - strtotime(date('Y-m-d'))) / 86400);
    $mpp  = !empty($row['wymaga_mpp']);
    if ($diff < 0)          return 1;
    if ($mpp && $diff <= 7) return 1;
    if ($diff <= 3)         return 2;
    if ($diff <= 7)         return 3;
    if ($diff <= 14)        return 4;
    return 5;
}

function edok_platnosc_priorytet_label(int $p): string {
    return ['', 'Krytyczny', 'Pilny', 'Wkrótce', 'Normalny', 'Oczekujący'][$p] ?? '?';
}

/**
 * Dokumenty kwalifikowane do Preliminarza — z EODoK ORAZ (jeśli dostępny)
 * z archiwalnego KDOK, znormalizowane do wspólnego kształtu wiersza:
 * source, id, number, title, kontrahent, nip, rachunek_bankowy, kwota_netto,
 * kwota_vat, kwota_brutto, waluta, termin_platnosci, klasyfikacja,
 * status_platnosci, wymaga_mpp, priorytet, view_url.
 */
function edok_preliminarz_query(array $f = []): array {
    // Dokumenty przychodowe nie generują wychodzącej płatności — nie mają czego robić
    // w Preliminarzu (kolejce "co trzeba zapłacić").
    $where  = ["status = 'zaakceptowany'", "COALESCE(wyklucz_z_preliminarza,0) = 0", "COALESCE(kierunek,'wydatek') = 'wydatek'"];
    $params = [];
    // status_platnosci: konkretny status, 'do_zaplaty' (wszystko poza opłaconymi i anulowanymi) albo pusty (wszystkie poza anulowanymi).
    // Termin: dokumenty BEZ terminu płatności zawsze zostają na liście (inaczej znikały przy domyślnym „termin do”).
    $f_sp = (string)($f['status_platnosci'] ?? '');
    if ($f_sp === 'do_zaplaty')         { $where[] = "COALESCE(status_platnosci,'nowy') NOT IN ('oplacony','anulowany')"; }
    elseif ($f_sp !== '')               { $where[] = "COALESCE(status_platnosci,'nowy') = ?"; $params[] = $f_sp; }
    else                                { $where[] = "COALESCE(status_platnosci,'nowy') NOT IN ('anulowany')"; }
    if (!empty($f['termin_od']))        { $where[] = "(COALESCE(termin_platnosci,'') = '' OR substr(termin_platnosci,1,10) >= ?)"; $params[] = $f['termin_od']; }
    if (!empty($f['termin_do']))        { $where[] = "(COALESCE(termin_platnosci,'') = '' OR substr(termin_platnosci,1,10) <= ?)"; $params[] = $f['termin_do']; }
    if (!empty($f['waluta']))           { $where[] = "waluta = ?"; $params[] = $f['waluta']; }
    if (!empty($f['mpp']))              { $where[] = "wymaga_mpp = 1"; }
    if (!empty($f['q'])) {
        $where[] = "(title LIKE ? OR kontrahent_nazwa LIKE ? OR nr_faktury LIKE ?)";
        $q = '%' . $f['q'] . '%';
        array_push($params, $q, $q, $q);
    }

    $edok_rows = db_all(
        "SELECT * FROM edok_documents WHERE " . implode(' AND ', $where) . " ORDER BY id DESC",
        $params
    );

    $out = [];
    foreach ($edok_rows as $r) {
        // Zapłacone przed akceptacją przez organizację nie są „do zapłaty” — pomijamy,
        // chyba że filtr pyta wprost o opłacone. Zwrot kosztów: odbiorcą jest osoba.
        if (!empty($r['zaplacono_przed']) && !edok_zaplata_do_zwrotu($r) && in_array($f_sp, ['', 'do_zaplaty'], true)) continue;
        // Korekta obniżająca (kwota ujemna) nie jest do zapłaty — rozliczana notą/zwrotem od kontrahenta.
        if (edok_korekta_bez_doplaty($r) && in_array($f_sp, ['', 'do_zaplaty'], true)) continue;
        $zwrot = edok_zaplata_do_zwrotu($r);
        $r = edok_przelew_doc($r);
        $out[] = [
            'source'            => 'edok',
            'id'                => (int)$r['id'],
            'number'            => $r['number'],
            'title'             => $r['title'],
            'kontrahent'        => $r['kontrahent_nazwa'] . ($zwrot ? ' (zwrot kosztów)' : ''),
            'nip'               => $r['kontrahent_nip'],
            'rachunek_bankowy'  => $r['rachunek_bankowy'],
            'kwota_netto'       => $r['kwota_netto'],
            'kwota_vat'         => $r['kwota_vat'],
            'kwota_brutto'      => $r['kwota_brutto'],
            'waluta'            => $r['waluta'] ?: 'PLN',
            'termin_platnosci'  => $r['termin_platnosci'],
            'klasyfikacja'      => edok_transfer_label_klasyfikacja($r['rodzaj_dzialalnosci'], $r['projekt']),
            'status_platnosci'  => $r['status_platnosci'] ?: 'nowy',
            'wymaga_mpp'        => (int)$r['wymaga_mpp'],
            // Dokumenty sprzed dodania pola mają puste tytul_przelewu — dogeneruj w locie,
            // żeby Preliminarz zawsze pokazywał gotowy tytuł do wklejenia w przelewie.
            'tytul_przelewu'    => ($zwrot ? '' : $r['tytul_przelewu']) ?: edok_generate_tytul_przelewu($r),
            'view_url'          => APP_URL . '/edok/view.php?id=' . $r['id'],
        ];
    }

    // Archiwalny KDOK — best-effort, nie wywracaj Preliminarza gdy moduł/tabela nie istnieje.
    try {
        require_once __DIR__ . '/ksiegowosc.php';
        kdok_migrate();
        $kdok_where  = ["status = 'zaakceptowany'", "COALESCE(wyklucz_z_preliminarza,0) = 0"];
        $kdok_params = [];
        if ($f_sp === 'do_zaplaty')         { $kdok_where[] = "COALESCE(status_platnosci,'nowy') NOT IN ('oplacony','anulowany')"; }
        elseif ($f_sp !== '')               { $kdok_where[] = "COALESCE(status_platnosci,'nowy') = ?"; $kdok_params[] = $f_sp; }
        else                                { $kdok_where[] = "COALESCE(status_platnosci,'nowy') NOT IN ('anulowany')"; }
        if (!empty($f['termin_od']))        { $kdok_where[] = "(COALESCE(termin_platnosci,'') = '' OR substr(termin_platnosci,1,10) >= ?)"; $kdok_params[] = $f['termin_od']; }
        if (!empty($f['termin_do']))        { $kdok_where[] = "(COALESCE(termin_platnosci,'') = '' OR substr(termin_platnosci,1,10) <= ?)"; $kdok_params[] = $f['termin_do']; }
        if (!empty($f['waluta']))           { $kdok_where[] = "waluta = ?"; $kdok_params[] = $f['waluta']; }
        if (!empty($f['mpp']))              { $kdok_where[] = "wymaga_mpp = 1"; }
        if (!empty($f['q'])) {
            $kdok_where[] = "(title LIKE ? OR nip_dostawcy LIKE ? OR nr_faktury LIKE ?)";
            $q = '%' . $f['q'] . '%';
            array_push($kdok_params, $q, $q, $q);
        }
        $kdok_rows = kdok_all(
            "SELECT * FROM kdok_documents WHERE " . implode(' AND ', $kdok_where) . " ORDER BY id DESC",
            $kdok_params
        );
        foreach ($kdok_rows as $r) {
            $out[] = [
                'source'            => 'kdok',
                'id'                => (int)$r['id'],
                'number'            => $r['number'],
                'title'             => $r['title'],
                'kontrahent'        => $r['title'],
                'nip'               => $r['nip_dostawcy'] ?? '',
                'rachunek_bankowy'  => $r['rachunek_bankowy'] ?? '',
                'kwota_netto'       => $r['kwota_netto'] ?? '',
                'kwota_vat'         => $r['kwota_vat'] ?? '',
                'kwota_brutto'      => $r['kwota_brutto'] ?: $r['kwota'] ?: '',
                'waluta'            => $r['waluta'] ?: 'PLN',
                'termin_platnosci'  => $r['termin_platnosci'] ?? '',
                'klasyfikacja'      => $r['centrum_kosztow'] ?: $r['projekt'] ?? '',
                'status_platnosci'  => $r['status_platnosci'] ?: 'nowy',
                'wymaga_mpp'        => (int)($r['wymaga_mpp'] ?? 0),
                'tytul_przelewu'    => $r['tytul_przelewu'] ?: $r['title'],
                'view_url'          => APP_URL . '/ksiegowosc/view.php?id=' . $r['id'],
            ];
        }
    } catch (\Throwable $e) {}

    foreach ($out as &$row) $row['priorytet'] = edok_platnosc_priorytet($row);
    unset($row);
    usort($out, fn($a, $b) => $a['priorytet'] <=> $b['priorytet'] ?: strcmp($a['termin_platnosci'] ?? '', $b['termin_platnosci'] ?? ''));
    return $out;
}

// ── Integracja KSeF (reużywa includes/kdok_ksef.php — wspólne połączenie organizacyjne) ─

/** Tworzy dokument EODoK z danych faktury pobranej z KSeF (analogicznie do kdok_ksef_create_doc). */
function edok_ksef_create_doc(array $invoice_data): int {
    $title = trim(
        ($invoice_data['invoice_number'] ?? '')
        . ($invoice_data['seller_name'] ? ' — ' . $invoice_data['seller_name'] : '')
    ) ?: ('Faktura KSeF ' . ($invoice_data['ksef_reference'] ?? ''));

    $doc_id = db_insert('edok_documents', [
        'number'              => edok_next_number(),
        'title'               => $title,
        'typ_dokumentu'       => 'faktura_vat',
        'description'         => 'Faktura pobrana automatycznie z KSeF, nr referencyjny: ' . ($invoice_data['ksef_reference'] ?? ''),
        'kontrahent_nazwa'    => $invoice_data['seller_name'] ?? '',
        'kontrahent_nip'      => $invoice_data['seller_nip']  ?? '',
        'nr_faktury'          => $invoice_data['invoice_number'] ?? '',
        'data_wystawienia'    => $invoice_data['issue_date'] ?: null,
        'data_wplywu'         => edok_ksef_data_doreczenia($invoice_data['ksef_reference'] ?? null),
        'kwota_brutto'        => $invoice_data['gross_value'] ?? '',
        'waluta'              => $invoice_data['currency'] ?: 'PLN',
        'ksef_reference'      => $invoice_data['ksef_reference'] ?? '',
        'nr_transakcji_bramki' => (function () use ($invoice_data) {
            if (empty($invoice_data['xml'])) return '';
            require_once __DIR__ . '/edok_queue.php';
            return edok_parse_invoice_xml((string)$invoice_data['xml'])['nr_transakcji_bramki'] ?? '';
        })(),
        // plik XML faktury (źródło) — potrzebny do wizualizacji KSeF na wydrukach; błąd zapisu nie blokuje importu
        'file_path'           => (function () use ($invoice_data) {
            try { return !empty($invoice_data['xml']) ? edok_queue_save_bytes((string)$invoice_data['xml'], 'xml') : null; } catch (\Throwable $e) { return null; }
        })(),
        'status'              => 'w_obiegu',
        'created_by'          => null,
        'creator_name'        => 'KSeF (auto-import)',
        'created_at'          => date('Y-m-d H:i:s'),
        'updated_at'          => date('Y-m-d H:i:s'),
    ]);

    edok_log($doc_id, 'submit', '', 'draft', 'w_obiegu', 'Auto-import z KSeF, nr referencyjny: ' . ($invoice_data['ksef_reference'] ?? '') . '. Dokument wymaga uzupełnienia opisu, kwot netto/VAT i dekretacji przed etapem kontroli merytorycznej.');

    return $doc_id;
}

// ── Szablony dokumentów (powtarzalne wydatki/przychody — np. stały czynsz,
// cykliczna darowizna) ──────────────────────────────────────────────────────
// Szablon jest globalny (jak task_templates w module Zadań — patrz
// includes/tasks.php) i tylko wypełnia formularz edok/add.php domyślnymi
// wartościami; zastosowanie NIE tworzy dokumentu samodzielnie — użytkownik
// zawsze uzupełnia kwotę/datę i przechodzi przez normalny formularz.

function edok_templates_migrate(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS edok_templates (
        id                   INTEGER PRIMARY KEY AUTOINCREMENT,
        name                 TEXT    NOT NULL,
        kierunek             TEXT    NOT NULL DEFAULT 'wydatek',
        typ_dokumentu        TEXT    NOT NULL DEFAULT '',
        description          TEXT    NOT NULL DEFAULT '',
        kontrahent_nazwa     TEXT    NOT NULL DEFAULT '',
        kontrahent_nip       TEXT    NOT NULL DEFAULT '',
        rachunek_bankowy     TEXT    NOT NULL DEFAULT '',
        stawka_vat           TEXT    NOT NULL DEFAULT '',
        waluta               TEXT    NOT NULL DEFAULT 'PLN',
        rodzaj_dzialalnosci  TEXT    NOT NULL DEFAULT '',
        projekt              TEXT    NOT NULL DEFAULT '',
        mpk                  TEXT    NOT NULL DEFAULT '',
        zrodlo_przychodu     TEXT    NOT NULL DEFAULT '',
        kwota_netto          TEXT    NOT NULL DEFAULT '',
        kwota_vat            TEXT    NOT NULL DEFAULT '',
        kwota_brutto         TEXT    NOT NULL DEFAULT '',
        is_active            INTEGER NOT NULL DEFAULT 1,
        created_by           INTEGER,
        created_at           TEXT,
        updated_at           TEXT
    )");
}

/** Wszystkie szablony (aktywne domyślnie), posortowane po kierunku i nazwie. */
function edok_get_templates(bool $active_only = true): array {
    edok_templates_migrate();
    return db_all(
        "SELECT * FROM edok_templates" . ($active_only ? " WHERE is_active = 1" : "")
        . " ORDER BY kierunek, name"
    );
}

function edok_get_template(int $id): ?array {
    edok_templates_migrate();
    return db_one("SELECT * FROM edok_templates WHERE id = ?", [$id]) ?: null;
}

const EDOK_TEMPLATE_FIELDS = [
    'name', 'kierunek', 'typ_dokumentu', 'description', 'kontrahent_nazwa', 'kontrahent_nip',
    'rachunek_bankowy', 'stawka_vat', 'waluta', 'rodzaj_dzialalnosci', 'projekt', 'mpk',
    'zrodlo_przychodu', 'kwota_netto', 'kwota_vat', 'kwota_brutto',
];

/** Tworzy (id=0) albo aktualizuje szablon. Zwraca id. */
function edok_template_save(array $data, int $id = 0): int {
    edok_templates_migrate();
    $row = [];
    foreach (EDOK_TEMPLATE_FIELDS as $f) $row[$f] = trim((string)($data[$f] ?? ''));
    if ($row['kierunek'] !== 'przychod') $row['kierunek'] = 'wydatek';
    if ($row['waluta'] === '') $row['waluta'] = 'PLN';

    if ($id > 0) {
        db_update('edok_templates', $row, $id);
        return $id;
    }
    $row['is_active']  = 1;
    $row['created_by'] = current_user()['id'] ?? null;
    $row['created_at'] = date('Y-m-d H:i:s');
    return db_insert('edok_templates', $row);
}

function edok_template_set_active(int $id, bool $active): void {
    edok_templates_migrate();
    db_update('edok_templates', ['is_active' => $active ? 1 : 0], $id);
}

function edok_template_delete(int $id): void {
    edok_templates_migrate();
    db()->prepare("DELETE FROM edok_templates WHERE id = ?")->execute([$id]);
}


const EDOK_QUEUE_EXT = ['pdf', 'jpg', 'jpeg', 'png', 'docx', 'xml'];

/** Zapisuje jeden plik z tablicy $_FILES[$field] (wersja multi) w uploads/edok_docs/. Zwraca [ścieżka|null, błąd|null]. */
function edok_queue_store_upload(array $f): array {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return [null, 'błąd przesyłania'];
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, EDOK_QUEUE_EXT, true)) return [null, 'niedozwolony typ (PDF, JPG, PNG, DOCX, XML)'];
    if ($f['size'] > 20 * 1024 * 1024) return [null, 'większy niż 20 MB'];
    $dir = UPLOAD_DIR . 'edok_docs/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . $name)) return [null, 'nie udało się zapisać'];
    return ['edok_docs/' . edok_queue_after_save($name), null];
}

/** Zapis surowych bajtów (np. załącznik z e-maila) w uploads/edok_docs/ — zwraca ścieżkę względną. */
function edok_queue_save_bytes(string $bytes, string $ext): string {
    $dir = UPLOAD_DIR . 'edok_docs/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    file_put_contents($dir . $name, $bytes);
    return 'edok_docs/' . edok_queue_after_save($name);
}

/** Synchronizacja z SharePointem (best-effort) po zapisaniu pliku; zwraca nazwę pliku bez katalogu. */
function edok_queue_after_save(string $name): string {
    if (!function_exists('sp_sync_upload')) @require_once __DIR__ . '/m365.php';
    if (function_exists('sp_sync_upload')) {
        try { sp_sync_upload('edok_docs/' . $name); } catch (\Throwable $e) { error_log('[SP sync] ' . $e->getMessage()); }
    }
    return $name;
}

function edok_queue_list(): array {
    return db_all("SELECT * FROM edok_queue ORDER BY id ASC");
}

function edok_queue_count(): int {
    try { return (int)db_one("SELECT COUNT(*) c FROM edok_queue")['c']; } catch (\Throwable $e) { return 0; }
}


/** Zapisuje wydruk PDF „źródło + karta” dokumentu w EODoK (kind='print'), loguje w audycie. Zwraca wiersz z edok_generated_pdf. */
function edok_save_print_pdf(array $doc): array {
    $dir = UPLOAD_DIR . 'edok_generated/print/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = preg_replace('/[^a-zA-Z0-9_.\-]/', '_', 'wydruk_' . $doc['number'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.pdf');
    edok_build_source_card_pdf($doc, $dir . $name);
    $user = current_user();
    $id = db_insert('edok_generated_pdf', [
        'doc_id' => (int)$doc['id'], 'file_path' => 'edok_generated/print/' . $name, 'file_sha256' => hash_file('sha256', $dir . $name),
        'file_size' => filesize($dir . $name), 'generated_by' => $user['id'] ?? null, 'gen_name' => $user['name'] ?? '',
        'created_at' => date('Y-m-d H:i:s'), 'kind' => 'print',
    ]);
    edok_log((int)$doc['id'], 'export_pdf', '', $doc['status'], $doc['status'], 'Zapisano eksport PDF do druku (dokument źródłowy + karta akceptacji), stan obiegu z chwili eksportu.', $doc);
    return db_one("SELECT * FROM edok_generated_pdf WHERE id = ?", [$id]);
}

/** Zapisane wydruki PDF dokumentu (najnowsze pierwsze). */
function edok_print_pdfs(int $doc_id): array {
    try { return db_all("SELECT * FROM edok_generated_pdf WHERE doc_id = ? AND kind = 'print' ORDER BY id DESC", [$doc_id]); } catch (\Throwable $e) { return []; }
}

/** Zapisuje eksport zbiorczy (zawartość pliku) w uploads/edok_generated/exports/ i rejestruje go. Zwraca id wpisu. */
function edok_export_save(string $kind, string $label, string $bytes, string $ext): int {
    $dir = UPLOAD_DIR . 'edok_generated/exports/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = preg_replace('/[^a-zA-Z0-9_.\-]/', '_', $kind . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext);
    file_put_contents($dir . $name, $bytes);
    $user = current_user();
    return db_insert('edok_exports', [
        'kind' => $kind, 'label' => $label, 'file_path' => 'edok_generated/exports/' . $name, 'file_sha256' => hash('sha256', $bytes),
        'file_size' => strlen($bytes), 'created_by' => $user['id'] ?? null, 'creator_name' => $user['name'] ?? '', 'created_at' => date('Y-m-d H:i:s'),
    ]);
}
