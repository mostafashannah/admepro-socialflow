<?php
// Admin: System health page. GET → live checks (no AI, instant). POST {action:"suggest"} → Pro's suggestions; {action:"send"} → also WhatsApp it to the admins.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || ($a['session']['role'] ?? '') !== 'admin') { http_response_code(403); echo '{"error":"admin only"}'; exit; }
require_once __DIR__ . '/system-health-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$in = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$act = (string)($in['action'] ?? '');
if ($act === 'suggest' || $act === 'send') {
    set_time_limit(180);
    $rep = sfSystemHealthReport($pdo, true);
    $sent = 0;
    if ($act === 'send') {
        require_once __DIR__ . '/pro-lib.php';
        $msg = $rep['suggestions'] ?: ("System health report:\n" . $rep['summary']);
        foreach ($pdo->query("SELECT whatsapp_number FROM team_members WHERE role = 'admin' AND status <> 'inactive' AND whatsapp_number IS NOT NULL AND whatsapp_number <> ''")->fetchAll(PDO::FETCH_COLUMN) as $n) { try { sendWhatsAppReply($n, $msg); $sent++; } catch (Throwable $e) {} }
    }
    echo json_encode(['issues' => $rep['issues'], 'suggestions' => $rep['suggestions'], 'sent' => $sent], JSON_UNESCAPED_UNICODE); exit;
}
$last = null;
try { $s = $pdo->query("SELECT created_at, details FROM activity_logs WHERE action = 'Weekly system health report' ORDER BY created_at DESC LIMIT 1"); $last = $s->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Throwable $e) {}
echo json_encode(['issues' => sfSystemHealth($pdo), 'checked_at' => date('Y-m-d H:i'), 'last_weekly' => $last], JSON_UNESCAPED_UNICODE);
