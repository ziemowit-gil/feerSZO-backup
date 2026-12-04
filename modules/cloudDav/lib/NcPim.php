<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sso_logto/lib/SsoConfig.php';

/**
 * modules/cloudDav/lib/NcPim.php — zapis kalendarzy i kontaktów do Nextcloud po stronie serwera (bez haseł użytkowników).
 *
 * Serwer chmury lokalny (SZO i Nextcloud na jednym koncie) albo zdalny przez SSH (atlas na webh.pl):
 * w trybie SSH skrypt i pliki idą przez scp do ~/.szo-pim na serwerze chmury i są tam kasowane po użyciu.
 *   - wydarzenia: occ calendar:import <uid> <uri> <plik> --supersede (Nextcloud 35; ten sam UID = nadpisanie);
 *   - kalendarz z nazwą, książka adresowa i karty vCard: modules/cloudDav/nc/szoNcPim.php uruchamiany PHP Nextclouda.
 * Ustawienia (settings, opcjonalne): cloud_occ_path (domyślnie ~/nextcloud/bin/occ), cloud_nc_php (/usr/local/bin/php84
 * albo bieżące PHP), cloud_nc_root (~/domains/{host chmury}/public_html). Testy: stałe PIM_OCC, PIM_NC_PHP, PIM_NC_ROOT
 * albo NcPim::$exec (atrapa uruchamiania).
 * Kilka serwerów: ustawienie cloud_pim_targets = JSON lista (od 2026-11-30 po wyłączeniu galaxy na prod tylko atlas)
 *   [{"name":"atlas","root":"/var/www/u283683/data/www/atlas.feer.org.pl","occ":"php /var/www/…/occ","php":"php",
 *     "ssh":"u283683@web-008.webh.cloud:9022","key":"~/.ssh/szo_webh_ed25519"},
 *    {"name":"galaxy","root":"~/domains/galaxy.feer.org.pl/public_html","occ":"~/nextcloud-galaxy/bin/occ"}]
 * PimImport importuje do każdego z nich (NcPim::use($t)); bez ustawienia jeden serwer jak dawniej.
 */
final class NcPim
{
    /** Atrapa w testach: fn(array $argv, int $timeout): array{0:int,1:string,2:string}. */
    public static ?\Closure $exec = null;

    /** Bieżący serwer chmury (element z targets()); null = ustawienia pojedyncze jak dawniej. */
    private static ?array $t = null;

