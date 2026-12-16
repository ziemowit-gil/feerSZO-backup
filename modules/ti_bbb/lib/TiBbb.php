<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/lib/TiBbb.php — BigBlueButton jako druga platforma zajęć online TI (obok Zooma).
 *
 * Model:
 *  • lekcja: lesson_method = 'zdalna_bbb' (obok zdalna_zoom / zdalna_inne), meeting_url = link wejścia BBB grupy;
 *  • grupa: k30_ti_courses.online_platform = 'zoom' | 'bbb'; stały pokój BBB grupy (bbb_meeting_id + bbb_join_key);
 *    przy przejściu grupy na BBB jej link Zoom trafia do zoom_join_url, a default_meeting_url dostaje link BBB;
 *  • link BBB to strona wejścia SZO (karty30/ti/bbb.php?_route=/wejdz/{klucz}) — pokazuje się wszędzie tam, gdzie dziś
 *    link Zooma (panel kursanta, plan, wiadomości, iCal); prowadzący wchodzi jako moderator z panelu (/prowadz/{klucz});
 *  • konwersja Zoom ↔ BBB (jedna lekcja albo cała grupa, przyszłe zajęcia) zapisuje ślad w k30_ti_platform_changes,
 *    dzięki czemu powrót na Zoom przywraca poprzedni link lekcji.
 */
require_once __DIR__ . '/BbbClient.php';

final class TiBbb
{
    public const METHOD   = 'zdalna_bbb';
    public const PLATFORM = ['zoom' => 'Zoom', 'bbb' => 'BigBlueButton'];
    private const DONE_STATUSES = ['cancelled', 'held', 'remote_material'];

    // ── Schemat ──────────────────────────────────────────────────────────────

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $cols = array_column(db_all("PRAGMA table_info(k30_ti_courses)"), 'name');
        foreach ([
            'online_platform'  => "TEXT NOT NULL DEFAULT 'zoom'",
            'bbb_meeting_id'   => "TEXT NOT NULL DEFAULT ''",
            'bbb_join_key'     => "TEXT NOT NULL DEFAULT ''",
            'bbb_attendee_pw'  => "TEXT NOT NULL DEFAULT ''",
            'bbb_moderator_pw' => "TEXT NOT NULL DEFAULT ''",
            'zoom_join_url'    => "TEXT NOT NULL DEFAULT ''",
        ] as $c => $def) {
            if (!in_array($c, $cols, true)) db()->exec("ALTER TABLE k30_ti_courses ADD COLUMN $c $def");
        }
        db()->exec("CREATE TABLE IF NOT EXISTS k30_ti_platform_changes (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            batch       TEXT    NOT NULL,
            scope       TEXT    NOT NULL DEFAULT 'lesson',
            course_id   INTEGER NOT NULL,
            session_id  INTEGER,
            old_method  TEXT    NOT NULL DEFAULT '',
            old_url     TEXT    NOT NULL DEFAULT '',
            new_method  TEXT    NOT NULL DEFAULT '',
            new_url     TEXT    NOT NULL DEFAULT '',
            notified    INTEGER NOT NULL DEFAULT 0,
            created_by  INTEGER,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_ti_platform_changes_ses ON k30_ti_platform_changes(session_id, id)");
        db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_ti_courses_bbb_key ON k30_ti_courses(bbb_join_key) WHERE bbb_join_key != ''");
    }

    // ── Ustawienia ───────────────────────────────────────────────────────────

    public static function settings(): array
    {
        $g = fn(string $k) => (string)(db_one("SELECT value FROM settings WHERE key_=?", [$k])['value'] ?? '');
        return ['enabled' => $g('ti_bbb_enabled') === '1', 'url' => $g('ti_bbb_url'), 'secret' => $g('ti_bbb_secret'), 'greenlight' => $g('ti_bbb_greenlight_url')];
    }

    public static function enabled(): bool
    {
        static $on = null;
        if ($on === null) { $s = self::settings(); $on = $s['enabled'] && $s['url'] !== '' && $s['secret'] !== ''; }
        return $on;
    }

