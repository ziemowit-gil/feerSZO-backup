<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/lib/TiBbbPresence.php — obecność na zajęciach BBB.
 *
 * Agent CRON (cron/ti_bbb_presence.php, co minutę) czyta trwające pokoje grup TI (getMeetings) i dopisuje każdemu
 * uczestnikowi minutę w k30_ti_bbb_presence. Kursant zalogowany w panelu kursanta wchodzi z userID „k30c-{client_id}”,
 * pozostali są dopasowywani po imieniu i nazwisku do listy grupy. Lista obecności pokazuje to jako podpowiedź:
 * prowadzący sam zaznacza i zapisuje obecność.
 */
require_once __DIR__ . '/TiBbb.php';

final class TiBbbPresence
{
    /** Okno dopasowania pokoju do lekcji: od 30 min przed początkiem do 60 min po końcu. */
    private const BEFORE = 1800;
    private const AFTER  = 3600;

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        TiBbb::migrate();
        db()->exec("CREATE TABLE IF NOT EXISTS k30_ti_bbb_presence (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id   INTEGER NOT NULL,
            session_id  INTEGER,
            day         TEXT    NOT NULL,
            user_key    TEXT    NOT NULL,
            full_name   TEXT    NOT NULL DEFAULT '',
            client_id   INTEGER,
            role        TEXT    NOT NULL DEFAULT 'VIEWER',
            first_seen  TEXT    NOT NULL,
            last_seen   TEXT    NOT NULL,
            minutes     INTEGER NOT NULL DEFAULT 1,
            UNIQUE(course_id, day, user_key)
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_ti_bbb_presence_ses ON k30_ti_bbb_presence(session_id)");
    }

