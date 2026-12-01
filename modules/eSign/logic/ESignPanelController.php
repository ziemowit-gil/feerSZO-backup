<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignPanelController.php — /podpis/panel: koperty do podpisu (redaktor, administrator).
 */
require_once __DIR__ . '/ESignSources.php';
require_once __DIR__ . '/ESignContracts.php';

final class ESignPanelController
{
    private const VIEW = __DIR__ . '/../view/';
    private const K_FLASH = 'esignPanelFlash';

    public function index(): string
    {
        $status = (string)($_GET['status'] ?? '');
        $q = trim((string)($_GET['q'] ?? ''));
        $list = ESign::envelopes($status, $q);
        // osoby i postęp dla wszystkich kopert listy jednym zapytaniem
        $people = [];
        if ($list) {
            $ids = array_map(fn($e) => (int)$e['id'], $list);
            foreach (db_all("SELECT envelope_id, name, status, ord FROM esign_signers WHERE envelope_id IN (" . implode(',', $ids) . ") ORDER BY ord, id") as $s) $people[(int)$s['envelope_id']][] = $s;
        }
        $tabs = ['' => 0];
        foreach (db_all("SELECT status, COUNT(*) AS n FROM esign_envelopes GROUP BY status") as $r) { $tabs[(string)$r['status']] = (int)$r['n']; $tabs[''] += (int)$r['n']; }
        return Router::view(self::VIEW . 'panel/index.php', ['list' => $list, 'people' => $people, 'tabs' => $tabs, 'status' => $status, 'q' => $q, 'flash' => $this->take()]);
    }

    public function create(): string
    {
        ESign::migrate();
        $genId = (int)($_GET['gen_doc'] ?? 0);
        $gen = null;
        if ($genId) {
            require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';
            DocGenStore::migrate();
            $gen = DocGenStore::document($genId);
        }
        // umowa z modułu Umowy: ?umowa=zlecenie&id=5 — druga strona z danych umowy, PDF z pliku umowy albo wydruku
        $contract = null;
        $cType = (string)($_GET['umowa'] ?? '');
        if ($cType !== '' && ($cRow = ESignContracts::row($cType, (int)($_GET['id'] ?? 0)))) {
            $contract = ['type' => $cType, 'id' => (int)$cRow['id'], 'row' => $cRow, 'title' => ESignContracts::title($cType, $cRow),
                         'source' => ESignContracts::pdfSource($cRow), 'signer' => ESignContracts::signer($cRow)];
        }
        $old = $_SESSION['esignOld'] ?? null;
        unset($_SESSION['esignOld']);
        return Router::view(self::VIEW . 'panel/create.php', ['gen' => $gen, 'contract' => $contract, 'me' => $this->me(), 'flash' => $this->take(), 'old' => $old]);
    }

    public function store(): ?string
    {
        $genId = (int)($_POST['gen_doc'] ?? 0);
        $cType = (string)($_POST['umowa'] ?? '');
        $cId = (int)($_POST['umowa_id'] ?? 0);
        try {
            if ($cType !== '') {
                $cRow = ESignContracts::row($cType, $cId);
                if (!$cRow) throw new RuntimeException('Nie ma takiej umowy.');
                $pdf = ESignContracts::pdf($cType, $cRow);
                $title = trim((string)($_POST['title'] ?? '')) ?: ESignContracts::title($cType, $cRow);
                $name = ESign::fileName($title) . '.pdf';
                $type = 'contract_' . $cType; $sid = $cId;
            } elseif ($genId) {
                $src = ESignSources::genDocPdf($genId);
                $pdf = $src['pdf']; $name = ESign::fileName($src['title']) . '.pdf';
                $title = trim((string)($_POST['title'] ?? '')) ?: $src['title'];
                $type = 'gen_doc'; $sid = $genId;
            } else {
                $up = ESignSources::uploadedPdf('pdf');
                $pdf = $up['pdf']; $name = $up['name'];
                $title = trim((string)($_POST['title'] ?? '')) ?: preg_replace('/\.pdf$/i', '', $name);
                $type = 'upload'; $sid = null;
            }
            $id = ESign::create(['title' => $title, 'message' => (string)($_POST['message'] ?? ''), 'source_type' => $type, 'source_id' => $sid,
                                 'expires_days' => (int)($_POST['expires_days'] ?? 14), 'original_name' => $name],
                                $pdf, self::signersFromPost($_POST), $this->by());
            if ($genId) { try { db_exec("UPDATE gen_documents SET status = 'gotowy' WHERE id = ? AND status = 'szkic'", [$genId]); } catch (\Throwable $e) {} }
        } catch (\Throwable $e) {
            $this->flash('danger', $e->getMessage());
            $_SESSION['esignOld'] = $_POST;
            header('Location: ' . route('esign.create', $cType !== '' ? ['umowa' => $cType, 'id' => $cId] : ($genId ? ['gen_doc' => $genId] : [])), true, 303);
            return null;
        }
        $this->flash('success', 'Wysłano do podpisu. Zaproszenia dostały osoby z pierwszej kolejności.');
        header('Location: ' . route('esign.show', ['id' => $id]), true, 303);
        return null;
    }

