<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/cloudDav/lib/NcPim.php';
require_once dirname(__DIR__, 2) . '/cloudDav/lib/PimIcal.php';
require_once dirname(__DIR__, 2) . '/sso_logto/logic/SsoAccounts.php';

/**
 * modules/crmCloud/lib/CrmCloudSync.php — synchronizacja CRM → chmura Nextcloud (atlas.feer.org.pl), od 2026-12-04.
 *
 * Polecenie: „CRM ma robić synchro z bazą na poczcie kontaktów i na nc przez caldav”. Poczta Fundacji (Roundcube
 * poczta.feer.org.pl) bierze kontakty i kalendarze z Nextclouda (CardDAV/CalDAV, preset „Chmura FEER”), dPoczta kalendarz
 * przez CalDAV, więc wystarczy zapis do Nextclouda. Decyzja użytkownika (2026-12-04):
 *  - zapis po stronie serwera (NcPim::crmSync → modules/cloudDav/nc/szoNcPim.php crm-sync przez SSH), bez haseł użytkowników;
 *  - jednostronnie CRM → chmura: chmura jest kopią, ręczne zmiany obiektów crm-* nadpisuje następny przebieg,
 *    skasowane w CRM znikają z chmury; wpisy dodane ręcznie w tych kolekcjach (bez przedrostka crm-) zostają;
 *  - do książki „Kontakty CRM” (uri crm) trafiają wszystkie aktywne kontakty CRM bez ograniczonych (restricted)
 *    i zanonimizowanych, tylko: imię i nazwisko, e-mail, telefon, organizacja, stanowisko, adres, strona www (bez PESEL, notatek);
 *  - wydarzenia CRM utworzone przez tę osobę (crm_events.created_by), od roku wstecz, domyślnie do jej kalendarza osobistego
 *    w Nextcloudzie (uri personal): ten kalendarz dPoczta już pokazuje przez CalDAV (zaznaczony przy „Znajdź kalendarze”
 *    na /kalendarz-kontakty), a nowo założonego kalendarza dPoczta sama nie dobierze. Ustawienie crm_cloud_sync_calendar = 'crm'
 *    przełącza na osobny kalendarz „CRM”; przy zmianie obiekty crm-* są usuwane z poprzedniego kalendarza (prune_calendars).
 *    Kontakty dPoczta z chmury nie pobiera: książka „Kontakty CRM” jest dla telefonu, Thunderbirda i poczta.feer.org.pl (CardDAV).
 *
 * Kto: osoby zapisane w crm_cloud_sync — zapis przy wejściu do CRM (crm_cred_gate → enroll) albo z CLI
 * (cli/crmCloudSync.php --user=ID). Potrzebne konto w chmurze (sso_accounts.cloud_uid).
 * Stan per osoba w crm_cloud_sync: skróty treści (bez zmian = brak połączenia z chmurą), sync-token książki i kalendarza
 * z Nextclouda, liczby, ostatni przebieg, ostatni sukces, błąd. resetState() (CRM → Ustawienia → Połączenia,
 * crm_conn_reset) czyści stan, więc następny przebieg wysyła wszystko od nowa.
 * Wyłącznik: settings.crm_cloud_sync_enabled = '1' (domyślnie wyłączone; włącza administrator w Połączeniach).
 * Cron: cron/agents/crmCloudSync.php co 15 min. Testy: NcPim::$exec (atrapa), CrmCloudSync::$force_enabled.
 */
final class CrmCloudSync
{
    public const SETTING = 'crm_cloud_sync_enabled';
    public const PREFIX = 'crm-';
    public const AB_URI = 'crm';
    public const AB_NAME = 'Kontakty CRM';
    public const CAL_SETTING = 'crm_cloud_sync_calendar';
    /** Kalendarze docelowe: uri => [nazwa przy zakładaniu, opis dla administratora]. */
    public const CALENDARS = [
        'personal' => ['Osobisty', 'Kalendarz osobisty (widoczny w dPoczcie)'],
        'crm'      => ['CRM', 'Osobny kalendarz „CRM” (w dPoczcie trzeba go dodać ręcznie)'],
    ];
    public const CAL_COLOR = '#1E6DFF';
    public const PAST_DAYS = 365;
    public const RETRY_ERROR_MIN = 60;   // po błędzie ponowienie najwcześniej po godzinie
    public const FULL_EVERY_H = 24;      // pełny przebieg raz na dobę nawet bez zmian (naprawia ręczne zmiany w chmurze)

