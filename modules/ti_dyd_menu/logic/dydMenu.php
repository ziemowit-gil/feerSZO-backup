<?php
/**
 * modules/ti_dyd_menu/logic/dydMenu.php — stałe menu boczne panelu dydaktyka (jedno źródło nawigacji).
 *
 * Jedno menu na KAŻDEJ stronie panelu (skórka ti-skin): sekcje prowadzącego (Mój panel, Kurs, Komunikacja, Zasoby)
 * oraz — dla kierownika, zastępcy i administratora (dyd_is_staff) — grupy kierownika ułożone wg rodzaju pracy,
 * od najczęściej używanych. Tryb Konsultacje (choose_mode.php) pokazuje sekcje konsultacji zamiast szkoleń.
 * Menu jest przyklejone do lewej krawędzi i zawsze widoczne (bez chowania); grupy to akordeon — otwarta ta z bieżącą stroną,
 * zwinięte pokazują sumę liczników — dzięki temu mieści się bez przewijania. Na telefonie wysuwane.
 *
 * Włączane w kursant/_layout_head.php (dydMenuBoot: klasa body + arkusz), rysowane w kursant/_layout_foot.php
 * (dydMenuRender) — w stopce, bo liczniki zakładek kursu ($_sb_ctabs w index.php) powstają po nagłówku strony.
 * _usos_bar.php i _kierownik_bar.php przy włączonym menu rysują już tylko okruszki.
 */

/** Czy menu jest włączone na tej stronie (ustawia dydMenuBoot). */
const DYD_MENU_LAYOUTS = ['top', 'side', 'portal'];

function dydMenuOn(): bool
{
    return !empty($GLOBALS['DYD_SIDE_MENU']);
}

/** Czy panel jest w widoku „portal” (wygląd jak Portal beneficjenta / nowy panel kursanta; ustawia dydMenuBoot). */
function dydPortalOn(): bool
{
    return !empty($GLOBALS['DYD_PORTAL']);
}

/**
 * Układ panelu: od 2026-12-05 („usuń klasyczny”) zawsze 'portal' — nowy widok w wyglądzie Portalu beneficjenta
 * (uczestnik/), bez skórki Metro. Klasyczne widoki 'top' i 'side' oraz przełącznik ?menu=… zostały usunięte;
 * zapisane preferencje dyd_menu_layout i settings.dyd_menu_layout nie mają już znaczenia.
 */
function dydMenuLayout(int $uid = 0): string
{
    return 'portal';
}

/** Wołane z _layout_head.php: włącza menu dla zalogowanego w panelu dydaktyka w skórce ti-skin. Zwraca klasę dla <body>. */
function dydMenuBoot(array $topbar, string $bodyClass): string
{
    if (($topbar['brand'] ?? '') !== 'Panel dydaktyka' || !str_contains($bodyClass, 'ti-skin')) return '';
    if (!function_exists('dyd_current') || !dyd_current()) return '';
    $cur = dyd_current();
    $layout = dydMenuLayout((int)($cur['user_id'] ?? 0));
    if ($layout === 'top') return '';   // układ „górne menu” — bez menu bocznego
    $GLOBALS['DYD_SIDE_MENU']  = true;
    $GLOBALS['DYD_HEADER_NAV'] = true;   // rząd sekcji nie jest już potrzebny ani w pasku, ani nad treścią
    if ($layout === 'portal') { $GLOBALS['DYD_PORTAL'] = true; return 'dyd-side-on dyd-portal'; }
    return 'dyd-side-on';
}

/**
 * Sekcje menu: [['key','label','sub'?(podpis),'items'=>[['tab','label','href','icon','n','v','blank','js'?]]], ...].
 * Kolejność = kolejność w menu. Grupy kierownika mają 'staff' => true (rysowane pod nagłówkiem „Kierownik”).
 */
/** Adres Greenlight (własne sale BBB prowadzącego, logowanie Logto): ustawienie ti_bbb_greenlight_url albo host serwera BBB; '' gdy BBB wyłączony. */
function dydMenuGreenlightUrl(): string
{
    if (!function_exists('org_setting') || org_setting('ti_bbb_enabled') !== '1') return '';
    $gl = trim(org_setting('ti_bbb_greenlight_url'));
    if ($gl === '' && ($h = parse_url(org_setting('ti_bbb_url'), PHP_URL_HOST))) $gl = 'https://' . $h . '/';
    return preg_match('~^https://~i', $gl) ? $gl : '';
}

