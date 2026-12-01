<?php
// Statusy umów — jedno źródło: słownik umowy_statusy (STATUS_LABELS niżej = zapas i zasiew).
require_once dirname(__DIR__) . '/modules/contract_status/lib/contractStatuses.php';

const CONTRACT_TYPES = [
    'zlecenie'    => 'Umowa zlecenie',
    'uslugi'      => 'Umowa o świadczenie usług',
    'wolontariat' => 'Umowa wolontariacka',
    'dzielo'      => 'Umowa o dzieło',
    'praca'       => 'Umowa o pracę',
    'powierzenie' => 'Umowa powierzenia zadania publicznego',
    'inne'        => 'Inna umowa',
    'szk'         => 'Umowa szkoleniowa (SZK)',
];

/** Zapas, gdy brak słownika umowy_statusy — w kodzie używaj contractStatus*() (modules/contract_status). */
const STATUS_LABELS = [
    'projekt'        => ['label' => 'Projekt',        'class' => 'secondary'],
    'do podpisu'     => ['label' => 'Do podpisu',     'class' => 'teal'],
    'jednostronnie'  => ['label' => 'Podpisana jednostronnie', 'class' => 'teal'],     // powierzenie: podpis Fundacji
    'w podpisie w instytucji' => ['label' => 'W podpisie w instytucji', 'class' => 'orange'], // powierzenie: czeka na podpis organu
    'podpisana'      => ['label' => 'Podpisana',      'class' => 'primary'],
    'w realizacji'   => ['label' => 'Aktywna',        'class' => 'info'],
    'zawieszona'     => ['label' => 'Zawieszona',     'class' => 'orange'],
    'do rozliczenia' => ['label' => 'Do rozliczenia', 'class' => 'indigo'],
    'zakończona'     => ['label' => 'Zakończona',     'class' => 'success'],
    'rozwiązana'     => ['label' => 'Rozwiązana',     'class' => 'warning'],
    'anulowana'      => ['label' => 'Anulowana',      'class' => 'danger'],
    'obowiązująca'   => ['label' => 'Obowiązująca',   'class' => 'success'],
    'wygasła'        => ['label' => 'Wygasła',        'class' => 'secondary'],
    'aneks'          => ['label' => 'Aneks',          'class' => 'purple'],
    'zablokowana'    => ['label' => 'Zablokowana',    'class' => 'danger'],
];

/** Niestandardowe kolory badge'y dla klas spoza palety kontekstowej Bootstrap. */
const STATUS_CUSTOM_COLORS = [
    'purple' => '#7c3aed',
    'teal'   => '#0d9488',
    'orange' => '#ea580c',
    'indigo' => '#6366f1',
];

/**
 * Zapas — przejścia są w słowniku umowy_statusy (atrybut next), zob. contractStatusNext().
 * Dozwolone przejścia między statusami dla zwykłych edytorów.
 * Admini mogą ustawić dowolny status (oprócz 'aneks').
 */
const STATUS_TRANSITIONS = [
    'projekt'        => ['do podpisu', 'jednostronnie', 'w podpisie w instytucji', 'podpisana', 'anulowana'],
    'jednostronnie'  => ['w podpisie w instytucji', 'podpisana', 'anulowana'],
    'w podpisie w instytucji' => ['podpisana', 'anulowana'],
    'do podpisu'     => ['podpisana', 'anulowana'],
    'podpisana'      => ['w realizacji', 'zakończona', 'rozwiązana', 'anulowana'],
    'w realizacji'   => ['zawieszona', 'do rozliczenia', 'zakończona', 'rozwiązana'],
    'zawieszona'     => ['w realizacji', 'do rozliczenia', 'zakończona', 'rozwiązana'],
    'do rozliczenia' => ['zakończona', 'rozwiązana'],
    'obowiązująca'   => ['zakończona', 'rozwiązana'],
    'zakończona'     => [],
    'rozwiązana'     => [],
    'anulowana'      => [],
    'wygasła'        => [],
    'aneks'          => [],
    // Puste — blokada jest systemowa (ContractMinorGuard::syncAfterSave) lub
    // ręczna tylko dla admina; odblokowanie wymaga przejścia walidacji
    // ContractStatusTransitionValidator (zob. includes/contract_transitions.php).
    'zablokowana'    => [],
];

/**
 * Zwraca listę statusów, na które można przejść z podanego statusu (słownik umowy_statusy, atrybut next).
 * Admini widzą wszystkie statusy typu (bez 'aneks'). $type '' = bez ograniczenia do typu umowy.
 */
function status_allowed_next(string $current, bool $is_admin = false, string $type = ''): array {
    return contractStatusNext($current, $type, $is_admin);
}

/** Zwraca true jeśli umowa jest zablokowana (status aneks). */
function contract_is_locked(array $row): bool {
    return ($row['status'] ?? '') === 'aneks';
}

function status_badge(string $status): string {
    return contractStatusBadge($status);
}

/**
 * Ikonka z podpowiedzią (title) dla pola `notatka_do_realizacji` — wolna notatka
 * osoby odpowiedzialnej o tym, co jeszcze trzeba zrobić, żeby umowę zrealizować/
 * zamknąć. Ortogonalna do statusu i do flagi needs_correction (includes/contract_correction.php) —
 * to nie audyt braków, tylko przypomnienie robocze. Na razie tylko zlecenie i wolontariat.
 */
function notatka_realizacji_badge(array $row): string {
    $note = trim((string)($row['notatka_do_realizacji'] ?? ''));
    if ($note === '') return '';
    return '<span class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1 align-middle" '
         . 'style="font-size:.78rem;padding:.35rem .65rem" '
         . 'title="' . h($note) . '" data-bs-toggle="tooltip">'
         . '<i class="bi bi-sticky-fill"></i> Notatka</span>';
}

function h(mixed $v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES);
}

function date_pl(?string $d): string {
    if (!$d) return '—';
    $t = strtotime($d);
    return $t ? date('d.m.Y', $t) : $d;
}

function money(?float $v, string $currency = 'PLN'): string {
    if ($v === null || $v === '') return '—';
    return number_format($v, 2, ',', ' ') . ' ' . $currency;
}

function yn(mixed $v): string {
    return $v ? '<span class="text-success">Tak</span>' : '<span class="text-muted">Nie</span>';
}

/**
 * Obsługa uploadu pliku, zwraca względną ścieżkę lub null przy błędzie.
 */
function handle_upload(string $field, string $subfolder = ''): ?string {
    if (empty($_FILES[$field]['tmp_name'])) return null;
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) return null;

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'docx'], true)) return null;
    if ($f['size'] > 20 * 1024 * 1024) return null;

    $dir = UPLOAD_DIR . ($subfolder ? $subfolder . '/' : '');
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = $dir . $name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) return null;

    $result = ($subfolder ? $subfolder . '/' : '') . $name;

    upload_sync_sharepoint($result);   // SharePoint — fire-and-forget; błędy nie blokują uploadu

    return $result;
}

/**
 * Wysyła świeżo zapisany plik z uploads/ na SharePoint (jeśli synchronizacja włączona): {sp_base_folder}/{ścieżka względna}.
 * Fire-and-forget — błąd trafia tylko do logu i nigdy nie przerywa uploadu. Wołają go handle_upload() (pliki umów)
 * i handle_letter_upload() (pisma, załączniki wniosków); ten sam układ ścieżek wykorzystuje modules/sp_files przy
 * odzyskiwaniu plików, więc nie zmieniaj go bez zmiany tamtego modułu.
 */