    /** Zapis ustawień; pusty sekret = bez zmiany (pole sekretu nie wraca do formularza). */
    public static function saveSettings(bool $enabled, string $url, string $secret, ?string $greenlight = null): void
    {
        $url = trim($url);
        if ($greenlight !== null) {
            $greenlight = trim($greenlight);
            if ($greenlight !== '' && !preg_match('~^https://[^\s/$.?#].[^\s]*$~i', $greenlight)) {
                throw new InvalidArgumentException('Adres Greenlight musi zaczynać się od https://');
            }
            org_setting_set('ti_bbb_greenlight_url', $greenlight);
        }
        if ($url !== '' && !preg_match('~^https://[^\s/$.?#].[^\s]*$~i', $url)) {
            throw new InvalidArgumentException('Adres serwera BBB musi zaczynać się od https://');
        }
        org_setting_set('ti_bbb_url', $url);
        if (trim($secret) !== '') org_setting_set('ti_bbb_secret', trim($secret));
        if ($enabled && ($url === '' || self::settings()['secret'] === '')) {
            throw new InvalidArgumentException('Aby włączyć BBB, podaj adres serwera i sekret API.');
        }
        org_setting_set('ti_bbb_enabled', $enabled ? '1' : '0');
    }

    public static function client(?array $s = null): BbbClient
    {
        $s ??= self::settings();
        return new BbbClient($s['url'], $s['secret']);
    }

    // ── Pokój i linki ────────────────────────────────────────────────────────

    public static function joinLink(string $key): string
    {
        return rtrim((string)APP_URL, '/') . '/karty30/ti/bbb.php?_route=/wejdz/' . rawurlencode($key);
    }

    public static function staffJoinLink(string $key): string
    {
        return rtrim((string)APP_URL, '/') . '/karty30/ti/dydaktyk/bbb.php?_route=/prowadz/' . rawurlencode($key);
    }

    public static function isBbbLink(string $url): bool
    {
        return self::keyFromLink($url) !== '';
    }

    public static function keyFromLink(string $url): string
    {
        return preg_match('~/karty30/ti/(?:dydaktyk/)?bbb\.php\?_route=(?:/|%2F)(?:wejdz|prowadz)(?:/|%2F)([a-f0-9]{16,64})~i', $url, $m) ? strtolower($m[1]) : '';
    }

    /** Link dla panelu dydaktyka: link BBB kursanta zamieniony na wejście prowadzącego (moderator), inne bez zmian. */
    public static function staffLink(string $url): string
    {
        $k = self::keyFromLink($url);
        return $k !== '' ? self::staffJoinLink($k) : $url;
    }

    public static function course(int $courseId): ?array
    {
        self::migrate();
        return db_one("SELECT * FROM k30_ti_courses WHERE id=?", [$courseId]);
    }

    public static function courseByKey(string $key): ?array
    {
        self::migrate();
        if (!preg_match('/^[a-f0-9]{16,64}$/', $key)) return null;
        return db_one("SELECT * FROM k30_ti_courses WHERE bbb_join_key=?", [$key]);
    }

    /** Stały pokój BBB grupy — tworzy identyfikator, klucz linku i hasła przy pierwszym użyciu. Zwraca link wejścia. */
    public static function ensureRoom(int $courseId): string
    {
        $c = self::course($courseId);
        if (!$c) throw new DomainException('Nie znaleziono grupy.');
        if ((string)$c['bbb_join_key'] === '') {
            $key = bin2hex(random_bytes(12));
            db()->prepare("UPDATE k30_ti_courses SET bbb_meeting_id=?, bbb_join_key=?, bbb_attendee_pw=?, bbb_moderator_pw=? WHERE id=?")
                ->execute(['szo-ti-' . $courseId . '-' . bin2hex(random_bytes(6)), $key, bin2hex(random_bytes(6)), bin2hex(random_bytes(6)), $courseId]);
            return self::joinLink($key);
        }
        return self::joinLink((string)$c['bbb_join_key']);
    }

