#!/usr/bin/env php
<?php
/**
 * cli/sfExport.php — eksport CRM SZO do plików CSV pod Salesforce Nonprofit Cloud (Data Loader).
 *
 * Tylko czyta bazę. Pliki numerowane w kolejności wczytywania; mapowanie i kroki:
 * docs/salesforce-nonprofit-cloud/MAPOWANIE.md
 *
 * Użycie:
 *   php cli/sfExport.php [--out=KATALOG] [--users=users_map.csv] [--sf-ids=Obiekt:plik.csv ...]
 *                        [--rt-person=ID] [--rt-org=ID] [--with-pesel] [--all] [--limit=N]
 *
 *   --out          katalog wyjściowy (domyślnie storage/sf_export/RRRRMMDD-GGMMSS)
 *   --users        CSV „szo_email,sf_user_id” — uzupełnia OwnerId; bez niego właścicielem zostaje osoba wczytująca
 *   --sf-ids       etap 2: eksport z Salesforce (kolumny Id i SZO_Id__c) dla obiektu Account, Contact, Case,
 *                  Individual, ContentDocumentLink-rodzica itd.; pozwala uzupełnić pola polimorficzne
 *                  (Task.WhoId/WhatId, ContactPointTypeConsent.PartyId, ContentVersion.FirstPublishLocationId)
 *   --rt-person    RecordTypeId „Person Account”;  --rt-org  RecordTypeId konta organizacji
 *   --with-pesel   dołącz PESEL (domyślnie NIE — wymaga decyzji RODO i DPA)
 *   --all          także kontakty nieaktywne (crm_active=0) i techniczne
 *   --limit=N      tylko N pierwszych kontaktów (próbne wczytanie); reszta plików ograniczona do nich
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Tylko CLI.\n"); }

if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';

// ── Argumenty ────────────────────────────────────────────────────────────────
$opt = ['out' => '', 'users' => '', 'rt-person' => '', 'rt-org' => '', 'limit' => 0];
$sfIdFiles = [];
$withPesel = in_array('--with-pesel', $argv, true);
$all       = in_array('--all', $argv, true);
foreach (array_slice($argv, 1) as $a) {
    if (!preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) continue;
    if ($m[1] === 'sf-ids') { $sfIdFiles[] = $m[2]; continue; }
    if (array_key_exists($m[1], $opt)) $opt[$m[1]] = $m[2];
}
$limit = (int)$opt['limit'];
$out = $opt['out'] ?: dirname(__DIR__) . '/storage/sf_export/' . date('Ymd-His');
if (!is_dir($out) && !mkdir($out, 0700, true)) { fwrite(STDERR, "Nie mogę utworzyć {$out}\n"); exit(1); }

// ── Pomocnicze ───────────────────────────────────────────────────────────────
/** Zapytanie do bazy CRM, a gdy tabeli tam nie ma — do głównej. Brak tabeli w obu = pusta lista. */
function q(string $sql, array $p = []): array {
    foreach ([crm_db(), db()] as $pdo) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($p);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            return function_exists('fcAutoDecryptRow') ? array_map('fcAutoDecryptRow', $rows) : $rows;
        } catch (Throwable $e) {
            if (!preg_match('/no such (table|column)|doesn\'t exist|Unknown column/i', $e->getMessage())) throw $e;
        }
    }
    return [];
}
function txt(?string $s, int $max = 32000): string {
    $s = (string)$s;
    if (preg_match('/<(br|p|div|html|table)\b/i', $s)) {
        $s = preg_replace('/<(br|\/p|\/div|\/tr|\/li)[^>]*>/i', "\n", $s);
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $s = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $s)));
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}
/** Data/czas SZO (czas lokalny) → ISO 8601 UTC, jak chce Data Loader. */
function dt(?string $s): string {
    if (!$s) return '';
    try { return (new DateTime($s, new DateTimeZone('Europe/Warsaw')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'); }
    catch (Throwable) { return ''; }
}
function d(?string $s): string { return $s ? substr($s, 0, 10) : ''; }
function splitName(string $full): array {
    $parts = preg_split('/\s+/u', trim($full)) ?: [];
    if (count($parts) < 2) return ['', $parts[0] ?? '(bez nazwiska)'];
    $last = array_pop($parts);
    return [implode(' ', $parts), $last];
}
function street(array $c): string {
    $s = trim(($c['addr_street'] ?? '') . ' ' . ($c['addr_house'] ?? ''));
    if (!empty($c['addr_flat'])) $s .= '/' . $c['addr_flat'];
    return $s !== '' ? $s : txt($c['adres'] ?? '', 255);
}
$files = [];
function csvOut(string $name, array $header, array $rows): void {
    global $out, $files;
    $f = fopen("{$out}/{$name}", 'w');
    fwrite($f, "\xEF\xBB\xBF");               // BOM — Data Loader i Excel czytają wtedy UTF-8
    fputcsv($f, $header, ',', '"', '');
    foreach ($rows as $r) fputcsv($f, array_map(fn($h) => (string)($r[$h] ?? ''), $header), ',', '"', '');
    fclose($f);
    $files[$name] = count($rows);
}
/** Plik CSV → wiersze asocjacyjne, nagłówki bez wielkości liter (Data Loader eksportuje „ID”, „SZO_ID__C”). */
function csvIn(string $path): array {
    if (!is_readable($path)) { fwrite(STDERR, "Brak pliku {$path}\n"); exit(1); }
    $f = fopen($path, 'r');
    $h = array_map(fn($x) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $x))), fgetcsv($f, null, ',', '"', '') ?: []);
    $rows = [];
    while (($r = fgetcsv($f, null, ',', '"', '')) !== false) if (count($r) === count($h)) $rows[] = array_combine($h, $r);
    fclose($f);
    return $rows;
}