    /** @return list<array{name:string,root?:string,occ?:string,php?:string,ssh?:string,key?:string}> */
    public static function targets(): array
    {
        $raw = function_exists('org_setting') ? trim(org_setting('cloud_pim_targets')) : '';
        $list = $raw !== '' ? json_decode($raw, true) : null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $i => $t) {
            if (!is_array($t)) continue;
            $t['name'] = (string)($t['name'] ?? ('serwer' . ($i + 1)));
            $out[] = $t;
        }
        return $out ?: [['name' => (string)(parse_url(SsoConfig::cloudUrl(), PHP_URL_HOST) ?: 'chmura')]];
    }

    public static function use(?array $t): void { self::$t = $t; }

    public static function name(): string { return (string)(self::$t['name'] ?? 'chmura'); }

    /** [user@host, port] albo null, gdy serwer lokalny. */
    private static function ssh(): ?array
    {
        $s = trim((string)(self::$t['ssh'] ?? ''));
        if ($s === '' || !preg_match('/^([A-Za-z0-9._-]+@[A-Za-z0-9.-]+)(?::(\d+))?$/', $s, $m)) return null;
        return [$m[1], (int)($m[2] ?? 22)];
    }

    private static function path(string $p): string
    {
        return self::ssh() ? $p : str_replace('~', self::home(), $p);
    }

    public static function home(): string
    {
        $h = (string)getenv('HOME');
        if ($h === '' && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) $h = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
        return rtrim($h, '/');
    }

    public static function occ(): string
    {
        if (defined('PIM_OCC')) return (string)PIM_OCC;
        if (!empty(self::$t['occ'])) return self::path((string)self::$t['occ']);
        $s = function_exists('org_setting') ? trim(org_setting('cloud_occ_path')) : '';
        return $s !== '' ? str_replace('~', self::home(), $s) : self::home() . '/nextcloud/bin/occ';
    }

    public static function php(): string
    {
        if (defined('PIM_NC_PHP')) return (string)PIM_NC_PHP;
        if (!empty(self::$t['php'])) return (string)self::$t['php'];
        if (self::ssh()) return 'php';
        $s = function_exists('org_setting') ? trim(org_setting('cloud_nc_php')) : '';
        if ($s !== '') return $s;
        return is_executable('/usr/local/bin/php84') ? '/usr/local/bin/php84' : PHP_BINARY;
    }

    public static function root(): string
    {
        if (defined('PIM_NC_ROOT')) return (string)PIM_NC_ROOT;
        if (!empty(self::$t['root'])) return rtrim(self::path((string)self::$t['root']), '/');
        $s = function_exists('org_setting') ? trim(org_setting('cloud_nc_root')) : '';
        if ($s !== '') return rtrim(str_replace('~', self::home(), $s), '/');
        $host = (string)parse_url(SsoConfig::cloudUrl(), PHP_URL_HOST);
        return self::home() . '/domains/' . ($host !== '' ? $host : 'nc.feer.org.pl') . '/public_html';
    }

    public static function script(): string
    {
        return dirname(__DIR__) . '/nc/szoNcPim.php';
    }

    /** Czy narzędzia chmury są na tym serwerze. */
    public static function available(): bool
    {
        if (self::$exec) return true;
        if (self::ssh()) return true;
        return is_file(self::occ()) && is_executable(self::occ()) && is_file(self::root() . '/lib/base.php');
    }

    /** Powód niedostępności (dla administratora). */
    public static function diagnose(): string
    {
        if (self::ssh()) {
            [$code, $out, $err] = self::run(['test', '-f', self::root() . '/lib/base.php'], 30);
            return $code === 0 ? '' : 'Serwer ' . self::name() . ' (SSH): brak Nextclouda w ' . self::root() . ' albo brak połączenia: ' . mb_substr(trim($out . ' ' . $err), 0, 200);
        }
        if (!is_file(self::occ())) return 'Brak occ w ' . self::occ() . ' (ustawienie cloud_occ_path).';
        if (!is_executable(self::occ())) return 'occ w ' . self::occ() . ' nie jest wykonywalny.';
        if (!is_file(self::root() . '/lib/base.php')) return 'Brak Nextclouda w ' . self::root() . ' (ustawienie cloud_nc_root).';
        return '';
    }

    /** @return array{id:int, created:bool} */
    public static function ensureCalendar(string $uid, string $uri, string $name, string $color = ''): array
    {
        $j = self::tool(['ensure-calendar', $uid, $uri, $name, $color]);
        return ['id' => (int)($j['id'] ?? 0), 'created' => !empty($j['created'])];
    }

    /** @return array{id:int, created:bool} */
    public static function ensureAddressbook(string $uid, string $uri, string $name): array
    {
        $j = self::tool(['ensure-addressbook', $uid, $uri, $name]);
        return ['id' => (int)($j['id'] ?? 0), 'created' => !empty($j['created'])];
    }

    /**
     * Subskrypcja kalendarza z odnośnika (kalendarz tylko do odczytu, Nextcloud odświeża go sam). Adres idzie plikiem
     * tymczasowym (przez scp przy chmurze zdalnej), nie w argumentach polecenia. @return array{id:int, created:bool}
     */
    public static function ensureSubscription(string $uid, string $uri, string $name, string $url, string $color = ''): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'szo-sub');
        file_put_contents($tmp, $url);
        chmod($tmp, 0600);
        try {
            $j = self::tool(['ensure-subscription', $uid, $uri, $name, $tmp, $color]);
        } finally {
            @unlink($tmp);
        }
        return ['id' => (int)($j['id'] ?? 0), 'created' => !empty($j['created'])];
    }

    public static function removeSubscription(string $uid, string $uri): bool
    {
        return !empty(self::tool(['remove-subscription', $uid, $uri])['removed']);
    }

    /** @return array{created:int, updated:int, failed:int, errors:list<string>} */
    public static function importVcards(string $uid, string $uri, string $file): array
    {
        $j = self::tool(['import-vcards', $uid, $uri, $file], 1800);
        return ['created' => (int)($j['created'] ?? 0), 'updated' => (int)($j['updated'] ?? 0), 'failed' => (int)($j['failed'] ?? 0), 'errors' => (array)($j['errors'] ?? [])];
    }

    /**
     * occ calendar:import z nadpisywaniem (--supersede), błędne pozycje pomija (--errors=0, --validation=1).
     * @return array{ok:bool, summary:string}
     */
    public static function importIcs(string $uid, string $uri, string $file): array
    {
        $file = self::push($file);
        [$code, $out, $err] = self::run([...self::occArgv(), 'calendar:import', $uid, $uri, $file, '--supersede', '--errors=0', '--validation=1', '--no-ansi', '--no-interaction'], 1800);
        $text = trim(preg_replace('/\e\[[0-9;]*m/', '', $out . "\n" . $err) ?? '');
        if ($code !== 0) throw new RuntimeException('occ calendar:import (kod ' . $code . '): ' . mb_substr($text, 0, 400));
        return ['ok' => true, 'summary' => mb_substr($text, 0, 1000)];
    }

    /**
     * CRM → chmura (modules/crmCloud): książka adresowa i kalendarz osoby według pliku JSON (szoNcPim.php crm-sync).
     * @return array{addressbook?:array, calendar?:array}
     */
    public static function crmSync(string $uid, string $file): array
    {
        $j = self::tool(['crm-sync', $uid, $file], 900);
        unset($j['ok']);
        return $j;
    }

    private static function tool(array $args, int $timeout = 300): array
    {
        if (self::ssh()) {
            if (in_array($args[0] ?? '', ['import-vcards'], true)) $args[3] = self::push((string)$args[3]);
            if (($args[0] ?? '') === 'crm-sync') $args[2] = self::push((string)$args[2]);
            if (($args[0] ?? '') === 'ensure-subscription') $args[4] = self::push((string)$args[4]);
            $script = self::push(self::script());
        } else {
            $script = self::script();
        }
        [$code, $out, $err] = self::run(array_merge([self::php(), '-d', 'apc.enable_cli=1', '-d', 'memory_limit=1G', $script, self::root()], $args), $timeout);
        $line = '';
        foreach (array_reverse(preg_split('/\r?\n/', trim($out)) ?: []) as $l) if (str_starts_with(trim($l), '{')) { $line = trim($l); break; }
        $j = $line !== '' ? json_decode($line, true) : null;
        if (!is_array($j)) throw new RuntimeException('narzędzie chmury (kod ' . $code . '): ' . mb_substr(trim($out . ' ' . $err), 0, 400));
        if (empty($j['ok'])) throw new RuntimeException('narzędzie chmury: ' . (string)($j['error'] ?? 'błąd'));
        return $j;
    }

    /** occ jako tablica argumentów („php /ścieżka/occ” albo sam skrypt occ). @return list<string> */
    private static function occArgv(): array
    {
        return preg_split('/\s+/', trim(self::occ())) ?: [self::occ()];
    }

    /** Pliki wysłane na serwer zdalny w tym przebiegu (kasowane w cleanupRemote()). */
    private static array $pushed = [];

    /** Plik lokalny → ścieżka na serwerze chmury (scp do ~/.szo-pim w trybie SSH; lokalnie bez zmian). */
    private static function push(string $local): string
    {
        $ssh = self::ssh();
        if (!$ssh || self::$exec) return $local;
        $remote = '.szo-pim/' . bin2hex(random_bytes(6)) . '-' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($local));
        [$c1, $o1, $e1] = self::run(['mkdir', '-p', '-m', '700', '.szo-pim'], 30);
        if ($c1 !== 0) throw new RuntimeException('SSH ' . self::name() . ': ' . mb_substr(trim($o1 . ' ' . $e1), 0, 300));
        [$c2, $o2, $e2] = self::exec(array_merge(['scp', '-q', '-P', (string)$ssh[1]], self::sshOpts(), [$local, $ssh[0] . ':' . $remote]), 300);
        if ($c2 !== 0) throw new RuntimeException('scp ' . self::name() . ': ' . mb_substr(trim($o2 . ' ' . $e2), 0, 300));
        self::$pushed[] = $remote;
        return $remote;
    }

    /** Usuwa pliki wysłane na serwer zdalny (wołane po każdym poleceniu). */
    private static function cleanupRemote(): void
    {
        if (!self::$pushed || !self::ssh()) { self::$pushed = []; return; }
        $files = self::$pushed;
        self::$pushed = [];
        $s = self::ssh();
        self::exec(array_merge(['ssh', '-p', (string)$s[1]], self::sshOpts(), [$s[0], '--', 'rm -f ' . implode(' ', array_map('escapeshellarg', $files))]), 30);
    }

    /** @return list<string> */
    private static function sshOpts(): array
    {
        $o = ['-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new', '-o', 'ConnectTimeout=20'];
        $k = trim((string)(self::$t['key'] ?? ''));
        if ($k !== '') { $o[] = '-i'; $o[] = str_replace('~', self::home(), $k); $o[] = '-o'; $o[] = 'IdentitiesOnly=yes'; }
        return $o;
    }

    /** Polecenie na serwerze chmury: lokalnie albo przez ssh (argumenty cytowane dla powłoki zdalnej). @return array{0:int,1:string,2:string} */
    private static function run(array $argv, int $timeout): array
    {
        if (self::$exec) return (self::$exec)($argv, $timeout);
        $s = self::ssh();
        if (!$s) return self::exec($argv, $timeout);
        $cmd = implode(' ', array_map(static fn($a) => preg_match('#^[A-Za-z0-9._/:=@%+-]+$#', (string)$a) ? (string)$a : escapeshellarg((string)$a), $argv));
        try {
            return self::exec(array_merge(['ssh', '-p', (string)$s[1]], self::sshOpts(), [$s[0], '--', $cmd]), $timeout);
        } finally {
            if (($argv[0] ?? '') !== 'mkdir') self::cleanupRemote();
        }
    }

    /** @return array{0:int,1:string,2:string} [kod wyjścia, stdout, stderr] — bez powłoki (tablica argumentów). */
    private static function exec(array $argv, int $timeout): array
    {
        $p = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) throw new RuntimeException('nie udało się uruchomić ' . basename((string)$argv[0]));
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $end = time() + $timeout;
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (!$st['running']) break;
            if (time() > $end) { proc_terminate($p); throw new RuntimeException(basename((string)$argv[0]) . ': przekroczony czas ' . $timeout . ' s'); }
            usleep(100000);
        }
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = (int)$st['exitcode'];
        proc_close($p);
        return [$code, $out, $err];
    }
}
