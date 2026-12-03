<?php
/**
 * includes/crm_card_layout.php — układ karty kontaktu ustawiany dla całej organizacji (2026-12-03).
 *
 * Dwa warianty: 'person' (osoby) i 'org' (podmioty — typy org_like). Zapis w settings: crm_card_layout_{wariant}.
 * Układ (JSON):
 *   tabs         — kolejność kluczy zakładek (360, ti, activity, cases, contracts, persons, engage, data…)
 *   hidden_tabs  — zakładki ukryte dla wszystkich
 *   def          — zakładka otwierana domyślnie ('' = jak dotąd)
 *   modes        — {zakładka: 'auto'|'1'|'2'} — układ paneli: jak dotąd / jedna kolumna / dwie kolumny
 *   panels       — {zakładka: [{k: 'zakładka:panel', c: 'l'|'r'}]} — kolejność paneli i kolumna
 *   hidden_panels— panele ukryte dla wszystkich
 * Klucze paneli są te same co w assets/js/crm-panels.js (zakładka:slug-tytułu albo data-panel-key).
 * Układ nakłada assets/js/crm-card-layout.js; użytkownik nadal może u siebie zwijać i ukrywać panele.
 */

const CRM_CARD_VARIANTS = ['person' => 'Osoby', 'org' => 'Podmioty (firmy, instytucje, organizacje)'];

function crm_card_layout_variant(array $contact): string {
    return !empty(CRM_CONTACT_TYPES[$contact['type'] ?? '']['org_like']) ? 'org' : 'person';
}

function crm_card_layout_can_edit(): bool {
    return is_admin() || (function_exists('crm_can') && crm_can('settings', 'write'));
}

function crm_card_layout_clean($in): array {
    $key = fn($v) => is_string($v) && preg_match('/^[a-z0-9_-]{1,30}$/', $v);
    $pkey = fn($v) => is_string($v) && preg_match('/^[a-z0-9_-]{1,30}:[a-z0-9-]{1,60}$/', $v);
    $in = is_array($in) ? $in : [];
    $out = ['tabs' => [], 'hidden_tabs' => [], 'def' => '', 'modes' => [], 'panels' => [], 'hidden_panels' => []];
    foreach ((array)($in['tabs'] ?? []) as $t) if ($key($t) && !in_array($t, $out['tabs'], true) && count($out['tabs']) < 40) $out['tabs'][] = $t;
    foreach ((array)($in['hidden_tabs'] ?? []) as $t) if ($key($t) && !in_array($t, $out['hidden_tabs'], true) && $t !== 'activity') $out['hidden_tabs'][] = $t;
    if ($key($in['def'] ?? null) && !in_array($in['def'], $out['hidden_tabs'], true)) $out['def'] = $in['def'];
    foreach ((array)($in['modes'] ?? []) as $t => $m) if ($key((string)$t) && in_array($m, ['auto', '1', '2'], true) && $m !== 'auto') $out['modes'][$t] = $m;
    foreach ((array)($in['panels'] ?? []) as $t => $list) {
        if (!$key((string)$t)) continue;
        $seen = [];
        foreach ((array)$list as $p) {
            $k = $p['k'] ?? null;
            if (!$pkey($k) || isset($seen[$k]) || count($seen) >= 80) continue;
            $seen[$k] = true;
            $out['panels'][$t][] = ['k' => $k, 'c' => ($p['c'] ?? '') === 'r' ? 'r' : 'l'];
        }
    }
    foreach ((array)($in['hidden_panels'] ?? []) as $p) if ($pkey($p) && !in_array($p, $out['hidden_panels'], true) && count($out['hidden_panels']) < 200) $out['hidden_panels'][] = $p;
    return $out;
}

function crm_card_layout_get(string $variant): ?array {
    if (!isset(CRM_CARD_VARIANTS[$variant])) return null;
    $raw = crm_setting('crm_card_layout_' . $variant);
    if ($raw === '') return null;
    $d = json_decode($raw, true);
    return is_array($d) ? crm_card_layout_clean($d) : null;
}

function crm_card_layout_save(string $variant, ?array $layout): void {
    if (!isset(CRM_CARD_VARIANTS[$variant])) return;
    crm_setting_save('crm_card_layout_' . $variant, $layout === null ? '' : json_encode(crm_card_layout_clean($layout), JSON_UNESCAPED_UNICODE));
}
