<?php
/**
 * modules/edok_import/logic/EdokImportController.php — poczekalnia importu faktur (KSeF i PDF z OCR),
 * kontrola duplikatów, import zaznaczonych i start opisu po kolei. Trasy w router.php.
 */

require_once __DIR__ . '/edokImport.php';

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
        return $this->page('Import faktur z kontrolą duplikatów', Router::view(__DIR__ . '/../view/index.php', compact('rows', 'ksefOn', 'ocrOn', 'recent')));
    }

    public function dups(): string {
        $kier = in_array($_GET['kierunek'] ?? '', ['przychod', 'wydatek'], true) ? $_GET['kierunek'] : 'przychod';
        $groups = edokImportExistingDupGroups($kier);
        return $this->page('Możliwe duplikaty w EODoK', Router::view(__DIR__ . '/../view/dups.php', compact('groups', 'kier')));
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
                . ($r['known'] ? ", już w EODoK (ten sam numer KSeF, pominięte) {$r['known']}" : '')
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
        @set_time_limit(180);
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'nie przesłano pliku'];
        $hint = in_array($_POST['kierunek'] ?? '', ['przychod', 'wydatek'], true) ? $_POST['kierunek'] : 'auto';
        return edokImportPdfStage($f, $hint);
    }

    public function commit(): ?string {
        $ids = $this->ids();
        if (!$ids) { flash_set('warning', 'Zaznacz przynajmniej jedną fakturę.'); return $this->home(); }
        @set_time_limit(300);
        $res = edokImportCommit($this->userId(), $ids);
        $n = count($res['doc_ids']);
        $msg = "Zaimportowano {$n} dok." . ($res['queued'] ? " Zakupy z PDF przeniesione do kolejki do opisu: {$res['queued']}." : '');
        if ($res['errors']) $msg .= ' Nie zaimportowano: ' . implode('; ', array_slice($res['errors'], 0, 4));
        flash_set($res['errors'] ? 'warning' : 'success', $msg);
        if ($n && !empty($_POST['seq'])) {
            edokImportSeqStart($res['doc_ids'], 'Import ' . date('d.m.Y H:i'));
            return Router::redirect(edokImportSeqUrl($res['doc_ids'][0]));
        }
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

    private function page(string $title, string $body): string {
        $PAGE_TITLE = $title;
        ob_start();
        require dirname(__DIR__, 3) . '/includes/header.php';
        echo $body;
        require dirname(__DIR__, 3) . '/includes/footer.php';
        return (string)ob_get_clean();
    }
}
