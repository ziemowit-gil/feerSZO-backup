<?php
/**
 * karty30/ti/kursant/kom.php — krótki link z SMS-a o komunikacie grupy: kursant.feer.org.pl/kom/abc123
 * (reguła w .htaccess; kod = 3 litery + 3 cyfry z k30_ti_msg_links, nadawany w ti_msg_broadcast).
 * Kod nie daje dostępu do treści: strona tylko liczy wejście i przekierowuje do zakładki Wiadomości,
 * którą chroni zwykłe logowanie panelu. Nieznany kod prowadzi w to samo miejsce.
 */
require_once dirname(__DIR__, 3) . '/config.php';
require_once dirname(__DIR__, 3) . '/includes/db.php';
require_once dirname(__DIR__, 3) . '/modules/ti_panel_urls/lib/tiPanelUrl.php';

$code = strtolower((string)($_GET['c'] ?? ''));
if (preg_match('/^[a-z]{3}[0-9]{3}$/', $code)) {
    try { db()->prepare("UPDATE k30_ti_msg_links SET hits = hits + 1 WHERE code = ?")->execute([$code]); } catch (\Throwable $e) {}
}
header('Cache-Control: no-store');
header('Location: ' . tiPanelUrl('kursant', 'index.php?tab=wiadomosci'), true, 302);
exit;