    public function show(int $id): string
    {
        $e = ESign::envelope($id);
        if (!$e) { http_response_code(404); return 'Nie ma takiej koperty.'; }
        $me = $this->me();
        $mine = null;
        foreach (ESign::signers($id) as $s) {
            if ((int)($s['user_id'] ?? 0) === (int)$me['id'] && ESign::isTurn($e, $s)) $mine = $s;
        }
        return Router::view(self::VIEW . 'panel/show.php', ['e' => $e, 'signers' => ESign::signers($id), 'events' => ESign::events($id),
            'chainOk' => ESign::chainOk($id), 'mine' => $mine, 'flash' => $this->take()]);
    }

    public function file(int $id): ?string
    {
        $e = ESign::envelope($id);
        if (!$e) { http_response_code(404); return 'Nie ma takiej koperty.'; }
        $final = ($_GET['co'] ?? '') === 'podpisany' && !empty($e['final_path']);
        ESignPublicController::sendPdfFile(ESign::path((string)($final ? $e['final_path'] : $e['original_path'])),
            ESign::fileName((string)$e['title']) . ($final ? '_podpisany' : '') . '.pdf', isset($_GET['pobierz']));
        return null;
    }

    public function resend(int $id, int $sid): ?string
    {
        try {
            $s = db_one("SELECT * FROM esign_signers WHERE id = ? AND envelope_id = ?", [$sid, $id]);
            if (!$s) throw new RuntimeException('Brak podpisującego.');
            if ($s['status'] === 'czeka') throw new RuntimeException('Ta osoba czeka na swoją kolej — zaproszenie pójdzie samo, gdy podpiszą poprzednie.');
            ESign::invite($sid, true, false, 'link_dla_zalogowanego', true);   // ponowna wysyłka przez nadawcę zdejmuje blokadę po zbyt wielu kodach
            $this->flash('success', 'Wysłano ponownie zaproszenie do: ' . $s['name'] . '. Poprzedni link przestał działać.');
        } catch (\Throwable $e) { $this->flash('danger', $e->getMessage()); }
        return $this->toShow($id);
    }

    public function cancel(int $id): ?string
    {
        try {
            ESign::cancel($id, $this->by(), (string)($_POST['reason'] ?? ''));
            $this->flash('success', 'Anulowano. Linki do podpisu przestały działać.');
        } catch (\Throwable $e) { $this->flash('danger', $e->getMessage()); }
        return $this->toShow($id);
    }

    /** Zalogowany podpisujący: nowy link do własnego podpisu (bez czekania na e-mail). */
    public function signSelf(int $id): ?string
    {
        $me = $this->me();
        $e = ESign::envelope($id);
        foreach ($e ? ESign::signers($id) : [] as $s) {
            if ((int)($s['user_id'] ?? 0) === (int)$me['id'] && $me['email'] !== '' && strtolower(trim((string)$s['email'])) === strtolower(trim($me['email'])) && ESign::isTurn($e, $s)) {
                header('Location: ' . ESign::invite((int)$s['id'], false), true, 303);
                return null;
            }
        }
        $this->flash('danger', 'Nie ma tu Twojego podpisu do złożenia.');
        return $this->toShow($id);
    }

    public function rebuild(int $id): ?string
    {
        if (!is_admin()) { $this->flash('danger', 'Tylko administrator.'); return $this->toShow($id); }
        try { ESign::rebuildFinal($id); $this->flash('success', 'Złożono ponownie dokument końcowy i wysłano egzemplarze.'); }
        catch (\Throwable $e) { $this->flash('danger', $e->getMessage()); }
        return $this->toShow($id);
    }

