<?php
declare(strict_types=1);

/**
 * modules/umowyWeryfikacja/lib/WeryfikacjaRegistry.php — „Weryfikacja ulg i uprawnień”: umowy o weryfikację uprawnienia i dostęp
 * do ofert zniżkowych na oprogramowanie, jako pozycja Rejestru Umów (RU, CONTRACT_REGISTRY_EXTRA['weryfikacja'] w includes/functions.php).
 *
 * Treść i dane umowy trzyma generator dokumentów (wzór 'umowa-weryfikacja-uprawnien', gen_documents), podpis — modules/eSign.
 * Ta tabela to wpis rejestru: numer WU/NNN/RRRR, numer RU, strona, wariant, status. Wpis powstaje przy wysyłce z kreatora
 * (/kreator-umow) do podpisu w formie dokumentowej; status z koperty podpisu ustawia ESign::syncRegistry().
 */
require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';

final class WeryfikacjaRegistry
{
    public const SLUG  = 'umowa-weryfikacja-uprawnien';
    public const TYPE  = 'weryfikacja';
    public const TABLE = 'umowy_weryfikacja';
    public const LABEL = 'Weryfikacja ulg i uprawnień';

    public static function migrate(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        if (function_exists('szo_schema_current') && szo_schema_current('umowy_weryfikacja_migrate', __FILE__)) return;
        $pk = DB_TYPE === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
        db()->exec("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
            id {$pk}, nr_rejestru VARCHAR(40), numer_umowy VARCHAR(40) NOT NULL DEFAULT '', status VARCHAR(40) NOT NULL DEFAULT 'projekt',
            data_zawarcia VARCHAR(10), strona_umowy VARCHAR(190) NOT NULL DEFAULT '', wariant CHAR(1) NOT NULL DEFAULT 'A',
            beneficjent VARCHAR(190) NOT NULL DEFAULT '', email VARCHAR(190) NOT NULL DEFAULT '', telefon VARCHAR(40) NOT NULL DEFAULT '',
            program VARCHAR(255) NOT NULL DEFAULT '', partner VARCHAR(120) NOT NULL DEFAULT '',
            opiekun VARCHAR(190) NOT NULL DEFAULT '', gen_doc_id INTEGER, esign_id INTEGER,
            created_by INTEGER, created_at VARCHAR(19), updated_at VARCHAR(19)
        )");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_umowy_weryfikacja_doc ON " . self::TABLE . "(gen_doc_id)");
        db()->exec("CREATE INDEX IF NOT EXISTS idx_umowy_weryfikacja_esign ON " . self::TABLE . "(esign_id)");
    }

    /** Id wzoru w generatorze (zasiew wzorów wbudowanych robi DocGenStore::migrate()). */
    public static function templateId(): int
    {
        DocGenStore::migrate();
        return (int)(db_one("SELECT id FROM gen_templates WHERE slug = ?", [self::SLUG])['id'] ?? 0);
    }

    public static function all(string $q = '', string $status = ''): array
    {
        self::migrate();
        $w = []; $p = [];
        if ($q !== '') { $w[] = '(strona_umowy LIKE ? OR beneficjent LIKE ? OR numer_umowy LIKE ? OR nr_rejestru LIKE ? OR program LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
        if ($status !== '') { $w[] = 'status = ?'; $p[] = $status; }
        return db_all("SELECT * FROM " . self::TABLE . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY id DESC LIMIT 500", $p);
    }

    public static function find(int $id): ?array
    {
        self::migrate();
        return db_one("SELECT * FROM " . self::TABLE . " WHERE id = ?", [$id]);
    }

    // ── Haki kreatora umów (modules/contractWizard/logic/WizardHooks.php) ──

    /** Dodatkowa walidacja przed wysyłką do podpisu. @return list<string> błędy */
    public static function validate(array $v): array
    {
        $err = [];
        if (($v['wariant'] ?? '') === 'B' && trim((string)($v['benef_nazwa'] ?? '')) === '') $err[] = 'Wariant B: podaj imię i nazwisko Beneficjenta (małoletniego).';
        if (($v['wariant'] ?? '') === 'B' && trim((string)($v['benef_ur'] ?? '')) === '') $err[] = 'Wariant B: podaj datę urodzenia Beneficjenta.';
        if (trim((string)($v['strona_email'] ?? '')) !== '' && !filter_var(trim((string)$v['strona_email']), FILTER_VALIDATE_EMAIL)) $err[] = 'Adres e-mail Strony Umowy jest nieprawidłowy.';
        $pesel = preg_replace('/\s+/', '', (string)($v['strona_pesel'] ?? ''));
        if ($pesel !== '' && !self::peselOk($pesel)) $err[] = 'PESEL Strony Umowy ma nieprawidłową sumę kontrolną albo długość.';
        return $err;
    }

    /**
     * Przed złożeniem PDF do podpisu: wpis rejestru (numer WU i RU nadawane raz), dane strony; numer trafia do wartości dokumentu,
     * żeby był w treści umowy. Zwraca wartości po uzupełnieniu numeru.
     */
    public static function beforeSend(int $docId, array $values, array $me): array
    {
        self::migrate();
        $row = db_one("SELECT * FROM " . self::TABLE . " WHERE gen_doc_id = ?", [$docId]);
        $now = date('Y-m-d H:i:s');
        $data = [
            'data_zawarcia' => (string)($values['data_zawarcia'] ?? '') ?: null,
            'strona_umowy'  => mb_substr(trim((string)($values['strona_nazwa'] ?? '')), 0, 190),
            'wariant'       => ($values['wariant'] ?? 'A') === 'B' ? 'B' : 'A',
            'beneficjent'   => mb_substr(trim((string)(($values['wariant'] ?? 'A') === 'B' ? ($values['benef_nazwa'] ?? '') : ($values['strona_nazwa'] ?? ''))), 0, 190),
            'email'         => mb_substr(trim((string)($values['strona_email'] ?? '')), 0, 190),
            'telefon'       => mb_substr(trim((string)($values['strona_telefon'] ?? '')), 0, 40),
            'program'       => mb_substr(trim((string)($values['program'] ?? '')), 0, 255),
            'partner'       => mb_substr(trim((string)($values['partner'] ?? '')), 0, 120),
            'updated_at'    => $now,
        ];
        if (!$row) {
            $numer = trim((string)($values['numer_umowy'] ?? '')) ?: self::nextNumber();
            $reg = ['numer_umowy' => $numer, 'opiekun' => (string)($me['name'] ?? ''), 'status' => 'projekt', 'gen_doc_id' => $docId,
                    'created_by' => (int)($me['id'] ?? 0) ?: null, 'created_at' => $now];
            assign_nr_rejestru($reg);   // RU/NNNN/RRRR/inicjały opiekuna — numeracja globalna (includes/functions.php)
            $id = db_insert(self::TABLE, $data + $reg);
            $row = self::find($id);
            if (function_exists('audit_log')) { try { audit_log('umowy_weryfikacja.create', ['id' => $id, 'nr' => $reg['nr_rejestru'], 'numer' => $numer], (int)($me['id'] ?? 0) ?: null); } catch (\Throwable $e) {} }
        } else {
            db_update(self::TABLE, $data, (int)$row['id']);
        }
        if ((string)($values['numer_umowy'] ?? '') !== (string)$row['numer_umowy']) {
            $values['numer_umowy'] = (string)$row['numer_umowy'];
            $doc = DocGenStore::document($docId);
            DocGenStore::saveDocument($docId, (int)$doc['template_id'], (string)$doc['title'], $values, (string)$doc['status'], 0, '');
        }
        return $values;
    }

    public static function afterSend(int $docId, int $envId): void
    {
        db_exec("UPDATE " . self::TABLE . " SET esign_id = ?, status = 'do podpisu', updated_at = ? WHERE gen_doc_id = ?", [$envId, date('Y-m-d H:i:s'), $docId]);
    }

    /** Hak ESign (CONTRACT_REGISTRY_EXTRA['weryfikacja']['esign_hook']): po zawarciu umowy zestawienie dostępów, koperty upoważnień. */
    public static function onEsign(int $envId, string $envStatus): void
    {
        require_once __DIR__ . '/WeryfikacjaAccess.php';
        self::migrate();
        $row = db_one("SELECT id FROM " . self::TABLE . " WHERE esign_id = ?", [$envId]);
        if ($row && $envStatus === 'podpisana') { WeryfikacjaAccess::issueSummary((int)$row['id']); return; }
        WeryfikacjaAccess::onAuthorizationEsign($envId, $envStatus);
    }

    /** Kolejny numer umowy WU/NNN/RRRR (licznik roczny, najwyższy + 1). */
    public static function nextNumber(): string
    {
        $y = date('Y');
        $max = 0;
        foreach (db_all("SELECT numer_umowy FROM " . self::TABLE . " WHERE numer_umowy LIKE ?", ['WU/%/' . $y]) as $r)
            if (preg_match('#^WU/(\d+)/#', (string)$r['numer_umowy'], $m)) $max = max($max, (int)$m[1]);
        return sprintf('WU/%03d/%s', $max + 1, $y);
    }

    private static function peselOk(string $p): bool
    {
        if (!preg_match('/^\d{11}$/', $p)) return false;
        $w = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3]; $s = 0;
        for ($i = 0; $i < 10; $i++) $s += $w[$i] * (int)$p[$i];
        return (10 - $s % 10) % 10 === (int)$p[10];
    }
}
