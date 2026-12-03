<?php
/**
 * includes/crm_list_layout.php — układ listy kontaktów ustawiany przez każdego użytkownika.
 *
 * Każdy sam decyduje, które kolumny listy i które elementy ekranu widzi
 * (pasek filtrów, rozwijane Kategorie/Tagi/Grupy, wyszukiwarka w górnym pasku).
 * Zapis w user_prefs (klucz crm_list_layout), więc ustawienie idzie za kontem,
 * a nie za przeglądarką. Ukrywamy CSS-em: dane i filtry z adresu działają dalej,
 * a lista nie wymaga przebudowy zapytań.
 *
 * Kolumna „Kontakt” i pole zaznaczania zostają zawsze — bez nich listy nie da się używać.
 */

require_once __DIR__ . '/crm_sender.php';   // user_pref(), user_pref_set()

const CRM_LIST_COLUMNS = [
    // klucz => [etykieta, numer kolumny w #crmContactTable (1 = pole zaznaczania)]
    'status'  => ['Status', 3],
    'firma'   => ['Firma / stanowisko', 4],
    'tagi'    => ['Tagi', 5],
    'ostatni' => ['Ostatni kontakt', 6],
    'typ'     => ['Typ', 7],
    'akcje'   => ['Przyciski akcji w wierszu', 8],
];

const CRM_LIST_ELEMENTS = [
    'filters'   => ['Pasek wyszukiwania i filtrów nad listą', '#crm-filter-form'],
    'chips'     => ['Rozwijane Kategorie, Tagi i Grupy', '#crm-chip-filters'],
    'topsearch' => ['Wyszukiwarka w górnym pasku CRM', '.crm-topbar-search'],
];

/** @return array{cols: string[], hide: string[]} ukryte kolumny i elementy */
function crm_list_layout(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $raw = json_decode(user_pref('crm_list_layout', '{}'), true);
    $cache = [
        'cols' => array_values(array_intersect((array)($raw['cols'] ?? []), array_keys(CRM_LIST_COLUMNS))),
        'hide' => array_values(array_intersect((array)($raw['hide'] ?? []), array_keys(CRM_LIST_ELEMENTS))),
    ];
    return $cache;
}

function crm_list_layout_save(array $cols, array $hide): void
{
    user_pref_set('crm_list_layout', json_encode([
        'cols' => array_values(array_intersect($cols, array_keys(CRM_LIST_COLUMNS))),
        'hide' => array_values(array_intersect($hide, array_keys(CRM_LIST_ELEMENTS))),
    ]));
}

/** Reguły CSS ukrywające wybrane kolumny i elementy (pusty tekst, gdy nic nie ukryto). */
function crm_list_layout_css(?array $layout = null): string
{
    $l = $layout ?? crm_list_layout();
    $rules = [];
    foreach ($l['cols'] as $c) {
        if (!isset(CRM_LIST_COLUMNS[$c])) continue;
        $n = CRM_LIST_COLUMNS[$c][1];
        $rules[] = "#crmContactTable tr > :nth-child({$n})";
    }
    foreach ($l['hide'] as $e) if (isset(CRM_LIST_ELEMENTS[$e])) $rules[] = CRM_LIST_ELEMENTS[$e][1];
    return $rules ? implode(",\n", $rules) . " { display: none !important; }" : '';
}
