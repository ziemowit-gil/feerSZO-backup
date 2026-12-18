<?php
/**
 * modules/internships/lib/InternshipService.php — logika modułu „Praktyki i Staże” wspólna dla panelu SZO, REST API i crona.
 *
 * Reużywa: CRM (CrmManager::createContact/addNote, crm_relation_add, crm_activities), Zadania (tasksCreate + task_links
 * 'internship'), audit_log(), AuditLogger (rejestr RODO). Walidacja zwraca listę błędów pole => komunikat (WCAG: komunikat
 * mówi, co poprawić), żeby panel WWW mógł je powiązać z polami formularza (aria-describedby).
 */
declare(strict_types=1);

require_once __DIR__ . '/internshipsSchema.php';
require_once __DIR__ . '/InternshipMail.php';
require_once __DIR__ . '/InternshipOrgs.php';
require_once __DIR__ . '/InternshipEzd.php';
require_once dirname(__DIR__, 3) . '/includes/crm.php';
require_once dirname(__DIR__, 3) . '/includes/crm_relations.php';
require_once dirname(__DIR__, 3) . '/modules/audit_logs/logic/audit_logs.php';

final class InternshipValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors, string $msg = 'Formularz zawiera błędy.') { parent::__construct($msg); }
}

final class InternshipService
{
    // ── odczyt ────────────────────────────────────────────────────────────────

