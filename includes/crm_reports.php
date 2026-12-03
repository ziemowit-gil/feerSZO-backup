<?php
/**
 * includes/crm_reports.php — konstruktor raportów CRM (jak Salesforce Reports & Dashboards, w małej skali).
 *
 * Raport = źródło + grupowanie (1–2 wymiary) + miara + filtry (zakres dat, warunki „pole = wartość”).
 * Źródła, wymiary i miary są zamkniętą listą wyrażeń SQL (żadnego SQL od użytkownika),
 * a kontakty z ograniczonym dostępem odcina crm_accessible_group_ids().
 * Zapisane raporty (crm_reports) można udostępnić zespołowi i przypiąć do Pulpitu.
 */

declare(strict_types=1);

require_once __DIR__ . '/crm.php';

function crm_reports_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    crm_db()->exec("CREATE TABLE IF NOT EXISTS crm_reports (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL,
        config      TEXT NOT NULL,
        owner_id    INTEGER,
        shared      INTEGER NOT NULL DEFAULT 0,
        pinned      INTEGER NOT NULL DEFAULT 0,
        sort_order  INTEGER NOT NULL DEFAULT 0,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME
    )");
}

/** Miesiąc / rok / tydzień z kolumny daty (SQLite i MySQL). */
function _crm_rep_period(string $col, string $unit): string
{
    $mysql = crm_db()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $f = ['month' => ['%Y-%m', '%Y-%m'], 'year' => ['%Y', '%Y'], 'quarter' => null, 'week' => ['%Y-W%W', '%x-W%v'], 'day' => ['%Y-%m-%d', '%Y-%m-%d']][$unit] ?? null;
    if ($unit === 'quarter') {
        return $mysql ? "CONCAT(YEAR($col),'-Q',QUARTER($col))"
                      : "(strftime('%Y',$col) || '-Q' || ((CAST(strftime('%m',$col) AS INTEGER)+2)/3))";
    }
    return $mysql ? "DATE_FORMAT($col,'{$f[1]}')" : "strftime('{$f[0]}',$col)";
}

/**
 * Definicje źródeł. Wymiar: [etykieta, wyrażenie SQL, (opcjonalnie) mapa wartości → etykiet].
 * Miara: [etykieta, wyrażenie agregujące]. 'date' — kolumna do filtra zakresu i grupowania w czasie.
 */
