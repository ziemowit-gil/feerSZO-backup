<?php
/**
 * api/ajax.php — Ogólny endpoint AJAX dla szybkich akcji in-page
 *
 * POST: action, id, type, value, _csrf
 * Response: {ok: bool, msg: string, data: object}
 *
 * Obsługiwane akcje:
 *   set_status         — zmiana statusu umowy
 *   set_favorite       — toggle ulubione/przypięte
 *   read_message       — oznacz wątek jako przeczytany
 *   dismiss_notification — oznacz powiadomienie jako przeczytane
 */
define('SKIP_CONSENT_CHECK', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/approval.php';
require_once dirname(__DIR__) . '/includes/messages.php';
require_once dirname(__DIR__) . '/includes/notifications.php';
require_once dirname(__DIR__) . '/includes/rozliczenia.php';
require_once dirname(__DIR__) . '/includes/zlecenie_rachunki.php';
require_once dirname(__DIR__) . '/includes/ksiegowy_email.php';
require_once dirname(__DIR__) . '/includes/guardian_consent.php';
require_once dirname(__DIR__) . '/includes/wolontariat_schema.php';
require_once dirname(__DIR__) . '/includes/contract_transitions.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

// ── Auth ──────────────────────────────────────────────────────────────────────
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'msg' => 'Method not allowed']);
    exit;
}

csrf_check();

$action = trim($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);
$type   = trim($_POST['type'] ?? '');
$value  = trim($_POST['value'] ?? '');

// ── Helpers ───────────────────────────────────────────────────────────────────
function ajax_ok(array $data = [], string $msg = ''): void {
    echo json_encode(['ok' => true, 'msg' => $msg] + $data);
    exit;
}

function ajax_err(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
}

