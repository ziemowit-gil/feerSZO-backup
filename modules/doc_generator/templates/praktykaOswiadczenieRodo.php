<?php
/** Wzór wbudowany „Praktyki: oświadczenie RODO” — klauzula informacyjna i potwierdzenie zapoznania. */
$F = static function (string $key, string $label, string $group, string $type = 'text', array $o = []): array {
    return ['key' => $key, 'label' => $label, 'group' => $group, 'type' => $type] + $o;
};
$G = 'Dane';
return [
    'slug' => 'praktyka-oswiadczenie-rodo',
    'name' => 'Praktyka / staż — klauzula informacyjna RODO i oświadczenie',
    'category' => 'Praktyki i staże',
    'description' => 'Informacja o przetwarzaniu danych praktykanta oraz zobowiązanie do zachowania poufności danych, do których uzyska dostęp.',
    'fields' => [
        $F('miejscowosc', 'Miejscowość', $G, 'text', ['default' => 'Kraków']),
        $F('data', 'Data', $G, 'date', ['default' => '@dzisiaj']),
        $F('imie_nazwisko', 'Imię i nazwisko', $G, 'text', ['required' => true]),
        $F('okres_przechowywania', 'Okres przechowywania dokumentacji', $G, 'text', ['default' => '5 lat od końca roku, w którym zakończono praktykę']),
    ],
    'body' => <<<'BODY'
{{miejscowosc}}, dnia {{data}} r.
# INFORMACJA O PRZETWARZANIU DANYCH OSOBOWYCH I OŚWIADCZENIE O POUFNOŚCI
1. Administratorem danych jest Fundacja Edukacji Empatii Rozwoju „FEER”, ul. Zamknięta 10/1.5, 30-554 Kraków, e-mail: kontakt@feer.pl.
2. Dane przetwarzamy w celu organizacji i rozliczenia praktyki lub stażu (art. 6 ust. 1 lit. b i c RODO), a informacje o potrzebach w zakresie dostępności — na podstawie Pani/Pana zgody (art. 9 ust. 2 lit. a RODO), którą można wycofać w każdej chwili.
3. Odbiorcami danych mogą być instytucja kierująca (uczelnia, szkoła, urząd pracy) i podmioty obsługujące systemy informatyczne Fundacji.
4. Dokumentację praktyki przechowujemy przez {{okres_przechowywania}}; dane kandydatów, z którymi nie nawiązano współpracy — do 6 miesięcy od decyzji.
5. Ma Pani/Pan prawo dostępu do danych, ich sprostowania, usunięcia, ograniczenia przetwarzania, przenoszenia oraz skargi do Prezesa UODO.
## Oświadczenie
Ja, {{imie_nazwisko}}, oświadczam, że zapoznałam/em się z powyższą informacją oraz zobowiązuję się zachować w tajemnicy dane osobowe i informacje, do których uzyskam dostęp w trakcie praktyki, także po jej zakończeniu.
[[podpisy: Praktykant~{{imie_nazwisko}}]]
BODY,
];
