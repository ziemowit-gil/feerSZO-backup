<?php
/**
 * uczestnik/plik.php — pobieranie plików z zakładki „Zajęcia” Portalu beneficjenta.
 * t=material&id → załącznik materiału, t=zadanie&id → plik prowadzącego do zadania, t=oddane&id → własny oddany plik.
 * k=client_id — kursant powiązany z zalogowanym kontaktem (te same warunki co karty30/ti/kursant/material_file.php).
 */
require __DIR__ . '/_boot.php';
$c = portal_require();
if (!crm_portal_section_on('kursant')) { http_response_code(404); exit('Plik nie istnieje.'); }
require_once __DIR__ . '/_ti.php';
$clients = portal_ti_clients($c);
$kid = (int)($_GET['k'] ?? 0);
if (!isset($clients[$kid])) { http_response_code(403); exit('Brak dostępu.'); }
$id = (int)($_GET['id'] ?? 0);
$t = (string)($_GET['t'] ?? '');
$inCourse = "course_id IN (SELECT course_id FROM k30_ti_enrollments WHERE client_id=? AND status='active')";
if ($t === 'material') {
    $m = db_one("SELECT * FROM k30_ti_materials WHERE id=? AND is_active=1 AND $inCourse", [$id, $kid]);
    if ($m && (string)$m['attach_path'] !== '' && k30_ti_is_available($m['open_at'] ?? null, $m['close_at'] ?? null)) k30_ti_homework_send_file($m['attach_path'], $m['attach_name']);
} elseif ($t === 'zadanie') {
    $h = db_one("SELECT * FROM k30_ti_homework WHERE id=? AND is_active=1 AND $inCourse", [$id, $kid]);
    if ($h && (string)$h['attach_path'] !== '') k30_ti_homework_send_file($h['attach_path'], $h['attach_name']);
} elseif ($t === 'oddane') {
    $s = db_one("SELECT * FROM k30_ti_homework_submissions WHERE id=? AND client_id=?", [$id, $kid]);
    if ($s && (string)$s['file_path'] !== '') k30_ti_homework_send_file($s['file_path'], $s['file_name']);
}
http_response_code(404);
exit('Plik nie istnieje.');
