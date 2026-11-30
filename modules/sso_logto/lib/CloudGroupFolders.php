<?php
declare(strict_types=1);

/**
 * modules/sso_logto/lib/CloudGroupFolders.php — foldery zespołowe Nextclouda (aplikacja groupfolders, API OCS pod
 * /index.php/apps/groupfolders/folders, wersja 23 na atlas.feer.org.pl). Konto API SZO musi być administratorem chmury.
 * Używa CloudActionFolders (folder „Projekty/{działanie}” dla grupy szo-dzialanie-{id}).
 */
require_once __DIR__ . '/CloudApi.php';

final class CloudGroupFolders
{
    private const BASE = '/index.php/apps/groupfolders/folders';

    /** Pełne prawa grupy: odczyt, zapis, tworzenie, usuwanie, udostępnianie. */
    public const PERM_ALL = 31;

    public function __construct(private CloudApi $api) {}

    /** Wszystkie foldery: [id => ['id', 'mount' => ścieżka, 'groups' => [gid => prawa]]]. */
    public function all(): array
    {
        $out = [];
        foreach ($this->api->ocsAt('GET', self::BASE) as $f) {
            if (!is_array($f) || !isset($f['id'])) continue;
            $groups = [];
            foreach ((array)($f['groups'] ?? []) as $gid => $perm) $groups[(string)$gid] = (int)(is_array($perm) ? ($perm['permissions'] ?? 0) : $perm);
            $out[(int)$f['id']] = ['id' => (int)$f['id'], 'mount' => (string)($f['mount_point'] ?? ''), 'groups' => $groups];
        }
        return $out;
    }

    /** Nowy folder; zwraca jego id. */
    public function create(string $mount): int
    {
        $d = $this->api->ocsAt('POST', self::BASE, ['mountpoint' => $mount]);
        $id = (int)($d['id'] ?? 0);
        if ($id <= 0) throw new CloudApiException('Chmura nie zwróciła numeru nowego folderu „' . $mount . '”.');
        return $id;
    }

    /** Dostęp grupy z prawami (dodaje grupę, gdy jej nie ma). */
    public function grant(int $id, string $gid, int $perms = self::PERM_ALL, bool $hasGroup = false): void
    {
        if (!$hasGroup) $this->api->ocsAt('POST', self::BASE . '/' . $id . '/groups', ['group' => $gid]);
        $this->api->ocsAt('POST', self::BASE . '/' . $id . '/groups/' . rawurlencode($gid), ['permissions' => $perms]);
    }

    public function rename(int $id, string $mount): void
    {
        $this->api->ocsAt('POST', self::BASE . '/' . $id . '/mountpoint', ['mountpoint' => $mount]);
    }
}
