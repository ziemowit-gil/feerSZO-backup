<?php
/**
 * modules/doc_registry/lib/DocPurpose.php — przeznaczenie wydruku: dokument do EZD czy do użytku wewnętrznego.
 *
 *   ezd — kod QR + Code128 i numer w rejestrze dokumentów (jak dotąd),
 *   wew — bez kodów i bez wpisu w rejestrze dokumentów.
 *
 * Wybór niesie parametr ?cel=ezd|wew. Bez niego, przy RĘCZNYM wydruku (GET pracownika zalogowanego w SZO), pierwsze
 * wywołanie DocRegistry::printCodes/footerCodes pokazuje pytanie zamiast dokumentu. Bez pytania (zawsze 'ezd'):
 * CLI i cron, POST (wysyłki, podpis, zapis do EZD), AJAX/JSON, API, panele kursanta, wolontariusza, kontrahenta,
 * konto osoby (tozsamosc) i konta tylko-oświadczenie. Kod, który sam wie, czego chce: DocPurpose::with('ezd', fn() => …) (zapis do EZD, wysyłka, podpis).
 */
final class DocPurpose
{
    private static ?string $cel = null;

    /** Ścieżki, na których nie pytamy (wydruki osób spoza kadry albo automaty). */
    private const NO_ASK_PATHS = ['/api/', '/panel/', '/karty30/ti/kursant/', '/kursantApp/', '/tozsamosc/', '/portal_kontrahenta/',
        '/platnosci/', '/uczestnik/', '/weryfikuj/', '/espis/', '/zlecenie/konto', '/cron', '/webhook'];

    public static function set(string $cel): void { self::$cel = $cel === 'wew' ? 'wew' : 'ezd'; }

    /** Wykonuje $fn z wymuszonym przeznaczeniem (np. dokument zapisywany do EZD albo wysyłany na zewnątrz zawsze z kodami). */
    public static function with(string $cel, callable $fn): mixed
    {
        $prev = self::$cel;
        self::set($cel);
        try { return $fn(); } finally { self::$cel = $prev; }
    }

    /** 'ezd' albo 'wew'; gdy trzeba zapytać — wyświetla pytanie i kończy żądanie. */
    public static function get(): string
    {
        $c = self::chosen();
        if ($c !== null) return self::$cel = $c;
        if (!self::shouldAsk()) return self::$cel = 'ezd';
        self::ask();
    }

    /**
     * Wybór już dokonany (bez pytania): ustawiony w kodzie, ?cel= albo odziedziczony z wydruku, z którego przyszło żądanie
     * (Referer z tej samej domeny z cel=…) — link „Pobierz PDF” / „Word” na wydruku nie pyta drugi raz. null = brak wyboru.
     */
    public static function chosen(): ?string
    {
        if (self::$cel !== null) return self::$cel;
        $c = (string)($_GET['cel'] ?? '');
        if ($c === 'ezd' || $c === 'wew') return $c;
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($ref !== '' && strcasecmp((string)parse_url($ref, PHP_URL_HOST), (string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) === 0) {
            parse_str((string)parse_url($ref, PHP_URL_QUERY), $q);
            $c = (string)($q['cel'] ?? '');
            if ($c === 'ezd' || $c === 'wew') return $c;
        }
        return null;
    }

    /** Dopisek do linku z wydruku do innego wydruku: '&cel=ezd' / '&cel=wew' albo '' (gdy wyboru nie było). $sep = '?' dla adresu bez parametrów. */
    public static function q(string $sep = '&'): string
    {
        $c = self::chosen();
        return $c === null ? '' : $sep . 'cel=' . $c;
    }

    public static function shouldAsk(): bool
    {
        if (PHP_SAPI === 'cli' || defined('DOC_PURPOSE_NO_ASK')) return false;
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;
        if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') return false;
        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        if ($accept !== '' && str_contains($accept, 'application/json') && !str_contains($accept, 'text/html')) return false;
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        foreach (self::NO_ASK_PATHS as $p) if (str_contains($path, $p)) return false;
        // Panel dydaktyka ma własną sesję: pytamy pracowników (is_staff), nie prowadzących spoza kadry
        if (str_contains($path, '/karty30/ti/dydaktyk/')) {
            $d = function_exists('dyd_current') ? dyd_current() : null;
            return $d !== null && !empty($d['is_staff']);
        }
        if (!function_exists('current_user')) return false;
        $u = current_user();
        if (!$u) return false;
        if (function_exists('is_osw_only') && is_osw_only()) return false;
        return true;
    }

    /** Adres bieżącej strony z ustawionym ?cel=. */
    public static function url(string $cel): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $parts = parse_url($uri);
        parse_str($parts['query'] ?? '', $q);
        $q['cel'] = $cel;
        return ($parts['path'] ?? '/') . '?' . http_build_query($q);
    }

    /** Pytanie o przeznaczenie: osobna strona, a gdy część wydruku już wyszła do przeglądarki — nakładka na nią. */
    private static function ask(): never
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $box = '<div class="dp-box" role="dialog" aria-modal="true" aria-labelledby="dp-t">'
             . '<h1 id="dp-t">Do czego jest ten dokument?</h1>'
             . '<a class="dp-btn dp-main" id="dp-first" href="' . $e(self::url('ezd')) . '"><strong>Dokument do EZD</strong>'
             . '<span>Z kodem QR i kodem kreskowym, z numerem w rejestrze dokumentów</span></a>'
             . '<a class="dp-btn" href="' . $e(self::url('wew')) . '"><strong>Do użytku wewnętrznego</strong>'
             . '<span>Bez kodów i bez wpisu w rejestrze dokumentów</span></a>'
             . '<p><a href="javascript:history.back()">Wróć</a></p></div>';
        $css = '<style>.dp-wrap{position:fixed;inset:0;z-index:2147483647;background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;padding:16px;font:16px/1.4 Arial,Helvetica,sans-serif}'
             . '.dp-box{background:#fff;color:#111;border-radius:10px;padding:24px;max-width:30rem;width:100%;box-shadow:0 10px 30px rgba(0,0,0,.3)}'
             . '.dp-box h1{font-size:1.25rem;margin:0 0 16px}.dp-btn{display:block;text-decoration:none;border:2px solid #1E6DFF;color:#0b3d91;border-radius:8px;padding:12px 14px;margin-bottom:10px}'
             . '.dp-btn span{display:block;font-size:.9rem;color:#333}.dp-main{background:#1E6DFF;color:#fff}.dp-main span{color:#fff}'
             . '.dp-btn:hover{filter:brightness(.95)}.dp-btn:focus-visible,.dp-box a:focus-visible{outline:3px solid #111;outline-offset:2px}.dp-box p{margin:8px 0 0}</style>';
        $focus = '<script>document.getElementById("dp-first").focus();</script>';
        if (!headers_sent()) {
            while (ob_get_level() > 0) @ob_end_clean();
            header_remove('Content-Disposition');
            header_remove('Content-Length');
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
               . '<title>Przeznaczenie dokumentu</title>' . $css . '</head><body style="margin:0"><div class="dp-wrap">' . $box . '</div>' . $focus . '</body></html>';
        } else {
            while (ob_get_level() > 0) @ob_end_flush();
            echo $css . '<div class="dp-wrap">' . $box . '</div>' . $focus;
        }
        exit;
    }
}
