<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignReminders.php — przypomnienia o niepodpisanych dokumentach (agent CRON esign_reminders, cron/agents/esignReminders.php).
 *
 * Dla kopert „w trakcie podpisywania” i osób, na które przyszła kolej (zaproszony / otworzył dokument):
 *  • przypomnienie co N dni od zaproszenia albo poprzedniego przypomnienia, najwyżej M razy (nowy link zastępuje poprzedni);
 *  • „ostatnia szansa” raz, gdy do terminu zostało ≤ 2 dni (niezależnie od limitu M);
 *  • nadawca dostaje jedną wiadomość na kopertę, gdy do terminu zostały ≤ 2 dni, z listą osób, które jeszcze nie podpisały.
 * Ustawienia (settings, przełączniki w /podpis/panel): esign_remind_enabled (domyślnie 1), esign_remind_every (dni, 3), esign_remind_max (3).
 */
require_once __DIR__ . '/ESign.php';

final class ESignReminders
{
    public const LAST_CALL_DAYS = 2;

    public static function settings(): array
    {
        $g = function (string $k, string $d): string { try { $v = db_one("SELECT value FROM settings WHERE key_ = ?", [$k])['value'] ?? null; } catch (\Throwable $e) { $v = null; } return $v === null || $v === '' ? $d : (string)$v; };
        return ['enabled' => $g('esign_remind_enabled', '1') === '1', 'every' => max(1, min(30, (int)$g('esign_remind_every', '3'))), 'max' => max(0, min(10, (int)$g('esign_remind_max', '3')))];
    }

    public static function save(bool $enabled, int $every, int $max): void
    {
        foreach (['esign_remind_enabled' => $enabled ? '1' : '0', 'esign_remind_every' => (string)max(1, min(30, $every)), 'esign_remind_max' => (string)max(0, min(10, $max))] as $k => $v) {
            if (db_one("SELECT 1 FROM settings WHERE key_ = ?", [$k])) db_exec("UPDATE settings SET value = ? WHERE key_ = ?", [$v, $k]);
            else db_exec("INSERT INTO settings (key_, value) VALUES (?, ?)", [$k, $v]);
        }
    }

    /** Jeden przebieg. $dry — tylko lista, bez wysyłki. @return array{sent:list<string>, owners:list<string>, errors:list<string>, off:bool} */
    public static function run(bool $dry = false, ?int $now = null): array
    {
        ESign::migrate();
        $now ??= time();
        $cfg = self::settings();
        $out = ['sent' => [], 'owners' => [], 'errors' => [], 'off' => !$cfg['enabled']];
        if (!$cfg['enabled']) return $out;
        $lastCallFrom = $now + self::LAST_CALL_DAYS * 86400;

        foreach (db_all("SELECT * FROM esign_envelopes WHERE status = 'w_toku' ORDER BY id") as $e) {
            $exp = $e['expires_at'] ? (int)strtotime((string)$e['expires_at']) : 0;
            if ($exp > 0 && $exp < $now) {                    // po terminie: przy wysyłce oznaczamy wygaśnięcie (hak rejestru), w podglądzie nic nie zmieniamy
                if (!$dry) ESign::envelope((int)$e['id']);
                continue;
            }
            $nearEnd = $exp > 0 && $exp <= $lastCallFrom;
            $pending = [];
            $all = ESign::signers((int)$e['id']);
            foreach ($all as $s) {
                if (!ESign::isTurn($e, $s)) continue;
                $pending[] = $s;
                // osoba właśnie podpisuje (kod wysłany albo dokument otwarty w ciągu doby) — nowy link unieważniłby jej otwartą stronę i kod
                $active = max((int)($s['otp_sent_at'] ?? 0), $s['opened_at'] ? (int)strtotime((string)$s['opened_at']) : 0);
                if ($active > $now - 86400) continue;
                $since = (int)strtotime((string)($s['reminded_at'] ?: $s['invited_at'] ?: $e['created_at']));
                $regular = (int)$s['reminders'] < $cfg['max'] && $now - $since >= $cfg['every'] * 86400;
                $lastCall = $nearEnd && empty($s['last_call_at']) && $now - $since >= 86400;   // nie dzień po zaproszeniu / przypomnieniu
                if (!$regular && !$lastCall) continue;
                $label = '#' . $e['id'] . ' „' . $e['title'] . '” → ' . $s['name'] . ($lastCall ? ' (ostatnie przed terminem ' . date('d.m.Y', $exp) . ')' : ' (' . ((int)$s['reminders'] + 1) . '. przypomnienie)');
                if ($dry) { $out['sent'][] = $label; continue; }
                try {
                    ESign::invite((int)$s['id'], true, true);
                    db_exec("UPDATE esign_signers SET reminders = reminders + ?, reminded_at = ?, last_call_at = COALESCE(last_call_at, ?) WHERE id = ?",
                        [$regular ? 1 : 0, date('Y-m-d H:i:s', $now), $lastCall ? date('Y-m-d H:i:s', $now) : null, (int)$s['id']]);
                    $out['sent'][] = $label;
                } catch (\Throwable $ex) { $out['errors'][] = $label . ': ' . $ex->getMessage(); }
            }
            // nadawca: raz na kopertę, gdy zbliża się termin, a ktoś jeszcze nie podpisał
            $notSigned = array_values(array_filter($all, fn($s) => $s['status'] !== 'podpisal'));   // także ci, na których kolej jeszcze nie przyszła
            if ($nearEnd && $notSigned && empty($e['owner_warned_at']) && !empty($e['created_by'])) {
                $u = db_one("SELECT email, name FROM users WHERE id = ?", [(int)$e['created_by']]);
                if ($u && filter_var((string)$u['email'], FILTER_VALIDATE_EMAIL)) {
                    $who = implode(', ', array_map(fn($s) => $s['name'] . ($s['status'] === 'czeka' ? ' (czeka na swoją kolej)' : ' (' . (int)$s['reminders'] . ' przyp.)'), $notSigned));
                    $out['owners'][] = '#' . $e['id'] . ' → ' . $u['email'] . ': ' . $who;
                    if (!$dry) {
                        $link = rtrim(APP_URL, '/') . '/podpis/panel/' . (int)$e['id'];
                        $html = '<p>Dokument „' . h($e['title']) . '” (nr ' . h($e['public_code']) . ') czeka na podpis, a termin mija ' . h(date('d.m.Y H:i', $exp)) . '.</p>'
                            . '<p>Jeszcze nie podpisali: ' . h($who) . '.</p><p>Po terminie linki przestaną działać i trzeba będzie wysłać dokument ponownie. <a href="' . h($link) . '">Szczegóły w SZO</a></p>';
                        mail_queue_add((string)$u['email'], (string)$u['name'], 'Termin podpisu mija: ' . $e['title'], $html, strip_tags(str_replace('</p>', "\n\n", $html)) . "\n" . $link, 'esign', (int)$e['id']);
                        db_exec("UPDATE esign_envelopes SET owner_warned_at = ? WHERE id = ?", [date('Y-m-d H:i:s', $now), (int)$e['id']]);
                        ESign::event((int)$e['id'], null, 'termin_nadawca', ['do' => ESign::maskEmail((string)$u['email']), 'niepodpisani' => count($notSigned)]);
                    }
                }
            }
        }
        return $out;
    }
}