// Mapa użytkowników SZO → Salesforce
$userEmail = [];
foreach (q("SELECT id, email FROM users") as $u) $userEmail[(int)$u['id']] = strtolower((string)$u['email']);
$sfUser = [];
if ($opt['users']) foreach (csvIn($opt['users']) as $r) $sfUser[strtolower($r['szo_email'] ?? '')] = $r['sf_user_id'] ?? '';
$owner = fn($uid) => $sfUser[$userEmail[(int)$uid] ?? ''] ?? '';

// Mapa SZO_Id__c → Id z Salesforce (etap 2), per obiekt
$sfId = [];
foreach ($sfIdFiles as $spec) {
    [$obj, $path] = array_pad(explode(':', $spec, 2), 2, '');
    foreach (csvIn($path) as $r) if (($r['szo_id__c'] ?? '') !== '') $sfId[$obj][$r['szo_id__c']] = $r['id'] ?? '';
}
$haveIds = (bool)$sfId;
$warn = [];

// ── 1. Kontakty → Account (organizacje i Person Account) ────────────────────
$where = $all ? '1=1' : "crm_active=1 AND type <> 'kontakt_techniczny'";
$contacts = q("SELECT * FROM crm_contacts WHERE {$where} ORDER BY id" . ($limit > 0 ? " LIMIT {$limit}" : ''));
$isOrg = fn(array $c) => (bool)(CRM_CONTACT_TYPES[$c['type']]['org_like'] ?? false);
$cById = [];
foreach ($contacts as $c) $cById[(int)$c['id']] = $c;
$ids = array_keys($cById);
$in  = $ids ? implode(',', $ids) : '0';

$tags = $cats = $statusLabel = [];
foreach (q("SELECT contact_id, tag FROM crm_tags WHERE contact_id IN ({$in})") as $r) $tags[(int)$r['contact_id']][] = $r['tag'];
foreach (q("SELECT cc.contact_id, c.label FROM crm_contact_categories cc JOIN crm_categories c ON c.id = cc.category_id WHERE cc.contact_id IN ({$in})") as $r) $cats[(int)$r['contact_id']][] = $r['label'];
foreach (q("SELECT slug, label FROM crm_statuses") as $r) $statusLabel[$r['slug']] = $r['label'];
$services = [];
foreach (q("SELECT cs.contact_id, st.nazwa FROM crm_contact_services cs JOIN crm_service_types st ON st.id = cs.service_type_id WHERE cs.contact_id IN ({$in})") as $r) $services[(int)$r['contact_id']][] = $r['nazwa'];

// Pola własne: każde pole = kolumna SZO_P<id>__c (lista do utworzenia w 00_pola_wlasne.csv)
$fieldDefs = q("SELECT id, label, field_type, options, applies_to FROM crm_contact_field_defs WHERE is_active=1 ORDER BY sort_order, id");
$fieldVals = [];
foreach (q("SELECT contact_id, field_def_id, value FROM crm_contact_field_values WHERE contact_id IN ({$in})") as $r) $fieldVals[(int)$r['contact_id']]["SZO_P{$r['field_def_id']}__c"] = $r['value'];
$customCols = array_map(fn($f) => "SZO_P{$f['id']}__c", $fieldDefs);
csvOut('00_pola_wlasne.csv', ['ApiName', 'Etykieta', 'TypSZO', 'Opcje', 'DotyczySZO', 'Obiekt'], array_map(fn($f) => [
    'ApiName' => "SZO_P{$f['id']}__c", 'Etykieta' => $f['label'], 'TypSZO' => $f['field_type'],
    'Opcje' => str_replace(["\r\n", "\n"], ';', (string)$f['options']), 'DotyczySZO' => $f['applies_to'],
    'Obiekt' => $f['applies_to'] === 'osoba' ? 'Contact (na Person Account: __pc)' : 'Account',
], $fieldDefs));

