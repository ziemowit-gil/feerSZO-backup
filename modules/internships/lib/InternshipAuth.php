<?php
/**
 * modules/internships/lib/InternshipAuth.php — uwierzytelnienie panelu praktyki.feer.org.pl w REST API SZO.
 *
 * Dwie drogi (nagłówek Authorization: Bearer …):
 *  1) token dostępu Logto (JWT) wydany dla zasobu API praktyk — podpis sprawdzany kluczami JWKS Logto (ES256/384/512, RS256),
 *     do tego iss, aud (= ustawienie praktyki_api_resource), exp/nbf i zakres praktyki:self (Logto nadaje go rolą „praktykant”).
 *     sub → internships.logto_user_id; przy pierwszym wejściu dopasowanie po e-mailu konta Logto (Management API).
 *  2) osobisty token „ipk_…” wydany przez opiekuna w SZO (tabela internship_access_tokens, tylko SHA-256, z datą ważności).
 * W obu przypadkach praktyka musi mieć portal_access = 1 i aktywny status — wyłączenie przez Mietka/zmianę statusu działa od razu.
 *
 * Linki do pobrania dokumentów: HMAC-SHA256 (klucz pochodny od APP_KEY), ważne INTERNSHIP_LINK_TTL sekund, związane z praktyką.
 */
declare(strict_types=1);

require_once __DIR__ . '/internshipsSchema.php';
require_once dirname(__DIR__, 2) . '/sso_logto/lib/SsoConfig.php';

const INTERNSHIP_LINK_TTL = 600;

final class InternshipAuthException extends RuntimeException {}

final class InternshipAuth
{
    /** Praktyka zalogowanej osoby (po udanym authenticate()). */
    public static ?array $internship = null;
    public static string $method = '';
    public static string $subject = '';

    public static function resource(): string { return SsoConfig::get('praktyki_api_resource', 'https://szo.feer.org.pl/api/praktyki'); }
    public static function scope(): string    { return SsoConfig::get('praktyki_scope', 'praktyki:self'); }

    public static function bearer(): string
    {
        $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($h === '' && function_exists('apache_request_headers')) {
            $all = array_change_key_case((array)apache_request_headers(), CASE_LOWER);
            $h = (string)($all['authorization'] ?? '');
        }
        return stripos($h, 'Bearer ') === 0 ? trim(substr($h, 7)) : '';
    }

    /** Middleware API: ustawia self::$internship albo rzuca wyjątek (401/403). */
    public static function authenticate(): array
    {
        internshipsMigrate();
        $raw = self::bearer();
        if ($raw === '') throw new InternshipAuthException('Brak tokenu dostępu. Zaloguj się ponownie.', 401);
        if (str_starts_with($raw, 'ipk_')) {
            $t = db_one("SELECT * FROM internship_access_tokens WHERE token_hash = ?", [hash('sha256', $raw)]);
            if (!$t || $t['revoked_at'] !== null || strtotime((string)$t['expires_at']) < time()) throw new InternshipAuthException('Token jest nieważny lub wygasł.', 401);
            db()->prepare("UPDATE internship_access_tokens SET last_used_at = datetime('now') WHERE id = ?")->execute([(int)$t['id']]);
            $iid = (int)$t['internship_id'];
            self::$method = 'token';
            self::$subject = 'token#' . $t['id'];
        } elseif (substr_count($raw, '.') === 2) {
            $claims = self::verifyJwt($raw);
            self::$method = 'logto';
            self::$subject = (string)$claims['sub'];
            $iid = self::internshipForLogto(self::$subject);
        } else {
            throw new InternshipAuthException('Nieobsługiwany format tokenu.', 401);
        }
        $i = $iid ? InternshipService::find($iid) : null;
        if (!$i || (int)$i['portal_access'] !== 1 || !in_array($i['status'], INTERNSHIP_PORTAL, true) || $i['anonymized_at'] !== null) {
            throw new InternshipAuthException('Dostęp do panelu praktyk jest nieaktywny. Skontaktuj się z opiekunem praktyki.', 403);
        }
        return self::$internship = $i;
    }

