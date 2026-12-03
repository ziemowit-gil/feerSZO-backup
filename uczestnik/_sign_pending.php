<?php
/**
 * uczestnik/_sign_pending.php — dokumenty czekające na tę osobę (2026-12-04): podpis elektroniczny, na który przyszła
 * jej kolej (eSign), i dokumenty instytucji szkoleniowej do akceptacji (ti_student_folder). Ta sama zasada co lista
 * w uczestnik/dokumenty.php. Używa okienko na stronie Start (raz na sesję portalu).
 * @return list<array{title:string, href:string, type:string, due:string}>
 */
function portal_docs_waiting(array $c): array {
    if (!crm_portal_section_on('dokumenty')) return [];
    $root = dirname(__DIR__);
    $out = [];
    $emails = [];
    $add = function ($m) use (&$emails) { $m = mb_strtolower(trim((string)$m)); if (filter_var($m, FILTER_VALIDATE_EMAIL)) $emails[$m] = true; };
    $add($c['email'] ?? '');
    $cids = crm_portal_client_ids($c);
    if ($cids) foreach (db_all("SELECT email FROM k30_clients WHERE id IN (" . implode(',', array_map('intval', $cids)) . ")") as $r) $add($r['email']);
    $emails = array_keys($emails);
    try {
        require_once $root . '/modules/eSign/logic/ESign.php';
        ESign::migrate();
        if ($emails) foreach (db_all("SELECT s.*, e.title, e.status AS env_status, e.expires_at FROM esign_signers s JOIN esign_envelopes e ON e.id=s.envelope_id
                 WHERE LOWER(TRIM(s.email)) IN (" . implode(',', array_fill(0, count($emails), '?')) . ") AND e.status='w_toku'
                 AND s.status NOT IN ('podpisal','odrzucil') ORDER BY e.created_at DESC LIMIT 20", $emails) as $s) {
            if (!ESign::isTurn(['status' => $s['env_status'], 'id' => $s['envelope_id']], $s)) continue;
            $out[] = ['title' => (string)$s['title'], 'href' => 'dokumenty.php?d=s' . (int)$s['id'], 'type' => 'do podpisu', 'due' => (string)($s['expires_at'] ?? '')];
        }
    } catch (\Throwable $e) {}
    if (crm_portal_section_on('kursant')) {
        try {
            require_once $root . '/includes/karty30.php';
            require_once $root . '/modules/ti_student_folder/logic/studentFolder.php';
            foreach (crm_portal_student_accounts((int)$c['id']) as $a)
                foreach (TiStudentFolder::requests((int)$a['id']) as $r)
                    if ($r['status'] === 'pending') $out[] = ['title' => (string)$r['title'], 'href' => 'dokumenty.php?d=r' . (int)$r['id'], 'type' => 'do akceptacji', 'due' => (string)($r['due_date'] ?? '')];
        } catch (\Throwable $e) {}
    }
    return $out;
}
