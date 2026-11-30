<?php
/**
 * modules/edok_przeniesienia/logic/EdokPrzeniesieniaController.php — trasy w router.php.
 * Zapis: walidacja i PIN w edokPrz*(), wynik jako komunikat (okienko EODoK) i powrót tam, skąd przyszło żądanie.
 */

require_once __DIR__ . '/edokPrzeniesienia.php';
require_once dirname(__DIR__, 2) . '/edok_bulk/logic/edokBulk.php';

final class EdokPrzeniesieniaController
{
    private function userId(): int { return (int)(current_user()['id'] ?? 0); }

    private function docUrl(int $docId): string { return APP_URL . '/edok/view.php?id=' . $docId . '#przeniesienia'; }

    private static function kwota(string $raw): ?float {
        $raw = trim($raw);
        if ($raw === '') return null;
        return _edok_kwota_float($raw);
    }

    /** Rejestr przeniesień z filtrem miesiąca (data wpisu). */
    public function index(): string {
        $ym = (string)($_GET['ym'] ?? '');
        if ($ym !== '' && !preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = '';
        $anul = !empty($_GET['anulowane']);
        $where = []; $p = [];
        if ($ym !== '') { $where[] = "substr(p.created_at,1,7) = ?"; $p[] = $ym; }
        if (!$anul) $where[] = "p.anulowane_at IS NULL";
        $rows = db_all("SELECT p.*, d.number, d.kontrahent_nazwa, d.title, d.status AS doc_status
                          FROM edok_przeniesienia p LEFT JOIN edok_documents d ON d.id = p.doc_id"
                     . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY p.id DESC LIMIT 500", $p);
        $saldo = [];
        foreach ($rows as $r) {
            if ($r['anulowane_at']) continue;
            $z = edokPrzLabel($r['rodzaj_z'], $r['projekt_z']); $d = edokPrzLabel($r['rodzaj_do'], $r['projekt_do']);
            $saldo[$z] = ($saldo[$z] ?? 0) - (float)$r['kwota'];
            $saldo[$d] = ($saldo[$d] ?? 0) + (float)$r['kwota'];
        }
        ksort($saldo, SORT_NATURAL | SORT_FLAG_CASE);
        $canMove = edokPrzCanMove();
        return $this->page('Przeniesienia kosztów — EODoK', Router::view(__DIR__ . '/../view/index.php', compact('rows', 'saldo', 'ym', 'anul', 'canMove')));
    }

    public function add(): ?string {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $err = edokPrzAdd($docId, (string)($_POST['z'] ?? ''), (string)($_POST['rodzaj_do'] ?? ''), (string)($_POST['projekt_do'] ?? ''),
            self::kwota((string)($_POST['kwota'] ?? '')), (string)($_POST['uzasadnienie'] ?? ''), $this->userId(), trim((string)($_POST['pin'] ?? '')));
        flash_set($err ? 'danger' : 'success', $err ?? 'Koszt przeniesiono. Wpis jest w historii dokumentu i w rejestrze przeniesień.');
        return Router::redirect($this->docUrl($docId));
    }

    public function cancel(): ?string {
        $id = (int)($_POST['id'] ?? 0);
        $p = db_one("SELECT doc_id FROM edok_przeniesienia WHERE id = ?", [$id]);
        $err = edokPrzCancel($id, $this->userId(), (string)($_POST['powod'] ?? ''), trim((string)($_POST['pin'] ?? '')));
        flash_set($err ? 'danger' : 'success', $err ?? 'Przeniesienie anulowano. Koszt wrócił na poprzednie działanie.');
        $back = (string)($_POST['back'] ?? '');
        if ($back === 'rejestr') return Router::redirect(route('edokPrz.index'));
        return Router::redirect($p ? $this->docUrl((int)$p['doc_id']) : route('edokPrz.index'));
    }

    public function bulk(): ?string {
        $ids = edokBulkIds($_POST['ids'] ?? []);
        $back = Router::redirect(edokBulkBackUrl((string)($_POST['back'] ?? '')));
        if (!$ids) { flash_set('warning', 'Zaznacz przynajmniej jeden dokument.'); return $back; }
        $res = edokPrzBulk($ids, (string)($_POST['rodzaj_do'] ?? ''), (string)($_POST['projekt_do'] ?? ''),
            (string)($_POST['uzasadnienie'] ?? ''), $this->userId(), trim((string)($_POST['pin'] ?? '')));
        if ($res['error'] !== null) { flash_set('danger', 'Nic nie przeniesiono: ' . $res['error']); return $back; }
        unset($res['error']);
        edokBulkRemember('Przeniesienie kosztu', $res);
        return $back;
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
