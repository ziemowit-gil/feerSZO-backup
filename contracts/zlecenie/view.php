<?php
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/modules/rodo_register/lib/rodoReveal.php';   // maskowanie PESEL + „Pokaż” (dziennik RODO)
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/termination.php';
require_once dirname(dirname(__DIR__)) . '/includes/amendments.php';
require_once dirname(dirname(__DIR__)) . '/includes/approval.php';
require_once dirname(dirname(__DIR__)) . '/includes/letters.php';
require_once dirname(dirname(__DIR__)) . '/includes/zaswiadczenia_ezd.php';
require_once dirname(dirname(__DIR__)) . '/includes/contract_ezd.php';
require_once dirname(dirname(__DIR__)) . '/includes/m365.php';
require_once dirname(dirname(__DIR__)) . '/includes/docusign.php';
require_once dirname(dirname(__DIR__)) . '/includes/autenti.php';
require_once dirname(dirname(__DIR__)) . '/includes/messages.php';
require_once dirname(dirname(__DIR__)) . '/includes/tasks.php';
require_once dirname(dirname(__DIR__)) . '/includes/timesheets.php';
require_once dirname(dirname(__DIR__)) . '/includes/supervisors.php';
require_once dirname(dirname(__DIR__)) . '/includes/persons.php';
require_once dirname(dirname(__DIR__)) . '/includes/address.php';
require_once dirname(dirname(__DIR__)) . '/includes/ksiegowy_email.php';
require_once dirname(dirname(__DIR__)) . '/includes/rozliczenia.php';
require_once dirname(dirname(__DIR__)) . '/includes/zlecenie_rachunki.php';
require_once dirname(dirname(__DIR__)) . '/includes/ksiegowosc.php';
require_once dirname(dirname(__DIR__)) . '/includes/impersonation.php';

require_login();
$TYPE  = 'zlecenie';
$TABLE = 'umowy_zlecenie';
require_once dirname(dirname(__DIR__)) . '/includes/contract_block_schema.php';
contract_block_schema_ensure($TABLE);   // is_blocked/unblocked_* — zdejmowanie blokady w _set_status
$id    = intval($_GET['id'] ?? 0);
$row   = db_one("SELECT * FROM {$TABLE} WHERE id = ?", [$id]);
if (!$row) { http_response_code(404); die('Nie znaleziono umowy.'); }
if (!viewer_owns_contract($TYPE, $row)) {
    flash_set('error', 'Nie masz dostępu do tej umowy.');
    header('Location: ' . APP_URL . '/panel/index.php'); exit;
}
$PAGE_TITLE = 'Umowa zlecenie ' . $row['numer_umowy'];
$_tab = in_array($_GET['tab'] ?? '', ['umowa','zleceniobiorca','docs','rozliczenia','rachunki','obieg','m365','historia','docusign','autenti','formalnosci','tasks','godziny','messages','oswiadczenie'])
    ? $_GET['tab'] : 'umowa';

// ── Wejście na konto tej osoby (impersonacja z potwierdzeniem SMS/e-mail) ────
$_imp_target  = (is_admin() && !ctx_is_impersonating()) ? impersonation_linked_user($TYPE, $row) : null;
$_imp_pending = $_SESSION['imp_pending'] ?? null;
$_imp_show_verify = !empty($_GET['imp']) && is_array($_imp_pending)
    && ($_imp_pending['type'] ?? '') === $TYPE && (int)($_imp_pending['id'] ?? 0) === $id;

// ── Przepisz użytkownika (nowy e-mail, oświadczenie do podpisu + skan) ───────
require_once dirname(dirname(__DIR__)) . '/includes/user_reassignment.php';
$_reassign_pending = $_SESSION['reassign_pending'] ?? null;
$_reassign_show_upload = !empty($_GET['reassign']) && is_array($_reassign_pending)
    && ($_reassign_pending['type'] ?? '') === $TYPE && (int)($_reassign_pending['id'] ?? 0) === $id;
$_reassign_req = $_reassign_show_upload
    ? db_one("SELECT * FROM user_reassignments WHERE id=?", [(int)$_reassign_pending['request_id']])
    : null;

// ── Szybka zmiana statusu ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_set_status'])) {
    csrf_check();
    if (can_edit() && !contract_is_locked($row)) {
        $new_status = $_POST['status'] ?? '';
        if (contractStatusExists($new_status, $TYPE) && $new_status !== 'aneks') {
            $old_status = $row['status'];
            require_once dirname(dirname(__DIR__)) . '/includes/guardian_consent.php';
            require_once dirname(dirname(__DIR__)) . '/includes/contract_transitions.php';
            try {
                ContractStatusTransitionValidator::assertAllowed($old_status, $new_status, $row, $TYPE);
            } catch (ContractTransitionException $e) {
                flash_set('error', $e->getMessage());
                header('Location: view.php?id=' . $id); exit;
            }
            db_update($TABLE, ['status' => $new_status], $id);
            if (ContractStatusTransitionValidator::isBlockedGroupExit($old_status, $new_status)) {
                db_update($TABLE, [
                    'is_blocked'   => 0,
                    'unblocked_by' => (int)current_user()['id'],
                    'unblocked_at' => date('Y-m-d H:i:s'),
                ], $id);
                log_contract_action($TYPE, $id, (int)current_user()['id'], 'unblock',
                    'Odblokowano po potwierdzeniu zgody przedstawiciela ustawowego.');
            }
            log_contract_action($TYPE, $id, (int)current_user()['id'], 'status_change',
                'Zmiana statusu: ' . $old_status . ' → ' . $new_status);
            $row['status'] = $new_status; // odśwież dla nagłówka
        }
    }
    header('Location: view.php?id=' . $id); exit;
}

// ── Obsługa opiekuna umowy ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_set_supervisor'])) {
    csrf_check();
    supervisor_set($TYPE, $id, (int)($_POST['sup_user_id'] ?? 0));
    header('Location: view.php?id=' . $id); exit;
}

// ── Obsługa tworzenia zadania z umowy ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_add_task']) && can_edit()) {
    csrf_check();
    $t_title    = trim($_POST['task_title']    ?? '');
    $t_list_id  = (int)($_POST['task_list_id'] ?? 0);
    $t_ws_id    = (int)($_POST['task_ws_id']   ?? 0);
    $t_priority = (int)($_POST['task_priority'] ?? 2);
    $t_due      = trim($_POST['task_due']       ?? '');
    $t_desc     = trim($_POST['task_desc']      ?? '');
    if ($t_title && $t_list_id && $t_ws_id) {
        task_require_workspace_access($t_ws_id, ['admin', 'editor']);
        $list_check = db_one("SELECT id FROM task_lists WHERE id=? AND workspace_id=?", [$t_list_id, $t_ws_id]);
        if ($list_check) {
            $max_pos = db_one("SELECT MAX(position) AS mp FROM tasks WHERE list_id=? AND deleted_at IS NULL", [$t_list_id]);
            $pos = ((float)($max_pos['mp'] ?? 0)) + 1000;
            $now = date('Y-m-d H:i:s');
            $uid = (int)current_user()['id'];
            $task_desc = $t_desc ?: 'Zleceniobiorca: ' . $row['imie_nazwisko'] . ' · Umowa: ' . $row['numer_umowy'];
            db()->prepare(
                "INSERT INTO tasks (workspace_id, list_id, title, description, position, priority, due_date,
                                    created_by, contract_type, contract_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $t_ws_id, $t_list_id, $t_title, $task_desc, $pos,
                $t_priority, $t_due ?: null,
                $uid, $TYPE, $id, $now, $now
            ]);
            $new_task_id = (int)db()->lastInsertId();
            task_log($new_task_id, $uid, 'created', null, null, ['source' => 'contract', 'contract' => $row['numer_umowy']]);
            flash_set('success', 'Zadanie „' . $t_title . '" dodane do tablicy.');
        }
    }
    header('Location: view.php?id=' . $id . '&tab=tasks'); exit;
}

// ── Obsługa godzin (add / approve / reject) ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && can_edit()) {
    if (isset($_POST['_ts_add'])) {
        csrf_check();
        $ts_rok    = (int)($_POST['ts_rok']     ?? date('Y'));
        $ts_mies   = (int)($_POST['ts_miesiac'] ?? date('n'));
        $ts_godz   = (float)str_replace(',', '.', $_POST['ts_godziny'] ?? 0);
        $ts_opis   = trim($_POST['ts_opis'] ?? '');
        $ts_status = in_array($_POST['ts_status'] ?? '', ['szkic','złożone','zatwierdzone']) ? $_POST['ts_status'] : 'złożone';
        if ($ts_rok > 2000 && $ts_mies >= 1 && $ts_mies <= 12 && $ts_godz > 0) {
            try {
                db()->prepare(
                    "INSERT INTO timesheets (contract_type, contract_id, user_id, rok, miesiac, godziny, opis, status, created_at)
                     VALUES ('zlecenie', ?, ?, ?, ?, ?, ?, ?, datetime('now'))"
                )->execute([$id, (int)current_user()['id'], $ts_rok, $ts_mies, $ts_godz, $ts_opis ?: null, $ts_status]);
                flash_set('success', 'Wpis godzin dodany.');
            } catch (\Throwable $e) {
                flash_set('error', 'Wpis już istnieje dla tego miesiąca lub błąd bazy.');
            }
        }
        header('Location: view.php?id=' . $id . '&tab=godziny'); exit;
    }
    if (isset($_POST['_ts_approve'])) {
        csrf_check();
        $tsid = (int)($_POST['ts_id'] ?? 0);
        if ($tsid) {
            db()->prepare("UPDATE timesheets SET status='zatwierdzone', uwagi_admin=NULL, updated_at=datetime('now')
                           WHERE id=? AND contract_type='zlecenie' AND contract_id=?")->execute([$tsid, $id]);
        }
        header('Location: view.php?id=' . $id . '&tab=godziny'); exit;
    }
    if (isset($_POST['_ts_reject'])) {
        csrf_check();
        $tsid  = (int)($_POST['ts_id'] ?? 0);
        $uwagi = trim($_POST['uwagi_admin'] ?? '');
        if ($tsid) {
            db()->prepare("UPDATE timesheets SET status='odrzucone', uwagi_admin=?, updated_at=datetime('now')
                           WHERE id=? AND contract_type='zlecenie' AND contract_id=?")->execute([$uwagi ?: null, $tsid, $id]);
        }
        header('Location: view.php?id=' . $id . '&tab=godziny'); exit;
    }
}

// ── Edycja inline (zakładka „Umowa”) ──────────────────────────────────────────
require_once dirname(dirname(__DIR__)) . '/modules/zlecenie_inline/logic/zlecenieInlineEdit.php';
$_zl_inline_errors = [];
$_zl_inline_open   = false;
$_zl_inline_post   = [];
if (!empty($_GET['edit'])) { $_zl_inline_open = true; $_tab = 'umowa'; }   // ?edit=1 (dawny edit.php) — od razu edycja
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_zl_inline_save'])) {
    csrf_check();
    if (!can_edit() || contract_is_locked($row)) {
        flash_set('error', 'Brak uprawnień do edycji tej umowy.');
        header('Location: view.php?id=' . $id); exit;
    }
    $_zl_res = zlecenie_inline_save($row, $_POST, (int)current_user()['id']);
    if ($_zl_res['errors']) {
        $_zl_inline_errors = $_zl_res['errors'];
        $_zl_inline_open   = true;
        $_zl_inline_post   = array_intersect_key($_POST, array_flip(zlecenie_inline_columns()));
        $_tab = 'umowa';
    } else {
        flash_set('success', $_zl_res['changed'] ? 'Zmiany zapisane.' : 'Bez zmian.');
        header('Location: view.php?id=' . $id . '&tab=umowa'); exit;
    }
}

// ── Dydaktyka: udostępnienie umowy panelowi dydaktyka TI (potwierdzenie kodem IKA) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_zl_dyd_share'])) {
    csrf_check();
    $_dyd_back = 'view.php?id=' . $id . '&tab=umowa#zl-dydaktyka';
    if (!can_edit()) { flash_set('error', 'Brak uprawnień do zmiany tej umowy.'); header('Location: ' . $_dyd_back); exit; }
    require_once dirname(dirname(__DIR__)) . '/includes/cpc.php';
    $_dyd_uid = (int)current_user()['id'];
    $_dyd_vr  = cpc_verify($_dyd_uid, trim((string)($_POST['ika'] ?? '')));
    if (empty($_dyd_vr['ok'])) {
        flash_set('error', !empty($_dyd_vr['blocked']) ? 'Kod IKA zablokowany po błędnych próbach — spróbuj później.' : 'Nieprawidłowy kod IKA — nic nie zmieniono.');
        header('Location: ' . $_dyd_back); exit;
    }
    if ($_POST['_zl_dyd_share'] === 'off') {
        db_update('umowy_zlecenie', ['dydaktyka_udostepnij' => 0], $id);
        log_contract_action('zlecenie', $id, $_dyd_uid, 'edit', 'Wyłączono udostępnienie umowy dydaktyce (potwierdzone IKA)');
        flash_set('success', 'Umowa nie jest już udostępniona dydaktyce.');
    } else {
        $_dyd_instr = (int)($_POST['ti_instructor_user_id'] ?? 0);
        $_dyd_mail  = trim((string)($_POST['email'] ?? ''));
        if (!$_dyd_instr || !db_one("SELECT id FROM users WHERE id = ? AND is_active = 1", [$_dyd_instr])) {
            flash_set('error', 'Wskaż konto prowadzącego w e-dzienniku — nic nie zmieniono.'); header('Location: ' . $_dyd_back); exit;
        }
        if ($_dyd_mail !== '' && !filter_var($_dyd_mail, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Nieprawidłowy adres e-mail — nic nie zmieniono.'); header('Location: ' . $_dyd_back); exit;
        }
        $_dyd_save = ['dydaktyka_udostepnij' => 1, 'ti_instructor_user_id' => $_dyd_instr];
        if ($_dyd_mail !== '') $_dyd_save['email'] = $_dyd_mail;
        require_once dirname(dirname(__DIR__)) . '/includes/amendments.php';
        $_dyd_diff = format_field_diff($row, $_dyd_save);
        db_update('umowy_zlecenie', $_dyd_save, $id);
        log_contract_action('zlecenie', $id, $_dyd_uid, 'edit', 'Udostępniono umowę dydaktyce (potwierdzone IKA)' . ($_dyd_diff ? ': ' . $_dyd_diff : ''));
        flash_set('success', 'Umowa udostępniona dydaktyce — prowadzący widzi ją w Formalnościach, a godziny z podpisanych protokołów mogą trafiać do e-ewidencji.');
    }
    header('Location: ' . $_dyd_back); exit;
}

// ── Ewidencja godzin: wpisy dzienne, e-dziennik, przesunięcia, korekty, saldo ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && can_edit() && isset($_POST['_zl_ew'])) {
    csrf_check();
    $_zl_act  = (string)$_POST['_zl_ew'];
    $_zl_uid  = (int)current_user()['id'];
    $_zl_tab  = in_array($_zl_act, ['zamknij','rozlicz_grudzien','wycofaj_grudzien','otworz','wyplata','naleznosc','korekta','korekta_del','rach_ym','rach_podzial'], true) ? 'rozliczenia' : 'godziny';
    $_zl_ym   = trim((string)($_POST['ym'] ?? ''));
    $_zl_num  = fn($k) => (float)str_replace([',', ' '], ['.', ''], (string)($_POST[$k] ?? '0'));
    try {
        switch ($_zl_act) {
            case 'sync':
                $_r = zl_ew_karty30_sync($row, $_zl_ym, $_zl_uid);
                flash_set('success', $_r['message']);
                break;
            case 'wpis_add':
                zl_ew_add($row, trim((string)($_POST['data'] ?? '')), $_zl_num('godziny'), trim((string)($_POST['opis'] ?? '')), $_zl_uid);
                flash_set('success', 'Wpis godzin dodany.');
                $_zl_ym = substr(trim((string)($_POST['data'] ?? '')), 0, 7);
                break;
            case 'wpis_edit':
                zl_ew_update($row, (int)($_POST['wpis_id'] ?? 0), trim((string)($_POST['data'] ?? '')), $_zl_num('godziny'), trim((string)($_POST['opis'] ?? '')), $_zl_uid);
                flash_set('success', 'Wpis zapisany.');
                break;
            case 'wpis_del':
                zl_ew_delete($row, (int)($_POST['wpis_id'] ?? 0), $_zl_uid);
                flash_set('success', 'Wpis usunięty.');
                break;
            case 'miesiac':
                zl_ew_month_set_hours($row, $_zl_ym, $_zl_num('godziny'), trim((string)($_POST['opis'] ?? '')), $_zl_uid);
                flash_set('success', 'Ręczna ewidencja miesięczna zapisana.');
                break;
            case 'przes_add':
                zl_przes_add($row, trim((string)($_POST['z_ym'] ?? '')), trim((string)($_POST['do_ym'] ?? '')), $_zl_num('godziny'), trim((string)($_POST['powod'] ?? '')), $_zl_uid);
                flash_set('success', 'Przesunięcie godzin zapisane.');
                $_zl_ym = trim((string)($_POST['z_ym'] ?? ''));
                break;
            case 'przes_del':
                zl_przes_delete($row, (int)($_POST['przes_id'] ?? 0), $_zl_uid);
                flash_set('success', 'Przesunięcie cofnięte.');
                break;
            case 'rozlicz_grudzien':
                // Grudzień rozliczany przed końcem miesiąca: odbyte i zaplanowane na resztę grudnia godziny z e-dziennika + zamknięcie w saldzie, z powodem.
                $_pw = trim((string)($_POST['powod'] ?? ''));
                if (mb_strlen($_pw) < 5) throw new InvalidArgumentException('Podaj powód rozliczenia godzin (min. 5 znaków).');
                if (!zl_ew_ym_valid($_zl_ym) || $_zl_ym !== date('Y-m') || date('m') !== '12') throw new InvalidArgumentException('Rozliczenie przed końcem miesiąca jest dostępne tylko w grudniu, dla grudnia.');
                if (zl_rozl_month_locked($id, $_zl_ym)) throw new InvalidArgumentException('Grudzień jest już zamknięty w saldzie.');
                $_sync_msg = '';
                if (zl_ew_uses_karty30($row) && zl_ew_karty30_available() && (int)($row['ti_instructor_user_id'] ?? 0) > 0) {
                    $_sync_msg = (string)(zl_ew_karty30_sync($row, $_zl_ym, $_zl_uid, true)['message'] ?? '');
                }
                $_h = zl_rozl_month_hours($id, $_zl_ym);
                zl_rozl_month_close($id, $_zl_ym, $_zl_uid, null, ZL_DEC_SETTLE_NOTE . ' (' . date('d.m.Y') . '). Powód: ' . $_pw);
                zl_ew_log($id, 'rozliczenie_grudzien', 'Rozliczono godziny grudnia (odbyte i zaplanowane) przed końcem miesiąca: ' . number_format($_h, 2, ',', ' ') . ' h. Powód: ' . $_pw, $_zl_uid);
                flash_set('success', 'Rozliczono godziny za ' . zl_ew_ym_label($_zl_ym) . ': ' . number_format($_h, 2, ',', ' ') . ' h (odbyte i zaplanowane do końca grudnia). Miesiąc zamknięty w saldzie.' . ($_sync_msg !== '' ? ' ' . $_sync_msg : ''));
                break;
            case 'wycofaj_grudzien':
                // Wycofanie rozliczenia grudnia z góry: miesiąc wraca do otwartych, w ewidencji zostają tylko lekcje odbyte.
                $_pw = trim((string)($_POST['powod'] ?? ''));
                if (mb_strlen($_pw) < 5) throw new InvalidArgumentException('Podaj powód wycofania rozliczenia (min. 5 znaków).');
                $_mr = zl_rozl_month_row($id, $_zl_ym);
                if (!$_mr || $_mr['status'] !== 'zamkniety' || !str_starts_with((string)$_mr['uwagi'], ZL_DEC_SETTLE_NOTE)) throw new InvalidArgumentException('Ten miesiąc nie był rozliczony przyciskiem „Rozlicz godziny”.');
                zl_rozl_month_reopen($id, $_zl_ym, $_zl_uid, 'Wycofanie rozliczenia grudnia: ' . $_pw);
                db_exec("UPDATE zlecenie_rozliczenie_miesiace SET uwagi=NULL, updated_at=datetime('now') WHERE id=?", [(int)$_mr['id']]);
                $_sync_msg = '';
                if (zl_ew_uses_karty30($row) && zl_ew_karty30_available() && (int)($row['ti_instructor_user_id'] ?? 0) > 0) {
                    $_sync_msg = (string)(zl_ew_karty30_sync($row, $_zl_ym, $_zl_uid)['message'] ?? '');
                }
                zl_ew_log($id, 'rozliczenie_grudzien_wycofaj', 'Wycofano rozliczenie godzin za ' . zl_ew_ym_label($_zl_ym) . '. Powód: ' . $_pw, $_zl_uid);
                flash_set('success', 'Wycofano rozliczenie za ' . zl_ew_ym_label($_zl_ym) . '. Miesiąc jest znowu otwarty, w ewidencji zostały tylko lekcje odbyte.' . ($_sync_msg !== '' ? ' ' . $_sync_msg : ''));
                break;
            case 'zamknij':
                $_wyp = trim((string)($_POST['wyplata'] ?? ''));
                zl_rozl_month_close($id, $_zl_ym, $_zl_uid, $_wyp === '' ? null : $_zl_num('wyplata'), trim((string)($_POST['uwagi'] ?? '')));
                flash_set('success', 'Miesiąc ' . zl_ew_ym_label($_zl_ym) . ' zamknięty w saldzie.');
                break;
            case 'otworz':
                $_pw = trim((string)($_POST['powod'] ?? ''));
                if (mb_strlen($_pw) < 5) throw new InvalidArgumentException('Podaj powód ponownego otwarcia (min. 5 znaków).');
                zl_rozl_month_reopen($id, $_zl_ym, $_zl_uid, $_pw);
                flash_set('success', 'Miesiąc ' . zl_ew_ym_label($_zl_ym) . ' ponownie otwarty.');
                break;
            case 'wyplata':
                $_w = trim((string)($_POST['wyplata'] ?? ''));
                zl_rozl_month_set_wyplata($id, $_zl_ym, $_w === '' ? null : $_zl_num('wyplata'), $_zl_uid, trim((string)($_POST['uwagi'] ?? '')));
                flash_set('success', 'Kwota wypłaty za ' . zl_ew_ym_label($_zl_ym) . ' zapisana.');
                break;
            case 'naleznosc':
                $_n = trim((string)($_POST['naleznosc'] ?? ''));
                zl_rozl_month_set_naleznosc($id, $_zl_ym, $_n === '' ? null : $_zl_num('naleznosc'), $_zl_uid, trim((string)($_POST['uwagi'] ?? '')));
                flash_set('success', 'Należność za ' . zl_ew_ym_label($_zl_ym) . ' zapisana.');
                break;
            case 'korekta':
                zl_korekta_add($row, $_zl_ym, trim((string)($_POST['dotyczy_ym'] ?? '')) ?: null, $_zl_num('kwota'), $_zl_num('godziny'),
                    trim((string)($_POST['powod'] ?? '')), (int)($_POST['rachunek_id'] ?? 0) ?: null, $_zl_uid);
                flash_set('success', 'Korekta zaksięgowana w ' . zl_ew_ym_label($_zl_ym) . '.');
                break;
            case 'korekta_del':
                zl_korekta_delete($row, (int)($_POST['korekta_id'] ?? 0), $_zl_uid);
                flash_set('success', 'Korekta usunięta.');
                break;
            case 'rach_podzial':
                $_pd = is_array($_POST['podzial'] ?? null) ? $_POST['podzial'] : [];
                zl_rozl_rachunek_set_podzial($row, (int)($_POST['rachunek_id'] ?? 0), $_pd, $_zl_uid);
                flash_set('success', 'Podział rachunku łączonego zapisany.');
                break;
            case 'rach_ym':
                $_rym = trim((string)($_POST['rach_ym'] ?? ''));
                zl_rozl_rachunek_set_ym($row, (int)($_POST['rachunek_id'] ?? 0), $_rym === '' ? null : $_rym, $_zl_uid);
                flash_set('success', 'Rachunek przypisany do miesiąca salda.');
                break;
            default:
                throw new InvalidArgumentException('Nieznana akcja.');
        }
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    header('Location: view.php?id=' . $id . '&tab=' . $_zl_tab . ($_zl_ym && zl_ew_ym_valid($_zl_ym) ? '&ym=' . $_zl_ym : '')); exit;
}

// ── Rachunki — komentarz (każdy z dostępem do umowy może dodać) ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_rach_comment'])) {
    csrf_check();
    $_crid = (int)($_POST['rach_id'] ?? 0);
    $_ctxt = trim($_POST['rach_comment'] ?? '');
    $_crow = $_crid ? get_rachunek($_crid) : null;
    if ($_crow && (int)$_crow['contract_id'] === $id && $_ctxt !== '') {
        $_cu = current_user();
        rachunek_comment_add($_crid, $_ctxt, 'user', (int)$_cu['id'], (string)($_cu['name'] ?? ''),
            $_SERVER['REMOTE_ADDR'] ?? '');
        flash_set('success', 'Komentarz dodany.');
    } elseif ($_ctxt === '') {
        flash_set('error', 'Komentarz nie może być pusty.');
    }
    header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_rach_comment_del']) && is_admin()) {
    csrf_check();
    rachunek_comment_delete((int)($_POST['comment_id'] ?? 0));
    flash_set('success', 'Komentarz usunięty.');
    header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
}

// ── Rachunki — oryginał papierowy „w koszulce” (oznaczany ręcznie przez pracownika) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_rach_oryginal'])) {
    csrf_check();
    $_orid  = (int)($_POST['rach_id'] ?? 0);
    $_orow  = $_orid ? get_rachunek($_orid) : null;
    if (!can_edit()) {
        flash_set('error', 'Brak uprawnień do zmiany oznaczenia oryginału.');
    } elseif ($_orow && (int)$_orow['contract_id'] === $id) {
        if (($_POST['oryginal'] ?? '') === '1') {
            db()->prepare("UPDATE zlecenie_rachunki SET oryginal_at = datetime('now'), oryginal_by = ?, updated_at = datetime('now') WHERE id = ?")
                ->execute([(int)(current_user()['id'] ?? 0), $_orid]);
            flash_set('success', 'Oznaczono: oryginał w koszulce.');
        } else {
            db()->prepare("UPDATE zlecenie_rachunki SET oryginal_at = NULL, oryginal_by = NULL, updated_at = datetime('now') WHERE id = ?")
                ->execute([$_orid]);
            flash_set('success', 'Zdjęto oznaczenie „w koszulce”.');
        }
    }
    header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
}

// ── Roczne zestawienie należności i wypłat: podgląd PDF i wysyłka kierownikowi do podpisu ──
if (isset($_GET['zestawienie_pdf']) && can_edit()) {
    require_once __DIR__ . '/../../modules/zlZestawienie/lib/ZlZestawienie.php';
    $_zy = max(2020, min((int)date('Y'), (int)$_GET['zestawienie_pdf']));
    $_zs = supervisor_get('zlecenie', $id);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="zestawienie_' . $_zy . '_umowa_' . $id . '.pdf"');
    echo ZlZestawienie::pdf($row, $_zy, (string)($_zs['user_name'] ?? 'Kierownik'));
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_zl_zestawienie']) && can_edit()) {
    csrf_check();
    require_once __DIR__ . '/../../modules/zlZestawienie/lib/ZlZestawienie.php';
    $_zy = max(2020, min((int)date('Y'), (int)($_POST['rok'] ?? date('Y'))));
    try {
        $_cu = current_user();
        ZlZestawienie::send($row, $_zy, ['id' => (int)$_cu['id'], 'name' => (string)($_cu['name'] ?? '')]);
        flash_set('success', 'Zestawienie za ' . $_zy . ' wysłane kierownikowi do podpisu.');
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }
    header('Location: view.php?id=' . $id . '&tab=rozliczenia'); exit;
}

