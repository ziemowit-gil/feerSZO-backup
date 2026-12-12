<?php
/**
 * _tab_kursy.php — Zarządzanie kursami TI (Kierownik).
 * CRUD kursów: lista, szybkie tworzenie, toggle aktywności, link do pełnej edycji,
 * „Wyłącz i usuń grupę" (soft: is_active=0 + status=cancelled — odwracalne
 * przyciskiem Aktywuj). Tylko dyd_is_staff() — kierownik nie potrzebuje admina SZO.
 */
$ku_can_write = dyd_is_staff();
ti_course_close_migrate();   // kolumny closed_* przed k30_ti_courses()
$ku_can_del   = $ku_can_write;

// ── Obsługa POST ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ku_can_write) {
    dyd_token_check();
    $ku_op = $_POST['_op'] ?? '';

    // Tworzenie kursu — pełny zestaw pól jak w dawnym module admina (?new=1)
    if ($ku_op === 'create_course') {
        $name = trim($_POST['name'] ?? '');
        if ($name) {
            $gc = trim($_POST['group_code'] ?? '');
            $ku_oneoff      = isset($_POST['is_oneoff']) ? 1 : 0;
            $ku_oneoff_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($_POST['oneoff_date'] ?? ''))
                ? trim($_POST['oneoff_date']) : null;
            $data = [
                'is_oneoff'           => $ku_oneoff,
                'oneoff_date'         => $ku_oneoff ? $ku_oneoff_date : null,
                'name'                => $name,
                'display_name'        => mb_substr(trim($_POST['display_name'] ?? ''), 0, 160),
                'description'         => trim($_POST['description'] ?? ''),
                'instructor_id'       => ((int)($_POST['instructor_id'] ?? 0)) ?: null,
                'location'            => trim($_POST['location'] ?? '') === '__custom__'
                                          ? trim($_POST['location_custom'] ?? '')
                                          : trim($_POST['location'] ?? ''),
                'default_meeting_url' => isset($_POST['is_online']) ? trim($_POST['default_meeting_url'] ?? '') : '',
                'is_active'           => 1,
                'track_attendance'    => isset($_POST['track_attendance']) ? 1 : 0,
                'is_subgroup'         => isset($_POST['is_subgroup']) ? 1 : 0,
                'is_online'           => isset($_POST['is_online']) ? 1 : 0,
                'no_invoice'          => isset($_POST['no_invoice']) ? 1 : 0,
                // „Tylko godziny” (bez naliczania kwot) od wskazanego miesiąca; puste = wyłączone
                'hours_only_from'     => !isset($_POST['hours_only']) ? ''
                                       : (preg_match('/^\d{4}-\d{2}$/', trim((string)($_POST['hours_only_from'] ?? ''))) ? trim((string)$_POST['hours_only_from']) : date('Y-m')),
                'wup_exclude'         => isset($_POST['wup_exclude']) ? 1 : 0,
                'billing_model'       => in_array((int)($_POST['billing_model'] ?? 2), [1,2,3], true) ? (int)$_POST['billing_model'] : 2,
                'billing_amount'      => max(0, (float)str_replace(',', '.', (string)($_POST['billing_amount'] ?? '0'))),
                // Konto z listy rozwijanej rachunków organizacji — przyjmujemy tylko
                // numer z listy ('' = domyślne konto dla TI z ustawień)
                'pay_account'         => (function () {
                    $sel = preg_replace('/\s+/', '', trim((string)($_POST['pay_account'] ?? '')));
                    if ($sel === '') return '';
                    $raw = org_setting('org_rachunki_bankowe');
                    foreach (($raw ? (json_decode($raw, true) ?: []) : []) as $a) {
                        $n = preg_replace('/\D/', '', (string)($a['nrb'] ?? ''));
                        if ($n !== '' && ($sel === 'PL' . $n || $sel === $n)) {
                            return strlen($n) === 26 ? implode(' ', str_split('PL' . $n, 4)) : (string)$a['nrb'];
                        }
                    }
                    return '';
                })(),
                'pay_title'           => trim($_POST['pay_title'] ?? ''),
                'pay_due_days'        => ((int)($_POST['pay_due_days'] ?? 0)) ?: null,
                'lesson_payout_bb'    => max(0, (float)str_replace(',', '.', (string)($_POST['lesson_payout_bb'] ?? '0'))),
                'subject_type_id'     => ((int)($_POST['subject_type_id'] ?? 0)) ?: null,
                'class_type'          => in_array($_POST['class_type'] ?? '', ['individual','group','hybrid'], true) ? $_POST['class_type'] : 'individual',
                // Sesja panelu dydaktyka: current_user() jest tu puste — tożsamość z dyd_require()
                'created_by'          => $uid ?? null,
                'created_at'          => date('Y-m-d H:i:s'),
                'group_code'          => preg_match('/^\d{5}$/', $gc) ? $gc : k30_ti_generate_group_code(),
            ];
            $new_id = db_insert('k30_ti_courses', $data);

            // Kurs jednorazowy = wpis w sekcji Działania (Strategia, tabela actions):
            // szkolenie z terminem realizacji, formą i miejscem przepisanymi z kursu.
            $ku_action_note = '';
            if ($ku_oneoff) {
                try {
                    require_once dirname(dirname(dirname(__DIR__))) . '/includes/grants.php';
                    $ku_action_id = db_insert('actions', [
                        'nazwa'            => $data['display_name'] !== '' ? $data['display_name'] : $name,
                        'typ'              => 'szkolenie',
                        'opis'             => trim('Kurs jednorazowy TI — grupa ' . $name
                                              . ($data['description'] !== '' ? "\n" . $data['description'] : '')),
                        'status'           => 'planowane',
                        'koordynator_id'   => $data['instructor_id'],
                        'data_od'          => $ku_oneoff_date,
                        'data_do'          => $ku_oneoff_date,
                        'cykliczne'        => 0,
                        'lokalizacja'      => $data['location'],
                        'forma'            => $data['is_online'] ? 'online' : 'stacjonarne',
                        'link_online'      => $data['default_meeting_url'],
                        'wlasne_dzialanie' => 1,
                        'created_by'       => $uid ?? null,
                    ]);
                    db()->prepare("UPDATE k30_ti_courses SET action_id=? WHERE id=?")->execute([$ku_action_id, $new_id]);
                    $ku_action_note = ' Utworzono też działanie w Strategii (sekcja Działania).';
                } catch (\Throwable $e) {
                    $ku_action_note = ' Uwaga: nie udało się utworzyć działania w Strategii — dodaj je ręcznie.';
                }
            }
            ti_course_log($new_id, 'create', 'Utworzono grupę „' . $name . '".', $uid ?? 0, (string)($me['name'] ?? ''));
            $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Kurs utworzony. Zapisz uczestników (możesz przenieść ich z innej grupy) i uzupełnij szczegóły.' . $ku_action_note];
            header('Location: index.php?course=' . $new_id . '&tab=uczestnicy');
            exit;
        }
    }

    // Toggle aktywność kursu (lub przywrócenie — patrz komentarz przy delete_course)
    if ($ku_op === 'toggle_active') {
        $cid = (int)($_POST['course_id'] ?? 0);
        $act = (int)($_POST['active'] ?? 0);
        if ($cid) {
            $_was_cancelled = ((string)(db_one("SELECT status FROM k30_ti_courses WHERE id=?", [$cid])['status'] ?? '') === 'cancelled');
            db()->prepare("UPDATE k30_ti_courses SET is_active=?, status=? WHERE id=?")
                 ->execute([$act, $act ? 'active' : 'inactive', $cid]);
            ti_course_log($cid, $act ? ($_was_cancelled ? 'restore' : 'activate') : 'deactivate',
                '', $uid ?? 0, (string)($me['name'] ?? ''));
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : ''));
        exit;
    }

    // Wyłącz i usuń grupę — miękkie usunięcie (status=cancelled + is_active=0),
    // odwracalne: przycisk „Aktywuj kurs" w sekcji Nieaktywne przywraca status='active'.
    if ($ku_op === 'delete_course' && $ku_can_del) {
        $cid = (int)($_POST['course_id'] ?? 0);
        if ($cid) {
            db()->prepare("UPDATE k30_ti_courses SET status='cancelled', is_active=0 WHERE id=?")->execute([$cid]);
            ti_course_log($cid, 'delete', '', $uid ?? 0, (string)($me['name'] ?? ''));
            $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Grupa wyłączona i usunięta z list. Można ją przywrócić przyciskiem „Aktywuj" w sekcji Nieaktywne.'];
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : ''));
        exit;
    }

    // Archiwizacja — grupa, która NORMALNIE zakończyła działanie (nie pomyłka
    // ani rezygnacja jak przy „Wyłącz i usuń"), trzymana osobno od Nieaktywnych/
    // Anulowanych, żeby nie mieszać „zakończona zgodnie z planem" z „usunięta".
    // Pełna historia zostaje; odwracalne przyciskiem „Przywróć z archiwum".
    if ($ku_op === 'archive_course' && $ku_can_write) {
        $cid = (int)($_POST['course_id'] ?? 0);
        if ($cid) {
            db()->prepare("UPDATE k30_ti_courses SET status='archived', is_active=0 WHERE id=?")->execute([$cid]);
            ti_course_log($cid, 'archive', '', $uid ?? 0, (string)($me['name'] ?? ''));
            $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Grupa zarchiwizowana. Historia (frekwencja, rozliczenia, oceny) zostaje — można ją przywrócić przyciskiem „Przywróć z archiwum".'];
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }
    // „Zamknij i archiwizuj" — archiwizacja + blokada protokołów i wszelkich
    // modyfikacji grupy (ti_course_closed_guard() w punktach zapisu,
    // ti_protocol_require_course_open() w bibliotece protokołów).
    if ($ku_op === 'close_phase_out' && $ku_can_write) {
        $rr = ti_course_close_phase_out((int)($uid ?? 0), (string)($me['name'] ?? ''), !empty($_POST['include_future']));
        $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Zamknięto grup „Planowana do wygaszenia”: ' . $rr['closed']
            . ($rr['skipped'] ? '. Pominięto (mają przyszłe lekcje): ' . implode('; ', $rr['skipped']) : '')
            . '. Zamknięte grupy są zarchiwizowane i zablokowane — odblokowuje je „Przywróć z archiwum”.'];
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }
    // „Zamknij rok” — protokoły roku, zestawienie godzin do kierownika i prowadzącego, zamknięcie grupy (modules/tiCloseYear)
    if ($ku_op === 'close_year' && $ku_can_write) {
        $cid  = (int)($_POST['course_id'] ?? 0);
        $type = ($_POST['year_type'] ?? '') === 'kalendarzowy' ? 'kalendarzowy' : 'szkolny';
        $year = (int)($_POST['year'] ?? 0);
        if ($cid && $year >= 2000 && $year <= 2100) {
            require_once dirname(__DIR__, 3) . '/modules/tiCloseYear/logic/closeYear.php';
            $rr = TiCloseYear::run($cid, $type, $year, (int)($uid ?? 0), (string)($me['name'] ?? ''), (string)($me['email'] ?? ''), true, !empty($_POST['thanks']));
            if ($rr['error']) {
                $_SESSION['dyd_flash'] = ['type' => 'danger', 'msg' => $rr['error']];
            } else {
                $msg = 'Rok zamknięty. Zatwierdzone protokoły: ' . $rr['protocols']['approved'] . '. Zestawienie godzin wysłane do: '
                    . ($rr['sent'] ? implode(', ', $rr['sent']) : 'nikogo (brak adresów e-mail)') . '. Podziękowania: uczestnicy ' . $rr['thanks']['participants'] . ', rodzice ' . $rr['thanks']['parents'] . '. Grupa zamknięta i zarchiwizowana.';
                if ($rr['async']['lessons']) $msg .= ' Zostało zaplanowanej pracy asynchronicznej: ' . $rr['async']['lessons'] . ' zaj. Listę (Excel i PDF) dostali: '
                    . ($rr['async']['performers'] ? implode(', ', $rr['async']['performers']) : 'nikt (brak adresu prowadzącego)') . '. Informacja o trybie asynchronicznym: ' . $rr['async']['notified'] . ' adresów.';
                if ($rr['protocols']['skipped']) $msg .= ' Nie zatwierdzono: ' . implode('; ', array_slice($rr['protocols']['skipped'], 0, 5));
                $_SESSION['dyd_flash'] = ['type' => $rr['protocols']['skipped'] || !$rr['sent'] ? 'warning' : 'success', 'msg' => $msg];
            }
        } else {
            $_SESSION['dyd_flash'] = ['type' => 'warning', 'msg' => 'Wybierz rok do zamknięcia.'];
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }
    if ($ku_op === 'close_course' && $ku_can_write) {
        $cid = (int)($_POST['course_id'] ?? 0);
        if ($cid) {
            ti_course_close($cid, (int)($uid ?? 0), (string)($me['name'] ?? ''));
            $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Grupa zamknięta i zarchiwizowana. Protokoły i modyfikacje są zablokowane — odblokowuje je tylko „Przywróć z archiwum".'];
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }
    // Masowe akcje na zaznaczonych grupach (Przegląd grup → pasek „Zaznaczone”)
    if ($ku_op === 'bulk_groups' && $ku_can_write) {
        $act  = (string)($_POST['bulk_action'] ?? '');
        $ids  = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        $who  = (string)($me['name'] ?? '');
        $note = mb_substr(trim((string)($_POST['bulk_note'] ?? '')), 0, 500);
        $back = 'Location: index.php?tab=grupy&f=all' . (($_POST['v'] ?? '') === 'tabela' ? '&v=tabela' : '');
        if (!$ids) { $_SESSION['dyd_flash'] = ['type' => 'warning', 'msg' => 'Nie zaznaczono żadnej grupy.']; header($back); exit; }
        if (in_array($act, ['plan_out', 'plan_launch'], true) && $note === '') {
            $_SESSION['dyd_flash'] = ['type' => 'warning', 'msg' => 'Podaj uzasadnienie — status planowania grupy go wymaga.']; header($back); exit;
        }
        if ($act === 'close_year') {
            $cyType = ($_POST['year_type'] ?? '') === 'kalendarzowy' ? 'kalendarzowy' : 'szkolny';
            $cyYear = (int)($_POST['year'] ?? 0);
            if ($cyYear < 2000 || $cyYear > 2100) { $_SESSION['dyd_flash'] = ['type' => 'warning', 'msg' => 'Wybierz rok do zamknięcia.']; header($back); exit; }
            require_once dirname(__DIR__, 3) . '/modules/tiCloseYear/logic/closeYear.php';
            @set_time_limit(600);
            $rr = TiCloseYear::runMany($ids, $cyType, $cyYear, (int)($uid ?? 0), $who, (string)($me['email'] ?? ''), !empty($_POST['thanks']));
            $prot = array_sum(array_map(fn($d) => $d['protocols']['approved'], $rr['done']));
            $bad  = [];
            foreach ($rr['done'] as $d) if ($d['protocols']['skipped']) $bad[] = $d['name'] . ': ' . implode('; ', $d['protocols']['skipped']);
            $asy  = array_sum(array_map(fn($d) => $d['async']['lessons'], $rr['done']));
            $thx  = array_sum(array_map(fn($d) => $d['thanks']['participants'], $rr['done'])) . '/' . array_sum(array_map(fn($d) => $d['thanks']['parents'], $rr['done']));
            $msg = 'Zamknięto rok dla grup: ' . count($rr['done']) . '. Zatwierdzone protokoły: ' . $prot . '. Podziękowania (uczestnicy/rodzice): ' . $thx . '. '
                . ($rr['sent'] ? 'Zbiorcze zestawienie wysłane na Twój adres, prowadzący dostali zestawienia swoich grup.' : 'Nie wysłano zbiorczego zestawienia (brak Twojego adresu e-mail).')
                . ($asy ? ' Zaplanowana praca asynchroniczna do zrobienia: ' . $asy . ' zaj. (listy wysłane prowadzącym, uczestnicy dostali informację o trybie asynchronicznym).' : '')
                . ($rr['skipped'] ? ' Pominięto: ' . implode('; ', $rr['skipped']) . '.' : '')
                . ($bad ? ' Nie zatwierdzono protokołów: ' . implode(' | ', array_slice($bad, 0, 5)) : '');
            $_SESSION['dyd_flash'] = ['type' => ($rr['skipped'] || $bad || !$rr['sent']) ? 'warning' : 'success', 'msg' => $msg];
            header($back); exit;
        }
        $n = 0; $skipped = [];
        foreach ($ids as $cid) {
            $g = db_one("SELECT id, name, status, is_active, closed_at,
                                (SELECT COUNT(*) FROM k30_ti_sessions s WHERE s.course_id=c.id AND s.lesson_date>=date('now') AND s.status!='cancelled') AS fut
                           FROM k30_ti_courses c WHERE id=?", [$cid]);
            if (!$g) continue;
            switch ($act) {
                case 'close':        // archiwizacja + blokada (jak „Zamknij i archiwizuj”)
                    if (!empty($g['closed_at'])) { $skipped[] = $g['name'] . ' (już zamknięta)'; continue 2; }
                    if ((int)$g['fut'] > 0 && empty($_POST['include_future'])) { $skipped[] = $g['name'] . ' (' . (int)$g['fut'] . ' przyszłych lekcji)'; continue 2; }
                    ti_course_close($cid, (int)($uid ?? 0), $who);
                    break;
                case 'plan_out':
                case 'plan_launch':
                    db()->prepare("UPDATE k30_ti_courses SET plan_status=?, plan_note=? WHERE id=?")->execute([$act === 'plan_out' ? 'to_phase_out' : 'to_launch', $note, $cid]);
                    ti_course_log($cid, 'update', 'Status planowania: ' . ($act === 'plan_out' ? 'Planowana do wygaszenia' : 'Planowana do uruchomienia') . ' — ' . $note, $uid ?? 0, $who);
                    break;
                case 'plan_clear':
                    db()->prepare("UPDATE k30_ti_courses SET plan_status='', plan_note='' WHERE id=?")->execute([$cid]);
                    ti_course_log($cid, 'update', 'Usunięto status planowania', $uid ?? 0, $who);
                    break;
                case 'deactivate':
                    if (!empty($g['closed_at'])) { $skipped[] = $g['name'] . ' (zamknięta)'; continue 2; }
                    db()->prepare("UPDATE k30_ti_courses SET is_active=0 WHERE id=?")->execute([$cid]);
                    ti_course_log($cid, 'deactivate', '', $uid ?? 0, $who);
                    break;
                case 'activate':
                    if (!empty($g['closed_at']) || in_array((string)$g['status'], ['archived', 'cancelled'], true)) { $skipped[] = $g['name'] . ' (w archiwum — użyj „Przywróć”)'; continue 2; }
                    db()->prepare("UPDATE k30_ti_courses SET is_active=1 WHERE id=?")->execute([$cid]);
                    ti_course_log($cid, 'activate', '', $uid ?? 0, $who);
                    break;
                case 'restore':
                    ti_course_reopen($cid);
                    db()->prepare("UPDATE k30_ti_courses SET status='active', is_active=1 WHERE id=?")->execute([$cid]);
                    ti_course_log($cid, 'restore', '', $uid ?? 0, $who);
                    break;
                default:
                    $_SESSION['dyd_flash'] = ['type' => 'warning', 'msg' => 'Wybierz akcję.']; header($back); exit;
            }
            if (function_exists('audit_log')) audit_log('ti.course_bulk_' . $act, ['course_id' => $cid, 'name' => $g['name'], 'by' => $who], ($uid ?? 0) ?: null);
            $n++;
        }
        $labels = ['close' => 'Zamknięto i zarchiwizowano', 'plan_out' => 'Oznaczono do wygaszenia', 'plan_launch' => 'Oznaczono do uruchomienia',
                   'plan_clear' => 'Usunięto oznaczenie planu', 'deactivate' => 'Dezaktywowano', 'activate' => 'Aktywowano', 'restore' => 'Przywrócono'];
        $_SESSION['dyd_flash'] = ['type' => $n ? 'success' : 'warning', 'msg' => ($labels[$act] ?? 'Wykonano') . ' grup: ' . $n . ($skipped ? '. Pominięto: ' . implode('; ', $skipped) : '') . '.'];
        header($back); exit;
    }
    // Masowe przywracanie nieaktywnych / zarchiwizowanych / usuniętych (anulowanych) grup
    if ($ku_op === 'restore_groups' && $ku_can_write) {
        $n = 0;
        foreach (array_filter(array_map('intval', (array)($_POST['ids'] ?? []))) as $cid) {
            $g = db_one("SELECT id, status, is_active FROM k30_ti_courses WHERE id=?", [$cid]);
            if (!$g) continue;
            ti_course_reopen($cid);
            db()->prepare("UPDATE k30_ti_courses SET status='active', is_active=1 WHERE id=?")->execute([$cid]);
            ti_course_log($cid, 'restore', '', $uid ?? 0, (string)($me['name'] ?? ''));
            $n++;
        }
        $_SESSION['dyd_flash'] = ['type' => $n ? 'success' : 'warning', 'msg' => $n ? "Przywrócono grup: {$n} (aktywne, odblokowane)." : 'Nie zaznaczono żadnej grupy.'];
        header('Location: index.php?tab=grupy&f=all'); exit;
    }
    if ($ku_op === 'unarchive_course' && $ku_can_write) {
        $cid = (int)($_POST['course_id'] ?? 0);
        if ($cid) {
            ti_course_reopen($cid);
            db()->prepare("UPDATE k30_ti_courses SET status='active', is_active=1 WHERE id=?")->execute([$cid]);
            ti_course_log($cid, 'restore', '', $uid ?? 0, (string)($me['name'] ?? ''));
            $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Grupa przywrócona z archiwum.'];
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }
    // Dziennik zamkniętej grupy → EZD jeszcze raz (modules/ti_edziennik/logic/closeArchive.php).
    // Parametr ezd_course (nie course_id): strażnik zamkniętych grup blokuje POST z course_id, a to tylko odczyt grupy.
    if ($ku_op === 'close_ezd_resend' && $ku_can_write) {
        $cid = (int)($_POST['ezd_course'] ?? 0);
        require_once dirname(__DIR__, 3) . '/modules/ti_edziennik/logic/closeArchive.php';
        $g = $cid ? db_one("SELECT id, closed_at FROM k30_ti_courses WHERE id=?", [$cid]) : null;
        $sid = ($g && !empty($g['closed_at'])) ? tiCloseArchiveRegister($cid, (int)($uid ?? 0)) : null;
        $_SESSION['dyd_flash'] = $sid
            ? ['type' => 'success', 'msg' => 'Dziennik zajęć wysłany do EZD (koszulka #' . $sid . ').']
            : ['type' => 'warning', 'msg' => 'Nie wysłano dziennika do EZD — grupa nie jest zamknięta albo EZD / automatyczne przekazywanie protokołów jest wyłączone.'];
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }

    // Trwałe usunięcie — TYLKO dla grup już wyłączonych (status=cancelled) i BEZ
    // jakiejkolwiek historii (ani jednej lekcji, ani jednego zapisu — choćby
    // nieaktywnego). Do porządkowania grup założonych przez pomyłkę; „Wyłącz i
    // usuń" (odwracalne) zostaje jedyną opcją dla grup, które faktycznie działały.
    // k30_ti_course_log kasuje się kaskadowo z grupą (ON DELETE CASCADE), więc
    // ślad tej operacji trafia do admin_audit_log zamiast tam — inaczej zniknąłby
    // razem z usuniętą grupą.
    if ($ku_op === 'hard_delete_course' && $ku_can_del) {
        $cid = (int)($_POST['course_id'] ?? 0);
        $c   = $cid ? db_one("SELECT name, status FROM k30_ti_courses WHERE id=?", [$cid]) : null;
        if (!$c) {
            $_SESSION['dyd_flash'] = ['type'=>'danger','msg'=>'Nie znaleziono grupy.'];
        } elseif (($c['status'] ?? '') !== 'cancelled') {
            $_SESSION['dyd_flash'] = ['type'=>'danger','msg'=>'Trwałe usunięcie tylko dla grup już wyłączonych — najpierw użyj „Wyłącz i usuń grupę".'];
        } else {
            $n_sessions = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_sessions WHERE course_id=?", [$cid])['n'] ?? 0);
            $n_enroll   = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_enrollments WHERE course_id=?", [$cid])['n'] ?? 0);
            if ($n_sessions > 0 || $n_enroll > 0) {
                $_SESSION['dyd_flash'] = ['type'=>'danger','msg'=>'Nie można trwale usunąć — grupa ma lekcje lub zapisy (choćby historyczne). Zostaw ją wyłączoną zamiast usuwać na zawsze.'];
            } else {
                try {
                    require_once dirname(dirname(dirname(__DIR__))) . '/includes/admin_audit.php';
                    admin_audit_migrate();
                    db()->prepare(
                        "INSERT INTO admin_audit_log (user_id,user_name,action,module,target_id,target_label,details)
                         VALUES (?,?,?,?,?,?,?)"
                    )->execute([$uid ?? 0, (string)($me['name'] ?? ''), 'ti_course_hard_delete', 'ti', $cid, (string)$c['name'], 'Trwałe usunięcie grupy z panelu kierownika (bez lekcji i zapisów)']);
                    db()->prepare("DELETE FROM k30_ti_courses WHERE id=?")->execute([$cid]);
                    $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Grupa usunięta na zawsze.'];
                } catch (\Throwable $e) {
                    $_SESSION['dyd_flash'] = ['type'=>'danger','msg'=>'Nie udało się usunąć — grupa ma inne powiązane dane.'];
                }
            }
        }
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }

    // Trwałe usunięcie WSZYSTKICH kwalifikujących się grup naraz (masowe
    // porządkowanie) — ta sama kwalifikacja co hard_delete_course pojedynczo:
    // status=cancelled i zero lekcji/zapisów. Każda usunięta grupa dostaje
    // własny wpis w admin_audit_log (z tych samych powodów co wyżej).
    if ($ku_op === 'hard_delete_all_eligible' && $ku_can_del) {
        $_cand = db_all("SELECT id, name FROM k30_ti_courses WHERE status='cancelled'");
        $_deleted = 0;
        require_once dirname(dirname(dirname(__DIR__))) . '/includes/admin_audit.php';
        admin_audit_migrate();
        foreach ($_cand as $_c) {
            $_cid = (int)$_c['id'];
            $_ns = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_sessions WHERE course_id=?", [$_cid])['n'] ?? 0);
            $_ne = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_enrollments WHERE course_id=?", [$_cid])['n'] ?? 0);
            if ($_ns > 0 || $_ne > 0) continue;
            try {
                db()->prepare(
                    "INSERT INTO admin_audit_log (user_id,user_name,action,module,target_id,target_label,details)
                     VALUES (?,?,?,?,?,?,?)"
                )->execute([$uid ?? 0, (string)($me['name'] ?? ''), 'ti_course_hard_delete', 'ti', $_cid, (string)$_c['name'], 'Trwałe usunięcie grupy — masowe porządkowanie z panelu kierownika (bez lekcji i zapisów)']);
                db()->prepare("DELETE FROM k30_ti_courses WHERE id=?")->execute([$_cid]);
                $_deleted++;
            } catch (\Throwable $e) {}
        }
        $_SESSION['dyd_flash'] = $_deleted > 0
            ? ['type'=>'success','msg'=>"Usunięto na zawsze {$_deleted} grup(ę/y) bez lekcji i zapisów."]
            : ['type'=>'info','msg'=>'Brak grup kwalifikujących się do trwałego usunięcia (bez lekcji i zapisów).'];
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : '')); exit;
    }

    // Przenieś przyszłe zajęcia i/lub stały link do zajęć online do innej grupy —
    // np. przy wygaszaniu grupy (plan_status=to_phase_out) na rzecz jej kontynuacji.
    // Historia (odbyte lekcje, frekwencja) zostaje przy grupie źródłowej — sesje
    // przenosimy tylko status='planned' i lesson_date >= dziś. Link jest PRZENOSZONY,
    // nie kopiowany: grupa źródłowa traci go, żeby nie było dwóch grup z tym samym
    // stałym linkiem/zoom_meeting_id naraz.
    if ($ku_op === 'move_group_assets' && $ku_can_write) {
        $mv_from_id  = (int)($_POST['from_course_id'] ?? 0);
        $mv_to_id    = (int)($_POST['to_course_id'] ?? 0);
        $mv_sessions = isset($_POST['move_sessions']);
        $mv_link     = isset($_POST['move_link']);

        $mv_from = $mv_from_id ? db_one("SELECT * FROM k30_ti_courses WHERE id=?", [$mv_from_id]) : null;
        $mv_to   = $mv_to_id   ? db_one("SELECT * FROM k30_ti_courses WHERE id=?", [$mv_to_id])   : null;
        $mv_to_ok = $mv_to && !empty($mv_to['is_active']) && ($mv_to['status'] ?? '') !== 'cancelled';

        if (!$mv_from || !$mv_to_ok || $mv_from_id === $mv_to_id || (!$mv_sessions && !$mv_link)) {
            $_SESSION['dyd_flash'] = ['type'=>'danger','msg'=>'Nie udało się przenieść — wybierz aktywną grupę docelową (inną niż źródłowa) i co najmniej jedną rzecz do przeniesienia.'];
            header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : ''));
            exit;
        }

        $mv_parts = [];
        if ($mv_sessions) {
            $mv_stmt = db()->prepare(
                "UPDATE k30_ti_sessions SET course_id=? WHERE course_id=? AND status='planned' AND lesson_date >= date('now')"
            );
            $mv_stmt->execute([$mv_to_id, $mv_from_id]);
            $mv_n = $mv_stmt->rowCount();
            $mv_parts[] = $mv_n . ' ' . ($mv_n === 1 ? 'zajęcia' : 'zajęć');
        }
        if ($mv_link) {
            db()->prepare("UPDATE k30_ti_courses SET default_meeting_url=?, zoom_meeting_id=?, zoom_host_email=? WHERE id=?")
                ->execute([$mv_from['default_meeting_url'] ?? '', $mv_from['zoom_meeting_id'] ?? '', $mv_from['zoom_host_email'] ?? '', $mv_to_id]);
            db()->prepare("UPDATE k30_ti_courses SET default_meeting_url='', zoom_meeting_id='', zoom_host_email='' WHERE id=?")
                ->execute([$mv_from_id]);
            $mv_parts[] = 'stały link do zajęć online';
        }

        $mv_summary = implode(', ', $mv_parts);
        ti_course_log($mv_from_id, 'transfer_out', 'Do „' . $mv_to['name'] . '": ' . $mv_summary . '.', $uid ?? 0, (string)($me['name'] ?? ''));
        ti_course_log($mv_to_id,   'transfer_in',  'Z „' . $mv_from['name'] . '": ' . $mv_summary . '.', $uid ?? 0, (string)($me['name'] ?? ''));
        $_SESSION['dyd_flash'] = ['type'=>'success','msg'=>'Przeniesiono do grupy „' . $mv_to['name'] . '": ' . $mv_summary . '.'];
        header('Location: index.php?tab=kursy' . (($_GET['v'] ?? '') === 'karty' ? '&v=karty' : ''));
        exit;
    }
}