// ── Routing ───────────────────────────────────────────────────────────────────
switch ($action) {

    // ── set_status ────────────────────────────────────────────────────────────
    case 'set_status': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        if (!$id)        ajax_err('Brak id');
        if (!$type)      ajax_err('Brak type');
        if (!$value)     ajax_err('Brak value');

        $table = 'umowy_' . $type;
        if (!isset(CONTRACT_TYPES[$type])) {
            ajax_err('Nieznany typ umowy: ' . $type);
        }

        if (!contractStatusExists($value, $type) || $value === 'aneks') {
            ajax_err('Nieznany status: ' . $value);
        }

        try {
            $row = db_one("SELECT * FROM {$table} WHERE id=?", [$id]);
        } catch (\Throwable $e) {
            ajax_err('Nie znaleziono umowy');
        }

        if (!$row) ajax_err('Nie znaleziono umowy');

        $old_status = $row['status'];
        if ($old_status === $value) {
            // Nic do zmiany — zwróć aktualny stan
            $st = contractStatusCfg($value);
            ajax_ok([
                'label'       => $st['label'],
                'badge_class' => $st['class'],
            ], 'Status niezmieniony');
        }

        // Walidacja dozwolonych przejść — edytorzy tylko do przodu, admini bez ograniczeń
        $is_admin = (current_user()['role'] ?? '') === 'admin';
        if (!$is_admin) {
            $allowed_next = status_allowed_next((string)$old_status, false, $type);
            if (!in_array($value, $allowed_next, true)) {
                $from_lbl = contractStatusLabel($old_status);
                $to_lbl   = contractStatusLabel($value);
                ajax_err('Niedozwolona zmiana: ' . $from_lbl . ' → ' . $to_lbl, 403);
            }
        }

        // Twarda macierz grup (Draft/Active/Blocked/Closed/Cancelled) + reguły
        // biznesowe (pełnoletność, rozliczenie zaliczki) — obowiązuje WSZYSTKICH,
        // także admina, w przeciwieństwie do miękkiej STATUS_TRANSITIONS wyżej.
        try {
            ContractStatusTransitionValidator::assertAllowed($old_status, $value, $row, $type);
        } catch (ContractTransitionException $e) {
            ajax_err($e->getMessage(), 422);
        }

        // Powierzenie: nowy etap wymaga plików (np. „Podpisana” → egzemplarz dwustronny) — z uzasadnieniem
        if ($type === 'powierzenie') {
            require_once dirname(__DIR__) . '/includes/powierzenie_pliki.php';
            if ($_braki = powierzenie_braki_plikow($value, $row)) {
                ajax_err('Nie zmieniono statusu. ' . implode(' ', $_braki) . ' Dołącz pliki w edycji umowy.', 422);
            }
        }

        try {
            db_update($table, ['status' => $value], $id);
            if (ContractStatusTransitionValidator::isBlockedGroupExit($old_status, $value)) {
                db_update($table, [
                    'is_blocked'   => 0,
                    'unblocked_by' => (int)current_user()['id'],
                    'unblocked_at' => date('Y-m-d H:i:s'),
                ], $id);
                log_contract_action($type, $id, (int)current_user()['id'], 'unblock',
                    'Odblokowano po potwierdzeniu zgody przedstawiciela ustawowego.');
            }
            log_contract_action(
                $type, $id,
                (int)current_user()['id'],
                'status_change',
                'Zmiana statusu: ' . $old_status . ' → ' . $value
            );
        } catch (\Throwable $e) {
            ajax_err('Błąd zapisu: ' . $e->getMessage());
        }

        $st = contractStatusCfg($value);
        $extra = [
            'label'       => $st['label'],
            'badge_class' => $st['class'],
        ];

        // Proces „Umowa do rozliczenia” — sygnał do otwarcia okienka rozliczenia
        if ($type === 'zlecenie' && $value === 'do rozliczenia') {
            // Dane z umowy i salda za poprzedni miesiąc — to samo źródło co ROZL_DEFAULTS na karcie umowy.
            $full = db_one("SELECT * FROM umowy_zlecenie WHERE id=?", [$id]) ?: [];
            $def  = rachunek_dane_defaults($full, $full ? zl_rozl_ledger($full) : null);
            $extra['open_rozliczenie'] = true;
            $extra['prefill'] = [
                'imie_nazwisko'  => $def['dla'],
                'adres'          => function_exists('address_format') ? (trim(address_format($full)) ?: $def['adres']) : $def['adres'],
                'data_umowy'     => $def['data_umowy'] !== '' ? date_pl($def['data_umowy']) : '',
                'kwota_brutto'   => $def['kwota'] !== '' ? str_replace(',', '.', $def['kwota']) : ($full['wynagrodzenie_brutto'] ?? ''),
                'liczba_godzin'  => $def['godziny'] !== '' ? $def['godziny'] : ($full['liczba_godzin_planowana'] ?? ''),
                'data_rachunku'  => $def['data'],
                'okres'          => $def['okres'],
                'powod'          => 'wynagrodzenie za realizację zlecenia — ' . $def['okres'],
            ];
        }
        ajax_ok($extra, 'Status zaktualizowany');
    }

    // ── rozliczenie_create — utwórz rekord rozliczenia + zapisz dane na umowie ───
    case 'rozliczenie_create': {
        if (!can_edit())        ajax_err('Brak uprawnień', 403);
        if ($type !== 'zlecenie') ajax_err('Nieobsługiwany typ umowy');
        if (!$id)               ajax_err('Brak id umowy');

        $contract = db_one("SELECT * FROM umowy_zlecenie WHERE id=?", [$id]);
        if (!$contract) ajax_err('Nie znaleziono umowy');
        if ($_dec = zl_rozl_grudzien($id)) {
            ajax_err('Grudzień ' . date('Y') . ' jest już rozliczony (rozliczenie #' . (int)$_dec['id'] . '). W tym roku nie można wystawić kolejnego rozliczenia tej umowy. Aby wystawić nowe, najpierw usuń rozliczenie za grudzień.');
        }

        $data_rachunku = trim($_POST['data_rachunku'] ?? '');
        $okres         = trim($_POST['okres'] ?? '');
        $kwota         = trim($_POST['kwota_brutto'] ?? '');
        $godziny       = trim($_POST['liczba_godzin'] ?? '');
        $powod         = trim($_POST['powod'] ?? '');
        $nie_wysylac   = !empty($_POST['nie_wysylac']) && $_POST['nie_wysylac'] !== '0';
        $uwagi         = trim($_POST['uwagi'] ?? '');

        $uid = (int)current_user()['id'];
        $rid = create_rozliczenie([
            'contract_id'   => $id,
            'data_rachunku' => $data_rachunku ?: null,
            'okres'         => $okres ?: null,
            'kwota_brutto'  => $kwota,
            'liczba_godzin' => $godziny ?: null,
            'powod'         => $powod ?: null,
            'nie_wysylac'   => $nie_wysylac,
            'uwagi'         => $uwagi ?: null,
        ], $uid);

        // Przepisz najświeższe dane rachunku na umowę (dla spójności widoku/PDF)
        db_update('umowy_zlecenie', [
            'data_rachunku'        => $data_rachunku ?: null,
            'okres_rachunku'       => $okres ?: null,
            'wynagrodzenie_brutto' => $kwota === '' ? $contract['wynagrodzenie_brutto'] : (float)$kwota,
        ], $id);

        log_contract_action('zlecenie', $id, $uid, 'rozliczenie_create',
            'Rozliczenie #' . $rid . ($okres ? ' za ' . $okres : ''));

        $rozl  = get_rozliczenie($rid);
        $tekst = ksiegowy_rachunek_email_text(rozliczenie_email_row($contract, $rozl));

        ajax_ok(['rozliczenie_id' => $rid, 'email_text' => $tekst, 'nie_wysylac' => $nie_wysylac ? 1 : 0], 'Rozliczenie zapisane');
    }

    // ── rozliczenie_send — wyślij blok e-mail do księgowego (kolejka) ───────────
    case 'rozliczenie_send': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rozliczenie_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rozliczenia');

        $rozl = get_rozliczenie($rid);
        if (!$rozl) ajax_err('Nie znaleziono rozliczenia');
        if (!empty($rozl['nie_wysylac'])) ajax_err('To rozliczenie oznaczono jako „nie wysyłać do księgowego”.');

        $ksieg = trim(db_one("SELECT value FROM settings WHERE key_='ksiegowy_email'")['value'] ?? '');
        if (!$ksieg || !filter_var($ksieg, FILTER_VALIDATE_EMAIL)) {
            ajax_err('Brak poprawnego adresu księgowego — uzupełnij go w Ustawieniach organizacji → Poczta.');
        }

        $contract = db_one("SELECT * FROM umowy_zlecenie WHERE id=?", [(int)$rozl['contract_id']]);
        if (!$contract) ajax_err('Nie znaleziono umowy');

        require_once dirname(__DIR__) . '/includes/mail_queue.php';
        $tekst   = ksiegowy_rachunek_email_text(rozliczenie_email_row($contract, $rozl));
        $org     = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Fundacja');
        $subject = 'Dane do rachunku — ' . ($contract['imie_nazwisko'] ?? '')
                 . ($contract['numer_umowy'] ? ' (' . $contract['numer_umowy'] . ')' : '');
        $body_html = '<div style="font-family:Segoe UI,Arial,sans-serif;white-space:pre-wrap;font-size:14px;color:#212529">'
                   . nl2br(h($tekst)) . '</div>';

        try {
            $mail_id = mail_queue_add($ksieg, '', $subject, $body_html, $tekst, 'zlecenie', (int)$rozl['contract_id'], '', true);
        } catch (\Throwable $e) {
            ajax_err('Błąd wysyłki: ' . $e->getMessage());
        }

        $uid = (int)current_user()['id'];
        rozliczenie_mark_sent($rid, $uid, $ksieg, $mail_id);
        log_contract_action('zlecenie', (int)$rozl['contract_id'], $uid, 'rozliczenie_sent',
            'Rozliczenie #' . $rid . ' → ' . $ksieg);

        ajax_ok(['sent_to' => $ksieg], 'Wysłano do księgowego: ' . $ksieg);
    }

    // ── rozliczenie_settle — oznacz rozliczenie jako rozliczone ─────────────────
    case 'rozliczenie_settle': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rozliczenie_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rozliczenia');

        $rozl = get_rozliczenie($rid);
        if (!$rozl) ajax_err('Nie znaleziono rozliczenia');

        $uid = (int)current_user()['id'];
        rozliczenie_mark_settled($rid, $uid);
        log_contract_action('zlecenie', (int)$rozl['contract_id'], $uid, 'rozliczenie_settled',
            'Rozliczenie #' . $rid . ' oznaczone jako rozliczone');

        ajax_ok([], 'Oznaczono jako rozliczone');
    }

    // ── rozliczenie_notify — wyślij e-mail do zleceniobiorcy z linkiem do rachunku ─
    case 'rozliczenie_notify': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rozliczenie_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rozliczenia');

        $rozl = get_rozliczenie($rid);
        if (!$rozl) ajax_err('Nie znaleziono rozliczenia');
        if (($rozl['status'] ?? '') === 'anulowane') ajax_err('Rozliczenie jest anulowane.');

        $contract = db_one("SELECT * FROM umowy_zlecenie WHERE id=?", [(int)$rozl['contract_id']]);
        if (!$contract) ajax_err('Nie znaleziono umowy');

        $email_zl = trim($contract['email'] ?? '');
        if (!$email_zl || !filter_var($email_zl, FILTER_VALIDATE_EMAIL)) {
            ajax_err('Zleceniobiorca nie ma adresu e-mail w umowie — uzupełnij go w zakładce Zleceniobiorca.');
        }

        // Generuj (lub pobierz istniejący) token dostępu
        $token       = rozliczenie_ensure_token($rid);
        $download_url = rtrim(APP_URL, '/') . '/contracts/zlecenie/rachunek_download.php?token=' . urlencode($token);

        require_once dirname(__DIR__) . '/includes/mail_queue.php';
        $org  = org_setting('org_name') ?: (defined('ORG_NAME') ? ORG_NAME : 'Organizacja');
        $numer = $contract['numer_umowy'] ?? '';
        $imie  = $contract['imie_nazwisko'] ?? '';
        $okres = $rozl['okres'] ? ' za ' . $rozl['okres'] : '';

        $subject = 'Rachunek do umowy zlecenie' . ($numer ? ' ' . $numer : '') . $okres . ' — ' . $org;

        $body_text = "Dzień dobry" . ($imie ? ', ' . $imie : '') . ",\n\n"
            . "przesyłamy informację, że rachunek do umowy zlecenie"
            . ($numer ? " ({$numer})" : '') . "{$okres} jest gotowy do pobrania.\n\n"
            . "Prosimy kliknąć poniższy link, aby pobrać i wydrukować rachunek:\n"
            . $download_url . "\n\n"
            . "Po wydrukowaniu należy podpisać rachunek i dostarczyć go do " . $org . ".\n\n"
            . "Pozdrawiamy,\n" . $org;

        $body_html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#212529;line-height:1.6">'
            . '<p>Dzień dobry' . ($imie ? ', ' . h($imie) : '') . ',</p>'
            . '<p>przesyłamy informację, że rachunek do umowy zlecenie'
            . ($numer ? ' (<strong>' . h($numer) . '</strong>)' : '') . h($okres) . ' jest gotowy do pobrania.</p>'
            . '<p style="margin:20px 0"><a href="' . h($download_url) . '" '
            . 'style="background:#2563eb;color:#fff;padding:10px 22px;border-radius:5px;text-decoration:none;font-weight:bold">'
            . '&#128462; Pobierz rachunek</a></p>'
            . '<p style="color:#555;font-size:13px">Link jest aktywny — możesz do niego wracać. '
            . 'Po wydrukowaniu prosimy podpisać i dostarczyć rachunek do ' . h($org) . '.</p>'
            . '<hr style="border:none;border-top:1px solid #e5e7eb;margin:20px 0">'
            . '<p style="color:#888;font-size:12px">' . h($org) . '</p>'
            . '</div>';

        try {
            $mail_id = mail_queue_add($email_zl, $imie, $subject, $body_html, $body_text,
                'zlecenie', (int)$rozl['contract_id'], '', true);
        } catch (\Throwable $e) {
            ajax_err('Błąd wysyłki: ' . $e->getMessage());
        }

        $uid = (int)current_user()['id'];
        rozliczenie_notify_mark($rid, $email_zl, $mail_id);
        log_contract_action('zlecenie', (int)$rozl['contract_id'], $uid, 'rozliczenie_notify',
            'Powiadomienie do zleceniobiorcy #' . $rid . ' → ' . $email_zl);

        ajax_ok(['sent_to' => $email_zl, 'download_url' => $download_url],
            'Wysłano powiadomienie do: ' . $email_zl);
    }

    // ── rozliczenie_delete — TRWAŁE usunięcie rozliczenia (admin + IKA + powód) ──
    case 'rozliczenie_delete': {
        if ((current_user()['role'] ?? '') !== 'admin') ajax_err('Tylko administrator może usuwać rozliczenia', 403);
        $rid    = (int)($_POST['rozliczenie_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $ika    = trim($_POST['ika'] ?? '');
        if (!$rid)          ajax_err('Brak id rozliczenia');
        if ($reason === '') ajax_err('Podaj powód usunięcia');
        if ($ika === '')    ajax_err('Podaj kod IKA');

        $rozl = get_rozliczenie($rid);
        if (!$rozl) ajax_err('Nie znaleziono rozliczenia');

        $uid = (int)current_user()['id'];
        require_once dirname(__DIR__) . '/includes/cpc.php';
        $vr = cpc_verify($uid, $ika);
        if (empty($vr['ok'])) {
            ajax_err(!empty($vr['blocked'])
                ? 'Kod IKA zablokowany po błędnych próbach — spróbuj później.'
                : 'Nieprawidłowy kod IKA.', 403);
        }

        delete_rozliczenie($rid);
        log_contract_action('zlecenie', (int)$rozl['contract_id'], $uid, 'rozliczenie_deleted',
            'Usunięto rozliczenie #' . $rid . ' (potwierdzone IKA). Powód: ' . $reason);

        ajax_ok([], 'Rozliczenie usunięte');
    }

    // ── rachunek_notify — powiadom zleceniobiorcę o rachunku (link z tokenem) ───
    case 'rachunek_notify': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rachunek_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rachunku');

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');

        $res = rachunek_notify_contractor($rid, (int)current_user()['id']);
        if (empty($res['ok'])) ajax_err($res['msg']);

        log_contract_action('zlecenie', (int)$rach['contract_id'], (int)current_user()['id'], 'rachunek_notify',
            'Powiadomienie o rachunku #' . $rid . ' → ' . $res['email']);

        ajax_ok(['sent_to' => $res['email'], 'url' => $res['url']], $res['msg']);
    }

    // ── rachunek_link — zwróć publiczny link do rachunku (do skopiowania) ───────
    case 'rachunek_link': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rachunek_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rachunku');

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');

        ajax_ok(['url' => rachunek_public_url($rid)], 'Link gotowy');
    }

    // ── rachunek_status — zmiana statusu rachunku ───────────────────────────────
    case 'rachunek_status': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid    = (int)($_POST['rachunek_id'] ?? 0);
        $status = trim($_POST['status'] ?? '');
        if (!$rid)                                     ajax_err('Brak id rachunku');
        if (!isset(ZLEC_RACHUNEK_STATUSES[$status]))   ajax_err('Nieznany status: ' . $status);

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');
        if ($rach['status'] === $status) ajax_ok([], 'Status niezmieniony');
        // Rachunek w obiegu EODoK/KDOK: status wynika z obiegu (akceptacja, płatność) — ręczna zmiana rozjechałaby rejestry.
        // Wyjątek: administrator (świadoma korekta, zapisana w historii umowy).
        if ((!empty($rach['edok_doc_id']) || !empty($rach['kdok_doc_id'])) && !is_admin()) {
            ajax_err('Rachunek jest w obiegu ' . (!empty($rach['edok_doc_id']) ? 'EdEK (' . ($rach['edok_number'] ?: '#' . $rach['edok_doc_id']) . ')' : 'KDOK')
                . ' — status zmienia się tam (akceptacja, płatność). Odrzucenie lub wycofanie dokumentu oddaje rachunek do umowy. Zmienić może administrator.');
        }

        rachunek_set_status($rid, $status, (int)current_user()['id']);
        log_contract_action('zlecenie', (int)$rach['contract_id'], (int)current_user()['id'], 'rachunek_status',
            'Rachunek #' . $rid . ': ' . rachunek_status_label($rach['status']) . ' → ' . rachunek_status_label($status));

        ajax_ok(['status' => $status], 'Status: ' . rachunek_status_label($status));
    }

    // ── rachunek_test_toggle — włącz/wyłącz tryb testowy rachunku ──────────────
    case 'rachunek_test_toggle': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid  = (int)($_POST['rachunek_id'] ?? 0);
        $test = !empty($_POST['test']);
        if (!$rid) ajax_err('Brak id rachunku');

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');

        $res = rachunek_set_test_mode($rid, $test);
        if (empty($res['ok'])) ajax_err($res['msg']);

        log_contract_action('zlecenie', (int)$rach['contract_id'], (int)current_user()['id'], 'rachunek_test_mode',
            'Rachunek #' . $rid . ($test ? ' oznaczony jako testowy' : ' — zdjęto oznaczenie testowe')
            . (!empty($res['numer']) ? ', numer ' . $res['numer'] : ''));

        ajax_ok(['test' => $test ? 1 : 0, 'numer' => $res['numer'] ?? ''], $res['msg']);
    }

    // ── rachunek_kdok — przekaż rachunek do EOD Dokumentów Księgowych ───────────
    case 'rachunek_kdok': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        $rid = (int)($_POST['rachunek_id'] ?? 0);
        if (!$rid) ajax_err('Brak id rachunku');

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');

        // Od EDOK_CUTOFF_RACHUNEK rachunki idą do EODoK, wcześniejsze — do KDOK.
        // Domyślnie obieg papierowy (akceptacja na papierze); elektroniczny — gdy wybrano w oknie.
        $res = rachunek_push_to_obieg($rid, (int)current_user()['id'], empty($_POST['elektroniczny']));
        if (empty($res['ok'])) ajax_err($res['msg']);

        log_contract_action('zlecenie', (int)$rach['contract_id'], (int)current_user()['id'], 'rachunek_kdok',
            'Rachunek #' . $rid . ' przekazany do obiegu księgowego jako ' . $res['number']);

        ajax_ok(['doc_id' => $res['doc_id'], 'number' => $res['number']], $res['msg']);
    }

    // ── rachunek_delete — TRWAŁE usunięcie rachunku (admin + IKA + powód) ───────
    case 'rachunek_delete': {
        if ((current_user()['role'] ?? '') !== 'admin') ajax_err('Tylko administrator może usuwać rachunki', 403);
        $rid    = (int)($_POST['rachunek_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $ika    = trim($_POST['ika'] ?? '');
        if (!$rid)          ajax_err('Brak id rachunku');
        if ($reason === '') ajax_err('Podaj powód usunięcia');
        if ($ika === '')    ajax_err('Podaj kod IKA');

        $rach = get_rachunek($rid);
        if (!$rach) ajax_err('Nie znaleziono rachunku');
        if (!empty($rach['edok_doc_id']) || !empty($rach['kdok_doc_id'])) {
            ajax_err('Rachunek jest w obiegu ' . (!empty($rach['edok_doc_id']) ? 'EdEK (' . ($rach['edok_number'] ?: '#' . $rach['edok_doc_id']) . ')' : 'KDOK')
                . ' — najpierw wycofaj albo odrzuć dokument, inaczej zostałby dokument bez rachunku.');
        }

        $uid = (int)current_user()['id'];
        require_once dirname(__DIR__) . '/includes/cpc.php';
        $vr = cpc_verify($uid, $ika);
        if (empty($vr['ok'])) {
            ajax_err(!empty($vr['blocked'])
                ? 'Kod IKA zablokowany po błędnych próbach — spróbuj później.'
                : 'Nieprawidłowy kod IKA.', 403);
        }

        delete_rachunek($rid);
        log_contract_action('zlecenie', (int)$rach['contract_id'], $uid, 'rachunek_deleted',
            'Usunięto rachunek #' . $rid . ' (potwierdzone IKA). Powód: ' . $reason);

        ajax_ok([], 'Rachunek usunięty');
    }

    // ── set_favorite ──────────────────────────────────────────────────────────
    case 'set_favorite': {
        if (!can_edit()) ajax_err('Brak uprawnień', 403);
        if (!$id)        ajax_err('Brak id');
        if (!$type)      ajax_err('Brak type');

        if (!isset(CONTRACT_TYPES[$type])) {
            ajax_err('Nieznany typ umowy: ' . $type);
        }

        $table = 'umowy_' . $type;

        // Dodaj kolumnę jeśli nie istnieje (bezpieczny try/catch)
        try {
            db()->exec("ALTER TABLE {$table} ADD COLUMN is_favorite INTEGER NOT NULL DEFAULT 0");
        } catch (\Throwable $e) {
            // Kolumna już istnieje — ignoruj
        }

        try {
            $row = db_one("SELECT is_favorite FROM {$table} WHERE id=?", [$id]);
        } catch (\Throwable $e) {
            ajax_err('Nie znaleziono umowy');
        }

        if (!$row) ajax_err('Nie znaleziono umowy');

        $new_fav = $row['is_favorite'] ? 0 : 1;

        try {
            db_update($table, ['is_favorite' => $new_fav], $id);
        } catch (\Throwable $e) {
            ajax_err('Błąd zapisu: ' . $e->getMessage());
        }

        ajax_ok(['is_favorite' => (bool)$new_fav], $new_fav ? 'Dodano do ulubionych' : 'Usunięto z ulubionych');
    }

    // ── read_message ──────────────────────────────────────────────────────────
    case 'read_message': {
        $ctx_type = trim($_POST['context_type'] ?? '');
        $ctx_id   = (int)($_POST['context_id'] ?? 0);

        if (!$ctx_type || !$ctx_id) ajax_err('Brak context_type lub context_id');

        $u = current_user();
        // Admini czytają wiadomości od userów (sender_type='user')
        msg_mark_read($ctx_type, $ctx_id, 'admin');

        $unread = msg_unread_admin();
        ajax_ok(['unread_count' => $unread], 'Oznaczono jako przeczytane');
    }

    // ── dismiss_notification ──────────────────────────────────────────────────
    case 'dismiss_notification': {
        $notif_id = (int)($_POST['notification_id'] ?? 0);
        if (!$notif_id) ajax_err('Brak notification_id');

        $u = current_user();
        notif_migrate();
        notif_mark_read((int)$u['id'], $notif_id);

        ajax_ok([], 'Powiadomienie odrzucone');
    }

    default:
        ajax_err('Nieznana akcja: ' . $action);
}
