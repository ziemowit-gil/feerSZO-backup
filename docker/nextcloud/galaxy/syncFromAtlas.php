<?php
/**
 * docker/nextcloud/galaxy/syncFromAtlas.php — konta i grupy z atlas.feer.org.pl (webh) na galaxy.feer.org.pl (MyDevil s89).
 * Na serwerze: ~/nextcloud-galaxy/bin/syncFromAtlas.php, cron co 15 min (blok # nextcloud-galaxy).
 *
 * Decyzja 2026-11-30: wszyscy mają konta na obu serwerach, logowanie tylko przez Logto (ten sam login z custom_data.nc_uid),
 * więc hasło lokalne na galaxy jest losowe i nieużywane. SZO zakłada konta na atlasie (sso_cloud_url), ten skrypt je powiela.
 *   - brakujące konto: user:add z losowym hasłem, nazwa, e-mail, grupy; limit domyślny galaxy (10 GB);
 *   - konto wyłączone na atlasie albo usunięte z atlasa: wyłączane na galaxy (nigdy nie kasujemy plików);
 *   - grupy: tworzy brakujące, dopisuje i wypisuje członków (tylko konta synchronizowane, bez grupy admin);
 *   - konta techniczne atlasa (SKIP) i bez e-maila pomijane.
 * Atlas czytany przez SSH kluczem ~/.ssh/szo_webh_ed25519 (occ user:list / group:list, tylko odczyt).
 *   php84 syncFromAtlas.php [--dry-run]
 */
if (PHP_SAPI !== 'cli') exit(1);
$dry = in_array('--dry-run', $argv, true);
$home = rtrim((string)getenv('HOME'), '/') ?: '/usr/home/feer';
const SKIP = ['administrator', 'szo-api', 'ezdmigracja'];
const SKIP_GROUPS = ['admin', 'guest_app'];
$ssh = ['ssh', '-p', '9022', '-i', $home . '/.ssh/szo_webh_ed25519', '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', 'u283683@web-008.webh.cloud', '--'];
$atlasOcc = 'php /var/www/u283683/data/www/atlas.feer.org.pl/occ';
$localOcc = [$home . '/nextcloud-galaxy/bin/occ'];

function run(array $argv, array $env = []): array
{
    $p = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env ? $env + getenv() : null);
    if (!is_resource($p)) return [1, '', 'proc_open'];
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), (string)$out, (string)$err];
}
function json(array $r, string $what): array
{
    [$code, $out, $err] = $r;
    $j = json_decode(trim($out), true);
    if ($code !== 0 || !is_array($j)) { fwrite(STDERR, date('Y-m-d H:i:s') . " BŁĄD {$what}: kod {$code} " . substr(trim($out . ' ' . $err), 0, 300) . "\n"); exit(2); }
    return $j;
}
$log = static function (string $m) { echo date('Y-m-d H:i:s'), ' ', $m, "\n"; };
$occ = static function (array $args, array $env = []) use ($localOcc, $dry, $log): bool {
    if ($dry) { $log('[próba] occ ' . implode(' ', $args)); return true; }
    [$code, $out, $err] = run(array_merge($localOcc, $args), $env);
    if ($code !== 0) $log('BŁĄD occ ' . $args[0] . ' ' . ($args[1] ?? '') . ': ' . substr(trim($out . ' ' . $err), 0, 300));
    return $code === 0;
};

$aUsers = json(run(array_merge($ssh, [$atlasOcc . ' user:list --info --output=json'])), 'atlas user:list');
$aGroups = json(run(array_merge($ssh, [$atlasOcc . ' group:list --output=json'])), 'atlas group:list');
$gUsers = json(run(array_merge($localOcc, ['user:list', '--info', '--output=json'])), 'galaxy user:list');
$gGroups = json(run(array_merge($localOcc, ['group:list', '--output=json'])), 'galaxy group:list');

$sync = [];
foreach ($aUsers as $uid => $i) {
    $uid = (string)$uid;
    if (in_array($uid, SKIP, true) || trim((string)($i['email'] ?? '')) === '') continue;
    $sync[$uid] = $i;
}
$n = ['new' => 0, 'off' => 0, 'on' => 0, 'grp' => 0, 'add' => 0, 'rm' => 0];

foreach ($sync as $uid => $i) {
    $enabled = ($i['enabled'] ?? true) !== false;
    if (!isset($gUsers[$uid])) {
        if (!$enabled) continue;
        $env = ['OC_PASS' => bin2hex(random_bytes(24))];
        if ($occ(['user:add', '--password-from-env', '--display-name=' . (string)($i['display_name'] ?? $uid), $uid], $env)) {
            $occ(['user:modify', $uid, 'email', (string)$i['email']]);
            $log("nowe konto {$uid}"); $n['new']++;
            $gUsers[$uid] = ['enabled' => true, 'groups' => []];
        }
        continue;
    }
    $gEnabled = ($gUsers[$uid]['enabled'] ?? true) !== false;
    if ($enabled !== $gEnabled) {
        if ($occ([$enabled ? 'user:enable' : 'user:disable', $uid])) { $log(($enabled ? 'włączone ' : 'wyłączone ') . $uid); $n[$enabled ? 'on' : 'off']++; }
    }
}
// konta usunięte z atlasa → wyłączyć na galaxy (pliki zostają)
foreach ($gUsers as $uid => $i) {
    $uid = (string)$uid;
    if (in_array($uid, SKIP, true) || isset($aUsers[$uid])) continue;
    if (($i['enabled'] ?? true) !== false && ($i['backend'] ?? 'Database') === 'Database' && !in_array('admin', $i['groups'] ?? [], true)) {
        if ($occ(['user:disable', $uid])) { $log("wyłączone {$uid} (nie ma go na atlasie)"); $n['off']++; }
    }
}
// grupy
foreach ($aGroups as $g => $members) {
    $g = (string)$g;
    if (in_array($g, SKIP_GROUPS, true)) continue;
    if (!array_key_exists($g, $gGroups)) { if ($occ(['group:add', $g])) { $n['grp']++; $gGroups[$g] = []; } }
    $want = array_values(array_intersect(array_map('strval', $members), array_keys($sync)));
    $have = array_map('strval', $gGroups[$g] ?? []);
    foreach (array_diff($want, $have) as $uid) if (isset($gUsers[$uid]) && $occ(['group:adduser', $g, $uid])) $n['add']++;
    foreach (array_diff($have, $want) as $uid) if (isset($sync[$uid]) || !isset($aUsers[$uid])) { if (!in_array($uid, SKIP, true) && $occ(['group:removeuser', $g, $uid])) $n['rm']++; }
}
$log(sprintf('atlas→galaxy: kont %d, nowe %d, wyłączone %d, włączone %d, nowe grupy %d, dopisani %d, wypisani %d%s',
    count($sync), $n['new'], $n['off'], $n['on'], $n['grp'], $n['add'], $n['rm'], $dry ? ' (próba)' : ''));