function dydMenuSections(): array
{
    $g      = $GLOBALS;
    $staff  = function_exists('dyd_is_staff') && dyd_is_staff();
    $s      = function_exists('dyd_current') ? (dyd_current() ?? []) : [];
    $uid    = (int)($s['user_id'] ?? 0);
    $mode   = function_exists('dyd_mode') ? dyd_mode() : 'kursy';
    $c      = (int)($g['cur_course'] ?? 0);
    $gt     = fn(string $t) => 'index.php?tab=' . $t;
    $ct     = fn(string $t) => $c ? 'index.php?course=' . $c . '&tab=' . $t : 'index.php?tab=' . $t;
    $it     = fn(string $tab, string $label, string $href, string $icon, int $n = 0, string $v = 'secondary', bool $blank = false, string $js = '')
              => compact('tab', 'label', 'href', 'icon', 'n', 'v', 'blank', 'js');
    $nMsg   = (int)($g['dyd_msg_unread_total'] ?? 0);
    $nNot   = (int)($g['dyd_notices_unread'] ?? 0);
    $nAvail = isset($g['my_avail']) && is_array($g['my_avail']) ? count($g['my_avail']) : 0;
    $nProt  = isset($g['_my_pending_protocols']) && is_array($g['_my_pending_protocols']) ? count($g['_my_pending_protocols']) : 0;
    $nContr = isset($g['dyd_contracts']) && is_array($g['dyd_contracts'])
            ? count(array_filter($g['dyd_contracts'], fn($x) => contractStatusGroup($x['status'] ?? '') === 'active')) : 0;
    $canAn  = function_exists('dyd_can_analytics') && dyd_can_analytics();
    $isAdm  = function_exists('dyd_is_admin') && dyd_is_admin();
    $isKier = (function_exists('is_admin') && is_admin()) || (function_exists('ti_panel_role') && ti_panel_role($uid) === 'kierownik');
    $modes  = function_exists('dyd_modes_available') ? dyd_modes_available($s) : ['kursy'];
    // „Może rezerwować” (modules/ti_room_srs) — kierownik zawsze; skrót „Rezerwuj przestrzeń”
    $canBook = $staff;
    if (!$canBook && $uid) { try { $canBook = (bool)db_one("SELECT 1 FROM ti_room_srs_bookers WHERE user_id=?", [$uid]); } catch (\Throwable $e) {} }
    $nLcMine = 0; $nLcQueue = 0;   // Kontrola Lekcji i Wpisów: moje zaległe / kolejka audytora
    try {
        require_once dirname(__DIR__, 3) . '/modules/ti_lesson_control/logic/lessonControl.php';
        $nLcMine = tiLcInstructorPendingCount($uid);
        if ($staff) $nLcQueue = tiLcAuditorQueueCount();
    } catch (\Throwable $e) {}

    // Brak aktywnego certyfikatu do podpisu protokołów — czerwona odznaka (dawniej w górnym pasku sekcji)
    $nCert = 0;
    try { if (function_exists('dyd_cert_missing') && dyd_cert_missing()) $nCert = 1; } catch (\Throwable $e) {}
    $sec = [];

    if ($mode === 'konsultacje') {
        $sec[] = ['key' => 'konsultacje', 'label' => 'Konsultacje', 'items' => [
            $it('', 'Start',                 'konsultacjeStart.php',         'grid-3x3-gap'),
            $it('', 'Rezerwacje terminów',   'rezerwacje.php',               'calendar-check'),
            $it('', 'Kalendarz rezerwacji',  'rezerwacjeKalendarz.php',      'calendar3'),
            $it('', 'Szybka rezerwacja',     'rezerwacja.php?szybka=1',      'lightning'),
            ...($canBook ? [$it('', 'Rezerwuj przestrzeń', 'saleFormularz.php?_route=/nowa', 'door-open')] : []),
            $it('', 'Kolejka oczekujących',  'kolejka.php',                  'hourglass-split'),
            $it('', 'Karty konsultacji',     'konsultacje.php',              'clipboard2-check'),
            $it('', 'Nowa konsultacja',      'konsultacja.php?nowa=1',       'clipboard2-plus'),
            $it('', 'Klienci',               'konsultacjeKlienci.php',       'people'),
            $it('', 'Umowy PFRON',           'konsultacjePfron.php',         'building-fill-check'),
            $it('', 'Dokumenty i regulamin PFRON', 'konsultacjePfronDokumenty.php', 'file-earmark-text'),
            $it('', 'Wydruki i zestawienia', 'konsultacjeZestawienia.php',   'printer'),
            ...($staff ? [$it('', 'Ustawienia konsultacji', 'konsultacjeUstawienia.php', 'gear'), $it('', 'Dostęp konsultantów', 'konsultanciDostep.php', 'shield-lock')] : []),
        ]];
        $sec[] = ['key' => 'komunikacja', 'label' => 'Komunikacja', 'items' => [
            $it('', 'E-mail / SMS do beneficjentów', 'konsultacjeKomunikacja.php', 'send'),
            $it('komunikaty', 'Komunikaty', $gt('komunikaty'), 'megaphone', $nNot, 'warning'),
        ]];
        $sec[] = ['key' => 'moje', 'label' => 'Moje', 'items' => [
            $it('', 'Mój certyfikat', 'moj_certyfikat.php', 'shield-check', $nCert, 'danger'),
            $it('', 'Moje godziny',   'godziny.php',        'hourglass-split'),
            $it('', 'Login zastępczy', 'kontoZastepcze.php', 'key'),
        ]];
    } else {
        // Trzy krótkie grupy zamiast jednej długiej (polecenie 2026-12-12 „uporządkuj menu”):
        // „Mój panel” = bieżąca praca z dokumentacją, „Moje sprawy” = sprawy kadrowe prowadzącego, „Pomoc i ustawienia” na końcu
        $portal = dydPortalOn();
        $start = [
            $it('pulpit',          'Pulpit',            $gt('pulpit'),          'house'),
            // w widoku portalu „Wiadomości” są na górze menu, więc ogłoszenia placówki trafiają tutaj, a grupa „Komunikacja” znika
            ...($portal ? [$it('komunikaty', 'Komunikaty placówki', $gt('komunikaty'), 'megaphone', $nNot, 'warning')] : []),
            $it('',                'Moje protokoły',    'protokoly_moje.php',   'clipboard-check', $nProt, 'warning'),
            $it('',                'Protokoły zajęć',   'protokoly_zajec.php',  'journal-check'),
            $it('',                'Moje wpisy',        'kontrolaWpisow.php',   'journal-check', $nLcMine, 'danger'),
            $it('frekwencja_grup', 'Frekwencja grup',   $gt('frekwencja_grup'), 'graph-up'),
            $it('',                'Hospitacje',        'hospitacje.php',       'clipboard2-pulse'),
            $it('',                'Nowi z naboru',     'nabor.php?_route=/prowadzacy', 'person-plus'),
            $it('wydruki',         'Wydruki',           $gt('wydruki'),         'printer'),
        ];
        if (function_exists('dyd_plan_cykliczny_enabled') && dyd_plan_cykliczny_enabled()) $start[] = $it('cykliczne', 'Plan cykliczny', $gt('cykliczne'), 'arrow-repeat');
        if ($canAn && !$staff) $start[] = $it('', 'Analityka TI', 'analityka.php', 'speedometer2');
        $sprawy = [
            $it('dostepnosc',      'Moja dostępność',   $gt('dostepnosc'),      'calendar-check', $nAvail),
            $it('',                'Moje godziny',      'godziny.php',          'hourglass-split'),
            $it('',                'Moje zgłoszenia',   'mojeZgloszenia.php',   'inbox'),
            $it('',                'Moje noclegi',      'noclegi.php',          'moon-stars'),
            $it('',                'Zgłoszenia noclegów','mojeNoclegi.php',      'house-door'),
            $it('',                'Umowa',             'index.php?tab=formalnosci#umowa', 'file-earmark-text', $nContr, 'success'),
            $it('',                'Mój certyfikat',    'moj_certyfikat.php',   'shield-check', $nCert, 'danger'),
        ];
        // Portal Usług IT (instrukcje, awarie, kontakt do IT) — nowy adres na hoście SZO, otwiera się w nowej karcie
        require_once dirname(__DIR__, 2) . '/it_portal/lib/itPortalLink.php';
        $pomoc = [
            $it('pomoc', 'Gdzie co jest', $gt('pomoc'), 'signpost-split'),
            $it('', 'Usługi IT', itPortalPublicUrl(), 'life-preserver', 0, 'secondary', true),
            $it('', 'Powiadomienia',   '#', 'bell',     0, 'secondary', false, 'window.dydShowFlashPref && window.dydShowFlashPref()'),
            $it('', 'Tour powitalny',  '#', 'signpost', 0, 'secondary', false, 'window.dydStartTour && window.dydStartTour()'),
        ];
        // Widok „portal”: na górze własne wersje najczęstszych rzeczy prowadzącego (strony w stylu Portalu beneficjenta),
        // pod nimi pozostałe ekrany panelu w grupach
        if ($portal) {
            $sec[] = ['key' => 'codzien', 'label' => 'Na co dzień', 'flat' => true, 'items' => [
                $it('', 'Start', 'start.php', 'house'),
                $it('', 'Moje zajęcia i plan', 'zajecia.php', 'calendar-week'),
                $it('', 'Lista obecności', 'obecnosc.php', 'person-check'),
                $it('', 'Oceny i zadania', 'oceny.php', 'award'),
                $it('', 'Materiały', 'materialy.php', 'folder2-open'),
                $it('', 'Komunikaty do grupy', 'komunikaty.php', 'megaphone'),
                $it('wiadomosci', 'Wiadomości', $gt('wiadomosci'), 'chat-dots', $nMsg, 'danger'),
            ]];
        }
        $sec[] = ['key' => 'start', 'label' => 'Mój panel', 'items' => $start];
        $sec[] = ['key' => 'sprawy', 'label' => 'Moje sprawy', 'items' => $sprawy];

        // Kurs: zakładki bieżącej grupy z licznikami (index.php: $_sb_ctabs), poza index.php — same wejścia
        $kurs = [];
        $icons = ['lekcje' => 'calendar-week', 'uczestnicy' => 'people', 'plan' => 'calendar3', 'protokol' => 'card-checklist', 'zadania' => 'journal-check',
                  'materialy' => 'collection-play', 'nieobecnosci' => 'person-x', 'oceny' => 'journal-bookmark', 'program' => 'list-check', 'egzaminy' => 'patch-question'];
        if (!empty($g['_sb_ctabs']) && is_array($g['_sb_ctabs'])) {
            foreach ($g['_sb_ctabs'] as $k => [$ico, $lbl, $n, $v]) {
                if ($staff && $k === 'rozliczenia') continue;   // u kierownika w Finansach
                $kurs[] = $it((string)$k, (string)$lbl, (string)($g['_sb_chref'][$k] ?? $ct((string)$k)), (string)$ico, (int)$n, $v !== '' ? (string)$v : 'secondary');
            }
        } else {
            foreach (['lekcje' => 'Lekcje', 'uczestnicy' => 'Uczestnicy', 'plan' => 'Plan zajęć', 'protokol' => 'Protokoły', 'zadania' => 'Zadania', 'materialy' => 'Materiały',
                      'nieobecnosci' => 'Nieobecności', 'oceny' => 'Oceny', 'program' => 'Sylabus', 'egzaminy' => 'Testy i egzaminy'] as $k => $lbl) {
                $kurs[] = $it($k, $lbl, $ct($k), $icons[$k]);
            }
        }
        $kurs[] = $it('formalnosci', 'Formalności', $gt('formalnosci'), 'folder-check');
        $sec[] = ['key' => 'kurs', 'label' => 'Kurs', 'sub' => (string)($g['course']['name'] ?? ''), 'items' => $kurs];

        if (!$portal) $sec[] = ['key' => 'komunikacja', 'label' => 'Komunikacja', 'items' => [
            $it('wiadomosci', 'Wiadomości', $gt('wiadomosci'), 'chat-dots', $nMsg, 'danger'),
            $it('komunikaty', 'Komunikaty', $gt('komunikaty'), 'megaphone', $nNot, 'warning'),
        ]];
        $zasoby = [
            $it('dysk', 'Mój dysk',              $gt('dysk'),               'hdd'),
            $it('zoom', 'Zajętość Zoom',         $gt('zoom'),               'camera-video'),
            $it('',     'Biblioteka materiałów', '../ext/index.php?as=dyd', 'collection'),
            $it('',     'Sale / lokalizacje',    'sale.php',                'geo-alt'),
        ];
        $gl = dydMenuGreenlightUrl();
        if ($gl !== '') $zasoby[] = $it('', 'Moje sale BBB (Greenlight)', $gl, 'easel', 0, 'secondary', true);
        if ($canBook) $zasoby[] = $it('', 'Rezerwuj przestrzeń', 'saleFormularz.php?_route=/nowa', 'door-open');
        if (in_array('konsultacje', $modes, true)) {
            $zasoby[] = $it('', 'Rezerwacje konsultacji', 'rezerwacje.php', 'calendar-check');
            $zasoby[] = $it('', 'Karty konsultacji',      'konsultacje.php', 'clipboard2-check');
        }
        $zasoby[] = $it('', 'PFR1 — informacja PFRON', 'wnioskiDop.php?_route=%2Fpfr1', 'file-earmark-medical');
        $sec[] = ['key' => 'zasoby', 'label' => 'Zasoby', 'items' => $zasoby];
        $sec[] = ['key' => 'pomoc', 'label' => 'Pomoc i ustawienia', 'items' => $pomoc];
    }

    if (!$staff) return $sec;

    // ── Kierownik: grupy wg rodzaju pracy, od najczęściej używanych ──────────────
    $scPending = 0;
    try { require_once dirname(__DIR__, 3) . '/modules/ti_scheduler/logic/schedulerWorkflow.php'; $scPending = (int)sc_pending_count(); } catch (\Throwable $e) {}
    $nRebook = 0;
    try { require_once dirname(__DIR__, 3) . '/includes/ti_leaves.php'; $nRebook = ti_rebook_open_count(); } catch (\Throwable $e) {}
    // Liczniki grup kierownika (4 zapytania na KAŻDEJ stronie panelu) — jeden wpis cache Redis na 60 s w grupie 'menu'
    // (podbijanej każdym zapisem, więc po akcji i przekierowaniu liczniki są od razu aktualne); bez Redisa liczone na bieżąco.
    $cnt = function (): array {
        $sfPending = 0;
        try { $sfPending = (int)(db_one("SELECT COUNT(*) AS c FROM k30_ti_sfile WHERE status='pending' AND deleted_at IS NULL")['c'] ?? 0); } catch (\Throwable $e) {}
        $nNabor = 0;   // Nabór do grup: nowe zgłoszenia potwierdzone przez opiekunów (modules/ti, tabela może jeszcze nie istnieć)
        try { $nNabor = (int)(db_one("SELECT COUNT(*) AS c FROM ti_nabor_submissions WHERE status='new'")['c'] ?? 0); } catch (\Throwable $e) {}
        $nLd = 0;   // Licencje AM5/AM7: oświadczenia do weryfikacji + projekty decyzji AM7 (modules/ti_licencje_dydaktyczne, tabela może jeszcze nie istnieć)
        try { $nLd = (int)(db_one("SELECT (SELECT COUNT(*) FROM license_assignments WHERE status='submitted')
                                        + (SELECT COUNT(*) FROM licenses WHERE form_kind='AM7' AND request_status='started' AND decision_data LIKE '%prepared_at%') AS c")['c'] ?? 0); } catch (\Throwable $e) {}
        try { $nLd += (int)(db_one("SELECT COUNT(*) AS c FROM license_operations WHERE status='pending'")['c'] ?? 0); } catch (\Throwable $e) {}
        $nAmsk = 0;   // Korekty AMSK czekające na odręczny podpis kierownika (modules/ti_licencje_dydaktyczne, tabela może jeszcze nie istnieć)
        try { $nAmsk = (int)(db_one("SELECT COUNT(*) AS c FROM license_corrections WHERE status='pending'")['c'] ?? 0); } catch (\Throwable $e) {}
        $nLic = 0;   // wnioski o płatne licencje czekające na Helpdesk (modules/claude_billing, tabela może jeszcze nie istnieć)
        try { $nLic = (int)(db_one("SELECT COUNT(*) AS c FROM claude_subscriptions WHERE status='requested' AND is_test=0")['c'] ?? 0); } catch (\Throwable $e) {}
        $nDop = 0;   // Wnioski DOP1/DOP2 czekające na obsługę (modules/ti_dop, tabela może jeszcze nie istnieć)
        try { $nDop = (int)(db_one("SELECT COUNT(*) AS c FROM dop_requests WHERE status IN ('verify','approve','execute')")['c'] ?? 0); } catch (\Throwable $e) {}
        return compact('sfPending', 'nNabor', 'nLd', 'nDop', 'nAmsk', 'nLic');
    };
    $cn = function_exists('szo_cache_remember') ? szo_cache_remember(szo_cache_gkey('menu', 'dyd_staff_counts'), 60, $cnt) : $cnt();
    [$sfPending, $nNabor, $nLd, $nDop, $nAmsk, $nLic] = [(int)($cn['sfPending'] ?? 0), (int)($cn['nNabor'] ?? 0), (int)($cn['nLd'] ?? 0), (int)($cn['nDop'] ?? 0), (int)($cn['nAmsk'] ?? 0), (int)($cn['nLic'] ?? 0)];
    $rozDebt = (int)($g['_sb_roz_debt'] ?? 0);

    $sec[] = ['key' => 'k_grupy', 'staff' => true, 'label' => 'Grupy i zajęcia', 'items' => [
        $it('grupy',        'Przegląd grup',           $gt('grupy'),          'people'),
        $it('kursy',        'Zarządzanie kursami',     $gt('kursy'),          'collection'),
        $it('',             'Szkolenia krótkie (SzK)', 'grupaUproszczona.php', 'lightning-charge'),
        $it('praca_wlasna', 'Praca własna',            $gt('praca_wlasna'),   'journal-text'),
        $it('',             'Linki do planów grup',    'planLinki.php',       'link-45deg'),
        $it('',             'Log operacji na grupach', 'log_grup.php',        'clock-history'),
    ]];
    $sec[] = ['key' => 'k_uczestnicy', 'staff' => true, 'label' => 'Uczestnicy', 'items' => [
        $it('', 'Ewidencja Uczestników', 'konta.php',             'person-badge'),
        $it('', 'Podgląd klientów',      'klienci.php',           'person-lines-fill'),
        $it('', 'Zapisy na zajęcia',     'rekrutacja.php',        'ticket-perforated'),
        $it('', 'Nabór do grup',         'nabor.php',             'person-plus', $nNabor, 'primary'),
        $it('', 'Dokumenty kursantów',   'dokumentyKursanta.php', 'folder2-open', $sfPending, 'warning'),
        $it('', 'Umowy szkoleniowe',     'umowaSzkolenia.php',    'file-earmark-text'),
        // licencje (programy, pula, AM5/AM7, korekty AMSK, płatne licencje, ceny) — w Panelu Licencji (/licencje/; polecenie 2026-11-10); tu tylko wejście
        $it('', 'Panel Licencji (licencje i ceny)', 'panelLicencji.php', 'key'),
        $it('', 'Microsoft 365',         'microsoft365.php',      'microsoft'),
        $it('', 'Regulaminy',            'regulaminy.php',        'file-earmark-text'),
        $it('', 'Program poleceń',       'polecenia.php',         'gift'),
        $it('', 'Mail onboardingowy',    'kursanci_onboarding.php', 'envelope-paper'),
    ]];
    $sec[] = ['key' => 'k_finanse', 'staff' => true, 'label' => 'Finanse', 'items' => [
        $it('',            'Rozliczenia kursantów',    'billing.php',            'receipt'),
        $it('rozliczenia', 'Rozliczenia grupy',        $ct('rozliczenia'),       'receipt-cutoff', $rozDebt, 'danger'),
        $it('',            'Przypomnienia o wpłatach', 'przypomnieniaWplat.php', 'cash-coin'),
        $it('',            'Subkonto kursanta',        'subkonto.php',           'bank'),
        $it('',            'Nadpłaty uczestników',     'overpayments.php',       'piggy-bank'),
        $it('',            'Dokumenty rozliczeniowe', 'wnioskiDop.php',     'file-earmark-check', $nDop, 'warning'),
        $it('',            'Stawki godzinowe (raport)', 'wnioskiDop.php?_route=%2Fstawki', 'calculator'),
        $it('',            'Cenniki i rabaty',         'pricing.php',            'tags'),
        $it('wypłaty',     'Wypłaty prowadzących',     $gt('wypłaty'),           'cash-stack'),
        $it('',            'Żetony SZO',               'zetony.php',             'ticket-detailed'),
    ]];
    $sec[] = ['key' => 'k_kontrola', 'staff' => true, 'label' => 'Kontrola i raporty', 'items' => array_values(array_filter([
        $it('', 'Zaległe protokoły',  'protokoly.php',         'exclamation-octagon'),
        $it('', 'Audyt dzienników',   'audyt_dziennikow.php',  'clipboard2-check'),
        $it('', 'Kontrola wpisów',    'kontrolaWpisow.php',    'journal-check', $nLcQueue, 'warning'),
        $it('', 'Hospitacje i wizytacje', 'hospitacje.php',    'clipboard2-pulse'),
        $it('', 'Wydruki i raporty',  'wydruki.php',           'printer'),
        $it('', 'Godziny w miesiącach', 'raportGodzin.php',    'calendar3'),
        $it('', 'Przychód i prognozy',  'raportPrzychodu.php', 'cash-coin'),
        $it('', 'Raport odwołanych',  'raport_odwolanych.php', 'calendar-x'),
        $canAn ? $it('', 'Analityka TI', 'analityka.php', 'speedometer2') : null,
    ]))];
    $sec[] = ['key' => 'k_plan', 'staff' => true, 'label' => 'Planowanie', 'items' => [
        $it('', 'Planista zajęć',         'planista.php',        'calendar3-range'),
        $it('', 'Zgłoszenia trenerów',    'zgloszenia.php',      'inbox', $scPending, 'warning'),
        $it('', 'Nowe terminy po odwołaniu', 'nowyTermin.php',   'calendar-plus', $nRebook, 'warning'),
        $it('', 'Generator ciągów zajęć', 'generatorCiagow.php', 'magic'),
        $it('', 'Raporty planisty',       'raportyPlanisty.php', 'bar-chart-line'),
        $it('', 'Liczba dostępnych godzin', 'kadraGodziny.php', 'hourglass-split', (function () { try { require_once dirname(__DIR__, 2) . '/ti_scheduler/logic/hoursPlanning.php'; return sc_hreq_pending_count(); } catch (\Throwable $e) { return 0; } })(), 'warning'),
        $it('', 'Sale / lokalizacje',     'sale.php',            'geo-alt'),
        $it('', 'Formularze rezerwacji sal', 'saleFormularz.php', 'file-earmark-text'),
        $it('', 'Okresy nauczania',       'okresy.php',          'calendar-range'),
        $it('', 'Dni wolne',              'dni_wolne.php',       'calendar-x'),
        $it('', 'Rodzaje zajęć',          'przedmioty.php',      'tags'),
    ]];
    $sec[] = ['key' => 'k_kadra', 'staff' => true, 'label' => 'Kadra', 'items' => array_values(array_filter([
        $it('', 'Dostępności prowadzących',    'dostepnosci.php',  'clock-history'),
        $it('', 'Urlopy prowadzących',         'urlopy.php',       'airplane'),
        $it('', 'Godziny prowadzących',        'godziny.php',      'hourglass-split'),
        $it('', 'Noclegi kadry',               'noclegi.php',      'moon-stars'),
        $it('', 'Zgłoszenia noclegów',         'mojeNoclegi.php',  'house-door'),
        $it('', 'Limity i kwalifikacje kadry', 'kadraLimity.php',  'person-gear'),
        $it('', 'Zespół i role',               'zespol.php',       'people-fill'),
        $isKier ? $it('', 'Certyfikaty prowadzących', 'certyfikaty.php', 'shield-check') : null,
        $it('', 'Role w panelu TI', rtrim(APP_URL, '/') . '/tozsamosc/ti_role.php', 'person-gear'),
    ]))];
    $sec[] = ['key' => 'k_komunikacja', 'staff' => true, 'label' => 'Komunikacja z kursantami', 'items' => [
        $it('komunikacja', 'SMS i mailing',   $gt('komunikacja'),   'send'),
        $it('',            'Wysyłka tygodniowa', 'tygodniowaWysylka.php', 'calendar-week'),
        $it('',            'Szablony e-mail', 'szablonyEmail.php',  'envelope-paper'),
        $it('',            'Szablony SMS',    'szablonySms.php',    'chat-left-text'),
    ]];
    $sec[] = ['key' => 'k_system', 'staff' => true, 'label' => 'System', 'items' => array_values(array_filter([
        $it('', 'Wyłączenia panelu', 'wylaczenia.php', 'moon'),
        $it('', 'BigBlueButton',     'bbb.php',        'camera-video'),
        $it('', 'Testy',             'testy.php',      'bug'),
        $isAdm ? $it('', 'Konta testowe', 'kontaTestowe.php', 'person-badge') : null,
        $it('', 'Pełny moduł TI', rtrim(APP_URL, '/') . '/karty30/ti/index.php', 'box-arrow-up-right', 0, 'secondary', true),
    ]))];
    return $sec;
}

/** Czy pozycja wskazuje bieżący ekran: zakładka index.php albo ten sam plik z pasującymi parametrami. */
function dydMenuIsActive(array $i): bool
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($i['js'] !== '' || $i['href'] === '#') return false;
    if ($script === 'index.php') return $i['tab'] !== '' && $i['tab'] === (string)($GLOBALS['tab'] ?? '');
    $u = parse_url($i['href']);
    if (basename((string)($u['path'] ?? '')) !== $script || str_contains((string)($u['path'] ?? ''), '/')) return false;
    if ($script === 'licencjeDydaktyczne.php') {   // jeden plik wejścia, kilka pozycji menu: pulpit AM5/AM7, Korekty AMSK (_route=/korekty…), ANT1 (_route=/ant1)
        $route = (string)($_GET['_route'] ?? '');
        foreach (['korekty', 'ant1'] as $sub) if (str_contains((string)($u['query'] ?? ''), $sub)) return str_starts_with($route, '/' . $sub);
        return !str_starts_with($route, '/korekty') && !str_starts_with($route, '/ant1');
    }
    parse_str((string)($u['query'] ?? ''), $q);
    foreach ($q as $k => $v) if ((string)($_GET[$k] ?? '') !== (string)$v) return false;
    return true;
}

/** HTML menu (wołane w _layout_foot.php). Grupy jako akordeon: otwarta jedna (z bieżącą stroną), reszta jednym kliknięciem. */
function dydMenuRender(): string
{
    $secs = dydMenuSections();
    // Bieżąca pozycja (pierwsza pasująca) i grupa, która ją zawiera — ta grupa jest otwarta
    $activeKey = '';
    foreach ($secs as $si => $s) {
        foreach ($s['items'] as $ii => $i) {
            if ($activeKey === '' && dydMenuIsActive($i)) { $activeKey = $s['key']; $secs[$si]['items'][$ii]['active'] = true; }
        }
    }
    if ($activeKey === '') $activeKey = (string)($secs[0]['key'] ?? '');
    ob_start(); ?>
<nav class="dyd-side" id="dydSide" aria-label="Menu panelu dydaktyka">
  <div class="dyd-side-in">
  <?php $staffHead = false; foreach ($secs as $s):
    $open = $s['key'] === $activeKey;
    $sum  = array_sum(array_map(fn($i) => (int)$i['n'], $s['items']));
    $warn = $sum > 0 && array_filter($s['items'], fn($i) => $i['n'] > 0 && $i['v'] === 'danger');
    if (!empty($s['staff']) && !$staffHead): $staffHead = true; ?>
    <div class="dyd-side-band" aria-hidden="true">Kierownik</div>
  <?php endif; ?>
    <section class="dyd-side-sec<?= $open ? ' is-open' : '' ?><?= !empty($s['staff']) ? ' dyd-side-sec--staff' : '' ?> dyd-side-sec--<?= h($s['key']) ?>">
      <h2><button type="button" class="dyd-side-grp" id="dydSideB-<?= h($s['key']) ?>" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="dydSideL-<?= h($s['key']) ?>">
        <span class="dyd-side-grp-l"><?= !empty($s['staff']) ? '<span class="visually-hidden">Kierownik: </span>' : '' ?><?= h($s['label']) ?></span>
        <?php if ($sum > 0): ?><span class="badge <?= $warn ? 'text-bg-danger' : 'text-bg-warning' ?>"><?= $sum ?><span class="visually-hidden"> do uwagi</span></span><?php endif; ?>
        <i class="bi bi-chevron-down dyd-side-chev" aria-hidden="true"></i>
      </button></h2>
      <ul id="dydSideL-<?= h($s['key']) ?>"<?= $open ? '' : ' hidden' ?>>
      <?php if (($s['sub'] ?? '') !== ''): ?><li class="dyd-side-sub"><?= h($s['sub']) ?></li><?php endif; ?>
      <?php foreach ($s['items'] as $i): $act = !empty($i['active']); ?>
        <li><a href="<?= h($i['href']) ?>"<?= $act ? ' class="active" aria-current="page"' : '' ?><?= $i['blank'] ? ' target="_blank" rel="noopener"' : '' ?><?= $i['js'] !== '' ? ' role="button" onclick="' . h($i['js']) . '; return false;"' : '' ?>>
          <i class="bi bi-<?= h($i['icon']) ?>" aria-hidden="true"></i><span class="dyd-side-t"><?= h($i['label']) ?></span>
          <?php if ($i['n'] > 0): ?><span class="badge text-bg-<?= h($i['v']) ?>"><?= (int)$i['n'] ?></span><?php endif; ?>
          <?php if ($i['blank']): ?><i class="bi bi-box-arrow-up-right dyd-side-ext" aria-hidden="true"></i><span class="visually-hidden"> (otwiera się w nowej karcie)</span><?php endif; ?>
        </a></li>
      <?php endforeach; ?>
      </ul>
    </section>
  <?php endforeach; ?>
  </div>
</nav>
<script>
(function () {
  var nav = document.getElementById('dydSide'), hdr = document.querySelector('body > header'), btn = document.getElementById('dydSideToggle');
  if (!nav) return;
  // Menu zaczyna się pod paskiem górnym, a po jego zniknięciu przy przewijaniu — od górnej krawędzi ekranu
  var tick = false;
  function place() { tick = false; var b = hdr ? Math.max(0, hdr.getBoundingClientRect().bottom) : 0; document.documentElement.style.setProperty('--dyd-side-top', b + 'px'); }
  function req() { if (!tick) { tick = true; requestAnimationFrame(place); } }
  place(); window.addEventListener('scroll', req, { passive: true }); window.addEventListener('resize', req);
  // Akordeon: otwarta jedna grupa; otwarcie innej zamyka poprzednią (menu mieści się bez przewijania)
  nav.addEventListener('click', function (e) {
    var b = e.target.closest('.dyd-side-grp'); if (!b) return;
    var willOpen = b.getAttribute('aria-expanded') !== 'true';
    nav.querySelectorAll('.dyd-side-grp[aria-expanded="true"]').forEach(function (o) {
      if (o === b) return; o.setAttribute('aria-expanded', 'false'); document.getElementById(o.getAttribute('aria-controls')).hidden = true; o.closest('.dyd-side-sec').classList.remove('is-open');
    });
    b.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    document.getElementById(b.getAttribute('aria-controls')).hidden = !willOpen;
    b.closest('.dyd-side-sec').classList.toggle('is-open', willOpen);
  });
  // Telefon: menu wysuwane przyciskiem „Menu”; Esc zamyka, fokus wraca na przycisk
  function open(on) { document.documentElement.classList.toggle('dyd-side-open', on); if (btn) btn.setAttribute('aria-expanded', on ? 'true' : 'false');
    if (on) { var f = nav.querySelector('a.active') || nav.querySelector('.dyd-side-grp'); if (f) f.focus(); } else if (btn) btn.focus(); }
  if (btn) btn.addEventListener('click', function () { open(!document.documentElement.classList.contains('dyd-side-open')); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && document.documentElement.classList.contains('dyd-side-open')) open(false); });
  var ov = document.getElementById('dydSideOverlay'); if (ov) ov.addEventListener('click', function () { open(false); });
})();
</script>
<?php
    return (string)ob_get_clean();
}
