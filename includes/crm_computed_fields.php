<?php
/**
 * includes/crm_computed_fields.php — pola podsumowujące (rollup) i wyliczane (formuła) na kartotece kontaktu.
 *
 * Dwa nowe typy pól własnych (crm_contact_field_defs.field_type), konfiguracja w options (JSON):
 *   rollup  {source, agg, field, status, days} — np. suma darowizn z ostatnich 365 dni, liczba otwartych spraw,
 *           data ostatniej komunikacji; liczone na bieżąco z powiązanych rekordów kontaktu.
 *   formula {expr, format} — wyrażenie z innymi polami w nawiasach kwadratowych, np.
 *           [Suma darowizn] / 12, ROUND([Wartość ofert] * 0.23, 2), DNI_OD([Ostatnia komunikacja]),
 *           JEZELI([Liczba spraw] > 3; 1; 0). Bez eval: własny parser (liczby, + - * / ( ), porównania, funkcje).
 * Pól wyliczanych nie edytuje się w formularzu kontaktu; pokazują się w „Dodatkowych informacjach”.
 */

const CRM_FIELD_COMPUTED = ['rollup', 'formula'];

/** Źródła podsumowań: [etykieta, tabela, kolumna daty, kolumna statusu|null, pola liczbowe [kolumna => etykieta], warunek bazowy]. */
const CRM_ROLLUP_SOURCES = [
    'donations' => ['Darowizny', 'donations', 'donation_date', 'kind', ['amount' => 'Kwota'], ''],
    'offers'    => ['Oferty', 'crm_offers', 'created_at', 'status', ['total_net' => 'Wartość netto', 'total_gross' => 'Wartość brutto'], ''],
    'cases'     => ['Sprawy', 'crm_cases', 'created_at', 'status', [], ''],
    'comms'     => ['Komunikacja', 'crm_communications', 'sent_at', 'channel', [], ''],
    'notes'     => ['Notatki', 'crm_notes', 'created_at', null, [], ''],
    'tasks'     => ['Zadania CRM', 'crm_tasks', 'created_at', 'status', [], ''],
    'activities'=> ['Działania', 'crm_activities', 'created_at', 'status', [], ''],
    'groups'    => ['Grupy', 'crm_group_members', 'added_at', null, [], ''],
];
const CRM_ROLLUP_AGGS = [
    'count' => 'Liczba', 'sum' => 'Suma', 'avg' => 'Średnia', 'min' => 'Najmniejsza', 'max' => 'Największa',
    'last'  => 'Data ostatniego', 'first' => 'Data pierwszego',
];

function crm_field_is_computed(array $fd): bool { return in_array($fd['field_type'] ?? '', CRM_FIELD_COMPUTED, true); }
function crm_field_cfg(array $fd): array { $c = json_decode((string)($fd['options'] ?? ''), true); return is_array($c) ? $c : []; }

/** Wartość podsumowania dla kontaktu (liczba, data 'Y-m-d' albo null). */
function crm_rollup_value(array $cfg, int $contact_id): float|string|null {
    $src = CRM_ROLLUP_SOURCES[$cfg['source'] ?? ''] ?? null;
    if (!$src) return null;
    [, $table, $dcol, $scol, $nums] = $src;
    $agg = isset(CRM_ROLLUP_AGGS[$cfg['agg'] ?? '']) ? $cfg['agg'] : 'count';
    $where = ['contact_id = ?']; $p = [$contact_id];
    if ($table === 'donations') $where[] = "COALESCE(deleted_at, '') = ''";
    if ($scol && trim((string)($cfg['status'] ?? '')) !== '') {
        $vals = array_values(array_filter(array_map('trim', explode(',', (string)$cfg['status']))));
        $neg = str_starts_with($vals[0] ?? '', '!');
        if ($neg) $vals[0] = substr($vals[0], 1);
        $where[] = "$scol " . ($neg ? 'NOT ' : '') . 'IN (' . implode(',', array_fill(0, count($vals), '?')) . ')';
        array_push($p, ...$vals);
    }
    if ((int)($cfg['days'] ?? 0) > 0) { $where[] = "$dcol >= ?"; $p[] = date('Y-m-d', strtotime('-' . (int)$cfg['days'] . ' days')); }
    $col = isset($nums[$cfg['field'] ?? '']) ? $cfg['field'] : null;
    $expr = match ($agg) {
        'count' => 'COUNT(*)',
        'last'  => "MAX($dcol)", 'first' => "MIN($dcol)",
        default => $col ? strtoupper($agg) . "($col)" : 'COUNT(*)',
    };
    try {
        $r = db_one("SELECT $expr AS v FROM $table WHERE " . implode(' AND ', $where), $p);
    } catch (\Throwable $e) { return null; } // tabela modułu może nie istnieć (np. brak modułu darowizn)
    $v = $r['v'] ?? null;
    if (in_array($agg, ['last', 'first'], true)) return $v ? substr((string)$v, 0, 10) : null;
    return $v === null ? ($agg === 'count' || $agg === 'sum' ? 0.0 : null) : (float)$v;
}

