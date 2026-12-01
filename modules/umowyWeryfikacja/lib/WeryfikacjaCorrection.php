<?php
declare(strict_types=1);

/**
 * modules/umowyWeryfikacja/lib/WeryfikacjaCorrection.php — korekta danych Beneficjenta w umowie WU w trakcie podpisywania.
 *
 * „Koryguj” jest przy podpisie każdej ze stron (strona podpisu z linku i panel Fundacji, modules/eSign/logic/ESignCorrections.php).
 * Zakres: dane Beneficjenta (grupa „Beneficjent” wzoru), a w wariancie A, gdzie Beneficjentem jest Strona Umowy, także jej imię
 * i nazwisko, adres i PESEL. E-mail i telefon zostają bez zmian, bo na nie idą linki i kody podpisu.
 * Zapis: wartości dokumentu w generatorze, dane wpisu rejestru (WeryfikacjaRegistry::beforeSend, numer bez zmian), nowy PDF
 * w tej samej kopercie (ESign::replaceDocument: podpisy poprzedniej wersji tracą ważność, zaproszenia od nowa) i wpis historii
 * w umowy_weryfikacja_korekty (kto, kiedy, co zmienił) oraz w dzienniku koperty.
 */
require_once __DIR__ . '/WeryfikacjaRegistry.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESign.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESignSources.php';

final class WeryfikacjaCorrection
{
    public const TABLE = 'umowy_weryfikacja_korekty';
    private const BENEF = ['benef_nazwa', 'benef_ur', 'benef_adres', 'benef_dane'];
    private const SELF_A = ['strona_nazwa', 'strona_adres', 'strona_pesel'];   // wariant A: Beneficjent = Strona Umowy

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        if (function_exists('szo_schema_current') && szo_schema_current('umowy_weryfikacja_korekty_migrate', __FILE__)) return;
        $pk = DB_TYPE === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
        db()->exec("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
            id {$pk}, umowa_id INTEGER NOT NULL, esign_id INTEGER, kto VARCHAR(190) NOT NULL DEFAULT '', kto_rola VARCHAR(60) NOT NULL DEFAULT '',
            user_id INTEGER, signer_id INTEGER, zmiany TEXT NOT NULL, ip VARCHAR(64), created_at VARCHAR(19) NOT NULL
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_wu_korekty_umowa ON " . self::TABLE . "(umowa_id)");
    }

    /** Wpis rejestru WU dla koperty w trakcie podpisywania, albo null (koperta nie dotyczy WU). */
    public static function forEnvelope(array $env): ?array
    {
        if (($env['source_type'] ?? '') !== 'gen_doc' || empty($env['source_id'])) return null;
        WeryfikacjaRegistry::migrate();
        $row = db_one("SELECT * FROM " . WeryfikacjaRegistry::TABLE . " WHERE esign_id = ? AND gen_doc_id = ?", [(int)$env['id'], (int)$env['source_id']]);
        return $row ?: null;
    }

    /** Definicje pól do korekty (z wzoru) dla bieżącego wariantu. @return array<string,array> */
    public static function fields(array $values): array
    {
        $doc = null;
        $tpl = DocGenStore::template(WeryfikacjaRegistry::templateId());
        $keys = array_merge(($values['wariant'] ?? 'A') === 'B' ? [] : self::SELF_A, self::BENEF);
        $out = [];
        foreach ($keys as $k) if (isset($tpl['fields_def'][$k])) $out[$k] = $tpl['fields_def'][$k];
        if (($values['wariant'] ?? 'A') !== 'B') {   // w wariancie A pola „Wariant B: …” są zbędne
            unset($out['benef_nazwa'], $out['benef_adres']);
        }
        return $out;
    }

    /** Bieżące wartości dokumentu. */
    public static function values(array $env): array
    {
        $doc = DocGenStore::document((int)$env['source_id']);
        return $doc ? $doc['values'] : [];
    }

