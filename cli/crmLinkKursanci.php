<?php
/**
 * cli/crmLinkKursanci.php — jednorazowe (i bezpieczne do powtarzania) powiązanie kursantów TI z kontaktami CRM.
 * Zgodny e-mail + imię i nazwisko albo kontakt z synchronizacji TI (k30_auto). Decyzji operatora nie zmienia.
 *   php84 cli/crmLinkKursanci.php
 */
if (PHP_SAPI !== 'cli') exit(1);
chdir(dirname(__DIR__));
require 'config.php'; require 'includes/db.php'; require 'includes/functions.php';
require 'includes/crm.php'; require 'includes/crm_beneficiary.php';
echo 'Nowe powiązania: ', crm_beneficiary_autolink_all(), PHP_EOL;