// ── Formuły ──────────────────────────────────────────────────────────────────

/** Tokenizer: liczby, [pole], "tekst", nazwy funkcji, operatory. */
function crm_formula_tokens(string $s): array {
    $t = []; $i = 0; $n = strlen($s);
    while ($i < $n) {
        $c = $s[$i];
        if (ctype_space($c)) { $i++; continue; }
        if (ctype_digit($c) || ($c === '.' && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
            $j = $i; while ($j < $n && (ctype_digit($s[$j]) || $s[$j] === '.')) $j++;
            $t[] = ['num', (float)substr($s, $i, $j - $i)]; $i = $j; continue;
        }
        if ($c === '[') { $j = strpos($s, ']', $i); if ($j === false) throw new \RuntimeException('Brak zamykającego „]”.');
            $t[] = ['ref', trim(substr($s, $i + 1, $j - $i - 1))]; $i = $j + 1; continue; }
        if ($c === '"') { $j = strpos($s, '"', $i + 1); if ($j === false) throw new \RuntimeException('Brak zamykającego cudzysłowu.');
            $t[] = ['str', substr($s, $i + 1, $j - $i - 1)]; $i = $j + 1; continue; }
        if (preg_match('/\G[A-Za-zĄĆĘŁŃÓŚŹŻąćęłńóśźż_]+/u', $s, $m, 0, $i)) { $t[] = ['fn', mb_strtoupper($m[0])]; $i += strlen($m[0]); continue; }
        foreach (['>=', '<=', '!=', '<>'] as $op2) if (substr($s, $i, 2) === $op2) { $t[] = ['op', $op2 === '<>' ? '!=' : $op2]; $i += 2; continue 2; }
        if (strpos('+-*/()<>=;,', $c) !== false) { $t[] = ['op', $c === ',' ? ';' : $c]; $i++; continue; }
        throw new \RuntimeException('Nieznany znak „' . $c . '”.');
    }
    return $t;
}

/**
 * Liczy formułę. $vars: nazwa pola (małymi literami) => wartość. Daty ('Y-m-d') w działaniach
 * traktujemy jako liczbę dni od 1970 — różnica dwóch dat daje liczbę dni.
 */
function crm_formula_eval(string $expr, array $vars): float|string|null {
    $tok = crm_formula_tokens($expr); $pos = 0;
    $peek = function () use (&$tok, &$pos) { return $tok[$pos] ?? null; };
    $eat = function (?string $op = null) use (&$tok, &$pos) {
        $x = $tok[$pos] ?? null;
        if ($op !== null && ($x === null || $x[0] !== 'op' || $x[1] !== $op)) throw new \RuntimeException('Oczekiwano „' . $op . '”.');
        $pos++; return $x;
    };
    $num = function ($v): float {
        if ($v === null || $v === '') return 0.0;
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) return floor(strtotime(substr($v, 0, 10) . ' 00:00:00 UTC') / 86400);
        return is_numeric($v) ? (float)$v : 0.0;
    };
    $cmp = null; $add = null; $mul = null; $unary = null; $prim = null;
    $cmp = function () use (&$add, &$peek, &$eat, &$num) {
        $a = $add();
        $x = $peek();
        if ($x && $x[0] === 'op' && in_array($x[1], ['>', '<', '>=', '<=', '=', '!='], true)) {
            $eat(); $b = $add();
            $sa = is_string($a) && !preg_match('/^\d{4}-/', $a); $sb = is_string($b) && !preg_match('/^\d{4}-/', $b);
            [$l, $r] = ($sa || $sb) ? [mb_strtolower((string)$a), mb_strtolower((string)$b)] : [$num($a), $num($b)];
            return (float)match ($x[1]) { '>' => $l > $r, '<' => $l < $r, '>=' => $l >= $r, '<=' => $l <= $r, '=' => $l == $r, '!=' => $l != $r };
        }
        return $a;
    };
    $add = function () use (&$mul, &$peek, &$eat, &$num) {
        $a = $mul();
        while (($x = $peek()) && $x[0] === 'op' && in_array($x[1], ['+', '-'], true)) {
            $eat(); $b = $mul(); $a = $x[1] === '+' ? $num($a) + $num($b) : $num($a) - $num($b);
        }
        return $a;
    };
    $mul = function () use (&$unary, &$peek, &$eat, &$num) {
        $a = $unary();
        while (($x = $peek()) && $x[0] === 'op' && in_array($x[1], ['*', '/'], true)) {
            $eat(); $b = $unary();
            if ($x[1] === '*') $a = $num($a) * $num($b);
            else { $d = $num($b); $a = $d == 0.0 ? null : $num($a) / $d; if ($a === null) return null; }
        }
        return $a;
    };
    $unary = function () use (&$prim, &$peek, &$eat, &$num) {
        $x = $peek();
        if ($x && $x[0] === 'op' && $x[1] === '-') { $eat(); return -$num($prim()); }
        return $prim();
    };
    $prim = function () use (&$cmp, &$peek, &$eat, &$num, $vars) {
        $x = $eat();
        if ($x === null) throw new \RuntimeException('Niepełna formuła.');
        if ($x[0] === 'num' || $x[0] === 'str') return $x[1];
        if ($x[0] === 'ref') {
            $k = mb_strtolower($x[1]);
            if (!array_key_exists($k, $vars)) throw new \RuntimeException('Nie ma pola „' . $x[1] . '”.');
            return $vars[$k];
        }
        if ($x[0] === 'op' && $x[1] === '(') { $v = $cmp(); $eat(')'); return $v; }
        if ($x[0] === 'fn') {
            $f = $x[1];
            if (in_array($f, ['DZIS', 'TODAY'], true) && !(($y = $peek()) && $y[1] === '(')) return date('Y-m-d');
            $eat('('); $args = [];
            if (!(($y = $peek()) && $y[0] === 'op' && $y[1] === ')')) {
                $args[] = $cmp();
                while (($y = $peek()) && $y[0] === 'op' && $y[1] === ';') { $eat(); $args[] = $cmp(); }
            }
            $eat(')');
            return match ($f) {
                'ROUND', 'ZAOKR'           => round($num($args[0] ?? 0), (int)$num($args[1] ?? 0)),
                'MIN'                      => $args ? min(array_map($num, $args)) : null,
                'MAX'                      => $args ? max(array_map($num, $args)) : null,
                'ABS'                      => abs($num($args[0] ?? 0)),
                'IF', 'JEZELI', 'JEŻELI'   => $num($args[0] ?? 0) != 0.0 ? ($args[1] ?? null) : ($args[2] ?? null),
                'DNI_OD', 'DAYS_SINCE'     => ($args[0] ?? '') === '' || $args[0] === null ? null : floor(time() / 86400) - $num($args[0]),
                'DNI_DO', 'DAYS_UNTIL'     => ($args[0] ?? '') === '' || $args[0] === null ? null : $num($args[0]) - floor(time() / 86400),
                'PUSTE', 'ISBLANK'         => (float)(($args[0] ?? null) === null || ($args[0] ?? '') === ''),
                'DZIS', 'TODAY'            => date('Y-m-d'),
                default => throw new \RuntimeException('Nieznana funkcja ' . $f . '.'),
            };
        }
        throw new \RuntimeException('Nieoczekiwany znak w formule.');
    };
    $v = $cmp();
    if ($pos < count($tok)) throw new \RuntimeException('Nadmiarowe znaki na końcu formuły.');
    return $v;
}

