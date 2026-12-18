<?php
/** Wzór wbudowany „Praktyki: podanie do Zarządu FEER” — wniosek kandydata o przyjęcie na praktykę / staż. */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$W = 'Wnioskodawca';
$P = 'Praktyka';
return [
    'slug' => 'praktyka-podanie',
    'name' => 'Praktyka / staż — podanie do Zarządu FEER',
    'category' => 'Praktyki i staże',
    'description' => 'Podanie o przyjęcie na praktykę lub staż, z opinią opiekuna i decyzją Zarządu Fundacji. Generowane automatycznie przy zgłoszeniu; kandydat wgrywa skan w panelu praktyki.feer.org.pl, a oryginał wysyła pocztą w 7 dni.',
    'fields' => [
        $F('numer_praktyki', 'Numer zgłoszenia (PRAKT/…)', $W),
        $F('miejscowosc', 'Miejscowość', $W, 'text', ['default' => 'Kraków']),
        $F('data', 'Data', $W, 'date', ['default' => '@dzisiaj']),
        $F('imie_nazwisko', 'Imię i nazwisko', $W, 'text', ['required' => true]),
        $F('telefon', 'Telefon', $W),
        $F('email', 'Adres e-mail', $W),
        $F('status_osoby', 'Jestem', $W, 'text', ['suggest' => 'studentką / studentem|uczennicą / uczniem|słuchaczką / słuchaczem|osobą skierowaną przez urząd pracy']),
        $F('rok', 'Rok studiów / klasa', $W),
        $F('kierunek', 'Kierunek / zawód', $W),
        $F('organizacja', 'Uczelnia / szkoła / urząd pracy', $W),
        $F('rodzaj', 'Rodzaj', $P, 'text', ['default' => 'praktykę']),
        $F('komorka', 'Dział / projekt / zespół w Fundacji', $P),
        $F('data_od', 'Od', $P),
        $F('data_do', 'Do', $P),
        $F('godziny_wymagane', 'Wymiar (godzin)', $P),
        $F('uzasadnienie', 'Uzasadnienie', $P, 'textarea'),
        $F('opiekun', 'Opiekun / kierownik komórki', $P),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data}} r.
Nr zgłoszenia: **{{numer_praktyki}}**
**{{imie_nazwisko}}**
tel. {{telefon}}
e-mail: {{email}}
### Zarząd Fundacji FEER
### ul. Zamknięta 10/1.5, 30-554 Kraków
# PODANIE O PRZYJĘCIE NA PRAKTYKĘ
Zwracam się z uprzejmą prośbą o przyjęcie mnie na {{rodzaj}} w Fundacji FEER{{#if komorka}} ({{komorka}}){{/if}} w okresie od {{data_od}} do {{data_do}}{{#if godziny_wymagane}} w wymiarze {{godziny_wymagane}} godzin{{/if}}.
Jestem {{status_osoby}}{{#if rok}}, rok / klasa: {{rok}}{{/if}}{{#if kierunek}}, kierunek: {{kierunek}}{{/if}}{{#if organizacja}}, {{organizacja}}{{/if}}.
**Uzasadnienie:** {{uzasadnienie}}
[[podpisy: Podpis wnioskodawcy~{{imie_nazwisko}}]]
## Opinia opiekuna praktyki
☐ Opiniuję pozytywnie   ☐ Opiniuję negatywnie
[[podpisy: Opiekun / kierownik komórki~{{opiekun}}]]
## Decyzja Zarządu Fundacji FEER
☐ Wyrażam zgodę na przyjęcie na praktykę   ☐ Nie wyrażam zgody
[[podpisy: Członek Zarządu~(podpis i pieczęć)]]
BODY,
];