// ── Dane ─────────────────────────────────────────────────────────────────────
$ku_all      = k30_ti_courses(false, true);  // wszystkie, w tym nieaktywne i anulowane (Przywróć)
$ku_active   = array_filter($ku_all, fn($c) => !empty($c['is_active']) && !in_array($c['status']??'', ['cancelled','archived'], true));
$ku_archived = array_filter($ku_all, fn($c) => ($c['status']??'') === 'archived');
$ku_inactive = array_filter($ku_all, fn($c) => (empty($c['is_active']) || ($c['status']??'')==='cancelled') && ($c['status']??'') !== 'archived');
$ku_instrs   = k30_ti_instructors();
$ku_subjects = k30_ti_subject_types(true);

// Kwalifikacja do trwałego usunięcia (tylko anulowane, bez lekcji/zapisów) —
// liczone raz dla wszystkich anulowanych naraz, żeby nie mnożyć zapytań w pętli karty/wiersza.
$ku_cancelled_ids = array_column(array_filter($ku_inactive, fn($c) => ($c['status']??'')==='cancelled'), 'id');
$ku_hard_del_ok = [];
foreach ($ku_cancelled_ids as $_cid) {
    $_ns = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_sessions WHERE course_id=?", [$_cid])['n'] ?? 0);
    $_ne = (int)(db_one("SELECT COUNT(*) n FROM k30_ti_enrollments WHERE course_id=?", [$_cid])['n'] ?? 0);
    $ku_hard_del_ok[(int)$_cid] = ($_ns === 0 && $_ne === 0);
}
$ku_hard_del_eligible_ids = array_keys(array_filter($ku_hard_del_ok));

