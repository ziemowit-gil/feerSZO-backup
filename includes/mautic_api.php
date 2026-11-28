<?php
/**
 * includes/mautic_api.php — API dla wtyczki Mautica FeerCampaignBundle (marketing.feer.org.pl).
 *
 * Adresy (reguły w .htaccess):
 *   POST /api/mautic/certificates/generate  → zaświadczenie PDF z wzoru wydruku o kodzie `template_code`
 *   POST /api/mautic/tasks/create           → zadanie CRM dla koordynatora przy kontakcie
 *   GET  /api/mautic/certificate/<token>    → pobranie wygenerowanego PDF (link zwracany Mauticowi)
 *
 * Bezpieczeństwo: nagłówek X-Mautic-Signature = hash_hmac('sha256', surowa treść, sekret), porównanie hash_equals.
 * Sekret: ustawienie `mautic_api_secret` (zaszyfrowane fcEncrypt, ustawia cli/mautic_api_setup.php),
 * zapasowo stała MAUTIC_API_SECRET w config.local.php.
 *
 * Idempotencja: nagłówek Idempotency-Key (albo pole idempotency_key) → tabela mautic_api_requests.
 * Powtórka zwraca zapisaną odpowiedź. Zapisujemy tylko odpowiedzi 2xx i ostateczne 4xx — błąd 5xx Mautic ponawia.
 *
 * Kontrakt: ~/webev-projects/mautic-feer-campaign/README.md, sekcja „Kontrakt API po stronie SZO”.
 * Logika jest w funkcjach bez wyjścia HTTP, żeby dało się ją testować (cli/tests/mautic_api_test.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/crm_tasks.php';
require_once __DIR__ . '/print_templates.php';
require_once dirname(__DIR__) . '/modules/field_crypto/lib/fieldCrypto.php';

const MAUTIC_TASK_TYPES = [
    'phone_call'         => 'Zadzwoń',
    'doc_verification'   => 'Sprawdź dokumenty',
    'attendance_confirm' => 'Potwierdź obecność',
];
const MAUTIC_CERT_PREFIX = 'SZK';

/** Błąd z kodem HTTP i komunikatem dla Mautica (trafia do historii kontaktu). */
final class MauticApiError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

/* ── Schemat ──────────────────────────────────────────────────────────────── */

function mautic_api_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    db()->exec("CREATE TABLE IF NOT EXISTS mautic_api_requests (
        id              INTEGER PRIMARY KEY AUTOINCREMENT,
        idempotency_key TEXT    NOT NULL UNIQUE,
        op              TEXT    NOT NULL,
        http_status     INTEGER NOT NULL,
        response        TEXT    NOT NULL,
        lead_id         INTEGER,
        created_at      DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    db()->exec("CREATE TABLE IF NOT EXISTS mautic_certificates (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        lead_id          INTEGER,
        email            TEXT,
        person_name      TEXT    NOT NULL,
        template_id      INTEGER NOT NULL,
        template_code    TEXT    NOT NULL,
        training_title   TEXT    NOT NULL,
        cert_number      TEXT    NOT NULL,
        verify_code      TEXT    NOT NULL UNIQUE,
        download_token   TEXT    NOT NULL UNIQUE,
        file_path        TEXT    NOT NULL,
        download_count   INTEGER NOT NULL DEFAULT 0,
        created_at       DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    // Kod wzoru dla Mautica (np. CERT_WCAG_2026) — wzory miały dotąd tylko nazwę.
    pt_migrate();
    try { db()->exec("ALTER TABLE print_templates ADD COLUMN code TEXT NULL"); } catch (\Throwable $e) {}
}

/* ── Konfiguracja ─────────────────────────────────────────────────────────── */

function mautic_api_secret(): string
{
    // Bezpośrednio z tabeli: org_setting() trzyma wartości w pamięci podręcznej procesu.
    $enc = (string)(db_one("SELECT value FROM settings WHERE key_='mautic_api_secret'")['value'] ?? '');
    if ($enc !== '') {
        try { $v = (string)fcDecrypt($enc, 'settings.mautic_api_secret'); } catch (\Throwable $e) { $v = ''; }
        if ($v !== '') return $v;
    }
    return defined('MAUTIC_API_SECRET') ? (string)MAUTIC_API_SECRET : '';
}

function mautic_api_set_secret(string $secret): void
{
    org_setting_set('mautic_api_secret', (string)fcEncrypt($secret, 'settings.mautic_api_secret'));
}

function mautic_api_verify_signature(string $raw, string $signature, string $secret): bool
{
    $signature = strtolower(trim($signature));
    return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $raw, $secret), $signature);
}