// ── Rachunki — dodanie rachunku do rejestru (+ powiadomienia) ─────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_rach_add']) && can_edit()) {
    csrf_check();
    $_uid  = (int)current_user()['id'];
    $_data = [
        'contract_id'      => $id,
        'numer'            => trim($_POST['rach_numer'] ?? ''),
        'data_wystawienia' => trim($_POST['rach_data']  ?? ''),
        'okres'            => trim($_POST['rach_okres'] ?? ''),   // własny opis (opcjonalnie) — inaczej etykieta z zakresu
        'okres_od'         => '',
        'okres_do'         => '',
        'kwota_brutto'     => str_replace([' ', ','], ['', '.'], trim($_POST['rach_kwota'] ?? '')),
        'kwota_netto'      => str_replace([' ', ','], ['', '.'], trim($_POST['rach_kwota_netto'] ?? '')),
        'uwagi'            => trim($_POST['rach_uwagi'] ?? ''),
        'test_mode'        => !empty($_POST['rach_test']) ? 1 : 0,
    ];
    // Okres rachunku: miesiąc „od” i (dla rachunku za kilka miesięcy) „do”.
    $_okr = rachunek_okres_parse((string)($_POST['rach_okres_od'] ?? ''),
                                 !empty($_POST['rach_okres_multi']) ? (string)($_POST['rach_okres_do'] ?? '') : '');
    if ($_okr['error']) {
        flash_set('error', $_okr['error']);
        header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
    }
    $_data['okres_od'] = $_okr['od'];
    $_data['okres_do'] = $_okr['do'];
    if ($_data['okres'] === '' && $_okr['label'] !== '') $_data['okres'] = $_okr['label'];
    try {
        if (($_FILES['rach_plik']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $_data = array_merge($_data, rachunek_store_file($_FILES['rach_plik']));
        }
        $_rid  = create_rachunek($_data, $_uid);
        $_rrow = get_rachunek($_rid);
        $_opis = 'Dodano rachunek #' . $_rid
               . (!empty($_data['test_mode']) ? ' [TESTOWY]' : '')
               . (!empty($_rrow['numer']) ? ' nr ' . $_rrow['numer'] : '')
               . ($_data['okres'] ? ' za ' . $_data['okres'] : '')
               . (empty($_data['plik']) ? ' (bez pliku)' : ' z plikiem ' . $_data['plik_nazwa']);
        log_contract_action($TYPE, $id, $_uid, 'rachunek_add', $_opis);

        $_msgs = [!empty($_data['test_mode'])
            ? 'Rachunek TESTOWY dodany — nie trafi do EOD Dokumentów Księgowych.'
            : 'Rachunek dodany do rejestru' . (!empty($_rrow['numer']) ? ' pod numerem ' . $_rrow['numer'] : '') . '.'];
        if (!empty($_POST['rach_notify'])) {
            $_res = rachunek_notify_contractor($_rid, $_uid);
            $_msgs[] = $_res['ok']
                ? 'Powiadomiono zleceniobiorcę (' . $_res['email'] . ').'
                : 'Nie wysłano powiadomienia do zleceniobiorcy: ' . $_res['msg'];
            if ($_res['ok']) {
                log_contract_action($TYPE, $id, $_uid, 'rachunek_notify',
                    'Powiadomienie o rachunku #' . $_rid . ' → ' . $_res['email']);
            }
        }
        if (!empty($_POST['rach_notify_team'])) {
            $_done = rachunek_notify_internal($_rid, $_uid);
            if ($_done) $_msgs[] = 'Poinformowano: ' . implode(', ', $_done) . '.';
        }
        flash_set('success', implode(' ', $_msgs));
    } catch (\Throwable $e) {
        flash_set('error', 'Nie udało się dodać rachunku: ' . $e->getMessage());
    }
    header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
}

// ── Rachunki — nadpisanie rachunku (poprawa danych / podmiana pliku) ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_rach_edit']) && can_edit()) {
    csrf_check();
    $_uid = (int)current_user()['id'];
    $_rid = (int)($_POST['rach_id'] ?? 0);
    $_rr0 = get_rachunek($_rid);
    if (!$_rr0 || (int)$_rr0['contract_id'] !== (int)$id) {
        flash_set('error', 'Nie znaleziono rachunku.');
        header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
    }
    $_okr = rachunek_okres_parse((string)($_POST['rach_okres_od'] ?? ''),
                                 !empty($_POST['rach_okres_multi']) ? (string)($_POST['rach_okres_do'] ?? '') : '');
    if ($_okr['error']) {
        flash_set('error', $_okr['error']);
        header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
    }
    $_okres_txt = trim($_POST['rach_okres'] ?? '');
    if ($_okres_txt === '') $_okres_txt = $_okr['label'];
    try {
        $_zm = rachunek_overwrite($_rid, [
            'numer'            => trim($_POST['rach_numer'] ?? ''),
            'data_wystawienia' => trim($_POST['rach_data'] ?? ''),
            'okres'            => $_okres_txt,
            'okres_od'         => $_okr['od'],
            'okres_do'         => $_okr['do'],
            'kwota_brutto'     => str_replace([' ', ','], ['', '.'], trim($_POST['rach_kwota'] ?? '')),
            'kwota_netto'      => str_replace([' ', ','], ['', '.'], trim($_POST['rach_kwota_netto'] ?? '')),
            'uwagi'            => trim($_POST['rach_uwagi'] ?? ''),
        ], $_FILES['rach_plik'] ?? null, !empty($_POST['rach_reset_sign']), is_admin());
        if ($_zm) {
            $_w_obiegu_rach = get_rachunek($_rid);
            $_admin_note = (!empty($_w_obiegu_rach['edok_doc_id']) || !empty($_w_obiegu_rach['kdok_doc_id'])) ? ' — korekta administratora rachunku w obiegu księgowym' : '';
            log_contract_action($TYPE, $id, $_uid, 'rachunek_edit', 'Nadpisano rachunek #' . $_rid . ' (' . implode(', ', $_zm) . ')' . $_admin_note);
            flash_set('success', 'Rachunek #' . $_rid . ' nadpisany (' . implode(', ', $_zm) . ').');
        } else {
            flash_set('info', 'Brak zmian w rachunku.');
        }
    } catch (\Throwable $e) {
        flash_set('error', 'Nie udało się nadpisać rachunku: ' . $e->getMessage());
    }
    header('Location: view.php?id=' . $id . '&tab=rachunki'); exit;
}

$_pending_term    = get_pending_termination_for_contract($TYPE, $id);
$amendments       = get_amendments($TYPE, $id);
$edit_requests    = get_edit_requests($TYPE, $id);
$approval         = get_current_approval($TYPE, $id);
$audit_log        = get_audit_log($TYPE, $id);
$_letters         = get_contract_letters($TYPE, $id);
$_ezd_certs       = ezd_zas_for_contract($TYPE, $id);
$rozliczenia      = get_rozliczenia($TYPE, $id);
$_rozl_open       = count(array_filter($rozliczenia, fn($r) => in_array($r['status'], ['oczekuje','wyslane'], true)));
$rachunki         = get_rachunki($TYPE, $id);
$_rach_com_count  = rachunek_comments_counts(array_column($rachunki, 'id'));
$_rach_open       = get_rachunki_open_count($TYPE, $id);
try { $kdok_docs = kdok_documents_for_contract($TYPE, $id); } catch (\Throwable $e) { $kdok_docs = []; }
$has_pending_edit = !empty(array_filter($edit_requests, fn($r) => $r['status'] === 'oczekuje'));
$m365_enabled     = m365_setting('m365_enabled') === '1';

$person = !empty($row['person_id']) ? person_by_id((int)$row['person_id']) : null;
$unit_name = '';
if (!empty($row['org_unit_id'])) {
    try {
        $pos = db_one("SELECT name FROM org_units WHERE id=?", [(int)$row['org_unit_id']]);
        $unit_name = $pos['name'] ?? '';
    } catch(\Throwable $e) {}
}

$_badge_obieg = 0;
if ($approval && $approval['status'] === 'oczekuje') $_badge_obieg++;
$_badge_obieg += count(array_filter($amendments,    fn($a) => $a['status'] === 'oczekuje'));
$_badge_obieg += count(array_filter($edit_requests, fn($r) => $r['status'] === 'oczekuje'));
$_badge_docs = count(array_filter($_ezd_certs, fn($r) => $r['status'] === 'wniosek'));

// ── Zadania powiązane z umową ─────────────────────────────────────────────────
$_tasks_enabled = true;
try {
    $_tm = db_one("SELECT value FROM settings WHERE key_='tasks_enabled'");
    $_tasks_enabled = ($_tm['value'] ?? '1') !== '0';
} catch (\Throwable $e) {}
$_contract_tasks = [];
$_contract_workspaces = [];
if ($_tasks_enabled && can_edit()) {
    try {
        $_contract_tasks = db_all(
            "SELECT t.*, tl.name AS list_name, tw.name AS workspace_name
             FROM tasks t
             JOIN task_lists tl ON tl.id = t.list_id
             JOIN task_workspaces tw ON tw.id = t.workspace_id
             WHERE t.contract_type = ? AND t.contract_id = ? AND t.deleted_at IS NULL
             ORDER BY t.created_at DESC",
            [$TYPE, $id]
        );
    } catch (\Throwable $e) {}
    try {
        $_contract_workspaces = db_all(
            "SELECT tw.*, (SELECT COUNT(*) FROM task_lists tl2 WHERE tl2.workspace_id=tw.id) AS list_count
             FROM task_workspaces tw WHERE tw.is_active=1 ORDER BY tw.name"
        );
    } catch (\Throwable $e) {}
}

// ── Godziny ewidencji ─────────────────────────────────────────────────────────
$_ts_rows        = ts_contract_summary($id, 'zlecenie');
$_ts_pending_tab = count(array_filter($_ts_rows, fn($r) => $r['status'] === 'złożone'));
$_ts_approved    = ts_total_approved($id, 'zlecenie');
$_ts_total_h     = ts_total_all($id, 'zlecenie');
// ── Ewidencja dzienna / e-dziennik / przesunięcia / saldo ─────────────────────
// Do poprzedniego miesiąca (saldo, rachunki). W grudniu do bieżącego: rok rozlicza się przed końcem grudnia,
// więc widok domyślnie pokazuje odbyte godziny grudnia zamiast listopada.
$_zl_months   = zl_ew_months($row, date('m') === '12' ? date('Y-m') : null);
$_zl_months_h = zl_ew_months($row, date('Y-m'));    // + bieżący (selektor ewidencji godzin)
$_zl_ym       = (isset($_GET['ym']) && zl_ew_ym_valid((string)$_GET['ym'])) ? (string)$_GET['ym'] : ($_zl_months[0] ?? rachunek_target_month());
$_zl_zrodlo   = zl_ew_zrodlo($row);
$_zl_k30      = zl_ew_uses_karty30($row);
$_zl_k30_ok   = $_zl_k30 && zl_ew_karty30_available() && (int)($row['ti_instructor_user_id'] ?? 0) > 0;
$_zl_wpisy    = zl_ew_wpisy($id, $_zl_ym);
$_zl_grupy    = zl_ew_month_groups($id, $_zl_ym);
$_zl_przes    = zl_przes_list($id);
$_zl_przes_m  = zl_przes_month($id, $_zl_ym);
$_zl_locked   = zl_rozl_month_locked($id, $_zl_ym);
$_zl_dec_rozl = zl_rozl_grudzien($id);
$_zl_dec_done = $_zl_locked && str_starts_with((string)(zl_rozl_month_row($id, $_zl_ym)['uwagi'] ?? ''), ZL_DEC_SETTLE_NOTE);
$_zl_h_ewid   = zl_ew_month_hours($id, $_zl_ym, $_zl_h_zrodlo);
$_zl_h_rozl   = zl_rozl_month_hours($id, $_zl_ym);
$_zl_k30_prev = $_zl_k30_ok ? zl_ew_karty30_preview($row, $_zl_ym) : null;
$_zl_k30_diff = $_zl_k30_prev ? round($_zl_k30_prev['suma'] - array_sum(array_map(fn($g) => $g['zrodlo'] === 'karty30' ? $g['godziny'] : 0, $_zl_grupy)), 2) : 0.0;
$_zl_instr    = $_zl_k30 && (int)($row['ti_instructor_user_id'] ?? 0) ? db_one("SELECT id, name, email FROM users WHERE id=?", [(int)$row['ti_instructor_user_id']]) : null;
$_zl_ledger   = zl_rozl_ledger($row);
$_zl_korekty  = zl_korekta_list($id);
$_zl_rach_np  = zl_rozl_rachunki_niepewne($id);
$_zl_rach_lacz = zl_rozl_rachunki_laczone($row);
$_zl_days_end = (!empty($row['data_zakonczenia']) && empty($row['bezterminowa']))
    ? (int)floor((strtotime($row['data_zakonczenia']) - strtotime(date('Y-m-d'))) / 86400) : null;
$_zl_open_status = in_array((string)$row['status'], zl_rachunek_active_statuses(), true);

// ── Wiadomości — liczba nieprzeczytanych ─────────────────────────────────────
$_msg_unread = msg_unread_thread('contract', $id, can_edit() ? 'admin' : 'user');

include dirname(dirname(__DIR__)) . '/includes/header.php';
require_once dirname(dirname(__DIR__)) . '/includes/contract_preview_notice.php';
if (contract_is_preview('zlecenie')) echo contract_preview_notice('zlecenie');

auth_start();
$_m365_creds = null;
if (!empty($_SESSION['m365_new_login'])) {
    $_m365_creds = [
        'login' => $_SESSION['m365_new_login'],
        'pass'  => $_SESSION['m365_new_pass'],
        'sent'  => $_SESSION['m365_sent'] ?? false,
        'email' => $row['email'] ?? '',
    ];
    unset($_SESSION['m365_new_login'], $_SESSION['m365_new_pass'], $_SESSION['m365_sent']);
}
?>

<?php
$_cvh_type       = $TYPE;
$_cvh_id         = $id;
$_cvh_row        = $row;
$_cvh_icon       = 'bi-person-lines-fill';
$_cvh_label      = 'Umowa zlecenie';
$_cvh_person     = $row['imie_nazwisko'] ?? '';
$_cvh_person_sub = $row['email'] ?? '';
$_cvh_amount     = $row['wynagrodzenie_brutto'] ?? null;
$_cvh_amount_lbl = 'Wynagrodzenie brutto';
$_cvh_end_date   = $row['data_zakonczenia'] ?? null;
$_cvh_subject    = $row['przedmiot_zlecenia'] ?? null;
$_cvh_list_url   = APP_URL . '/contracts/zlecenie/list.php';
$_cvh_edit_url   = 'view.php?id=' . $id . '&tab=umowa&edit=1';   // jedyny edytor: inline w zakładce Umowa
include dirname(dirname(__DIR__)) . '/includes/contract_view_header.php';
require_once dirname(__DIR__) . '/includes/cv_layout.php';
require_once dirname(dirname(__DIR__)) . '/modules/contractIt/logic/ContractIt.php';   // zakładka „Konta IT”, zwinięte Microsoft 365
?>

<?php if ($_zl_days_end !== null && $_zl_open_status && $_zl_days_end <= 14): ?>
<!-- ═══ BANER — umowa kończy się / minął termin ═══ -->
<div class="alert cv-banner <?= $_zl_days_end < 0 ? 'cv-banner--danger' : 'cv-banner--warn' ?> d-flex flex-wrap align-items-center gap-3 no-print mb-3">
  <div class="cv-banner-ico flex-shrink-0 d-flex align-items-center justify-content-center">
    <i class="bi <?= $_zl_days_end < 0 ? 'bi-exclamation-octagon' : 'bi-hourglass-split' ?>"></i>
  </div>
  <div class="flex-grow-1" style="min-width:220px">
    <div class="cv-banner-title">
      <?php if ($_zl_days_end < 0): ?>Termin umowy minął <?= -$_zl_days_end ?> dni temu (<?= date_pl($row['data_zakonczenia']) ?>)
      <?php elseif ($_zl_days_end === 0): ?>Umowa kończy się dziś
      <?php else: ?>Umowa kończy się za <?= $_zl_days_end ?> dni (<?= date_pl($row['data_zakonczenia']) ?>)<?php endif; ?>
    </div>
    <div class="small text-secondary">
      <?php if (abs($_zl_ledger['suma']['pozostalo']) > 0.004): ?>
        Saldo rozliczeń: <b><?= money($_zl_ledger['suma']['pozostalo']) ?></b> <?= $_zl_ledger['suma']['pozostalo'] > 0 ? 'pozostało do rozliczenia' : 'nadpłaty' ?>.
      <?php else: ?>Saldo rozliczeń jest zerowe.<?php endif; ?>
      <?php if ($_zl_days_end < 0): ?> Zamknij miesiące w saldzie i zakończ umowę albo przedłuż ją aneksem.<?php else: ?> Sprawdź ewidencję godzin i przygotuj rozliczenie ostatniego miesiąca.<?php endif; ?>
    </div>
  </div>
  <a href="?id=<?= $id ?>&tab=rozliczenia" class="btn <?= $_zl_days_end < 0 ? 'btn-danger' : 'btn-warning' ?> flex-shrink-0"><i class="bi bi-calculator me-1"></i>Saldo rozliczeń</a>
</div>
<?php endif; ?>

<?php if (rachunek_banner_needed($row)): ?>
<!-- ═══ BANER — brak rachunku za miniony miesiąc (rachunek_target_month) ═══ -->
<div class="alert cv-banner d-flex flex-wrap align-items-center gap-3 no-print mb-3">
  <div class="cv-banner-ico flex-shrink-0 d-flex align-items-center justify-content-center">
    <i class="bi bi-receipt"></i>
  </div>
  <div class="flex-grow-1" style="min-width:220px">
    <div class="cv-banner-title">Wyślij rachunek za <?= h(rachunek_month_label()) ?></div>
    <div class="small text-secondary">
      Umowa jest aktywna, a w rejestrze nie ma jeszcze rachunku za miniony miesiąc.
      <?php if (trim((string)($row['email'] ?? ''))): ?>
      Po dodaniu dokumentu zleceniobiorca dostanie e-mail z linkiem do pobrania i podpisania.
      <?php else: ?>
      <span class="text-danger">Uwaga: zleceniobiorca nie ma adresu e-mail w umowie — powiadomienie nie zostanie wysłane.</span>
      <?php endif; ?>
    </div>
  </div>
  <?php if (can_edit()): ?>
  <button type="button" class="btn btn-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#rachAddModal">
    <i class="bi bi-plus-lg me-1"></i>Wyślij rachunek
  </button>
  <?php else: ?>
  <a href="?id=<?= $id ?>&tab=rachunki" class="btn btn-outline-primary flex-shrink-0">
    <i class="bi bi-receipt me-1"></i>Rachunki
  </a>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="cv-tabs-layout">
<ul class="nav nav-pills cv-side-tabs mb-0 no-print" id="zlecenieTabs" role="tablist">

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='umowa') echo ' active'; ?>" id="tab-umowa-btn" data-bs-toggle="tab"
            data-bs-target="#tab-umowa" type="button" role="tab">
      <i class="bi bi-file-text"></i> Umowa
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='zleceniobiorca') echo ' active'; ?>" id="tab-zleceniobiorca-btn" data-bs-toggle="tab"
            data-bs-target="#tab-zleceniobiorca" type="button" role="tab">
      <i class="bi bi-person"></i> Zleceniobiorca
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='docs') echo ' active'; ?>" id="tab-docs-btn" data-bs-toggle="tab"
            data-bs-target="#tab-docs" type="button" role="tab">
      <i class="bi bi-folder2-open"></i> Dokumenty
      <?php if ($_badge_docs): ?>
      <span class="badge bg-warning text-dark ms-1"><?= $_badge_docs ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='rozliczenia') echo ' active'; ?>" id="tab-rozliczenia-btn" data-bs-toggle="tab"
            data-bs-target="#tab-rozliczenia" type="button" role="tab">
      <i class="bi bi-cash-coin"></i> Rozliczenia
      <?php if ($_rozl_open): ?>
      <span class="badge bg-info text-dark ms-1"><?= $_rozl_open ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='rachunki') echo ' active'; ?>" id="tab-rachunki-btn" data-bs-toggle="tab"
            data-bs-target="#tab-rachunki" type="button" role="tab">
      <i class="bi bi-receipt"></i> Rachunki
      <?php if ($_rach_open): ?>
      <span class="badge bg-primary ms-1"><?= $_rach_open ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='obieg') echo ' active'; ?>" id="tab-obieg-btn" data-bs-toggle="tab"
            data-bs-target="#tab-obieg" type="button" role="tab">
      <i class="bi bi-arrow-repeat"></i> Obieg
      <?php if ($_badge_obieg): ?>
      <span class="badge bg-danger ms-1"><?= $_badge_obieg ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='m365') echo ' active'; ?>" id="tab-m365-btn" data-bs-toggle="tab"
            data-bs-target="#tab-m365" type="button" role="tab">
      <i class="bi bi-shield-lock" aria-hidden="true"></i> Konta IT
      <?php if ($row['m365_konto']): ?>
      <span class="badge <?= $row['m365_konto_aktywne'] ? 'bg-success' : 'bg-secondary' ?> ms-1">
        <?= $row['m365_konto_aktywne'] ? '●' : '○' ?>
      </span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='historia') echo ' active'; ?>" id="tab-historia-btn" data-bs-toggle="tab"
            data-bs-target="#tab-historia" type="button" role="tab">
      <i class="bi bi-journal-text"></i> Historia
      <?php if ($audit_log): ?>
      <span class="badge bg-secondary ms-1"><?= count($audit_log) ?></span>
      <?php endif; ?>
    </button>
  </li>

  <?php if ($_tasks_enabled && can_edit()): ?>
  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='tasks') echo ' active'; ?>" id="tab-tasks-btn" data-bs-toggle="tab"
            data-bs-target="#tab-tasks" type="button" role="tab">
      <i class="bi bi-kanban"></i> Zadania
      <?php if (!empty($_contract_tasks)): ?>
      <span class="badge bg-primary ms-1"><?= count($_contract_tasks) ?></span>
      <?php endif; ?>
    </button>
  </li>
  <?php endif; ?>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='godziny') echo ' active'; ?>" id="tab-godziny-btn" data-bs-toggle="tab"
            data-bs-target="#tab-godziny" type="button" role="tab">
      <i class="bi bi-clock-history"></i> Godziny
      <?php if ($_ts_pending_tab): ?>
      <span class="badge bg-warning text-dark ms-1"><?= $_ts_pending_tab ?></span>
      <?php elseif (!empty($_ts_rows)): ?>
      <span class="badge bg-secondary ms-1"><?= count($_ts_rows) ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='messages') echo ' active'; ?>" id="tab-messages-btn" data-bs-toggle="tab"
            data-bs-target="#tab-messages" type="button" role="tab">
      <i class="bi bi-chat-dots"></i> Wiadomości
      <?php if ($_msg_unread): ?>
      <span class="badge bg-danger ms-1"><?= $_msg_unread ?></span>
      <?php endif; ?>
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='oswiadczenie') echo ' active'; ?>" id="tab-oswiadczenie-btn" data-bs-toggle="tab"
            data-bs-target="#tab-oswiadczenie" type="button" role="tab" aria-controls="tab-oswiadczenie">
      <i class="bi bi-file-earmark-check" aria-hidden="true"></i> Oświadczenie
      <?php try { require_once dirname(__DIR__, 2) . '/modules/zlecenie_oswiadczenie/logic/OswService.php';
                  $__osw = OswService::forContract((int)$id);
                  $__oswS = $__osw ? OswService::summaryStatus($__osw, OswService::docs((int)$__osw['id'])) : null; } catch (\Throwable $e) { $__oswS = null; } ?>
      <?php if ($__oswS && $__oswS[1] === 'warning'): ?><span class="badge bg-warning text-dark ms-1" title="<?= h($__oswS[0]) ?>">●</span>
      <?php elseif ($__oswS && $__oswS[1] === 'success'): ?><span class="badge bg-success ms-1" title="<?= h($__oswS[0]) ?>">✓</span><?php endif; ?>
    </button>
  </li>

  <?php if (!empty($row['w_ramach_is'])): ?>
  <li class="nav-item" role="presentation">
    <button class="nav-link<?php if($_tab==='formalnosci') echo ' active'; ?>" id="tab-formalnosci-btn" data-bs-toggle="tab"
            data-bs-target="#tab-formalnosci" type="button" role="tab">
      <i class="bi bi-building-check"></i> Formalności IS
    </button>
  </li>
  <?php endif; ?>

  <?php if (($row['forma_podpisania'] ?? '') === 'elektroniczna' && (docusign_is_enabled() || current_user()['role'] === 'admin')): ?>
  <li class="nav-item" role="presentation">
    <button class="nav-link" id="tab-docusign-btn" data-bs-toggle="tab"
            data-bs-target="#tab-docusign" type="button" role="tab">
      <i class="bi bi-pen-fill"></i> DocuSign
      <?php $__ds = $row['docusign_status'] ?? ''; ?>
      <?php if (in_array($__ds, ['sent','delivered'])): ?>
      <span class="badge bg-warning text-dark ms-1">●</span>
      <?php elseif ($__ds === 'completed'): ?>
      <span class="badge bg-success ms-1">✓</span>
      <?php elseif (in_array($__ds, ['declined','voided'])): ?>
      <span class="badge bg-danger ms-1">✗</span>
      <?php endif; ?>
    </button>
  </li>
  <?php endif; ?>

  <?php if (can_edit()) include dirname(dirname(__DIR__)) . '/modules/eSign/view/contractTabButton.php'; ?>

  <?php if (($row['forma_podpisania'] ?? '') === 'elektroniczna' && (autenti_is_enabled() || current_user()['role'] === 'admin')): ?>
  <li class="nav-item" role="presentation">
    <button class="nav-link" id="tab-autenti-btn" data-bs-toggle="tab"
            data-bs-target="#tab-autenti" type="button" role="tab">
      <i class="bi bi-pen-fill"></i> Autenti
      <?php $__at = $row['autenti_status'] ?? ''; ?>
      <?php if ($__at === 'IN_PROGRESS'): ?>
      <span class="badge bg-warning text-dark ms-1">●</span>
      <?php elseif ($__at === 'COMPLETED'): ?>
      <span class="badge bg-success ms-1">✓</span>
      <?php elseif (in_array($__at, ['DECLINED','CANCELLED','EXPIRED'])): ?>
      <span class="badge bg-danger ms-1">✗</span>
      <?php endif; ?>
    </button>
  </li>
  <?php endif; ?>

</ul>

<div class="tab-content cv-side-tabs-content" id="zlecenieTabsContent">