    /** Nazwa pokoju: przy jednym aktywnym uczestniku jego imię i nazwisko, inaczej nazwa wyświetlana albo nazwa grupy. */
    public static function roomName(array $course): string
    {
        $who = db_all(
            "SELECT k.name FROM k30_ti_enrollments e JOIN k30_clients k ON k.id=e.client_id WHERE e.course_id=? AND e.status='active' LIMIT 2",
            [(int)$course['id']]
        );
        if (count($who) === 1 && trim((string)$who[0]['name']) !== '') return trim((string)$who[0]['name']);
        $n = trim((string)($course['display_name'] ?? ''));
        return $n !== '' ? $n : (string)$course['name'];
    }

    /** Tworzy pokój na serwerze (idempotentnie) i zwraca adres dołączenia. */
    public static function joinRedirect(array $course, string $fullName, bool $moderator, string $userId = ''): string
    {
        $api = self::client();
        $org = defined('ORG_NAME') ? ORG_NAME : 'TI';
        require_once __DIR__ . '/TiBbbPlugin.php';
        $r = $api->create((string)$course['bbb_meeting_id'], [
            'name'        => mb_substr(self::roomName($course), 0, 200),
            'attendeePW'  => (string)$course['bbb_attendee_pw'],
            'moderatorPW' => (string)$course['bbb_moderator_pw'],
            'welcome'     => 'Witaj na zajęciach: ' . (string)$course['name'] . ' (' . $org . ').',
            'logoutURL'   => rtrim((string)APP_URL, '/') . '/karty30/ti/kursant/index.php',
            'record'      => false,
        ]);
        if (($r['returncode'] ?? '') !== 'SUCCESS') {
            throw new RuntimeException('BigBlueButton nie utworzył pokoju: ' . ($r['message'] ?? $r['messageKey'] ?? 'nieznany błąd'));
        }
        $pw = $moderator ? (string)$course['bbb_moderator_pw'] : (string)$course['bbb_attendee_pw'];
        return $api->joinUrl((string)$course['bbb_meeting_id'], $fullName, $moderator, $pw, $userId, TiBbbPlugin::joinData($course, $moderator));
    }

    // ── Platforma lekcji ─────────────────────────────────────────────────────

    /** 'zoom' | 'bbb' | '' (lekcja stacjonarna, „zdalna — inne” albo bez platformy). */
    public static function lessonPlatform(array $s, array $course): string
    {
        $m = (string)($s['lesson_method'] ?? '');
        if ($m === self::METHOD) return 'bbb';
        if ($m === 'zdalna_zoom') return 'zoom';
        if ($m === '' && (trim((string)($course['zoom_meeting_id'] ?? '')) !== '' || (!empty($course['is_online']) && ($course['online_platform'] ?? 'zoom') === 'zoom' && !self::isBbbLink((string)$course['default_meeting_url'])))) return 'zoom';
        if ($m === '' && !empty($course['is_online']) && ($course['online_platform'] ?? '') === 'bbb') return 'bbb';
        return '';
    }

    public static function platformLabel(string $p): string
    {
        return self::PLATFORM[$p] ?? 'brak';
    }

    /** Link Zoom grupy (także gdy grupa jest dziś na BBB — wtedy kopia z zoom_join_url). */
    public static function courseZoomUrl(array $c): string
    {
        $def = trim((string)$c['default_meeting_url']);
        if ($def !== '' && !self::isBbbLink($def)) return $def;
        return trim((string)($c['zoom_join_url'] ?? ''));
    }

    private static function isFuture(array $s): bool
    {
        $d = (string)$s['lesson_date'];
        if ($d === '') return false;
        if ($d > date('Y-m-d')) return true;
        return $d === date('Y-m-d') && substr((string)$s['time_from'], 0, 5) > date('H:i');
    }

    /** Ostatni link Zoom lekcji sprzed konwersji na BBB (ślad w k30_ti_platform_changes). */
    private static function previousZoomUrl(int $sessionId): ?string
    {
        $r = db_one("SELECT old_url FROM k30_ti_platform_changes WHERE session_id=? AND old_method='zdalna_zoom' AND new_method=? ORDER BY id DESC LIMIT 1", [$sessionId, self::METHOD]);
        return $r ? (string)$r['old_url'] : null;
    }

    // ── Konwersja: plan (podgląd) ────────────────────────────────────────────