function upload_sync_sharepoint(string $rel): void {
    if (!function_exists('sp_sync_upload')) {
        @require_once __DIR__ . '/m365.php';
    }
    if (!function_exists('sp_sync_upload')) return;
    try { sp_sync_upload($rel); } catch (\Throwable $e) {
        error_log('[SP sync] ' . $rel . ': ' . $e->getMessage());
    }
}

/**
 * Adres pliku z uploads/. Gdy pliku brakuje lokalnie, a integracja SharePoint jest skonfigurowana, adres prowadzi przez
 * contracts/file.php — ten dopasuje plik na SharePoincie, przywróci go i przekieruje (modules/sp_files). Sprawdzenie
 * istnienia to jeden stat; przy renderowaniu list nic nie pyta SharePointa. Bez SharePointa (albo gdy plik jest) —
 * zwykły adres statyczny, jak dotąd.
 */
function upload_url(?string $path): string {
    if (!$path) return '';
    $direct = APP_URL . '/uploads/' . $path;
    if (is_file(UPLOAD_DIR . $path)) return $direct;
    $mod = dirname(__DIR__) . '/modules/sp_files/logic/spFiles.php';
    if (!is_file($mod)) return $direct;
    require_once $mod;
    return (SpFiles::normalize($path) !== null && SpFiles::canRestore())
        ? APP_URL . '/contracts/file.php?f=' . rawurlencode($path)
        : $direct;
}

function upload_link(?string $path): string {
    if (!$path) return '—';
    $url = upload_url($path);
    $name = basename($path);
    return '<a href="' . h($url) . '" target="_blank" class="btn btn-sm btn-outline-secondary">'
         . '<i class="bi bi-file-earmark-pdf"></i> ' . h($name) . '</a>';
}

/**
 * Jak upload_link(), ale dla plików podpisanych elektronicznie dokłada badge
 * „Podpis el." + przycisk walidacji (modal #sigModal dołączany globalnie w footer.php;
 * walidacja przez contracts/validate_signature.php).
 */
function upload_link_signed(?string $path): string {
    $base = upload_link($path);
    if (!$path) return $base;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    require_once __DIR__ . '/sigcheck.php';
    if (!in_array($ext, EZD_SIG_EXTS, true)) return $base;
    $abs = UPLOAD_DIR . $path;
    if (!is_file($abs)) return $base;
    $sig = ezd_signature_info($abs, basename($path));
    if (empty($sig['signed'])) return $base;
    $vurl = APP_URL . '/contracts/validate_signature.php?file=' . rawurlencode($path);
    return $base
        . ' <span class="badge bg-success bg-opacity-15 text-success border border-success" style="font-size:.62rem"><i class="bi bi-patch-check-fill me-1"></i>Podpis el.</span>'
        . ' <button type="button" class="btn btn-sm btn-outline-success ezd-sig-btn" title="Dane i walidacja podpisu"'
        . ' data-validate="' . h($vurl) . '"'
        . ' data-file="' . h(basename($path)) . '" data-type="' . h((string)$sig['type']) . '"'
        . ' data-signer="' . h((string)($sig['signer'] ?? '')) . '" data-date="' . h((string)($sig['signed_at'] ?? '')) . '"'
        . ' data-reason="' . h((string)($sig['reason'] ?? '')) . '" data-location="' . h((string)($sig['location'] ?? '')) . '"'
        . ' data-note="' . h((string)($sig['note'] ?? '')) . '"><i class="bi bi-shield-check"></i> Podpis</button>';
}

function paginate(int $total, int $per_page, int $page, string $url_base): array {
    $pages = max(1, (int) ceil($total / $per_page));
    $page  = max(1, min($page, $pages));
    return [
        'total'    => $total,
        'pages'    => $pages,
        'page'     => $page,
        'per_page' => $per_page,
        'offset'   => ($page - 1) * $per_page,
        'url_base' => $url_base,
    ];
}

function pagination_html(array $p): string {
    if ($p['pages'] <= 1) return '';
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $p['pages']; $i++) {
        $active = $i == $p['page'] ? ' active' : '';
        $sep = strpos($p['url_base'], '?') !== false ? '&' : '?';
        $html .= '<li class="page-item' . $active . '"><a class="page-link" href="'
               . h($p['url_base'] . $sep . 'page=' . $i) . '">' . $i . '</a></li>';
    }
    $html .= '</ul></nav>';
    return $html;
}

function flash_set(string $type, string $msg): void {
    auth_start();
    $_SESSION['flash'] = compact('type', 'msg');
}

