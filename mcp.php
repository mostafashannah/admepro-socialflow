<?php
// SocialFlow MCP server (phase 1) — lets Claude Desktop / Claude Code read and act on SocialFlow.
// Transport: MCP "Streamable HTTP" (JSON-RPC 2.0 over POST, JSON responses).
// Auth: Authorization: Bearer <personal key from SocialFlow → My account → Connect Claude>.
// Every tool goes through island.php / attendance-checkin.php as that same person, so the
// same role rules apply as in the app (finance only for admins/accountants, own tasks unless manager, …).
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Mcp-Session-Id, MCP-Protocol-Version');
header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const SF_MCP_VERSION = '2025-06-18';

function mcp_out($payload, $code = 200) { http_response_code($code); echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function mcp_err($id, $code, $msg) { mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]); }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {   // no server-initiated stream in phase 1
    header('Allow: POST'); mcp_out(['error' => 'Use POST (MCP Streamable HTTP)'], 405);
}
if ($method === 'DELETE') mcp_out(['ok' => true]);
if ($method !== 'POST') mcp_out(['error' => 'Method not allowed'], 405);

$AUTH = authResolve();
if (($AUTH['kind'] ?? '') !== 'session' || ($AUTH['session']['user_type'] ?? '') !== 'team') {
    header('WWW-Authenticate: Bearer realm="SocialFlow", resource_metadata="https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com') . '/oauth-meta.php?type=resource"');
    mcp_out(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Not signed in: add your SocialFlow key (My account → Connect Claude) as "Authorization: Bearer <key>".']], 401);
}
$TOKEN = (string)($_SERVER['HTTP_X_SF_SESSION'] ?? '') ?: preg_replace('/^Bearer\s+/i', '', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));

// Call another SocialFlow endpoint as this same person.
function sf_call($path, $body = null) {
    global $TOKEN;
    $ch = curl_init('https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com') . $path);
    $h = ['X-SF-Session: ' . $TOKEN];
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25];
    if ($body !== null) { $h[] = 'Content-Type: application/json'; $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$raw, true);
    if ($code >= 400) throw new RuntimeException(is_array($j) && isset($j['error']) ? (string)$j['error'] : "SocialFlow returned $code");
    return is_array($j) ? $j : [];
}
function sf_day() { static $d = null; if ($d === null) $d = sf_call('/island.php'); return $d; }

