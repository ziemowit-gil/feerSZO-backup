<?php
/**
 * „Paczka RODO” — odpowiedź na wniosek z art. 15 (dostęp) i art. 20 (przeniesienie):
 * dane osoby z każdego zbioru + informacje z rejestru czynności (cel, podstawa, odbiorcy, okres, transfer).
 * Opiera się na rodoFindSubject() (mapa zbiorów rodoDataMap); czynność dobierana po polu „Moduły / tabele w SZO”.
 */
final class DsaExportService {
    /** Kolumny techniczne, których nie pokazujemy osobie (sekrety i znaczniki techniczne). */
    private const HIDE = '/(password|token|secret|hash|otp|_code$|^code$|login_code|session|cookie|api_key|outlook_id|sp_item|etag)/i';

    public static function build(array $req): array {
        $found = rodoFindSubject(rodoSubjectOf($req), true);
        $acts = db_all("SELECT * FROM rodo_activities");
        $zbiory = [];
        foreach ($found as $f) {
            $rows = [];
            foreach ($f['rows'] as $r) {
                $clean = [];
                foreach ($r as $k => $v) {
                    if (preg_match(self::HIDE, (string)$k) || $v === null || $v === '' || is_resource($v)) continue;
                    $v = (string)$v;
                    $clean[$k] = mb_strlen($v) > 2000 ? mb_substr($v, 0, 2000) . ' […]' : $v;
                }
                if ($clean) $rows[] = $clean;
            }
            $zbiory[] = ['zbior' => $f['zbior'], 'tabela' => $f['table'], 'liczba' => $f['count'], 'czynnosc' => self::activityFor($f['table'], $acts),
                         'zatrzymane' => $f['erasable'] ? '' : (string)$f['why'], 'rekordy' => $rows];
        }
        return [
            'wygenerowano' => date('Y-m-d H:i'), 'wniosek' => (int)$req['id'], 'typ' => $req['typ'],
            'osoba' => ['wnioskodawca' => $req['wnioskodawca'], 'email' => $req['email'] ?: null],
            'administrator' => defined('ORG_NAME') ? ORG_NAME : '',
            'zbiory' => $zbiory,
            'prawa' => self::rights(),
        ];
    }

    /** Czynność z rejestru, której „Moduły / tabele” obejmują tabelę (wzorce z gwiazdką, np. umowy_*). */
    private static function activityFor(string $table, array $acts): ?array {
        foreach ($acts as $a) {
            foreach (preg_split('/[\s,;]+/', (string)$a['moduly'], -1, PREG_SPLIT_NO_EMPTY) as $pat) {
                if (fnmatch($pat, $table)) {
                    return ['nazwa' => $a['zbior'], 'cel' => $a['cel'], 'podstawa' => trim($a['podstawa'] . (($a['podstawa_art9'] ?? '') !== '' ? '; ' . rodoArt9Text($a['podstawa_art9']) : '')),
                            'kategorie_danych' => $a['kategorie_danych'], 'odbiorcy' => $a['odbiorcy'], 'okres' => $a['retencja'],
                            'transfer' => $a['transfer_poza_eog'] !== '' ? $a['transfer_poza_eog'] : 'nie przekazujemy poza EOG'];
                }
            }
        }
        return null;
    }

    private static function rights(): array {
        return [
            'Ma Pani/Pan prawo do sprostowania danych (art. 16), ich usunięcia (art. 17), ograniczenia przetwarzania (art. 18), przeniesienia danych (art. 20) i sprzeciwu (art. 21).',
            'Jeżeli przetwarzanie odbywa się na podstawie zgody, można ją w każdej chwili cofnąć; nie wpływa to na zgodność z prawem przetwarzania przed cofnięciem.',
            'Przysługuje Pani/Panu skarga do Prezesa Urzędu Ochrony Danych Osobowych (ul. Stawki 2, 00-193 Warszawa, uodo.gov.pl).',
            'Dane pochodzą od Pani/Pana albo z dokumentów (umów, zgłoszeń) złożonych w związku ze współpracą z administratorem.',
        ];
    }

    /** Wersja do przeniesienia (art. 20): JSON maszynowo czytelny. */
    public static function json(array $pkg): string {
        return json_encode($pkg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