$ku_show_new = isset($_GET['new_course']);
// Widok listy: karty (domyślny) / tabela — przełącznik w pasku narzędzi
$ku_view = ($_GET['v'] ?? 'tabela') === 'karty' ? 'karty' : 'tabela';  // domyślnie tabela

$ku_flash = $_SESSION['dyd_flash'] ?? null;
unset($_SESSION['dyd_flash']);
?>

<section aria-label="Wykaz kursów i zajęć" class="dyd-ku-wrap<?= $ku_view === 'tabela' ? ' dyd-ku-wrap--wide' : '' ?>">
<style>
.dyd-ku-wrap { padding: 1.1rem 0 2.5rem; max-width: 960px; }
/* Widok tabeli: pełna szerokość + przyciski akcji z podpisami */
.dyd-ku-wrap--wide { max-width: none; }
.dyd-ku-acts-td { min-width: 340px; }
.dyd-ku-acts { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .3rem; }
.dyd-ku-acts form { margin: 0; }
.dyd-ku-filters { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .6rem .8rem; margin-bottom: .8rem; }
.dyd-ku-filters .form-select { min-width: 140px; }
.dyd-ku-acts .btn { display: inline-flex; align-items: center; gap: .3rem; font-size: .74rem; white-space: nowrap; }

.dyd-p-banner {
  display: flex; align-items: flex-start; gap: .75rem;
  border-radius: 12px; padding: .75rem 1rem;
  margin-bottom: 1rem; font-size: .875rem; line-height: 1.45;
}
.dyd-p-banner.success { background: #eff6ff; color: #1e3a5f; border: 1px solid #bfdbfe; }
[data-bs-theme="dark"] .dyd-p-banner.success { background: #0c1f3a; color: #93c5fd; border-color: #1d4ed8; }

/* Pasek narzędzi */
.dyd-ku-toolbar {
  display: flex; align-items: center; gap: .6rem; flex-wrap: wrap;
  margin-bottom: 1rem;
}
.dyd-ku-toolbar-title { font-size: 1rem; font-weight: 700; flex: 1; }

/* Sekcja */
.dyd-ku-section-head {
  font-size: .72rem; font-weight: 700; text-transform: uppercase;
  letter-spacing: .07em; color: var(--bs-secondary-color);
  margin: 1rem 0 .5rem; padding-bottom: .25rem;
  border-bottom: 1px solid var(--bs-border-color);
}

/* Karta kursu */
.dyd-ku-card {
  display: flex; align-items: flex-start; gap: .85rem;
  padding: .85rem 1rem; background: var(--bs-body-bg);
  border: 1px solid var(--bs-border-color); border-radius: 12px;
  margin-bottom: .5rem; transition: border-color .12s, box-shadow .12s;
}
.dyd-ku-card:hover { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.1); }
.dyd-ku-card.cancelled { opacity: .5; }

.dyd-ku-icon {
  width: 38px; height: 38px; border-radius: 9px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  font-size: 1.1rem; background: rgba(37,99,235,.08); color: #2563eb;
}
[data-bs-theme="dark"] .dyd-ku-icon { background: rgba(96,165,250,.1); color: #60a5fa; }
.dyd-ku-card.inactive .dyd-ku-icon { background: rgba(100,116,139,.1); color: var(--bs-secondary-color); }

.dyd-ku-body { flex: 1; min-width: 0; }
.dyd-ku-name {
  font-weight: 700; font-size: .95rem;
  white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.dyd-ku-meta {
  display: flex; flex-wrap: wrap; gap: .25rem .7rem;
  margin-top: .25rem; font-size: .78rem; color: var(--bs-secondary-color);
}

.dyd-ku-actions { display: flex; gap: .35rem; flex-shrink: 0; align-items: flex-start; flex-wrap: wrap; }

/* Formularz nowego kursu */
.dyd-ku-new-card {
  border: 2px dashed var(--bs-primary); border-radius: 12px;
  padding: 1.1rem; margin-bottom: 1rem; background: var(--bs-body-bg);
}
.dyd-ku-new-card h6 { font-size: .88rem; font-weight: 700; margin-bottom: .9rem; color: var(--bs-primary); }

.dyd-ku-empty {
  text-align: center; padding: 2.5rem 1rem;
  color: var(--bs-secondary-color); font-size: .875rem;
}
</style>

<?php if ($ku_flash): ?>
<div class="dyd-p-banner success" role="status">
  <i class="bi bi-check-circle-fill flex-shrink-0" aria-hidden="true"></i>
  <?= h($ku_flash['msg']) ?>
</div>
<?php endif; ?>

<!-- Pasek narzędzi -->
<div class="dyd-ku-toolbar">
  <div class="dyd-ku-toolbar-title">
    <i class="bi bi-mortarboard text-primary me-2" aria-hidden="true"></i>Wykaz kursów i zajęć
    <span class="badge bg-secondary ms-1" style="font-size:.72rem"><?= count($ku_all) ?></span>
  </div>
  <div class="btn-group btn-group-sm" role="group" aria-label="Widok listy kursów">
    <a href="index.php?tab=kursy&v=karty"
       class="btn btn-<?= $ku_view==='karty'?'primary':'outline-secondary' ?>" title="Widok kart">
      <i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Karty
    </a>
    <a href="index.php?tab=kursy&v=tabela"
       class="btn btn-<?= $ku_view==='tabela'?'primary':'outline-secondary' ?>" title="Widok tabeli">
      <i class="bi bi-table me-1" aria-hidden="true"></i>Tabela
    </a>
  </div>
  <?php $ku_po = $ku_can_write ? ti_course_phase_out_count() : 0; if ($ku_po > 0): ?>
  <form method="post" class="d-inline-flex align-items-center gap-2"
        onsubmit="return confirm('Zamknąć wszystkie grupy ze statusem „Planowana do wygaszenia” (<?= $ku_po ?>)?\n\nGrupy zostaną zarchiwizowane, a protokoły i wszelkie zmiany zablokowane. Odblokowuje tylko „Przywróć z archiwum”.' + (this.include_future.checked ? '\n\nUWAGA: zamkniesz także grupy z przyszłymi lekcjami.' : ''))">
    <input type="hidden" name="_token" value="<?= dyd_token() ?>">
    <input type="hidden" name="_op" value="close_phase_out">
    <button class="btn btn-sm btn-outline-warning" title="Zamknij i zarchiwizuj grupy ze statusem planowania „Planowana do wygaszenia”">
      <i class="bi bi-lock me-1" aria-hidden="true"></i>Zamknij grupy „Planowana do wygaszenia” <span class="badge text-bg-warning"><?= $ku_po ?></span>
    </button>
    <label class="form-check small mb-0"><input type="checkbox" name="include_future" value="1" class="form-check-input"> <span class="form-check-label">także z przyszłymi lekcjami</span></label>
  </form>
  <?php endif; ?>
  <?php if ($ku_can_write): ?>
  <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#kuNewModal">
    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nowy kurs
  </button>
  <a class="btn btn-outline-primary btn-sm" href="grupaUproszczona.php" title="Krótka grupa SzK na 2–4 zajęcia: uczestnicy i terminy w jednym kroku; konwerter grup">
    <i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>Grupa uproszczona
  </a>
  <?php endif; ?>
  <a href="../index.php" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener"
     title="Pełny panel zarządzania kursami TI">
    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
  </a>
</div>

<!-- Formularz nowego kursu — popup; ?new_course=1 (deep link z Przeglądu grup) otwiera go automatycznie -->
<?php if ($ku_can_write): ?>
<div class="modal fade" id="kuNewModal" tabindex="-1" aria-labelledby="kuNewModalLbl" aria-hidden="true">
 <div class="modal-dialog modal-lg modal-dialog-scrollable">
  <div class="modal-content">
   <div class="modal-header py-2">
     <h2 class="modal-title h6 mb-0" id="kuNewModalLbl"><i class="bi bi-plus-circle me-2 text-primary" aria-hidden="true"></i>Nowy kurs TI</h2>
     <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
   </div>
   <div class="modal-body">
  <form method="post" class="row g-2">
    <input type="hidden" name="_token" value="<?= dyd_token() ?>">
    <input type="hidden" name="_op" value="create_course">

    <div class="col-sm-8">
      <label class="form-label small fw-semibold mb-1" for="ku_name">Nazwa grupy <span class="text-danger">*</span></label>
      <?php
      // Generator nazwy wg schematu OKRES-RODZAJ-POZIOMnr (+TEST/-PFRON)
      if (!function_exists('ti_periods_all')) require_once dirname(dirname(dirname(__DIR__))) . '/includes/ti_periods.php';
      ti_periods_migrate();
      $ku_gen_periods = array_map(function ($p) {
          $ini = implode('', array_map(
              fn($w) => mb_strtoupper(mb_substr($w, 0, 1)),
              array_slice(preg_split('/\s+/', preg_replace('/[^\p{L}\s]/u', '', preg_replace('/^TEST\s+/', '', preg_replace('/\s\d-[A-Z]{3}$/', '', (string)$p['name'])))) ?: [], 0, 3)
          ));
          $p['short'] = date('y', strtotime((string)$p['date_from'])) . $ini;
          return $p;
      }, ti_periods_all());
      $ku_gen_subjects = function_exists('k30_ti_subject_types') ? k30_ti_subject_types(true) : [];
      ?>
      <div class="row g-1 mb-1">
        <div class="col-4">
          <select class="form-select form-select-sm" id="kug_period" aria-label="Okres do nazwy">
            <option value="">— okres —</option>
            <?php foreach ($ku_gen_periods as $gp): ?>
            <option value="<?= h($gp['short']) ?>"><?= h($gp['short']) ?> · <?= h($gp['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-3">
          <?php /* Rodzaj zajęć: buduje nazwę (skrót) i zapisuje się na kursie (subject_type_id) */ ?>
          <select class="form-select form-select-sm" id="kug_subject" name="subject_type_id" aria-label="Rodzaj zajęć">
            <option value="">— rodzaj —</option>
            <?php foreach ($ku_gen_subjects as $st): ?>
            <option value="<?= (int)$st['id'] ?>" data-abbr="<?= h($st['abbreviation']) ?>" data-name="<?= h($st['name']) ?>"><?= h($st['abbreviation']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-2">
          <select class="form-select form-select-sm" id="kug_level" aria-label="Poziom do nazwy">
            <option value="P">P</option><option value="S">S</option><option value="Z">Z</option>
            <option value="NI" title="Nauczanie indywidualne">NI</option>
          </select>
        </div>
        <div class="col-1">
          <input type="number" class="form-control form-control-sm" id="kug_nr" value="1" min="1" max="99" aria-label="Nr grupy">
        </div>
        <div class="col-2 d-flex align-items-center">
          <button type="button" class="btn btn-outline-primary btn-sm w-100" id="kug_btn"
                  title="Zbuduj nazwę: OKRES-RODZAJ-POZIOMnr (+TEST / -PFRON); poziom NI = nauczanie indywidualne">
            <i class="bi bi-magic" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      <div class="d-flex gap-3 mb-1">
        <div class="form-check m-0">
          <input class="form-check-input" type="checkbox" id="kug_test">
          <label class="form-check-label small" for="kug_test">TEST</label>
        </div>
        <div class="form-check m-0">
          <input class="form-check-input" type="checkbox" id="kug_pfron">
          <label class="form-check-label small" for="kug_pfron">PFRON</label>
        </div>
      </div>
      <input type="text" id="ku_name" name="name" class="form-control form-control-sm"
             placeholder="np. 26SZ-INF-P1" required maxlength="200">
      <label class="form-label small fw-semibold mb-1 mt-2" for="ku_display_name">Nazwa dla kursanta</label>
      <input type="text" id="ku_display_name" name="display_name" class="form-control form-control-sm"
             placeholder="np. Informatyka — grupa 1" maxlength="160">
      <div class="form-text mt-0">To widzi kursant zamiast kodu technicznego; generator podpowiada
        „pełna nazwa rodzaju — grupa nr”.</div>
      <script>
      document.getElementById('kug_btn')?.addEventListener('click', function () {
        var per = document.getElementById('kug_period');
        if (!per.value) { per.focus(); alert('Wybierz okres — schemat nazwy zaczyna się od jego skrótu.'); return; }
        var parts = [per.value];
        var subj = document.getElementById('kug_subject').selectedOptions[0]?.dataset.abbr || '';
        if (subj) parts.push(subj);
        var lvl = document.getElementById('kug_level').value;
        var nr  = Math.max(1, parseInt(document.getElementById('kug_nr').value || '1', 10));
        parts.push(lvl + nr);
        var test = document.getElementById('kug_test').checked ? 'TEST ' : '';
        var out = document.getElementById('kug_name') || document.getElementById('ku_name');
        out.value = test + parts.join('-')
                  + (document.getElementById('kug_pfron').checked ? '-PFRON' : '');
        // Czytelna nazwa dla kursanta: pełna nazwa rodzaju + grupa / nauczanie indywidualne
        var so = document.getElementById('kug_subject');
        var full = so.selectedOptions[0]?.dataset.name || '';
        var dn = document.getElementById('ku_display_name');
        if (dn && full) dn.value = test + full
          + (lvl === 'NI' ? ' — nauczanie indywidualne' + (nr > 1 ? ' ' + nr : '') : ' — grupa ' + nr);
        out.focus();
      });
      // NI (nauczanie indywidualne) ↔ typ kursu — dwustronna synchronizacja
      document.getElementById('kug_level')?.addEventListener('change', function () {
        var ct = document.getElementById('ku_class_type');
        if (ct) ct.value = this.value === 'NI' ? 'individual' : 'group';
      });
      document.getElementById('ku_class_type')?.addEventListener('change', function () {
        var lv = document.getElementById('kug_level');
        if (!lv) return;
        if (this.value === 'individual') lv.value = 'NI';
        else if (this.value === 'group' && lv.value === 'NI') lv.value = 'P';
      });
      </script>
    </div>
    <div class="col-sm-4">
      <label class="form-label small fw-semibold mb-1" for="ku_class_type">Typ</label>
      <select id="ku_class_type" name="class_type" class="form-select form-select-sm">
        <option value="individual">Indywidualny</option>
        <option value="group">Grupowy</option>
        <option value="hybrid">Hybryda (online + stacjonarnie)</option>
      </select>
    </div>

    <div class="col-sm-6">
      <label class="form-label small fw-semibold mb-1" for="ku_instr">Prowadzący</label>
      <select id="ku_instr" name="instructor_id" class="form-select form-select-sm">
        <option value="0">— brak przypisania —</option>
        <?php foreach ($ku_instrs as $ins): ?>
        <option value="<?= (int)$ins['id'] ?>"><?= h($ins['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-sm-6">
      <label class="form-label small fw-semibold mb-1" for="ku_bb">Stawka wynagrodzenia BB <span class="text-body-secondary fw-normal">(zł/lekcja)</span></label>
      <input type="number" id="ku_bb" name="lesson_payout_bb" step="0.01" min="0"
             class="form-control form-control-sm" placeholder="0.00">
    </div>

    <div class="col-sm-4">
      <label class="form-label small fw-semibold mb-1" for="ku_gc">Kod grupy</label>
      <input type="text" id="ku_gc" name="group_code" class="form-control form-control-sm font-monospace"
             maxlength="5" pattern="\d{5}" placeholder="np. 742<?= date('y') ?>"
             aria-describedby="ku_gc_help">
      <div class="form-text mt-0" id="ku_gc_help">3 cyfry + <?= date('y') ?>; puste = wygeneruje się sam.</div>
    </div>
    <div class="col-sm-4">
      <label class="form-label small fw-semibold mb-1" for="ku_bm">Model rozliczania</label>
      <select id="ku_bm" name="billing_model" class="form-select form-select-sm"
              onchange="document.getElementById('ku_bm_amount_wrap').style.display = this.value==='2' ? 'none' : ''">
        <?php foreach ([1,2,3] as $bm_code): ?>
        <option value="<?= $bm_code ?>" <?= $bm_code === 2 ? 'selected' : '' ?>><?= h(k30_ti_billing_model_label($bm_code)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-sm-4" id="ku_bm_amount_wrap" style="display:none">
      <label class="form-label small fw-semibold mb-1" for="ku_bm_amount">Kwota (zł)</label>
      <input type="number" id="ku_bm_amount" name="billing_amount" step="0.01" min="0"
             class="form-control form-control-sm" placeholder="0.00">
      <div class="form-text mt-0">dla modelu miesięcznego/stałego</div>
    </div>

    <div class="col-sm-5">
      <label class="form-label small fw-semibold mb-1" for="ku_pay_acc">Nr konta do wpłat <span class="text-body-secondary fw-normal">(domyślny)</span></label>
      <?php
      $ku_org_acc  = k30_ti_org_account();
      $ku_acc_raw  = org_setting('org_rachunki_bankowe');
      $ku_accounts = [];
      foreach (($ku_acc_raw ? (json_decode($ku_acc_raw, true) ?: []) : []) as $a) {
          $n = preg_replace('/\D/', '', (string)($a['nrb'] ?? ''));
          if (strlen($n) !== 26) continue;
          $ku_accounts[] = ['iban' => implode(' ', str_split('PL' . $n, 4)),
                            'opis' => trim((string)($a['opis'] ?? '')),
                            'ti'   => !empty($a['dla_ti'])];
      }
      ?>
      <select id="ku_pay_acc" name="pay_account" class="form-select form-select-sm">
        <option value=""><?= $ku_org_acc['iban'] !== ''
            ? '— domyślne: konto dla TI (' . h($ku_org_acc['iban']) . ') —'
            : '— domyślne: konto dla TI z Ustawień organizacji —' ?></option>
        <?php foreach ($ku_accounts as $ka): ?>
        <option value="<?= h($ka['iban']) ?>"><?= h($ka['iban']) ?><?= $ka['opis'] !== '' ? ' · ' . h($ka['opis']) : '' ?><?= $ka['ti'] ? ' · TI' : '' ?></option>
        <?php endforeach; ?>
      </select>
      <div class="form-text mt-0">Rachunki z Ustawień organizacji → Rachunki; domyślnie konto oznaczone „dla TI".</div>
    </div>
    <div class="col-sm-4">
      <label class="form-label small fw-semibold mb-1" for="ku_pay_title">Tytuł wpłaty <span class="text-body-secondary fw-normal">(domyślny)</span></label>
      <input type="text" id="ku_pay_title" name="pay_title" class="form-control form-control-sm"
             placeholder="np. Opłata za zajęcia TI">
      <div class="form-text mt-0">Puste = tytuł automatyczny: <code>TI/nr kursanta/kod grupy Imię Nazwisko</code>.</div>
    </div>
    <div class="col-sm-3">
      <label class="form-label small fw-semibold mb-1" for="ku_pay_due">Termin płatności <span class="text-body-secondary fw-normal">(dni)</span></label>
      <input type="number" id="ku_pay_due" name="pay_due_days" min="0" max="365"
             class="form-control form-control-sm" placeholder="<?= K30_TI_PAY_DUE_DAYS_DEFAULT ?>">
    </div>

    <div class="col-sm-6">
      <label class="form-label small fw-semibold mb-1" for="ku_loc">Lokalizacja / sala</label>
      <select id="ku_loc" name="location" class="form-select form-select-sm"
              onchange="document.getElementById('ku_loc_custom_wrap').style.display = (this.value === '__custom__') ? '' : 'none'">
        <option value="">— nie wybrano —</option>
        <?php foreach (pl_rooms_list(['is_active' => 1]) as $_kuroom):
          $_kuroom_lbl = $_kuroom['name'] . (trim((string)$_kuroom['location']) !== '' ? ' — ' . $_kuroom['location'] : '');
        ?>
        <option value="<?= h($_kuroom_lbl) ?>"><?= h($_kuroom_lbl) ?></option>
        <?php endforeach; ?>
        <option value="__custom__">— inne (wpisz ręcznie) —</option>
      </select>
      <div class="form-text">Z wykazu sal w Zasobach — do zarządzania w <a href="sale.php" target="_blank">Sale / lokalizacje</a>.</div>
      <div id="ku_loc_custom_wrap" style="display:none" class="mt-1">
        <input type="text" id="ku_loc_custom" name="location_custom" class="form-control form-control-sm" placeholder="Sala A, piętro 2…">
      </div>
    </div>
    <div class="col-sm-6">
      <div id="ku_url_wrap" style="display:none">
        <label class="form-label small fw-semibold mb-1" for="ku_url">Stały link do zajęć online</label>
        <input type="url" id="ku_url" name="default_meeting_url" class="form-control form-control-sm"
               placeholder="https://… (Teams/Zoom/Meet)">
      </div>
    </div>

    <div class="col-12">
      <label class="form-label small fw-semibold mb-1" for="ku_desc">Opis</label>
      <textarea id="ku_desc" name="description" class="form-control form-control-sm" rows="2"
                placeholder="Czego dotyczą zajęcia…"></textarea>
    </div>

    <div class="col-12 d-flex flex-wrap gap-3 mt-1">
      <div class="form-check form-switch m-0">
        <input class="form-check-input" type="checkbox" name="is_oneoff" id="ku_oneoff"
               onchange="document.getElementById('ku_oneoff_wrap').style.display = this.checked ? '' : 'none';
                         if (this.checked) { var bm = document.getElementById('ku_bm'); bm.value = '3'; bm.dispatchEvent(new Event('change')); }">
        <label class="form-check-label small" for="ku_oneoff">Kurs jednorazowy
          <span class="text-body-secondary">(szkolenie/warsztat — trafia do sekcji Działania)</span></label>
      </div>
      <div class="form-check form-switch m-0">
        <input class="form-check-input" type="checkbox" name="track_attendance" id="ku_att" checked>
        <label class="form-check-label small" for="ku_att">Licz frekwencję</label>
      </div>
      <?php /* Podgrupa to inna konstrukcja (wydzielenie z istniejącej grupy, lekcje 1I) —
               ustawia się ją w pełnej edycji kursu, nie przy szybkim tworzeniu. */ ?>
      <div class="form-check form-switch m-0">
        <input class="form-check-input" type="checkbox" name="is_online" id="ku_onl"
               onchange="document.getElementById('ku_url_wrap').style.display = this.checked ? '' : 'none'">
        <label class="form-check-label small" for="ku_onl">Zajęcia online</label>
      </div>
      <div class="form-check form-switch m-0">
        <input class="form-check-input" type="checkbox" name="no_invoice" id="ku_noinv">
        <label class="form-check-label small" for="ku_noinv">Bez fakturowania <span class="text-body-secondary">(np. dotacja)</span></label>
      </div>
      <div class="border rounded p-2 m-0" style="background:#FFFBEB">
        <div class="form-check form-switch m-0">
          <input class="form-check-input" type="checkbox" name="hours_only" id="ku_hoursonly"
                 onchange="document.getElementById('ku_ho_from_wrap').style.display = this.checked ? '' : 'none'">
          <label class="form-check-label small fw-semibold" for="ku_hoursonly">Tylko godziny — bez naliczania kwot</label>
        </div>
        <div id="ku_ho_from_wrap" class="mt-2" style="display:none">
          <label class="form-label small mb-1" for="ku_ho_from">Od miesiąca</label>
          <input type="month" class="form-control form-control-sm" style="width:11rem" id="ku_ho_from" name="hours_only_from" value="<?= date('Y-m') ?>">
        </div>
        <div class="form-text mb-0">Grupa sumuje wyłącznie godziny: bez stawek, kwot, salda, zaległości i faktur oraz bez powiadomień o cenach i rozliczeniach.</div>
      </div>
      <div class="form-check form-switch m-0">
        <input class="form-check-input" type="checkbox" name="wup_exclude" id="ku_wup">
        <label class="form-check-label small" for="ku_wup">Poza raportem WUP</label>
      </div>
    </div>

    <div class="col-sm-5" id="ku_oneoff_wrap" style="display:none">
      <label class="form-label small fw-semibold mb-1" for="ku_oneoff_date">Termin realizacji (kurs jednorazowy)</label>
      <input type="date" id="ku_oneoff_date" name="oneoff_date" class="form-control form-control-sm">
      <div class="form-text mt-0">Z tym terminem powstanie działanie „szkolenie" w Strategii;
        model rozliczania przestawia się na Stały (jednorazowa kwota).</div>
    </div>

    <div class="col-12 d-flex gap-2 mt-1">
      <button class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Utwórz kurs
      </button>
      <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
      <span class="text-body-secondary small align-self-center ms-2">
        <i class="bi bi-info-circle me-1 opacity-50" aria-hidden="true"></i>
        Po utworzeniu uzupełnisz stawki, kursantów i harmonogram w ustawieniach kursu.
      </span>
    </div>
  </form>
   </div>
  </div>
 </div>
</div>
<?php if ($ku_show_new): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var m = document.getElementById('kuNewModal');
  if (m && window.bootstrap) bootstrap.Modal.getOrCreateInstance(m).show();
});
</script>
<?php endif; ?>
<?php endif; ?>

<!-- Przenieś zajęcia/link do innej grupy — jeden wspólny modal, otwierany z karty/wiersza
     źródłowej grupy przez dydKuMoveOpen(); wymaga co najmniej 2 aktywnych grup. -->
<?php if ($ku_can_write && count($ku_active) > 1): ?>
<div class="modal fade" id="kuMoveModal" tabindex="-1" aria-labelledby="kuMoveModalLbl" aria-hidden="true">
 <div class="modal-dialog modal-dialog-centered">
  <div class="modal-content">
   <div class="modal-header py-2">
     <h2 class="modal-title h6 mb-0" id="kuMoveModalLbl">
       <i class="bi bi-arrow-left-right me-2 text-info" aria-hidden="true"></i>Przenieś zajęcia / link do innej grupy
     </h2>
     <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
   </div>
   <form method="post">
   <div class="modal-body">
    <input type="hidden" name="_token" value="<?= dyd_token() ?>">
    <input type="hidden" name="_op" value="move_group_assets">
    <input type="hidden" name="from_course_id" id="kuMoveFromId" value="">
    <p class="small mb-2">Z grupy <strong id="kuMoveFromName">—</strong> do:</p>
    <div class="mb-2">
      <label class="form-label small fw-semibold mb-1" for="kuMoveTo">Grupa docelowa</label>
      <select class="form-select form-select-sm" name="to_course_id" id="kuMoveTo" required></select>
    </div>
    <div class="form-check form-switch mb-1">
      <input class="form-check-input" type="checkbox" name="move_sessions" id="kuMoveSessions" checked>
      <label class="form-check-label small" for="kuMoveSessions">Przenieś przyszłe zaplanowane zajęcia</label>
    </div>
    <div class="form-check form-switch mb-1">
      <input class="form-check-input" type="checkbox" name="move_link" id="kuMoveLink" checked>
      <label class="form-check-label small" for="kuMoveLink">Przenieś stały link do zajęć online (Zoom/Teams)</label>
    </div>
    <div class="form-text mt-1">
      Przenoszone są tylko przyszłe, jeszcze nieodbyte terminy — historia (odbyte lekcje, frekwencja)
      zostaje przy grupie źródłowej. Link jest przenoszony w całości, nie kopiowany:
      w grupie źródłowej zostanie wyczyszczony.
    </div>
   </div>
   <div class="modal-footer py-2">
     <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Anuluj</button>
     <button class="btn btn-info btn-sm text-white">
       <i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Przenieś
     </button>
   </div>
   </form>
  </div>
 </div>
</div>
<script>
var KU_ACTIVE_GROUPS = <?= json_encode(array_map(fn($g) => ['id' => (int)$g['id'], 'name' => (string)$g['name']], array_values($ku_active)), JSON_UNESCAPED_UNICODE) ?>;
function dydKuMoveOpen(fromId, fromName) {
  document.getElementById('kuMoveFromId').value = fromId;
  document.getElementById('kuMoveFromName').textContent = fromName;
  var sel = document.getElementById('kuMoveTo');
  sel.innerHTML = '';
  KU_ACTIVE_GROUPS.filter(function (g) { return g.id !== fromId; }).forEach(function (g) {
    var o = document.createElement('option');
    o.value = g.id; o.textContent = g.name;
    sel.appendChild(o);
  });
  var m = document.getElementById('kuMoveModal');
  if (m && window.bootstrap) bootstrap.Modal.getOrCreateInstance(m).show();
}
</script>
<?php endif; ?>

<?php
  // Publiczne linki do planów (planLinki.php) — stan per grupa dla ikony w akcjach
  require_once dirname(__DIR__, 3) . '/modules/ti_plan_public/logic/planPublicManager.php';
  $ku_plan_links = tiPlanPublicMap(array_column($ku_all, 'id'));
?>
<?php if ($ku_view === 'tabela'): ?>

<?php /* ── Widok tabeli: wszystkie kursy w jednym, gęstym zestawieniu ── */
  $ku_f_subj  = array_values(array_unique(array_filter(array_map(fn($c) => (string)($c['subject_abbr'] ?? ''), $ku_all))));
  $ku_f_instr = array_values(array_unique(array_filter(array_map(fn($c) => (string)($c['instructor_name'] ?? ''), $ku_all))));
  sort($ku_f_subj); sort($ku_f_instr);
  // Kolumny do wyboru: klucz => [etykieta, domyślnie widoczna]
  $ku_cols = [
    'subj'    => ['Rodzaj', true],      'instr' => ['Prowadzący', true],  'enr'  => ['Kursanci', true],
    'bb'      => ['BB zł/lekcja', true], 'status' => ['Status', true],
    'forma'   => ['Forma', false],      'term'  => ['Termin', false],     'loc'  => ['Miejsce', false],
    'plan'    => ['Planowanie', false], 'created' => ['Utworzono', false],
    'acts'    => ['Akcje', true],
  ];
?>
<div class="dyd-ku-filters" id="kuFilters" role="search" aria-label="Filtry listy kursów">
  <div>
    <label for="kuF_q" class="form-label small mb-1">Szukaj</label>
    <input type="search" id="kuF_q" class="form-control form-control-sm" placeholder="Nazwa lub kod grupy" style="min-width:190px">
  </div>
  <div>
    <label for="kuF_status" class="form-label small mb-1">Status</label>
    <select id="kuF_status" class="form-select form-select-sm">
      <option value="noarch" selected>Bez zarchiwizowanych</option>
      <option value="">Wszystkie</option>
      <option value="current">Bieżące (aktywne + nieaktywne)</option>
      <option value="active">Aktywne</option>
      <option value="inactive">Nieaktywne</option>
      <option value="cancelled">Anulowane</option>
      <option value="archived">Zarchiwizowane</option>
    </select>
  </div>
  <div>
    <label for="kuF_subj" class="form-label small mb-1">Rodzaj</label>
    <select id="kuF_subj" class="form-select form-select-sm">
      <option value="">Wszystkie</option>
      <?php foreach ($ku_f_subj as $_s): ?><option value="<?= h($_s) ?>"><?= h($_s) ?></option><?php endforeach; ?>
      <option value="-">— bez rodzaju</option>
    </select>
  </div>
  <div>
    <label for="kuF_instr" class="form-label small mb-1">Prowadzący</label>
    <select id="kuF_instr" class="form-select form-select-sm">
      <option value="">Wszyscy</option>
      <?php foreach ($ku_f_instr as $_s): ?><option value="<?= h($_s) ?>"><?= h($_s) ?></option><?php endforeach; ?>
      <option value="-">— bez prowadzącego</option>
    </select>
  </div>
  <div>
    <label for="kuF_forma" class="form-label small mb-1">Forma</label>
    <select id="kuF_forma" class="form-select form-select-sm">
      <option value="">Wszystkie</option>
      <option value="individual">Nauczanie indywidualne</option>
      <option value="group">Zajęcia grupowe</option>
      <option value="hybrid">Hybryda</option>
      <option value="online">Online</option>
      <option value="oneoff">Jednorazowe</option>
    </select>
  </div>
  <div>
    <label for="kuF_plan" class="form-label small mb-1">Planowanie</label>
    <select id="kuF_plan" class="form-select form-select-sm">
      <option value="">Wszystkie</option>
      <?php foreach (K30_TI_COURSE_PLAN_STATUSES as $_k => $_ps): ?><option value="<?= h($_k) ?>"><?= h($_ps['label']) ?></option><?php endforeach; ?>
      <option value="-">— bez statusu</option>
    </select>
  </div>
  <div class="d-flex gap-2 align-items-end">
    <div class="dropdown">
      <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
        <i class="bi bi-layout-three-columns me-1" aria-hidden="true"></i>Kolumny
      </button>
      <div class="dropdown-menu dropdown-menu-end p-2" style="min-width:200px">
        <?php foreach ($ku_cols as $_k => [$_lbl, $_def]): ?>
        <label class="form-check small mb-1">
          <input type="checkbox" class="form-check-input" data-ku-col="<?= $_k ?>"<?= $_def ? ' checked' : '' ?> data-default="<?= $_def ? 1 : 0 ?>">
          <span class="form-check-label"><?= h($_lbl) ?></span>
        </label>
        <?php endforeach; ?>
        <hr class="my-2">
        <button type="button" class="btn btn-link btn-sm p-0" id="kuColsReset">Przywróć domyślne kolumny</button>
      </div>
    </div>
    <button type="button" class="btn btn-sm btn-outline-secondary" id="kuF_reset" title="Wyczyść wszystkie filtry">
      <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Wyczyść
    </button>
  </div>
  <div class="small text-body-secondary ms-auto align-self-end" id="kuF_count" aria-live="polite"></div>
</div>
<div class="card">
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0">
      <caption class="visually-hidden">Wykaz kursów i zajęć: rodzaj, prowadzący, kursanci, stawka BB i status</caption>
      <thead class="table-light">
        <tr>
          <th scope="col">Kurs</th>
          <th scope="col" data-col="subj">Rodzaj</th>
          <th scope="col" data-col="instr">Prowadzący</th>
          <th scope="col" class="text-end" data-col="enr">Kursanci</th>
          <th scope="col" class="text-end" data-col="bb">BB zł/lekcja</th>
          <th scope="col" data-col="status">Status</th>
          <th scope="col" data-col="forma">Forma</th>
          <th scope="col" data-col="term">Termin</th>
          <th scope="col" data-col="loc">Miejsce</th>
          <th scope="col" data-col="plan">Planowanie</th>
          <th scope="col" data-col="created">Utworzono</th>
          <th scope="col" class="text-end" data-col="acts">Akcje</th>
        </tr>
      </thead>
      <tbody>
        <?php
        $ku_rows = array_merge(
            array_map(fn($c) => $c + ['_active' => true],  array_values($ku_active)),
            array_map(fn($c) => $c + ['_active' => false], array_values($ku_inactive)),
            array_map(fn($c) => $c + ['_active' => false], array_values($ku_archived))
        );
        if (!$ku_rows): ?>
        <tr><td colspan="12" class="text-center text-body-secondary py-4">Brak kursów TI — utwórz pierwszy przyciskiem „Nowy kurs".</td></tr>
        <?php endif; ?>
        <?php foreach ($ku_rows as $c):
          $cid       = (int)$c['id'];
          $cancelled = ($c['status'] ?? '') === 'cancelled';
          $archived  = ($c['status'] ?? '') === 'archived';
          $_st = $archived ? 'archived' : ($cancelled ? 'cancelled' : ($c['_active'] ? 'active' : 'inactive'));
          $_forma = array_filter([
            (string)($c['class_type'] ?? '') ?: null,
            !empty($c['is_online']) ? 'online' : null,
            !empty($c['is_oneoff']) ? 'oneoff' : null,
          ]);
        ?>
        <tr class="ku-row<?= $c['_active'] ? '' : ' text-muted' ?>" data-status="<?= $_st ?>"
            data-subj="<?= h((string)($c['subject_abbr'] ?? '') ?: '-') ?>" data-instr="<?= h((string)($c['instructor_name'] ?? '') ?: '-') ?>"
            data-forma="<?= h(implode(' ', $_forma)) ?>" data-plan="<?= h((string)($c['plan_status'] ?? '') ?: '-') ?>"
            data-q="<?= h(mb_strtolower($c['name'] . ' ' . ($c['group_code'] ?? '') . ' ' . ($c['display_name'] ?? ''))) ?>">
          <th scope="row" class="fw-semibold">
            <?= h($c['name']) ?>
            <?php if ($c['group_code']): ?>
            <span class="text-body-secondary ms-1" style="font-family:var(--bs-font-monospace);font-size:.68rem">
              <i class="bi bi-hash opacity-50" aria-hidden="true"></i><?= h($c['group_code']) ?></span>
            <?php endif; ?>
            <?php if (($c['class_type'] ?? '') === 'individual'): ?>
            <span class="badge ms-1" style="font-size:.6rem;background:#fff7ed;color:#c2410c;border:1px solid #fed7aa"
                  title="Nauczanie indywidualne — to też grupa">NI</span>
            <?php endif; ?>
            <?php if (!empty($c['hours_only_from'])): ?>
            <span class="badge ms-1" style="font-size:.6rem;background:#FEF3C7;color:#92400E;border:1px solid #FDE68A"
                  title="Grupa liczy tylko godziny (od <?= h((string)$c['hours_only_from']) ?>) — bez kwot, salda, faktur i powiadomień o rozliczeniach">Tylko godziny</span>
            <?php endif; ?>
            <?php if (($c['class_type'] ?? '') === 'hybrid'): ?>
            <span class="badge ms-1" style="font-size:.6rem;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe"
                  title="Kurs hybrydowy — lekcje online i stacjonarnie, inna stawka za tryb">Hybryda</span>
            <?php endif; ?>

            <?php if (!empty($c['is_online'])): ?>
            <span class="badge ms-1" style="font-size:.6rem;background:#f0f9ff;color:#0369a1;border:1px solid #bae6fd">Online</span>
            <?php endif; ?>
            <?php if (!empty($c['is_oneoff'])): ?>
            <span class="badge text-bg-info ms-1" style="font-size:.6rem">jednorazowy<?=
              !empty($c['oneoff_date']) ? ' · ' . h(date('d.m.Y', strtotime((string)$c['oneoff_date']))) : '' ?></span>
            <?php if (!empty($c['action_id'])): ?>
            <a href="<?= APP_URL ?>/strategy/actions/view.php?id=<?= (int)$c['action_id'] ?>" target="_blank" rel="noopener"
               class="ms-1" style="font-size:.72rem" title="Powiązane działanie w Strategii (wymaga logowania do SZO)">
              działanie <i class="bi bi-box-arrow-up-right" style="font-size:.58rem" aria-hidden="true"></i></a>
            <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($c['plan_status']) && isset(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']])): ?>
            <span class="badge text-bg-<?= h(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]['badge']) ?> ms-1" style="font-size:.6rem"
                  title="Uzasadnienie: <?= h((string)($c['plan_note'] ?? '')) ?>">
              <i class="bi bi-signpost-split" aria-hidden="true"></i> <?= h(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]['label']) ?></span>
            <?php endif; ?>
          </th>
          <td class="small" data-col="subj"><?= $c['subject_abbr'] ? h($c['subject_abbr']) : '<span class="text-body-secondary">—</span>' ?></td>
          <td class="small" data-col="instr"><?= $c['instructor_name'] ? h($c['instructor_name']) : '<span class="text-body-secondary">—</span>' ?></td>
          <td class="text-end" data-col="enr"><?= (int)$c['enrolled_count'] ?></td>
          <td class="text-end small" data-col="bb">
            <?= !empty($c['lesson_payout_bb']) && $c['lesson_payout_bb'] > 0
                ? number_format((float)$c['lesson_payout_bb'], 2, ',', ' ')
                : '<span class="text-body-secondary">—</span>' ?>
          </td>
          <td data-col="status">
            <?php if ($archived): ?>
            <span class="badge bg-secondary" style="font-size:.62rem"><i class="bi bi-archive me-1" aria-hidden="true"></i>zarchiwizowany</span>
            <?php if (!empty($c['closed_at'])): ?><span class="badge text-bg-dark" style="font-size:.62rem"><i class="bi bi-lock-fill me-1" aria-hidden="true"></i>zamknięta</span><?php endif; ?>
            <?php elseif ($cancelled): ?>
            <span class="badge bg-danger" style="font-size:.62rem">Anulowany</span>
            <?php elseif ($c['_active']): ?>
            <span class="badge text-bg-success" style="font-size:.62rem">aktywny</span>
            <?php else: ?>
            <span class="badge bg-secondary" style="font-size:.62rem">nieaktywny</span>
            <?php endif; ?>
          </td>
          <td class="small" data-col="forma">
            <?= h(['individual' => 'NI', 'group' => 'grupowe', 'hybrid' => 'hybryda'][$c['class_type'] ?? ''] ?? '—') ?><?=
              !empty($c['is_online']) ? ' · online' : '' ?><?= !empty($c['is_oneoff']) ? ' · jednorazowe' : '' ?>
          </td>
          <td class="small text-nowrap" data-col="term">
            <?php $_d = $c['day_of_week'] ?? null; $_tf = trim((string)($c['time_from'] ?? '')); $_tt = trim((string)($c['time_to'] ?? '')); ?>
            <?= ($_d !== null && $_d !== '' && isset(K30_TI_DAYS[(int)$_d])) ? h(K30_TI_DAYS[(int)$_d]) : '' ?>
            <?= $_tf !== '' ? h($_tf . ($_tt !== '' ? '–' . $_tt : '')) : '' ?>
            <?= (($_d === null || $_d === '') && $_tf === '') ? '<span class="text-body-secondary">—</span>' : '' ?>
          </td>
          <td class="small" data-col="loc"><?= trim((string)($c['location'] ?? '')) !== '' ? h($c['location']) : '<span class="text-body-secondary">—</span>' ?></td>
          <td class="small" data-col="plan">
            <?= (!empty($c['plan_status']) && isset(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]))
                ? h(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]['label']) : '<span class="text-body-secondary">—</span>' ?>
          </td>
          <td class="small text-nowrap" data-col="created"><?= !empty($c['created_at']) ? h(date('d.m.Y', strtotime((string)$c['created_at']))) : '—' ?></td>
          <td class="dyd-ku-acts-td" data-col="acts">
            <div class="dyd-ku-acts">
            <?php if ($archived): ?>
            <form method="post" class="d-inline"<?= !empty($c['closed_at']) ? ' onsubmit="return confirm(\'Przywrócić grupę z archiwum? Zdejmie to blokadę protokołów i modyfikacji.\')"' : '' ?>>
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="unarchive_course">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <button class="btn btn-sm btn-outline-success py-0 px-2" title="Przywróć z archiwum">
                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><span class="dyd-ku-lbl">Przywróć</span>
              </button>
            </form>
            <?php if (!empty($c['closed_at'])): ?>
            <form method="post" class="d-inline">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="close_ezd_resend">
              <input type="hidden" name="ezd_course" value="<?= $cid ?>">
              <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Wyślij dziennik zajęć do EZD ponownie">
                <i class="bi bi-send" aria-hidden="true"></i><span class="dyd-ku-lbl">Wyślij do EZD</span>
              </button>
            </form>
            <?php endif; ?>
            <a href="index.php?course=<?= $cid ?>&tab=uczestnicy" class="btn btn-sm btn-outline-primary py-0 px-2" title="Uczestnicy kursu">
              <i class="bi bi-people" aria-hidden="true"></i><span class="dyd-ku-lbl">Uczestnicy</span></a>
            <a href="kurs.php?id=<?= $cid ?>" class="btn btn-sm btn-outline-secondary py-0 px-2" title="Ustawienia kursu">
              <i class="bi bi-gear" aria-hidden="true"></i><span class="dyd-ku-lbl">Ustawienia</span></a>
            <?php else: ?>
            <?php /* Cancelled (po „Wyłącz i usuń grupę") dostaje Przywróć zamiast Dezaktywuj/Aktywuj —
                     operacja ma być odwracalna, nie ślepym zaułkiem. */ ?>
            <form method="post" class="d-inline">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="toggle_active">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <input type="hidden" name="active" value="<?= ($cancelled || !$c['_active']) ? 1 : 0 ?>">
              <button class="btn btn-sm btn-outline-<?= ($cancelled || !$c['_active']) ? 'success' : 'secondary' ?> py-0 px-2"
                      title="<?= $cancelled ? 'Przywróć grupę' : ($c['_active'] ? 'Dezaktywuj kurs' : 'Aktywuj kurs') ?>">
                <i class="bi bi-<?= $cancelled ? 'arrow-counterclockwise' : ($c['_active'] ? 'pause-circle' : 'play-circle') ?>" aria-hidden="true"></i>
                <span class="dyd-ku-lbl"><?= $cancelled ? 'Przywróć' : ($c['_active'] ? 'Dezaktywuj' : 'Aktywuj') ?></span>
              </button>
            </form>
            <a href="index.php?course=<?= $cid ?>&tab=uczestnicy" class="btn btn-sm btn-outline-primary py-0 px-2" title="Uczestnicy kursu">
              <i class="bi bi-people" aria-hidden="true"></i><span class="dyd-ku-lbl">Uczestnicy</span></a>
            <a href="kurs.php?id=<?= $cid ?>" class="btn btn-sm btn-primary py-0 px-2" title="Zarządzaj kursem">
              <i class="bi bi-gear" aria-hidden="true"></i><span class="dyd-ku-lbl">Zarządzaj</span></a>
            <?php if ($ku_can_write && !$cancelled && !$archived): $_pl = $ku_plan_links[$cid] ?? null; $_pl_on = $_pl && (int)$_pl['is_enabled'] === 1; ?>
            <a href="planLinki.php?course_id=<?= $cid ?>#g<?= $cid ?>" class="btn btn-sm btn-outline-<?= $_pl_on ? 'success' : 'secondary' ?> py-0 px-2"
               title="<?= $_pl_on ? 'Publiczny link do planu — opublikowany' : 'Publiczny link do planu — nieopublikowany' ?>">
              <i class="bi bi-link-45deg" aria-hidden="true"></i><span class="dyd-ku-lbl">Link planu</span></a>
            <?php endif; ?>
            <?php if ($ku_can_write && $c['_active'] && !$cancelled && count($ku_active) > 1): ?>
            <button type="button" class="btn btn-sm btn-outline-info py-0 px-2" title="Przenieś zajęcia/link do innej grupy"
                    onclick="dydKuMoveOpen(<?= $cid ?>, '<?= h(addslashes($c['name'])) ?>')">
              <i class="bi bi-arrow-left-right" aria-hidden="true"></i><span class="dyd-ku-lbl">Przenieś</span>
            </button>
            <?php endif; ?>
            <?php if ($ku_can_write && !$cancelled && !$archived): /* także nieaktywne — zakończoną grupę zwykle najpierw się dezaktywuje */ ?>
            <form method="post" class="d-inline"
                  onsubmit="return confirm('Zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>&quot;?\n\nDla grup, które zakończyły działanie normalnie — historia zostaje, znika z bieżących list. Odwracalne przyciskiem „Przywróć z archiwum”.')">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="archive_course">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Archiwizuj grupę">
                <i class="bi bi-archive" aria-hidden="true"></i><span class="dyd-ku-lbl">Archiwizuj</span>
              </button>
            </form>
            <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2" data-bs-toggle="modal" data-bs-target="#closeYearModal"
                    data-course-id="<?= $cid ?>" data-course-name="<?= h($c['name']) ?>" title="Zamknij rok: protokoły, zestawienie godzin, archiwizacja">
              <i class="bi bi-calendar-check" aria-hidden="true"></i><span class="dyd-ku-lbl">Zamknij rok</span>
            </button>
            <form method="post" class="d-inline"
                  onsubmit="return confirm('Zamknąć i zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>&quot;?\n\nGrupa trafi do Zarchiwizowanych, a protokoły i wszelkie zmiany (lekcje, obecności, oceny, zadania, uczestnicy) zostaną zablokowane. Odblokowuje tylko „Przywróć z archiwum”.')">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="close_course">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <button class="btn btn-sm btn-outline-dark py-0 px-2" title="Zamknij i archiwizuj (blokuje protokoły i zmiany)">
                <i class="bi bi-lock" aria-hidden="true"></i><span class="dyd-ku-lbl">Zamknij</span>
              </button>
            </form>
            <?php endif; ?>
            <?php if ($ku_can_del && !$cancelled): ?>
            <form method="post" class="d-inline"
                  onsubmit="return confirm('Wyłączyć i usunąć grupę „<?= h(addslashes($c['name'])) ?>&quot;?\n\nZniknie z aktywnych list — można ją przywrócić przyciskiem Aktywuj w sekcji Nieaktywne.')">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="delete_course">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <button class="btn btn-sm btn-outline-danger py-0 px-2" title="Wyłącz i usuń grupę (odwracalne)">
                <i class="bi bi-trash3" aria-hidden="true"></i><span class="dyd-ku-lbl">Usuń</span>
              </button>
            </form>
            <?php endif; ?>
            <?php if ($ku_can_del && $cancelled && !empty($ku_hard_del_ok[$cid])): ?>
            <form method="post" class="d-inline"
                  onsubmit="return confirm('Usunąć grupę „<?= h(addslashes($c['name'])) ?>&quot; NA ZAWSZE?\n\nTego NIE da się cofnąć. Dostępne tylko dlatego, że grupa nie ma ani jednej lekcji ani zapisu.')">
              <input type="hidden" name="_token" value="<?= dyd_token() ?>">
              <input type="hidden" name="_op" value="hard_delete_course">
              <input type="hidden" name="course_id" value="<?= $cid ?>">
              <button class="btn btn-sm btn-danger py-0 px-2" title="Usuń na zawsze (nieodwracalne)">
                <i class="bi bi-trash3-fill" aria-hidden="true"></i><span class="dyd-ku-lbl">Usuń na zawsze</span>
              </button>
            </form>
            <?php endif; ?>
            <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <tr id="kuF_empty" hidden><td colspan="12" class="text-center text-body-secondary py-4">Żaden kurs nie pasuje do filtrów.</td></tr>
      </tbody>
    </table>
  </div>
</div>
<script>
(function () {
  var KEY = 'dydKuTable.v2';
  var root = document.getElementById('kuFilters');
  if (!root) return;
  var rows = Array.prototype.slice.call(document.querySelectorAll('tr.ku-row'));
  var f = {
    q: document.getElementById('kuF_q'), status: document.getElementById('kuF_status'),
    subj: document.getElementById('kuF_subj'), instr: document.getElementById('kuF_instr'),
    forma: document.getElementById('kuF_forma'), plan: document.getElementById('kuF_plan')
  };
  var colBoxes = Array.prototype.slice.call(root.querySelectorAll('[data-ku-col]'));

  function load() { try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; } }
  function save() {
    var s = { f: {}, cols: {} };
    Object.keys(f).forEach(function (k) { s.f[k] = f[k].value; });
    colBoxes.forEach(function (b) { s.cols[b.dataset.kuCol] = b.checked; });
    try { localStorage.setItem(KEY, JSON.stringify(s)); } catch (e) {}
  }

  function applyCols() {
    colBoxes.forEach(function (b) {
      document.querySelectorAll('[data-col="' + b.dataset.kuCol + '"]').forEach(function (el) {
        el.style.display = b.checked ? '' : 'none';
      });
    });
  }

  function applyFilters() {
    var q = f.q.value.trim().toLowerCase(), n = 0;
    rows.forEach(function (r) {
      var d = r.dataset, ok = true;
      if (q && d.q.indexOf(q) === -1) ok = false;
      if (ok && f.status.value) {
        ok = f.status.value === 'noarch'  ? d.status !== 'archived'
           : f.status.value === 'current' ? (d.status === 'active' || d.status === 'inactive')
           : d.status === f.status.value;
      }
      if (ok && f.subj.value && d.subj !== f.subj.value) ok = false;
      if (ok && f.instr.value && d.instr !== f.instr.value) ok = false;
      if (ok && f.forma.value && (' ' + d.forma + ' ').indexOf(' ' + f.forma.value + ' ') === -1) ok = false;
      if (ok && f.plan.value && d.plan !== f.plan.value) ok = false;
      r.hidden = !ok;
      if (ok) n++;
    });
    var empty = document.getElementById('kuF_empty');
    if (empty) empty.hidden = n > 0 || rows.length === 0;
    document.getElementById('kuF_count').textContent = 'Widoczne: ' + n + ' z ' + rows.length;
  }

  var s = load();
  Object.keys(f).forEach(function (k) {
    var v = s.f ? s.f[k] : null;   // zapamiętana opcja mogła zniknąć (np. prowadzący bez kursów)
    if (v != null && (!f[k].options || Array.prototype.some.call(f[k].options, function (o) { return o.value === v; }))) f[k].value = v;
    f[k].addEventListener(k === 'q' ? 'input' : 'change', function () { applyFilters(); save(); });
  });
  colBoxes.forEach(function (b) {
    if (s.cols && typeof s.cols[b.dataset.kuCol] === 'boolean') b.checked = s.cols[b.dataset.kuCol];
    b.addEventListener('change', function () { applyCols(); save(); });
  });
  document.getElementById('kuF_reset').addEventListener('click', function () {
    Object.keys(f).forEach(function (k) { f[k].value = k === 'status' ? 'noarch' : ''; });
    applyFilters(); save();
  });
  document.getElementById('kuColsReset').addEventListener('click', function () {
    colBoxes.forEach(function (b) { b.checked = b.dataset.default === '1'; });
    applyCols(); save();
  });
  applyCols(); applyFilters();
})();
</script>

<?php else: ?>

<!-- Aktywne kursy -->
<?php if ($ku_active): ?>
<div class="dyd-ku-section-head" aria-label="Sekcja Aktywne">
  Aktywne (<?= count($ku_active) ?>)
</div>
<?php foreach ($ku_active as $c):
  $cid = (int)$c['id'];
?>
<div class="dyd-ku-card">
  <div class="dyd-ku-icon" title="<?= ($c['class_type']??'') === 'group' ? 'Zajęcia grupowe' : (($c['class_type']??'') === 'hybrid' ? 'Kurs hybrydowy (online + stacjonarnie)' : 'Nauczanie indywidualne') ?>">
    <i class="bi bi-<?= ($c['class_type']??'') === 'group' ? 'people' : (($c['class_type']??'') === 'hybrid' ? 'layers-half' : 'person-workspace') ?>" aria-hidden="true"></i>
    <span class="visually-hidden"><?= ($c['class_type']??'') === 'group' ? 'Zajęcia grupowe' : (($c['class_type']??'') === 'hybrid' ? 'Kurs hybrydowy' : 'Nauczanie indywidualne') ?></span>
  </div>
  <div class="dyd-ku-body">
    <div class="dyd-ku-name"><?= h($c['name']) ?></div>
    <div class="dyd-ku-meta">
      <?php if (!empty($c['is_oneoff'])): ?>
      <span class="badge text-bg-info" style="font-size:.62rem">jednorazowy<?=
        !empty($c['oneoff_date']) ? ' · ' . h(date('d.m.Y', strtotime((string)$c['oneoff_date']))) : '' ?></span>
      <?php if (!empty($c['action_id'])): ?>
      <a href="<?= APP_URL ?>/strategy/actions/view.php?id=<?= (int)$c['action_id'] ?>" target="_blank" rel="noopener"
         title="Powiązane działanie w Strategii (wymaga logowania do SZO)">
        działanie <i class="bi bi-box-arrow-up-right" style="font-size:.6rem" aria-hidden="true"></i></a>
      <?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($c['plan_status']) && isset(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']])): ?>
      <span class="badge text-bg-<?= h(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]['badge']) ?>" style="font-size:.62rem"
            title="Uzasadnienie: <?= h((string)($c['plan_note'] ?? '')) ?>">
        <i class="bi bi-signpost-split" aria-hidden="true"></i> <?= h(K30_TI_COURSE_PLAN_STATUSES[$c['plan_status']]['label']) ?></span>
      <?php endif; ?>
      <?php if ($c['subject_abbr']): ?><span><?= h($c['subject_abbr']) ?></span><?php endif; ?>
      <?php if ($c['instructor_name']): ?>
      <span><i class="bi bi-person me-1 opacity-60"></i><?= h($c['instructor_name']) ?></span>
      <?php endif; ?>
      <span><i class="bi bi-people me-1 opacity-60"></i><?= (int)$c['enrolled_count'] ?> kursantów</span>
      <?php if ($c['group_code']): ?>
      <span style="font-family:var(--bs-font-monospace);font-size:.68rem">
        <i class="bi bi-hash opacity-50" aria-hidden="true"></i><?= h($c['group_code']) ?>
      </span>
      <?php endif; ?>
      <?php if (($c['class_type']??'') === 'individual'): ?>
      <span class="badge" style="font-size:.62rem;background:#fff7ed;color:#c2410c;border:1px solid #fed7aa"
            title="Nauczanie indywidualne — to też grupa">NI</span>
      <?php endif; ?>
      <?php if (($c['class_type']??'') === 'hybrid' && empty($c['simple_mode'])): /* grupa uproszczona ma własną plakietkę „Hybryda krótka” */ ?>
      <span class="badge" style="font-size:.62rem;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe"
            title="Kurs hybrydowy — lekcje online i stacjonarnie, inna stawka za tryb">Hybryda</span>
      <?php endif; ?>
      <?php if (!empty($c['simple_mode'])): ?>
      <a class="badge text-decoration-none" style="font-size:.62rem;background:#ecfeff;color:#0e7490;border:1px solid #a5f3fc" href="grupaUproszczona.php?konwertuj=<?= (int)$c['id'] ?>#konwerter"
         title="Grupa uproszczona — uczestnicy widzą uproszczony panel; kliknij, by przekonwertować"><?= ($c['class_type'] ?? '') === 'hybrid' ? 'Hybryda krótka' : 'Uproszczona' ?></a>
      <?php endif; ?>
      <?php if (trim((string)($c['internal_desc'] ?? '')) !== ''): ?><span class="fst-italic" title="Opis grupy — widzi tylko kadra"><?= h($c['internal_desc']) ?></span><?php endif; ?>
      <?php if (!empty($c['hours_only_from'])): ?>
      <span class="badge" style="font-size:.62rem;background:#FEF3C7;color:#92400E;border:1px solid #FDE68A"
            title="Grupa liczy tylko godziny (od <?= h((string)$c['hours_only_from']) ?>) — bez kwot, salda, faktur i powiadomień">Tylko godziny</span>
      <?php endif; ?>
      <?php if (!empty($c['is_online'])): ?>
      <span class="badge" style="font-size:.62rem;background:#f0f9ff;color:#0369a1;border:1px solid #bae6fd">Online</span>
      <?php endif; ?>
      <?php if (!empty($c['lesson_payout_bb']) && $c['lesson_payout_bb'] > 0): ?>
      <span><i class="bi bi-wallet2 me-1 opacity-50" aria-hidden="true"></i><?= number_format((float)$c['lesson_payout_bb'], 2, ',', ' ') ?> zł BB</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="dyd-ku-actions">
    <!-- Dezaktywuj -->
    <form method="post" class="flex-shrink-0">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="toggle_active">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <input type="hidden" name="active" value="0">
      <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Dezaktywuj kurs">
        <i class="bi bi-pause-circle" aria-hidden="true"></i>
      </button>
    </form>
    <!-- Edytuj (pełna strona) -->
    <a href="kurs.php?id=<?= $cid ?>"
       class="btn btn-sm btn-primary py-0 px-2" title="Zarządzaj kursem">
      <i class="bi bi-gear" aria-hidden="true"></i>
    </a>
    <!-- Publiczny link do planu grupy (planLinki.php) -->
    <?php if ($ku_can_write): $_pl = $ku_plan_links[$cid] ?? null; $_pl_on = $_pl && (int)$_pl['is_enabled'] === 1; ?>
    <a href="planLinki.php?course_id=<?= $cid ?>#g<?= $cid ?>" class="btn btn-sm btn-outline-<?= $_pl_on ? 'success' : 'secondary' ?> py-0 px-2"
       title="<?= $_pl_on ? 'Publiczny link do planu — opublikowany' : 'Publiczny link do planu — nieopublikowany' ?>">
      <i class="bi bi-link-45deg" aria-hidden="true"></i><span class="visually-hidden">Link do planu<?= $_pl_on ? ' (opublikowany)' : '' ?></span>
    </a>
    <?php endif; ?>
    <!-- Przenieś zajęcia/link do innej grupy -->
    <?php if ($ku_can_write && count($ku_active) > 1): ?>
    <button type="button" class="btn btn-sm btn-outline-info py-0 px-2" title="Przenieś zajęcia/link do innej grupy"
            onclick="dydKuMoveOpen(<?= $cid ?>, '<?= h(addslashes($c['name'])) ?>')">
      <i class="bi bi-arrow-left-right" aria-hidden="true"></i>
    </button>
    <?php endif; ?>
    <!-- Archiwizuj (grupa zakończona normalnie, odwracalne) -->
    <?php if ($ku_can_write): ?>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>"?\n\nDla grup, które zakończyły działanie normalnie — historia zostaje, znika z bieżących list. Odwracalne przyciskiem „Przywróć z archiwum”.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="archive_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Archiwizuj grupę">
        <i class="bi bi-archive" aria-hidden="true"></i>
      </button>
    </form>
    <!-- Zamknij i archiwizuj (blokuje protokoły i modyfikacje) -->
    <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2" data-bs-toggle="modal" data-bs-target="#closeYearModal"
            data-course-id="<?= $cid ?>" data-course-name="<?= h($c['name']) ?>" title="Zamknij rok: protokoły, zestawienie godzin, archiwizacja">
      <i class="bi bi-calendar-check" aria-hidden="true"></i><span class="visually-hidden">Zamknij rok</span>
    </button>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Zamknąć i zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>"?\n\nGrupa trafi do Zarchiwizowanych, a protokoły i wszelkie zmiany (lekcje, obecności, oceny, zadania, uczestnicy) zostaną zablokowane. Odblokowuje tylko „Przywróć z archiwum”.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="close_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-dark py-0 px-2" title="Zamknij i archiwizuj (blokuje protokoły i zmiany)">
        <i class="bi bi-lock" aria-hidden="true"></i><span class="visually-hidden">Zamknij i archiwizuj</span>
      </button>
    </form>
    <?php endif; ?>
    <!-- Wyłącz i usuń grupę (odwracalne) -->
    <?php if ($ku_can_del): ?>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Wyłączyć i usunąć grupę „<?= h(addslashes($c['name'])) ?>"?\n\nZniknie z aktywnych list — można ją przywrócić przyciskiem Aktywuj w sekcji Nieaktywne.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="delete_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-danger py-0 px-2" title="Wyłącz i usuń grupę (odwracalne)">
        <i class="bi bi-trash3" aria-hidden="true"></i>
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>

<?php elseif (!$ku_show_new): ?>
<div class="card border-0 shadow-sm mb-3">
  <div class="dyd-ku-empty">
    <i class="bi bi-mortarboard d-block mb-2 fs-3" style="opacity:.3" aria-hidden="true"></i>
    Brak aktywnych kursów TI.
    <div class="mt-2">
      <a href="index.php?tab=kursy&new_course=1" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i>Utwórz pierwszy kurs
      </a>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Nieaktywne / anulowane -->
<?php if ($ku_inactive): ?>
<div class="dyd-ku-section-head d-flex align-items-center justify-content-between gap-2 flex-wrap" aria-label="Sekcja Nieaktywne">
  <span>Nieaktywne / anulowane (<?= count($ku_inactive) ?>)</span>
  <?php if ($ku_can_del && $ku_hard_del_eligible_ids): ?>
  <form method="post" class="d-inline"
        onsubmit="return confirm('Usunąć NA ZAWSZE <?= count($ku_hard_del_eligible_ids) ?> grup(ę/y) bez lekcji i zapisów?\n\nTego NIE da się cofnąć.')">
    <input type="hidden" name="_token" value="<?= dyd_token() ?>">
    <input type="hidden" name="_op" value="hard_delete_all_eligible">
    <button class="btn btn-sm btn-outline-danger py-0 px-2 text-normal" style="letter-spacing:normal;font-weight:600"
            title="Usuń na zawsze wszystkie anulowane grupy bez lekcji i zapisów">
      <i class="bi bi-trash3-fill me-1" aria-hidden="true"></i>Usuń na zawsze kwalifikujące się (<?= count($ku_hard_del_eligible_ids) ?>)
    </button>
  </form>
  <?php endif; ?>
</div>
<?php foreach ($ku_inactive as $c):
  $cid = (int)$c['id'];
  $cancelled = ($c['status'] ?? '') === 'cancelled';
?>
<div class="dyd-ku-card inactive <?= $cancelled ? 'cancelled' : '' ?>">
  <div class="dyd-ku-icon" aria-hidden="true">
    <i class="bi bi-archive"></i>
  </div>
  <div class="dyd-ku-body">
    <div class="dyd-ku-name"><?= h($c['name']) ?></div>
    <div class="dyd-ku-meta">
      <?php if ($c['instructor_name']): ?>
      <span><i class="bi bi-person me-1 opacity-60"></i><?= h($c['instructor_name']) ?></span>
      <?php endif; ?>
      <span><i class="bi bi-people me-1 opacity-60"></i><?= (int)$c['enrolled_count'] ?> kursantów</span>
      <?php if ($cancelled): ?>
      <span class="badge bg-danger" style="font-size:.62rem">Anulowany</span>
      <?php else: ?>
      <span class="badge bg-secondary" style="font-size:.62rem">Nieaktywny</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="dyd-ku-actions">
    <!-- Aktywuj / Przywróć — działa też na grupy „wyłącz i usuń" (status=cancelled),
         żeby ta operacja była faktycznie odwracalna, jak mówi jej dialog potwierdzenia. -->
    <form method="post" class="flex-shrink-0">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="toggle_active">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <input type="hidden" name="active" value="1">
      <button class="btn btn-sm btn-outline-success py-0 px-2" title="<?= $cancelled ? 'Przywróć grupę' : 'Aktywuj kurs' ?>">
        <i class="bi bi-<?= $cancelled ? 'arrow-counterclockwise' : 'play-circle' ?>" aria-hidden="true"></i>
      </button>
    </form>
    <a href="kurs.php?id=<?= $cid ?>"
       class="btn btn-sm btn-outline-secondary py-0 px-2" title="Ustawienia kursu">
      <i class="bi bi-gear" aria-hidden="true"></i>
    </a>
    <?php if ($ku_can_write && !$cancelled): /* zakończona grupa po dezaktywacji — archiwizacja stąd */ ?>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>"?\n\nDla grup, które zakończyły działanie normalnie — historia zostaje, znika z bieżących list. Odwracalne przyciskiem „Przywróć z archiwum”.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="archive_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Archiwizuj grupę">
        <i class="bi bi-archive" aria-hidden="true"></i><span class="visually-hidden">Archiwizuj</span>
      </button>
    </form>
    <button type="button" class="btn btn-sm btn-outline-dark py-0 px-2" data-bs-toggle="modal" data-bs-target="#closeYearModal"
            data-course-id="<?= $cid ?>" data-course-name="<?= h($c['name']) ?>" title="Zamknij rok: protokoły, zestawienie godzin, archiwizacja">
      <i class="bi bi-calendar-check" aria-hidden="true"></i><span class="visually-hidden">Zamknij rok</span>
    </button>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Zamknąć i zarchiwizować grupę „<?= h(addslashes($c['name'])) ?>"?\n\nGrupa trafi do Zarchiwizowanych, a protokoły i wszelkie zmiany (lekcje, obecności, oceny, zadania, uczestnicy) zostaną zablokowane. Odblokowuje tylko „Przywróć z archiwum”.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="close_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-dark py-0 px-2" title="Zamknij i archiwizuj (blokuje protokoły i zmiany)">
        <i class="bi bi-lock" aria-hidden="true"></i><span class="visually-hidden">Zamknij i archiwizuj</span>
      </button>
    </form>
    <?php endif; ?>
    <?php if ($ku_can_del && !$cancelled): ?>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Wyłączyć i usunąć grupę „<?= h(addslashes($c['name'])) ?>"?\n\nOdwracalne — status wraca do aktywnego po kliknięciu Aktywuj.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="delete_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-danger py-0 px-2" title="Wyłącz i usuń grupę (odwracalne)">
        <i class="bi bi-trash3" aria-hidden="true"></i>
      </button>
    </form>
    <?php endif; ?>
    <?php if ($ku_can_del && $cancelled && !empty($ku_hard_del_ok[$cid])): ?>
    <form method="post" class="flex-shrink-0"
          onsubmit="return confirm('Usunąć grupę „<?= h(addslashes($c['name'])) ?>" NA ZAWSZE?\n\nTego NIE da się cofnąć. Dostępne tylko dlatego, że grupa nie ma ani jednej lekcji ani zapisu.')">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="hard_delete_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-danger py-0 px-2" title="Usuń na zawsze (nieodwracalne)">
        <i class="bi bi-trash3-fill" aria-hidden="true"></i>
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<!-- Zarchiwizowane -->
<?php if ($ku_archived): ?>
<div class="dyd-ku-section-head" aria-label="Sekcja Zarchiwizowane">
  Zarchiwizowane (<?= count($ku_archived) ?>)
</div>
<?php foreach ($ku_archived as $c): $cid = (int)$c['id']; ?>
<div class="dyd-ku-card inactive">
  <div class="dyd-ku-icon" aria-hidden="true">
    <i class="bi bi-archive-fill"></i>
  </div>
  <div class="dyd-ku-body">
    <div class="dyd-ku-name"><?= h($c['name']) ?></div>
    <div class="dyd-ku-meta">
      <?php if ($c['instructor_name']): ?>
      <span><i class="bi bi-person me-1 opacity-60"></i><?= h($c['instructor_name']) ?></span>
      <?php endif; ?>
      <span><i class="bi bi-people me-1 opacity-60"></i><?= (int)$c['enrolled_count'] ?> kursantów</span>
      <span class="badge bg-secondary" style="font-size:.62rem">Zarchiwizowany</span>
      <?php if (!empty($c['closed_at'])): ?>
      <span class="badge text-bg-dark" style="font-size:.62rem" title="Zamknięta <?= h(substr((string)$c['closed_at'], 0, 10)) ?><?= !empty($c['closed_name']) ? ' — ' . h($c['closed_name']) : '' ?>"><i class="bi bi-lock-fill me-1" aria-hidden="true"></i>zamknięta — zmiany zablokowane</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="dyd-ku-actions">
    <form method="post" class="flex-shrink-0"<?= !empty($c['closed_at']) ? ' onsubmit="return confirm(\'Przywrócić grupę z archiwum? Zdejmie to blokadę protokołów i modyfikacji.\')"' : '' ?>>
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="unarchive_course">
      <input type="hidden" name="course_id" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-success py-0 px-2" title="Przywróć z archiwum">
        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
      </button>
    </form>
    <?php if (!empty($c['closed_at'])): ?>
    <form method="post" class="flex-shrink-0">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="close_ezd_resend">
      <input type="hidden" name="ezd_course" value="<?= $cid ?>">
      <button class="btn btn-sm btn-outline-secondary py-0 px-2" title="Wyślij dziennik zajęć do EZD ponownie">
        <i class="bi bi-send" aria-hidden="true"></i><span class="visually-hidden">Wyślij dziennik zajęć do EZD ponownie</span>
      </button>
    </form>
    <?php endif; ?>
    <a href="kurs.php?id=<?= $cid ?>"
       class="btn btn-sm btn-outline-secondary py-0 px-2" title="Ustawienia kursu">
      <i class="bi bi-gear" aria-hidden="true"></i>
    </a>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php endif; /* widok karty / tabela */ ?>

<?php if ($ku_can_write): $cy_def = (int)date('n') >= 9 ? (int)date('Y') : (int)date('Y') - 1; ?>
<div class="modal fade" id="closeYearModal" tabindex="-1" aria-labelledby="closeYearTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <input type="hidden" name="_token" value="<?= dyd_token() ?>">
      <input type="hidden" name="_op" value="close_year">
      <input type="hidden" name="course_id" id="cyCourseId" value="">
      <div class="modal-header">
        <h2 class="modal-title h5" id="closeYearTitle">Zamknij rok: <span id="cyCourseName"></span></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij okno"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label for="cyType" class="form-label">Rodzaj roku</label>
            <select name="year_type" id="cyType" class="form-select">
              <option value="szkolny">szkolny (wrzesień–sierpień)</option>
              <option value="kalendarzowy">kalendarzowy (styczeń–grudzień)</option>
            </select>
          </div>
          <div class="col-6">
            <label for="cyYear" class="form-label">Rok (początek)</label>
            <select name="year" id="cyYear" class="form-select">
              <?php for ($y = $cy_def + 1; $y >= $cy_def - 4; $y--): ?>
              <option value="<?= $y ?>"<?= $y === $cy_def ? ' selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
        <p class="mb-1">Po zatwierdzeniu system:</p>
        <ul class="mb-3">
          <li>zatwierdzi otwarte protokoły grupy z tego roku,</li>
          <li>wyśle Tobie i prowadzącemu zestawienie godzin (miesiące, kwartały, półrocza, statusy lekcji) z plikiem Excel,</li>
          <li>jeśli w grupie jest zaplanowana praca asynchroniczna, wyśle jej wykonawcy listę do zrobienia (Excel i PDF),</li>
          <li>zamknie i zarchiwizuje grupę.</li>
        </ul>
        <div class="form-check mb-3">
          <input class="form-check-input" type="checkbox" name="thanks" value="1" id="cyThanks" checked>
          <label class="form-check-label" for="cyThanks">Wyślij uczestnikom i rodzicom niepełnoletnich podsumowanie roku oraz, jeśli w grupie jest zaplanowana praca asynchroniczna, informację o niej</label>
        </div>
        <div class="alert alert-warning small mb-0" role="note">
          Zamknięcie działa także wtedy, gdy grupa ma zaplanowane przyszłe lekcje. Protokoły i zmiany w grupie zostaną zablokowane; odblokowuje je „Przywróć z archiwum”.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
        <button type="submit" class="btn btn-dark"><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>Zamknij rok</button>
      </div>
    </form>
  </div>
</div>
<script>
document.getElementById('closeYearModal').addEventListener('show.bs.modal', function (e) {
  var b = e.relatedTarget; if (!b) return;
  document.getElementById('cyCourseId').value = b.getAttribute('data-course-id');
  document.getElementById('cyCourseName').textContent = b.getAttribute('data-course-name');
});
</script>
<?php endif; ?>

</section>
