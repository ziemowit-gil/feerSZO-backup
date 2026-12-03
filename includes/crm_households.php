<?php
/**
 * includes/crm_households.php — gospodarstwa domowe i grupy adresowe.
 *
 * Gospodarstwo łączy kartoteki, do których piszemy jak do jednego adresata:
 * małżonków, rodzinę pod jednym adresem, wspólników jednej działalności.
 * Dzięki temu wysyłka masowa i podziękowania mogą iść raz na gospodarstwo,
 * a nie osobno do męża i żony z tej samej darowizny.
 *
 * Kartoteka należy do najwyżej jednego gospodarstwa (crm_contacts.household_id).
 * Podpowiedzi tworzymy z powiązań „rodzina”/„partner” (crm_relations) oraz z osób
 * o tym samym nazwisku pod tym samym adresem — zawsze do zatwierdzenia przez człowieka.
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';

const CRM_HOUSEHOLD_KINDS = [
    'dom'      => ['label' => 'Gospodarstwo domowe', 'icon' => 'bi-house-heart'],
    'wspolnicy'=> ['label' => 'Wspólnicy / partnerzy biznesowi', 'icon' => 'bi-briefcase'],
];

function crm_households_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    crm_migrate();
    $pdo = crm_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_households (
        id                 INTEGER PRIMARY KEY AUTOINCREMENT,
        name               TEXT    NOT NULL,
        kind               TEXT    NOT NULL DEFAULT 'dom',
        salutation         TEXT,
        address            TEXT,
        primary_contact_id INTEGER REFERENCES crm_contacts(id) ON DELETE SET NULL,
        notes              TEXT,
        created_by         INTEGER,
        created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at         DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    try { $pdo->exec("ALTER TABLE crm_contacts ADD COLUMN household_id INTEGER"); } catch (\Throwable $e) {}
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_contacts_household ON crm_contacts(household_id)");
}

function crm_household_get(int $id): ?array
{
    crm_households_migrate();
    $h = crm_one("SELECT * FROM crm_households WHERE id=?", [$id]);
    if ($h) $h['members'] = crm_household_members($id);
    return $h;
}

function crm_household_members(int $id): array
{
    return crm_all("SELECT id, imie_nazwisko, email, telefon, type FROM crm_contacts
                     WHERE household_id=? AND crm_active=1 ORDER BY imie_nazwisko", [$id]);
}

function crm_household_for_contact(int $contact_id): ?array
{
    crm_households_migrate();
    $r = crm_one("SELECT household_id FROM crm_contacts WHERE id=?", [$contact_id]);
    return !empty($r['household_id']) ? crm_household_get((int)$r['household_id']) : null;
}

/** Lista gospodarstw z liczbą członków. */
function crm_households_list(string $q = ''): array
{
    crm_households_migrate();
    $p = [];
    $w = '';
    if ($q !== '') { $w = "WHERE h.name LIKE ?"; $p[] = '%' . $q . '%'; }
    return crm_all("SELECT h.*, (SELECT COUNT(*) FROM crm_contacts c WHERE c.household_id=h.id AND c.crm_active=1) AS member_count
                      FROM crm_households h {$w} ORDER BY h.name", $p);
}

/**
 * Utwórz gospodarstwo z kartotek. Kartoteki z innego gospodarstwa są przenoszone,
 * a puste po przeniesieniu gospodarstwa — usuwane.
 */
function crm_household_create(string $name, array $contact_ids, string $kind = 'dom', string $salutation = ''): int
{
    crm_households_migrate();
    $ids = array_values(array_unique(array_filter(array_map('intval', $contact_ids))));
    if (count($ids) < 1 || trim($name) === '') return 0;
    $addr = crm_one("SELECT adres FROM crm_contacts WHERE id=?", [$ids[0]])['adres'] ?? null;
    $hid = crm_insert('crm_households', [
        'name'               => mb_substr(trim($name), 0, 150),
        'kind'               => array_key_exists($kind, CRM_HOUSEHOLD_KINDS) ? $kind : 'dom',
        'salutation'         => mb_substr(trim($salutation), 0, 150) ?: null,
        'address'            => $addr,
        'primary_contact_id' => $ids[0],
        'created_by'         => (int)(current_user()['id'] ?? 0) ?: null,
        'created_at'         => date('Y-m-d H:i:s'),
        'updated_at'         => date('Y-m-d H:i:s'),
    ]);
    foreach ($ids as $cid) crm_household_add_member($hid, $cid);
    return $hid;
}

function crm_household_add_member(int $hid, int $contact_id): void
{
    crm_households_migrate();
    $old = (int)(crm_one("SELECT household_id FROM crm_contacts WHERE id=?", [$contact_id])['household_id'] ?? 0);
    crm_db()->prepare("UPDATE crm_contacts SET household_id=? WHERE id=?")->execute([$hid, $contact_id]);
    if ($old && $old !== $hid) crm_household_cleanup($old);
}

function crm_household_remove_member(int $contact_id): void
{
    crm_households_migrate();
    $old = (int)(crm_one("SELECT household_id FROM crm_contacts WHERE id=?", [$contact_id])['household_id'] ?? 0);
    crm_db()->prepare("UPDATE crm_contacts SET household_id=NULL WHERE id=?")->execute([$contact_id]);
    if ($old) crm_household_cleanup($old);
}

/** Puste gospodarstwo znika; osoba główna spoza członków jest zastępowana pierwszym członkiem. */
function crm_household_cleanup(int $hid): void
{
    $m = crm_all("SELECT id FROM crm_contacts WHERE household_id=? ORDER BY id", [$hid]);
    if (!$m) { crm_db()->prepare("DELETE FROM crm_households WHERE id=?")->execute([$hid]); return; }
    $h = crm_one("SELECT primary_contact_id FROM crm_households WHERE id=?", [$hid]);
    $ids = array_map(fn($r) => (int)$r['id'], $m);
    if (!in_array((int)($h['primary_contact_id'] ?? 0), $ids, true)) {
        crm_update('crm_households', ['primary_contact_id' => $ids[0]], $hid);
    }
}

function crm_household_delete(int $hid): void
{
    crm_households_migrate();
    crm_db()->prepare("UPDATE crm_contacts SET household_id=NULL WHERE household_id=?")->execute([$hid]);
    crm_db()->prepare("DELETE FROM crm_households WHERE id=?")->execute([$hid]);
}

/** Nazwisko z „Imię Nazwisko” (ostatni człon). */
function crm_household_surname(string $full): string
{
    $parts = preg_split('/\s+/u', trim($full)) ?: [];
    return (string)end($parts);
}

/** Propozycja nazwy: „Kowalscy” dla wspólnego nazwiska, inaczej nazwiska po „i”. */
function crm_household_suggest_name(array $names): string
{
    $sur  = array_values(array_unique(array_map('crm_household_surname', $names)));
    // Kowalski + Kowalska → „Kowalscy”; Nowak → „Nowakowie”
    $stem = array_values(array_unique(array_map(fn($x) => preg_replace('/(sk|ck|dzk)(i|a)$/u', '$1', $x) ?? $x, $sur)));
    if (count($stem) === 1) {
        $st = $stem[0];
        if (preg_match('/(sk|ck|dzk)$/u', $st)) return mb_substr($st, 0, -1) . 'cy';
        return count($sur) === 1 && !preg_match('/a$/u', $st) ? $st . 'owie' : 'Gospodarstwo: ' . $sur[0];
    }
    return implode(' i ', array_slice($sur, 0, 3));
}

/**
 * Podpowiedzi gospodarstw dla kartotek bez gospodarstwa.
 * @return array<int, array{ids:int[], names:string[], reason:string, name:string}>
 */
function crm_household_suggestions(int $limit = 50): array
{
    crm_households_migrate();
    $free = [];
    foreach (crm_all("SELECT id, imie_nazwisko, adres, nazwisko FROM crm_contacts
                       WHERE crm_active=1 AND household_id IS NULL AND type='osoba'") as $r) {
        $free[(int)$r['id']] = $r;
    }
    if (!$free) return [];

    // 1) Spójne składowe powiązań rodzina/partner
    $adj = [];
    foreach (crm_all("SELECT contact_a_id AS a, contact_b_id AS b FROM crm_relations WHERE relation_type IN ('rodzina','partner')") as $e) {
        $a = (int)$e['a']; $b = (int)$e['b'];
        if (!isset($free[$a], $free[$b])) continue;
        $adj[$a][] = $b; $adj[$b][] = $a;
    }
    $seen = []; $out = [];
    foreach (array_keys($adj) as $start) {
        if (isset($seen[$start])) continue;
        $stack = [$start]; $comp = [];
        while ($stack) {
            $n = array_pop($stack);
            if (isset($seen[$n])) continue;
            $seen[$n] = true; $comp[] = $n;
            foreach ($adj[$n] ?? [] as $m) if (!isset($seen[$m])) $stack[] = $m;
        }
        if (count($comp) >= 2) {
            sort($comp);
            $names = array_map(fn($i) => (string)$free[$i]['imie_nazwisko'], $comp);
            $out[] = ['ids' => $comp, 'names' => $names, 'reason' => 'powiązanie „rodzina” lub „partner”', 'name' => crm_household_suggest_name($names)];
        }
    }

    // 2) To samo nazwisko pod tym samym adresem
    $norm = fn(string $s) => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s, 'UTF-8')) ?? '');
    $buckets = [];
    foreach ($free as $id => $r) {
        if (isset($seen[$id]) || trim((string)$r['adres']) === '') continue;
        $sur = $norm((string)($r['nazwisko'] ?: crm_household_surname((string)$r['imie_nazwisko'])));
        // „Kowalski” i „Kowalska” → wspólny rdzeń bez końcówki -i/-a
        $sur = preg_replace('/(ski|ska|cki|cka|dzki|dzka)$/u', 'sk', $sur) ?? $sur;
        if ($sur === '') continue;
        $buckets[$sur . '|' . $norm((string)$r['adres'])][] = $id;
    }
    foreach ($buckets as $ids) {
        if (count($ids) < 2) continue;
        sort($ids);
        $names = array_map(fn($i) => (string)$free[$i]['imie_nazwisko'], $ids);
        $out[] = ['ids' => $ids, 'names' => $names, 'reason' => 'to samo nazwisko i adres', 'name' => crm_household_suggest_name($names)];
    }

    if (function_exists('crm_accessible_group_ids') && crm_accessible_group_ids() !== null) {
        $out = array_values(array_filter($out, fn($s) => !array_filter($s['ids'], fn($i) => !crm_can_access_contact($i))));
    }
    return array_slice($out, 0, $limit);
}

