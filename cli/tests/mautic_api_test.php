<?php
/**
 * cli/tests/mautic_api_test.php — testy API dla wtyczki Mautica (includes/mautic_api.php).
 *
 *   php cli/tests/mautic_api_test.php [ścieżka/do/bazy.db]
 *
 * Działa na KOPII bazy (domyślnie umowy.db) w katalogu tymczasowym, pliki PDF też w katalogu tymczasowym —
 * prawdziwa baza i uploads/ zostają nietknięte. Kod wyjścia 0 = wszystko przeszło.
 */

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
$src  = $argv[1] ?? $root . '/umowy.db';
$tmp  = sys_get_temp_dir() . '/szo-mautic-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/uploads', 0775, true);
copy($src, $tmp . '/test.db');

define('DB_TYPE', 'sqlite');
define('DB_PATH', $tmp . '/test.db');
define('UPLOAD_DIR', $tmp . '/uploads/');
define('APP_URL', 'https://szo.test');
define('SKIP_CONSENT_CHECK', true);

require_once $root . '/config.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/mautic_api.php';

$fails = 0; $passes = 0;
function check(bool $ok, string $label): void {
    global $fails, $passes;
    if ($ok) { $passes++; echo "  ok   {$label}\n"; }
    else     { $fails++;  echo "  BŁĄD {$label}\n"; }
}

$secret = 'test-secret-' . bin2hex(random_bytes(8));
$call = function (string $op, array $payload, ?string $key = null, ?string $sig = null) use ($secret): array {
    $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return mautic_api_handle($op, $raw, $sig ?? hash_hmac('sha256', $raw, $secret), $key ?? (string)($payload['idempotency_key'] ?? ''));
};

mautic_api_migrate();
// Czyste środowisko: bez sekretu z kopii bazy, osobne dane testowe.
db_exec("DELETE FROM settings WHERE key_ IN ('mautic_api_secret','mautic_task_owner_email')");

echo "Konfiguracja i podpis\n";
[$st] = $call('tasks/create', ['idempotency_key' => 'k0']);
check($st === 503, 'bez sekretu → 503');

mautic_api_set_secret($secret);
check(mautic_api_secret() === $secret, 'sekret zapisany zaszyfrowany i odczytany');
check(str_starts_with((string)db_one("SELECT value FROM settings WHERE key_='mautic_api_secret'")['value'], 'enc1:'), 'w bazie tylko szyfrogram');

[$st, $b] = $call('tasks/create', ['idempotency_key' => 'k1'], null, str_repeat('0', 64));
check($st === 401, 'zły podpis → 401');
[$st] = $call('tasks/create', ['idempotency_key' => 'k1'], null, '');
check($st === 401, 'brak podpisu → 401');
[$st, $b] = mautic_api_handle('tasks/create', '{zly', hash_hmac('sha256', '{zly', $secret), 'k2');
check($st === 400 && isset($b['message']), 'zły JSON → 400 z message');
[$st] = $call('tasks/create', ['task_type' => 'phone_call'], '');
check($st === 400, 'brak klucza idempotencji → 400');

echo "Zadania CRM\n";
$uniq  = bin2hex(random_bytes(3));
$email = "mautic-test-{$uniq}@example.org";
$lead  = ['id' => 4242, 'email' => $email, 'firstname' => 'Anna', 'lastname' => 'Testowa', 'phone' => '', 'mobile' => '+48 600 100 ' . random_int(100, 999)];

[$st, $b] = $call('tasks/create', ['idempotency_key' => "t-{$uniq}", 'lead' => $lead, 'task_type' => 'phone_call', 'priority' => 'urgent', 'assignee_email' => null, 'note' => 'Oddzwoń w sprawie szkolenia']);
check($st === 200 && preg_match('/^crm-\d+$/', (string)($b['task_id'] ?? '')) === 1, 'tworzy zadanie → {"task_id":"crm-N"}');
$taskId = (int)substr((string)($b['task_id'] ?? 'crm-0'), 4);
$task = db_one("SELECT * FROM crm_tasks WHERE id=?", [$taskId]);
check(($task['title'] ?? '') === 'Zadzwoń: Anna Testowa', 'tytuł według typu i osoby');
check(($task['priority'] ?? '') === 'high' && ($task['due_date'] ?? '') === date('Y-m-d'), 'urgent → wysoki priorytet, termin dziś');
check(str_contains((string)($task['description'] ?? ''), 'Oddzwoń w sprawie szkolenia') && str_contains((string)$task['description'], $email), 'opis z notatką i danymi kontaktu');
$contact = crm_one("SELECT * FROM crm_contacts WHERE id=?", [(int)($task['contact_id'] ?? 0)]);
check($contact && strtolower((string)$contact['email']) === $email && $contact['source'] === 'mautic', 'nowy kontakt CRM ze źródłem mautic');