$TOOLS = [
    ['name' => 'get_my_day', 'description' => "Today's overview for the signed-in person: open tasks (due today, overdue and next), running timer, hours tracked, unread notifications, attendance, prayer times, approvals waiting.",
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'search', 'description' => 'Search SocialFlow tasks, clients and leads by name, client or phone (results limited to what this person may see).',
     'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'At least 2 characters']], 'required' => ['query']], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'get_task', 'description' => 'Full task details: brief, caption, text on visual, stage, due date, people, files and recent comments.',
     'inputSchema' => ['type' => 'object', 'properties' => ['task_id' => ['type' => 'string']], 'required' => ['task_id']], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'add_comment', 'description' => 'Post an internal comment on a task (the other people on the task are notified).',
     'inputSchema' => ['type' => 'object', 'properties' => ['task_id' => ['type' => 'string'], 'text' => ['type' => 'string']], 'required' => ['task_id', 'text']]],
    ['name' => 'create_task', 'description' => 'Create a task. Managers (admin, account director, account manager) may assign it to someone by email; others create it for themselves.',
     'inputSchema' => ['type' => 'object', 'properties' => [
         'title' => ['type' => 'string'], 'brief' => ['type' => 'string', 'description' => 'What needs to be done'],
         'client' => ['type' => 'string', 'description' => 'Client name (optional)'],
         'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD (default today)'], 'due_time' => ['type' => 'string', 'description' => 'HH:MM, Cairo time (optional)'],
         'assign_to_email' => ['type' => 'string', 'description' => 'Optional, managers only']], 'required' => ['title', 'brief']]],
    ['name' => 'list_approvals', 'description' => 'Leave / WFH requests and posts in review waiting for this person.',
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'decide_leave', 'description' => "Approve or reject a leave / WFH request (same rules as the app: balances, WFH quota, attendance, the person is notified). Use list_approvals to get the id.",
     'inputSchema' => ['type' => 'object', 'properties' => ['request_id' => ['type' => 'string'], 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']], 'note' => ['type' => 'string']], 'required' => ['request_id', 'decision']]],
    ['name' => 'team_timeline', 'description' => "Today's team timeline (admins / account directors): per member, what they worked on and what is due.",
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'finance_summary', 'description' => 'Finance this month (admins / accountants): money in/out, net, vs last month, unpaid & overdue invoices, renewals due, spending by category, latest transactions.',
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'leads_overview', 'description' => 'Leads: new leads and leads that came in today (team totals for admins / account directors).',
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()], 'annotations' => ['readOnlyHint' => true]],
    ['name' => 'add_lead', 'description' => 'Add a new lead (people with lead access). Duplicate phone numbers are refused.',
     'inputSchema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'company' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'notes' => ['type' => 'string']], 'required' => ['name']]],
    ['name' => 'add_transaction', 'description' => 'Record money in or out (admins / accountants).',
     'inputSchema' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'enum' => ['in', 'out']], 'amount' => ['type' => 'number'], 'currency' => ['type' => 'string', 'description' => 'Default EGP'], 'category' => ['type' => 'string'], 'description' => ['type' => 'string']], 'required' => ['type', 'amount']]],
    ['name' => 'check_in', 'description' => 'Check in for today (same attendance rules as the app). mode: office or wfh.',
     'inputSchema' => ['type' => 'object', 'properties' => ['mode' => ['type' => 'string', 'enum' => ['office', 'wfh']], 'note' => ['type' => 'string']], 'required' => ['mode']]],
    ['name' => 'check_out', 'description' => 'Check out for today (same attendance rules as the app).',
     'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
];