    /** Błędy przy polach: klucz => komunikat (te same zasady co w kreatorze i walidacji WU). */
    public static function validate(array $fields, array $in, array $values): array
    {
        $e = [];
        foreach ($fields as $k => $f) {
            $v = trim((string)($in[$k] ?? ''));
            $req = $f['required'] || in_array($k, ['strona_nazwa', 'strona_adres'], true) || (($values['wariant'] ?? 'A') === 'B' && in_array($k, ['benef_nazwa', 'benef_ur'], true));
            if ($req && $v === '') { $e[$k] = 'To pole jest wymagane.'; continue; }
            if ($f['type'] === 'date' && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $e[$k] = 'Wpisz datę w formacie dzień, miesiąc, rok.';
            if ($k === 'strona_pesel' && $v !== '' && !self::peselOk(preg_replace('/\s+/', '', $v))) $e[$k] = 'PESEL ma 11 cyfr — sprawdź, czy nie ma literówki.';
            if (mb_strlen($v) > 500) $e[$k] = 'Za długi tekst (maks. 500 znaków).';
        }
        return $e;
    }

    /**
     * Zapisuje korektę. $actor: name, rola ('podpisujący: …' / 'Fundacja'), user_id, signer_id. Zwraca [link dla podpisującego
     * albo '', lista zmian]. Rzuca InvalidArgumentException z błędami (json) albo RuntimeException.
     */
    public static function apply(array $env, array $in, array $actor): array
    {
        self::migrate();
        $row = self::forEnvelope($env);
        if (!$row) throw new RuntimeException('Tego dokumentu nie można korygować.');
        if ($env['status'] !== 'w_toku') throw new RuntimeException('Dokument nie jest w trakcie podpisywania.');
        $values = self::values($env);
        $fields = self::fields($values);
        $errors = self::validate($fields, $in, $values);
        if ($errors) throw new InvalidArgumentException(json_encode($errors, JSON_UNESCAPED_UNICODE));
        $changes = [];
        foreach ($fields as $k => $f) {
            $new = trim(str_replace("\r", '', (string)($in[$k] ?? '')));
            if ($k === 'strona_pesel') $new = preg_replace('/\s+/', '', $new);
            $old = (string)($values[$k] ?? '');
            if ($new === $old) continue;
            $mask = $k === 'strona_pesel' || $k === 'benef_dane';   // w historii bez pełnego PESEL
            $changes[] = ['pole' => $k, 'etykieta' => $f['label'], 'bylo' => $mask ? self::mask($old) : $old, 'jest' => $mask ? self::mask($new) : $new];
            $values[$k] = $new;
        }
        if (!$changes) throw new RuntimeException('Nic się nie zmieniło — dokument zostaje bez zmian.');

        $doc = DocGenStore::document((int)$env['source_id']);
        DocGenStore::saveDocument((int)$doc['id'], (int)$doc['template_id'], (string)$doc['title'], $values, (string)$doc['status'], 0, '');
        WeryfikacjaRegistry::beforeSend((int)$doc['id'], $values, ['id' => (int)($actor['user_id'] ?? 0), 'name' => (string)($actor['name'] ?? '')]);   // dane wpisu, numer bez zmian
        // wariant A: Strona Umowy jest też podpisującym — zmiana jej imienia i nazwiska musi trafić do osoby podpisującej (karta, skrót podpisu)
        $newName = trim((string)($values['strona_nazwa'] ?? ''));
        if ($newName !== '' && $newName !== trim((string)$row['strona_umowy']) && (string)$row['email'] !== '') {
            foreach (ESign::signers((int)$env['id']) as $sg) {
                if (strtolower(trim((string)$sg['email'])) !== strtolower(trim((string)$row['email'])) || $sg['name'] === $newName) continue;
                db_exec("UPDATE esign_signers SET name = ? WHERE id = ?", [mb_substr($newName, 0, 190), (int)$sg['id']]);
                ESign::event((int)$env['id'], (int)$sg['id'], 'zmiana_danych_osoby', ['bylo' => (string)$sg['name'], 'jest' => $newName]);
            }
        }
        $pdf = ESignSources::genDocPdf((int)$doc['id'])['pdf'];
        $link = ESign::replaceDocument((int)$env['id'], $pdf, ['korekta' => 'dane Beneficjenta', 'przez' => (string)($actor['name'] ?? ''), 'rola' => (string)($actor['rola'] ?? ''),
            'tozsamosc' => isset($actor['signer_id']) ? 'link do podpisu, bez kodu jednorazowego' : 'zalogowany pracownik SZO',
            'zmiany' => array_map(fn($c) => $c['etykieta'] . ': „' . $c['bylo'] . '” → „' . $c['jest'] . '”', $changes)], isset($actor['signer_id']) ? (int)$actor['signer_id'] : null);
        db_insert(self::TABLE, ['umowa_id' => (int)$row['id'], 'esign_id' => (int)$env['id'], 'kto' => mb_substr((string)($actor['name'] ?? ''), 0, 190),
            'kto_rola' => mb_substr((string)($actor['rola'] ?? ''), 0, 60), 'user_id' => (int)($actor['user_id'] ?? 0) ?: null, 'signer_id' => (int)($actor['signer_id'] ?? 0) ?: null,
            'zmiany' => json_encode($changes, JSON_UNESCAPED_UNICODE), 'ip' => ESign::ip(), 'created_at' => ESign::now()]);
        db_exec("UPDATE " . WeryfikacjaRegistry::TABLE . " SET status = 'do podpisu', updated_at = ? WHERE id = ?", [ESign::now(), (int)$row['id']]);
        return [$link, $changes];
    }

    /** Historia korekt umowy (najnowsze pierwsze). */
    public static function history(int $umowaId): array
    {
        self::migrate();
        return db_all("SELECT * FROM " . self::TABLE . " WHERE umowa_id = ? ORDER BY id DESC", [$umowaId]);
    }

    private static function peselOk(string $p): bool
    {
        if (!preg_match('/^\d{11}$/', $p)) return false;
        $w = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3]; $s = 0;
        for ($i = 0; $i < 10; $i++) $s += $w[$i] * (int)$p[$i];
        return (10 - $s % 10) % 10 === (int)$p[10];
    }

    private static function mask(string $v): string
    {
        return preg_replace_callback('/\d{11}/', fn($m) => substr($m[0], 0, 2) . '•••••••' . substr($m[0], -2), $v) ?? $v;
    }
}
