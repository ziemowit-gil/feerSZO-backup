<?php
/**
 * modules/tiTransfer/logic/transfer.php — przenoszenie (przepisywanie) uczestników między grupami TI.
 *
 * Tryby:
 *  - close: zapis w grupie źródłowej kończy się w dniu end_date (status inactive), w grupie docelowej
 *           powstaje (albo odżywa) zapis od start_date z tymi samymi ustaleniami (stawki, model rozliczeń).
 *           Start w przyszłości = przeniesienie zaplanowane, wykonuje je cron/ti_transfers.php w dniu startu.
 *  - full:  korekta przed startem zajęć: zapis zmienia grupę bez nowej historii. Tylko gdy w grupie
 *           źródłowej uczestnik nie ma obecności, ocen ani rozliczeń.
 * Historia w grupie źródłowej (obecności, oceny, rozliczenia) zostaje przy niej. Usuwane są wyłącznie
 * puste wpisy obecności lekcji po dacie końca udziału.
 * Opcjonalnie kopiuje zajęcia grupy źródłowej od daty startu do grupy docelowej jako zaplanowane.
 * Log: k30_ti_enrollment_transfers (partia = jedna operacja), dziennik obu grup, audit_log.
 */

require_once dirname(__DIR__, 3) . '/includes/karty30.php';

class TiTransfer
{
    public const MODES = ['close' => 'Przepisz z zamknięciem w starej grupie', 'full' => 'Przenieś całkowicie (korekta przed startem)'];

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS k30_ti_enrollment_transfers (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            batch          TEXT    NOT NULL,
            client_id      INTEGER NOT NULL,
            from_course_id INTEGER NOT NULL,
            to_course_id   INTEGER NOT NULL,
            mode           TEXT    NOT NULL DEFAULT 'close',
            end_date       DATE,
            start_date     DATE,
            reason         TEXT    NOT NULL DEFAULT '',
            status         TEXT    NOT NULL DEFAULT 'done',
            error          TEXT    NOT NULL DEFAULT '',
            copied_lessons INTEGER NOT NULL DEFAULT 0,
            by_user_id     INTEGER,
            by_name        TEXT    NOT NULL DEFAULT '',
            created_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
            executed_at    DATETIME,
            notified_at    DATETIME
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_ti_transfers_batch ON k30_ti_enrollment_transfers(batch)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_ti_transfers_sched ON k30_ti_enrollment_transfers(status, start_date)");
    }

