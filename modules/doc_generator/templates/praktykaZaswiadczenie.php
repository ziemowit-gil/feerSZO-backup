<?php
/** Wzór wbudowany „Zaświadczenie o odbyciu praktyki” — liczba godzin = suma zatwierdzonych wpisów z dziennika (internship_logs). */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$G = 'Zaświadczenie';
return [
    'slug' => 'praktyka-zaswiadczenie',
    'name' => 'Zaświadczenie o odbyciu praktyki / stażu',
    'category' => 'Praktyki i staże',
    'description' => 'Zaświadczenie z okresem praktyki i liczbą godzin zatwierdzonych w dzienniku praktyk.',
    'fields' => [
        $F('miejscowosc', 'Miejscowość', $G, 'text', ['default' => 'Kraków']),
        $F('data', 'Data wystawienia', $G, 'date', ['default' => '@dzisiaj']),
        $F('imie_nazwisko', 'Imię i nazwisko', $G, 'text', ['required' => true]),
        $F('rodzaj', 'Rodzaj', $G, 'text', ['required' => true]),
        $F('organizacja', 'Instytucja kierująca', $G, 'text'),
        $F('kierunek', 'Kierunek / zawód', $G, 'text'),
        $F('data_od', 'Od', $G, 'date', ['required' => true]),
        $F('data_do', 'Do', $G, 'date', ['required' => true]),
        $F('godziny', 'Zatwierdzone godziny', $G, 'text', ['required' => true, 'hint' => 'wypełniane automatycznie z dziennika praktyk']),
        $F('godziny_wymagane', 'Wymagane godziny', $G, 'text'),
        $F('zakres', 'Zakres zadań', $G, 'textarea'),
        $F('opiekun', 'Opiekun praktyki', $G, 'text', ['required' => true]),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data}} r.
# ZAŚWIADCZENIE
Fundacja Edukacji Empatii Rozwoju „FEER” z siedzibą w Krakowie zaświadcza, że Pan/Pani {{imie_nazwisko}}{{#if kierunek}}, {{kierunek}}{{/if}}{{#if organizacja}}, skierowany/a przez: {{organizacja}}{{/if}}, odbył/a w Fundacji {{rodzaj}} w okresie od {{data_od}} do {{data_do}}, w wymiarze **{{godziny}} godzin**{{#if godziny_wymagane}} (wymagane: {{godziny_wymagane}} godzin){{/if}}.
{{#if zakres}}## Zakres zadań
{{zakres}}{{/if}}
Liczba godzin wynika z dziennika praktyk zatwierdzonego przez opiekuna: {{opiekun}}.
[[podpisy: Za Fundację~{{opiekun}}]]
BODY,
];
