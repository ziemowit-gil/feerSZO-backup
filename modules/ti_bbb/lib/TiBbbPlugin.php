<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/lib/TiBbbPlugin.php — dane SZO dla wtyczki BBB „FeerLekcja” (docker/bbb/plugins/lekcja).
 *
 * SZO przy wejściu (/join, TiBbb::joinRedirect) dokłada osobie dwa podpisane adresy jako userdata-*:
 *  • feer_room  — wszyscy: grupa, dzisiejsza lekcja, materiały (pliki przez podpisane linki),
 *  • feer_staff — tylko moderatorzy: testy grupy z pytaniami zamkniętymi i adres zapisu wyników.
 * BBB zapisuje je w user_metadata, a wtyczka czyta tylko własne i pobiera dane wprost z SZO (CORS z hosta BBB).
 * Serwer BBB 4.0.7 nie obsługuje remoteDataSources (brak plugin-server, /api/plugin/ zwraca stronę klienta).
 * Podpis = HMAC-SHA256 z sekretu BBB (ti_bbb_secret). Wyniki quizu wtyczka moderatora wysyła POST-em (CORS z hosta BBB).
 */
require_once __DIR__ . '/TiBbb.php';

final class TiBbbPlugin
{
    private const FILE_TTL = 43200;

    public static function endpoint(): string
    {
        return rtrim((string)APP_URL, '/') . '/api/internal/ti_bbb_plugin.php';
    }

    private static function key(): string
    {
        $s = TiBbb::settings()['secret'];
        if ($s === '') throw new RuntimeException('Brak sekretu BBB.');
        return $s;
    }

    public static function sign(string $data): string
    {
        return hash_hmac('sha256', $data, self::key());
    }

    public static function check(string $data, string $sig): bool
    {
        return $sig !== '' && hash_equals(self::sign($data), $sig);
    }

    /** Parametry meta_ do /create pokoju grupy. */
    /** Parametry wejścia (userdata-*): adresy danych SZO dla wtyczki FeerLekcja, testy tylko dla prowadzącego. Widzi je tylko dana osoba. */
    public static function joinData(array $course, bool $moderator): array
    {
        $cid = (int)$course['id'];
        $u = fn(string $a) => self::endpoint() . '?a=' . $a . '&c=' . $cid . '&s=' . self::sign($a . ':' . $cid);
        $d = ['userdata-feer_room' => $u('room')];
        if ($moderator) $d['userdata-feer_staff'] = $u('staff');
        return $d;
    }

    public static function bbbOrigin(): string
    {
        $p = parse_url(TiBbb::settings()['url']);
        return isset($p['scheme'], $p['host']) ? $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : '';
    }

    private static function todaySession(int $courseId): ?array
    {
        return db_one(
            "SELECT * FROM k30_ti_sessions WHERE course_id=? AND lesson_date=date('now','localtime') AND status<>'cancelled' ORDER BY time_from LIMIT 1",
            [$courseId]
        );
    }

    public static function room(int $courseId): array
    {
        $c = db_one("SELECT id, name FROM k30_ti_courses WHERE id=?", [$courseId]);
        if (!$c) return ['ok' => false];
        $s = self::todaySession($courseId);
        $rows = db_all(
            "SELECT m.*, s.lesson_date AS session_date FROM k30_ti_materials m LEFT JOIN k30_ti_sessions s ON s.id=m.session_id
             WHERE m.course_id=? AND m.is_active=1 ORDER BY COALESCE(s.lesson_date,'') DESC, m.id DESC",
            [$courseId]
        );
        $exp = time() + self::FILE_TTL;
        $items = [];
        foreach ($rows as $m) {
            if (!k30_ti_is_available($m['open_at'] ?? null, $m['close_at'] ?? null)) continue;
            $file = '';
            if ((string)$m['attach_path'] !== '') {
                $id = (int)$m['id'];
                $file = self::endpoint() . "?a=file&m=$id&e=$exp&s=" . self::sign("file:$id:$exp");
            }
            $items[] = [
                'id'      => (int)$m['id'],
                'title'   => (string)$m['title'],
                'type'    => (string)$m['type'],
                'desc'    => mb_substr(trim(strip_tags((string)$m['description'])), 0, 300),
                'url'     => preg_match('~^https?://~i', (string)$m['url']) ? (string)$m['url'] : '',
                'file'    => $file,
                'fileName'=> (string)$m['attach_name'],
                'lesson'  => $s && (int)$m['session_id'] === (int)$s['id'],
                'date'    => (string)($m['session_date'] ?? ''),
            ];
        }
        return [
            'ok' => true,
            'course' => (string)$c['name'],
            'lesson' => $s ? ['id' => (int)$s['id'], 'date' => (string)$s['lesson_date'], 'from' => (string)$s['time_from'], 'topic' => (string)($s['topic'] ?? '')] : null,
            'materials' => $items,
        ];
    }

