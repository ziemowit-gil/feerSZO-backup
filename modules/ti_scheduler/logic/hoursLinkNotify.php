<?php
/**
 * modules/ti_scheduler/logic/hoursLinkNotify.php — wysyłka linku do liczby dostępnych godzin
 * e-mailem (szablon ti_hours_link, mail_queue) albo SMS-em (szablon ti_hours_link, rodzaj 'ti_hours_link').
 * Gdy osoba nie ma jeszcze włączonego linku — tworzy go. Wynik: ['ok' => bool, 'msg' => string].
 */
require_once __DIR__ . '/schedulerReports.php';
require_once dirname(__DIR__, 3) . '/includes/email_templates.php';
require_once dirname(__DIR__, 3) . '/includes/sms_templates.php';
require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
require_once dirname(__DIR__, 3) . '/includes/sms.php';

function sc_hours_link_send(int $iid, string $channel, int $year, string $note, int $by): array {
    $u = db_one("SELECT id, name, email, phone_number FROM users WHERE id=?", [$iid]);
    if (!$u) return ['ok' => false, 'msg' => 'Nie znaleziono osoby.'];
    $l = sc_hours_link($iid);
    $token = ($l && (int)$l['enabled'] === 1) ? (string)$l['token'] : sc_hours_link_issue($iid, $by);
    $url = sc_hours_link_url($token) . '&y=' . $year;
    $org = defined('ORG_NAME') ? (string)ORG_NAME : 'Dydaktyka TI';
    $first = trim(explode(' ', trim((string)$u['name']))[0] ?? '');
    try {
        if ($channel === 'email') {
            $to = trim((string)$u['email']);
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'msg' => 'Brak poprawnego adresu e-mail w koncie osoby.'];
            $r = email_tpl_render('ti_hours_link', ['org' => h($org), 'greeting' => $first !== '' ? ' ' . h($first) : '', 'year' => (string)$year, 'url' => h($url),
                'note_block' => $note !== '' ? '<p style="background:#eff6ff;border-left:4px solid #1E6DFF;padding:8px 12px">' . nl2br(h($note)) . '</p>' : '']);
            if (empty($r['enabled'])) return ['ok' => false, 'msg' => 'Szablon e-mail „link do liczby dostępnych godzin” jest wyłączony.'];
            $mid = mail_queue_add($to, (string)$u['name'], $r['subject'], $r['html'], '', 'ti_hours_link', $iid);
            if ($mid <= 0) return ['ok' => false, 'msg' => 'Wysyłka e-mail zablokowana dla tego adresu.'];
            pl_audit('sc_hours_link', $iid, 'send_email', [], ['year' => $year], $by);
            return ['ok' => true, 'msg' => 'Wysłano e-mail z linkiem do ' . $to . '.'];
        }
        if ($channel === 'sms') {
            $phone = trim((string)$u['phone_number']);
            if (strlen((string)preg_replace('/\D/', '', $phone)) < 9) return ['ok' => false, 'msg' => 'Brak numeru telefonu w koncie osoby.'];
            $r = sms_tpl_render('ti_hours_link', ['org' => $org, 'year' => (string)$year, 'url' => $url]);
            if (empty($r['enabled']) || trim((string)$r['message']) === '') return ['ok' => false, 'msg' => 'Szablon SMS „link do liczby dostępnych godzin” jest wyłączony.'];
            sms_send($phone, (string)$r['message'], 'ti_hours_link');
            pl_audit('sc_hours_link', $iid, 'send_sms', [], ['year' => $year], $by);
            return ['ok' => true, 'msg' => 'Wysłano SMS z linkiem.'];
        }
    } catch (\Throwable $e) {
        error_log('sc_hours_link_send: ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'Nie udało się wysłać: ' . $e->getMessage()];
    }
    return ['ok' => false, 'msg' => 'Nieznany kanał.'];
}
