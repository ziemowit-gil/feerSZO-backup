<?php
declare(strict_types=1);

/**
 * modules/ti_licencje_kursant/logic/ClaudeStud.php — Claude w Panelu Licencji kierowany do aplikacji „Zarządzaj subskrypcją Claude”
 * (stud-cloude.feer.org.pl, konta @stud.feer.org.pl; polecenie 2026-11-23: „W panelu licencji w SZO przekieruj Clauda do tego konta”).
 *
 * Kursant bez trwającego abonamentu Claude w SZO (requested / active / suspended) widzi na stronie Claude opis nowego procesu
 * zamiast wniosku z kontem @edu; kreator wniosku Claude odsyła na tę stronę. Abonamenty już działające w SZO (rozliczenia,
 * rezygnacja) zostają bez zmian. Administrator Licencji ma w menu link do panelu aplikacji.
 * Adres: ustawienie organizacji `claude_stud_url` (puste = DEFAULT_URL).
 *
 * Od 2026-12-01 Claude jest w Panelu Licencji domyślnie WYŁĄCZONY (przełącznik `lp_claude_on`, '1' włącza; Administrator Licencji
 * › Office: ceny i poczta › „Claude w Panelu Licencji”). Wyłączony: bez kafla, zakładki i strony Claude, kreator, Goodstack i wniosek
 * o Claude odsyłają na start z odnośnikiem do aplikacji. Wyjątek: osoba z trwającym abonamentem w SZO (visible()) dalej widzi stronę
 * Claude, ale tylko stan, opłaty, dokumenty, dane do faktury i rezygnację. Wniosek o pocztę kursanta (?rodzaj=konto) działa zawsze.
 */
final class ClaudeStud
{
    public const DEFAULT_URL = 'https://stud-cloude.feer.org.pl';

    public static function url(string $path = ''): string
    {
        $base = trim((string)(function_exists('org_setting') ? org_setting('claude_stud_url') : ''));
        return rtrim($base !== '' ? $base : self::DEFAULT_URL, '/') . '/' . ltrim($path, '/');
    }

    /** Czy uczestnik ma w SZO trwający abonament Claude albo zakończony z nieopłaconą należnością (wtedy zostaje dotychczasowa strona z rozliczeniami). */
    public static function hasLegacySubscription(int $cid): bool
    {
        try {
            $sub = ClaudeBilling::forClient($cid, false, 'claude');
        } catch (\Throwable $e) {
            return false;
        }
        if ($sub === null) return false;
        if (in_array($sub['status'], ['requested', 'active', 'suspended'], true)) return true;
        // abonament zakończony, ale z nieopłaconą należnością: strona Claude zostaje, żeby uczestnik widział i zapłacił opłatę
        try {
            return (bool)db_one("SELECT 1 FROM claude_charges WHERE subscription_id = ? AND status = 'pending' LIMIT 1", [(int)$sub['id']]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Czy Claude jest włączony w Panelu Licencji (ustawienie lp_claude_on, domyślnie wyłączony). */
    public static function panelOn(): bool
    {
        return trim((string)(function_exists('org_setting') ? org_setting('lp_claude_on') : '')) === '1';
    }

    /** Czy uczestnik widzi stronę Claude w panelu: przy włączonym przełączniku każdy, przy wyłączonym tylko z trwającym abonamentem w SZO. */
    public static function visible(int $cid): bool
    {
        return self::panelOn() || self::hasLegacySubscription($cid);
    }

    /** Czy strona Claude tego uczestnika prowadzi do nowej aplikacji. */
    public static function redirects(int $cid): bool
    {
        return !self::hasLegacySubscription($cid);
    }
}
