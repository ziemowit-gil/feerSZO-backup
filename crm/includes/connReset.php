<?php
declare(strict_types=1);

/**
 * crm/includes/connReset.php — „Wymuś ponowne połączenie” poczty i kalendarza CalDAV (CRM → Ustawienia → Połączenia poczty i kalendarza).
 *
 * Odpina zapamiętane po stronie SZO połączenia osoby, nie ruszając wiadomości ani wydarzeń:
 *  - poczta (modules/userSmtp, tabela user_smtp_accounts): hasło do skrzynki dPoczta jest kasowane, a zapis dostaje status
 *    'changed', więc CRM nie wyśle „z mojej skrzynki”, dopóki osoba nie poda hasła ponownie w CRM → Moja skrzynka
 *    (crm_sender_problem() pokazuje wtedy, co zrobić; wiadomość nie wychodzi po cichu z innego konta);
 *  - kalendarz CalDAV z chmury (modules/cloudDav, tabela cloud_dav_prompt): znika znacznik „podpięty w dPoczcie” albo
 *    „mam już podpięty”, więc po najbliższym zalogowaniu osoba znów dostaje okienko „Podepnij kalendarz” i łączy się
 *    od nowa przez /kalendarz-kontakty; dla osoby, która to klika, czyścimy też stan połączenia w jej sesji.
 *  - synchronizacja CRM → chmura (modules/crmCloud, tabela crm_cloud_sync, od 2026-12-04): stan (skróty treści, sync-token,
 *    ostatni sukces) jest czyszczony, więc najbliższy przebieg crona wysyła kontakty i wydarzenia od nowa; zapis osoby zostaje.
 * Hasła aplikacji wpisane już w urządzeniach (dPoczta, telefon, Thunderbird) są w Nextcloudzie, SZO ich nie zna,
 * więc tu ich nie unieważniamy.
 */
require_once dirname(__DIR__, 2) . '/modules/userSmtp/lib/UserSmtp.php';
require_once dirname(__DIR__, 2) . '/modules/cloudDav/lib/DavPrompt.php';
require_once dirname(__DIR__, 2) . '/modules/crmCloud/lib/CrmCloudSync.php';

/**
 * Osoby z zapamiętanym połączeniem poczty, kalendarza albo zapisane do synchronizacji CRM → chmura.
 * sync: '' | 'ok' | 'error' | 'no_cloud' | 'pending' (zapisana, jeszcze bez przebiegu albo po resecie); sync_at: ostatni przebieg (UTC).
 * @return list<array{id:int,name:string,email:string,mail:string,mail_at:string,dav:string,dav_at:string,sync:string,sync_at:string,sync_ok_at:string,sync_error:string,sync_contacts:int,sync_events:int}>
 */
function crm_conn_list(): array
{
    UserSmtp::schema();
    DavPrompt::migrate();
    CrmCloudSync::schema();
    $rows = db_all(
        "SELECT x.user_id, u.name, u.email,
                s.status AS mail, s.updated_at AS mail_at,
                p.dpoczta_at, p.dismissed_at, p.any_at,
                c.user_id AS c_user, c.cloud_uid AS c_uid, c.last_run_at AS c_run, c.last_ok_at AS c_ok, c.last_error AS c_err,
                c.contacts AS c_contacts, c.events AS c_events
         FROM (SELECT user_id FROM user_smtp_accounts
               UNION SELECT user_id FROM cloud_dav_prompt WHERE dpoczta_at IS NOT NULL OR dismissed_at IS NOT NULL OR any_at IS NOT NULL
               UNION SELECT user_id FROM crm_cloud_sync) x
         LEFT JOIN users u ON u.id = x.user_id
         LEFT JOIN user_smtp_accounts s ON s.user_id = x.user_id
         LEFT JOIN cloud_dav_prompt p ON p.user_id = x.user_id
         LEFT JOIN crm_cloud_sync c ON c.user_id = x.user_id
         ORDER BY u.name COLLATE NOCASE, x.user_id"
    );
    $out = [];
    foreach ($rows as $r) {
        $dav = $r['dpoczta_at'] ? 'connected' : ($r['any_at'] ? 'cloud' : ($r['dismissed_at'] ? 'dismissed' : ''));
        $out[] = [
            'id'      => (int)$r['user_id'],
            'name'    => (string)($r['name'] ?? ''),
            'email'   => (string)($r['email'] ?? ''),
            'mail'    => (string)($r['mail'] ?? ''),
            'mail_at' => (string)($r['mail_at'] ?? ''),
            'dav'     => $dav,
            'dav_at'  => (string)($r['dpoczta_at'] ?: ($r['any_at'] ?: ($r['dismissed_at'] ?? ''))),
            'sync'    => $r['c_user'] === null ? '' : (!empty($r['c_err']) ? ((string)$r['c_uid'] === '' && !empty($r['c_run']) ? 'no_cloud' : 'error') : (!empty($r['c_ok']) ? 'ok' : 'pending')),
            'sync_at' => (string)($r['c_run'] ?? ''),
            'sync_ok_at' => (string)($r['c_ok'] ?? ''),
            'sync_error' => (string)($r['c_err'] ?? ''),
            'sync_contacts' => (int)($r['c_contacts'] ?? 0),
            'sync_events' => (int)($r['c_events'] ?? 0),
        ];
    }
    return $out;
}

