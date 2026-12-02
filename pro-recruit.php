<?php
// In-app Pro's bridge to the recruitment tools WhatsApp Pro already uses (same permission check).
// GET  -> tool definitions this user may use.  POST {tool, input} -> run one tool.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/pro-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || ($a['kind'] === 'session' && ($a['session']['user_type'] ?? '') !== 'team')) { http_response_code(401); echo '{"error":"auth"}'; exit; }
$role = 'team:' . ($a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? ''));
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!hasRecruitmentPermission($pdo, $role)) { echo json_encode(['tools' => [], 'error' => 'no_permission']); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'GET') { echo json_encode(['tools' => recruitmentTools()]); exit; }
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$names = array_column(recruitmentTools(), 'name');
$tool = (string)($in['tool'] ?? '');
if (!in_array($tool, $names, true)) { http_response_code(400); echo '{"error":"unknown tool"}'; exit; }
$name = null;
if ($a['kind'] === 'session') { try { $st = $pdo->prepare("SELECT name FROM team_members WHERE id = ?"); $st->execute([$a['session']['user_id'] ?? '']); $name = $st->fetchColumn() ?: null; } catch (Throwable $e) {} }
try { $res = runRecruitmentTool($pdo, $tool, is_array($in['input'] ?? null) ? $in['input'] : [], $role, $name); }
catch (Throwable $e) { $res = ['error' => $e->getMessage()]; }
echo json_encode($res, JSON_UNESCAPED_UNICODE);
