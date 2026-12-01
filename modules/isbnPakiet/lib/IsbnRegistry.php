<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/lib/IsbnRegistry.php — Rejestr wniosków o wsparcie działalności wydawniczej (ISBN).
 * Każdy wysłany skan dostaje trzy numery:
 *   1. EZD — znak sprawy (32.005.N.rrrr; nadaje EZD w IsbnRpw);
 *   2. numer w rejestrze — ISBNWn/xxxx/rrrr (xxxx = kolejny w roku, 4 cyfry);
 *   3. numer KRO — LL/nnnXnnn/rrrr: LL = inicjały autora (imię, nazwisko; bez polskich znaków, brak → XX),
 *      nnn = kolejny numer w roku (3 ostatnie cyfry), X = litera kontrolna (A–Z, z reszty sumy),
 *      nnn = 3 losowe cyfry (numeru nie da się zgadnąć). Zasady KRO w jednej funkcji kro() — zmiana tylko tam.
 * Tabela isbn_wnioski (schemat z bramką szo_schema_current).
 */
final class IsbnRegistry
{
    public static function migrate(): void
    {
        if (function_exists('szo_schema_current') && szo_schema_current('isbn_wnioski_migrate', __FILE__)) return;
        db()->exec("CREATE TABLE IF NOT EXISTS isbn_wnioski (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            rok         INTEGER NOT NULL,
            seq         INTEGER NOT NULL,
            nr          VARCHAR(40) NOT NULL UNIQUE,
            kro         VARCHAR(40) NOT NULL UNIQUE,
            autor       VARCHAR(200) NOT NULL DEFAULT '',
            email       VARCHAR(200) NOT NULL DEFAULT '',
            tytul       VARCHAR(300) NOT NULL DEFAULT '',
            znak_pakietu VARCHAR(60) NOT NULL DEFAULT '',
            ezd_znak    VARCHAR(60) NOT NULL DEFAULT '',
            ezd_rpw_id  INTEGER,
            ezd_sprawa_id INTEGER,
            user_id     INTEGER,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (rok, seq)
        )");
    }

    /** Nowy wpis rejestru: ['id','nr','kro','rok','seq']. Numeracja w transakcji; kolizja → ponowna próba. */
    public static function create(string $autor, string $email, string $tytul, string $znak, ?int $userId): array
    {
        self::migrate();
        $rok = (int)date('Y');
        for ($try = 0; $try < 5; $try++) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $seq = (int)(db_one("SELECT MAX(seq) m FROM isbn_wnioski WHERE rok = ?", [$rok])['m'] ?? 0) + 1;
                $nr = sprintf('ISBNWn/%04d/%d', $seq, $rok);
                $kro = self::kro($autor, $seq, $rok);
                $pdo->prepare("INSERT INTO isbn_wnioski (rok, seq, nr, kro, autor, email, tytul, znak_pakietu, user_id) VALUES (?,?,?,?,?,?,?,?,?)")
                    ->execute([$rok, $seq, $nr, $kro, mb_substr($autor, 0, 200), mb_substr($email, 0, 200), mb_substr($tytul, 0, 300), mb_substr($znak, 0, 60), $userId]);
                $id = (int)$pdo->lastInsertId();
                $pdo->commit();
                return ['id' => $id, 'nr' => $nr, 'kro' => $kro, 'rok' => $rok, 'seq' => $seq];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($try === 4) throw $e;
            }
        }
        throw new \RuntimeException('Nie udało się nadać numeru w rejestrze ISBN.');
    }

    /** Dopisuje do wpisu dane z EZD (po założeniu przesyłki i sprawy). */
    public static function linkEzd(int $id, ?array $rpw): void
    {
        if (!$rpw) return;
        db()->prepare("UPDATE isbn_wnioski SET ezd_znak = ?, ezd_rpw_id = ?, ezd_sprawa_id = ? WHERE id = ?")
            ->execute([(string)($rpw['znak'] ?? ''), (int)($rpw['id'] ?? 0) ?: null, (int)($rpw['sprawa_id'] ?? 0) ?: null, $id]);
    }

    /** Numer KRO: LL/nnnXnnn/rrrr (opis zasad w nagłówku pliku). */
    public static function kro(string $autor, int $seq, int $rok): string
    {
        $ascii = strtoupper((string)(iconv('UTF-8', 'ASCII//TRANSLIT', $autor) ?: ''));
        $words = preg_split('/[^A-Z]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ll = count($words) >= 2 ? $words[0][0] . $words[count($words) - 1][0] : (isset($words[0]) ? substr($words[0] . 'X', 0, 2) : 'XX');
        $mid = sprintf('%03d', $seq % 1000);
        $rnd = sprintf('%03d', random_int(0, 999));
        $sum = 0;
        foreach (str_split($ll . $mid . $rnd . $rok) as $i => $c) $sum += ord($c) * ($i + 1);
        return $ll . '/' . $mid . chr(65 + $sum % 26) . $rnd . '/' . $rok;
    }
}
