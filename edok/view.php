<?php
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edok.php';
require_once __DIR__ . '/../modules/edok_import/logic/edokImport.php';
require_once __DIR__ . '/../modules/edok_import/logic/edokChecks.php';

edok_require_access();
edok_migrate();
require_once dirname(__DIR__) . '/modules/edok_podzial/logic/edokPodzial.php'; edokPodzialMigrate();   // podział dekretacji, rozrachunek (PIT-4R automatycznie)

$id  = (int)($_GET['id'] ?? 0);
$doc = edok_get($id);
if (!$doc) { http_response_code(404); die('Dokument nie istnieje.'); }

$user   = current_user();
$errors = [];

$locked_meryt      = in_array($doc['steps']['meryt']['status']      ?? null, ['ok', 'uwagi', 'odrzucono'], true);
$locked_formal     = in_array($doc['steps']['formal']['status']     ?? null, ['ok', 'uwagi', 'odrzucono'], true);
$locked_rachunkowa = in_array($doc['steps']['rachunkowa']['status'] ?? null, ['ok', 'uwagi', 'odrzucono'], true);
$locked_dekretacja = in_array($doc['steps']['dekretacja']['status'] ?? null, ['ok', 'uwagi', 'odrzucono'], true);
$is_terminal       = in_array($doc['status'], ['zaakceptowany', 'odrzucony', 'wycofany'], true);

