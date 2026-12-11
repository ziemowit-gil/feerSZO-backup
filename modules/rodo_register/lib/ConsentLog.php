<?php
/**
 * Historia zdarzeń zgód (udzielenie / odmowa / cofnięcie) — jedna tabela rodo_consent_events dla kursantów,
 * wolontariuszy i kont (kadra). Zapis dzieje się:
 *   - wprost: ConsentLog::record() (decyzje kadry w umowie SZK, akceptacja polityki bezpieczeństwa),
 *   - przez sync(): porównanie bieżącego stanu w tabelach źródłowych z ostatnim zdarzeniem — łapie każdą ścieżkę zapisu
 *     (formularz naboru, umowy wolontariackie, oświadczenia na kontach). Wołane co godzinę przez CRON i przy podglądzie.
 * Zdarzenie zapisuje się tylko przy ZMIANIE stanu — historia nie puchnie.
 */
final class ConsentLog {
    public const SUBJECTS = ['kursant' => 'Kursant / uczestnik', 'wolontariusz' => 'Wolontariusz', 'konto' => 'Konto w SZO (kadra)', 'zgloszenie' => 'Zgłoszenie z naboru'];
    public const KINDS = [
        'wizerunek' => 'Wykorzystanie wizerunku', 'rodo' => 'Przetwarzanie danych / klauzula RODO', 'regulamin' => 'Regulamin',
        'marketing' => 'Informacje e-mailem (marketing)', 'kontakt_email' => 'Kontakt e-mailowy', 'przedstawiciel' => 'Zgoda przedstawiciela ustawowego',
        'rpts' => 'Sprawdzenie w RPTS', 'forma_dokumentowa' => 'Forma dokumentowa', 'oswiadczenie_rodo' => 'Oświadczenie o zachowaniu poufności',
        'polityka' => 'Polityka bezpieczeństwa', 'umowa' => 'Podpisana umowa', 'odstapienie' => 'Pouczenie o odstąpieniu',
    ];

