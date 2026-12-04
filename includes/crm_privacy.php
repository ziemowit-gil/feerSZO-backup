<?php
/**
 * includes/crm_privacy.php — usuwanie i anonimizacja danych osób w CRM (2026-12-04).
 *
 * Strona: crm/anonymize.php (CRM → Porządek → Usuwanie i anonimizacja danych).
 *
 * Retencja (includes/crm_retention.php) proponuje kartoteki według reguł i czyści
 * samą kartotekę, notatki i korespondencję. Ten moduł idzie dalej: dla wybranych
 * kartotek (ręcznie, z karty kontaktu albo według kryteriów) liczy PLAN — co
 * w których tabelach CRM zostanie zanonimizowane albo usunięte i co zostaje
 * z jakiego powodu — a po potwierdzeniu go wykonuje i zapisuje w dzienniku
 * operacji (bez danych osobowych).
 *
 * ZASADY:
 *  1. Ruszamy tylko tabele CRM. Rdzeń SZO (użytkownicy, kadry i kartoteka osób,
 *     księgowość, Instytucja Szkoleniowa / Ewidencja TI, EZD) i umowy zostają
 *     nietknięte. Kartoteka powiązana z czymkolwiek z tej listy jest BLOKOWANA
 *     w całości, z powodem w podglądzie — połowiczna anonimizacja zostawiłaby
 *     dane w umowie, a w CRM wyglądałoby na załatwione.
 *  2. Domyślnie anonimizacja: rekordy zostają (statystyki, liczniki, historia
 *     spraw), znikają z nich dane osobowe i treści.
 *  3. Twarde usunięcie tylko wtedy, gdy od kartoteki nic nie zależy (brak
 *     korespondencji, spraw, zgód, działań, wysyłek…). W przeciwnym razie ta sama
 *     kartoteka jest anonimizowana — podgląd mówi to wprost.
 *  4. Uruchamia administrator albo rola z obszarem CRM „Usuwanie i anonimizacja
 *     danych” na poziomie „Zapis + usuwanie” (crm_privacy_can_run). Bez
 *     skonfigurowanych uprawnień ról tylko administrator — dotychczasowe
 *     uprawnienie „crm” nie wystarcza, bo operacja jest nieodwracalna.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crm_retention.php';
require_once __DIR__ . '/crm_perms.php';
require_once dirname(__DIR__) . '/modules/audit_logs/logic/audit_logs.php';

const CRM_PRIVACY_REDACTED = '[dane usunięte]';
const CRM_PRIVACY_KEEP_YEARS = 5;    // rachunkowość: dokumenty przechowuje się 5 lat

function crm_privacy_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    crm_retention_migrate();
    if (function_exists('szo_schema_current') && szo_schema_current('crm_privacy_migrate', __FILE__)) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS crm_privacy_ops (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at          DATETIME NOT NULL,
            user_id             INTEGER,
            user_name           TEXT NOT NULL DEFAULT '',
            mode                TEXT NOT NULL DEFAULT 'anonymize',  -- anonymize | delete
            criteria            TEXT NOT NULL DEFAULT '',            -- opis wyboru, bez danych osobowych
            contacts_anonymized INTEGER NOT NULL DEFAULT 0,
            contacts_deleted    INTEGER NOT NULL DEFAULT 0,
            contacts_blocked    INTEGER NOT NULL DEFAULT 0,
            records             INTEGER NOT NULL DEFAULT 0,
            tables_json         TEXT                                 -- {tabela: liczba rekordów}
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_crm_privacy_ops_at ON crm_privacy_ops(created_at)");
        // Wnioski o usunięcie danych potwierdzane przez samą osobę (link z maila, 2026-12-04)
        db()->exec("CREATE TABLE IF NOT EXISTS crm_privacy_requests (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            contact_id    INTEGER NOT NULL,
            source        TEXT NOT NULL DEFAULT 'crm',        -- crm | portal
            mode          TEXT NOT NULL DEFAULT 'anonymize',  -- anonymize | delete
            status        TEXT NOT NULL DEFAULT 'pending',    -- pending | done | blocked | expired | cancelled | failed
            token_hash    TEXT,
            expires_at    DATETIME,
            requested_by  INTEGER,                            -- pracownik (NULL = z portalu)
            requester     TEXT NOT NULL DEFAULT '',           -- kto złożył: nazwa pracownika albo „Portal beneficjenta”
            note          TEXT,                               -- powody blokady / błąd, bez danych osobowych
            op_id         INTEGER,
            result        TEXT,                               -- tryb i liczba rekordów
            created_at    DATETIME NOT NULL,
            confirmed_at  DATETIME,
            done_at       DATETIME
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_crm_privacy_req_contact ON crm_privacy_requests(contact_id, status)");
        foreach (["ALTER TABLE crm_privacy_requests ADD COLUMN ezd_sprawa_id INTEGER",
                  "ALTER TABLE crm_privacy_requests ADD COLUMN ezd_znak TEXT"] as $sql) {
            try { db()->exec($sql); } catch (\Throwable $e) {}
        }
    } catch (\Throwable $e) { error_log('[crm_privacy_migrate] ' . $e->getMessage()); }
}

// ── Uprawnienia ──────────────────────────────────────────────────────────────

/** Podgląd: administrator albo odczyt obszaru CRM „privacy”. */
function crm_privacy_can_view(?array $user = null): bool
{
    if (function_exists('is_admin') && is_admin()) return true;
    return crm_can('privacy', 'read', $user);
}

/**
 * Wykonanie: administrator albo rola z jawnie nadanym poziomem „Zapis + usuwanie”
 * w obszarze „privacy”. Fallback crm_can() (can_delete('crm') przy nieskonfigurowanej
 * roli) celowo tu nie działa — operacja jest nieodwracalna.
 */
function crm_privacy_can_run(?array $user = null): bool
{
    if (function_exists('is_admin') && is_admin()) return true;
    $role = crm_perm_role($user);
    if ($role === '' || !crm_perms_configured($role)) return false;
    return _crm_perm_rank(crm_perms_for_role($role)['privacy'] ?? 'none') >= _crm_perm_rank('delete');
}

// ── Pomocnicze ───────────────────────────────────────────────────────────────

/** Kolumny tabeli: nazwa => notnull (bool); [] gdy tabeli nie ma. */
function _crm_priv_cols(string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $out = [];
    try {
        foreach (db_all("PRAGMA table_info(" . $table . ")") as $c) $out[(string)$c['name']] = !empty($c['notnull']);
    } catch (\Throwable $e) {}
    return $cache[$table] = $out;
}

function _crm_priv_count(string $table, string $where, array $params): int
{
    if (!_crm_priv_cols($table)) return 0;
    try { return (int)(db_one("SELECT COUNT(*) AS n FROM {$table} WHERE {$where}", $params)['n'] ?? 0); }
    catch (\Throwable $e) { return 0; }
}

/**
 * Specyfikacja działań na tabelach CRM dla jednej kartoteki.
 * 'do' => anon (UPDATE pól) | delete (DELETE wierszy) | keep (zostaje, z powodem).
 * 'set' => kolumna => wartość; null = NULL (albo '' dla NOT NULL), CRM_PRIVACY_REDACTED = znacznik,
 *          ['raw' => 'SQL'] = wyrażenie. Kolumny, których w bazie nie ma, są pomijane.
 * 'where' z jednym '?' (id kartoteki), chyba że 'n' mówi inaczej.
 */
