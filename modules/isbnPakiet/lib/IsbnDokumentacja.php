<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnDokumentacja.php — status „Dokumentacja w systemie (zweryfikowana)” (po „Zakończone”).
 * Operator wgrywa do koszulki EZD skany dokumentów potwierdzone za zgodność z oryginałem, a wnioskodawca dostaje e-mail
 * z dostępem TYLKO do tych plików (udostępnienie zewnętrzne EZD: link + kod SMS, ezd_ext_share_create), nie do całej koszulki.
 * Ten e-mail zastępuje zwykłe powiadomienie o zmianie statusu (status jest w IsbnCase::QUIET). Temat z numerem wniosku, DW do IsbnController::TO.
 */
require_once __DIR__ . '/IsbnCase.php';

final class IsbnDokumentacja
{
    public const STATUS = 'dokumentacja';
    private const EXT = ['pdf', 'jpg', 'jpeg', 'png'];
    private const MAX_FILES = 20;
    public const HOURS_DEFAULT = 168;

    /** Telefon do kodu SMS: z konta SZO wnioskodawcy (jeśli jest). */
    public static function phoneHint(array $w): string
    {
        if (empty($w['user_id'])) return '';
        try { return trim((string)(db_one("SELECT phone_number FROM users WHERE id = ?", [(int)$w['user_id']])['phone_number'] ?? '')); }
        catch (\Throwable $e) { return ''; }
    }

    /** $_FILES['x'] (name[]) → lista pojedynczych plików; puste pola pominięte. */
    public static function files(?array $f): array
    {
        if (!$f || !isset($f['name'])) return [];
        $out = [];
        foreach ((array)$f['name'] as $i => $n) {
            if ((int)((array)$f['error'])[$i] === UPLOAD_ERR_NO_FILE) continue;
            $out[] = ['name' => (string)$n, 'type' => (string)((array)$f['type'])[$i], 'tmp_name' => (string)((array)$f['tmp_name'])[$i],
                      'error' => (int)((array)$f['error'])[$i], 'size' => (int)((array)$f['size'])[$i]];
        }
        return $out;
    }

    /**
     * Wgrywa skany do koszulki EZD wniosku i udostępnia je wnioskodawcy. Rzuca RuntimeException z komunikatem dla operatora.
     * Wywoływane PRZED zmianą statusu: błąd → status się nie zmienia.
     */
    public static function share(array $w, array $files, string $phone, int $hours, string $note, int $userId): array
    {
        if ((string)$w['status'] !== 'zakonczone') throw new \RuntimeException('Dokumentację można udostępnić dopiero po statusie „Zakończone”.');
        if (empty($w['ezd_sprawa_id'])) throw new \RuntimeException('Wniosek nie ma koszulki w EZD. Załóż ją i powiąż z wnioskiem, potem spróbuj ponownie.');
        if (!filter_var((string)$w['email'], FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('Wniosek nie ma poprawnego adresu e-mail wnioskodawcy.');
        if (!$files) throw new \RuntimeException('Dodaj skany dokumentów potwierdzone za zgodność z oryginałem.');
        if (count($files) > self::MAX_FILES) throw new \RuntimeException('Najwyżej ' . self::MAX_FILES . ' plików naraz.');
        foreach ($files as $f) {
            if ($f['error'] !== UPLOAD_ERR_OK) throw new \RuntimeException('Nie udało się wgrać pliku „' . $f['name'] . '”.');
            if (!in_array(strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)), self::EXT, true)) throw new \RuntimeException('Plik „' . $f['name'] . '”: dozwolone PDF, JPG, PNG.');
        }
        require_once dirname(__DIR__, 3) . '/includes/ezd.php';
        require_once dirname(__DIR__, 3) . '/includes/sms.php';
        require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
        if (strlen(sms_normalize_phone(trim($phone))) < 11) throw new \RuntimeException('Podaj numer telefonu wnioskodawcy: na niego przyjdzie kod SMS do otwarcia plików.');
        if (!array_key_exists($hours, EZD_EXT_SHARE_VALID_HOURS)) $hours = self::HOURS_DEFAULT;

        $sid = (int)$w['ezd_sprawa_id'];
        $ids = [];
        foreach ($files as $f) {
            $zid = null;
            $err = _ezd_upload_process($f, $sid, $userId, null, null, null, null, null, 'Skan za zgodność z oryginałem — ' . pathinfo($f['name'], PATHINFO_FILENAME), $zid);
            if ($err !== null) throw new \RuntimeException('„' . $f['name'] . '”: ' . $err . ($ids ? ' Wgrane wcześniej pliki są już w koszulce EZD.' : ''));
            $ids[] = (int)$zid;
        }

        $msg = '<p>Dzień dobry,</p><p>dokumentacja Twojego wniosku <b>' . h((string)$w['nr']) . '</b>'
             . ((string)$w['tytul'] !== '' ? ' („' . h((string)$w['tytul']) . '”)' : '')
             . ' jest kompletna i zweryfikowana. Udostępniamy Ci skany dokumentów potwierdzone za zgodność z oryginałem.</p>'
             . '<p>To kończy proces nadania numeru ISBN dla publikacji, której wydawcą jest Fundacja FEER.</p>'
             . (trim($note) !== '' ? '<blockquote style="border-left:4px solid #0F4FD1;margin:0;padding:6px 12px;background:#f4f6f8">' . nl2br(h(trim($note))) . '</blockquote>' : '')
             . '<p>Wniosek i wiadomości od Fundacji: <a href="' . h(IsbnCase::applicantUrl($w)) . '">' . h(IsbnCase::applicantUrl($w)) . '</a></p>';
        require_once dirname(__DIR__) . '/logic/IsbnController.php';
        $r = ezd_ext_share_create($sid, $userId, (string)$w['email'], $phone, $msg, $hours, $ids, [], 'download', 'sms', '', [
            'subject' => 'Udostępnione dokumenty — wniosek ' . $w['nr'] . ' (' . ($w['ezd_znak'] ?: 'EZD') . ')',
            'cc'      => [IsbnController::TO],   // kopia DW do Fundacji
        ]);
        if (empty($r['ok'])) throw new \RuntimeException('Pliki są w koszulce EZD, ale udostępnienie się nie udało: ' . ($r['error'] ?? 'nieznany błąd') . ' Udostępnij je ręcznie w EZD (zakładka Uczestnicy).');
        return ['files' => count($ids), 'share_id' => (int)$r['id'], 'mail' => !empty($r['mail_sent']), 'until' => date('d.m.Y', time() + $hours * 3600)];
    }
}
