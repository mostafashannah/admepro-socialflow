<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * monthly-leave-reset-cron.php — WFH days (2/month) and Personal Leave
 * hours (4/month) are both non-shiftable: whatever's unused at month-end
 * is simply lost, not carried into the next month. Vacation days follow
 * the calendar year: on 1 January the used days start again from 0.
 *
 * Run once, right after midnight on the 1st of each month:
 *   5 0 1 * * /usr/bin/php /var/www/socialflow/monthly-leave-reset-cron.php >> /var/www/socialflow/monthly-leave-reset-cron.log 2>&1
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

$n = $pdo->exec("UPDATE team_members SET wfh_days_used = 0, personal_leave_hours_used = 0");
if ((int)date('n') === 1) { require_once __DIR__ . '/attendance-rules-lib.php'; echo 'New vacation year started for ' . ar_vac_renew($pdo, (int)date('Y')) . " team member(s).\n"; }
echo "Reset WFH/personal-leave usage for {$n} team member(s).\n";
// Holidays: on 1 December the coming year gets the same ones as this year (1 January: once more, in case that run was missed).
try { require_once __DIR__ . '/holidays-lib.php'; $mo = (int)date('n');
    if ($mo === 12 || $mo === 1) { $y = (int)date('Y') + ($mo === 12 ? 1 : 0); echo 'Holidays added for ' . $y . ': ' . count(hl_add_year($pdo, $y, true)['added']) . "\n"; }
    hl_remind($pdo);
} catch (Throwable $e) { echo 'Holidays: ' . $e->getMessage() . "\n"; }
