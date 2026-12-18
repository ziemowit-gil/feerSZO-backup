<?php
/** Wzór wbudowany „Opinia o praktykancie / referencje”. */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$G = 'Opinia';
return [
    'slug' => 'praktyka-opinia',
    'name' => 'Opinia o przebiegu praktyki / referencje',
    'category' => 'Praktyki i staże',
    'description' => 'Opinia opiekuna o przebiegu praktyki lub stażu, do przekazania uczelni, szkole, urzędowi pracy albo jako referencje.',
    'fields' => [
        $F('miejscowosc', 'Miejscowość', $G, 'text', ['default' => 'Kraków']),
        $F('data', 'Data', $G, 'date', ['default' => '@dzisiaj']),
        $F('imie_nazwisko', 'Imię i nazwisko', $G, 'text', ['required' => true]),
        $F('rodzaj', 'Rodzaj', $G, 'text'),
        $F('data_od', 'Od', $G, 'date'),
        $F('data_do', 'Do', $G, 'date'),
        $F('godziny', 'Zatwierdzone godziny', $G, 'text'),
        $F('zadania', 'Realizowane zadania', $G, 'textarea', ['required' => true]),
        $F('ocena', 'Ocena i mocne strony', $G, 'textarea', ['required' => true]),
        $F('ocena_koncowa', 'Ocena końcowa', $G, 'text', ['suggest' => 'celująca|bardzo dobra|dobra|dostateczna']),
        $F('opiekun', 'Opiekun praktyki', $G, 'text', ['required' => true]),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data}} r.
# OPINIA O PRZEBIEGU PRAKTYKI
Pan/Pani {{imie_nazwisko}} odbył/a w Fundacji Edukacji Empatii Rozwoju „FEER”{{#if rodzaj}} {{rodzaj}}{{/if}}{{#if data_od}} w okresie od {{data_od}} do {{data_do}}{{/if}}{{#if godziny}}, w wymiarze {{godziny}} godzin{{/if}}.
## Realizowane zadania
{{zadania}}
## Ocena
{{ocena}}
{{#if ocena_koncowa}}Ocena końcowa: **{{ocena_koncowa}}**.{{/if}}
[[podpisy: Opiekun praktyki~{{opiekun}}]]
BODY,
];