$accOrg = $accPerson = [];
foreach ($contacts as $c) {
    $id = (int)$c['id'];
    $common = [
        'SZO_Id__c' => "c{$id}", 'OwnerId' => $owner($c['owner_id'] ?? $c['created_by']),
        'Description' => txt($c['notatka']),
        'SZO_Status__c' => $statusLabel[$c['status']] ?? $c['status'],
        'SZO_Kategorie__c' => implode(';', $cats[$id] ?? []),
        'SZO_Tagi__c' => txt(implode(';', $tags[$id] ?? []), 255),
        'SZO_Uslugi__c' => implode(';', $services[$id] ?? []),
        'SZO_Krytyczny__c' => !empty($c['is_critical']) ? 'true' : 'false',
        'SZO_Zrodlo__c' => $c['source'], 'CreatedDate' => dt($c['created_at']),
    ] + array_fill_keys($customCols, '') + ($fieldVals[$id] ?? []);
    if ($isOrg($c)) {
        $accOrg[] = $common + [
            'RecordTypeId' => $opt['rt-org'], 'Name' => txt($c['imie_nazwisko'], 255),
            'Phone' => txt($c['telefon'], 40), 'Website' => txt($c['strona_www'], 255), 'Industry' => $c['branza'] ?? '',
            'BillingStreet' => street($c), 'BillingPostalCode' => $c['addr_postal'] ?? '', 'BillingCity' => $c['addr_city'] ?? '',
            'BillingState' => $c['wojewodztwo'] ?? '', 'BillingCountry' => ($c['addr_country'] ?? '') ?: 'Polska',
            'SZO_Typ__c' => CRM_CONTACT_TYPES[$c['type']]['label'] ?? $c['type'],
            'SZO_NIP__c' => $c['nip'], 'SZO_KRS__c' => $c['krs'], 'SZO_REGON__c' => $c['regon'] ?? '', 'SZO_Forma_prawna__c' => $c['forma_prawna'] ?? '',
        ];
    } else {
        [$fn, $ln] = ($c['nazwisko'] ?? '') !== '' ? [(string)($c['imie'] ?? ''), (string)$c['nazwisko']] : splitName((string)$c['imie_nazwisko']);
        $accPerson[] = $common + [
            'RecordTypeId' => $opt['rt-person'], 'SZO_Id__pc' => "c{$id}",
            'FirstName' => $fn, 'LastName' => $ln, 'PersonEmail' => $c['email'], 'PersonMobilePhone' => txt($c['telefon'], 40),
            'PersonTitle' => $c['stanowisko'], 'PersonBirthdate' => d($c['data_urodzenia'] ?? ''),
            'PersonMailingStreet' => street($c), 'PersonMailingPostalCode' => $c['addr_postal'] ?? '', 'PersonMailingCity' => $c['addr_city'] ?? '',
            'PersonMailingState' => $c['wojewodztwo'] ?? '', 'PersonMailingCountry' => ($c['addr_country'] ?? '') ?: 'Polska',
            'PersonHasOptedOutOfEmail' => !empty($c['email_opt_out']) ? 'true' : 'false',
            'SZO_Organizacja_tekst__pc' => txt($c['organizacja'], 255),
            'SZO_PESEL__pc' => $withPesel ? (string)$c['pesel'] : '',
        ];
    }
}
$commonCols = ['SZO_Id__c', 'RecordTypeId', 'OwnerId', 'Description', 'SZO_Status__c', 'SZO_Kategorie__c', 'SZO_Tagi__c', 'SZO_Uslugi__c', 'SZO_Krytyczny__c', 'SZO_Zrodlo__c', 'CreatedDate'];
csvOut('01_konta_organizacje.csv', array_merge($commonCols, ['Name', 'Phone', 'Website', 'Industry', 'BillingStreet', 'BillingPostalCode', 'BillingCity', 'BillingState', 'BillingCountry', 'SZO_Typ__c', 'SZO_NIP__c', 'SZO_KRS__c', 'SZO_REGON__c', 'SZO_Forma_prawna__c'], $customCols), $accOrg);
$personCols = array_merge($commonCols, ['SZO_Id__pc', 'FirstName', 'LastName', 'PersonEmail', 'PersonMobilePhone', 'PersonTitle', 'PersonBirthdate', 'PersonMailingStreet', 'PersonMailingPostalCode', 'PersonMailingCity', 'PersonMailingState', 'PersonMailingCountry', 'PersonHasOptedOutOfEmail', 'SZO_Organizacja_tekst__pc'], $withPesel ? ['SZO_PESEL__pc'] : []);
csvOut('02_konta_osoby.csv', array_merge($personCols, $customCols), $accPerson);