/* ── Wejście: obsługa całego żądania ──────────────────────────────────────── */

/**
 * Obsługuje żądanie POST. Zwraca [status HTTP, tablica odpowiedzi] — wysyła je wywołujący.
 *
 * @param string $op 'certificates/generate' | 'tasks/create'
 */
function mautic_api_handle(string $op, string $raw, string $signature, string $headerKey): array
{
    mautic_api_migrate();

    $secret = mautic_api_secret();
    if ($secret === '') return [503, ['message' => 'API Mautica nie jest skonfigurowane w SZO (brak sekretu).']];
    if (!mautic_api_verify_signature($raw, $signature, $secret)) {
        return [401, ['message' => 'Niepoprawny podpis X-Mautic-Signature.']];
    }
    if (!in_array($op, ['certificates/generate', 'tasks/create'], true)) {
        return [404, ['message' => 'Nieznana operacja.']];
    }

    $body = json_decode($raw, true);
    if (!is_array($body)) return [400, ['message' => 'Treść żądania nie jest poprawnym JSON-em.']];

    $key = trim($headerKey) !== '' ? trim($headerKey) : trim((string)($body['idempotency_key'] ?? ''));
    if ($key === '' || mb_strlen($key) > 190) {
        return [400, ['message' => 'Brak klucza idempotencji (nagłówek Idempotency-Key).']];
    }

    $seen = db_one("SELECT op, http_status, response FROM mautic_api_requests WHERE idempotency_key=?", [$key]);
    if ($seen) {
        if ($seen['op'] !== $op) return [409, ['message' => 'Ten klucz idempotencji użyto już dla innej operacji.']];
        return [(int)$seen['http_status'], json_decode((string)$seen['response'], true) ?: []];
    }

    $lead = is_array($body['lead'] ?? null) ? $body['lead'] : [];
    try {
        $result = $op === 'certificates/generate'
            ? [200, mautic_generate_certificate($body, $lead)]
            : [200, mautic_create_task($body, $lead)];
    } catch (MauticApiError $e) {
        $result = [$e->status, ['message' => $e->getMessage()]];
    } catch (\Throwable $e) {
        error_log('[mautic_api] ' . $op . ': ' . $e->getMessage());
        return [500, ['message' => 'Błąd wewnętrzny SZO.']];
    }

    if ($result[0] < 500) {
        try {
            db_insert('mautic_api_requests', [
                'idempotency_key' => $key,
                'op'              => $op,
                'http_status'     => $result[0],
                'response'        => json_encode($result[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'lead_id'         => isset($lead['id']) ? (int)$lead['id'] : null,
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Wyścig dwóch równoległych ponowień: wygrywa zapis, który był pierwszy.
            $seen = db_one("SELECT http_status, response FROM mautic_api_requests WHERE idempotency_key=?", [$key]);
            if ($seen) return [(int)$seen['http_status'], json_decode((string)$seen['response'], true) ?: []];
            throw $e;
        }
    }
    return $result;
}

/* ── Dane kontaktu ────────────────────────────────────────────────────────── */

function mautic_lead_name(array $lead): string
{
    $name = trim(trim((string)($lead['firstname'] ?? '')) . ' ' . trim((string)($lead['lastname'] ?? '')));
    return mb_substr($name, 0, 200);
}

function mautic_lead_email(array $lead): string
{
    $email = trim((string)($lead['email'] ?? ''));
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : '';
}

/* ── Zaświadczenie ────────────────────────────────────────────────────────── */

function mautic_template_by_code(string $code): ?array
{
    mautic_api_migrate();
    return db_one(
        "SELECT * FROM print_templates WHERE category='zaswiadczenie' AND is_active=1 AND upper(code)=upper(?) ORDER BY id DESC LIMIT 1",
        [$code]
    );
}

function mautic_cert_dir(): string
{
    $dir = rtrim(UPLOAD_DIR, '/') . '/mautic_certificates/';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (!is_file($dir . '.htaccess')) {
        // Pliki tylko przez /api/mautic/certificate/<token>, nigdy bezpośrednio z uploads/.
        @file_put_contents($dir . '.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    return $dir;
}

function mautic_cert_next_number(): string
{
    $year = date('Y');
    $last = db_one(
        "SELECT cert_number FROM mautic_certificates WHERE cert_number LIKE ? ORDER BY id DESC LIMIT 1",
        [MAUTIC_CERT_PREFIX . "/%/{$year}"]
    );
    $seq = $last ? (int)explode('/', (string)$last['cert_number'])[1] + 1 : 1;
    return MAUTIC_CERT_PREFIX . '/' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT) . '/' . $year;
}

function mautic_certificate_download_url(string $token): string
{
    return rtrim(APP_URL, '/') . '/api/mautic/certificate/' . $token;
}

/** @return array{status:string, download_url:string} */
function mautic_generate_certificate(array $body, array $lead): array
{
    $code  = trim((string)($body['template_code'] ?? ''));
    $title = trim((string)($body['training_title'] ?? ''));
    $name  = mautic_lead_name($lead);
    $email = mautic_lead_email($lead);

    if ($code === '')  throw new MauticApiError('Brak pola „template_code”.');
    if ($title === '') throw new MauticApiError('Brak pola „training_title”.');
    if ($name === '')  throw new MauticApiError('Kontakt nie ma imienia ani nazwiska — nie da się wystawić zaświadczenia.');

    $tpl = mautic_template_by_code($code);
    if (!$tpl) {
        throw new MauticApiError(sprintf('W SZO nie ma aktywnego wzoru zaświadczenia o kodzie „%s” (Administracja → Wzory wydruków).', $code));
    }

    $title  = mb_substr($title, 0, 300);
    $number = mautic_cert_next_number();
    $verify = strtoupper(bin2hex(random_bytes(5)));
    $token  = bin2hex(random_bytes(24));
    $content = sprintf("Zaświadcza się, że %s ukończył(a) szkolenie „%s”.", $name, $title);

    $map = pt_build_map(['row' => ['imie_nazwisko' => $name, 'email' => $email], 'req' => []]);
    $map['{tresc_dokumentu}']   = pt_text_to_paragraphs($content);
    $map['{numer_dokumentu}']   = $number;
    $map['{cel}']               = $title;
    $map['{kod_weryfikacyjny}'] = $verify;
    $map['{url_weryfikacji}']   = rtrim(APP_URL, '/') . '/weryfikuj/?kod=' . $verify;
    // Wartości z Mautica idą do HTML-a — bez znaczników z zewnątrz.
    foreach (['{imie_nazwisko}', '{email}', '{cel}', '{numer_dokumentu}'] as $k) {
        $map[$k] = htmlspecialchars((string)$map[$k], ENT_QUOTES, 'UTF-8');
    }

    $pdf  = mautic_render_pdf($tpl, $map, $number);
    $file = 'mautic_certificates/' . date('Y') . '-' . $token . '.pdf';
    mautic_cert_dir();
    if (@file_put_contents(rtrim(UPLOAD_DIR, '/') . '/' . $file, $pdf) === false) {
        throw new \RuntimeException('Nie udało się zapisać pliku PDF.');
    }

    db_insert('mautic_certificates', [
        'lead_id'        => isset($lead['id']) ? (int)$lead['id'] : null,
        'email'          => $email ?: null,
        'person_name'    => $name,
        'template_id'    => (int)$tpl['id'],
        'template_code'  => (string)$tpl['code'],
        'training_title' => $title,
        'cert_number'    => $number,
        'verify_code'    => $verify,
        'download_token' => $token,
        'file_path'      => $file,
        'created_at'     => date('Y-m-d H:i:s'),
    ]);

    return ['status' => 'ok', 'download_url' => mautic_certificate_download_url($token)];
}

/**
 * Wzór wydruku → PDF przez mPDF. pt_document_html()/pt_document_css() są pisane pod druk z przeglądarki
 * (flex, min-height na całą stronę, overflow) — mPDF tego nie umie i rozsypuje stronę na setki pustych,
 * więc dokładamy nadpisania układu, tło strony przez @page i lokalny kod QR zamiast zewnętrznego serwisu.
 */
function mautic_render_pdf(array $tpl, array $map, string $title): string
{
    $opts      = pt_options($tpl);
    $landscape = ($opts['orientation'] ?? '') === 'landscape';
    $html = pt_document_html($tpl, $map);
    $css  = pt_document_css($landscape ? 'landscape' : 'portrait', $opts['font'] ?? 'montserrat');
    // Własne @page wzoru (size + margin:0) wpędza mPDF w pętlę pustych stron — zastępujemy je niżej.
    $css  = preg_replace('/@page\s*\{[^}]*\}/', '', $css);

    // Tło strony: z diva .pt-page na @page (cała kartka, niezależnie od wysokości treści).
    $html = preg_replace('/(<div class="pt-page") style="[^"]*"/', '$1', $html, 1);
    [$bg_b64, $bg_mime] = pt_bg_data($tpl['background_image'] ?? null);
    $page_bg = $bg_b64 ? "background:url(data:{$bg_mime};base64,{$bg_b64}) no-repeat;background-image-resize:6;" : '';

    // QR: zamiast api.qrserver.com (zapytanie do obcego serwera przy każdym PDF) — lokalnie, bacon/bacon-qr-code.
    $html = preg_replace_callback('#https://api\.qrserver\.com/v1/create-qr-code/\?[^"]*#', static function ($m) {
        parse_str((string)parse_url(html_entity_decode($m[0]), PHP_URL_QUERY), $q);
        $svg = (new \BaconQrCode\Writer(new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(110),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
        )))->writeString((string)($q['data'] ?? ''));
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }, $html);

    $css .= "
    @page{margin:18mm 18mm 16mm;{$page_bg}}
    .pt-page,.pt-inner{position:static;width:auto;min-height:0;overflow:visible;padding:0;display:block}
    .pt-org-header{display:block;overflow:hidden}
    .pt-org-left{display:block;float:left;width:65%}
    .pt-org-logo{height:42px;float:left;margin-right:8px}
    .pt-org-ref{float:right;width:30%}
    .pt-slots{display:block;overflow:hidden;margin-top:16mm}
    .pt-slot{float:right;width:62mm;margin-left:8mm;text-align:center}
    .pt-slot-qr{width:30mm}
    .pt-sign-line{width:62mm}
    .pt-stamp-box{display:block;line-height:90px}
    ";

    $mpdf = new \Mpdf\Mpdf([
        'mode'    => 'utf-8',
        'format'  => $landscape ? 'A4-L' : 'A4',
        'tempDir' => sys_get_temp_dir() . '/mpdf-szo',
    ]);
    $mpdf->showImageErrors = false;
    $mpdf->SetTitle('Zaświadczenie ' . $title);
    $mpdf->SetCreator('FEER SZO');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
}

function mautic_certificate_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    mautic_api_migrate();
    return db_one("SELECT * FROM mautic_certificates WHERE download_token=?", [$token]);
}

function mautic_certificate_by_verify_code(string $code): ?array
{
    if (!preg_match('/^[A-Za-z0-9]{6,20}$/', $code)) return null;
    mautic_api_migrate();
    return db_one("SELECT * FROM mautic_certificates WHERE upper(verify_code)=upper(?)", [$code]);
}

/* ── Zadanie dla koordynatora (zadania CRM) ───────────────────────────────── */

/** Kontakt CRM po e-mailu, potem po telefonie; gdy brak — nowy kontakt ze źródłem „mautic”. */
function mautic_find_or_create_contact(array $lead): int
{
    $email = mautic_lead_email($lead);
    $phones = array_values(array_filter(array_map(
        static fn($p) => preg_replace('/[^0-9+]/', '', (string)$p),
        [$lead['mobile'] ?? '', $lead['phone'] ?? '']
    )));

    if ($email !== '') {
        $row = crm_one("SELECT id FROM crm_contacts WHERE crm_active=1 AND lower(email)=lower(?) ORDER BY id LIMIT 1", [$email]);
        if ($row) return (int)$row['id'];
    }
    foreach ($phones as $p) {
        if (strlen(ltrim($p, '+')) < 9) continue;
        $tail = substr($p, -9);
        $row = crm_one(
            "SELECT id FROM crm_contacts WHERE crm_active=1
               AND replace(replace(replace(telefon,' ',''),'-',''),'+','') LIKE ? ORDER BY id LIMIT 1",
            ['%' . $tail]
        );
        if ($row) return (int)$row['id'];
    }
    if ($email === '' && !$phones) return 0;

    $now = date('Y-m-d H:i:s');
    return (int)crm_insert('crm_contacts', array_filter([
        'imie_nazwisko' => mautic_lead_name($lead) ?: ($email ?: $phones[0]),
        'email'         => $email,
        'telefon'       => $phones[0] ?? '',
    ], fn($v) => $v !== '') + [
        'type'       => 'osoba',
        'status'     => 'prospect',
        'source'     => 'mautic',
        'crm_active' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
}

/** Aktywny użytkownik z dostępem do CRM o tym adresie; 0, gdy nie ma. */
function mautic_owner_by_email(string $email): int
{
    $email = trim($email);
    if ($email === '') return 0;
    $u = db_one("SELECT id FROM users WHERE lower(email)=lower(?) AND is_active=1", [$email]);
    return $u ? crm_task_owner_ok((int)$u['id']) : 0;
}

/** Data za $n dni roboczych (bez sobót i niedziel). */
function mautic_add_workdays(int $n, ?string $from = null): string
{
    $t = strtotime($from ?? date('Y-m-d'));
    while ($n > 0) {
        $t = strtotime('+1 day', $t);
        if ((int)date('N', $t) < 6) $n--;
    }
    return date('Y-m-d', $t);
}

/** @return array{task_id:string} */
function mautic_create_task(array $body, array $lead): array
{
    $type = (string)($body['task_type'] ?? '');
    if (!isset(MAUTIC_TASK_TYPES[$type])) {
        throw new MauticApiError('Nieznany typ zadania „' . $type . '” (dozwolone: ' . implode(', ', array_keys(MAUTIC_TASK_TYPES)) . ').');
    }
    $priority = (string)($body['priority'] ?? 'normal');
    if (!in_array($priority, ['normal', 'urgent'], true)) {
        throw new MauticApiError('Nieznany priorytet „' . $priority . '” (dozwolone: normal, urgent).');
    }

    $name  = mautic_lead_name($lead);
    $email = mautic_lead_email($lead);
    $who   = $name ?: ($email ?: 'kontakt z Mautica #' . (int)($lead['id'] ?? 0));

    // Właściciel: wskazany w kampanii → domyślny koordynator z ustawień → bez właściciela.
    $assignee = trim((string)($body['assignee_email'] ?? ''));
    $assigneeOwner = mautic_owner_by_email($assignee);
    $owner = $assigneeOwner;
    if ($owner === 0) $owner = mautic_owner_by_email((string)(db_one("SELECT value FROM settings WHERE key_='mautic_task_owner_email'")['value'] ?? ''));

    $lines = [];
    $note = trim((string)($body['note'] ?? ''));
    if ($note !== '') $lines[] = mb_substr($note, 0, 5000);
    $lines[] = '';
    if ($name !== '')  $lines[] = 'Osoba: ' . $name;
    if ($email !== '') $lines[] = 'E-mail: ' . $email;
    foreach (['mobile' => 'Komórka', 'phone' => 'Telefon'] as $k => $label) {
        $v = trim((string)($lead[$k] ?? ''));
        if ($v !== '') $lines[] = $label . ': ' . $v;
    }
    if (!empty($lead['id'])) $lines[] = 'Kontakt w Mauticu: #' . (int)$lead['id'];
    if ($assignee !== '' && $assigneeOwner === 0) {
        $lines[] = 'Uwaga: wskazana osoba (' . $assignee . ') nie ma konta z dostępem do CRM.';
    }
    $lines[] = 'Źródło: kampania Mautic';

    $res = crm_task_add([
        'title'       => MAUTIC_TASK_TYPES[$type] . ': ' . $who,
        'contact_id'  => mautic_find_or_create_contact($lead),
        'description' => trim(implode("\n", $lines)),
        'priority'    => $priority === 'urgent' ? 'high' : 'medium',
        'due_date'    => $priority === 'urgent' ? date('Y-m-d') : mautic_add_workdays(2),
        'owner_id'    => $owner,
    ]);
    if (!$res['ok']) throw new \RuntimeException($res['error']);

    return ['task_id' => 'crm-' . $res['id']];
}