function crm_privacy_spec(): array
{
    $R = CRM_PRIVACY_REDACTED;
    return [
        // — anonimizacja: rekordy zostają, treści i dane osobowe znikają —
        ['t' => 'crm_contact_persons', 'w' => 'contact_id = ? OR linked_contact_id = ?', 'n' => 2, 'do' => 'anon',
         'label' => 'Osoby kontaktowe (także wpisy tej osoby w innych kartotekach)',
         'set' => ['imie_nazwisko' => $R, 'email' => null, 'telefon' => null, 'stanowisko' => null, 'notatka' => null]],
        ['t' => 'crm_notes', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Notatki',
         'set' => ['body' => $R]],
        ['t' => 'crm_communications', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Korespondencja (e-mail, SMS, telefon)',
         'set' => ['subject' => $R, 'body' => $R, 'body_html' => null, 'from_name' => null, 'from_email' => null, 'template_name' => null]],
        ['t' => 'crm_activities', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Działania i spotkania',
         'set' => ['title' => $R, 'description' => null, 'outcome' => null]],
        ['t' => 'crm_tasks', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Zadania',
         'set' => ['title' => $R, 'description' => null]],
        ['t' => 'crm_events', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Wydarzenia w kalendarzu',
         'set' => ['title' => $R, 'description' => null]],
        ['t' => 'crm_cases', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Sprawy zamknięte (zostają do statystyk)',
         'set' => ['title' => $R, 'description' => null, 'closed_reason' => null]],
        ['t' => 'crm_opportunities', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Szanse (lejek)',
         'set' => ['title' => $R, 'notes' => null, 'next_step' => null, 'lost_reason' => null]],
        ['t' => 'crm_offers', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Oferty nieprzyjęte',
         'set' => ['client_snapshot' => null, 'notes_internal' => null, 'access_token' => null]],
        ['t' => 'crm_consents', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Zgody — zostaje cel, decyzja i data (dowód), znika IP i uwagi',
         'set' => ['ip' => null, 'note' => null, 'source_detail' => null]],
        ['t' => 'crm_campaign_recipients', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Odbiorcy kampanii (dane do korespondencji seryjnej)',
         'set' => ['merge_data' => null]],
        ['t' => 'crm_campaign_events', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Zdarzenia kampanii (otwarcia, kliknięcia)',
         'set' => ['ip' => null, 'user_agent' => null, 'detail' => null]],
        ['t' => 'action_message_recipients', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Odbiorcy komunikatów działań',
         'set' => ['email' => '', 'phone_tail' => '', 'sms_error' => '']],
        ['t' => 'mail_queue', 'w' => 'id IN (SELECT mail_queue_id FROM crm_campaign_recipients WHERE contact_id = ? AND mail_queue_id IS NOT NULL)',
         'req' => 'crm_campaign_recipients', 'do' => 'anon', 'label' => 'Kolejka poczty — maile kampanii (niewysłane są anulowane)',
         'set' => ['to_email' => '', 'to_name' => null, 'subject' => $R, 'body_html' => '', 'body_text' => '', 'cc_emails' => null, 'bcc_emails' => null,
                   'status' => ['raw' => "CASE WHEN status IN ('pending','queued','retry') THEN 'cancelled' ELSE status END"]]],
        ['t' => 'mail_queue', 'w' => 'id IN (SELECT mail_queue_id FROM action_message_recipients WHERE contact_id = ? AND mail_queue_id IS NOT NULL)',
         'req' => 'action_message_recipients', 'do' => 'anon', 'label' => 'Kolejka poczty — komunikaty działań (niewysłane są anulowane)',
         'set' => ['to_email' => '', 'to_name' => null, 'subject' => $R, 'body_html' => '', 'body_text' => '', 'cc_emails' => null, 'bcc_emails' => null,
                   'status' => ['raw' => "CASE WHEN status IN ('pending','queued','retry') THEN 'cancelled' ELSE status END"]]],
        ['t' => 'mail_queue', 'w' => "context_type IN ('crm_portal') AND context_id = ?", 'do' => 'anon',
         'label' => 'Kolejka poczty — maile Portalu beneficjenta (linki logowania, powiadomienia)',
         'set' => ['to_email' => '', 'to_name' => null, 'subject' => $R, 'body_html' => '', 'body_text' => '',
                   'status' => ['raw' => "CASE WHEN status IN ('pending','queued','retry') THEN 'cancelled' ELSE status END"]]],
        ['t' => 'crm_form_intake_log', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Dziennik formularzy (treść zgłoszeń)',
         'set' => ['payload' => null, 'remote_ip' => null, 'error' => null]],
        ['t' => 'crm_automation_log', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Dziennik automatyzacji',
         'set' => ['detail' => null]],
        ['t' => 'crm_contact_audit', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Historia zmian kartoteki (dawne wartości pól)',
         'set' => ['old_value' => null, 'new_value' => null]],
        ['t' => 'crm_contact_services', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Usługi świadczone (zostają do statystyk, bez uwag)',
         'set' => ['uwagi' => null]],
        ['t' => 'crm_action_links', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Udział w działaniach (zostaje do statystyk, bez notatki)',
         'set' => ['nota' => null]],
        ['t' => 'crm_outcome_measures', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Pomiary efektów (zostają do statystyk, bez notatki)',
         'set' => ['note' => null]],
        ['t' => 'ev_registrations', 'w' => 'crm_contact_id = ?', 'do' => 'anon', 'label' => 'Zapisy na wydarzenia',
         'set' => ['first_name' => $R, 'last_name' => '', 'email' => '', 'phone' => null, 'notes' => null, 'reg_data' => null]],
        ['t' => 'mautic_events', 'w' => 'contact_id = ?', 'do' => 'anon', 'label' => 'Zdarzenia z Mautica',
         'set' => ['email' => null]],

        // — usunięcie: wiersze, od których nic nie zależy —
        ['t' => 'crm_tags', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Tagi'],
        ['t' => 'crm_group_members', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Przynależność do grup'],
        ['t' => 'crm_contact_categories', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Kategorie kartoteki'],
        ['t' => 'crm_contact_field_values', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Pola własne'],
        ['t' => 'crm_portal_tokens', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Kody i linki portalu beneficjenta'],
        ['t' => 'crm_portal_log', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Dziennik portalu beneficjenta (IP, zdarzenia)'],
        ['t' => 'crm_janitor_findings', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Znaleziska bota sprzątającego'],
        ['t' => 'crm_flow_queue', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Kolejka automatyzacji (zaplanowane kroki)'],
        ['t' => 'crm_tech_marks', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Oznaczenia techniczne'],
        ['t' => 'mautic_contact_map', 'w' => 'contact_id = ?', 'do' => 'delete', 'label' => 'Powiązanie z Mauticiem'],

        // — zostaje: nie ruszamy, powód w podglądzie —
        ['t' => 'donations', 'w' => 'contact_id = ?', 'do' => 'keep', 'label' => 'Darowizny',
         'reason' => 'dokumenty księgowe — ustawa o rachunkowości (moduł Finanse)'],
        ['t' => 'invoices', 'w' => 'contact_id = ?', 'do' => 'keep', 'label' => 'Faktury',
         'reason' => 'dokumenty księgowe — ustawa o rachunkowości i VAT'],
        ['t' => 'crm_status_auto_log', 'w' => 'contact_id = ?', 'do' => 'keep', 'label' => 'Dziennik automatycznych zmian statusu',
         'reason' => 'nie zawiera danych osobowych (statusy i daty)'],
        ['t' => 'crm_households', 'w' => 'primary_contact_id = ?', 'do' => 'keep', 'label' => 'Gospodarstwo domowe (osoba główna)',
         'reason' => 'dotyczy także innych osób — wymaga osobnej decyzji'],
    ];
}

/** Czy działanie ze specyfikacji da się wykonać w tej bazie (tabela i ewentualna tabela z podzapytania istnieją). */
function _crm_priv_spec_ok(array $s): bool
{
    return _crm_priv_cols($s['t']) && (empty($s['req']) || _crm_priv_cols($s['req']));
}

/** Tabele, których wiersze świadczą, że „coś od kartoteki zależy” (blokują twarde usunięcie). */
function _crm_privacy_dependents(): array
{
    return [
        'crm_communications', 'crm_notes', 'crm_cases', 'crm_activities', 'crm_tasks', 'crm_events',
        'crm_offers', 'crm_opportunities', 'crm_consents', 'crm_campaign_recipients', 'crm_campaign_events',
        'action_message_recipients', 'crm_action_links', 'crm_outcome_measures', 'crm_contact_services',
        'crm_form_intake_log', 'crm_automation_log', 'crm_status_auto_log', 'ev_registrations', 'mautic_events',
        'donations', 'invoices', 'crm_households',
    ];
}

/**
 * Powody blokady kartoteki (pusta lista = można działać).
 * Wszystkie dotyczą rdzenia SZO, umów albo obowiązku przechowywania.
 *
 * @return list<string>
 */
function crm_privacy_blockers(array $c): array
{
    $cid = (int)$c['id'];
    $why = [];
    $years = CRM_PRIVACY_KEEP_YEARS;
    $email = mb_strtolower(trim((string)($c['email'] ?? '')));

    if (!empty($c['anonymized_at'])) $why[] = 'kartoteka jest już zanonimizowana';
    if (!empty($c['retention_hold'])) $why[] = 'kartoteka ręcznie wyłączona z retencji';

    // Umowy (rdzeń SZO): po kartotece osób / PESEL-u / NIP-ie i po adresie e-mail
    $contracts = [];
    try { if (function_exists('crm_contact_contracts')) $contracts = crm_contact_contracts($c); } catch (\Throwable $e) {}
    if ($contracts) $why[] = 'powiązana z umową (' . count($contracts) . ') — umów nie ruszamy';
    if ($email !== '' && !$contracts) {
        $n = 0;
        foreach (['umowy_wolontariat', 'umowy_zlecenie', 'umowy_dzielo', 'umowy_praca', 'umowy_uslugi',
                  'umowy_powierzenie', 'umowy_inne', 'umowy_szk'] as $t) {
            if (isset(_crm_priv_cols($t)['email'])) $n += _crm_priv_count($t, 'LOWER(TRIM(email)) = ?', [$email]);
        }
        if ($n) $why[] = 'adres e-mail występuje w umowie (' . $n . ') — umów nie ruszamy';
    }
    if ((int)($c['person_id'] ?? 0) > 0) $why[] = 'powiązana z kartoteką osób SZO (kadry, umowy)';
    if ($email !== '' && _crm_priv_count('users', 'LOWER(TRIM(email)) = ?', [$email])) {
        $why[] = 'adres e-mail konta użytkownika SZO';
    }

    // Sprawy: otwarte, powiązane z umową albo z EZD
    $active = function_exists('crm_case_active_sql') ? crm_case_active_sql('status') : "status IN ('open','in_progress')";
    if (_crm_priv_count('crm_cases', "contact_id = ? AND {$active}", [$cid])) $why[] = 'otwarta sprawa';
    if (isset(_crm_priv_cols('crm_cases')['contract_id'])
        && _crm_priv_count('crm_cases', "contact_id = ? AND COALESCE(contract_id, 0) > 0", [$cid])) {
        $why[] = 'sprawa powiązana z umową';
    }
    if (_crm_priv_count('crm_cases', "contact_id = ? AND COALESCE(ezd_sprawa_id, 0) > 0", [$cid])
        || _crm_priv_count('crm_communications', "contact_id = ? AND COALESCE(ezd_sprawa_id, 0) > 0", [$cid])) {
        $why[] = 'dokumenty zarejestrowane w EZD (przepisy archiwalne)';
    }

    // Księgowość: świeże dokumenty
    if (_crm_priv_count('donations', "contact_id = ? AND COALESCE(donation_date, created_at) > date('now', '-{$years} years')", [$cid])) {
        $why[] = "darowizna z ostatnich {$years} lat (rachunkowość)";
    }
    if (_crm_priv_count('invoices', "contact_id = ? AND COALESCE(issue_date, created_at) > date('now', '-{$years} years')", [$cid])) {
        $why[] = "faktura z ostatnich {$years} lat (rachunkowość)";
    }

    // Instytucja Szkoleniowa / Ewidencja TI / rekrutacja (kadry)
    if (_crm_priv_count('crm_beneficiary_links', 'contact_id = ?', [$cid])) $why[] = 'beneficjent Instytucji Szkoleniowej';
    if (_crm_priv_count('ti_nabor_submissions', 'crm_contact_id = ?', [$cid])) $why[] = 'zgłoszenie w Ewidencji TI';
    if (_crm_priv_count('rekr_applications', 'crm_contact_id = ?', [$cid])) $why[] = 'kandydat w rekrutacji (kadry)';

    // Przyjęta oferta to podstawa umowy
    if (_crm_priv_count('crm_offers', "contact_id = ? AND deleted_at IS NULL AND (status IN ('accepted','converted') OR converted_at IS NOT NULL)", [$cid])) {
        $why[] = 'przyjęta oferta (podstawa umowy)';
    }
    return $why;
}

/**
 * Plan dla jednej kartoteki.
 *
 * @return array{contact:array, blockers:list<string>, mode:string,
 *               rows:list<array{t:string,label:string,do:string,n:int,reason:string}>, records:int}
 *   mode: blocked | anonymize | delete (faktyczny tryb przy wybranym $want)
 */
function crm_privacy_plan(int $cid, string $want = 'anonymize'): array
{
    crm_privacy_migrate();
    $c = db_one("SELECT * FROM crm_contacts WHERE id = ?", [$cid]);
    if (!$c) return ['contact' => ['id' => $cid], 'blockers' => ['kartoteka nie istnieje'], 'mode' => 'blocked', 'rows' => [], 'records' => 0];

    $blockers = crm_privacy_blockers($c);
    $rows = [];
    $dep  = 0;
    foreach (crm_privacy_spec() as $s) {
        if (!_crm_priv_spec_ok($s)) continue;
        $n = _crm_priv_count($s['t'], $s['w'], array_fill(0, $s['n'] ?? 1, $cid));
        if (in_array($s['t'], _crm_privacy_dependents(), true)) $dep += $n;
        if (!$n) continue;
        $rows[] = ['t' => $s['t'], 'label' => $s['label'], 'do' => $s['do'], 'n' => $n, 'reason' => (string)($s['reason'] ?? '')];
    }
    // Lista blokad wysyłki trzyma adres celowo — bez niej osoba mogłaby dostać kolejny mailing
    $email = mb_strtolower(trim((string)($c['email'] ?? '')));
    if ($email !== '' && ($n = _crm_priv_count('crm_suppressions', 'LOWER(TRIM(email)) = ?', [$email]))) {
        $rows[] = ['t' => 'crm_suppressions', 'label' => 'Lista blokad wysyłki', 'do' => 'keep', 'n' => $n,
                   'reason' => 'adres zostaje, żeby nie wysłać do tej osoby ponownie (sprzeciw, art. 21 RODO)'];
    }

    $mode = $blockers ? 'blocked' : (($want === 'delete' && $dep === 0) ? 'delete' : 'anonymize');
    array_unshift($rows, ['t' => 'crm_contacts', 'label' => 'Kartoteka',
        'do' => $mode === 'delete' ? 'delete' : 'anon', 'n' => 1,
        'reason' => $mode === 'delete' ? '' : 'zostaje jako ślad (typ, status, źródło, daty), dane osobowe znikają']);
    if ($mode === 'delete') {
        // przy usunięciu kartoteki historia zmian i osoby kontaktowe idą razem z nią
        foreach ($rows as &$r) if (in_array($r['t'], ['crm_contact_audit', 'crm_contact_persons'], true)) $r['do'] = 'delete';
        unset($r);
    }
    $records = 0;
    foreach ($rows as $r) if ($r['do'] !== 'keep') $records += $r['n'];
    return ['contact' => $c, 'blockers' => $blockers, 'mode' => $mode, 'rows' => $rows, 'records' => $records,
            'dependents' => $dep];
}

/** UPDATE według 'set' ze specyfikacji; zwraca liczbę wierszy. */
function _crm_priv_apply_set(string $table, string $where, array $params, array $set): int
{
    $cols = _crm_priv_cols($table);
    if (!$cols) return 0;
    $parts = []; $vals = [];
    foreach ($set as $col => $v) {
        if (!array_key_exists($col, $cols)) continue;
        if (is_array($v) && isset($v['raw'])) { $parts[] = "{$col} = {$v['raw']}"; continue; }
        if ($v === null && $cols[$col]) $v = '';
        $parts[] = "{$col} = ?"; $vals[] = $v;
    }
    if (!$parts) return 0;
    $st = db()->prepare("UPDATE {$table} SET " . implode(', ', $parts) . " WHERE {$where}");
    $st->execute(array_merge($vals, $params));
    return $st->rowCount();
}

/**
 * Wykonanie planu dla jednej kartoteki — w transakcji wywołującego.
 * @return array{mode:string, tables:array<string,int>}
 */
function _crm_privacy_execute_one(int $cid, string $want, string $reason): array
{
    $plan = crm_privacy_plan($cid, $want);
    if ($plan['mode'] === 'blocked') return ['mode' => 'blocked', 'tables' => []];

    $pdo = db();
    $tables = [];
    $add = static function (string $t, int $n) use (&$tables) { if ($n) $tables[$t] = ($tables[$t] ?? 0) + $n; };
    $now = date('Y-m-d H:i:s');

    if ($plan['mode'] === 'delete') {
        foreach (crm_privacy_spec() as $s) {
            if ($s['do'] !== 'delete' || !_crm_priv_spec_ok($s)) continue;
            $st = $pdo->prepare("DELETE FROM {$s['t']} WHERE {$s['w']}");
            $st->execute(array_fill(0, $s['n'] ?? 1, $cid));
            $add($s['t'], $st->rowCount());
        }
        // osoby kontaktowe tej kartoteki usuwamy, wpisy tej osoby w innych kartotekach anonimizujemy
        $st = $pdo->prepare("DELETE FROM crm_contact_persons WHERE contact_id = ?"); $st->execute([$cid]);
        $add('crm_contact_persons', $st->rowCount());
        $add('crm_contact_persons', _crm_priv_apply_set('crm_contact_persons', 'linked_contact_id = ?', [$cid],
            ['imie_nazwisko' => CRM_PRIVACY_REDACTED, 'email' => null, 'telefon' => null, 'stanowisko' => null, 'notatka' => null, 'linked_contact_id' => null]));
        $st = $pdo->prepare("DELETE FROM crm_contact_audit WHERE contact_id = ?"); $st->execute([$cid]);
        $add('crm_contact_audit', $st->rowCount());
        $st = $pdo->prepare("DELETE FROM crm_contacts WHERE id = ?"); $st->execute([$cid]);
        $add('crm_contacts', $st->rowCount());
        return ['mode' => 'delete', 'tables' => $tables];
    }

    // 1. Kartoteka — wszystkie pola mogące identyfikować osobę
    $wipe = array_fill_keys(array_merge(CRM_RETENTION_WIPE_FIELDS, [
        'imie', 'nazwisko', 'organizacja', 'nip', 'regon', 'krs', 'osoba_kontaktowa', 'critical_note',
        'email_kind_why', 'addr_street', 'addr_house', 'addr_flat', 'addr_postal', 'addr_city', 'teryt_kod',
        'office_push_error',
    ]), null);
    $wipe['imie_nazwisko'] = 'Dane usunięte (RODO)';
    $wipe['anonymized_at'] = $now;
    $wipe['crm_active']    = 0;
    $wipe['portal_active'] = 0;
    $wipe['is_critical']   = 0;
    $add('crm_contacts', _crm_priv_apply_set('crm_contacts', 'id = ?', [$cid], $wipe));

    // 2. Tabele CRM według specyfikacji
    foreach (crm_privacy_spec() as $s) {
        if ($s['do'] === 'keep' || !_crm_priv_spec_ok($s)) continue;
        $p = array_fill(0, $s['n'] ?? 1, $cid);
        if ($s['do'] === 'delete') {
            $st = $pdo->prepare("DELETE FROM {$s['t']} WHERE {$s['w']}");
            $st->execute($p);
            $add($s['t'], $st->rowCount());
        } else {
            $add($s['t'], _crm_priv_apply_set($s['t'], $s['w'], $p, $s['set']));
        }
    }

    // 3. Ślad w historii kartoteki — dowód wykonania obowiązku (po wyczyszczeniu dawnych wartości)
    $u = function_exists('current_user') ? (current_user() ?? []) : [];
    $pdo->prepare("INSERT INTO crm_contact_audit (contact_id, field, old_value, new_value, user_id, user_name, created_at)
                   VALUES (?, 'anonimizacja', ?, ?, ?, ?, ?)")
        ->execute([$cid, 'dane osobowe w tabelach CRM', 'usunięte — ' . $reason,
                   (int)($u['id'] ?? 0) ?: null,
                   (function_exists('crm_user_display') && $u ? crm_user_display($u) : '') ?: 'system', $now]);

    return ['mode' => 'anonymize', 'tables' => $tables];
}

/**
 * Wykonanie dla listy kartotek: całość w jednej transakcji, wpis w dzienniku operacji
 * i w audit_log (tylko liczby — bez danych osobowych).
 *
 * @return array{ok:bool,error:string,op_id:int,anonymized:int,deleted:int,blocked:int,records:int}
 */
function crm_privacy_execute(array $ids, string $want, string $criteria, ?string $actor = null): array
{
    crm_privacy_migrate();
    $ids  = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $want = $want === 'delete' ? 'delete' : 'anonymize';
    $res  = ['ok' => false, 'error' => '', 'op_id' => 0, 'anonymized' => 0, 'deleted' => 0, 'blocked' => 0, 'records' => 0];
    if (!$ids) { $res['error'] = 'Nie wybrano żadnej kartoteki.'; return $res; }

    $pdo = db();
    $own = !$pdo->inTransaction();
    $tables = [];
    try {
        if ($own) $pdo->beginTransaction();
        foreach ($ids as $cid) {
            $r = _crm_privacy_execute_one($cid, $want, 'usuwanie i anonimizacja danych (CRM)');
            if ($r['mode'] === 'blocked') { $res['blocked']++; continue; }
            $r['mode'] === 'delete' ? $res['deleted']++ : $res['anonymized']++;
            foreach ($r['tables'] as $t => $n) $tables[$t] = ($tables[$t] ?? 0) + $n;
        }
        $res['records'] = array_sum($tables);
        ksort($tables);

        $u = function_exists('current_user') ? (current_user() ?? []) : [];
        $res['op_id'] = (int)db_insert('crm_privacy_ops', [
            'created_at'          => date('Y-m-d H:i:s'),
            'user_id'             => (int)($u['id'] ?? 0) ?: null,
            'user_name'           => $actor ?? (string)(($u['imie_nazwisko'] ?? '') ?: ($u['name'] ?? ($u['username'] ?? ''))),
            'mode'                => $want,
            'criteria'            => mb_substr($criteria, 0, 300),
            'contacts_anonymized' => $res['anonymized'],
            'contacts_deleted'    => $res['deleted'],
            'contacts_blocked'    => $res['blocked'],
            'records'             => $res['records'],
            'tables_json'         => json_encode($tables, JSON_UNESCAPED_UNICODE),
        ]);
        if (function_exists('audit_log')) {
            audit_log('crm_privacy_run', [
                'op_id' => $res['op_id'], 'mode' => $want, 'anonymized' => $res['anonymized'],
                'deleted' => $res['deleted'], 'blocked' => $res['blocked'], 'records' => $res['records'],
            ]);
        }
        if ($own) $pdo->commit();
        $res['ok'] = true;
    } catch (\Throwable $e) {
        error_log('[crm_privacy_execute] ' . $e->getMessage());
        if (!$own) throw $e;    // transakcja wywołującego — niech ona zdecyduje o wycofaniu całości
        if ($pdo->inTransaction()) $pdo->rollBack();
        $res['error'] = 'Operacja przerwana, nic nie zmieniono: ' . $e->getMessage();
    }
    return $res;
}

// ── Wybór kartotek ───────────────────────────────────────────────────────────

/** Kryteria wyboru: klucz => etykieta. */
function crm_privacy_criteria(): array
{
    return [
        'manual'   => 'Wybór ręczny (wyszukaj po nazwie, e-mailu albo numerze)',
        'inactive' => 'Brak aktywności od N lat',
        'consent'  => 'Wycofana zgoda (ostatnia decyzja w danym celu: brak zgody)',
        'optout'   => 'Rezygnacja z wysyłki (e-mail)',
        'flagged'  => 'Oznaczone przez retencję do przeglądu',
    ];
}

/**
 * Kartoteki spełniające kryterium (bez zanonimizowanych). Najwyżej $limit.
 * @return list<array{id:int,imie_nazwisko:string,email:?string,type:string,status:string,last_touch:string,crm_active:int}>
 */
function crm_privacy_find(string $crit, array $o = [], int $limit = 200): array
{
    crm_privacy_migrate();
    $limit = max(1, min(1000, $limit));
    $touch = "MAX(COALESCE((SELECT MAX(sent_at) FROM crm_communications m WHERE m.contact_id = c.id), ''),
                  COALESCE(c.updated_at, ''), COALESCE(c.created_at, ''))";
    $base  = "SELECT c.id, c.imie_nazwisko, c.email, c.type, c.status, c.crm_active, {$touch} AS last_touch
                FROM crm_contacts c WHERE c.anonymized_at IS NULL";
    $p = [];
    switch ($crit) {
        case 'manual':
            $q = trim((string)($o['q'] ?? ''));
            $ids = array_values(array_filter(array_map('intval', (array)($o['ids'] ?? []))));
            if ($q === '' && !$ids) return [];
            $w = [];
            if ($ids) { $w[] = 'c.id IN (' . implode(',', $ids) . ')'; }
            if ($q !== '') {
                if (ctype_digit($q)) { $w[] = 'c.id = ?'; $p[] = (int)$q; }
                $w[] = 'c.imie_nazwisko LIKE ?'; $p[] = '%' . $q . '%';
                $w[] = 'c.email LIKE ?';         $p[] = '%' . $q . '%';
                $w[] = 'c.telefon LIKE ?';       $p[] = '%' . $q . '%';
            }
            $sql = "{$base} AND (" . implode(' OR ', $w) . ") ORDER BY c.imie_nazwisko LIMIT {$limit}";
            break;
        case 'inactive':
            $years = max(1, min(30, (int)($o['years'] ?? 3)));
            $sql = "SELECT * FROM ({$base}) t WHERE t.last_touch < datetime('now', '-{$years} years')
                    ORDER BY t.last_touch LIMIT {$limit}";
            break;
        case 'consent':
            // ostatnia decyzja w każdym celu; wystarczy jeden cel z wycofaną zgodą
            $sql = "{$base} AND EXISTS (
                        SELECT 1 FROM crm_consents k
                         WHERE k.contact_id = c.id AND k.granted = 0
                           AND NOT EXISTS (SELECT 1 FROM crm_consents k2
                                            WHERE k2.contact_id = k.contact_id AND k2.purpose_id = k.purpose_id
                                              AND (k2.event_at > k.event_at OR (k2.event_at = k.event_at AND k2.id > k.id))))
                    ORDER BY c.imie_nazwisko LIMIT {$limit}";
            break;
        case 'optout':
            $sql = "{$base} AND COALESCE(c.email_opt_out, 0) = 1 ORDER BY c.imie_nazwisko LIMIT {$limit}";
            break;
        case 'flagged':
            $sql = "{$base} AND c.retention_flagged_at IS NOT NULL ORDER BY c.retention_flagged_at LIMIT {$limit}";
            break;
        default:
            return [];
    }
    try { return db_all($sql, $p); }
    catch (\Throwable $e) { error_log('[crm_privacy_find] ' . $e->getMessage()); return []; }
}

/** Dziennik operacji (najnowsze na górze). */
function crm_privacy_ops(int $limit = 50): array
{
    crm_privacy_migrate();
    try { return db_all("SELECT * FROM crm_privacy_ops ORDER BY id DESC LIMIT " . max(1, min(500, $limit))); }
    catch (\Throwable $e) { return []; }
}

/** Etykiety tabel do dziennika (z specyfikacji). */
function crm_privacy_table_labels(): array
{
    $out = ['crm_contacts' => 'Kartoteki', 'crm_contact_audit' => 'Historia zmian kartoteki',
            'crm_contact_persons' => 'Osoby kontaktowe'];
    foreach (crm_privacy_spec() as $s) $out[$s['t']] ??= $s['label'];
    return $out;
}

// ── Wnioski potwierdzane mailem przez samą osobę ─────────────────────────────
//
// Wniosek składa pracownik (crm/anonymize.php) albo osoba w Panelu beneficjenta
// (uczestnik/dane.php). Osoba dostaje mail z jednorazowym linkiem ważnym
// CRM_PRIVACY_LINK_DAYS dni. Link otwiera stronę uczestnik/usun-dane.php, a dopiero
// kliknięcie tam przycisku (POST) uruchamia anonimizację — skanery poczty, które
// same otwierają linki, niczego nie usuną. W bazie leży tylko skrót tokenu.

const CRM_PRIVACY_LINK_DAYS = 7;

/** Stany wniosku: klucz => etykieta. */
function crm_privacy_request_statuses(): array
{
    return [
        'pending'   => 'Czeka na potwierdzenie osoby',
        'done'      => 'Wykonany',
        'blocked'   => 'Zablokowany — wymaga decyzji zespołu',
        'expired'   => 'Link wygasł',
        'cancelled' => 'Anulowany',
        'failed'    => 'Błąd wykonania',
    ];
}

/** Adres strony potwierdzenia (publiczna, działa także przy wyłączonym portalu). */
function crm_privacy_confirm_url(string $token): string
{
    return rtrim(APP_URL, '/') . '/uczestnik/usun-dane.php?t=' . rawurlencode($token);
}

/** Powiadomienie opiekuna kartoteki (albo administratorów) — bez danych osobowych w treści. */
function _crm_privacy_notify_staff(int $contact_id, string $title): void
{
    try {
        require_once __DIR__ . '/notifications.php';
        $owner = (int)(db_one("SELECT owner_id FROM crm_contacts WHERE id=?", [$contact_id])['owner_id'] ?? 0);
        $uids = $owner ? [$owner] : array_column(db_all("SELECT id FROM users WHERE role='admin' AND COALESCE(is_active,1)=1 LIMIT 3"), 'id');
        foreach ($uids as $u) notif_create((int)$u, 'crm_privacy', $title, 'Usuwanie i anonimizacja danych', APP_URL . '/crm/anonymize.php#wnioski');
    } catch (\Throwable $e) {}
}

// ── Rejestracja wniosku w EZD (2026-12-04) ──────────────────────────────────
//
// Każdy wniosek (z portalu albo od pracownika) dostaje własną sprawę w EZD w haśle JRWA
// „042 Żądania osób, których dane dotyczą” (pod „04 Ochrona danych osobowych”; symbol
// w ustawieniu organizacji ezd_rodo_wnioski_jrwa), a w niej pismo przychodzące wypełnione
// ze wzoru „Żądanie usunięcia danych osobowych” (art. 17 RODO). Po wykonaniu dochodzi pismo
// wychodzące z informacją dla osoby.
//
// Sprawy EZD NIE wiążemy z kartoteką CRM (crm_cases / crm_communications.ezd_sprawa_id):
// takie powiązanie zablokowałoby anonimizację („dokumenty w EZD”). Numer sprawy jest tylko
// przy wniosku (crm_privacy_requests.ezd_sprawa_id / ezd_znak). Pisma w EZD zostają —
// to dokumentacja kancelaryjna, że żądanie przyjęto i wykonano.

function _crm_privacy_ezd_ready(): bool
{
    if (function_exists('module_enabled') && !module_enabled('ezd_enabled')) return false;
    if (!function_exists('ezd_sprawa_create')) {
        if (!is_file(__DIR__ . '/ezd.php')) return false;
        require_once __DIR__ . '/ezd.php';
    }
    return function_exists('ezd_sprawa_create') && function_exists('ezd_pismo_create');
}

/** Autor wpisów w EZD: pracownik, który złożył wniosek, a przy wniosku z portalu opiekun kartoteki albo administrator. */
function _crm_privacy_ezd_user(array $req, ?array $c = null): int
{
    $uid = (int)($req['requested_by'] ?? 0) ?: (int)($c['owner_id'] ?? 0);
    if (!$uid) $uid = (int)(db_one("SELECT id FROM users WHERE role='admin' AND COALESCE(is_active,1)=1 ORDER BY id LIMIT 1")['id'] ?? 0);
    return $uid;
}

/** Teczka roczna wniosków RODO (hasło JRWA i teczka zakładane w razie potrzeby). */
function _crm_privacy_ezd_teczka_id(int $user_id): int
{
    $sym = trim((string)(function_exists('org_setting') ? org_setting('ezd_rodo_wnioski_jrwa') : '')) ?: '042';
    $j = db_one("SELECT id FROM ezd_jrwa WHERE symbol=?", [$sym]);
    if ($j) $jid = (int)$j['id'];
    else {
        $parent = db_one("SELECT id FROM ezd_jrwa WHERE symbol='04'");
        db()->prepare("INSERT INTO ezd_jrwa (symbol,title,kat_arch,description,parent_id,sort_order) VALUES (?,?,?,?,?,?)")
            ->execute([$sym, 'Żądania osób, których dane dotyczą', 'B5',
                       'Wnioski z art. 15–22 RODO, m.in. o usunięcie danych (CRM → Usuwanie i anonimizacja danych)',
                       $parent ? (int)$parent['id'] : null, 42]);
        $jid = (int)db()->lastInsertId();
    }
    $rok = (int)date('Y');
    $t = db_one("SELECT id FROM ezd_teczki WHERE jrwa_id=? AND rok=? AND status='open' ORDER BY id LIMIT 1", [$jid, $rok]);
    if ($t) return (int)$t['id'];
    return ezd_teczka_create(['jrwa_id' => $jid, 'symbol' => $sym, 'title' => "Żądania osób, których dane dotyczą $rok",
                              'rok' => $rok, 'owner_id' => null], $user_id);
}

/** Treść pisma ze wzoru „Żądanie usunięcia danych osobowych” wypełniona danymi wniosku. */
function _crm_privacy_request_letter(array $req, array $c, string $org): string
{
    $actions = [];
    try {
        foreach (db_all("SELECT a.nazwa FROM crm_action_links l JOIN actions a ON a.id=l.action_id WHERE l.contact_id=? ORDER BY a.nazwa", [(int)$c['id']]) as $a) $actions[] = (string)$a['nazwa'];
    } catch (\Throwable $e) {}
    $kanal = $req['source'] === 'portal'
        ? 'Panel beneficjenta (wniosek złożony elektronicznie przez osobę zalogowaną do portalu)'
        : 'zarejestrowany przez pracownika: ' . $req['requester'] . ' (dane z kartoteki CRM)';
    $L = [
        'WNIOSEK BENEFICJENTA O USUNIĘCIE DANYCH OSOBOWYCH Z SYSTEMÓW FEER',
        '',
        'Do: ' . $org,
        'Od: ' . (string)$c['imie_nazwisko'],
        'Adres / e-mail do odpowiedzi: ' . (trim((string)$c['email']) ?: '—'),
        'Identyfikator Beneficjenta: kartoteka CRM nr ' . (int)$c['id'] . ', wniosek nr ' . (int)$req['id'],
        '',
        'ŻĄDANIE USUNIĘCIA DANYCH OSOBOWYCH',
        '',
        'Jako Beneficjent i osoba, której dane dotyczą, na podstawie art. 17 ust. 1 RODO wnoszę o niezwłoczne usunięcie dotyczących mnie danych osobowych przetwarzanych w systemach FEER oraz w innych zbiorach pozostających pod kontrolą FEER, w związku z udziałem w ' . ($actions ? implode(', ', $actions) : 'działaniach FEER') . ', w zakresie, w jakim zachodzą przesłanki usunięcia danych i nie ma zastosowania wyjątek przewidziany w art. 17 ust. 3 RODO.',
        '',
        'Żądanie obejmuje dane pozwalające zidentyfikować mnie jako Beneficjenta, w tym dane znajdujące się w systemach i bazach danych FEER oraz ich kopie, o ile ich dalsze przechowywanie nie jest konieczne na podstawie przepisów prawa lub z innej przesłanki określonej w RODO.',
        '',
        'Jeżeli usunięcie całości lub części danych nie będzie możliwe, proszę o wskazanie, których danych to dotyczy, konkretnej podstawy prawnej i celu dalszego przetwarzania, zastosowanego wyjątku od prawa do usunięcia oraz okresu przechowywania albo kryteriów jego ustalenia.',
        '',
        'Proszę o poinformowanie mnie o działaniach podjętych w związku z niniejszym żądaniem w terminie określonym w art. 12 ust. 3 RODO. Jeżeli FEER nie jest administratorem tych danych, proszę o wskazanie właściwego administratora oraz, o ile jest to możliwe, przekazanie mu niniejszego żądania.',
        '',
        'Proszę o przekazanie odpowiedzi na wskazany wyżej adres e-mail.',
        '',
        '— Dane rejestracyjne —',
        'Kanał: ' . $kanal,
        'Data złożenia: ' . date('d.m.Y H:i', strtotime((string)$req['created_at'])),
        'Podpis: wniosek elektroniczny; tożsamość potwierdzana kliknięciem jednorazowego linku wysłanego na adres e-mail z kartoteki (wpisanie adresu i oświadczenie „Rozumiem”).',
    ];
    return implode("\n", $L);
}

/**
 * Zakłada sprawę EZD dla wniosku i rejestruje pismo przychodzące. Błąd EZD nie blokuje wniosku
 * (zapisuje się w nocie wniosku). @return array{id:int,znak:string}|null
 */
function _crm_privacy_ezd_register(int $request_id): ?array
{
    if (!_crm_privacy_ezd_ready()) return null;
    $req = db_one("SELECT * FROM crm_privacy_requests WHERE id=?", [$request_id]);
    $c   = $req ? db_one("SELECT * FROM crm_contacts WHERE id=?", [(int)$req['contact_id']]) : null;
    if (!$req || !$c) return null;
    $uid = _crm_privacy_ezd_user($req, $c);
    $org = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER');
    try {
        $sid = ezd_sprawa_create([
            'teczka_id'   => _crm_privacy_ezd_teczka_id($uid),
            'title'       => 'Żądanie usunięcia danych osobowych (art. 17 RODO), wniosek nr ' . $request_id,
            'description' => 'Wniosek z modułu CRM → Usuwanie i anonimizacja danych. Kanał: ' . ($req['source'] === 'portal' ? 'Panel beneficjenta' : 'CRM') . '. Termin odpowiedzi: art. 12 ust. 3 RODO (miesiąc).',
            'priority'    => 'normal',
            'owner_id'    => ((int)($c['owner_id'] ?? 0)) ?: ($uid ?: null),
            'deadline'    => date('Y-m-d', strtotime('+30 days')),
            'ref_type'    => 'crm_privacy',
            'ref_id'      => $request_id,
        ], $uid);
        ezd_pismo_create([
            'sprawa_id'     => $sid,
            'kierunek'      => 'przychodzace',
            'title'         => 'Żądanie usunięcia danych osobowych (art. 17 RODO)',
            'tresc'         => _crm_privacy_request_letter($req, $c, $org),
            'nadawca'       => (string)$c['imie_nazwisko'] . (trim((string)$c['email']) !== '' ? ' <' . trim((string)$c['email']) . '>' : ''),
            'odbiorca'      => $org,
            'data_pisma'    => date('Y-m-d'),
            'data_wplywu'   => date('Y-m-d'),
            'status'        => 'nowe',
            'owner_id'      => ((int)($c['owner_id'] ?? 0)) ?: null,
            'rodzaj_medium' => $req['source'] === 'portal' ? 'inne' : 'email',
        ], $uid);
        $znak = (string)(db_one("SELECT znak_sprawy FROM ezd_sprawy WHERE id=?", [$sid])['znak_sprawy'] ?? '');
        db()->prepare("UPDATE crm_privacy_requests SET ezd_sprawa_id=?, ezd_znak=? WHERE id=?")->execute([$sid, $znak, $request_id]);
        return ['id' => $sid, 'znak' => $znak];
    } catch (\Throwable $e) {
        error_log('[crm_privacy_ezd_register] ' . $e->getMessage());
        try {
            db()->prepare("UPDATE crm_privacy_requests SET note=TRIM(COALESCE(note,'') || ' EZD: nie zarejestrowano (' || ? || ')') WHERE id=?")
                ->execute([mb_substr($e->getMessage(), 0, 150), $request_id]);
        } catch (\Throwable $e2) {}
        return null;
    }
}

/** Pismo w sprawie EZD wniosku (np. informacja o wykonaniu); bez sprawy — nic. */
function _crm_privacy_ezd_letter(int $request_id, string $kierunek, string $title, string $tresc, string $party): void
{
    $req = db_one("SELECT r.ezd_sprawa_id, r.requested_by, c.owner_id FROM crm_privacy_requests r LEFT JOIN crm_contacts c ON c.id=r.contact_id WHERE r.id=?", [$request_id]);
    if (!$req || empty($req['ezd_sprawa_id']) || !_crm_privacy_ezd_ready()) return;
    $org = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'FEER');
    try {
        ezd_pismo_create([
            'sprawa_id' => (int)$req['ezd_sprawa_id'], 'kierunek' => $kierunek, 'title' => $title, 'tresc' => $tresc,
            'nadawca' => $kierunek === 'wychodzace' ? $org : $party, 'odbiorca' => $kierunek === 'wychodzace' ? $party : $org,
            'data_pisma' => date('Y-m-d'), 'data_wplywu' => $kierunek === 'przychodzace' ? date('Y-m-d') : null,
            'data_wysylki' => $kierunek === 'wychodzace' ? date('Y-m-d') : null,
            'status' => $kierunek === 'wychodzace' ? 'zakonczone' : 'nowe', 'rodzaj_medium' => 'email',
        ], _crm_privacy_ezd_user($req, $req));
    } catch (\Throwable $e) { error_log('[crm_privacy_ezd_letter] ' . $e->getMessage()); }
}

/**
 * Złożenie wniosku: sprawdza blokady, zakłada wniosek i wysyła osobie mail z linkiem.
 * Kartoteka zablokowana (umowa, rdzeń SZO, obowiązek przechowywania) dostaje wniosek
 * w stanie „blocked” bez linku — zespół musi się nim zająć ręcznie.
 *
 * @param string $source crm | portal
 * @return array{ok:bool,status:string,error:string,id:int,blockers:list<string>}
 */
function crm_privacy_request_create(int $contact_id, string $source = 'crm', string $mode = 'anonymize'): array
{
    crm_privacy_migrate();
    $out = ['ok' => false, 'status' => '', 'error' => '', 'id' => 0, 'blockers' => [], 'ezd_znak' => ''];
    $c = db_one("SELECT * FROM crm_contacts WHERE id=?", [$contact_id]);
    if (!$c || !empty($c['anonymized_at'])) { $out['error'] = 'Kartoteka nie istnieje albo jest już zanonimizowana.'; return $out; }
    $email = trim((string)$c['email']);
    $source = $source === 'portal' ? 'portal' : 'crm';
    $mode   = $mode === 'delete' ? 'delete' : 'anonymize';
    $u = function_exists('current_user') ? (current_user() ?? []) : [];
    $who = $source === 'portal' ? 'Portal beneficjenta'
         : ((string)(($u['imie_nazwisko'] ?? '') ?: ($u['name'] ?? 'pracownik')));
    $now = date('Y-m-d H:i:s');

    $blockers = crm_privacy_blockers($c);
    // poprzednie niepotwierdzone wnioski tej osoby tracą ważność — działa tylko najnowszy link
    db()->prepare("UPDATE crm_privacy_requests SET status='cancelled', token_hash=NULL WHERE contact_id=? AND status='pending'")
        ->execute([$contact_id]);

    if ($blockers) {
        $out['id'] = (int)db_insert('crm_privacy_requests', [
            'contact_id' => $contact_id, 'source' => $source, 'mode' => $mode, 'status' => 'blocked',
            'requested_by' => $source === 'crm' ? ((int)($u['id'] ?? 0) ?: null) : null, 'requester' => $who,
            'note' => mb_substr(implode('; ', $blockers), 0, 1000), 'created_at' => $now,
        ]);
        $ezd = _crm_privacy_ezd_register($out['id']);
        $out['ezd_znak'] = $ezd['znak'] ?? '';
        _crm_privacy_mail_blocked($c, $out['ezd_znak']);
        _crm_privacy_notify_staff($contact_id, 'Wniosek o usunięcie danych nr ' . $out['id'] . ' wymaga decyzji');
        if (function_exists('audit_log')) audit_log('crm_privacy_request', ['id' => $out['id'], 'source' => $source, 'status' => 'blocked', 'ezd' => $out['ezd_znak']]);
        return array_merge($out, ['ok' => true, 'status' => 'blocked', 'blockers' => $blockers]);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $out['error'] = 'Kartoteka nie ma poprawnego adresu e-mail, więc osoba nie może potwierdzić wniosku.';
        return $out;
    }

    $token = bin2hex(random_bytes(32));
    $out['id'] = (int)db_insert('crm_privacy_requests', [
        'contact_id' => $contact_id, 'source' => $source, 'mode' => $mode, 'status' => 'pending',
        'token_hash' => hash('sha256', $token),
        'expires_at' => date('Y-m-d H:i:s', time() + CRM_PRIVACY_LINK_DAYS * 86400),
        'requested_by' => $source === 'crm' ? ((int)($u['id'] ?? 0) ?: null) : null, 'requester' => $who,
        'created_at' => $now,
    ]);

    $ezd = _crm_privacy_ezd_register($out['id']);
    $out['ezd_znak'] = $ezd['znak'] ?? '';

    require_once __DIR__ . '/mail_queue.php';
    $org  = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
    $name = trim((string)($c['imie'] ?? '')) ?: (string)$c['imie_nazwisko'];
    $url  = crm_privacy_confirm_url($token);
    // Treść przepisana skillem humanizer (2026-12-04)
    $html = '<p>Dzień dobry' . ($name !== '' ? ', ' . h($name) : '') . ',</p>'
        . '<p>dostaliśmy prośbę o usunięcie Twoich danych z naszej bazy kontaktów. Usuniemy je dopiero wtedy, gdy to potwierdzisz.</p>'
        . '<p><a href="' . h($url) . '" style="display:inline-block;background:#B42318;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Potwierdzam usunięcie danych</a></p>'
        . '<p>Usuniemy imię i nazwisko, adres e-mail, telefon, adres, notatki i treść korespondencji z nami. Zostanie tylko to, co musimy przechowywać z mocy prawa, na przykład umowy i dokumenty księgowe.</p>'
        . ($out['ezd_znak'] !== '' ? '<p>Wniosek zarejestrowaliśmy jako sprawę nr <strong>' . h($out['ezd_znak']) . '</strong>. Jeśli będziesz do nas pisać w tej sprawie, podaj ten numer.</p>' : '')
        . '<p style="color:#4B5563;font-size:13px">Link jest ważny ' . CRM_PRIVACY_LINK_DAYS . ' dni i działa tylko raz. Jeśli to nie Ty prosisz o usunięcie danych, zignoruj tę wiadomość. Twoje dane zostaną wtedy bez zmian.</p>'
        . '<p>Pozdrawiamy<br>' . h($org) . '</p>';
    $ok = (bool)mail_queue_add($email, (string)$c['imie_nazwisko'], 'Potwierdź usunięcie swoich danych, ' . $org,
        $html, '', 'crm_privacy', $out['id'], '', true);
    if (!$ok) {
        db()->prepare("UPDATE crm_privacy_requests SET status='failed', token_hash=NULL, note=? WHERE id=?")
            ->execute(['nie udało się wysłać maila z linkiem', $out['id']]);
        $out['error'] = 'Nie udało się wysłać maila z linkiem potwierdzającym.';
        return $out;
    }
    if (function_exists('audit_log')) audit_log('crm_privacy_request', ['id' => $out['id'], 'source' => $source, 'status' => 'pending', 'ezd' => $out['ezd_znak']]);
    if ($source === 'portal') _crm_privacy_notify_staff($contact_id, 'Wniosek o usunięcie danych nr ' . $out['id'] . ' z portalu — czeka na potwierdzenie osoby');
    return array_merge($out, ['ok' => true, 'status' => 'pending']);
}

/** Mail do osoby, gdy kartoteki nie da się zanonimizować od razu (treść: humanizer, 2026-12-04). */
function _crm_privacy_mail_blocked(array $c, string $znak): void
{
    $email = trim((string)($c['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return;
    try {
        require_once __DIR__ . '/mail_queue.php';
        $org  = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
        $name = trim((string)($c['imie'] ?? '')) ?: (string)$c['imie_nazwisko'];
        $html = '<p>Dzień dobry' . ($name !== '' ? ', ' . h($name) : '') . ',</p>'
            . '<p>przyjęliśmy Twój wniosek o usunięcie danych' . ($znak !== '' ? ' i zarejestrowaliśmy go jako sprawę nr <strong>' . h($znak) . '</strong>' : '') . '. '
            . 'Części danych nie możemy usunąć od razu, bo łączą się z umową albo z dokumentami, które musimy przechowywać z mocy prawa.</p>'
            . '<p>Sprawdzimy wniosek i w ciągu miesiąca napiszemy, których danych to dotyczy, na jakiej podstawie je przechowujemy i jak długo.</p>'
            . '<p>Pozdrawiamy<br>' . h($org) . '</p>';
        mail_queue_add($email, (string)$c['imie_nazwisko'], 'Przyjęliśmy Twój wniosek o usunięcie danych, ' . $org, $html, '', 'crm_privacy', (int)$c['id'], '', true);
    } catch (\Throwable $e) { error_log('[crm_privacy_mail_blocked] ' . $e->getMessage()); }
}

/** Wniosek po tokenie z linku (tylko oczekujący); wygasły oznacza jako „expired”. */
function crm_privacy_request_by_token(string $token): ?array
{
    crm_privacy_migrate();
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $r = db_one("SELECT * FROM crm_privacy_requests WHERE token_hash=? AND status='pending'", [hash('sha256', $token)]);
    if (!$r) return null;
    if ((string)$r['expires_at'] < date('Y-m-d H:i:s')) {
        db()->prepare("UPDATE crm_privacy_requests SET status='expired', token_hash=NULL WHERE id=?")->execute([(int)$r['id']]);
        return null;
    }
    return $r;
}

/**
 * Potwierdzenie przez osobę (kliknięcie na stronie z linku): jednorazowe, w jednej transakcji
 * z anonimizacją. Przed wykonaniem jeszcze raz sprawdza blokady — przez 7 dni mogła powstać umowa.
 *
 * @return array{ok:bool,status:string,error:string}
 */
function crm_privacy_request_confirm(string $token): array
{
    $r = crm_privacy_request_by_token($token);
    if (!$r) return ['ok' => false, 'status' => 'invalid', 'error' => 'Link jest nieważny, wygasł albo został już użyty.'];
    $rid = (int)$r['id']; $cid = (int)$r['contact_id'];
    $c = db_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]);
    $email = trim((string)($c['email'] ?? ''));
    $now = date('Y-m-d H:i:s');

    $blockers = $c ? crm_privacy_blockers($c) : ['kartoteka nie istnieje'];
    if ($blockers) {
        db()->prepare("UPDATE crm_privacy_requests SET status='blocked', token_hash=NULL, confirmed_at=?, note=? WHERE id=?")
            ->execute([$now, mb_substr(implode('; ', $blockers), 0, 1000), $rid]);
        _crm_privacy_ezd_letter($rid, 'przychodzace', 'Potwierdzenie żądania przez osobę (link e-mail)',
            'Osoba potwierdziła żądanie usunięcia danych linkiem z e-maila ' . date('d.m.Y H:i') . '. Automatyczne usunięcie wstrzymane: ' . implode('; ', $blockers) . '. Wymaga odpowiedzi zespołu (art. 12 ust. 3 RODO).',
            $c ? (string)$c['imie_nazwisko'] : '');
        if ($c) _crm_privacy_mail_blocked($c, (string)($r['ezd_znak'] ?? ''));
        _crm_privacy_notify_staff($cid, 'Wniosek o usunięcie danych nr ' . $rid . ' potwierdzony, ale wymaga decyzji');
        return ['ok' => true, 'status' => 'blocked', 'error' => ''];
    }

    $pdo = db();
    $own = !$pdo->inTransaction();
    try {
        if ($own) $pdo->beginTransaction();
        // token zużywamy przed wykonaniem — drugie kliknięcie nic nie zrobi
        $st = $pdo->prepare("UPDATE crm_privacy_requests SET token_hash=NULL, confirmed_at=? WHERE id=? AND status='pending' AND token_hash IS NOT NULL");
        $st->execute([$now, $rid]);
        if ($st->rowCount() !== 1) throw new \RuntimeException('wniosek już obsłużony');
        $res = crm_privacy_execute([$cid], (string)$r['mode'], 'wniosek nr ' . $rid . ' potwierdzony przez osobę (' . ($r['source'] === 'portal' ? 'portal' : 'CRM') . ')',
            'Osoba, której dane dotyczą');
        if (!$res['ok']) throw new \RuntimeException($res['error']);
        $pdo->prepare("UPDATE crm_privacy_requests SET status='done', done_at=?, op_id=?, result=? WHERE id=?")
            ->execute([$now, $res['op_id'], ($res['deleted'] ? 'usunięta' : 'zanonimizowana') . ', rekordów: ' . $res['records'], $rid]);
        if ($own) $pdo->commit();
    } catch (\Throwable $e) {
        if (!$own) throw $e;
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[crm_privacy_request_confirm] ' . $e->getMessage());
        try {
            db()->prepare("UPDATE crm_privacy_requests SET status='failed', token_hash=NULL, note=? WHERE id=?")
                ->execute(['błąd wykonania: ' . mb_substr($e->getMessage(), 0, 200), $rid]);
        } catch (\Throwable $e2) {}
        _crm_privacy_notify_staff($cid, 'Wniosek o usunięcie danych nr ' . $rid . ': błąd wykonania');
        return ['ok' => false, 'status' => 'failed', 'error' => 'Nie udało się usunąć danych. Zespół dostał powiadomienie i zajmie się wnioskiem.'];
    }

    // Maile z linkiem do tego wniosku (i wcześniejszych wniosków osoby) już nie są potrzebne — bez adresu i treści
    try {
        db()->prepare("UPDATE mail_queue SET to_email='', to_name='', body_html='', body_text='', subject=?
                        WHERE context_type='crm_privacy' AND context_id IN (SELECT id FROM crm_privacy_requests WHERE contact_id=?)")
            ->execute([CRM_PRIVACY_REDACTED, $cid]);
    } catch (\Throwable $e) { error_log('[crm_privacy_request_confirm] mail_queue: ' . $e->getMessage()); }

    // Krótkie potwierdzenie na adres zapamiętany przed usunięciem (treść: humanizer, 2026-12-04)
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            require_once __DIR__ . '/mail_queue.php';
            $org = (function_exists('org_setting') ? org_setting('org_name') : '') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
            $znak = (string)($r['ezd_znak'] ?? '');
            mail_queue_add($email, '', 'Usunęliśmy Twoje dane, ' . $org,
                '<p>Dzień dobry,</p><p>zgodnie z Twoją prośbą usunęliśmy Twoje dane z naszej bazy kontaktów. Na ten adres nie wyślemy już żadnej wiadomości.</p>'
                . ($znak !== '' ? '<p>Numer sprawy: ' . h($znak) . '.</p>' : '') . '<p>Pozdrawiamy<br>' . h($org) . '</p>',
                '', 'crm_privacy', $rid, '', true);
        } catch (\Throwable $e) {}
    }
    // Pismo wychodzące w sprawie EZD: informacja dla osoby o wykonaniu (bez danych z kartoteki — tych już nie ma)
    _crm_privacy_ezd_letter($rid, 'wychodzace', 'Informacja o usunięciu danych osobowych (art. 17 RODO)',
        'Na podstawie żądania potwierdzonego przez osobę ' . date('d.m.Y H:i') . ' dane osobowe w bazie kontaktów (CRM) zostały usunięte lub zanonimizowane. '
        . 'Zachowano dokumenty, których przechowywanie wynika z przepisów (umowy, dokumenty księgowe, dokumentacja kancelaryjna). Informację wysłano e-mailem.',
        $email);
    _crm_privacy_notify_staff($cid, 'Wniosek o usunięcie danych nr ' . $rid . ' wykonany');
    return ['ok' => true, 'status' => 'done', 'error' => ''];
}

/** Anulowanie oczekującego wniosku przez pracownika. */
function crm_privacy_request_cancel(int $id): bool
{
    crm_privacy_migrate();
    $st = db()->prepare("UPDATE crm_privacy_requests SET status='cancelled', token_hash=NULL WHERE id=? AND status='pending'");
    $st->execute([$id]);
    if ($st->rowCount() && function_exists('audit_log')) audit_log('crm_privacy_request', ['id' => $id, 'status' => 'cancelled']);
    return $st->rowCount() > 0;
}

/** Lista wniosków do CRM (wygasłe oznacza przy okazji). */
function crm_privacy_requests(int $limit = 100): array
{
    crm_privacy_migrate();
    try {
        db()->prepare("UPDATE crm_privacy_requests SET status='expired', token_hash=NULL WHERE status='pending' AND expires_at < ?")
            ->execute([date('Y-m-d H:i:s')]);
        return db_all("SELECT r.*, c.imie_nazwisko, c.anonymized_at
                         FROM crm_privacy_requests r LEFT JOIN crm_contacts c ON c.id = r.contact_id
                     ORDER BY r.id DESC LIMIT " . max(1, min(500, $limit)));
    } catch (\Throwable $e) { return []; }
}

/** Ostatni wniosek osoby (do portalu). */
function crm_privacy_request_last(int $contact_id): ?array
{
    crm_privacy_migrate();
    try { return db_one("SELECT * FROM crm_privacy_requests WHERE contact_id=? ORDER BY id DESC LIMIT 1", [$contact_id]) ?: null; }
    catch (\Throwable $e) { return null; }
}