function crm_report_sources(): array
{
    $ctype = array_map(fn($t) => $t['label'] ?? '', defined('CRM_CONTACT_TYPES') ? CRM_CONTACT_TYPES : []);
    return [
        'contacts' => [
            'label' => 'Kontakty', 'from' => 'crm_contacts t', 'where' => 't.crm_active=1 AND t.anonymized_at IS NULL',
            'contact' => 't.id', 'date' => 't.created_at', 'date_label' => 'Data dodania',
            'dims' => [
                'type'      => ['Typ', 't.type', $ctype],
                'status'    => ['Status', 't.status'],
                'source'    => ['Źródło', 't.source'],
                'woj'       => ['Województwo', 't.wojewodztwo'],
                'city'      => ['Miejscowość', 't.addr_city'],
                'category'  => ['Kategoria główna', 't.primary_category'],
                'owner'     => ['Opiekun', 't.owner_id', 'users'],
                'optout'    => ['Wypisany z maili', 'CASE WHEN t.email_opt_out=1 THEN \'tak\' ELSE \'nie\' END'],
                'has_email' => ['Ma e-mail', 'CASE WHEN COALESCE(t.email,\'\')<>\'\' THEN \'tak\' ELSE \'nie\' END'],
                'tag'       => ['Tag', '(SELECT tg.tag FROM crm_tags tg WHERE tg.contact_id=t.id ORDER BY tg.tag LIMIT 1)'],
            ],
            'metrics' => ['count' => ['Liczba kontaktów', 'COUNT(*)']],
        ],
        'donations' => [
            'label' => 'Wpłaty i darowizny', 'from' => 'donations t', 'where' => 't.deleted_at IS NULL',
            'contact' => 't.contact_id', 'date' => 't.donation_date', 'date_label' => 'Data wpłaty',
            'dims' => [
                'kind'    => ['Rodzaj', 't.kind'],
                'channel' => ['Kanał', 't.channel'],
                'purpose' => ['Cel', 't.purpose'],
                'thanked' => ['Podziękowano', 'CASE WHEN t.thanked_at IS NOT NULL THEN \'tak\' ELSE \'nie\' END'],
                'anon'    => ['Anonimowa', 'CASE WHEN t.is_anonymous=1 THEN \'tak\' ELSE \'nie\' END'],
            ],
            'metrics' => [
                'sum'    => ['Suma wpłat (zł)', 'SUM(t.amount)'],
                'count'  => ['Liczba wpłat', 'COUNT(*)'],
                'avg'    => ['Średnia wpłata (zł)', 'AVG(t.amount)'],
                'donors' => ['Liczba darczyńców', 'COUNT(DISTINCT COALESCE(CAST(t.contact_id AS TEXT), t.donor_name))'],
            ],
        ],
        'cases' => [
            'label' => 'Sprawy', 'from' => 'crm_cases t', 'where' => '1=1',
            'contact' => 't.contact_id', 'date' => 't.created_at', 'date_label' => 'Data założenia',
            'dims' => [
                'status'   => ['Status', 't.status'],
                'priority' => ['Priorytet', 't.priority'],
                'type'     => ['Typ sprawy', '(SELECT ty.name FROM crm_case_types ty WHERE ty.id=t.type_id)'],
                'owner'    => ['Prowadzący', 't.owner_id', 'users'],
                'open'     => ['Otwarta', 'CASE WHEN t.closed_at IS NULL THEN \'otwarta\' ELSE \'zamknięta\' END'],
            ],
            'metrics' => [
                'count'     => ['Liczba spraw', 'COUNT(*)'],
                'days_open' => ['Średni czas do zamknięcia (dni)', 'AVG(CASE WHEN t.closed_at IS NOT NULL THEN julianday(t.closed_at)-julianday(t.created_at) END)'],
            ],
        ],
        'opportunities' => [
            'label' => 'Szanse (lejek)', 'from' => 'crm_opportunities t', 'where' => 't.deleted_at IS NULL',
            'contact' => 't.contact_id', 'date' => 't.created_at', 'date_label' => 'Data utworzenia',
            'dims' => [
                'stage' => ['Etap', 't.stage'],
                'type'  => ['Rodzaj', 't.type'],
                'owner' => ['Opiekun', 't.owner_id', 'users'],
                'close' => ['Miesiąc zamknięcia', "substr(t.close_date,1,7)"],
            ],
            'metrics' => [
                'sum'      => ['Kwota (zł)', 'SUM(t.amount)'],
                'weighted' => ['Kwota ważona prawdopodobieństwem (zł)', 'SUM(t.amount*COALESCE(t.probability,0)/100.0)'],
                'count'    => ['Liczba szans', 'COUNT(*)'],
            ],
        ],
        'activities' => [
            'label' => 'Działania (telefony, spotkania, zadania)', 'from' => 'crm_activities t', 'where' => '1=1',
            'contact' => 't.contact_id', 'date' => 'COALESCE(t.completed_at, t.scheduled_at, t.created_at)', 'date_label' => 'Data działania',
            'dims' => [
                'type'    => ['Rodzaj', 't.type'],
                'status'  => ['Status', 't.status'],
                'outcome' => ['Wynik', 't.outcome'],
                'user'    => ['Wykonawca', 't.assigned_to', 'users'],
            ],
            'metrics' => [
                'count'   => ['Liczba działań', 'COUNT(*)'],
                'minutes' => ['Czas (min)', 'SUM(t.duration_min)'],
            ],
        ],
        'events' => [
            'label' => 'Zapisy na wydarzenia', 'from' => 'ev_registrations t JOIN ev_events e ON e.id=t.event_id', 'where' => '1=1',
            'contact' => 't.crm_contact_id', 'date' => 'e.start_at', 'date_label' => 'Data wydarzenia',
            'dims' => [
                'event'   => ['Wydarzenie', 'e.title'],
                'status'  => ['Status zapisu', 't.status'],
                'checkin' => ['Obecność', 'CASE WHEN t.checked_in_at IS NOT NULL THEN \'obecny\' ELSE \'nieobecny\' END'],
                'source'  => ['Źródło zapisu', 't.source'],
            ],
            'metrics' => [
                'count'    => ['Liczba zapisów', 'COUNT(*)'],
                'attended' => ['Obecni', 'SUM(CASE WHEN t.checked_in_at IS NOT NULL THEN 1 ELSE 0 END)'],
            ],
        ],
    ];
}

const CRM_REPORT_PERIODS = ['' => 'bez podziału w czasie', 'day' => 'dzień', 'week' => 'tydzień', 'month' => 'miesiąc', 'quarter' => 'kwartał', 'year' => 'rok'];
const CRM_REPORT_CHARTS  = ['bar' => 'słupkowy', 'table' => 'tylko tabela'];