    public static function normName(string $s): string
    {
        $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
        if (class_exists('Normalizer')) $s = (string)Normalizer::normalize(strtr($s, ['ł' => 'l', 'ø' => 'o', 'ß' => 'ss', 'đ' => 'd']), Normalizer::FORM_D);
        else $s = strtr($s, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
        $s = preg_replace('/\p{Mn}+/u', '', $s);
        $parts = array_filter(explode(' ', preg_replace('/[^a-z0-9 ]/', '', $s)));
        sort($parts);
        return implode(' ', $parts);
    }

    /** Lekcja grupy trwająca teraz (z zapasem), najbliższa godzinie rozpoczęcia; null gdy brak. */
    public static function currentSession(int $courseId, ?int $now = null): ?array
    {
        $now ??= time();
        $best = null; $bestD = PHP_INT_MAX;
        foreach (db_all("SELECT id, lesson_date, time_from, time_to FROM k30_ti_sessions
                         WHERE course_id=? AND lesson_date=? AND status NOT LIKE 'cancel%'", [$courseId, date('Y-m-d', $now)]) as $s) {
            $from = strtotime($s['lesson_date'] . ' ' . substr((string)$s['time_from'], 0, 5));
            $to   = strtotime($s['lesson_date'] . ' ' . substr((string)($s['time_to'] ?: $s['time_from']), 0, 5));
            if ($from === false || $to === false) continue;
            if ($now < $from - self::BEFORE || $now > $to + self::AFTER) continue;
            $d = abs($now - $from);
            if ($d < $bestD) { $best = $s; $bestD = $d; }
        }
        return $best;
    }

    /** Kursanci grupy: [client_id => name] i indeks znormalizowanych nazw [norm => client_id] (tylko jednoznaczne). */
    private static function roster(int $courseId): array
    {
        $ids = []; $byName = []; $dup = [];
        foreach (db_all("SELECT cl.id, cl.name FROM k30_ti_enrollments e JOIN k30_clients cl ON cl.id=e.client_id
                         WHERE e.course_id=? AND e.status='active'", [$courseId]) as $r) {
            $ids[(int)$r['id']] = (string)$r['name'];
            $n = self::normName((string)$r['name']);
            if ($n === '') continue;
            if (isset($byName[$n])) $dup[$n] = true;
            $byName[$n] = (int)$r['id'];
        }
        return [$ids, array_diff_key($byName, $dup)];
    }

    /** Jeden przebieg: zapis obecności z trwających pokoi grup TI ($meetings: wynik BbbClient::meetings(), domyślnie z serwera). Zwraca liczbę uczestników. */
    public static function collect(?array $meetings = null): int
    {
        if (!TiBbb::enabled()) return 0;
        self::migrate();
        $meetings ??= TiBbb::client()->meetings();
        $now = time();
        $ts = date('Y-m-d H:i:s', $now);
        $n = 0;
        $upd = db()->prepare("UPDATE k30_ti_bbb_presence SET last_seen=?, minutes=minutes+1, full_name=?,
                                  client_id=COALESCE(client_id, ?), session_id=COALESCE(session_id, ?), role=?
                              WHERE course_id=? AND day=? AND user_key=? AND last_seen<=?");
        $ins = db()->prepare("INSERT OR IGNORE INTO k30_ti_bbb_presence (course_id, session_id, day, user_key, full_name, client_id, role, first_seen, last_seen)
                              VALUES (?,?,?,?,?,?,?,?,?)");
        foreach ($meetings as $m) {
            if (!$m['running'] || !$m['attendees'] || !str_starts_with($m['meetingID'], 'szo-ti-')) continue;
            $c = db_one("SELECT id FROM k30_ti_courses WHERE bbb_meeting_id=?", [$m['meetingID']]);
            if (!$c) continue;
            $cid = (int)$c['id'];
            $ses = self::currentSession($cid, $now);
            $sid = $ses ? (int)$ses['id'] : null;
            [$ids, $byName] = self::roster($cid);
            foreach ($m['attendees'] as $a) {
                $client = null;
                if (preg_match('/^k30c-(\d+)$/', $a['userID'], $mm) && isset($ids[(int)$mm[1]])) $client = (int)$mm[1];
                $norm = self::normName($a['fullName']);
                if ($client === null && $a['role'] !== 'MODERATOR') $client = $byName[$norm] ?? null;
                $key = $a['userID'] !== '' ? 'id:' . mb_substr($a['userID'], 0, 80) : 'name:' . $norm;
                if ($key === 'name:') continue;
                $upd->execute([$ts, mb_substr($a['fullName'], 0, 120), $client, $sid, $a['role'], $cid, date('Y-m-d', $now), $key, date('Y-m-d H:i:s', $now - 30)]);
                if ($upd->rowCount() === 0) {
                    $ins->execute([$cid, $sid, date('Y-m-d', $now), $key, mb_substr($a['fullName'], 0, 120), $client, $a['role'], $ts, $ts]);
                }
                $n++;
            }
        }
        return $n;
    }

    /**
     * Podpowiedź dla listy obecności lekcji: ['clients' => [client_id => minuty], 'others' => [['name','minutes','role']],
     * 'threshold' => minuty uznane za obecność (połowa lekcji, co najmniej 5), 'any' => czy są dane z BBB].
     */
    public static function forSession(int $sessionId): array
    {
        self::migrate();
        $s = db_one("SELECT lesson_date, time_from, time_to FROM k30_ti_sessions WHERE id=?", [$sessionId]);
        $len = 0;
        if ($s && $s['time_from'] && $s['time_to']) {
            $len = (int)((strtotime($s['lesson_date'] . ' ' . substr((string)$s['time_to'], 0, 5)) - strtotime($s['lesson_date'] . ' ' . substr((string)$s['time_from'], 0, 5))) / 60);
        }
        $out = ['clients' => [], 'others' => [], 'threshold' => max(5, (int)floor(max(0, $len) / 2)), 'any' => false];
        foreach (db_all("SELECT client_id, full_name, role, minutes FROM k30_ti_bbb_presence WHERE session_id=? ORDER BY full_name", [$sessionId]) as $r) {
            $out['any'] = true;
            if ($r['client_id'] !== null) {
                $out['clients'][(int)$r['client_id']] = ($out['clients'][(int)$r['client_id']] ?? 0) + (int)$r['minutes'];
            } else {
                $out['others'][] = ['name' => (string)$r['full_name'], 'minutes' => (int)$r['minutes'], 'role' => (string)$r['role']];
            }
        }
        return $out;
    }

    /** Sprzątanie: dane obecności BBB starsze niż rok. */
    public static function purge(): void
    {
        self::migrate();
        db()->prepare("DELETE FROM k30_ti_bbb_presence WHERE day < ?")->execute([date('Y-m-d', strtotime('-365 days'))]);
    }
}