function run_tool($name, array $a) {
    switch ($name) {
        case 'get_my_day': {
            $d = sf_day();
            return ['name' => $d['name'] ?? '', 'today' => $d['today'] ?? '', 'running_timer' => $d['timer'] ?? null,
                'tracked_today_minutes' => (int)round(($d['tracked_today'] ?? 0) / 60), 'tasks' => $d['tasks'] ?? [],
                'unread_notifications' => $d['unread'] ?? 0, 'latest_notifications' => $d['notifications'] ?? [],
                'attendance' => $d['attendance'] ?? null, 'prayers' => $d['prayers'] ?? [], 'approvals_waiting' => count($d['approvals'] ?? [])];
        }
        case 'search': return sf_call('/island.php', ['action' => 'search', 'q' => (string)($a['query'] ?? '')]);
        case 'get_task': return sf_call('/island.php', ['action' => 'task_detail', 'id' => (string)($a['task_id'] ?? '')]);
        case 'add_comment': return sf_call('/island.php', ['action' => 'add_comment', 'id' => (string)($a['task_id'] ?? ''), 'text' => (string)($a['text'] ?? '')]);
        case 'create_task': {
            $cid = '';
            if (!empty($a['client'])) {
                foreach ((sf_day()['clients'] ?? []) as $c) { if (mb_strtolower($c['name']) === mb_strtolower(trim($a['client']))) { $cid = $c['id']; break; } }
                if ($cid === '') foreach ((sf_day()['clients'] ?? []) as $c) { if (mb_stripos($c['name'], trim($a['client'])) !== false) { $cid = $c['id']; break; } }
                if ($cid === '') throw new RuntimeException('No client found named "' . $a['client'] . '"');
            }
            return sf_call('/island.php', ['action' => 'add_task', 'title' => (string)$a['title'], 'description' => (string)($a['brief'] ?? ''), 'client_id' => $cid,
                'due_date' => (string)($a['due_date'] ?? ''), 'due_time' => (string)($a['due_time'] ?? ''), 'assigned_to' => (string)($a['assign_to_email'] ?? '')]);
        }
        case 'list_approvals': return ['approvals' => sf_day()['approvals'] ?? []];
        case 'decide_leave': return sf_call('/island.php', ['action' => 'decide_leave', 'id' => (string)($a['request_id'] ?? ''), 'decision' => (string)($a['decision'] ?? ''), 'note' => (string)($a['note'] ?? '')]);
        case 'team_timeline': {
            $t = sf_day()['timeline'] ?? [];
            if (empty($t['lanes'])) return ['note' => 'The team timeline is for admins and account directors.', 'my_day' => $t['blocks'] ?? []];
            return $t;
        }
        case 'finance_summary': { $f = sf_day()['finance'] ?? null; if (!$f) throw new RuntimeException('Finance is only available to admins and accountants.'); return $f; }
        case 'leads_overview': { $l = sf_day()['leads'] ?? null; if (!$l) throw new RuntimeException('No lead access for this account.'); return $l; }
        case 'add_lead': return sf_call('/island.php', ['action' => 'add_lead', 'name' => (string)($a['name'] ?? ''), 'company' => (string)($a['company'] ?? ''), 'phone' => (string)($a['phone'] ?? ''), 'notes' => (string)($a['notes'] ?? '')]);
        case 'add_transaction': return sf_call('/island.php', ['action' => 'add_transaction', 'type' => (string)($a['type'] ?? 'out'), 'amount' => (float)($a['amount'] ?? 0), 'currency' => (string)($a['currency'] ?? 'EGP'), 'category' => (string)($a['category'] ?? 'other'), 'description' => (string)($a['description'] ?? '')]);
        case 'check_in': return sf_call('/attendance-checkin.php', ['action' => 'checkin', 'mode' => ($a['mode'] ?? 'office') === 'wfh' ? 'wfh' : 'office', 'note' => (string)($a['note'] ?? '')]);
        case 'check_out': return sf_call('/attendance-checkin.php', ['action' => 'checkout']);
    }
    throw new RuntimeException("Unknown tool: $name");
}

$req = json_decode(file_get_contents('php://input'), true);
if (!is_array($req)) mcp_err(null, -32700, 'Parse error');
if (array_is_list($req)) mcp_err(null, -32600, 'Batch requests are not supported');
$id = $req['id'] ?? null;
$m = (string)($req['method'] ?? '');

if (!array_key_exists('id', $req)) { http_response_code(202); exit; }   // notifications (e.g. notifications/initialized)

switch ($m) {
    case 'initialize':
        $v = (string)($req['params']['protocolVersion'] ?? SF_MCP_VERSION);
        mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => in_array($v, ['2025-06-18', '2025-03-26', '2024-11-05'], true) ? $v : SF_MCP_VERSION,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'socialflow', 'title' => 'SocialFlow', 'version' => '1.0.0'],
            'instructions' => 'SocialFlow is Admepro\'s agency system (tasks, clients, leads, finance, attendance). Times are Cairo time. Use search or get_my_day to find ids before acting on a task, lead or request.',
        ]]);
    case 'ping': mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    case 'tools/list': mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $TOOLS]]);
    case 'tools/call':
        $name = (string)($req['params']['name'] ?? '');
        $args = (array)($req['params']['arguments'] ?? []);
        try {
            $res = run_tool($name, $args);
            try { authPdo()->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'mcp', ?, 'success', ?)")->execute(['Claude (MCP): ' . $name, mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 400), (string)$AUTH['session']['email']]); } catch (Throwable $e) {}
            mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]], 'isError' => false]]);
        } catch (Throwable $e) {
            mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]]);
        }
    case 'resources/list': mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resources' => []]]);
    case 'prompts/list': mcp_out(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => []]]);
}
mcp_err($id, -32601, "Method not found: $m");