<!-- ═══════════════════ TAB 1 — UMOWA ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='umowa') echo ' show active'; ?>" id="tab-umowa" role="tabpanel">

  <?php if (can_edit() && !contract_is_locked($row)): ?>
  <!-- ═══ EDYCJA INLINE — natywny formularz (Bootstrap, bez Tailwindu), zapis jak w edit.php ═══ -->
  <?php include dirname(dirname(__DIR__)) . '/modules/zlecenie_inline/ui/inlineForm.php'; ?>
  <?php endif; ?>

  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#EEF4FF;color:#2563EB"><i class="bi bi-file-text-fill"></i></div>
      <span class="cv-section-title">Dane podstawowe</span>
    </div>
    <div class="cv-fields">
      <div class="cv-field"><div class="cv-label">Opiekun</div><div class="cv-value"><?= h($row['opiekun']) ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Data zawarcia</div><div class="cv-value"><?= date_pl($row['data_zawarcia']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Data rozpoczęcia</div><div class="cv-value"><?= date_pl($row['data_rozpoczecia']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Data zakończenia</div><div class="cv-value"><?= date_pl($row['data_zakonczenia']) ?></div></div>
      <div class="cv-field-full"><div class="cv-label">Przedmiot zlecenia</div><div class="cv-value"><?= nl2br(h($row['przedmiot_zlecenia'])) ?: '—' ?></div></div>
      <div class="cv-field-wide"><div class="cv-label">Numer projektu / źródło finansowania</div><div class="cv-value"><?= h($row['numer_projektu']) ?: '—' ?></div></div>
    </div>
  </div>

  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F0FDF4;color:#16A34A"><i class="bi bi-cash-coin"></i></div>
      <span class="cv-section-title">Wynagrodzenie i podatek</span>
    </div>
    <div class="cv-fields">
      <div class="cv-field"><div class="cv-label">Wynagrodzenie brutto</div><div class="cv-value fw-bold text-success"><?= money($row['wynagrodzenie_brutto']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Stawka</div><div class="cv-value"><?= money($row['stawka_kwota']) ?> (<?= h($row['typ_stawki']) ?: '—' ?>)</div></div>
      <div class="cv-field"><div class="cv-label">Liczba godzin planowana</div><div class="cv-value"><?= h($row['liczba_godzin_planowana']) ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Termin płatności</div><div class="cv-value"><?= h($row['termin_platnosci']) ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">KUP</div><div class="cv-value"><?= $row['kup'] && $row['kup'] !== 'brak' ? h($row['kup']) . '%' : '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Zaliczka podatek</div><div class="cv-value"><?= money($row['zaliczka_podatek']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Składki ZUS</div><div class="cv-value"><?= yn($row['zus_skladki']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Zwolnienie &lt;26 lat</div><div class="cv-value"><?= yn($row['zwolnienie_wiek']) ?></div></div>
      <?php if ($row['tytul_ubezpieczenia']): ?>
      <div class="cv-field-wide"><div class="cv-label">Tytuł ubezpieczenia</div><div class="cv-value"><?= h($row['tytul_ubezpieczenia']) ?></div></div>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($row['zus_skladki'])):
    // ── Rejestracja / wyrejestrowanie ZUS (termin: 7 dni od zdarzenia) ──────────
    $_zus_box = static function (string $label, string $action, ?string $done, ?string $anchor): string {
        if (!empty($done)) {
            return '<div class="cv-label">' . $label . '</div>'
                 . '<div class="cv-value"><span class="badge bg-success">' . $action . ': ' . date_pl($done) . '</span></div>';
        }
        if (empty($anchor)) {
            return '<div class="cv-label">' . $label . '</div>'
                 . '<div class="cv-value text-muted">brak daty odniesienia</div>';
        }
        $deadline = date('Y-m-d', strtotime($anchor . ' +7 days'));
        $dleft    = (int) round((strtotime($deadline) - strtotime(date('Y-m-d'))) / 86400);
        if     ($dleft < 0)  { $cls = 'danger';    $txt = 'po terminie (' . abs($dleft) . ' dni)'; }
        elseif ($dleft <= 3) { $cls = 'warning';   $txt = 'pozostało ' . $dleft . ' dni'; }
        else                 { $cls = 'secondary'; $txt = 'pozostało ' . $dleft . ' dni'; }
        return '<div class="cv-label">' . $label . '</div>'
             . '<div class="cv-value">Termin: <strong>' . date_pl($deadline) . '</strong> '
             . '<span class="badge bg-' . $cls . '">' . $txt . '</span></div>';
    };
    $_zus_anchor_reg = $row['data_rozpoczecia'] ?: $row['data_zawarcia'];
  ?>
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#FFF7ED;color:#EA580C"><i class="bi bi-shield-check"></i></div>
      <span class="cv-section-title">ZUS — rejestracja i wyrejestrowanie</span>
    </div>
    <div class="cv-fields">
      <div class="cv-field-wide"><?= $_zus_box('Zgłoszenie do ZUS (ZUA/ZZA)', 'Zgłoszono', $row['zus_data_rejestracji'] ?? null, $_zus_anchor_reg) ?></div>
      <?php if (empty($row['bezterminowa']) && !empty($row['data_zakonczenia'])): ?>
      <div class="cv-field-wide"><?= $_zus_box('Wyrejestrowanie z ZUS (ZWUA)', 'Wyrejestrowano', $row['zus_data_wyrejestrowania'] ?? null, $row['data_zakonczenia']) ?></div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F5F3FF;color:#7C3AED"><i class="bi bi-pen-fill"></i></div>
      <span class="cv-section-title">Rachunek i podpisanie</span>
    </div>
    <div class="cv-fields">
      <div class="cv-field"><div class="cv-label">Wymagany rachunek</div><div class="cv-value"><?= yn($row['wymagany_rachunek']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Data złożenia rachunku</div><div class="cv-value"><?= date_pl($row['data_zl_rachunku']) ?></div></div>
      <div class="cv-field"><div class="cv-label">Data rachunku</div><div class="cv-value"><?= date_pl($row['data_rachunku'] ?? '') ?></div></div>
      <div class="cv-field"><div class="cv-label">Za jaki okres jest rachunek</div><div class="cv-value"><?= h($row['okres_rachunku'] ?? '') ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Forma podpisania</div><div class="cv-value"><?= h(ucfirst($row['forma_podpisania'] ?? '')) ?: '—' ?></div></div>
      <?php if ($row['forma_podpisania'] === 'elektroniczna'): ?>
      <div class="cv-field"><div class="cv-label">Platforma</div><div class="cv-value"><?= h($row['platforma_el']) ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">ID dokumentu</div><div class="cv-value"><?= h($row['id_dokumentu_el']) ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Plik potwierdzenia</div><div class="cv-value"><?= upload_link_signed($row['plik_potwierdzenia']) ?></div></div>
      <?php elseif ($row['forma_podpisania'] === 'epodpis_kwalifikowany'): ?>
      <div class="cv-field"><div class="cv-label">Dostawca podpisu</div><div class="cv-value"><?= h($row['epodpis_dostawca'] ?? '') ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Nr certyfikatu</div><div class="cv-value font-monospace small"><?= h($row['epodpis_nr_certyfikatu'] ?? '') ?: '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Ważność certyfikatu</div><div class="cv-value"><?= date_pl($row['epodpis_data_waznosci'] ?? '') ?></div></div>
      <?php endif; ?>
      <?php if (!empty($row['podpisujacy_fundacja'])): ?>
      <div class="cv-field">
        <div class="cv-label">Podpisuje ze strony fundacji</div>
        <div class="cv-value fw-semibold"><?= h($row['podpisujacy_fundacja']) ?></div>
        <?php if (!empty($row['podpisujacy_stanowisko'])): ?>
        <div class="text-muted" style="font-size:.8rem"><?= h($row['podpisujacy_stanowisko']) ?></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($row['uwagi']): ?>
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F8FAFC;color:#64748B"><i class="bi bi-chat-left-text"></i></div>
      <span class="cv-section-title">Uwagi</span>
    </div>
    <div class="cv-value"><?= nl2br(h($row['uwagi'])) ?></div>
  </div>
  <?php endif; ?>

  <?php /* ── Dydaktyka: udostępnienie umowy panelowi dydaktyka TI ── */
    $_dyd_on    = !empty($row['dydaktyka_udostepnij']);
    $_dyd_instr = !empty($row['ti_instructor_user_id']) ? db_one("SELECT id, name, email FROM users WHERE id = ?", [(int)$row['ti_instructor_user_id']]) : null;
    $_dyd_guess = $_dyd_instr ?: (!empty($row['email']) ? db_one("SELECT id, name, email FROM users WHERE lower(email) = lower(?) AND is_active = 1", [(string)$row['email']]) : null);
  ?>
  <div class="cv-section" id="zl-dydaktyka">
    <div class="cv-section-head flex-wrap gap-2">
      <div class="cv-section-icon" style="background:#F0F9FF;color:#0284C7"><i class="bi bi-mortarboard"></i></div>
      <span class="cv-section-title">Dydaktyka</span>
      <span class="badge <?= $_dyd_on ? 'bg-success' : 'bg-secondary' ?>"><?= $_dyd_on ? 'Udostępniona' : 'Nieudostępniona' ?></span>
      <?php if (can_edit()): ?>
      <button type="button" class="btn btn-sm <?= $_dyd_on ? 'btn-outline-secondary' : 'btn-primary' ?> ms-auto" data-bs-toggle="modal" data-bs-target="#zlDydModal">
        <i class="bi bi-mortarboard me-1"></i><?= $_dyd_on ? 'Zmień udostępnienie' : 'Udostępnij dla dydaktyki' ?>
      </button>
      <?php endif; ?>
    </div>
    <div class="cv-fields">
      <div class="cv-field"><div class="cv-label">Prowadzący w e-dzienniku</div><div class="cv-value"><?= $_dyd_instr ? h($_dyd_instr['name'] . ($_dyd_instr['email'] ? ' (' . $_dyd_instr['email'] . ')' : '')) : '—' ?></div></div>
      <div class="cv-field"><div class="cv-label">Co to daje</div><div class="cv-value small">Umowa widoczna w panelu dydaktyka (Formalności), e-ewidencja godzin i lista obecności z podpisanych protokołów.
        <?= in_array($row['status'], ['anulowana', 'odrzucona'], true) ? '<br><span class="text-warning-emphasis">Nie działa dla umowy w statusie „' . h(contractStatusLabel($row['status'])) . '”.</span>' : '' ?></div></div>
    </div>
  </div>

  <?php if ($row['nr_roboczy'] || $row['nr_system'] || $row['nr_rejestru']): ?>
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F8FAFC;color:#94A3B8"><i class="bi bi-hash"></i></div>
      <span class="cv-section-title">Numery referencyjne</span>
    </div>
    <div class="cv-fields">
      <?php if ($row['nr_roboczy']): ?>
      <div class="cv-field"><div class="cv-label">Nr roboczy</div><div class="cv-value"><?= h($row['nr_roboczy']) ?></div></div>
      <?php endif; ?>
      <?php if ($row['nr_system']): ?>
      <div class="cv-field"><div class="cv-label">Nr ogólny (webNGO)</div><div class="cv-value"><?= h($row['nr_system']) ?></div></div>
      <?php endif; ?>
      <?php if ($row['nr_rejestru']): ?>
      <div class="cv-field"><div class="cv-label">Nr rejestru</div><div class="cv-value fw-bold font-monospace"><?= h($row['nr_rejestru']) ?></div></div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

<div class="row"><div class="col-lg-6">
  <?php require_once dirname(dirname(__DIR__)) . '/modules/holograms/logic/holograms.php'; holo_contract_card($TYPE, (int)$id); ?>
</div></div>
</div><!-- /tab-umowa -->

<!-- ═══════════════════ TAB 2 — ZLECENIOBIORCA ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='zleceniobiorca') echo ' show active'; ?>" id="tab-zleceniobiorca" role="tabpanel">

  <div class="row g-3">
  <div class="col-lg-8">

    <div class="cv-section">
      <div class="cv-section-head">
        <div class="cv-section-icon" style="background:#EEF4FF;color:#2563EB"><i class="bi bi-person-vcard"></i></div>
        <span class="cv-section-title">Dane osobowe</span>
      </div>
      <div class="cv-fields">
        <div class="cv-field-wide"><div class="cv-label">Imię i nazwisko</div><div class="cv-value fw-semibold"><?= h($row['imie_nazwisko']) ?: '—' ?></div></div>
        <div class="cv-field"><div class="cv-label">PESEL</div><div class="cv-value font-monospace"><?= rodo_sensitive($row['pesel'], 'umowy_zlecenie', 'pesel', (int)$row['id']) ?></div></div>
        <div class="cv-field"><div class="cv-label">Seria/nr dowodu</div><div class="cv-value"><?= h($row['seria_nr_dowodu']) ?: '—' ?></div></div>
        <div class="cv-field-wide"><div class="cv-label">Adres</div><div class="cv-value"><?= address_format($row, true) ?: '—' ?></div></div>
        <div class="cv-field"><div class="cv-label">Adres e-mail</div>
          <div class="cv-value">
            <?= $row['email'] ? '<a href="mailto:' . h($row['email']) . '">' . h($row['email']) . '</a>' : '—' ?>
          </div>
        </div>
        <div class="cv-field"><div class="cv-label">Urząd skarbowy</div><div class="cv-value"><?= h($row['urzad_skarbowy']) ?: '—' ?></div></div>
        <div class="cv-field-full"><div class="cv-label">Rachunek bankowy</div><div class="cv-value font-monospace"><?= h($row['rachunek_bankowy']) ?: '—' ?></div></div>
      </div>
    </div>

  </div>
  <div class="col-lg-4">
    <?php require_once dirname(dirname(__DIR__)) . '/includes/rodo.php'; rodo_contract_card($TYPE, (int)$id); ?>

    <?php if ($person): ?>
    <div class="card shadow-sm mb-3 border-primary border-opacity-25">
    <div class="card-header fw-semibold text-primary"><i class="bi bi-person-vcard"></i> Karta osoby</div>
    <div class="card-body small">
      <div class="fw-semibold mb-1">
        <a href="<?= APP_URL ?>/persons/view.php?id=<?= $person['id'] ?>" class="text-decoration-none">
          <?= h($person['imie_nazwisko']) ?>
        </a>
      </div>
      <?php if ($person['pesel']): ?><div class="text-muted">PESEL: <span class="font-monospace"><?= rodo_sensitive($person['pesel'], 'persons', 'pesel', (int)$person['id'], 'pesel', 'PESEL', (int)$person['id']) ?></span></div><?php endif; ?>
      <?php if ($person['email']): ?><div><a href="mailto:<?= h($person['email']) ?>"><?= h($person['email']) ?></a></div><?php endif; ?>
      <?php if ($person['telefon']): ?><div class="text-muted"><?= h($person['telefon']) ?></div><?php endif; ?>
      <?php if ($unit_name): ?><div class="mt-1"><span class="badge bg-secondary"><?= h($unit_name) ?></span></div><?php endif; ?>
      <div class="mt-2">
        <a href="<?= APP_URL ?>/persons/view.php?id=<?= $person['id'] ?>" class="btn btn-sm btn-outline-primary py-0">
          <i class="bi bi-arrow-right"></i> Profil osoby
        </a>
      </div>
    </div>
    </div>
    <?php elseif ($unit_name): ?>
    <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-diagram-3"></i> Komórka organizacyjna</div>
    <div class="card-body small"><span class="badge bg-secondary"><?= h($unit_name) ?></span></div>
    </div>
    <?php endif; ?>

    <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-paperclip"></i> Pliki</div>
    <div class="card-body">
      <div class="mb-2"><div class="detail-label">Plik umowy</div><?= upload_link_signed($row['plik_umowy']) ?></div>
    </div>
    </div>

    <!-- Opiekun umowy -->
    <?php $sup = supervisor_get($TYPE, $id); ?>
    <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-person-check"></i> Opiekun umowy</div>
    <div class="card-body">
      <?php if ($sup): ?>
        <div class="fw-semibold small"><?= h($sup['user_name']) ?></div>
        <div class="text-muted" style="font-size:.8rem"><?= h($sup['user_email']) ?></div>
      <?php else: ?>
        <div class="text-muted small">Nieprzypisany</div>
      <?php endif; ?>
      <?php if (can_edit()): ?>
      <form method="post" class="mt-2">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="_set_supervisor" value="1">
        <select name="sup_user_id" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">— brak —</option>
          <?php foreach (supervisors_all_editors() as $_se): ?>
          <option value="<?= (int)$_se['id'] ?>" <?= ($sup && (int)$sup['user_id']===(int)$_se['id']) ? 'selected' : '' ?>>
            <?= h($_se['name']) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php endif; ?>
    </div>
    </div>

    <div class="card shadow-sm">
    <div class="card-header fw-semibold">Metadata</div>
    <div class="card-body small text-muted">
      <div class="mb-1"><i class="bi bi-calendar-plus"></i> Dodano: <?= date_pl($row['created_at']) ?></div>
      <div><i class="bi bi-calendar-check"></i> Zmodyfikowano: <?= date_pl($row['updated_at']) ?></div>
    </div>
    </div>

  </div>
  </div>

</div><!-- /tab-zleceniobiorca -->

<!-- ═══════════════════ TAB 3 — DOKUMENTY ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='docs') echo ' show active'; ?>" id="tab-docs" role="tabpanel">

  <?php require_once dirname(__DIR__, 2) . '/modules/application_documents/view/contractApplications.php'; echo appDocsContractPanelHtml('zlecenie', (int)$id, (string)($row['email'] ?? '')); ?>

  <div class="card shadow-sm mb-3">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-envelope-paper"></i> Pisma</span>
    <?php if (can_edit()): ?>
    <a href="<?= APP_URL ?>/contracts/letters/add.php?type=<?= $TYPE ?>&id=<?= $id ?>" class="btn btn-sm btn-outline-primary">
      <i class="bi bi-plus-lg"></i> Dodaj pismo
    </a>
    <?php endif; ?>
  </div>
  <?php if ($_letters): ?>
  <div class="table-responsive">
  <table class="table table-sm table-hover mb-0 align-middle">
    <thead class="table-light">
      <tr><th>Kierunek</th><th>Typ</th><th>Tytuł</th><th>Data</th><th>Strona</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($_letters as $_l): ?>
    <tr>
      <td><?= letter_direction_badge($_l['kierunek']) ?></td>
      <td><?= letter_type_badge($_l['typ_pisma']) ?></td>
      <td>
        <a href="<?= APP_URL ?>/contracts/letters/view.php?id=<?= $_l['id'] ?>" class="text-decoration-none">
          <?= h($_l['tytul']) ?>
        </a>
        <?php if ($_l['email_sent']): ?><i class="bi bi-envelope-check text-success ms-1" title="E-mail wysłany"></i><?php endif; ?>
        <?php if ($_l['plik']): ?><i class="bi bi-paperclip text-muted ms-1" title="Z plikiem"></i><?php endif; ?>
      </td>
      <td class="small text-nowrap"><?= date_pl($_l['data_pisma']) ?></td>
      <td class="small"><?= h($_l['kierunek'] === 'wychodzące' ? ($_l['odbiorca'] ?: '—') : ($_l['nadawca'] ?: '—')) ?></td>
      <td class="text-end text-nowrap">
        <a href="<?= APP_URL ?>/contracts/letters/view.php?id=<?= $_l['id'] ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-eye"></i></a>
        <?php if (can_edit()): ?>
        <a href="<?= APP_URL ?>/contracts/letters/edit.php?id=<?= $_l['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edytuj"><i class="bi bi-pencil"></i></a>
        <?php endif; ?>
        <?php if ($_l['plik']): ?>
        <a href="<?= h(letter_file_url($_l['plik'])) ?>" download class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i></a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div class="card-body text-muted small">Brak pism dla tej umowy.</div>
  <?php endif; ?>
  </div>

  <?php include dirname(__DIR__, 2) . '/modules/zlecenie_oswiadczenie/view/_umowaDokumenty.php'; ?>

  <?php include dirname(dirname(__DIR__)) . '/includes/_contract_ezd_panel.php'; ?>

  <?php include dirname(dirname(__DIR__)) . '/includes/_contract_teams_panel.php'; ?>
  <?php include dirname(dirname(__DIR__)) . '/includes/_contract_links_panel.php'; ?>

  <?php include dirname(__DIR__, 2) . '/modules/skierowania_badania/view/_umowaPanel.php'; ?>

  <?php include dirname(dirname(__DIR__)) . '/includes/_contract_certs_ezd.php'; ?>

</div><!-- /tab-docs -->

<!-- ═══════════════════ TAB — ROZLICZENIA ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='rozliczenia') echo ' show active'; ?>" id="tab-rozliczenia" role="tabpanel">
  <?php $_zl_okres_open = zl_okres_open_months($row); if ($_zl_okres_open): ?>
  <div class="alert alert-warning d-flex gap-2 align-items-start" role="status">
    <i class="bi bi-calendar2-check fs-5" aria-hidden="true"></i>
    <div><strong>Okres do rozliczenia:</strong> niezamknięte w saldzie <?= h(implode(', ', array_map('zl_ew_ym_label', $_zl_okres_open))) ?>.
      Sprawdź godziny i rachunki, a potem zamknij miesiąc poniżej — po zamknięciu wszystkich minionych miesięcy umowa wróci do statusu „Aktywna”.</div>
  </div>
  <?php endif; ?>
  <!-- ═══ SALDO ROZLICZEŃ — należność / wypłata z rachunków / pozostało (przenoszone na kolejny miesiąc) ═══ -->
  <?php $_S = $_zl_ledger['suma']; $_is_godz = $_S['typ_stawki'] === 'godzinowo'; ?>
  <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span><i class="bi bi-calculator"></i> Saldo rozliczeń</span>
      <span class="small fw-normal text-muted">
        <?php if ($_S['typ_stawki'] === 'godzinowo'): ?>stawka <?= money($_S['stawka']) ?>/h
        <?php elseif ($_S['typ_stawki'] === 'ryczalt'): ?>ryczałt <?= money((float)$_S['ryczalt']) ?> za całość
        <?php else: ?>brak typu stawki w umowie — należność tylko ręcznie lub przez korekty<?php endif; ?>
      </span>
    </div>
    <div class="card-body pb-2">
      <div class="row g-2 text-center mb-2">
        <div class="col-6 col-md-2"><div class="border rounded p-2"><div class="fs-5 fw-bold"><?= number_format($_S['godziny_rozl'], 2, ',', ' ') ?> h</div><div class="text-muted small">godz. rozliczanych</div></div></div>
        <div class="col-6 col-md-2"><div class="border rounded p-2"><div class="fs-5 fw-bold"><?= money($_S['naleznosc']) ?></div><div class="text-muted small">należność razem</div></div></div>
        <div class="col-6 col-md-2"><div class="border rounded p-2"><div class="fs-5 fw-bold text-success"><?= money($_S['wyplata']) ?></div><div class="text-muted small">wypłacono (rachunki)</div></div></div>
        <div class="col-6 col-md-2"><div class="border rounded p-2 <?= abs($_S['pozostalo']) > 0.004 ? ($_S['pozostalo'] > 0 ? 'border-warning' : 'border-danger') : 'border-success' ?>">
          <div class="fs-5 fw-bold <?= $_S['pozostalo'] > 0.004 ? 'text-warning-emphasis' : ($_S['pozostalo'] < -0.004 ? 'text-danger' : 'text-success') ?>"><?= money($_S['pozostalo']) ?></div>
          <div class="text-muted small"><?= $_S['pozostalo'] < -0.004 ? 'nadpłata' : 'pozostało do rozliczenia' ?></div></div></div>
        <?php if ($_is_godz): ?>
        <div class="col-6 col-md-2"><div class="border rounded p-2"><div class="fs-5 fw-bold <?= $_S['brakuje_godzin'] > 0 ? 'text-danger' : '' ?>"><?= number_format($_S['brakuje_godzin'], 2, ',', ' ') ?> h</div><div class="text-muted small">brakuje w ewidencji</div></div></div>
        <div class="col-6 col-md-2"><div class="border rounded p-2"><div class="fs-5 fw-bold <?= $_S['nadmiar_godzin'] > 0 ? 'text-warning-emphasis' : '' ?>"><?= number_format($_S['nadmiar_godzin'], 2, ',', ' ') ?> h</div><div class="text-muted small">nieopłaconych</div></div></div>
        <?php endif; ?>
      </div>
      <?php if ($_zl_rach_np): ?>
      <div class="alert alert-warning small py-2 mb-2">
        <i class="bi bi-question-circle"></i> Rachunki bez wpisanego okresu — miesiąc salda odgadnięty
        <?php foreach ($_zl_rach_np as $_n): ?>
          <span class="badge text-bg-light border ms-1">#<?= (int)$_n['id'] ?><?= $_n['numer'] ? ' ' . h($_n['numer']) : '' ?> → <?= h(zl_ew_ym_label($_n['ym'])) ?> (z <?= $_n['zrodlo'] === 'tekst' ? 'tekstu „' . h($_n['okres']) . '”' : 'daty wystawienia' ?>)</span>
        <?php endforeach; ?>
        <?php if (can_edit()): ?> — popraw przypisanie w kolumnie „Wypłata” poniżej.<?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="small text-muted mb-2">
        Saldo liczone od <b><?= h(zl_ew_ym_label($_zl_ledger['suma']['saldo_od'] ?? zl_okres_od())) ?></b> — wcześniejsze miesiące (rozliczane częściowo poza systemem) są tylko informacyjne: nie przenoszą salda i nie wchodzą do sum.
        Należność = godziny rozliczane × stawka (+ korekty). Wypłata = suma rachunków z rejestru przypisanych do miesiąca (można ustalić ręcznie).
        Pozostało = należność + saldo z poprzedniego miesiąca − wypłata; przechodzi na kolejny miesiąc. System nie generuje rachunków — robi to księgowy.
      </div>
    </div>

    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 align-middle" style="font-size:.84rem">
      <thead class="table-light">
        <tr>
          <th>Miesiąc</th>
          <th class="text-end" title="Godziny z ewidencji w miesiącu">Ewid.</th>
          <th class="text-end" title="Przesunięcia: −z miesiąca / +do miesiąca, korekty godzin">Przes./kor.</th>
          <th class="text-end" title="Godziny rozliczane w tym miesiącu">Rozl. h</th>
          <th class="text-end">Należność</th>
          <th class="text-end" title="Saldo przeniesione z poprzedniego miesiąca">Z poprz.</th>
          <th class="text-end">Do rozl.</th>
          <th class="text-end">Wypłata</th>
          <th class="text-end" title="Rachunek vs należność tego miesiąca">Różnica</th>
          <th class="text-end">Pozostało</th>
          <th>Stan</th>
          <?php if (can_edit()): ?><th></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php if (!$_zl_ledger['miesiace']): ?>
        <tr><td colspan="12" class="text-center text-muted py-3">Brak miesięcy do rozliczenia.</td></tr>
      <?php endif; ?>
      <?php foreach ($_zl_ledger['miesiace'] as $_m): $_mid = str_replace('-', '', $_m['ym']); $_mlock = $_m['status'] === 'zamkniety'; ?>
        <tr class="<?= !empty($_m['poza_systemem']) ? 'table-light text-muted' : ($_mlock ? 'table-light' : ($_m['is_current'] ? 'table-primary bg-opacity-10' : '')) ?>">
          <td class="text-nowrap fw-semibold">
            <a href="?id=<?= $id ?>&tab=godziny&ym=<?= h($_m['ym']) ?>" class="text-decoration-none"><?= h($_m['label']) ?></a>
            <?php if ($_m['godziny_zrodlo'] === 'karta'): ?><i class="bi bi-calendar-check text-muted" title="godziny z ręcznej karty miesięcznej"></i><?php endif; ?>
            <?php if (!empty($_m['poza_systemem'])): ?>
              <span class="badge rounded-pill text-bg-warning ms-1" title="Miesiąc sprzed uruchomienia salda w systemie (<?= h(zl_ew_ym_label(zl_okres_od())) ?>) — część rozliczeń była prowadzona poza systemem; dane mogą być niepełne." style="font-size:.68rem"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Rozliczany częściowo poza systemem</span>
            <?php endif; ?>
          </td>
          <td class="text-end"><?= number_format($_m['godziny_ewid'], 2, ',', ' ') ?></td>
          <td class="text-end text-nowrap small">
            <?php $_pk = -$_m['przes_out'] + $_m['przes_in'] + $_m['korekty_godziny']; ?>
            <?= abs($_pk) > 0.004 ? ($_pk > 0 ? '+' : '') . number_format($_pk, 2, ',', ' ') : '—' ?>
          </td>
          <td class="text-end fw-semibold"><?= number_format($_m['godziny_rozl'], 2, ',', ' ') ?></td>
          <td class="text-end text-nowrap">
            <?= money($_m['naleznosc']) ?>
            <?php if ($_m['naleznosc_override'] !== null): ?><i class="bi bi-pencil-square text-primary" title="ustalona ręcznie (z godzin: <?= money($_m['naleznosc_auto']) ?>)"></i><?php endif; ?>
            <?php if (abs($_m['korekty_kwota']) > 0.004): ?><div class="small text-muted">w tym korekty <?= ($_m['korekty_kwota'] > 0 ? '+' : '') . money($_m['korekty_kwota']) ?></div><?php endif; ?>
          </td>
          <td class="text-end text-nowrap <?= $_m['przeniesione_in'] < -0.004 ? 'text-danger' : '' ?>"><?= abs($_m['przeniesione_in']) > 0.004 ? money($_m['przeniesione_in']) : '—' ?></td>
          <td class="text-end text-nowrap"><?= money($_m['do_rozliczenia']) ?></td>
          <td class="text-end text-nowrap">
            <?= money($_m['wyplata']) ?>
            <?php if ($_m['wyplata_override'] !== null): ?><i class="bi bi-pencil-square text-primary" title="ustalona ręcznie (rachunki: <?= money($_m['wyplata_rachunki']) ?>)"></i><?php endif; ?>
            <?php foreach ($_m['rachunki'] as $_r): ?>
              <div class="small text-muted text-nowrap">
                <a href="?id=<?= $id ?>&tab=rachunki" class="text-decoration-none">#<?= (int)$_r['id'] ?><?= $_r['numer'] ? ' ' . h($_r['numer']) : '' ?></a>
                <?= money($_r['kwota']) ?>
                <?php if (!empty($_r['laczony'])): ?><span class="badge text-bg-light border" title="Rachunek łączony za <?= h($_r['okres']) ?>: <?= money($_r['kwota_calosc']) ?>, podział <?= $_r['podzial'] === 'reczny' ? 'ręczny' : 'automatyczny' ?>">część z <?= money($_r['kwota_calosc']) ?></span><?php endif; ?>
                <?php if ($_r['zrodlo_ym'] === 'reczne'): ?><i class="bi bi-pin-angle" title="przypisany ręcznie"></i><?php elseif (in_array($_r['zrodlo_ym'], ['tekst','data'], true)): ?><i class="bi bi-question-circle text-warning" title="miesiąc odgadnięty"></i><?php endif; ?>
                <?php if (can_edit() && !$_mlock && empty($_r['laczony'])): ?>
                <button type="button" class="btn btn-link btn-sm p-0 align-baseline" style="font-size:.75rem" onclick="document.getElementById('zlr-ym-<?= (int)$_r['id'] ?>').classList.toggle('d-none')">zmień mies.</button>
                <form method="post" id="zlr-ym-<?= (int)$_r['id'] ?>" class="d-none d-inline-flex gap-1 mt-1">
                  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="rach_ym"><input type="hidden" name="rachunek_id" value="<?= (int)$_r['id'] ?>"><input type="hidden" name="ym" value="<?= h($_m['ym']) ?>">
                  <input type="month" name="rach_ym" class="form-control form-control-sm" style="width:9rem" value="<?= h($_m['ym']) ?>" aria-label="Miesiąc salda rachunku">
                  <button type="submit" class="btn btn-sm btn-outline-primary">OK</button>
                </form>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </td>
          <td class="text-end text-nowrap">
            <?php if (abs($_m['roznica']) > 0.004): ?>
              <span class="<?= $_m['roznica'] > 0 ? 'text-danger' : 'text-warning-emphasis' ?>"><?= ($_m['roznica'] > 0 ? '+' : '') . money($_m['roznica']) ?></span>
              <?php if ($_m['brakuje_godzin'] > 0): ?><div class="small text-danger">brakuje <?= number_format($_m['brakuje_godzin'], 2, ',', ' ') ?> h</div>
              <?php elseif ($_m['nadmiar_godzin'] > 0): ?><div class="small text-muted"><?= number_format($_m['nadmiar_godzin'], 2, ',', ' ') ?> h nieopłac.</div><?php endif; ?>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td class="text-end text-nowrap fw-semibold <?= $_m['pozostalo'] > 0.004 ? 'text-warning-emphasis' : ($_m['pozostalo'] < -0.004 ? 'text-danger' : 'text-success') ?>"><?= money($_m['pozostalo']) ?></td>
          <td class="text-nowrap">
            <?php if ($_mlock): ?><span class="badge text-bg-secondary"><i class="bi bi-lock"></i> zamknięty</span>
            <?php else: ?><span class="badge text-bg-success-subtle text-success-emphasis border">otwarty</span><?php endif; ?>
            <?php if ($_m['uwagi']): ?><i class="bi bi-chat-left-text text-muted" title="<?= h($_m['uwagi']) ?>"></i><?php endif; ?>
          </td>
          <?php if (can_edit()): ?>
          <td class="text-end text-nowrap">
            <button type="button" class="btn btn-xs btn-outline-secondary" style="font-size:.72rem;padding:.15rem .45rem" onclick="document.getElementById('zls-<?= $_mid ?>').classList.toggle('d-none')" aria-label="Akcje miesiąca"><i class="bi bi-three-dots"></i></button>
          </td>
          <?php endif; ?>
        </tr>
        <?php if (can_edit()): ?>
        <tr id="zls-<?= $_mid ?>" class="d-none">
          <td colspan="12" style="background:#F8FAFC">
            <div class="d-flex flex-wrap gap-3 align-items-start p-2">
              <?php if (!$_mlock): ?>
              <form method="post" class="d-flex gap-1 align-items-end">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="naleznosc"><input type="hidden" name="ym" value="<?= h($_m['ym']) ?>">
                <div><label class="form-label small mb-0">Należność ręcznie (puste = z godzin)</label>
                  <input type="number" step="0.01" name="naleznosc" class="form-control form-control-sm" style="width:9rem" value="<?= $_m['naleznosc_override'] !== null ? h($_m['naleznosc_override']) : '' ?>"></div>
                <button class="btn btn-sm btn-outline-primary">Zapisz</button>
              </form>
              <form method="post" class="d-flex gap-1 align-items-end">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="wyplata"><input type="hidden" name="ym" value="<?= h($_m['ym']) ?>">
                <div><label class="form-label small mb-0">Wypłata ręcznie (puste = wg rachunków)</label>
                  <input type="number" step="0.01" name="wyplata" class="form-control form-control-sm" style="width:9rem" value="<?= $_m['wyplata_override'] !== null ? h($_m['wyplata_override']) : '' ?>"></div>
                <button class="btn btn-sm btn-outline-primary">Zapisz</button>
              </form>
              <form method="post" class="d-flex gap-1 align-items-end" onsubmit="return confirm('Zamknąć <?= h($_m['label']) ?> w saldzie? Godziny, przesunięcia i przypisania rachunków tego miesiąca staną się tylko do odczytu.')">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="zamknij"><input type="hidden" name="ym" value="<?= h($_m['ym']) ?>">
                <div><label class="form-label small mb-0">Uwagi do zamknięcia</label>
                  <input type="text" name="uwagi" class="form-control form-control-sm" style="width:14rem" placeholder="opcjonalnie"></div>
                <button class="btn btn-sm btn-dark"><i class="bi bi-lock"></i> Zamknij miesiąc</button>
              </form>
              <?php else: ?>
              <form method="post" class="d-flex gap-1 align-items-end">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="otworz"><input type="hidden" name="ym" value="<?= h($_m['ym']) ?>">
                <div><label class="form-label small mb-0">Powód ponownego otwarcia</label>
                  <input type="text" name="powod" class="form-control form-control-sm" style="width:18rem" required minlength="5"></div>
                <button class="btn btn-sm btn-outline-dark"><i class="bi bi-unlock"></i> Otwórz ponownie</button>
              </form>
              <div class="small text-muted align-self-center">Zamknięty miesiąc: błędy poprawia się <b>korektą</b> zaksięgowaną w otwartym miesiącu.</div>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <?php if ($_zl_rach_lacz): ?>
  <!-- Rachunki łączone — podział kwoty na miesiące -->
  <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-layers"></i> Rachunki łączone (za kilka miesięcy) <span class="small fw-normal text-muted ms-2">wypłata łączona rozkładana na miesiące salda — automatycznie proporcjonalnie do należności albo ręcznie</span></div>
    <div class="card-body">
      <?php foreach ($_zl_rach_lacz as $_rl): ?>
      <form method="post" class="d-flex flex-wrap align-items-end gap-2 mb-2 pb-2" style="border-bottom:1px dashed #E2E8F0">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="rach_podzial"><input type="hidden" name="rachunek_id" value="<?= (int)$_rl['id'] ?>">
        <div class="me-2" style="min-width:14rem">
          <div class="fw-semibold">#<?= (int)$_rl['id'] ?><?= $_rl['numer'] ? ' ' . h($_rl['numer']) : '' ?> · <?= money($_rl['kwota']) ?></div>
          <div class="small text-muted"><?= h($_rl['okres']) ?> · podział <?= $_rl['reczny'] ? 'ręczny' : ($_rl['zrodlo'] === 'rowno' ? 'po równo (brak należności)' : 'proporcjonalny do należności') ?><?= $_rl['locked'] ? ' · <i class="bi bi-lock"></i> miesiąc zamknięty' : '' ?></div>
        </div>
        <?php foreach ($_rl['months'] as $_ym): ?>
        <div>
          <label class="form-label small mb-0" for="zlpd-<?= (int)$_rl['id'] ?>-<?= h($_ym) ?>"><?= h(zl_ew_ym_label($_ym)) ?></label>
          <input id="zlpd-<?= (int)$_rl['id'] ?>-<?= h($_ym) ?>" type="number" step="0.01" min="0" name="podzial[<?= h($_ym) ?>]" class="form-control form-control-sm" style="width:8rem"
                 value="<?= isset($_rl['podzial'][$_ym]) ? h(number_format($_rl['podzial'][$_ym], 2, '.', '')) : '' ?>" <?= (!can_edit() || $_rl['locked']) ? 'disabled' : '' ?>>
        </div>
        <?php endforeach; ?>
        <?php if (can_edit() && !$_rl['locked']): ?>
        <button type="submit" class="btn btn-sm btn-outline-primary">Zapisz podział</button>
        <button type="submit" class="btn btn-sm btn-link text-muted" onclick="this.form.querySelectorAll('input[name^=podzial]').forEach(i => i.value = '')">Automatycznie</button>
        <?php endif; ?>
      </form>
      <?php endforeach; ?>
      <div class="small text-muted">Suma podziału nie może przekroczyć kwoty rachunku; nieprzypisana reszta trafia do ostatniego miesiąca okresu. Kilka osobnych rachunków w jednym miesiącu sumuje się do wypłaty tego miesiąca.</div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Korekty -->
  <div class="card shadow-sm mb-3">
    <div class="card-header fw-semibold"><i class="bi bi-pencil-square"></i> Korekty rozliczeń <span class="small fw-normal text-muted ms-2">gdy coś było źle wyrachunkowane — księgowane w otwartym miesiącu, z odniesieniem do miesiąca lub rachunku, którego dotyczą</span></div>
    <?php if ($_zl_korekty): ?>
    <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle" style="font-size:.84rem">
      <thead class="table-light"><tr><th>Zaksięgowano w</th><th>Dotyczy</th><th class="text-end">Kwota</th><th class="text-end">Godziny</th><th>Rachunek</th><th>Powód</th><th>Kto</th><?php if (can_edit()): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($_zl_korekty as $_k): $_klock = zl_rozl_month_locked($id, $_k['ym']); ?>
        <tr>
          <td class="text-nowrap"><?= h(zl_ew_ym_label($_k['ym'])) ?></td>
          <td class="text-nowrap"><?= $_k['dotyczy_ym'] ? h(zl_ew_ym_label($_k['dotyczy_ym'])) : '—' ?></td>
          <td class="text-end text-nowrap <?= (float)$_k['kwota'] < 0 ? 'text-danger' : 'text-success' ?>"><?= ((float)$_k['kwota'] > 0 ? '+' : '') . money((float)$_k['kwota']) ?></td>
          <td class="text-end text-nowrap"><?= abs((float)$_k['godziny']) > 0.004 ? ((float)$_k['godziny'] > 0 ? '+' : '') . number_format((float)$_k['godziny'], 2, ',', ' ') . ' h' : '—' ?></td>
          <td class="text-nowrap small"><?= $_k['rachunek_id'] ? '#' . (int)$_k['rachunek_id'] . ($_k['rachunek_numer'] ? ' ' . h($_k['rachunek_numer']) : '') : '—' ?></td>
          <td class="small"><?= h($_k['powod']) ?></td>
          <td class="small text-muted"><?= h($_k['created_by_name'] ?? '—') ?><br><span style="font-size:.8em"><?= date_pl($_k['created_at']) ?></span></td>
          <?php if (can_edit()): ?>
          <td class="text-end">
            <?php if (!$_klock): ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Usunąć korektę?')">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="korekta_del"><input type="hidden" name="korekta_id" value="<?= (int)$_k['id'] ?>">
              <button type="submit" class="btn btn-xs btn-outline-danger" style="font-size:.72rem;padding:.15rem .45rem" aria-label="Usuń korektę"><i class="bi bi-trash"></i></button>
            </form>
            <?php else: ?><i class="bi bi-lock text-muted"></i><?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php if (can_edit()): ?>
    <div class="card-body">
      <form method="post" class="row g-2 align-items-end">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="korekta">
        <div class="col-md-2"><label class="form-label small fw-semibold" for="zlk-ym">Księguj w</label><input id="zlk-ym" type="month" name="ym" class="form-control form-control-sm" value="<?= h(rachunek_target_month()) ?>" required></div>
        <div class="col-md-2"><label class="form-label small fw-semibold" for="zlk-dot">Dotyczy miesiąca</label><input id="zlk-dot" type="month" name="dotyczy_ym" class="form-control form-control-sm"></div>
        <div class="col-md-2"><label class="form-label small fw-semibold" for="zlk-kw">Kwota (±)</label><input id="zlk-kw" type="number" step="0.01" name="kwota" class="form-control form-control-sm" placeholder="np. -120.00"></div>
        <div class="col-md-1"><label class="form-label small fw-semibold" for="zlk-g">Godz. (±)</label><input id="zlk-g" type="number" step="0.25" name="godziny" class="form-control form-control-sm" placeholder="0"></div>
        <div class="col-md-2"><label class="form-label small fw-semibold" for="zlk-r">Rachunek</label>
          <select id="zlk-r" name="rachunek_id" class="form-select form-select-sm"><option value="">—</option>
            <?php foreach ($rachunki as $_rr): ?><option value="<?= (int)$_rr['id'] ?>">#<?= (int)$_rr['id'] ?><?= $_rr['numer'] ? ' ' . h($_rr['numer']) : '' ?> · <?= $_rr['kwota_brutto'] !== null ? money((float)$_rr['kwota_brutto']) : '—' ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label class="form-label small fw-semibold" for="zlk-p">Powód <span class="text-danger">*</span></label><input id="zlk-p" type="text" name="powod" class="form-control form-control-sm" required placeholder="co było źle wyliczone"></div>
        <div class="col-12 d-flex justify-content-end"><button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-plus-lg"></i> Dodaj korektę</button></div>
      </form>
    </div>
    <?php endif; ?>
  </div>

  <?php $_ksieg_addr = org_setting('ksiegowy_email'); ?>
  <div class="card shadow-sm">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-cash-coin"></i> Rozliczenia umowy</span>
    <?php if (can_edit() && $_zl_dec_rozl): ?>
    <span class="badge text-bg-warning"><i class="bi bi-lock me-1" aria-hidden="true"></i>Grudzień rozliczony (#<?= (int)$_zl_dec_rozl['id'] ?>), kolejne rozliczenia w tym roku zablokowane</span>
    <?php elseif (can_edit()): ?>
    <span class="d-flex gap-2">
    <?php if (date('m') === '12' && !$_zl_dec_rozl): ?>
    <button type="button" class="btn btn-sm btn-warning" data-prefill="<?= h(json_encode(rachunek_dane_prefill_grudzien($row, $_zl_ledger ?? null), JSON_UNESCAPED_UNICODE)) ?>"
            onclick="cvhOpenRozliczenie({prefill: JSON.parse(this.dataset.prefill)})">
      <i class="bi bi-receipt me-1" aria-hidden="true"></i>Wystaw za grudzień
    </button>
    <?php endif; ?>
    <button type="button" class="btn btn-sm btn-primary" onclick="cvhOpenRozliczenie(null)">
      <i class="bi bi-receipt-cutoff"></i> Zlecenie wystawienia rachunku
    </button>
    </span>
    <?php endif; ?>
  </div>
  <?php if (can_edit()):
    require_once __DIR__ . '/../../modules/zlZestawienie/lib/ZlZestawienie.php';
    $_zy  = (int)date('Y');
    $_zse = ZlZestawienie::envelope($id, $_zy);
    $_zsu = supervisor_get('zlecenie', $id); ?>
  <div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom small" style="background:#F8FAFF">
    <span><i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i>Zestawienie należności i wypłat za <?= $_zy ?> (wszystkie miesiące z grudniem)</span>
    <?php if ($_zse): ?>
    <span class="badge <?= $_zse['status'] === 'podpisana' ? 'text-bg-success' : ($_zse['status'] === 'w_toku' ? 'text-bg-warning' : 'text-bg-secondary') ?>"><?= h(ESign::STATUSES[$_zse['status']] ?? $_zse['status']) ?> · <?= h($_zse['public_code']) ?></span>
    <?php endif; ?>
    <span class="ms-auto d-flex gap-2">
      <a class="btn btn-sm btn-outline-secondary" href="view.php?id=<?= $id ?>&amp;zestawienie_pdf=<?= $_zy ?>" target="_blank" rel="noopener">Podgląd PDF</a>
      <?php if (!$_zse || !in_array($_zse['status'], ['w_toku', 'podpisana'], true)): ?>
      <form method="post" class="d-inline" onsubmit="return confirm('Wysłać zestawienie za <?= $_zy ?> do podpisu: <?= h(addslashes((string)($_zsu['user_name'] ?? 'brak kierownika'))) ?>?')">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_zestawienie" value="1"><input type="hidden" name="rok" value="<?= $_zy ?>">
        <button type="submit" class="btn btn-sm btn-primary" <?= $_zsu ? '' : 'disabled aria-describedby="zlZsBrak"' ?>><i class="bi bi-pen me-1" aria-hidden="true"></i>Wyślij kierownikowi do podpisu</button>
      </form>
      <?php endif; ?>
    </span>
    <?php if (!$_zsu): ?><span id="zlZsBrak" class="w-100 text-danger">Umowa nie ma opiekuna (kierownika). Ustaw go, żeby wysłać zestawienie.</span><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if (!$_ksieg_addr): ?>
  <div class="card-body pb-0">
    <div class="alert alert-warning small mb-0 py-2">
      <i class="bi bi-exclamation-triangle"></i> Adres księgowego nie jest ustawiony — wysyłka e-mail będzie niedostępna.
      Uzupełnij go w <a href="<?= APP_URL ?>/admin/org_settings.php?tab=mail">Ustawienia → Poczta</a>.
    </div>
  </div>
  <?php endif; ?>

  <?php if ($rozliczenia): ?>
  <div class="table-responsive">
  <table class="table table-sm table-hover mb-0 align-middle">
    <thead class="table-light">
      <tr><th>#</th><th>Status</th><th>Okres</th><th>Data rachunku</th><th>Kwota</th><th>Utworzył</th><th>Powiadomienie</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rozliczenia as $rz): ?>
    <tr id="rozl-row-<?= (int)$rz['id'] ?>">
      <td class="text-muted">#<?= (int)$rz['id'] ?></td>
      <td><?= rozliczenie_status_badge($rz['status']) ?></td>
      <td><?= h($rz['okres']) ?: '—' ?></td>
      <td class="text-nowrap"><?= date_pl($rz['data_rachunku']) ?></td>
      <td class="text-nowrap"><?= $rz['kwota_brutto'] !== null ? money((float)$rz['kwota_brutto']) : '—' ?></td>
      <td class="small text-muted">
        <?= h($rz['created_by_name'] ?? '—') ?><br>
        <span style="font-size:.8em"><?= date_pl($rz['created_at']) ?></span>
      </td>
      <td class="small text-nowrap" id="rozl-notif-<?= (int)$rz['id'] ?>">
        <?php if (!empty($rz['notified_at'])): ?>
          <span class="text-success" title="Wysłano do: <?= h($rz['notified_to_email'] ?? '') ?> (<?= date_pl($rz['notified_at']) ?>)">
            <i class="bi bi-person-check"></i>
            <span class="d-none d-xl-inline"><?= date_pl($rz['notified_at']) ?></span>
          </span>
        <?php else: ?>
          <span class="text-muted">—</span>
        <?php endif; ?>
      </td>
      <td class="text-end text-nowrap">
        <a href="<?= APP_URL ?>/contracts/zlecenie/ksiegowy_print.php?id=<?= $id ?>&rozliczenie_id=<?= (int)$rz['id'] ?>"
           target="_blank" class="btn btn-sm btn-outline-secondary" title="PDF dla księgowego"><i class="bi bi-file-earmark-pdf"></i></a>
        <?php if (can_edit() && $rz['status'] !== 'rozliczone' && $rz['status'] !== 'anulowane'): ?>
          <?php if ($_ksieg_addr && empty($rz['nie_wysylac'])): ?>
          <button type="button" class="btn btn-sm btn-outline-primary" onclick="rozlSend(<?= (int)$rz['id'] ?>, this)" title="Wyślij dane do księgowego">
            <i class="bi bi-envelope"></i>
          </button>
          <?php endif; ?>
          <?php if (!empty($row['email'])): ?>
          <button type="button" class="btn btn-sm btn-outline-info" onclick="rozlNotify(<?= (int)$rz['id'] ?>, this)"
                  title="Wyślij rachunek do zleceniobiorcy (<?= h($row['email']) ?>)">
            <i class="bi bi-person-lines-fill"></i>
          </button>
          <?php else: ?>
          <button type="button" class="btn btn-sm btn-outline-info" disabled
                  title="Brak adresu e-mail zleceniobiorcy — uzupełnij w zakładce Zleceniobiorca">
            <i class="bi bi-person-lines-fill"></i>
          </button>
          <?php endif; ?>
          <button type="button" class="btn btn-sm btn-outline-success" onclick="rozlSettle(<?= (int)$rz['id'] ?>, this)" title="Oznacz jako rozliczone">
            <i class="bi bi-check2-circle"></i>
          </button>
        <?php endif; ?>
        <?php if ((current_user()['role'] ?? '') === 'admin'): ?>
          <button type="button" class="btn btn-sm btn-outline-danger ms-1"
                  onclick="rozlDelete(<?= (int)$rz['id'] ?>)" title="Usuń rozliczenie (wymaga kodu IKA i powodu)">
            <i class="bi bi-trash"></i>
          </button>
        <?php endif; ?>
        <?php if (!empty($rz['nie_wysylac'])): ?>
        <span class="badge bg-light text-secondary border ms-1" title="Oznaczone: nie wysyłać do księgowego"><i class="bi bi-envelope-slash"></i> Bez wysyłki</span>
        <?php elseif ($rz['status'] === 'wyslane' && $rz['sent_to_email']): ?>
        <i class="bi bi-envelope-check text-info ms-1" title="Wysłano do księgowego: <?= h($rz['sent_to_email']) ?> (<?= date_pl($rz['sent_at']) ?>)"></i>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div class="card-body text-muted small">
    Brak rozliczeń. Ustaw status umowy na <strong>„Do rozliczenia”</strong> lub kliknij <strong>„Zlecenie wystawienia rachunku”</strong>,
    aby przygotować dane do rachunku dla księgowego.
  </div>
  <?php endif; ?>
  </div>

  <?php if ($kdok_docs): ?>
  <div class="card shadow-sm mt-3">
    <div class="card-header fw-semibold"><i class="bi bi-file-earmark-check"></i> Rachunki w EOD Dokumentów Księgowych</div>
    <div class="table-responsive">
      <table class="table table-sm table-hover mb-0 align-middle">
        <thead class="table-light">
          <tr><th>Numer</th><th>Tytuł</th><th>Kwota</th><th>Status</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($kdok_docs as $kd): ?>
        <tr>
          <td><code><?= h($kd['number']) ?></code></td>
          <td><?= h($kd['title']) ?></td>
          <td class="text-nowrap"><?= $kd['kwota'] !== '' ? h($kd['kwota']) . ' PLN' : '—' ?></td>
          <td><?= kdok_status_badge($kd['status']) ?></td>
          <td class="text-end">
            <a href="<?= APP_URL ?>/ksiegowosc/view.php?id=<?= (int)$kd['id'] ?>" target="_blank"
               class="btn btn-sm btn-outline-secondary"><i class="bi bi-eye"></i></a>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

</div><!-- /tab-rozliczenia -->

<!-- ═══════════════════ TAB — RACHUNKI ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='rachunki') echo ' show active'; ?>" id="tab-rachunki" role="tabpanel">

  <?php
  // Wypłaty tej umowy z list płac (EODoK): tytuł przelewu do skopiowania i ręczne odnotowanie wypłaty.
  require_once dirname(__DIR__, 2) . '/includes/edok.php';
  $_edok_w   = edok_wyplaty_umowy($id);
  $_edok_can = is_admin() || edok_has_role('zatwierdza');
  // Alarm: pozycja wynagrodzenia na liście płac jest, a skanu podpisanego rachunku nie ma.
  $_edok_alarm = [];
  foreach ($_edok_w as $_w) if ($_a = edok_wyplata_alarm_skanu($_w, (string)$_w['doc_okres'])) $_edok_alarm[(int)$_w['id']] = $_a;
  ?>
  <?php if ($_edok_w): ?>
  <div class="card shadow-sm mb-3<?= $_edok_alarm ? ' border-danger' : '' ?>">
    <div class="card-header fw-semibold"><i class="bi bi-cash-coin"></i> Wypłaty z list płac (EdEK)
      <?php if ($_edok_alarm): ?><span class="badge bg-danger ms-2"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i> bez skanu rachunku: <?= count($_edok_alarm) ?></span><?php endif; ?>
    </div>
    <div class="card-body pb-0">
      <p class="text-muted small mb-2">Wypłaty wykonywane ręcznie w bankowości. Skopiuj tytuł przelewu i po wypłacie odnotuj ją przy pozycji.</p>
      <?php if ($_edok_alarm): ?>
      <div class="alert alert-danger small py-2" role="alert">
        <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i> <strong>Alarm:</strong>
        pozycje wynagrodzenia na listach płac bez skanu podpisanego rachunku: <?= count($_edok_alarm) ?>.
        Powiadom zleceniobiorcę ponownie — skan wgrywa przez link z powiadomienia.
      </div>
      <?php endif; ?>
    </div>
    <div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
      <thead class="table-light">
        <tr><th>Lista</th><th>Okres</th><th>Rachunek</th><th class="text-end">Kwota</th><th>Tytuł przelewu</th><th>Wypłata</th><th>Skan rachunku</th></tr>
      </thead>
      <tbody>
      <?php foreach ($_edok_w as $_w):
        $_wod   = $_w['okres_od'] ?: $_w['doc_okres'];
        $_wdo   = $_w['okres_do'] !== '' ? $_w['okres_do'] : $_wod;
        $_wtyt  = edok_wyplata_tytul(['okres' => $_w['doc_okres']], $_w);
        $_wpaid = !empty($_w['paid_at']);
      ?>
        <tr<?= $_wpaid ? ' class="text-muted"' : '' ?>>
          <td><a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$_w['doc_id'] ?>"><?= h($_w['doc_number']) ?></a></td>
          <td class="small"><?= h(rachunek_okres_label($_wod, $_wdo)) ?></td>
          <td class="tw-font-mono tw-text-xs"><?= h(edok_nrb_format($_w['rachunek'])) ?></td>
          <td class="text-end tw-font-mono"><?= h($_w['kwota']) ?></td>
          <td class="tw-font-mono tw-text-xs"><span class="tw-break-all"><?= h($_wtyt) ?></span>
            <button type="button" class="btn btn-sm btn-link p-0 ms-1" data-copy="<?= h($_wtyt) ?>" onclick="navigator.clipboard && navigator.clipboard.writeText(this.dataset.copy)" aria-label="Kopiuj tytuł przelewu"><i class="bi bi-clipboard"></i></button>
          </td>
          <td class="small">
            <?php if ($_wpaid): ?>
              <span class="badge bg-success">Wypłacono</span> <?= h(date('d.m.Y', strtotime($_w['paid_at']))) ?>
              <?php if ($_w['paid_comment'] !== ''): ?><div class="text-muted"><?= h($_w['paid_comment']) ?></div><?php endif; ?>
              <?php if ($_edok_can): ?>
              <form method="post" action="<?= APP_URL ?>/edok/wyplata_action.php" class="d-inline">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="wyplata_unpaid">
                <input type="hidden" name="wyplata_id" value="<?= (int)$_w['id'] ?>">
                <input type="hidden" name="return_to" value="contracts/zlecenie/view.php?id=<?= (int)$id ?>&amp;tab=rachunki">
                <button class="btn btn-sm btn-link p-0" type="submit">Cofnij</button>
              </form>
              <?php endif; ?>
            <?php elseif ($_edok_can && $_w['doc_status'] === 'zaakceptowany'): ?>
              <form method="post" action="<?= APP_URL ?>/edok/wyplata_action.php" class="d-flex gap-1">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="wyplata_paid">
                <input type="hidden" name="wyplata_id" value="<?= (int)$_w['id'] ?>">
                <input type="hidden" name="return_to" value="contracts/zlecenie/view.php?id=<?= (int)$id ?>&amp;tab=rachunki">
                <input type="text" name="paid_comment" class="form-control form-control-sm" maxlength="200" placeholder="uwagi (opc.)" aria-label="Uwagi do wypłaty">
                <button class="btn btn-sm btn-success text-nowrap" type="submit">Odnotuj wypłatę</button>
              </form>
            <?php elseif ($_w['doc_status'] !== 'zaakceptowany'): ?>
              <span class="badge bg-secondary">Lista w obiegu</span>
            <?php else: ?>
              <span class="badge bg-secondary">Do wypłaty</span>
            <?php endif; ?>
          </td>
          <td class="small">
            <?php if (isset($_edok_alarm[(int)$_w['id']])): ?><?= edok_wyplata_alarm_badge($_edok_alarm[(int)$_w['id']]) ?>
            <?php else: ?><span class="text-success"><i class="bi bi-file-earmark-check" aria-hidden="true"></i> jest</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <?php endif; ?>

  <?php $_rach_email = trim((string)($row['email'] ?? '')); ?>
  <div class="card shadow-sm">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-receipt"></i> Rachunki do umowy</span>
    <?php if (can_edit()): ?>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#rachAddModal">
      <i class="bi bi-plus-lg"></i> Dodaj rachunek
    </button>
    <?php endif; ?>
  </div>

  <div class="card-body pb-0">
    <details class="mb-2"><summary class="small text-muted" style="cursor:pointer">Jak działa rejestr rachunków</summary>
    <p class="text-muted small mb-2 mt-2">
      Rejestr rachunków wgranych do systemu przez księgowego lub opiekuna umowy. Po dodaniu rachunku
      zleceniobiorca dostaje e-mail z linkiem do pobrania dokumentu, a system odnotowuje, kiedy plik został pobrany.
      Podpisany rachunek zleceniobiorca <strong>wgrywa przez ten sam link</strong> albo wysyła skanem
      na <?= h(rachunek_skan_email()) ?> w ciągu <?= ZLEC_RACHUNEK_SKAN_DAYS ?> dni — oryginał dostarcza
      w ciągu <?= ZLEC_RACHUNEK_ORYGINAL_DAYS ?> dni.
    </p>
    </details>
    <?php
    // Braki w dokumentach: brak skanu od zleceniobiorcy albo oryginału w koszulce.
    $_braki_rach = array_filter($rachunki, fn($x) => rachunek_braki_dokumentow($x));
    if ($_braki_rach): ?>
    <div class="alert alert-warning small py-2">
      <i class="bi bi-exclamation-triangle"></i> Braki w dokumentach (<?= count($_braki_rach) ?>):
      <?php foreach ($_braki_rach as $_br): ?>
        <span class="me-2">#<?= (int)$_br['id'] ?><?= $_br['numer'] ? ' ' . h($_br['numer']) : '' ?> — <?= h(implode(', ', rachunek_braki_dokumentow($_br))) ?>;</span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!$_rach_email): ?>
    <div class="alert alert-warning small py-2">
      <i class="bi bi-exclamation-triangle"></i> Zleceniobiorca nie ma adresu e-mail w umowie — powiadomienie
      o nowym rachunku będzie niedostępne. Uzupełnij adres w zakładce <strong>Zleceniobiorca</strong>.
    </div>
    <?php endif; ?>
  </div>

  <?php if ($rachunki): ?>
  <style>
  /* Rejestr rachunków — karty zamiast tabeli w .table-responsive (tam menu akcji było przycinane
     i zasłaniało wiersze). Netto (do wypłaty) na pierwszym planie, ścieżka obiegu jako etykiety. */
  /* Metro UI: płasko, bez zaokrągleń; kroki obiegu jako prostokątne kafle */
  .rach-list, .rach-list * { border-radius: 0 !important; }
  .rach-list { display: flex; flex-direction: column; gap: .5rem; padding: 0 1rem 1rem; }
  .rach-table { width: 100%; border-collapse: separate; border-spacing: 0 3px; }
  .rach-table thead th { font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: #595959; padding: 0 .75rem 2px; }
  .rach-item > tr:first-child > td { background: #f3f3f3; padding: .6rem .75rem; vertical-align: top; }
  .rach-item > tr:first-child > td:first-child { border-left: 6px solid #0072c6; }
  .rach-item.is-test > tr:first-child > td { background: #fff4d6; }
  .rach-item.is-test > tr:first-child > td:first-child { border-left-color: #b45f06; }
  .rach-title { font-weight: 400; font-size: 1.05rem; line-height: 1.2; }
  .rach-meta { font-size: .78rem; color: #595959; }
  .rach-c-sum { text-align: right; white-space: nowrap; }
  .rach-amount { text-align: right; min-width: 7rem; }
  .rach-amount .net { font-size: 1.35rem; font-weight: 300; line-height: 1.1; }
  .rach-amount .lbl { font-size: .7rem; color: #595959; }
  .rach-c-flow { width: 34%; }
  .rach-flow { display: flex; flex-wrap: wrap; gap: 3px; padding: 0; }
  .rach-step { display: inline-flex; align-items: center; gap: .3rem; padding: .15rem .5rem; font-size: .72rem; background: #d9d9d9; color: #1d1d1d; text-decoration: none; }
  .rach-step.ok   { background: #128a3f; color: #fff; }
  .rach-step.warn { background: #b45f06; color: #fff; }
  .rach-step.bad  { background: #c4262e; color: #fff; }
  .rach-step.edok { background: #0072c6; color: #fff; }
  a.rach-step:hover { filter: brightness(.9); color: #fff; }
  .rach-c-act { white-space: nowrap; }
  .rach-item .dropdown-menu form, .rach-item .dropdown-menu .dropdown-item { width: 100%; text-align: left; }
  @media (max-width: 991px) { .rach-table thead { display: none; } .rach-table, .rach-table tbody, .rach-table tr, .rach-table td { display: block; } .rach-c-flow { width: auto; } .rach-c-sum, .rach-amount { text-align: left; } }
  .rach-com { background: #fff; border-left: 6px solid #d9d9d9; }
  </style>
  <div class="rach-list">
    <table class="rach-table">
    <caption class="visually-hidden">Rachunki do umowy</caption>
    <thead><tr><th scope="col">Rachunek</th><th scope="col" class="text-end">Kwota</th><th scope="col">Obieg</th><th scope="col" class="text-end">Akcje</th></tr></thead>
    <?php foreach ($rachunki as $rr):
      $_rid  = (int)$rr['id'];
      $_dl   = rachunek_deadlines($rr);
      $_test = rachunek_is_test($rr);
      $_cc   = (int)($_rach_com_count[$_rid] ?? 0);
      $_w_obiegu = !empty($rr['edok_doc_id']) || !empty($rr['kdok_doc_id']);
      $_netto = ($rr['kwota_netto'] ?? null) !== null;
      $_mozna_edok = can_edit() && !$_w_obiegu && !empty($rr['plik']) && !$_test && ($rr['status'] ?? '') !== 'odrzucony';
    ?>
    <tbody class="rach-item<?= $_test ? ' is-test' : '' ?>">
    <tr id="rach-row-<?= $_rid ?>">
      <td class="rach-c-main">
        <div class="min-w-0">
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="rach-title" id="rach-t-<?= $_rid ?>"><?= $rr['numer'] ? h($rr['numer']) : '<span class="text-muted fw-normal">Rachunek bez numeru</span>' ?></span>
            <span class="text-muted small">#<?= $_rid ?></span>
            <span id="rach-status-<?= $_rid ?>"><?= rachunek_status_badge($rr['status']) ?></span>
            <?php if ($_test): ?><span class="badge bg-warning text-dark" title="Rachunek testowy — poza obiegiem księgowym">TEST</span><?php endif; ?>
          </div>
          <div class="rach-meta mt-1">
            <i class="bi bi-calendar3" aria-hidden="true"></i> <?= h($rr['okres'] ?: '—') ?>
            <?php if (!empty($rr['data_wystawienia'])): ?> · wystawiony <?= date_pl($rr['data_wystawienia']) ?><?php endif; ?>
            · dodał <?= h($rr['created_by_name'] ?? '—') ?> <?= date_pl($rr['created_at']) ?>
          </div>
          <div class="small mt-1">
            <?php if (!empty($rr['plik'])): ?>
            <a href="<?= APP_URL ?>/contracts/zlecenie/rachunek_pobierz.php?id=<?= $_rid ?>&inline=1" target="_blank" title="<?= h($rr['plik_nazwa'] ?? '') ?>">
              <i class="bi bi-paperclip" aria-hidden="true"></i> <?= h(mb_strimwidth((string)($rr['plik_nazwa'] ?? 'plik'), 0, 32, '…')) ?></a>
            <?php if (!empty($rr['plik_size'])): ?><span class="text-muted">· <?= h(rachunek_file_size_h((int)$rr['plik_size'])) ?></span><?php endif; ?>
            <?php else: ?>
            <span class="text-muted"><i class="bi bi-paperclip" aria-hidden="true"></i> bez pliku</span>
            <?php endif; ?>
            <?php if (!empty($rr['plik_podpisany'])): ?>
            · <a href="<?= APP_URL ?>/contracts/zlecenie/rachunek_pobierz.php?id=<?= $_rid ?>&podpisany=1&inline=1" target="_blank" class="text-success" title="<?= h($rr['plik_podpisany_nazwa'] ?? '') ?>">
              <i class="bi bi-file-earmark-check" aria-hidden="true"></i> podpisany skan</a>
            <?php endif; ?>
          </div>
        </div>
      </td>
      <td class="rach-c-sum">
        <div class="rach-amount">
          <?php if ($_netto): ?>
            <div class="lbl">do wypłaty (netto)</div>
            <div class="net"><?= money((float)$rr['kwota_netto']) ?></div>
            <div class="lbl">brutto <?= $rr['kwota_brutto'] !== null ? money((float)$rr['kwota_brutto']) : '—' ?></div>
          <?php else: ?>
            <div class="lbl">brutto</div>
            <div class="net"><?= $rr['kwota_brutto'] !== null ? money((float)$rr['kwota_brutto']) : '—' ?></div>
            <?php if (!$_test && $rr['status'] !== 'odrzucony'): ?><div class="lbl" style="color:#b45309">netto do wypłaty: uzupełnij</div><?php endif; ?>
          <?php endif; ?>
        </div>
      </td>
      <td class="rach-c-flow">
      <div class="rach-flow" id="rach-notif-<?= $_rid ?>" aria-label="Obieg rachunku">
        <?php if (!empty($rr['notified_at'])): ?>
          <span class="rach-step ok" title="Powiadomienie wysłane do: <?= h($rr['notified_to_email'] ?? '') ?>"><i class="bi bi-envelope-check" aria-hidden="true"></i> wysłano <?= date_pl($rr['notified_at']) ?></span>
        <?php else: ?>
          <span class="rach-step"><i class="bi bi-envelope" aria-hidden="true"></i> nie powiadomiono</span>
        <?php endif; ?>
        <?php if (!empty($rr['downloaded_at'])): ?>
          <span class="rach-step ok" title="Liczba pobrań: <?= (int)$rr['download_count'] ?>"><i class="bi bi-download" aria-hidden="true"></i> pobrano <?= date_pl($rr['downloaded_at']) ?></span>
        <?php else: ?>
          <span class="rach-step"><i class="bi bi-download" aria-hidden="true"></i> niepobrany</span>
        <?php endif; ?>
        <?php if (!empty($rr['plik_podpisany'])): ?>
          <span class="rach-step ok"><i class="bi bi-pen" aria-hidden="true"></i> podpisany <?= date_pl($rr['signed_at']) ?></span>
        <?php elseif (rachunek_is_signed($rr)): ?>
          <span class="rach-step ok"><i class="bi bi-check2" aria-hidden="true"></i> podpis przyjęty</span>
        <?php elseif ($_dl['skan'] && $_dl['oryginal_left'] !== null && $_dl['oryginal_left'] < 0): ?>
          <span class="rach-step bad" title="Minął termin dostarczenia oryginału (<?= date_pl($_dl['oryginal']) ?>)"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> podpis po terminie</span>
        <?php elseif ($_dl['skan'] && $_dl['skan_left'] !== null && $_dl['skan_left'] < 0): ?>
          <span class="rach-step warn" title="Oryginał do <?= date_pl($_dl['oryginal']) ?>"><i class="bi bi-hourglass-bottom" aria-hidden="true"></i> skan po terminie (<?= date_pl($_dl['skan']) ?>)</span>
        <?php elseif ($_dl['skan']): ?>
          <span class="rach-step" title="Oryginał do <?= date_pl($_dl['oryginal']) ?>"><i class="bi bi-hourglass-split" aria-hidden="true"></i> skan do <?= date_pl($_dl['skan']) ?></span>
        <?php else: ?>
          <span class="rach-step"><i class="bi bi-hourglass" aria-hidden="true"></i> czeka na podpis</span>
        <?php endif; ?>
        <?php if (!empty($rr['oryginal_at'])): ?>
          <span class="rach-step ok" title="Oryginał papierowy odłożony w koszulce"><i class="bi bi-folder-check" aria-hidden="true"></i> oryginał w koszulce <?= h(date('d.m.Y', strtotime($rr['oryginal_at']))) ?></span>
        <?php elseif (!$_test): ?>
          <span class="rach-step bad"><i class="bi bi-folder-x" aria-hidden="true"></i> brak oryginału</span>
        <?php endif; ?>
        <?php if (!empty($rr['edok_doc_id'])): ?>
          <a class="rach-step edok" href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$rr['edok_doc_id'] ?>" target="_blank"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> EdEK <?= h($rr['edok_number'] ?: '#' . (int)$rr['edok_doc_id']) ?></a>
          <?php if (in_array($rr['status'], ['zaakceptowany', 'zaplacony'], true)): ?>
          <a class="rach-step edok" href="<?= APP_URL ?>/edok/print_pdf.php?id=<?= (int)$rr['edok_doc_id'] ?>" target="_blank"
             title="Rachunek + karta akceptacji z EdEK (adnotacja o akceptacji drukuje się na stronie po rachunku)"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> PDF z akceptacją</a>
          <?php endif; ?>
        <?php elseif (!empty($rr['kdok_doc_id'])): ?>
          <a class="rach-step edok" href="<?= APP_URL ?>/ksiegowosc/view.php?id=<?= (int)$rr['kdok_doc_id'] ?>" target="_blank"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> KDOK <?= h($rr['kdok_number'] ?: '#' . (int)$rr['kdok_doc_id']) ?></a>
        <?php elseif ($_test): ?>
          <span class="rach-step"><i class="bi bi-flask" aria-hidden="true"></i> poza obiegiem księgowym</span>
        <?php else: ?>
          <span class="rach-step"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> nie w EdEK</span>
        <?php endif; ?>
        <?php if (!empty($rr['przelew_id'])): ?>
          <span class="rach-step ok" title="Ujęty w pliku przelewów"><i class="bi bi-bank" aria-hidden="true"></i> w przelewach <?= date_pl($rr['przelew_at']) ?></span>
        <?php endif; ?>
      </div>
      </td>
      <td class="rach-c-act">
        <div class="d-flex gap-1 justify-content-end align-items-start">
          <?php if ($_mozna_edok):
            $_e_okres = preg_match('/^\d{4}-\d{2}$/', (string)($rr['okres_od'] ?? '')) ? (string)$rr['okres_od'] : substr((string)($rr['data_wystawienia'] ?: date('Y-m-d')), 0, 7);
            $_e_ref   = rachunek_umowa_ref($row);
            $_e_tytul = 'WYNAGRODZENIE ' . substr($_e_okres, 5, 2) . '/' . substr($_e_okres, 0, 4) . ($_e_ref !== '' ? ' - umowa nr ' . $_e_ref : '');
            $_e_nrb   = preg_replace('/\D/', '', (string)($row['rachunek_bankowy'] ?? ''));
            $_e_kdok  = (string)($rr['data_wystawienia'] ?: date('Y-m-d')) < EDOK_CUTOFF_RACHUNEK;
          ?>
          <button type="button" class="btn btn-sm btn-primary" onclick="rachEdokPreview(this)"
                  data-rid="<?= $_rid ?>" data-numer="<?= h((string)($rr['numer'] ?: '#' . $_rid)) ?>" data-okres="<?= h((string)($rr['okres'] ?: '—')) ?>"
                  data-netto="<?= $_netto ? h(money((float)$rr['kwota_netto'])) : '' ?>" data-brutto="<?= $rr['kwota_brutto'] !== null ? h(money((float)$rr['kwota_brutto'])) : '' ?>"
                  data-nrb="<?= strlen($_e_nrb) === 26 ? h(edok_nrb_format($_e_nrb)) : '' ?>" data-tytul="<?= h($_e_tytul) ?>"
                  data-kdok="<?= $_e_kdok ? 1 : 0 ?>" data-podpisany="<?= rachunek_is_signed($rr) ? 1 : 0 ?>">
            <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Przenieś do EdEK
          </button>
          <?php endif; ?>
        <div class="dropdown">
          <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Więcej</button>
          <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="max-height:none">
            <li>
          <?php if (can_edit()): ?>
            <?php if ($_rach_email): ?>
            <button type="button" class="dropdown-item small" onclick="rachNotify(<?= $_rid ?>, this)"
                    title="<?= h($_rach_email) ?>"><i class="bi bi-send" aria-hidden="true"></i> <?= empty($rr['notified_at']) ? 'Powiadom' : 'Powiadom ponownie' ?></button>
            <?php else: ?>
            <button type="button" class="dropdown-item small" disabled title="Brak adresu e-mail zleceniobiorcy"><i class="bi bi-send" aria-hidden="true"></i> Powiadom</button>
            <?php endif; ?>
            <button type="button" class="dropdown-item small" onclick="rachCopyLink(<?= $_rid ?>, this)"><i class="bi bi-link-45deg" aria-hidden="true"></i> Link</button>
            <?php if (($rr['status'] ?? '') !== 'odrzucony' && !$_test): ?>
            <form method="post">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="_rach_oryginal" value="1">
              <input type="hidden" name="rach_id" value="<?= $_rid ?>">
              <input type="hidden" name="oryginal" value="<?= empty($rr['oryginal_at']) ? '1' : '0' ?>">
              <button type="submit" class="dropdown-item small"><i class="bi bi-folder<?= empty($rr['oryginal_at']) ? '-plus' : '-minus' ?>" aria-hidden="true"></i> <?= empty($rr['oryginal_at']) ? 'Jest w koszulce' : 'Zdejmij „w koszulce”' ?></button>
            </form>
            <?php endif; ?>
          <?php endif; ?>
          <button type="button" class="dropdown-item small" data-bs-toggle="collapse" data-bs-target="#rach-com-<?= $_rid ?>"
                  aria-expanded="false" aria-controls="rach-com-<?= $_rid ?>"><i class="bi bi-chat-left-text" aria-hidden="true"></i> Komentarze<?= $_cc ? ' (' . $_cc . ')' : '' ?></button>
            </li>
            <li><hr class="dropdown-divider"></li>
            <?php if ($_w_obiegu && is_admin()): ?>
            <li><span class="dropdown-item-text small text-muted" style="max-width:18rem;white-space:normal"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>W obiegu — zmiany jako korekta administratora (kwoty trafią też do EdEK).</span></li>
            <?php endif; ?>
            <?php if ((can_edit() && !$_w_obiegu) || is_admin()): ?>
            <li>
              <button type="button" class="dropdown-item small" onclick="rachEdit(this)" id="rach-edit-<?= $_rid ?>"
                      data-rid="<?= $_rid ?>" data-numer="<?= h((string)$rr['numer']) ?>"
                      data-data="<?= h((string)$rr['data_wystawienia']) ?>" data-okres="<?= h((string)$rr['okres']) ?>"
                      data-od="<?= h((string)($rr['okres_od'] ?? '')) ?>" data-do="<?= h((string)($rr['okres_do'] ?? '')) ?>"
                      data-kwota="<?= $rr['kwota_brutto'] !== null ? h((string)$rr['kwota_brutto']) : '' ?>"
                      data-kwota-netto="<?= ($rr['kwota_netto'] ?? null) !== null ? h((string)$rr['kwota_netto']) : '' ?>"
                      data-uwagi="<?= h((string)$rr['uwagi']) ?>"
                      data-plik="<?= h((string)($rr['plik_nazwa'] ?? '')) ?>"
                      data-signed="<?= rachunek_is_signed($rr) ? 1 : 0 ?>">
                <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edytuj rachunek (kwoty, okres, plik)
              </button>
            </li>
            <li><h6 class="dropdown-header">Status</h6></li>
            <?php foreach (ZLEC_RACHUNEK_STATUSES as $_sk => $_sv): if ($_sk === $rr['status']) continue; ?>
            <li><button type="button" class="dropdown-item small" onclick="rachStatus(<?= $_rid ?>, '<?= $_sk ?>')">→ <?= h($_sv['label']) ?></button></li>
            <?php endforeach; ?>
            <li><hr class="dropdown-divider"></li>
            <li>
              <button type="button" class="dropdown-item small" onclick="rachTestToggle(<?= $_rid ?>, <?= $_test ? 0 : 1 ?>, this)">
                <i class="bi bi-flask me-1" aria-hidden="true"></i><?= $_test ? 'Zdejmij oznaczenie testowe' : 'Oznacz jako testowy' ?>
              </button>
            </li>
            <?php elseif ($_w_obiegu): ?>
            <li><span class="dropdown-item-text small text-muted" style="max-width:18rem;white-space:normal">Rachunek jest w obiegu — status i dane zmieniają się w EdEK. Odrzucenie lub wycofanie dokumentu oddaje go tutaj.</span></li>
            <?php endif; ?>
            <?php if (is_admin() && !$_w_obiegu): ?>
            <li><hr class="dropdown-divider"></li>
            <li><button type="button" class="dropdown-item small text-danger" onclick="rachDelete(<?= $_rid ?>)"><i class="bi bi-trash me-1" aria-hidden="true"></i>Usuń rachunek</button></li>
            <?php endif; ?>
          </ul>
        </div>
        </div>
      </td>
    </tr>
    <tr class="rach-comrow"><td colspan="4" class="p-0">
      <!-- Komentarze -->
      <div class="collapse" id="rach-com-<?= $_rid ?>">
        <div class="rach-com p-3">
          <?php $_coms = rachunek_comments($_rid); ?>
          <?php if ($_coms): ?>
          <div class="mb-3">
            <?php foreach ($_coms as $_c): ?>
            <div class="d-flex gap-2 mb-2">
              <div class="flex-shrink-0" style="width:26px;height:26px;border-radius:50%;background:<?= $_c['author_type'] === 'zleceniobiorca' ? '#0d9488' : '#6366f1' ?>;color:#fff;display:flex;align-items:center;justify-content:center;font-size:.7rem">
                <i class="bi <?= $_c['author_type'] === 'zleceniobiorca' ? 'bi-person' : 'bi-person-badge' ?>" aria-hidden="true"></i>
              </div>
              <div class="flex-grow-1">
                <div class="small">
                  <strong><?= h($_c['author_name'] ?: 'Nieznany') ?></strong>
                  <?php if ($_c['author_type'] === 'zleceniobiorca'): ?><span class="badge text-white" style="background:#0d9488;font-size:.65rem">zleceniobiorca</span><?php endif; ?>
                  <span class="text-muted" style="font-size:.8em"><?= h($_c['created_at']) ?></span>
                  <?php if (is_admin()): ?>
                  <form method="post" class="d-inline" onsubmit="return confirm('Usunąć komentarz?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="_rach_comment_del" value="1">
                    <input type="hidden" name="comment_id" value="<?= (int)$_c['id'] ?>">
                    <button type="submit" class="btn btn-link btn-sm p-0 text-danger align-baseline" style="font-size:.75rem" title="Usuń komentarz"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                  </form>
                  <?php endif; ?>
                </div>
                <div style="white-space:pre-wrap"><?= h($_c['tresc']) ?></div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <p class="text-muted small">Brak komentarzy.</p>
          <?php endif; ?>
          <form method="post" class="d-flex gap-2 align-items-start">
            <?= csrf_field() ?>
            <input type="hidden" name="_rach_comment" value="1">
            <input type="hidden" name="rach_id" value="<?= $_rid ?>">
            <label class="visually-hidden" for="rach-com-input-<?= $_rid ?>">Treść komentarza</label>
            <textarea id="rach-com-input-<?= $_rid ?>" name="rach_comment" class="form-control form-control-sm" rows="2" placeholder="Napisz komentarz…" required></textarea>
            <button type="submit" class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-send" aria-hidden="true"></i> Dodaj</button>
          </form>
        </div>
      </div>

    </td></tr>
    </tbody>
    <?php endforeach; ?>
    </table>
  </div>
  <?php else: ?>
  <div class="card-body text-muted small pt-0">
    Brak rachunków w rejestrze<?= can_edit() ? ' — kliknij „Dodaj rachunek”, aby wgrać pierwszy dokument.' : '.' ?>
  </div>
  <?php endif; ?>
  </div>

</div><!-- /tab-rachunki -->

<!-- ═══════════════════ TAB 4 — OBIEG ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='obieg') echo ' show active'; ?>" id="tab-obieg" role="tabpanel">

  <div class="card shadow-sm mb-3">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-check2-circle"></i> Akceptacja</span>
    <?php if ($approval): echo approval_badge($approval['status']); else: ?>
    <span class="badge bg-secondary">Nie złożono</span>
    <?php endif; ?>
  </div>
  <div class="card-body">

  <?php if ($approval): ?>
  <div class="row g-2 mb-3">
    <div class="col-md-4"><div class="detail-label">Wnioskujący</div><div class="detail-value"><?= h($approval['requested_by_name'] ?? '—') ?></div></div>
    <div class="col-md-4"><div class="detail-label">Data wniosku</div><div class="detail-value"><?= date_pl($approval['requested_at']) ?></div></div>
    <?php if ($approval['decided_at']): ?>
    <div class="col-md-4"><div class="detail-label">Data decyzji</div><div class="detail-value"><?= date_pl($approval['decided_at']) ?></div></div>
    <?php if ($approval['decision_note']): ?>
    <div class="col-12"><div class="detail-label">Uwaga</div><div class="detail-value"><?= h($approval['decision_note']) ?></div></div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($approval && $approval['status'] === 'oczekuje' && is_admin()): ?>
  <form method="post" action="<?= APP_URL ?>/contracts/approvals/approve.php" class="mb-3">
    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="approval_id" value="<?= $approval['id'] ?>">
    <div class="row g-2 align-items-end">
      <div class="col-md-8">
        <label class="form-label small">Uwaga (opcjonalne)</label>
        <input type="text" name="decision_note" class="form-control form-control-sm">
      </div>
      <div class="col-auto">
        <button name="decision" value="zaakceptowana" class="btn btn-sm btn-success"><i class="bi bi-check-lg"></i> Zaakceptuj</button>
        <button name="decision" value="odrzucona" class="btn btn-sm btn-danger"><i class="bi bi-x-lg"></i> Odrzuć</button>
      </div>
    </div>
  </form>
  <?php endif; ?>

  <div class="d-flex gap-2 flex-wrap">
    <?php if (can_edit() && (!$approval || $approval['status'] !== 'oczekuje')): ?>
    <form method="post" action="<?= APP_URL ?>/contracts/approvals/submit.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="<?= $TYPE ?>">
      <input type="hidden" name="id" value="<?= $id ?>">
      <button class="btn btn-sm btn-outline-warning"><i class="bi bi-send"></i> Złóż do akceptacji</button>
    </form>
    <?php endif; ?>
    <?php if (is_admin()): ?>
    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteModal">
      <i class="bi bi-trash3"></i> Usuń umowę
    </button>
    <?php endif; ?>
  </div>

  </div>
  </div>

  <div class="card shadow-sm mb-3">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-file-earmark-diff"></i> Aneksy</span>
    <?php if (can_edit()): ?>
    <a href="<?= APP_URL ?>/contracts/approvals/amendments_submit.php?type=<?= $TYPE ?>&id=<?= $id ?>" class="btn btn-sm btn-outline-primary">
      <i class="bi bi-plus-lg"></i> Nowy aneks
    </a>
    <?php endif; ?>
  </div>
  <?php if ($amendments): ?>
  <div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead class="table-light"><tr><th>Nr</th><th>Opis zmian</th><th>Złożono</th><th>Status</th><th>Plik</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($amendments as $am): ?>
    <tr>
      <td><span class="badge bg-secondary">#<?= $am['numer_aneksu'] ?></span></td>
      <td style="max-width:250px">
        <?= h($am['opis_zmian']) ?>
        <?php if (!empty($am['proposed_changes'])): ?>
        <br><button class="btn btn-link btn-sm p-0 mt-1" type="button"
          data-bs-toggle="collapse" data-bs-target="#am-changes-<?= $am['id'] ?>">
          <i class="bi bi-table"></i> Pokaż zmiany pól
        </button>
        <div class="collapse mt-1" id="am-changes-<?= $am['id'] ?>">
          <?= render_amendment_changes($am['proposed_changes']) ?>
        </div>
        <?php endif; ?>
      </td>
      <td><?= date_pl($am['requested_at']) ?></td>
      <td><?= amendment_badge($am['status']) ?></td>
      <td><?= upload_link($am['plik_aneksu'] ?? '') ?></td>
      <td class="text-end">
        <?php if ($am['status'] === 'oczekuje' && is_admin()): ?>
        <form method="post" action="<?= APP_URL ?>/contracts/approvals/amendments_approve.php" class="d-inline">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="amendment_id" value="<?= $am['id'] ?>">
          <input type="hidden" name="decision" value="zaakceptowany">
          <button class="btn btn-sm btn-success" title="Zatwierdź"><i class="bi bi-check-lg"></i></button>
        </form>
        <form method="post" action="<?= APP_URL ?>/contracts/approvals/amendments_approve.php" class="d-inline">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="amendment_id" value="<?= $am['id'] ?>">
          <input type="hidden" name="decision" value="odrzucony">
          <button class="btn btn-sm btn-danger" title="Odrzuć"><i class="bi bi-x-lg"></i></button>
        </form>
        <?php endif; ?>
        <?php if ($am['decision_note']): ?>
        <span class="text-muted small ms-1" title="<?= h($am['decision_note']) ?>"><i class="bi bi-chat-text"></i></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div class="card-body text-muted small">Brak aneksów.</div>
  <?php endif; ?>
  </div>

  <div class="card shadow-sm">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-pencil-square"></i> Wnioski o edycję</span>
    <?php if (can_edit() && !$has_pending_edit): ?>
    <?= edit_request_trigger_html($TYPE, $id, $row['numer_umowy'] ?? '') ?>
    <?php endif; ?>
  </div>
  <?php if ($edit_requests): ?>
  <div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead class="table-light"><tr><th>Opis żądanej zmiany</th><th>Złożono przez</th><th>Data</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($edit_requests as $er): ?>
    <tr>
      <td class="text-truncate" style="max-width:280px"><?= h($er['opis_zmian']) ?></td>
      <td><?= h($er['requested_by_name'] ?? '—') ?></td>
      <td><?= date_pl($er['requested_at']) ?></td>
      <td><?= edit_request_badge($er['status']) ?></td>
      <td class="text-end">
        <?php if ($er['status'] === 'oczekuje' && is_admin()): ?>
        <form method="post" action="<?= APP_URL ?>/contracts/approvals/changes_approve.php" class="d-inline">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="request_id" value="<?= $er['id'] ?>">
          <input type="hidden" name="decision" value="zaakceptowany">
          <button class="btn btn-sm btn-success" title="Zatwierdź"><i class="bi bi-check-lg"></i></button>
        </form>
        <form method="post" action="<?= APP_URL ?>/contracts/approvals/changes_approve.php" class="d-inline">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="request_id" value="<?= $er['id'] ?>">
          <input type="hidden" name="decision" value="odrzucony">
          <button class="btn btn-sm btn-danger" title="Odrzuć"><i class="bi bi-x-lg"></i></button>
        </form>
        <?php endif; ?>
        <?php if ($er['decision_note']): ?>
        <span class="text-muted small" title="<?= h($er['decision_note']) ?>"><i class="bi bi-chat-text"></i></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div class="card-body text-muted small">Brak wniosków o edycję.</div>
  <?php endif; ?>
  </div>

</div><!-- /tab-obieg -->

<!-- ═══════════════════ TAB 5 — KONTA IT (klucz m365; logowanie jednokrotne, chmura, poczta, zwinięte Microsoft 365) ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='m365') echo ' show active'; ?>" id="tab-m365" role="tabpanel">

  <?php /* Skrzynka pocztowa (nowy serwer poczty) — modules/dhosting_migrator/view/contractMailbox.php */ include dirname(__DIR__, 2) . '/modules/dhosting_migrator/view/contractMailbox.php'; ?>
  <?php /* Logowanie jednokrotne i chmura: nowe hasło (NC + Logto) — modules/sso_logto/view/contractPasswordCard.php */ include dirname(__DIR__, 2) . '/modules/sso_logto/view/contractPasswordCard.php'; ?>

  <?php /* Microsoft 365 (wygaszane): karta zwinięta, akcje bez zmian (dane potrzebne do migracji) */ ?>
  <?= ContractIt::legacyOpen(!empty($row['m365_konto']) ? 'konto ' . ((string)($row['m365_login'] ?? '') ?: 'bez loginu') . (!empty($row['m365_konto_aktywne']) ? ', aktywne' : ', nieaktywne') : 'bez konta', 'citLegacyM365Tab') ?>
  <div class="card shadow-sm">
  <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-microsoft"></i> Microsoft 365</span>
    <?php if ($row['m365_konto']): ?>
    <span class="badge bg-<?= $row['m365_konto_aktywne'] ? 'success' : 'secondary' ?>">
      <?= $row['m365_konto_aktywne'] ? 'Konto aktywne' : 'Konto nieaktywne' ?>
    </span>
    <?php else: ?>
    <span class="badge bg-light text-dark border">Brak konta</span>
    <?php endif; ?>
  </div>
  <div class="card-body">

  <?php if ($row['m365_konto']): ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><div class="detail-label">Login M365</div>
      <div class="detail-value font-monospace"><?= h($row['m365_login']) ?></div></div>
    <div class="col-md-4"><div class="detail-label">Utworzono</div>
      <div class="detail-value"><?= date_pl($row['m365_data_utworzenia']) ?></div></div>
    <div class="col-md-4"><div class="detail-label">Licencja przypisana</div>
      <div class="detail-value"><?= yn($row['m365_licencja_przypisana']) ?></div></div>
  </div>

  <?php if (can_edit()): ?>
  <div class="d-flex gap-2 flex-wrap mb-3">
    <?php if ($row['m365_konto_aktywne']): ?>
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="zlecenie">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="disable">
      <button class="btn btn-sm btn-warning" data-confirm="Wyłączyć konto M365?">
        <i class="bi bi-pause-circle"></i> Wyłącz konto
      </button>
    </form>
    <?php else: ?>
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="zlecenie">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="enable">
      <button class="btn btn-sm btn-success"><i class="bi bi-play-circle"></i> Włącz konto</button>
    </form>
    <?php endif; ?>
    <?php if ($row['email']): ?>
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="zlecenie">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="send_email">
      <button class="btn btn-sm btn-outline-primary"><i class="bi bi-envelope"></i> Wyślij mail z hasłem</button>
    </form>
    <?php endif; ?>
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="zlecenie">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="unlink">
      <button class="btn btn-sm btn-outline-danger" data-confirm="Odpiąć konto? Konto w Azure AD NIE zostanie usunięte.">
        <i class="bi bi-unlink"></i> Odepnij
      </button>
    </form>
    <?php if (is_admin()):
      $_del_login = addslashes($row['m365_login'] ?? ''); ?>
    <button type="button" class="btn btn-sm btn-danger"
      onclick="if(confirm('Trwale usunąć konto M365 <?= h($_del_login) ?> z Azure AD?\n\nTej operacji nie można cofnąć.\nPowiązane konto lokalne zostanie dezaktywowane.')) { document.getElementById('form_delete_m365_<?= $id ?>').submit(); }">
      <i class="bi bi-trash3"></i> Usuń konto M365
    </button>
    <form id="form_delete_m365_<?= $id ?>" method="post" action="<?= APP_URL ?>/contracts/m365_action.php" class="d-none">
      <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
      <input type="hidden" name="type"    value="zlecenie">
      <input type="hidden" name="id"      value="<?= $id ?>">
      <input type="hidden" name="action"  value="delete_m365">
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php
  $_local_users = db_all("SELECT id, name, email, microsoft_id FROM users WHERE is_active = 1 ORDER BY name");
  ?>
  <?php if (can_edit() && $row['m365_user_id']): ?>
  <div class="border-top pt-3">
    <div class="d-flex align-items-center gap-2 mb-2">
      <span class="small fw-semibold text-muted"><i class="bi bi-link-45deg"></i> Powiązanie z kontem lokalnym</span>
      <?php
      $linked_local = null;
      foreach ($_local_users as $_lu) {
          if ($_lu['microsoft_id'] === $row['m365_user_id']) { $linked_local = $_lu; break; }
      }
      ?>
      <?php if ($linked_local): ?>
      <span class="badge bg-success"><i class="bi bi-check"></i> <?= h($linked_local['name']) ?></span>
      <?php else: ?>
      <span class="badge bg-secondary">Brak powiązania</span>
      <?php endif; ?>
    </div>
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php" class="d-flex gap-2 align-items-center flex-wrap">
      <input type="hidden" name="_csrf"  value="<?= csrf_token() ?>">
      <input type="hidden" name="type"   value="zlecenie">
      <input type="hidden" name="id"     value="<?= $id ?>">
      <input type="hidden" name="action" value="link_local_user">
      <select name="local_user_id" class="form-select form-select-sm" style="width:auto;max-width:260px" required>
        <option value="">— wybierz konto lokalne —</option>
        <?php foreach ($_local_users as $_lu): ?>
        <option value="<?= intval($_lu['id']) ?>" <?= ($linked_local && $linked_local['id'] === $_lu['id']) ? 'selected' : '' ?>>
          <?= h($_lu['name']) ?> &lt;<?= h($_lu['email']) ?>&gt;
          <?= $_lu['microsoft_id'] ? '✓' : '' ?>
        </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-sm btn-outline-primary">
        <i class="bi bi-link-45deg"></i> Powiąż
      </button>
    </form>
  </div>
  <?php endif; ?>

  <?php elseif ($m365_enabled && can_edit()): ?>
  <p class="text-muted mb-2">Brak powiązanego konta Microsoft 365.</p>
  <div class="d-flex gap-2 align-items-center flex-wrap">
    <form method="post" action="<?= APP_URL ?>/contracts/m365_action.php">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="type" value="zlecenie">
      <input type="hidden" name="id" value="<?= $id ?>">
      <input type="hidden" name="action" value="create">
      <button class="btn btn-primary"><i class="bi bi-microsoft"></i> Utwórz konto M365</button>
    </form>
    <?php if ($row['email']): ?>
    <small class="text-success"><i class="bi bi-check-circle"></i> Mail zostanie wysłany na: <?= h($row['email']) ?></small>
    <?php else: ?>
    <small class="text-warning"><i class="bi bi-exclamation-triangle"></i> Brak adresu e-mail — mail powitalny nie zostanie wysłany</small>
    <?php endif; ?>
  </div>

  <?php elseif (!$m365_enabled): ?>
  <p class="text-muted small">
    Integracja M365 wyłączona.
    <a href="<?= APP_URL ?>/admin/m365.php">Włącz w ustawieniach →</a>
  </p>
  <?php endif; ?>

  </div>
  </div>
  <?= ContractIt::legacyClose() ?>

</div><!-- /tab-m365 -->

<!-- ═══════════════════ TAB 6 — HISTORIA ═══════════════════ -->
<div class="tab-pane fade<?php if($_tab==='historia') echo ' show active'; ?>" id="tab-historia" role="tabpanel">

  <?php if ($audit_log): ?>
  <ul class="list-group list-group-flush rounded">
  <?php foreach ($audit_log as $log): ?>
  <li class="list-group-item d-flex justify-content-between align-items-start py-2">
    <div>
      <?= action_badge($log['action']) ?>
      <span class="ms-2 small"><?= h($log['user_snapshot'] ?? 'System') ?></span>
      <?php if ($log['note']): ?>
      <br><small class="text-muted ms-1"><?= h($log['note']) ?></small>
      <?php endif; ?>
    </div>
    <small class="text-muted text-nowrap"><?= date_pl($log['created_at']) ?></small>
  </li>
  <?php endforeach; ?>
  </ul>
  <?php else: ?>
  <p class="text-muted small mb-0">Brak wpisów w historii.</p>
  <?php endif; ?>

</div><!-- /tab-historia -->

<?php if (($row['forma_podpisania'] ?? '') === 'elektroniczna' && (docusign_is_enabled() || current_user()['role'] === 'admin')): ?>
<?php include dirname(dirname(__DIR__)) . '/includes/docusign_tab.php'; ?>
<?php endif; ?>

<?php if (($row['forma_podpisania'] ?? '') === 'elektroniczna' && (autenti_is_enabled() || current_user()['role'] === 'admin')): ?>
<?php include dirname(dirname(__DIR__)) . '/includes/autenti_tab.php'; ?>
<?php endif; ?>

<?php if (can_edit()) { $esMode = 'tab'; include dirname(dirname(__DIR__)) . '/modules/eSign/view/contractCard.php'; } ?>

<?php if (!empty($row['w_ramach_is'])): ?>
<?php include __DIR__ . '/_tab_formalnosci.php'; ?>
<?php endif; ?>

<?php include dirname(__DIR__, 2) . '/modules/zlecenie_oswiadczenie/view/_umowaTab.php'; ?>


<?php if (is_admin()): ?>
<?php if (can_edit() && date('m') === '12' && $_zl_ym === date('Y-m') && !$_zl_locked): ?>
<div class="modal fade" id="zlRozliczGrudzien" tabindex="-1" aria-labelledby="zlRozliczGrudzienH">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="rozlicz_grudzien"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
      <div class="modal-header">
        <h2 class="modal-title h5" id="zlRozliczGrudzienH">Rozlicz godziny za <?= h(zl_ew_ym_label($_zl_ym)) ?></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="small">System pobierze z e-dziennika godziny z grudnia: odbyte oraz zaplanowane na resztę grudnia. Innych miesięcy nie pobiera, a odwołanych i roboczych lekcji nie liczy. Potem zamknie grudzień w saldzie.</p>
        <label class="form-label" for="zlRgPowod">Powód rozliczenia przed końcem miesiąca</label>
        <textarea class="form-control" id="zlRgPowod" name="powod" rows="3" minlength="5" maxlength="500" required aria-describedby="zlRgPowodH"></textarea>
        <div class="form-text" id="zlRgPowodH">Co najmniej 5 znaków. Powód trafi do uwag miesiąca i historii umowy.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-warning"><i class="bi bi-calculator me-1" aria-hidden="true"></i>Rozlicz godziny</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php if (can_edit() && $_zl_dec_done): ?>
<div class="modal fade" id="zlWycofajGrudzien" tabindex="-1" aria-labelledby="zlWycofajGrudzienH">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="wycofaj_grudzien"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
      <div class="modal-header">
        <h2 class="modal-title h5" id="zlWycofajGrudzienH">Wycofaj rozliczenie za <?= h(zl_ew_ym_label($_zl_ym)) ?></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="small">Miesiąc wróci do otwartych. Lekcje zaplanowane zostaną usunięte z ewidencji, a zostaną tylko odbyte. Rachunków wystawionych za ten miesiąc to nie zmienia.</p>
        <label class="form-label" for="zlWgPowod">Powód wycofania</label>
        <textarea class="form-control" id="zlWgPowod" name="powod" rows="3" minlength="5" maxlength="500" required aria-describedby="zlWgPowodH"></textarea>
        <div class="form-text" id="zlWgPowodH">Co najmniej 5 znaków. Powód trafi do historii umowy.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-danger"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Wycofaj rozliczenie</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title"><i class="bi bi-trash3"></i> Usuń umowę</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <form method="post" action="<?= APP_URL ?>/contracts/approvals/delete.php">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="type" value="<?= $TYPE ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="modal-body">
          <p class="text-danger fw-bold">Tej operacji nie można cofnąć.</p>
          <label class="form-label">Powód usunięcia <span class="text-danger">*</span></label>
          <textarea name="reason" class="form-control" rows="3" required placeholder="Wpisz powód usunięcia..."></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-danger"><i class="bi bi-trash3"></i> Usuń</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (can_edit()): ?>
<!-- ═══════════════════ MODAL — ROZLICZENIE (Umowa do rozliczenia) ═══════════════════ -->
<div class="modal fade" id="rozliczenieModal" tabindex="-1" aria-labelledby="rozliczenieModalLabel">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header" style="background:#6366f1;color:#fff">
        <h5 class="modal-title" id="rozliczenieModalLabel"><i class="bi bi-receipt-cutoff me-2"></i>Zlecenie wystawienia rachunku <span id="rozlPeriodNum" class="badge bg-white text-primary ms-1 small d-none"></span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted small">Dane zaciągnięto z umowy. Uzupełnij brakujące pola i powód, zapisz, a następnie przekaż dane księgowemu (kopiuj / PDF / wyślij).</p>
        <div id="rozlMissing" class="alert alert-warning py-2 small d-none">
          <i class="bi bi-exclamation-triangle me-1"></i><span id="rozlMissingList"></span>
        </div>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label small fw-semibold">Dla kogo rachunek</label>
            <input id="rozlName" class="form-control" readonly></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">Data umowy</label>
            <input id="rozlDataUmowy" class="form-control" readonly></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">Data rachunku</label>
            <input id="rozlDataRachunku" type="date" class="form-control" oninput="rozlBuildPreview()"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">Za jaki okres</label>
            <input id="rozlOkres" class="form-control" placeholder="np. czerwiec 2026" oninput="rozlBuildPreview()"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">Liczba godzin</label>
            <input id="rozlGodziny" class="form-control" oninput="rozlBuildPreview()"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">Kwota brutto (PLN)</label>
            <input id="rozlKwota" type="number" step="0.01" class="form-control" oninput="rozlBuildPreview()"></div>
          <div class="col-md-8"><label class="form-label small fw-semibold">Powód wystawienia rachunku</label>
            <input id="rozlPowod" class="form-control" placeholder="np. wynagrodzenie za realizację zlecenia w czerwcu" oninput="rozlBuildPreview()"></div>
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="rozlNieWysylac" onchange="rozlToggleSend()">
              <label class="form-check-label" for="rozlNieWysylac">
                Nie wysyłaj do księgowego <span class="text-muted">(rozliczę bez maila — kopiuj / PDF / poza systemem)</span>
              </label>
            </div>
          </div>
          <div class="col-12">
            <label class="form-label small fw-semibold">Podgląd e-mail do księgowego</label>
            <textarea id="rozlPreview" class="form-control font-monospace" rows="9" readonly style="font-size:.85rem;background:#f8f9fa"></textarea>
            <div id="rozlInfo" class="small mt-1" style="min-height:1.1em"></div>
          </div>
        </div>
      </div>
      <div class="modal-footer flex-wrap gap-2">
        <input type="hidden" id="rozlId" value="">
        <button type="button" class="btn btn-primary" id="rozlSaveBtn" onclick="rozlSave(this)">
          <i class="bi bi-save me-1"></i>Zapisz rozliczenie
        </button>
        <button type="button" class="btn btn-outline-primary d-none" id="rozlNextBtn" onclick="rozlNextPeriod()">
          <i class="bi bi-plus-lg me-1"></i>Kolejny okres
        </button>
        <button type="button" class="btn btn-outline-secondary" onclick="rozlCopy()">
          <i class="bi bi-clipboard me-1"></i>Kopiuj e-mail
        </button>
        <a id="rozlPdfBtn" class="btn btn-outline-secondary disabled" target="_blank" href="#" aria-disabled="true">
          <i class="bi bi-file-earmark-pdf me-1"></i>PDF
        </a>
        <button type="button" class="btn btn-success disabled" id="rozlSendBtn" onclick="rozlSendFromModal(this)"
                <?= org_setting('ksiegowy_email') ? '' : 'title="Ustaw adres księgowego w Ustawieniach → Poczta"' ?>>
          <i class="bi bi-envelope me-1"></i>Wyślij do księgowego
        </button>
      </div>
    </div>
  </div>
</div>

<script>
<?php // Dane z umowy i z salda za poprzedni miesiąc: kwota = należność miesiąca, godziny = rozliczane. ?>
window.ROZL_DEFAULTS = <?= json_encode(rachunek_dane_prefill($row, $_zl_ledger ?? null), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
window.ROZL_CTX = {
  id:            <?= (int)$id ?>,
  type:          'zlecenie',
  ksiegEmail:    <?= json_encode((bool)org_setting('ksiegowy_email')) ?>,
  appUrl:        <?= json_encode(rtrim(APP_URL, '/')) ?>,
  existingCount: <?= count($rozliczenia) ?>
};
</script>
<?php endif; ?>

<script>
window.CVTabsConfig = {
  tabsId:     'zlecenieTabs',
  storageKey: 'zlecenie_tab_<?= $id ?>',
  defaultTab: 'tab-umowa',
  forceTab:   <?= json_encode(isset($_GET['tab']) ? 'tab-' . $_tab : '') ?>,
  appUrl:     <?= json_encode(rtrim(APP_URL, '/')) ?>,
  csrf:       <?= json_encode(csrf_token()) ?>
};
</script>
<script src="<?= APP_URL ?>/assets/js/contract-view-tabs.js?v=<?= @filemtime(dirname(dirname(__DIR__)) . '/assets/js/contract-view-tabs.js') ?: date('Ymd') ?>" defer></script>

<?php if ((current_user()['role'] ?? '') === 'admin'): ?>
<!-- ═══════════════════ MODAL — usunięcie rozliczenia (admin + IKA + powód) ═══════════════════ -->
<div class="modal fade" id="rozlDeleteModal" tabindex="-1" aria-labelledby="rozlDeleteLabel">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header" style="background:#dc3545;color:#fff">
        <h5 class="modal-title" id="rozlDeleteLabel"><i class="bi bi-trash me-2"></i>Usuń rozliczenie</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted">Usunięcie jest trwałe i wymaga potwierdzenia <strong>kodem IKA</strong>. Operacja zostanie zapisana w dzienniku z podanym powodem.</p>
        <input type="hidden" id="rozlDelId" value="">
        <div class="mb-3">
          <label class="form-label fw-semibold">Powód usunięcia <span class="text-danger">*</span></label>
          <textarea id="rozlDelReason" class="form-control" rows="2" placeholder="np. błędnie wystawione, duplikat"></textarea>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold">Kod IKA <span class="text-danger">*</span></label>
          <input type="password" id="rozlDelIka" class="form-control" autocomplete="off" placeholder="Twój kod IKA">
        </div>
        <div id="rozlDelErr" class="text-danger small d-none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-danger" id="rozlDelConfirm"><i class="bi bi-trash me-1"></i>Usuń trwale</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var APP = <?= json_encode(rtrim(APP_URL, '/')) ?>;
  window.rozlDelete = function (rid) {
    document.getElementById('rozlDelId').value = rid;
    document.getElementById('rozlDelReason').value = '';
    document.getElementById('rozlDelIka').value = '';
    var err = document.getElementById('rozlDelErr'); err.classList.add('d-none'); err.textContent = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('rozlDeleteModal')).show();
  };
  var btn = document.getElementById('rozlDelConfirm');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var rid    = parseInt(document.getElementById('rozlDelId').value, 10);
    var reason = document.getElementById('rozlDelReason').value.trim();
    var ika    = document.getElementById('rozlDelIka').value.trim();
    var err    = document.getElementById('rozlDelErr');
    function showErr(m){ err.textContent = m; err.classList.remove('d-none'); }
    if (!reason) { showErr('Podaj powód usunięcia.'); return; }
    if (!ika)    { showErr('Podaj kod IKA.'); return; }
    btn.disabled = true;
    csrfFetch(APP + '/api/ajax.php', { action: 'rozliczenie_delete', rozliczenie_id: rid, reason: reason, ika: ika })
      .then(function (res) {
        btn.disabled = false;
        if (res && res.ok) {
          bootstrap.Modal.getInstance(document.getElementById('rozlDeleteModal')).hide();
          if (typeof ajaxToast === 'function') ajaxToast(res.msg || 'Rozliczenie usunięte');
          setTimeout(function () { location.reload(); }, 500);
        } else {
          showErr((res && res.msg) || 'Nie udało się usunąć.');
        }
      })
      .catch(function () { btn.disabled = false; showErr('Błąd połączenia.'); });
  });
})();
</script>
<?php endif; ?>

<?php if (can_edit()): ?>
<!-- ═══════════════════ MODAL — nadpisanie rachunku ═══════════════════ -->
<div class="modal fade" id="rachEditModal" tabindex="-1" aria-labelledby="rachEditLabel">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form method="post" enctype="multipart/form-data" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="_rach_edit" value="1">
      <input type="hidden" name="rach_id" id="rachEditId" value="">
      <div class="modal-header" style="background:#2563eb;color:#fff">
        <h5 class="modal-title" id="rachEditLabel"><i class="bi bi-pencil-square me-2"></i>Edytuj rachunek <span id="rachEditNo"></span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted small">Zmień dane rejestrowe i/lub wgraj nowy plik, który zastąpi dotychczasowy. Puste pole numeru zachowuje obecny numer.</p>
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label small fw-semibold" for="rachEditNumer">Numer rachunku</label>
            <input id="rachEditNumer" name="rach_numer" class="form-control" maxlength="60"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold" for="rachEditData">Data wystawienia</label>
            <input id="rachEditData" name="rach_data" type="date" class="form-control"></div>
          <div class="col-md-2"><label class="form-label small fw-semibold" for="rachEditKwotaNetto">Netto — do wypłaty</label>
            <input id="rachEditKwotaNetto" name="rach_kwota_netto" type="text" inputmode="decimal" class="form-control fw-semibold"></div>
          <div class="col-md-2"><label class="form-label small fw-semibold" for="rachEditKwota">Brutto</label>
            <input id="rachEditKwota" name="rach_kwota" type="text" inputmode="decimal" class="form-control"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="rachEditOd">Okres od</label>
            <input id="rachEditOd" name="rach_okres_od" type="month" class="form-control"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="rachEditDo">Okres do <span class="text-muted fw-normal">(rachunek za kilka miesięcy)</span></label>
            <input id="rachEditDo" name="rach_okres_do" type="month" class="form-control">
            <input type="hidden" name="rach_okres_multi" id="rachEditMulti" value="">
          </div>
          <div class="col-12"><label class="form-label small fw-semibold" for="rachEditOkres">Własny opis okresu <span class="text-muted fw-normal">(opcjonalnie)</span></label>
            <input id="rachEditOkres" name="rach_okres" class="form-control form-control-sm" maxlength="120"></div>
          <div class="col-12"><label class="form-label small fw-semibold" for="rachEditPlik">Nowy plik rachunku <span class="text-muted fw-normal">(zastąpi: <span id="rachEditPlikNow">—</span>)</span></label>
            <input id="rachEditPlik" name="rach_plik" type="file" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"></div>
          <div class="col-12 d-none" id="rachEditSignBox">
            <div class="alert alert-warning small mb-0">
              Rachunek ma już podpis zleceniobiorcy. Podmiana pliku unieważni podpis i cofnie status.
              <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="rachEditReset" name="rach_reset_sign" value="1">
                <label class="form-check-label" for="rachEditReset">Rozumiem — unieważnij podpis przy podmianie pliku</label></div>
            </div>
          </div>
          <div class="col-12"><label class="form-label small fw-semibold" for="rachEditUwagi">Uwagi</label>
            <textarea id="rachEditUwagi" name="rach_uwagi" class="form-control" rows="2"></textarea></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Nadpisz</button>
      </div>
    </form>
  </div>
</div>
<script>
window.rachEdit = function (b) {
  var d = b.dataset, g = function (i) { return document.getElementById(i); };
  g('rachEditId').value = d.rid; g('rachEditNo').textContent = '#' + d.rid;
  g('rachEditNumer').value = d.numer; g('rachEditData').value = d.data;
  g('rachEditKwota').value = d.kwota; g('rachEditKwotaNetto').value = d.kwotaNetto || ''; g('rachEditOd').value = d.od; g('rachEditDo').value = d.do;
  g('rachEditMulti').value = (d.do && d.do !== d.od) ? '1' : '';
  g('rachEditOkres').value = d.okres; g('rachEditUwagi').value = d.uwagi;
  g('rachEditPlik').value = ''; g('rachEditPlikNow').textContent = d.plik || 'brak pliku';
  g('rachEditReset').checked = false;
  g('rachEditSignBox').classList.toggle('d-none', d.signed !== '1');
  bootstrap.Modal.getOrCreateInstance(g('rachEditModal')).show();
};
document.addEventListener('DOMContentLoaded', function () {
  var o = document.getElementById('rachEditDo'), m = document.getElementById('rachEditMulti'), f = document.getElementById('rachEditOd');
  if (!o) return;
  function sync() { m.value = (o.value && o.value !== f.value) ? '1' : ''; }
  o.addEventListener('change', sync); f.addEventListener('change', sync);
});
</script>
<?php endif; ?>

<?php if (can_edit()): ?>
<!-- ═══════════════════ MODAL — dodanie rachunku do rejestru ═══════════════════ -->
<div class="modal fade" id="rachAddModal" tabindex="-1" aria-labelledby="rachAddLabel">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form method="post" enctype="multipart/form-data" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="_rach_add" value="1">
      <div class="modal-header" style="background:#2563eb;color:#fff">
        <h5 class="modal-title" id="rachAddLabel"><i class="bi bi-receipt me-2"></i>Nowy rachunek</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="text-muted small">
          Wgraj dokument rachunku i uzupełnij dane rejestrowe. Zaznaczone powiadomienia zostaną wysłane od razu po zapisaniu.
        </p>
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label small fw-semibold" for="rachNumer">Numer rachunku</label>
            <input id="rachNumer" name="rach_numer" class="form-control"
                   placeholder="<?= h(rachunek_next_number()) ?>" maxlength="60">
            <div class="form-text">Zostaw puste — system nada kolejny numer. Rachunek testowy numeru nie dostaje.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label small fw-semibold" for="rachData">Data wystawienia</label>
            <input id="rachData" name="rach_data" type="date" class="form-control" value="<?= h(date('Y-m-d')) ?>">
          </div>
          <div class="col-md-4">
            <div class="row g-2">
              <div class="col-6">
                <label class="form-label small fw-semibold" for="rachKwotaNetto">Netto — do wypłaty</label>
                <input id="rachKwotaNetto" name="rach_kwota_netto" type="text" inputmode="decimal" class="form-control fw-semibold" aria-describedby="rachKwotaNettoHelp">
              </div>
              <div class="col-6">
                <label class="form-label small fw-semibold" for="rachKwota">Brutto</label>
                <input id="rachKwota" name="rach_kwota" type="text" inputmode="decimal" class="form-control"
                       placeholder="<?= h(number_format((float)($row['wynagrodzenie_brutto'] ?? 0), 2, ',', ' ')) ?>">
              </div>
            </div>
            <div id="rachKwotaNettoHelp" class="form-text">Do wypłaty obowiązuje <strong>netto</strong> (po składkach i zaliczce na PIT) — z niego idzie przelew. Kwoty w PLN.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="rachOkresOd">Za jaki okres</label>
            <div class="d-flex flex-wrap align-items-center gap-2">
              <input id="rachOkresOd" name="rach_okres_od" type="month" class="form-control" style="max-width:170px"
                     value="<?= h(rachunek_target_month()) ?>" aria-label="Okres od (miesiąc)">
              <span id="rachOkresSep" class="text-muted small d-none">do</span>
              <input id="rachOkresDo" name="rach_okres_do" type="month" class="form-control d-none" style="max-width:170px"
                     value="<?= h(rachunek_target_month()) ?>" aria-label="Okres do (miesiąc)">
            </div>
            <div class="form-check mt-1">
              <input class="form-check-input" type="checkbox" id="rachOkresMulti" name="rach_okres_multi" value="1">
              <label class="form-check-label small" for="rachOkresMulti">Rachunek za kilka miesięcy (np. za 2 miesiące)</label>
            </div>
            <div class="form-text">Okres: <strong id="rachOkresPreview"></strong>. Baner „Wyślij rachunek” zniknie dla wszystkich objętych miesięcy.</div>
            <input id="rachOkres" name="rach_okres" class="form-control form-control-sm mt-1" placeholder="Własny opis okresu (opcjonalnie, zastępuje automatyczny)" maxlength="120">
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="rachPlik">Plik rachunku</label>
            <input id="rachPlik" name="rach_plik" type="file" class="form-control"
                   accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
            <div class="form-text">PDF, JPG, PNG, DOC lub DOCX — do 30 MB.</div>
          </div>
          <div class="col-12">
            <label class="form-label small fw-semibold" for="rachUwagi">Uwagi</label>
            <textarea id="rachUwagi" name="rach_uwagi" class="form-control" rows="2"
                      placeholder="np. rachunek za realizację zlecenia w czerwcu"></textarea>
          </div>
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="rachNotify" name="rach_notify" value="1"
                     <?= trim((string)($row['email'] ?? '')) ? 'checked' : 'disabled' ?>>
              <label class="form-check-label" for="rachNotify">
                Powiadom zleceniobiorcę e-mailem
                <?php if (trim((string)($row['email'] ?? ''))): ?>
                <span class="text-muted">(<?= h($row['email']) ?>)</span>
                <?php else: ?>
                <span class="text-danger">— brak adresu e-mail w umowie</span>
                <?php endif; ?>
              </label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="rachNotifyTeam" name="rach_notify_team" value="1" checked>
              <label class="form-check-label" for="rachNotifyTeam">
                Poinformuj opiekuna umowy i jej autora <span class="text-muted">(powiadomienie w systemie + e-mail)</span>
              </label>
            </div>
            <hr class="my-2">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="rachTest" name="rach_test" value="1">
              <label class="form-check-label" for="rachTest">
                <strong>Rachunek testowy</strong>
                <span class="text-muted">— do przećwiczenia obiegu. Nie trafia do EOD Dokumentów Księgowych,
                nie dostaje numeru i nie wycisza banera „Wyślij rachunek”. W temacie maila pojawi się
                <code>[TEST]</code>.</span>
              </label>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Zapisz rachunek</button>
      </div>
    </form>
<script>
(function () {
  var od = document.getElementById('rachOkresOd'), doEl = document.getElementById('rachOkresDo'),
      multi = document.getElementById('rachOkresMulti'), sep = document.getElementById('rachOkresSep'),
      prev = document.getElementById('rachOkresPreview');
  if (!od || !doEl || !multi) return;
  var M = ['styczeń','luty','marzec','kwiecień','maj','czerwiec','lipiec','sierpień','wrzesień','październik','listopad','grudzień'];
  function lbl(ym) { var p = (ym || '').split('-'); return p.length === 2 ? (M[parseInt(p[1], 10) - 1] || ym) + ' ' + p[0] : '—'; }
  function render() {
    var on = multi.checked;
    doEl.classList.toggle('d-none', !on); sep.classList.toggle('d-none', !on);
    if (!on) doEl.value = od.value;
    if (on && doEl.value && doEl.value < od.value) doEl.value = od.value;
    var a = od.value, b = on ? doEl.value : a;
    if (!a) { prev.textContent = '—'; return; }
    if (a === b) prev.textContent = lbl(a);
    else if (a.slice(0, 4) === b.slice(0, 4)) prev.textContent = lbl(a).split(' ')[0] + '–' + lbl(b);
    else prev.textContent = lbl(a) + ' – ' + lbl(b);
  }
  multi.addEventListener('change', render); od.addEventListener('change', render); doEl.addEventListener('change', render);
  render();
})();
</script>
  </div>
</div>

<script>
(function () {
  var APP = <?= json_encode(rtrim(APP_URL, '/')) ?>;

  function post(action, data, btn, okCb) {
    if (btn) btn.disabled = true;
    return csrfFetch(APP + '/api/ajax.php', Object.assign({action: action}, data))
      .then(function (res) {
        if (btn) btn.disabled = false;
        if (res && res.ok) { ajaxToast(res.msg || 'Gotowe'); if (okCb) okCb(res); }
        else { ajaxToast((res && res.msg) || 'Błąd operacji', 'error'); }
        return res;
      })
      .catch(function () { if (btn) btn.disabled = false; ajaxToast('Błąd połączenia', 'error'); });
  }

  window.rachNotify = function (rid, btn) {
    if (!confirm('Wysłać do zleceniobiorcy e-mail z linkiem do rachunku?')) return;
    post('rachunek_notify', {rachunek_id: rid}, btn, function () {
      setTimeout(function () { location.reload(); }, 600);
    });
  };

  window.rachStatus = function (rid, status) {
    post('rachunek_status', {rachunek_id: rid, status: status}, null, function () {
      setTimeout(function () { location.reload(); }, 500);
    });
  };

  window.rachTestToggle = function (rid, on, btn) {
    var q = on
      ? 'Oznaczyć rachunek jako TESTOWY? Nie trafi do EOD Dokumentów Księgowych.'
      : 'Zdjąć oznaczenie testowe? Rachunek dostanie kolejny numer RACH/… i będzie mógł wejść do obiegu księgowego.';
    if (!confirm(q)) return;
    post('rachunek_test_toggle', {rachunek_id: rid, test: on ? 1 : 0}, btn, function () {
      setTimeout(function () { location.reload(); }, 600);
    });
  };

  window.rachToKdok = function (rid, btn, potwierdzone, elektroniczny) {
    if (!potwierdzone && !confirm('Przekazać rachunek do EdEK (obieg papierowy — od razu do zapłaty)?')) return;
    post('rachunek_kdok', {rachunek_id: rid, elektroniczny: elektroniczny ? 1 : 0}, btn, function () {
      setTimeout(function () { location.reload(); }, 800);
    });
  };

  window.rachCopyLink = function (rid, btn) {
    post('rachunek_link', {rachunek_id: rid}, btn, function (res) {
      if (!res.url) return;
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(res.url).then(function () { ajaxToast('Link skopiowany'); });
      } else {
        window.prompt('Link dla zleceniobiorcy:', res.url);
      }
    });
  };
})();
</script>
<?php endif; ?>

<?php if ((current_user()['role'] ?? '') === 'admin'): ?>
<!-- ═══════════════════ MODAL — usunięcie rachunku (admin + IKA + powód) ═══════════════════ -->
<?php
// Okno „Przenieś do EODoK”: jak wygląda akceptacja (5 etapów i osoby z rolami) zanim rachunek trafi do obiegu.
if (!function_exists('edok_migrate')) require_once dirname(dirname(__DIR__)) . '/includes/edok.php';
$_edok_kroki = [];
try {
    foreach (EDOK_STEPS as $_ek => $_el) {
        $_edok_kroki[$_ek] = ['label' => $_el, 'osoby' => array_column(db_all(
            "SELECT u.name FROM edok_user_roles r JOIN users u ON u.id = r.user_id WHERE r.role = ? AND COALESCE(u.is_active,1) = 1 ORDER BY u.name", [$_ek]), 'name')];
    }
} catch (\Throwable $e) { $_edok_kroki = []; }
?>
<div class="modal fade" id="rachEdokModal" tabindex="-1" aria-labelledby="rachEdokLabel">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="rachEdokLabel"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Przenieś rachunek do EdEK</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <div id="rachEdokKdok" class="alert alert-info small py-2 d-none">Rachunek wystawiony przed <?= h(date('d.m.Y', strtotime(EDOK_CUTOFF_RACHUNEK))) ?> trafi do archiwalnego obiegu KDOK, nie do EdEK.</div>
        <h6 class="fw-semibold">Co trafi do dokumentu</h6>
        <dl class="row small mb-3">
          <dt class="col-sm-4">Rachunek</dt><dd class="col-sm-8" id="rachEdokNumer"></dd>
          <dt class="col-sm-4">Okres</dt><dd class="col-sm-8" id="rachEdokOkres"></dd>
          <dt class="col-sm-4">Do wypłaty (netto)</dt><dd class="col-sm-8 fw-semibold" id="rachEdokNetto"></dd>
          <dt class="col-sm-4">Brutto</dt><dd class="col-sm-8" id="rachEdokBrutto"></dd>
          <dt class="col-sm-4">Konto zleceniobiorcy</dt><dd class="col-sm-8 font-monospace" id="rachEdokNrb"></dd>
          <dt class="col-sm-4">Tytuł przelewu</dt><dd class="col-sm-8 font-monospace" id="rachEdokTytul"></dd>
        </dl>
        <div id="rachEdokWarn" class="alert alert-warning small py-2 d-none" role="alert"></div>

        <h6 class="fw-semibold">Akceptacja</h6>
        <div class="vstack gap-2 mb-3">
          <label class="d-flex gap-2 align-items-start border rounded p-2">
            <input class="form-check-input mt-1" type="radio" name="rachEdokTryb" value="papier" checked>
            <span><strong>Obieg papierowy</strong> <span class="badge bg-light text-dark border">domyślnie</span>
              <span class="d-block small text-muted">Rachunek zatwierdzony na papierze. W EdEK od razu jako „Zaakceptowany — obieg papierowy”: do Preliminarza i przelewu (z kwoty netto). Decyzje elektroniczne i edycja w EdEK zablokowane; korekty — administrator tutaj.</span></span>
          </label>
          <label class="d-flex gap-2 align-items-start border rounded p-2">
            <input class="form-check-input mt-1" type="radio" name="rachEdokTryb" value="elektroniczny">
            <span><strong>eObieg rachunku</strong> <span class="text-muted">(elektronicznie w EdEK)</span>
              <span class="d-block small text-muted">5 etapów poniżej — każdy zatwierdza osoba z rolą, PIN-em lub kluczem. Odrzucenie oddaje rachunek tutaj do poprawy.</span></span>
          </label>
        </div>
        <div id="rachEdokEtapy" class="d-none">
        <p class="small text-muted mb-2">Etapy eObiegu rachunku (administrator może zatwierdzić każdy). Po 5. etapie dokument trafia do Preliminarza płatności, a przelew idzie z kwoty <strong>netto</strong>.</p>
        <ol class="list-group list-group-numbered small mb-2">
          <?php foreach ($_edok_kroki as $_ek => $_k): ?>
          <li class="list-group-item d-flex justify-content-between align-items-start gap-3">
            <div class="ms-1 me-auto"><div class="fw-semibold"><?= h($_k['label']) ?></div>
              <span class="text-muted"><?= $_k['osoby'] ? h(implode(', ', $_k['osoby'])) : 'nikt nie ma tej roli — zatwierdzi administrator' ?></span></div>
          </li>
          <?php endforeach; ?>
        </ol>
        </div>
        <p class="small text-muted mb-0">Role ustawia się w EdEK → Ustawienia (role użytkowników). Jeśli zatwierdzanie odbywa się na papierze, przelew możesz wygenerować bez obiegu: Finanse → <a href="<?= APP_URL ?>/edok/przelewy_rachunki.php">Generuj paczki przelewów</a>.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-primary" id="rachEdokGo"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Przenieś do EdEK</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var rid = 0;
  window.rachEdokPreview = function (btn) {
    var d = btn.dataset, g = function (i) { return document.getElementById(i); };
    rid = parseInt(d.rid, 10);
    g('rachEdokNumer').textContent = d.numer; g('rachEdokOkres').textContent = d.okres;
    g('rachEdokNetto').textContent = d.netto || '— (brak)'; g('rachEdokBrutto').textContent = d.brutto || '—';
    g('rachEdokNrb').textContent = d.nrb || '— (brak)'; g('rachEdokTytul').textContent = d.tytul;
    g('rachEdokKdok').classList.toggle('d-none', d.kdok !== '1');
    var w = [];
    if (!d.nrb) w.push('Umowa nie ma poprawnego numeru konta — przekazanie zostanie odrzucone. Uzupełnij konto w zakładce Zleceniobiorca.');
    if (!d.netto) w.push('Brak kwoty netto — przelew poszedłby z brutto. Uzupełnij netto przez „Edytuj”.');
    if (d.podpisany !== '1') w.push('Rachunek nie ma jeszcze podpisanego skanu — do obiegu trafi plik niepodpisany.');
    g('rachEdokWarn').innerHTML = w.map(function (t) { return '<div>• ' + t.replace(/</g, '&lt;') + '</div>'; }).join('');
    g('rachEdokWarn').classList.toggle('d-none', !w.length);
    g('rachEdokGo').disabled = !d.nrb;
    document.querySelector('input[name=rachEdokTryb][value=papier]').checked = true;
    g('rachEdokEtapy').classList.add('d-none');
    bootstrap.Modal.getOrCreateInstance(g('rachEdokModal')).show();
  };
  document.querySelectorAll('input[name=rachEdokTryb]').forEach(function (r) {
    r.addEventListener('change', function () {
      document.getElementById('rachEdokEtapy').classList.toggle('d-none', r.value !== 'elektroniczny' || !r.checked);
    });
  });
  document.getElementById('rachEdokGo').addEventListener('click', function () {
    var el = (document.querySelector('input[name=rachEdokTryb]:checked') || {}).value === 'elektroniczny';
    if (rid) window.rachToKdok(rid, this, true, el);
  });
})();
</script>

<div class="modal fade" id="rachDeleteModal" tabindex="-1" aria-labelledby="rachDeleteLabel">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header" style="background:#dc3545;color:#fff">
        <h5 class="modal-title" id="rachDeleteLabel"><i class="bi bi-trash me-2"></i>Usuń rachunek</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted">
          Usunięcie jest trwałe — kasuje też wgrany plik — i wymaga potwierdzenia <strong>kodem IKA</strong>.
          Operacja zostanie zapisana w dzienniku z podanym powodem.
        </p>
        <input type="hidden" id="rachDelId" value="">
        <div class="mb-3">
          <label class="form-label fw-semibold" for="rachDelReason">Powód usunięcia <span class="text-danger">*</span></label>
          <textarea id="rachDelReason" class="form-control" rows="2" placeholder="np. błędny dokument, duplikat"></textarea>
        </div>
        <div class="mb-2">
          <label class="form-label fw-semibold" for="rachDelIka">Kod IKA <span class="text-danger">*</span></label>
          <input type="password" id="rachDelIka" class="form-control" autocomplete="off" placeholder="Twój kod IKA">
        </div>
        <div id="rachDelErr" class="text-danger small d-none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="button" class="btn btn-danger" id="rachDelConfirm"><i class="bi bi-trash me-1"></i>Usuń trwale</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var APP = <?= json_encode(rtrim(APP_URL, '/')) ?>;
  window.rachDelete = function (rid) {
    document.getElementById('rachDelId').value = rid;
    document.getElementById('rachDelReason').value = '';
    document.getElementById('rachDelIka').value = '';
    var err = document.getElementById('rachDelErr'); err.classList.add('d-none'); err.textContent = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('rachDeleteModal')).show();
  };
  var btn = document.getElementById('rachDelConfirm');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var rid    = parseInt(document.getElementById('rachDelId').value, 10);
    var reason = document.getElementById('rachDelReason').value.trim();
    var ika    = document.getElementById('rachDelIka').value.trim();
    var err    = document.getElementById('rachDelErr');
    function showErr(m){ err.textContent = m; err.classList.remove('d-none'); }
    if (!reason) { showErr('Podaj powód usunięcia.'); return; }
    if (!ika)    { showErr('Podaj kod IKA.'); return; }
    btn.disabled = true;
    csrfFetch(APP + '/api/ajax.php', {action: 'rachunek_delete', rachunek_id: rid, reason: reason, ika: ika})
      .then(function (res) {
        btn.disabled = false;
        if (res && res.ok) {
          bootstrap.Modal.getInstance(document.getElementById('rachDeleteModal')).hide();
          if (typeof ajaxToast === 'function') ajaxToast(res.msg || 'Rachunek usunięty');
          setTimeout(function () { location.reload(); }, 500);
        } else {
          showErr((res && res.msg) || 'Nie udało się usunąć.');
        }
      })
      .catch(function () { btn.disabled = false; showErr('Błąd połączenia.'); });
  });
})();
</script>
<?php endif; ?>

