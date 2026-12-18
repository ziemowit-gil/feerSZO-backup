<?php
/**
 * modules/internships/logic/InternshipsController.php — panel SZO modułu „Praktyki i Staże” (widoki METRO, trasy w router.php).
 * Dostęp: administrator, uprawnienie modułu 'internships' (odczyt/zapis) albo opiekun danej praktyki (supervisor_id).
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/InternshipService.php';
require_once dirname(__DIR__) . '/lib/InternshipDocs.php';

final class InternshipsController
{
    private const VIEW = __DIR__ . '/../view/';

    private function uid(): int { return (int)(current_user()['id'] ?? 0); }
    private function back(string $name, array $p = [], string $hash = ''): ?string { return Router::redirect(route($name, $p) . $hash); }
    private function canWriteAll(): bool { return is_admin() || can_write('internships'); }
    private function canReadAll(): bool { return is_admin() || can_read('internships'); }

    private function load(int $id, bool $write = false): array
    {
        $i = InternshipService::find($id);
        $own = $i && (int)$i['supervisor_id'] === $this->uid();
        if (!$i || !($this->canReadAll() || $own) || ($write && !($this->canWriteAll() || $own))) {
            http_response_code($i ? 403 : 404);
            $PAGE_TITLE = 'Praktyki i staże';
            require dirname(__DIR__, 3) . '/includes/header.php';
            echo '<div class="container-xl py-4"><div class="alert alert-danger" role="alert">' . ($i ? 'Brak uprawnień do tej praktyki.' : 'Nie ma takiej praktyki.') . '</div></div>';
            require dirname(__DIR__, 3) . '/includes/footer.php';
            exit;
        }
        return $i;
    }

    private function guard(callable $fn, string $route, array $p, string $hash = ''): ?string
    {
        try {
            $fn();
        } catch (InternshipValidationException $e) {
            flash_set('warning', implode(' ', $e->errors));
        } catch (\Throwable $e) {
            flash_set('error', $e->getMessage());
        }
        return $this->back($route, $p, $hash);
    }

    public function index(): string
    {
        $f = ['status' => (string)($_GET['status'] ?? ''), 'type' => (string)($_GET['type'] ?? ''), 'q' => (string)($_GET['q'] ?? '')];
        if (!$this->canReadAll()) $f['supervisor_id'] = $this->uid();
        if (($_GET['view'] ?? '') === 'moje') $f['supervisor_id'] = $this->uid();
        return Router::view(self::VIEW . 'index.php', ['stats' => InternshipService::stats(), 'rows' => InternshipService::search($f), 'f' => $f,
            'canWrite' => $this->canWriteAll()]);
    }

    public function show(int $id): string
    {
        $i = $this->load($id);
        $token = $_SESSION['internship_token_once'][$id] ?? null;
        unset($_SESSION['internship_token_once'][$id]);
        return Router::view(self::VIEW . 'show.php', ['i' => $i, 'logs' => InternshipService::logs($id), 'tasks' => InternshipService::tasks($id),
            'docs' => InternshipService::documents($id), 'events' => InternshipService::events($id), 'token' => $token,
            'canWrite' => $this->canWriteAll() || (int)$i['supervisor_id'] === $this->uid()]);
    }

    public function form(int $id = 0): string
    {
        if ($id) $i = $this->load($id, true);
        elseif (!$this->canWriteAll()) { http_response_code(403); return 'Brak uprawnień.'; }
        return Router::view(self::VIEW . 'form.php', ['i' => $i ?? ['id' => 0, 'type' => 'praktyka_studencka', 'work_mode' => 'stacjonarnie', 'required_hours' => 0],
            'errors' => $_SESSION['internship_form_errors'] ?? [], 'old' => $_SESSION['internship_form_old'] ?? [],
            'users' => db_all("SELECT id, name FROM users WHERE is_active = 1 AND role <> 'viewer' ORDER BY name"),
            'actions' => db_all("SELECT id, nazwa FROM actions ORDER BY nazwa"),
            'workspaces' => (function () { try { return db_all("SELECT id, name FROM task_workspaces ORDER BY name"); } catch (\Throwable $e) { return []; } })(),
        ]) . (function () { unset($_SESSION['internship_form_errors'], $_SESSION['internship_form_old']); return ''; })();
    }

    public function save(int $id = 0): ?string
    {
        if ($id) $this->load($id, true);
        elseif (!$this->canWriteAll()) { http_response_code(403); return 'Brak uprawnień.'; }
        $in = $_POST;
        try {
            if ($id === 0) {
                $email = mb_strtolower(trim((string)($in['email'] ?? '')));
                $name = trim((string)($in['person_name'] ?? ''));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '') {
                    throw new InternshipValidationException(['email' => 'Podaj imię i nazwisko oraz poprawny e-mail osoby.']);
                }
                $c = db_one("SELECT id FROM crm_contacts WHERE crm_active = 1 AND type = 'osoba' AND lower(email) = ? ORDER BY id LIMIT 1", [$email]);
                $in['crm_contact_id'] = $c ? (int)$c['id'] : CrmManager::createContact(['type' => 'osoba', 'imie_nazwisko' => $name, 'email' => $email,
                    'telefon' => trim((string)($in['phone'] ?? '')) ?: null, 'source' => 'praktyki', 'created_by' => $this->uid()]);
            }
            $org = trim((string)($in['organization_name'] ?? ''));
            $in['crm_organization_id'] = $org !== '' ? InternshipService::organizationId($org, (string)($in['type'] ?? ''), true) : null;
            $id = InternshipService::save($id, $in, $this->uid());
            flash_set('success', 'Zapisano praktykę.');
            return $this->back('praktyki.show', ['id' => $id]);
        } catch (InternshipValidationException $e) {
            $_SESSION['internship_form_errors'] = $e->errors;
            $_SESSION['internship_form_old'] = $in;
            return $this->back($id ? 'praktyki.edit' : 'praktyki.create', $id ? ['id' => $id] : []);
        }
    }

    public function status(int $id): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id) {
            $note = trim((string)($_POST['note'] ?? ''));
            $mail = !empty($_POST['send_mail']);
            $sent = InternshipService::setStatus($id, (string)($_POST['status'] ?? ''), $this->uid(), $note, $mail, $mail && !empty($_POST['note_in_mail']) ? $note : '');
            flash_set('success', 'Zmieniono status.' . ($mail ? ($sent ? ' Wysłano e-mail do osoby.' : ' E-mail nie został wysłany (brak adresu albo powiadomienia wyłączone).') : ''));
        }, 'praktyki.show', ['id' => $id]);
    }

    public function logAdd(int $id): ?string
    {
        $i = $this->load($id, true);
        return $this->guard(function () use ($i) {
            InternshipService::addLog($i, $_POST, 'panel', $this->uid());
            flash_set('success', 'Dodano zatwierdzony wpis do dziennika.');
        }, 'praktyki.show', ['id' => $id], '#dziennik');
    }

    public function logReview(int $id, int $logId): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id, $logId) {
            if (!db_one("SELECT 1 AS x FROM internship_logs WHERE id = ? AND internship_id = ?", [$logId, $id])) throw new RuntimeException('Wpis nie należy do tej praktyki.');
            InternshipService::reviewLog($logId, ($_POST['decision'] ?? '') === 'approve', $this->uid(), trim((string)($_POST['note'] ?? '')));
            flash_set('success', ($_POST['decision'] ?? '') === 'approve' ? 'Zatwierdzono wpis.' : 'Odrzucono wpis.');
        }, 'praktyki.show', ['id' => $id], '#dziennik');
    }

    public function docGenerate(int $id): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id) {
            $u = current_user();
            $kind = (string)($_POST['kind'] ?? '');
            InternshipDocs::generate($id, $kind, $this->uid(), (string)($u['name'] ?? ''), !empty($_POST['share']), (int)($_POST['ezd_sprawa_id'] ?? 0));
            $mailed = $kind === 'podanie' && !empty($_POST['send_podanie']) ? InternshipService::sendApplicationForm($id, $this->uid()) : 0;
            flash_set('success', 'Wygenerowano dokument (DOCX z kodem i sumą SHA-256).' . ($mailed ? ' Wysłano kandydatowi e-mail z podaniem i nowym kodem dostępu.' : ''));
        }, 'praktyki.show', ['id' => $id], '#dokumenty');
    }

    public function docUpdate(int $id, int $docId): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id, $docId) {
            $sig = (string)($_POST['signature_status'] ?? '');
            $upd = ['shared' => empty($_POST['shared']) ? 0 : 1];
            if (in_array($sig, ['do_podpisu', 'podpisany', 'odrzucony', 'nie_wymaga'], true)) $upd['signature_status'] = $sig;
            db()->prepare("UPDATE internship_documents SET shared = ?, signature_status = COALESCE(?, signature_status) WHERE id = ? AND internship_id = ?")
                ->execute([$upd['shared'], $upd['signature_status'] ?? null, $docId, $id]);
            InternshipService::event($id, 'dokument', 'Zmiana dokumentu #' . $docId . ': ' . json_encode($upd), $this->uid());
            flash_set('success', 'Zapisano dokument.');
        }, 'praktyki.show', ['id' => $id], '#dokumenty');
    }

    public function docDownload(int $id, int $docId): ?string
    {
        $this->load($id);
        $d = db_one("SELECT * FROM internship_documents WHERE id = ? AND internship_id = ?", [$docId, $id]);
        if (!$d || !$d['file_path']) { http_response_code(404); return 'Brak pliku.'; }
        InternshipDocs::stream($d);
    }

    public function docScan(int $id, int $docId): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id, $docId) {
            $d = db_one("SELECT * FROM internship_documents WHERE id = ? AND internship_id = ?", [$docId, $id]);
            if (!$d) throw new InternshipValidationException(['scan' => 'Nie ma takiego dokumentu.']);
            InternshipDocs::storeScan($d, $_FILES['scan'] ?? [], $this->uid());
            flash_set('success', 'Wgrano skan „' . $d['title'] . '”. Status podpisu: podpisany.');
        }, 'praktyki.show', ['id' => $id], '#dokumenty');
    }

    public function docOriginal(int $id, int $docId): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id, $docId) {
            $on = !empty($_POST['received']);
            db()->prepare("UPDATE internship_documents SET original_received_at = " . ($on ? "datetime('now')" : 'NULL') . ", original_received_by = ? WHERE id = ? AND internship_id = ?")
                ->execute([$on ? $this->uid() : null, $docId, $id]);
            InternshipService::event($id, 'oryginal', ($on ? 'Oryginał otrzymany' : 'Cofnięto „oryginał otrzymany”') . ' — dokument #' . $docId, $this->uid());
            flash_set('success', $on ? 'Zapisano: oryginał otrzymany.' : 'Cofnięto oznaczenie oryginału.');
        }, 'praktyki.show', ['id' => $id], '#dokumenty');
    }

    public function ezdCase(int $id): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id) {
            $sid = InternshipEzd::ensureCase($id, $this->uid());
            if (!$sid) throw new InternshipValidationException(['ezd' => 'Nie udało się założyć koszulki EZD — szczegóły w historii praktyki.']);
            flash_set('success', 'Koszulka EZD jest gotowa.');
        }, 'praktyki.show', ['id' => $id]);
    }

    public function docScanDownload(int $id, int $docId): ?string
    {
        $this->load($id);
        $d = db_one("SELECT * FROM internship_documents WHERE id = ? AND internship_id = ?", [$docId, $id]);
        if (!$d || !$d['scan_path']) { http_response_code(404); return 'Brak skanu.'; }
        InternshipDocs::streamScan($d);
    }

    public function token(int $id): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id) {
            $_SESSION['internship_token_once'][$id] = InternshipService::issueToken($id, $this->uid(), max(1, min(180, (int)($_POST['days'] ?? 30))));
            flash_set('success', 'Wydano token dostępu. Skopiuj go teraz — nie pokażemy go ponownie.');
        }, 'praktyki.show', ['id' => $id], '#dostep');
    }

    public function tokenRevoke(int $id): ?string
    {
        $this->load($id, true);
        return $this->guard(function () use ($id) {
            InternshipService::revokeTokens($id);
            db_update('internships', ['portal_access' => 0], $id);
            InternshipService::event($id, 'dostep', 'Wyłączono dostęp do panelu WWW', $this->uid());
            flash_set('success', 'Wyłączono dostęp do panelu praktyk.');
        }, 'praktyki.show', ['id' => $id], '#dostep');
    }

    public function task(int $id): ?string
    {
        $i = $this->load($id, true);
        return $this->guard(function () use ($i) {
            $title = trim((string)($_POST['title'] ?? ''));
            if ($title === '') throw new InternshipValidationException(['title' => 'Podaj tytuł zadania.']);
            $due = trim((string)($_POST['due_date'] ?? ''));
            InternshipService::createTask($i, $title, InternshipService::isDate($due) ? $due : null, $this->uid());
            flash_set('success', 'Dodano zadanie w module Zadania.');
        }, 'praktyki.show', ['id' => $id], '#zadania');
    }
}