[$st2, $b2] = $call('tasks/create', ['idempotency_key' => "t-{$uniq}", 'lead' => $lead, 'task_type' => 'phone_call', 'priority' => 'urgent', 'note' => 'Oddzwoń w sprawie szkolenia']);
check($st2 === 200 && $b2 === $b, 'powtórka z tym samym kluczem zwraca poprzedni wynik');
check((int)db_one("SELECT COUNT(*) AS n FROM crm_tasks WHERE contact_id=?", [(int)$task['contact_id']])['n'] === 1, 'powtórka nie tworzy drugiego zadania');

[$st, $b] = $call('tasks/create', ['idempotency_key' => "t2-{$uniq}", 'lead' => $lead, 'task_type' => 'doc_verification', 'priority' => 'normal']);
$task2 = db_one("SELECT * FROM crm_tasks WHERE id=?", [(int)substr((string)($b['task_id'] ?? 'crm-0'), 4)]);
check(($task2['contact_id'] ?? 0) == $task['contact_id'], 'drugi raz ten sam kontakt (dopasowanie po e-mailu)');
check(($task2['priority'] ?? '') === 'medium' && ($task2['due_date'] ?? '') === mautic_add_workdays(2), 'normal → zwykły priorytet, termin +2 dni robocze');
check(str_starts_with((string)$task2['title'], 'Sprawdź dokumenty: '), 'doc_verification → „Sprawdź dokumenty”');

$admin = db_one("SELECT id, email FROM users WHERE role='admin' AND is_active=1 AND email<>'' ORDER BY id LIMIT 1");
if ($admin) {
    [$st, $b] = $call('tasks/create', ['idempotency_key' => "t3-{$uniq}", 'lead' => $lead, 'task_type' => 'attendance_confirm', 'priority' => 'normal', 'assignee_email' => strtoupper($admin['email'])]);
    $t3 = db_one("SELECT * FROM crm_tasks WHERE id=?", [(int)substr((string)($b['task_id'] ?? 'crm-0'), 4)]);
    check((int)($t3['owner_id'] ?? 0) === (int)$admin['id'], 'assignee_email → właściciel zadania');
}
org_setting_set('mautic_task_owner_email', '');
[$st, $b] = $call('tasks/create', ['idempotency_key' => "t4-{$uniq}", 'lead' => $lead, 'task_type' => 'attendance_confirm', 'priority' => 'normal', 'assignee_email' => 'nikt@example.org']);
$t4 = db_one("SELECT * FROM crm_tasks WHERE id=?", [(int)substr((string)($b['task_id'] ?? 'crm-0'), 4)]);
check($st === 200 && str_contains((string)$t4['description'], 'nie ma konta z dostępem do CRM'), 'nieznany assignee → zadanie z uwagą, bez błędu');

[$st, $b] = $call('tasks/create', ['idempotency_key' => "t5-{$uniq}", 'lead' => $lead, 'task_type' => 'meeting']);
check($st === 422 && str_contains((string)$b['message'], 'Nieznany typ'), 'zły typ → 422 z message');
[$st2, $b2] = $call('tasks/create', ['idempotency_key' => "t5-{$uniq}", 'lead' => $lead, 'task_type' => 'meeting']);
check($st2 === 422 && $b2 === $b, 'odpowiedź 422 też zapamiętana');
[$st] = $call('certificates/generate', ['idempotency_key' => "t5-{$uniq}", 'lead' => $lead]);
check($st === 409, 'ten sam klucz dla innej operacji → 409');

