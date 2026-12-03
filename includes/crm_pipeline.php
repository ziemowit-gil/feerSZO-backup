<?php
/**
 * includes/crm_pipeline.php — lejek szans: granty, sponsorzy, więksi darczyńcy, oferty.
 *
 * Szansa to „pieniądze, które mogą przyjść”: kwota, etap, prawdopodobieństwo
 * i spodziewana data. Z tego liczymy prognozę ważoną (kwota × prawdopodobieństwo)
 * na miesiące. Oferty (crm_offers) mają własny obieg i dokument — szansę można
 * z ofertą powiązać, ale nie zastępuje jej.
 *
 * Uprawnienia: obszar „offers” (Oferty), żeby skonfigurowane role nie straciły
 * dostępu przez nowy obszar bez wpisu.
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';

const CRM_PIPELINE_TYPES = [
    'grant'     => ['label' => 'Grant / konkurs',   'icon' => 'bi-award'],
    'sponsor'   => ['label' => 'Sponsor / partner', 'icon' => 'bi-building'],
    'darczynca' => ['label' => 'Większy darczyńca', 'icon' => 'bi-gift'],
    'oferta'    => ['label' => 'Oferta / usługa',   'icon' => 'bi-briefcase'],
    'inne'      => ['label' => 'Inne',              'icon' => 'bi-three-dots'],
];

/** Etapy w kolejności lejka; prob = domyślne prawdopodobieństwo w %. */
function crm_pipeline_stages(): array
{
    $default = [
        'rozpoznanie' => ['label' => 'Rozpoznanie',      'prob' => 10,  'closed' => false, 'color' => '#64748B'],
        'kontakt'     => ['label' => 'Pierwszy kontakt', 'prob' => 25,  'closed' => false, 'color' => '#0176D3'],
        'wniosek'     => ['label' => 'Wniosek / propozycja', 'prob' => 50, 'closed' => false, 'color' => '#7C3AED'],
        'negocjacje'  => ['label' => 'Ocena / negocjacje', 'prob' => 75, 'closed' => false, 'color' => '#B45309'],
        'wygrana'     => ['label' => 'Pozyskane',        'prob' => 100, 'closed' => true,  'color' => '#15803D'],
        'przegrana'   => ['label' => 'Utracone',         'prob' => 0,   'closed' => true,  'color' => '#B91C1C'],
    ];
    // Własne nazwy etapów (bez zmiany kluczy) z ustawień CRM: JSON {klucz:{label,prob}}
    $custom = json_decode(crm_setting('pipeline_stages') ?: '[]', true);
    if (is_array($custom)) {
        foreach ($custom as $k => $v) {
            if (!isset($default[$k]) || !is_array($v)) continue;
            if (!empty($v['label'])) $default[$k]['label'] = mb_substr((string)$v['label'], 0, 40);
            if (isset($v['prob']) && !$default[$k]['closed']) $default[$k]['prob'] = max(0, min(100, (int)$v['prob']));
        }
    }
    return $default;
}

