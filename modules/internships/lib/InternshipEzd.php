<?php
declare(strict_types=1);

/**
 * Koszulka EZD praktyki: zakładana przy zgłoszeniu w segregatorze rocznym JRWA 143 „Umowy o staże i praktyki”
 * (settings.praktyki_ezd_jrwa zmienia symbol; segregator „Praktyki i staże {rok}” zakładany w razie potrzeby).
 * Tytuł = numer PRAKT/0001 + osoba + rodzaj, ref_type 'internship'. Dokumenty i skany praktyki trafiają do tej koszulki.
 * Błąd EZD nie blokuje zgłoszenia — koszulkę można założyć później przyciskiem w karcie praktyki.
 */
final class InternshipEzd
{
    public static function jrwa(): string
    {
        return org_setting('praktyki_ezd_jrwa') ?: '143';
    }

    public static function ensureCase(int $internshipId, ?int $uid = null): int
    {
        $i = InternshipService::find($internshipId);
        if (!$i) return 0;
        if (!empty($i['ezd_sprawa_id']) && db_one("SELECT id FROM ezd_sprawy WHERE id = ?", [(int)$i['ezd_sprawa_id']])) return (int)$i['ezd_sprawa_id'];
        try {
            require_once dirname(__DIR__, 3) . '/includes/ezd.php';
            $actor = $uid ?: self::systemUser();
            $rok = (int)date('Y');
            $sym = self::jrwa();
            $j = db_one("SELECT id FROM ezd_jrwa WHERE symbol = ?", [$sym]);
            if (!$j) throw new RuntimeException("Brak pozycji JRWA {$sym} w wykazie akt.");
            $t = db_one("SELECT id FROM ezd_teczki WHERE jrwa_id = ? AND rok = ? AND status = 'open' ORDER BY id LIMIT 1", [(int)$j['id'], $rok]);
            $tid = $t ? (int)$t['id'] : ezd_teczka_create(['jrwa_id' => (int)$j['id'], 'symbol' => $sym, 'title' => "Praktyki i staże $rok", 'rok' => $rok, 'owner_id' => null], $actor);
            $sid = ezd_sprawa_create([
                'teczka_id' => $tid,
                'title' => internshipNumber($internshipId) . ' — ' . $i['person_name'] . ' — ' . mb_strtolower(INTERNSHIP_TYPES[$i['type']] ?? $i['type']),
                'description' => 'Zgłoszenie na praktykę / staż (moduł Praktyki i staże, ' . internshipNumber($internshipId) . ').'
                    . (!empty($i['organization_name']) ? ' Kieruje: ' . $i['organization_name'] . '.' : ''),
                'priority' => 'normal', 'owner_id' => $i['supervisor_id'] ? (int)$i['supervisor_id'] : null,
                'ref_type' => 'internship', 'ref_id' => $internshipId,
            ], $actor);
            db()->prepare("UPDATE internships SET ezd_sprawa_id = ? WHERE id = ?")->execute([$sid, $internshipId]);
            $znak = (string)(db_one("SELECT znak_sprawy FROM ezd_sprawy WHERE id = ?", [$sid])['znak_sprawy'] ?? '');
            InternshipService::event($internshipId, 'ezd', 'Założono koszulkę EZD ' . $znak, $uid);
            return $sid;
        } catch (\Throwable $e) {
            error_log('internships ezd: ' . $e->getMessage());
            InternshipService::event($internshipId, 'ezd_error', 'Nie założono koszulki EZD: ' . $e->getMessage(), $uid);
            return 0;
        }
    }

    public static function url(int $sprawaId): string
    {
        return rtrim(APP_URL, '/') . '/ezd/sprawy/view.php?id=' . $sprawaId;
    }

    /** Autor wpisów EZD przy zgłoszeniu z formularza WWW (brak zalogowanej osoby): pierwszy aktywny administrator. */
    public static function systemUser(): int
    {
        $u = db_one("SELECT id FROM users WHERE is_active = 1 AND role = 'admin' ORDER BY id LIMIT 1");
        return $u ? (int)$u['id'] : 1;
    }
}