/** Oczyszczona konfiguracja raportu (tylko znane klucze). */
function crm_report_normalize(array $in): array
{
    $src = crm_report_sources();
    $s   = isset($src[$in['source'] ?? '']) ? (string)$in['source'] : 'contacts';
    $d   = $src[$s];
    $dim = isset($d['dims'][$in['dim'] ?? '']) ? (string)$in['dim'] : '';
    $dim2 = isset($d['dims'][$in['dim2'] ?? '']) && ($in['dim2'] ?? '') !== $dim ? (string)$in['dim2'] : '';
    $filters = [];
    foreach ((array)($in['filters'] ?? []) as $f) {
        if (!is_array($f) || !isset($d['dims'][$f['dim'] ?? ''])) continue;
        $v = trim((string)($f['value'] ?? ''));
        if ($v === '') continue;
        $filters[] = ['dim' => (string)$f['dim'], 'op' => ($f['op'] ?? '') === 'ne' ? 'ne' : 'eq', 'value' => mb_substr($v, 0, 200)];
    }
    $date = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
    return [
        'source'  => $s,
        'dim'     => $dim,
        'dim2'    => $dim2,
        'period'  => array_key_exists($in['period'] ?? '', CRM_REPORT_PERIODS) ? (string)$in['period'] : '',
        'metric'  => isset($d['metrics'][$in['metric'] ?? '']) ? (string)$in['metric'] : (string)array_key_first($d['metrics']),
        'from'    => $date($in['from'] ?? ''),
        'to'      => $date($in['to'] ?? ''),
        'last_days' => max(0, min(3660, (int)($in['last_days'] ?? 0))),
        'filters' => $filters,
        'chart'   => array_key_exists($in['chart'] ?? '', CRM_REPORT_CHARTS) ? (string)$in['chart'] : 'bar',
        'sort'    => ($in['sort'] ?? '') === 'label' ? 'label' : 'value',
        'limit'   => max(1, min(500, (int)($in['limit'] ?? 50))),
    ];
}

/** Etykieta wartości wymiaru (np. id opiekuna → imię i nazwisko). */
function _crm_rep_label(array $dimDef, $v): string
{
    if ($v === null || $v === '') return '(brak)';
    $map = $dimDef[2] ?? null;
    if ($map === 'users') {
        static $u = [];
        if (!array_key_exists((int)$v, $u)) $u[(int)$v] = (string)(db_one("SELECT name FROM users WHERE id=?", [(int)$v])['name'] ?? ('#' . $v));
        return $u[(int)$v];
    }
    if (is_array($map) && !empty($map[$v])) return (string)$map[$v];
    return (string)$v;
}

/**
 * Uruchom raport.
 * @return array{cols:string[], rows:array<int,array{label:string,label2:string,value:float}>, total:float, metric_label:string, error:string}
 */
function crm_report_run(array $cfg): array
{
    $cfg = crm_report_normalize($cfg);
    $src = crm_report_sources()[$cfg['source']];
    $metricSql = $src['metrics'][$cfg['metric']][1];
    if (crm_db()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $metricSql = preg_replace('/julianday\(([^)]+)\)-julianday\(([^)]+)\)/', 'DATEDIFF($1,$2)', $metricSql);
    }
    $where = [$src['where']];
    $p = [];

    // Zakres dat
    $from = $cfg['last_days'] ? date('Y-m-d', strtotime('-' . $cfg['last_days'] . ' days')) : $cfg['from'];
    if ($from !== '')      { $where[] = "{$src['date']} >= ?"; $p[] = $from; }
    if ($cfg['to'] !== '') { $where[] = "{$src['date']} < ?";  $p[] = date('Y-m-d', strtotime($cfg['to'] . ' +1 day')); }

    // Filtry „pole = wartość”
    foreach ($cfg['filters'] as $f) {
        $expr = $src['dims'][$f['dim']][1];
        if ($f['value'] === '(brak)') { $where[] = $f['op'] === 'eq' ? "($expr IS NULL OR $expr='')" : "($expr IS NOT NULL AND $expr<>'')"; continue; }
        $where[] = "COALESCE(CAST($expr AS TEXT),'') " . ($f['op'] === 'eq' ? '=' : '<>') . ' ?';
        $p[] = $f['value'];
    }

    // Ograniczony dostęp do kartotek (grupy)
    $acc = crm_accessible_group_ids();
    if ($acc !== null) {
        $ids = $acc ? implode(',', array_map('intval', $acc)) : '0';
        $where[] = "({$src['contact']} IS NULL OR {$src['contact']} IN (SELECT contact_id FROM crm_group_members WHERE group_id IN ($ids)))";
    }

    $g1 = $cfg['period'] !== '' ? _crm_rep_period($src['date'], $cfg['period']) : ($cfg['dim'] !== '' ? $src['dims'][$cfg['dim']][1] : "'Razem'");
    $g2 = '';
    if ($cfg['period'] !== '' && $cfg['dim'] !== '') $g2 = $src['dims'][$cfg['dim']][1];
    elseif ($cfg['dim2'] !== '')                     $g2 = $src['dims'][$cfg['dim2']][1];

    $sel = "SELECT $g1 AS g1" . ($g2 ? ", $g2 AS g2" : ", '' AS g2") . ", $metricSql AS v FROM {$src['from']} WHERE " . implode(' AND ', $where)
         . " GROUP BY g1" . ($g2 ? ', g2' : '');
    try {
        $raw = crm_all($sel, $p);
    } catch (\Throwable $e) {
        return ['cols' => [], 'rows' => [], 'total' => 0.0, 'metric_label' => '', 'error' => 'Nie udało się policzyć raportu: ' . $e->getMessage()];
    }

    $d1 = $cfg['period'] !== '' ? null : ($cfg['dim'] !== '' ? $src['dims'][$cfg['dim']] : null);
    $d2 = $cfg['period'] !== '' && $cfg['dim'] !== '' ? $src['dims'][$cfg['dim']] : ($cfg['dim2'] !== '' ? $src['dims'][$cfg['dim2']] : null);
    $rows = [];
    $total = 0.0;
    foreach ($raw as $r) {
        $v = (float)($r['v'] ?? 0);
        $rows[] = [
            'label'  => $d1 ? _crm_rep_label($d1, $r['g1']) : (string)($r['g1'] ?? '(brak)'),
            'label2' => $d2 ? _crm_rep_label($d2, $r['g2']) : '',
            'value'  => $v,
        ];
        $total += $v;
    }
    if ($cfg['period'] !== '' || $cfg['sort'] === 'label') {
        usort($rows, fn($a, $b) => [$a['label'], $a['label2']] <=> [$b['label'], $b['label2']]);
    } else {
        usort($rows, fn($a, $b) => $b['value'] <=> $a['value']);
    }
    $rows = array_slice($rows, 0, $cfg['limit']);

    $cols = [$cfg['period'] !== '' ? 'Okres (' . CRM_REPORT_PERIODS[$cfg['period']] . ')' : ($d1[0] ?? '')];
    if ($d2) $cols[] = $d2[0];
    $cols[] = $src['metrics'][$cfg['metric']][0];
    $isAvg = str_starts_with($metricSql, 'AVG');
    return ['cols' => $cols, 'rows' => $rows, 'total' => $isAvg ? 0.0 : $total, 'metric_label' => $src['metrics'][$cfg['metric']][0], 'error' => ''];
}

