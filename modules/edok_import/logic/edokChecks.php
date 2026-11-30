<?php
/**
 * modules/edok_import/logic/edokChecks.php — kontrole i automaty EODoK (polecenie 2026-11-30, „zrób wszystko”):
 *   • biała lista VAT (API Ministerstwa Finansów) i zmiana numeru konta kontrahenta,
 *   • terminy płatności (do zapłaty w ciągu 3 dni albo po terminie),
 *   • darowizny z wyciągu → dokument „Darowizna” + rejestr darowizn w CRM,
 *   • zestawienie miesiąca według rodzaju działalności i projektu.
 */

require_once dirname(__DIR__, 3) . '/includes/edok.php';

// ── Biała lista VAT i zmiana konta ─────────────────────────────────────────

/**
 * Czy rachunek jest na białej liście podatnika VAT (wl-api.mf.gov.pl, metoda check). Wynik zapamiętany na dzień
 * w edok_wl, żeby nie pytać przy każdym wejściu. @return array{status:string, msg:string, request_id:string}
 *   status: tak | nie | blad | brak (brak NIP/rachunku — nie sprawdzano)
 */
function edokWhitelistCheck(string $nip, string $nrb, bool $remote = true): array {
    $nip = preg_replace('/\D/', '', $nip);
    $nrb = preg_replace('/\D/', '', $nrb);
    if (strlen($nip) !== 10 || strlen($nrb) !== 26) return ['status' => 'brak', 'msg' => '', 'request_id' => ''];
    $day = date('Y-m-d');
    try {
        $c = db_one("SELECT * FROM edok_wl WHERE nip = ? AND nrb = ? AND day = ?", [$nip, $nrb, $day]);
        if ($c) return ['status' => $c['result'], 'msg' => $c['msg'], 'request_id' => $c['request_id']];
    } catch (\Throwable $e) { return ['status' => 'blad', 'msg' => 'brak tabeli kontroli', 'request_id' => '']; }
    if (!$remote) return ['status' => 'brak', 'msg' => '', 'request_id' => ''];
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: SZO-EODoK\r\n"]]);
    $resp = @file_get_contents('https://wl-api.mf.gov.pl/api/check/nip/' . $nip . '/bank-account/' . $nrb . '?date=' . $day, false, $ctx);
    $j = $resp !== false ? json_decode($resp, true) : null;
    $res = $j['result'] ?? null;
    if (is_array($res) && isset($res['accountAssigned'])) {
        $out = ['status' => $res['accountAssigned'] === 'TAK' ? 'tak' : 'nie', 'msg' => '', 'request_id' => (string)($res['requestId'] ?? '')];
    } else {
        $out = ['status' => 'blad', 'msg' => (string)($j['message'] ?? 'brak odpowiedzi serwisu MF'), 'request_id' => ''];
    }
    if ($out['status'] !== 'blad') {
        try { db_exec("INSERT OR REPLACE INTO edok_wl (nip, nrb, day, result, msg, request_id, checked_at) VALUES (?,?,?,?,?,?,?)", [$nip, $nrb, $day, $out['status'], $out['msg'], $out['request_id'], date('Y-m-d H:i:s')]); } catch (\Throwable $e) {}
    }
    return $out;
}

/** Inny numer konta niż na poprzednich dokumentach tego kontrahenta (po NIP). Zwraca [prev_nrb, number] albo null. */
function edokAccountChanged(array $doc): ?array {
    $nip = preg_replace('/\D/', '', (string)($doc['kontrahent_nip'] ?? ''));
    $nrb = preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''));
    if (strlen($nip) !== 10 || strlen($nrb) !== 26) return null;
    $p = db_one("SELECT number, rachunek_bankowy FROM edok_documents WHERE id <> ? AND COALESCE(kierunek,'wydatek') = 'wydatek'
        AND REPLACE(REPLACE(kontrahent_nip,'-',''),' ','') = ? AND LENGTH(rachunek_bankowy) >= 26 AND status NOT IN ('wycofany','odrzucony')
        ORDER BY id DESC LIMIT 1", [(int)($doc['id'] ?? 0), $nip]);
    if (!$p) return null;
    $prev = preg_replace('/\D/', '', (string)$p['rachunek_bankowy']);
    return $prev !== $nrb ? ['prev' => $prev, 'number' => (string)$p['number']] : null;
}

