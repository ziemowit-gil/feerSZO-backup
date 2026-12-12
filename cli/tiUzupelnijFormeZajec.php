<?php
/**
 * cli/tiUzupelnijFormeZajec.php — jednorazowe uzupełnienie formy zajęć (k30_ti_sessions.lesson_method) w lekcjach, które jej nie mają.
 * Polecenie 2026-12-12: wykaz lekcji w panelu prowadzącego pokazuje formę wywnioskowaną (karty30/ti/dydaktyk/_tab_lekcje.php),
 * ale karta lekcji, wydruki i raporty czytają kolumnę — ten skrypt zapisuje to samo wnioskowanie w bazie.
 *
 * Reguła (identyczna jak w wykazie):
 *   sala (room_id)                         → stacjonarna
 *   link lekcji albo domyślny link grupy:  zoom. → zdalna_zoom, bbb / bigbluebutton → zdalna_bbb, inny → zdalna_inne
 *   ani sali, ani linku                    → bez zmian (zostaje do ręcznego uzupełnienia)
 *
 * Użycie (w katalogu aplikacji):
 *   php cli/tiUzupelnijFormeZajec.php                 # próba: tylko zestawienie, nic nie zapisuje
 *   php cli/tiUzupelnijFormeZajec.php --lista         # próba + lista lekcji z proponowaną formą
 *   php cli/tiUzupelnijFormeZajec.php --course=13     # tylko jedna grupa (łączy się z pozostałymi opcjami)
 *   php cli/tiUzupelnijFormeZajec.php --zapisz        # zapis; identyfikatory zmienionych lekcji trafiają do pliku CSV
 *   php cli/tiUzupelnijFormeZajec.php --cofnij=PLIK   # czyści formę w lekcjach z pliku CSV, o ile nikt jej potem nie zmienił
 */

require_once dirname(__DIR__) . '/includes/cli_inproc.php';
if (PHP_SAPI !== 'cli' && !defined('SZO_CLI_INPROC')) { http_response_code(403); exit("Ten skrypt można uruchomić tylko z CLI.\n"); }

$base = dirname(__DIR__);
defined('APP_CLI') || define('APP_CLI', true);
defined('BOOTSTRAP_CHECKED') || define('BOOTSTRAP_CHECKED', true);
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once $base . '/config.php';
require_once $base . '/includes/db.php';

$opt    = getopt('', ['zapisz', 'lista', 'course:', 'cofnij:']);
$apply  = isset($opt['zapisz']);
$list   = isset($opt['lista']);
$course = (int)($opt['course'] ?? 0);
$NAMES  = ['stacjonarna' => 'Stacjonarnie', 'zdalna_zoom' => 'Zdalnie — Zoom', 'zdalna_bbb' => 'Zdalnie — BigBlueButton', 'zdalna_inne' => 'Zdalnie — inne'];

// ── Cofnięcie zapisu z pliku CSV ─────────────────────────────────────────────
if (isset($opt['cofnij'])) {
    $file = (string)$opt['cofnij'];
    if (!is_file($file)) exit("Nie ma pliku: $file\n");
    $fh = fopen($file, 'r'); fgetcsv($fh, null, ',', '"', '\\');
    $st = db()->prepare("UPDATE k30_ti_sessions SET lesson_method='' WHERE id=? AND lesson_method=?");
    $n = 0; $skip = 0;
    db()->beginTransaction();
    while (($r = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
        if (count($r) < 2 || !isset($NAMES[$r[1]])) continue;
        $st->execute([(int)$r[0], (string)$r[1]]);
        $st->rowCount() ? $n++ : $skip++;
    }
    db()->commit();
    fclose($fh);
    exit("Cofnięto formę w $n lekcjach" . ($skip ? ", pominięto $skip (zmienione później albo usunięte)" : '') . ".\n");
}

// ── Wnioskowanie ─────────────────────────────────────────────────────────────
$pad = fn(string $t, int $w): string => $t . str_repeat(' ', max(1, $w - mb_strlen($t)));
$infer = function (array $s): string {
    if (!empty($s['room_id'])) return 'stacjonarna';
    $url = strtolower(trim((string)($s['meeting_url'] ?: ($s['default_meeting_url'] ?? ''))));
    if ($url === '') return '';
    if (str_contains($url, 'zoom.')) return 'zdalna_zoom';
    return preg_match('~bbb|bigbluebutton~', $url) ? 'zdalna_bbb' : 'zdalna_inne';
};

$rows = db_all(
    "SELECT s.id, s.course_id, s.lesson_date, s.time_from, s.status, s.room_id, s.meeting_url, c.default_meeting_url, c.name AS course_name
       FROM k30_ti_sessions s JOIN k30_ti_courses c ON c.id = s.course_id
      WHERE COALESCE(s.lesson_method, '') = ''" . ($course ? " AND s.course_id = " . $course : '') . "
      ORDER BY s.course_id, s.lesson_date, s.time_from"
);

$todo = []; $none = 0; $sum = array_fill_keys(array_keys($NAMES), 0);
foreach ($rows as $s) {
    $m = $infer($s);
    if ($m === '') { $none++; continue; }
    $sum[$m]++;
    $todo[] = [(int)$s['id'], $m, $s];
}

echo 'Lekcje bez formy zajęć' . ($course ? " w grupie $course" : '') . ': ' . count($rows) . "\n";
foreach ($sum as $m => $n) echo '  ' . $pad($NAMES[$m], 26) . $n . "\n";
echo '  ' . $pad('bez sali i bez linku', 26) . $none . " (bez zmian)\n";

if ($list) {
    echo "\n";
    foreach ($todo as [$id, $m, $s]) {
        echo str_pad((string)$id, 7) . $s['lesson_date'] . ' ' . str_pad(substr((string)$s['time_from'], 0, 5), 6)
           . $pad($NAMES[$m], 26) . $s['course_name'] . ' [' . $s['status'] . "]\n";
    }
}

if (!$apply) { echo "\nPróba — nic nie zapisano. Zapis: --zapisz\n"; exit(0); }
if (!$todo)  { echo "\nNie ma czego zapisywać.\n"; exit(0); }

// Plik do cofnięcia powstaje PRZED zapisem, w katalogu poza repozytorium (tymczasowy systemu)
$csv = rtrim(sys_get_temp_dir(), '/') . '/tiFormaZajec_' . date('Ymd_His') . '.csv';
$fh  = fopen($csv, 'w');
if (!$fh) exit("Nie mogę utworzyć pliku do cofnięcia: $csv — przerwano, nic nie zapisano.\n");
fputcsv($fh, ['session_id', 'lesson_method'], ',', '"', '\\');
foreach ($todo as [$id, $m]) fputcsv($fh, [$id, $m], ',', '"', '\\');
fclose($fh);

$st = db()->prepare("UPDATE k30_ti_sessions SET lesson_method=? WHERE id=? AND COALESCE(lesson_method, '') = ''");
$n = 0;
db()->beginTransaction();
foreach ($todo as [$id, $m]) { $st->execute([$m, $id]); $n += $st->rowCount(); }
db()->commit();

echo "\nZapisano formę w $n lekcjach.\nCofnięcie: php cli/tiUzupelnijFormeZajec.php --cofnij=$csv\n";
