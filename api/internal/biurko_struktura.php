<?php
/**
 * api/internal/biurko_struktura.php — struktura organizacyjna dla biurko.feer.org.pl (tylko odczyt).
 * Biurko pokazuje ją jako aplikację towarzyszącą „Struktura organizacyjna” (docker/biurko/struktura.php).
 *
 * GET ?email=<e-mail osoby zalogowanej w biurku>
 * → {"units":[{id,parent_id,code,name,short_name,description,email,phone,location,
 *              members:[{name,position,head,status}], teams:[{id,name,code,type,goal,members:[{name,role}]}]}],
 *    "teams_free":[…zespoły bez jednostki…], "szo_url":"…"}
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

$out = ['units' => [], 'teams_free' => [], 'szo_url' => rtrim(APP_URL, '/') . '/'];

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
// Rodzic spoza listy (np. nieaktywny) → jednostka ląduje na najwyższym poziomie.
foreach ($byId as $id => $u) {
    if ($u['parent_id'] !== null && !isset($byId[$u['parent_id']])) $byId[$id]['parent_id'] = null;
}

try {
    $rows = db_all(
        "SELECT m.unit_id, m.is_head, m.status, COALESCE(NULLIF(m.position_name, ''), p.name, '') AS position,
                COALESCE(NULLIF(TRIM(u.name), ''), TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))) AS name
         FROM org_members m
         JOIN users u ON u.id = m.user_id AND u.is_active = 1
         LEFT JOIN org_positions p ON p.id = m.position_id
         WHERE $cur
         ORDER BY m.is_head DESC, m.sort_order ASC, u.name");
    foreach ($rows as $r) {
        $uid = (int)$r['unit_id'];
        if (!isset($byId[$uid])) continue;
        $byId[$uid]['members'][] = [
            'name'     => (string)$r['name'],
            'position' => (string)$r['position'],
            'head'     => (bool)(int)$r['is_head'],
            'status'   => (string)$r['status'],
        ];
    }
} catch (\Throwable $e) {}

$roleLabels = ['leader' => 'Lider', 'member' => 'Członek', 'observer' => 'Obserwator'];
try {
    $teams = db_all(
        "SELECT id, name, code, type, goal, unit_id FROM task_teams
         WHERE is_active = 1 AND COALESCE(status, 'active') = 'active' ORDER BY name");
    $tm = db_all(
        "SELECT m.team_id, COALESCE(m.role, 'member') AS role,
                COALESCE(NULLIF(TRIM(u.name), ''), TRIM(COALESCE(u.first_name, '') || ' ' || COALESCE(u.last_name, ''))) AS name
         FROM task_team_members m JOIN users u ON u.id = m.user_id AND u.is_active = 1
         ORDER BY CASE COALESCE(m.role, 'member') WHEN 'leader' THEN 0 WHEN 'member' THEN 1 ELSE 2 END, u.name");
    $members = [];
    foreach ($tm as $r) {
        $members[(int)$r['team_id']][] = ['name' => (string)$r['name'], 'role' => $roleLabels[$r['role']] ?? 'Członek'];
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
        else $out['teams_free'][] = $item;
    }
} catch (\Throwable $e) {}

$out['units'] = array_values($byId);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
