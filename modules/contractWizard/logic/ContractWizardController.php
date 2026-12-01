<?php
declare(strict_types=1);

/**
 * modules/contractWizard/logic/ContractWizardController.php — kreator umów z dowolnego wzoru.
 * Wzory i dokumenty trzyma generator dokumentów (gen_templates / gen_documents, modules/doc_generator), podpis — modules/eSign.
 * Kreator nie ma własnych tabel: dokument z kreatora to zwykły dokument generatora (widać go też w /generator).
 */
require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESign.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESignSources.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESignPanelController.php';
require_once __DIR__ . '/WizardHooks.php';

final class ContractWizardController
{
    private const VIEW = __DIR__ . '/../view/';

    public function index(): string
    {
        $all = DocGenStore::templates(true);
        $byCat = [];
        foreach ($all as $t) $byCat[$t['category'] !== '' ? $t['category'] : 'Inne'][] = $t;
        return Router::view(self::VIEW . 'index.php', ['byCat' => $byCat, 'flash' => $this->take()]);
    }

    /**
     * ?klient=N (np. z Panelu Licencji albo stud-claude: „Załóż umowę WU”): pola z atrybutem 'client' z karty uczestnika TI
     * (te same dane co generator/client.php, 'id' = numer uczestnika). ?oferta=claude: program i partner dla Claude for Nonprofit.
     */
    private static function prefillClient(array $defs, array $values, int $cid): array
    {
        require_once dirname(__DIR__, 2) . '/ti_training_contract/logic/trainingContractStore.php';
        $d = TiTrainingContractStore::fromClient($cid);
        if (!$d) return $values;
        $src = ['id' => (string)$cid, 'name' => (string)($d['imie_nazwisko'] ?? ''), 'pesel' => (string)($d['pesel'] ?? ''), 'adres' => (string)($d['adres'] ?? ''),
                'email' => (string)($d['email'] ?? ''), 'telefon' => (string)($d['telefon'] ?? ''), 'plec' => (string)($d['plec'] ?? 'K')];
        foreach ($defs as $k => $f) {
            $c = (string)($f['client'] ?? '');
            if ($c !== '' && ($src[$c] ?? '') !== '' && trim((string)($values[$k] ?? '')) === '') $values[$k] = $src[$c];
        }
        if (($_GET['oferta'] ?? '') === 'claude') {
            if (array_key_exists('program', $values) && trim((string)$values['program']) === '') $values['program'] = 'Claude for Nonprofit';
            if (array_key_exists('partner', $values) && trim((string)$values['partner']) === '') $values['partner'] = 'Goodstack';
        }
        return $values;
    }

    public function form(int $tpl, array $state = []): string
    {
        $t = DocGenStore::template($tpl);
        if (!$t || !(int)$t['is_active']) { http_response_code(404); return $this->notFound(); }
        $doc = null;
        $docId = (int)($state['doc_id'] ?? $_GET['doc'] ?? 0);
        if ($docId) {
            $doc = DocGenStore::document($docId);
            if (!$doc || (int)$doc['template_id'] !== $tpl) $doc = null;
        }
        $values = $state['values'] ?? null;
        if ($values === null) {
            $values = [];
            if ($doc) $values = $doc['values'];
            else foreach ($t['fields_def'] as $k => $f) $values[$k] = DocGenStore::defaultValue($f);
            if (!$doc && (int)($_GET['klient'] ?? 0) > 0) $values = self::prefillClient($t['fields_def'], $values, (int)$_GET['klient']);
        }
        $groups = [];
        foreach ($t['fields_def'] as $f) $groups[$f['group']][] = $f;
        return Router::view(self::VIEW . 'form.php', [
            'tpl' => $t, 'doc' => $doc, 'values' => $values, 'groups' => $groups, 'sug' => DocGenStore::suggestions($tpl, $t['fields_def']),
            'title' => (string)($state['title'] ?? ($doc['title'] ?? '')), 'errors' => $state['errors'] ?? [], 'me' => $this->me(),
            'signerRows' => $state['signers'] ?? [], 'message' => (string)($state['message'] ?? ''), 'expires' => (int)($state['expires'] ?? 14),
            'step' => (string)($state['step'] ?? ''),
        ]);
    }

    public function preview(int $tpl): array
    {
        $t = DocGenStore::template($tpl);
        if (!$t) return ['html' => ''];
        [$values] = DocGenStore::collect($t['fields_def'], $_POST);
        $built = DocGenStore::build($t, $values);
        return ['html' => DocGenEngine::bodyHtml($built['blocks'])];
    }