/**
 * Kontrole płatności dla wydatku z numerem konta: biała lista i zmiana konta.
 * @return list<array{level:string, msg:string}> level: ok | warning | danger
 */
function edokPayChecks(array $doc, bool $remote = true): array {
    if (($doc['kierunek'] ?? 'wydatek') !== 'wydatek' || strlen(preg_replace('/\D/', '', (string)($doc['rachunek_bankowy'] ?? ''))) !== 26) return [];
    $out = [];
    $wl = edokWhitelistCheck((string)$doc['kontrahent_nip'], (string)$doc['rachunek_bankowy'], $remote);
    if ($wl['status'] === 'tak') $out[] = ['level' => 'ok', 'msg' => 'Rachunek jest na białej liście VAT (sprawdzono dziś' . ($wl['request_id'] ? ', id ' . $wl['request_id'] : '') . ').'];
    elseif ($wl['status'] === 'nie') $out[] = ['level' => 'danger', 'msg' => 'Rachunku NIE ma na białej liście VAT tego NIP-u. Przed zapłatą potwierdź numer u kontrahenta (przelew powyżej 15 000 zł na rachunek spoza listy grozi utratą kosztu i solidarną odpowiedzialnością za VAT).'];
    elseif ($wl['status'] === 'blad') $out[] = ['level' => 'warning', 'msg' => 'Nie udało się sprawdzić białej listy VAT: ' . $wl['msg'] . '.'];
    if ($ch = edokAccountChanged($doc)) {
        $out[] = ['level' => 'danger', 'msg' => 'Kontrahent podał inny numer konta niż na ' . $ch['number'] . ' (…' . substr($ch['prev'], -4) . ' → …'
            . substr(preg_replace('/\D/', '', (string)$doc['rachunek_bankowy']), -4) . '). Zmianę potwierdź telefonicznie, nie e-mailem, bo to częsty sposób oszustwa.'];
    }
    return $out;
}

// ── Terminy płatności ──────────────────────────────────────────────────────