function flash_get(): ?array {
    auth_start();
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function flash_html(): string {
    $f = flash_get();
    // EODoK: komunikat w okienku + okienko „Czy na pewno?” zamiast systemowego confirm() (includes/edokUiModals.php).
    require_once __DIR__ . '/edokUiModals.php';
    if (edokUiIsPage()) return edokUiModalsHtml($f);
    if (!$f) return '';
    // Powiadomienie w szacie Metro UI: pełny kolor stanu, biały tekst, zero zaokrągleń i cieni
    // poza jednym miękkim, w prawym górnym rogu pod paskiem aplikacji (nie zasłania menu).
    // Kolory = paleta Metro z includes/szo_metro.php (AA z bielą). ID _flash_wrap/_flash_toast bez zmian.
    $cfg = match($f['type']) {
        'success' => ['icon' => 'bi-check-lg',             'bg' => '#007a00', 'title' => 'Gotowe',     'delay' => 5000, 'live' => 'polite'],
        'danger',
        'error'   => ['icon' => 'bi-x-lg',                 'bg' => '#a20025', 'title' => 'Błąd',       'delay' => 0,    'live' => 'assertive'],
        'warning' => ['icon' => 'bi-exclamation-lg',       'bg' => '#c25100', 'title' => 'Uwaga',      'delay' => 7000, 'live' => 'polite'],
        default   => ['icon' => 'bi-info-lg',              'bg' => '#0050ef', 'title' => 'Informacja', 'delay' => 5000, 'live' => 'polite'],
    };
    $msg   = h($f['msg']);
    $icon  = $cfg['icon'];
    $bg    = $cfg['bg'];
    $title = $cfg['title'];
    $delay = $cfg['delay'];
    $live  = $cfg['live'];
    // role="alert" zawsze działa jak assertive — dla zwykłych komunikatów status, żeby nie przerywać czytnika
    $role  = $live === 'assertive' ? 'alert' : 'status';
    $close = "var t=document.getElementById('_flash_toast');if(t)t.classList.add('is-out');setTimeout(function(){var w=document.getElementById('_flash_wrap');if(w&&w.parentNode)w.remove();},220);";
    // Auto-zamykanie wstrzymane, gdy kursor/fokus jest na powiadomieniu (WCAG 2.2.1).
    $autodismiss = $delay > 0
        ? "var t=document.getElementById('_flash_toast'),left={$delay},st=Date.now(),tm;function go(){st=Date.now();tm=setTimeout(function(){ {$close} },left);if(bar){bar.style.transition='transform '+left+'ms linear';bar.style.transform='scaleX(0)';}}"
          . "function stop(){clearTimeout(tm);left-=Date.now()-st;if(bar){var w=getComputedStyle(bar).transform;bar.style.transition='none';bar.style.transform=w;}}"
          . "var bar=t&&t.querySelector('._flash_bar');if(t){t.addEventListener('mouseenter',stop);t.addEventListener('mouseleave',go);t.addEventListener('focusin',stop);t.addEventListener('focusout',go);}requestAnimationFrame(go);"
        : '';
    $barHtml = $delay > 0 ? '<span class="_flash_bar" aria-hidden="true"></span>' : '';
    return <<<HTML
<div id="_flash_wrap" role="{$role}" aria-live="{$live}" aria-atomic="true" aria-label="Powiadomienie: {$title}">
  <div id="_flash_toast" style="--fl-bg:{$bg}">
    <span class="_flash_ico" aria-hidden="true"><i class="bi {$icon}"></i></span>
    <div class="_flash_txt"><span class="_flash_ttl">{$title}</span><span class="_flash_msg">{$msg}</span></div>
    <button type="button" class="_flash_x" onclick="(function(){ {$close} })()" aria-label="Zamknij powiadomienie">
      <i class="bi bi-x-lg" aria-hidden="true"></i>
    </button>
    {$barHtml}
  </div>
</div>
<style>
#_flash_wrap{position:fixed;top:56px;right:16px;z-index:10000;width:min(440px,calc(100vw - 32px));pointer-events:none}
#_flash_toast{position:relative;display:flex;align-items:stretch;gap:0;background:var(--fl-bg);color:#fff;pointer-events:auto;border-radius:0;overflow:hidden;
  font-family:"Segoe UI","Segoe UI Web (West European)",system-ui,-apple-system,Roboto,Arial,sans-serif;
  box-shadow:0 16px 40px -16px rgba(0,0,0,.55);animation:_flashIn .22s cubic-bezier(.16,.84,.44,1) both}
#_flash_toast.is-out{animation:_flashOut .2s ease forwards}
#_flash_toast ._flash_ico{flex:0 0 56px;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,.18);font-size:1.6rem}
#_flash_toast ._flash_txt{flex:1;min-width:0;padding:.75rem .9rem .85rem}
#_flash_toast ._flash_ttl{display:block;font-size:.62rem;font-weight:700;letter-spacing:.16em;text-transform:uppercase;opacity:.85;margin-bottom:.15rem}
#_flash_toast ._flash_msg{display:block;font-size:.95rem;font-weight:400;line-height:1.4;word-break:break-word}
#_flash_toast ._flash_x{flex:0 0 44px;border:0;border-radius:0;background:transparent;color:#fff;cursor:pointer;font-size:1rem;line-height:1}
#_flash_toast ._flash_x:hover{background:rgba(0,0,0,.2)}
#_flash_toast ._flash_x:focus-visible{outline:3px solid #fbbf24;outline-offset:-3px}
#_flash_toast ._flash_bar{position:absolute;left:0;right:0;bottom:0;height:3px;background:rgba(255,255,255,.7);transform-origin:left;transform:scaleX(1)}
@media (max-width:575.98px){#_flash_wrap{top:0;right:0;left:0;width:auto}#_flash_toast{box-shadow:none}}
@keyframes _flashIn  { from { opacity:0; transform:translateX(24px); } to { opacity:1; transform:none; } }
@keyframes _flashOut { from { opacity:1; transform:none; } to { opacity:0; transform:translateX(24px); } }
@media (prefers-reduced-motion:reduce){#_flash_toast,#_flash_toast.is-out{animation:none}#_flash_toast ._flash_bar{display:none}}
</style>
<script>(function(){ {$autodismiss} })();</script>
HTML;
}

function table_for_type(string $type): string {
    // Virtual types — mapuj na prawdziwą tabelę
    if ($type === 'canva_request') return 'umowy_wolontariat';
    if ($type === 'crm_case')      return 'crm_cases';
    if ($type === 'szk') {
        // Umowy szkoleniowe: pierwsze użycie zmienia nazwę dawnej tabeli umowy_szkolenie_ti (UMSZ) i dokłada kolumny.
        require_once dirname(__DIR__) . '/modules/ti_training_contract/logic/trainingContractStore.php';
        TiTrainingContractStore::migrate();
    }
    return 'umowy_' . $type;
}

function contract_url(string $type, int $id, string $action = 'view'): string {
    // Virtual types — mapuj na właściwy URL
    if ($type === 'canva_request') {
        return APP_URL . "/contracts/wolontariat/view.php?id={$id}#tab-m365-anchor";
    }
    if ($type === 'crm_case') {
        return APP_URL . "/crm/cases/view.php?id={$id}";
    }
    return APP_URL . "/contracts/{$type}/{$action}.php?id={$id}";
}

/**
 * Zwraca listę aktywnych przedstawicieli organizacji.
 */
function org_representatives(): array {
    try {
        return db_all("SELECT * FROM org_representatives WHERE is_active=1 ORDER BY sort_order, name");
    } catch (\Throwable $e) { return []; }
}

/**
 * Zwraca select HTML z przedstawicielami do użycia w formularzach umów.
 */
function org_representative_select(string $name = 'representative_id', ?int $selected = null, string $class = 'form-select form-select-sm'): string {
    $reps = org_representatives();
    if (!$reps) return '<input type="text" name="representative_name" class="' . h($class) . '" placeholder="Imię i nazwisko podpisującego">';
    $html = '<select name="' . h($name) . '" class="' . h($class) . '">';
    $html .= '<option value="">— wybierz podpisującego —</option>';
    foreach ($reps as $r) {
        $sel  = ($selected === (int)$r['id']) ? ' selected' : '';
        $html .= '<option value="' . (int)$r['id'] . '"' . $sel . '>'
               . h($r['name']) . ($r['title'] ? ' (' . h($r['title']) . ')' : '')
               . '</option>';
    }
    $html .= '</select>';
    return $html;
}

/** Select HTML z przedstawicielami — wartość to name (do pola podpisujacy_fundacja). */
function org_representative_select_by_name(string $field_name, string $selected_name = '', string $class = 'form-select form-select-sm'): string {
    $reps = org_representatives();
    if (!$reps) {
        return '<input type="text" name="' . h($field_name) . '" class="' . h($class) . '" value="' . h($selected_name) . '" placeholder="Imię i nazwisko podpisującego">';
    }
    $html = '<select name="' . h($field_name) . '" class="' . h($class) . '">';
    $html .= '<option value="">— wybierz podpisującego —</option>';
    foreach ($reps as $r) {
        $sel  = ($selected_name === $r['name']) ? ' selected' : '';
        $html .= '<option value="' . h($r['name']) . '"' . $sel . '>'
               . h($r['name']) . ($r['title'] ? ' (' . h($r['title']) . ')' : '')
               . '</option>';
    }
    $html .= '</select>';
    return $html;
}

function org_setting(string $key): string {
    static $cache = [];
    if (!array_key_exists($key, $cache)) {
        $r = db_one("SELECT value FROM settings WHERE key_=?", [$key]);
        $cache[$key] = $r['value'] ?? '';
    }
    return $cache[$key];
}

/** Zapisuje ustawienie organizacji (tabela settings, key_ = PK). */
function org_setting_set(string $key, string $value): void {
    $exists = db_one("SELECT 1 FROM settings WHERE key_=?", [$key]);
    if ($exists) {
        db()->prepare("UPDATE settings SET value=? WHERE key_=?")->execute([$value, $key]);
    } else {
        db()->prepare("INSERT INTO settings (key_, value) VALUES (?,?)")->execute([$key, $value]);
    }
}

// ── Globalny status systemu (aktywny / tylko do odczytu / przestój) ──────────
// Klucze w settings: system_status, system_status_reason, system_status_since, system_status_by
const SYSTEM_STATUS_MODES = [
    'active' => [
        'label' => 'Aktywny',
        'short' => 'Aktywny',
        'color' => 'success',
        'icon'  => 'bi-check-circle-fill',
        'desc'  => 'System działa normalnie.',
    ],
    'readonly' => [
        'label' => 'Tryb tylko do odczytu',
        'short' => 'Tylko do odczytu',
        'color' => 'warning',
        'icon'  => 'bi-eye-fill',
        'desc'  => 'Można przeglądać dane, ale zapisywanie zmian jest wstrzymane.',
    ],
    'downtime' => [
        'label' => 'Przestój w pracy',
        'short' => 'Przestój',
        'color' => 'danger',
        'icon'  => 'bi-cone-striped',
        'desc'  => 'System jest niedostępny dla użytkowników na czas przerwy w pracy.',
    ],
];

/** Aktualny tryb systemu: 'active' | 'readonly' | 'downtime'. */
function system_status_mode(): string {
    $m = org_setting('system_status');
    return in_array($m, ['readonly', 'downtime'], true) ? $m : 'active';
}

/** Powód podany przez administratora przy zmianie statusu. */
function system_status_reason(): string {
    return org_setting('system_status_reason');
}

/** Metadane bieżącego statusu (label/color/icon/desc) + reason/since/by. */
function system_status_meta(): array {
    $mode = system_status_mode();
    $meta = SYSTEM_STATUS_MODES[$mode];
    $meta['mode']   = $mode;
    $meta['reason'] = system_status_reason();
    $meta['since']  = org_setting('system_status_since');
    $meta['by']     = org_setting('system_status_by');
    return $meta;
}

/** True, gdy zapis danych jest wstrzymany (tryb tylko do odczytu LUB przestój). */
function system_is_readonly(): bool {
    return system_status_mode() !== 'active';
}

/** True, gdy trwa przestój (system niedostępny dla zwykłych użytkowników). */
function system_is_downtime(): bool {
    return system_status_mode() === 'downtime';
}

/** Ustawia globalny status systemu (z powodem i autorem). */
function system_status_set(string $mode, string $reason, string $by = ''): void {
    if (!array_key_exists($mode, SYSTEM_STATUS_MODES)) $mode = 'active';
    org_setting_set('system_status', $mode);
    org_setting_set('system_status_reason', $mode === 'active' ? '' : $reason);
    org_setting_set('system_status_since', $mode === 'active' ? '' : date('Y-m-d H:i:s'));
    org_setting_set('system_status_by', $mode === 'active' ? '' : $by);
}

/**
 * Blokuje zapis danych, gdy system jest w trybie tylko do odczytu / przestoju.
 * Wywoływane z csrf_check() — centralny punkt każdej operacji zapisu.
 * Administrator może zapisywać zawsze; niezalogowani (np. logowanie) nie są blokowani.
 */
function system_block_writes(): void {
    if (!function_exists('current_user') || !function_exists('system_status_mode')) return;
    if (system_status_mode() === 'active') return;
    $u = current_user();
    if (!$u) return;                       // niezalogowany — nie blokujemy (logowanie itp.)
    if (function_exists('is_admin') && is_admin()) return;  // admin może pisać

    http_response_code(503);
    $reason  = system_status_reason();
    $msg     = 'System działa w trybie tylko do odczytu — zapisywanie zmian jest chwilowo wstrzymane.';
    if ($reason !== '') $msg .= ' Powód: ' . $reason;

    $is_ajax = (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest')
        || (($_GET['_ajax'] ?? '') === '1') || (($_POST['_ajax'] ?? '') === '1');

    if ($is_ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'system_readonly', 'message' => $msg]);
    } else {
        die('<!doctype html><meta charset="utf-8"><div style="max-width:560px;margin:80px auto;font:15px/1.6 system-ui,sans-serif;color:#334155;text-align:center">'
            . '<div style="font-size:42px">🔒</div>'
            . '<h1 style="font-size:20px;color:#1e293b">Zapis wstrzymany</h1>'
            . '<p>' . htmlspecialchars($msg, ENT_QUOTES) . '</p>'
            . '<p><a href="javascript:history.back()" style="color:#2563eb">← Wróć</a></p></div>');
    }
    exit;
}

/**
 * Sprawdza czy moduł/funkcja jest włączona.
 * Domyślnie zwraca true (włączone), jeśli klucz nie istnieje w bazie.
 */
function module_enabled(string $key): bool {
    $v = org_setting($key);
    return $v === '' || $v === '1';
}

/**
 * Przerywa wykonanie i przekierowuje na stronę główną, jeśli moduł jest wyłączony.
 */
function require_module_enabled(string $key, string $module_name = 'Ten moduł'): void {
    if (!module_enabled($key)) {
        flash_set('error', $module_name . ' jest wyłączony przez administratora.');
        header('Location: ' . APP_URL . '/index.php');
        exit;
    }
    require_module_vpn($key, $module_name);
}

/**
 * Strażnik „tylko przez VPN" dla dowolnego modułu — sterowany konwencją kluczy
 * settings: dla klucza włączenia `X_enabled` sprawdza `X_vpn_only` (0/1) oraz
 * `X_vpn_allowlist` (lista adresów jak w whiteliście IP admina). Gdy ograniczenie
 * jest włączone, a adres klienta nie należy do dozwolonej puli — 403.
 *
 * Konto awaryjne serwis@local jest zawsze wykluczone (break-glass). Administrator
 * konfiguruje moduł z panelu głównego (poza tym modułem), więc nie potrzebuje
 * wyjątku od blokady. Pierwszym konsumentem jest Wirtualne biurko (ezd).
 */
function require_module_vpn(string $enabled_key, string $module_name = 'Ten moduł'): void {
    $base = str_ends_with($enabled_key, '_enabled') ? substr($enabled_key, 0, -8) : $enabled_key;
    if (org_setting($base . '_vpn_only') !== '1') return;
    if (!function_exists('ip_in_allowlist')) return; // auth.php niezaładowany — nie blokuj

    // Break-glass: konto serwisowe zawsze przechodzi
    $u = function_exists('current_user') ? current_user() : null;
    if ($u && ($u['email'] ?? '') === 'serwis@local') return;

    $client_ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (ip_in_allowlist($client_ip, org_setting($base . '_vpn_allowlist'))) return;

    http_response_code(403);
    $ip_h  = htmlspecialchars($client_ip, ENT_QUOTES);
    $mod_h = htmlspecialchars($module_name, ENT_QUOTES);
    die('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<div style="max-width:560px;margin:80px auto;font:15px/1.6 system-ui,sans-serif;color:#334155;text-align:center;padding:0 16px">'
        . '<div style="font-size:42px">🔒</div>'
        . '<h1 style="font-size:20px;color:#1e293b">Dostęp tylko przez VPN</h1>'
        . '<p>' . $mod_h . ' jest dostępny wyłącznie z sieci firmowej (VPN).</p>'
        . '<p style="color:#64748b;font-size:13px">Twój adres IP <code>' . $ip_h . '</code> nie należy do dozwolonej puli.</p>'
        . '<p><a href="javascript:history.back()" style="color:#2563eb">← Wróć</a></p></div>');
}

// ── System widoczności menu ───────────────────────────────────────────────────

/** Ładuje konfigurację menu z bazy (raz na request, cached statycznie). */
function _menu_config_load(): void {
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;
    global $_menu_hidden, $_panel_disabled;
    $_menu_hidden    = $_menu_hidden    ?? [];
    $_panel_disabled = $_panel_disabled ?? [];
    try {
        $rows = db_all("SELECT key_, value FROM settings WHERE key_ LIKE 'menu_hide_%' OR key_ LIKE 'panel_disable_%'");
        foreach ($rows as $r) {
            if ($r['value'] !== '1') continue;
            if (str_starts_with($r['key_'], 'menu_hide_')) {
                $_menu_hidden[substr($r['key_'], 10)] = true;
            } elseif (str_starts_with($r['key_'], 'panel_disable_')) {
                $_panel_disabled[substr($r['key_'], 14)] = true;
            }
        }
    } catch (\Throwable $e) {}
}

/** Zwraca true jeśli pozycja menu admina/edytora jest widoczna. */
function menu_visible(string $key): bool {
    _menu_config_load();
    global $_menu_hidden;
    return empty($_menu_hidden[$key]);
}

/** Zwraca true jeśli pozycja panelu współpracownika jest widoczna (nie ukryta). */
function panel_visible(string $key): bool {
    _menu_config_load();
    global $_panel_disabled;
    return empty($_panel_disabled[$key]);
}

/**
 * Wywołaj na początku strony panelu współpracownika — redirect z komunikatem
 * jeśli moduł jest wyłączony przez admina dla wolontariuszy.
 */
function panel_require_enabled(string $key, string $module_name = 'Ta sekcja'): void {
    if (!panel_visible($key)) {
        flash_set('warning', $module_name . ' jest niedostępna dla wolontariuszy.');
        header('Location: ' . APP_URL . '/panel/index.php');
        exit;
    }
}

/**
 * Odczytuje datę urodzenia z numeru PESEL.
 * Obsługuje urodzonych w latach 1800–2299 (standardowe kodowanie miesiąca).
 * Zwraca string 'YYYY-MM-DD' lub null gdy PESEL jest nieprawidłowy.
 */
function pesel_to_birthdate(string $pesel): ?string {
    $pesel = preg_replace('/\D/', '', $pesel);
    if (strlen($pesel) !== 11) return null;
    $y = (int)substr($pesel, 0, 2);
    $m = (int)substr($pesel, 2, 2);
    $d = (int)substr($pesel, 4, 2);
    if ($m >= 81)      { $y += 1800; $m -= 80; }
    elseif ($m >= 61)  { $y += 2200; $m -= 60; }
    elseif ($m >= 41)  { $y += 2100; $m -= 40; }
    elseif ($m >= 21)  { $y += 2000; $m -= 20; }
    else               { $y += 1900; }
    if ($m < 1 || $m > 12 || $d < 1 || $d > 31) return null;
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

function pesel_valid(string $pesel): bool {
    $pesel = preg_replace('/\D/', '', $pesel);
    if (strlen($pesel) !== 11) return false;
    $w = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3];
    $sum = 0;
    for ($i = 0; $i < 10; $i++) $sum += $w[$i] * (int)$pesel[$i];
    $check = (10 - ($sum % 10)) % 10;
    return $check === (int)$pesel[10];
}

function get_opiekun_initials(string $opiekun): string {
    $map = ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z'];
    $clean = strtr($opiekun, $map);
    $words = preg_split('/\s+/', trim($clean));
    $initials = implode('', array_map(
        fn($w) => mb_strtoupper(mb_substr($w, 0, 1, 'UTF-8')),
        array_filter($words)
    ));
    return $initials ?: 'XX';
}

function suggest_nr_rejestru(string $opiekun = ''): string {
    // Kolejny numer = najwyższy istniejący + 1 (dawniej: liczba wpisów + 1 — po usunięciu umowy numery się powtarzały)
    return sprintf('RU/%04d/%s/%s', registry_next_seq(), date('Y'), get_opiekun_initials($opiekun));
}

/** Tabela umów dla typu z rejestru RU (CONTRACT_TYPES albo CONTRACT_REGISTRY_EXTRA) — null dla nieznanego. */
function registry_table(string $slug): ?string {
    if (isset(CONTRACT_TYPES[$slug])) return table_for_type($slug);
    return CONTRACT_REGISTRY_EXTRA[$slug]['table'] ?? null;
}

/** Najwyższy numer porządkowy RU/{NNNN}/… we wszystkich tabelach + 1 (bez umów testowych z count_where). */
function registry_next_seq(): int {
    $max = 0;
    $src = array_map(fn($slug) => [table_for_type($slug), ''], array_keys(CONTRACT_TYPES));
    foreach (CONTRACT_REGISTRY_EXTRA as $x) $src[] = [$x['table'], (string)($x['count_where'] ?? '')];
    foreach ($src as [$table, $where]) {
        try {
            foreach (db_all("SELECT nr_rejestru FROM {$table} WHERE nr_rejestru LIKE 'RU/%'" . ($where !== '' ? " AND {$where}" : '')) as $r)
                if (preg_match('#^RU/(\d+)/#', (string)$r['nr_rejestru'], $m)) $max = max($max, (int)$m[1]);
        } catch (\Throwable $e) {}
    }
    return $max + 1;
}

/** Numery RU użyte więcej niż raz: nr => lista wpisów (z all_contracts_registry), najstarszy pierwszy. */
function registry_duplicates(?array $rows = null): array {
    $by = [];
    foreach ($rows ?? all_contracts_registry() as $r) $by[mb_strtoupper(trim((string)$r['nr_rejestru']))][] = $r;
    $dups = array_filter($by, fn($g) => count($g) > 1);
    foreach ($dups as &$g) usort($g, fn($a, $b) => [(string)($a['data_zawarcia'] ?: '9999'), (int)$a['id']] <=> [(string)($b['data_zawarcia'] ?: '9999'), (int)$b['id']]);
    unset($g);
    return $dups;
}

/** Czy numer jest już użyty przez inną umowę (dowolny typ). */
function registry_number_taken(string $nr, string $slug, int $id): bool {
    foreach (all_contracts_registry() as $r)
        if (mb_strtoupper(trim((string)$r['nr_rejestru'])) === mb_strtoupper(trim($nr)) && !($r['contract_type'] === $slug && (int)$r['id'] === $id)) return true;
    return false;
}

/** Ręczna zmiana numeru rejestru umowy. @return string '' = OK, inaczej komunikat */
function registry_set_number(string $slug, int $id, string $nr, int $uid): string {
    $nr = mb_strtoupper(trim(preg_replace('/\s+/', '', $nr)));
    $table = registry_table($slug);
    if (!$table) return 'Nieznany typ umowy.';
    if (!preg_match('#^RU/\d{1,6}/\d{4}/[A-Z0-9-]{1,10}$#', $nr)) return 'Numer w formacie RU/0001/2026/AB (numer, rok, inicjały opiekuna).';
    $cur = db_one("SELECT nr_rejestru FROM {$table} WHERE id = ?", [$id]);
    if (!$cur) return 'Nie ma takiej umowy.';
    if ((string)$cur['nr_rejestru'] === $nr) return '';
    if (registry_number_taken($nr, $slug, $id)) return 'Numer ' . $nr . ' ma już inna umowa — wybierz inny albo użyj „Nowy numer”.';
    db()->prepare("UPDATE {$table} SET nr_rejestru = ? WHERE id = ?")->execute([$nr, $id]);
    if (function_exists('audit_log')) { try { audit_log('ru.number_set', ['type' => $slug, 'id' => $id, 'from' => $cur['nr_rejestru'], 'to' => $nr], $uid ?: null); } catch (\Throwable $e) {} }
    return '';
}

/** Przerejestrowanie: kolejny wolny numer porządkowy, rok i inicjały jak w dotychczasowym numerze. @return string nowy numer ('' gdy błąd) */
function registry_renumber(string $slug, int $id, int $uid): string {
    $table = registry_table($slug);
    $cur = $table ? db_one("SELECT nr_rejestru FROM {$table} WHERE id = ?", [$id]) : null;
    if (!$cur) return '';
    $p = explode('/', (string)$cur['nr_rejestru']);
    $year = preg_match('/^\d{4}$/', $p[2] ?? '') ? $p[2] : date('Y');
    $ini  = preg_match('/^[A-Z0-9-]{1,10}$/', $p[3] ?? '') ? $p[3] : 'XX';
    $nr = sprintf('RU/%04d/%s/%s', registry_next_seq(), $year, $ini);
    db()->prepare("UPDATE {$table} SET nr_rejestru = ? WHERE id = ?")->execute([$nr, $id]);
    if (function_exists('audit_log')) { try { audit_log('ru.renumber', ['type' => $slug, 'id' => $id, 'from' => $cur['nr_rejestru'], 'to' => $nr], $uid ?: null); } catch (\Throwable $e) {} }
    return $nr;
}

/** Przenumerowanie powtórzeń: w każdej grupie najstarsza umowa zostaje, pozostałe dostają kolejne wolne numery. @return list<array{from,to,type,id}> */
function registry_renumber_duplicates(int $uid): array {
    $out = [];
    foreach (registry_duplicates() as $nr => $group) {
        foreach (array_slice($group, 1) as $r) {
            $to = registry_renumber((string)$r['contract_type'], (int)$r['id'], $uid);
            if ($to !== '') $out[] = ['from' => $r['nr_rejestru'], 'to' => $to, 'type' => $r['contract_type_label'], 'id' => (int)$r['id'], 'strona' => (string)($r['strona'] ?? '')];
        }
    }
    return $out;
}

function assign_nr_rejestru(array &$data): void {
    if (empty($data['nr_rejestru'])) {
        $data['nr_rejestru'] = suggest_nr_rejestru($data['opiekun'] ?? $data['opiekun_przelozony'] ?? '');
    }
}

// Kolumny per typ umowy potrzebne do zbudowania wpisu w rejestrze RU — nazwa "strony umowy"
// i opiekuna różnią się między tabelami (np. umowy_praca ma opiekun_przelozony, nie opiekun).
const CONTRACT_REGISTRY_FIELDS = [
    'zlecenie'    => ['name_col' => 'imie_nazwisko',   'opiekun_col' => 'opiekun'],
    'uslugi'      => ['name_col' => 'nazwa_wykonawcy', 'opiekun_col' => 'opiekun'],
    'wolontariat' => ['name_col' => 'imie_nazwisko',   'opiekun_col' => 'opiekun'],
    'dzielo'      => ['name_col' => 'imie_nazwisko',   'opiekun_col' => 'opiekun'],
    'praca'       => ['name_col' => 'imie_nazwisko',   'opiekun_col' => 'opiekun_przelozony'],
    'powierzenie' => ['name_col' => 'nazwa_zadania',   'opiekun_col' => 'opiekun'],
    'inne'        => ['name_col' => 'strona_umowy',    'opiekun_col' => 'opiekun'],
    'szk'         => ['name_col' => 'imie_nazwisko',   'opiekun_col' => 'opiekun'],
];

// Dodatkowe źródła Rejestru Umów spoza CONTRACT_TYPES (własne moduły, własny widok umowy). Liczą się do globalnego
// licznika RU (count_where — np. bez umów testowych) i pokazują się w contracts/rejestr.php; {id} w url = id umowy.
// 'esign_col' — kolumna z id koperty podpisu (modules/eSign): status umowy ustawia ESign::syncRegistry() po podpisie/odrzuceniu;
// 'esign_hook' — [plik w modules/, klasa]: Klasa::onEsign(id koperty, status) po każdej zmianie statusu koperty.
const CONTRACT_REGISTRY_EXTRA = [
    'weryfikacja' => ['table' => 'umowy_weryfikacja', 'label' => 'Weryfikacja ulg i uprawnień', 'name_col' => 'strona_umowy', 'opiekun_col' => 'opiekun',
                      'url' => '/umowy-weryfikacja/{id}', 'esign_col' => 'esign_id',
                      'esign_hook' => ['umowyWeryfikacja/lib/WeryfikacjaRegistry.php', 'WeryfikacjaRegistry']],   // zestawienie dostępów, upoważnienia
];

/**
 * Rejestr Umów (RU) — wszystkie umowy z przydzielonym numerem rejestru (nr_rejestru),
 * ze wszystkich typów, w kolejności rejestru. Umowy techniczne/bez numeru są wykluczone
 * (patrz komentarz przy assign_nr_rejestru — numeracja jest globalna, nie per rok, więc
 * sortowanie po samym stringu nr_rejestru zachowuje kolejność chronologiczną).
 */
function all_contracts_registry(): array {
    $rows = [];
    foreach (CONTRACT_TYPES as $slug => $label) {
        $table  = table_for_type($slug);
        $fields = CONTRACT_REGISTRY_FIELDS[$slug] ?? ['name_col' => 'numer_umowy', 'opiekun_col' => 'opiekun'];
        try {
            $r = db_all(
                "SELECT id, nr_rejestru, numer_umowy, status, data_zawarcia,
                        {$fields['name_col']} AS strona, {$fields['opiekun_col']} AS opiekun
                 FROM {$table} WHERE nr_rejestru IS NOT NULL AND nr_rejestru != ''"
            );
        } catch (\Throwable $e) { continue; }
        foreach ($r as &$row) { $row['contract_type'] = $slug; $row['contract_type_label'] = $label; }
        unset($row);
        $rows = array_merge($rows, $r);
    }
    foreach (CONTRACT_REGISTRY_EXTRA as $slug => $x) {
        try {
            $r = db_all(
                "SELECT id, nr_rejestru, numer_umowy, status, data_zawarcia,
                        {$x['name_col']} AS strona, {$x['opiekun_col']} AS opiekun
                 FROM {$x['table']} WHERE nr_rejestru IS NOT NULL AND nr_rejestru != ''"
            );
        } catch (\Throwable $e) { continue; }
        foreach ($r as &$row) {
            $row['contract_type'] = $slug; $row['contract_type_label'] = $x['label'];
            $row['url'] = APP_URL . str_replace('{id}', (string)(int)$row['id'], $x['url']);
        }
        unset($row);
        $rows = array_merge($rows, $r);
    }
    usort($rows, fn($a, $b) => strcmp($a['nr_rejestru'], $b['nr_rejestru']));
    return $rows;
}

/** Rok z numeru rejestru RU/{nr}/{rok}/{inicjały} — '' gdy format nie pasuje. */
function registry_year(string $nr_rejestru): string {
    $parts = explode('/', $nr_rejestru);
    return preg_match('/^\d{4}$/', $parts[2] ?? '') ? $parts[2] : '';
}

/**
 * Filtruje wpisy rejestru RU (wynik all_contracts_registry) po kryteriach:
 * typ (slug typu umowy), status, rok (z numeru rejestru), opiekun (fragment),
 * data_od/data_do (data zawarcia; wpisy bez daty odpadają gdy filtr ustawiony),
 * q (szukanie w nr rejestru / nr umowy / stronie umowy / opiekunie).
 * Wspólne dla przeglądania (contracts/rejestr.php) i wydruku (contracts/rejestr_print.php).
 */
function contracts_registry_filter(array $rows, array $f): array {
    $typ     = trim($f['typ']     ?? '');
    $status  = trim($f['status']  ?? '');
    $rok     = trim($f['rok']     ?? '');
    $opiekun = trim($f['opiekun'] ?? '');
    $data_od = trim($f['data_od'] ?? '');
    $data_do = trim($f['data_do'] ?? '');
    $q       = trim($f['q']       ?? '');

    if ($typ !== '')    $rows = array_filter($rows, fn($r) => $r['contract_type'] === $typ);
    if ($status !== '') $rows = array_filter($rows, fn($r) => $r['status'] === $status);
    if ($rok !== '')    $rows = array_filter($rows, fn($r) => registry_year((string)$r['nr_rejestru']) === $rok);
    if ($opiekun !== '') {
        $n = mb_strtolower($opiekun);
        $rows = array_filter($rows, fn($r) => str_contains(mb_strtolower((string)($r['opiekun'] ?? '')), $n));
    }
    if ($data_od !== '') $rows = array_filter($rows, fn($r) => ($r['data_zawarcia'] ?? '') !== '' && $r['data_zawarcia'] >= $data_od);
    if ($data_do !== '') $rows = array_filter($rows, fn($r) => ($r['data_zawarcia'] ?? '') !== '' && $r['data_zawarcia'] <= $data_do);
    // Zespół (Struktura › Zespoły): id zespołu (razem z podzespołami) albo 'mine' = zespoły zalogowanej osoby.
    $team = trim((string)($f['team'] ?? ''));
    if ($team !== '') {
        require_once dirname(__DIR__) . '/modules/teams/lib/TeamService.php';
        $ids = $team === 'mine'
            ? TeamService::getUserTeamIds((int)(current_user()['id'] ?? 0))
            : TeamService::withDescendants((int)$team);
        $keys = TeamService::contractKeysForTeams($ids);
        $rows = array_filter($rows, fn($r) => isset($keys[$r['contract_type'] . ':' . $r['id']]));
    }
    if ($q !== '') {
        $n = mb_strtolower($q);
        $rows = array_filter($rows, fn($r) =>
               str_contains(mb_strtolower((string)$r['nr_rejestru']), $n)
            || str_contains(mb_strtolower((string)$r['numer_umowy']), $n)
            || str_contains(mb_strtolower((string)($r['strona'] ?? '')), $n)
            || str_contains(mb_strtolower((string)($r['opiekun'] ?? '')), $n));
    }
    return array_values($rows);
}

/**
 * Weryfikuje, czy zapis (INSERT/UPDATE) faktycznie utrwalił dane w bazie.
 * Odczytuje rekord po zapisie i porównuje z wartościami, które miały być zapisane.
 * Zwraca listę nazw pól, których wartość w bazie ≠ wartość zapisywana
 * (luźne porównanie liczb, by uniknąć fałszywych alarmów typu 4200.50 vs 4200.5).
 *
 * Pusta tablica = wszystko utrwalone. Niepusta = „cichy" brak zapisu
 * (np. obcięty POST, blokada zapisu bazy, odczyt z innej bazy niż zapis).
 *
 * Pola plikowe i znaczniki czasu są pomijane (mogą się różnić zgodnie z logiką).
 */
function contract_assert_saved(string $table, int $id, array $written): array {
    static $skip = ['updated_at', 'created_at', 'created_by', 'plik_umowy', 'plik_potwierdzenia'];
    try {
        $db = db_one("SELECT * FROM {$table} WHERE id = ?", [$id]);
    } catch (\Throwable $e) {
        return []; // nie blokujemy zapisu z powodu błędu samej weryfikacji
    }
    if (!$db) return ['__row_missing'];

    $bad = [];
    foreach ($written as $k => $v) {
        if (in_array($k, $skip, true)) continue;
        if (!array_key_exists($k, $db)) continue; // kolumna spoza tabeli — pomiń
        $a = (string)($db[$k] ?? '');
        $b = (string)($v ?? '');
        if ($a === $b) continue;
        if (is_numeric($a) && is_numeric($b) && (float)$a === (float)$b) continue; // 4200.50 == 4200.5
        $bad[] = $k;
    }
    return $bad;
}

/**
 * Generuje przycisk usuwania dla uniwersalnego handlera /delete.php.
 *
 * @param string $table     Nazwa tabeli (musi być w konfiguracji delete.php)
 * @param int    $id        ID rekordu
 * @param string $confirm   Etykieta w oknie confirm (np. nazwa rekordu)
 * @param string $redirect  URL powrotu (opcjonalnie; domyślnie konfiguracja handlera)
 */
function delete_btn(string $table, int $id, string $confirm = '', string $redirect = ''): string {
    $csrf = csrf_token();
    $app  = APP_URL;
    $lbl  = $confirm ? addslashes($confirm) : 'ten rekord';
    $red  = htmlspecialchars($redirect, ENT_QUOTES);
    return <<<HTML
<form method="post" action="{$app}/delete.php" class="d-inline"
      onsubmit="return confirm('Usunąć {$lbl}?')">
  <input type="hidden" name="_csrf"    value="{$csrf}">
  <input type="hidden" name="table"    value="{$table}">
  <input type="hidden" name="id"       value="{$id}">
  <input type="hidden" name="redirect" value="{$red}">
  <button type="submit" class="btn btn-sm btn-outline-danger" title="Usuń">
    <i class="bi bi-trash"></i>
  </button>
</form>
HTML;
}

/**
 * Wymaga weryfikacji kodu IKA przed wyświetleniem strony.
 *
 * Jeśli użytkownik ma rolę admin/editor i nie zweryfikował IKA w tej sesji
 * (lub weryfikacja wygasła), przekierowuje na stronę bramy IKA.
 *
 * Wywołaj ją po require_login()/require_role() i PRZED include header.php.
 *
 * @param string $return_url URL powrotu po weryfikacji (domyślnie bieżący URL)
 * @param int    $ttl        Czas ważności weryfikacji w sekundach (domyślnie 1800 = 30 min)
 */
function ika_require(string $return_url = '', int $ttl = 1800): void {
    if (ika_ok($return_url, $ttl)) return;

    // Ustal URL powrotu (bieżący URL jeśli nie podano)
    if ($return_url === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $return_url = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['REQUEST_URI'] ?? '/');
    }

    header('Location: ' . APP_URL . '/contracts/ika_gate.php?to=' . urlencode($return_url));
    exit;
}

