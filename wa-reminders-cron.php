<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * wa-reminders-cron.php — sends any due WhatsApp reminders set via Pro's
 * set_reminder tool (e.g. someone replies "remind me to call her at 12pm"
 * to a lead-assignment notification).
 *
 * Run every minute:
 *   * * * * * /usr/bin/php /var/www/socialflow/wa-reminders-cron.php >> /var/www/socialflow/wa-reminders-cron.log 2>&1
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pro-lib.php'; // sendWhatsAppReply()

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

// Runs every minute: never two at once, so a slow send is not repeated by the next run.
$lock = fopen(sys_get_temp_dir() . '/sf-wa-reminders.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
$due = $pdo->query("SELECT id, phone, message, remind_at < (NOW() - INTERVAL 1 HOUR) AS late FROM wa_reminders WHERE sent = 0 AND remind_at <= NOW()")->fetchAll(PDO::FETCH_ASSOC);
foreach ($due as $r) {
    try {
        $ok = sendWhatsAppReply($r['phone'], "⏰ Reminder: {$r['message']}");
        if (!$ok && !$r['late']) { error_log('[wa-reminders-cron] not delivered, will try again: ' . $r['id']); continue; }   // tried again for up to an hour
        $pdo->prepare("UPDATE wa_reminders SET sent = 1 WHERE id = :id")->execute([':id' => $r['id']]);
    } catch (Throwable $e) {
        error_log('[wa-reminders-cron] failed to send reminder ' . $r['id'] . ': ' . $e->getMessage());
    }
}