<?php if (can_edit()): ?>
<script>
(function () {
  var _dirty = false;
  var _rozlAdres = '';

  function fmtDate(iso) {
    if (!iso) return '';
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);
    return m ? (m[3] + '.' + m[2] + '.' + m[1]) : iso;
  }
  function fmtKwota(v) {
    if (v === '' || v === null || v === undefined || isNaN(parseFloat(v))) return '';
    var n = parseFloat(v).toFixed(2).replace('.', ',');
    n = n.replace(/\B(?=(\d{3})+(?!\d))/g, ' '); // separator tysięcy
    return n + ' PLN (brutto)';
  }
  function val(id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; }

  // Wymagane pola + ich etykiety (do prośby o uzupełnienie braków)
  var REQUIRED = [
    {id: 'rozlDataRachunku', label: 'data rachunku'},
    {id: 'rozlOkres',        label: 'za jaki okres'},
    {id: 'rozlKwota',        label: 'kwota brutto'},
    {id: 'rozlGodziny',      label: 'liczba godzin'},
    {id: 'rozlPowod',        label: 'powód wystawienia'}
  ];

  function rozlCheckMissing() {
    var missing = [];
    REQUIRED.forEach(function (f) {
      var e = document.getElementById(f.id);
      if (!e) return;
      if (val(f.id) === '') { e.classList.add('is-invalid'); missing.push(f.label); }
      else { e.classList.remove('is-invalid'); }
    });
    var box = document.getElementById('rozlMissing');
    var list = document.getElementById('rozlMissingList');
    if (missing.length) {
      list.textContent = 'Uzupełnij brakujące dane: ' + missing.join(', ') + '.';
      box.classList.remove('d-none');
    } else {
      box.classList.add('d-none');
    }
  }

  window.rozlBuildPreview = function () {
    var powod = val('rozlPowod');
    var t = 'Dzień dobry,\n'
      + 'poniżej przesyłam dane do wystawienia rachunku:\n'
      + '- dla kogo rachunek: ' + val('rozlName') + '\n'
      + '- adres: ' + _rozlAdres + '\n'
      + '- data umowy: ' + val('rozlDataUmowy') + '\n'
      + '- data rachunku: ' + fmtDate(val('rozlDataRachunku')) + '\n'
      + '- za jaki okres jest rachunek: ' + val('rozlOkres') + '\n'
      + '- kwota brutto lub netto: ' + fmtKwota(val('rozlKwota')) + '\n'
      + '- ilość przepracowanych godzin: ' + val('rozlGodziny') + '\n'
      + (powod ? '- powód wystawienia rachunku: ' + powod + '\n' : '')
      + 'Pozdrawiam';
    var p = document.getElementById('rozlPreview');
    if (p) p.value = t;
    rozlCheckMissing();
  };

  function setVal(id, v) { var e = document.getElementById(id); if (e) e.value = (v === null || v === undefined) ? '' : v; }

  // Wywoływane przez hook nagłówka po zmianie statusu na „do rozliczenia”, lub ręcznie przyciskiem (res=null)
  window.cvhOpenRozliczenie = function (res) {
    var d = (res && res.prefill) ? res.prefill : window.ROZL_DEFAULTS;
    var isManual = !res;
    var hasExisting = window.ROZL_CTX.existingCount > 0;
    document.getElementById('rozlId').value = '';
    _rozlAdres = d.adres || '';
    setVal('rozlName',         d.imie_nazwisko || '');
    setVal('rozlDataUmowy',    d.data_umowy || '');
    setVal('rozlGodziny',      d.liczba_godzin || '');
    setVal('rozlKwota',        d.kwota_brutto || '');
    setVal('rozlPowod',        d.powod || '');
    // Zawsze z systemu: data rachunku = dziś, okres = poprzedni miesiąc (do poprawki w polu).
    setVal('rozlDataRachunku', d.data_rachunku || '');
    setVal('rozlOkres',        d.okres || '');
    // Licznik rachunków w tytule
    var numBadge = document.getElementById('rozlPeriodNum');
    if (hasExisting) {
      numBadge.textContent = '#' + (window.ROZL_CTX.existingCount + 1);
      numBadge.classList.remove('d-none');
    } else {
      numBadge.classList.add('d-none');
    }
    // Reset przycisków
    var saveBtn = document.getElementById('rozlSaveBtn');
    saveBtn.innerHTML = '<i class="bi bi-save me-1"></i>Zapisz rozliczenie';
    saveBtn.className = 'btn btn-primary';
    saveBtn.disabled = false;
    document.getElementById('rozlNextBtn').classList.add('d-none');
    var nw = document.getElementById('rozlNieWysylac'); if (nw) nw.checked = false;
    var info = document.getElementById('rozlInfo'); if (info) { info.textContent = ''; info.className = 'small mt-1'; }
    document.getElementById('rozlSendBtn').classList.add('disabled');
    var pdf = document.getElementById('rozlPdfBtn'); pdf.classList.add('disabled'); pdf.setAttribute('href', '#');
    rozlBuildPreview();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('rozliczenieModal')).show();
  };

  // Włącza/wyłącza przycisk „Wyślij do księgowego” wg checkboxa, ustawień i zapisu
  window.rozlToggleSend = function () {
    var nw = document.getElementById('rozlNieWysylac');
    var sendBtn = document.getElementById('rozlSendBtn');
    var saved = document.getElementById('rozlId').value !== '';
    if ((nw && nw.checked) || !window.ROZL_CTX.ksiegEmail || !saved) sendBtn.classList.add('disabled');
    else sendBtn.classList.remove('disabled');
  };

  window.rozlCopy = function () {
    var ta = document.getElementById('rozlPreview');
    var info = document.getElementById('rozlInfo');
    var done = function () { info.className = 'small mt-1 text-success'; info.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Skopiowano do schowka'; };
    if (navigator.clipboard) navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); });
    else { ta.select(); document.execCommand('copy'); done(); }
  };

  window.rozlSave = function (btn) {
    btn.disabled = true;
    csrfFetch(window.ROZL_CTX.appUrl + '/api/ajax.php', {
      action: 'rozliczenie_create',
      id:     window.ROZL_CTX.id,
      type:   window.ROZL_CTX.type,
      data_rachunku: val('rozlDataRachunku'),
      okres:         val('rozlOkres'),
      kwota_brutto:  val('rozlKwota'),
      liczba_godzin: val('rozlGodziny'),
      powod:         val('rozlPowod'),
      nie_wysylac:   (document.getElementById('rozlNieWysylac') || {}).checked ? 1 : 0
    }).then(function (res) {
      if (res.ok) {
        _dirty = true;
        document.getElementById('rozlId').value = res.rozliczenie_id;
        if (res.email_text) document.getElementById('rozlPreview').value = res.email_text;
        var pdf = document.getElementById('rozlPdfBtn');
        pdf.setAttribute('href', window.ROZL_CTX.appUrl + '/contracts/zlecenie/ksiegowy_print.php?id=' + window.ROZL_CTX.id + '&rozliczenie_id=' + res.rozliczenie_id);
        pdf.classList.remove('disabled');
        rozlToggleSend();
        // Oznacz przycisk jako zapisany i pokaż „Kolejny okres"
        btn.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Zapisano';
        btn.className = 'btn btn-success';
        btn.disabled = true;
        window.ROZL_CTX.existingCount++;
        var numBadge = document.getElementById('rozlPeriodNum');
        numBadge.textContent = '#' + window.ROZL_CTX.existingCount;
        numBadge.classList.remove('d-none');
        document.getElementById('rozlNextBtn').classList.remove('d-none');
        var info = document.getElementById('rozlInfo'); info.className = 'small mt-1 text-success';
        info.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Rozliczenie zapisane (#' + res.rozliczenie_id + ')';
        ajaxToast('Rozliczenie zapisane');
      } else { btn.disabled = false; ajaxToast(res.msg || 'Błąd zapisu', 'error'); }
    }).catch(function () { btn.disabled = false; ajaxToast('Błąd połączenia', 'error'); });
  };

  window.rozlNextPeriod = function () {
    document.getElementById('rozlId').value = '';
    setVal('rozlOkres',        '');
    setVal('rozlPowod',        '');
    var info = document.getElementById('rozlInfo'); if (info) { info.textContent = ''; info.className = 'small mt-1'; }
    var saveBtn = document.getElementById('rozlSaveBtn');
    saveBtn.innerHTML = '<i class="bi bi-save me-1"></i>Zapisz rozliczenie';
    saveBtn.className = 'btn btn-primary';
    saveBtn.disabled = false;
    document.getElementById('rozlNextBtn').classList.add('d-none');
    document.getElementById('rozlSendBtn').classList.add('disabled');
    var pdf = document.getElementById('rozlPdfBtn'); pdf.classList.add('disabled'); pdf.setAttribute('href', '#');
    var numBadge = document.getElementById('rozlPeriodNum');
    numBadge.textContent = '#' + (window.ROZL_CTX.existingCount + 1);
    numBadge.classList.remove('d-none');
    rozlBuildPreview();
    document.getElementById('rozlOkres').focus();
  };

  window.rozlSendFromModal = function (btn) {
    var rid = document.getElementById('rozlId').value;
    if (!rid) { ajaxToast('Najpierw zapisz rozliczenie', 'error'); return; }
    btn.classList.add('disabled');
    csrfFetch(window.ROZL_CTX.appUrl + '/api/ajax.php', { action: 'rozliczenie_send', rozliczenie_id: rid })
      .then(function (res) {
        if (res.ok) { _dirty = true; ajaxToast(res.msg || 'Wysłano'); var info = document.getElementById('rozlInfo'); info.className = 'small mt-1 text-success'; info.innerHTML = '<i class="bi bi-envelope-check me-1"></i>' + (res.msg || 'Wysłano do księgowego'); }
        else { btn.classList.remove('disabled'); ajaxToast(res.msg || 'Błąd wysyłki', 'error'); }
      }).catch(function () { btn.classList.remove('disabled'); ajaxToast('Błąd połączenia', 'error'); });
  };

  // Akcje z listy w zakładce „Rozliczenia”
  window.rozlSend = function (rid, btn) {
    btn.disabled = true;
    csrfFetch(window.ROZL_CTX.appUrl + '/api/ajax.php', { action: 'rozliczenie_send', rozliczenie_id: rid })
      .then(function (res) { if (res.ok) { ajaxToast(res.msg || 'Wysłano'); setTimeout(function () { location.reload(); }, 600); } else { btn.disabled = false; ajaxToast(res.msg || 'Błąd wysyłki', 'error'); } })
      .catch(function () { btn.disabled = false; ajaxToast('Błąd połączenia', 'error'); });
  };
  window.rozlSettle = function (rid, btn) {
    btn.disabled = true;
    csrfFetch(window.ROZL_CTX.appUrl + '/api/ajax.php', { action: 'rozliczenie_settle', rozliczenie_id: rid })
      .then(function (res) { if (res.ok) { ajaxToast(res.msg || 'Oznaczono'); setTimeout(function () { location.reload(); }, 600); } else { btn.disabled = false; ajaxToast(res.msg || 'Błąd', 'error'); } })
      .catch(function () { btn.disabled = false; ajaxToast('Błąd połączenia', 'error'); });
  };
  window.rozlNotify = function (rid, btn) {
    if (!confirm('Wyslać powiadomienie do zleceniobiorcy z linkiem do pobrania rachunku?')) return;
    btn.disabled = true;
    csrfFetch(window.ROZL_CTX.appUrl + '/api/ajax.php', { action: 'rozliczenie_notify', rozliczenie_id: rid })
      .then(function (res) {
        btn.disabled = false;
        if (res.ok) {
          ajaxToast(res.msg || 'Powiadomienie wysłane');
          var cell = document.getElementById('rozl-notif-' + rid);
          if (cell) cell.innerHTML = '<span class="text-success" title="Właśnie wysłano do: ' + (res.sent_to || '') + '"><i class="bi bi-person-check"></i></span>';
        } else {
          ajaxToast(res.msg || 'Błąd wysyłki', 'error');
        }
      })
      .catch(function () { btn.disabled = false; ajaxToast('Błąd połączenia', 'error'); });
  };

  // Po zamknięciu okienka — odśwież listę, jeśli były zmiany
  document.addEventListener('DOMContentLoaded', function () {
    var m = document.getElementById('rozliczenieModal');
    if (m) m.addEventListener('hidden.bs.modal', function () { if (_dirty) location.reload(); });
  });
})();
</script>
<?php endif; ?>