    /** Testy: wymuś włączenie bez ustawienia. */
    public static bool $force_enabled = false;

    public static function schema(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS crm_cloud_sync (
            user_id INTEGER PRIMARY KEY,
            cloud_uid VARCHAR(128) NOT NULL DEFAULT '',
            enrolled_at VARCHAR(19) NULL,
            contacts_hash VARCHAR(40) NOT NULL DEFAULT '',
            events_hash VARCHAR(40) NOT NULL DEFAULT '',
            ab_token VARCHAR(64) NOT NULL DEFAULT '',
            cal_token VARCHAR(64) NOT NULL DEFAULT '',
            contacts INTEGER NOT NULL DEFAULT 0,
            events INTEGER NOT NULL DEFAULT 0,
            last_stats TEXT NULL,
            last_run_at VARCHAR(19) NULL,
            last_ok_at VARCHAR(19) NULL,
            last_error TEXT NULL,
            reset_at VARCHAR(19) NULL)");
    }

    public static function enabled(): bool
    {
        return self::$force_enabled || (function_exists('org_setting') && org_setting(self::SETTING) === '1');
    }

    /** uri kalendarza docelowego (domyślnie personal). */
    public static function calendarUri(): string
    {
        $v = (string)(db_one("SELECT value FROM settings WHERE key_ = ?", [self::CAL_SETTING])['value'] ?? '');   // bez pamięci org_setting()
        return isset(self::CALENDARS[$v]) ? $v : 'personal';
    }

    public static function setCalendarUri(string $uri): void
    {
        if (isset(self::CALENDARS[$uri])) org_setting_set(self::CAL_SETTING, $uri);
    }

    public static function setEnabled(bool $on): void
    {
        org_setting_set(self::SETTING, $on ? '1' : '0');
    }

    /** Zapis osoby do synchronizacji (idempotentny). */
    public static function enroll(int $userId): void
    {
        if ($userId <= 0) return;
        self::schema();
        db()->prepare("INSERT OR IGNORE INTO crm_cloud_sync (user_id, enrolled_at) VALUES (?, ?)")->execute([$userId, self::now()]);
    }

    public static function state(int $userId): ?array
    {
        self::schema();
        return db_one("SELECT * FROM crm_cloud_sync WHERE user_id = ?", [$userId]);
    }

