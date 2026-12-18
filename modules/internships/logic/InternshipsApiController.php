<?php
/**
 * modules/internships/logic/InternshipsApiController.php — REST API dla panelu praktyki.feer.org.pl (trasy: modules/internships/api.php).
 * Odpowiedzi: {"data": …} albo {"error": {"code", "message", "fields"?}}; „fields” = błędy przy polach formularza (WCAG 3.3.1/3.3.3).
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/InternshipService.php';
require_once dirname(__DIR__) . '/lib/InternshipAuth.php';
require_once dirname(__DIR__) . '/lib/InternshipDocs.php';

final class InternshipsApiController
{
    private const APPLY_PER_HOUR = 5;

    public static function input(): array
    {
        $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($ct, 'application/json') === 0) {
            $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
            $d = json_decode($raw, true);
            if (!is_array($d)) self::fail(400, 'bad_json', 'Treść żądania nie jest poprawnym JSON.');
            return $d;
        }
        return $_POST;
    }

    public static function fail(int $http, string $code, string $message, array $fields = []): never
    {
        api_json(['error' => ['code' => $code, 'message' => $message] + ($fields ? ['fields' => $fields] : [])], $http);
    }

    private function me(): array { return InternshipAuth::$internship ?? InternshipAuth::authenticate(); }

    // POST /apply
    public function apply(): array
    {
        $in = self::input();
        if (trim((string)($in['website'] ?? '')) !== '') return ['data' => ['received' => true]];   // pułapka na boty: udajemy sukces
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!$this->trustedProxyKey()) $this->rateLimit($ip);
        try {
            $r = InternshipService::apply($in, $ip);
        } catch (InternshipValidationException $e) {
            self::fail(422, 'validation', $e->getMessage(), $e->errors);
        }
        api_audit('create', 'internships', $r['internship_id'], ['apply']);
        http_response_code(201);
        $email = (string)$r['email'];
        $masked = preg_replace_callback('/^(.)(.*)(@.*)$/u', fn($m) => $m[1] . str_repeat('•', max(2, mb_strlen($m[2]))) . $m[3], $email);
        return ['data' => ['received' => true, 'reference' => internshipNumber((int)$r['internship_id']),
            'email' => $masked, 'application_form' => (bool)$r['podanie_id'],
            'original_days' => INTERNSHIP_ORIGINAL_DAYS, 'postal_address' => INTERNSHIP_POSTAL_ADDRESS,
            'message' => 'Dziękujemy. Zgłoszenie zostało przyjęte. Odpowiemy e-mailem w ciągu 7 dni roboczych.']];
    }

    /** Serwerowy pośrednik panelu WWW może podać klucz API z uprawnieniem internships:apply (bez limitu per IP). */
    private function trustedProxyKey(): bool
    {
        $raw = InternshipAuth::bearer();
        if ($raw === '' || str_starts_with($raw, 'ipk_') || substr_count($raw, '.') === 2) return false;
        $row = db_one("SELECT permissions, expires_at FROM api_keys WHERE key_hash = ? AND is_active = 1", [hash('sha256', $raw)]);
        if (!$row || ($row['expires_at'] !== null && strtotime((string)$row['expires_at']) < time())) self::fail(401, 'unauthorized', 'Nieprawidłowy klucz API.');
        return in_array('internships:apply', (array)json_decode((string)$row['permissions'], true), true);
    }

    private function rateLimit(string $ip): void
    {
        $key = hash_hmac('sha256', $ip, APP_KEY);   // bez surowego IP w tabeli limitu
        $win = intdiv(time(), 3600);
        db()->prepare("INSERT INTO internship_apply_rate (ip_hash, window_start, count) VALUES (?, ?, 1)
                       ON CONFLICT(ip_hash, window_start) DO UPDATE SET count = count + 1")->execute([$key, $win]);
        db()->prepare("DELETE FROM internship_apply_rate WHERE window_start < ?")->execute([$win - 1]);
        $n = (int)(db_one("SELECT count FROM internship_apply_rate WHERE ip_hash = ? AND window_start = ?", [$key, $win])['count'] ?? 0);
        if ($n > self::APPLY_PER_HOUR) {
            header('Retry-After: ' . (3600 - time() % 3600));
            self::fail(429, 'rate_limited', 'Wysłano zbyt wiele zgłoszeń z tego adresu. Spróbuj ponownie za godzinę.');
        }
    }

    // GET /me
    public function show(): array
    {
        $i = $this->me();
        $req = (float)$i['required_hours'];
        $done = (float)$i['completed_hours'];
        $pending = (float)(db_one("SELECT COALESCE(SUM(hours),0) AS s FROM internship_logs WHERE internship_id = ? AND status = 'zgloszony'", [(int)$i['id']])['s'] ?? 0);
        return ['data' => [
            'id' => (int)$i['id'],
            'type' => $i['type'], 'type_label' => INTERNSHIP_TYPES[$i['type']],
            'status' => $i['status'], 'status_label' => INTERNSHIP_STATUSES[$i['status']],
            'person' => ['name' => $i['person_name'], 'email' => $i['person_email']],
            'organization' => $i['organization_name'],
            'project' => $i['project_name'],
            'start_date' => $i['start_date'], 'end_date' => $i['end_date'],
            'days_left' => $i['end_date'] ? (int)floor((strtotime($i['end_date']) - strtotime('today')) / 86400) : null,
            'work_mode' => $i['work_mode'],
            'supervisor' => $i['supervisor_name'] ? ['name' => $i['supervisor_name'], 'email' => $i['supervisor_email']] : null,
            'hours' => ['required' => $req, 'approved' => $done, 'pending' => $pending,
                        'percent' => $req > 0 ? min(100, (int)round($done / $req * 100)) : null],
            'medical_exam_until' => $i['medical_exam_until'], 'insurance_until' => $i['insurance_until'],
        ]];
    }

    // GET /me/tasks
    public function tasks(): array
    {
        $i = $this->me();
        return ['data' => array_map(static fn(array $t): array => [
            'id' => (int)$t['id'], 'title' => $t['title'], 'description' => $t['description'], 'priority' => (int)$t['priority'],
            'start_date' => $t['start_date'], 'due_date' => $t['due_date'], 'column' => $t['list_name'],
            'done' => $t['completed_at'] !== null || (int)($t['is_done_state'] ?? 0) === 1,
        ], InternshipService::tasks((int)$i['id']))];
    }

    // GET /me/logs
    public function logs(): array
    {
        $i = $this->me();
        return ['data' => array_map(static fn(array $l): array => [
            'id' => (int)$l['id'], 'log_date' => $l['log_date'], 'hours' => (float)$l['hours'], 'work_mode' => $l['work_mode'],
            'description' => $l['description'], 'task_id' => $l['task_id'] ? (int)$l['task_id'] : null, 'task_title' => $l['task_title'],
            'status' => $l['status'], 'review_note' => $l['review_note'],
        ], InternshipService::logs((int)$i['id'])), 'meta' => ['approved_hours' => (float)$i['completed_hours']]];
    }

    // POST /me/logs
    public function addLog(): array
    {
        $i = $this->me();
        if ($i['status'] !== 'w_trakcie') self::fail(409, 'not_in_progress', 'Godziny można wpisywać, gdy praktyka ma status „W trakcie”.');
        try {
            $id = InternshipService::addLog($i, self::input(), 'www');
        } catch (InternshipValidationException $e) {
            self::fail(422, 'validation', $e->getMessage(), $e->errors);
        }
        api_audit('create', 'internship_logs', $id, ['log_date', 'hours', 'work_mode', 'description', 'task_id']);
        http_response_code(201);
        return ['data' => ['id' => $id, 'status' => 'zgloszony', 'message' => 'Wpis zapisany. Opiekun praktyki zatwierdzi godziny.']];
    }

    // GET /me/documents
    public function documents(): array
    {
        $i = $this->me();
        return ['data' => array_map(static function (array $d) use ($i): array {
            $link = InternshipAuth::signedDownload((int)$d['id'], (int)$i['id']);
            return ['id' => (int)$d['id'], 'kind' => $d['kind'], 'title' => $d['title'], 'created_at' => $d['created_at'],
                'registry_code' => $d['registry_code'], 'sha256' => $d['sha256'], 'signature_status' => $d['signature_status'],
                'format' => 'docx', 'download_url' => $link['url'], 'download_expires_at' => $link['expires_at'],
                'scan_uploaded_at' => $d['scan_uploaded_at'] ?? null, 'original_due' => $d['original_due'] ?? null,
                'original_received' => !empty($d['original_received_at']),
                'scan_upload' => $d['kind'] === 'podanie' && empty($d['original_received_at']) && $d['signature_status'] !== 'nie_wymaga'];
        }, InternshipService::documents((int)$i['id'], true))];
    }

    // POST /me/documents/{id}/scan  (multipart, pole „scan”: PDF/JPG/PNG do 20 MB) — skan podpisanego podania od kandydata
    public function uploadScan(int $id): array
    {
        $i = $this->me();
        $d = db_one("SELECT * FROM internship_documents WHERE id = ? AND internship_id = ? AND shared = 1", [$id, (int)$i['id']]);
        if (!$d) self::fail(404, 'not_found', 'Nie ma takiego dokumentu.');
        if ($d['kind'] !== 'podanie' || !empty($d['original_received_at'])) self::fail(409, 'scan_not_allowed', 'Do tego dokumentu nie wgrywa się skanu.');
        $due = InternshipDocs::storeScan($d, $_FILES['scan'] ?? [], null, 'www');
        try { InternshipMail::send(InternshipService::find((int)$i['id']) ?? $i, 'skan', '', null, ['due' => $due]); } catch (\Throwable $e) { error_log('internships mail: ' . $e->getMessage()); }
        api_audit('update', 'internship_documents', $id, ['scan']);
        http_response_code(201);
        return ['data' => ['message' => 'Dziękujemy, skan został zapisany.', 'original_due' => $due,
            'postal_address' => INTERNSHIP_POSTAL_ADDRESS, 'reference' => internshipNumber((int)$i['id'])]];
    }

    // GET /documents/{id}/download?i=&exp=&sig=  (link podpisany — bez nagłówka Authorization)
    public function download(int $id): ?array
    {
        $iid = (int)($_GET['i'] ?? 0);
        if (!InternshipAuth::checkDownload($id, $iid, (int)($_GET['exp'] ?? 0), (string)($_GET['sig'] ?? ''))) {
            self::fail(403, 'link_expired', 'Link do pobrania wygasł. Odśwież listę dokumentów w panelu i pobierz plik ponownie.');
        }
        $doc = db_one("SELECT d.* FROM internship_documents d JOIN internships i ON i.id = d.internship_id
                        WHERE d.id = ? AND d.internship_id = ? AND d.shared = 1 AND i.portal_access = 1", [$id, $iid]);
        if (!$doc) self::fail(404, 'not_found', 'Dokument nie jest już dostępny.');
        audit_log('internships.document.download', ['document_id' => $id, 'internship_id' => $iid]);
        InternshipDocs::stream($doc);
    }

    // GET /
    /** Podpowiedzi „Uczelnia, szkoła albo urząd pracy” ze słownika szkoly_uczelnie (publiczne, ?type= zawęża do grupy). */
    public function organizations(): array
    {
        $type = (string)($_GET['type'] ?? '');
        header('Cache-Control: public, max-age=600');
        return ['data' => array_map(fn($o) => ['name' => $o['name'], 'group' => $o['group_label'], 'city' => $o['city']],
            InternshipOrgs::options(isset(INTERNSHIP_TYPES[$type]) ? $type : null))];
    }

    public function index(): array
    {
        return ['data' => ['name' => 'FEER SZO — API Praktyki i Staże', 'version' => 1,
            'auth' => ['logto' => ['resource' => InternshipAuth::resource(), 'scope' => InternshipAuth::scope()], 'bearer_token_prefix' => 'ipk_'],
            'enums' => ['type' => INTERNSHIP_TYPES, 'work_mode' => INTERNSHIP_WORK_MODES, 'status' => INTERNSHIP_STATUSES],
            'endpoints' => ['POST /apply', 'GET /me', 'GET /me/tasks', 'GET /me/logs', 'POST /me/logs', 'GET /me/documents', 'POST /me/documents/{id}/scan', 'GET /organizations']]];
    }
}
