<?php
/**
 * modules/rodo_register/logic/RodoRegisterController.php — akcje modułu Obsługa RODO (trasy w router.php).
 */

require_once __DIR__ . '/rodoRegister.php';

final class RodoRegisterController
{
    private const VIEW = __DIR__ . '/../view/';

    private function uid(): ?int { return (int)(current_user()['id'] ?? 0) ?: null; }
    private function back(string $name, array $p = []): ?string { return Router::redirect(route($name, $p)); }

    public function index(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'index.php', ['d' => rodoDashboard(), 'open' => rodoReqList(), 'breaches' => array_map('rodoBreachDecode', db_all("SELECT * FROM rodo_breaches WHERE status NOT IN ('zamkniete','bez_zgloszenia') ORDER BY wykryto_at"))]);
    }

    // ── rejestr czynności ──
    public function activities(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'activities.php', ['rows' => db_all("SELECT * FROM rodo_activities ORDER BY zbior")]);
    }

    public function activityShow(int $id): string {
        rodoMigrate();
        $a = $id ? db_one("SELECT * FROM rodo_activities WHERE id = ?", [$id]) : ['id' => 0, 'rola' => 'administrator', 'dpia' => 'nie_dotyczy', 'status' => 'szkic', 'szczegolne' => 0];
        if (!$a) { http_response_code(404); return 'Nie znaleziono czynności.'; }
        $toms = db_all("SELECT * FROM rodo_toms ORDER BY typ DESC, nazwa");
        $sel = $id ? array_map('intval', array_column(db_all("SELECT tom_id FROM rodo_activity_toms WHERE activity_id = ?", [$id]), 'tom_id')) : [];
        return Router::view(self::VIEW . 'activityForm.php', ['a' => $a, 'toms' => $toms, 'tomSel' => $sel]);
    }

    public function activitySave(int $id): ?string {
        rodoMigrate();
        $f = ['zbior', 'cel', 'podstawa', 'kategorie_osob', 'kategorie_danych', 'odbiorcy', 'transfer_poza_eog', 'retencja', 'srodki', 'wlasciciel', 'moduly', 'lokalizacja'];
        $d = [];
        foreach ($f as $k) $d[$k] = trim((string)($_POST[$k] ?? ''));
        $d['forma'] = isset(RODO_FORMY[$_POST['forma'] ?? '']) ? $_POST['forma'] : 'elektroniczna';
        $d['szczegolne'] = empty($_POST['szczegolne']) ? 0 : 1;
        $d['rola'] = in_array($_POST['rola'] ?? '', ['administrator', 'procesor', 'wspoladministrator'], true) ? $_POST['rola'] : 'administrator';
        $d['dpia'] = in_array($_POST['dpia'] ?? '', ['nie_dotyczy', 'wymagane', 'wykonana'], true) ? $_POST['dpia'] : 'nie_dotyczy';
        $d['status'] = in_array($_POST['status'] ?? '', ['szkic', 'zatwierdzone'], true) ? $_POST['status'] : 'szkic';
        if ($d['zbior'] === '' || $d['cel'] === '') { flash_set('warning', 'Nazwa zbioru i cel przetwarzania są wymagane.'); return $this->back('rodo.activity', ['id' => $id]); }
        if (!empty($_POST['przeglad'])) $d['przegladniete_at'] = date('Y-m-d H:i:s');
        $rp = (int)($_POST['ryzyko_p'] ?? 0); $rs = (int)($_POST['ryzyko_s'] ?? 0);
        $d['ryzyko_p'] = isset(RODO_RISK_P[$rp]) ? $rp : null;
        $d['ryzyko_s'] = isset(RODO_RISK_S[$rs]) ? $rs : null;
        $d['ryzyko_opis'] = trim((string)($_POST['ryzyko_opis'] ?? ''));
        $d['podstawa_art9'] = $d['szczegolne'] ? implode(',', array_values(array_intersect(array_keys(RODO_ART9), (array)($_POST['podstawa_art9'] ?? [])))) : '';
        $rm = trim((string)($_POST['retencja_mies'] ?? ''));
        $d['retencja_mies'] = $rm === '' ? null : max(0, min(1200, (int)$rm));
        if ($d['szczegolne'] && $d['podstawa_art9'] === '' && ($_POST['status'] ?? '') === 'zatwierdzone') { flash_set('warning', 'Dane szczególnych kategorii: wskaż podstawę z art. 9 ust. 2 przed zatwierdzeniem.'); return $this->back('rodo.activity', ['id' => $id]); }
        if ($id) db_update('rodo_activities', $d, $id); else $id = db_insert('rodo_activities', $d);
        rodoSaveActivityToms((int)$id, (array)($_POST['toms'] ?? []));
        audit_log('rodo.activity.save', ['id' => $id]);
        flash_set('success', 'Zapisano czynność przetwarzania.');
        return $this->back('rodo.activity', ['id' => $id]);
    }

    /** Eksport rejestru (art. 30) do CSV — do okazania UODO. */
    // ── środki techniczne i organizacyjne (TOMs) ──
    public function toms(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'toms.php', ['rows' => rodoTomsReport()]);
    }

    public function tomShow(int $id): string {
        rodoMigrate();
        $t = $id ? db_one("SELECT * FROM rodo_toms WHERE id = ?", [$id]) : ['id' => 0, 'nazwa' => '', 'typ' => 'techniczny', 'opis' => '', 'status' => 'wdrozony', 'odpowiedzialny' => '', 'przeglad_at' => null];
        if (!$t) { http_response_code(404); return 'Nie znaleziono środka.'; }
        $acts = db_all("SELECT id, zbior FROM rodo_activities ORDER BY zbior");
        $sel = $id ? array_map('intval', array_column(db_all("SELECT activity_id FROM rodo_activity_toms WHERE tom_id = ?", [$id]), 'activity_id')) : [];
        return Router::view(self::VIEW . 'tomForm.php', compact('t', 'acts', 'sel'));
    }

    public function tomSave(int $id): ?string {
        rodoMigrate();
        $d = ['nazwa' => trim((string)($_POST['nazwa'] ?? '')), 'opis' => trim((string)($_POST['opis'] ?? '')), 'odpowiedzialny' => trim((string)($_POST['odpowiedzialny'] ?? '')),
              'typ' => ($_POST['typ'] ?? '') === 'organizacyjny' ? 'organizacyjny' : 'techniczny',
              'status' => isset(RODO_TOM_STATUS[$_POST['status'] ?? '']) ? $_POST['status'] : 'wdrozony', 'updated_at' => date('Y-m-d H:i:s')];
        if ($d['nazwa'] === '') { flash_set('warning', 'Podaj nazwę środka.'); return $this->back('rodo.tom', ['id' => $id]); }
        if (!empty($_POST['przeglad'])) $d['przeglad_at'] = date('Y-m-d');
        if ($id) db_update('rodo_toms', $d, $id); else $id = (int)db_insert('rodo_toms', $d);
        db_exec("DELETE FROM rodo_activity_toms WHERE tom_id = ?", [$id]);
        foreach (array_unique(array_map('intval', (array)($_POST['czynnosci'] ?? []))) as $a) if ($a > 0) db_exec("INSERT OR IGNORE INTO rodo_activity_toms (activity_id, tom_id) VALUES (?, ?)", [$a, $id]);
        audit_log('rodo.tom.save', ['id' => $id]);
        flash_set('success', 'Zapisano środek „' . $d['nazwa'] . '”.');
        return $this->back('rodo.toms');
    }

    public function tomDelete(int $id): ?string {
        rodoMigrate();
        db_exec("DELETE FROM rodo_activity_toms WHERE tom_id = ?", [$id]);
        db_exec("DELETE FROM rodo_toms WHERE id = ?", [$id]);
        audit_log('rodo.tom.delete', ['id' => $id]);
        flash_set('success', 'Usunięto środek.');
        return $this->back('rodo.toms');
    }

    // ── polityka bezpieczeństwa ──
    public function policies(): string {
        rodoMigrate();
        require_once dirname(__DIR__) . '/lib/SecurityPolicy.php';
        SecurityPolicy::migrate();
        $cur = SecurityPolicy::current();
        $rows = db_all("SELECT p.*, (SELECT COUNT(*) FROM rodo_policy_acceptances a WHERE a.policy_id = p.id) AS akceptacji FROM rodo_policies p ORDER BY p.id DESC");
        $edit = isset($_GET['edytuj']) ? db_one("SELECT * FROM rodo_policies WHERE id = ? AND opublikowano_at IS NULL", [(int)$_GET['edytuj']]) : null;
        if (!$edit && isset($_GET['nowa'])) {
            $edit = ['id' => 0, 'wersja' => '', 'tytul' => $cur['tytul'] ?? 'Polityka bezpieczeństwa danych osobowych', 'tresc' => $cur['tresc'] ?? '', 'dotyczy' => $cur['dotyczy'] ?? 'wszyscy'];
        }
        return Router::view(self::VIEW . 'policies.php', ['rows' => $rows, 'cur' => $cur, 'stats' => $cur ? SecurityPolicy::stats($cur) : null, 'edit' => $edit]);
    }

    public function policySave(int $id): ?string {
        rodoMigrate();
        require_once dirname(__DIR__) . '/lib/SecurityPolicy.php';
        SecurityPolicy::migrate();
        $d = ['wersja' => trim((string)($_POST['wersja'] ?? '')), 'tytul' => trim((string)($_POST['tytul'] ?? '')), 'tresc' => trim((string)($_POST['tresc'] ?? '')),
              'dotyczy' => isset(SecurityPolicy::SCOPES[$_POST['dotyczy'] ?? '']) ? $_POST['dotyczy'] : 'wszyscy', 'updated_at' => date('Y-m-d H:i:s')];
        if ($d['wersja'] === '' || $d['tytul'] === '' || $d['tresc'] === '') { flash_set('warning', 'Podaj numer wersji, tytuł i treść polityki.'); return Router::redirect(route('rodo.policies', $id ? ['edytuj' => $id] : ['nowa' => 1])); }
        if (db_one("SELECT 1 FROM rodo_policies WHERE wersja = ? AND id <> ?", [$d['wersja'], $id])) { flash_set('warning', 'Wersja „' . $d['wersja'] . '” już istnieje — nadaj nowy numer.'); return Router::redirect(route('rodo.policies', $id ? ['edytuj' => $id] : ['nowa' => 1])); }
        if ($id) {
            if (!db_one("SELECT 1 FROM rodo_policies WHERE id = ? AND opublikowano_at IS NULL", [$id])) { flash_set('warning', 'Opublikowanej wersji nie można zmieniać — utwórz nową.'); return $this->back('rodo.policies'); }
            db_update('rodo_policies', $d, $id);
        } else $id = (int)db_insert('rodo_policies', $d + ['created_by' => $this->uid()]);
        $pub = ($_POST['akcja'] ?? '') === 'publikuj';
        if ($pub) db_exec("UPDATE rodo_policies SET opublikowano_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $id]);
        audit_log($pub ? 'rodo.policy.publish' : 'rodo.policy.save', ['id' => $id, 'wersja' => $d['wersja']]);
        flash_set('success', $pub ? 'Opublikowano wersję ' . $d['wersja'] . '. Konta w zakresie zobaczą ją przy najbliższym wejściu do SZO.' : 'Zapisano szkic wersji ' . $d['wersja'] . '.');
        return $this->back('rodo.policies');
    }

    // ── historia zgód ──
    public function consents(): string {
        rodoMigrate();
        require_once dirname(__DIR__) . '/lib/ConsentLog.php';
        $nowe = ConsentLog::sync();
        $f = ['kind' => (string)($_GET['kind'] ?? ''), 'type' => (string)($_GET['type'] ?? ''), 'q' => (string)($_GET['q'] ?? '')];
        $subject = null;
        if (isset($_GET['subj'], $_GET['sid']) && isset(ConsentLog::SUBJECTS[$_GET['subj']])) $subject = ['type' => $_GET['subj'], 'id' => (int)$_GET['sid'], 'rows' => ConsentLog::history($_GET['subj'], (int)$_GET['sid'])];
        return Router::view(self::VIEW . 'consents.php', ['rows' => ConsentLog::search($f), 'f' => $f, 'subject' => $subject, 'nowe' => $nowe]);
    }

    /** Raport w CSV (kolumny, filtry i pozycje jak przy wydruku) — dla raportów z wyborem kolumn. */
    public function reportCsv(string $typ): ?string {
        rodoMigrate();
        require_once __DIR__ . '/rodoColumns.php';
        $data = isset(RODO_REPORT_COLS[$typ]) ? $this->reportData($typ) : null;
        if (!$data) { http_response_code(404); return 'Ten raport nie ma wersji CSV.'; }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rodo-' . $typ . '-' . date('Y-m-d') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, array_map(fn($k) => RODO_REPORT_COLS[$typ][$k][0], $data['kol']), ';', '"', '\\');
        foreach ($data['rows'] as $r) fputcsv($o, array_map(fn($k) => rodoColText($typ, $k, $r), $data['kol']), ';', '"', '\\');
        fclose($o);
        audit_log('rodo.report.csv', ['typ' => $typ, 'kol' => $data['kol']]);
        return null;
    }

    public function activitiesCsv(): ?string {
        rodoMigrate();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejestr-czynnosci-przetwarzania-' . date('Y-m-d') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");
        $cols = ['zbior' => 'Zbiór / czynność', 'forma' => 'Forma zbioru', 'lokalizacja' => 'Miejsce przechowywania', 'rola' => 'Rola', 'cel' => 'Cel', 'podstawa' => 'Podstawa prawna', 'kategorie_osob' => 'Kategorie osób', 'kategorie_danych' => 'Kategorie danych',
            'szczegolne' => 'Dane szczególne', 'odbiorcy' => 'Odbiorcy', 'transfer_poza_eog' => 'Transfer poza EOG', 'retencja' => 'Termin usunięcia', 'srodki' => 'Środki bezpieczeństwa', 'dpia' => 'DPIA', 'status' => 'Status',
            'podstawa_art9' => 'Podstawa z art. 9 ust. 2', 'retencja_mies' => 'Okres przechowywania (mies.)', 'ryzyko' => 'Ocena ryzyka (P × S)', 'ryzyko_opis' => 'Zagrożenia', 'toms_txt' => 'Wdrożone środki (TOMs)'];
        fputcsv($o, array_values($cols), ';', '"', '\\');
        foreach (rodoWithToms(db_all("SELECT * FROM rodo_activities ORDER BY zbior")) as $r) {
            $r['podstawa_art9'] = rodoArt9Text((string)($r['podstawa_art9'] ?? ''));
            $r['ryzyko'] = rodoRiskText(($r['ryzyko_p'] ?? null) ? (int)$r['ryzyko_p'] : null, ($r['ryzyko_s'] ?? null) ? (int)$r['ryzyko_s'] : null);
            $r['szczegolne'] = $r['szczegolne'] ? 'tak' : 'nie';
            fputcsv($o, array_map(fn($k) => $r[$k] ?? '', array_keys($cols)), ';', '"', '\\');
        }
        fclose($o);
        audit_log('rodo.activities.export');
        return null;
    }

    // ── podmioty przetwarzające ──
    public function processors(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'processors.php', ['rows' => db_all("SELECT * FROM rodo_processors ORDER BY nazwa")]);
    }

    public function processorSave(int $id): ?string {
        rodoMigrate();
        $d = [];
        foreach (['nazwa', 'zakres', 'kraj', 'transfer_podstawa', 'uwagi'] as $k) $d[$k] = trim((string)($_POST[$k] ?? ''));
        $d['umowa_status'] = in_array($_POST['umowa_status'] ?? '', ['brak', 'w_toku', 'podpisana', 'nie_dotyczy'], true) ? $_POST['umowa_status'] : 'brak';
        $d['umowa_data'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['umowa_data'] ?? '')) ? $_POST['umowa_data'] : null;
        $d['umowa_do'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['umowa_do'] ?? '')) ? $_POST['umowa_do'] : null;
        $d['poza_eog'] = empty($_POST['poza_eog']) ? 0 : 1;
        $d['transfer_mech'] = $d['poza_eog'] && isset(RODO_TRANSFER_MECH[$_POST['transfer_mech'] ?? '']) ? $_POST['transfer_mech'] : '';
        if ($d['nazwa'] === '') { flash_set('warning', 'Nazwa jest wymagana.'); return $this->back('rodo.processors'); }
        if ($d['umowa_do'] && $d['umowa_data'] && $d['umowa_do'] < $d['umowa_data']) { flash_set('warning', 'Data końca umowy nie może być wcześniejsza niż data zawarcia.'); return $this->back('rodo.processors'); }
        if ($id) db_update('rodo_processors', $d, $id); else db_insert('rodo_processors', $d);
        audit_log('rodo.processor.save', ['id' => $id, 'nazwa' => $d['nazwa']]);
        flash_set($d['poza_eog'] && $d['transfer_mech'] === '' && $d['transfer_podstawa'] === '' ? 'warning' : 'success',
            $d['poza_eog'] && $d['transfer_mech'] === '' && $d['transfer_podstawa'] === '' ? 'Zapisano „' . $d['nazwa'] . '”, ale transfer poza EOG nie ma wskazanej podstawy (rozdz. V RODO).' : 'Zapisano podmiot przetwarzający.');
        return $this->back('rodo.processors');
    }

    // ── wnioski osób ──
    public function requests(): string {
        rodoMigrate();
        $st = (string)($_GET['status'] ?? '');
        return Router::view(self::VIEW . 'requests.php', ['rows' => rodoReqList($st), 'status' => $st]);
    }

    public function requestNew(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'requestForm.php', []);
    }

    public function requestCreate(): ?string {
        rodoMigrate();
        $email = trim((string)($_POST['email'] ?? ''));
        if (trim((string)($_POST['wnioskodawca'] ?? '')) === '' || ($email === '' && trim((string)($_POST['pesel'] ?? '')) === '')) {
            flash_set('warning', 'Podaj imię i nazwisko oraz e-mail albo PESEL wnioskodawcy — bez tego nie da się znaleźć jego danych.');
            return $this->back('rodo.request.new');
        }
        $id = rodoReqCreate($_POST, $this->uid());
        flash_set('success', 'Zarejestrowano wniosek. Termin odpowiedzi: ' . rodoReqGet($id)['termin'] . '.');
        return $this->back('rodo.request', ['id' => $id]);
    }

    public function requestShow(int $id): string {
        rodoMigrate();
        $r = rodoReqGet($id);
        if (!$r) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        audit_log('rodo.request.view', ['id' => $id]);
        return Router::view(self::VIEW . 'requestShow.php', [
            'r' => $r, 'found' => rodoFindSubject(rodoSubjectOf($r)), 'log' => db_all("SELECT * FROM rodo_request_log WHERE request_id = ? ORDER BY id DESC", [$id]),
        ]);
    }

    public function requestUpdate(int $id): ?string {
        rodoMigrate();
        $r = rodoReqGet($id);
        if (!$r) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        $action = (string)($_POST['akcja'] ?? 'zapisz');
        if ($action === 'zweryfikowano') {
            db_update('rodo_requests', ['tozsamosc_zweryfikowana_at' => date('Y-m-d H:i:s'), 'tozsamosc_metoda' => trim((string)($_POST['metoda'] ?? '')), 'status' => 'w_toku'], $id);
            rodoReqLog($id, 'tożsamość zweryfikowana', trim((string)($_POST['metoda'] ?? '')), $this->uid());
        } elseif ($action === 'przedluz') {
            if (!$r['termin_przedluzony']) {
                db_update('rodo_requests', ['termin' => date('Y-m-d', strtotime($r['termin'] . ' +60 days')), 'termin_przedluzony' => 1], $id);
                rodoReqLog($id, 'przedłużono termin o 2 miesiące', 'art. 12 ust. 3 — powiadom wnioskodawcę przed upływem pierwszego miesiąca', $this->uid());
            }
        } else {
            $status = isset(RODO_REQUEST_STATUS[$_POST['status'] ?? '']) ? $_POST['status'] : $r['status'];
            $done = in_array($status, ['zrealizowane', 'odmowa'], true);
            db_update('rodo_requests', [
                'status' => $status, 'odpowiedz' => fcEncrypt(trim((string)($_POST['odpowiedz'] ?? '')), rodoReqCtx('odpowiedz')),
                'zamkniete_at' => $done ? ($r['zamkniete_at'] ?? date('Y-m-d H:i:s')) : null,
            ], $id);
            rodoReqLog($id, 'zmiana statusu', $status, $this->uid());
        }
        audit_log('rodo.request.update', ['id' => $id, 'akcja' => $action]);
        flash_set('success', 'Zapisano.');
        return $this->back('rodo.request', ['id' => $id]);
    }

    public function requestExport(int $id): ?string {
        rodoMigrate();
        $r = rodoReqGet($id);
        if (!$r) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        if (empty($r['tozsamosc_zweryfikowana_at'])) { flash_set('warning', 'Eksport danych jest możliwy dopiero po zweryfikowaniu tożsamości.'); return $this->back('rodo.request', ['id' => $id]); }
        rodoReqLog($id, 'eksport danych', '', $this->uid());
        audit_log('rodo.request.export', ['id' => $id]);
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        AuditLogger::log('export', 'rodo_requests', $id, 'paczka_rodo');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="dane-osoby-wniosek-' . $id . '.json"');
        require_once dirname(__DIR__) . '/lib/DsaExportService.php';
        return DsaExportService::json(DsaExportService::build($r));
    }

    /** Paczka RODO (art. 15) do wydruku: dane osoby + cel, podstawa, odbiorcy i okres z rejestru czynności. */
    public function requestPackage(int $id): ?string {
        rodoMigrate();
        $r = rodoReqGet($id);
        if (!$r) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        if (empty($r['tozsamosc_zweryfikowana_at'])) { flash_set('warning', 'Paczkę danych można przygotować dopiero po zweryfikowaniu tożsamości.'); return $this->back('rodo.request', ['id' => $id]); }
        $cel = $this->purpose();
        if ($cel === null) {
            $tytul = 'Paczka RODO — wniosek #' . $id;
            $urls = ['ezd' => route('rodo.request.package', ['id' => $id, 'cel' => 'ezd']), 'wew' => route('rodo.request.package', ['id' => $id, 'cel' => 'wew'])];
            return Router::view(self::VIEW . 'purpose.php', ['tytul' => $tytul, 'format' => 'Wydruk', 'urls' => $urls, 'action' => route('rodo.request.package', ['id' => $id]), 'cols' => [], 'sel' => []]);
        }
        require_once dirname(__DIR__) . '/lib/DsaExportService.php';
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        $p = DsaExportService::build($r);
        rodoReqLog($id, 'paczka RODO (wydruk)', $cel === 'ezd' ? 'do EZD' : 'wewnętrzna', $this->uid());
        AuditLogger::log('export', 'rodo_requests', $id, 'paczka_rodo_html', null, ['cel' => $cel, 'zbiory' => array_column($p['zbiory'], 'tabela')], true);
        $codes = '';
        if ($cel === 'ezd') {
            try { require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php';
                  $codes = (string)DocRegistry::printFooterHtml('rodo_raport', 'paczka#' . $id, 'Paczka RODO — wniosek #' . $id, 'modules/rodo_register/router.php'); }
            catch (\Throwable $e) { error_log('[rodo_register] kody paczki: ' . $e->getMessage()); }
        }
        return Router::view(self::VIEW . 'dsaPackage.php', ['p' => $p, 'r' => $r, 'cel' => $cel, 'kto' => (string)(current_user()['name'] ?? ''), 'codes' => $codes]);
    }

    public function requestErase(int $id): ?string {
        rodoMigrate();
        $r = rodoReqGet($id);
        if (!$r) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        if (($_POST['potwierdz'] ?? '') !== 'USUN') { flash_set('warning', 'Wpisz USUN, aby potwierdzić nieodwracalną anonimizację.'); return $this->back('rodo.request', ['id' => $id]); }
        try {
            $done = rodoErase($r, $this->uid());
            require_once dirname(__DIR__) . '/lib/AuditLogger.php';
            AuditLogger::log('erase', 'rodo_requests', $id, '', null, $done ?: []);
            flash_set('success', $done ? 'Zanonimizowano: ' . implode(', ', array_map(fn($k, $v) => "$k ($v)", array_keys($done), $done)) . '.' : 'Nie było danych do anonimizacji — pozostałe zbiory są zatrzymane z mocy prawa.');
        } catch (\Throwable $e) { flash_set('danger', $e->getMessage()); }
        return $this->back('rodo.request', ['id' => $id]);
    }

    // ── naruszenia ──
    public function breaches(): string {
        rodoMigrate();
        return Router::view(self::VIEW . 'breaches.php', ['rows' => array_map('rodoBreachDecode', db_all("SELECT * FROM rodo_breaches ORDER BY wykryto_at DESC"))]);
    }

    public function breachShow(int $id): string {
        rodoMigrate();
        $b = $id ? db_one("SELECT * FROM rodo_breaches WHERE id = ?", [$id]) : ['id' => 0, 'wykryto_at' => date('Y-m-d H:i:s'), 'ryzyko' => 'nieoceniono', 'status' => 'wykryte', 'opis' => '', 'skutki' => ''];
        if (!$b) { http_response_code(404); return 'Nie znaleziono naruszenia.'; }
        return Router::view(self::VIEW . 'breachForm.php', ['b' => $id ? rodoBreachDecode($b) : $b + ['ocena_in' => [], 'near_miss' => 0], 'actions' => $id ? rodoBreachActions($id) : []]);
    }

    /** Dziennik działań naprawczych: dodanie działania albo oznaczenie jako wykonane (POST). */
    public function breachAction(int $id): ?string {
        rodoMigrate();
        if (!db_one("SELECT 1 FROM rodo_breaches WHERE id = ?", [$id])) { http_response_code(404); return 'Nie znaleziono naruszenia.'; }
        $done = (int)($_POST['wykonano'] ?? 0);
        if ($done > 0) {
            db_exec("UPDATE rodo_breach_actions SET status = 'wykonane', wykonano_at = ? WHERE id = ? AND breach_id = ?", [date('Y-m-d H:i:s'), $done, $id]);
            flash_set('success', 'Oznaczono działanie jako wykonane.');
        } else {
            $opis = trim((string)($_POST['opis'] ?? ''));
            if ($opis === '') { flash_set('warning', 'Opisz działanie naprawcze.'); return $this->back('rodo.breach', ['id' => $id]); }
            $t = (string)($_POST['termin'] ?? '');
            db_insert('rodo_breach_actions', ['breach_id' => $id, 'opis' => mb_substr($opis, 0, 2000), 'odpowiedzialny' => mb_substr(trim((string)($_POST['odpowiedzialny'] ?? '')), 0, 200),
                'termin' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) ? $t : null, 'created_by' => $this->uid()]);
            flash_set('success', 'Dodano działanie naprawcze.');
        }
        audit_log('rodo.breach.action', ['id' => $id]);
        return $this->back('rodo.breach', ['id' => $id]);
    }

    public function breachSave(int $id): ?string {
        rodoMigrate();
        if (trim((string)($_POST['opis'] ?? '')) === '') { flash_set('warning', 'Opis naruszenia jest wymagany.'); return $this->back('rodo.breach', ['id' => $id]); }
        $id = rodoBreachSave($_POST, $id ?: null, $this->uid());
        flash_set('success', 'Zapisano naruszenie. Termin zgłoszenia do UODO: ' . rodoBreachDecode(db_one("SELECT * FROM rodo_breaches WHERE id = ?", [$id]))['uodo_do'] . '.');
        return $this->back('rodo.breach', ['id' => $id]);
    }

    // ── wydruki raportów ──
    private const REPORTS = [
        'czynnosci' => 'Rejestr czynności przetwarzania danych osobowych (art. 30 RODO)',
        'zbiory'    => 'Wykaz zbiorów danych osobowych wg formy zbioru',
        'podmioty'  => 'Wykaz podmiotów przetwarzających i odbiorców danych (art. 28 RODO)',
        'naruszenia' => 'Rejestr naruszeń ochrony danych osobowych (art. 33 ust. 5 RODO)',
        'wnioski'   => 'Rejestr wniosków osób, których dane dotyczą (art. 15–21 RODO)',
        'retencja'  => 'Reguły i raport retencji danych osobowych',
        'lokalizacje' => 'Rejestr lokalizacji danych osobowych (miejsca przechowywania zbiorów)',
        'ryzyko'    => 'Analiza ryzyka czynności przetwarzania (prawdopodobieństwo × skutek)',
        'toms'      => 'Katalog środków technicznych i organizacyjnych (art. 32 RODO)',
        'dostep'    => 'Kto może przetwarzać dane — role i osoby upoważnione do zbiorów (art. 29 RODO)',
    ];

    public function reports(): string {
        rodoMigrate();
        require_once __DIR__ . '/rodoColumns.php';
        $wzory = db_all("SELECT * FROM rodo_report_templates ORDER BY nazwa");
        return Router::view(self::VIEW . 'reports.php', ['reports' => self::REPORTS, 'wzory' => $wzory]);
    }

    /** Kreator wzoru raportu: rodzaj, kolumny, filtry, nazwa. ?id= edycja zapisanego wzoru, ?typ= rodzaj na start. */
    public function templateForm(): string {
        rodoMigrate();
        require_once __DIR__ . '/rodoColumns.php';
        $w = rodoTemplate((int)($_GET['id'] ?? 0));
        $typ = $w['typ'] ?? (isset(RODO_REPORT_COLS[(string)($_GET['typ'] ?? '')]) ? (string)$_GET['typ'] : 'czynnosci');
        $kol = rodoSelectedCols($typ, $w ? (string)$w['kol'] : []);
        $f = $w ? (json_decode((string)$w['filtry'], true) ?: []) : [];
        $types = array_intersect_key(self::REPORTS, RODO_REPORT_COLS);
        $ids = rodoIds($f['ids'] ?? []);
        return Router::view(self::VIEW . 'templateForm.php', compact('w', 'typ', 'kol', 'f', 'types', 'ids'));
    }

    public function templateSave(): ?string {
        rodoMigrate();
        require_once __DIR__ . '/rodoColumns.php';
        $id = (int)($_POST['id'] ?? 0);
        $typ = (string)($_POST['typ'] ?? '');
        $nazwa = trim((string)($_POST['nazwa'] ?? ''));
        if (!isset(RODO_REPORT_COLS[$typ]) || $nazwa === '') { flash_set('warning', 'Podaj nazwę wzoru i wybierz rodzaj raportu.'); return Router::redirect(route('rodo.template.form', $id ? ['id' => $id] : ['typ' => $typ])); }
        $kol = rodoSelectedCols($typ, (array)($_POST['kol'][$typ] ?? []));
        $f = [];
        foreach (rodoReportFilters($typ) as $pole => [, $opts]) {
            $v = (string)($_POST['f'][$typ][$pole] ?? '');
            if ($v !== '' && isset($opts[$v])) $f[$pole] = $v;
        }
        if (isset(RODO_REPORT_ROWS[$typ]) && (string)($_POST['wybor'][$typ] ?? '') === 'wybrane') {
            $ids = array_values(array_intersect(rodoIds((array)($_POST['ids'][$typ] ?? [])), array_keys(rodoRowChoices($typ))));
            if ($ids) $f['ids'] = $ids;
        }
        $row = ['nazwa' => mb_substr($nazwa, 0, 200), 'typ' => $typ, 'kol' => implode(',', $kol), 'filtry' => json_encode($f, JSON_UNESCAPED_UNICODE), 'opis' => mb_substr(trim((string)($_POST['opis'] ?? '')), 0, 1000)];
        if ($id && rodoTemplate($id)) {
            db_exec("UPDATE rodo_report_templates SET nazwa = ?, typ = ?, kol = ?, filtry = ?, opis = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = (int)db_insert('rodo_report_templates', $row + ['created_by' => $this->uid()]);
        }
        audit_log('rodo.template.save', ['id' => $id, 'typ' => $typ]);
        flash_set('success', 'Zapisano wzór raportu „' . $row['nazwa'] . '”.');
        return Router::redirect(route('rodo.reports'));
    }

    public function templateDelete(int $id): ?string {
        rodoMigrate();
        db_exec("DELETE FROM rodo_report_templates WHERE id = ?", [$id]);
        audit_log('rodo.template.delete', ['id' => $id]);
        flash_set('success', 'Usunięto wzór raportu.');
        return Router::redirect(route('rodo.reports'));
    }

    /** Dane raportu (wspólne dla wydruku HTML i PDF) albo null, gdy nie ma takiego raportu. */
    private function reportData(string $typ): ?array {
        if (!isset(self::REPORTS[$typ])) return null;
        $data = ['typ' => $typ, 'tytul' => self::REPORTS[$typ], 'org' => defined('ORG_NAME') ? ORG_NAME : '', 'kto' => (string)(current_user()['name'] ?? ''), 'kiedy' => date('Y-m-d H:i')];
        match ($typ) {
            'czynnosci', 'zbiory' => $data['rows'] = rodoWithToms(db_all("SELECT * FROM rodo_activities ORDER BY " . ($typ === 'zbiory' ? "forma, " : "") . "zbior")),
            'podmioty'  => $data['rows'] = db_all("SELECT * FROM rodo_processors ORDER BY nazwa"),
            'naruszenia' => $data['rows'] = array_map('rodoBreachDecode', db_all("SELECT * FROM rodo_breaches ORDER BY wykryto_at")),
            'wnioski'   => $data['rows'] = array_map('rodoReqDecode', db_all("SELECT * FROM rodo_requests ORDER BY id")),
            'retencja'  => $data['rows'] = rodoRetentionReport(),
            'lokalizacje' => $data['rows'] = rodoLocations(),
            'ryzyko'    => $data['rows'] = rodoRiskRows(),
            'toms'      => $data['rows'] = rodoTomsReport(),
            'dostep'    => $data['access'] = rodoAccessData(),
        };
        require_once __DIR__ . '/rodoColumns.php';
        $ctx = rodoReportCtx($typ);
        if (isset($data['rows'])) $data['rows'] = rodoApplyFilters($typ, $data['rows'], $ctx['f']);
        if ($ctx['ids'] && isset($data['rows'])) $data['rows'] = array_values(array_filter($data['rows'], fn($r) => in_array((int)($r['id'] ?? 0), $ctx['ids'], true)));
        if ($ctx['wzor']) $data['tytul'] = $ctx['wzor']['nazwa'] . ' — ' . $data['tytul'];
        $data['kol'] = $ctx['kol'];
        $data['params'] = $ctx['params'];
        $data['filtry_opis'] = trim(rodoFiltersText($typ, $ctx['f']) . ($ctx['ids'] ? '; wybrane pozycje: ' . count($data['rows'] ?? []) : ''), '; ');
        return $data;
    }

    /**
     * Przeznaczenie dokumentu (?cel=): 'ezd' — dokument do EZD, z kodem QR i kreskowym (wpis w rejestrze dokumentów),
     * 'wew' — do użytku wewnętrznego, bez kodów. null = jeszcze nie wybrano: wtedy zawsze pokazujemy pytanie.
     */
    private function purpose(): ?string {
        $c = (string)($_GET['cel'] ?? '');
        return in_array($c, ['ezd', 'wew'], true) ? $c : null;
    }

    /** Ekran z pytaniem o przeznaczenie dokumentu przed wydrukiem / pobraniem. */
    private function askPurpose(string $typ, string $tytul, string $format, string $routeName): string {
        require_once __DIR__ . '/rodoColumns.php';
        $ctx  = rodoReportCtx($typ);
        $keep = array_diff_key($ctx['params'], ['kol' => 1, 'ids' => 1]);   // filtry i wzór przechodzą dalej, kolumny wybiera się w formularzu
        $urls = ['ezd' => route($routeName, ['typ' => $typ, 'cel' => 'ezd'] + $ctx['params']), 'wew' => route($routeName, ['typ' => $typ, 'cel' => 'wew'] + $ctx['params'])];
        $action = route($routeName, ['typ' => $typ] + $keep);   // formularz GET: parametry z adresu (np. _route) idą jako pola ukryte
        $cols = RODO_REPORT_COLS[$typ] ?? [];
        $sel  = $ctx['kol'];
        $rowsChoice = rodoRowChoices($typ);
        $rowsSel = $ctx['ids'] ?: array_keys($rowsChoice);
        return Router::view(self::VIEW . 'purpose.php', compact('tytul', 'format', 'urls', 'action', 'cols', 'sel', 'rowsChoice', 'rowsSel'));
    }

    /** Wydruk raportu: samodzielna strona A4 (bez menu), przycisk Drukuj / Zapisz jako PDF z przeglądarki. */
    public function report(string $typ): ?string {
        rodoMigrate();
        $data = $this->reportData($typ);
        if (!$data) { http_response_code(404); return 'Nie ma takiego raportu.'; }
        $cel = $this->purpose();
        if ($cel === null) return $this->askPurpose($typ, (string)$data['tytul'], 'Wydruk', 'rodo.report');
        require_once __DIR__ . '/rodoColumns.php';
        $kol = $data['kol'];
        audit_log('rodo.report.print', ['typ' => $typ, 'cel' => $cel, 'kol' => $kol]);
        $html = Router::view(self::VIEW . 'print.php', $data + ['cel' => $cel, 'kol' => $kol]);
        // Stopka z kodami Code128 + QR (rejestr dokumentów) tylko w dokumencie do EZD: na ekranie na końcu strony, w druku na dole każdej kartki
        $codes = $cel === 'ezd' ? $this->codes($typ, (string)$data['tytul'], false) : '';
        if ($codes !== '') {
            $inj = '<style>.doc-foot{margin-top:18px;padding-top:6px;border-top:1px solid #bbb}@media print{.doc-foot{position:fixed;left:0;right:0;bottom:0;margin:0;background:#fff}body{margin-bottom:22mm}}</style>'
                 . '<div class="doc-foot">' . $codes . '</div>';
            $pos = strripos($html, '</body>');
            $html = $pos !== false ? substr($html, 0, $pos) . $inj . substr($html, $pos) : $html . $inj;
        }
        return $html;
    }

    /**
     * Kody Code128 + QR dla wydruku raportu — kod stały dla raportu danego dnia (typ + data). '' gdy się nie udało (nie blokuje wydruku).
     * $pdf = true: tabela z obrazami (mPDF nie obsługuje flexa) do SetHTMLFooter, false: gotowa stopka HTML.
     */
    private function codes(string $typ, string $tytul, bool $pdf): string {
        try {
            require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php';
            $ref = $typ . '#' . date('Y-m-d');
            if (!$pdf) return DocRegistry::printFooterHtml('rodo_raport', $ref, $tytul, 'modules/rodo_register/router.php');
            $f = DocRegistry::printCodes('rodo_raport', $ref, $tytul, 'modules/rodo_register/router.php');
            if (!$f) return '';
            $img = fn(?string $png, string $st) => $png ? '<img src="data:image/png;base64,' . base64_encode($png) . '" style="' . $st . '">' : '';
            return '<table width="100%" style="font-size:6.5pt;color:#555;margin-bottom:2pt"><tr><td width="12mm">' . $img($f['qr'] ?? null, 'height:10mm;width:10mm')
                . '</td><td>' . $img($f['bar'] ?? null, 'height:6mm;width:42mm') . '<br><span style="font-family:dejavusansmono">' . h($f['code']) . '</span> · ' . h($f['doc_number']) . '</td></tr></table>';
        } catch (\Throwable $e) { error_log('[rodo_register] kody w stopce: ' . $e->getMessage()); return ''; }
    }

    /** Raport jako plik PDF (mPDF) — pobranie; ?inline=1 otwiera w przeglądarce. */
    public function reportPdf(string $typ): ?string {
        rodoMigrate();
        $data = $this->reportData($typ);
        if (!$data) { http_response_code(404); return 'Nie ma takiego raportu.'; }
        $cel = $this->purpose();
        if ($cel === null) return $this->askPurpose($typ, (string)$data['tytul'], 'PDF', 'rodo.report.pdf');
        require_once __DIR__ . '/rodoColumns.php';
        $kol = $data['kol'];
        $mpdf = $this->pdfDoc($typ, $data, $cel);
        audit_log('rodo.report.pdf', ['typ' => $typ, 'cel' => $cel, 'kol' => $kol]);
        $mpdf->Output('rodo-' . $typ . '-' . date('Y-m-d') . '.pdf', !empty($_GET['inline']) ? \Mpdf\Output\Destination::INLINE : \Mpdf\Output\Destination::DOWNLOAD);
        return null;
    }

    /** Dokument mPDF raportu (do pobrania albo do paczki audytowej). */
    private function pdfDoc(string $typ, array $data, string $cel): \Mpdf\Mpdf {
        require_once __DIR__ . '/rodoColumns.php';
        $kol = $data['kol'];
        $html = Router::view(self::VIEW . 'print.php', $data + ['pdf' => true, 'cel' => $cel, 'kol' => $kol]);
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = rtrim(defined('UPLOAD_DIR') ? UPLOAD_DIR : sys_get_temp_dir(), '/') . '/mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $wide = rodoReportWide($typ, $kol);
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => $wide ? 'L' : 'P', 'default_font' => 'dejavusans', 'tempDir' => $tmp,
            'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 12, 'margin_bottom' => 26, 'margin_footer' => 5,
        ]);
        $mpdf->SetTitle($data['tytul']);
        $mpdf->SetAuthor($data['org']);
        $mpdf->SetHTMLFooter(($cel === 'ezd' ? $this->codes($typ, (string)$data['tytul'], true) : '') . '<table width="100%" style="font-size:7pt;color:#555;border-top:0.3pt solid #999"><tr>'
            . '<td>' . h(trim($data['org'] . ' · ' . $data['tytul'] . ' · stan na ' . $data['kiedy'])) . '</td>'
            . '<td style="text-align:right;width:12%">{PAGENO} / {nbpg}</td></tr></table>');
        $mpdf->WriteHTML($html);
        return $mpdf;
    }

    /**
     * Paczka audytowa dla zarządu (ZIP): podsumowanie stanu ochrony danych, wszystkie raporty w PDF (domyślne kolumny,
     * bez filtrów), CSV, rejestr czynności w Word, spis plików z SHA-256. Bez danych osób, których dane dotyczą —
     * raporty pokazują to, co ich zwykłe wydruki (wnioski bez wnioskodawców). Wydanie paczki w niezmiennym dzienniku RODO.
     */
    public function auditPackage(): ?string {
        rodoMigrate();
        if (!class_exists('ZipArchive')) { flash_set('danger', 'Na serwerze brak rozszerzenia ZIP.'); return $this->back('rodo.reports'); }
        @set_time_limit(300);
        require_once __DIR__ . '/rodoColumns.php';
        require_once __DIR__ . '/rodoDocx.php';
        $saveGet = $_GET; $_GET = [];   // raporty bez filtrów i wzorów
        $dir = rtrim(defined('UPLOAD_DIR') ? UPLOAD_DIR : sys_get_temp_dir(), '/') . '/rodo_paczka_' . bin2hex(random_bytes(6));
        @mkdir($dir, 0700, true);
        $files = []; $bledy = [];
        $add = function (string $name, string $body) use ($dir, &$files) { file_put_contents("$dir/$name", $body); $files[$name] = hash('sha256', $body); };
        try {
            $add('01-podsumowanie.html', Router::view(self::VIEW . 'auditSummary.php', ['s' => rodoAuditSummary(), 'org' => defined('ORG_NAME') ? ORG_NAME : '', 'kto' => (string)(current_user()['name'] ?? ''), 'kiedy' => date('Y-m-d H:i')]));
            $nr = 2;
            foreach (array_keys(self::REPORTS) as $typ) {
                $p = sprintf('%02d', $nr++);
                try {
                    $data = $this->reportData($typ);
                    if (!$data) continue;
                    $add("$p-$typ.pdf", $this->pdfDoc($typ, $data, 'wew')->Output('', \Mpdf\Output\Destination::STRING_RETURN));
                    if (isset(RODO_REPORT_COLS[$typ]) && isset($data['rows'])) {
                        $o = fopen('php://temp', 'w+'); fwrite($o, "\xEF\xBB\xBF");
                        fputcsv($o, array_map(fn($k) => RODO_REPORT_COLS[$typ][$k][0], $data['kol']), ';', '"', '\\');
                        foreach ($data['rows'] as $r) fputcsv($o, array_map(fn($k) => rodoColText($typ, $k, $r), $data['kol']), ';', '"', '\\');
                        rewind($o); $add("$p-$typ.csv", stream_get_contents($o)); fclose($o);
                    }
                    if ($typ === 'czynnosci') { $f = rodoReportDocx($data); $add("$p-$typ.docx", (string)file_get_contents($f)); @unlink($f); }
                } catch (\Throwable $e) { $bledy[] = $typ . ': ' . $e->getMessage(); error_log('[rodo] paczka ' . $typ . ': ' . $e->getMessage()); }
            }
            $man = "Paczka audytowa RODO — " . (defined('ORG_NAME') ? ORG_NAME : '') . "\nWygenerowano: " . date('Y-m-d H:i:s') . ' przez ' . (current_user()['name'] ?? '') . "\n\nSHA-256  plik\n";
            foreach ($files as $n => $h) $man .= "$h  $n\n";
            if ($bledy) $man .= "\nNie udało się wygenerować:\n- " . implode("\n- ", $bledy) . "\n";
            $add('00-spis-plikow.txt', $man);
            $zipName = 'paczka-audytowa-rodo-' . date('Y-m-d') . '.zip';
            $zipPath = "$dir/$zipName";
            $z = new \ZipArchive();
            $z->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            ksort($files);
            foreach (array_keys($files) as $n) $z->addFile("$dir/$n", $n);
            $z->close();
            $zipSha = hash_file('sha256', $zipPath);
            require_once dirname(__DIR__) . '/lib/AuditLogger.php';
            AuditLogger::log('audit_package', 'rodo', null, '', null, ['plikow' => count($files), 'sha256_zip' => $zipSha, 'bledy' => count($bledy)]);
            audit_log('rodo.audit_package', ['plikow' => count($files)]);
            $_GET = $saveGet;
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zipName . '"');
            header('Content-Length: ' . filesize($zipPath));
            header('Cache-Control: private, no-store');
            readfile($zipPath);
        } finally {
            $_GET = $saveGet;
            foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
        return null;
    }

    /** Raport jako plik Word (.docx) — rejestr czynności, wykaz zbiorów, podmioty. */
    public function reportDocx(string $typ): ?string {
        rodoMigrate();
        require_once __DIR__ . '/rodoDocx.php';
        $data = in_array($typ, RODO_DOCX_TYPES, true) ? $this->reportData($typ) : null;
        if (!$data) { http_response_code(404); return 'Ten raport nie ma wersji Word.'; }
        $cel = $this->purpose();
        if ($cel === null) return $this->askPurpose($typ, (string)$data['tytul'], 'Word', 'rodo.report.docx');
        if ($cel === 'ezd') {
            require_once dirname(__DIR__, 2) . '/doc_registry/lib/DocRegistry.php';
            $data['codes'] = DocRegistry::printCodes('rodo_raport', $typ . '#' . date('Y-m-d'), (string)$data['tytul'], 'modules/rodo_register/router.php');
        }
        require_once __DIR__ . '/rodoColumns.php';
        $file = rodoReportDocx($data);
        audit_log('rodo.report.docx', ['typ' => $typ, 'cel' => $cel, 'kol' => $data['kol']]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="rodo-' . $typ . '-' . date('Y-m-d') . '.docx"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, no-store');
        readfile($file);
        @unlink($file);
        return null;
    }

    // ── dziennik dostępu (rodo_audit.sqlite) ──
    public function auditLog(): string {
        rodoMigrate();
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        $f = array_intersect_key($_GET, array_flip(['action', 'user_id', 'table', 'from', 'to']));
        $page = max(1, (int)($_GET['p'] ?? 1));
        $res = AuditLogger::search($f, 100, ($page - 1) * 100);
        $ids = array_values(array_unique(array_filter(array_map(fn($r) => (int)$r['user_id'], $res['rows']))));
        $users = [];
        if ($ids) foreach (db_all("SELECT id, name, email FROM users WHERE id IN (" . implode(',', $ids) . ")") as $u) $users[(int)$u['id']] = $u['name'] ?: $u['email'];
        $verify = isset($_GET['sprawdz']) ? AuditLogger::verify() : null;
        audit_log('rodo.audit.view', ['filtry' => $f]);
        return Router::view(self::VIEW . 'auditLog.php', ['rows' => $res['rows'], 'total' => $res['total'], 'page' => $page, 'f' => $f, 'users' => $users, 'verify' => $verify]);
    }

    // ── retencja ──
    public function retention(): string {
        rodoMigrate();
        $holds = db_all("SELECT h.*, u.name AS autor FROM rodo_legal_holds h LEFT JOIN users u ON u.id = h.created_by WHERE h.zdjeto_at IS NULL ORDER BY h.id DESC");
        $runs = db_all("SELECT r.*, u.name AS kto FROM rodo_retention_runs r LEFT JOIN users u ON u.id = r.user_id ORDER BY r.id DESC LIMIT 30");
        $paper = [];
        try { require_once dirname(__DIR__, 3) . '/includes/ezd_archiwum.php'; $paper = ezd_teczki_do_brakowania(); } catch (\Throwable $e) { error_log('[rodo] segregatory do brakowania: ' . $e->getMessage()); }
        return Router::view(self::VIEW . 'retention.php', ['rows' => rodoRetentionReport(), 'auto' => rodoRetentionAutoOn(), 'holds' => $holds, 'runs' => $runs, 'paper' => $paper]);
    }

    /** Ustawienia jednej reguły: okres, akcja, automat, aktywna. */
    public function retentionRule(int $id): ?string {
        rodoMigrate();
        $r = db_one("SELECT * FROM rodo_retention_rules WHERE id = ?", [$id]);
        if (!$r) { http_response_code(404); return 'Nie ma takiej reguły.'; }
        $akcja = in_array($_POST['akcja'] ?? '', rodoRetentionAllowed($r['tabela']), true) ? $_POST['akcja'] : 'raport';
        $d = ['miesiecy' => max(1, min(1200, (int)($_POST['miesiecy'] ?? $r['miesiecy']))), 'akcja' => $akcja, 'auto' => $akcja !== 'raport' && !empty($_POST['auto']) ? 1 : 0, 'aktywna' => empty($_POST['wylacz']) ? 1 : 0];
        db_update('rodo_retention_rules', $d, $id);
        audit_log('rodo.retention.rule', ['id' => $id, 'tabela' => $r['tabela']] + $d);
        flash_set('success', 'Zapisano regułę „' . $r['zbior'] . '”.');
        return $this->back('rodo.retention');
    }

    public function retentionRun(int $id): ?string {
        rodoMigrate();
        $r = db_one("SELECT * FROM rodo_retention_rules WHERE id = ? AND aktywna = 1", [$id]);
        if (!$r) { http_response_code(404); return 'Nie ma takiej reguły.'; }
        if (($_POST['potwierdz'] ?? '') !== 'TAK') { flash_set('warning', 'Wpisz TAK, aby potwierdzić — operacji nie można cofnąć.'); return $this->back('rodo.retention'); }
        try {
            [$n, $skip, $msg] = rodoRetentionExecute($r, 'reczny', $this->uid());
            flash_set($msg === '' ? 'success' : 'warning', $msg ?: ($r['akcja'] === 'anonimizuj' ? 'Zanonimizowano' : 'Usunięto') . ' wierszy: ' . $n . ($skip ? ' (pominięto z blokadą prawną: ' . $skip . ')' : '') . '.');
        } catch (\Throwable $e) { flash_set('danger', 'Nie udało się: ' . $e->getMessage()); }
        return $this->back('rodo.retention');
    }

    public function dlp(): string {
        rodoMigrate();
        require_once dirname(__DIR__, 3) . '/includes/mail_dlp.php';
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        $ev = AuditLogger::search(['action' => 'dlp_mail', 'from' => date('Y-m-d', strtotime('-90 days'))], 50);
        return Router::view(self::VIEW . 'dlp.php', ['s' => mail_dlp_settings(), 'events' => $ev['rows'], 'total' => $ev['total']]);
    }

    public function dlpSave(): ?string {
        rodoMigrate();
        require_once dirname(__DIR__, 3) . '/includes/mail_dlp.php';
        $mode = isset(MAIL_DLP_MODES[$_POST['mode'] ?? '']) ? $_POST['mode'] : 'udw';
        $dom = [];
        foreach (preg_split('/[\s,;]+/', strtolower((string)($_POST['internal'] ?? ''))) as $d) {
            $d = trim($d, " \t@.");
            if ($d !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d)) $dom[] = $d;
        }
        if (!$dom) { flash_set('warning', 'Podaj co najmniej jedną domenę wewnętrzną, np. feer.org.pl.'); return $this->back('rodo.dlp'); }
        db_exec("INSERT OR REPLACE INTO settings (key_, value) VALUES ('mail_dlp_mode', ?)", [$mode]);
        db_exec("INSERT OR REPLACE INTO settings (key_, value) VALUES ('mail_dlp_internal', ?)", [implode(',', array_unique($dom))]);
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        AuditLogger::log('dlp_settings', 'settings', null, 'mail_dlp_mode', null, ['tryb' => $mode, 'domeny' => array_unique($dom)]);
        flash_set('success', 'Zapisano ustawienia kontroli adresatów.');
        return $this->back('rodo.dlp');
    }

    public function retentionAuto(): ?string {
        rodoMigrate();
        $on = !empty($_POST['auto']) ? '1' : '0';
        db_exec("INSERT OR REPLACE INTO settings (key_, value) VALUES ('rodo_retention_auto', ?)", [$on]);
        audit_log('rodo.retention.auto', ['on' => $on]);
        flash_set('success', $on === '1' ? 'Automatyczna retencja włączona (raz na dobę, tylko reguły z zaznaczonym „auto”).' : 'Automatyczna retencja wyłączona.');
        return $this->back('rodo.retention');
    }

    public function holdAdd(): ?string {
        rodoMigrate();
        $t = preg_replace('/[^a-z0-9_]/i', '', (string)($_POST['tabela'] ?? ''));
        $rid = (int)($_POST['row_id'] ?? 0); $powod = trim((string)($_POST['powod'] ?? ''));
        $do = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['do_dnia'] ?? '')) ? $_POST['do_dnia'] : null;
        if ($t === '' || !rodoTableCols($t) || $rid <= 0 || $powod === '') { flash_set('warning', 'Podaj istniejącą tabelę, numer rekordu i powód blokady.'); return $this->back('rodo.retention'); }
        if (!db_one("SELECT 1 FROM `$t` WHERE id = ?", [$rid])) { flash_set('warning', 'W tabeli ' . $t . ' nie ma rekordu nr ' . $rid . '.'); return $this->back('rodo.retention'); }
        $id = db_insert('rodo_legal_holds', ['tabela' => $t, 'row_id' => $rid, 'powod' => mb_substr($powod, 0, 500), 'do_dnia' => $do, 'created_by' => $this->uid()]);
        require_once dirname(__DIR__) . '/lib/AuditLogger.php';
        AuditLogger::log('legal_hold', $t, $rid, '', null, ['powod' => mb_substr($powod, 0, 200), 'do' => $do]);
        flash_set('success', 'Rekord ' . $t . ' #' . $rid . ' objęty blokadą — retencja i anonimizacja go pominą.');
        return $this->back('rodo.retention');
    }

    public function holdRelease(int $id): ?string {
        rodoMigrate();
        $h = db_one("SELECT * FROM rodo_legal_holds WHERE id = ? AND zdjeto_at IS NULL", [$id]);
        if ($h) {
            db_exec("UPDATE rodo_legal_holds SET zdjeto_at = ?, zdjal = ? WHERE id = ?", [date('Y-m-d H:i:s'), $this->uid(), $id]);
            require_once dirname(__DIR__) . '/lib/AuditLogger.php';
            AuditLogger::log('legal_hold_release', $h['tabela'], (int)$h['row_id']);
            flash_set('success', 'Zdjęto blokadę z ' . $h['tabela'] . ' #' . $h['row_id'] . '.');
        }
        return $this->back('rodo.retention');
    }

    public function retentionSave(): ?string {
        rodoMigrate();
        $t = preg_replace('/[^a-z0-9_]/i', '', (string)($_POST['tabela'] ?? ''));
        $c = preg_replace('/[^a-z0-9_]/i', '', (string)($_POST['kolumna_daty'] ?? ''));
        $m = max(1, (int)($_POST['miesiecy'] ?? 12));
        if (!in_array($c, rodoTableCols($t), true)) { flash_set('warning', 'Nie ma takiej tabeli lub kolumny daty.'); return $this->back('rodo.retention'); }
        db_exec("INSERT INTO rodo_retention_rules (zbior, tabela, kolumna_daty, miesiecy, uwagi) VALUES (?,?,?,?,?)
                 ON CONFLICT(tabela, kolumna_daty) DO UPDATE SET zbior = excluded.zbior, miesiecy = excluded.miesiecy, uwagi = excluded.uwagi, aktywna = 1",
            [trim((string)($_POST['zbior'] ?? $t)) ?: $t, $t, $c, $m, trim((string)($_POST['uwagi'] ?? ''))]);
        audit_log('rodo.retention.save', ['tabela' => $t, 'miesiecy' => $m]);
        flash_set('success', 'Zapisano regułę retencji.');
        return $this->back('rodo.retention');
    }
}