    public static function migrate(): void {
        static $done = false; if ($done) return; $done = true;
        db()->exec("CREATE TABLE IF NOT EXISTS rodo_consent_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT, subject_type TEXT NOT NULL, subject_id INTEGER NOT NULL, subject_name TEXT NOT NULL DEFAULT '',
            kind TEXT NOT NULL, granted INTEGER NOT NULL, source TEXT NOT NULL DEFAULT '', source_ref TEXT NOT NULL DEFAULT '',
            actor TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '',
            event_at TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_rodo_consent_subj ON rodo_consent_events(subject_type, subject_id, kind, id)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_rodo_consent_kind ON rodo_consent_events(kind, granted)");
    }

    /** Ostatni stan zgody: 1 / 0 / null (brak zdarzeń). */
    public static function current(string $type, int $id, string $kind): ?int {
        self::migrate();
        $r = db_one("SELECT granted FROM rodo_consent_events WHERE subject_type = ? AND subject_id = ? AND kind = ? ORDER BY event_at DESC, id DESC LIMIT 1", [$type, $id, $kind]);
        return $r ? (int)$r['granted'] : null;
    }

    /** Zapis zdarzenia, gdy stan się zmienia. true = zapisano. */
    public static function record(string $type, int $id, string $kind, bool $granted, array $o = []): bool {
        self::migrate();
        if ($id <= 0 || !isset(self::KINDS[$kind])) return false;
        if (self::current($type, $id, $kind) === ($granted ? 1 : 0)) return false;
        db_insert('rodo_consent_events', [
            'subject_type' => $type, 'subject_id' => $id, 'subject_name' => mb_substr((string)($o['name'] ?? ''), 0, 200), 'kind' => $kind, 'granted' => $granted ? 1 : 0,
            'source' => mb_substr((string)($o['source'] ?? ''), 0, 60), 'source_ref' => mb_substr((string)($o['ref'] ?? ''), 0, 120),
            'actor' => mb_substr((string)($o['actor'] ?? ''), 0, 190), 'ip' => mb_substr((string)($o['ip'] ?? ''), 0, 64), 'note' => mb_substr((string)($o['note'] ?? ''), 0, 500),
            'event_at' => (string)($o['at'] ?? '') !== '' ? substr((string)$o['at'], 0, 19) : date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    /** Porównuje stan w tabelach źródłowych z historią i dopisuje zmiany. Zwraca liczbę nowych zdarzeń. */
    public static function sync(): int {
        self::migrate();
        $ev = [];
        $q = function (string $sql, array $p = []) { try { return db_all($sql, $p); } catch (\Throwable $e) { return []; } };
        // 1. Formularz naboru TI (zgody z dnia zapisu) — przypisane do kursanta, inaczej do zgłoszenia
        foreach ($q("SELECT c.*, s.client_id, s.participant_name FROM ti_nabor_consents c JOIN ti_nabor_submissions s ON s.id = c.submission_id WHERE COALESCE(s.is_test, 0) = 0") as $r) {
            [$t, $sid] = (int)$r['client_id'] > 0 ? ['kursant', (int)$r['client_id']] : ['zgloszenie', (int)$r['submission_id']];
            foreach (['terms_accepted' => 'regulamin', 'gdpr_accepted' => 'rodo', 'image_consent' => 'wizerunek', 'marketing_consent' => 'marketing'] as $col => $k)
                $ev[] = [$t, $sid, $k, (int)$r[$col] === 1, ['name' => $r['participant_name'], 'source' => 'nabór (formularz)', 'ref' => 'zgłoszenie #' . $r['submission_id'], 'ip' => (string)$r['ip_address'], 'at' => $r['created_at']]];
        }
        // 2. Zgody przy umowie szkoleniowej SZK (decyzje kadry)
        foreach ($q("SELECT z.*, u.client_id, u.imie_nazwisko, u.numer_umowy FROM szk_consents z JOIN umowy_szk u ON u.id = z.contract_id WHERE z.state IN ('granted','declined') AND u.client_id IS NOT NULL AND COALESCE(u.is_test, 0) = 0") as $r) {
            if (!isset(self::KINDS[$r['kind']])) continue;
            $ev[] = ['kursant', (int)$r['client_id'], $r['kind'], $r['state'] === 'granted', ['name' => $r['imie_nazwisko'], 'source' => 'umowa SZK (' . ($r['via'] ?: 'kadra') . ')', 'ref' => (string)$r['numer_umowy'], 'actor' => $r['decided_by'], 'at' => $r['decided_at'], 'note' => $r['note']]];
        }
        // 3. Umowy wolontariackie
        foreach ($q("SELECT id, imie_nazwisko, email_consent, email_consent_at, zgoda_przedstawiciela, zgoda_przedstawiciela_at, created_at FROM umowy_wolontariat") as $r) {
            $ev[] = ['wolontariusz', (int)$r['id'], 'kontakt_email', (int)$r['email_consent'] === 1, ['name' => $r['imie_nazwisko'], 'source' => 'umowa wolontariacka', 'at' => $r['email_consent_at'] ?: $r['created_at']]];
            if ($r['zgoda_przedstawiciela'] !== null && $r['zgoda_przedstawiciela'] !== '')
                $ev[] = ['wolontariusz', (int)$r['id'], 'przedstawiciel', (int)$r['zgoda_przedstawiciela'] === 1, ['name' => $r['imie_nazwisko'], 'source' => 'umowa wolontariacka', 'at' => $r['zgoda_przedstawiciela_at'] ?: $r['created_at']]];
        }
        // 4. Konta (kadra, wolontariusze z kontem)
        foreach ($q("SELECT id, name, rpts_consent, rpts_consent_at, document_form_consent, consent_accepted_at, gdpr_statement_signed_at, gdpr_statement_ip FROM users WHERE merged_into_id IS NULL") as $r) {
            if ($r['rpts_consent'] !== null && $r['rpts_consent'] !== '') $ev[] = ['konto', (int)$r['id'], 'rpts', (int)$r['rpts_consent'] === 1, ['name' => $r['name'], 'source' => 'konto', 'at' => $r['rpts_consent_at']]];
            if ((int)$r['document_form_consent'] === 1) $ev[] = ['konto', (int)$r['id'], 'forma_dokumentowa', true, ['name' => $r['name'], 'source' => 'pierwsze logowanie', 'at' => $r['consent_accepted_at']]];
            if (!empty($r['gdpr_statement_signed_at'])) $ev[] = ['konto', (int)$r['id'], 'oswiadczenie_rodo', true, ['name' => $r['name'], 'source' => 'panel', 'ip' => (string)$r['gdpr_statement_ip'], 'at' => $r['gdpr_statement_signed_at']]];
        }
        usort($ev, fn($a, $b) => strcmp((string)($a[4]['at'] ?? ''), (string)($b[4]['at'] ?? '')));
        $n = 0;
        foreach ($ev as [$t, $id, $k, $g, $o]) {
            $last = db_one("SELECT granted, event_at, source FROM rodo_consent_events WHERE subject_type = ? AND subject_id = ? AND kind = ? ORDER BY event_at DESC, id DESC LIMIT 1", [$t, $id, $k]);
            // Pierwsze zdarzenie „brak zgody” nie jest odmową, jeśli wcześniej nic nie było — zapisujemy tylko udzielenia i późniejsze zmiany
            if (!$g && !$last) continue;
            // Stan ze źródła starszy niż ostatnie zdarzenie (np. zgoda z naboru po późniejszym cofnięciu w umowie) — nie nadpisuje historii
            $at = substr((string)($o['at'] ?? ''), 0, 19);
            if ($last && $at !== '' && $at <= (string)$last['event_at']) {
                // …chyba że to samo źródło zmieniło stan bez nowej daty (np. cofnięcie bez znacznika czasu) — wtedy zdarzenie z bieżącą datą
                if ((int)$last['granted'] === ($g ? 1 : 0) || (string)$last['source'] !== (string)($o['source'] ?? '')) continue;
                $o['at'] = date('Y-m-d H:i:s'); $o['note'] = 'zmiana wykryta w danych (bez daty w źródle)';
            }
            if (self::record($t, $id, $k, $g, $o + ['note' => ($o['note'] ?? '') ?: 'wykryte w danych'])) $n++;
        }
        return $n;
    }

    public static function history(string $type, int $id): array {
        self::migrate();
        return db_all("SELECT * FROM rodo_consent_events WHERE subject_type = ? AND subject_id = ? ORDER BY event_at DESC, id DESC", [$type, $id]);
    }

    /** Ostatnie zdarzenia z filtrem (rodzaj, typ osoby, fraza w nazwie). */
    public static function search(array $f, int $limit = 200): array {
        self::migrate();
        $w = []; $p = [];
        if (($f['kind'] ?? '') !== '' && isset(self::KINDS[$f['kind']])) { $w[] = 'kind = ?'; $p[] = $f['kind']; }
        if (($f['type'] ?? '') !== '' && isset(self::SUBJECTS[$f['type']])) { $w[] = 'subject_type = ?'; $p[] = $f['type']; }
        if (trim((string)($f['q'] ?? '')) !== '') { $w[] = 'subject_name LIKE ?'; $p[] = '%' . trim($f['q']) . '%'; }
        return db_all("SELECT * FROM rodo_consent_events" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY event_at DESC, id DESC LIMIT " . (int)$limit, $p);
    }

    /** Zgoda na wizerunek kursantów: [client_id => true|false|null]. Jedno zapytanie dla listy. */
    public static function imageMap(array $clientIds): array {
        self::migrate();
        $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        $out = array_fill_keys($ids, null);
        if (!$ids) return $out;
        $ph = implode(',', array_fill(0, count($ids), '?'));
        foreach (db_all("SELECT subject_id, granted FROM rodo_consent_events e WHERE subject_type = 'kursant' AND kind = 'wizerunek' AND subject_id IN ($ph)
                         AND id = (SELECT id FROM rodo_consent_events x WHERE x.subject_type = 'kursant' AND x.kind = 'wizerunek' AND x.subject_id = e.subject_id ORDER BY x.event_at DESC, x.id DESC LIMIT 1)", $ids) as $r)
            $out[(int)$r['subject_id']] = (int)$r['granted'] === 1;
        return $out;
    }

    /** Znaczek do list (ikona + tekst; kolor tylko wspiera). */
    public static function imageBadge(?bool $g): string {
        [$cls, $ico, $txt] = match ($g) {
            true  => ['text-bg-success', 'bi-camera', 'wizerunek: zgoda'],
            false => ['text-bg-danger', 'bi-camera-video-off', 'bez zgody na wizerunek'],
            null  => ['text-bg-light border', 'bi-question-circle', 'wizerunek: brak informacji'],
        };
        return '<span class="badge ' . $cls . '"><i class="bi ' . $ico . '" aria-hidden="true"></i> ' . $txt . '</span>';
    }
}
