#!/usr/bin/env php
<?php
/**
 * cli/edok_podpisz_miesiac.php — podpis zbiorczy dokumentów EdEK z jednego miesiąca, uruchamiany przez samą osobę
 * akceptującą (polecenie 2026-11-30: „seeder do podpisywania z października, jak sam uruchomię”).
 *
 * Działa jak „Podpisz wszystkie etapy naraz” na karcie dokumentu: dla każdego dokumentu w obiegu z miesiąca akceptuje
 * po kolei etapy, do których osoba ma rolę, i zatrzymuje się na pierwszym braku (np. brak skanu, dekretacji).
 * Tożsamość potwierdza PIN EdEK tej osoby, wpisywany w terminalu bez echa i sprawdzany tak samo jak w przeglądarce
 * (błędne próby blokują PIN). Decyzje mają bieżącą datę i godzinę oraz adnotację „podpis zbiorczy z CLI” w historii.
 * Nic nie jest antydatowane i bez PIN-u nic nie zostanie podpisane.
 *
 * Użycie (w katalogu aplikacji):
 *   php cli/edok_podpisz_miesiac.php --user=adres@feer.org.pl --ym=2026-10              # podgląd: co i dlaczego (domyślnie)
 *   php cli/edok_podpisz_miesiac.php --user=adres@feer.org.pl --ym=2026-10 --wykonaj    # zapyta o PIN i o „TAK”, potem podpisze
 *   opcje: --uwagi="tekst do każdej decyzji"  --id=56,49   (tylko wskazane dokumenty z tego miesiąca)
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Tylko CLI.'); }
if (!defined('APP_INSTALLED')) define('APP_INSTALLED', true);
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/edok.php';

$o = getopt('', ['user:', 'ym:', 'wykonaj', 'uwagi:', 'id:']);
$email = trim((string)($o['user'] ?? ''));
$ym = (string)($o['ym'] ?? '');
if ($email === '' || !preg_match('/^\d{4}-\d{2}$/', $ym)) {
    fwrite(STDERR, "Użycie: php cli/edok_podpisz_miesiac.php --user=EMAIL --ym=RRRR-MM [--wykonaj] [--uwagi=\"…\"] [--id=1,2]\n");
    exit(2);
}
$u = db_one("SELECT * FROM users WHERE LOWER(email) = LOWER(?)", [$email]);
if (!$u) { fwrite(STDERR, "Nie ma użytkownika {$email}.\n"); exit(1); }

// Sesja jak w przeglądarce: current_user() do historii, rola administratora do uprawnień etapów.
auth_start();
$_SESSION['user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'microsoft_id' => '', 'portal_scope' => ''];
edok_migrate();
$uid = (int)$u['id'];
if (!edok_pin_is_set($uid)) { fwrite(STDERR, "{$u['name']} nie ma ustawionego PIN-u EdEK. Ustaw go w EdEK (Ustaw PIN).\n"); exit(1); }

$ids = isset($o['id']) ? array_filter(array_map('intval', explode(',', (string)$o['id']))) : [];
$mies = "substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 7)";
$rows = db_all("SELECT id FROM edok_documents WHERE status = 'w_obiegu' AND COALESCE(obieg_papierowy,0) = 0 AND {$mies} = ?"
    . ($ids ? " AND id IN (" . implode(',', $ids) . ")" : '') . " ORDER BY number", [$ym]);

echo "Podpisujący: {$u['name']} <{$u['email']}>, miesiąc {$ym}, dokumentów w obiegu: " . count($rows) . "\n\n";
$plan = [];
foreach ($rows as $r) {
    $doc = edok_get((int)$r['id']);
    $p = edok_sign_all_plan($doc, $uid);
    $ok = array_values(array_filter($p, fn($s) => !$s['errors']));
    $blad = array_values(array_filter($p, fn($s) => $s['errors']));
    printf("%-18s %-38s %10s  ", $doc['number'], mb_strimwidth((string)$doc['kontrahent_nazwa'], 0, 38, '…'), $doc['kwota_brutto']);
    if (!$p) { echo "pominięty: brak etapów z Twoją rolą\n"; continue; }
    echo $ok ? 'podpisze: ' . implode(' → ', array_map(fn($s) => $s['key'], $ok)) : 'nic do podpisania';
    if ($blad) echo "\n" . str_repeat(' ', 70) . 'stop na „' . $blad[0]['key'] . '”: ' . implode(' ', $blad[0]['errors']);
    echo "\n";
    if ($ok) $plan[] = (int)$doc['id'];
}
if (!isset($o['wykonaj'])) { echo "\nTo był podgląd. Żeby podpisać, dodaj --wykonaj.\n"; exit(0); }
if (!$plan) { echo "\nNie ma czego podpisać.\n"; exit(0); }

echo "\nDo podpisania: " . count($plan) . " dok. Decyzje dostaną dzisiejszą datę i godzinę.\nWpisz TAK, żeby kontynuować: ";
if (trim((string)fgets(STDIN)) !== 'TAK') { echo "Przerwano.\n"; exit(0); }
echo 'PIN EdEK (nie będzie widoczny): ';
$tty = @shell_exec('stty -g 2>/dev/null');
@shell_exec('stty -echo 2>/dev/null');
$pin = trim((string)fgets(STDIN));
if ($tty) @shell_exec('stty ' . escapeshellarg(trim($tty)) . ' 2>/dev/null'); else @shell_exec('stty echo 2>/dev/null');
echo "\n";

$uwagi = trim((string)($o['uwagi'] ?? ''));
$uwagi = trim($uwagi . ' [podpis zbiorczy z CLI: ' . $ym . ']');
$podp = 0; $stop = [];
foreach ($plan as $i => $id) {
    // Pierwszy dokument sprawdza PIN; poprawny PIN otwiera sesję PIN, kolejne idą w tej sesji (jak w przeglądarce).
    $res = edok_sign_all($id, $uid, edok_pin_session_until($uid) > 0 ? '' : $pin, $uwagi);
    $doc = db_one("SELECT number FROM edok_documents WHERE id = ?", [$id]);
    if ($res['error'] !== null) {
        echo "{$doc['number']}: NIE — {$res['error']}\n";
        if ($i === 0 && edok_pin_session_until($uid) <= 0) { echo "PIN nie został przyjęty, przerywam.\n"; exit(1); }
        continue;
    }
    $podp++;
    echo "{$doc['number']}: podpisano " . implode(' → ', $res['signed']) . ($res['stopped'] ? " (stop: {$res['stopped']})" : '') . "\n";
}
edok_pin_session_end();
echo "\nGotowe: podpisane dokumenty {$podp} z " . count($plan) . ".\n";
