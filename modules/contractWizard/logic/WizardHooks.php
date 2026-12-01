<?php
declare(strict_types=1);

/**
 * modules/contractWizard/logic/WizardHooks.php — haki kreatora umów dla wzorów, które mają własny rejestr (numeracja, wpis w RU).
 * Klasa haka: validate(array $values): array (błędy), beforeSend(int $docId, array $values, array $me): array (wartości, np. z numerem
 * umowy — trafiają do PDF), afterSend(int $docId, int $envelopeId): void. Nowy typ = jedna linia w HOOKS.
 */
final class WizardHooks
{
    /** slug wzoru => [plik względem modules/, klasa] */
    private const HOOKS = [
        'umowa-weryfikacja-uprawnien' => ['umowyWeryfikacja/lib/WeryfikacjaRegistry.php', 'WeryfikacjaRegistry'],
    ];

    /** Nazwa klasy haka dla wzoru albo null. */
    public static function for(string $slug): ?string
    {
        $h = self::HOOKS[$slug] ?? null;
        if (!$h) return null;
        require_once dirname(__DIR__, 2) . '/' . $h[0];
        return $h[1];
    }
}
