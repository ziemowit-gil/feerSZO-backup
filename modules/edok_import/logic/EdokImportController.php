<?php
/**
 * modules/edok_import/logic/EdokImportController.php — poczekalnia importu faktur (KSeF i PDF z OCR),
 * kontrola duplikatów, import zaznaczonych i start opisu po kolei. Trasy w router.php.
 */

require_once __DIR__ . '/edokImport.php';
require_once __DIR__ . '/edokMonth.php';

final class EdokImportController
{
    private function userId(): int { return (int)(current_user()['id'] ?? 0); }

    private function home(): ?string { return Router::redirect(route('edokImport.index')); }

    private function ids(): array {
        return array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    }

    public function index(): string {
        $rows = edokImportPending($this->userId());
        $ksefOn = org_setting('kdok_ksef_enabled') === '1';
        $ocrOn = edok_ocr_key_present();
        $recent = db_all("SELECT s.doc_id, d.number, d.nr_faktury, d.kontrahent_nazwa FROM edok_import_staging s JOIN edok_documents d ON d.id = s.doc_id
            WHERE (s.created_by = ? OR s.created_by IS NULL) AND s.status = 'zaimportowany' AND s.created_at >= ? ORDER BY s.id", [$this->userId(), date('Y-m-d H:i:s', strtotime('-2 days'))]);
        return $this->page('Dodaj dokumenty — EdEK', Router::view(__DIR__ . '/../view/index.php', compact('rows', 'ksefOn', 'ocrOn', 'recent')));
    }

    public function dups(): string {
        $kier = in_array($_GET['kierunek'] ?? '', ['przychod', 'wydatek'], true) ? $_GET['kierunek'] : 'przychod';
        $groups = edokImportExistingDupGroups($kier);
        return $this->page('Możliwe duplikaty w EdEK', Router::view(__DIR__ . '/../view/dups.php', compact('groups', 'kier')));
    }

    public function ksef(): ?string {
        if (org_setting('kdok_ksef_enabled') !== '1') { flash_set('danger', 'Integracja KSeF jest wyłączona.'); return $this->home(); }
        $from = trim((string)($_POST['from'] ?? ''));
        $to = trim((string)($_POST['to'] ?? ''));
        $kier = ($_POST['kierunek'] ?? '') === 'wydatek' ? 'wydatek' : 'przychod';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
            flash_set('danger', 'Podaj poprawny zakres dat (od ≤ do).');
            return $this->home();
        }
        @set_time_limit(600);
        try {
            $r = edokImportKsefFetch($from, $to, $kier);
            $msg = ($kier === 'przychod' ? 'Sprzedaż' : 'Zakupy') . " z KSeF {$from} – {$to}: do sprawdzenia {$r['staged']}"
                . ($r['known'] ? ", już w EdEK (ten sam numer KSeF, pominięte) {$r['known']}" : '')
                . ($r['pending'] ? ", już czekają w poczekalni {$r['pending']}" : '') . '.';
            if ($r['errors']) $msg .= ' Błędy (' . count($r['errors']) . '): ' . implode('; ', array_slice($r['errors'], 0, 3));
            flash_set($r['errors'] ? 'warning' : 'success', $msg);
        } catch (\Throwable $e) {
            flash_set('danger', 'Błąd KSeF: ' . $e->getMessage());
        }
        return $this->home();
    }