    private static function internshipForLogto(string $sub): int
    {
        $row = db_one("SELECT id FROM internships WHERE logto_user_id = ? AND portal_access = 1 ORDER BY id DESC LIMIT 1", [$sub]);
        if ($row) return (int)$row['id'];
        // Pierwsze logowanie: e-mail konta Logto → kontakt CRM → aktywna praktyka; zapamiętujemy sub.
        try {
            $u = SsoConfig::logto()->get($sub);
        } catch (\Throwable $e) {
            return 0;
        }
        $email = mb_strtolower((string)($u['primaryEmail'] ?? ''));
        if ($email === '') return 0;
        $row = db_one("SELECT i.id FROM internships i JOIN crm_contacts c ON c.id = i.crm_contact_id
                        WHERE lower(c.email) = ? AND i.portal_access = 1 AND i.logto_user_id IS NULL AND i.status IN ('nowe','rozmowa','zaakceptowane','umowa','w_trakcie')
                     ORDER BY i.id DESC LIMIT 1", [$email]);
        if (!$row) return 0;
        db()->prepare("UPDATE internships SET logto_user_id = ? WHERE id = ?")->execute([$sub, (int)$row['id']]);
        InternshipService::event((int)$row['id'], 'logto', 'Powiązano konto Logto przy pierwszym logowaniu');
        return (int)$row['id'];
    }

    // ── weryfikacja JWT Logto ─────────────────────────────────────────────────

    public static function verifyJwt(string $jwt): array
    {
        [$h64, $p64, $s64] = explode('.', $jwt);
        $head = json_decode(self::b64d($h64), true);
        $claims = json_decode(self::b64d($p64), true);
        if (!is_array($head) || !is_array($claims)) throw new InternshipAuthException('Uszkodzony token.', 401);
        $alg = (string)($head['alg'] ?? '');
        if (!in_array($alg, ['ES256', 'ES384', 'ES512', 'RS256'], true)) throw new InternshipAuthException('Nieobsługiwany algorytm podpisu.', 401);
        $jwk = self::jwk((string)($head['kid'] ?? ''));
        $sig = self::b64d($s64);
        if ($alg[0] === 'E') $sig = self::ecdsaRawToDer($sig);
        $hash = ['ES256' => OPENSSL_ALGO_SHA256, 'ES384' => OPENSSL_ALGO_SHA384, 'ES512' => OPENSSL_ALGO_SHA512, 'RS256' => OPENSSL_ALGO_SHA256][$alg];
        if (openssl_verify($h64 . '.' . $p64, $sig, self::jwkToPem($jwk), $hash) !== 1) throw new InternshipAuthException('Nieprawidłowy podpis tokenu.', 401);

        $now = time();
        $issuer = SsoConfig::logtoUrl() . '/oidc';
        $aud = (array)($claims['aud'] ?? []);
        if (($claims['iss'] ?? '') !== $issuer)                    throw new InternshipAuthException('Token wydał inny serwer logowania.', 401);
        if (!in_array(self::resource(), $aud, true))               throw new InternshipAuthException('Token nie jest przeznaczony dla API praktyk.', 401);
        if ((int)($claims['exp'] ?? 0) < $now - 30)                throw new InternshipAuthException('Sesja wygasła. Zaloguj się ponownie.', 401);
        if ((int)($claims['nbf'] ?? 0) > $now + 30)                throw new InternshipAuthException('Token jeszcze nieważny.', 401);
        if (empty($claims['sub']))                                 throw new InternshipAuthException('Token bez identyfikatora osoby.', 401);
        if (!in_array(self::scope(), preg_split('/\s+/', (string)($claims['scope'] ?? '')) ?: [], true)) {
            throw new InternshipAuthException('Konto nie ma roli praktykanta.', 403);
        }
        return $claims;
    }

    /** Klucz z JWKS Logto (pamięć podręczna w pliku na godzinę; nieznany kid = jednorazowe odświeżenie — rotacja kluczy). */
    private static function jwk(string $kid): array
    {
        $cache = sys_get_temp_dir() . '/szo_logto_jwks_' . md5(SsoConfig::logtoUrl()) . '.json';
        for ($try = 0; $try < 2; $try++) {
            $set = null;
            if ($try === 0 && is_file($cache) && filemtime($cache) > time() - 3600) $set = json_decode((string)file_get_contents($cache), true);
            if (!is_array($set)) {
                $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
                $body = @file_get_contents(SsoConfig::logtoUrl() . '/oidc/jwks', false, $ctx);
                $set = json_decode((string)$body, true);
                if (!is_array($set) || empty($set['keys'])) throw new InternshipAuthException('Serwer logowania jest chwilowo niedostępny.', 503);
                @file_put_contents($cache, (string)$body, LOCK_EX);
            }
            foreach ($set['keys'] as $k) if (($k['kid'] ?? '') === $kid || ($kid === '' && count($set['keys']) === 1)) return $k;
        }
        throw new InternshipAuthException('Nieznany klucz podpisu tokenu.', 401);
    }

    private static function jwkToPem(array $k): string
    {
        $len = static fn(int $n): string => $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n));
        $tlv = static fn(string $tag, string $v): string => $tag . $len(strlen($v)) . $v;
        if (($k['kty'] ?? '') === 'RSA') {
            $int = static fn(string $b): string => $tlv("\x02", (ord($b[0]) > 127 ? "\x00" : '') . $b);
            $rsa = $tlv("\x30", $int(self::b64d($k['n'])) . $int(self::b64d($k['e'])));
            $der = $tlv("\x30", $tlv("\x30", "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00") . $tlv("\x03", "\x00" . $rsa));
        } elseif (($k['kty'] ?? '') === 'EC') {
            $curve = ['P-256' => "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07", 'P-384' => "\x06\x05\x2b\x81\x04\x00\x22", 'P-521' => "\x06\x05\x2b\x81\x04\x00\x23"][$k['crv'] ?? ''] ?? null;
            if ($curve === null) throw new InternshipAuthException('Nieobsługiwana krzywa klucza.', 401);
            $pt = "\x04" . self::b64d($k['x']) . self::b64d($k['y']);
            $der = $tlv("\x30", $tlv("\x30", "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01" . $curve) . $tlv("\x03", "\x00" . $pt));
        } else {
            throw new InternshipAuthException('Nieobsługiwany typ klucza.', 401);
        }
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Podpis JWS ECDSA (r||s) → DER SEQUENCE{INTEGER r, INTEGER s} dla openssl_verify. */
    private static function ecdsaRawToDer(string $sig): string
    {
        $half = intdiv(strlen($sig), 2);
        $int = static function (string $v): string {
            $v = ltrim($v, "\x00");
            if ($v === '' || ord($v[0]) > 127) $v = "\x00" . $v;
            return "\x02" . (strlen($v) < 128 ? chr(strlen($v)) : "\x81" . chr(strlen($v))) . $v;
        };
        $seq = $int(substr($sig, 0, $half)) . $int(substr($sig, $half));
        return "\x30" . (strlen($seq) < 128 ? chr(strlen($seq)) : "\x81" . chr(strlen($seq))) . $seq;
    }

