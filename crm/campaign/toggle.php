<?php
/**
 * crm/campaign/toggle.php — włącza / wyłącza kampanie mailowe CRM (ustawienie crm_campaigns_off).
 * Tylko administrator, POST z CSRF. off=1 — wyłącz (realizuje Mautic), off=0 — włącz.
 */
require_once dirname(dirname(__DIR__)) . '/config.php';
require_once dirname(dirname(__DIR__)) . '/includes/db.php';
require_once dirname(dirname(__DIR__)) . '/includes/auth.php';
require_once dirname(dirname(__DIR__)) . '/includes/functions.php';
require_once dirname(dirname(__DIR__)) . '/includes/crm.php';

require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_admin()) {
    header('Location: ' . APP_URL . '/crm/campaign/index.php'); exit;
}
csrf_check();
$off = ($_POST['off'] ?? '') === '1';
crm_setting_save('crm_campaigns_off', $off ? '1' : '0');
flash_set('success', $off ? 'Kampanie mailowe w CRM wyłączone — realizuje je Mautic.' : 'Kampanie mailowe w CRM włączone.');
header('Location: ' . APP_URL . ($off ? '/crm/paths.php' : '/crm/campaign/index.php')); exit;