// ── 3. Osoby kontaktowe organizacji → Contact pod kontem organizacji ─────────
//     (osoba podpięta do innej kartoteki osoby → AccountContactRelation, plik 04)
$orgContacts = $acr = [];
foreach (q("SELECT * FROM crm_contact_persons WHERE contact_id IN ({$in}) ORDER BY contact_id, sort_order, id") as $p) {
    $org = $cById[(int)$p['contact_id']] ?? null;
    if (!$org || !$isOrg($org)) continue;
    $linked = (int)($p['linked_contact_id'] ?? 0);
    if ($linked && isset($cById[$linked]) && !$isOrg($cById[$linked])) {
        $acr[] = ['SZO_Id__c' => "r{$p['id']}", 'Account:SZO_Id__c' => "c{$org['id']}", 'Contact:SZO_Id__c' => "c{$linked}",
                  'Roles' => '', 'SZO_Stanowisko__c' => txt($p['stanowisko'], 255), 'IsActive' => 'true',
                  'SZO_Glowna__c' => $p['is_primary'] ? 'true' : 'false', 'SZO_Adresat__c' => !empty($p['is_default_recipient']) ? 'true' : 'false'];
        continue;
    }
    [$fn, $ln] = splitName((string)$p['imie_nazwisko']);
    $orgContacts[] = ['SZO_Id__c' => "p{$p['id']}", 'Account:SZO_Id__c' => "c{$org['id']}", 'FirstName' => $fn, 'LastName' => $ln,
        'Title' => txt($p['stanowisko'], 128), 'Email' => $p['email'], 'Phone' => txt($p['telefon'], 40), 'Description' => txt($p['notatka']),
        'SZO_Glowna__c' => $p['is_primary'] ? 'true' : 'false', 'SZO_Adresat__c' => !empty($p['is_default_recipient']) ? 'true' : 'false',
        'OwnerId' => $owner($p['created_by']), 'CreatedDate' => dt($p['created_at'])];
}
csvOut('03_osoby_kontaktowe.csv', ['SZO_Id__c', 'Account:SZO_Id__c', 'FirstName', 'LastName', 'Title', 'Email', 'Phone', 'Description', 'SZO_Glowna__c', 'SZO_Adresat__c', 'OwnerId', 'CreatedDate'], $orgContacts);

// ── 4. Relacje: osoba↔organizacja (ACR), reszta do ręcznego przeglądu ───────
$relOther = [];
foreach (q("SELECT * FROM crm_relations WHERE contact_a_id IN ({$in}) AND contact_b_id IN ({$in})") as $r) {
    $a = $cById[(int)$r['contact_a_id']]; $b = $cById[(int)$r['contact_b_id']];
    if ($isOrg($a) !== $isOrg($b)) {
        [$org, $per] = $isOrg($a) ? [$a, $b] : [$b, $a];
        $acr[] = ['SZO_Id__c' => "rel{$r['id']}", 'Account:SZO_Id__c' => "c{$org['id']}", 'Contact:SZO_Id__c' => "c{$per['id']}",
                  'Roles' => '', 'SZO_Stanowisko__c' => txt($r['relation_type'], 255), 'IsActive' => 'true', 'SZO_Glowna__c' => 'false', 'SZO_Adresat__c' => 'false'];
    } else {
        $relOther[] = ['SZO_Id__c' => "rel{$r['id']}", 'Rodzaj' => $isOrg($a) ? 'organizacja-organizacja' : 'osoba-osoba',
                       'Od' => "c{$a['id']}", 'OdNazwa' => $a['imie_nazwisko'], 'Do' => "c{$b['id']}", 'DoNazwa' => $b['imie_nazwisko'],
                       'TypRelacji' => $r['relation_type'], 'Uwagi' => txt($r['notes'], 1000)];
    }
}
// AccountContactRelation jest unikalne dla pary konto–kontakt: łączymy duplikaty (osoba kontaktowa + relacja)
$acrByPair = [];
foreach ($acr as $r) {
    $k = $r['Account:SZO_Id__c'] . '|' . $r['Contact:SZO_Id__c'];
    if (!isset($acrByPair[$k])) { $acrByPair[$k] = $r; continue; }
    $x = &$acrByPair[$k];
    $x['SZO_Stanowisko__c'] = txt(implode(', ', array_unique(array_filter([$x['SZO_Stanowisko__c'], $r['SZO_Stanowisko__c']]))), 255);
    foreach (['SZO_Glowna__c', 'SZO_Adresat__c'] as $f) if ($r[$f] === 'true') $x[$f] = 'true';
    unset($x);
}
$acr = array_values($acrByPair);
csvOut('04_powiazania_osoba_organizacja.csv', ['SZO_Id__c', 'Account:SZO_Id__c', 'Contact:SZO_Id__c', 'Roles', 'SZO_Stanowisko__c', 'IsActive', 'SZO_Glowna__c', 'SZO_Adresat__c'], $acr);
csvOut('04b_relacje_do_przegladu.csv', ['SZO_Id__c', 'Rodzaj', 'Od', 'OdNazwa', 'Do', 'DoNazwa', 'TypRelacji', 'Uwagi'], $relOther);

