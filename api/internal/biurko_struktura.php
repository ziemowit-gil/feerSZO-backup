<?php
/**
 * api/internal/biurko_struktura.php — struktura organizacyjna dla biurko.feer.org.pl (tylko odczyt).
 * Biurko pokazuje ją jako aplikację towarzyszącą „Struktura organizacyjna” (docker/biurko/struktura.php).
 *
 * GET ?email=<e-mail osoby zalogowanej w biurku>
 * → {"units":[{id,parent_id,code,name,short_name,description,email,phone,location,
 *              members:[{id,name,position,head,status}], teams:[{id,name,code,type,goal,members:[{id,name,role}]}]}],
 *    "teams_free":[…zespoły bez jednostki…], "szo_url":"…",
 *    "external":[{id,code,name,description,type,status,legal_form,www,email,phone,location,contact_person,contact_role,
 *                 contact_email,contact_phone,from,to,members:[…],teams:[…]}],  ← podmioty zewnętrzne (partnerzy), aktywne i zawieszone
 *    "people":{"<id>":{name,first_name,last_name,position,unit,group,email,phone,bio,skills:[],avatar:bool,profile_url}}}
 * group = rodzaje obowiązujących umów osoby (jak „Grupa” w SkOs AGH), np. „Wolontariusz, Zleceniobiorca”.
 * Wizytówka jak w katalogu SZO (directory/profile.php): telefon tylko przy zgodzie osoby (user_profiles.phone_public),
 * zdjęcie tylko zatwierdzone.
 * GET ?email=…&avatar=<id> → zatwierdzone zdjęcie profilowe osoby (obraz), 404 gdy brak.
 *
 * Tylko aktywne jednostki wewnętrzne, aktualni członkowie (valid_to puste albo w przyszłości),
 * aktywne zespoły (is_active=1, status 'active'). Bez danych prywatnych: bez telefonów i adresów osób.
 * Zwraca dane wyłącznie, gdy e-mail należy do aktywnego konta SZO, a moduł struktury jest włączony.
 * Niczego nie zapisuje.
 *
 * Zabezpieczenie: nagłówek X-Internal-Key = ustawienie roundcube_signature_key (jak nc_pulpit.php).
 */

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'method']);
    exit;
}

$key      = org_setting('roundcube_signature_key');
$incoming = (string)($_SERVER['HTTP_X_INTERNAL_KEY'] ?? '');
if (strlen($key) < 32 || $incoming === '' || !hash_equals($key, $incoming)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$email = strtolower(trim((string)($_GET['email'] ?? '')));
$user = null;
if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
    try {
        $user = db_one("SELECT id FROM users WHERE LOWER(email) = ? AND is_active = 1 LIMIT 1", [$email]) ?: null;
    } catch (\Throwable $e) {}
}
if (!$user) {
    http_response_code(404);
    echo json_encode(['error' => 'unknown_user']);
    exit;
}
if (!module_enabled('org_enabled')) {
    http_response_code(409);
    echo json_encode(['error' => 'module_disabled']);
    exit;
}