// Szybka edycja inline na karcie (polecenie 2026-11-30): pole => [etap blokujący, typ]. Te same blokady co w okienku
// „Edytuj dane dokumentu”: pole zamyka się po decyzji na swoim etapie. Kwoty list płac i rachunków tylko w okienku.
$inline_can = !$is_terminal && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'));
$inline_money = !edok_typ_rachunek($doc['typ_dokumentu']) && $doc['typ_dokumentu'] !== 'lista_plac';
$INLINE = [
    'description'         => [$locked_meryt, 'textarea', 'Opis'],
    'kontrahent_nazwa'    => [$locked_formal, 'text', 'Kontrahent'],
    'kontrahent_nip'      => [$locked_formal, 'text', 'NIP'],
    'nr_faktury'          => [$locked_formal, 'text', 'Numer dokumentu'],
    'zrodlo_przychodu'    => [$locked_formal, 'text', 'Źródło przychodu'],
    'data_wystawienia'    => [$locked_formal, 'date', 'Data wystawienia'],
    'data_sprzedazy'      => [$locked_formal, 'date', 'Data sprzedaży'],
    'data_wplywu'         => [$locked_formal, 'date', 'Data wpływu'],
    'rodzaj_dzialalnosci' => [$locked_dekretacja, 'select', 'Rodzaj działalności'],
    'projekt'             => [$locked_dekretacja, 'text', 'Projekt / działanie'],
    'mpk'                 => [$locked_dekretacja, 'text', 'MPK'],
    'dzialanie'           => [$locked_dekretacja, 'dzialanie', 'Rodzaj i działanie'],   // rodzaj + projekt jednym wyborem ze słownika
];
if ($inline_money) $INLINE += ['kwota_netto' => [$locked_rachunkowa, 'money', 'Netto'], 'kwota_vat' => [$locked_rachunkowa, 'money', 'VAT'], 'kwota_brutto' => [$locked_rachunkowa, 'money', 'Brutto']];
/** Wartość na karcie z możliwością edycji inline (albo sam tekst, gdy pole zablokowane / brak uprawnień). */
$ie = function (string $f, string $html) use ($INLINE, $inline_can, $doc): string {
    if (!$inline_can || !isset($INLINE[$f]) || $INLINE[$f][0]) return $html;
    return '<span class="edok-ie" role="button" tabindex="0" data-f="' . h($f) . '" data-t="' . h($INLINE[$f][1]) . '" data-v="' . h($f === 'dzialanie' ? (string)$doc['rodzaj_dzialalnosci'] . '|' . (string)$doc['projekt'] : (string)($doc[$f] ?? '')) . '"'
        . ($f === 'dzialanie' && trim((string)$doc['rodzaj_dzialalnosci']) === '' && ($sg = (function ($d) { require_once dirname(__DIR__) . '/modules/edok_import/logic/edokChecks.php'; return edokDekretacjaPodpowiedz($d); })($doc)) ? ' data-s="' . h($sg['r'] . '|' . $sg['p']) . '" data-sw="' . h($sg['why']) . '"' : '')
        . ' aria-label="Edytuj: ' . h($INLINE[$f][2]) . '" title="Kliknij, żeby edytować">' . ($html !== '' ? $html : '<span class="edok-ie__empty">uzupełnij</span>')
        . '<i class="bi bi-pencil edok-ie__ico" aria-hidden="true"></i></span>';
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'delete_test_doc') {
        $num = (string)$doc['number'];
        $err = edok_delete_test_doc($id);
        flash_set($err ? 'danger' : 'success', $err ?? 'Usunięto dokument testowy ' . $num . '.');
        header('Location: ' . APP_URL . ($err ? '/edok/view.php?id=' . $id : '/edok/index.php'));
        exit;
    }

    // Szybka edycja inline jednego pola karty — odpowiedź JSON.
    if ($action === 'inline_field') {
        header('Content-Type: application/json; charset=utf-8');
        $f = (string)($_POST['field'] ?? '');
        $v = trim((string)($_POST['value'] ?? ''));
        $fail = function (string $m) { echo json_encode(['ok' => false, 'msg' => $m], JSON_UNESCAPED_UNICODE); exit; };
        if (!$inline_can) $fail('Brak uprawnień do edycji tego dokumentu.');
        if (!isset($INLINE[$f])) $fail('Tego pola nie można edytować w ten sposób.');
        if ($INLINE[$f][0]) $fail('Pole jest zablokowane, bo jego etap ma już decyzję.');
        $typ = $INLINE[$f][1];
        if ($typ === 'date' && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $fail('Podaj datę w formacie RRRR-MM-DD.');
        if ($typ === 'money') {
            $v = str_replace(["\u{00A0}", ' '], '', $v);
            if ($v !== '' && !preg_match('/^-?\d+([.,]\d{1,2})?$/', $v)) $fail('Podaj kwotę, np. 1234,56.');
            if ($v !== '') $v = number_format((float)str_replace(',', '.', $v), 2, ',', ' ');
        }
        if ($f === 'kontrahent_nip') { $v = preg_replace('/\D/', '', $v); if ($v !== '' && strlen($v) !== 10) $fail('NIP ma 10 cyfr.'); }
        if ($f === 'rodzaj_dzialalnosci' && $v !== '' && !isset(EDOK_RODZAJ_DZIALALNOSCI[$v])) $fail('Wybierz rodzaj działalności z listy.');
        // Projekt z listy słownika przychodzi jako „rodzaj|nazwa” — ustawiamy też rodzaj działalności.
        $set_rodzaj = null;
        if ($f === 'projekt' && str_contains($v, '|')) { [$rr, $v] = explode('|', $v, 2); if (isset(EDOK_RODZAJ_DZIALALNOSCI[$rr])) $set_rodzaj = $rr; }
        $v = mb_substr($v, 0, $typ === 'textarea' ? 4000 : 300);
        if ($f === 'dzialanie') {   // „rodzaj|projekt” — oba pola dekretacji jednym zapisem
            [$nr, $np] = array_pad(explode('|', $v, 2), 2, '');
            if ($nr !== '' && !isset(EDOK_RODZAJ_DZIALALNOSCI[$nr])) $fail('Wybierz rodzaj działalności z listy.');
            $np = trim($np);
            if ($nr === 'projekt' && $np === '') $fail('Przy projekcie wybierz zadanie publiczne albo projekt.');
            if ($nr === (string)$doc['rodzaj_dzialalnosci'] && $np === trim((string)$doc['projekt'])) { echo json_encode(['ok' => true, 'same' => true]); exit; }
            db_exec("UPDATE edok_documents SET rodzaj_dzialalnosci = ?, projekt = ?, updated_at = datetime('now') WHERE id = ?", [$nr, $np, $id]);
            $lab = fn($r, $p) => $r === '' ? 'brak' : edok_transfer_label_klasyfikacja($r, $p);
            edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Edycja na karcie: dekretacja: ' . $lab((string)$doc['rodzaj_dzialalnosci'], (string)$doc['projekt']) . ' → ' . $lab($nr, $np) . '.');
            echo json_encode(['ok' => true, 'value' => $nr . '|' . $np, 'html' => h($lab($nr, $np)), 'reload' => true], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $old = (string)($doc[$f] ?? '');
        if ($v === $old) { echo json_encode(['ok' => true, 'same' => true], JSON_UNESCAPED_UNICODE); exit; }
        $openErr = function (array $d): array {   // braki etapów bez decyzji — zmiana = odśwież stronę (komunikaty u góry)
            $e = [];
            foreach (edok_step_order() as $sk) if (!in_array($d['steps'][$sk]['status'] ?? null, ['ok', 'uwagi', 'odrzucono'], true)) $e = array_merge($e, edok_step_validation_errors($d, $sk));
            return $e;
        };
        $errBefore = $openErr($doc);
        $set = [$f => $v];
        if ($set_rodzaj !== null && $set_rodzaj !== (string)$doc['rodzaj_dzialalnosci']) $set['rodzaj_dzialalnosci'] = $set_rodzaj;
        // Tytuł przelewu wygenerowany automatycznie przeliczamy z nowymi danymi (ręcznie zmieniony zostaje).
        if ($doc['kierunek'] !== 'przychod' && (string)$doc['tytul_przelewu'] === edok_generate_tytul_przelewu($doc)) {
            $set['tytul_przelewu'] = edok_generate_tytul_przelewu(array_merge($doc, $set));
        }
        $cols = implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($set)));
        db_exec("UPDATE edok_documents SET {$cols}, updated_at = datetime('now') WHERE id = ?", array_merge(array_values($set), [$id]));
        $lbl = $INLINE[$f][2];
        $show = fn(string $x) => $f === 'rodzaj_dzialalnosci' ? (EDOK_RODZAJ_DZIALALNOSCI[$x] ?? ($x ?: 'brak')) : ($x !== '' ? $x : 'puste');
        edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Edycja na karcie: ' . $lbl . ': ' . mb_strimwidth($show($old), 0, 120, '…') . ' → ' . mb_strimwidth($show($v), 0, 120, '…') . '.');
        $docNew = edok_get($id);
        $errAfter = $openErr($docNew);
        $html = match ($typ) {
            'date'     => $v !== '' ? date_pl($v) : '',
            'textarea' => nl2br(h($v)),
            'select'   => h(EDOK_RODZAJ_DZIALALNOSCI[$v] ?? $v),
            default    => h($v),
        };
        if ($f === 'projekt' && $v !== '') { require_once dirname(__DIR__) . '/modules/edok_dzialania/logic/edokDzialania.php'; $html = h(edokDzLabel($v, $set['rodzaj_dzialalnosci'] ?? (string)$doc['rodzaj_dzialalnosci'])); }
        echo json_encode(['ok' => true, 'value' => $v, 'html' => $html, 'reload' => $errBefore !== $errAfter || isset($set['tytul_przelewu']) || isset($set['rodzaj_dzialalnosci']) || $typ === 'money'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Edycja danych dokumentu — pola blokują się jedna po drugiej wraz z postępem obiegu,
    // żeby nie dało się zmienić danych na etapie już zdecydowanym (integralność decyzji).
    // Pozycje listy płac — edycja jak danych dokumentu, blokowana razem z kwotami (etap „rachunkowa”).
    $can_edit_wyplaty = $doc['typ_dokumentu'] === 'lista_plac' && !$is_terminal && !$locked_rachunkowa
        && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'));
    // Ręczne odnotowanie wypłaty pozycji listy płac — po zaakceptowaniu listy, z tym samym
    // uprawnieniem co zmiana statusu płatności w Preliminarzu (zatwierdza).
    if (in_array($action, ['wyplata_paid', 'wyplata_unpaid'], true)) {
        if (!(is_admin() || edok_has_role('zatwierdza')) || $doc['typ_dokumentu'] !== 'lista_plac') {
            flash_set('danger', 'Brak uprawnień do odnotowania wypłaty.');
        } elseif ($action === 'wyplata_paid') {
            $werr = edok_wyplata_mark_paid((int)($_POST['wyplata_id'] ?? 0), $id, mb_substr(trim((string)($_POST['paid_comment'] ?? '')), 0, 200));
            if ($werr) flash_set('danger', $werr); else flash_set('success', 'Odnotowano wypłatę.');
        } else {
            $werr = edok_wyplata_unmark((int)($_POST['wyplata_id'] ?? 0), $id);
            if ($werr) flash_set('danger', $werr); else flash_set('success', 'Cofnięto odnotowanie wypłaty.');
        }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id . '#wyplaty');
        exit;
    }

    if (in_array($action, ['wyplata_add', 'wyplata_delete', 'wyplaty_z_rachunkow'], true)) {
        if (!$can_edit_wyplaty) {
            flash_set('danger', 'Pozycji listy płac nie można już zmieniać.');
        } elseif ($action === 'wyplata_add') {
            [$wid, $werr] = edok_wyplata_add($id, $_POST);
            if ($wid) {
                edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Lista płac: dodano wypłatę — ' . trim($_POST['osoba'] ?? '') . ', ' . trim($_POST['kwota'] ?? '') . ' PLN.');
                flash_set('success', 'Dodano pozycję listy płac.');
            } else {
                flash_set('danger', implode(' ', $werr));
            }
        } elseif ($action === 'wyplata_delete') {
            $w = db_one("SELECT * FROM edok_wyplaty WHERE id=? AND doc_id=?", [(int)($_POST['wyplata_id'] ?? 0), $id]);
            if ($w) {
                edok_wyplata_delete((int)$w['id'], $id);
                edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Lista płac: usunięto wypłatę — ' . $w['osoba'] . ', ' . $w['kwota'] . ' PLN.');
                flash_set('success', 'Usunięto pozycję listy płac.');
            }
        } else {
            [$n, $werr] = edok_wyplaty_z_rachunkow($doc, (array)($_POST['rachunek_ids'] ?? []), (array)($_POST['rachunek_nr'] ?? []));
            if ($n) edok_log($id, 'edit', '', $doc['status'], $doc['status'], "Lista płac: ujęto rachunki do umów zlecenie ($n).");
            if ($werr) flash_set('warning', implode(' ', $werr));
            if ($n) flash_set('success', "Dodano $n wypłat z rachunków do umów.");
        }
        // Tytuł listy płac nie zależy od pozycji, ale kwota brutto dokumentu powinna się zgadzać z sumą — patrz ostrzeżenie w sekcji „Wypłaty”.
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id . '#wyplaty');
        exit;
    }

    if (in_array($action, ['bank_link', 'bank_unlink'], true) && (is_admin() || edok_has_role('upload') || edok_has_role('ksiegowy'))) {
        require_once __DIR__ . '/../includes/edok_bank.php';
        if ($action === 'bank_link') {
            // jedna lub kilka transakcji naraz (np. płatność ratalna / zaliczka + dopłata)
            $ids = array_unique(array_map('intval', array_merge((array)($_POST['tx_ids'] ?? []), isset($_POST['tx_id']) ? [(int)$_POST['tx_id']] : [])));
            $ok_n = 0; $err = null;
            foreach ($ids as $tid) { if ($tid <= 0) continue; $e = edok_bank_assign($tid, $id); if ($e === null) $ok_n++; else $err = $e; }
            if ($ok_n === 0 && !$err) $err = 'Zaznacz transakcje do powiązania.';
            flash_set($err && !$ok_n ? 'danger' : 'success', $err && !$ok_n ? $err : "Powiązano transakcji z wyciągu: {$ok_n}." . ($err ? " Błąd: {$err}" : ''));
        } else {
            $err = edok_bank_unlink_from_doc((int)($_POST['tx_id'] ?? 0), $id);
            flash_set($err ? 'danger' : 'success', $err ?: 'Odpięto transakcję.');
        }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    if ($action === 'update_meta' && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja')) && !$is_terminal) {
        $description      = $locked_meryt      ? $doc['description']      : trim($_POST['description'] ?? '');
        $kontrahent_nazwa = $locked_formal      ? $doc['kontrahent_nazwa'] : trim($_POST['kontrahent_nazwa'] ?? '');
        $kontrahent_nip   = $locked_formal      ? $doc['kontrahent_nip']   : preg_replace('/\D/', '', trim($_POST['kontrahent_nip'] ?? ''));
        $nr_faktury       = $locked_formal      ? $doc['nr_faktury']       : trim($_POST['nr_faktury'] ?? '');
        $nr_bramki        = mb_substr(trim($_POST['nr_transakcji_bramki'] ?? ''), 0, 80);
        $zrodlo_przychodu = $locked_formal      ? $doc['zrodlo_przychodu'] : trim($_POST['zrodlo_przychodu'] ?? '');
        $kwota_netto      = $locked_rachunkowa  ? $doc['kwota_netto']      : trim($_POST['kwota_netto'] ?? '');
        $kwota_vat        = $locked_rachunkowa  ? $doc['kwota_vat']        : trim($_POST['kwota_vat'] ?? '');
        $kwota_brutto     = $locked_rachunkowa  ? $doc['kwota_brutto']     : trim($_POST['kwota_brutto'] ?? '');
        if (!$locked_rachunkowa) [$kwota_netto, $kwota_vat, $kwota_brutto] = edok_przychod_prosty_kwoty($doc, $kwota_netto, $kwota_vat, $kwota_brutto);
        $rodzaj           = $locked_dekretacja  ? $doc['rodzaj_dzialalnosci'] : ($_POST['rodzaj_dzialalnosci'] ?? '');
        if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$rodzaj])) $rodzaj = $locked_dekretacja ? $doc['rodzaj_dzialalnosci'] : '';
        $projekt          = $locked_dekretacja  ? $doc['projekt']         : trim($_POST['projekt'] ?? '');
        $mpk              = trim($_POST['mpk'] ?? '');
        $tytul_przelewu   = $doc['kierunek'] === 'przychod' ? '' : trim($_POST['tytul_przelewu'] ?? '');
        // Wynagrodzenia: okres, nr umowy z Rejestru Umów, kwota do wypłaty (po potrąceniach).
        $jest_wynagrodzenie = in_array($doc['typ_dokumentu'], ['rachunek', 'rachunek_zlecenie', 'lista_plac'], true) && $doc['kierunek'] === 'wydatek';
        $okres            = $jest_wynagrodzenie && !$locked_rachunkowa && preg_match('/^\d{4}-\d{2}$/', $_POST['okres'] ?? '') ? $_POST['okres'] : ($jest_wynagrodzenie && !$locked_rachunkowa && ($_POST['okres'] ?? null) === '' ? '' : $doc['okres']);
        $umowa_numer      = $jest_wynagrodzenie && !$locked_rachunkowa ? trim($_POST['umowa_numer'] ?? $doc['umowa_numer']) : $doc['umowa_numer'];
        $kwota_do_wyplaty = edok_typ_rachunek($doc['typ_dokumentu']) && !$locked_rachunkowa ? trim($_POST['kwota_do_wyplaty'] ?? '') : $doc['kwota_do_wyplaty'];
        if ($kwota_do_wyplaty !== '' && _edok_kwota_float($kwota_do_wyplaty) <= 0) $kwota_do_wyplaty = '';
        if ($umowa_numer !== $doc['umowa_numer'] && $umowa_numer !== '') {
            foreach (edok_umowy_do_wyplat() as $u) if ($u['nr_rejestru'] === $umowa_numer) {
                db_exec("UPDATE edok_documents SET contract_type=?, contract_id=? WHERE id=?", [$u['contract_type'], (int)$u['id'], $id]);
                break;
            }
        }
        // Wpływ na podstawie umowy (przychód): umowa z popupu; odznaczenie zdejmuje powiązanie.
        if ($doc['kierunek'] === 'przychod' && !$locked_formal) {
            if (!empty($_POST['wplyw_umowa'])) {
                $u = edok_umowa_find((string)($_POST['wplyw_umowa_type'] ?? ''), (int)($_POST['wplyw_umowa_id'] ?? 0));
                if (!$u) { flash_set('danger', 'Zaznaczono „Wpływ na podstawie umowy” — wskaż umowę z Rejestru Umów.'); header('Location: ' . APP_URL . '/edok/view.php?id=' . $id); exit; }
                else { $umowa_numer = (string)$u['numer']; db_exec("UPDATE edok_documents SET contract_type=?, contract_id=? WHERE id=?", [$u['contract_type'], (int)$u['id'], $id]); if ($zrodlo_przychodu === '') $zrodlo_przychodu = trim((string)$u['strona']) ?: $umowa_numer; }
            } elseif (isset($_POST['wplyw_umowa_present'])) {
                $umowa_numer = ''; db_exec("UPDATE edok_documents SET contract_type=NULL, contract_id=NULL WHERE id=?", [$id]);
            }
        }
        // Tytuł niezmieniony ręcznie (= zapisany wcześniej) przeliczamy dla wynagrodzeń na bieżąco.
        if ($jest_wynagrodzenie && $tytul_przelewu === $doc['tytul_przelewu']) $tytul_przelewu = '';
        // Zapłata / proforma blokują się razem z kwotami (po etapie „rachunkowa”).
        $zaplata_keys = ['zaplacono_przed', 'data_zaplaty', 'forma_zaplaty', 'zaplacil', 'zwrot_osoba', 'zwrot_rachunek'];
        if ($locked_rachunkowa || $doc['kierunek'] !== 'wydatek') {
            $proforma_id = $doc['proforma_id'] !== null ? (int)$doc['proforma_id'] : null;
            $zaplata = array_intersect_key($doc, array_flip($zaplata_keys));
            $zaplata_errors = [];
        } else {
            [$proforma_id, $zaplata_errors] = edok_proforma_from_post($_POST, $doc['typ_dokumentu'], $id);
            [$zaplata, $e2] = edok_zaplata_from_post($_POST, $proforma_id);
            $zaplata_errors = array_merge($zaplata_errors, $e2);
            if (!$zaplata_errors) {
                [$dowod, $e3] = edok_dowod_zaplaty_upload($zaplata, (string)$doc['dowod_zaplaty_path'], trim((string)($doc['ksef_reference'] ?? '')) !== '');
                $zaplata['dowod_zaplaty_path'] = $dowod;
                $zaplata_errors = array_merge($zaplata_errors, $e3);
            }
        }
        if (!array_key_exists('dowod_zaplaty_path', $zaplata)) $zaplata['dowod_zaplaty_path'] = (string)$doc['dowod_zaplaty_path'];
        if ($zaplata_errors) {
            flash_set('danger', implode(' ', $zaplata_errors));
            header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
            exit;
        }
        if ($tytul_przelewu === '') {
            $tytul_przelewu = edok_generate_tytul_przelewu([
                'typ_dokumentu'    => $doc['typ_dokumentu'],
                'okres'            => $okres,
                'umowa_numer'      => $umowa_numer,
                'kwota_do_wyplaty' => $kwota_do_wyplaty,
                'nr_faktury'       => $nr_faktury,
                'number'           => $doc['number'],
                'data_wystawienia' => $doc['data_wystawienia'],
                'description'      => $description,
                'kierunek'         => $doc['kierunek'],
                'kwota_brutto'     => $kwota_brutto,
                'waluta'           => $doc['waluta'],
            ]);
        }

        if (!$locked_dekretacja && ($rodzaj !== (string)$doc['rodzaj_dzialalnosci'] || $projekt !== (string)$doc['projekt'])) {
            require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php';
            if (edokPodzialGet($id)) { edokPodzialClear($id); edok_log($id, 'edit', 'dekretacja', $doc['status'], $doc['status'], 'Zmiana dekretacji w okienku edycji: podział na działania usunięty.'); }
        }
        db_exec(
            "UPDATE edok_documents SET description=?, kontrahent_nazwa=?, kontrahent_nip=?, nr_faktury=?, nr_transakcji_bramki=?, zrodlo_przychodu=?,
                kwota_netto=?, kwota_vat=?, kwota_brutto=?, rodzaj_dzialalnosci=?, projekt=?, mpk=?, tytul_przelewu=?,
                zaplacono_przed=?, data_zaplaty=?, forma_zaplaty=?, zaplacil=?, zwrot_osoba=?, zwrot_rachunek=?, proforma_id=?, dowod_zaplaty_path=?, okres=?, umowa_numer=?, kwota_do_wyplaty=?, updated_at=datetime('now')
             WHERE id=?",
            [$description, $kontrahent_nazwa, $kontrahent_nip, $nr_faktury, $nr_bramki, $zrodlo_przychodu, $kwota_netto, $kwota_vat, $kwota_brutto, $rodzaj, $projekt, $mpk, $tytul_przelewu,
             (int)$zaplata['zaplacono_przed'], $zaplata['data_zaplaty'], $zaplata['forma_zaplaty'], $zaplata['zaplacil'], $zaplata['zwrot_osoba'], $zaplata['zwrot_rachunek'], $proforma_id, $zaplata['dowod_zaplaty_path'], $okres, $umowa_numer, $kwota_do_wyplaty, $id]
        );
        // Rachunek do umowy: numer konta odbiorcy poprawialny do etapu rachunkowego (bez niego dokument nie da się zapłacić przelewem).
        if (edok_typ_rachunek($doc['typ_dokumentu']) && !$locked_rachunkowa && isset($_POST['rachunek_bankowy'])) {
            $nrb_new = preg_replace('/\D/', '', (string)$_POST['rachunek_bankowy']);
            if ($nrb_new !== preg_replace('/\D/', '', (string)$doc['rachunek_bankowy'])) {
                if (strlen($nrb_new) === 26 && edok_nrb_valid($nrb_new)) {
                    db_exec("UPDATE edok_documents SET rachunek_bankowy=? WHERE id=?", [$nrb_new, $id]);
                    edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Zmieniono numer konta odbiorcy: ' . (edok_nrb_format((string)$doc['rachunek_bankowy']) ?: 'brak') . ' → ' . edok_nrb_format($nrb_new) . '.');
                } elseif ($nrb_new !== '') {
                    flash_set('warning', 'Numer konta odbiorcy jest nieprawidłowy (26 cyfr, suma kontrolna) — nie zmieniono go.');
                }
            }
        }
        $nowa_zaplata = $zaplata + ['proforma_id' => $proforma_id];
        $zmiana_zaplaty = edok_zaplata_opis($nowa_zaplata) !== edok_zaplata_opis($doc) || (int)$proforma_id !== (int)$doc['proforma_id'];
        edok_log($id, 'edit', '', $doc['status'], $doc['status'], 'Zaktualizowano dane dokumentu.'
            . ($zmiana_zaplaty ? ' Zapłacono przed akceptacją: ' . (edok_zaplata_opis($nowa_zaplata) ?: 'nie') . '.' : '')
            . ($zaplata['dowod_zaplaty_path'] !== (string)$doc['dowod_zaplaty_path'] ? ' Dołączono dowód zapłaty.' : ''));
        flash_set('success', 'Dane zaktualizowane.');
        if (!empty($_POST['_seq_next'])) { header('Location: ' . edokImportSeqAfterSave($id)); exit; }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Weryfikuj i podpisz wszystkie etapy — kolejne etapy z rolą użytkownika, jeden PIN
    if ($action === 'pin_session_end') {
        edok_pin_session_end();
        flash_set('success', 'Sesja PIN zakończona — kolejna akceptacja wymaga PIN-u.');
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // „Rozrachunek, nie koszt” (PIT-4R, ZUS pracownika itp.).
    if ($action === 'rozrachunek' && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) {
        require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php';
        $on = edokRozrachunekToggle($id, !empty($_POST['on']));
        flash_set('success', $on ? 'Oznaczono jako rozrachunek: dokument nie wejdzie do kosztów w zestawieniach i rozliczeniach.' : 'Dokument znów liczy się jako koszt.');
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Reklasyfikacja: administrator, w drodze wyjątku, także po zatwierdzonej dekretacji (powód + PIN).
    if ($action === 'reklasyfikacja' && is_admin()) {
        require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php';
        [$rows, $err] = edokPodzialFromPost((array)($_POST['dzialanie'] ?? []), (array)($_POST['dzialanie_kwota'] ?? []), _edok_kwota_float((string)$doc['kwota_brutto']));
        if ($err === null) $err = edokPodzialReklasyfikacja($id, $rows, (int)$user['id'], trim((string)($_POST['pin'] ?? '')), (string)($_POST['powod'] ?? ''));
        flash_set($err ? 'danger' : 'success', $err ?? 'Reklasyfikacja zapisana. Wpis jest w historii dokumentu i na wydruku karty.');
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Podział dekretacji po kwocie (modules/edok_podzial).
    if ($action === 'podzial_save' && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) {
        require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php';
        [$rows, $err] = edokPodzialFromPost((array)($_POST['dzialanie'] ?? []), (array)($_POST['dzialanie_kwota'] ?? []), _edok_kwota_float((string)$doc['kwota_brutto']));
        if ($err === null) $err = edokPodzialSave($id, $rows, (int)$user['id'], trim((string)($_POST['pin'] ?? '')));
        flash_set($err ? 'danger' : 'success', $err ?? (count($rows) > 1 ? 'Zapisano podział na ' . count($rows) . ' działania.' : 'Zapisano dekretację.'));
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Przelew własny fundacji: do rejestru przelewów własnych, bez procesu akceptacji (dokument wycofany z obiegu).
    if ($action === 'to_own_transfer' && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) {
        require_once __DIR__ . '/../includes/edok_bank.php';
        try { [$msg, $err] = edok_doc_to_own_transfer($id, (int)$user['id']); } catch (\Throwable $e) { $msg = ''; $err = $e->getMessage(); }
        flash_set($err ? 'danger' : 'success', $err ?? 'Przeniesiono do przelewów własnych, bez obiegu. ' . $msg);
        header('Location: ' . APP_URL . ($err ? '/edok/view.php?id=' . $id : '/edok/transfers.php'));
        exit;
    }

    // Zmiana typu na przelew własny / wpłatę własną (akceptacja uproszczona).
    if ($action === 'make_wlasny' && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) {
        $err = edok_doc_make_wlasny($doc, (string)($_POST['typ'] ?? ''));
        flash_set($err ? 'danger' : 'success', $err ?? 'Zmieniono typ dokumentu. Zatwierdzisz go jednym PIN-em w ramce akceptacji uproszczonej.');
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Szybka akceptacja operacji banku: tylko rodzaj działalności (+ projekt) i PIN / sesja PIN — wszystkie etapy naraz.
    if ($action === 'bank_quick') {
        if ($is_terminal) {
            $errors[] = 'Dokument jest już zamknięty — decyzja jest zablokowana.';
        } else {
            $res = edok_bank_quick_accept($id, (int)$user['id'], (string)($_POST['bq_rodzaj'] ?? ''), (string)($_POST['bq_projekt'] ?? ''), trim($_POST['bq_pin'] ?? ''));
            if ($res['error'] !== null) {
                $errors[] = $res['error'];
            } else {
                $msg = (edok_doc_wlasny($doc) ? EDOK_TYPES[$doc['typ_dokumentu']] . ' zaakceptowany: ' : 'Operacja banku zaakceptowana: ') . implode(' → ', $res['signed']) . '.';
                if ($res['stopped']) $msg .= ' Zatrzymano: ' . $res['stopped'];
                flash_set($res['stopped'] ? 'warning' : 'success', $msg);
                header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
                exit;
            }
        }
    }

    if ($action === 'sign_all') {
        if ($is_terminal) {
            $errors[] = 'Dokument jest już zamknięty — decyzja jest zablokowana.';
        } elseif (empty($_POST['sign_all_confirm'])) {
            $errors[] = 'Potwierdź, że zweryfikowałeś(-aś) dokument dla wszystkich podpisywanych etapów.';
        } else {
            $res = edok_sign_all($id, (int)$user['id'], trim($_POST['step_pin'] ?? ''), trim($_POST['step_notes'] ?? ''));
            if ($res['error'] !== null) {
                $errors[] = $res['error'];
            } else {
                $msg = 'Zaakceptowano i podpisano PIN-em: ' . implode(' → ', $res['signed']) . '.';
                if ($res['stopped']) $msg .= ' Zatrzymano: ' . $res['stopped'];
                flash_set($res['stopped'] ? 'warning' : 'success', $msg);
                header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
                exit;
            }
        }
    }

    // Krok akceptacji: meryt / formal / rachunkowa / dekretacja / zatwierdza
    if (in_array($action, edok_step_order(), true)) {
        edok_require_role($action);

        if ($is_terminal) {
            $errors[] = 'Dokument jest już ' . ($doc['status'] === 'zaakceptowany' ? 'zaakceptowany' : ($doc['status'] === 'wycofany' ? 'wycofany' : 'odrzucony')) . ' — decyzja jest zablokowana.';
        }

        $existing_step = $doc['steps'][$action] ?? null;
        if (!$errors && $existing_step && in_array($existing_step['status'], ['ok', 'uwagi', 'odrzucono'], true)) {
            $errors[] = 'Decyzja dla tego etapu została już podjęta i nie może być zmieniona.';
        }

        if (!$errors) {
            $blocked = edok_step_blocked_reason($doc, $action);
            if ($blocked) $errors[] = $blocked;
        }

        $status = $_POST['step_status'] ?? '';
        $notes  = trim($_POST['step_notes'] ?? '');
        $pin    = trim($_POST['step_pin'] ?? '');
        $pin_verified = false; $verify_kind = 'pin';

        if (!$errors) {
            if (!in_array($status, ['ok', 'uwagi', 'odrzucono'], true)) {
                $errors[] = 'Wybierz decyzję.';
            } elseif ($status === 'ok') {
                foreach (edok_step_validation_errors($doc, $action) as $e) $errors[] = $e;
                // Weryfikacja tożsamości PIN-em — wymagana wyłącznie przy akceptacji
                // ("Tak/OK"), zgodnie z Uchwałą 5/2026 §1 pkt 4.
                if (!$errors) {
                    if ($pin === '' && edok_pin_session_until((int)$user['id']) > 0) {
                        // sesja PIN: PIN wpisany chwilę wcześniej w tej sesji (limit czasu z ustawień) — zapis w audycie jako 'pin_session'
                        $pin_verified = true; $verify_kind = 'pin_session';
                    } else {
                        $pin_error = edok_pin_verify_for_decision((int)$user['id'], $pin, $id, $action);
                        if ($pin_error !== null) {
                            $errors[] = $pin_error;
                        } else {
                            $pin_verified = true;
                        }
                    }
                }
            } elseif ($status === 'odrzucono' && $notes === '') {
                $errors[] = 'Podaj powód odrzucenia.';
            }
        }

        if (!$errors) {
            $result = edok_decide_step($doc, $action, $status, (int)$user['id'], $notes, $pin_verified, $verify_kind);
            flash_set($result['rejected'] ? 'warning' : 'success', $result['rejected'] ? 'Dokument odrzucony.' : 'Decyzja zapisana.');
            header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
            exit;
        }
    }

    // Cofnięcie decyzji — tylko admin / rola 'ksiegowy'
    // Rachunek do umowy w obiegu → obieg papierowy (zatwierdzony na papierze): od razu do zapłaty.
    if ($action === 'papierowy') {
        if (!(is_admin() || edok_has_role('zatwierdza') || (int)$doc['created_by'] === (int)($user['id'] ?? 0)) || empty($doc['zlec_rachunek_id'])) {
            flash_set('danger', 'Obieg papierowy może włączyć administrator, osoba zatwierdzająca do zapłaty albo przekazujący — tylko dla rachunków do umów.');
        } else {
            try {
                edok_zatwierdz_papierowo($id, 'przełączono z obiegu elektronicznego');
                flash_set('success', 'Obieg papierowy — dokument zatwierdzony na papierze, gotowy do zapłaty.');
            } catch (Throwable $e) {
                flash_set('danger', 'Błąd: ' . $e->getMessage());
            }
        }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    if ($action === 'unlock_doc') {
        if (!edok_has_unlock_perm()) {
            flash_set('danger', 'Brak uprawnień do cofania decyzji.');
            header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
            exit;
        }
        $reason = trim($_POST['unlock_reason'] ?? '');
        if ($reason === '') {
            $errors[] = 'Podaj powód cofnięcia decyzji.';
        } else {
            try {
                edok_unlock($id, $reason);
                flash_set('warning', 'Decyzja cofnięta — obieg wznowiony od etapu 1.');
            } catch (Throwable $e) {
                flash_set('danger', 'Błąd: ' . $e->getMessage());
            }
            header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
            exit;
        }
    }

    // Wycofanie dokumentu przez wnioskodawcę / admina
    if ($action === 'withdraw_doc' && (is_admin() || (int)$doc['created_by'] === (int)($user['id'] ?? 0))) {
        $reason = trim($_POST['withdraw_reason'] ?? 'Wycofano przez wnioskodawcę.');
        try {
            edok_withdraw($id, $reason);
            flash_set('warning', 'Dokument wycofany.');
        } catch (Throwable $e) {
            flash_set('danger', 'Błąd: ' . $e->getMessage());
        }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    // Ręczne zatwierdzenie powiązanej faktury sprzedaży w Comarch Betterfly.
    if ($action === 'betterfly_confirm') {
        if (!(is_admin() || edok_has_role('zatwierdza') || edok_has_role('ksiegowy'))) {
            flash_set('danger', 'Brak uprawnień do zatwierdzania faktur Betterfly.');
            header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
            exit;
        }
        try {
            require_once __DIR__ . '/../includes/betterfly_invoices.php';
            $row = betterfly_confirm_from_edok($id);
            flash_set('success', 'Faktura zatwierdzona w Betterfly' . (!empty($row['number']) ? ' (nr ' . $row['number'] . ').' : '.'));
        } catch (Throwable $e) {
            flash_set('danger', 'Betterfly: ' . $e->getMessage());
        }
        header('Location: ' . APP_URL . '/edok/view.php?id=' . $id);
        exit;
    }

    $doc = edok_get($id); // odśwież po ew. nieudanej próbie
}

// Powiązanie z fakturą Comarch Betterfly (jeśli dokument powstał z integracji).
$bf_link = null;
if (is_file(__DIR__ . '/../includes/betterfly_invoices.php')) {
    require_once __DIR__ . '/../includes/betterfly_invoices.php';
    if (function_exists('betterfly_invoices_migrate')) {
        try {
            betterfly_invoices_migrate();
            $bf_link = db_one("SELECT * FROM betterfly_invoices WHERE edok_doc_id=?", [$id]);
        } catch (\Throwable $e) { $bf_link = null; }
    }
}

$pin_session_until = edok_pin_session_until((int)$user['id']);
$pin_session_min   = edok_pin_session_minutes();
$PAGE_TITLE = $doc['number'] . ' — EdEK';
require_once __DIR__ . '/../includes/header.php';
$edokSeq = edokImportSeqState($id);
// Biała lista VAT i zmiana konta — tylko dla wydatków jeszcze niezapłaconych (edokPayChecks)
$payChecks = !in_array($doc['status'], ['wycofany', 'odrzucony'], true) && ($doc['status_platnosci'] ?? '') !== 'oplacony' && empty($doc['zaplacono_przed']) ? edokPayChecks($doc) : [];
foreach ($payChecks as $pc) echo '<div class="alert alert-' . ($pc['level'] === 'ok' ? 'success' : ($pc['level'] === 'danger' ? 'danger' : 'warning')) . ' py-2 mb-2 small" role="' . ($pc['level'] === 'danger' ? 'alert' : 'status') . '"><i class="bi bi-' . ($pc['level'] === 'ok' ? 'shield-check' : 'exclamation-octagon') . '" aria-hidden="true"></i> ' . h($pc['msg']) . '</div>';
if ($edokSeq) include __DIR__ . '/../modules/edok_import/view/seqBar.php';

$jest_przychod = ($doc['kierunek'] ?? 'wydatek') === 'przychod';
$steps_config = [
    'meryt'      => ['sub' => $jest_przychod ? 'Weryfikacja zgodności wpływu z rzeczywistym zdarzeniem' : 'Weryfikacja wykonania usługi/dostawy przez zleceniodawcę', 'icon' => 'bi-patch-check',       'tone' => 'blue'],
    'formal'     => ['sub' => $jest_przychod ? 'Źródło i data wpływu, powiązanie z dokumentem'          : 'NIP, stawki VAT, elementy ustawowe faktury',                 'icon' => 'bi-file-earmark-check', 'tone' => 'cyan'],
    'rachunkowa' => ['sub' => 'Przeliczenia i zgodność kwot netto/VAT/brutto',              'icon' => 'bi-calculator',         'tone' => 'amber'],
    'dekretacja' => ['sub' => $jest_przychod ? 'Rodzaj działalności, projekt/MPK przychodu'              : 'Rodzaj działalności, projekt, MPK',                          'icon' => 'bi-journal-bookmark',   'tone' => 'slate'],
    'zatwierdza' => ['sub' => $jest_przychod ? 'Zatwierdzenie do ujęcia przychodu w ewidencji'           : 'Zatwierdzenie do wypłaty i księgowania',                     'icon' => 'bi-cash-coin',          'tone' => 'emerald'],
];

// Krok "bieżący" = pierwszy niezdecydowany w kolejności — sekwencyjność obiegu
// gwarantuje, że w danej chwili jest ich co najwyżej jeden (edok_step_blocked_reason()).
$current_key = null;
if (!$is_terminal) {
    foreach (edok_step_order() as $sk) {
        $s = $doc['steps'][$sk] ?? null;
        if (!$s || !in_array($s['status'], ['ok', 'uwagi', 'odrzucono'], true)) { $current_key = $sk; break; }
    }
}
$current_cfg     = $current_key ? $steps_config[$current_key] : null;
$current_blocked = $current_key ? edok_step_blocked_reason($doc, $current_key) : null;
$current_can_act = $current_key && !$current_blocked && edok_has_role($current_key) && !$is_terminal;
$current_pending = ($current_key && !$current_blocked) ? edok_step_validation_errors($doc, $current_key) : [];
// „Weryfikuj i podpisz wszystkie etapy” — pokazywane, gdy użytkownik może podpisać ≥ 2 kolejne etapy
$sign_all_plan   = ($current_can_act && edok_pin_is_set((int)$user['id'])) ? edok_sign_all_plan($doc, (int)$user['id']) : [];
$sign_all_ok     = array_values(array_filter($sign_all_plan, fn($p) => !$p['errors']));
$show_sign_all   = count($sign_all_plan) >= 2 && !$sign_all_plan[0]['errors'];

/**
 * Pola "typowe" dla danego etapu/obszaru kontroli — to, co akceptujący
 * powinien mieć przed oczami PODEJMUJĄC decyzję, nie tylko w tle strony.
 * Wartości użytkownika escapowane pojedynczo (h()) przed złożeniem z gotowym
 * znacznikiem HTML (np. ikoną statusu) — string zwracany jest już bezpieczny
 * do wypisania wprost, bez ponownego h() przy renderowaniu.
 */
function edok_step_review_fields(string $step_key, array $doc): array {
    switch ($step_key) {
        case 'meryt':
            return [
                ['Opis', $doc['description'] !== '' ? nl2br(h($doc['description'])) : '—'],
                ['Kwota brutto', edok_korekta_danych($doc) ? 'bez zmiany kwot (korekta danych)' : h($doc['kwota_brutto']) . ' ' . h($doc['waluta'])],
                ['Dokument źródłowy', $doc['file_path']
                    ? '<span class="tw-text-emerald-600"><i class="bi bi-check-circle-fill"></i> dołączony</span>'
                    : '<span class="tw-text-red-600"><i class="bi bi-x-circle-fill"></i> brak</span>'],
            ];
        case 'formal':
            $nip = trim((string)$doc['kontrahent_nip']);
            $nip_ok = $nip === '' || edok_nip_valid($nip);
            return [
                ['Kontrahent', h($doc['kontrahent_nazwa']) ?: '—'],
                ['NIP', $nip !== ''
                    ? h($nip) . ' ' . ($nip_ok ? '<span class="tw-text-emerald-600"><i class="bi bi-check-circle-fill"></i></span>' : '<span class="tw-text-red-600"><i class="bi bi-x-circle-fill"></i> błędna suma kontrolna</span>')
                    : '—'],
                ['Numer dokumentu', $doc['nr_faktury'] !== '' ? h($doc['nr_faktury']) : '—'],
                ['Nr transakcji z bramki', ($doc['nr_transakcji_bramki'] ?? '') !== '' ? '<span class="tw-font-mono">' . h($doc['nr_transakcji_bramki']) . '</span>' : '—'],
                ['Data wystawienia', $doc['data_wystawienia'] ? date_pl($doc['data_wystawienia']) : '—'],
            ];
        case 'dekretacja':
            return [
                ['Rodzaj działalności', $doc['rodzaj_dzialalnosci']
                    ? h(EDOK_RODZAJ_DZIALALNOSCI[$doc['rodzaj_dzialalnosci']] ?? $doc['rodzaj_dzialalnosci'])
                    : '<span class="tw-text-red-600">nie uzupełniono</span>'],
                ['Projekt / MPK', ($doc['projekt'] ?: $doc['mpk']) !== '' ? h($doc['projekt'] ?: $doc['mpk']) : '—'],
            ];
        case 'zatwierdza':
            $zap = [];
            if ($doc['typ_dokumentu'] === 'proforma') {
                $zap[] = ['Proforma', '<span class="tw-text-amber-700">podstawa przedpłaty — faktura końcowa zostanie dołączona później</span>'];
            }
            if (!empty($doc['zaplacono_przed'])) {
                $zap[] = ['Zapłacono przed akceptacją', '<strong class="tw-text-amber-700">' . h(edok_zaplata_opis($doc)) . '</strong>'
                    . (edok_zaplata_do_zwrotu($doc) ? '<br><span class="tw-text-xs">Zwrot na rachunek ' . h(edok_nrb_format($doc['zwrot_rachunek'])) . '</span>' : '')
                    . ($doc['forma_zaplaty'] !== EDOK_FORMA_PROFORMA
                        ? '<br><span class="tw-text-xs">' . (!empty($doc['dowod_zaplaty_path'])
                            ? '<a href="' . APP_URL . '/edok/file.php?id=' . (int)$doc['id'] . '&type=dowod" target="_blank"><i class="bi bi-paperclip"></i> dowód zapłaty</a>'
                            : '<span class="tw-text-red-700">brak dowodu zapłaty</span>') . '</span>'
                        : '')];
            }
            return array_merge($zap, [
                ['Kontrahent', h($doc['kontrahent_nazwa']) ?: '—'],
                ['Kwota brutto', edok_korekta_danych($doc) ? 'bez zmiany kwot (korekta danych)' : h($doc['kwota_brutto']) . ' ' . h($doc['waluta'])],
            ], $doc['kierunek'] === 'przychod' ? [] : [['Tytuł przelewu', $doc['tytul_przelewu'] !== '' ? h($doc['tytul_przelewu']) : '—']]);
        default:
            return [];
    }
}
$current_review = $current_key ? edok_step_review_fields($current_key, $doc) : [];
?>
<style type="text/tailwindcss">
/* Metro UI: płasko, bez zaokrągleń i cieni, kafle, Segoe UI Light, akcent #0072c6 (kontrast ≥ 4.5:1 z bielą) */
.edok-page, .edok-wizard { font-family: 'Segoe UI', 'Segoe UI Web', system-ui, sans-serif; }
.edok-page *, .edok-wizard * { border-radius: 0 !important; box-shadow: none; }
.edok-page { @apply tw-max-w-6xl tw-mx-auto; }
.edok-topbar { @apply tw-flex tw-items-center tw-justify-between tw-flex-wrap tw-gap-3 tw-mb-4; }
.edok-topbar__title { @apply tw-flex tw-items-center tw-gap-2 tw-text-3xl tw-font-light tw-text-neutral-900; }
.edok-topbar__title code { @apply tw-text-neutral-900 tw-bg-transparent tw-text-3xl; }
.edok-actions { @apply tw-flex tw-items-center tw-gap-1 tw-flex-wrap; }

.edok-btn { @apply tw-inline-flex tw-items-center tw-gap-1.5 tw-px-3 tw-py-2 tw-text-sm tw-font-semibold tw-border-2 tw-border-solid tw-no-underline tw-cursor-pointer; }
.edok-btn-ghost   { @apply tw-bg-neutral-200 tw-border-neutral-200 tw-text-neutral-900 hover:tw-bg-neutral-300 hover:tw-border-neutral-300; }
.edok-btn-primary { @apply tw-bg-[#0072c6] tw-border-[#0072c6] tw-text-white hover:tw-bg-[#005a9e] hover:tw-border-[#005a9e]; }
.edok-btn-success { @apply tw-bg-[#128a3f] tw-border-[#128a3f] tw-text-white hover:tw-bg-[#0d6b30] hover:tw-border-[#0d6b30]; }
.edok-btn-warning { @apply tw-bg-[#b45f06] tw-border-[#b45f06] tw-text-white hover:tw-bg-[#8f4a05]; }
.edok-btn-danger  { @apply tw-bg-white tw-border-[#c4262e] tw-text-[#c4262e] hover:tw-bg-[#c4262e] hover:tw-text-white; }
.edok-btn-sm      { @apply tw-px-2 tw-py-1 tw-text-xs; }
.edok-btn:disabled { @apply tw-opacity-50 tw-cursor-not-allowed; }
.edok-page :focus-visible, .edok-wizard :focus-visible { outline: 3px solid #1d1d1d; outline-offset: 2px; }

.edok-badge { @apply tw-inline-flex tw-items-center tw-gap-1 tw-px-2 tw-py-0.5 tw-text-xs tw-font-semibold; }
.edok-badge-secondary { @apply tw-bg-neutral-300 tw-text-neutral-900; }
.edok-badge-warning   { @apply tw-bg-[#b45f06] tw-text-white; }
.edok-badge-success   { @apply tw-bg-[#128a3f] tw-text-white; }
.edok-badge-danger    { @apply tw-bg-[#c4262e] tw-text-white; }
.edok-badge-dark      { @apply tw-bg-neutral-900 tw-text-white; }

.edok-alert { @apply tw-bg-white tw-border-0 tw-border-l-[6px] tw-border-solid tw-px-4 tw-py-3 tw-text-sm tw-flex tw-items-start tw-gap-2 tw-text-neutral-900; }
.edok-alert-danger  { @apply tw-border-[#c4262e]; }
.edok-alert-warning { @apply tw-border-[#b45f06]; }

.edok-card { @apply tw-bg-neutral-100 tw-border-0 tw-border-l-[6px] tw-border-solid tw-border-[#0072c6] tw-mb-3; }
.edok-fold > summary { @apply tw-cursor-pointer tw-list-none tw-pb-3; }
.edok-fold > summary::-webkit-details-marker { display: none; }
.edok-fold > summary::after { content: '▸'; @apply tw-ml-auto tw-text-base tw-text-neutral-500; }
.edok-fold[open] > summary::after { content: '▾'; }
.edok-fold > summary:focus-visible { @apply tw-outline tw-outline-2 tw-outline-[#0072c6]; }
.edok-fold__n { @apply tw-text-sm tw-font-semibold tw-text-neutral-600 tw-bg-neutral-100 tw-px-2 tw-rounded; }
.edok-card__hd { @apply tw-flex tw-items-center tw-gap-2 tw-px-4 tw-pt-3 tw-pb-1 tw-font-light tw-text-neutral-900 tw-text-xl; }
.edok-card__bd { @apply tw-px-4 tw-pb-4 tw-pt-3; }

.edok-kv { @apply tw-w-full tw-text-sm; }
.edok-kv tr + tr td { @apply tw-pt-1.5; }
.edok-kv td:first-child { @apply tw-text-neutral-600 tw-pr-3 tw-align-top tw-w-[42%]; }
.edok-kv td:last-child { @apply tw-font-medium tw-text-neutral-900; }
.edok-amounts { @apply tw-bg-white tw-p-3 tw-mb-3; }
.edok-amounts .total { @apply tw-border-t tw-border-solid tw-border-neutral-300 tw-pt-1.5 tw-mt-1.5 tw-text-xl tw-font-light; }

/* Przebieg obiegu: pozioma oś czasu (kropki połączone linią); stan zapisany słowami, nie samym kolorem */
.edok-progress { @apply tw-h-1.5 tw-bg-neutral-300 tw-overflow-hidden; }
.edok-progress > span { @apply tw-block tw-h-full tw-bg-[#0072c6]; }
.edok-review { @apply tw-bg-white tw-p-3 tw-mb-3; }
.edok-review__hd { @apply tw-text-xs tw-font-semibold tw-uppercase tw-tracking-wide tw-text-neutral-600 tw-mb-1.5; }

.edok-history-item { @apply tw-flex tw-items-start tw-gap-2 tw-py-2 tw-border-b tw-border-solid tw-border-neutral-300 last:tw-border-0 tw-text-sm; }

.edok-wizard .modal-content { @apply tw-border-0 tw-border-t-[6px] tw-border-solid tw-border-[#0072c6]; }
.edok-wizard-hd { @apply tw-px-4 tw-py-3; }
.edok-wizard-pane { @apply tw-p-4; }
.edok-choice { @apply tw-flex-1 tw-flex tw-flex-col tw-items-center tw-gap-1 tw-bg-neutral-200 tw-border-2 tw-border-solid tw-border-neutral-200 tw-px-2 tw-py-3 tw-cursor-pointer tw-text-sm tw-font-semibold tw-text-neutral-900 tw-text-center hover:tw-bg-neutral-300 focus-within:tw-outline focus-within:tw-outline-2; }
.edok-choice small { @apply tw-block tw-text-[.7rem] tw-font-normal tw-text-neutral-700 tw-leading-tight; }
.edok-wizard-steps { @apply tw-flex tw-items-center tw-gap-2 tw-text-xs tw-text-neutral-600 tw-px-4 tw-pt-3; }
.edok-wizard-steps .is-active { @apply tw-bg-transparent tw-text-[#005a9e] tw-font-bold; }
.edok-choice input { @apply tw-sr-only; }
.edok-choice:has(input:checked).choice-ok      { @apply tw-bg-[#128a3f] tw-border-[#128a3f] tw-text-white; }
.edok-choice:has(input:checked).choice-uwagi   { @apply tw-bg-[#b45f06] tw-border-[#b45f06] tw-text-white; }
.edok-choice:has(input:checked).choice-odrzuc  { @apply tw-bg-[#c4262e] tw-border-[#c4262e] tw-text-white; }
.edok-choice:has(input:checked) small { @apply tw-text-white; }
.edok-pin-input { @apply tw-w-full tw-text-center tw-text-2xl tw-tracking-[.5em] tw-font-mono tw-border-2 tw-border-solid tw-border-neutral-500 tw-py-2 focus:tw-outline-none focus:tw-border-[#0072c6]; }
.edok-pin-input.is-invalid { @apply tw-border-[#c4262e]; }
/* Pola Bootstrapa wewnątrz strony: kwadratowe, grube obramowanie */
.edok-page .form-control, .edok-page .form-select, .edok-wizard .form-control, .edok-wizard .form-select { border: 2px solid #8a8a8a; background-color: #fff; }
.edok-page .form-control:focus, .edok-page .form-select:focus { border-color: #0072c6; box-shadow: none; }
</style>

<div class="edok-page">
<?php if (edok_is_papierowy($doc)): ?>
<div class="alert alert-light border small mb-3" role="note">
  <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>
  <strong>Obieg papierowy.</strong> Rachunek zatwierdzony na papierze — w EdEK tylko ewidencja i płatność. Decyzje etapów, cofanie i edycja danych są zablokowane;
  korekty kwot robi administrator w rejestrze rachunków umowy (przechodzą tutaj automatycznie).
</div>
<?php endif; ?>
<div class="edok-topbar">
  <div class="edok-topbar__title">
    <a href="<?= APP_URL ?>/edok/index.php" class="edok-btn edok-btn-ghost edok-btn-sm" aria-label="Wróć"><i class="bi bi-arrow-left"></i></a>
    <code><?= h($doc['number']) ?></code>
    <?= edok_status_badge($doc['status'], $doc) ?>
    <?php if (!empty($doc['zaplacono_przed'])): ?>
    <span class="edok-badge edok-badge-success" title="Faktura zapłacona przed akceptacją"><i class="bi bi-cash-coin"></i> Zapłacona <?= h(edok_zaplata_opis($doc)) ?></span>
    <?php endif; ?>
  </div>
  <?php
  $generated = edok_latest_generated_pdf($id);
  // Eksport przelewu — ten sam mechanizm co w Preliminarzu (POST na edok/preliminarz.php,
  // tam potwierdzenie NIP/rachunku przy pierwszym przelewie i pobranie pliku).
  $przelew_rachunki = edok_rachunki_list();
  $can_export_przelew = edok_przelew_exportable($doc)
      && $przelew_rachunki
      && (is_admin() || edok_has_role('zatwierdza') || (function_exists('kdok_has_role') && kdok_has_role('zatwierdza')));
  ?>
  <div class="edok-actions">
    <?php if ($can_export_przelew): ?>
    <button class="edok-btn edok-btn-success" type="button" data-bs-toggle="modal" data-bs-target="#przelewExportModal">
      <i class="bi bi-bank"></i> Eksport przelewu
    </button>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/edok/ustaw_pin.php" class="edok-btn edok-btn-ghost" title="Twój PIN EdEK"><i class="bi bi-shield-lock"></i></a>
    <?php if ($generated): ?>
    <a href="<?= APP_URL ?>/edok/file.php?id=<?= $id ?>&type=final" target="_blank" class="edok-btn edok-btn-primary">
      <i class="bi bi-file-earmark-check"></i> Dokument końcowy
    </a>
    <?php else: ?>
    <a href="<?= APP_URL ?>/edok/print.php?id=<?= $id ?>" target="_blank" class="edok-btn edok-btn-ghost">
      <i class="bi bi-printer"></i> Wydruk
    </a>
    <?php endif; ?>
    <a href="<?= APP_URL ?>/edok/print_pdf.php?id=<?= $id ?>" target="_blank" class="edok-btn edok-btn-ghost" title="PDF: dokument źródłowy + karta akceptacji, do wydruku">
      <i class="bi bi-file-earmark-pdf"></i> PDF do druku
    </a>
    <?php if (!$is_terminal && !empty($doc['zlec_rachunek_id']) && (is_admin() || edok_has_role('zatwierdza') || (int)$doc['created_by'] === (int)($user['id'] ?? 0))): ?>
    <form method="post" class="tw-inline" onsubmit="return confirm('Rachunek został zatwierdzony na papierze? Dokument przejdzie od razu do zapłaty, etapy elektroniczne zostaną pominięte.');">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="papierowy">
      <button class="edok-btn edok-btn-primary" type="submit"><i class="bi bi-file-earmark-check"></i> Zatwierdzono na papierze</button>
    </form>
    <?php endif; ?>
    <?php if (edok_has_unlock_perm() && $is_terminal && !edok_is_papierowy($doc)): ?>
    <button class="edok-btn edok-btn-ghost" type="button" data-bs-toggle="modal" data-bs-target="#unlockModal">
      <i class="bi bi-arrow-counterclockwise"></i> Cofnij decyzję
    </button>
    <?php endif; ?>
    <?php require_once dirname(__DIR__) . '/modules/edok_uepik/logic/edokUepik.php'; edokUepikMigrate(); $doc_u = db_one("SELECT uepik_at, uepik_name FROM edok_documents WHERE id = ?", [$id]); ?>
    <?php if (edokUepikWymagany($doc) && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja') || edok_has_role('zatwierdza'))): ?>
    <form method="post" action="<?= APP_URL ?>/modules/edok_uepik/router.php?_route=/mark" class="tw-inline">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="ids[]" value="<?= $id ?>">
      <input type="hidden" name="on" value="<?= empty($doc_u['uepik_at']) ? 1 : 0 ?>">
      <input type="hidden" name="back" value="<?= h((string)parse_url(APP_URL, PHP_URL_PATH) . '/edok/view.php?id=' . $id) ?>">
      <?php if (empty($doc_u['uepik_at'])): ?>
      <button class="edok-btn edok-btn-primary" type="submit" title="Zaakceptowany dokument nie jest jeszcze wpisany do UEPIK NGO"><i class="bi bi-journal-check" aria-hidden="true"></i> Wpisane do UEPIK</button>
      <?php else: ?>
      <button class="edok-btn edok-btn-ghost" type="submit" title="Wpisane <?= h(date('d.m.Y H:i', strtotime($doc_u['uepik_at']))) ?> (<?= h($doc_u['uepik_name']) ?>). Kliknij, żeby cofnąć." onclick="return confirm('Cofnąć oznaczenie „wpisane do UEPIK”?');"><i class="bi bi-journal-check" aria-hidden="true"></i> W UEPIK od <?= h(date('d.m.Y', strtotime($doc_u['uepik_at']))) ?></button>
      <?php endif; ?>
    </form>
    <?php endif; ?>
    <?php if (is_admin() && edok_is_test_number((string)$doc['number'])): ?>
    <form method="post" onsubmit="return confirm('Usunąć dokument testowy <?= h($doc['number']) ?> na stałe? Znikną też jego etapy, historia i pliki. Tego nie można cofnąć.');" class="tw-inline">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="delete_test_doc">
      <button class="edok-btn edok-btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Usuń dokument testowy</button>
    </form>
    <?php endif; ?>
    <?php if (!$is_terminal && (is_admin() || (int)$doc['created_by'] === (int)($user['id'] ?? 0))): ?>
    <form method="post" onsubmit="return confirm('Wycofać dokument z obiegu?');" class="tw-inline">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="withdraw_doc">
      <button class="edok-btn edok-btn-danger" type="submit"><i class="bi bi-x-lg"></i> Wycofaj</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if (!empty($doc['us_zob_id'])): ?>
<div class="edok-alert edok-alert-warning tw-mb-4">
  <i class="bi bi-bank2 tw-mt-0.5" aria-hidden="true"></i>
  <div>Zobowiązanie podatkowe z modułu <strong>Przelewy do US</strong> — akceptowane tam przyciskiem „Akceptuję”, bez etapów obiegu. Przelew podatkowy (kod 71) generuje się w tym module, nie w Preliminarzu.
    <a href="<?= APP_URL ?>/modules/us_przelewy/router.php?_route=/<?= (int)$doc['us_zob_id'] ?>">Otwórz zobowiązanie</a></div>
</div>
<?php endif; ?>

<?php if ($errors): ?>
<div class="edok-alert edok-alert-danger tw-mb-4">
  <i class="bi bi-exclamation-triangle-fill tw-mt-0.5"></i>
  <ul class="tw-mb-0 tw-pl-4"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<?php if ($bf_link):
  $bf_sales     = ($bf_link['direction'] ?? 'sales') === 'sales';
  $bf_confirmed = (int)($bf_link['doc_status'] ?? 0) === 1;
  $bf_can       = is_admin() || edok_has_role('zatwierdza') || edok_has_role('ksiegowy');
?>
<div class="edok-card tw-mb-4">
  <div class="edok-card__hd"><i class="bi bi-receipt"></i> Comarch Betterfly
    <span class="edok-badge edok-badge-secondary"><?= $bf_sales ? 'Faktura sprzedaży' : 'Faktura zakupu' ?></span>
  </div>
  <div class="edok-card__bd tw-text-sm tw-flex tw-items-center tw-justify-between tw-flex-wrap tw-gap-2">
    <div class="tw-text-slate-600">
      <?php if (!empty($bf_link['number'])): ?>Numer: <strong><?= h($bf_link['number']) ?></strong> · <?php endif; ?>
      Dokument:
      <span class="edok-badge <?= $bf_confirmed ? 'edok-badge-success' : 'edok-badge-warning' ?>">
        <?= $bf_confirmed ? 'zatwierdzona' : 'bufor' ?>
      </span>
      · Płatność: <?= h(betterfly_payment_status_label((int)($bf_link['payment_status'] ?? 0))) ?>
    </div>
    <?php if ($bf_sales && !$bf_confirmed): ?>
      <?php if ($bf_can): ?>
      <form method="post" onsubmit="return confirm('Zatwierdzić fakturę w Betterfly? Operacja jest nieodwracalna.');" class="tw-inline">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="betterfly_confirm">
        <button class="edok-btn edok-btn-success" type="submit">
          <i class="bi bi-check2-circle"></i> Zatwierdź w Betterfly
        </button>
      </form>
      <?php else: ?>
      <span class="tw-text-slate-400 tw-text-xs">Zatwierdzenie po akceptacji obiegu (rola: zatwierdzający / księgowy).</span>
      <?php endif; ?>
    <?php elseif ($bf_sales && $bf_confirmed): ?>
      <span class="edok-badge edok-badge-success"><i class="bi bi-check2-all"></i> Zatwierdzona w Betterfly</span>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

    <!-- Przebieg obiegu: pozioma oś czasu -->
<style>
.edok-tl{list-style:none;margin:0 0 1.25rem;padding:.75rem .5rem .5rem;display:flex;background:#fff;border:1px solid #dee2e6}
.edok-tl__item{position:relative;flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center;text-align:center;padding:0 .4rem}
.edok-tl__item::before{content:"";position:absolute;top:1.125rem;top:calc(1.25rem - 2px);left:-50%;width:100%;height:4px;background:#c8c8c8;z-index:0}
.edok-tl__item:first-child::before{display:none}
.edok-tl__item.is-done::before,.edok-tl__item.is-uwagi::before,.edok-tl__item.is-rejected::before,.edok-tl__item.is-current::before{background:#128a3f}
.edok-tl__dot{position:relative;z-index:1;width:2.5rem;height:2.5rem;border-radius:50% !important;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:1rem;background:#fff;color:#595959;border:3px solid #c8c8c8}
.edok-tl__item.is-done .edok-tl__dot{background:#128a3f;border-color:#128a3f;color:#fff}
.edok-tl__dot .bi{font-size:1.35rem;line-height:1;-webkit-text-stroke:1px currentColor}
.edok-tl__item.is-uwagi .edok-tl__dot{background:#b45f06;border-color:#b45f06;color:#fff}
.edok-tl__item.is-rejected .edok-tl__dot{background:#c4262e;border-color:#c4262e;color:#fff}
.edok-tl__item.is-current .edok-tl__dot{background:#0072c6;border-color:#0072c6;color:#fff;box-shadow:0 0 0 5px rgba(0,114,198,.2)}
.edok-tl__name{display:block;margin-top:.45rem;font-size:.8rem;font-weight:600;line-height:1.25;color:#1d1d1d}
.edok-tl__state{display:block;margin-top:.15rem;font-size:.72rem;font-weight:600}
.edok-tl__item.is-done .edok-tl__state{color:#0f6b31}.edok-tl__item.is-uwagi .edok-tl__state{color:#8a4700}
.edok-tl__item.is-rejected .edok-tl__state{color:#a20025}.edok-tl__item.is-current .edok-tl__state{color:#005a9e}
.edok-tl__item.is-blocked .edok-tl__state{color:#595959;font-weight:400}
.edok-tl__who{display:block;font-size:.7rem;color:#495057}
.edok-tl__note{display:block;margin-top:.25rem;font-size:.7rem;background:#fff4e5;border-left:3px solid #b45f06;padding:.15rem .35rem;text-align:left}
@media (max-width:767.98px){
  .edok-tl{flex-direction:column;padding:.5rem .75rem}
  .edok-tl__item{flex-direction:row;align-items:flex-start;text-align:left;gap:.6rem;padding:0 0 .9rem}
  .edok-tl__item::before{top:-50%;left:1.0rem;width:4px;height:100%}
  .edok-tl__dot{flex:0 0 2.25rem}
  .edok-tl__name{margin-top:.1rem}
}
</style>
<ol class="edok-tl" aria-label="Przebieg obiegu akceptacji">
  <?php $n = 0; foreach ($steps_config as $sk => $cfg): $n++;
    $s = $doc['steps'][$sk] ?? null;
    $decided = $s && in_array($s['status'], ['ok', 'uwagi', 'odrzucono'], true);
    if (edok_is_papierowy($doc))                { $cls = 'is-done';     $icon = 'bi-file-earmark-text';  $state = 'Akceptacja papierowa'; }
    elseif ($s && $s['status'] === 'ok')        { $cls = 'is-done';     $icon = 'bi-check-lg';           $state = 'Zaakceptowano'; }
    elseif ($s && $s['status'] === 'odrzucono') { $cls = 'is-rejected'; $icon = 'bi-x-lg';               $state = 'Odrzucono, obieg zatrzymany'; }
    elseif ($s && $s['status'] === 'uwagi')     { $cls = 'is-uwagi';    $icon = 'bi-exclamation-lg';     $state = 'Zaakceptowano z uwagami'; }
    elseif ($doc['status'] === 'zaakceptowany') { $cls = 'is-done';     $icon = 'bi-check-lg';           $state = 'Zaakceptowano bez obiegu etapowego'; }
    elseif ($sk === $current_key && !$is_terminal) { $cls = 'is-current'; $icon = (string)$n;            $state = 'Teraz: czeka na decyzję'; }
    else                                        { $cls = 'is-blocked';  $icon = (string)$n;              $state = $is_terminal ? 'Nie dotyczy' : 'Czeka'; }
    $who = $decided ? trim(($s['user_name'] ?? '') . ($s['decided_at'] ? ', ' . date('d.m.Y H:i', strtotime($s['decided_at'])) : '')) : '';
  ?>
  <li class="edok-tl__item <?= $cls ?>"<?= $cls === 'is-current' ? ' aria-current="step"' : '' ?>>
    <span class="edok-tl__dot" aria-hidden="true"><?php if (str_starts_with($icon, 'bi-')): ?><i class="bi <?= $icon ?>"></i><?php else: ?><?= h($icon) ?><?php endif; ?></span>
    <span>
      <span class="edok-tl__name"><span class="visually-hidden">Etap <?= $n ?>: </span><?= h(edok_step_label($sk, $doc)) ?></span>
      <span class="edok-tl__state"><?= h($state) ?></span>
      <?php if ($who !== ''): ?><span class="edok-tl__who"><?= h($who) ?></span><?php endif; ?>
      <?php if ($decided && trim((string)($s['notes'] ?? '')) !== ''): ?><span class="edok-tl__note"><?= nl2br(h($s['notes'])) ?></span><?php endif; ?>
    </span>
  </li>
  <?php endforeach; ?>
</ol>

<div class="tw-grid tw-grid-cols-1 lg:tw-grid-cols-12 tw-gap-4">
  <div class="lg:tw-col-span-5">
    <!-- Karta dokumentu -->
    <div class="edok-card">
      <div class="edok-card__hd"><i class="bi bi-file-earmark-text"></i> <?= h(EDOK_TYPES[$doc['typ_dokumentu']] ?? $doc['typ_dokumentu']) ?></div>
      <div class="edok-card__bd">
        <table class="edok-kv tw-mb-3">
          <tbody>
            <tr><td>Kontrahent</td><td><?= $ie('kontrahent_nazwa', h($doc['kontrahent_nazwa'])) ?></td></tr>
            <?php if ($doc['kontrahent_nip'] || $inline_can): ?><tr><td>NIP</td><td class="tw-font-mono"><?= $ie('kontrahent_nip', h($doc['kontrahent_nip'])) ?></td></tr><?php endif; ?>
            <tr><td>Numer dokumentu</td><td class="tw-font-mono"><?= $ie('nr_faktury', h($doc['nr_faktury'])) ?></td></tr>
            <?php if ($doc['data_wystawienia'] || $inline_can): ?><tr><td>Data wystawienia</td><td><?= $ie('data_wystawienia', $doc['data_wystawienia'] ? date_pl($doc['data_wystawienia']) : '') ?></td></tr><?php endif; ?>
            <?php if ($doc['data_sprzedazy']): ?><tr><td>Data sprzedaży/wykonania</td><td><?= $ie('data_sprzedazy', date_pl($doc['data_sprzedazy'])) ?></td></tr><?php endif; ?>
            <?php if ($doc['data_wplywu'] || $inline_can): ?><tr><td>Data wpływu</td><td><?= $ie('data_wplywu', $doc['data_wplywu'] ? date_pl($doc['data_wplywu']) : '') ?></td></tr><?php endif; ?>
            <?php if ($doc['okres'] !== ''): ?><tr><td>Okres wynagrodzenia</td><td><?= h(edok_okres_label($doc['okres'])) ?></td></tr><?php endif; ?>
            <?php if ($doc['umowa_numer'] !== ''): ?>
            <tr><td><?= $doc['kierunek'] === 'przychod' ? 'Wpływ na podstawie umowy' : 'Umowa nr' ?></td><td class="tw-font-mono">
              <?php if ($doc['contract_type'] && $doc['contract_id']): ?><a href="<?= APP_URL ?>/contracts/<?= h($doc['contract_type']) ?>/view.php?id=<?= (int)$doc['contract_id'] ?>"><?= h($doc['umowa_numer']) ?></a><?php else: ?><?= h($doc['umowa_numer']) ?><?php endif; ?>
            </td></tr>
            <?php endif; ?>
            <?php if ($doc['kwota_do_wyplaty'] !== ''): ?><tr><td>Kwota do wypłaty</td><td class="tw-font-mono"><?= h($doc['kwota_do_wyplaty']) ?> <?= h($doc['waluta']) ?> <span class="tw-text-xs tw-text-slate-500">(brutto <?= h($doc['kwota_brutto']) ?>)</span></td></tr><?php endif; ?>
            <?php if (!empty($doc['zaplacono_przed'])): ?>
            <tr><td>Zapłacono przed akceptacją</td><td><?= h(edok_zaplata_opis($doc)) ?>
              <?php if (edok_zaplata_do_zwrotu($doc)): ?><div class="tw-text-xs tw-font-mono"><?= h(edok_nrb_format($doc['zwrot_rachunek'])) ?></div><?php endif; ?>
              <?php if ($doc['forma_zaplaty'] !== EDOK_FORMA_PROFORMA): ?>
              <div class="tw-text-xs">
                <?php if (!empty($doc['dowod_zaplaty_path'])): ?>
                <a href="<?= APP_URL ?>/edok/file.php?id=<?= $id ?>&type=dowod" target="_blank"><i class="bi bi-paperclip"></i> Dowód zapłaty</a>
                <?php else: ?>
                <span class="tw-text-amber-700"><i class="bi bi-exclamation-triangle"></i> brak dowodu zapłaty</span>
                <?php endif; ?>
              </div>
              <?php endif; ?>
            </td></tr>
            <?php endif; ?>
            <?php if (!empty($doc['proforma_id']) && ($pf = edok_get((int)$doc['proforma_id']))): ?>
            <tr><td>Rozlicza proformę</td><td>
              <a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$pf['id'] ?>"><?= h($pf['number']) ?></a> · nr <?= h($pf['nr_faktury']) ?> · <?= h($pf['kwota_brutto']) ?> <?= h($pf['waluta']) ?>
              <?php if (($pf['status_platnosci'] ?: 'nowy') !== 'oplacony'): ?>
              <div class="tw-text-xs tw-text-amber-700"><i class="bi bi-exclamation-triangle"></i> Proforma nie ma jeszcze statusu „Opłacony”.</div>
              <?php endif; ?>
              <?php if (abs(_edok_kwota_float((string)$pf['kwota_brutto']) - _edok_kwota_float((string)$doc['kwota_brutto'])) >= 0.01): ?>
              <div class="tw-text-xs tw-text-red-700"><i class="bi bi-exclamation-triangle"></i> Kwota różni się od proformy o <?= number_format(_edok_kwota_float((string)$doc['kwota_brutto']) - _edok_kwota_float((string)$pf['kwota_brutto']), 2, ',', ' ') ?> — dopłatę lub nadpłatę rozlicz osobno.</div>
              <?php endif; ?>
            </td></tr>
            <?php endif; ?>
            <?php if ($doc['typ_dokumentu'] === 'proforma'): $pf_fak = edok_proforma_faktura($id); ?>
            <tr><td>Faktura końcowa</td><td>
              <?php if ($pf_fak): ?>
              <a href="<?= APP_URL ?>/edok/view.php?id=<?= (int)$pf_fak['id'] ?>"><?= h($pf_fak['number']) ?></a> · nr <?= h($pf_fak['nr_faktury']) ?>
              <?php else: ?>
              <span class="tw-text-amber-700"><i class="bi bi-hourglass-split"></i> jeszcze nie dołączona</span>
              <?php if (is_admin() || edok_has_role('upload')): ?> · <a href="<?= APP_URL ?>/edok/add.php">dodaj fakturę</a> i wskaż tę proformę<?php endif; ?>
              <?php endif; ?>
            </td></tr>
            <?php endif; ?>
            <?php if ($doc['kierunek'] === 'przychod' && $doc['zrodlo_przychodu']): ?>
            <tr><td>Źródło przychodu</td><td><?= $ie('zrodlo_przychodu', h($doc['zrodlo_przychodu'])) ?></td></tr>
            <?php endif; ?>
            <?php if ($doc['tytul_przelewu'] && $doc['kierunek'] !== 'przychod'): ?>
            <tr>
              <td>Tytuł przelewu</td>
              <td>
                <span class="tw-font-mono tw-text-xs" id="tytul_przelewu_view"><?= h($doc['tytul_przelewu']) ?></span>
                <button type="button" class="tw-text-blue-600 tw-ml-1" title="Kopiuj"
                  onclick="navigator.clipboard.writeText(document.getElementById('tytul_przelewu_view').textContent)">
                  <i class="bi bi-clipboard"></i>
                </button>
              </td>
            </tr>
            <?php endif; ?>
          </tbody>
        </table>

        <div class="edok-amounts">
          <table class="edok-kv">
            <tbody>
              <?php if (!edok_przychod_prosty($doc)): ?>
              <tr><td>Netto</td><td class="tw-text-right tw-font-mono"><?= $ie('kwota_netto', h($doc['kwota_netto'])) ?></td></tr>
              <tr><td>VAT</td><td class="tw-text-right tw-font-mono"><?= $ie('kwota_vat', h($doc['kwota_vat'])) ?></td></tr>
              <?php endif; ?>
              <tr class="total"><td><?= edok_przychod_prosty($doc) ? 'Kwota' : 'Brutto' ?></td><td class="tw-text-right tw-font-mono"><?= $ie('kwota_brutto', edok_korekta_danych($doc) ? '<span class="tw-font-sans tw-text-sm">bez zmiany kwot (korekta danych)</span>' : h($doc['kwota_brutto']) . ' ' . h($doc['waluta'])) ?></td></tr>
            </tbody>
          </table>
        </div>

        <?php if ($doc['description'] || $inline_can): ?>
        <p class="tw-text-sm tw-mb-3"><strong><?= $doc['kierunek'] === 'przychod' ? 'Opis przychodu:' : 'Opis wydatku:' ?></strong> <?= $ie('description', nl2br(h($doc['description']))) ?></p>
        <?php endif; ?>

        <?php if ($doc['file_path']): ?>
        <a href="<?= APP_URL ?>/edok/file.php?id=<?= $id ?>" target="_blank" class="edok-btn edok-btn-ghost edok-btn-sm">
          <i class="bi bi-file-earmark-pdf"></i> Dokument źródłowy
        </a>
        <?php endif; ?>
      </div>
    </div>

    <!-- Dekretacja -->
    <div class="edok-card">
      <div class="edok-card__hd"><i class="bi bi-journal-bookmark"></i> Dekretacja</div>
      <div class="edok-card__bd">
        <?php $dek_edit = $inline_can && !$locked_dekretacja; if ($doc['rodzaj_dzialalnosci'] || $doc['projekt'] || $doc['mpk'] || $dek_edit): ?>
        <table class="edok-kv">
          <tbody>
            <?php if ($dek_edit): ?><tr><td>Rodzaj i działanie</td><td><?= $ie('dzialanie', $doc['rodzaj_dzialalnosci'] ? h(edok_transfer_label_klasyfikacja((string)$doc['rodzaj_dzialalnosci'], (string)$doc['projekt'])) : '') ?></td></tr><?php endif; ?>
            <?php if ($doc['rodzaj_dzialalnosci'] && !$dek_edit): ?><tr><td>Rodzaj działalności</td><td><?= $ie('rodzaj_dzialalnosci', $doc['rodzaj_dzialalnosci'] ? h(EDOK_RODZAJ_DZIALALNOSCI[$doc['rodzaj_dzialalnosci']] ?? $doc['rodzaj_dzialalnosci']) : '') ?></td></tr><?php endif; ?>
            <?php if ($doc['projekt'] && !$dek_edit): ?><tr><td>Projekt / działanie</td><td class="tw-font-mono"><?= $ie('projekt', $doc['projekt'] !== '' ? h((function ($d) { require_once dirname(__DIR__) . '/modules/edok_dzialania/logic/edokDzialania.php'; return edokDzLabel((string)$d['projekt'], (string)$d['rodzaj_dzialalnosci']); })($doc)) : '') ?></td></tr><?php endif; ?>
            <?php require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php'; $pdz = edokPodzialGet($id); if ($pdz): ?>
            <tr><td>Podział kwoty</td><td><ul class="tw-list-none tw-p-0 tw-m-0"><?php foreach ($pdz as $c): ?><li class="tw-flex tw-justify-between tw-gap-3"><span><?= h(edok_transfer_label_klasyfikacja((string)$c['rodzaj'], (string)$c['projekt'])) ?></span><span class="tw-font-mono"><?= number_format((float)$c['kwota'], 2, ',', ' ') ?></span></li><?php endforeach; ?></ul></td></tr>
            <?php endif; ?>
            <?php if ($doc['mpk'] || $dek_edit): ?><tr><td>MPK</td><td class="tw-font-mono"><?= $ie('mpk', h($doc['mpk'])) ?></td></tr><?php endif; ?>
          </tbody>
        </table>
        <?php else: ?>
        <p class="tw-text-sm tw-text-slate-500 tw-mb-0">Nie uzupełniono — wymagane przed zaakceptowaniem etapu „Dekretacja i alokacja kosztów lub przychodu”.</p>
        <?php endif; ?>
        <?php require_once __DIR__ . '/../modules/edok_podzial/logic/edokPodzial.php'; edokPodzialMigrate();
        require_once __DIR__ . '/../modules/edok_przeniesienia/logic/edokPrzeniesienia.php';
        // Jedno wejście do zmian dekretacji (polecenie 2026-12-01): „Zmień dekretację”. Gdy można edytować — od razu okienko
        // z działaniami i podziałem; gdy dekretacja zatwierdzona — wybór: przeniesienie kosztu, rozrachunek, reklasyfikacja (administrator).
        $rozr = (int)(db_one("SELECT rozrachunek FROM edok_documents WHERE id = ?", [$id])['rozrachunek'] ?? 0) === 1;
        $dkRole = is_admin() || edok_has_role('upload') || edok_has_role('dekretacja');
        $dkLive = !in_array($doc['status'], ['odrzucony', 'wycofany'], true) && abs(_edok_kwota_float((string)$doc['kwota_brutto'])) >= 0.01;
        [$pdzOk, $pdzPin] = edokPodzialMozna($doc);
        $dkEdit   = $dkRole && $dkLive && $pdzOk;
        $dkPrz    = $dkLive && edokPrzCanMove() && edokPrzDocBlocked($doc) === null;
        $dkRozr   = $dkRole && $dkLive && ($doc['kierunek'] ?? 'wydatek') !== 'przychod' && !$rozr;
        $dkReklas = is_admin() && $dkLive;
        ?>
        <?php if ($rozr): ?>
        <form method="post" class="tw-mt-2 tw-text-sm">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="rozrachunek"><input type="hidden" name="on" value="">
          <span class="badge text-bg-info">Rozrachunek, nie koszt</span><?php if ($dkRole): ?> <button type="submit" class="btn btn-link btn-sm p-0">licz jako koszt</button><?php endif; ?>
          <?= edokRozrachunekHtml($doc) ?>
        </form>
        <?php endif; ?>
        <?php if ($dkEdit || $dkPrz || $dkRozr || $dkReklas): ?>
        <button type="button" class="edok-btn edok-btn-ghost tw-mt-3" data-bs-toggle="modal" data-bs-target="<?= $dkEdit ? '#podzialModal' : '#dekChooser' ?>"><i class="bi bi-journal-bookmark" aria-hidden="true"></i> Zmień dekretację</button>
        <?php endif; ?>
        <?php if (!$dkEdit && ($dkPrz || $dkRozr || $dkReklas)): ?>
        <div class="modal fade" id="dekChooser" tabindex="-1" aria-labelledby="dekChooserT" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border:0;border-top:6px solid #1E6DFF;border-radius:0">
              <div class="modal-header"><h2 class="modal-title h6 mb-0" id="dekChooserT">Zmień dekretację <?= h($doc['number']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button></div>
              <div class="modal-body">
                <p class="small text-muted">Dekretacja jest zatwierdzona, więc zwykła edycja nie jest możliwa. Wybierz, co chcesz zrobić.</p>
                <div class="list-group">
                  <?php if ($dkPrz): ?>
                  <button type="button" class="list-group-item list-group-item-action" data-dek-next="#przAddModal"><strong><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Przenieś część kosztu</strong><div class="small text-muted">Na inne działanie, z uzasadnieniem i PIN-em. Dekretacja zostaje, przeniesienie trafia do rejestru.</div></button>
                  <?php endif; ?>
                  <?php if ($dkRozr): ?>
                  <form method="post" class="m-0"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="rozrachunek"><input type="hidden" name="on" value="1">
                    <button type="submit" class="list-group-item list-group-item-action w-100 text-start"><strong><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Rozrachunek, nie koszt</strong><div class="small text-muted">Np. ZUS części pracownika: kwota jest już w brutto rachunków, nie liczy się drugi raz.</div></button></form>
                  <?php endif; ?>
                  <?php if ($dkReklas): ?>
                  <button type="button" class="list-group-item list-group-item-action" data-dek-next="#reklasModal"><strong class="text-danger"><i class="bi bi-shield-exclamation" aria-hidden="true"></i> Reklasyfikacja (wyjątek, administrator)</strong><div class="small text-muted">Zmiana działań mimo zatwierdzonej dekretacji, z powodem i PIN-em.</div></button>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </div>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
          var ch = document.getElementById('dekChooser'); if (!ch) return; document.body.appendChild(ch);
          ch.querySelectorAll('[data-dek-next]').forEach(function (b) {
            b.addEventListener('click', function () {
              var next = document.querySelector(b.dataset.dekNext); if (!next) return;
              ch.addEventListener('hidden.bs.modal', function h() { ch.removeEventListener('hidden.bs.modal', h); bootstrap.Modal.getOrCreateInstance(next).show(); });
              bootstrap.Modal.getOrCreateInstance(ch).hide();
            });
          });
        });
        </script>
        <?php endif; ?>
        <?php if ($dkEdit): ?>
        <div class="modal fade" id="podzialModal" tabindex="-1" aria-labelledby="podzialModalT" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered modal-lg">
            <form method="post" class="modal-content" style="border:0;border-top:6px solid #1E6DFF;border-radius:0">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="podzial_save">
              <div class="modal-header"><h2 class="modal-title h6 mb-0" id="podzialModalT">Dekretacja: <?= h($doc['kwota_brutto']) ?> <?= h($doc['waluta'] ?: 'PLN') ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button></div>
              <div class="modal-body">
                <p class="small text-muted">Wybierz działanie. Żeby podzielić kwotę, dodaj kolejne działanie i wpisz kwoty części (wiersz bez kwoty dostanie resztę). Rozrachunek (składowa rachunków) jest na końcu listy.</p>
                <?php $pdzZus = $doc['rodzaj_dzialalnosci'] === '' ? edokPodzialZusUs($doc) : null;
                $pdzRows = edokPodzialGet($id) ?: ($doc['rodzaj_dzialalnosci'] !== '' ? [['rodzaj' => $doc['rodzaj_dzialalnosci'], 'projekt' => $doc['projekt'], 'kwota' => null]] : ($pdzZus['rows'] ?? []));
                if ($pdzZus): ?><p class="small text-success"><i class="bi bi-lightbulb" aria-hidden="true"></i> Podpowiedź: podział <?= h($pdzZus['why']) ?>.</p><?php endif;
                echo edokPodzialWidget('podzialW', _edok_kwota_float((string)$doc['kwota_brutto']), $pdzRows); ?>
                <?php if ($pdzPin && edok_pin_session_until((int)$user['id']) <= 0): ?>
                <label class="form-label small fw-semibold mt-3" for="pdz_pin">PIN EdEK (dokument jest zaakceptowany)</label>
                <input type="password" class="form-control form-control-sm" id="pdz_pin" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required style="max-width:10rem">
                <?php endif; ?>
              </div>
              <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button><button type="submit" class="btn btn-primary">Zapisz</button></div>
            </form>
          </div>
        </div>
        <script>document.addEventListener('DOMContentLoaded', function () { var m = document.getElementById('podzialModal'); if (m) document.body.appendChild(m); });</script>
        <?php elseif ($dkReklas): ?>
        <div class="modal fade" id="reklasModal" tabindex="-1" aria-labelledby="reklasModalT" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered modal-lg">
            <form method="post" class="modal-content" style="border:0;border-top:6px solid #a20025;border-radius:0">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="reklasyfikacja">
              <div class="modal-header"><h2 class="modal-title h6 mb-0" id="reklasModalT">Reklasyfikacja dokumentu <?= h($doc['number']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Anuluj"></button></div>
              <div class="modal-body">
                <div class="alert alert-warning small py-2">Dekretacja jest już zatwierdzona. Reklasyfikacja to wyjątek: zmienia działania mimo decyzji, a wpis z powodem trafi do historii dokumentu i na wydruk karty akceptacji.</div>
                <?php $rkRows = edokPodzialGet($id) ?: [['rodzaj' => $doc['rodzaj_dzialalnosci'], 'projekt' => $doc['projekt'], 'kwota' => null]];
                echo edokPodzialWidget('reklasW', _edok_kwota_float((string)$doc['kwota_brutto']), $rkRows); ?>
                <label class="form-label small fw-semibold mt-3" for="rk_powod">Powód reklasyfikacji</label>
                <textarea class="form-control form-control-sm" id="rk_powod" name="powod" rows="2" minlength="10" maxlength="1000" required placeholder="Na przykład: błędne przypisanie do projektu, korekta po uzgodnieniu z księgową"></textarea>
                <?php if (edok_pin_session_until((int)$user['id']) <= 0): ?>
                <label class="form-label small fw-semibold mt-3" for="rk_pin">PIN EdEK</label>
                <input type="password" class="form-control form-control-sm" id="rk_pin" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" required style="max-width:10rem">
                <?php endif; ?>
              </div>
              <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button><button type="submit" class="btn btn-danger">Zapisz reklasyfikację</button></div>
            </form>
          </div>
        </div>
        <script>document.addEventListener('DOMContentLoaded', function () { var m = document.getElementById('reklasModal'); if (m) document.body.appendChild(m); });</script>
        <?php endif; ?>
      </div>
    </div>

    <?php // Przeniesienia kosztu między działalnością odpłatną, nieodpłatną i projektami (modules/edok_przeniesienia)
    include __DIR__ . '/../modules/edok_przeniesienia/view/docCard.php'; ?>

    <?php if (!$is_terminal && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))): ?>
    <button class="edok-btn edok-btn-ghost tw-mb-4" type="button" data-bs-toggle="modal" data-bs-target="#metaModal">
      <i class="bi bi-pencil" aria-hidden="true"></i> Edytuj dane dokumentu
    </button>
    <?php // Okienko edycji: przenoszone skryptem do <body> (poza kontenery strony), w trybie „opis po kolei” otwiera się samo. ?>
    <div class="modal fade edok-wizard" id="metaModal" tabindex="-1" aria-labelledby="metaModalTitle" aria-hidden="true"<?= $edokSeq ? ' data-auto-open="1"' : '' ?>>
     <div class="modal-dialog modal-lg modal-dialog-scrollable">
      <form method="post" class="modal-content" id="metaForm" enctype="multipart/form-data">
        <div class="modal-header">
          <h5 class="modal-title" id="metaModalTitle">Edytuj dane dokumentu <?= h($doc['number']) ?></h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
        </div>
        <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="update_meta">

        <div class="tw-mb-2">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Opis <?= $locked_meryt ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
          <textarea name="description" class="form-control form-control-sm" rows="2" <?= $locked_meryt ? 'readonly' : '' ?>><?= h($doc['description']) ?></textarea>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-sm-8">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Kontrahent <?= $locked_formal ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
            <input type="text" name="kontrahent_nazwa" class="form-control form-control-sm" value="<?= h($doc['kontrahent_nazwa']) ?>" <?= $locked_formal ? 'readonly' : '' ?>>
          </div>
          <div class="col-sm-4">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">NIP</label>
            <input type="text" name="kontrahent_nip" class="form-control form-control-sm" value="<?= h($doc['kontrahent_nip']) ?>" <?= $locked_formal ? 'readonly' : '' ?>>
          </div>
        </div>
        <div class="tw-mb-2">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Numer dokumentu</label>
          <input type="text" name="nr_faktury" class="form-control form-control-sm" value="<?= h($doc['nr_faktury']) ?>" <?= $locked_formal ? 'readonly' : '' ?>>
        </div>
        <div class="tw-mb-2">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Nr transakcji z bramki płatności</label>
          <input type="text" name="nr_transakcji_bramki" class="form-control form-control-sm font-monospace" maxlength="80" value="<?= h($doc['nr_transakcji_bramki'] ?? '') ?>" placeholder="DotPay / PayU / Przelewy24">
        </div>
        <?php if ($doc['kierunek'] === 'przychod'): ?>
        <div class="tw-mb-2">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Źródło przychodu <?= $locked_formal ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
          <input type="text" name="zrodlo_przychodu" class="form-control form-control-sm" value="<?= h($doc['zrodlo_przychodu']) ?>" <?= $locked_formal ? 'readonly' : '' ?>>
        </div>
        <?php $wu_ref = ($doc['contract_type'] && $doc['contract_id']) ? edok_umowa_find((string)$doc['contract_type'], (int)$doc['contract_id']) : null; ?>
        <div class="tw-mb-2">
          <input type="hidden" name="wplyw_umowa_present" value="1">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="wplyw_umowa" value="1" id="wu_check" <?= $wu_ref ? 'checked' : '' ?> <?= $locked_formal ? 'disabled' : '' ?> onchange="if (this.checked) edokUmowaOpen('wu'); else edokUmowaClear('wu');">
            <label class="form-check-label tw-text-xs tw-font-semibold tw-text-slate-600" for="wu_check">Wpływ na podstawie umowy <?= $locked_formal ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
          </div>
          <input type="hidden" name="wplyw_umowa_type" id="wu_type" value="<?= h($wu_ref ? $doc['contract_type'] : '') ?>"><input type="hidden" name="wplyw_umowa_id" id="wu_id" value="<?= h($wu_ref ? (string)$doc['contract_id'] : '') ?>">
          <div class="small"><span id="wu_label" class="fw-semibold"><?= $wu_ref ? h($wu_ref['numer'] . ' — ' . ($wu_ref['strona'] ?: $wu_ref['numer_umowy']) . ' (' . $wu_ref['contract_type_label'] . ')') : '' ?></span>
            <?php if (!$locked_formal): ?><button type="button" class="btn btn-sm btn-link p-0 ms-1" onclick="edokUmowaOpen('wu')">wskaż / zmień umowę</button><?php endif; ?></div>
        </div>
        <?php endif; ?>
        <?php $prosty_wplyw = edok_przychod_prosty($doc); ?>
        <div class="row g-2 mb-2">
          <div class="col-sm-4"<?= $prosty_wplyw ? ' style="display:none"' : '' ?>>
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Netto <?= $locked_rachunkowa ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
            <input type="text" id="e_netto" name="kwota_netto" class="form-control form-control-sm font-monospace text-end" value="<?= h($doc['kwota_netto']) ?>" <?= $locked_rachunkowa ? 'readonly' : 'oninput="edokViewRecalc()"' ?>>
          </div>
          <div class="col-sm-4"<?= $prosty_wplyw ? ' style="display:none"' : '' ?>>
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">VAT</label>
            <input type="text" id="e_vat" name="kwota_vat" class="form-control form-control-sm font-monospace text-end" value="<?= h($doc['kwota_vat']) ?>" <?= $locked_rachunkowa ? 'readonly' : 'oninput="edokViewRecalc()"' ?>>
          </div>
          <div class="col-sm-4">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1"><?= $prosty_wplyw ? 'Kwota' : 'Brutto' ?></label>
            <input type="text" id="e_brutto" name="kwota_brutto" class="form-control form-control-sm font-monospace text-end fw-semibold" value="<?= h($doc['kwota_brutto']) ?>" <?= $locked_rachunkowa ? 'readonly' : '' ?>>
          </div>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-sm-6">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Rodzaj działalności <?= $locked_dekretacja ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
            <select name="rodzaj_dzialalnosci" class="form-select form-select-sm" <?= $locked_dekretacja ? 'disabled' : '' ?>>
              <option value="">— wybierz —</option>
              <?php foreach (EDOK_RODZAJ_DZIALALNOSCI as $k => $l): ?>
              <option value="<?= h($k) ?>" <?= $doc['rodzaj_dzialalnosci'] === $k ? 'selected' : '' ?>><?= h($l) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if ($locked_dekretacja): ?><input type="hidden" name="rodzaj_dzialalnosci" value="<?= h($doc['rodzaj_dzialalnosci']) ?>"><?php endif; ?>
          </div>
          <div class="col-sm-6">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">Projekt / działanie</label>
            <input type="text" name="projekt" class="form-control form-control-sm" value="<?= h($doc['projekt']) ?>" <?= $locked_dekretacja ? 'readonly' : '' ?>>
          </div>
        </div>
        <?php if ($doc['kierunek'] === 'wydatek'): ?>
        <?php $zp_vals = $doc; $zp_locked = $locked_rachunkowa; $zp_doc_id = $id; $zp_typ = $doc['typ_dokumentu']; $zp_ksef = trim((string)($doc['ksef_reference'] ?? '')) !== ''; include __DIR__ . '/_zaplata_fields.php'; ?>
        <?php endif; ?>
        <?php if (in_array($doc['typ_dokumentu'], ['rachunek', 'rachunek_zlecenie', 'lista_plac'], true) && $doc['kierunek'] === 'wydatek'): ?>
        <div class="row g-2 mb-2">
          <div class="col-sm-4">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1" for="e_okres">Okres wynagrodzenia <?= $locked_rachunkowa ? '<i class="bi bi-lock-fill tw-text-slate-400"></i>' : '' ?></label>
            <?= edok_okres_select_html('okres', 'e_okres', (string)$doc['okres'], $locked_rachunkowa ? 'disabled' : '') ?>
            <?php if ($locked_rachunkowa): ?><input type="hidden" name="okres" value="<?= h($doc['okres']) ?>"><?php endif; ?>
          </div>
          <?php if (edok_typ_rachunek($doc['typ_dokumentu'])): ?>
          <div class="col-sm-4">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1" for="e_umowa">Umowa nr (Rejestr Umów)</label>
            <?= edok_umowa_select_html('umowa_numer', 'e_umowa', (string)$doc['umowa_numer'], $locked_rachunkowa ? 'disabled' : '') ?>
            <?php if ($locked_rachunkowa): ?><input type="hidden" name="umowa_numer" value="<?= h($doc['umowa_numer']) ?>"><?php endif; ?>
          </div>
          <div class="col-sm-4">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1" for="e_do_wyplaty">Kwota do wypłaty</label>
            <input type="text" name="kwota_do_wyplaty" id="e_do_wyplaty" class="form-control form-control-sm font-monospace text-end" value="<?= h($doc['kwota_do_wyplaty']) ?>" placeholder="= brutto" <?= $locked_rachunkowa ? 'readonly' : '' ?>>
          </div>
          <div class="col-12 form-text mt-0">Kwota do wypłaty = brutto rachunku po potrąceniu zaliczki PIT i składek ZUS — na nią pójdzie przelew. Puste = brutto.</div>
          <?php if (edok_typ_rachunek($doc['typ_dokumentu'])): ?>
          <div class="col-sm-8">
            <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1" for="e_nrb">Konto odbiorcy (NRB)</label>
            <input type="text" name="rachunek_bankowy" id="e_nrb" inputmode="numeric" class="form-control form-control-sm font-monospace" value="<?= h(edok_nrb_format((string)$doc['rachunek_bankowy'])) ?>" placeholder="26 cyfr" <?= $locked_rachunkowa ? 'readonly' : '' ?>>
          </div>
          <?php endif; ?>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="tw-mb-2">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1">MPK</label>
          <input type="text" name="mpk" class="form-control form-control-sm" value="<?= h($doc['mpk']) ?>">
        </div>
        <?php if ($doc['kierunek'] !== 'przychod'): // tytuł przelewu tylko przy wydatkach ?>
        <div class="tw-mb-3">
          <label class="tw-block tw-text-xs tw-font-semibold tw-text-slate-600 tw-mb-1" for="e_tytul">Tytuł przelewu</label>
          <div class="input-group input-group-sm">
            <input type="text" id="e_tytul" name="tytul_przelewu" class="form-control form-control-sm" maxlength="140" value="<?= h($doc['tytul_przelewu']) ?>">
            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="edokViewSuggestTytul()"><i class="bi bi-magic"></i> Generuj</button>
          </div>
        </div>
        <?php endif; ?>
        </div>
        <div class="modal-footer">
          <button type="button" class="edok-btn edok-btn-ghost" data-bs-dismiss="modal">Anuluj</button>
          <?php if ($edokSeq): ?>
          <button type="submit" class="edok-btn edok-btn-ghost">Zapisz</button>
          <button type="submit" name="_seq_next" value="1" class="edok-btn edok-btn-primary"><i class="bi bi-save" aria-hidden="true"></i> <?= $edokSeq['next'] ? 'Zapisz i następny' : 'Zapisz i zakończ' ?></button>
          <?php else: ?>
          <button type="submit" class="edok-btn edok-btn-primary"><i class="bi bi-save" aria-hidden="true"></i> Zapisz</button>
          <?php endif; ?>
        </div>
      </form>
     </div>
    </div>
    <script>
    (function () {
      var m = document.getElementById('metaModal');
      if (!m) return;
      document.body.appendChild(m);
      m.addEventListener('shown.bs.modal', function () {
        var t = m.querySelector('textarea[name="description"]:not([readonly])') || m.querySelector('.modal-body input:not([type=hidden]):not([readonly]), .modal-body select, .modal-body textarea');
        if (t) t.focus();
      });
      // „Wskaż umowę” (edok/_umowa_modal.php) to osobne okienko: na czas wyboru chowamy edycję, potem wracamy do niej.
      window.addEventListener('load', function () {
        var um = document.getElementById('edokUmowaModal');
        if (!um || typeof window.edokUmowaOpen !== 'function' || !window.bootstrap) return;
        var orig = window.edokUmowaOpen;
        window.edokUmowaOpen = function (p) {
          var inst = bootstrap.Modal.getInstance(m);
          if (!inst || !m.classList.contains('show')) { orig(p); return; }
          m.addEventListener('hidden.bs.modal', function onHidden() {
            m.removeEventListener('hidden.bs.modal', onHidden);
            um.addEventListener('hidden.bs.modal', function back() { um.removeEventListener('hidden.bs.modal', back); inst.show(); });
            orig(p);
          });
          inst.hide();
        };
      });
      if (m.dataset.autoOpen === '1') {
        var open = function () { if (window.bootstrap) bootstrap.Modal.getOrCreateInstance(m).show(); };
        if (document.readyState === 'complete') open(); else window.addEventListener('load', open);
      }
    })();
    </script>
    <?php endif; ?>

    <?php if ($doc['typ_dokumentu'] === 'lista_plac' && $doc['kierunek'] === 'wydatek'):
      $wyplaty = edok_wyplaty($id);
      $can_edit_wyplaty = !$is_terminal && !$locked_rachunkowa && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'));
      $suma_wyplat = array_sum(array_map(fn($w) => _edok_kwota_float($w['kwota']), $wyplaty));
      // Wynagrodzenia wypłacane ręcznie (poza bankowością online): po akceptacji listy zatwierdzający
      // odnotowuje każdą wypłatę, a tytuł przelewu jest do skopiowania przy pozycji.
      $can_pay_wyplata = $doc['status'] === 'zaakceptowany' && (is_admin() || edok_has_role('zatwierdza'));
      // Alarm: pozycja wynagrodzenia jest, a skanu podpisanego rachunku do umowy zlecenie nie ma.
      $alarmy_skanu = [];
      foreach ($wyplaty as $w) if ($a = edok_wyplata_alarm_skanu($w, (string)$doc['okres'])) $alarmy_skanu[(int)$w['id']] = $a;
    ?>
    <div class="edok-card tw-mt-4" id="wyplaty">
      <div class="edok-card__hd"><i class="bi bi-people"></i> Wypłaty z listy płac (<?= count($wyplaty) ?>)
        <?php if ($alarmy_skanu): ?><span class="badge bg-danger ms-2"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i> bez skanu rachunku: <?= count($alarmy_skanu) ?></span><?php endif; ?>
      </div>
      <div class="edok-card__bd">
        <p class="tw-text-xs tw-text-slate-500 tw-mb-2">Wypłaty wykonujesz ręcznie w bankowości — skopiuj tytuł przelewu przy pozycji i po wypłacie oznacz ją jako „Wypłacono”. Kwota = do wypłaty (po potrąceniach).</p>
        <?php if ($alarmy_skanu): ?>
        <div class="alert alert-danger py-2 tw-text-sm" role="alert">
          <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
          <strong>Alarm:</strong> pozycje wynagrodzenia bez skanu podpisanego rachunku: <?= count($alarmy_skanu) ?> z <?= count($wyplaty) ?>.
          Zleceniobiorca wgrywa skan przez link z powiadomienia o rachunku (zakładka Rachunki umowy). Pozycje oznaczone czerwoną etykietą.
        </div>
        <?php endif; ?>
        <?php if ($wyplaty): ?>
        <div class="table-responsive">
        <table class="table table-sm align-middle mb-2" style="font-size:.82rem">
          <thead><tr><th>Osoba</th><th>Umowa</th><th>Rachunek</th><th class="text-end">Kwota</th><th>Tytuł przelewu</th><th>Wypłata</th><?php if ($can_edit_wyplaty): ?><th></th><?php endif; ?></tr></thead>
          <tbody>
          <?php foreach ($wyplaty as $w): $wyplacona = !empty($w['paid_at']); $tytul = edok_wyplata_tytul($doc, $w); ?>
            <tr<?= $wyplacona ? ' class="tw-text-slate-500"' : '' ?>>
              <td><?= h($w['osoba']) ?><?php if ($w['opis']): ?><div class="tw-text-xs tw-text-slate-500"><?= h($w['opis']) ?></div><?php endif; ?>
                <?php if (isset($alarmy_skanu[(int)$w['id']])): ?><div class="tw-mt-1"><?= edok_wyplata_alarm_badge($alarmy_skanu[(int)$w['id']]) ?></div><?php endif; ?></td>
              <td class="tw-font-mono tw-text-xs">
                <?php if ($w['contract_type'] && $w['contract_id']): ?><a href="<?= APP_URL ?>/contracts/<?= h($w['contract_type']) ?>/view.php?id=<?= (int)$w['contract_id'] ?>"><?= h($w['umowa_numer'] ?: '—') ?></a><?php else: ?><?= h($w['umowa_numer'] ?: '—') ?><?php endif; ?>
              </td>
              <td class="tw-font-mono tw-text-xs"><?= h(edok_nrb_format($w['rachunek'])) ?></td>
              <td class="text-end tw-font-mono"><?= h($w['kwota']) ?></td>
              <td class="tw-font-mono tw-text-xs">
                <span class="tw-break-all"><?= h($tytul) ?></span>
                <button type="button" class="btn btn-sm btn-link p-0 ms-1" data-copy="<?= h($tytul) ?>" onclick="navigator.clipboard && navigator.clipboard.writeText(this.dataset.copy)" aria-label="Kopiuj tytuł przelewu"><i class="bi bi-clipboard"></i></button>
              </td>
              <td class="tw-text-xs">
                <?php if ($wyplacona): ?>
                  <span class="badge bg-success">Wypłacono</span> <?= h(date('d.m.Y', strtotime($w['paid_at']))) ?>
                  <?php if ($w['paid_comment'] !== ''): ?><div class="tw-text-slate-500"><?= h($w['paid_comment']) ?></div><?php endif; ?>
                  <?php if ($can_pay_wyplata): ?>
                  <form method="post" class="tw-inline">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="action" value="wyplata_unpaid">
                    <input type="hidden" name="wyplata_id" value="<?= (int)$w['id'] ?>">
                    <button class="btn btn-sm btn-link p-0" type="submit">Cofnij</button>
                  </form>
                  <?php endif; ?>
                <?php elseif ($can_pay_wyplata): ?>
                  <button type="button" class="btn btn-sm btn-success text-nowrap" data-bs-toggle="modal" data-bs-target="#wyplataPaidModal"
                          data-wid="<?= (int)$w['id'] ?>" data-who="<?= h($w['osoba'] . ' · ' . number_format(_edok_kwota_float((string)$w['kwota']), 2, ',', ' ') . ' PLN') ?>">Wypłacono<span class="visually-hidden">: <?= h($w['osoba']) ?></span></button>
                <?php else: ?>
                  <span class="badge bg-secondary">Do wypłaty</span>
                <?php endif; ?>
              </td>
              <?php if ($can_edit_wyplaty): ?>
              <td class="text-end">
                <?php if (!$wyplacona): ?>
                <form method="post" class="tw-inline" onsubmit="return confirm('Usunąć tę pozycję?');">
                  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                  <input type="hidden" name="action" value="wyplata_delete">
                  <input type="hidden" name="wyplata_id" value="<?= (int)$w['id'] ?>">
                  <button class="btn btn-sm btn-link text-danger p-0" type="submit" aria-label="Usuń pozycję <?= h($w['osoba']) ?>"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr><th colspan="3">Razem do wypłaty</th><th class="text-end tw-font-mono"><?= number_format($suma_wyplat, 2, ',', ' ') ?></th><?php if ($can_edit_wyplaty): ?><th></th><?php endif; ?></tr></tfoot>
        </table>
        <?php if ($can_pay_wyplata): ?>
        <div class="modal fade edok-wizard" id="wyplataPaidModal" tabindex="-1" aria-labelledby="wyplataPaidTitle" aria-hidden="true" data-edok-modal>
         <div class="modal-dialog">
          <form method="post" class="modal-content">
            <div class="modal-header">
              <h5 class="modal-title" id="wyplataPaidTitle">Odnotuj wypłatę</h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
            </div>
            <div class="modal-body">
              <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
              <input type="hidden" name="action" value="wyplata_paid">
              <input type="hidden" name="wyplata_id" id="wp_id" value="">
              <p class="tw-font-semibold tw-mb-2" id="wp_who"></p>
              <label class="form-label small mb-1" for="wp_comment">Uwagi (opcjonalnie)</label>
              <input type="text" name="paid_comment" id="wp_comment" class="form-control" maxlength="200" placeholder="np. przelew z rachunku podstawowego">
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
              <button type="submit" class="btn btn-success">Wypłacono</button>
            </div>
          </form>
         </div>
        </div>
        <?php endif; ?>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
          document.querySelectorAll('[data-edok-modal]').forEach(function (m) {
            document.body.appendChild(m);
            m.addEventListener('shown.bs.modal', function () {
              var f = m.querySelector('.modal-body input:not([type=hidden]), .modal-body select, .modal-body textarea');
              if (f) f.focus();
            });
          });
          var paid = document.getElementById('wyplataPaidModal');
          if (paid) paid.addEventListener('show.bs.modal', function (e) {
            var b = e.relatedTarget;
            if (!b) return;
            document.getElementById('wp_id').value = b.dataset.wid || '';
            document.getElementById('wp_who').textContent = b.dataset.who || '';
            document.getElementById('wp_comment').value = '';
          });
        });
        </script>
        </div>
        <?php else: ?>
        <p class="tw-text-sm tw-text-amber-700"><i class="bi bi-exclamation-triangle"></i> Lista płac nie ma jeszcze pozycji — bez nich nie da się wyeksportować przelewów.</p>
        <?php endif; ?>

        <?php if ($can_edit_wyplaty):
          // Wszystkie rachunki do ujęcia (nie tylko z okresu listy) — rachunek może obejmować inny okres.
          $do_ujecia = edok_rachunki_umow_do_wyplaty();
        ?>
        <div class="tw-mt-3 tw-flex tw-flex-wrap tw-gap-2">
          <?php if ($do_ujecia): ?>
          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#wyplatyRachModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> Dodaj z rachunków do umów zlecenie <span class="badge text-bg-secondary"><?= count($do_ujecia) ?></span></button>
          <?php endif; ?>
          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#wyplataAddModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> Dodaj pozycję ręcznie</button>
        </div>
        <?php if ($do_ujecia): ?>
        <div class="modal fade edok-wizard" id="wyplatyRachModal" tabindex="-1" aria-labelledby="wyplatyRachTitle" aria-hidden="true" data-edok-modal>
         <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="post" class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="wyplatyRachTitle">Dodaj z rachunków do umów zlecenie</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
          </div>
          <div class="modal-body">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="action" value="wyplaty_z_rachunkow">
          <?php foreach ($do_ujecia as $r):
            $cid      = 'zr_' . (int)$r['id'];
            $umowa_ok = strlen(preg_replace('/\D/', '', (string)$r['umowa_rachunek'])) === 26;
            $okres_r  = rachunek_okres_label((string)($r['okres_od'] ?? ''), (string)($r['okres_do'] ?? '')) ?: (string)($r['okres'] ?? '');
          ?>
          <div class="form-check tw-text-sm tw-mb-1">
            <input type="checkbox" class="form-check-input" name="rachunek_ids[]" value="<?= (int)$r['id'] ?>" id="<?= $cid ?>">
            <label class="form-check-label" for="<?= $cid ?>">
              <?= h($r['imie_nazwisko']) ?> · <span class="tw-font-mono tw-text-xs"><?= h($r['umowa_rejestr']) ?></span> · rach. <?= h($r['numer'] ?: '#' . $r['id']) ?>
              · <?= $okres_r ? h($okres_r) . ' · ' : '' ?><?= $r['kwota_brutto'] !== null ? h(number_format((float)$r['kwota_brutto'], 2, ',', ' ')) : '—' ?><?= ($r['kwota_netto'] ?? null) !== null ? ' (do wypłaty ' . h(number_format((float)$r['kwota_netto'], 2, ',', ' ')) . ')' : '' ?> · <?= rachunek_status_badge($r['status']) ?>
            </label>
            <?php if (!$umowa_ok): ?>
            <input type="text" name="rachunek_nr[<?= (int)$r['id'] ?>]" class="form-control form-control-sm font-monospace tw-mt-1" style="max-width:20rem" maxlength="40" placeholder="nr rachunku odbiorcy (26 cyfr) — w umowie brak" aria-label="Nr rachunku dla <?= h($r['imie_nazwisko']) ?>">
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <div class="form-text">Kwota pozycji = brutto rachunku — popraw ją na kwotę do wypłaty, jeśli są potrącenia (usuń i dodaj ręcznie). Okres pozycji bierze się z rachunku.</div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
            <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Dodaj zaznaczone</button>
          </div>
        </form>
         </div>
        </div>
        <?php endif; ?>

        <div class="modal fade edok-wizard" id="wyplataAddModal" tabindex="-1" aria-labelledby="wyplataAddTitle" aria-hidden="true" data-edok-modal>
         <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="post" class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="wyplataAddTitle">Dodaj pozycję ręcznie</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
          </div>
          <div class="modal-body">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="action" value="wyplata_add">
          <input type="hidden" name="contract_type" id="w_ctype">
          <input type="hidden" name="contract_id" id="w_cid">
          <div class="row g-2">
            <div class="col-sm-6">
              <label class="form-label small mb-1" for="w_umowa">Umowa nr (Rejestr Umów)</label>
              <?= edok_umowa_select_html('umowa_numer', 'w_umowa', '', 'onchange="edokWyplataUmowa(this)"') ?>
            </div>
            <div class="col-sm-6">
              <label class="form-label small mb-1" for="w_osoba">Osoba</label>
              <input type="text" name="osoba" id="w_osoba" class="form-control form-control-sm" required>
            </div>
            <div class="col-sm-8">
              <label class="form-label small mb-1" for="w_rachunek">Rachunek</label>
              <input type="text" name="rachunek" id="w_rachunek" class="form-control form-control-sm font-monospace" required placeholder="26 cyfr">
            </div>
            <div class="col-sm-4">
              <label class="form-label small mb-1" for="w_kwota">Kwota do wypłaty</label>
              <input type="text" name="kwota" id="w_kwota" class="form-control form-control-sm font-monospace text-end" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label small mb-1" for="w_okres_od">Okres — za miesiąc</label>
              <input type="month" name="okres_od" id="w_okres_od" class="form-control form-control-sm" value="<?= h($doc['okres']) ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label small mb-1" for="w_okres_do">Do miesiąca (opcjonalnie, np. 3 miesiące)</label>
              <input type="month" name="okres_do" id="w_okres_do" class="form-control form-control-sm">
            </div>
            <div class="col-12">
              <label class="form-label small mb-1" for="w_opis">Opis (opcjonalnie)</label>
              <input type="text" name="opis" id="w_opis" class="form-control form-control-sm" placeholder="np. wynagrodzenie zasadnicze">
            </div>
          </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
            <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i> Dodaj</button>
          </div>
        </form>
         </div>
        </div>
        <script>
        function edokWyplataUmowa(sel) {
          var o = sel.selectedOptions[0] || {dataset: {}};
          document.getElementById('w_ctype').value = o.value ? o.dataset.type : '';
          document.getElementById('w_cid').value = o.value ? o.dataset.id : '';
          if (!o.value) return;
          var os = document.getElementById('w_osoba'), r = document.getElementById('w_rachunek');
          if (!os.value) os.value = o.dataset.osoba || '';
          if (!r.value && o.dataset.rachunek) r.value = o.dataset.rachunek;
        }
        </script>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="lg:tw-col-span-7">

    <!-- Bieżący etap -->
    <?php if ($is_terminal): ?>
    <div class="edok-card">
      <div class="edok-card__bd tw-text-center tw-py-6">
        <?php if ($doc['status'] === 'zaakceptowany' && edok_is_papierowy($doc)): ?>
        <i class="bi bi-file-earmark-check tw-text-5xl tw-text-slate-500"></i>
        <p class="tw-mt-2 tw-font-semibold tw-text-slate-700">Obieg papierowy — akceptacja na papierze, dokument do zapłaty.</p>
        <?php elseif ($doc['status'] === 'zaakceptowany'): ?>
        <i class="bi bi-check-circle-fill tw-text-5xl tw-text-emerald-500"></i>
        <p class="tw-mt-2 tw-font-semibold tw-text-slate-700">Obieg zakończony — dokument w pełni zaakceptowany.</p>
        <?php elseif ($doc['status'] === 'odrzucony'): ?>
        <i class="bi bi-x-circle-fill tw-text-5xl tw-text-red-500"></i>
        <p class="tw-mt-2 tw-font-semibold tw-text-slate-700">Dokument odrzucony.</p>
        <?php else: ?>
        <i class="bi bi-slash-circle tw-text-5xl tw-text-slate-400"></i>
        <p class="tw-mt-2 tw-font-semibold tw-text-slate-700">Dokument wycofany.</p>
        <?php endif; ?>
      </div>
    </div>
    <?php elseif ($current_key): ?>
    <?php $cur_no = array_search($current_key, array_keys($steps_config), true) + 1; ?>
    <div class="edok-card" style="border-color:#93c5fd">
      <div class="edok-card__bd">
        <div class="tw-flex tw-items-center tw-gap-2 tw-mb-1">
          <span class="edok-badge edok-badge-secondary">Etap <?= $cur_no ?> z <?= count($steps_config) ?></span>
          <span class="tw-text-xs tw-text-slate-500">Twoja decyzja jest teraz potrzebna</span>
        </div>
        <h2 class="tw-text-lg tw-font-bold tw-text-slate-900 tw-mb-0"><i class="bi <?= $current_cfg['icon'] ?>"></i> <?= h(edok_step_label($current_key, $doc)) ?></h2>
        <p class="tw-text-sm tw-text-slate-600 tw-mt-1 tw-mb-3"><?= h($current_cfg['sub']) ?></p>
        <div class="edok-progress tw-mb-4" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($steps_config) ?>" aria-valuenow="<?= $cur_no - 1 ?>" aria-label="Postęp obiegu"><span style="width:<?= (int)round(($cur_no - 1) / count($steps_config) * 100) ?>%"></span></div>

        <?php if ($current_blocked): ?>
        <div class="edok-alert edok-alert-warning"><i class="bi bi-lock-fill tw-mt-0.5"></i> <span><strong>Etap zablokowany.</strong> <?= h($current_blocked) ?></span></div>

        <?php elseif (!edok_has_role($current_key)): ?>
        <div class="edok-alert edok-alert-warning"><i class="bi bi-person-x tw-mt-0.5"></i> <span><strong>Czeka na inną osobę.</strong> Ten etap może zatwierdzić tylko użytkownik z odpowiednim uprawnieniem.</span></div>

        <?php else: ?>
          <?php if ($current_review): ?>
          <div class="edok-review">
            <div class="edok-review__hd">Co sprawdzasz na tym etapie</div>
            <table class="edok-kv"><tbody>
              <?php foreach ($current_review as [$label, $value]): ?><tr><td><?= h($label) ?></td><td><?= $value ?></td></tr><?php endforeach; ?>
            </tbody></table>
          </div>
          <?php endif; ?>

          <?php if ($current_pending): ?>
          <div class="edok-alert edok-alert-warning tw-mb-3">
            <i class="bi bi-exclamation-triangle tw-mt-0.5"></i>
            <div><strong>Do uzupełnienia przed akceptacją:</strong>
              <ul class="tw-mb-0 tw-mt-1 tw-pl-4"><?php foreach ($current_pending as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
          </div>
          <?php endif; ?>

          <?php if (!edok_pin_is_set((int)$user['id'])): ?>
          <div class="edok-alert edok-alert-warning tw-mb-3">
            <i class="bi bi-shield-exclamation tw-mt-0.5"></i>
            <span>Nie masz ustawionego PIN-u EdEK — jest wymagany do akceptacji. <a href="<?= APP_URL ?>/edok/ustaw_pin.php" class="tw-font-semibold tw-underline">Ustaw PIN</a></span>
          </div>
          <?php else: ?>
          <?php if ($pin_session_until): ?>
          <div class="edok-alert tw-bg-emerald-50 tw-border-emerald-200 tw-text-emerald-800 tw-mb-3 tw-items-center">
            <i class="bi bi-shield-check"></i>
            <span>Sesja PIN aktywna do <strong><?= date('H:i', $pin_session_until) ?></strong> — „Tak / OK" nie wymaga ponownego PIN-u.</span>
            <form method="post" class="tw-ml-auto"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="pin_session_end">
              <button class="edok-btn edok-btn-ghost edok-btn-sm">Zakończ sesję</button></form>
          </div>
          <?php elseif ($pin_session_min > 0): ?>
          <p class="tw-text-xs tw-text-slate-500 tw-mb-2"><i class="bi bi-info-circle"></i> Po wpisaniu PIN-u kolejne akceptacje przez <?= $pin_session_min ?> min nie będą go wymagać.</p>
          <?php endif; ?>
          <?php require_once __DIR__ . '/../includes/edok_bank.php';
          if (!$is_terminal && in_array($doc['status'], ['w_obiegu', 'draft'], true) && edok_doc_looks_own_transfer($doc) && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))): ?>
          <form method="post" class="tw-mb-3 tw-p-3 tw-border tw-border-solid tw-border-sky-300 tw-bg-sky-50" onsubmit="return confirm('Przenieść do przelewów własnych? Operacja z wyciągu trafi do rejestru przelewów własnych, a dokument zostanie wycofany z obiegu. Nie będzie akceptacji.');">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="to_own_transfer">
            <div class="tw-text-sm tw-font-semibold tw-mb-1"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> To przelew własny Fundacji</div>
            <div class="tw-text-xs tw-text-slate-600 tw-mb-2">Przeniesienie środków między rachunkami nie jest przychodem ani kosztem. Operacja trafi do rejestru przelewów własnych, bez akceptacji.</div>
            <button type="submit" class="btn btn-sm btn-info"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Przenieś do przelewów własnych (bez obiegu)</button>
          </form>
          <?php endif; ?>
          <?php $bq_wl = edok_doc_wlasny($doc); if (edok_doc_uproszczony($doc) && edok_pin_is_set((int)$user['id'])): ?>
          <form method="post" class="tw-mb-3 tw-p-3 tw-rounded tw-border tw-border-solid tw-border-amber-300 tw-bg-amber-50">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="bank_quick">
            <div class="tw-text-sm tw-font-semibold tw-mb-2"><i class="bi <?= $bq_wl ? 'bi-arrow-left-right' : 'bi-bank' ?>" aria-hidden="true"></i> <?= $bq_wl ? h(EDOK_TYPES[$doc['typ_dokumentu']]) . ': akceptacja uproszczona' : 'Operacja banku — szybka akceptacja wszystkich etapów' ?></div>
            <div class="tw-text-xs tw-text-slate-600 tw-mb-2">Wskaż tylko rodzaj działalności. Kwoty (netto = brutto, VAT 0) i opis dopełni system, a etapy podpiszą się jednym PIN-em<?= edok_pin_session_until((int)$user['id']) > 0 ? ' (sesja PIN aktywna — PIN niepotrzebny)' : '' ?>.</div>
            <div class="row g-2 align-items-end">
              <div class="col-md-4"><label class="form-label small mb-1" for="bq_rodzaj">Rodzaj działalności</label>
                <select id="bq_rodzaj" name="bq_rodzaj" class="form-select form-select-sm" required onchange="document.getElementById('bq_projekt_wrap').style.display = this.value === 'projekt' ? '' : 'none'">
                  <option value="">— wybierz —</option>
                  <?php foreach (EDOK_RODZAJ_DZIALALNOSCI as $k => $l): ?><option value="<?= h($k) ?>"<?= (($doc['rodzaj_dzialalnosci'] ?? '') ?: ($bq_wl ? 'pozostala' : '')) === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
                </select></div>
              <div class="col-md-3" id="bq_projekt_wrap" style="<?= ($doc['rodzaj_dzialalnosci'] ?? '') === 'projekt' ? '' : 'display:none' ?>"><label class="form-label small mb-1" for="bq_projekt">Projekt</label>
                <input id="bq_projekt" name="bq_projekt" class="form-control form-control-sm" value="<?= h($doc['projekt'] ?? '') ?>"></div>
              <?php if (edok_pin_session_until((int)$user['id']) <= 0): ?>
              <div class="col-md-2"><label class="form-label small mb-1" for="bq_pin">PIN EdEK</label>
                <input id="bq_pin" name="bq_pin" type="password" class="form-control form-control-sm" inputmode="numeric" autocomplete="one-time-code" required></div>
              <?php endif; ?>
              <div class="col-md-3"><button type="submit" class="btn btn-sm btn-warning w-100"><i class="bi bi-check2-all"></i> <?= $bq_wl ? 'Zatwierdź jednym PIN-em' : 'Zatwierdź opłatę bankową' ?></button></div>
            </div>
          </form>
          <?php elseif (!$is_terminal && $doc['status'] === 'w_obiegu' && !edok_doc_uproszczony($doc) && !array_filter($doc['steps'] ?? [], fn($st) => in_array($st['status'] ?? null, ['ok', 'uwagi', 'odrzucono'], true)) && (is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))): ?>
          <form method="post" class="tw-mb-3 tw-text-sm" onsubmit="return confirm('Zmienić typ dokumentu? Akceptacja będzie uproszczona: bez skanu, jednym PIN-em.');">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="make_wlasny">
            <span class="tw-text-slate-600">To przeniesienie środków między rachunkami Fundacji?</span>
            <button type="submit" name="typ" value="przelew_wlasny" class="btn btn-link btn-sm p-0 ms-1">Oznacz jako przelew własny</button>
            <span class="tw-text-slate-400" aria-hidden="true">·</span>
            <button type="submit" name="typ" value="wplata_wlasna" class="btn btn-link btn-sm p-0">jako wpłatę własną</button>
          </form>
          <?php endif; ?>
          <div class="tw-flex tw-flex-wrap tw-gap-2">
            <button type="button" class="edok-btn edok-btn-primary tw-px-4 tw-py-2 tw-text-base" data-bs-toggle="modal" data-bs-target="#stepWizardModal">
              <i class="bi bi-ui-checks"></i> Podejmij decyzję
            </button>
            <?php if ($show_sign_all): ?>
            <button type="button" class="edok-btn edok-btn-ghost" data-bs-toggle="modal" data-bs-target="#signAllModal">
              <i class="bi bi-check2-all"></i> Podpisz wszystkie etapy naraz (<?= count($sign_all_ok) ?>)
            </button>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Historia decyzji już podjętych -->
    <?php
    $decided_steps = array_filter($doc['steps'], fn($s) => in_array($s['status'], ['ok', 'uwagi', 'odrzucono'], true));
    if ($decided_steps):
    ?>
    <details class="edok-card edok-fold">
      <summary class="edok-card__hd"><i class="bi bi-list-check" aria-hidden="true"></i> Decyzje podjęte <span class="edok-fold__n"><?= count($decided_steps) ?></span></summary>
      <div class="edok-card__bd tw-py-1">
        <?php foreach ($steps_config as $sk => $cfg): $s = $doc['steps'][$sk] ?? null; if (!$s || !in_array($s['status'], ['ok', 'uwagi', 'odrzucono'], true)) continue; ?>
        <div class="edok-history-item">
          <?php if ($s['status'] === 'ok'): ?><i class="bi bi-check-circle-fill tw-text-emerald-500 tw-mt-0.5"></i>
          <?php elseif ($s['status'] === 'odrzucono'): ?><i class="bi bi-x-circle-fill tw-text-red-500 tw-mt-0.5"></i>
          <?php else: ?><i class="bi bi-exclamation-circle-fill tw-text-amber-500 tw-mt-0.5"></i><?php endif; ?>
          <div class="tw-flex-1">
            <div><strong><?= h(edok_step_label($sk, $doc)) ?></strong> — <?= h($s['user_name']) ?><?= $s['user_role'] ? ' (' . h($s['user_role']) . ')' : '' ?></div>
            <div class="tw-text-xs tw-text-slate-500">
              <?= date_pl($s['decided_at']) ?> <?= date('H:i', strtotime($s['decided_at'])) ?>
              <?php if (($s['verify_method'] ?? '') === 'pin' && ($s['verify_result'] ?? '') === 'ok'): ?> · <i class="bi bi-shield-check"></i> PIN<?php endif; ?>
            </div>
            <?php if ($s['notes']): ?><div class="tw-text-sm tw-text-amber-700 tw-mt-0.5"><?= nl2br(h($s['notes'])) ?></div><?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </details>
    <?php endif; ?>

    <?php require_once __DIR__ . '/../includes/edok_bank.php';
      $bank_tx = edok_bank_for_doc($id); $can_bank = is_admin() || edok_has_role('upload') || edok_has_role('ksiegowy');
      $bank_cand = $can_bank && $doc['status'] !== 'odrzucony' && $doc['status'] !== 'wycofany' ? edok_bank_for_doc_candidates($doc) : []; ?>
    <?php if ($bank_tx || $bank_cand): ?>
    <div class="edok-card">
      <div class="edok-card__hd"><i class="bi bi-bank2"></i> <?= ($doc['kierunek'] ?? 'wydatek') === 'przychod' ? 'Wpłata z wyciągu bankowego — powiązanie z fakturą / wpływem' : 'Powiązanie z wyciągiem bankowym' ?></div>
      <div class="edok-card__bd small">
        <?php foreach ($bank_tx as $bt): ?>
        <div class="d-flex align-items-center gap-2 mb-1"><span><?= h(date_pl($bt['data_waluty'])) ?> · <strong><?= $bt['znak'] === 'C' ? '+' : '−' ?><?= h(number_format((float)$bt['kwota'], 2, ',', ' ')) ?> <?= h($bt['waluta']) ?></strong>
          · <?= h($bt['kontrahent_nazwa'] ?: '—') ?> · wyciąg <?= h($bt['statement_no'] ?: '—') ?>, operacja <?= h($bt['numer_operacji']) ?></span>
          <?php if ($can_bank): ?><form method="post" onsubmit="return confirm('Odpiąć transakcję od dokumentu?');"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="bank_unlink"><input type="hidden" name="tx_id" value="<?= (int)$bt['id'] ?>"><button class="btn btn-sm btn-link text-danger p-0">odepnij</button></form><?php endif; ?></div>
        <?php endforeach; ?>
        <?php if ($bank_cand): ?>
        <form method="post" class="mt-2"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="bank_link">
          <div class="border rounded p-2" style="max-height:240px;overflow:auto" role="group" aria-label="Transakcje z wyciągu do powiązania">
            <?php foreach ($bank_cand as $c): $t = $c['tx']; ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="tx_ids[]" value="<?= (int)$t['id'] ?>" id="btx<?= (int)$t['id'] ?>"<?= $c['score'] >= 150 ? ' checked' : '' ?>>
              <label class="form-check-label" for="btx<?= (int)$t['id'] ?>"><?= h(date_pl($t['data_waluty'])) ?> · <strong><?= $t['znak'] === 'C' ? '+' : '−' ?><?= h(number_format((float)$t['kwota'], 2, ',', ' ')) ?></strong> · <?= h(mb_substr($t['kontrahent_nazwa'] ?: '—', 0, 30)) ?> · <?= h(mb_substr($t['tytul'], 0, 50)) ?><?= $c['score'] >= 50 ? ' ★' : '' ?></label>
            </div>
            <?php endforeach; ?>
          </div>
          <button class="btn btn-sm btn-outline-primary text-nowrap mt-2"><i class="bi bi-link-45deg"></i> Powiąż zaznaczone z dokumentem</button>
        </form>
        <div class="form-text">Niepowiązane transakcje z zaimportowanych wyciągów — możesz zaznaczyć kilka (★ = pasuje kwota / numer; wstępnie zaznaczone są pewne dopasowania). <a href="<?= APP_URL ?>/edok/mt940_import.php">Wgraj wyciąg</a></div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($prints = edok_print_pdfs($id)): ?>
    <details class="edok-card edok-fold">
      <summary class="edok-card__hd"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Zapisane eksporty PDF <span class="edok-fold__n"><?= count($prints) ?></span></summary>
      <div class="edok-card__bd small">
        <?php foreach ($prints as $pr): ?>
        <div><a href="<?= APP_URL ?>/edok/file.php?id=<?= $id ?>&type=print&gid=<?= (int)$pr['id'] ?>" target="_blank"><?= h(date_pl($pr['created_at'])) ?> <?= h(date('H:i', strtotime($pr['created_at']))) ?></a>
          · <?= h($pr['gen_name']) ?> · <?= h(number_format($pr['file_size'] / 1024, 0, ',', ' ')) ?> KB · <span class="font-monospace text-muted" title="SHA-256"><?= h(substr($pr['file_sha256'], 0, 12)) ?>…</span></div>
        <?php endforeach; ?>
      </div>
    </details>
    <?php endif; ?>

    <!-- Historia / audyt -->
    <?php $edok_ev = edok_events($id); ?>
    <details class="edok-card edok-fold">
      <summary class="edok-card__hd"><i class="bi bi-clock-history" aria-hidden="true"></i> Historia obiegu (audyt) <span class="edok-fold__n"><?= count($edok_ev) ?></span></summary>
      <div class="edok-card__bd tw-p-0">
        <div class="table-responsive">
          <table class="table table-sm mb-0 small">
            <thead><tr><th>Kiedy</th><th>Kto</th><th>Zdarzenie</th></tr></thead>
            <tbody>
              <?php foreach ($edok_ev as $ev): ?>
              <tr>
                <td class="text-nowrap font-monospace"><?= date_pl($ev['created_at']) ?> <?= date('H:i', strtotime($ev['created_at'])) ?></td>
                <td><?= h($ev['actor_name']) ?><?= $ev['actor_role'] ? ' <span class="text-muted">(' . h($ev['actor_role']) . ')</span>' : '' ?></td>
                <td><?= h($ev['comment']) ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </details>
  </div>
</div>
</div><!-- /.edok-page -->

<?php if (edok_has_unlock_perm()): ?>
<div class="modal fade edok-wizard" id="unlockModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="unlock_doc">
        <div class="modal-header"><h5 class="modal-title">Cofnij decyzję</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <p class="small text-muted">Resetuje wszystkie etapy i wznawia obieg od etapu 1. Wymaga uzasadnienia (zapisywane w audycie).</p>
          <textarea name="unlock_reason" class="form-control" rows="2" required placeholder="Powód cofnięcia…"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-warning">Cofnij decyzję</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($can_export_przelew): ?>
<div class="modal fade edok-wizard" id="przelewExportModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post" action="<?= APP_URL ?>/edok/preliminarz.php">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="export_przelewy">
        <input type="hidden" name="pakiet_ids" value="<?= $id ?>">
        <input type="hidden" name="rachunek_map" value="{}">
        <div class="modal-header"><h5 class="modal-title"><i class="bi bi-bank"></i> Eksport przelewu</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <p class="small text-muted mb-3">
            <?php $pd = edok_przelew_rows($doc)[0] ?? edok_przelew_doc($doc); ?>
            <?php if ($doc['typ_dokumentu'] === 'lista_plac'): $wr = edok_przelew_rows($doc); ?>
            <span class="badge bg-info text-dark">Lista płac</span> <?= count($wr) ?> przelewów ·
            <strong><?= number_format(array_sum(array_map(fn($x) => _edok_kwota_float((string)$x['kwota_brutto']), $wr)), 2, ',', ' ') ?> <?= h($doc['waluta'] ?? 'PLN') ?></strong>
            <?php else: ?>
            <?= !empty($pd['_zwrot']) ? '<span class="badge bg-warning text-dark">Zwrot kosztów</span> ' : '' ?>
            <?= h($pd['kontrahent_nazwa'] ?? '') ?> · <span class="font-monospace"><?= h(edok_nrb_format(preg_replace('/\D/', '', (string)$pd['rachunek_bankowy']))) ?></span>
            · <strong><?= h($pd['kwota_brutto']) ?> <?= h($doc['waluta'] ?? 'PLN') ?></strong>
            <div class="small">Tytuł: <span class="font-monospace"><?= h(edok_generate_tytul_przelewu($pd)) ?></span></div>
            <?php endif; ?>
          </p>
          <label class="form-label small fw-semibold" for="przelew_rachunek">Z rachunku</label>
          <select name="rachunek_zlecen" id="przelew_rachunek" class="form-select form-select-sm mb-3" required>
            <?php foreach ($przelew_rachunki as $r): ?>
            <option value="<?= h($r['nrb']) ?>"><?= h($r['nazwa'] ?: $r['bank']) ?> (…<?= h(substr(preg_replace('/\D/', '', $r['nrb']), -4)) ?>)</option>
            <?php endforeach; ?>
          </select>
          <label class="form-label small fw-semibold" for="przelew_format">Format pliku</label>
          <select name="format" id="przelew_format" class="form-select form-select-sm">
            <?php foreach (EDOK_PRZELEWY_FORMATY as $k => $label): ?>
            <option value="<?= h($k) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="small text-muted mt-2 mb-0">Plik ELIXIR-O do zaimportowania w bankowości — zweryfikuj przelew przed skierowaniem do realizacji. W plikach dla PKO BP (iPKO biznes) numer akceptacji trafia do pola „Referencje własne”, a nie do tytułu. Przy pierwszym przelewie do kontrahenta pojawi się prośba o potwierdzenie NIP i rachunku.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="btn btn-success"><i class="bi bi-download"></i> Pobierz plik</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($current_key && $current_can_act && edok_pin_is_set((int)$user['id'])): ?>
<!-- Kreator decyzji: jeden modal, dwa "panele" (decyzja → PIN dla "Tak/OK") — patrz edokWizard* w skrypcie niżej. -->
<div class="modal fade edok-wizard" id="stepWizardModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header edok-wizard-hd">
        <h6 class="modal-title tw-font-bold"><i class="bi <?= $current_cfg['icon'] ?>"></i> <?= h(edok_step_label($current_key, $doc)) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="edok-wizard-steps" aria-hidden="true"><span id="wzStep1" class="is-active">1. Decyzja</span><i class="bi bi-chevron-right"></i><span id="wzStep2">2. Potwierdzenie PIN-em <em class="tw-not-italic tw-font-normal">(tylko przy „Tak")</em></span></div>
      <form method="post" id="wizardForm" onsubmit="return edokWizardSubmit(event, this)">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="<?= h($current_key) ?>">
        <input type="hidden" name="step_pin" id="wizardPin">

        <div class="edok-wizard-pane" id="wizardPaneDecision">
          <?php if ($current_review): ?>
          <div class="edok-review">
            <div class="edok-review__hd">Sprawdź przed decyzją</div>
            <table class="edok-kv"><tbody>
              <?php foreach ($current_review as [$label, $value]): ?>
              <tr><td><?= h($label) ?></td><td><?= $value ?></td></tr>
              <?php endforeach; ?>
            </tbody></table>
          </div>
          <?php endif; ?>

          <?php if ($current_key === 'rachunkowa'):
            $netto  = (float) str_replace(',', '.', str_replace(' ', '', (string)$doc['kwota_netto']));
            $vat    = (float) str_replace(',', '.', str_replace(' ', '', (string)$doc['kwota_vat']));
            $brutto = (float) str_replace(',', '.', str_replace(' ', '', (string)$doc['kwota_brutto']));
            $ok_sum = $brutto <= 0 || abs(($netto + $vat) - $brutto) <= 0.01;
          ?>
          <div class="edok-alert <?= $ok_sum ? 'tw-bg-emerald-50 tw-border-emerald-200 tw-text-emerald-700' : 'edok-alert-danger' ?> tw-mb-3">
            <i class="bi <?= $ok_sum ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?> tw-mt-0.5"></i>
            <?= $ok_sum ? 'Netto + VAT zgadza się z kwotą brutto.' : 'Netto + VAT NIE zgadza się z kwotą brutto — popraw dane dokumentu przed akceptacją.' ?>
          </div>
          <?php endif; ?>

          <?php if ($current_pending): ?>
          <div class="edok-alert edok-alert-warning tw-mb-3">
            <i class="bi bi-exclamation-triangle tw-mt-0.5"></i>
            <ul class="tw-mb-0 tw-pl-4"><?php foreach ($current_pending as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
          </div>
          <?php endif; ?>

          <div class="tw-flex tw-gap-2 tw-mb-3">
            <label class="edok-choice choice-ok">
              <input type="radio" name="step_status" value="ok" required>
              <i class="bi bi-check-circle-fill tw-text-2xl"></i> Tak / OK<small>Akceptuję — wymaga PIN-u</small>
            </label>
            <label class="edok-choice choice-uwagi">
              <input type="radio" name="step_status" value="uwagi">
              <i class="bi bi-exclamation-circle-fill tw-text-2xl"></i> Z uwagami<small>Przechodzi dalej, uwagi zostają w historii</small>
            </label>
            <label class="edok-choice choice-odrzuc">
              <input type="radio" name="step_status" value="odrzucono">
              <i class="bi bi-x-circle-fill tw-text-2xl"></i> Odrzuć<small>Zatrzymuje obieg — wymaga powodu</small>
            </label>
          </div>
          <label class="form-label small mb-1" for="wizardNotes">Uwagi <span id="wzNotesReq" class="text-danger d-none">(wymagany powód odrzucenia)</span></label>
          <textarea name="step_notes" id="wizardNotes" class="form-control form-control-sm" rows="3" placeholder="Uwagi do decyzji lub powód odrzucenia…"></textarea>
          <div class="text-danger small mt-1 d-none" id="wzNotesErr" role="alert">Podaj powód odrzucenia.</div>
        </div>

        <div class="edok-wizard-pane tw-hidden" id="wizardPanePin">
          <p class="tw-text-sm tw-text-slate-500 tw-mb-2">Akceptacja ("Tak/OK") wymaga weryfikacji tożsamości PIN-em EdEK.</p>
          <input type="password" id="wizardPinInput" class="edok-pin-input" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="off" placeholder="••••••">
        </div>

        <div class="tw-flex tw-justify-end tw-gap-2 tw-px-4 tw-pb-4">
          <button type="button" class="edok-btn edok-btn-ghost" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="edok-btn edok-btn-primary" id="wizardNextBtn"><i class="bi bi-arrow-right"></i> Dalej</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($show_sign_all): ?>
<!-- Weryfikuj i podpisz wszystkie etapy: lista etapów + oświadczenie + jeden PIN -->
<div class="modal fade edok-wizard" id="signAllModal" tabindex="-1" aria-hidden="true" aria-labelledby="signAllTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header edok-wizard-hd">
        <h6 class="modal-title tw-font-bold" id="signAllTitle"><i class="bi bi-check2-all"></i> Weryfikuj i podpisz wszystkie etapy</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zamknij"></button>
      </div>
      <form method="post" id="signAllForm" class="tw-px-4 tw-pt-3 tw-pb-4">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="sign_all">

        <p class="tw-text-sm tw-text-slate-600 tw-mb-2">Zostaną zaakceptowane („Tak/OK”) i podpisane Twoim PIN-em — każdy osobno, w tej kolejności:</p>
        <ol class="tw-text-sm tw-mb-3 tw-pl-5">
          <?php foreach ($sign_all_plan as $p): ?>
          <li class="tw-mb-1">
            <?php if ($p['errors']): ?>
            <span class="tw-text-slate-400"><?= h($p['label']) ?> — <strong>nie zostanie podpisany</strong>:</span>
            <ul class="tw-text-amber-700 tw-pl-4"><?php foreach ($p['errors'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
            <?php else: ?>
            <i class="bi bi-check-circle-fill tw-text-emerald-600" aria-hidden="true"></i> <?= h($p['label']) ?>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ol>
        <?php
          $sa_last = end($sign_all_plan);
          $sa_rest = array_slice(edok_step_order(), array_search($sa_last['key'], edok_step_order(), true) + ($sa_last['errors'] ? 0 : 1));
        ?>
        <?php if ($sa_rest): ?>
        <p class="tw-text-xs tw-text-slate-500 tw-mb-3">Pozostałe etapy (<?= h(implode(', ', array_map(fn($k) => edok_step_label($k, $doc), $sa_rest))) ?>) — decyzja innej osoby lub po uzupełnieniu danych.</p>
        <?php endif; ?>

        <label class="tw-flex tw-gap-2 tw-items-start tw-text-sm tw-mb-3">
          <input type="checkbox" name="sign_all_confirm" value="1" required class="tw-mt-1">
          <span>Oświadczam, że zweryfikowałem(-am) dokument w zakresie każdego z wymienionych etapów.</span>
        </label>
        <label for="signAllNotes" class="tw-text-xs tw-text-slate-500">Uwagi (opcjonalnie, trafią do każdego etapu)</label>
        <textarea name="step_notes" id="signAllNotes" class="form-control form-control-sm tw-mb-3" rows="2"></textarea>

        <label for="signAllPin" class="tw-text-sm tw-text-slate-600">PIN EdEK</label>
        <input type="password" name="step_pin" id="signAllPin" class="edok-pin-input tw-mb-3" inputmode="numeric"
               pattern="\d{6}" maxlength="6" autocomplete="off" placeholder="••••••"<?= $pin_session_until ? '' : ' required' ?>>
        <?php if ($pin_session_until): ?><p class="tw-text-xs tw-text-emerald-700 tw-mb-3"><i class="bi bi-shield-check"></i> Sesja PIN aktywna do <?= date('H:i', $pin_session_until) ?> — PIN możesz pominąć.</p><?php endif; ?>

        <div class="tw-flex tw-justify-end tw-gap-2">
          <button type="button" class="edok-btn edok-btn-ghost" data-bs-dismiss="modal">Anuluj</button>
          <button type="submit" class="edok-btn edok-btn-primary"><i class="bi bi-pen"></i> Podpisz <?= count($sign_all_ok) ?> <?= count($sign_all_ok) >= 5 ? 'etapów' : 'etapy' ?></button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  var modalEl = document.getElementById('stepWizardModal');
  if (!modalEl) return;
  var modal = window.bootstrap ? new bootstrap.Modal(modalEl) : null;
  var paneDecision = document.getElementById('wizardPaneDecision');
  var panePin      = document.getElementById('wizardPanePin');
  var pinInput      = document.getElementById('wizardPinInput');
  var pinHidden     = document.getElementById('wizardPin');
  var nextBtn        = document.getElementById('wizardNextBtn');
  var form          = document.getElementById('wizardForm');

  function resetWizard() {
    paneDecision.classList.remove('tw-hidden');
    panePin.classList.add('tw-hidden');
    nextBtn.innerHTML = '<i class="bi bi-arrow-right"></i> Dalej';
    document.getElementById('wzStep1').classList.add('is-active'); document.getElementById('wzStep2').classList.remove('is-active');
    if (pinInput) { pinInput.value = ''; pinInput.classList.remove('is-invalid'); }
  }
  modalEl.addEventListener('shown.bs.modal', resetWizard);
  // wymóg powodu widoczny od razu po wybraniu „Odrzuć"
  modalEl.querySelectorAll('input[name="step_status"]').forEach(function (r) {
    r.addEventListener('change', function () {
      document.getElementById('wzNotesReq').classList.toggle('d-none', r.value !== 'odrzucono' || !r.checked);
      document.getElementById('wzNotesErr').classList.add('d-none');
    });
  });

  window.edokWizardSubmit = function (event, f) {
    var status = (f.querySelector('input[name="step_status"]:checked') || {}).value;
    if (!status) { event.preventDefault(); return false; }
    if (status === 'odrzucono' && !document.getElementById('wizardNotes').value.trim()) {
      event.preventDefault();
      document.getElementById('wzNotesErr').classList.remove('d-none');
      document.getElementById('wizardNotes').focus();
      return false;
    }
    if (status !== 'ok') return true; // "Z uwagami"/"Odrzuć" — bez PIN, wysyła się normalnie
    if (<?= $pin_session_until ? 'true' : 'false' ?> && <?= (int)$pin_session_until ?> * 1000 > Date.now()) return true; // aktywna sesja PIN — serwer zweryfikuje ją sam

    var onPinPane = !panePin.classList.contains('tw-hidden');
    if (!onPinPane) {
      event.preventDefault();
      paneDecision.classList.add('tw-hidden');
      panePin.classList.remove('tw-hidden');
      nextBtn.innerHTML = '<i class="bi bi-check2"></i> Potwierdź';
      document.getElementById('wzStep1').classList.remove('is-active'); document.getElementById('wzStep2').classList.add('is-active');
      setTimeout(function () { pinInput.focus(); }, 80);
      return false;
    }
    var pin = pinInput.value.trim();
    if (!/^\d{6}$/.test(pin)) {
      event.preventDefault();
      pinInput.classList.add('is-invalid');
      pinInput.focus();
      return false;
    }
    pinHidden.value = pin;
    return true; // wysyła formularz normalnie
  };
})();

function edokViewRecalc() {
  var n = document.getElementById('e_netto'), v = document.getElementById('e_vat'), b = document.getElementById('e_brutto');
  if (!n || !v || !b) return;
  var netto = parseFloat((n.value || '0').replace(',', '.').replace(/\s/g, '')) || 0;
  var vat   = parseFloat((v.value || '0').replace(',', '.').replace(/\s/g, '')) || 0;
  if (netto + vat !== 0) b.value = (netto + vat).toFixed(2).replace('.', ',');
}

// Ten sam wzorzec co edok_generate_tytul_przelewu() w PHP (Uchwała 5/2026 §2 pkt 8-9) —
// numer EODoK i typ dokumentu są tu stałe (nieedytowalne w tym formularzu), numer
// faktury i opis brane z pól edycji (opis skracany do 60 znaków tak jak w PHP).
var EDOK_NUMBER_VIEW       = <?= json_encode($doc['number'], JSON_UNESCAPED_UNICODE) ?>;
var EDOK_TYP_KEY_VIEW      = <?= json_encode($doc['typ_dokumentu'], JSON_UNESCAPED_UNICODE) ?>;
var EDOK_TYP_LABEL_VIEW    = <?= json_encode(EDOK_TYPES[$doc['typ_dokumentu']] ?? $doc['typ_dokumentu'], JSON_UNESCAPED_UNICODE) ?>;
var EDOK_KIERUNEK_VIEW     = <?= json_encode($doc['kierunek'] ?? 'wydatek', JSON_UNESCAPED_UNICODE) ?>;
var EDOK_WALUTA_VIEW       = <?= json_encode($doc['waluta'] ?: 'PLN', JSON_UNESCAPED_UNICODE) ?>;
var EDOK_FAKTURA_TYPES_VIEW = ['faktura_vat', 'faktura_korygujaca'];
function edokViewSuggestTytul() {
  if (EDOK_KIERUNEK_VIEW === 'wydatek' && (EDOK_TYP_KEY_VIEW === 'lista_plac' || (['rachunek','rachunek_zlecenie'].indexOf(EDOK_TYP_KEY_VIEW) !== -1 && document.getElementById('e_umowa') && document.getElementById('e_umowa').value.trim()))) {
    var ok = (document.getElementById('e_okres') || {}).value || '';
    var okres = /^\d{4}-\d{2}$/.test(ok) ? ok.substring(5, 7) + '/' + ok.substring(0, 4) : '';
    var um = document.getElementById('e_umowa') ? document.getElementById('e_umowa').value.trim() : '';
    document.getElementById('e_tytul').value = EDOK_TYP_KEY_VIEW === 'lista_plac'
      ? ('WYNAGRODZENIA ' + okres).trim()
      : ('WYNAGRODZENIE ' + okres).trim() + ' - umowa nr ' + um;
    return;
  }
  var nrField = document.querySelector('#metaForm [name="nr_faktury"]');
  var opisField = document.querySelector('#metaForm [name="description"]');
  var bruttoField = document.getElementById('e_brutto');
  var nr = nrField ? nrField.value.trim() : '';
  var opis = (opisField ? opisField.value : '').trim().replace(/\s+/g, ' ');
  if (opis.length > 60) opis = opis.substring(0, 60) + '...';
  if (!opis) opis = EDOK_TYP_LABEL_VIEW;
  var jestPrzychod = EDOK_KIERUNEK_VIEW === 'przychod';
  var jestFaktura = !jestPrzychod && EDOK_FAKTURA_TYPES_VIEW.indexOf(EDOK_TYP_KEY_VIEW) !== -1 && nr !== '';
  var ident = jestFaktura ? ('FAK: ' + nr) : ('DOK: ' + (EDOK_TYP_LABEL_VIEW + (nr ? ' ' + nr : '')).trim());
  var kwota = bruttoField ? bruttoField.value.trim() : '';
  var t = (jestPrzychod ? 'PRZYCHÓD: ' : 'PŁATNOŚĆ: ') + opis + ' - ' + ident + (EDOK_NUMBER_VIEW ? (' - AKC: ' + EDOK_NUMBER_VIEW) : '') + (kwota ? (' - ' + kwota + ' ' + EDOK_WALUTA_VIEW) : '');
  document.getElementById('e_tytul').value = t.trim().substring(0, 140);
}
</script>

<?php if (can_edit() && ($doc['kierunek'] ?? '') === 'przychod') include __DIR__ . '/_umowa_modal.php'; ?>
<?php if ($inline_can): ?>
<style>
.edok-ie{cursor:pointer;border-bottom:1px dashed #8a8a8a;padding:0 .1rem}
.edok-ie:hover,.edok-ie:focus-visible{background:#eef4ff;outline:none}
.edok-ie:focus-visible{outline:2px solid #1E6DFF;outline-offset:1px}
.edok-ie__ico{font-size:.7rem;color:#1E6DFF;margin-left:.3rem;opacity:.55}
.edok-ie:hover .edok-ie__ico,.edok-ie:focus-visible .edok-ie__ico{opacity:1}
.edok-ie__empty{color:#6c757d;font-style:italic}
.edok-ie-edit{display:flex;flex-wrap:wrap;gap:.25rem;align-items:flex-start}
.edok-ie-edit .form-control,.edok-ie-edit .form-select{min-width:10rem;flex:1 1 12rem}
.edok-ie-msg{flex-basis:100%;font-size:.75rem}
</style>
<script>
(function () {
  var URL_ = <?= json_encode(APP_URL . '/edok/view.php?id=' . $id) ?>, CSRF = <?= json_encode(csrf_token()) ?>;
  var RODZAJE = <?= json_encode(EDOK_RODZAJ_DZIALALNOSCI, JSON_UNESCAPED_UNICODE) ?>;
  var PROJ = <?= json_encode(array_values(array_filter(array_map('trim', array_column(db_all("SELECT DISTINCT projekt FROM edok_documents WHERE TRIM(projekt) <> '' ORDER BY projekt LIMIT 300"), 'projekt')))), JSON_UNESCAPED_UNICODE) ?>;
  function open(el) {
    if (el.dataset.editing) return;
    el.dataset.editing = '1';
    var t = el.dataset.t, f = el.dataset.f, v = el.dataset.v || '', label = (el.getAttribute('aria-label') || '').replace('Edytuj: ', '');
    var box = document.createElement('span'); box.className = 'edok-ie-edit';
    var inp;
    if (t === 'textarea') { inp = document.createElement('textarea'); inp.rows = 3; inp.className = 'form-control form-control-sm'; inp.value = v; }
    else if (t === 'dzialanie' && window.EDOK_DZ) {   // jeden wybór: rodzaj działalności albo działanie ze słownika (ustawia oba pola)
      inp = document.createElement('select'); inp.className = 'form-select form-select-sm';
      inp.add(new Option('(brak dekretacji)', '|'));
      var R = <?= json_encode(EDOK_RODZAJ_DZIALALNOSCI, JSON_UNESCAPED_UNICODE) ?>, cur = ((v === '|' || v === '') && el.dataset.s ? el.dataset.s : v).toLowerCase(), hit = false;
      ['nieodplatna', 'odplatna', 'pozostala', 'projekt'].forEach(function (g) {
        if (!R[g]) return;
        var og = document.createElement('optgroup'); og.label = g === 'projekt' ? 'Zadania publiczne / projekty' : R[g];
        if (g !== 'projekt') { var o0 = new Option(R[g] + ' (bez subkategorii)', g + '|'); if (cur === (g + '|')) { o0.selected = true; hit = true; } og.appendChild(o0); }
        window.EDOK_DZ.filter(function (d) { return d.r === g; }).forEach(function (d) { var val = g + '|' + d.n, o = new Option(d.k + ' ' + d.n, val); if (!hit && val.toLowerCase() === cur) { o.selected = true; hit = true; } og.appendChild(o); });
        inp.appendChild(og);
      });
      if (!hit && v !== '|' && v !== '') inp.add(new Option(v.replace('|', ': ') + ' (spoza słownika)', v, true, true));
      if (el.dataset.sw && (v === '|' || v === '')) setTimeout(function () { var m = box.querySelector('.edok-ie-msg'); if (m) { m.className = 'edok-ie-msg text-success'; m.textContent = 'Podpowiedź: ' + el.dataset.sw + '. Sprawdź i zapisz.'; } }, 0);
      setTimeout(function () { if (inp.showPicker) { try { inp.showPicker(); } catch (e) {} } }, 50);
    }
    else if (f === 'projekt' && window.EDOK_DZ) {   // słownik działań: wybór z listy (rodzaj ustawi się sam)
      inp = document.createElement('select'); inp.className = 'form-select form-select-sm';
      inp.add(new Option('(bez działania)', ''));
      var found = false;
      Object.keys(window.EDOK_DZ_GR).forEach(function (g) {
        var og = document.createElement('optgroup'); og.label = window.EDOK_DZ_GR[g];
        window.EDOK_DZ.filter(function (d) { return d.r === g; }).forEach(function (d) { var o = new Option(d.k + ' ' + d.n, d.r + '|' + d.n); if (!found && d.n.toLowerCase() === v.toLowerCase()) { o.selected = true; found = true; } og.appendChild(o); });
        if (og.children.length) inp.appendChild(og);
      });
      if (v && !found) inp.add(new Option(v + ' (spoza słownika)', '|' + v, true, true));
    }
    else if (t === 'select') {
      inp = document.createElement('select'); inp.className = 'form-select form-select-sm';
      inp.add(new Option('(brak)', ''));
      Object.keys(RODZAJE).forEach(function (k) { inp.add(new Option(RODZAJE[k], k, false, k === v)); });
    } else {
      inp = document.createElement('input'); inp.className = 'form-control form-control-sm';
      inp.type = t === 'date' ? 'date' : 'text'; inp.value = v;
      if (t === 'money') inp.inputMode = 'decimal';
      if (f === 'projekt') { inp.setAttribute('list', 'edokIeProj'); if (!document.getElementById('edokIeProj')) { var dl = document.createElement('datalist'); dl.id = 'edokIeProj'; PROJ.forEach(function (p) { dl.appendChild(new Option(p)); }); document.body.appendChild(dl); } }
    }
    inp.setAttribute('aria-label', label);
    var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'btn btn-sm btn-primary'; ok.innerHTML = '<i class="bi bi-check-lg" aria-hidden="true"></i>'; ok.setAttribute('aria-label', 'Zapisz');
    var no = document.createElement('button'); no.type = 'button'; no.className = 'btn btn-sm btn-outline-secondary'; no.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>'; no.setAttribute('aria-label', 'Anuluj');
    var msg = document.createElement('span'); msg.className = 'edok-ie-msg text-danger'; msg.setAttribute('role', 'alert');
    box.append(inp, ok, no, msg);
    el.style.display = 'none'; el.after(box); inp.focus();
    function close() { box.remove(); el.style.display = ''; delete el.dataset.editing; el.focus(); }
    function save() {
      ok.disabled = true; msg.textContent = '';
      var fd = new FormData(); fd.append('_csrf', CSRF); fd.append('action', 'inline_field'); fd.append('field', f); fd.append('value', inp.value);
      fetch(URL_, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (r) {
          ok.disabled = false;
          if (!r.ok) { msg.textContent = r.msg || 'Nie zapisano.'; inp.focus(); return; }
          if (r.same) { close(); return; }
          if (r.reload) { location.reload(); return; }
          el.dataset.v = r.value;
          el.innerHTML = (r.html !== '' ? r.html : '<span class="edok-ie__empty">uzupełnij</span>') + '<i class="bi bi-pencil edok-ie__ico" aria-hidden="true"></i>';
          close();
          el.style.background = '#e6f4ea'; setTimeout(function () { el.style.background = ''; }, 1200);
        })
        .catch(function () { ok.disabled = false; msg.textContent = 'Błąd sieci. Spróbuj ponownie.'; });
    }
    ok.addEventListener('click', save);
    no.addEventListener('click', close);
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); close(); }
      if (e.key === 'Enter' && (t !== 'textarea' || e.ctrlKey || e.metaKey)) { e.preventDefault(); save(); }
    });
  }
  document.addEventListener('click', function (e) { var el = e.target.closest('.edok-ie'); if (el && !e.target.closest('a')) open(el); });
  document.addEventListener('keydown', function (e) { if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('edok-ie')) { e.preventDefault(); open(e.target); } });
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
