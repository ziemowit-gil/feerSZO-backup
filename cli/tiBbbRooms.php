#!/usr/bin/env php
<?php
/**
 * cli/tiBbbRooms.php — stałe pokoje BBB dla aktywnych grup TI (TiBbb::ensureRoom) i lista do sal w Greenlight.
 * Aktywna grupa: is_active=1, status 'active', niezamknięta, z co najmniej jednym aktywnym zapisem.
 * Nazwa pokoju: TiBbb::roomName() (jeden uczestnik = jego imię i nazwisko). Grupa zostaje na swojej platformie (Zoom/BBB).
 *
 *   php cli/tiBbbRooms.php           # lista, bez zmian
 *   php cli/tiBbbRooms.php --apply   # zakłada brakujące pokoje w SZO
 *   php cli/tiBbbRooms.php --json    # JSON dla docker/bbb/greenlight-szo-rooms.rb (po --apply)
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/modules/ti_bbb/lib/TiBbb.php';

TiBbb::migrate();
$apply = in_array('--apply', $argv, true);
$json  = in_array('--json', $argv, true);

$courses = db_all(
    "SELECT c.* FROM k30_ti_courses c
     WHERE c.is_active=1 AND c.status='active' AND c.closed_at IS NULL
       AND EXISTS (SELECT 1 FROM k30_ti_enrollments e WHERE e.course_id=c.id AND e.status='active')
     ORDER BY c.name"
);
$out = [];
foreach ($courses as $c) {
    $had = (string)$c['bbb_join_key'] !== '';
    if (!$had && $apply) {
        TiBbb::ensureRoom((int)$c['id']);
        $c = db_one("SELECT * FROM k30_ti_courses WHERE id=?", [(int)$c['id']]);
    }
    $row = [
        'course_id'  => (int)$c['id'],
        'group'      => (string)$c['name'],
        'name'       => TiBbb::roomName($c),
        'meeting_id' => (string)$c['bbb_meeting_id'],
        'year'       => substr((string)$c['created_at'], 0, 4) ?: date('Y'),
        'link'       => (string)$c['bbb_join_key'] !== '' ? TiBbb::joinLink((string)$c['bbb_join_key']) : '',
    ];
    $out[] = $row;
    if (!$json) {
        printf("%-4d %-22s %-30s %s\n", $row['course_id'], $row['group'], $row['name'],
            $row['meeting_id'] === '' ? '(brak pokoju)' : ($had ? 'pokój był' : 'pokój założony'));
    }
}
if ($json) echo json_encode(array_values(array_filter($out, fn($r) => $r['meeting_id'] !== '')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
else echo count($out) . " aktywnych grup" . ($apply ? '' : ' (podgląd, --apply zakłada pokoje)') . "\n";