// Zdjęcie profilowe (tylko zatwierdzone, jak directory/avatar_thumb.php).
if (isset($_GET['avatar'])) {
    $row = null;
    try {
        $row = db_one("SELECT up.avatar_file FROM user_profiles up JOIN users u ON u.id = up.user_id AND u.is_active = 1
                       WHERE up.user_id = ?", [(int)$_GET['avatar']]);
    } catch (\Throwable $e) {}
    $file = basename((string)($row['avatar_file'] ?? ''));
    $path = dirname(__DIR__, 2) . '/uploads/avatars/' . $file;
    $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($file === '' || !isset($mime[$ext]) || !is_file($path)) {
        http_response_code(404);
        echo json_encode(['error' => 'no_avatar']);
        exit;
    }
    header('Content-Type: ' . $mime[$ext]);
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$base = rtrim(APP_URL, '/');
$out = ['units' => [], 'teams_free' => [], 'szo_url' => $base . '/', 'people' => []];
$uids = [];

$cur = "(m.valid_to IS NULL OR m.valid_to >= date('now'))";
try {
    $units = db_all(
        "SELECT id, parent_id, code, name, short_name, description, email, phone, location
         FROM org_units
         WHERE status = 'active' AND COALESCE(kind, 'internal') = 'internal'
         ORDER BY sort_order, code");
} catch (\Throwable $e) {
    $units = [];
}
$byId = [];
foreach ($units as $u) {
    $byId[(int)$u['id']] = [
        'id'          => (int)$u['id'],
        'parent_id'   => $u['parent_id'] === null ? null : (int)$u['parent_id'],
        'code'        => (string)$u['code'],
        'name'        => (string)$u['name'],
        'short_name'  => (string)$u['short_name'],
        'description' => (string)$u['description'],
        'email'       => (string)$u['email'],
        'phone'       => (string)$u['phone'],
        'location'    => (string)$u['location'],
        'members'     => [],
        'teams'       => [],
    ];
}
// Podmioty zewnętrzne (partnerzy): aktywne i zawieszone, poza drzewem jednostek.
$extTypes = ['partner' => 'Organizacja partnerska', 'instytucja' => 'Instytucja publiczna', 'sponsor' => 'Sponsor / darczyńca',
             'podwykonawca' => 'Podwykonawca', 'oswiata' => 'Placówka oświatowa', 'nadzor' => 'Organ nadzorczy', 'inna' => 'Inna'];
$extById = [];
try {
    foreach (db_all(
        "SELECT id, code, name, description, status, email, phone, location, legal_form, www, cooperation_type,
                contact_person, contact_role, contact_email, contact_phone, cooperation_from, cooperation_to
         FROM org_units WHERE kind = 'external' AND status IN ('active', 'suspended') ORDER BY name") as $u) {
        $ct = (string)$u['cooperation_type'];
        $extById[(int)$u['id']] = [
            'id' => (int)$u['id'], 'code' => (string)$u['code'], 'name' => (string)$u['name'],
            'description' => (string)$u['description'], 'type' => $extTypes[$ct] ?? $ct,
            'status' => $u['status'] === 'suspended' ? 'współpraca zawieszona' : '',
            'legal_form' => (string)$u['legal_form'], 'www' => (string)$u['www'],
            'email' => (string)$u['email'], 'phone' => (string)$u['phone'], 'location' => (string)$u['location'],
            'contact_person' => (string)$u['contact_person'], 'contact_role' => (string)$u['contact_role'],
            'contact_email' => (string)$u['contact_email'], 'contact_phone' => (string)$u['contact_phone'],
            'from' => (string)($u['cooperation_from'] ?? ''), 'to' => (string)($u['cooperation_to'] ?? ''),
            'members' => [], 'teams' => [],
        ];
    }
} catch (\Throwable $e) {}

// Rodzic spoza listy (np. nieaktywny) → jednostka ląduje na najwyższym poziomie.
foreach ($byId as $id => $u) {
    if ($u['parent_id'] !== null && !isset($byId[$u['parent_id']])) $byId[$id]['parent_id'] = null;
}

try {
    $rows = db_all(
        "SELECT m.unit_id, m.user_id, m.is_head, m.status, COALESCE(NULLIF(m.position_name, ''), p.name, '') AS position,
                COALESCE(NULLIF(TRIM(u.name), ''), TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))) AS name
         FROM org_members m
         JOIN users u ON u.id = m.user_id AND u.is_active = 1
         LEFT JOIN org_positions p ON p.id = m.position_id
         WHERE $cur
         ORDER BY m.is_head DESC, m.sort_order ASC, u.name");
    foreach ($rows as $r) {
        $uid = (int)$r['unit_id'];
        if (isset($byId[$uid])) $ref = &$byId[$uid];
        elseif (isset($extById[$uid])) $ref = &$extById[$uid];
        else continue;
        $uids[(int)$r['user_id']] = true;
        $ref['members'][] = [
            'id'       => (int)$r['user_id'],
            'name'     => (string)$r['name'],
            'position' => (string)$r['position'],
            'head'     => (bool)(int)$r['is_head'],
            'status'   => (string)$r['status'],
        ];
        unset($ref);
    }
} catch (\Throwable $e) {}

$roleLabels = ['leader' => 'Lider', 'member' => 'Członek', 'observer' => 'Obserwator'];
try {
    $teams = db_all(
        "SELECT id, name, code, type, goal, unit_id FROM task_teams
         WHERE is_active = 1 AND COALESCE(status, 'active') = 'active' ORDER BY name");
    $tm = db_all(
        "SELECT m.team_id, m.user_id, COALESCE(m.role, 'member') AS role,
                COALESCE(NULLIF(TRIM(u.name), ''), TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))) AS name
         FROM task_team_members m JOIN users u ON u.id = m.user_id AND u.is_active = 1
         ORDER BY CASE COALESCE(m.role, 'member') WHEN 'leader' THEN 0 WHEN 'member' THEN 1 ELSE 2 END, u.name");
    $members = [];
    foreach ($tm as $r) {
        $uids[(int)$r['user_id']] = true;
        $members[(int)$r['team_id']][] = ['id' => (int)$r['user_id'], 'name' => (string)$r['name'], 'role' => $roleLabels[$r['role']] ?? 'Członek'];
    }
    foreach ($teams as $t) {
        $item = [
            'id'      => (int)$t['id'],
            'name'    => (string)$t['name'],
            'code'    => (string)($t['code'] ?? ''),
            'type'    => ($t['type'] ?? '') === 'project' ? 'Projektowy' : 'Stały',
            'goal'    => (string)($t['goal'] ?? ''),
            'members' => $members[(int)$t['id']] ?? [],
        ];
        $uid = (int)($t['unit_id'] ?? 0);
        if ($uid && isset($byId[$uid])) $byId[$uid]['teams'][] = $item;
        elseif ($uid && isset($extById[$uid])) $extById[$uid]['teams'][] = $item;
        else $out['teams_free'][] = $item;
    }
} catch (\Throwable $e) {}

// Wizytówki osób ze struktury i zespołów (jak directory_get_profile, jednym zapytaniem).
if ($uids) {
    $ids = implode(',', array_map('intval', array_keys($uids)));
    try {
        $hasProfiles = true;
        try { db_one("SELECT 1 FROM user_profiles LIMIT 1"); } catch (\Throwable $e) { $hasProfiles = false; }
        $prof = $hasProfiles
            ? "COALESCE(up.bio, '') AS bio, COALESCE(up.phone_public, 0) AS phone_public, COALESCE(up.skills, '') AS skills, COALESCE(up.avatar_file, '') AS avatar_file"
            : "'' AS bio, 0 AS phone_public, '' AS skills, '' AS avatar_file";
        $join = $hasProfiles ? "LEFT JOIN user_profiles up ON up.user_id = u.id" : "";
        $rows = db_all(
            "SELECT u.id, u.email, u.phone_number, COALESCE(u.first_name, '') AS first_name, COALESCE(u.last_name, '') AS last_name,
                    COALESCE(NULLIF(TRIM(u.name), ''), TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))) AS name,
                    $prof
             FROM users u $join WHERE u.id IN ($ids) AND u.is_active = 1");
        // Główne przypisanie: is_primary najpierw, potem najnowsze.
        $mem = [];
        foreach (db_all(
            "SELECT m.user_id, m.phone_direct, m.phone_mobile, ou.name AS unit_name,
                    COALESCE(NULLIF(m.position_name, ''), p.name, '') AS position
             FROM org_members m LEFT JOIN org_units ou ON ou.id = m.unit_id LEFT JOIN org_positions p ON p.id = m.position_id
             WHERE m.user_id IN ($ids) AND m.status = 'active' AND $cur
             ORDER BY m.is_primary DESC, m.id DESC") as $m) {
            $mem[(int)$m['user_id']] ??= $m;
        }
        // Grupa: rodzaje obowiązujących umów (po e-mailu), bez projektów i umów zakończonych.
        $groups = [];
        $emails = array_filter(array_map(fn($u) => strtolower((string)$u['email']), $rows));
        if ($emails) {
            $in = implode(',', array_fill(0, count($emails), '?'));
            foreach (['umowy_praca' => 'Pracownik', 'umowy_zlecenie' => 'Zleceniobiorca', 'umowy_uslugi' => 'Usługodawca',
                      'umowy_dzielo' => 'Wykonawca dzieła', 'umowy_wolontariat' => 'Wolontariusz', 'umowy_inne' => 'Inna umowa'] as $t => $label) {
                try {
                    foreach (db_all("SELECT DISTINCT LOWER(email) AS e FROM $t WHERE LOWER(email) IN ($in)
                                     AND COALESCE(status, '') NOT IN ('projekt', 'anulowana', 'rozwiązana', 'zakończona')", array_values($emails)) as $c) {
                        $groups[$c['e']][$label] = true;
                    }
                } catch (\Throwable $e) {}
            }
        }
        foreach ($rows as $u) {
            $id = (int)$u['id'];
            $m = $mem[$id] ?? [];
            $skills = json_decode((string)$u['skills'], true);
            $out['people'][(string)$id] = [
                'name'        => (string)$u['name'],
                'first_name'  => (string)$u['first_name'],
                'last_name'   => (string)$u['last_name'],
                'position'    => (string)($m['position'] ?? ''),
                'unit'        => (string)($m['unit_name'] ?? ''),
                'group'       => implode(', ', array_keys($groups[strtolower((string)$u['email'])] ?? [])),
                'email'       => (string)$u['email'],
                'phone'       => (int)$u['phone_public'] ? (string)(($m['phone_direct'] ?? '') ?: (($m['phone_mobile'] ?? '') ?: ($u['phone_number'] ?? ''))) : '',
                'bio'         => (string)$u['bio'],
                'skills'      => is_array($skills) ? array_values(array_filter(array_map('strval', $skills), 'strlen')) : [],
                'avatar'      => $u['avatar_file'] !== '',
                'profile_url' => $base . '/directory/profile.php?id=' . $id,
            ];
        }
    } catch (\Throwable $e) {}
}

$out['units'] = array_values($byId);
$out['external'] = array_values($extById);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
