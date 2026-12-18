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
    'porozumienie'      => ['Porozumienie / umowa o praktykę', 'praktyka-porozumienie'],
    'oswiadczenie_rodo' => ['Oświadczenie RODO', 'praktyka-oswiadczenie-rodo'],
    'oswiadczenie_bhp'  => ['Oświadczenie BHP', 'praktyka-oswiadczenie-bhp'],
    'zaswiadczenie'     => ['Zaświadczenie o odbyciu praktyki', 'praktyka-zaswiadczenie'],
    'opinia'            => ['Opinia / referencje', 'praktyka-opinia'],
];
/** Statusy, w których praktykant ma „aktywną” praktykę w panelu WWW. */
const INTERNSHIP_ACTIVE = ['zaakceptowane', 'umowa', 'w_trakcie'];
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
    if (function_exists('szo_schema_current') && szo_schema_current('internships_migrate', $sql)) return;
    db()->exec((string)file_get_contents($sql));
}

function internshipsUploadDir(int $internshipId = 0): string
{
    $base = (defined('UPLOAD_DIR') ? rtrim(UPLOAD_DIR, '/') . '/' : dirname(__DIR__, 3) . '/uploads/') . 'internships/';
    $dir = $internshipId > 0 ? $base . $internshipId . '/' : $base;
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir;
}
