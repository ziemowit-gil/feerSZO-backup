<?php
/**
 * modules/field_crypto/logic/fcColumns.php — rejestr kolumn szyfrowanych (czyta go warstwa db() i cli/fieldCrypto.php).
 *
 * Dwa rodzaje wpisów:
 *   • jawne (bez 'auto')  — kod sam woła fcEncrypt/fcDecrypt (moduł rodo_register);
 *   • przezroczyste ('auto' => true) — szyfruje je warstwa db() (modules/field_crypto/lib/fcDb.php): kod zapisuje i czyta
 *     jawnie, a SZUKANIE po nich musi iść przez fcMatchPesel()/fcMatchLast5() zamiast WHERE pesel = ? / LIKE / SUBSTR.
 *
 * Kolumnę przezroczystą dopisujemy DOPIERO po przejrzeniu wszystkich zapytań SQL, które jej używają w warunkach
 * (grep po nazwie kolumny) — odczyty i zapisy nie wymagają zmian, wyszukiwania tak.
 *
 * Pola: table, column, kind (digits|email|text) = normalizacja indeksu ślepego, blind = kolumna indeksu (albo null),
 *       l5 = true dodaje indeks ostatnich 5 cyfr ({column}_l5), auto = przezroczyste.
 */

require_once dirname(__DIR__) . '/lib/fieldCrypto.php';