    public static function find(int $id): ?array
    {
        internshipsMigrate();
        return db_one(
            "SELECT i.*, c.imie_nazwisko AS person_name, c.email AS person_email, c.telefon AS person_phone,
                    o.imie_nazwisko AS organization_name, u.name AS supervisor_name, u.email AS supervisor_email, a.nazwa AS project_name
               FROM internships i
               JOIN crm_contacts c ON c.id = i.crm_contact_id
          LEFT JOIN crm_contacts o ON o.id = i.crm_organization_id
          LEFT JOIN users u ON u.id = i.supervisor_id
          LEFT JOIN actions a ON a.id = i.project_id
              WHERE i.id = ?", [$id]);
    }

    /** Lista do panelu SZO: filtr statusu/typu/frazy. */
    public static function search(array $f = []): array
    {
        internshipsMigrate();
        $w = ['i.anonymized_at IS NULL']; $p = [];
        if (!empty($f['status']) && isset(INTERNSHIP_STATUSES[$f['status']])) { $w[] = 'i.status = ?'; $p[] = $f['status']; }
        if (!empty($f['type']) && isset(INTERNSHIP_TYPES[$f['type']]))       { $w[] = 'i.type = ?';   $p[] = $f['type']; }
        if (!empty($f['supervisor_id']))                                       { $w[] = 'i.supervisor_id = ?'; $p[] = (int)$f['supervisor_id']; }
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            if (preg_match('~^(?:prakt\s*/\s*)?0*(\d+)$~i', $q, $m)) {
                $w[] = '(i.id = ? OR c.imie_nazwisko LIKE ? OR c.email LIKE ? OR o.imie_nazwisko LIKE ?)';
                array_push($p, (int)$m[1], "%$q%", "%$q%", "%$q%");
            } else {
                $w[] = '(c.imie_nazwisko LIKE ? OR c.email LIKE ? OR o.imie_nazwisko LIKE ?)';
                array_push($p, "%$q%", "%$q%", "%$q%");
            }
        }
        return db_all(
            "SELECT i.*, c.imie_nazwisko AS person_name, c.email AS person_email, o.imie_nazwisko AS organization_name, u.name AS supervisor_name,
                    (SELECT COUNT(*) FROM internship_logs l WHERE l.internship_id = i.id AND l.status = 'zgloszony') AS logs_pending
               FROM internships i
               JOIN crm_contacts c ON c.id = i.crm_contact_id
          LEFT JOIN crm_contacts o ON o.id = i.crm_organization_id
          LEFT JOIN users u ON u.id = i.supervisor_id
              WHERE " . implode(' AND ', $w) . "
           ORDER BY CASE i.status WHEN 'nowe' THEN 0 WHEN 'rozmowa' THEN 1 WHEN 'w_trakcie' THEN 2 ELSE 3 END, COALESCE(i.end_date, i.created_at) DESC
              LIMIT 500", $p);
    }

    /** Liczniki do kafli Metro. */
    public static function stats(): array
    {
        internshipsMigrate();
        $out = array_fill_keys(array_keys(INTERNSHIP_STATUSES), 0);
        foreach (db_all("SELECT status, COUNT(*) AS n FROM internships WHERE anonymized_at IS NULL GROUP BY status") as $r) $out[$r['status']] = (int)$r['n'];
        $out['logs_pending'] = (int)(db_one("SELECT COUNT(*) AS n FROM internship_logs WHERE status = 'zgloszony'")['n'] ?? 0);
        $out['ending_14'] = (int)(db_one("SELECT COUNT(*) AS n FROM internships WHERE status = 'w_trakcie' AND end_date BETWEEN date('now') AND date('now','+14 days')")['n'] ?? 0);
        $out['expiring'] = (int)(db_one("SELECT COUNT(*) AS n FROM internships WHERE status IN ('umowa','w_trakcie')
            AND ((medical_exam_until IS NOT NULL AND medical_exam_until <= date('now','+14 days')) OR (insurance_until IS NOT NULL AND insurance_until <= date('now','+14 days')))")['n'] ?? 0);
        return $out;
    }

    public static function logs(int $internshipId): array
    {
        return db_all("SELECT l.*, t.title AS task_title, u.name AS reviewer_name FROM internship_logs l
                         LEFT JOIN tasks t ON t.id = l.task_id LEFT JOIN users u ON u.id = l.reviewed_by
                        WHERE l.internship_id = ? ORDER BY l.log_date DESC, l.id DESC", [$internshipId]);
    }

    public static function events(int $internshipId): array
    {
        return db_all("SELECT e.*, u.name AS user_name FROM internship_events e LEFT JOIN users u ON u.id = e.user_id
                        WHERE e.internship_id = ? ORDER BY e.id DESC LIMIT 100", [$internshipId]);
    }

    public static function documents(int $internshipId, bool $sharedOnly = false): array
    {
        return db_all("SELECT * FROM internship_documents WHERE internship_id = ?" . ($sharedOnly ? " AND shared = 1 AND file_path IS NOT NULL" : '') . " ORDER BY id DESC", [$internshipId]);
    }

    /** Zadania z Modułu Zadania powiązane z praktyką (task_links entity_type='internship'). */
    public static function tasks(int $internshipId): array
    {
        try {
            return db_all(
                "SELECT t.id, t.title, t.description, t.priority, t.start_date, t.due_date, t.completed_at, tl.name AS list_name, tl.is_done_state
                   FROM task_links k
                   JOIN tasks t ON t.id = k.task_id AND t.deleted_at IS NULL
              LEFT JOIN task_lists tl ON tl.id = t.list_id
                  WHERE k.entity_type = 'internship' AND k.entity_ref = ?
               ORDER BY t.completed_at IS NOT NULL, COALESCE(t.due_date, '9999-12-31'), t.id", [(string)$internshipId]);
        } catch (\Throwable $e) {
            return [];   // moduł Zadania jeszcze bez task_links
        }
    }

    // ── zgłoszenie z formularza WWW ───────────────────────────────────────────

    /**
     * POST /apply: kontakt w CRM (dedupe po e-mailu) + uczelnia/szkoła/PUP jako kontakt-organizacja + rekord praktyki 'nowe'.
     * @return array{internship_id:int, crm_contact_id:int, created_contact:bool}
     */
    public static function apply(array $in, string $ip): array
    {
        internshipsMigrate();
        $s = static fn(string $k, int $max = 200): string => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
        $d = [
            'first_name' => $s('first_name', 80), 'last_name' => $s('last_name', 80), 'email' => mb_strtolower($s('email', 190)), 'phone' => $s('phone', 30),
            'type' => $s('type', 40), 'organization_name' => $s('organization_name', 200), 'field_of_study' => $s('field_of_study', 200),
            'start_date' => $s('start_date', 10), 'end_date' => $s('end_date', 10), 'required_hours' => $in['required_hours'] ?? null,
            'accessibility_needs' => $s('accessibility_needs', 2000), 'motivation' => $s('motivation', 4000), 'availability' => $s('availability', 1000),
        ];
        $e = [];
        if ($d['first_name'] === '') $e['first_name'] = 'Podaj imię.';
        if ($d['last_name'] === '')  $e['last_name'] = 'Podaj nazwisko.';
        if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Podaj adres e-mail w formacie nazwa@domena.pl.';
        if ($d['phone'] !== '' && !preg_match('/^\+?[0-9 ()-]{7,20}$/', $d['phone'])) $e['phone'] = 'Numer telefonu może zawierać cyfry, spacje i znak +.';
        if (!isset(INTERNSHIP_TYPES[$d['type']])) $e['type'] = 'Wybierz rodzaj praktyki lub stażu.';
        if (in_array($d['type'], ['praktyka_studencka', 'praktyka_szkolna', 'staz_pup'], true) && $d['organization_name'] === '') {
            $e['organization_name'] = $d['type'] === 'staz_pup' ? 'Podaj nazwę urzędu pracy, który kieruje na staż.' : 'Podaj nazwę uczelni lub szkoły.';
        }
        foreach (['start_date' => 'rozpoczęcia', 'end_date' => 'zakończenia'] as $k => $l) {
            if ($d[$k] !== '' && !self::isDate($d[$k])) $e[$k] = "Data $l musi mieć format RRRR-MM-DD.";
        }
        if ($d['start_date'] !== '' && $d['end_date'] !== '' && !isset($e['start_date']) && !isset($e['end_date']) && $d['end_date'] < $d['start_date']) {
            $e['end_date'] = 'Data zakończenia nie może być wcześniejsza niż data rozpoczęcia.';
        }
        $hours = $d['required_hours'] === null || $d['required_hours'] === '' ? 0.0 : (is_numeric($d['required_hours']) ? (float)$d['required_hours'] : -1.0);
        if ($hours < 0 || $hours > 2000) $e['required_hours'] = 'Liczba godzin musi być liczbą od 0 do 2000.';
        if (empty($in['consent_rodo']) || $in['consent_rodo'] === 'false') $e['consent_rodo'] = 'Zaznacz zgodę na przetwarzanie danych w procesie rekrutacji.';
        if ($e) throw new InternshipValidationException($e);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $name = $d['first_name'] . ' ' . $d['last_name'];
            $contact = db_one("SELECT id FROM crm_contacts WHERE crm_active = 1 AND lower(email) = ? AND type = 'osoba' ORDER BY id LIMIT 1", [$d['email']]);
            $created = !$contact;
            $contactId = $contact ? (int)$contact['id'] : CrmManager::createContact([
                'type' => 'osoba', 'status' => 'prospect', 'imie_nazwisko' => $name, 'imie' => $d['first_name'], 'nazwisko' => $d['last_name'],
                'email' => $d['email'], 'telefon' => $d['phone'] ?: null, 'source' => 'webform:praktyki',
            ]);
            $orgId = $d['organization_name'] !== '' ? self::organizationId($d['organization_name'], $d['type']) : null;
            if ($orgId) crm_relation_add($contactId, $orgId, 'powiazany', 'Praktyka / staż: ' . INTERNSHIP_TYPES[$d['type']]);

            $id = db_insert('internships', [
                'crm_contact_id' => $contactId, 'crm_organization_id' => $orgId, 'type' => $d['type'], 'status' => 'nowe',
                'field_of_study' => $d['field_of_study'] ?: null, 'start_date' => $d['start_date'] ?: null, 'end_date' => $d['end_date'] ?: null,
                'required_hours' => $hours, 'accessibility_needs' => $d['accessibility_needs'] ?: null, 'motivation' => $d['motivation'] ?: null,
                'availability' => $d['availability'] ?: null, 'source' => 'www', 'consent_rodo_at' => date('Y-m-d H:i:s'), 'consent_ip' => $ip,
                'retention_until' => date('Y-m-d', strtotime('+' . INTERNSHIP_RETENTION_MONTHS . ' months')),
            ]);
            CrmManager::addNote($contactId, 'Zgłoszenie na ' . mb_strtolower(INTERNSHIP_TYPES[$d['type']]) . ' z formularza praktyki.feer.org.pl (praktyka #' . $id . ').', null);
            self::event($id, 'zgloszenie', 'Formularz WWW', null);
            $pdo->commit();
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        audit_log('internships.apply', ['internship_id' => $id, 'crm_contact_id' => $contactId, 'created_contact' => $created]);
        self::notifyCoordinators('Nowe zgłoszenie na praktykę/staż', $name . ' — ' . INTERNSHIP_TYPES[$d['type']], $id);
        $ezd = InternshipEzd::ensureCase($id);
        $podanie = 0;
        $mailed = 0;
        if (org_setting('praktyki_auto_podanie') !== '0') {
            try {
                require_once __DIR__ . '/InternshipDocs.php';
                $sys = InternshipEzd::systemUser();
                $podanie = InternshipDocs::generate($id, 'podanie', $sys, 'System SZO (formularz WWW)', true);
                $token = self::issueToken($id, $sys, 30);
                $mailed = InternshipMail::send(self::find($id) ?? [], 'zgloszenie_podanie', '', null, ['token' => $token]);
            } catch (\Throwable $e) {
                error_log('internships podanie: ' . $e->getMessage());
                self::event($id, 'podanie_error', 'Nie wygenerowano podania: ' . $e->getMessage());
            }
        }
        if (!$mailed) {
            try { InternshipMail::send(self::find($id) ?? [], 'zgloszenie'); } catch (\Throwable $e) { error_log('internships mail: ' . $e->getMessage()); }
        }
        return ['internship_id' => $id, 'crm_contact_id' => $contactId, 'created_contact' => $created, 'ezd_sprawa_id' => $ezd, 'podanie_id' => $podanie, 'email' => $d['email']];
    }

    /** Uczelnia / szkoła / PUP jako kontakt CRM typu 'organizacja' (szukany po nazwie, w razie braku zakładany). */
    public static function organizationId(string $name, ?string $type = null, bool $addToDict = false): int
    {
        return InternshipOrgs::resolve($name, $type, $addToDict);
    }

    // ── zmiany w panelu SZO ───────────────────────────────────────────────────

    public static function save(int $id, array $in, int $uid): int
    {
        internshipsMigrate();
        $e = [];
        $row = [];
        foreach (['crm_organization_id', 'supervisor_id', 'project_id', 'task_workspace_id'] as $k) $row[$k] = (int)($in[$k] ?? 0) ?: null;
        $row['type'] = (string)($in['type'] ?? '');
        if (!isset(INTERNSHIP_TYPES[$row['type']])) $e['type'] = 'Wybierz rodzaj.';
        foreach (['start_date', 'end_date', 'medical_exam_until', 'insurance_until', 'retention_until'] as $k) {
            $v = trim((string)($in[$k] ?? ''));
            if ($v !== '' && !self::isDate($v)) $e[$k] = 'Data w formacie RRRR-MM-DD.';
            $row[$k] = $v ?: null;
        }
        if ($row['start_date'] && $row['end_date'] && $row['end_date'] < $row['start_date']) $e['end_date'] = 'Zakończenie przed rozpoczęciem.';
        $row['required_hours'] = max(0, (float)str_replace(',', '.', (string)($in['required_hours'] ?? 0)));
        $row['work_mode'] = isset(INTERNSHIP_WORK_MODES[$in['work_mode'] ?? '']) ? $in['work_mode'] : 'stacjonarnie';
        foreach (['field_of_study' => 200, 'agreement_number' => 80, 'accessibility_needs' => 2000, 'availability' => 1000] as $k => $max) {
            $row[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $max) ?: null;
        }
        if ($id === 0) {
            $row['crm_contact_id'] = (int)($in['crm_contact_id'] ?? 0);
            if (!$row['crm_contact_id'] || !db_one("SELECT 1 AS x FROM crm_contacts WHERE id = ? AND type = 'osoba'", [$row['crm_contact_id']])) $e['crm_contact_id'] = 'Wskaż osobę z CRM.';
        }
        if ($e) throw new InternshipValidationException($e);
        if ($id > 0) {
            db_update('internships', $row, $id);
            self::event($id, 'edycja', implode(', ', array_keys($row)), $uid);
        } else {
            $id = db_insert('internships', $row + ['status' => 'nowe', 'source' => 'panel', 'created_by' => $uid]);
            self::event($id, 'utworzenie', 'Panel SZO', $uid);
        }
        audit_log('internships.save', ['internship_id' => $id]);
        return $id;
    }

    public static function setStatus(int $id, string $to, int $uid, string $note = '', bool $mail = true, string $mailNote = ''): int
    {
        $i = self::find($id);
        if (!$i) throw new RuntimeException('Nie ma takiej praktyki.');
        if (!in_array($to, INTERNSHIP_FLOW[$i['status']] ?? [], true)) {
            throw new InternshipValidationException(['status' => 'Ze statusu „' . INTERNSHIP_STATUSES[$i['status']] . '” nie można przejść do „' . (INTERNSHIP_STATUSES[$to] ?? $to) . '”.']);
        }
        $upd = ['status' => $to];
        if (in_array($to, ['odrzucone', 'anulowane'], true)) {
            $upd['portal_access'] = 0;
            $upd['retention_until'] = date('Y-m-d', strtotime('+' . INTERNSHIP_RETENTION_MONTHS . ' months'));
        }
        if ($to === 'w_trakcie') $upd['portal_access'] = 1;
        if ($to === 'w_trakcie' && !$i['start_date']) $upd['start_date'] = date('Y-m-d');
        db_update('internships', $upd, $id);
        if (in_array($to, ['odrzucone', 'anulowane', 'zakonczone'], true)) self::revokeTokens($id);
        self::event($id, 'status', $i['status'] . ' → ' . $to . ($note !== '' ? ': ' . $note : ''), $uid);
        try {
            crm_insert('crm_activities', ['contact_id' => (int)$i['crm_contact_id'], 'type' => 'note', 'title' => 'Praktyka: ' . INTERNSHIP_STATUSES[$to],
                'description' => $note, 'status' => 'done', 'created_by' => $uid, 'completed_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) { /* historia CRM pomocnicza */ }
        audit_log('internships.status', ['internship_id' => $id, 'from' => $i['status'], 'to' => $to]);
        if (!$mail) return 0;
        try {
            return InternshipMail::send(self::find($id) ?? [], $to, $mailNote, $uid);
        } catch (\Throwable $e) {
            error_log('internships mail: ' . $e->getMessage());
            return 0;
        }
    }

    // ── dziennik praktyk ──────────────────────────────────────────────────────

    /** Wpis praktykanta (API) albo opiekuna (panel). Zwraca id wpisu. */
    public static function addLog(array $internship, array $in, string $via = 'www', ?int $uid = null): int
    {
        $e = [];
        $date = trim((string)($in['log_date'] ?? ''));
        if (!self::isDate($date)) $e['log_date'] = 'Podaj datę w formacie RRRR-MM-DD.';
        elseif ($date > date('Y-m-d')) $e['log_date'] = 'Nie można wpisać godzin z przyszłości.';
        elseif (($internship['start_date'] && $date < $internship['start_date']) || ($internship['end_date'] && $date > $internship['end_date'])) {
            $e['log_date'] = 'Data musi mieścić się w okresie praktyki (' . ($internship['start_date'] ?: '…') . ' – ' . ($internship['end_date'] ?: '…') . ').';
        }
        $hours = is_numeric($in['hours'] ?? null) ? round((float)$in['hours'], 2) : 0.0;
        if ($hours <= 0 || $hours > 12) $e['hours'] = 'Liczba godzin od 0,25 do 12.';
        elseif (!isset($e['log_date'])) {
            $sum = (float)(db_one("SELECT COALESCE(SUM(hours),0) AS s FROM internship_logs WHERE internship_id = ? AND log_date = ? AND status <> 'odrzucony'", [(int)$internship['id'], $date])['s'] ?? 0);
            if ($sum + $hours > 12) $e['hours'] = 'Łącznie w jednym dniu można wpisać najwyżej 12 godzin (wpisano już ' . $sum . ').';
        }
        $mode = (string)($in['work_mode'] ?? 'stacjonarnie');
        if (!isset(INTERNSHIP_WORK_MODES[$mode])) $e['work_mode'] = 'Wybierz tryb: stacjonarnie, zdalnie lub hybrydowo.';
        $desc = mb_substr(trim((string)($in['description'] ?? '')), 0, 4000);
        if (mb_strlen($desc) < 10) $e['description'] = 'Opisz wykonane prace (co najmniej 10 znaków).';
        $taskId = (int)($in['task_id'] ?? 0) ?: null;
        if ($taskId && !in_array($taskId, array_map('intval', array_column(self::tasks((int)$internship['id']), 'id')), true)) {
            $e['task_id'] = 'To zadanie nie jest przypisane do Twojej praktyki.';
        }
        if ($e) throw new InternshipValidationException($e);
        $id = db_insert('internship_logs', ['internship_id' => (int)$internship['id'], 'log_date' => $date, 'hours' => $hours, 'work_mode' => $mode,
            'description' => $desc, 'task_id' => $taskId, 'created_via' => $via,
            'status' => $via === 'panel' ? 'zatwierdzony' : 'zgloszony', 'reviewed_by' => $via === 'panel' ? $uid : null, 'reviewed_at' => $via === 'panel' ? date('Y-m-d H:i:s') : null]);
        if ($via === 'panel') self::recalcHours((int)$internship['id']);
        return $id;
    }

    public static function reviewLog(int $logId, bool $approve, int $uid, string $note = ''): int
    {
        $l = db_one("SELECT * FROM internship_logs WHERE id = ?", [$logId]);
        if (!$l) throw new RuntimeException('Nie ma takiego wpisu.');
        db_update('internship_logs', ['status' => $approve ? 'zatwierdzony' : 'odrzucony', 'review_note' => $note ?: null, 'reviewed_by' => $uid, 'reviewed_at' => date('Y-m-d H:i:s')], $logId);
        self::recalcHours((int)$l['internship_id']);
        return (int)$l['internship_id'];
    }

    /** completed_hours = suma zatwierdzonych wpisów (źródło dla zaświadczenia). */
    public static function recalcHours(int $id): float
    {
        $sum = (float)(db_one("SELECT COALESCE(SUM(hours),0) AS s FROM internship_logs WHERE internship_id = ? AND status = 'zatwierdzony'", [$id])['s'] ?? 0);
        db()->prepare("UPDATE internships SET completed_hours = ? WHERE id = ?")->execute([$sum, $id]);
        return $sum;
    }

    // ── zadania ───────────────────────────────────────────────────────────────

    /** Nowe zadanie w Module Zadania (obszar praktyki), przypisane opiekunowi, powiązane z praktyką. */
    public static function createTask(array $i, string $title, ?string $due, int $uid): int
    {
        require_once dirname(__DIR__, 3) . '/tasks/lib/tasksCreate.php';
        require_once dirname(__DIR__, 3) . '/tasks/lib/tasksLinks.php';
        $ws = (int)($i['task_workspace_id'] ?? 0);
        if ($ws <= 0) throw new InternshipValidationException(['task_workspace_id' => 'Najpierw wybierz obszar Zadań dla tej praktyki.']);
        $tid = tasksCreate(['workspace_id' => $ws, 'title' => $title, 'description' => 'Praktyka #' . $i['id'] . ': ' . $i['person_name'],
            'due_date' => $due ?: null, 'assignees' => array_filter([(int)$i['supervisor_id']]), 'notify' => true], $uid);
        tasksLinksAdd($tid, 'internship', (string)$i['id'], $uid);
        tasksLinksAdd($tid, 'crm_contact', (string)$i['crm_contact_id'], $uid);
        self::event((int)$i['id'], 'zadanie', '#' . $tid . ' ' . $title, $uid);
        return $tid;
    }

    // ── dostęp do panelu WWW ──────────────────────────────────────────────────

    /** Nowy osobisty token (zwracany jednorazowo; w bazie tylko SHA-256). */
    public static function issueToken(int $id, int $uid, int $days = 30): string
    {
        $raw = 'ipk_' . bin2hex(random_bytes(24));
        db_insert('internship_access_tokens', ['internship_id' => $id, 'token_hash' => hash('sha256', $raw), 'label' => 'Panel praktyk',
            'expires_at' => date('Y-m-d H:i:s', strtotime("+{$days} days")), 'created_by' => $uid]);
        db_update('internships', ['portal_access' => 1], $id);
        self::event($id, 'token', 'Wydano dostęp do panelu WWW na ' . $days . ' dni', $uid);
        return $raw;
    }

    /**
     * Podanie do Zarządu wysłane kandydatowi: dostęp do panelu WWW (przed przyjęciem — tylko dokumenty), kod dostępu
     * na 30 dni i e-mail z instrukcją: pobierz, podpisz, wgraj skan, oryginał pocztą w 7 dni. Zwraca id z kolejki poczty.
     */
    public static function sendApplicationForm(int $id, int $uid): int
    {
        $i = self::find($id);
        if (!$i) return 0;
        $token = self::issueToken($id, $uid, 30);
        return InternshipMail::send(self::find($id) ?? $i, 'podanie', '', $uid, ['token' => $token]);
    }

    public static function revokeTokens(int $id): void
    {
        db()->prepare("UPDATE internship_access_tokens SET revoked_at = datetime('now') WHERE internship_id = ? AND revoked_at IS NULL")->execute([$id]);
    }

    // ── pomocnicze ────────────────────────────────────────────────────────────

    public static function event(int $id, string $event, string $details = '', ?int $uid = null): void
    {
        db_insert('internship_events', ['internship_id' => $id, 'event' => $event, 'details' => mb_substr($details, 0, 1000), 'user_id' => $uid]);
    }

    public static function isDate(string $v): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v;
    }

    /** Powiadomienie w SZO dla osób z zapisem w module 'internships' (i administratorów). */
    public static function notifyCoordinators(string $title, string $body, int $id): void
    {
        try {
            require_once dirname(__DIR__, 3) . '/includes/notifications.php';
            $url = rtrim(APP_URL, '/') . '/modules/internships/router.php?_route=/' . $id;
            $ids = array_column(db_all("SELECT id FROM users WHERE is_active = 1 AND role = 'admin'"), 'id');
            try {
                $ids = array_merge($ids, array_column(db_all("SELECT user_id AS id FROM user_permissions WHERE module = 'internships' AND can_write = 1"), 'id'));
            } catch (\Throwable $e) {}
            foreach (array_unique(array_map('intval', $ids)) as $u) notif_create($u, 'internship', $title, $body, $url);
        } catch (\Throwable $e) {
            error_log('internships notify: ' . $e->getMessage());
        }
    }
}