    /** Aktywni uczestnicy grupy (do listy z polami wyboru). */
    public static function participants(int $courseId): array
    {
        return db_all("SELECT e.client_id, cl.name, e.start_date, e.end_date
                         FROM k30_ti_enrollments e JOIN k30_clients cl ON cl.id = e.client_id
                        WHERE e.course_id = ? AND e.status = 'active' ORDER BY cl.name", [$courseId]);
    }

    /** Czy uczestnik ma w grupie historię (obecność, oceny, rozliczenia) — wtedy tryb „full” jest niedozwolony. */
    public static function hasHistory(int $courseId, int $clientId): bool
    {
        return (bool)db_one("SELECT 1 FROM k30_ti_attendance a JOIN k30_ti_sessions s ON s.id = a.session_id
                              WHERE s.course_id = ? AND a.client_id = ? AND (a.attended = 1 OR COALESCE(a.no_show,0) = 1 OR COALESCE(a.cancelled,0) = 1) LIMIT 1", [$courseId, $clientId])
            || (bool)db_one("SELECT 1 FROM k30_ti_grades WHERE course_id = ? AND client_id = ? LIMIT 1", [$courseId, $clientId])
            || (bool)db_one("SELECT 1 FROM k30_ti_billing WHERE course_id = ? AND client_id = ? LIMIT 1", [$courseId, $clientId]);
    }

    /**
     * Sprawdzenie przed zapisem: błędy (blokują osobę albo całość) i ostrzeżenia (limit miejsc).
     * @return array{errors:list<string>, warnings:list<string>, ok_ids:list<int>, names:array<int,string>}
     */
    public static function check(int $from, int $to, array $clientIds, string $mode, string $endDate, string $startDate): array
    {
        self::migrate();
        $errors = []; $warnings = []; $ok = []; $names = [];
        $src = $from ? k30_ti_course_get($from) : null;
        $dst = $to ? k30_ti_course_get($to) : null;
        if (!$src) $errors[] = 'Wybierz grupę źródłową.';
        if (!$dst) $errors[] = 'Wybierz grupę docelową.';
        elseif ($to === $from) $errors[] = 'Grupa docelowa musi być inna niż źródłowa.';
        elseif (empty($dst['is_active']) || !empty($dst['closed_at'])) $errors[] = 'Grupa docelowa „' . $dst['name'] . '” jest zamknięta albo nieaktywna.';
        if (!isset(self::MODES[$mode])) $errors[] = 'Wybierz rodzaj przeniesienia.';
        if (!$clientIds) $errors[] = 'Zaznacz co najmniej jednego uczestnika.';
        $okDate = fn(string $d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        if ($mode === 'close') {
            if (!$okDate($endDate))   $errors[] = 'Podaj datę zakończenia udziału w starej grupie.';
            if (!$okDate($startDate)) $errors[] = 'Podaj datę startu w nowej grupie.';
            if ($okDate($endDate) && $okDate($startDate) && $startDate < $endDate) $errors[] = 'Data startu w nowej grupie nie może być wcześniejsza niż koniec udziału w starej.';
        }
        if ($errors) return ['errors' => $errors, 'warnings' => [], 'ok_ids' => [], 'names' => []];

        foreach (array_unique(array_map('intval', $clientIds)) as $cid) {
            $row = db_one("SELECT cl.name, e.id FROM k30_ti_enrollments e JOIN k30_clients cl ON cl.id = e.client_id
                            WHERE e.course_id = ? AND e.client_id = ? AND e.status = 'active'", [$from, $cid]);
            $nm = $row['name'] ?? (db_one("SELECT name FROM k30_clients WHERE id = ?", [$cid])['name'] ?? ('#' . $cid));
            $names[$cid] = (string)$nm;
            if (!$row) { $errors[] = $nm . ': nie ma aktywnego zapisu w grupie źródłowej.'; continue; }
            if (db_one("SELECT 1 FROM k30_ti_enrollments WHERE course_id = ? AND client_id = ? AND status = 'active'", [$to, $cid])) {
                $errors[] = $nm . ': jest już aktywnym uczestnikiem grupy docelowej.'; continue;
            }
            if (db_one("SELECT 1 FROM k30_ti_enrollment_transfers WHERE client_id = ? AND from_course_id = ? AND status = 'scheduled'", [$cid, $from])) {
                $errors[] = $nm . ': ma już zaplanowane przeniesienie z tej grupy.'; continue;
            }
            if ($mode === 'full' && self::hasHistory($from, $cid)) {
                $errors[] = $nm . ': ma w grupie źródłowej obecności, oceny albo rozliczenia. Użyj przepisania z zamknięciem.'; continue;
            }
            $ok[] = $cid;
        }
        $max = (int)($dst['max_students'] ?? 0);
        if ($max > 0 && $ok) {
            $now = (int)(db_one("SELECT COUNT(*) AS n FROM k30_ti_enrollments WHERE course_id = ? AND status = 'active'", [$to])['n'] ?? 0);
            $sch = (int)(db_one("SELECT COUNT(*) AS n FROM k30_ti_enrollment_transfers WHERE to_course_id = ? AND status = 'scheduled'", [$to])['n'] ?? 0);
            if ($now + $sch + count($ok) > $max) {
                $warnings[] = 'Grupa „' . $dst['name'] . '” ma limit ' . $max . ' miejsc. Po przeniesieniu będzie w niej ' . ($now + $sch + count($ok))
                            . ' uczestników' . ($sch ? ' (licząc ' . $sch . ' zaplanowanych przeniesień)' : '') . '.';
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings, 'ok_ids' => $ok, 'names' => $names];
    }

    /**
     * Wykonanie operacji (całość w jednej transakcji). Osoby z błędami są pomijane, reszta przechodzi.
     * @return array{batch:string, done:list<array>, scheduled:list<array>, skipped:list<string>, copied:int, warnings:list<string>}
     */
    public static function run(int $from, int $to, array $clientIds, string $mode, string $endDate, string $startDate,
                               string $reason, bool $copyLessons, int $by, string $byName): array
    {
        self::migrate();
        $today = date('Y-m-d');
        if ($mode === 'full') { $endDate = $today; $startDate = $today; }
        $chk = self::check($from, $to, $clientIds, $mode, $endDate, $startDate);
        $res = ['batch' => '', 'done' => [], 'scheduled' => [], 'skipped' => $chk['errors'], 'copied' => 0, 'warnings' => $chk['warnings']];
        if (!$chk['ok_ids']) return $res;
        $src = k30_ti_course_get($from); $dst = k30_ti_course_get($to);
        $batch = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $res['batch'] = $batch;
        $reason = mb_substr(trim($reason), 0, 500);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($copyLessons) $res['copied'] = self::copyLessons($from, $to, $startDate, $by);
            foreach ($chk['ok_ids'] as $cid) {
                $later = $mode === 'close' && $startDate > $today;
                $tid = db_insert('k30_ti_enrollment_transfers', [
                    'batch' => $batch, 'client_id' => $cid, 'from_course_id' => $from, 'to_course_id' => $to, 'mode' => $mode,
                    'end_date' => $endDate, 'start_date' => $startDate, 'reason' => $reason,
                    'status' => $later ? 'scheduled' : 'done', 'copied_lessons' => $res['copied'],
                    'by_user_id' => $by ?: null, 'by_name' => $byName, 'created_at' => date('Y-m-d H:i:s'),
                ]);
                $item = ['id' => (int)$tid, 'client_id' => $cid, 'name' => $chk['names'][$cid] ?? ('#' . $cid)];
                if ($later) { $res['scheduled'][] = $item; continue; }
                self::apply((int)$tid);
                $res['done'][] = $item;
            }
            $who = implode(', ', array_map(fn($x) => $x['name'], array_merge($res['done'], $res['scheduled'])));
            $how = ($mode === 'full' ? 'przeniesienie całkowite' : 'koniec ' . self::d($endDate) . ', start ' . self::d($startDate))
                 . ($res['scheduled'] ? ' (zaplanowane na ' . self::d($startDate) . ')' : '')
                 . ($res['copied'] ? ', skopiowano zajęć: ' . $res['copied'] : '') . ($reason !== '' ? '. Powód: ' . $reason : '');
            ti_course_log($from, 'transfer_out', 'Uczestnicy do „' . $dst['name'] . '”: ' . $who . ' (' . $how . ').', $by, $byName);
            ti_course_log($to,   'transfer_in',  'Uczestnicy z „' . $src['name'] . '”: ' . $who . ' (' . $how . ').', $by, $byName);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $res['done'] = []; $res['scheduled'] = []; $res['copied'] = 0;
            $res['skipped'][] = 'Nic nie zapisano, błąd zapisu: ' . $e->getMessage();
            return $res;
        }
        if (function_exists('audit_log')) {
            audit_log('ti.enrollment_transfer', ['batch' => $batch, 'from' => $from, 'to' => $to, 'mode' => $mode, 'end' => $endDate, 'start' => $startDate,
                'clients' => array_map(fn($x) => $x['client_id'], array_merge($res['done'], $res['scheduled'])), 'copied' => $res['copied']], $by ?: null);
        }
        return $res;
    }

    /** Wykonanie jednego wpisu (bez własnej transakcji — woła run() albo cron w swojej). */
    public static function apply(int $transferId): void
    {
        $t = db_one("SELECT * FROM k30_ti_enrollment_transfers WHERE id = ?", [$transferId]);
        if (!$t) return;
        $from = (int)$t['from_course_id']; $to = (int)$t['to_course_id']; $cid = (int)$t['client_id'];
        $src = db_one("SELECT * FROM k30_ti_enrollments WHERE course_id = ? AND client_id = ?", [$from, $cid]);
        if (!$src) throw new \RuntimeException('brak zapisu w grupie źródłowej');

        if ($t['mode'] === 'full') {
            db()->prepare("DELETE FROM k30_ti_attendance WHERE client_id = ? AND attended = 0 AND COALESCE(cancelled,0) = 0 AND COALESCE(no_show,0) = 0
                            AND session_id IN (SELECT id FROM k30_ti_sessions WHERE course_id = ?)")->execute([$cid, $from]);
            $ex = db_one("SELECT id FROM k30_ti_enrollments WHERE course_id = ? AND client_id = ?", [$to, $cid]);
            if ($ex) {   // stary, nieaktywny zapis w grupie docelowej: przejmuje ustalenia, źródłowy znika
                self::copyTerms((int)$ex['id'], $src, (string)$t['start_date']);
                db()->prepare("DELETE FROM k30_ti_enrollments WHERE id = ?")->execute([(int)$src['id']]);
            } else {
                db()->prepare("UPDATE k30_ti_enrollments SET course_id = ?, status = 'active', end_date = NULL WHERE id = ?")->execute([$to, (int)$src['id']]);
            }
        } else {
            db()->prepare("UPDATE k30_ti_enrollments SET status = 'inactive', end_date = ? WHERE id = ?")->execute([$t['end_date'], (int)$src['id']]);
            db()->prepare("DELETE FROM k30_ti_attendance WHERE client_id = ? AND attended = 0 AND COALESCE(cancelled,0) = 0 AND COALESCE(no_show,0) = 0
                            AND session_id IN (SELECT id FROM k30_ti_sessions WHERE course_id = ? AND lesson_date > ?)")->execute([$cid, $from, $t['end_date']]);
            $ex = db_one("SELECT id FROM k30_ti_enrollments WHERE course_id = ? AND client_id = ?", [$to, $cid]);
            if ($ex) {
                self::copyTerms((int)$ex['id'], $src, (string)$t['start_date']);
            } else {
                // Stały link Zoom per kursant (zoom_meeting_*) należał do starej grupy, więc zostaje domyślny pusty.
                $cols = ['hourly_rate', 'hourly_rate_online', 'billing_model', 'billing_amount', 'pay_account', 'pay_title', 'pay_due_days'];
                $row = ['course_id' => $to, 'client_id' => $cid, 'start_date' => $t['start_date'], 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')];
                foreach ($cols as $c) if (array_key_exists($c, $src) && $src[$c] !== null) $row[$c] = $src[$c];
                db_insert('k30_ti_enrollments', $row);
            }
        }
        // Lista obecności przyszłych lekcji nowej grupy (od startu), jak przy zapisie
        foreach (db_all("SELECT id, COALESCE(async_client_id,0) AS ac FROM k30_ti_sessions WHERE course_id = ? AND lesson_date >= ?
                           AND status IN ('planned','reserved')", [$to, $t['start_date']]) as $s) {
            if ((int)$s['ac'] && (int)$s['ac'] !== $cid) continue;
            if (!db_one("SELECT 1 FROM k30_ti_attendance WHERE session_id = ? AND client_id = ?", [(int)$s['id'], $cid])) {
                db_insert('k30_ti_attendance', ['session_id' => (int)$s['id'], 'client_id' => $cid, 'attended' => 0]);
            }
        }
        db()->prepare("UPDATE k30_ti_enrollment_transfers SET status = 'done', error = '', executed_at = datetime('now') WHERE id = ?")->execute([$transferId]);
    }

    private static function copyTerms(int $enrId, array $src, string $start): void
    {
        db()->prepare("UPDATE k30_ti_enrollments SET status = 'active', start_date = ?, end_date = NULL, hourly_rate = ?, hourly_rate_online = ?,
                              billing_model = ?, billing_amount = ?, pay_account = ?, pay_title = ?, pay_due_days = ? WHERE id = ?")
           ->execute([$start, $src['hourly_rate'] ?? 0, $src['hourly_rate_online'] ?? 0, $src['billing_model'] ?? 0, $src['billing_amount'] ?? 0,
                      $src['pay_account'] ?? '', $src['pay_title'] ?? '', $src['pay_due_days'] ?? null, $enrId]);
    }

    /**
     * Kopiuje zajęcia grupy źródłowej od daty startu (bez odwołanych i roboczych) do grupy docelowej jako zaplanowane.
     * Pomija terminy, które grupa docelowa już ma (ta sama data i godzina rozpoczęcia).
     */
    public static function copyLessons(int $from, int $to, string $startDate, int $by): int
    {
        $n = 0;
        $rows = db_all("SELECT * FROM k30_ti_sessions WHERE course_id = ? AND lesson_date >= ? AND status NOT IN ('cancelled','draft')
                         ORDER BY lesson_date, time_from", [$from, $startDate]);
        foreach ($rows as $s) {
            if (db_one("SELECT 1 FROM k30_ti_sessions WHERE course_id = ? AND lesson_date = ? AND time_from = ? AND status <> 'cancelled'",
                       [$to, $s['lesson_date'], $s['time_from']])) continue;
            $keep = ['lesson_date', 'time_from', 'time_to', 'duration_min', 'topic', 'has_homework', 'self_prep_remote', 'room_id', 'mode', 'block_type',
                     'lesson_method', 'date_flag', 'subject_type_id', 'async_kind', 'async_scope'];
            $row = ['course_id' => $to, 'status' => 'planned', 'notes' => '', 'created_by' => $by ?: null, 'created_at' => date('Y-m-d H:i:s')];
            foreach ($keep as $c) if (array_key_exists($c, $s)) $row[$c] = $s[$c];
            if (($s['lesson_method'] ?? '') === 'zdalna_inne') $row['meeting_url'] = (string)($s['meeting_url'] ?? '');
            db_insert('k30_ti_sessions', $row);
            $n++;
        }
        return $n;
    }

    /** Zaplanowane przeniesienia na dziś i wcześniej (cron). Każde w osobnej transakcji. */
    public static function runScheduled(bool $dry = false): array
    {
        self::migrate();
        $out = ['done' => 0, 'failed' => 0, 'items' => []];
        foreach (db_all("SELECT t.*, cl.name FROM k30_ti_enrollment_transfers t LEFT JOIN k30_clients cl ON cl.id = t.client_id
                          WHERE t.status = 'scheduled' AND t.start_date <= ? ORDER BY t.id", [date('Y-m-d')]) as $t) {
            $out['items'][] = $t['name'] . ' #' . $t['from_course_id'] . ' → #' . $t['to_course_id'];
            if ($dry) continue;
            $pdo = db(); $pdo->beginTransaction();
            try {
                self::apply((int)$t['id']);
                $pdo->commit(); $out['done']++;
            } catch (\Throwable $e) {
                $pdo->rollBack(); $out['failed']++;
                db()->prepare("UPDATE k30_ti_enrollment_transfers SET status = 'failed', error = ? WHERE id = ?")->execute([mb_substr($e->getMessage(), 0, 300), (int)$t['id']]);
            }
        }
        return $out;
    }

    /** Anulowanie zaplanowanego przeniesienia (przed datą startu). */
    public static function cancelScheduled(int $id, int $by, string $byName): bool
    {
        self::migrate();
        $t = db_one("SELECT * FROM k30_ti_enrollment_transfers WHERE id = ? AND status = 'scheduled'", [$id]);
        if (!$t) return false;
        db()->prepare("UPDATE k30_ti_enrollment_transfers SET status = 'cancelled', executed_at = datetime('now') WHERE id = ?")->execute([$id]);
        $nm = db_one("SELECT name FROM k30_clients WHERE id = ?", [(int)$t['client_id']])['name'] ?? '';
        ti_course_log((int)$t['from_course_id'], 'transfer_out', 'Anulowano zaplanowane przeniesienie: ' . $nm . '.', $by, $byName);
        return true;
    }

    public static function batchRows(string $batch): array
    {
        self::migrate();
        return db_all("SELECT t.*, cl.name, cl.email, cl.phone, fc.name AS from_name, tc.name AS to_name
                         FROM k30_ti_enrollment_transfers t
                         JOIN k30_clients cl ON cl.id = t.client_id
                         JOIN k30_ti_courses fc ON fc.id = t.from_course_id
                         JOIN k30_ti_courses tc ON tc.id = t.to_course_id
                        WHERE t.batch = ? ORDER BY cl.name", [$batch]);
    }

    public static function recent(int $limit = 30): array
    {
        self::migrate();
        return db_all("SELECT t.*, cl.name, fc.name AS from_name, tc.name AS to_name
                         FROM k30_ti_enrollment_transfers t
                         JOIN k30_clients cl ON cl.id = t.client_id
                         JOIN k30_ti_courses fc ON fc.id = t.from_course_id
                         JOIN k30_ti_courses tc ON tc.id = t.to_course_id
                        ORDER BY t.id DESC LIMIT " . max(1, $limit));
    }

    // ── Powiadomienia ───────────────────────────────────────────────────────

    /** Wysyłka powiadomień dla partii (e-mail i/lub SMS do uczestnika oraz opiekuna niepełnoletniego). */
    public static function notify(string $batch, bool $mail, bool $sms): array
    {
        $out = ['mail' => 0, 'sms' => 0, 'skipped' => 0];
        if (!function_exists('mail_queue_add')) require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        if ($sms && !function_exists('sms_send')) require_once dirname(__DIR__, 3) . '/includes/sms.php';
        foreach (self::batchRows($batch) as $t) {
            if (!in_array($t['status'], ['done', 'scheduled'], true) || !empty($t['notified_at'])) { $out['skipped']++; continue; }
            $acc = db_one("SELECT COALESCE(is_minor,0) AS is_minor, COALESCE(guardian_email,'') AS ge, COALESCE(guardian_phone,'') AS gp
                             FROM k30_ti_student_accounts WHERE client_id = ? AND is_active = 1", [(int)$t['client_id']]) ?: ['is_minor' => 0, 'ge' => '', 'gp' => ''];
            $to = [];
            if (filter_var(trim((string)$t['email']), FILTER_VALIDATE_EMAIL)) $to[] = [trim((string)$t['email']), (string)$t['name'], 'Pani/Pan', trim((string)$t['phone'])];
            if ((int)$acc['is_minor']) $to[] = [trim((string)$acc['ge']), '', 'Państwa dziecko, ' . $t['name'] . ',', trim((string)$acc['gp'])];
            $sent = false;
            foreach ($to as [$em, $nm, $who, $ph]) {
                $whoTxt = $who === 'Pani/Pan' ? 'uczestniczy Pani/Pan' : $who . ' uczestniczy';
                if ($mail && filter_var($em, FILTER_VALIDATE_EMAIL)) {
                    $html = '<p>Dzień dobry,</p><p>od ' . h(self::d((string)$t['start_date'])) . ' ' . h($whoTxt) . ' w zajęciach w grupie <strong>' . h($t['to_name'])
                          . '</strong> zamiast w grupie ' . h($t['from_name']) . '.</p>'
                          . '<p>Dotychczasowe ustalenia, w tym stawki i sposób rozliczania, zostają bez zmian. Frekwencja, oceny i rozliczenia z poprzedniej grupy zostają w jej historii.</p>'
                          . '<p>Aktualny plan zajęć jest w panelu uczestnika.</p><p>Pozdrawiamy<br>Zespół dydaktyczny FEER</p>';
                    mail_queue_add($em, $nm, 'Zmiana grupy: ' . $t['to_name'], $html, strip_tags(str_replace(['</p>', '<br>'], ["\n\n", "\n"], $html)),
                                   'ti_transfer', (int)$t['id']);
                    $out['mail']++; $sent = true;
                }
                if ($sms && $ph !== '' && function_exists('sms_send')) {
                    try { sms_send($ph, 'FEER: od ' . self::d((string)$t['start_date']) . ' ' . $whoTxt . ' w grupie ' . $t['to_name'] . ' (zamiast ' . $t['from_name'] . '). Ustalenia bez zmian, plan w panelu uczestnika.', 'ti_transfer'); $out['sms']++; $sent = true; }
                    catch (\Throwable $e) {}
                }
            }
            if ($sent) db()->prepare("UPDATE k30_ti_enrollment_transfers SET notified_at = datetime('now') WHERE id = ?")->execute([(int)$t['id']]);
            else $out['skipped']++;
        }
        return $out;
    }

    public static function d(string $ymd): string
    {
        $ts = strtotime($ymd);
        return $ts ? date('d.m.Y', $ts) : $ymd;
    }
}
