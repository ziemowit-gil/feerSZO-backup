<?php
/**
 * modules/internships/lib/internshipsSchema.php — schemat i słowniki modułu „Praktyki i Staże”.
 * Tabele: sql/001_internships.sql (jedno źródło prawdy, idempotentne). Bramka szo_schema_current() = raz na zmianę pliku.
 */
declare(strict_types=1);

const INTERNSHIP_TYPES = [
    'praktyka_studencka' => 'Praktyka studencka',
    'praktyka_szkolna'   => 'Praktyka szkolna',
    'staz_pup'           => 'Staż z PUP',
    'staz_projektowy'    => 'Staż projektowy',
];
const INTERNSHIP_STATUSES = [
    'nowe' => 'Nowe zgłoszenie', 'rozmowa' => 'Rozmowa', 'zaakceptowane' => 'Zaakceptowane', 'umowa' => 'Umowa / porozumienie',
    'w_trakcie' => 'W trakcie', 'zakonczone' => 'Zakończone', 'odrzucone' => 'Odrzucone', 'anulowane' => 'Anulowane',
];
/** Dozwolone przejścia statusów (maszyna stanów procesu). */
const INTERNSHIP_FLOW = [
    'nowe'          => ['rozmowa', 'zaakceptowane', 'odrzucone', 'anulowane'],
    'rozmowa'       => ['zaakceptowane', 'odrzucone', 'anulowane'],
    'zaakceptowane' => ['umowa', 'anulowane'],
    'umowa'         => ['w_trakcie', 'anulowane'],
    'w_trakcie'     => ['zakonczone', 'anulowane'],
    'zakonczone'    => [],
    'odrzucone'     => ['nowe'],
    'anulowane'     => [],
];
const INTERNSHIP_WORK_MODES = ['stacjonarnie' => 'Stacjonarnie', 'zdalnie' => 'Zdalnie', 'hybrydowo' => 'Hybrydowo'];
const INTERNSHIP_DOC_KINDS = [
    'podanie'           => ['Podanie do Zarządu FEER', 'praktyka-podanie'],
    'porozumienie'      => ['Porozumienie / umowa o praktykę', 'praktyka-porozumienie'],
    'oswiadczenie_rodo' => ['Oświadczenie RODO', 'praktyka-oswiadczenie-rodo'],
    'oswiadczenie_bhp'  => ['Oświadczenie BHP', 'praktyka-oswiadczenie-bhp'],
    'zaswiadczenie'     => ['Zaświadczenie o odbyciu praktyki', 'praktyka-zaswiadczenie'],
    'opinia'            => ['Opinia / referencje', 'praktyka-opinia'],
];
/** Statusy, w których praktykant ma „aktywną” praktykę w panelu WWW. */
const INTERNSHIP_ACTIVE = ['zaakceptowane', 'umowa', 'w_trakcie'];
/** Statusy, w których działa panel WWW (gdy portal_access = 1); przed przyjęciem kandydat widzi tylko dokumenty (podanie). */
const INTERNSHIP_PORTAL = ['nowe', 'rozmowa', 'zaakceptowane', 'umowa', 'w_trakcie'];
/** Dni na dosłanie oryginału po wgraniu skanu i adres do korespondencji. */
const INTERNSHIP_ORIGINAL_DAYS = 7;
const INTERNSHIP_POSTAL_ADDRESS = 'Fundacja FEER, ul. Zamknięta 10/1.5, 30-554 Kraków';
/** Miesiące przechowywania danych kandydata odrzuconego / anulowanego (domyślne retention_until). */
const INTERNSHIP_RETENTION_MONTHS = 6;

function internshipsMigrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    require_once dirname(__DIR__, 2) . '/doc_generator/logic/docGenStore.php';
    DocGenStore::migrate();   // gen_documents (FK) + wzory dokumentów praktyk z modules/doc_generator/templates/
    $sql = __DIR__ . '/../sql/001_internships.sql';
    if (!function_exists('szo_schema_current') || !szo_schema_current('internships_migrate', $sql)) db()->exec((string)file_get_contents($sql));
    internshipsMigrateDocs();
}

/** 2026-12: istniejąca tabela internship_documents → rodzaj 'podanie' w CHECK + kolumny skanu (SQLite: przebudowa tabeli). */
function internshipsMigrateDocs(): void
{
    $main = (string)(db_one("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'internships'")['sql'] ?? '');
    if ($main !== '' && !str_contains($main, 'ezd_sprawa_id')) {
        try { db()->exec("ALTER TABLE internships ADD COLUMN ezd_sprawa_id INTEGER REFERENCES ezd_sprawy(id) ON DELETE SET NULL"); } catch (\Throwable $e) { error_log('internships migrate: ' . $e->getMessage()); }
    }
    $ddl = (string)(db_one("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'internship_documents'")['sql'] ?? '');
    if ($ddl === '' || str_contains($ddl, "'podanie'")) return;
    $pdo = db();
    $cols = 'id, internship_id, kind, gen_document_id, ezd_sprawa_id, title, file_path, sha256, registry_code, signature_status, shared, created_by, created_at';
    $pdo->beginTransaction();
    try {
        $pdo->exec("ALTER TABLE internship_documents RENAME TO internship_documents_old");
        $pdo->exec("DROP INDEX IF EXISTS idx_internship_docs_i");
        $pdo->exec((string)preg_replace('/.*?(CREATE TABLE IF NOT EXISTS internship_documents \\(.*?\\);).*/s', '$1', (string)file_get_contents(__DIR__ . '/../sql/001_internships.sql')));
        $pdo->exec("INSERT INTO internship_documents ($cols) SELECT $cols FROM internship_documents_old");
        $pdo->exec("DROP TABLE internship_documents_old");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_internship_docs_i ON internship_documents(internship_id)");
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('internships migrate docs: ' . $e->getMessage());
    }
}

/** Numer praktyki nadawany przy zgłoszeniu: PRAKT/0001 (z id rekordu; powyżej 9999 — więcej cyfr). */
function internshipNumber(int $id): string
{
    return 'PRAKT/' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function internshipsUploadDir(int $internshipId = 0): string
{
    $base = (defined('UPLOAD_DIR') ? rtrim(UPLOAD_DIR, '/') . '/' : dirname(__DIR__, 3) . '/uploads/') . 'internships/';
    $dir = $internshipId > 0 ? $base . $internshipId . '/' : $base;
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir;
}