// ── 5. Kampanie i grupy → Campaign, odbiorcy i członkowie → CampaignMember ──
$camps = $members = [];
foreach (q("SELECT * FROM crm_campaigns ORDER BY id") as $k) {
    $camps[] = ['SZO_Id__c' => "k{$k['id']}", 'Name' => txt($k['name'], 80), 'Type' => 'Email',
        'Status' => match ($k['status']) { 'sent', 'done', 'finished' => 'Completed', 'draft' => 'Planned', default => 'In Progress' },
        'IsActive' => 'false', 'StartDate' => d($k['sent_at'] ?: $k['scheduled_at'] ?: $k['created_at']),
        'Description' => txt("Temat: {$k['subject']}\nWysłano: {$k['sent_count']}, otwarcia: {$k['opened_count']}, kliknięcia: {$k['clicked_count']}, wypisania: {$k['unsubscribed_count']}"),
        'OwnerId' => $owner($k['created_by'])];
}
foreach (q("SELECT * FROM crm_campaign_recipients WHERE contact_id IN ({$in})") as $r) {
    $c = $cById[(int)$r['contact_id']];
    if ($isOrg($c)) continue;   // CampaignMember wymaga osoby; organizacje policzone w raporcie
    $members[] = ['SZO_Id__c' => "kr{$r['id']}", 'Campaign:SZO_Id__c' => "k{$r['campaign_id']}", 'Contact:SZO_Id__c' => "c{$r['contact_id']}",
        'Status' => ($r['opened_at'] || $r['first_clicked_at']) ? 'Responded' : 'Sent'];
}
foreach (q("SELECT * FROM crm_groups ORDER BY id") as $g) {
    $camps[] = ['SZO_Id__c' => "g{$g['id']}", 'Name' => txt('Grupa: ' . $g['name'], 80), 'Type' => 'Other', 'Status' => 'In Progress',
        'IsActive' => 'true', 'StartDate' => d($g['created_at']), 'Description' => txt($g['description']), 'OwnerId' => $owner($g['created_by'])];
}
foreach (q("SELECT * FROM crm_group_members WHERE contact_id IN ({$in})") as $m) {
    if ($isOrg($cById[(int)$m['contact_id']])) continue;
    $members[] = ['SZO_Id__c' => "gm{$m['id']}", 'Campaign:SZO_Id__c' => "g{$m['group_id']}", 'Contact:SZO_Id__c' => "c{$m['contact_id']}", 'Status' => 'Sent'];
}
csvOut('05_kampanie.csv', ['SZO_Id__c', 'Name', 'Type', 'Status', 'IsActive', 'StartDate', 'Description', 'OwnerId'], $camps);
csvOut('06_czlonkowie_kampanii.csv', ['SZO_Id__c', 'Campaign:SZO_Id__c', 'Contact:SZO_Id__c', 'Status'], $members);

// ── 7. Sprawy → Case, notatki do spraw → CaseComment ────────────────────────
$cases = $caseComments = [];
$caseStatus = ['open' => 'New', 'in_progress' => 'Working', 'closed' => 'Closed', 'cancelled' => 'Closed'];
$caseIds = [];
foreach (q("SELECT * FROM crm_cases WHERE contact_id IN ({$in}) ORDER BY id") as $s) {
    $c = $cById[(int)$s['contact_id']];
    $caseIds[] = (int)$s['id'];
    $cases[] = ['SZO_Id__c' => "s{$s['id']}", 'Subject' => txt($s['title'], 255), 'Description' => txt($s['description']),
        'Status' => $caseStatus[$s['status']] ?? 'Working', 'SZO_Status__c' => crm_case_status_label($s['status']),
        'Priority' => ['low' => 'Low', 'high' => 'High'][$s['priority']] ?? 'Medium', 'Origin' => 'SZO',
        'Account:SZO_Id__c' => "c{$c['id']}", 'Contact:SZO_Id__c' => $isOrg($c) ? '' : "c{$c['id']}",
        'OwnerId' => $owner($s['created_by']), 'CreatedDate' => dt($s['created_at']), 'ClosedDate' => dt($s['closed_at'])];
}
$caseIn = $caseIds ? implode(',', $caseIds) : '0';
foreach (q("SELECT * FROM crm_case_notes WHERE case_id IN ({$caseIn}) ORDER BY id") as $n) {
    $caseComments[] = ['Parent:SZO_Id__c' => "s{$n['case_id']}", 'CommentBody' => txt($n['body'], 4000), 'IsPublished' => 'false', 'CreatedDate' => dt($n['created_at'])];
}
csvOut('07_sprawy.csv', ['SZO_Id__c', 'Subject', 'Description', 'Status', 'SZO_Status__c', 'Priority', 'Origin', 'Account:SZO_Id__c', 'Contact:SZO_Id__c', 'OwnerId', 'CreatedDate', 'ClosedDate'], $cases);
csvOut('08_komentarze_spraw.csv', ['Parent:SZO_Id__c', 'CommentBody', 'IsPublished', 'CreatedDate'], $caseComments);