/**
 * Jeden adresat na gospodarstwo: z listy kartotek zostawia osobę główną
 * gospodarstwa (gdy jest na liście) albo pierwszą z listy.
 *
 * @return array{0:int[],1:int} [odbiorcy, liczba pominiętych]
 */
function crm_household_collapse(array $contact_ids): array
{
    crm_households_migrate();
    $ids = array_values(array_unique(array_filter(array_map('intval', $contact_ids))));
    if (!$ids) return [[], 0];
    $hh = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (crm_all("SELECT c.id, c.household_id, h.primary_contact_id FROM crm_contacts c
                     LEFT JOIN crm_households h ON h.id=c.household_id WHERE c.id IN ($in)", $chunk) as $r) {
            $hh[(int)$r['id']] = [(int)$r['household_id'], (int)$r['primary_contact_id']];
        }
    }
    $set = array_flip($ids);
    $keep = []; $taken = [];
    foreach ($ids as $id) {
        [$hid, $prim] = $hh[$id] ?? [0, 0];
        if (!$hid) { $keep[] = $id; continue; }
        if (isset($taken[$hid])) continue;
        $pick = ($prim && isset($set[$prim])) ? $prim : $id;
        $taken[$hid] = true;
        $keep[] = $pick;
    }
    $keep = array_values(array_unique($keep));
    return [$keep, count($ids) - count($keep)];
}