function crm_pipeline_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    crm_migrate();
    $pdo = crm_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_opportunities (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        title        TEXT    NOT NULL,
        contact_id   INTEGER REFERENCES crm_contacts(id) ON DELETE SET NULL,
        type         TEXT    NOT NULL DEFAULT 'inne',
        stage        TEXT    NOT NULL DEFAULT 'rozpoznanie',
        amount       REAL    NOT NULL DEFAULT 0,
        probability  INTEGER NOT NULL DEFAULT 10,
        close_date   DATE,
        owner_id     INTEGER REFERENCES users(id) ON DELETE SET NULL,
        offer_id     INTEGER,
        next_step    TEXT,
        notes        TEXT,
        lost_reason  TEXT,
        sort_order   INTEGER NOT NULL DEFAULT 0,
        closed_at    DATETIME,
        created_by   INTEGER REFERENCES users(id) ON DELETE SET NULL,
        created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
        deleted_at   DATETIME
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_opp_stage   ON crm_opportunities(stage)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_crm_opp_contact ON crm_opportunities(contact_id)");
    // Historia etapów — skąd i kiedy szansa przeszła (do raportów skuteczności)
    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_opportunity_log (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        opportunity_id INTEGER NOT NULL REFERENCES crm_opportunities(id) ON DELETE CASCADE,
        from_stage     TEXT,
        to_stage       TEXT NOT NULL,
        user_id        INTEGER,
        created_at     DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
}

function crm_opportunity_get(int $id): ?array
{
    crm_pipeline_migrate();
    return crm_one(
        "SELECT o.*, c.imie_nazwisko AS contact_name, u.name AS owner_name
           FROM crm_opportunities o
      LEFT JOIN crm_contacts c ON c.id = o.contact_id
      LEFT JOIN users u ON u.id = o.owner_id
          WHERE o.id = ? AND o.deleted_at IS NULL", [$id]);
}

/** Lista szans z filtrami: type, owner_id, contact_id, q, open_only. */
function crm_opportunities(array $f = []): array
{
    crm_pipeline_migrate();
    $w = ['o.deleted_at IS NULL'];
    $p = [];
    if (!empty($f['type']))       { $w[] = 'o.type = ?';       $p[] = (string)$f['type']; }
    if (!empty($f['owner_id']))   { $w[] = 'o.owner_id = ?';   $p[] = (int)$f['owner_id']; }
    if (!empty($f['contact_id'])) { $w[] = 'o.contact_id = ?'; $p[] = (int)$f['contact_id']; }
    if (!empty($f['q'])) {
        $w[] = '(o.title LIKE ? OR c.imie_nazwisko LIKE ?)';
        $p[] = '%' . $f['q'] . '%'; $p[] = '%' . $f['q'] . '%';
    }
    // Zamknięte starsze niż 90 dni nie zaśmiecają tablicy
    if (empty($f['all_closed'])) {
        $w[] = "(o.closed_at IS NULL OR o.closed_at >= ?)";
        $p[] = date('Y-m-d', strtotime('-90 days'));
    }
    $rows = crm_all(
        "SELECT o.*, c.imie_nazwisko AS contact_name, u.name AS owner_name
           FROM crm_opportunities o
      LEFT JOIN crm_contacts c ON c.id = o.contact_id
      LEFT JOIN users u ON u.id = o.owner_id
          WHERE " . implode(' AND ', $w) . "
       ORDER BY o.sort_order, o.close_date IS NULL, o.close_date, o.id DESC", $p);
    if (function_exists('crm_accessible_group_ids') && crm_accessible_group_ids() !== null) {
        $rows = array_values(array_filter($rows, fn($r) => empty($r['contact_id']) || crm_can_access_contact((int)$r['contact_id'])));
    }
    return $rows;
}

function crm_opportunity_save(array $in, int $id = 0): int
{
    crm_pipeline_migrate();
    $stages = crm_pipeline_stages();
    $stage  = array_key_exists($in['stage'] ?? '', $stages) ? (string)$in['stage'] : 'rozpoznanie';
    $amount = (float)str_replace([' ', ','], ['', '.'], (string)($in['amount'] ?? '0'));
    $prob   = ($in['probability'] ?? '') === '' ? $stages[$stage]['prob'] : max(0, min(100, (int)$in['probability']));
    if ($stages[$stage]['closed']) $prob = $stages[$stage]['prob'];
    $data = [
        'title'       => mb_substr(trim((string)($in['title'] ?? '')), 0, 200),
        'contact_id'  => (int)($in['contact_id'] ?? 0) ?: null,
        'type'        => array_key_exists($in['type'] ?? '', CRM_PIPELINE_TYPES) ? (string)$in['type'] : 'inne',
        'stage'       => $stage,
        'amount'      => max(0, $amount),
        'probability' => $prob,
        'close_date'  => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['close_date'] ?? '')) ? $in['close_date'] : null,
        'owner_id'    => (int)($in['owner_id'] ?? 0) ?: null,
        'offer_id'    => (int)($in['offer_id'] ?? 0) ?: null,
        'next_step'   => mb_substr(trim((string)($in['next_step'] ?? '')), 0, 300) ?: null,
        'notes'       => trim((string)($in['notes'] ?? '')) ?: null,
        'lost_reason' => $stage === 'przegrana' ? (mb_substr(trim((string)($in['lost_reason'] ?? '')), 0, 300) ?: null) : null,
        'updated_at'  => date('Y-m-d H:i:s'),
    ];
    $uid = (int)(current_user()['id'] ?? 0) ?: null;
    if ($id) {
        $old = crm_opportunity_get($id);
        if (!$old) return 0;
        $data['closed_at'] = $stages[$stage]['closed'] ? ($old['closed_at'] ?: date('Y-m-d H:i:s')) : null;
        crm_update('crm_opportunities', $data, $id);
        if ($old['stage'] !== $stage) crm_insert('crm_opportunity_log', ['opportunity_id' => $id, 'from_stage' => $old['stage'], 'to_stage' => $stage, 'user_id' => $uid]);
        return $id;
    }
    $data['closed_at']  = $stages[$stage]['closed'] ? date('Y-m-d H:i:s') : null;
    $data['created_by'] = $uid;
    $data['created_at'] = date('Y-m-d H:i:s');
    $new = crm_insert('crm_opportunities', $data);
    crm_insert('crm_opportunity_log', ['opportunity_id' => $new, 'from_stage' => null, 'to_stage' => $stage, 'user_id' => $uid]);
    return $new;
}

/** Przeniesienie na inny etap (przeciągnięcie na tablicy). Prawdopodobieństwo bierze domyślne etapu. */
function crm_opportunity_move(int $id, string $stage, ?int $position = null): bool
{
    $o = crm_opportunity_get($id);
    $stages = crm_pipeline_stages();
    if (!$o || !isset($stages[$stage])) return false;
    $in = $o;
    $in['stage'] = $stage;
    $in['probability'] = $o['stage'] === $stage ? $o['probability'] : $stages[$stage]['prob'];
    crm_opportunity_save($in, $id);
    if ($position !== null) crm_update('crm_opportunities', ['sort_order' => $position], $id);
    return true;
}

function crm_opportunity_delete(int $id): void
{
    crm_pipeline_migrate();
    crm_update('crm_opportunities', ['deleted_at' => date('Y-m-d H:i:s')], $id);
}

/**
 * Prognoza: otwarte szanse ważone prawdopodobieństwem, po miesiącach spodziewanej daty.
 * Bez daty → „bez terminu”. Do tego pozyskane w tym roku.
 */
function crm_pipeline_forecast(array $rows, int $months = 6): array
{
    $stages = crm_pipeline_stages();
    $out = ['months' => [], 'no_date' => ['amount' => 0.0, 'weighted' => 0.0], 'overdue' => ['amount' => 0.0, 'weighted' => 0.0],
            'open_amount' => 0.0, 'open_weighted' => 0.0, 'won_year' => 0.0, 'lost_year' => 0.0];
    $start = date('Y-m');
    for ($i = 0; $i < $months; $i++) {
        $k = date('Y-m', strtotime("first day of +{$i} month"));
        $out['months'][$k] = ['amount' => 0.0, 'weighted' => 0.0];
    }
    foreach ($rows as $r) {
        $amt = (float)$r['amount'];
        $st  = $stages[$r['stage']] ?? null;
        if (!$st) continue;
        if ($st['closed']) {
            if (substr((string)$r['closed_at'], 0, 4) === date('Y')) {
                if ($r['stage'] === 'wygrana') $out['won_year'] += $amt; else $out['lost_year'] += $amt;
            }
            continue;
        }
        $w = $amt * (int)$r['probability'] / 100;
        $out['open_amount'] += $amt;
        $out['open_weighted'] += $w;
        $m = $r['close_date'] ? substr((string)$r['close_date'], 0, 7) : null;
        if ($m === null)                    $bucket = &$out['no_date'];
        elseif ($m < $start)                $bucket = &$out['overdue'];
        elseif (isset($out['months'][$m]))  $bucket = &$out['months'][$m];
        else { unset($bucket); continue; }
        $bucket['amount'] += $amt;
        $bucket['weighted'] += $w;
        unset($bucket);
    }
    return $out;
}