    public static function staff(int $courseId): array
    {
        $tests = [];
        foreach (k30_ti_tests_list($courseId) as $t) {
            $qs = [];
            foreach (k30_ti_test_questions((int)$t['id']) as $q) {
                if (!in_array($q['type'], ['single', 'multi'], true)) continue;
                $opts = array_map(fn($o) => ['id' => (int)$o['id'], 'label' => (string)$o['label'], 'correct' => (int)$o['is_correct'] === 1], k30_ti_test_options((int)$q['id']));
                if (count($opts) < 2) continue;
                $qs[] = ['id' => (int)$q['id'], 'type' => (string)$q['type'], 'prompt' => trim(strip_tags((string)$q['prompt'])), 'points' => (float)$q['points'], 'options' => $opts];
            }
            if ($qs) $tests[] = ['id' => (int)$t['id'], 'title' => (string)$t['title'], 'questions' => $qs];
        }
        $exp = time() + self::FILE_TTL;
        return [
            'ok' => true,
            'tests' => $tests,
            'save' => self::endpoint() . "?a=results&c=$courseId&e=$exp&s=" . self::sign("results:$courseId:$exp"),
        ];
    }

    /**
     * Zapis wyników quizu: jedno podejście na kursanta, tylko z zadanych pytań (drawn_ids), ocena jak w teście SZO.
     * $answers: [{question_id, responses: [{ext_id, option_ids:[…]}]}]. Zwraca liczniki.
     */
    public static function saveResults(int $courseId, int $testId, array $answers): array
    {
        $test = k30_ti_test_get($testId);
        if (!$test || (int)$test['course_id'] !== $courseId) throw new DomainException('Test nie należy do grupy.');
        $valid = [];
        foreach (k30_ti_test_questions($testId) as $q) if (in_array($q['type'], ['single', 'multi'], true)) $valid[(int)$q['id']] = true;
        $enrolled = array_flip(array_map('intval', array_column(db_all("SELECT client_id FROM k30_ti_enrollments WHERE course_id=? AND status='active'", [$courseId]), 'client_id')));

        $asked = []; $per = []; $unknown = 0;
        foreach ($answers as $a) {
            $qid = (int)($a['question_id'] ?? 0);
            if (!isset($valid[$qid])) continue;
            $asked[$qid] = true;
            foreach ((array)($a['responses'] ?? []) as $r) {
                if (!preg_match('/^k30c-(\d+)$/', (string)($r['ext_id'] ?? ''), $m) || !isset($enrolled[(int)$m[1]])) { $unknown++; continue; }
                $per[(int)$m[1]][$qid] = ['option_ids' => array_map('intval', (array)($r['option_ids'] ?? []))];
            }
        }
        if (!$asked) throw new DomainException('Brak zadanych pytań z tego testu.');
        $ids = array_keys($asked);
        $saved = 0;
        $label = 'BBB ' . date('Y-m-d H:i');
        foreach ($per as $clientId => $ans) {
            $aid = db_insert('k30_ti_test_attempts', [
                'test_id' => $testId, 'client_id' => $clientId, 'status' => 'in_progress',
                'max_score' => k30_ti_test_max_score($testId, $ids), 'drawn_ids' => json_encode($ids), 'attempt_label' => $label,
            ]);
            k30_ti_test_submit((int)$aid, $ans);
            $saved++;
        }
        return ['saved' => $saved, 'unknown' => $unknown, 'questions' => count($ids)];
    }

    public static function sendFile(int $materialId): void
    {
        $m = db_one("SELECT * FROM k30_ti_materials WHERE id=? AND is_active=1", [$materialId]);
        if (!$m || (string)$m['attach_path'] === '' || !k30_ti_is_available($m['open_at'] ?? null, $m['close_at'] ?? null)) {
            http_response_code(404);
            exit('Plik nie istnieje.');
        }
        k30_ti_homework_send_file((string)$m['attach_path'], (string)$m['attach_name']);
    }
}