/**
 * Czy bieżąca sesja spełnia wymóg weryfikacji IKA — bez przekierowania.
 *
 * Zwraca true także wtedy, gdy IKA w ogóle nie dotyczy użytkownika (rola/kontekst).
 * Wygasły lub unieważniony token jest po drodze usuwany z sesji.
 *
 * Używaj tam, gdzie redirect jest nie na miejscu (endpointy JSON, warunkowe UI);
 * strony HTML powinny wołać ika_require().
 *
 * @param string $context_url URL kontekstu (decyduje o nadpisaniu „CRM"); domyślnie bieżący
 * @param int    $ttl         Czas ważności weryfikacji w sekundach (domyślnie 1800 = 30 min)
 */
function ika_ok(string $context_url = '', int $ttl = 1800): bool {
    if (!function_exists('current_user')) return true;

    // Przełącznik modułu „Kody IKA" (Administracja → Moduły) — bez tego wyłączenie
    // modułu nie miało żadnego skutku i brama nadal blokowała wejście.
    // module_enabled() traktuje brak wpisu jako włączone, więc domyślne zachowanie
    // istniejących instalacji się nie zmienia.
    if (function_exists('module_enabled') && !module_enabled('ika_enabled')) return true;

    $user = current_user();
    if (!$user) return true;
    $role = $user['role'] ?? '';

    // Jeśli sesja uwierzytelniona kluczem WebAuthn (FIDO2) — admin/editor są zwolnieni z IKA
    if (!empty($_SESSION['_webauthn_auth']) && in_array($role, ['admin', 'editor'], true)) {
        return true;
    }

    // Weryfikacja IKA wymagana dla:
    //  - admin, editor, crm_user — dostęp do operacji krytycznych / CRM
    //  - k30_consultant (dowolna rola) — przetwarza dane osobowe w Kartach 30
    $requires_ika = in_array($role, ['admin', 'editor', 'crm_user'], true);

    if (!$requires_ika) {
        // Sprawdź czy doradca K30 (przetwarza dane osobowe — wymaga IKA)
        try {
            $row = db_one("SELECT k30_consultant FROM users WHERE id=?", [(int)$user['id']]);
            $requires_ika = !empty($row['k30_consultant']);
        } catch (\Throwable $e) {
            // Kolumna nie istnieje jeszcze — nie blokuj
        }
    }

    // Nadpisanie per-user dla kontekstu CRM (crm_ika_required: NULL=domyślnie, 0=zwolniony, 1=wymuś)
    $uri_check = $context_url ?: ($_SERVER['REQUEST_URI'] ?? '');
    $in_crm = str_contains($uri_check, '/crm/') || str_contains($uri_check, '/crm?');
    if ($in_crm) {
        try {
            $ov = db_one("SELECT crm_ika_required FROM users WHERE id=?", [(int)$user['id']]);
            $flag = isset($ov['crm_ika_required']) && $ov['crm_ika_required'] !== null
                ? (int)$ov['crm_ika_required'] : null;
            if ($flag === 0) return true;          // admin zwolnił z IKA w CRM
            if ($flag === 1) $requires_ika = true; // admin wymusił IKA w CRM
        } catch (\Throwable $e) {}
    }

    if (!$requires_ika) return true;

    // Sprawdź token IKA w sesji
    if (!isset($_SESSION)) session_start();
    $ts = (int)($_SESSION['_ika_ts'] ?? 0);

    if ($ts > 0 && (time() - $ts) < $ttl) {
        // Sesja jeszcze ważna — sprawdź czy admin jej nie unieważnił w DB
        try {
            $rev = db_one("SELECT ika_revoked_at FROM users WHERE id = ?", [(int)$user['id']]);
            $revoked_at = $rev['ika_revoked_at'] ?? null;
            if ($revoked_at && strtotime($revoked_at) > $ts) {
                // Admin unieważnił sesję po jej utworzeniu — wymuś ponowną weryfikację
                unset($_SESSION['_ika_ts']);
                // przepuść niżej do return false
            } else {
                return true; // sesja ważna i nie unieważniona
            }
        } catch (\Throwable $e) {
            return true; // kolumna jeszcze nie istnieje lub brak DB — przepuszczamy
        }
    }

    // Usuń wygasły/unieważniony token
    unset($_SESSION['_ika_ts']);

    return false;
}

