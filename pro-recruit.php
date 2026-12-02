<?php
ob_start(); ini_set('display_errors', '0');
register_shutdown_function(function(){ $e = error_get_last(); if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { while (ob_get_level()) ob_end_clean(); http_response_code(200); header('Content-Type: application/json'); echo json_encode(['error' => 'Server error: ' . $e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ')']); } });
// In-app Pro's bridge to the server tools WhatsApp Pro already uses — recruitment, finance and team reports —
// with the SAME role checks (runProTool / runRecruitmentTool enforce them again on every call).
// GET -> tool definitions this user may use.  POST {tool, input} -> run one tool.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/pro-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || ($a['kind'] === 'session' && ($a['session']['user_type'] ?? '') !== 'team')) { http_response_code(401); echo '{"error":"auth"}'; exit; }
$r = $a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? '');
$role = 'team:' . $r;
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tools = [];
if (hasRecruitmentPermission($pdo, $role)) $tools = array_merge($tools, recruitmentTools());
if (in_array($r, ['admin', 'accountant'], true)) {
    $tools = array_merge($tools, array_values(array_filter(financeTools(), fn($t) => $r === 'admin' || $t['name'] !== 'delete_transaction')));
}
if (in_array($r, ['admin', 'account_director'], true)) {
    $tools = array_merge($tools, array_values(array_filter(reportTools(), fn($t) => $r === 'admin' || $t['name'] !== 'business_snapshot')));
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // PHP encodes an empty array as [] — the API needs {} for "properties", so force objects there.
    $fix = function ($sch) use (&$fix) {
        if (!is_array($sch)) return $sch;
        if (array_key_exists('properties', $sch)) { $p = []; foreach ((array)$sch['properties'] as $k => $v) $p[$k] = $fix($v); $sch['properties'] = (object)$p; }
        if (isset($sch['items'])) $sch['items'] = $fix($sch['items']);
        if (array_key_exists('required', $sch) && !$sch['required']) unset($sch['required']);
        return $sch;
    };
    $out = array_map(fn($t) => ['name' => $t['name'], 'description' => $t['description'] ?? '', 'input_schema' => $fix($t['input_schema'] ?? ['type' => 'object', 'properties' => []])], $tools);
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['tools' => $out]); exit;
}
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$tool = (string)($in['tool'] ?? '');
if (!in_array($tool, array_column($tools, 'name'), true)) { http_response_code(403); echo '{"error":"This tool is not available for your role."}'; exit; }
$name = null; $id = null;
if ($a['kind'] === 'session') { $id = $a['session']['user_id'] ?? null; try { $st = $pdo->prepare("SELECT name FROM team_members WHERE id = ?"); $st->execute([$id]); $name = $st->fetchColumn() ?: null; } catch (Throwable $e) {} }
$input = is_array($in['input'] ?? null) ? $in['input'] : [];
try { $res = runProTool($pdo, $tool, $input, $role, $id, $name, null); }
catch (Throwable $e) { $res = ['error' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')']; }
while (ob_get_level()) ob_end_clean();
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