<!-- ══ TAB: Zadania ════════════════════════════════════════════════════════════ -->
<?php if ($_tasks_enabled && can_edit()): ?>
<div class="tab-pane fade<?php if($_tab==='tasks') echo ' show active'; ?>" id="tab-tasks" role="tabpanel">
  <a id="tab-tasks-anchor"></a>

  <!-- Dodaj na tablicę -->
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#EEF4FF;color:#2563EB"><i class="bi bi-plus-circle"></i></div>
      <span class="cv-section-title">Dodaj na tablicę</span>
    </div>
    <?php if (!$_contract_workspaces): ?>
    <div class="alert alert-warning small py-2 mb-0">
      <i class="bi bi-exclamation-triangle"></i>
      Brak aktywnych obszarów. Utwórz obszar w
      <a href="<?= APP_URL ?>/admin/tasks_workspaces.php">Zarządzaniu zadaniami</a>.
    </div>
    <?php else: ?>
    <form method="post" id="addTaskFormZl">
      <input type="hidden" name="_csrf"     value="<?= csrf_token() ?>">
      <input type="hidden" name="_add_task" value="1">
      <div class="row g-2">
        <div class="col-12">
          <label class="form-label fw-semibold small">Tytuł zadania <span class="text-danger">*</span></label>
          <input type="text" name="task_title" class="form-control form-control-sm" required
                 value="<?= h($row['imie_nazwisko']) ?>" placeholder="np. Rozliczenie umowy zlecenie">
        </div>
        <div class="col-md-6">
          <label class="form-label fw-semibold small">Obszar (workspace) <span class="text-danger">*</span></label>
          <select name="task_ws_id" id="wsSelectZl" class="form-select form-select-sm" required
                  onchange="zlLoadLists(this.value)">
            <option value="">— wybierz —</option>
            <?php foreach ($_contract_workspaces as $ws): ?>
            <option value="<?= (int)$ws['id'] ?>"><?= h($ws['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label fw-semibold small">Kolumna (lista) <span class="text-danger">*</span></label>
          <select name="task_list_id" id="listSelectZl" class="form-select form-select-sm" required>
            <option value="">— najpierw wybierz obszar —</option>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label fw-semibold small">Priorytet</label>
          <select name="task_priority" class="form-select form-select-sm">
            <?php foreach ([1=>'Niski',2=>'Normalny',3=>'Wysoki',4=>'Krytyczny'] as $pv => $pl): ?>
            <option value="<?= $pv ?>" <?= $pv === 2 ? 'selected' : '' ?>><?= $pl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label fw-semibold small">Termin</label>
          <input type="date" name="task_due" class="form-control form-control-sm">
        </div>
        <div class="col-12">
          <label class="form-label fw-semibold small">Opis <span class="text-muted fw-normal">(opcjonalny)</span></label>
          <textarea name="task_desc" class="form-control form-control-sm" rows="2"
                    placeholder="Zleceniobiorca: <?= h($row['imie_nazwisko']) ?> · Umowa: <?= h($row['numer_umowy']) ?>"></textarea>
        </div>
        <div class="col-12">
          <button type="submit" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-circle"></i> Dodaj na tablicę
          </button>
        </div>
      </div>
    </form>
    <?php endif; ?>
  </div>

  <!-- Lista zadań powiązanych z umową -->
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#EEF4FF;color:#2563EB"><i class="bi bi-list-task"></i></div>
      <span class="cv-section-title">Powiązane zadania</span>
      <div class="cv-section-action">
        <a href="<?= APP_URL ?>/tasks/index.php" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-kanban"></i> Otwórz tablicę
        </a>
      </div>
    </div>
    <?php if (!$_contract_tasks): ?>
    <div class="text-center text-muted py-4 small">
      <i class="bi bi-kanban display-6 opacity-25"></i><br>
      Brak zadań powiązanych z tą umową.
    </div>
    <?php else: ?>
    <div class="list-group list-group-flush">
      <?php foreach ($_contract_tasks as $ct):
        $p = TASK_PRIORITIES[$ct['priority']] ?? TASK_PRIORITIES[2];
      ?>
      <a href="<?= APP_URL ?>/tasks/detail.php?id=<?= (int)$ct['id'] ?>"
         class="list-group-item list-group-item-action py-2 px-0 <?= $ct['completed_at'] ? 'text-muted' : '' ?>"
         style="border-left:none;border-right:none">
        <div class="d-flex align-items-center gap-2">
          <?php if ($ct['completed_at']): ?>
          <i class="bi bi-check-circle-fill text-success flex-shrink-0"></i>
          <?php else: ?>
          <i class="bi bi-circle text-muted flex-shrink-0"></i>
          <?php endif; ?>
          <div class="flex-grow-1 min-w-0">
            <div class="fw-semibold small text-truncate <?= $ct['completed_at'] ? 'text-decoration-line-through' : '' ?>">
              <?= h($ct['title']) ?>
            </div>
            <div class="d-flex align-items-center gap-2 mt-1">
              <span class="badge bg-<?= $p['class'] ?> small" style="font-size:.65rem">
                <i class="bi <?= $p['icon'] ?> me-1"></i><?= $p['label'] ?>
              </span>
              <span class="text-muted" style="font-size:.75rem">
                <?= h($ct['workspace_name']) ?> › <?= h($ct['list_name']) ?>
              </span>
              <?php if ($ct['due_date']): ?>
              <span class="text-muted" style="font-size:.75rem">
                <i class="bi bi-calendar2"></i> <?= date_pl($ct['due_date']) ?>
              </span>
              <?php endif; ?>
            </div>
          </div>
          <i class="bi bi-arrow-right text-muted flex-shrink-0"></i>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

</div><!-- /tab-tasks -->
<?php endif; ?>

<!-- ══ TAB: Godziny ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade<?php if($_tab==='godziny') echo ' show active'; ?>" id="tab-godziny" role="tabpanel">
  <!-- ═══ Ewidencja dzienna / e-dziennik Karty30 / przesunięcia (miesiąc: <?= h($_zl_ym) ?>) ═══ -->
  <?php
    $_zl_ym_prev = zl_ew_ym_add($_zl_ym, -1);
    $_zl_ym_next = zl_ew_ym_add($_zl_ym, 1);
    $_zl_ym_opts = $_zl_months_h;
    if (!in_array($_zl_ym, $_zl_ym_opts, true)) { $_zl_ym_opts[] = $_zl_ym; rsort($_zl_ym_opts); }
  ?>
  <div class="cv-section">
    <div class="cv-section-head flex-wrap gap-2">
      <div class="cv-section-icon" style="background:#F0F9FF;color:#0284C7"><i class="bi bi-calendar-week"></i></div>
      <span class="cv-section-title">Ewidencja godzin — <?= h(zl_ew_ym_label($_zl_ym)) ?></span>
      <div class="d-flex align-items-center gap-1 ms-auto">
        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= $id ?>&tab=godziny&ym=<?= h($_zl_ym_prev) ?>" aria-label="Poprzedni miesiąc">‹</a>
        <form method="get" class="d-inline">
          <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="godziny">
          <select name="ym" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Miesiąc ewidencji">
            <?php foreach ($_zl_ym_opts as $_o): ?>
            <option value="<?= h($_o) ?>" <?= $_o === $_zl_ym ? 'selected' : '' ?>><?= h(zl_ew_ym_label($_o)) ?></option>
            <?php endforeach; ?>
          </select>
        </form>
        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= $id ?>&tab=godziny&ym=<?= h($_zl_ym_next) ?>" aria-label="Następny miesiąc">›</a>
      </div>
    </div>

    <div class="d-flex flex-wrap gap-2 align-items-center small mb-3">
      <span class="badge rounded-pill text-bg-light border">Źródło: <b><?= h(ZL_EW_ZRODLA[$_zl_zrodlo]['label']) ?></b></span>
      <?php if ($_zl_instr): ?><span class="badge rounded-pill text-bg-light border">Prowadzący: <?= h($_zl_instr['name']) ?></span><?php endif; ?>
      <?php if ($_zl_locked): ?>
      <span class="badge rounded-pill text-bg-warning"><i class="bi bi-lock"></i> Miesiąc zamknięty w saldzie — tylko odczyt</span>
      <?php endif; ?>
      <?php if ($_zl_h_zrodlo === 'karta'): ?>
      <span class="badge rounded-pill text-bg-secondary">godziny z ręcznej karty miesięcznej</span>
      <?php endif; ?>
      <span class="ms-auto text-muted">
        Ewidencja: <b><?= number_format($_zl_h_ewid, 2, ',', ' ') ?> h</b>
        <?php if ($_zl_przes_m['out'] > 0): ?> · przesunięte z: <b>−<?= number_format($_zl_przes_m['out'], 2, ',', ' ') ?> h</b><?php endif; ?>
        <?php if ($_zl_przes_m['in'] > 0): ?> · przesunięte do: <b>+<?= number_format($_zl_przes_m['in'], 2, ',', ' ') ?> h</b><?php endif; ?>
        · rozliczane: <b class="text-primary"><?= number_format($_zl_h_rozl, 2, ',', ' ') ?> h</b>
      </span>
    </div>
    <?php if (can_edit() && $_zl_dec_done): ?>
    <div class="rounded p-3 mb-3" style="background:#FFF7ED;border:1px solid #FED7AA">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="small">Godziny za <?= h(zl_ew_ym_label($_zl_ym)) ?> są rozliczone z góry, razem z lekcjami zaplanowanymi do końca miesiąca.</span>
        <button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-bs-toggle="modal" data-bs-target="#zlWycofajGrudzien">
          <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Wycofaj rozliczenie
        </button>
      </div>
    </div>
    <?php endif; ?>
    <?php if (can_edit() && date('m') === '12' && $_zl_ym === date('Y-m') && !$_zl_locked): ?>
    <div class="rounded p-3 mb-3" style="background:#FFF7ED;border:1px solid #FED7AA">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="small">Grudzień możesz rozliczyć przed końcem miesiąca. System pobierze z e-dziennika godziny odbyte i zaplanowane do końca grudnia i zamknie grudzień w saldzie.</span>
        <button type="button" class="btn btn-sm btn-warning ms-auto" data-bs-toggle="modal" data-bs-target="#zlRozliczGrudzien">
          <i class="bi bi-calculator me-1" aria-hidden="true"></i>Rozlicz godziny
        </button>
      </div>
    </div>
    <?php endif; ?>
    <?php if (can_edit() && !$_zl_dec_rozl): $_rd_def = rachunek_dane_defaults($row, $_zl_ledger); ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
      <button type="button" class="btn btn-sm btn-outline-primary" onclick="cvhOpenRozliczenie(null)">
        <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Przygotuj dane do rachunku
      </button>
      <?php if (date('m') === '12' && !$_zl_dec_rozl): ?>
      <button type="button" class="btn btn-sm btn-warning" data-prefill="<?= h(json_encode(rachunek_dane_prefill_grudzien($row, $_zl_ledger ?? null), JSON_UNESCAPED_UNICODE)) ?>"
              onclick="cvhOpenRozliczenie({prefill: JSON.parse(this.dataset.prefill)})">
        <i class="bi bi-receipt me-1" aria-hidden="true"></i>Wystaw za grudzień
      </button>
      <?php endif; ?>
      <span class="small text-muted">za <?= h($_rd_def['okres']) ?> — dane z umowy i salda (<?= h($_rd_def['kwota'] !== '' ? $_rd_def['kwota'] . ' PLN' : 'brak należności') ?>, <?= h($_rd_def['godziny'] !== '' ? $_rd_def['godziny'] . ' h' : 'brak godzin') ?>), do poprawki przed wysłaniem.</span>
    </div>
    <?php endif; ?>

    <?php if ($_zl_k30): ?>
    <!-- E-dziennik -->
    <div class="rounded p-3 mb-3" style="background:#F0F9FF;border:1px solid #BAE6FD">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <div class="small">
          <b><i class="bi bi-journal-bookmark"></i> E-dziennik Karty30:</b>
          <?php if ($_zl_k30_prev): ?>
            <?= count($_zl_k30_prev['sesje']) ?> sesji · <?= number_format($_zl_k30_prev['suma'], 2, ',', ' ') ?> h w <?= count($_zl_k30_prev['grupy']) ?> grupach
            <?php if (abs($_zl_k30_diff) > 0.004): ?>
              <span class="text-warning-emphasis">— w ewidencji o <?= number_format(abs($_zl_k30_diff), 2, ',', ' ') ?> h <?= $_zl_k30_diff > 0 ? 'mniej' : 'więcej' ?>, pobierz z dziennika</span>
            <?php else: ?>
              <span class="text-success">— zgodne z ewidencją</span>
            <?php endif; ?>
          <?php elseif (!zl_ew_karty30_available()): ?>
            <span class="text-danger">tabele e-dziennika niedostępne w tej bazie</span>
          <?php else: ?>
            <span class="text-danger">brak przypisanego prowadzącego — ustaw go w edycji umowy</span>
          <?php endif; ?>
          <?php if (!empty($row['ostatnia_synchronizacja_at'])): ?><span class="text-muted"> · ostatnia synchronizacja <?= h($row['ostatnia_synchronizacja_at']) ?></span><?php endif; ?>
        </div>
        <?php if (can_edit() && $_zl_k30_ok && !$_zl_locked): ?>
        <form method="post" class="ms-auto">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="sync"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
          <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-cloud-download"></i> Pobierz z dziennika</button>
        </form>
        <?php endif; ?>
      </div>
      <?php if ($_zl_k30_prev && $_zl_k30_prev['grupy']): ?>
      <table class="cv-table mt-2 mb-0" style="font-size:.85rem">
        <thead><tr><th>Grupa (dziennik)</th><th>Kod</th><th class="text-end">Sesje</th><th class="text-end">Godziny</th></tr></thead>
        <tbody>
        <?php foreach ($_zl_k30_prev['grupy'] as $_g): ?>
          <tr><td><?= h($_g['nazwa']) ?></td><td class="text-muted"><?= h($_g['kod'] ?: '—') ?></td><td class="text-end"><?= (int)$_g['liczba'] ?></td><td class="text-end fw-semibold"><?= number_format($_g['godziny'], 2, ',', ' ') ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($_zl_grupy): ?>
    <!-- Podział na grupy (z ewidencji) -->
    <table class="cv-table mb-3">
      <thead><tr><th>W ewidencji — podział</th><th>Kod</th><th class="text-end">Wpisy</th><th class="text-end">Godziny</th></tr></thead>
      <tbody>
      <?php foreach ($_zl_grupy as $_g): ?>
        <tr>
          <td><?= $_g['zrodlo'] === 'karty30' ? '<i class="bi bi-journal-bookmark text-info"></i> ' : '<i class="bi bi-pencil text-secondary"></i> ' ?><?= h($_g['nazwa']) ?></td>
          <td class="text-muted small"><?= h($_g['kod'] ?: '—') ?></td>
          <td class="text-end"><?= (int)$_g['liczba'] ?></td>
          <td class="text-end fw-semibold"><?= number_format($_g['godziny'], 2, ',', ' ') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <!-- Wpisy dzienne -->
    <?php if ($_zl_wpisy): ?>
    <table class="cv-table">
      <thead><tr><th style="width:7rem">Data</th><th>Opis</th><th style="width:6rem">Źródło</th><th class="text-end" style="width:6rem">Godziny</th><?php if (can_edit() && !$_zl_locked): ?><th style="width:6rem"></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($_zl_wpisy as $_w): $_is_k30 = $_w['zrodlo'] === 'karty30'; ?>
        <tr>
          <td class="text-nowrap"><?= date_pl($_w['data']) ?></td>
          <td class="small"><?= h($_w['opis'] ?: '—') ?></td>
          <td><span class="badge rounded-pill <?= $_is_k30 ? 'text-bg-info' : 'text-bg-secondary' ?>" style="font-weight:500"><?= $_is_k30 ? 'dziennik' : 'ręczny' ?></span></td>
          <td class="text-end fw-semibold"><?= number_format((float)$_w['godziny'], 2, ',', ' ') ?></td>
          <?php if (can_edit() && !$_zl_locked): ?>
          <td class="text-end text-nowrap">
            <?php if (!$_is_k30): ?>
            <button type="button" class="btn btn-xs btn-outline-secondary" style="font-size:.72rem;padding:.15rem .45rem" onclick="document.getElementById('zlw-edit-<?= (int)$_w['id'] ?>').classList.toggle('d-none')" aria-label="Edytuj wpis"><i class="bi bi-pencil"></i></button>
            <form method="post" class="d-inline" onsubmit="return confirm('Usunąć wpis z <?= h($_w['data']) ?>?')">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="wpis_del"><input type="hidden" name="wpis_id" value="<?= (int)$_w['id'] ?>"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
              <button type="submit" class="btn btn-xs btn-outline-danger" style="font-size:.72rem;padding:.15rem .45rem" aria-label="Usuń wpis"><i class="bi bi-trash"></i></button>
            </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
        <?php if (can_edit() && !$_zl_locked && !$_is_k30): ?>
        <tr id="zlw-edit-<?= (int)$_w['id'] ?>" class="d-none">
          <td colspan="5">
            <form method="post" class="row g-2 align-items-end">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="wpis_edit"><input type="hidden" name="wpis_id" value="<?= (int)$_w['id'] ?>"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
              <div class="col-auto"><input type="date" name="data" class="form-control form-control-sm" value="<?= h($_w['data']) ?>" required></div>
              <div class="col-auto"><input type="number" name="godziny" class="form-control form-control-sm" style="width:6rem" step="0.25" min="0.25" max="24" value="<?= h($_w['godziny']) ?>" required></div>
              <div class="col"><input type="text" name="opis" class="form-control form-control-sm" value="<?= h($_w['opis']) ?>" placeholder="Opis prac" maxlength="2000"></div>
              <div class="col-auto"><button type="submit" class="btn btn-sm btn-success">Zapisz</button></div>
            </form>
            <div class="form-text">Zmiana daty na inny miesiąc przenosi wpis do tego miesiąca (oba muszą być otwarte).</div>
          </td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot style="border-top:1px solid #E2E8F0">
        <tr><td colspan="3" class="fw-bold" style="padding:.55rem 0">Razem wpisy</td><td class="text-end fw-bold" style="padding:.55rem 0"><?= number_format($_zl_h_ewid, 2, ',', ' ') ?> h</td><?php if (can_edit() && !$_zl_locked): ?><td></td><?php endif; ?></tr>
      </tfoot>
    </table>
    <?php else: ?>
    <div class="text-muted small py-2">Brak wpisów dziennych w tym miesiącu<?= $_zl_h_zrodlo === 'karta' ? ' — godziny pochodzą z ręcznej karty miesięcznej poniżej' : '' ?>.</div>
    <?php endif; ?>

    <?php if (can_edit() && !$_zl_locked): ?>
    <!-- Dodaj wpis dzienny -->
    <form method="post" class="row g-2 align-items-end mt-2">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="wpis_add">
      <div class="col-md-2">
        <label class="form-label fw-semibold small" for="zlw-data">Data</label>
        <input id="zlw-data" type="date" name="data" class="form-control form-control-sm" value="<?= h($_zl_ym === date('Y-m') ? date('Y-m-d') : $_zl_ym . '-01') ?>" required>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small" for="zlw-godz">Godziny <span class="text-danger">*</span></label>
        <input id="zlw-godz" type="number" name="godziny" class="form-control form-control-sm" step="0.25" min="0.25" max="24" required placeholder="np. 4">
      </div>
      <div class="col-md-6">
        <label class="form-label fw-semibold small" for="zlw-opis">Opis prac<?= $_zl_k30 ? ' <span class="text-danger">*</span> (wpis poza dziennikiem)' : '' ?></label>
        <input id="zlw-opis" type="text" name="opis" class="form-control form-control-sm" maxlength="2000" <?= $_zl_k30 ? 'required' : '' ?> placeholder="np. Przygotowanie materiałów">
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-success btn-sm w-100"><i class="bi bi-plus-lg"></i> Dodaj wpis</button>
      </div>
    </form>

    <?php if (!$_zl_wpisy): ?>
    <!-- Ręczna ewidencja miesięczna (admin): jedna liczba godzin za miesiąc -->
    <form method="post" class="row g-2 align-items-end mt-3 pt-3" style="border-top:1px dashed #E2E8F0">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="miesiac"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
      <div class="col-md-3">
        <label class="form-label fw-semibold small" for="zlm-godz">Godziny za cały miesiąc (ręcznie)</label>
        <input id="zlm-godz" type="number" name="godziny" class="form-control form-control-sm" step="0.25" min="0" max="744" value="<?= $_zl_h_zrodlo === 'karta' ? h($_zl_h_ewid) : '' ?>" placeholder="np. 40">
      </div>
      <div class="col-md-6">
        <label class="form-label fw-semibold small" for="zlm-opis">Opis</label>
        <input id="zlm-opis" type="text" name="opis" class="form-control form-control-sm" placeholder="np. Realizacja przedmiotu zlecenia">
      </div>
      <div class="col-md-3">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100"><i class="bi bi-calendar-check"></i> Zapisz miesiąc</button>
      </div>
      <div class="col-12 form-text">Ewidencja miesięczna bez wpisów dziennych; 0 godzin usuwa kartę. Gdy pojawią się wpisy dzienne, to one są źródłem.</div>
    </form>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- Przesunięcia godzin względem rozliczenia -->
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#FFF7ED;color:#EA580C"><i class="bi bi-arrow-left-right"></i></div>
      <span class="cv-section-title">Przesunięcia godzin między miesiącami</span>
      <span class="small text-muted ms-2">godziny przepracowane w jednym miesiącu, rozliczane w innym</span>
    </div>
    <?php if ($_zl_przes): ?>
    <table class="cv-table mb-2">
      <thead><tr><th>Z miesiąca</th><th>Do miesiąca</th><th class="text-end">Godziny</th><th>Powód</th><th>Kto</th><?php if (can_edit()): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($_zl_przes as $_p): $_p_lock = zl_rozl_month_locked($id, $_p['z_ym']) || zl_rozl_month_locked($id, $_p['do_ym']); ?>
        <tr>
          <td><?= h(zl_ew_ym_label($_p['z_ym'])) ?></td>
          <td><?= h(zl_ew_ym_label($_p['do_ym'])) ?></td>
          <td class="text-end fw-semibold"><?= number_format((float)$_p['godziny'], 2, ',', ' ') ?></td>
          <td class="small"><?= h($_p['powod']) ?></td>
          <td class="small text-muted"><?= h($_p['created_by_name'] ?? '—') ?><br><span style="font-size:.8em"><?= date_pl($_p['created_at']) ?></span></td>
          <?php if (can_edit()): ?>
          <td class="text-end">
            <?php if (!$_p_lock): ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Cofnąć to przesunięcie?')">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="przes_del"><input type="hidden" name="przes_id" value="<?= (int)$_p['id'] ?>"><input type="hidden" name="ym" value="<?= h($_zl_ym) ?>">
              <button type="submit" class="btn btn-xs btn-outline-danger" style="font-size:.72rem;padding:.15rem .45rem" aria-label="Cofnij przesunięcie"><i class="bi bi-x-lg"></i></button>
            </form>
            <?php else: ?><i class="bi bi-lock text-muted" title="Miesiąc zamknięty"></i><?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <div class="text-muted small mb-2">Brak przesunięć.</div>
    <?php endif; ?>
    <?php if (can_edit()): ?>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="_zl_ew" value="przes_add">
      <div class="col-md-2">
        <label class="form-label fw-semibold small" for="zlp-z">Z miesiąca</label>
        <input id="zlp-z" type="month" name="z_ym" class="form-control form-control-sm" value="<?= h($_zl_ym) ?>" required>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small" for="zlp-do">Do miesiąca</label>
        <input id="zlp-do" type="month" name="do_ym" class="form-control form-control-sm" value="<?= h($_zl_ym_next) ?>" required>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small" for="zlp-g">Godziny</label>
        <input id="zlp-g" type="number" name="godziny" class="form-control form-control-sm" step="0.25" min="0.25" required placeholder="max <?= number_format($_zl_h_rozl, 2, ',', ' ') ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label fw-semibold small" for="zlp-p">Powód <span class="text-danger">*</span></label>
        <input id="zlp-p" type="text" name="powod" class="form-control form-control-sm" required placeholder="np. rachunek za styczeń obejmie te godziny w lutym">
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-outline-primary btn-sm w-100"><i class="bi bi-arrow-left-right"></i> Przesuń</button>
      </div>
    </form>
    <?php endif; ?>
  </div>

  <!-- Statsy -->
  <div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
      <div class="border rounded p-3 text-center">
        <div class="fs-3 fw-bold text-success"><?= number_format($_ts_approved, 1, ',', ' ') ?></div>
        <div class="text-muted small">godz. zatwierdzonych</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="border rounded p-3 text-center">
        <div class="fs-3 fw-bold"><?= number_format($_ts_total_h, 1, ',', ' ') ?></div>
        <div class="text-muted small">godz. łącznie</div>
      </div>
    </div>
    <?php if ($row['liczba_godzin_planowana']): ?>
    <div class="col-6 col-md-3">
      <div class="border rounded p-3 text-center">
        <div class="fs-3 fw-bold text-primary"><?= h($row['liczba_godzin_planowana']) ?></div>
        <div class="text-muted small">godz. planowanych (umowa)</div>
      </div>
    </div>
    <?php endif; ?>
    <div class="col-6 col-md-3">
      <div class="border rounded p-3 text-center">
        <div class="fs-3 fw-bold text-secondary"><?= count($_ts_rows) ?></div>
        <div class="text-muted small">wpisów miesięcznych</div>
      </div>
    </div>
  </div>

  <?php if ($_ts_rows): ?>
  <!-- Tabela wpisów -->
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#EEF4FF;color:#2563EB"><i class="bi bi-table"></i></div>
      <span class="cv-section-title">Ewidencja godzin</span>
    </div>
    <table class="cv-table">
      <thead>
        <tr>
          <th>Miesiąc</th>
          <th class="text-end">Godziny</th>
          <th>Status</th>
          <th>Opis działań</th>
          <?php if (can_edit()): ?>
          <th>Akcja</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($_ts_rows as $_tsrow):
        $ts_class = $_tsrow['status'] === 'złożone' ? 'table-warning' :
                   ($_tsrow['status'] === 'zatwierdzone' ? 'table-success bg-opacity-25' :
                   ($_tsrow['status'] === 'odrzucone'    ? 'table-danger bg-opacity-25' : ''));
      ?>
      <tr class="<?= $ts_class ?>">
        <td class="fw-semibold small"><?= ts_month_label((int)$_tsrow['rok'], (int)$_tsrow['miesiac']) ?></td>
        <td class="text-end fw-bold"><?= number_format((float)$_tsrow['godziny'], 1, ',', ' ') ?> h</td>
        <td><?= ts_badge($_tsrow['status']) ?></td>
        <td class="text-muted small">
          <?= $_tsrow['opis'] ? h(mb_strimwidth($_tsrow['opis'], 0, 80, '…')) : '—' ?>
          <?php if ($_tsrow['status'] === 'odrzucone' && $_tsrow['uwagi_admin']): ?>
          <div class="text-danger small"><i class="bi bi-x-circle"></i> <?= h($_tsrow['uwagi_admin']) ?></div>
          <?php endif; ?>
        </td>
        <?php if (can_edit()): ?>
        <td>
          <?php if ($_tsrow['status'] === 'złożone'): ?>
          <div class="d-flex gap-1">
            <form method="post" class="d-inline">
              <input type="hidden" name="_csrf"       value="<?= csrf_token() ?>">
              <input type="hidden" name="_ts_approve" value="1">
              <input type="hidden" name="ts_id"       value="<?= (int)$_tsrow['id'] ?>">
              <button type="submit" class="btn btn-xs btn-success" style="font-size:.72rem;padding:.2rem .55rem">
                <i class="bi bi-check-lg"></i> Zatwierdź
              </button>
            </form>
            <button type="button" class="btn btn-xs btn-outline-danger"
                    style="font-size:.72rem;padding:.2rem .5rem"
                    onclick="document.getElementById('ts-reject-<?= (int)$_tsrow['id'] ?>').classList.toggle('d-none')">
              <i class="bi bi-x-lg"></i>
            </button>
          </div>
          <div id="ts-reject-<?= (int)$_tsrow['id'] ?>" class="d-none mt-1">
            <form method="post">
              <input type="hidden" name="_csrf"      value="<?= csrf_token() ?>">
              <input type="hidden" name="_ts_reject" value="1">
              <input type="hidden" name="ts_id"      value="<?= (int)$_tsrow['id'] ?>">
              <div class="input-group input-group-sm">
                <input name="uwagi_admin" class="form-control" placeholder="Powód (opcjonalnie)">
                <button type="submit" class="btn btn-danger">Odrzuć</button>
              </div>
            </form>
          </div>
          <?php endif; ?>
          <?php if ($_tsrow['status'] !== 'odrzucone'):
            $_ts_ym = sprintf('%04d-%02d', (int)$_tsrow['rok'], (int)$_tsrow['miesiac']);
            $_ts_pf = rachunek_dane_prefill($row, $_zl_ledger ?? null, $_ts_ym, number_format((float)$_tsrow['godziny'], 2, ',', '')); ?>
          <button type="button" class="btn btn-xs btn-outline-primary mt-1"
                  style="font-size:.72rem;padding:.2rem .55rem"
                  data-prefill="<?= h(json_encode($_ts_pf, JSON_UNESCAPED_UNICODE)) ?>"
                  onclick="cvhOpenRozliczenie({prefill: JSON.parse(this.dataset.prefill)})"
                  aria-label="Dane do rachunku za <?= h(ts_month_label((int)$_tsrow['rok'], (int)$_tsrow['miesiac'])) ?> — wiadomość do księgowego">
            <i class="bi bi-envelope-paper me-1" aria-hidden="true"></i>Dane do rachunku
          </button>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
      <?php
      $ts_zatw = array_filter($_ts_rows, fn($r) => $r['status'] === 'zatwierdzone');
      if (count($ts_zatw) > 1): ?>
      <tfoot style="border-top:1px solid #E2E8F0">
        <tr>
          <td class="fw-bold" style="padding:.55rem 0">Razem zatwierdzonych</td>
          <td class="text-end text-success fw-bold" style="padding:.55rem 0"><?= number_format($_ts_approved, 1, ',', ' ') ?> h</td>
          <td colspan="<?= can_edit() ? 3 : 2 ?>"></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if (can_edit()): ?>
  <!-- Formularz dodania wpisu -->
  <div class="cv-section">
    <div class="cv-section-head">
      <div class="cv-section-icon" style="background:#F0FDF4;color:#16A34A"><i class="bi bi-plus-circle"></i></div>
      <span class="cv-section-title">Dodaj wpis godzin</span>
    </div>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="_csrf"   value="<?= csrf_token() ?>">
      <input type="hidden" name="_ts_add" value="1">
      <div class="col-md-2">
        <label class="form-label fw-semibold small">Rok</label>
        <input type="number" name="ts_rok" class="form-control form-control-sm"
               value="<?= date('Y') ?>" min="2020" max="<?= date('Y') + 1 ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small">Miesiąc</label>
        <select name="ts_miesiac" class="form-select form-select-sm">
          <?php foreach (MIESIAC_PL as $mn => $ml): ?>
          <option value="<?= $mn ?>" <?= $mn == date('n') ? 'selected' : '' ?>><?= $ml ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small">Godziny <span class="text-danger">*</span></label>
        <input type="number" name="ts_godziny" class="form-control form-control-sm"
               min="0.5" max="744" step="0.5" required placeholder="np. 40">
      </div>
      <div class="col-md-2">
        <label class="form-label fw-semibold small">Status</label>
        <select name="ts_status" class="form-select form-select-sm">
          <option value="złożone">Złożone</option>
          <option value="zatwierdzone">Zatwierdzone</option>
          <option value="szkic">Szkic</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label fw-semibold small">Opis działań</label>
        <input type="text" name="ts_opis" class="form-control form-control-sm" placeholder="np. Realizacja przedmiotu zlecenia">
      </div>
      <div class="col-md-1">
        <button type="submit" class="btn btn-success btn-sm w-100">
          <i class="bi bi-plus-lg"></i>
        </button>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <?php if (!$_ts_rows && !can_edit()): ?>
  <div class="text-center py-4 text-muted">
    <i class="bi bi-clock" style="font-size:2rem;opacity:.3"></i>
    <div class="mt-2">Brak wpisów ewidencji godzin dla tej umowy.</div>
  </div>
  <?php endif; ?>

</div><!-- /tab-godziny -->

<!-- ══ TAB: Wiadomości ════════════════════════════════════════════════════════ -->
<div class="tab-pane fade<?php if($_tab==='messages') echo ' show active'; ?>" id="tab-messages" role="tabpanel">
  <a id="tab-messages-anchor"></a>
  <?php
    $u = current_user();
    $msg_ctx_type      = 'contract';
    $msg_ctx_id        = $id;
    $msg_contract_type = $TYPE;
    $msg_viewer        = can_edit() ? 'admin' : 'user';
    $msg_viewer_name   = $u['name'];
    $msg_viewer_id     = (int)$u['id'];
    $msg_post_url      = APP_URL . "/contracts/{$TYPE}/view.php?id={$id}";
    include dirname(dirname(__DIR__)) . '/includes/messages_widget.php';
  ?>
</div><!-- /tab-messages -->

</div><!-- /tab-content -->


</div><!-- /cv-tabs-layout -->

<script>
(function () {
  function zlLoadLists(wsId) {
    var sel = document.getElementById('listSelectZl');
    if (!sel) return;
    sel.innerHTML = '<option value="">— ładowanie… —</option>';
    if (!wsId) { sel.innerHTML = '<option value="">— najpierw wybierz obszar —</option>'; return; }
    fetch(<?= json_encode(APP_URL) ?> + '/tasks/api/lists.php?ws=' + encodeURIComponent(wsId))
      .then(function(r){ return r.json(); })
      .then(function(data){
        sel.innerHTML = '<option value="">— wybierz kolumnę —</option>';
        (data.lists || []).forEach(function(l){
          sel.innerHTML += '<option value="' + l.id + '">' + l.name + '</option>';
        });
      })
      .catch(function(){ sel.innerHTML = '<option value="">Błąd ładowania</option>'; });
  }
  window.zlLoadLists = zlLoadLists;
})();
</script>

<?php if (can_edit()):
  $_dyd_users = db_all("SELECT id, name, email FROM users WHERE is_active = 1 ORDER BY name COLLATE NOCASE"); ?>
<!-- ═══ MODAL — udostępnienie umowy dydaktyce (dane + kod IKA) ═══ -->
<div class="modal fade" id="zlDydModal" tabindex="-1" aria-labelledby="zlDydModalH" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <div class="modal-header">
        <h2 class="modal-title h5" id="zlDydModalH"><i class="bi bi-mortarboard me-2"></i>Udostępnij umowę dydaktyce</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted">Prowadzący zobaczy umowę w panelu dydaktyka, a godziny z podpisanych protokołów będą mogły trafiać do jej e-ewidencji.
          Sprawdź i uzupełnij dane, potem potwierdź <strong>kodem IKA</strong>.</p>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="zlDydInstr">Konto prowadzącego w e-dzienniku <span class="text-danger">*</span></label>
          <select class="form-select" id="zlDydInstr" name="ti_instructor_user_id" required>
            <option value="">— wybierz konto —</option>
            <?php foreach ($_dyd_users as $_u): ?>
            <option value="<?= (int)$_u['id'] ?>" <?= $_dyd_guess && (int)$_dyd_guess['id'] === (int)$_u['id'] ? 'selected' : '' ?>><?= h($_u['name'] . ($_u['email'] ? ' (' . $_u['email'] . ')' : '')) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (!$_dyd_instr && $_dyd_guess): ?><div class="form-text">Podpowiedź po adresie e-mail z umowy — sprawdź.</div><?php endif; ?>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="zlDydMail">E-mail zleceniobiorcy</label>
          <input class="form-control" type="email" id="zlDydMail" name="email" value="<?= h((string)($row['email'] ?? '')) ?>" autocomplete="off">
          <div class="form-text">Po nim panel dydaktyka rozpoznaje umowę prowadzącego — zmień, jeśli jest nieaktualny.</div>
        </div>
        <div class="mb-1">
          <label class="form-label fw-semibold" for="zlDydIka">Kod IKA <span class="text-danger">*</span></label>
          <input class="form-control" type="password" id="zlDydIka" name="ika" required autocomplete="off" inputmode="numeric" placeholder="Twój kod IKA">
        </div>
      </div>
      <div class="modal-footer">
        <?php if (!empty($row['dydaktyka_udostepnij'])): ?>
        <button type="submit" name="_zl_dyd_share" value="off" class="btn btn-outline-danger me-auto" formnovalidate
                onclick="var i=document.getElementById('zlDydIka'); if(!i.value){i.focus(); return false;}">Wyłącz udostępnienie</button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" name="_zl_dyd_share" value="on" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i><?= !empty($row['dydaktyka_udostepnij']) ? 'Zapisz' : 'Udostępnij' ?></button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php include dirname(dirname(__DIR__)) . '/includes/footer.php'; ?>