    /**
     * Co się zmieni po konwersji. $sessionId = 0 → cała grupa (wszystkie przyszłe zajęcia online + platforma grupy).
     * Zwraca: course, target, scope, changes[] (sesja, stara/nowa metoda i link), skipped[] (sesja, powód),
     * zoomGenerate (link Zoom grupy zostanie wygenerowany przez API), error.
     */
    public static function plan(int $courseId, string $target, int $sessionId = 0): array
    {
        if (!isset(self::PLATFORM[$target])) throw new InvalidArgumentException('Nieznana platforma.');
        $c = self::course($courseId);
        if (!$c) throw new DomainException('Nie znaleziono grupy.');
        $out = ['course' => $c, 'target' => $target, 'scope' => $sessionId ? 'lesson' : 'group', 'changes' => [], 'skipped' => [],
                'zoomGenerate' => false, 'error' => '', 'newLink' => ''];

        if ($target === 'bbb' && !self::enabled()) { $out['error'] = 'BigBlueButton nie jest włączony — skonfiguruj go w Ustawieniach BBB.'; return $out; }

        $zoomUrl = self::courseZoomUrl($c);
        if ($target === 'zoom' && $zoomUrl === '') {
            require_once dirname(__DIR__, 3) . '/includes/zoom.php';
            if (zoom_enabled()) $out['zoomGenerate'] = true;
        }
        $out['newLink'] = $target === 'bbb'
            ? ((string)$c['bbb_join_key'] !== '' ? self::joinLink((string)$c['bbb_join_key']) : '')
            : $zoomUrl;

        $where = $sessionId ? 's.id=? AND s.course_id=?' : 's.course_id=?';
        $params = $sessionId ? [$sessionId, $courseId] : [$courseId];
        $rows = db_all("SELECT s.* FROM k30_ti_sessions s WHERE $where ORDER BY s.lesson_date, s.time_from", $params);
        if ($sessionId && !$rows) throw new DomainException('Nie znaleziono lekcji w tej grupie.');

        $hasEnrollLinks = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_enrollments WHERE course_id=? AND status='active' AND zoom_meeting_url!=''", [$courseId])['n'] ?? 0) > 0;
        foreach ($rows as $s) {
            $from = self::lessonPlatform($s, $c);
            if (in_array((string)$s['status'], self::DONE_STATUSES, true) || !self::isFuture($s)) {
                if ($sessionId) $out['skipped'][] = ['s' => $s, 'reason' => 'Lekcja już się odbyła, jest odwołana albo nie ma terminu.'];
                continue;
            }
            if ($from === '' || $from === $target) {
                if ($sessionId) $out['skipped'][] = ['s' => $s, 'reason' => $from === $target ? 'Lekcja już jest na tej platformie.' : 'Lekcja nie jest zajęciami online na Zoomie ani BBB.'];
                continue;
            }
            if ($target === 'zoom') {
                $prev = self::previousZoomUrl((int)$s['id']);
                $url = $prev !== null && $prev !== '' ? $prev : $zoomUrl;
                if ($url === '' && !$out['zoomGenerate'] && !$hasEnrollLinks) {
                    $out['skipped'][] = ['s' => $s, 'reason' => 'Grupa nie ma linku Zoom, a integracja Zoom jest wyłączona.'];
                    continue;
                }
                $zc = ti_zoom_slot_check($courseId, 'zdalna_zoom', (string)$s['lesson_date'], (string)$s['time_from'], (string)$s['time_to'], (int)$s['id']);
                if (empty($zc['ok'])) {
                    $out['skipped'][] = ['s' => $s, 'reason' => (string)($zc['reason'] ?: 'Konto Zoom jest w tym czasie zajęte.')];
                    continue;
                }
                $out['changes'][] = ['s' => $s, 'from' => $from, 'old_method' => (string)$s['lesson_method'], 'old_url' => (string)$s['meeting_url'],
                                     'new_method' => 'zdalna_zoom', 'new_url' => $url, 'restored' => $prev !== null && $prev !== ''];
            } else {
                $out['changes'][] = ['s' => $s, 'from' => $from, 'old_method' => (string)$s['lesson_method'], 'old_url' => (string)$s['meeting_url'],
                                     'new_method' => self::METHOD, 'new_url' => '', 'restored' => false];
            }
        }
        return $out;
    }

