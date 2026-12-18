<?php
/**
 * Wzór wbudowany „Porozumienie o praktyce / stażu” — moduł Praktyki i Staże (modules/internships) wypełnia pola z rekordu praktyki.
 * Składnia: modules/doc_generator/logic/docGenEngine.php.
 */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$G1 = 'Strony'; $G2 = 'Praktyka';
return [
    'slug' => 'praktyka-porozumienie',
    'name' => 'Porozumienie o organizacji praktyki / stażu',
    'category' => 'Praktyki i staże',
    'description' => 'Porozumienie Fundacji z uczelnią, szkołą lub urzędem pracy: termin, wymiar godzin, opiekun, obowiązki stron.',
    'fields' => [
        $F('miejscowosc', 'Miejscowość', $G1, 'text', ['default' => 'Kraków', 'required' => true]),
        $F('data_zawarcia', 'Data zawarcia', $G1, 'date', ['default' => '@dzisiaj', 'required' => true]),
        $F('numer', 'Numer porozumienia', $G1, 'text'),
        $F('reprezentant', 'Reprezentant Fundacji', $G1, 'text', ['default' => 'Ziemowita Gila – Prezesa Zarządu', 'required' => true]),
        $F('organizacja', 'Uczelnia / szkoła / urząd pracy', $G1, 'text', ['required' => true]),
        $F('imie_nazwisko', 'Praktykant / stażysta', $G2, 'text', ['required' => true]),
        $F('rodzaj', 'Rodzaj', $G2, 'text', ['required' => true]),
        $F('kierunek', 'Kierunek / specjalność / zawód', $G2, 'text'),
        $F('data_od', 'Rozpoczęcie', $G2, 'date', ['required' => true]),
        $F('data_do', 'Zakończenie', $G2, 'date', ['required' => true]),
        $F('godziny', 'Wymiar godzin', $G2, 'text', ['required' => true]),
        $F('tryb', 'Tryb realizacji', $G2, 'text', ['suggest' => 'stacjonarnie|zdalnie|hybrydowo']),
        $F('opiekun', 'Opiekun praktyki w Fundacji', $G2, 'text', ['required' => true]),
        $F('projekt', 'Projekt / działanie', $G2, 'text'),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data_zawarcia}} r.
# POROZUMIENIE O ORGANIZACJI PRAKTYKI / STAŻU
{{#if numer}}## Nr {{numer}}{{/if}}
zawarte pomiędzy Fundacją Edukacji Empatii Rozwoju „FEER” z siedzibą w Krakowie, ul. Zamknięta 10/1.5, 30-554 Kraków, KRS 0000779281, NIP 7343570539, reprezentowaną przez {{reprezentant}}, dalej „Fundacja”,
a {{organizacja}}, dalej „Instytucja kierująca”.
## § 1
Fundacja przyjmuje na {{rodzaj}} Pana/Panią {{imie_nazwisko}}{{#if kierunek}} ({{kierunek}}){{/if}}, dalej „Praktykant”, w okresie od {{data_od}} do {{data_do}}, w wymiarze {{godziny}} godzin{{#if tryb}}, w trybie: {{tryb}}{{/if}}{{#if projekt}}, w ramach działania „{{projekt}}”{{/if}}.
## § 2
Fundacja wyznacza opiekuna praktyki: {{opiekun}}. Opiekun ustala program zadań, zatwierdza wpisy w dzienniku praktyk i wystawia opinię.
## § 3
Fundacja zapewnia stanowisko pracy dostosowane do potrzeb Praktykanta, w tym potrzeb w zakresie dostępności, szkolenie BHP i zapoznanie z zasadami ochrony danych osobowych.
## § 4
Instytucja kierująca zapewnia ubezpieczenie NNW Praktykanta na okres praktyki, chyba że strony ustalą inaczej, oraz — gdy wymagają tego przepisy — skierowanie na badania lekarskie.
## § 5
Po zakończeniu praktyki Fundacja wydaje zaświadczenie o jej odbyciu z liczbą zatwierdzonych godzin oraz, na wniosek, opinię.
## § 6
Porozumienie sporządzono w dwóch jednobrzmiących egzemplarzach albo w postaci elektronicznej, po jednym dla każdej ze stron.
[[podpisy: Fundacja~{{reprezentant}} || Instytucja kierująca~{{organizacja}}]]
BODY,
];