    /** AJAX: jeden plik na żądanie (OCR trwa do kilkudziesięciu sekund, więc przeglądarka wysyła pliki po kolei). */
    public function pdf(): array {
        return $this->json(function () {
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'nie przesłano pliku (kod ' . (int)($f['error'] ?? 4) . ')'];
            $hint = in_array($_POST['kierunek'] ?? '', ['przychod', 'wydatek'], true) ? $_POST['kierunek'] : 'auto';
            return edokImportPdfStage($f, $hint, ($_POST['split'] ?? '1') === '1');
        });
    }

    /** AJAX: odczyt jednej strony/pliku czekającego w poczekalni (status „ocr”). */
    public function ocr(): array {
        return $this->json(function () {
            $id = (int)($_POST['id'] ?? 0);
            $own = db_one("SELECT 1 FROM edok_import_staging WHERE id = ? AND (created_by = ? OR created_by IS NULL)", [$id, $this->userId()]);
            if (!$own) return ['ok' => false, 'id' => $id, 'error' => 'brak takiej pozycji'];
            try { return edokImportOcrRow($id); }
            catch (\Throwable $e) {   // bez tego pozycja zostałaby w „ocr” i strona próbowałaby ją odczytywać w kółko
                db_exec("UPDATE edok_import_staging SET status = 'blad', error = ? WHERE id = ? AND status = 'ocr'", ['błąd serwera: ' . $e->getMessage(), $id]);
                throw $e;
            }
        });
    }

    /** Odpowiedź JSON bez ostrzeżeń PHP w treści; wyjątek → czytelny błąd (i wpis w logu PHP). */
    private function json(callable $fn): array {
        @ini_set('display_errors', '0');
        @set_time_limit(180);
        try { return $fn(); }
        catch (\Throwable $e) {
            error_log('[edok_import] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return ['ok' => false, 'error' => 'błąd serwera: ' . $e->getMessage(), 'msg' => 'błąd serwera: ' . $e->getMessage()];
        }
    }

    public function commit(): ?string {
        @set_time_limit(300);
        $removed = edokImportDropRepeated($this->userId());   // ta sama faktura dwa razy w paczce → księgujemy raz (przed decyzjami)
        $dec = edokImportApplyDecisions($this->userId(), (array)($_POST['decyzja'] ?? []));
        // pozycje z wycofanym odpowiednikiem idą tylko z decyzją „importuj jako nowy”
        $needDecision = [];
        foreach (edokImportPending($this->userId()) as $r) if ($r['dups_info']) $needDecision[(int)$r['id']] = true;
        $ids = array_values(array_unique(array_merge(array_filter($this->ids(), fn($id) => !isset($needDecision[$id])), $dec['import'])));
        if (!$ids && !$dec['restored'] && !$dec['skipped']) {
            flash_set('warning', 'Zaznacz przynajmniej jedną fakturę' . ($needDecision ? ' albo wybierz, co zrobić z fakturami pasującymi do wycofanych dokumentów' : '') . '.');
            return $this->home();
        }
        $res = $ids ? edokImportCommit($this->userId(), $ids) : ['doc_ids' => [], 'queued' => 0, 'errors' => []];
        $res['errors'] = array_merge($res['errors'], $dec['errors']);
        $n = count($res['doc_ids']);
        $msg = "Zaimportowano {$n} dok." . ($res['queued'] ? " Zakupy z PDF przeniesione do kolejki do opisu: {$res['queued']}." : '')
            . ($removed ? " Powtórzenia tej samej faktury usunięte z poczekalni: {$removed}." : '')
            . ($dec['restored'] ? " Przywrócono wycofanych dokumentów: {$dec['restored']}." : '')
            . ($dec['skipped'] ? " Pominięto: {$dec['skipped']}." : '');
        if ($res['errors']) $msg .= ' Nie zaimportowano: ' . implode('; ', array_slice($res['errors'], 0, 4));
        if (!empty($res['closed'])) $msg .= ' Uwaga: część dokumentów należy do zamkniętego miesiąca (' . implode(', ', array_map('edokMonthLabel', array_keys($res['closed']))) . ').';
        flash_set($res['errors'] || !empty($res['closed']) ? 'warning' : 'success', $msg);
        if ($n && !empty($_POST['seq'])) {
            edokImportSeqStart($res['doc_ids'], 'Import ' . date('d.m.Y H:i'));
            return Router::redirect(edokImportSeqUrl($res['doc_ids'][0]));
        }
        return $this->home();
    }

    public function discardRepeated(): ?string {
        $n = edokImportDiscard($this->userId(), edokImportRepeatedIds($this->userId()));
        flash_set('info', "Usunięto powtórzone pozycje: {$n}.");
        return $this->home();
    }

    public function discard(): ?string {
        $n = edokImportDiscard($this->userId(), $this->ids());
        flash_set('info', "Usunięto z poczekalni: {$n}.");
        return $this->home();
    }

    public function seqStart(): ?string {
        $ids = $this->ids();
        if (!$ids) { flash_set('warning', 'Brak dokumentów do opisania.'); return $this->home(); }
        edokImportSeqStart($ids, (string)($_POST['label'] ?? 'Opis po kolei'));
        return Router::redirect(edokImportSeqUrl($ids[0]));
    }

    public function seqEnd(): ?string {
        edokImportSeqEnd();
        $back = (string)($_POST['back'] ?? '');
        return Router::redirect(str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : APP_URL . '/edok/index.php');
    }

    // ── Zamknięcie miesiąca (krok 6) ──────────────────────────────────────

    private function canReopen(): bool { return is_admin() || edok_has_role('ksiegowy'); }

    public function monthClose(): ?string {
        $ym = $this->ym();
        if (edokMonthClosed($ym)) { flash_set('info', 'Miesiąc jest już zamknięty.'); return $this->monthBack($ym, 6); }
        // Kontrola miesiąca (modules/edok_uepik): bez wpisania do UEPIK, dokończonych akceptacji i dokumentów do operacji z wyciągu
        // miesiąca nie zamykamy. Administrator może zamknąć mimo to — z powodem zapisanym w dzienniku zamknięcia.
        require_once dirname(__DIR__, 2) . '/edok_uepik/logic/edokUepik.php';
        $blok = edokUepikBlokady($ym);
        $override = '';
        if ($blok) {
            $powod = trim((string)($_POST['powod'] ?? ''));
            if (!(is_admin() && !empty($_POST['override']) && mb_strlen($powod) >= 10)) {
                $ile = [];
                foreach ($blok as $b) $ile[$b['kind']] = ($ile[$b['kind']] ?? 0) + 1;
                $opis = implode(', ', array_map(fn($k, $n) => mb_strtolower(EDOK_UEPIK_KIND[$k] ?? $k) . ': ' . $n, array_keys($ile), $ile));
                flash_set('danger', 'Nie zamknięto ' . edokMonthLabel($ym) . '. Najpierw: ' . $opis . '. Szczegóły i analiza: Kontrola miesiąca (UEPIK i wyciągi).');
                return Router::redirect(rtrim(APP_URL, '/') . '/modules/edok_uepik/router.php?ym=' . $ym);
            }
            $override = $powod;
        }
        @set_time_limit(300);
        try { edokMonthClose($ym, (array)current_user(), $override, count($blok)); flash_set('success', 'Zamknięto ' . edokMonthLabel($ym) . '. PDF podsumowania jest gotowy.' . ($override !== '' ? ' Zamknięto mimo braków (' . count($blok) . ').' : '')); }
        catch (\Throwable $e) { flash_set('danger', 'Nie udało się zamknąć miesiąca: ' . $e->getMessage()); }
        return $this->monthBack($ym, 6);
    }

    /** Uzupełnienie brakującej dekretacji z kroku 1 kreatora. */
    public function monthDekretacja(): ?string {
        require_once __DIR__ . '/edokChecks.php';
        $ym = $this->ym();
        // Widżet podziału (modules/edok_podzial): dzialanie[] + dzialanie_kwota[]; jedna część = zwykła dekretacja.
        require_once dirname(__DIR__, 2) . '/edok_podzial/logic/edokPodzial.php';
        $docId = (int)($_POST['doc_id'] ?? 0);
        $d = db_one("SELECT * FROM edok_documents WHERE id = ?", [$docId]);
        if (!$d) $err = 'Nie ma takiego dokumentu.';
        elseif (trim((string)$d['rodzaj_dzialalnosci']) !== '') $err = 'Dokument ma już dekretację.';
        elseif (!(is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) $err = 'Dekretację uzupełnia administrator albo osoba z rolą „Dodawanie” lub „Dekretacja”.';
        else {
            [$rows, $err] = edokPodzialFromPost((array)($_POST['dzialanie'] ?? []), (array)($_POST['dzialanie_kwota'] ?? []), _edok_kwota_float((string)$d['kwota_brutto']));
            if ($err === null) $err = edokPodzialSave($docId, $rows, (int)(current_user()['id'] ?? 0), trim((string)($_POST['pin'] ?? '')));
        }
        flash_set($err ? 'danger' : 'success', $err ?? 'Uzupełniono dekretację.');
        return $this->monthBack($ym, 1);
    }

    /** „Zaksięguj i zatwierdź”: okienko z podsumowaniem → „Sprawdziłem” + PIN → podpisy i porządki (edokReconcileApply). */
    public function monthApprove(): ?string {
        require_once __DIR__ . '/edokChecks.php';
        $ym = $this->ym();
        if (empty($_POST['checked'])) { flash_set('danger', 'Zaznacz, że sprawdziłeś podsumowanie.'); return $this->monthBack($ym, 6); }
        @set_time_limit(600);
        $r = edokReconcileApply($ym, (array)current_user(), trim((string)($_POST['pin'] ?? '')));
        if ($r['error'] !== null) { flash_set('danger', 'Nic nie zmieniono: ' . $r['error']); return $this->monthBack($ym, 6); }
        $msg = 'Zatwierdzono: ' . count($r['signed']) . ' dok.' . ($r['signed'] ? ' (' . implode('; ', array_slice($r['signed'], 0, 6)) . (count($r['signed']) > 6 ? '…' : '') . ')' : '')
            . ($r['skipped'] ? '. Pominięto: ' . implode('; ', array_map(fn($s) => $s['label'] . ': ' . $s['reason'], array_slice($r['skipped'], 0, 4))) : '')
            . '. Porządki: przepięte płatności ' . $r['relinked'] . ', przelewy własne ' . $r['own'] . ', daty wpływu ' . $r['dates'] . '.';
        flash_set($r['skipped'] ? 'warning' : 'success', $msg);
        return $this->monthBack($ym, 6);
    }

    public function monthReopen(): ?string {
        $ym = $this->ym();
        if (!$this->canReopen()) { flash_set('danger', 'Ponownie otworzyć miesiąc może administrator albo księgowy.'); return $this->monthBack($ym, 6); }
        edokMonthReopen($ym, (array)current_user());
        flash_set('info', 'Otwarto ponownie ' . edokMonthLabel($ym) . '.');
        return $this->monthBack($ym, 6);
    }

    public function monthPdf(): ?string {
        $ym = $this->ym();
        $c = edokMonthClosed($ym);
        $rel = $c && $c['pdf_path'] !== '' && is_file(UPLOAD_DIR . $c['pdf_path']) ? $c['pdf_path'] : edokMonthPdf($ym, (string)(current_user()['name'] ?? ''));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="rozliczenie_' . $ym . '.pdf"');
        header('X-Content-Type-Options: nosniff');
        readfile(UPLOAD_DIR . $rel);
        return null;
    }

    public function monthSend(): ?string {
        $ym = $this->ym();
        $email = trim((string)($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash_set('danger', 'Podaj poprawny adres e-mail księgowej.'); return $this->monthBack($ym, 6); }
        if (empty($_POST['confirm'])) { flash_set('danger', 'Zaznacz potwierdzenie wysyłki.'); return $this->monthBack($ym, 6); }
        if (!edokMonthClosed($ym)) { flash_set('warning', 'Najpierw zamknij miesiąc.'); return $this->monthBack($ym, 6); }
        try { edokMonthSend($ym, $email, (array)current_user()); flash_set('success', 'Wysłano podsumowanie na ' . $email . '.'); }
        catch (\Throwable $e) { flash_set('danger', 'Nie udało się wysłać: ' . $e->getMessage()); }
        return $this->monthBack($ym, 6);
    }

    public function monthSettings(): ?string {
        $ym = $this->ym();
        if (!is_admin()) { flash_set('danger', 'Ustawienia zmienia administrator.'); return $this->monthBack($ym, 6); }
        $clean = fn(string $v) => implode(', ', array_filter(array_map('trim', explode(',', $v)), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        org_setting_set('edok_ksiegowa_email', $clean((string)($_POST['ksiegowa'] ?? '')));
        org_setting_set('edok_digest_emails', $clean((string)($_POST['digest'] ?? '')));
        flash_set('success', 'Zapisano adresy.');
        return $this->monthBack($ym, 6);
    }

    // ── Rozlicz miesiąc ──────────────────────────────────────────────────

    private function ym(): string {
        $ym = (string)($_POST['ym'] ?? $_GET['ym'] ?? '');
        return edokMonthValid($ym) ? $ym : edokMonthDefault();
    }

    /** Powrót do kreatora na wskazany krok (1 miesiąc, 2 pliki, 3 opis, 4 dopasowanie, 5 braki, 6 zakończenie). */
    private function monthBack(string $ym, int $krok = 1): ?string {
        return Router::redirect(route('edokMonth.index', ['ym' => $ym, 'krok' => $krok]));
    }

    public function month(): string {
        $ym = $this->ym();
        $krok = max(1, min(6, (int)($_GET['krok'] ?? 1)));
        $st = edokMonthState($ym);
        $ksefOn = org_setting('kdok_ksef_enabled') === '1';
        $ocrOn = edok_ocr_key_present();
        return $this->page('Kreator rozliczenia — EdEK', Router::view(__DIR__ . '/../view/month.php', compact('ym', 'krok', 'st', 'ksefOn', 'ocrOn')));
    }

    public function monthKsef(): ?string {
        $ym = $this->ym();
        @set_time_limit(900);
        [$from, $to] = edokMonthRange($ym);
        $res = edokImportAutoRun(0, false, $from, min($to, date('Y-m-d')));
        flash_set('info', implode(' ', $res['lines']));
        return $this->monthBack($ym, 2);
    }

    /** AJAX: jeden plik (wyciąg albo faktura) — przeglądarka wysyła pliki po kolei. */
    public function monthFile(): array {
        return $this->json(function () {
            $f = $_FILES['file'] ?? null;
            return $f ? edokMonthFile($f, $this->userId()) : ['ok' => false, 'kind' => '', 'msg' => 'nie przesłano pliku'];
        });
    }

    /** Zakłada dokumenty ze wszystkich pozycji poczekalni bez podejrzenia duplikatu. */
    public function monthCommit(): ?string {
        $ym = $this->ym();
        edokImportDropRepeated($this->userId());   // ta sama faktura dwa razy w paczce → księgujemy raz
        $ids = [];
        foreach (edokImportPending($this->userId()) as $r) if ($r['status'] === 'nowy' && !$r['dups'] && !$r['batch_dup'] && !$r['dups_info']) $ids[] = (int)$r['id'];
        $res = $ids ? edokImportCommit($this->userId(), $ids) : ['doc_ids' => [], 'queued' => 0, 'errors' => []];
        $matched = edok_bank_auto_match();
        flash_set($res['errors'] ? 'warning' : 'success', 'Założono dokumentów: ' . count($res['doc_ids'])
            . ($res['queued'] ? ', zakupy z PDF w kolejce do opisu: ' . $res['queued'] : '') . ', dopasowano operacji z wyciągów: ' . $matched . '.'
            . ($res['errors'] ? ' Nie zaimportowano: ' . implode('; ', array_slice($res['errors'], 0, 3)) : ''));
        if ($res['doc_ids'] && !empty($_POST['seq'])) {
            edokImportSeqStart($res['doc_ids'], 'Rozliczenie ' . edokMonthLabel($ym));
            return Router::redirect(edokImportSeqUrl($res['doc_ids'][0]));
        }
        return $this->monthBack($ym, 3);
    }

    public function monthStatements(): ?string {
        $ym = $this->ym();
        @set_time_limit(300);
        $r = edokMonthStatements($_FILES['file'] ?? [], $this->userId());
        flash_set($r['errors'] && !$r['added'] ? 'danger' : 'success', "Wyciągi: nowych operacji {$r['added']}, już zapisanych {$r['duplicates']}, dopasowano automatycznie {$r['matched']}."
            . ($r['errors'] ? ' ' . implode('; ', $r['errors']) : ''));
        return $this->monthBack($ym, 4);
    }

    public function monthMatch(): ?string {
        $ym = $this->ym();
        flash_set('success', 'Dopasowano automatycznie: ' . edok_bank_auto_match() . '.');
        return $this->monthBack($ym, 4);
    }

    public function monthAssign(): ?string {
        $ym = $this->ym();
        $txId = (int)($_POST['tx_id'] ?? 0);
        $docId = (int)($_POST['doc_id'] ?? 0);
        $num = trim((string)($_POST['doc_number'] ?? ''));
        if (!$docId && $num !== '') {
            $d = db_one("SELECT id FROM edok_documents WHERE UPPER(REPLACE(number,' ','')) = UPPER(REPLACE(?,' ',''))", [$num]);
            $docId = $d ? (int)$d['id'] : 0;
        }
        $err = $docId ? edok_bank_assign($txId, $docId) : 'Nie znaleziono dokumentu' . ($num !== '' ? ' „' . $num . '”' : '') . '.';
        flash_set($err ? 'danger' : 'success', $err ?: 'Powiązano operację z dokumentem.');
        return $this->monthBack($ym, 4);
    }

    public function monthIgnore(): ?string {
        $ym = $this->ym();
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200) ?: 'Pominięta przy rozliczeniu ' . edokMonthLabel($ym);
        db_exec("UPDATE edok_bank_tx SET ignored=1, ignore_note=? WHERE id=? AND doc_id IS NULL", [$note, (int)($_POST['tx_id'] ?? 0)]);
        flash_set('info', 'Operację pominięto. Przywrócisz ją na stronie wyciągów, w zakładce „Pominięte”.');
        return $this->monthBack($ym, 4);
    }

    private function page(string $title, string $body): string {
        $PAGE_TITLE = $title;
        ob_start();
        require dirname(__DIR__, 3) . '/includes/header.php';
        echo $body;
        require dirname(__DIR__, 3) . '/includes/footer.php';
        return (string)ob_get_clean();
    }
}
