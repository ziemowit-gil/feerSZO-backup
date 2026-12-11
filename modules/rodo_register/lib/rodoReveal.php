<?php
/**
 * Maskowanie danych wrażliwych na widokach z przyciskiem „Pokaż” (odsłonięcie zapisuje AuditLogger).
 * Użycie w widoku:  <?= rodo_sensitive($row['pesel'], 'umowy_zlecenie', 'pesel', (int)$row['id']) ?>
 * Przycisk niesie token HMAC (klucz w sesji) wiążący tabelę, kolumnę, id i użytkownika — endpoint odda tylko to,
 * co strona i tak mogła pokazać, i tylko w tej sesji przez 30 min. Wartość pobiera z bazy (odszyfrowaną), nie z HTML.
 */
require_once __DIR__ . '/AuditLogger.php';

const RODO_REVEAL_TTL = 1800;

/** PESEL: 6 pierwszych cyfr + gwiazdki (np. 900101*****), inne: pierwszy znak + kropki. */
function rodo_mask(string $v, string $kind = 'pesel'): string {
    $v = trim($v);
    if ($v === '') return '';
    if ($kind === 'pesel') { $d = preg_replace('/\D+/', '', $v); return strlen($d) >= 11 ? substr($d, 0, 6) . '*****' : str_repeat('*', max(3, strlen($d))); }
    if ($kind === 'nip_pesel') { $d = preg_replace('/\D+/', '', $v); return strlen($d) > 4 ? substr($d, 0, 3) . str_repeat('*', strlen($d) - 3) : '***'; }
    return mb_substr($v, 0, 1) . str_repeat('•', max(3, min(12, mb_strlen($v) - 1)));
}

function rodo_reveal_key(): string {
    if (session_status() !== PHP_SESSION_ACTIVE && function_exists('auth_start')) auth_start();
    if (empty($_SESSION['rodo_reveal_key'])) $_SESSION['rodo_reveal_key'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['rodo_reveal_key'];
}

function rodo_reveal_token(string $table, string $col, int $id, ?int $personId = null): string {
    $uid = (int)(current_user()['id'] ?? 0);
    $exp = time() + RODO_REVEAL_TTL;
    $payload = implode('|', [$table, $col, $id, (int)$personId, $uid, $exp]);
    return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $payload, rodo_reveal_key());
}

/** @return array{table:string,col:string,id:int,person:?int}|null */
function rodo_reveal_check(string $token): ?array {
    [$b, $sig] = array_pad(explode('.', $token, 2), 2, '');
    $payload = (string)base64_decode(strtr($b, '-_', '+/'), true);
    if ($payload === '' || !hash_equals(hash_hmac('sha256', $payload, rodo_reveal_key()), $sig)) return null;
    $p = explode('|', $payload);
    if (count($p) !== 6) return null;
    [$t, $c, $id, $person, $uid, $exp] = $p;
    if ((int)$exp < time() || (int)$uid !== (int)(current_user()['id'] ?? 0)) return null;
    if (!preg_match('/^[a-z0-9_]+$/', $t) || !preg_match('/^[a-z0-9_]+$/', $c)) return null;
    return ['table' => $t, 'col' => $c, 'id' => (int)$id, 'person' => (int)$person ?: null];
}

/**
 * HTML: zamaskowana wartość + przycisk „Pokaż”. Pusta wartość → $empty.
 * $label — nazwa pola dla czytników ekranu („PESEL”).
 */
function rodo_sensitive(?string $value, string $table, string $col, int $id, string $kind = 'pesel', string $label = 'PESEL', ?int $personId = null, string $empty = '—'): string {
    $value = (string)$value;
    if (trim($value) === '') return $empty;
    $tok = rodo_reveal_token($table, $col, $id, $personId);
    $html = '<span class="rodo-sens"><span class="font-monospace" data-rodo-val aria-live="polite">' . h(rodo_mask($value, $kind)) . '</span> '
          . '<button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-rodo-reveal="' . h($tok) . '" aria-label="Pokaż ' . h($label) . ' (odsłonięcie zostanie zapisane w dzienniku)">Pokaż</button></span>';
    return $html . rodo_reveal_script();
}

/** Skrypt (raz na stronę): kliknięcie „Pokaż” → POST do endpointu → wstawienie wartości. */
function rodo_reveal_script(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    $url = (defined('APP_URL') ? APP_URL : '') . '/modules/rodo_register/reveal.php';
    $csrf = function_exists('csrf_token') ? csrf_token() : '';
    return '<script>(function(){document.addEventListener("click",function(e){var b=e.target.closest("[data-rodo-reveal]");if(!b)return;'
        . 'var box=b.closest(".rodo-sens"),v=box.querySelector("[data-rodo-val]");b.disabled=true;'
        . 'var fd=new FormData();fd.append("t",b.getAttribute("data-rodo-reveal"));fd.append("_csrf",' . json_encode($csrf) . ');'
        . 'fetch(' . json_encode($url) . ',{method:"POST",body:fd,credentials:"same-origin",headers:{"Accept":"application/json"}})'
        . '.then(function(r){return r.json();}).then(function(j){if(j&&j.ok){v.textContent=j.value;b.remove();}else{b.disabled=false;v.insertAdjacentText("afterend"," (nie udało się: "+((j&&j.error)||"błąd")+")");}})'
        . '.catch(function(){b.disabled=false;});});})();</script>';
}