/** Formatowanie wyniku: liczba (do 2 miejsc), kwota, procent, liczba dni, tak/nie. */
function crm_computed_format(float|string|null $v, string $format): string {
    if ($v === null || $v === '') return '—';
    if (is_string($v)) return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? date('d.m.Y', strtotime($v)) : $v;
    return match ($format) {
        'money'   => number_format($v, 2, ',', ' ') . ' zł',
        'percent' => number_format($v, 1, ',', ' ') . '%',
        'days'    => number_format($v, 0, ',', ' ') . ' dn.',
        'bool'    => $v != 0.0 ? 'Tak' : 'Nie',
        'int'     => number_format($v, 0, ',', ' '),
        default   => rtrim(rtrim(number_format($v, 2, ',', ' '), '0'), ','),
    };
}

/**
 * Wartości pól wyliczanych dla kontaktu: [def_id => ['raw' => …, 'text' => …, 'error' => ?string]].
 * $defs — definicje pól (wszystkie), $stored — zapisane wartości zwykłych pól [def_id => wartość].
 */
function crm_computed_values(array $contact, array $defs, array $stored): array {
    $cid = (int)$contact['id']; $out = [];
    $vars = [
        'dni_od_dodania'  => $contact['created_at'] ?? null ? floor(time() / 86400) - floor(strtotime(substr((string)$contact['created_at'], 0, 10) . ' UTC') / 86400) : null,
        'data_dodania'    => isset($contact['created_at']) ? substr((string)$contact['created_at'], 0, 10) : null,
        'status'          => $contact['status'] ?? '',
        'typ'             => $contact['type'] ?? '',
    ];
    foreach ($defs as $fd) {
        if (crm_field_is_computed($fd)) continue;
        $v = $stored[(int)$fd['id']] ?? '';
        $vars[mb_strtolower($fd['label'])] = is_numeric(str_replace(',', '.', (string)$v)) && ($fd['field_type'] ?? '') !== 'date' ? (float)str_replace(',', '.', (string)$v) : $v;
    }
    foreach ($defs as $fd) if (($fd['field_type'] ?? '') === 'rollup') {
        $cfg = crm_field_cfg($fd);
        $raw = crm_rollup_value($cfg, $cid);
        $fmt = $cfg['format'] ?? (in_array($cfg['field'] ?? '', ['amount', 'total_net', 'total_gross'], true) && in_array($cfg['agg'] ?? '', ['sum', 'avg', 'min', 'max'], true) ? 'money' : (($cfg['agg'] ?? '') === 'count' ? 'int' : ''));
        $out[(int)$fd['id']] = ['raw' => $raw, 'text' => crm_computed_format($raw, $fmt), 'error' => null];
        $vars[mb_strtolower($fd['label'])] = $raw;
    }
    // Formuły mogą korzystać z innych formuł — kilka przebiegów zamiast sortowania zależności
    $pending = array_filter($defs, fn($fd) => ($fd['field_type'] ?? '') === 'formula');
    for ($pass = 0; $pass < 4 && $pending; $pass++) {
        foreach ($pending as $k => $fd) {
            $cfg = crm_field_cfg($fd);
            try {
                $raw = crm_formula_eval((string)($cfg['expr'] ?? ''), $vars);
                $out[(int)$fd['id']] = ['raw' => $raw, 'text' => crm_computed_format($raw, (string)($cfg['format'] ?? '')), 'error' => null];
                $vars[mb_strtolower($fd['label'])] = $raw;
                unset($pending[$k]);
            } catch (\Throwable $e) {
                $out[(int)$fd['id']] = ['raw' => null, 'text' => '—', 'error' => $e->getMessage()];
            }
        }
    }
    return $out;
}
