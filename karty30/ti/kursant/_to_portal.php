<?php
/**
 * karty30/ti/kursant/_to_portal.php — stary panel kursanta wyłączony dla kursantów (2026-12-04): wejście do panelu
 * przenosi do Portalu beneficjenta (jednorazowy token jak w portal.php), a zakładki, które portal już ma, otwierają
 * swoje odpowiedniki. Zostają w starym panelu:
 *   - podgląd „zaloguj jako” (kierownik, prowadzący, administrator: $student['imp']),
 *   - kursant bez kartoteki w CRM albo bez dostępu do portalu (inaczej nie miałby gdzie wejść),
 *   - testy i egzaminy, ustawienia konta, regulaminy, zgłoszenie problemu i Mój dysk otwierają się w ramce portalu
 *     (uczestnik/panel.php?tab=…, tryb KUR_EMBED); pozostałe zakładki bez odpowiednika (zapisy, vLab, PFRON…) działają po staremu.
 */
function kursant_portal_target(string $tab): ?string {
    $map = [
        '' => 'index.php', 'start' => 'index.php', 'dane' => 'dane.php',
        'lekcje' => 'kursant.php?w=lekcje', 'plan' => 'kursant.php?w=lekcje', 'zadania' => 'kursant.php?w=zadania',
        'materialy' => 'kursant.php?w=materialy', 'oceny' => 'kursant.php?w=oceny', 'frekwencja' => 'kursant.php?w=frekwencja',
        'rozliczenia' => 'kursant.php?w=rozliczenia', 'platnosci' => 'kursant.php?w=rozliczenia', 'licencje' => 'kursant.php?w=uslugi',
        'komunikaty' => 'sprawy.php?karta=panel', 'wiadomosci' => 'sprawy.php', 'upowaznieni' => 'upowaznieni.php',
        'poczta' => 'claude.php', 'dokumenty' => 'dokumenty.php?karta=teczka',
    ];
    // Zakładki bez własnej wersji w portalu: osadzone w ramce portalu (uczestnik/panel.php)
    foreach (['egzaminy', 'testy', 'ustawienia', 'regulaminy', 'problem', 'dysk'] as $t) $map[$t] ??= 'panel.php?tab=' . $t;
    return $map[$tab] ?? null;
}

function kursant_to_portal(array $student): void {
    if (defined('KUR_EMBED') || !empty($student['imp']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (array_diff(array_keys($_GET), ['tab'])) return;   // linki z parametrami (lekcja, plik, akcja) obsługuje jeszcze stary panel
    $target = kursant_portal_target((string)($_GET['tab'] ?? ''));
    if ($target === null) return;
    try {
        require_once dirname(__DIR__, 3) . '/includes/crm.php';
        require_once dirname(__DIR__, 3) . '/includes/crm_portal.php';
        if (!crm_portal_enabled()) return;
        $acc = db_one("SELECT * FROM k30_ti_student_accounts WHERE id=?", [(int)$student['id']]);
        $cid = $acc ? crm_portal_contact_for_account($acc) : null;
        if (!$cid || !(crm_portal_is_active($cid) || crm_portal_auto()['ti'])) return;
        $t = crm_portal_token_create($cid, 'kursant', null, (int)$acc['id']);
        crm_portal_log($cid, 'from_ti', 'konto ' . (int)$acc['id'] . ' (stary panel wyłączony)');
    } catch (\Throwable $e) { error_log('[kursant_to_portal] ' . $e->getMessage()); return; }
    header('Location: ' . crm_portal_url('wejdz.php?t=' . rawurlencode($t['token']) . '&n=' . rawurlencode($target)));
    exit;
}