/** Niezapłacone wydatki z terminem w ciągu $dni dni albo po terminie (najpilniejsze pierwsze). */
function edokDueSoon(int $dni = 3, int $limit = 50): array {
    return db_all("SELECT * FROM edok_documents WHERE COALESCE(kierunek,'wydatek') = 'wydatek' AND status IN ('w_obiegu','zaakceptowany')
        AND COALESCE(status_platnosci,'nowy') NOT IN ('oplacony','anulowany') AND COALESCE(zaplacono_przed,0) = 0
        AND COALESCE(termin_platnosci,'') <> '' AND UPPER(number) NOT LIKE 'EODOK-TEST%' AND termin_platnosci <= ? ORDER BY termin_platnosci LIMIT " . (int)$limit, [date('Y-m-d', strtotime('+' . $dni . ' days'))]);
}

/** Plakietka terminu dla listy (HTML) albo ''. */
function edokDueBadge(array $d): string {
    if (($d['kierunek'] ?? 'wydatek') !== 'wydatek' || !in_array($d['status'] ?? '', ['w_obiegu', 'zaakceptowany'], true) || stripos((string)$d['number'], 'EODOK-TEST') === 0) return '';
    if (in_array($d['status_platnosci'] ?? '', ['oplacony', 'anulowany'], true) || !empty($d['zaplacono_przed'])) return '';
    $t = (string)($d['termin_platnosci'] ?? '');
    if ($t === '' || $t > date('Y-m-d', strtotime('+3 days'))) return '';
    $po = $t < date('Y-m-d');
    $lbl = $po ? 'po terminie ' . date('d.m', strtotime($t)) : 'termin ' . date('d.m', strtotime($t));
    return '<span class="edl-pill" style="background:' . ($po ? '#b4232a' : '#8a4b00') . ';color:#fff" title="Termin płatności ' . h(date('d.m.Y', strtotime($t))) . '"><i class="bi bi-alarm" aria-hidden="true"></i> ' . h($lbl) . '</span>';
}

// ── Darowizny z wyciągu ────────────────────────────────────────────────────

/** Nazwa z wyciągu → [imię i nazwisko, adres] (adres zaczyna się od kodu pocztowego). */
function edokDonorSplit(string $s): array {
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if (preg_match('/^(.*?)\s+(\d{2}-\d{3}\b.*)$/u', $s, $m)) return [trim($m[1]), trim($m[2])];
    return [$s, ''];
}

/** Karta darczyńcy w CRM: dokładnie jedna osoba, której imię i nazwisko są w nazwie z wyciągu; inaczej null. */
function edokDonorContact(string $name): ?int {
    static $all = null;
    if ($all === null) {
        $all = [];
        try {
            foreach (crm_db()->query("SELECT id, imie, nazwisko FROM crm_contacts WHERE type = 'osoba' AND anonymized_at IS NULL AND COALESCE(nazwisko,'') <> '' AND COALESCE(imie,'') <> ''")->fetchAll() as $c) $all[] = $c;
        } catch (\Throwable $e) { return null; }
    }
    $u = ' ' . mb_strtoupper($name) . ' ';
    $hit = [];
    foreach ($all as $c) {
        if (str_contains($u, ' ' . mb_strtoupper(trim($c['imie'])) . ' ') && str_contains($u, ' ' . mb_strtoupper(trim($c['nazwisko'])) . ' ')) $hit[] = (int)$c['id'];
        if (count($hit) > 1) return null;
    }
    return $hit[0] ?? null;
}

/**
 * Wpływ z wyciągu z „darowizna” w tytule: dokument przychodowy „Darowizna” (jeśli operacja nie ma dokumentu) i wpis
 * w rejestrze darowizn CRM (jeśli jeszcze go nie ma — po numerze operacji). Zwraca ['doc_id'=>?int, 'donation_id'=>?int].
 */
function edokDonationFromTx(array $tx, int $userId = 0): array {
    $out = ['doc_id' => $tx['doc_id'] ? (int)$tx['doc_id'] : null, 'donation_id' => null];
    if (($tx['znak'] ?? '') !== 'C') return $out;
    [$name, $addr] = edokDonorSplit((string)$tx['kontrahent_nazwa']);
    $name = $name !== '' ? $name : 'Darczyńca z wyciągu';
    $kw = number_format((float)$tx['kwota'], 2, ',', '');
    if (!$out['doc_id']) {
        $now = date('Y-m-d H:i:s');
        $doc = ['number' => edok_next_number(), 'title' => 'Darowizna: ' . mb_substr($name, 0, 60), 'kierunek' => 'przychod', 'typ_dokumentu' => 'darowizna',
            'description' => trim((string)$tx['tytul']) ?: 'Darowizna pieniężna na rachunek', 'kontrahent_nazwa' => $name, 'zrodlo_przychodu' => $name,
            'data_wystawienia' => $tx['data_waluty'], 'data_wplywu' => $tx['data_waluty'], 'kwota_netto' => $kw, 'kwota_vat' => '0,00', 'kwota_brutto' => $kw,
            'waluta' => 'PLN', 'rodzaj_dzialalnosci' => 'nieodplatna', 'status' => 'w_obiegu', 'created_by' => $userId ?: null,
            'creator_name' => 'Wyciąg bankowy (darowizna, auto)', 'created_at' => $now, 'updated_at' => $now];
        $out['doc_id'] = db_insert('edok_documents', $doc);
        edok_log($out['doc_id'], 'submit', '', 'draft', 'w_obiegu', 'Darowizna rozpoznana na wyciągu (tytuł: ' . mb_substr((string)$tx['tytul'], 0, 80) . '). Dekretacja: działalność statutowa nieodpłatna, sprawdź.');
        if (function_exists('edok_bank_assign')) edok_bank_assign((int)$tx['id'], $out['doc_id'], 'auto');
    }
    // rejestr darowizn CRM (moduł darowizn)
    try {
        require_once dirname(__DIR__, 3) . '/includes/crm.php';
        require_once dirname(__DIR__, 3) . '/includes/donations.php';
        $ref = trim((string)($tx['numer_operacji'] ?? '')) ?: ('tx' . (int)$tx['id']);
        $ex = crm_one("SELECT id FROM donations WHERE bank_ref = ? AND deleted_at IS NULL", [$ref])
            ?: crm_one("SELECT id FROM donations WHERE donation_date = ? AND ABS(amount - ?) < 0.01 AND deleted_at IS NULL", [$tx['data_waluty'], (float)$tx['kwota']]);   // np. wpisana wcześniej ręcznie
        if ($ex) { $out['donation_id'] = (int)$ex['id']; return $out; }
        $out['donation_id'] = donation_add(['contact_id' => edokDonorContact($name), 'donor_name' => $name, 'donor_address' => $addr, 'kind' => 'pieniezna',
            'amount' => (float)$tx['kwota'], 'currency' => 'PLN', 'donation_date' => $tx['data_waluty'], 'channel' => 'przelew',
            'purpose' => mb_substr((string)$tx['tytul'], 0, 200), 'bank_account' => (string)$tx['kontrahent_konto'], 'bank_ref' => $ref,
            'note' => 'Z wyciągu bankowego, EdEK ' . (db_one("SELECT number FROM edok_documents WHERE id = ?", [$out['doc_id']])['number'] ?? ''),
            'ext_source' => 'edok:' . $out['doc_id']], $userId) ?: null;
    } catch (\Throwable $e) { error_log('[edok darowizna] ' . $e->getMessage()); }
    return $out;
}

/** Wstecz: wszystkie dotychczasowe wpływy z „darowizna” w tytule (bez wycofanych) → dokument i rejestr. Zwraca liczby. */
function edokDonationsBackfill(): array {
    $n = ['docs' => 0, 'donations' => 0];
    foreach (db_all("SELECT * FROM edok_bank_tx WHERE znak = 'C' AND ignored = 0 AND (tytul LIKE '%arowizn%' OR tytul LIKE '%AROWIZN%')") as $tx) {
        if ($tx['doc_id'] && ($d = db_one("SELECT kierunek, status FROM edok_documents WHERE id = ?", [(int)$tx['doc_id']])) && ($d['kierunek'] !== 'przychod' || in_array($d['status'], ['wycofany', 'odrzucony'], true))) continue;
        $had = (bool)$tx['doc_id'];
        db_exec("UPDATE edok_bank_tx SET kategoria = 'darowizna' WHERE id = ? AND COALESCE(kategoria,'') = ''", [(int)$tx['id']]);
        $r = edokDonationFromTx($tx);
        if (!$had && $r['doc_id']) $n['docs']++;
        if ($r['donation_id']) $n['donations']++;
    }
    return $n;
}

// ── Zestawienie według projektów ───────────────────────────────────────────

/** Sumy miesiąca według kierunku, rodzaju działalności i projektu (bez wycofanych i odrzuconych). */
function edokMonthByProject(string $ym): array {
    // Wydatki z przeniesieniami kosztu (modules/edok_przeniesienia) liczą się wg bieżącego podziału, nie dekretacji.
    require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
    $docs = db_all("SELECT * FROM edok_documents
        WHERE substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 7) = ? AND status NOT IN ('wycofany','odrzucony')", [$ym]);
    $alok = edokPrzAlokacjaMany(array_column($docs, null, 'id'));   // podział dekretacji i przeniesienia (wydatki i przychody)
    $g = [];
    $add = function (string $k, string $r, string $p, float $kw) use (&$g) {
        if ($r === 'rozrachunek') return;   // składowa rachunków — nie koszt
        $key = $k . '|' . $r . '|' . trim($p);
        $g[$key] ??= ['kierunek' => $k, 'rodzaj' => EDOK_RODZAJ_DZIALALNOSCI[$r] ?? ($r !== '' ? $r : 'bez dekretacji'), 'projekt' => trim($p), 'suma' => 0.0, 'n' => 0];
        $g[$key]['suma'] += $kw;
        $g[$key]['n']++;
    };
    foreach ($docs as $d) {
        $k = $d['kierunek'] ?: 'wydatek';
        if ($k !== 'przychod' && (int)($d['rozrachunek'] ?? 0) === 1) continue;   // rozrachunek (PIT, ZUS pracownika) — nie koszt
        if (!empty($alok[(int)$d['id']])) {
            foreach ($alok[(int)$d['id']] as $key => $kw) { [$r, $p] = edokPrzSplitKey($key); $add($k, $r, $p, $kw); }
        } else {
            $add($k, (string)$d['rodzaj_dzialalnosci'], (string)$d['projekt'], _edok_kwota_float((string)$d['kwota_brutto']));
        }
    }
    usort($g, fn($a, $b) => [$a['kierunek'], $a['rodzaj'], $a['projekt']] <=> [$b['kierunek'], $b['rodzaj'], $b['projekt']]);   // przychody, potem wydatki
    return array_values($g);
}

// ── Zaksięguj i zatwierdź miesiąc (okienko „Sprawdziłem”) ─────────────────

/** Dokument z wyciągu bez decyzji (powstał automatycznie z operacji bankowej, np. import MT940). */
function edokIsBankDoc(array $d): bool {
    return ($d['typ_dokumentu'] ?? '') === 'wyciag_bankowy' || preg_match('/MT940|wyciąg|Elixir/iu', (string)($d['creator_name'] ?? ''));
}

/**
 * Plan porządków i akceptacji miesiąca $ym:
 *   relink — płatność z dokumentu „z wyciągu” należy do faktury sprzedaży (ta sama kwota, numer faktury w tytule albo nazwa) → przepięcie, dubel wycofany,
 *   own    — dokument „z wyciągu” to przelew własny / zmiana konta → wycofany z przychodów, operacja oznaczona na wyciągu,
 *   date   — faktura sprzedaży z datą wpływu inną niż data wystawienia → data wpływu = data wystawienia,
 *   sign   — dokumenty w obiegu z miesiąca z planem podpisów użytkownika (etapy i braki).
 */
function edokReconcilePlan(string $ym, int $userId): array {
    $plan = ['relink' => [], 'own' => [], 'date' => [], 'sign' => []];
    $mies = "(substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 7) = ? OR substr(COALESCE(data_wystawienia,''),1,7) = ?)";
    $docs = db_all("SELECT * FROM edok_documents WHERE {$mies} AND status NOT IN ('wycofany','odrzucony') ORDER BY id", [$ym, $ym]);
    $skip = [];
    foreach ($docs as $d) {
        if (($d['kierunek'] ?? '') !== 'przychod' || !edokIsBankDoc($d) || $d['status'] !== 'w_obiegu') continue;
        if (db_one("SELECT 1 FROM edok_steps WHERE doc_id = ? AND status IN ('ok','uwagi','odrzucono')", [(int)$d['id']])) continue;
        foreach (db_all("SELECT * FROM edok_bank_tx WHERE doc_id = ?", [(int)$d['id']]) as $tx) {
            $up = mb_strtoupper((string)$tx['tytul']);
            if (preg_match('/PRZELEW\s*\.?\s*W[LŁ]ASNY|ZMIANA\s+(BANKU|KONTA)/u', $up) || in_array($tx['kategoria'], ['przelew_wlasny', 'zmiana_banku'], true)) {
                $plan['own'][] = ['doc' => $d, 'tx' => $tx];
                $skip[(int)$d['id']] = true;
                continue 2;
            }
            $best = null;
            foreach (db_all("SELECT * FROM edok_documents WHERE kierunek = 'przychod' AND typ_dokumentu IN ('faktura_sprzedazy','korekta_sprzedazy')
                AND status NOT IN ('wycofany','odrzucony') AND id <> ? AND NOT EXISTS (SELECT 1 FROM edok_bank_tx b WHERE b.doc_id = edok_documents.id)", [(int)$d['id']]) as $f) {
                if (abs(_edok_kwota_float((string)$f['kwota_brutto']) - (float)$tx['kwota']) >= 0.01) continue;
                $nr = preg_replace('/\s+/u', '', mb_strtoupper((string)$f['nr_faktury']));
                $byNr = $nr !== '' && str_contains(preg_replace('/\s+/u', '', $up), $nr);
                $byName = function_exists('_edok_bank_name_score') && _edok_bank_name_score((string)$f['kontrahent_nazwa'], mb_strtoupper((string)$tx['kontrahent_nazwa'])) > 0;
                if (!$byNr && !$byName) continue;
                if ($best && $best['byNr'] === $byNr) { $best = ['f' => null, 'byNr' => $byNr]; break; }   // niejednoznaczne — zostawiamy człowiekowi
                if (!$best || ($byNr && !$best['byNr'])) $best = ['f' => $f, 'byNr' => $byNr];
            }
            if ($best && $best['f']) { $plan['relink'][] = ['doc' => $d, 'tx' => $tx, 'invoice' => $best['f'], 'why' => $best['byNr'] ? 'numer faktury w tytule wpłaty' : 'kwota i nazwa']; $skip[(int)$d['id']] = true; }
        }
    }
    foreach ($docs as $d) {
        if (($d['kierunek'] ?? '') === 'przychod' && in_array($d['typ_dokumentu'], ['faktura_sprzedazy', 'korekta_sprzedazy'], true)
            && !empty($d['data_wystawienia']) && (string)$d['data_wplywu'] !== (string)$d['data_wystawienia'] && $d['status'] !== 'zaakceptowany') $plan['date'][] = $d;
        if ($d['status'] === 'w_obiegu' && empty($skip[(int)$d['id']])) {
            $full = edok_get((int)$d['id']);
            $p = $full ? edok_sign_all_plan($full, $userId) : [];
            $plan['sign'][] = ['doc' => $d, 'steps' => $p];
        }
    }
    return $plan;
}

/** Wykonanie planu: najpierw podpisy (PIN, edokBulkSign — błędny PIN = nic nie zmieniamy), potem porządki. */
function edokReconcileApply(string $ym, array $user, string $pin): array {
    require_once dirname(__DIR__, 2) . '/edok_bulk/logic/edokBulk.php';
    $uid = (int)($user['id'] ?? 0);
    $plan = edokReconcilePlan($ym, $uid);
    $out = ['signed' => [], 'skipped' => [], 'relinked' => 0, 'own' => 0, 'dates' => 0, 'error' => null];
    $ids = array_values(array_map(fn($s) => (int)$s['doc']['id'], array_filter($plan['sign'], fn($s) => $s['steps'] && !$s['steps'][0]['errors'])));
    if ($ids) {
        $res = edokBulkSign($ids, $uid, $pin, 'Zaksięgowano i zatwierdzono przy rozliczeniu ' . edokMonthLabel($ym));
        if ($res['error'] !== null) { $out['error'] = $res['error']; return $out; }
        $out['signed'] = $res['done']; $out['skipped'] = $res['skipped'];
    }
    foreach ($plan['relink'] as $r) {
        if (edok_bank_unassign((int)$r['tx']['id']) !== null) continue;
        if (edok_bank_assign((int)$r['tx']['id'], (int)$r['invoice']['id'], 'manual') !== null) continue;
        try { edok_withdraw((int)$r['doc']['id'], 'Zastąpiony fakturą ' . $r['invoice']['number'] . ' (' . $r['invoice']['nr_faktury'] . '): ta sama wpłata, porządki przy rozliczeniu ' . edokMonthLabel($ym) . '.'); } catch (\Throwable $e) {}
        $out['relinked']++;
    }
    foreach ($plan['own'] as $r) {
        edok_bank_unassign((int)$r['tx']['id']);
        db_exec("UPDATE edok_bank_tx SET ignored = 1, ignore_note = ? WHERE id = ? AND doc_id IS NULL", ['Przelew własny fundacji (zmiana konta), nie przychód', (int)$r['tx']['id']]);
        try { edok_withdraw((int)$r['doc']['id'], 'Przelew własny fundacji, nie przychód: porządki przy rozliczeniu ' . edokMonthLabel($ym) . '.'); } catch (\Throwable $e) {}
        $out['own']++;
    }
    foreach ($plan['date'] as $d) {
        db_exec("UPDATE edok_documents SET data_wplywu = data_wystawienia, updated_at = datetime('now') WHERE id = ?", [(int)$d['id']]);
        edok_log((int)$d['id'], 'edit', '', (string)$d['status'], (string)$d['status'], 'Data wpływu ustawiona na datę wystawienia (' . $d['data_wystawienia'] . ') przy rozliczeniu ' . edokMonthLabel($ym) . '.');
        $out['dates']++;
    }
    require_once dirname(__DIR__, 2) . '/audit_logs/logic/audit_logs.php';
    audit_log('edok.month_approve', ['ym' => $ym, 'signed' => count($out['signed']), 'relinked' => $out['relinked'], 'own' => $out['own'], 'dates' => $out['dates']], $uid ?: null);
    return $out;
}

/** Tabela przestawna miesiąca: wiersze rodzaj działalności + projekt, kolumny przychody / wydatki / saldo (+ liczba dokumentów). */
function edokMonthPivot(string $ym): array {
    $rows = [];
    foreach (edokMonthByProject($ym) as $p) {
        $k = $p['rodzaj'] . '|' . $p['projekt'];
        $rows[$k] ??= ['rodzaj' => $p['rodzaj'], 'projekt' => $p['projekt'], 'in' => 0.0, 'out' => 0.0, 'n' => 0];
        $rows[$k][$p['kierunek'] === 'przychod' ? 'in' : 'out'] += $p['suma'];
        $rows[$k]['n'] += $p['n'];
    }
    uasort($rows, fn($a, $b) => [$a['rodzaj'], $a['projekt']] <=> [$b['rodzaj'], $b['projekt']]);
    $sum = ['in' => array_sum(array_column($rows, 'in')), 'out' => array_sum(array_column($rows, 'out')), 'n' => array_sum(array_column($rows, 'n'))];
    return ['rows' => array_values($rows), 'sum' => $sum];
}

// ── Brak dekretacji w miesiącu: prośba o uzupełnienie (polecenie 2026-11-30) ───────────────

/** Dokumenty miesiąca bez rodzaju działalności (nieodrzucone, niewycofane, nie testowe). */
function edokMonthBezDekretacji(string $ym): array {
    require_once dirname(__DIR__, 2) . '/edok_podzial/logic/edokPodzial.php'; edokPodzialMigrate();
    return db_all("SELECT * FROM edok_documents WHERE substr(COALESCE(NULLIF(data_wplywu,''), NULLIF(data_wystawienia,''), created_at), 1, 7) = ?
                     AND status NOT IN ('odrzucony','wycofany') AND COALESCE(rodzaj_dzialalnosci,'') = '' AND COALESCE(rozrachunek,0) <> 1 AND number NOT LIKE 'EODoK-TEST/%' ORDER BY number", [$ym]);
}

/**
 * Uzupełnienie brakującej dekretacji („rodzaj|działanie” ze słownika). Tylko gdy rodzaj jest pusty — to dopisanie braku,
 * nie zmiana podjętej decyzji. Dokument zaakceptowany wymaga PIN-u EdEK (albo sesji PIN). Wpis w historii dokumentu.
 */
function edokMonthUzupelnijDekretacje(int $docId, string $wybor, int $uid, string $pin): ?string {
    require_once dirname(__DIR__, 2) . '/edok_przeniesienia/logic/edokPrzeniesienia.php';
    $d = db_one("SELECT * FROM edok_documents WHERE id = ?", [$docId]);
    if (!$d) return 'Nie ma takiego dokumentu.';
    if (trim((string)$d['rodzaj_dzialalnosci']) !== '') return 'Dokument ma już dekretację.';
    if (!(is_admin() || edok_has_role('upload') || edok_has_role('dekretacja'))) return 'Dekretację uzupełnia administrator albo osoba z rolą „Dodawanie” lub „Dekretacja”.';
    [$r, $p] = array_pad(explode('|', $wybor, 2), 2, '');
    if (!isset(EDOK_RODZAJ_DZIALALNOSCI[$r])) return 'Wybierz rodzaj działalności.';
    if ($r === 'projekt' && trim($p) === '') return 'Przy projekcie wybierz zadanie publiczne albo projekt.';
    if ($d['status'] === 'zaakceptowany' && ($err = edokPrzCheckPin($uid, $pin, $docId))) return $err;
    db_exec("UPDATE edok_documents SET rodzaj_dzialalnosci = ?, projekt = ?, updated_at = datetime('now') WHERE id = ?", [$r, trim($p), $docId]);
    edok_log($docId, 'edit', 'dekretacja', $d['status'], $d['status'], 'Uzupełniono brakującą dekretację: ' . edok_transfer_label_klasyfikacja($r, trim($p))
        . ($d['status'] === 'zaakceptowany' ? ' (dokument był zaakceptowany bez dekretacji; uzupełnienie potwierdzone PIN-em).' : '.'));
    return null;
}

/**
 * Podpowiedź dekretacji (tylko odczyt, polecenie 2026-11-30 „podpowiadaj dekretację”). Kolejno:
 * 1) ostatni zadekretowany dokument tego samego kontrahenta (NIP, potem nazwa) w tym samym kierunku,
 * 2) działanie ze słownika z tą samą umową (contract_type/id albo numer umowy),
 * 3) nazwa działania ze słownika w tytule lub opisie dokumentu,
 * 4) odsetki bankowe → pozostała działalność.
 * @return array{r:string, p:string, why:string}|null
 */
function edokDekretacjaPodpowiedz(array $d): ?array {
    $kier = ($d['kierunek'] ?? 'wydatek') === 'przychod' ? 'przychod' : 'wydatek';
    $id = (int)($d['id'] ?? 0);
    $where = "id <> ? AND COALESCE(kierunek,'wydatek') = ? AND COALESCE(rodzaj_dzialalnosci,'') <> '' AND status NOT IN ('wycofany','odrzucony')";
    $nip = preg_replace('/\D/', '', (string)($d['kontrahent_nip'] ?? ''));
    $wz = strlen($nip) === 10 ? db_one("SELECT number, rodzaj_dzialalnosci, projekt FROM edok_documents WHERE {$where} AND REPLACE(REPLACE(kontrahent_nip,'-',''),' ','') = ? ORDER BY id DESC LIMIT 1", [$id, $kier, $nip]) : null;
    $nazwa = trim((string)($d['kontrahent_nazwa'] ?? ''));
    if (!$wz && $nazwa !== '' && !str_starts_with($nazwa, '(')) $wz = db_one("SELECT number, rodzaj_dzialalnosci, projekt FROM edok_documents WHERE {$where} AND LOWER(TRIM(kontrahent_nazwa)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1", [$id, $kier, $nazwa]);
    if ($wz) return ['r' => (string)$wz['rodzaj_dzialalnosci'], 'p' => (string)$wz['projekt'], 'why' => 'jak w ' . $wz['number'] . ' (ten sam kontrahent)'];
    try {
        require_once dirname(__DIR__, 2) . '/edok_dzialania/logic/edokDzialania.php';
        $all = edokDzAll();
        foreach ($all as $a) {
            $poUmowie = (!empty($a['contract_id']) && (string)$a['contract_type'] === (string)($d['contract_type'] ?? '') && (int)$a['contract_id'] === (int)($d['contract_id'] ?? 0))
                || (trim((string)$a['numer_umowy']) !== '' && trim((string)$a['numer_umowy']) === trim((string)($d['umowa_numer'] ?? '')));
            if ($poUmowie) return ['r' => $a['rodzaj'], 'p' => $a['nazwa'], 'why' => 'umowa ' . ($a['numer_umowy'] ?: ($d['umowa_numer'] ?? '')) . ' → ' . $a['kod']];
        }
        $txt = mb_strtolower((string)($d['title'] ?? '') . ' ' . (string)($d['description'] ?? ''));
        $best = null; $bestN = 0;
        foreach ($all as $a) {
            $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($a['nazwa'])), fn($w) => mb_strlen($w) >= 5);
            $n = 0; foreach ($words as $w) if (str_contains($txt, $w)) $n++;
            if ($n > $bestN && $n >= min(2, count($words))) { $best = $a; $bestN = $n; }
        }
        if ($best) return ['r' => $best['rodzaj'], 'p' => $best['nazwa'], 'why' => 'nazwa działania ' . $best['kod'] . ' w opisie'];
    } catch (\Throwable $e) {}
    if ($kier === 'przychod' && preg_match('/odsetk/iu', (string)($d['title'] ?? '') . ' ' . (string)($d['description'] ?? ''))) return ['r' => 'pozostala', 'p' => '', 'why' => 'odsetki bankowe'];
    return null;
}