/** Raporty widoczne dla bieżącego użytkownika (własne + udostępnione). */
function crm_reports_visible(bool $pinned_only = false): array
{
    crm_reports_migrate();
    $uid = (int)(current_user()['id'] ?? 0);
    return crm_all("SELECT * FROM crm_reports WHERE (owner_id=? OR shared=1)" . ($pinned_only ? " AND pinned=1" : '') . " ORDER BY sort_order, name", [$uid]);
}

function crm_report_get(int $id): ?array
{
    crm_reports_migrate();
    $r = crm_one("SELECT * FROM crm_reports WHERE id=?", [$id]);
    if (!$r) return null;
    $uid = (int)(current_user()['id'] ?? 0);
    if ((int)$r['owner_id'] !== $uid && !(int)$r['shared'] && !is_admin()) return null;
    $r['cfg'] = crm_report_normalize(json_decode((string)$r['config'], true) ?: []);
    $r['mine'] = (int)$r['owner_id'] === $uid || is_admin();
    return $r;
}

function crm_report_fmt(float $v, string $metric_label): string
{
    $money = str_contains($metric_label, 'zł');
    $int = abs($v - round($v)) < 0.0001 && !$money;
    return number_format($v, $int ? 0 : ($money ? 2 : 1), ',', ' ');
}

/** Prosty wykres słupkowy w HTML (bez bibliotek; czytelny dla czytnika ekranu przez tabelę obok). */
function crm_report_bars_html(array $res, int $max_rows = 15): string
{
    $rows = array_slice($res['rows'], 0, $max_rows);
    if (!$rows) return '';
    $max = max(array_map(fn($r) => abs($r['value']), $rows)) ?: 1;
    $h = '<div class="crm-rep-bars" aria-hidden="true">';
    foreach ($rows as $r) {
        $w = max(1, (int)round(abs($r['value']) * 100 / $max));
        $lab = $r['label'] . ($r['label2'] !== '' ? ' · ' . $r['label2'] : '');
        $h .= '<div class="d-flex align-items-center gap-2 mb-1" style="font-size:.8rem">'
            . '<span class="text-truncate" style="width:38%" title="' . h($lab) . '">' . h($lab) . '</span>'
            . '<span class="flex-grow-1"><span class="d-block rounded" style="height:.9rem;width:' . $w . '%;background:#1E6DFF"></span></span>'
            . '<span class="text-end fw-semibold" style="min-width:5.5rem">' . h(crm_report_fmt($r['value'], $res['metric_label'])) . '</span></div>';
    }
    return $h . '</div>';
}
