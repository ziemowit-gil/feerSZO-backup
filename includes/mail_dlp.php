<?php
/**
 * DLP-lite dla kolejki poczty (RODO, etap 10): wiadomość nie może ujawniać adresów zewnętrznych odbiorców sobie nawzajem.
 * Widoczni odbiorcy = DO + DW. Gdy jest wśród nich więcej niż jeden adres spoza domen wewnętrznych:
 *   tryb 'udw' (domyślny) — zewnętrzne adresy z DW przechodzą do UDW (DO zostaje), wiadomość idzie;
 *   tryb 'blokuj'          — wiadomość nie jest wysyłana;
 *   tryb 'wyl'             — bez kontroli.
 * Każde zadziałanie trafia do niezmiennego dziennika RODO (bez pełnych adresów — tylko domeny i liczby).
 * Ustawienia (Obsługa RODO → Poczta: DLP): settings mail_dlp_mode, mail_dlp_internal (domeny po przecinku).
 */
const MAIL_DLP_MODES = ['udw' => 'przenoś zewnętrznych adresatów do UDW', 'blokuj' => 'blokuj wysyłkę', 'wyl' => 'wyłączone'];

function mail_dlp_settings(): array {
    $get = function (string $k): string { try { return (string)(db_one("SELECT value FROM settings WHERE key_ = ?", [$k])['value'] ?? ''); } catch (\Throwable $e) { return ''; } };
    $mode = $get('mail_dlp_mode');
    $dom = array_values(array_filter(array_map(fn($d) => strtolower(trim($d, " \t@.")), explode(',', $get('mail_dlp_internal') ?: 'feer.org.pl'))));
    return ['mode' => isset(MAIL_DLP_MODES[$mode]) ? $mode : 'udw', 'internal' => $dom];
}

/** Adres w domenie wewnętrznej (dokładnie ta domena — subdomeny, np. stud., traktujemy jak zewnętrzne). */
function mail_dlp_is_internal(string $email, array $internal): bool {
    $d = strtolower((string)substr(strrchr(trim($email), '@') ?: '', 1));
    return $d !== '' && in_array($d, $internal, true);
}

/**
 * Sprawdza odbiorców; poprawia $cc/$bcc w trybie 'udw'. Zwraca ['action' => ok|udw|blokuj, 'moved' => int].
 */
function mail_dlp_apply(string $to, array &$cc, array &$bcc, string $context = ''): array {
    $s = mail_dlp_settings();
    if ($s['mode'] === 'wyl' || !$cc) return ['action' => 'ok', 'moved' => 0];
    $ext = fn($e) => !mail_dlp_is_internal((string)$e, $s['internal']);
    $visibleExt = array_values(array_unique(array_map('strtolower', array_filter(array_merge([$to], $cc), $ext))));
    if (count($visibleExt) <= 1) return ['action' => 'ok', 'moved' => 0];
    $extCc = array_values(array_filter($cc, $ext));
    $domains = array_values(array_unique(array_map(fn($e) => strtolower((string)substr(strrchr($e, '@') ?: '', 1)), $visibleExt)));
    if ($s['mode'] === 'blokuj') {
        mail_dlp_log('blokuj', $context, count($visibleExt), 0, $domains);
        return ['action' => 'blokuj', 'moved' => 0];
    }
    $cc = array_values(array_filter($cc, fn($e) => !$ext($e)));
    $toL = strtolower(trim($to));
    foreach ($extCc as $e) if (strtolower(trim($e)) !== $toL && !in_array($e, $bcc, true)) $bcc[] = $e;
    mail_dlp_log('udw', $context, count($visibleExt), count($extCc), $domains);
    return ['action' => 'udw', 'moved' => count($extCc)];
}

function mail_dlp_log(string $action, string $context, int $visible, int $moved, array $domains): void {
    try {
        require_once dirname(__DIR__) . '/modules/rodo_register/lib/AuditLogger.php';
        AuditLogger::log('dlp_mail', 'mail_queue', null, $action, null,
            ['tryb' => $action, 'kontekst' => mb_substr($context, 0, 60), 'zewn_widocznych' => $visible, 'przeniesiono_do_udw' => $moved, 'domeny' => array_slice($domains, 0, 10)]);
    } catch (\Throwable $e) { error_log('[mail_dlp] ' . $e->getMessage()); }
}
