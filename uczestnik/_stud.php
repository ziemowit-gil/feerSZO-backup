<?php
/**
 * uczestnik/_stud.php — „Poczta kursanta i Claude” w Portalu beneficjenta (2026-12-04): zakładki panelu kursanta stud-cloude.
 *
 * Logika (płatności, SMS-y, faktury, wnioski) zostaje w stud-cloude; portal pyta serwer-serwer /portal-api/ z kluczem
 * claude_stud_api_key (ten sam, który stud-cloude ma jako SZO_API_KEY; nowy: php cli/claudeStudApiKey.php) i adresem
 * e-mail osoby zalogowanej w portalu. HTML zakładki dostaje adresy portalu (claude.php?tab=…) i token CSRF portalu.
 * Adres stud-cloude: ustawienie claude_stud_url (puste = https://stud-cloude.feer.org.pl).
 */

function portal_stud_base(): string {
    $b = trim((string)org_setting('claude_stud_url'));
    return rtrim($b !== '' ? $b : 'https://stud-cloude.feer.org.pl', '/');
}

function portal_stud_configured(): bool {
    return strlen((string)org_setting('claude_stud_api_key')) >= 32;
}

/** Adresy e-mail osoby z portalu (do wyszukania konta @stud). */
function portal_stud_emails(array $contact): array {
    $out = [];
    foreach (['email', 'email2', 'email_sluzbowy'] as $k) {
        $e = strtolower(trim((string)($contact[$k] ?? '')));
        if (filter_var($e, FILTER_VALIDATE_EMAIL)) $out[$e] = 1;
    }
    return array_keys($out);
}

/**
 * Zapytanie do /portal-api/. @return array{code:int, json:?array, body:string, type:string, disposition:string}
 */
function portal_stud_call(array $contact, string $method, array $query, array $post = [], array $files = []): array {
    $url = portal_stud_base() . '/portal-api/?' . http_build_query($query);
    $ch = curl_init($url);
    $hdr = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 40,
        CURLOPT_HTTPHEADER => ['X-Internal-Key: ' . org_setting('claude_stud_api_key'), 'X-Portal-Emails: ' . implode(',', portal_stud_emails($contact)), 'Accept: application/json'],
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$hdr) { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $hdr[strtolower(trim($k))] = trim($v); } return strlen($line); },
    ]);
    if ($method === 'POST') {
        $fields = [];
        foreach ($post as $k => $v) {
            if ($k === '_csrf') continue;
            if (is_array($v)) { foreach ($v as $i => $vv) if (is_scalar($vv)) $fields[$k . '[' . $i . ']'] = (string)$vv; }
            elseif (is_scalar($v)) $fields[$k] = (string)$v;
        }
        // pliki (np. załączniki do wniosku): files[] → CURLFile
        foreach ($files as $name => $f) {
            if (is_array($f['tmp_name'] ?? null)) {
                foreach ($f['tmp_name'] as $i => $tmp) if ($tmp !== '' && is_uploaded_file($tmp)) $fields[$name . '[' . $i . ']'] = new CURLFile($tmp, (string)$f['type'][$i], (string)$f['name'][$i]);
            } elseif (($f['tmp_name'] ?? '') !== '' && is_uploaded_file($f['tmp_name'])) {
                $fields[$name] = new CURLFile($f['tmp_name'], (string)$f['type'], (string)$f['name']);
            }
        }
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
    }
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) { error_log('[portal_stud] ' . curl_error($ch)); $body = ''; $code = 0; }
    curl_close($ch);
    $type = (string)($hdr['content-type'] ?? '');
    return ['code' => $code, 'json' => str_contains($type, 'json') ? json_decode((string)$body, true) : null, 'body' => (string)$body,
            'type' => $type, 'disposition' => (string)($hdr['content-disposition'] ?? '')];
}

/** Czy osoba ma konto @stud z panelem (menu portalu). Wynik w sesji na 10 minut, żeby menu nie pytało przy każdej stronie. */
function portal_stud_account(array $contact, bool $fresh = false): ?array {
    if (!portal_stud_configured() || !portal_stud_emails($contact)) return null;
    $cache = $_SESSION['portal']['stud'] ?? null;
    if (!$fresh && is_array($cache) && (int)$cache['cid'] === (int)$contact['id'] && $cache['ts'] > time() - 600) return $cache['acc'];
    $r = portal_stud_call($contact, 'GET', ['mode' => 'state']);
    $acc = ($r['json']['ok'] ?? false) ? ($r['json']['account'] ?? null) : null;
    if ($r['code'] === 200) $_SESSION['portal']['stud'] = ['cid' => (int)$contact['id'], 'ts' => time(), 'acc' => $acc];
    return $acc;
}

/** HTML zakładki z stud-cloude → adresy portalu, nagłówki o stopień niżej, token CSRF portalu. */
function portal_stud_rewrite(string $html, string $base): string {
    $base = rtrim($base, '/') . '/';
    $html = preg_replace_callback('/\b(href|action)="([^"]*)"/i', function ($m) use ($base) {
        $v = html_entity_decode($m[2], ENT_QUOTES);
        if (!str_starts_with($v, $base)) return $m[0];
        $rest = substr($v, strlen($base));
        if (str_starts_with($rest, 'faktura.php')) {
            $q = (string)parse_url('x' . substr($rest, 11), PHP_URL_QUERY);
            $u = 'claude.php?plik=1' . ($q !== '' ? '&' . $q : '');
        } else {
            $q = (string)parse_url('x' . $rest, PHP_URL_QUERY);
            $u = 'claude.php' . ($q !== '' ? '?' . $q : '');
        }
        return $m[1] . '="' . htmlspecialchars($u, ENT_QUOTES) . '"';
    }, $html);
    $html = preg_replace('/name="_csrf" value="[^"]*"/', 'name="_csrf" value="' . h(crm_portal_csrf()) . '"', $html);
    // tytuł zakładki: w portalu h1 to nazwa strony
    return preg_replace(['/<h1 class="pu-h1">/', '/<\/h1>/'], ['<h2 class="h4 mb-3" id="studTabH" tabindex="-1">', '</h2>'], $html);
}
