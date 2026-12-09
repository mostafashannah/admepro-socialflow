<?php
// Admin: view / edit / delete each AI agent's personal lessons (agent-memory-lib.php).
// GET ?agent=yahia → list · POST {agent, value} add · POST {id, value} edit · POST {id, delete:true} remove
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/agent-memory-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || !in_array($a['session']['role'] ?? '', ['admin', 'account_director'], true)) { http_response_code(403); echo '{"error":"admin only"}'; exit; }
$pdo = authPdo();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $id = (string)($in['id'] ?? '');
    if ($id && !empty($in['delete'])) { $pdo->prepare("DELETE FROM client_memory WHERE id = ? AND type = 'agent_lesson'")->execute([$id]); echo '{"ok":true}'; exit; }
    $val = trim((string)($in['value'] ?? ''));
    if ($val === '') { http_response_code(400); echo '{"error":"empty"}'; exit; }
    if ($id) { $pdo->prepare("UPDATE client_memory SET value = ? WHERE id = ? AND type = 'agent_lesson'")->execute([mb_substr($val, 0, 500), $id]); echo '{"ok":true}'; exit; }
    $ag = strtolower((string)($in['agent'] ?? ''));
    if (!in_array($ag, AM_AGENTS, true)) { http_response_code(400); echo '{"error":"unknown agent"}'; exit; }
    am_save($pdo, $ag, $val); echo '{"ok":true}'; exit;
}
$ag = strtolower((string)($_GET['agent'] ?? ''));
if (!in_array($ag, AM_AGENTS, true)) { http_response_code(400); echo '{"error":"unknown agent"}'; exit; }
$st = $pdo->prepare("SELECT id, value, created_at FROM client_memory WHERE client_id = ? AND type = 'agent_lesson' ORDER BY created_at DESC");
$st->execute(['agent:' . $ag]);
echo json_encode(['lessons' => $st->fetchAll(PDO::FETCH_ASSOC)]);
