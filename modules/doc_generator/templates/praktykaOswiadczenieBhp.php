<?php
/** Wzór wbudowany „Praktyki: oświadczenie BHP” — potwierdzenie szkolenia stanowiskowego. */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$G = 'Dane';
return [
    'slug' => 'praktyka-oswiadczenie-bhp',
    'name' => 'Praktyka / staż — oświadczenie o szkoleniu BHP',
    'category' => 'Praktyki i staże',
    'description' => 'Potwierdzenie odbycia instruktażu BHP i przeciwpożarowego przed rozpoczęciem praktyki.',
    'fields' => [
        $F('miejscowosc', 'Miejscowość', $G, 'text', ['default' => 'Kraków']),
        $F('data', 'Data szkolenia', $G, 'date', ['default' => '@dzisiaj']),
        $F('imie_nazwisko', 'Imię i nazwisko', $G, 'text', ['required' => true]),
        $F('prowadzacy', 'Szkolenie przeprowadził(a)', $G, 'text', ['required' => true]),
        $F('tryb', 'Tryb pracy', $G, 'text', ['suggest' => 'stacjonarnie|zdalnie|hybrydowo']),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data}} r.
# OŚWIADCZENIE O ODBYCIU SZKOLENIA BHP
Ja, {{imie_nazwisko}}, oświadczam, że w dniu {{data}} odbyłam/em instruktaż ogólny i stanowiskowy w zakresie bezpieczeństwa i higieny pracy oraz ochrony przeciwpożarowej{{#if tryb}}, z uwzględnieniem pracy w trybie: {{tryb}}{{/if}}, przeprowadzony przez: {{prowadzacy}}.
Zapoznałam/em się z zasadami ewakuacji, udzielania pierwszej pomocy oraz ergonomii pracy przy komputerze i zobowiązuję się ich przestrzegać.
[[podpisy: Praktykant~{{imie_nazwisko}} || Prowadzący szkolenie~{{prowadzacy}}]]
BODY,
];