/**
 * Odpina połączenia jednej osoby i czyści stan synchronizacji CRM → chmura.
 * @return array{mail:bool, dav:bool, sync:bool} — co faktycznie było zapamiętane i zostało odpięte albo wyczyszczone.
 */
function crm_conn_reset(int $userId, string $reason = 'Połączenie odpięte w ustawieniach CRM — podaj hasło do poczty ponownie.'): array
{
    UserSmtp::schema();
    DavPrompt::migrate();
    $st = db()->prepare("UPDATE user_smtp_accounts SET pass_enc = '', status = 'changed', last_error = ?, updated_at = datetime('now')
                         WHERE user_id = ? AND (status <> 'changed' OR pass_enc <> '')");
    $st->execute([mb_substr($reason, 0, 300), $userId]);
    $mail = $st->rowCount() > 0;

    $st = db()->prepare("DELETE FROM cloud_dav_prompt WHERE user_id = ?");
    $st->execute([$userId]);
    $dav = $st->rowCount() > 0;

    // Synchronizacja CRM → chmura: najbliższy przebieg crona wyśle wszystko od nowa
    $sync = CrmCloudSync::resetState($userId);

    // Własna sesja: zapomnij hasło aplikacji z /kalendarz-kontakty i pozwól okienku pokazać się od razu
    if (session_status() === PHP_SESSION_ACTIVE && function_exists('current_user') && (int)(current_user()['id'] ?? 0) === $userId) {
        unset($_SESSION['cloud_dav'], $_SESSION[DavPrompt::SESSION_FLAG], $_SESSION['crm_cred_ok']);
    }
    return ['mail' => $mail, 'dav' => $dav, 'sync' => $sync];
}

/**
 * Bramka „Połącz poświadczenia” (2026-12-04): czego brakuje osobie, żeby pracować w CRM.
 *  mail — ma skrzynkę Fundacji (dPoczta), a nie ma zapisanego aktualnego hasła (CRM → Moja skrzynka);
 *  dav  — ma konto w chmurze (sso_accounts.cloud_uid), a nie połączyła się z chmurą na /kalendarz-kontakty
 *         (ani nie kliknęła „Mam już podpięty”).
 * @return array{mail:bool, dav:bool, mailbox:string, cloud:string}
 */
function crm_cred_missing(array $user): array
{
    $uid = (int)($user['id'] ?? 0);
    $box = UserSmtp::mailboxOf($user);
    $mail = $box !== '' && !UserSmtp::ready($uid);
    $dav = false;
    $cloud = '';
    try {
        require_once dirname(__DIR__, 2) . '/modules/sso_logto/logic/SsoAccounts.php';
        if (class_exists('SsoConfig') && SsoConfig::cloudConfigured()) {
            $cloud = (string)(parse_url(SsoConfig::cloudUrl(), PHP_URL_HOST) ?: '');
            $email = strtolower(trim((string)($user['email'] ?? '')));
            $acc = $email !== '' ? SsoAccounts::get($email) : null;
            if (trim((string)($acc['cloud_uid'] ?? '')) !== '') $dav = !DavPrompt::connected($uid);
        }
    } catch (\Throwable $e) {
        error_log('[crm cred] ' . $e->getMessage());
    }
    return ['mail' => $mail, 'dav' => $dav, 'mailbox' => $box, 'cloud' => $cloud];
}

/**
 * Wywoływana w nagłówku CRM: przy brakach przekierowuje zwykłe wejście (GET, nie XHR) na „Połącz poświadczenia”.
 * Stan „wszystko jest” pamiętany w sesji 10 minut, żeby nie pytać bazy przy każdej stronie.
 */
function crm_cred_gate(): void
{
    if (PHP_SAPI === 'cli' && !defined('CRM_CRED_GATE_TEST')) return;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') return;
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (str_contains($uri, '/crm/moja_skrzynka.php')) return;
    $me = function_exists('current_user') ? current_user() : null;
    if (!$me || empty($me['id'])) return;
    // Każda osoba pracująca w CRM jest zapisywana do synchronizacji CRM → chmura (modules/crmCloud), raz na sesję
    if (empty($_SESSION['crm_cloud_enrolled'])) {
        try { CrmCloudSync::enroll((int)$me['id']); $_SESSION['crm_cloud_enrolled'] = 1; } catch (\Throwable $e) { error_log('[crm cloud] ' . $e->getMessage()); }
    }
    if ((int)($_SESSION['crm_cred_ok'] ?? 0) > time() - 600) return;
    $m = crm_cred_missing($me);
    if (!$m['mail'] && !$m['dav']) { $_SESSION['crm_cred_ok'] = time(); return; }
    $back = APP_URL . preg_replace('~^' . preg_quote((string)(parse_url(APP_URL, PHP_URL_PATH) ?? ''), '~') . '~', '', $uri);
    header('Location: ' . APP_URL . '/crm/moja_skrzynka.php?wymagane=1&back=' . rawurlencode($back));
    exit;
}
