<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignCorrections.php — „Koryguj” przy podpisie: korekta danych dokumentu w trakcie podpisywania,
 * dostępna u każdej ze stron (strona podpisu z linku) i w panelu Fundacji. Dostawca korekty decyduje, które dokumenty
 * i pola można poprawić; ESign::replaceDocument() robi nową wersję (podpisy tracą ważność, zaproszenia od nowa).
 *
 * Dostawca: klasa z metodami forEnvelope(env): ?array, values(env): array, fields(values): array, validate(fields, in, values): array,
 * apply(env, in, actor): [link, zmiany], history(id): array. Nowy dostawca = jedna linia w PROVIDERS.
 */
final class ESignCorrections
{
    /** [plik względem modules/, klasa, tytuł sekcji] */
    private const PROVIDERS = [
        ['umowyWeryfikacja/lib/WeryfikacjaCorrection.php', 'WeryfikacjaCorrection', 'Dane Beneficjenta'],
    ];

    /** @return array{class:string,title:string,row:array}|null */
    public static function for(array $env): ?array
    {
        if (($env['status'] ?? '') !== 'w_toku') return null;
        foreach (self::PROVIDERS as [$file, $class, $title]) {
            try {
                require_once dirname(__DIR__, 2) . '/' . $file;
                $row = $class::forEnvelope($env);
                if ($row) return ['class' => $class, 'title' => $title, 'row' => $row];
            } catch (\Throwable $e) { error_log('[esign] korekta ' . $class . ': ' . $e->getMessage()); }
        }
        return null;
    }
}