    private static function b64d(string $s): string
    {
        return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    // ── podpisane linki do dokumentów ─────────────────────────────────────────

    private static function linkKey(): string { return hash_hmac('sha256', 'internships:download:v1', APP_KEY, true); }

    /** @return array{url:string, expires_at:string} */
    public static function signedDownload(int $docId, int $internshipId): array
    {
        $exp = time() + INTERNSHIP_LINK_TTL;
        $sig = hash_hmac('sha256', "doc|$docId|$internshipId|$exp", self::linkKey());
        return ['url' => rtrim(APP_URL, '/') . '/api/v1/internships/documents/' . $docId . '/download?' . http_build_query(['i' => $internshipId, 'exp' => $exp, 'sig' => $sig]),
                'expires_at' => gmdate('c', $exp)];
    }

    public static function checkDownload(int $docId, int $internshipId, int $exp, string $sig): bool
    {
        if ($exp < time() || $exp > time() + INTERNSHIP_LINK_TTL + 5) return false;
        return hash_equals(hash_hmac('sha256', "doc|$docId|$internshipId|$exp", self::linkKey()), $sig);
    }

    // ── CORS dla panelu WWW ───────────────────────────────────────────────────

    public static function cors(): void
    {
        $allowed = array_filter(array_map('trim', explode(',', SsoConfig::get('praktyki_cors_origins', 'https://praktyki.feer.org.pl'))));
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Headers: Authorization, Content-Type');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Max-Age: 600');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
    }
}