    /** Czyści stan synchronizacji (zostaje zapis osoby): następny przebieg wysyła wszystko od nowa. */
    public static function resetState(int $userId): bool
    {
        self::schema();
        $st = db()->prepare("UPDATE crm_cloud_sync SET contacts_hash = '', events_hash = '', ab_token = '', cal_token = '',
                                    last_ok_at = NULL, last_error = NULL, last_run_at = NULL, last_stats = NULL, reset_at = ?
                             WHERE user_id = ? AND (contacts_hash <> '' OR events_hash <> '' OR last_run_at IS NOT NULL)");
        $st->execute([self::now(), $userId]);
        return $st->rowCount() > 0;
    }

    /** @return list<array> wiersze stanu z nazwą osoby */
    public static function listAll(): array
    {
        self::schema();
        return db_all("SELECT s.*, u.name, u.email FROM crm_cloud_sync s LEFT JOIN users u ON u.id = s.user_id
                       ORDER BY u.name COLLATE NOCASE, s.user_id");
    }

    // ── Treść ────────────────────────────────────────────────────────────────

    /** @return array<string,string> UID => vCard (wspólne dla wszystkich osób) */
    public static function contactCards(): array
    {
        // Warunki tylko na kolumnach, które ta baza ma (produkcja może nie mieć np. restricted, gdy migracja jeszcze nie przeszła)
        $cols = array_column(db_all("PRAGMA table_info(crm_contacts)"), 'name');
        $w = ["TRIM(COALESCE(imie_nazwisko, '')) <> ''"];
        if (in_array('crm_active', $cols, true)) $w[] = 'COALESCE(crm_active, 1) = 1';
        if (in_array('restricted', $cols, true)) $w[] = 'COALESCE(restricted, 0) = 0';
        if (in_array('anonymized_at', $cols, true)) $w[] = 'anonymized_at IS NULL';
        $rows = db_all("SELECT * FROM crm_contacts WHERE " . implode(' AND ', $w) . " ORDER BY id");
        $out = [];
        foreach ($rows as $r) $out[self::PREFIX . 'contact-' . (int)$r['id']] = self::vcard($r);
        return $out;
    }

    public static function vcard(array $c): string
    {
        $e = [PimIcal::class, 'esc'];
        $comp = static fn(string $s): string => str_replace(['\\', ';', ',', "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', ''], $s);
        $name = trim((string)$c['imie_nazwisko']);
        $isPerson = in_array((string)($c['type'] ?? 'osoba'), ['osoba', 'person', ''], true);
        $l = ['BEGIN:VCARD', 'VERSION:3.0', 'PRODID:-//FEER SZO//CRM//PL', 'UID:' . self::PREFIX . 'contact-' . (int)$c['id'], 'FN:' . $e($name)];
        if ($isPerson) {
            $given = trim((string)($c['imie'] ?? ''));
            $sur = trim((string)($c['nazwisko'] ?? ''));
            if ($given === '' && $sur === '') {
                $parts = preg_split('/\s+/u', $name) ?: [$name];
                $sur = count($parts) > 1 ? (string)array_pop($parts) : '';
                $given = implode(' ', $parts);
            }
            $l[] = 'N:' . $comp($sur) . ';' . $comp($given) . ';;;';
            if (($org = trim((string)($c['organizacja'] ?? ''))) !== '') $l[] = 'ORG:' . $comp($org);
        } else {
            $l[] = 'N:' . $comp($name) . ';;;;';
            $l[] = 'ORG:' . $comp($name);
            $l[] = 'X-ADDRESSBOOKSERVER-KIND:org';
        }
        if (($job = trim((string)($c['stanowisko'] ?? ''))) !== '') $l[] = 'TITLE:' . $e($job);
        $mails = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)($c['email'] ?? '')) ?: []),
            static fn($a) => filter_var($a, FILTER_VALIDATE_EMAIL) !== false)));
        foreach ($mails as $i => $a) $l[] = 'EMAIL;TYPE=INTERNET' . ($i === 0 ? ',PREF' : '') . ':' . $e($a);
        foreach (array_filter(array_map('trim', preg_split('/[,;]+/', (string)($c['telefon'] ?? '')) ?: [])) as $p) $l[] = 'TEL;TYPE=VOICE:' . $e($p);
        $street = trim(trim((string)($c['addr_street'] ?? '')) . ' ' . trim((string)($c['addr_house'] ?? ''))
            . (trim((string)($c['addr_flat'] ?? '')) !== '' ? '/' . trim((string)$c['addr_flat']) : ''));
        $city = trim((string)($c['addr_city'] ?? ''));
        $postal = trim((string)($c['addr_postal'] ?? ''));
        if ($street !== '' || $city !== '' || $postal !== '') {
            $country = trim((string)($c['addr_country'] ?? '')) === 'PL' ? 'Polska' : trim((string)($c['addr_country'] ?? ''));
            $l[] = 'ADR;TYPE=WORK:;;' . $comp($street) . ';' . $comp($city) . ';;' . $comp($postal) . ';' . $comp($country);
        } elseif (($adr = trim((string)($c['adres'] ?? ''))) !== '') {
            $l[] = 'ADR;TYPE=WORK:;;' . $comp($adr) . ';;;;';
        }
        $www = trim((string)($c['strona_www'] ?? ''));
        if ($www !== '' && !preg_match('~^https?://~i', $www)) $www = 'https://' . $www;
        if ($www !== '' && preg_match('~^https?://[^\s]+$~i', $www)) $l[] = 'URL:' . $www;
        $l[] = 'CATEGORIES:CRM';
        if (!empty($c['updated_at'])) $l[] = 'REV:' . self::utc((string)$c['updated_at']);
        $l[] = 'END:VCARD';
        return PimIcal::lines($l);
    }

    /** @return array<string,string> UID => VCALENDAR (wydarzenia utworzone przez osobę) */
    public static function eventObjects(int $userId): array
    {
        $anon = in_array('anonymized_at', array_column(db_all("PRAGMA table_info(crm_contacts)"), 'name'), true) ? ' AND c.anonymized_at IS NULL' : '';
        $rows = db_all("SELECT e.*, c.imie_nazwisko AS contact_name FROM crm_events e
                        LEFT JOIN crm_contacts c ON c.id = e.contact_id" . $anon . "
                        WHERE e.created_by = ? AND COALESCE(e.event_end_date, e.event_date) >= date('now', ?)
                        ORDER BY e.id", [$userId, '-' . self::PAST_DAYS . ' days']);
        $out = [];
        foreach ($rows as $r) $out[self::PREFIX . 'event-' . (int)$r['id']] = self::ics($r);
        return $out;
    }

    public static function ics(array $ev): string
    {
        $e = [PimIcal::class, 'esc'];
        $tz = 'Europe/Warsaw';
        $date = (string)$ev['event_date'];
        $endDate = trim((string)($ev['event_end_date'] ?? '')) ?: $date;
        $time = trim((string)($ev['event_time'] ?? ''));
        $allDay = (int)($ev['all_day'] ?? 1) === 1 || $time === '';
        $l = ['BEGIN:VEVENT', 'UID:' . self::PREFIX . 'event-' . (int)$ev['id'],
              'DTSTAMP:' . self::utc((string)($ev['updated_at'] ?: $ev['created_at'] ?: $date))];
        if ($allDay) {
            $s = new \DateTimeImmutable($date);
            $en = new \DateTimeImmutable($endDate);
            if ($en < $s) $en = $s;
            $l[] = 'DTSTART;VALUE=DATE:' . $s->format('Ymd');
            $l[] = 'DTEND;VALUE=DATE:' . $en->modify('+1 day')->format('Ymd');
        } else {
            $zone = new \DateTimeZone($tz);
            $s = new \DateTimeImmutable($date . ' ' . $time, $zone);
            $endTime = trim((string)($ev['event_end_time'] ?? ''));
            $en = $endTime !== '' ? new \DateTimeImmutable($endDate . ' ' . $endTime, $zone) : $s->modify('+1 hour');
            if ($en <= $s) $en = $s->modify('+1 hour');
            $l[] = 'DTSTART;TZID=' . $tz . ':' . $s->format('Ymd\THis');
            $l[] = 'DTEND;TZID=' . $tz . ':' . $en->format('Ymd\THis');
        }
        $l[] = 'SUMMARY:' . $e((string)$ev['title']);
        $desc = trim((string)($ev['description'] ?? ''));
        if (!empty($ev['contact_id']) && trim((string)($ev['contact_name'] ?? '')) !== '') {
            $desc .= ($desc !== '' ? "\n\n" : '') . 'Kontakt: ' . trim((string)$ev['contact_name'])
                . (defined('APP_URL') ? "\n" . APP_URL . '/crm/contact/view.php?id=' . (int)$ev['contact_id'] : '');
        }
        if ($desc !== '') $l[] = 'DESCRIPTION:' . $e(mb_substr($desc, 0, 8000));
        if (($type = trim((string)($ev['event_type'] ?? ''))) !== '') $l[] = 'CATEGORIES:' . $e('CRM') . ',' . $e($type);
        $status = (string)($ev['status'] ?? '');
        if (in_array($status, ['cancelled', 'canceled', 'anulowane'], true)) $l[] = 'STATUS:CANCELLED';
        if (!empty($ev['updated_at'])) $l[] = 'LAST-MODIFIED:' . self::utc((string)$ev['updated_at']);
        $l[] = 'END:VEVENT';
        return PimIcal::lines(['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//FEER SZO//CRM//PL', 'CALSCALE:GREGORIAN'])
            . PimIcal::vtimezone() . PimIcal::lines($l) . "END:VCALENDAR\r\n";
    }

    // ── Przebieg ─────────────────────────────────────────────────────────────

    /** Konto w chmurze osoby (sso_accounts po e-mailu konta). */
    public static function cloudUid(int $userId): string
    {
        $u = db_one("SELECT email FROM users WHERE id = ?", [$userId]);
        $email = strtolower(trim((string)($u['email'] ?? '')));
        if ($email === '') return '';
        $acc = SsoAccounts::get($email);
        return trim((string)($acc['cloud_uid'] ?? ''));
    }

    /**
     * Synchronizacja jednej osoby. $cards — wspólne vCardy (żeby liczyć je raz na przebieg).
     * @return array{status:string, message:string}  status: ok | skipped | no_cloud | error
     */
    public static function syncUser(int $userId, bool $force = false, ?array $cards = null): array
    {
        self::schema();
        self::enroll($userId);
        $st = self::state($userId) ?? [];
        $uid = self::cloudUid($userId);
        $now = self::now();
        if ($uid === '') {
            db_exec("UPDATE crm_cloud_sync SET cloud_uid = '', last_run_at = ?, last_error = ? WHERE user_id = ?",
                [$now, 'Brak konta w chmurze — synchronizacja ruszy, gdy konto powstanie.', $userId]);
            return ['status' => 'no_cloud', 'message' => 'brak konta w chmurze'];
        }
        $cards ??= self::contactCards();
        $events = self::eventObjects($userId);
        $ch = sha1(json_encode($cards, JSON_UNESCAPED_UNICODE) . '|' . self::AB_URI);
        $calUri = self::calendarUri();
        $eh = sha1(json_encode($events, JSON_UNESCAPED_UNICODE) . '|' . $calUri);
        $fresh = !empty($st['last_ok_at']) && strtotime((string)$st['last_ok_at'] . ' UTC') > time() - self::FULL_EVERY_H * 3600;
        if (!$force && $fresh && ($st['cloud_uid'] ?? '') === $uid && ($st['contacts_hash'] ?? '') === $ch && ($st['events_hash'] ?? '') === $eh) {
            return ['status' => 'skipped', 'message' => 'bez zmian'];
        }

        $payload = ['prefix' => self::PREFIX,
            'addressbook' => ['uri' => self::AB_URI, 'name' => self::AB_NAME, 'items' => (object)$cards],
            'calendar' => ['uri' => $calUri, 'name' => self::CALENDARS[$calUri][0], 'color' => $calUri === 'crm' ? self::CAL_COLOR : '', 'items' => (object)$events],
            'prune_calendars' => array_values(array_diff(array_keys(self::CALENDARS), [$calUri]))];
        $tmp = tempnam(sys_get_temp_dir(), 'szo-crm');
        file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        chmod($tmp, 0600);
        $stats = [];
        $err = '';
        try {
            foreach (NcPim::targets() as $t) {
                NcPim::use($t);
                try {
                    $stats[NcPim::name()] = NcPim::crmSync($uid, $tmp);
                } catch (\Throwable $e) {
                    $err .= ($err !== '' ? '; ' : '') . NcPim::name() . ': ' . $e->getMessage();
                }
            }
        } finally {
            NcPim::use(null);
            @unlink($tmp);
        }
        $failed = 0;
        $ab = $cal = [];
        foreach ($stats as $s) {
            $ab = (array)($s['addressbook'] ?? []);
            $cal = (array)($s['calendar'] ?? []);
            $failed += (int)($ab['failed'] ?? 0) + (int)($cal['failed'] ?? 0);
            foreach (array_merge((array)($ab['errors'] ?? []), (array)($cal['errors'] ?? [])) as $x) if (mb_strlen($err) < 600) $err .= ($err !== '' ? '; ' : '') . $x;
        }
        $statsJson = json_encode($stats, JSON_UNESCAPED_UNICODE);
        if ($err !== '' && !$stats) {
            db_exec("UPDATE crm_cloud_sync SET cloud_uid = ?, last_run_at = ?, last_error = ?, last_stats = NULL WHERE user_id = ?",
                [$uid, $now, mb_substr($err, 0, 1000), $userId]);
            return ['status' => 'error', 'message' => $err];
        }
        // Częściowe niepowodzenia: skróty zostają puste, żeby następny przebieg spróbował ponownie
        $ok = $err === '' && $failed === 0;
        db_exec("UPDATE crm_cloud_sync SET cloud_uid = ?, contacts_hash = ?, events_hash = ?, ab_token = ?, cal_token = ?,
                        contacts = ?, events = ?, last_stats = ?, last_run_at = ?, last_ok_at = CASE WHEN ? THEN ? ELSE last_ok_at END,
                        last_error = ? WHERE user_id = ?",
            [$uid, $ok ? $ch : '', $ok ? $eh : '', (string)($ab['synctoken'] ?? ''), (string)($cal['synctoken'] ?? ''),
             count($cards), count($events), $statsJson, $now, $ok ? 1 : 0, $now, $ok ? null : mb_substr($err !== '' ? $err : ($failed . ' obiektów nie zapisano'), 0, 1000), $userId]);
        $msg = sprintf('kontakty +%d ~%d -%d, wydarzenia +%d ~%d -%d',
            (int)($ab['added'] ?? 0), (int)($ab['updated'] ?? 0), (int)($ab['deleted'] ?? 0),
            (int)($cal['added'] ?? 0), (int)($cal['updated'] ?? 0), (int)($cal['deleted'] ?? 0));
        return ['status' => $ok ? 'ok' : 'error', 'message' => $msg . ($ok ? '' : ' — ' . ($err !== '' ? $err : $failed . ' błędów'))];
    }

    /** Przebieg crona: osoby zapisane, aktywne, w porcji czasu. @return list<string> log */
    public static function runDue(int $budgetSec = 600, ?int $onlyUser = null, bool $force = false): array
    {
        self::schema();
        if (!self::enabled()) return ['synchronizacja CRM → chmura wyłączona (CRM → Ustawienia → Połączenia poczty i kalendarza)'];
        // Dostępność sprawdzana na serwerze chmury z ustawienia cloud_pim_targets (atlas przez SSH), nie lokalnie
        $t0 = NcPim::targets()[0] ?? null;
        NcPim::use($t0);
        try {
            if (!NcPim::available()) return ['chmura niedostępna: ' . NcPim::diagnose()];
        } finally {
            NcPim::use(null);
        }
        $params = [];
        $sql = "SELECT s.user_id, s.last_error, s.last_run_at, s.last_ok_at FROM crm_cloud_sync s JOIN users u ON u.id = s.user_id
                WHERE COALESCE(u.is_active, 1) = 1 AND u.merged_into_id IS NULL";
        if ($onlyUser) { $sql .= " AND s.user_id = ?"; $params[] = $onlyUser; }
        $sql .= " ORDER BY COALESCE(s.last_run_at, '') ASC";
        $rows = db_all($sql, $params);
        $end = time() + $budgetSec;
        $cards = null;
        $log = [];
        foreach ($rows as $r) {
            if (time() > $end) { $log[] = 'koniec porcji czasu — reszta w następnym przebiegu'; break; }
            $uid = (int)$r['user_id'];
            // Po błędzie (także brak konta w chmurze) ponowienie najwcześniej po RETRY_ERROR_MIN
            if (!$force && !empty($r['last_error']) && !empty($r['last_run_at'])
                && strtotime((string)$r['last_run_at'] . ' UTC') > time() - self::RETRY_ERROR_MIN * 60) continue;
            $cards ??= self::contactCards();
            try {
                $res = self::syncUser($uid, $force, $cards);
            } catch (\Throwable $e) {
                db_exec("UPDATE crm_cloud_sync SET last_run_at = ?, last_error = ? WHERE user_id = ?", [self::now(), mb_substr($e->getMessage(), 0, 1000), $uid]);
                $res = ['status' => 'error', 'message' => $e->getMessage()];
            }
            if ($res['status'] !== 'skipped') $log[] = '#' . $uid . ' ' . $res['status'] . ': ' . $res['message'];
        }
        return $log;
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function utc(string $d): string
    {
        try { $x = new \DateTimeImmutable($d, new \DateTimeZone('UTC')); } catch (\Throwable $e) { $x = new \DateTimeImmutable('@0'); }
        return $x->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }
}
