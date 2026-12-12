<?php
/**
 * „Zamknij rok” grupy TI (panel dydaktyka, _tab_kursy.php op close_year):
 * 1) zatwierdza otwarte protokoły grupy z wybranego roku (miesięczne i per okres),
 * 2) liczy zestawienie godzin: miesiące, kwartały, półrocza × statusy lekcji,
 *    zapisuje XLSX (uploads/ti_close_year/) i wysyła kierownikowi (osoba zamykająca)
 *    oraz prowadzącemu grupy,
 * 3) zamyka i archiwizuje grupę (ti_course_close).
 * Rok szkolny = 1 IX – 31 VIII, kalendarzowy = 1 I – 31 XII; kwartały i półrocza liczone od początku roku.
 */

require_once dirname(__DIR__, 3) . '/includes/karty30.php';
require_once dirname(__DIR__, 3) . '/includes/ti_protocols.php';

class TiCloseYear
{
    private const HOURS = "COALESCE(NULLIF(s.duration_min,0), (strftime('%s','2000-01-01 '||s.time_to) - strftime('%s','2000-01-01 '||s.time_from))/60.0, 0) / 60.0";
    private const MONTHS = [1 => 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
    private const MON_SHORT = [1 => 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
    private const ROMAN = [1 => 'I', 'II', 'III', 'IV'];

    /** @return array{from:string,to:string,label:string} */
    public static function range(string $type, int $year): array
    {
        if ($type === 'kalendarzowy') return ['from' => "$year-01-01", 'to' => "$year-12-31", 'label' => "rok $year"];
        return ['from' => "$year-09-01", 'to' => ($year + 1) . '-08-31', 'label' => "rok szkolny $year/" . ($year + 1)];
    }

    /** Domyślny rok szkolny: ten, w którym wypada dzisiejsza data. */
    public static function defaultSchoolYear(): int
    {
        return (int)date('n') >= 9 ? (int)date('Y') : (int)date('Y') - 1;
    }

    /** Lista miesięcy zakresu: ['YYYY-MM', ...] (12 pozycji). */
    private static function months(string $from): array
    {
        $out = [];
        $t = strtotime($from);
        for ($i = 0; $i < 12; $i++) $out[] = date('Y-m', strtotime("+$i month", $t));
        return $out;
    }

    private static function monthLabel(string $ym): string
    {
        [$y, $m] = array_map('intval', explode('-', $ym));
        return self::MONTHS[$m] . ' ' . $y;
    }

    private static function spanLabel(array $yms): string
    {
        $a = (int)substr($yms[0], 5, 2);
        $b = (int)substr(end($yms), 5, 2);
        return self::MON_SHORT[$a] . '–' . self::MON_SHORT[$b];
    }

    /**
     * Zestawienie godzin grupy w zakresie: wiersze = okresy, kolumny = statusy.
     * @return array{statuses:array<string,string>, months:list<array>, quarters:list<array>, halves:list<array>, total:array}
     */
    public static function summary(int $courseId, string $from, string $to): array
    {
        $rows = db_all(
            "SELECT strftime('%Y-%m', s.lesson_date) AS ym, s.status, COUNT(*) AS n, SUM(" . self::HOURS . ") AS h
               FROM k30_ti_sessions s
              WHERE s.course_id=? AND s.draft_id IS NULL AND s.lesson_date BETWEEN ? AND ?
              GROUP BY ym, s.status",
            [$courseId, $from, $to]
        );
        $statuses = [];
        foreach (K30_TI_SESSION_STATUSES as $k => $st) {
            foreach ($rows as $r) if ($r['status'] === $k) { $statuses[$k] = $st['label']; break; }
        }
        foreach ($rows as $r) if (!isset($statuses[$r['status']])) $statuses[$r['status']] = (string)$r['status'];

        $months = self::months($from);
        $cell = [];
        foreach ($rows as $r) {
            $cell[$r['ym']][$r['status']] = ['h' => (float)$r['h'], 'n' => (int)$r['n']];
        }
        $agg = function (array $yms, string $label) use ($cell, $statuses): array {
            $row = ['label' => $label, 'h' => [], 'held' => 0.0, 'total' => 0.0, 'n' => 0];
            foreach ($statuses as $k => $_) {
                $h = 0.0;
                foreach ($yms as $ym) {
                    $h += $cell[$ym][$k]['h'] ?? 0;
                    $row['n'] += $cell[$ym][$k]['n'] ?? 0;
                }
                $row['h'][$k] = $h;
                $row['total'] += $h;
                if (in_array($k, K30_TI_HELD_STATUSES, true)) $row['held'] += $h;
            }
            return $row;
        };
        $out = ['statuses' => $statuses, 'months' => [], 'quarters' => [], 'halves' => [], 'total' => $agg($months, 'Razem rok')];
        foreach ($months as $ym) $out['months'][] = $agg([$ym], self::monthLabel($ym));
        foreach (array_chunk($months, 3) as $i => $q) $out['quarters'][] = $agg($q, self::ROMAN[$i + 1] . ' kwartał (' . self::spanLabel($q) . ')');
        foreach (array_chunk($months, 6) as $i => $p) $out['halves'][] = $agg($p, self::ROMAN[$i + 1] . ' półrocze (' . self::spanLabel($p) . ')');
        return $out;
    }

    /**
     * Zatwierdza otwarte protokoły grupy z zakresu. Miesięczne: każdy miesiąc z odbytą lekcją
     * (od startu trybu miesięcznego, bez miesięcy objętych zatwierdzonym protokołem okresu).
     * @return array{approved:int, skipped:list<string>}
     */
    public static function closeProtocols(int $courseId, string $from, string $to, int $by, string $byName): array
    {
        ti_protocols_migrate();
        $res = ['approved' => 0, 'skipped' => []];
        $start = (string)(db_one("SELECT MIN(year_month) AS m FROM k30_ti_protocols WHERE year_month != ''")['m'] ?? '');
        $held = "'" . implode("','", K30_TI_HELD_STATUSES) . "'";
        $yms = array_column(db_all(
            "SELECT DISTINCT strftime('%Y-%m', lesson_date) AS ym FROM k30_ti_sessions
              WHERE course_id=? AND draft_id IS NULL AND status IN ($held) AND lesson_date BETWEEN ? AND ? ORDER BY ym",
            [$courseId, $from, $to]
        ), 'ym');
        $existing = array_column(db_all(
            "SELECT year_month FROM k30_ti_protocols WHERE course_id=? AND year_month BETWEEN ? AND ?",
            [$courseId, substr($from, 0, 7), substr($to, 0, 7)]
        ), 'year_month');
        foreach ($yms as $ym) {
            if (!in_array($ym, $existing, true)) {
                if ($start === '' || $ym < $start) continue;
                $covered = db_one(
                    "SELECT 1 FROM k30_ti_protocols p JOIN k30_ti_periods per ON per.id=p.period_id
                      WHERE p.course_id=? AND p.status='approved' AND per.date_from<=? AND per.date_to>=date(?, '+1 month', '-1 day')",
                    [$courseId, "$ym-01", "$ym-01"]
                );
                if ($covered) continue;
            }
            self::approve(fn() => ti_protocol_get_or_create_for_month($courseId, $ym), self::monthLabel($ym), $by, $byName, $res);
        }
        // ti_protocol_approve() otwiera protokół na kolejny miesiąc — powtarzamy, aż w zakresie nie zostanie otwarty
        for ($pass = 0; $pass < 14; $pass++) {
            $before = $res['approved'];
            foreach (db_all(
                "SELECT p.id, COALESCE(NULLIF(p.title,''), per.name, '') AS t FROM k30_ti_protocols p
                   LEFT JOIN k30_ti_periods per ON per.id=p.period_id
                  WHERE p.course_id=? AND p.status='open'
                    AND ((p.year_month != '' AND p.year_month BETWEEN ? AND ?)
                      OR (per.id IS NOT NULL AND per.date_from<=? AND per.date_to>=?))",
                [$courseId, substr($from, 0, 7), substr($to, 0, 7), $to, $from]
            ) as $p) {
                self::approve(fn() => ti_protocol_get((int)$p['id']), (string)$p['t'], $by, $byName, $res);
            }
            if ($res['approved'] === $before) break;
        }
        return $res;
    }

    private static function approve(callable $get, string $label, int $by, string $byName, array &$res): void
    {
        try {
            $prot = $get();
            if (!$prot || ti_protocol_is_locked($prot)) return;
            ti_protocol_approve((int)$prot['id'], $by ?: null, $byName);
            $res['approved']++;
        } catch (\Throwable $e) {
            $res['skipped'][] = $label . ': ' . $e->getMessage();
        }
    }

    private static function fmt(float $h): string
    {
        return $h == 0.0 ? '–' : number_format($h, 2, ',', ' ');
    }

    /** Tabele HTML do maila. */
    public static function html(array $course, string $rangeLabel, array $sum, array $prot, string $byName): string
    {
        $th = 'style="border:1px solid #ccc;padding:4px 6px;background:#f3f4f6;text-align:left"';
        $td = 'style="border:1px solid #ccc;padding:4px 6px;text-align:right"';
        $tl = 'style="border:1px solid #ccc;padding:4px 6px"';
        $table = function (string $caption, array $rows) use ($sum, $th, $td, $tl): string {
            $h = '<table style="border-collapse:collapse;font-size:13px;margin:0 0 16px"><caption style="text-align:left;font-weight:bold;padding:4px 0">' . h($caption) . '</caption><thead><tr><th scope="col" ' . $th . '>Okres</th>';
            foreach ($sum['statuses'] as $lab) $h .= '<th scope="col" ' . $th . '>' . h($lab) . '</th>';
            $h .= '<th scope="col" ' . $th . '>Razem odbyte</th><th scope="col" ' . $th . '>Razem</th><th scope="col" ' . $th . '>Lekcje</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $h .= '<tr><th scope="row" ' . $tl . '>' . h($r['label']) . '</th>';
                foreach ($sum['statuses'] as $k => $_) $h .= '<td ' . $td . '>' . self::fmt($r['h'][$k]) . '</td>';
                $h .= '<td ' . $td . '><strong>' . self::fmt($r['held']) . '</strong></td><td ' . $td . '>' . self::fmt($r['total']) . '</td><td ' . $td . '>' . $r['n'] . '</td></tr>';
            }
            return $h . '</tbody></table>';
        };
        $protTxt = 'Zatwierdzone protokoły: ' . $prot['approved'] . '.';
        if ($prot['skipped']) $protTxt .= ' Nie udało się zatwierdzić: ' . h(implode('; ', $prot['skipped'])) . '.';
        return '<div style="font-family:Arial,sans-serif;color:#111">'
            . '<p>Zamknięto ' . h($rangeLabel) . ' grupy <strong>' . h((string)$course['name']) . '</strong>'
            . ($course['instructor_name'] ? ' (prowadzący: ' . h((string)$course['instructor_name']) . ')' : '') . '.</p>'
            . '<p>' . $protTxt . ' Grupa została zamknięta i zarchiwizowana.</p>'
            . '<p>Godziny zegarowe wg statusu lekcji. „Razem odbyte” to lekcje odbyte, zajęcia indywidualne i praca prowadzącego (podstawa rozliczeń).</p>'
            . $table('Miesiące', $sum['months'])
            . $table('Kwartały', $sum['quarters'])
            . $table('Półrocza', $sum['halves'])
            . $table('Cały rok', [$sum['total']])
            . '<p style="font-size:12px;color:#555">Zamknął: ' . h($byName) . ', ' . date('d.m.Y H:i') . '. Zestawienie w załączniku (Excel).</p></div>';
    }

    /** XLSX z czterema arkuszami; zwraca ścieżkę względną od UPLOAD_DIR. */
    public static function xlsx(array $course, string $rangeLabel, array $sum, string $byName): ?string
    {
        require_once dirname(__DIR__, 3) . '/includes/xlsx.php';
        $x = new XlsxWriter();
        $head = array_merge(['Okres'], array_values($sum['statuses']), ['Razem odbyte', 'Razem', 'Lekcje']);
        foreach (['Miesiące' => $sum['months'], 'Kwartały' => $sum['quarters'], 'Półrocza' => $sum['halves'], 'Rok' => [$sum['total']]] as $sheet => $rows) {
            $x->addSheet($sheet);
            $x->writeRow(['Zestawienie godzin — ' . $course['name'] . ', ' . $rangeLabel], ['header', 'text']);
            $x->writeRow(['Godziny zegarowe wg statusu lekcji'], ['text']);
            $x->writeRow([]);
            $x->writeRow($head, ['header', 'text']);
            foreach ($rows as $r) {
                $line = [$r['label']];
                foreach ($sum['statuses'] as $k => $_) $line[] = round($r['h'][$k], 2);
                $x->writeRow(array_merge($line, [round($r['held'], 2), round($r['total'], 2), $r['n']]), ['text']);
            }
            $x->writeRow([]);
            $x->writeRow(['Wygenerowano: ' . date('d.m.Y H:i') . ' przez ' . $byName], ['text']);
        }
        $dir = UPLOAD_DIR . 'ti_close_year/';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $rel = 'ti_close_year/' . (int)$course['id'] . '_' . date('Ymd_His') . '.xlsx';
        return $x->save(UPLOAD_DIR . $rel) ? $rel : null;
    }

    public static function fileName(array $course, string $rangeLabel): string
    {
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $course['name'] . ' ' . $rangeLabel) ?: 'grupa');
        return 'Zestawienie_godzin_' . trim($base, '_') . '.xlsx';
    }

    /**
     * Cały proces. $year — początek roku (szkolny: rok września).
     * @return array{protocols:array, sent:list<string>, closed:bool, file:?string, error:?string}
     */
    public static function run(int $courseId, string $type, int $year, int $by, string $byName, string $byEmail, bool $mailManager = true): array
    {
        ti_course_close_migrate();
        $res = ['protocols' => ['approved' => 0, 'skipped' => []], 'sent' => [], 'closed' => false, 'file' => null, 'error' => null, 'name' => '', 'instructor' => '', 'att' => [], 'held' => 0.0, 'total' => 0.0, 'n' => 0];
        $course = db_one(
            "SELECT c.id, c.name, c.instructor_id, c.closed_at, COALESCE(u.name,'') AS instructor_name, COALESCE(u.email,'') AS instructor_email
               FROM k30_ti_courses c LEFT JOIN users u ON u.id=c.instructor_id WHERE c.id=?",
            [$courseId]
        );
        if (!$course) { $res['error'] = 'Grupa nie istnieje.'; return $res; }
        if (!empty($course['closed_at'])) { $res['error'] = 'Grupa jest już zamknięta — najpierw przywróć ją z archiwum.'; return $res; }
        $r = self::range($type, $year);
        $res['name'] = (string)$course['name'];
        $res['instructor'] = (string)$course['instructor_name'];

        $res['protocols'] = self::closeProtocols($courseId, $r['from'], $r['to'], $by, $byName);
        $sum = self::summary($courseId, $r['from'], $r['to']);
        $res['file'] = self::xlsx($course, $r['label'], $sum, $byName);

        if (!function_exists('mail_queue_add')) require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        $att = $res['file'] ? [['path' => $res['file'], 'name' => self::fileName($course, $r['label']),
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size' => (int)@filesize(UPLOAD_DIR . $res['file'])]] : [];
        $html = self::html($course, $r['label'], $sum, $res['protocols'], $byName);
        $subject = 'Zamknięcie roku: ' . $course['name'] . ' (' . $r['label'] . ') — zestawienie godzin';
        $to = [];
        if ($mailManager && filter_var($byEmail, FILTER_VALIDATE_EMAIL)) $to[strtolower($byEmail)] = $byName;
        if (filter_var($course['instructor_email'], FILTER_VALIDATE_EMAIL)) $to[strtolower($course['instructor_email'])] = $course['instructor_name'];
        foreach ($to as $addr => $nm) {
            try { mail_queue_add($addr, (string)$nm, $subject, $html, '', 'ti_close_year', $courseId, '', false, $att); $res['sent'][] = $addr; }
            catch (\Throwable $e) { error_log('TiCloseYear mail ' . $addr . ': ' . $e->getMessage()); }
        }

        $res['att'] = $att;
        $res['held'] = $sum['total']['held'];
        $res['total'] = $sum['total']['total'];
        $res['n'] = $sum['total']['n'];

        ti_course_close($courseId, $by, $byName);
        $res['closed'] = true;
        ti_course_log($courseId, 'close_year', $r['label'] . ': protokoły ' . $res['protocols']['approved']
            . ', zestawienie godzin wysłane do ' . (count($res['sent']) ?: 0) . ' adresów', $by, $byName);
        if (function_exists('audit_log')) audit_log('ti.course_close_year', ['course_id' => $courseId, 'range' => $r, 'protocols' => $res['protocols'], 'sent' => $res['sent']], $by ?: null);
        return $res;
    }

    /**
     * Zbiorcze zamknięcie roku: każda grupa jak run() (prowadzący dostaje swoje zestawienie),
     * kierownik — jeden mail z podsumowaniem grup i wszystkimi plikami XLSX.
     * @return array{done:list<array>, skipped:list<string>, sent:bool}
     */
    public static function runMany(array $courseIds, string $type, int $year, int $by, string $byName, string $byEmail): array
    {
        $out = ['done' => [], 'skipped' => [], 'sent' => false];
        foreach (array_values(array_unique(array_map('intval', $courseIds))) as $cid) {
            $r = self::run($cid, $type, $year, $by, $byName, $byEmail, false);
            if ($r['error']) { $out['skipped'][] = ($r['name'] ?: '#' . $cid) . ' (' . $r['error'] . ')'; continue; }
            $out['done'][] = $r;
        }
        if (!$out['done'] || !filter_var($byEmail, FILTER_VALIDATE_EMAIL)) return $out;
        $range = self::range($type, $year);
        $th = 'style="border:1px solid #ccc;padding:4px 6px;background:#f3f4f6;text-align:left"';
        $td = 'style="border:1px solid #ccc;padding:4px 6px;text-align:right"';
        $tl = 'style="border:1px solid #ccc;padding:4px 6px"';
        $rows = '';
        $att = [];
        $sumH = 0.0; $sumT = 0.0; $sumN = 0; $sumP = 0;
        foreach ($out['done'] as $d) {
            $rows .= '<tr><th scope="row" ' . $tl . '>' . h($d['name']) . '</th><td ' . $tl . '>' . h($d['instructor']) . '</td><td ' . $td . '>' . self::fmt($d['held'])
                . '</td><td ' . $td . '>' . self::fmt($d['total']) . '</td><td ' . $td . '>' . $d['n'] . '</td><td ' . $td . '>' . $d['protocols']['approved'] . '</td><td ' . $tl . '>'
                . ($d['protocols']['skipped'] ? h(implode('; ', $d['protocols']['skipped'])) : '') . '</td></tr>';
            $att = array_merge($att, $d['att']);
            $sumH += $d['held']; $sumT += $d['total']; $sumN += $d['n']; $sumP += $d['protocols']['approved'];
        }
        $rows .= '<tr><th scope="row" ' . $tl . '>Razem</th><td ' . $tl . '></td><td ' . $td . '><strong>' . self::fmt($sumH) . '</strong></td><td ' . $td . '>' . self::fmt($sumT)
            . '</td><td ' . $td . '>' . $sumN . '</td><td ' . $td . '>' . $sumP . '</td><td ' . $tl . '></td></tr>';
        $html = '<div style="font-family:Arial,sans-serif;color:#111"><p>Zamknięto ' . h($range['label']) . ', liczba grup: ' . count($out['done']) . '. Grupy są zamknięte i zarchiwizowane, a prowadzący dostali zestawienia swoich grup.</p>'
            . ($out['skipped'] ? '<p>Pominięte: ' . h(implode('; ', $out['skipped'])) . '.</p>' : '')
            . '<table style="border-collapse:collapse;font-size:13px"><thead><tr><th scope="col" ' . $th . '>Grupa</th><th scope="col" ' . $th . '>Prowadzący</th><th scope="col" ' . $th . '>Godz. odbyte</th><th scope="col" ' . $th . '>Godz. razem</th><th scope="col" ' . $th . '>Lekcje</th><th scope="col" ' . $th . '>Protokoły</th><th scope="col" ' . $th . '>Uwagi</th></tr></thead><tbody>'
            . $rows . '</tbody></table>'
            . '<p style="font-size:12px;color:#555">Zestawienia godzin każdej grupy (miesiące, kwartały, półrocza, statusy) w załącznikach. Zamknął: ' . h($byName) . ', ' . date('d.m.Y H:i') . '.</p></div>';
        if (!function_exists('mail_queue_add')) require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        try {
            mail_queue_add($byEmail, $byName, 'Zamknięcie roku (' . $range['label'] . '), grupy: ' . count($out['done']) . ' — zestawienie godzin', $html, '', 'ti_close_year', null, '', false, $att);
            $out['sent'] = true;
        } catch (\Throwable $e) { error_log('TiCloseYear runMany mail: ' . $e->getMessage()); }
        return $out;
    }
}
