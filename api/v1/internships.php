<?php
/**
 * api/v1/internships.php — REST API „Praktyki i Staże” dla panelu praktyki.feer.org.pl (trasy i kontrakt: modules/internships/api.php).
 */
declare(strict_types=1);
define('SKIP_CONSENT_CHECK', true);

require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/modules/internships/api.php';