// ── 9. Działania, zadania, notatki, komunikacja → Task ──────────────────────
// WhoId/WhatId są polimorficzne: Data Loader nie dopasuje ich po SZO_Id__c, dlatego
// uzupełniamy je dopiero w etapie 2 (--sf-ids=Contact:… --sf-ids=Account:… --sf-ids=Case:…).
$who  = fn(int $cid) => $isOrg($cById[$cid]) ? '' : ($sfId['Contact']["c{$cid}"] ?? '');
$what = fn(int $cid, ?int $case = null) => $case ? ($sfId['Case']["s{$case}"] ?? '') : ($isOrg($cById[$cid]) ? ($sfId['Account']["c{$cid}"] ?? '') : '');
$tasks = [];
$addTask = function (string $key, int $cid, ?int $caseId, array $t) use (&$tasks, $who, $what) {
    $tasks[] = $t + ['SZO_Id__c' => $key, 'SZO_Kontakt__c' => "c{$cid}", 'SZO_Sprawa__c' => $caseId ? "s{$caseId}" : '',
                     'WhoId' => $who($cid), 'WhatId' => $what($cid, $caseId)];
};
foreach (q("SELECT * FROM crm_activities WHERE contact_id IN ({$in})") as $a) {
    $done = in_array($a['status'], ['done', 'completed'], true);
    $addTask("a{$a['id']}", (int)$a['contact_id'], null, ['Subject' => txt($a['title'], 255),
        'Description' => txt(trim($a['description'] . ($a['outcome'] ? "\n\nWynik: {$a['outcome']}" : ''))),
        'ActivityDate' => d($a['scheduled_at']), 'Status' => $done ? 'Completed' : 'Not Started', 'Priority' => 'Normal',
        'Type' => ['call' => 'Call', 'meeting' => 'Meeting', 'email' => 'Email'][$a['type']] ?? 'Other',
        'OwnerId' => $owner($a['assigned_to'] ?: $a['created_by']), 'CreatedDate' => dt($a['created_at'])]);
}
foreach (q("SELECT * FROM crm_tasks WHERE contact_id IN ({$in}) OR case_id IN ({$caseIn})") as $t) {
    $cid = (int)$t['contact_id'];
    if (!$cid || !isset($cById[$cid])) continue;
    $addTask("t{$t['id']}", $cid, $t['case_id'] ? (int)$t['case_id'] : null, ['Subject' => txt($t['title'], 255), 'Description' => txt($t['description']),
        'ActivityDate' => d($t['due_date']), 'Status' => $t['status'] === 'done' ? 'Completed' : 'Not Started',
        'Priority' => ['low' => 'Low', 'high' => 'High'][$t['priority']] ?? 'Normal', 'Type' => 'Other',
        'OwnerId' => $owner($t['owner_id'] ?: $t['created_by']), 'CreatedDate' => dt($t['created_at'])]);
}
foreach (q("SELECT * FROM crm_notes WHERE contact_id IN ({$in})") as $n) {
    $addTask("n{$n['id']}", (int)$n['contact_id'], null, ['Subject' => txt('Notatka: ' . strtok(txt($n['body'], 200), "\n"), 255),
        'Description' => txt($n['body']), 'ActivityDate' => d($n['created_at']), 'Status' => 'Completed', 'Priority' => 'Normal', 'Type' => 'Other',
        'OwnerId' => $owner($n['created_by']), 'CreatedDate' => dt($n['created_at'])]);
}
foreach (q("SELECT * FROM crm_communications WHERE contact_id IN ({$in})") as $m) {
    $dir = $m['direction'] === 'in' ? 'Przychodząca' : 'Wychodząca';
    $addTask("m{$m['id']}", (int)$m['contact_id'], null, ['Subject' => txt(($m['channel'] === 'email' ? 'E-mail: ' : strtoupper($m['channel']) . ': ') . ($m['subject'] ?: '(bez tematu)'), 255),
        'Description' => txt("{$dir} · {$m['channel']} · {$m['status']}\n\n" . $m['body']), 'ActivityDate' => d($m['sent_at']),
        'Status' => 'Completed', 'Priority' => 'Normal', 'Type' => $m['channel'] === 'email' ? 'Email' : 'Other',
        'TaskSubtype' => $m['channel'] === 'email' ? 'Email' : 'Task', 'OwnerId' => $owner($m['sent_by']), 'CreatedDate' => dt($m['sent_at'])]);
}
if (!$haveIds && $tasks) $warn[] = 'Zadania (09) nie mają WhoId/WhatId — po wczytaniu kont i spraw uruchom ponownie z --sf-ids (etap 2).';
csvOut('09_zadania.csv', ['SZO_Id__c', 'Subject', 'Description', 'ActivityDate', 'Status', 'Priority', 'Type', 'TaskSubtype', 'WhoId', 'WhatId', 'SZO_Kontakt__c', 'SZO_Sprawa__c', 'OwnerId', 'CreatedDate'], $tasks);