function fcColumns(): array {
    return [
        // — jawne (rodo_register) —
        ['table' => 'rodo_requests', 'column' => 'wnioskodawca', 'kind' => 'text',   'blind' => null],
        ['table' => 'rodo_requests', 'column' => 'email',        'kind' => 'email',  'blind' => 'email_idx'],
        ['table' => 'rodo_requests', 'column' => 'pesel',        'kind' => 'digits', 'blind' => 'pesel_idx'],
        ['table' => 'rodo_requests', 'column' => 'opis',         'kind' => 'text',   'blind' => null],
        ['table' => 'rodo_requests', 'column' => 'odpowiedz',    'kind' => 'text',   'blind' => null],
        ['table' => 'rodo_breaches', 'column' => 'opis',         'kind' => 'text',   'blind' => null],
        ['table' => 'rodo_breaches', 'column' => 'skutki',       'kind' => 'text',   'blind' => null],
        // — przezroczyste (warstwa db()): PESEL; dopisywane tabela po tabeli —
        ['table' => 'donations', 'column' => 'donor_pesel', 'kind' => 'digits', 'blind' => 'donor_pesel_idx', 'auto' => true],
        ['table' => 'pelnomocnictwa', 'column' => 'pelnomocnik_pesel', 'kind' => 'digits', 'blind' => 'pelnomocnik_pesel_idx', 'auto' => true],
        ['table' => 'skierowania_badania', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'rodo_authorizations', 'column' => 'person_pesel', 'kind' => 'digits', 'blind' => 'person_pesel_idx', 'auto' => true],
        ['table' => 'k30_clients', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'crm_contacts', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'umowy_wolontariat', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'l5' => true, 'auto' => true],
        ['table' => 'umowy_zlecenie', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'l5' => true, 'auto' => true],
        ['table' => 'umowy_dzielo', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'l5' => true, 'auto' => true],
        ['table' => 'umowy_praca', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'l5' => true, 'auto' => true],
        ['table' => 'onboarding_volunteers', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'persons', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'users', 'column' => 'rpts_pesel', 'kind' => 'digits', 'blind' => 'rpts_pesel_idx', 'auto' => true],
        ['table' => 'rodo_deletion_log', 'column' => 'auth_pesel', 'kind' => 'digits', 'blind' => 'auth_pesel_idx', 'auto' => true],
        ['table' => 'umowy_szk', 'column' => 'pesel', 'kind' => 'digits', 'blind' => 'pesel_idx', 'auto' => true],
        ['table' => 'umowy_uslugi', 'column' => 'nip_pesel', 'kind' => 'digits', 'blind' => 'nip_pesel_idx', 'auto' => true],
        ['table' => 'umowy_inne', 'column' => 'pesel_nip_krs', 'kind' => 'digits', 'blind' => 'pesel_nip_krs_idx', 'auto' => true],
        ['table' => 'ti_nabor_submissions', 'column' => 'participant_birth_date_or_pesel', 'kind' => 'text', 'blind' => null, 'auto' => true],
        // — dane szczególne i dane do weryfikacji RPTS —
        ['table' => 'ti_nabor_submissions', 'column' => 'participant_medical_notes', 'kind' => 'text', 'blind' => null, 'auto' => true],
        ['table' => 'users', 'column' => 'adres_zamieszkania', 'kind' => 'text', 'blind' => null, 'auto' => true],   // ti_room_srs: wniosek operatora sali
        ['table' => 'users', 'column' => 'rpts_data_urodzenia', 'kind' => 'text', 'blind' => null, 'auto' => true],
        ['table' => 'users', 'column' => 'rpts_miejsce_urodzenia', 'kind' => 'text', 'blind' => null, 'auto' => true],
        ['table' => 'users', 'column' => 'rpts_nazwisko_rodowe', 'kind' => 'text', 'blind' => null, 'auto' => true],
        ['table' => 'users', 'column' => 'rpts_imie_ojca', 'kind' => 'text', 'blind' => null, 'auto' => true],
        ['table' => 'users', 'column' => 'rpts_imie_matki', 'kind' => 'text', 'blind' => null, 'auto' => true],
        // — dokumenty tożsamości —
        ['table' => 'persons', 'column' => 'seria_nr_dowodu', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_zlecenie', 'column' => 'seria_nr_dowodu', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_praca', 'column' => 'seria_nr_dowodu', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_wolontariat', 'column' => 'seria_nr_dowodu', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_wolontariat', 'column' => 'id_document_number', 'kind' => 'doc', 'blind' => 'id_document_number_idx', 'auto' => true],
        ['table' => 'umowy_wolontariat', 'column' => 'zgoda_przedstawiciela_dowod', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        ['table' => 'onboarding_volunteers', 'column' => 'seria_nr_dowodu', 'kind' => 'doc', 'blind' => null, 'auto' => true],
        // — rachunki bankowe osób (rachunki kontrahentów w EDOK/KDOK zostają jawne: dopasowanie przelewów) —
        ['table' => 'persons', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_zlecenie', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_praca', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_dzielo', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'umowy_wolontariat', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'onboarding_volunteers', 'column' => 'rachunek_bankowy', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        ['table' => 'donations', 'column' => 'bank_account', 'kind' => 'digits', 'blind' => null, 'auto' => true],
        // — hasła wydawane wolontariuszom —
        ['table' => 'umowy_wolontariat', 'column' => 'canva_haslo', 'kind' => 'text', 'blind' => null, 'auto' => true],
    ];
}

function fcColumnExists(string $table, string $col): bool {
    try {
        foreach (db()->query("PRAGMA table_info(`{$table}`)")->fetchAll() as $c) if ($c['name'] === $col) return true;
    } catch (\Throwable $e) {}
    return false;
}

/** Zapisuje wartość kolumny zaszyfrowaną razem z indeksami ślepymi (pełnym i ostatnich 5 cyfr). */
function fcWriteColumn(array $c, int $id, string $plain): void {
    $ctx = $c['table'] . '.' . $c['column'];
    $set = "`{$c['column']}` = ?";
    $p = [fcEncrypt($plain, $ctx)];
    if (!empty($c['blind'])) { $set .= ", `{$c['blind']}` = ?"; $p[] = fcBlind($plain, $ctx, $c['kind']); }
    if (!empty($c['l5'])) {
        $d = preg_replace('/\D/', '', $plain);
        $set .= ", `{$c['column']}_l5` = ?";
        $p[] = strlen($d) >= 5 ? fcBlind(substr($d, -5), $ctx . '#l5', 'digits') : '';
    }
    $p[] = $id;
    db_exec("UPDATE `{$c['table']}` SET {$set} WHERE id = ?", $p);
}
