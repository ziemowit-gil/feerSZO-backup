<?php
/**
 * karty30/ti/kursant/portal.php — przejście z panelu kursanta do Portalu beneficjenta (wspólne logowanie CRM + TI).
 * Zalogowany kursant dostaje jednorazowy token (2 min) i trafia na uczestnik/wejdz.php. Bez kartoteki w CRM — komunikat.
 */
require_once dirname(__DIR__, 3) . '/config.php';
require_once dirname(__DIR__, 3) . '/includes/db.php';
require_once dirname(__DIR__, 3) . '/includes/functions.php';
require_once dirname(__DIR__, 3) . '/includes/karty30.php';
require_once dirname(__DIR__, 3) . '/includes/crm.php';
require_once dirname(__DIR__, 3) . '/includes/crm_portal.php';
require_once __DIR__ . '/auth.php';
$student = student_require();
if (!crm_portal_enabled()) { header('Location: index.php'); exit; }
$acc = db_one("SELECT * FROM k30_ti_student_accounts WHERE id=?", [(int)$student['id']]);
$cid = $acc ? crm_portal_contact_for_account($acc) : null;
if (!$cid || !(crm_portal_is_active($cid) || crm_portal_auto()['ti'])) {
    header('Location: index.php?portal=brak'); exit;
}
$t = crm_portal_token_create($cid, 'kursant', null, (int)$acc['id']);
crm_portal_log($cid, 'from_ti', 'konto ' . (int)$acc['id']);
header('Location: ' . crm_portal_url('wejdz.php?t=' . $t['token'])); exit;
