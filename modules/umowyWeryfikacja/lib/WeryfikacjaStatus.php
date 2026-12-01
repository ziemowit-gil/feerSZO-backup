<?php
declare(strict_types=1);

/**
 * modules/umowyWeryfikacja/lib/WeryfikacjaStatus.php — stan „Weryfikacji ulg i uprawnień” (umowy WU) jednej osoby z TI (k30_clients.id),
 * dla Panelu Licencji (zakładka „Ulgi i uprawnienia”) i aplikacji „Zarządzaj subskrypcją Claude” (api/internal/claude_requests.php, resource=relief).
 *
 * Szukanie: najpierw umowy z client_id = osoba (pole „Numer uczestnika TI” w kreatorze, WeryfikacjaRegistry::beforeSend), potem umowy
 * bez client_id z e-mailem Strony równym prywatnemu e-mailowi osoby, adresowi @stud albo e-mailowi opiekuna (match = 'email': do sprawdzenia).
 * Odpowiedź tylko z białej listy pól: bez PESEL-u, adresu, telefonu, wartości dokumentu, tokenów podpisu i ścieżki zestawienia.
 * admin_url i new_url są dla administratorów (SZO, stud-claude), kursantowi ich nie pokazujemy.
 */
require_once __DIR__ . '/WeryfikacjaRegistry.php';

final class WeryfikacjaStatus
{
    /** Stan zbiorczy => [kolejność (mniej = lepiej), etykieta]. */
    public const STATES = ['active' => [1, 'umowa zawarta'], 'signing' => [2, 'czeka na podpis'], 'draft' => [3, 'w przygotowaniu'],
        'cancelled' => [4, 'wycofana'], 'expired' => [5, 'wygasła'], 'none' => [6, 'brak umowy']];
    private const ROW_STATE = ['podpisana' => 'active', 'do podpisu' => 'signing', 'projekt' => 'draft', 'anulowana' => 'cancelled', 'wygasła' => 'expired'];
    private const STATUS_LABEL = ['projekt' => 'w przygotowaniu', 'do podpisu' => 'czeka na podpis', 'podpisana' => 'zawarta', 'anulowana' => 'wycofana', 'wygasła' => 'wygasła'];

    /** @return array{state:string, state_label:string, contracts:list<array>, new_url:string} */
    public static function forClient(int $cid): array
    {
        WeryfikacjaRegistry::migrate();
        $rows = $cid > 0 ? db_all("SELECT * FROM " . WeryfikacjaRegistry::TABLE . " WHERE client_id = ? ORDER BY id DESC LIMIT 20", [$cid]) : [];
        $match = 'client';
        if (!$rows && $cid > 0) {
            $mails = self::mailsOf($cid);
            if ($mails) {
                $ph = implode(',', array_fill(0, count($mails), '?'));
                $rows = db_all("SELECT * FROM " . WeryfikacjaRegistry::TABLE . " WHERE client_id IS NULL AND LOWER(email) IN ($ph) ORDER BY id DESC LIMIT 20", $mails);
                $match = 'email';
            }
        }
        $state = 'none';
        $out = [];
        foreach ($rows as $r) {
            $st = !empty($r['withdrawn_at']) ? 'cancelled' : (self::ROW_STATE[(string)$r['status']] ?? 'draft');
            if (self::STATES[$st][0] < self::STATES[$state][0]) $state = $st;
            $out[] = self::row($r, $st, $match);
        }
        return ['state' => $state, 'state_label' => self::STATES[$state][1], 'contracts' => $out, 'new_url' => self::newUrl($cid)];
    }

    /** Wersja dla kursanta (Panel Licencji): bez adresów administracyjnych. */
    public static function forParticipant(int $cid): array
    {
        $s = self::forClient($cid);
        unset($s['new_url']);
        foreach ($s['contracts'] as $i => $c) unset($s['contracts'][$i]['admin_url'], $s['contracts'][$i]['match']);
        return $s;
    }

    /** Adres kreatora umowy WU z danymi uczestnika i ofertą Claude (tylko dla edytora SZO). */
    public static function newUrl(int $cid): string
    {
        $tpl = WeryfikacjaRegistry::templateId();
        return $tpl ? rtrim(APP_URL, '/') . '/kreator-umow/' . $tpl . '?klient=' . $cid . '&oferta=claude' : '';
    }

    private static function row(array $r, string $st, string $match): array
    {
        $verify = '';
        if ($st === 'active' && (int)$r['esign_id'] > 0) {
            try {
                $code = (string)(db_one("SELECT public_code FROM esign_envelopes WHERE id = ?", [(int)$r['esign_id']])['public_code'] ?? '');
                if ($code !== '') $verify = rtrim(APP_URL, '/') . '/podpis/weryfikacja?kod=' . rawurlencode($code);
            } catch (\Throwable $e) {}
        }
        $auth = 0;
        try { $auth = (int)(db_one("SELECT COUNT(*) AS n FROM umowy_weryfikacja_upowaznienia WHERE umowa_id = ? AND status = 'aktywne'", [(int)$r['id']])['n'] ?? 0); } catch (\Throwable $e) {}
        return [
            'id' => (int)$r['id'], 'number' => (string)$r['numer_umowy'], 'registry_no' => (string)($r['nr_rejestru'] ?? ''),
            'status' => (string)$r['status'], 'status_label' => !empty($r['withdrawn_at']) ? 'wycofana' : (self::STATUS_LABEL[(string)$r['status']] ?? (string)$r['status']),
            'state' => $st, 'variant' => (string)$r['wariant'], 'signed_on' => $st === 'active' ? ((string)($r['data_zawarcia'] ?? '') ?: null) : null,
            'offer' => (string)$r['program'], 'partner' => (string)$r['partner'], 'summary_at' => ((string)($r['zestawienie_at'] ?? '') ?: null),
            'authorizations_active' => $auth, 'verify_url' => $verify,
            'admin_url' => rtrim(APP_URL, '/') . '/umowy-weryfikacja/' . (int)$r['id'], 'match' => $match,
        ];
    }

    /** Adresy e-mail osoby do dopasowania umów bez client_id: prywatny, @stud, opiekuna (małymi literami). */
    private static function mailsOf(int $cid): array
    {
        require_once dirname(__DIR__, 3) . '/includes/claude_request_link.php';
        $p = crq_person($cid);
        if (!$p) return [];
        return array_values(array_unique(array_filter([$p['private_email'], $p['stud_email'], $p['guardian_email']], fn($m) => $m !== '')));
    }
}
