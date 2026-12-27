<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// ================================================================
// Weekly system-health + improvement report from Pro, sent to the admin(s) on WhatsApp.
// Crontab (server):   0 10 * * 0 php /var/www/socialflow/system-health-cron.php      (Sundays 10:00)
// Manual run:         php system-health-cron.php dry      (prints the report, sends nothing)
// ================================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pro-lib.php';            // sendWhatsAppReply()
require_once __DIR__ . '/system-health-lib.php';

$dry = (($argv[1] ?? '') === 'dry');
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$rep = sfSystemHealthReport($pdo, true);
$msg = $rep['suggestions'] ?: ("Weekly system health report:\n" . $rep['summary']);
echo $msg . "\n\n---\n" . $rep['summary'] . "\n";
if ($dry) exit;
$admins = $pdo->query("SELECT whatsapp_number FROM team_members WHERE role = 'admin' AND status <> 'inactive' AND whatsapp_number IS NOT NULL AND whatsapp_number <> ''")->fetchAll(PDO::FETCH_COLUMN);
foreach ($admins as $n) { try { sendWhatsAppReply($n, $msg); } catch (Throwable $e) { error_log('[system-health] ' . $e->getMessage()); } }
try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Weekly system health report', 'system', :d, 'success', 'Pro')")->execute([':d' => mb_substr($rep['summary'], 0, 2000)]); } catch (Throwable $e) {}