// ── 10. Darowizny → GiftTransaction ─────────────────────────────────────────
$gifts = []; $giftsNoDonor = 0;
$payMethod = ['przelew' => 'ACH', 'gotowka' => 'Cash', 'gotówka' => 'Cash', 'karta' => 'Credit Card', 'online' => 'Credit Card', 'payu' => 'Credit Card', 'stripe' => 'Credit Card'];
foreach (q("SELECT * FROM donations WHERE deleted_at IS NULL ORDER BY id") as $g) {
    $cid = (int)$g['contact_id'];
    if (!$cid || !isset($cById[$cid])) { $giftsNoDonor++; continue; }
    $gifts[] = ['SZO_Id__c' => "d{$g['id']}", 'Name' => txt("Darowizna {$g['donor_name']} {$g['donation_date']}", 80),
        'Donor:SZO_Id__c' => "c{$cid}", 'OriginalAmount' => number_format((float)$g['amount'], 2, '.', ''), 'CurrencyIsoCode' => $g['currency'],
        'TransactionDate' => d($g['donation_date']), 'Status' => 'Paid', 'GiftType' => $isOrg($cById[$cid]) ? 'Organizational' : 'Individual',
        'PaymentMethod' => $payMethod[mb_strtolower((string)$g['channel'])] ?? 'Other',
        'SZO_Rodzaj__c' => $g['kind'], 'SZO_Cel__c' => txt($g['purpose'], 255), 'SZO_Anonimowa__c' => $g['is_anonymous'] ? 'true' : 'false',
        'SZO_Ref_bankowa__c' => txt($g['bank_ref'], 255), 'SZO_Opis__c' => txt(trim($g['description'] . "\n" . $g['note'])),
        'OwnerId' => $owner($g['created_by']), 'CreatedDate' => dt($g['created_at'])];
}
if ($giftsNoDonor) $warn[] = "Darowizny bez kartoteki CRM pominięte: {$giftsNoDonor} (przypnij darczyńcę w /crm/donations i wyeksportuj ponownie).";
csvOut('10_darowizny.csv', ['SZO_Id__c', 'Name', 'Donor:SZO_Id__c', 'OriginalAmount', 'CurrencyIsoCode', 'TransactionDate', 'Status', 'GiftType', 'PaymentMethod', 'SZO_Rodzaj__c', 'SZO_Cel__c', 'SZO_Anonimowa__c', 'SZO_Ref_bankowa__c', 'SZO_Opis__c', 'OwnerId', 'CreatedDate'], $gifts);

// ── 11–13. Zgody: cele → DataUsePurpose, osoby → Individual, stan → ContactPointTypeConsent ──
$purposes = q("SELECT * FROM crm_consent_purposes ORDER BY id");
csvOut('11_cele_przetwarzania.csv', ['SZO_Id__c', 'Name', 'Description', 'CanDataSubjectOptOut'], array_map(fn($p) => [
    'SZO_Id__c' => "cp{$p['id']}", 'Name' => txt($p['nazwa'], 255), 'Description' => txt(trim($p['opis'] . "\n\n" . $p['klauzula'])), 'CanDataSubjectOptOut' => 'true',
], $purposes));
$individuals = $consentState = $consentLog = [];
$latest = [];
foreach (q("SELECT * FROM crm_consents WHERE contact_id IN ({$in}) ORDER BY id") as $z) {
    $latest[$z['contact_id'] . '|' . $z['purpose_id']] = $z;   // stan = najnowszy wiersz (rejestr bez UPDATE)
    $consentLog[] = ['Kontakt' => "c{$z['contact_id']}", 'Cel' => "cp{$z['purpose_id']}", 'Zgoda' => $z['granted'] ? 'udzielona' : 'wycofana',
        'Kiedy' => dt($z['event_at']), 'Zrodlo' => $z['source'], 'Szczegoly' => $z['source_detail'], 'IP' => $z['ip'], 'Notatka' => $z['note'], 'Klauzula' => txt($z['klauzula_snapshot'])];
}
$chan = [];
foreach ($purposes as $p) $chan[(int)$p['id']] = ['sms' => 'Phone', 'telefon' => 'Phone', 'post' => 'MailingAddress', 'poczta' => 'MailingAddress'][$p['channel']] ?? 'Email';
foreach ($latest as $z) {
    $c = $cById[(int)$z['contact_id']];
    if ($isOrg($c)) continue;
    $individuals["c{$c['id']}"] = ['SZO_Id__c' => "c{$c['id']}", 'FirstName' => '', 'LastName' => splitName($c['imie_nazwisko'])[1]];
    $consentState[] = ['SZO_Id__c' => "z{$z['contact_id']}_{$z['purpose_id']}", 'Name' => txt(($c['imie_nazwisko'] ?? '') . ' / cel ' . $z['purpose_id'], 80),
        'PartyId' => $sfId['Individual']["c{$c['id']}"] ?? '', 'DataUsePurpose:SZO_Id__c' => "cp{$z['purpose_id']}",
        'ContactPointType' => $chan[(int)$z['purpose_id']] ?? 'Email', 'PrivacyConsentStatus' => $z['granted'] ? 'OptIn' : 'OptOut',
        'EffectiveFrom' => dt($z['event_at']), 'CaptureDate' => dt($z['event_at']), 'CaptureSource' => txt($z['source'] . ($z['source_detail'] ? ": {$z['source_detail']}" : ''), 255),
        'CaptureContactPointType' => 'Email'];
}
foreach ($individuals as $k => &$i) { [$i['FirstName'], $i['LastName']] = (($c = $cById[(int)substr($k, 1)]) && ($c['nazwisko'] ?? '') !== '') ? [$c['imie'], $c['nazwisko']] : splitName($c['imie_nazwisko']); }
unset($i);
csvOut('12_individual.csv', ['SZO_Id__c', 'FirstName', 'LastName'], array_values($individuals));
// Person Account: Individual podpinamy na koncie (PersonIndividualId), bo kontaktu osoby nie da się aktualizować bezpośrednio
csvOut('12b_podpiecie_individual.csv', ['SZO_Id__c', 'PersonIndividual:SZO_Id__c'], array_map(fn($i) => ['SZO_Id__c' => $i['SZO_Id__c'], 'PersonIndividual:SZO_Id__c' => $i['SZO_Id__c']], array_values($individuals)));
csvOut('13_zgody_stan.csv', ['SZO_Id__c', 'Name', 'PartyId', 'DataUsePurpose:SZO_Id__c', 'ContactPointType', 'PrivacyConsentStatus', 'EffectiveFrom', 'CaptureDate', 'CaptureSource', 'CaptureContactPointType'], $consentState);
csvOut('13b_zgody_historia_archiwum.csv', ['Kontakt', 'Cel', 'Zgoda', 'Kiedy', 'Zrodlo', 'Szczegoly', 'IP', 'Notatka', 'Klauzula'], $consentLog);
if ($consentState && empty($sfId['Individual'])) $warn[] = 'Zgody (13) nie mają PartyId — wczytaj 12 i 12b, wyeksportuj Individual (Id, SZO_Id__c) i uruchom z --sf-ids=Individual:plik.csv.';