    // ── Konwersja: wykonanie ─────────────────────────────────────────────────

    /** Wykonuje plan (liczony na nowo po potwierdzeniu). Zwraca plan uzupełniony o batch, newLink i liczbę zmian. */
    public static function apply(int $courseId, string $target, int $sessionId, int $uid, string $byName): array
    {
        $plan = self::plan($courseId, $target, $sessionId);
        if ($plan['error'] !== '') throw new DomainException($plan['error']);
        if (!$plan['changes'] && $plan['scope'] === 'lesson') throw new DomainException($plan['skipped'][0]['reason'] ?? 'Nic do zmiany.');
        $c = $plan['course'];
        $batch = date('YmdHis') . '-' . bin2hex(random_bytes(3));

        // Link docelowy
        if ($target === 'bbb') {
            $newLink = self::ensureRoom($courseId);
        } else {
            $newLink = self::courseZoomUrl($c);
            if ($newLink === '' && $plan['zoomGenerate']) $newLink = self::generateZoom($c, $uid);
        }
        $plan['newLink'] = $newLink;

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare("UPDATE k30_ti_sessions SET lesson_method=?, meeting_url=?, room_id=NULL WHERE id=?");
            $log = $pdo->prepare("INSERT INTO k30_ti_platform_changes (batch, scope, course_id, session_id, old_method, old_url, new_method, new_url, created_by)
                                  VALUES (?,?,?,?,?,?,?,?,?)");
            foreach ($plan['changes'] as $i => $ch) {
                $url = $target === 'bbb' ? $newLink : ($ch['new_url'] !== '' ? $ch['new_url'] : $newLink);
                $plan['changes'][$i]['new_url'] = $url;
                $upd->execute([$ch['new_method'], $url, (int)$ch['s']['id']]);
                $log->execute([$batch, $plan['scope'], $courseId, (int)$ch['s']['id'], $ch['old_method'], $ch['old_url'], $ch['new_method'], $url, $uid ?: null]);
            }
            if ($plan['scope'] === 'group') {
                $def = (string)$c['default_meeting_url'];
                if ($target === 'bbb') {
                    $zoomKeep = self::courseZoomUrl($c);
                    $pdo->prepare("UPDATE k30_ti_courses SET online_platform='bbb', zoom_join_url=?, default_meeting_url=? WHERE id=?")
                        ->execute([$zoomKeep, $newLink, $courseId]);
                } else {
                    $pdo->prepare("UPDATE k30_ti_courses SET online_platform='zoom', default_meeting_url=? WHERE id=?")
                        ->execute([$newLink, $courseId]);
                }
                $log->execute([$batch, 'group', $courseId, null, (string)($c['online_platform'] ?? 'zoom'), $def, $target, $newLink, $uid ?: null]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $n = count($plan['changes']);
        ti_course_log($courseId, 'platform',
            ($plan['scope'] === 'group' ? 'Grupa przeniesiona na ' : 'Lekcja przeniesiona na ') . self::platformLabel($target)
            . ($plan['scope'] === 'group' ? " (zajęcia: $n" . ($plan['skipped'] ? ', pominięte: ' . count($plan['skipped']) : '') . ')' : ''), $uid, $byName);
        $plan['batch'] = $batch;
        return $plan;
    }

    /** Nowy stały link Zoom grupy przez API (jak „Wygeneruj link Zoom” w karcie grupy). */
    private static function generateZoom(array $c, int $uid): string
    {
        require_once dirname(__DIR__, 3) . '/includes/zoom.php';
        $api = new ZoomAPI();
        try {
            $m = $api->create_meeting((string)$c['name'], 'Zajęcia TI — stały link grupy', k30_ti_course_zoom_alt_hosts((int)$c['id']));
        } catch (\RuntimeException $e) {
            $api->log('create', '', 'error', $e->getMessage(), (int)$c['id'], $uid);
            throw new DomainException('Nie udało się wygenerować linku Zoom: ' . $e->getMessage());
        }
        $api->log('create', (string)$m['meeting_id'], 'ok', 'konwersja BBB → Zoom', (int)$c['id'], $uid);
        db()->prepare("UPDATE k30_ti_courses SET zoom_meeting_id=?, zoom_join_url=? WHERE id=?")->execute([$m['meeting_id'], $m['join_url'], (int)$c['id']]);
        return (string)$m['join_url'];
    }

    // ── Powiadomienia ────────────────────────────────────────────────────────

    /**
     * Adresaci: aktywni kursanci grupy, opiekunowie małoletnich (jak w dotychczasowych powiadomieniach TI) i prowadzący
     * (prowadzący grupy + prowadzący zmienionych lekcji). Jeden wpis na adres.
     */
    public static function recipients(int $courseId, array $sessionIds = []): array
    {
        $out = [];
        $add = function (string $email, string $name, string $role, string $student = '') use (&$out) {
            $email = trim($email);
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || isset($out[strtolower($email)])) return;
            $out[strtolower($email)] = ['email' => $email, 'name' => $name, 'role' => $role, 'student' => $student];
        };
        foreach (db_all(
            "SELECT cl.name, cl.email, a.is_minor, a.guardian_email, a.guardian_name
             FROM k30_ti_enrollments e
             JOIN k30_clients cl ON cl.id=e.client_id
             LEFT JOIN k30_ti_student_accounts a ON a.client_id=cl.id AND a.is_active=1
             WHERE e.course_id=? AND e.status='active'
             ORDER BY cl.name COLLATE NOCASE", [$courseId]) as $r) {
            $add((string)$r['email'], (string)$r['name'], 'kursant');
            if (!empty($r['is_minor'])) $add((string)$r['guardian_email'], (string)($r['guardian_name'] ?: ''), 'opiekun', (string)$r['name']);
        }
        $ids = [(int)(db_one("SELECT instructor_id FROM k30_ti_courses WHERE id=?", [$courseId])['instructor_id'] ?? 0)];
        if ($sessionIds) {
            $ph = implode(',', array_fill(0, count($sessionIds), '?'));
            foreach (db_all("SELECT DISTINCT instructor_id FROM k30_ti_sessions WHERE id IN ($ph) AND instructor_id IS NOT NULL", array_values($sessionIds)) as $r) $ids[] = (int)$r['instructor_id'];
        }
        foreach (array_unique(array_filter($ids)) as $iid) {
            $u = db_one("SELECT COALESCE(NULLIF(TRIM(first_name||' '||last_name),''), name) AS name, email FROM users WHERE id=?", [$iid]);
            if ($u) $add((string)$u['email'], (string)$u['name'], 'prowadzacy');
        }
        return array_values($out);
    }

    /** Treść maila (temat + HTML) dla jednego adresata — wg szkicu zaakceptowanego przez użytkownika. */
    public static function mail(array $plan, array $rcpt, string $byName): array
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'TI';
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $c = $plan['course'];
        $to = $plan['target'];
        $from = $to === 'bbb' ? 'zoom' : 'bbb';
        $grp = $e($c['name']);
        $first = $plan['changes'][0]['s'] ?? null;
        $since = $first ? date('d.m.Y', strtotime((string)$first['lesson_date'])) : date('d.m.Y');
        $list = '';
        foreach (array_slice($plan['changes'], 0, 10) as $ch) {
            $list .= '<li>' . $e(date('d.m.Y', strtotime((string)$ch['s']['lesson_date'])) . ', ' . substr((string)$ch['s']['time_from'], 0, 5) . '–' . substr((string)$ch['s']['time_to'], 0, 5)) . '</li>';
        }
        $more = count($plan['changes']) - 10;
        if ($more > 0) $list .= '<li>i jeszcze ' . $more . '</li>';
        $link = (string)$plan['newLink'];
        $role = $rcpt['role'];
        $subject = 'Zmiana platformy zajęć online: ' . $c['name'];

        if ($role === 'prowadzacy') {
            $html = '<p>Dzień dobry,</p>'
                  . '<p>zajęcia online grupy <strong>' . $grp . '</strong> od <strong>' . $since . '</strong> prowadzisz na platformie <strong>'
                  . $e(self::platformLabel($to)) . '</strong> (dotąd: ' . $e(self::platformLabel($from)) . '). Kursanci i opiekunowie dostali osobne powiadomienia.</p>'
                  . '<p>Zmiana dotyczy zajęć:</p><ul>' . $list . '</ul>';
            if ($to === 'bbb') {
                $staff = self::staffJoinLink(self::keyFromLink($link));
                $html .= '<p><strong>Jak rozpocząć zajęcia:</strong> <a href="' . $e($staff) . '">Rozpocznij zajęcia w BBB</a>. Po zalogowaniu do panelu dydaktyka wejdziesz do pokoju jako prowadzący (moderator). Kursanci dołączają z linku przy lekcji.</p>';
            } else {
                $html .= '<p><strong>Jak rozpocząć zajęcia:</strong> ' . ($link !== '' ? '<a href="' . $e($link) . '">' . $e($link) . '</a>' : 'link Zoom jest przy lekcji w panelu dydaktyka') . '.</p>';
            }
            $html .= '<p>Zmianę wprowadził(a): ' . $e($byName) . ', ' . date('d.m.Y H:i') . '.</p>';
        } else {
            $who = $role === 'opiekun' ? 'zajęcia online <strong>' . $e($rcpt['student']) . '</strong> w grupie' : 'zajęcia online w grupie';
            $html = '<p>Dzień dobry,</p>'
                  . '<p>' . $who . ' <strong>' . $grp . '</strong> od <strong>' . $since . '</strong> odbywają się na platformie <strong>'
                  . $e(self::platformLabel($to)) . '</strong> (dotąd: ' . $e(self::platformLabel($from)) . '). Terminy i godziny zajęć się nie zmieniają.</p>'
                  . '<p>Zmiana dotyczy zajęć:</p><ul>' . $list . '</ul>'
                  . '<p><strong>Jak dołączyć:</strong> ' . ($link !== '' ? '<a href="' . $e($link) . '">' . $e($link) . '</a>' : 'link jest przy lekcji w panelu kursanta') . '</p>';
            $html .= $to === 'bbb'
                ? '<p>Link otwiera zajęcia w przeglądarce, bez instalowania programu. Wpisz imię i nazwisko i kliknij „Dołącz”. Przeglądarka zapyta o dostęp do mikrofonu i kamery, zezwól na niego. Najlepiej działa w Chrome, Edge albo Firefoksie. Jeśli prowadzący jeszcze nie rozpoczął zajęć, zobaczysz informację, że trzeba chwilę poczekać.</p>'
                : '<p>Link otwiera spotkanie w aplikacji Zoom albo w przeglądarce.</p>';
            $html .= $role === 'opiekun'
                ? '<p>Ten sam link kursant znajdzie przy każdej lekcji w swoim panelu.</p>'
                : '<p>Ten sam link jest przy każdej lekcji w panelu kursanta.</p>';
        }
        $html .= '<p>Pozdrawiamy<br>' . $e($org) . '</p>';
        return ['subject' => $subject, 'html' => $html];
    }

    /** Wysyłka: osobny mail do każdej osoby (DLP kolejki nie łączy zewnętrznych adresatów). Zwraca liczbę zakolejkowanych. */
    public static function notify(array $plan, string $byName): int
    {
        if (!$plan['changes']) return 0;
        require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        $sids = array_map(fn($ch) => (int)$ch['s']['id'], $plan['changes']);
        $n = 0;
        foreach (self::recipients((int)$plan['course']['id'], $sids) as $r) {
            $m = self::mail($plan, $r, $byName);
            try {
                if (mail_queue_add($r['email'], $r['name'], $m['subject'], $m['html'], '', 'ti_platform_change', (int)$plan['course']['id'], '', false) > 0) $n++;
            } catch (\Throwable $e) { error_log('ti_bbb notify: ' . $e->getMessage()); }
        }
        if (!empty($plan['batch'])) db()->prepare("UPDATE k30_ti_platform_changes SET notified=? WHERE batch=?")->execute([$n, $plan['batch']]);
        return $n;
    }
}

/** Link do wyświetlenia w panelu dydaktyka: BBB → wejście prowadzącego (moderator); inne linki bez zmian. */
function ti_bbb_staff_link(string $url): string
{
    return TiBbb::staffLink($url);
}