    /** Administrator: kody SMS włączone / wyłączone (domyślnie wyłączone — kod idzie e-mailem). */
    public function smsToggle(): ?string
    {
        if (!is_admin()) { $this->flash('danger', 'Tylko administrator.'); header('Location: ' . route('esign.index'), true, 303); return null; }
        $on = ($_POST['on'] ?? '') === '1' ? '1' : '0';
        if (db_one("SELECT 1 FROM settings WHERE key_ = 'esign_sms_enabled'")) db_exec("UPDATE settings SET value = ? WHERE key_ = 'esign_sms_enabled'", [$on]);
        else db_exec("INSERT INTO settings (key_, value) VALUES ('esign_sms_enabled', ?)", [$on]);
        if (function_exists('audit_log')) { try { audit_log('esign.sms_toggle', ['on' => $on]); } catch (\Throwable $e) {} }
        $this->flash('success', $on === '1' ? 'Kody SMS włączone. Domyślnie kod nadal idzie e-mailem, SMS można wybrać przy osobie.' : 'Kody SMS wyłączone. Wszystkie kody idą e-mailem.');
        header('Location: ' . route('esign.index'), true, 303);
        return null;
    }

    /** Ustawienia przypomnień o niepodpisanych dokumentach (agent CRON esign_reminders). */
    public function remindSettings(): ?string
    {
        if (!is_admin()) { $this->flash('danger', 'Tylko administrator.'); header('Location: ' . route('esign.index'), true, 303); return null; }
        require_once __DIR__ . '/ESignReminders.php';
        $on = !empty($_POST['enabled']); $every = (int)($_POST['every'] ?? 3); $max = (int)($_POST['max'] ?? 3);
        ESignReminders::save($on, $every, $max);
        if (function_exists('audit_log')) { try { audit_log('esign.reminders', ['on' => $on, 'every' => $every, 'max' => $max]); } catch (\Throwable $e) {} }
        $c = ESignReminders::settings();
        $this->flash('success', $c['enabled'] ? 'Przypomnienia włączone: co ' . $c['every'] . ' dni, najwyżej ' . $c['max'] . ' razy, plus ostatnie na ' . ESignReminders::LAST_CALL_DAYS . ' dni przed terminem.' : 'Przypomnienia wyłączone.');
        header('Location: ' . route('esign.index'), true, 303);
        return null;
    }

    // ── pomocnicze ──

    /** Wiersze podpisujących z formularza (tablice signer[name][], …). */
    public static function signersFromPost(array $p): array
    {
        $g = $p['signer'] ?? [];
        $out = [];
        foreach (($g['name'] ?? []) as $i => $_) {
            $out[] = ['name' => $g['name'][$i] ?? '', 'email' => $g['email'][$i] ?? '', 'phone' => $g['phone'][$i] ?? '', 'auth' => $g['auth'][$i] ?? 'sms',
                      'ord' => $g['ord'][$i] ?? 1, 'role_label' => $g['role'][$i] ?? '', 'user_id' => $g['user_id'][$i] ?? 0];
        }
        // powiązanie z kontem SZO („Podpisz teraz” z panelu) tylko dla zalogowanej osoby i tylko w wierszu z jej własnym adresem e-mail —
        // user_id z formularza nie może przypisać cudzego podpisu do konta pracownika
        $u = current_user() ?? [];
        $myId = (int)($u['id'] ?? 0);
        $myMail = $myId ? strtolower(trim((string)(db_one("SELECT email FROM users WHERE id = ?", [$myId])['email'] ?? ''))) : '';
        foreach ($out as &$r) {
            $r['user_id'] = ($myId && (int)$r['user_id'] === $myId && $myMail !== '' && strtolower(trim((string)$r['email'])) === $myMail) ? $myId : 0;
        }
        unset($r);
        return $out;
    }

    private function me(): array
    {
        $u = current_user() ?? [];
        $row = !empty($u['id']) ? db_one("SELECT id, name, email, phone_number FROM users WHERE id = ?", [(int)$u['id']]) : null;
        return ['id' => (int)($u['id'] ?? 0), 'name' => (string)($row['name'] ?? $u['name'] ?? ''), 'email' => (string)($row['email'] ?? ''), 'phone' => (string)($row['phone_number'] ?? '')];
    }

    private function by(): array { $m = $this->me(); return ['id' => $m['id'], 'name' => $m['name']]; }

    private function toShow(int $id): ?string { header('Location: ' . route('esign.show', ['id' => $id]), true, 303); return null; }

    private function flash(string $type, string $msg): void { $_SESSION[self::K_FLASH] = ['type' => $type, 'msg' => $msg]; }

    private function take(): ?array { $f = $_SESSION[self::K_FLASH] ?? null; unset($_SESSION[self::K_FLASH]); return $f; }
}