echo "Zaświadczenia\n";
[$st, $b] = $call('certificates/generate', ['idempotency_key' => "c0-{$uniq}", 'lead' => $lead, 'template_code' => "BRAK_{$uniq}", 'training_title' => 'X']);
check($st === 422 && str_contains((string)$b['message'], 'nie ma aktywnego wzoru'), 'brak wzoru o kodzie → 422');

$code = "CERT_TEST_{$uniq}";
$tplId = db_insert('print_templates', [
    'name' => 'Test Mautic', 'category' => 'zaswiadczenie', 'code' => strtoupper($code),
    'body' => '<p>{tresc_dokumentu}</p><p>Nr {numer_dokumentu}, kod {kod_weryfikacyjny}</p>',
    'options' => json_encode(['show_title' => true, 'title_text' => 'Zaświadczenie', 'qr_slot' => false]),
    'is_active' => 1, 'created_at' => date('Y-m-d H:i:s'),
]);
$payload = ['idempotency_key' => "c1-{$uniq}", 'lead' => $lead, 'template_code' => strtolower($code), 'training_title' => 'Dostępność cyfrowa <WCAG 2.2>'];
[$st, $b] = $call('certificates/generate', $payload);
check($st === 200 && ($b['status'] ?? '') === 'ok', 'generuje zaświadczenie → status ok');
check(preg_match('#^https://szo\.test/api/mautic/certificate/[a-f0-9]{48}$#', (string)($b['download_url'] ?? '')) === 1, 'download_url z losowym tokenem');
$token = substr((string)($b['download_url'] ?? ''), -48);
$cert  = mautic_certificate_by_token($token);
$file  = $cert ? UPLOAD_DIR . $cert['file_path'] : '';
check($cert && is_file($file) && str_starts_with((string)file_get_contents($file, false, null, 0, 5), '%PDF'), 'plik PDF zapisany');
check($cert && $cert['cert_number'] === MAUTIC_CERT_PREFIX . '/' . str_pad((string)explode('/', $cert['cert_number'])[1], 4, '0', STR_PAD_LEFT) . '/' . date('Y'), 'numer w serii SZK/NNNN/RRRR');
check($cert && $cert['person_name'] === 'Anna Testowa' && $cert['training_title'] === 'Dostępność cyfrowa <WCAG 2.2>', 'zapisane dane osoby i szkolenia');
check($cert && mautic_certificate_by_verify_code(strtolower($cert['verify_code']))['id'] == $cert['id'], 'kod weryfikacyjny odnajduje zaświadczenie');
check($cert && preg_match_all('#/Type\s*/Page(?![a-z])#', (string)file_get_contents($file)) === 1, 'PDF ma jedną stronę (wzór przeglądarkowy nie rozsypuje się w mPDF)');
check(is_file(UPLOAD_DIR . 'mautic_certificates/.htaccess'), 'katalog PDF zablokowany dla bezpośredniego dostępu');

$before = (int)db_one("SELECT COUNT(*) AS n FROM mautic_certificates")['n'];
[$st2, $b2] = $call('certificates/generate', $payload);
check($st2 === 200 && $b2 === $b, 'powtórka zwraca ten sam link');
check((int)db_one("SELECT COUNT(*) AS n FROM mautic_certificates")['n'] === $before, 'powtórka nie generuje drugiego PDF');

[$st] = $call('certificates/generate', ['idempotency_key' => "c2-{$uniq}", 'lead' => ['id' => 1, 'email' => $email], 'template_code' => $code, 'training_title' => 'X']);
check($st === 422, 'kontakt bez imienia i nazwiska → 422');
db_exec("UPDATE print_templates SET is_active=0 WHERE id=?", [$tplId]);
[$st] = $call('certificates/generate', ['idempotency_key' => "c3-{$uniq}", 'lead' => $lead, 'template_code' => $code, 'training_title' => 'X']);
check($st === 422, 'nieaktywny wzór → 422');
check(mautic_certificate_by_token('../../etc/passwd') === null, 'token spoza formatu odrzucony');

// Sprzątanie katalogu tymczasowego.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n{$passes} ok, {$fails} błędów\n";
exit($fails ? 1 : 0);