// ── 14. Pliki spraw → ContentVersion (VersionData = ścieżka do pliku) ───────
$filesOut = []; $missing = 0;
foreach (q("SELECT * FROM crm_case_files WHERE case_id IN ({$caseIn}) ORDER BY id") as $f) {
    $path = dirname(__DIR__) . '/uploads/' . $f['stored_path'];
    if (!is_file($path)) { $missing++; continue; }
    $filesOut[] = ['Title' => txt($f['display_name'] ?: $f['original_name'], 255), 'PathOnClient' => $f['original_name'], 'VersionData' => $path,
        'Description' => txt($f['description'], 1000), 'FirstPublishLocationId' => $sfId['Case']["s{$f['case_id']}"] ?? '', 'SZO_Sprawa' => "s{$f['case_id']}"];
}
if ($missing) $warn[] = "Pliki spraw bez pliku na dysku: {$missing}.";
if ($filesOut && empty($sfId['Case'])) $warn[] = 'Pliki (14) nie mają FirstPublishLocationId — uruchom z --sf-ids=Case:plik.csv po wczytaniu spraw.';
csvOut('14_pliki_spraw.csv', ['Title', 'PathOnClient', 'VersionData', 'Description', 'FirstPublishLocationId', 'SZO_Sprawa'], $filesOut);

// ── Raport ───────────────────────────────────────────────────────────────────
$orgInCampaigns = count(q("SELECT 1 FROM crm_campaign_recipients r JOIN crm_contacts c ON c.id = r.contact_id WHERE r.contact_id IN ({$in}) AND c.type IN ('organizacja','kontrahent','partner')"));
if ($orgInCampaigns) $warn[] = "Organizacje wśród odbiorców kampanii (CampaignMember wymaga osoby): {$orgInCampaigns}, pominięte.";
if (!$opt['users']) $warn[] = 'Bez --users: OwnerId puste, właścicielem rekordów zostanie osoba wczytująca.';
if (!$withPesel) $warn[] = 'PESEL pominięty (domyślnie). Beneficjenci i dane wrażliwe zostają w SZO do decyzji RODO.';

$report = "Eksport CRM SZO → Salesforce Nonprofit Cloud\n" . date('Y-m-d H:i') . "\nKatalog: {$out}\n\n";
foreach ($files as $n => $cnt) $report .= sprintf("  %-40s %6d\n", $n, $cnt);
$report .= $warn ? "\nUwagi:\n  - " . implode("\n  - ", $warn) . "\n" : '';
file_put_contents("{$out}/RAPORT.txt", $report);
echo $report;
