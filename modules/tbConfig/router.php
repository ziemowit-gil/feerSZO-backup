<?php
/**
 * modules/tbConfig/router.php — /thunderbird: konfigurator Thunderbirda przeniesiony do poczty FEER (Roundcube,
 * wtyczka feer_thunderbird, Ustawienia → „Thunderbird”). Stary adres przekierowuje tam na stałe.
 */
header('Location: https://poczta.feer.org.pl/?_task=settings&_action=plugin.feer_thunderbird', true, 301);
exit;
