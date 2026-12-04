<?php
/**
 * modules/cloudDav/nc/szoNcPim.php — narzędzie uruchamiane PHP Nextclouda (jak occ) na serwerze chmury, tylko z wiersza poleceń.
 *
 * Nextcloud 35 ma occ calendar:import (wydarzenia), ale nie ma polecenia do kontaktów, a dav:create-calendar nie ustawia nazwy
 * wyświetlanej. Ten skrypt robi brakujące kroki przez wewnętrzne API aplikacji dav (CalDavBackend, CardDavBackend), tak jak
 * cron.php Nextclouda (require lib/base.php). Wywołuje go modules/cloudDav/lib/NcPim.php:
 *
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> ensure-calendar    <uid> <uri> <nazwa> [kolor]
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> ensure-addressbook <uid> <uri> <nazwa>
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> import-vcards      <uid> <uri> <plik.vcf>
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> ensure-subscription <uid> <uri> <nazwa> <plik z adresem> [kolor]
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> remove-subscription <uid> <uri>
 *   php84 -d apc.enable_cli=1 szoNcPim.php <katalog Nextclouda> crm-sync           <uid> <plik.json>
 * crm-sync (CRM → chmura, jednostronnie; modules/crmCloud/lib/CrmCloudSync.php): plik JSON
 *   {"prefix":"crm-","addressbook":{"uri","name","items":{UID:vCard}},"calendar":{"uri","name","color","items":{UID:VCALENDAR}}}
 * zakłada książkę i kalendarz, gdy ich nie ma, dodaje i nadpisuje obiekty o innej treści (porównanie md5 = ETag Nextclouda),
 * usuwa obiekty z przedrostkiem, których nie ma w pliku (skasowane w CRM); obiekty dodane ręcznie (bez przedrostka) zostają.
 * "prune_calendars":[uri,…] — z tych kalendarzy (gdy istnieją) usuwa obiekty z przedrostkiem (zmiana kalendarza docelowego).
 * Wynik per kolekcja: id, created, synctoken (sync-token kolekcji po zmianach), added, updated, deleted, unchanged, failed, errors.
 * Subskrypcja = kalendarz z odnośnika (np. prywatny kanał iCal Zadań SZO); adres w pliku, nie w argumentach (token nie trafia
 * na listę procesów). Istniejąca subskrypcja z innym adresem jest zakładana od nowa (nowy link po „Wygeneruj nowy link”).
 *
 * Wynik: jedna linia JSON na stdout ({"ok":true,...} albo {"ok":false,"error":"..."}), kod wyjścia 0 albo różny od 0.
 * Karty: adres = UID karty + „.vcf” (UID „outlook-<sha1>” z PimVcard), istniejąca karta jest nadpisywana (bez duplikatów).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$say = static function (array $a, int $code = 0): never {
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit($code);
};
[, $root, $cmd, $uid] = $argv + [null, '', '', ''];
if (!is_string($root) || !is_file(rtrim($root, '/') . '/lib/base.php')) $say(['ok' => false, 'error' => 'brak Nextclouda w ' . $root], 2);
if (!in_array($cmd, ['ensure-calendar', 'ensure-addressbook', 'import-vcards', 'ensure-subscription', 'remove-subscription', 'crm-sync'], true)) $say(['ok' => false, 'error' => 'nieznane polecenie'], 2);
if (!preg_match('/^[A-Za-z0-9._@+\-]{1,128}$/', (string)$uid)) $say(['ok' => false, 'error' => 'nieprawidłowy login'], 2);
$uri = $cmd === 'crm-sync' ? 'crm' : (string)($argv[4] ?? '');
if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,99}$/', $uri)) $say(['ok' => false, 'error' => 'nieprawidłowy adres kolekcji'], 2);

try {
    require_once rtrim($root, '/') . '/lib/base.php';
    \OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('dav');
    if (!\OCP\Server::get(\OCP\IUserManager::class)->userExists($uid)) $say(['ok' => false, 'error' => 'nie ma konta ' . $uid . ' w chmurze'], 3);
    $principal = 'principals/users/' . $uid;

    if ($cmd === 'ensure-calendar') {
        $cal = \OCP\Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
        $ex = $cal->getCalendarByUri($principal, $uri);
        if ($ex) $say(['ok' => true, 'id' => (int)$ex['id'], 'created' => false]);
        $props = ['{DAV:}displayname' => mb_substr((string)($argv[5] ?? $uri), 0, 200)];
        $color = (string)($argv[6] ?? '');
        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $props['{http://apple.com/ns/ical/}calendar-color'] = $color;
        $id = $cal->createCalendar($principal, $uri, $props);
        $say(['ok' => true, 'id' => (int)$id, 'created' => true]);
    }

    if ($cmd === 'ensure-subscription' || $cmd === 'remove-subscription') {
        $cal = \OCP\Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
        $ex = null;
        foreach ($cal->getSubscriptionsForUser($principal) as $sub) if ($sub['uri'] === $uri) $ex = $sub;
        if ($cmd === 'remove-subscription') {
            if ($ex) $cal->deleteSubscription((int)$ex['id']);
            $say(['ok' => true, 'removed' => (bool)$ex]);
        }
        $file = (string)($argv[6] ?? '');
        $source = is_file($file) ? trim((string)file_get_contents($file)) : '';
        if (!preg_match('#^https://[^\s]+$#', $source)) $say(['ok' => false, 'error' => 'nieprawidłowy adres subskrypcji'], 4);
        if ($ex && ($ex['source'] ?? '') === $source) $say(['ok' => true, 'id' => (int)$ex['id'], 'created' => false]);
        if ($ex) $cal->deleteSubscription((int)$ex['id']);
        $props = ['{http://calendarserver.org/ns/}source' => new \Sabre\DAV\Xml\Property\Href($source),
                  '{DAV:}displayname' => mb_substr((string)($argv[5] ?? $uri), 0, 200),
                  '{http://calendarserver.org/ns/}refreshrate' => 'PT1H'];
        $color = (string)($argv[7] ?? '');
        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $props['{http://apple.com/ns/ical/}calendar-color'] = $color;
        $id = $cal->createSubscription($principal, $uri, $props);
        $say(['ok' => true, 'id' => (int)$id, 'created' => true, 'replaced' => (bool)$ex]);
    }

    if ($cmd === 'crm-sync') {
        $file = (string)($argv[4] ?? '');
        $p = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($p)) $say(['ok' => false, 'error' => 'nieprawidłowy plik synchronizacji'], 4);
        $prefix = (string)($p['prefix'] ?? '');
        if (!preg_match('/^[a-z]{2,10}-$/', $prefix)) $say(['ok' => false, 'error' => 'nieprawidłowy przedrostek'], 4);
        $okUri = static fn($u): bool => is_string($u) && preg_match('/^[a-z0-9][a-z0-9\-]{0,99}$/', $u) === 1;
        $okUid = static fn($u): bool => is_string($u) && str_starts_with($u, $prefix) && preg_match('/^[A-Za-z0-9._\-]{1,180}$/', $u) === 1;
        $norm = static fn(string $d): string => str_replace(["\r\n", "\n"], ["\n", "\r\n"], $d);
        $res = ['ok' => true];

        // Książka adresowa
        if (is_array($p['addressbook'] ?? null)) {
            $a = $p['addressbook'];
            if (!$okUri($a['uri'] ?? null)) $say(['ok' => false, 'error' => 'nieprawidłowy adres książki'], 4);
            $card = \OCP\Server::get(\OCA\DAV\CardDAV\CardDavBackend::class);
            $ab = $card->getAddressBooksByUri($principal, $a['uri']);
            $r = ['id' => 0, 'created' => false, 'added' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => []];
            if (!$ab) {
                $card->createAddressBook($principal, $a['uri'], ['{DAV:}displayname' => mb_substr((string)($a['name'] ?? $a['uri']), 0, 200)]);
                $ab = $card->getAddressBooksByUri($principal, $a['uri']);
                $r['created'] = true;
            }
            $abId = (int)$ab['id'];
            $r['id'] = $abId;
            $have = [];
            foreach ($card->getCards($abId) as $c) $have[(string)$c['uri']] = trim((string)($c['etag'] ?? ''), '"');
            $want = [];
            foreach ((array)($a['items'] ?? []) as $cuid => $data) {
                if (!$okUid((string)$cuid) || !is_string($data) || !str_contains($data, 'BEGIN:VCARD')) { $r['failed']++; continue; }
                $curi = $cuid . '.vcf';
                $want[$curi] = true;
                $data = $norm($data);
                try {
                    if (!isset($have[$curi])) { $card->createCard($abId, $curi, $data); $r['added']++; }
                    elseif ($have[$curi] !== md5($data)) { $card->updateCard($abId, $curi, $data); $r['updated']++; }
                    else $r['unchanged']++;
                } catch (\Throwable $e) {
                    $r['failed']++;
                    if (count($r['errors']) < 5) $r['errors'][] = $cuid . ': ' . mb_substr($e->getMessage(), 0, 160);
                }
            }
            foreach (array_keys($have) as $curi) {
                if (isset($want[$curi]) || !str_starts_with($curi, $prefix)) continue;
                try { $card->deleteCard($abId, $curi); $r['deleted']++; } catch (\Throwable $e) { $r['failed']++; }
            }
            $r['synctoken'] = (string)($card->getAddressBookById($abId)['{http://sabredav.org/ns}sync-token'] ?? '');
            $res['addressbook'] = $r;
        }

        // Kalendarz
        if (is_array($p['calendar'] ?? null)) {
            $k = $p['calendar'];
            if (!$okUri($k['uri'] ?? null)) $say(['ok' => false, 'error' => 'nieprawidłowy adres kalendarza'], 4);
            $cal = \OCP\Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
            $c = $cal->getCalendarByUri($principal, $k['uri']);
            $r = ['id' => 0, 'created' => false, 'added' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => []];
            if (!$c) {
                $props = ['{DAV:}displayname' => mb_substr((string)($k['name'] ?? $k['uri']), 0, 200)];
                if (preg_match('/^#[0-9A-Fa-f]{6}$/', (string)($k['color'] ?? ''))) $props['{http://apple.com/ns/ical/}calendar-color'] = (string)$k['color'];
                $cal->createCalendar($principal, $k['uri'], $props);
                $c = $cal->getCalendarByUri($principal, $k['uri']);
                $r['created'] = true;
            }
            $calId = (int)$c['id'];
            $r['id'] = $calId;
            $have = [];
            foreach ($cal->getCalendarObjects($calId) as $o) $have[(string)$o['uri']] = trim((string)($o['etag'] ?? ''), '"');
            $want = [];
            foreach ((array)($k['items'] ?? []) as $euid => $data) {
                if (!$okUid((string)$euid) || !is_string($data) || !str_contains($data, 'BEGIN:VEVENT')) { $r['failed']++; continue; }
                $euri = $euid . '.ics';
                $want[$euri] = true;
                $data = $norm($data);
                try {
                    if (!isset($have[$euri])) { $cal->createCalendarObject($calId, $euri, $data); $r['added']++; }
                    elseif ($have[$euri] !== md5($data)) { $cal->updateCalendarObject($calId, $euri, $data); $r['updated']++; }
                    else $r['unchanged']++;
                } catch (\Throwable $e) {
                    $r['failed']++;
                    if (count($r['errors']) < 5) $r['errors'][] = $euid . ': ' . mb_substr($e->getMessage(), 0, 160);
                }
            }
            foreach (array_keys($have) as $euri) {
                if (isset($want[$euri]) || !str_starts_with($euri, $prefix)) continue;
                try { $cal->deleteCalendarObject($calId, $euri, 0, true); $r['deleted']++; } catch (\Throwable $e) { $r['failed']++; }
            }
            $r['synctoken'] = (string)($cal->getCalendarById($calId)['{http://sabredav.org/ns}sync-token'] ?? '');
            $res['calendar'] = $r;
        }

        // Poprzednie kalendarze docelowe: usuń z nich obiekty CRM
        $pruned = 0;
        foreach ((array)($p['prune_calendars'] ?? []) as $pu) {
            if (!$okUri($pu) || $pu === ($p['calendar']['uri'] ?? null)) continue;
            $cal = \OCP\Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
            $pc = $cal->getCalendarByUri($principal, $pu);
            if (!$pc) continue;
            foreach ($cal->getCalendarObjects((int)$pc['id']) as $o) {
                if (!str_starts_with((string)$o['uri'], $prefix)) continue;
                try { $cal->deleteCalendarObject((int)$pc['id'], (string)$o['uri'], 0, true); $pruned++; } catch (\Throwable $e) {}
            }
        }
        if ($pruned) $res['pruned'] = $pruned;
        $say($res);
    }

    $card = \OCP\Server::get(\OCA\DAV\CardDAV\CardDavBackend::class);
    $ab = $card->getAddressBooksByUri($principal, $uri);
    if ($cmd === 'ensure-addressbook') {
        if ($ab) $say(['ok' => true, 'id' => (int)$ab['id'], 'created' => false]);
        $id = $card->createAddressBook($principal, $uri, ['{DAV:}displayname' => mb_substr((string)($argv[5] ?? $uri), 0, 200)]);
        $say(['ok' => true, 'id' => (int)$id, 'created' => true]);
    }

    // import-vcards
    if (!$ab) $say(['ok' => false, 'error' => 'nie ma książki adresowej ' . $uri], 4);
    $file = (string)($argv[5] ?? '');
    $raw = is_file($file) ? (string)file_get_contents($file) : '';
    if ($raw === '') $say(['ok' => false, 'error' => 'pusty plik'], 4);
    preg_match_all('/BEGIN:VCARD\r?\n.*?END:VCARD\r?\n?/s', $raw, $m);
    $n = ['created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
    foreach ($m[0] as $vc) {
        $unfolded = (string)preg_replace("/\r?\n[ \t]/", '', $vc);
        $cardUid = preg_match('/^UID:(.+)$/mi', $unfolded, $u) ? trim($u[1]) : '';
        if (!preg_match('/^[A-Za-z0-9._\-]{1,180}$/', $cardUid)) { $n['failed']++; continue; }
        $cardUri = $cardUid . '.vcf';
        $data = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $vc);
        try {
            if ($card->getCard((int)$ab['id'], $cardUri)) { $card->updateCard((int)$ab['id'], $cardUri, $data); $n['updated']++; }
            else { $card->createCard((int)$ab['id'], $cardUri, $data); $n['created']++; }
        } catch (\Throwable $e) {
            $n['failed']++;
            if (count($n['errors']) < 5) $n['errors'][] = $cardUid . ': ' . mb_substr($e->getMessage(), 0, 160);
        }
    }
    $say(['ok' => true] + $n);
} catch (\Throwable $e) {
    $say(['ok' => false, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300)], 5);
}
