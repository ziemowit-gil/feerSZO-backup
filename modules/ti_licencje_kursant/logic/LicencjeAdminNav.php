<?php
declare(strict_types=1);

/**
 * modules/ti_licencje_kursant/logic/LicencjeAdminNav.php — pozycje menu Administratora Licencji (Panel Licencji): [adres, etykieta, klucz bieżącej strony, grupa, podpis].
 * Grupa (4. pole) składa pozycje w rozwijane menu boczne (sideNav → _top.php, <details>); poziomy pasek Bootstrap (_admin_nav_bs.php) jest płaski.
 */
require_once __DIR__ . '/ClaudeStud.php';

final class LicencjeAdminNav
{
    public static function items(): array
    {
        $b = '/licencje/';
        $i = [
            [$b . '?_route=' . rawurlencode('/admin'), 'Uczestnicy', 'admin', '', 'Dostęp, konto Office'],
            [$b . 'licencjeKursantow.php', 'Programy i klucze', 'licencjeKursantow.php', 'Licencje', 'Licencje programów'],
            [$b . 'licencjeFundacji.php', 'Pula licencji Fundacji', 'licencjeFundacji.php', 'Licencje', 'Licencje FEER'],
            [$b . 'licencjeDydaktyczne.php', 'Licencje AM5 / AM7 i operacje', 'licencjeDydaktyczne.php', 'Licencje', 'Materiały i Office'],
            [$b . 'licencjeDydaktyczne.php?_route=' . rawurlencode('/korekty'), 'Korekty AMSK', 'licencjeDydaktyczne.php?_route=%2Fkorekty', 'Licencje', 'Poprawki spraw'],
            [$b . 'claudeAbonament.php', 'Płatne licencje', 'claudeAbonament.php', 'Płatne usługi i ceny', 'Abonamenty i ceny'],
            [ClaudeStud::url('admin/'), 'Claude: konta @stud', '', 'Płatne usługi i ceny', 'Aplikacja stud-cloude'],   // aplikacja „Zarządzaj subskrypcją Claude”
            [$b . '?_route=' . rawurlencode('/admin/ceny-office'), 'Office: ceny i poczta', 'ceny-office', 'Płatne usługi i ceny', 'A3, A5, Outlook, Claude'],
            [$b . '?_route=' . rawurlencode('/admin/dysk'), 'Dysk Online: pakiety', 'dysk', 'Płatne usługi i ceny', 'Pilotaż, sdata'],
        ];
        if (trim((string)(function_exists('org_setting') ? org_setting('ant1_enabled') : '')) === '1') $i[] = [$b . 'licencjeDydaktyczne.php?_route=' . rawurlencode('/ant1'), 'Dostęp do Claude (ANT1)', '', 'Licencje', 'Wnioski ANT1'];
        $i[] = [$b . 'logout.php', 'Wyloguj', '', '', '', 'logout'];   // tylko poziomy pasek Bootstrap; menu boczne ma przycisk „Wyloguj” w nagłówku
        return $i;
    }

    /** Krótkie opisy grup menu bocznego (podpis pod nazwą grupy). */
    private const GROUP_SUB = ['Licencje' => 'Programy i wnioski', 'Płatne usługi i ceny' => 'Ceny i abonamenty'];

    /**
     * Menu boczne (_top.php) z grupami: pozycja [adres, etykieta, plakietka, pilne, bieżąca, podpis] albo ['group' => nazwa, 'sub' => podpis, 'items' => [...]].
     * Bez „Wyloguj” (nagłówek ma przycisk POST lk.admin.logout).
     */
    public static function sideNav(string $curKey): array
    {
        $nav = []; $at = [];
        foreach (self::items() as $x) {
            if (($x[5] ?? '') === 'logout') continue;
            $it = [$x[0], $x[1], '', false, $x[2] !== '' && $x[2] === $curKey, (string)($x[4] ?? '')];
            $g = (string)($x[3] ?? '');
            if ($g === '') { $nav[] = $it; continue; }
            if (!isset($at[$g])) { $at[$g] = count($nav); $nav[] = ['group' => $g, 'sub' => self::GROUP_SUB[$g] ?? '', 'items' => []]; }
            $nav[$at[$g]]['items'][] = $it;
        }
        return $nav;
    }
}