/**
 * Ustawia token IKA w sesji (wywoływane po poprawnej weryfikacji na bramie).
 */
function ika_set_verified(): void {
    if (!isset($_SESSION)) session_start();
    $_SESSION['_ika_ts'] = time();
}

/**
 * Czyści token IKA z sesji (wywoływane po wylogowaniu lub żądaniu ponownej weryfikacji).
 */
function ika_clear(): void {
    unset($_SESSION['_ika_ts']);
}

function next_contract_number(string $type): string {
    $table = table_for_type($type);
    $year  = date('Y');
    $row   = db_one("SELECT COUNT(*) AS cnt FROM {$table} WHERE numer_umowy LIKE ?", ["%/{$year}%"]);
    $n     = ($row['cnt'] ?? 0) + 1;
    $prefix = strtoupper(substr($type, 0, 3));
    return sprintf('%s/%04d/%s', $prefix, $n, $year);
}

// Umowy techniczne (wspolpraca_przed_2026) nie mają numeru — nie trafiają do RU.

// ── Ujednolicony szablon HTML maila systemowego ───────────────────────────────
function _feer_email_tpl(string $body_html, string $preheader = '', string $cta_url = '', string $cta_label = ''): string {
    $org  = defined('ORG_NAME') ? htmlspecialchars(ORG_NAME, ENT_QUOTES, 'UTF-8') : '';
    $year = date('Y');

    $pre = $preheader
        ? '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#f1f5f9">'
          . htmlspecialchars($preheader, ENT_QUOTES, 'UTF-8') . '&nbsp;</div>'
        : '';

    $cta_row = '';
    if ($cta_url !== '' && $cta_label !== '') {
        $cta_row = '<tr><td style="background:#ffffff;padding:0 32px 28px;text-align:center">'
                 . '<a href="' . htmlspecialchars($cta_url, ENT_QUOTES, 'UTF-8') . '"'
                 . ' style="background:#2563eb;color:#ffffff;text-decoration:none;'
                 . 'padding:11px 28px;border-radius:6px;font-weight:600;'
                 . 'display:inline-block;font-size:14px">'
                 . htmlspecialchars($cta_label, ENT_QUOTES, 'UTF-8')
                 . '</a></td></tr>';
    }

    return '<!DOCTYPE html><html lang="pl">'
         . '<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
         . '<body style="margin:0;padding:0;background:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif">'
         . $pre
         . '<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background:#f1f5f9;padding:28px 16px">'
         . '<tr><td align="center">'
         . '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:580px">'
         . '<tr><td style="background:#1e293b;padding:14px 32px;border-radius:8px 8px 0 0">'
         . '<span style="color:#e2e8f0;font-size:13px;font-weight:600;letter-spacing:.03em">' . $org . '</span>'
         . '</td></tr>'
         . '<tr><td style="background:#ffffff;padding:28px 32px;color:#1e293b;font-size:15px;line-height:1.65">'
         . $body_html
         . '</td></tr>'
         . $cta_row
         . '<tr><td style="background:#f8fafc;padding:14px 32px;border-top:1px solid #e2e8f0;border-radius:0 0 8px 8px;color:#94a3b8;font-size:11px;text-align:center">'
         . $org . ' &middot; ' . $year
         . '</td></tr>'
         . '</table></td></tr></table>'
         . '</body></html>';
}