    public function save(int $tpl): ?string
    {
        $t = DocGenStore::template($tpl);
        if (!$t || !(int)$t['is_active']) { http_response_code(404); return $this->notFound(); }
        $send = ($_POST['act'] ?? '') === 'send';
        [$values, $errs] = DocGenStore::collect($t['fields_def'], $_POST);
        $title = trim((string)($_POST['title'] ?? '')) ?: DocGenStore::defaultTitle($t, $values);
        $docId = (int)($_POST['doc_id'] ?? 0);
        if ($docId) { $d = DocGenStore::document($docId); if (!$d || (int)$d['template_id'] !== $tpl || $d['status'] === 'podpisany') $docId = 0; }
        $signers = ESignPanelController::signersFromPost($_POST);
        $state = ['values' => $values, 'title' => (string)($_POST['title'] ?? ''), 'signers' => $this->signerRows($signers), 'message' => (string)($_POST['message'] ?? ''),
                  'expires' => (int)($_POST['expires_days'] ?? 14), 'doc_id' => $docId];

        $hook = WizardHooks::for((string)$t['slug']);
        if ($send && $hook) $errs = array_merge($errs, $hook::validate($values));
        $hard = array_values(array_filter($errs, fn($e) => str_contains($e, 'format daty')));
        if ($hard || ($send && $errs)) return $this->form($tpl, $state + ['errors' => $send ? $errs : $hard, 'step' => 'dane']);
        if ($send) {
            try { ESign::validateSigners($signers); }
            catch (\Throwable $e) { return $this->form($tpl, $state + ['errors' => [$e->getMessage()], 'step' => 'podpis']); }
        }

        $me = $this->me();
        $docId = DocGenStore::saveDocument($docId, $tpl, $title, $values, $send ? 'gotowy' : 'szkic', $me['id'], $me['name']);
        if (!$send) {
            flash_set($errs ? 'warning' : 'success', $errs ? 'Zapisano szkic. Do uzupełnienia: ' . implode(' ', $errs) : 'Zapisano szkic umowy. Możesz do niego wrócić z listy w generatorze dokumentów.');
            header('Location: ' . rtrim(APP_URL, '/') . '/generator/view.php?id=' . $docId, true, 303);
            return null;
        }
        try {
            // ponowna wysyłka tego samego dokumentu: poprzednia koperta „w trakcie” przestaje działać (inaczej dwa żywe obiegi jednej umowy)
            foreach (ESign::forSource('gen_doc', $docId) as $old) {
                if ($old['status'] === 'w_toku') ESign::cancel((int)$old['id'], ['id' => $me['id'], 'name' => $me['name']], 'zastąpiona nową wysyłką tego dokumentu');
            }
            if ($hook) $values = $hook::beforeSend($docId, $values, $me);   // np. numer umowy i wpis w Rejestrze Umów — przed złożeniem PDF
            $src = ESignSources::genDocPdf($docId);
            $envId = ESign::create(['title' => $title, 'message' => $state['message'], 'source_type' => 'gen_doc', 'source_id' => $docId,
                                    'expires_days' => $state['expires'], 'original_name' => ESign::fileName($title) . '.pdf'],
                                   $src['pdf'], $signers, ['id' => $me['id'], 'name' => $me['name']]);
            if ($hook) $hook::afterSend($docId, $envId);
        } catch (\Throwable $e) {
            return $this->form($tpl, array_merge($state, ['doc_id' => $docId, 'errors' => ['Dokument zapisano, ale nie wysłano do podpisu: ' . $e->getMessage()], 'step' => 'podpis']));
        }
        $_SESSION['esignPanelFlash'] = ['type' => 'success', 'msg' => 'Umowa zapisana i wysłana do podpisu. Zaproszenia dostały osoby z pierwszej kolejności.'];
        header('Location: ' . rtrim(APP_URL, '/') . '/podpis/panel/' . $envId, true, 303);
        return null;
    }

    // ── pomocnicze ──

    private function signerRows(array $signers): array
    {
        return array_map(fn($s) => ['name' => $s['name'], 'email' => $s['email'], 'phone' => $s['phone'], 'auth' => $s['auth'], 'ord' => $s['ord'],
                                    'role' => $s['role_label'], 'user_id' => $s['user_id']], $signers);
    }

    private function me(): array
    {
        $u = current_user() ?? [];
        $row = !empty($u['id']) ? db_one("SELECT id, name, email, phone_number FROM users WHERE id = ?", [(int)$u['id']]) : null;
        return ['id' => (int)($u['id'] ?? 0), 'name' => (string)($row['name'] ?? $u['name'] ?? ''), 'email' => (string)($row['email'] ?? ''), 'phone' => (string)($row['phone_number'] ?? '')];
    }

    private function notFound(): string
    {
        $this->flash('warning', 'Nie ma takiego wzoru albo jest wyłączony.');
        header('Location: ' . route('cw.index'), true, 303);
        return '';
    }

    private function flash(string $type, string $msg): void { $_SESSION['cwFlash'] = ['type' => $type, 'msg' => $msg]; }
    private function take(): ?array { $f = $_SESSION['cwFlash'] ?? null; unset($_SESSION['cwFlash']); return $f; }
}
