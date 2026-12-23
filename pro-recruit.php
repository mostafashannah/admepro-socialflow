<?php
ob_start(); ini_set('display_errors', '0');
register_shutdown_function(function(){ $e = error_get_last(); if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { while (ob_get_level()) ob_end_clean(); http_response_code(200); header('Content-Type: application/json'); echo json_encode(['error' => 'Server error: ' . $e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ')']); } });
// In-app Pro's bridge to the server tools WhatsApp Pro already uses — recruitment, finance and team reports —
// with the SAME role checks (runProTool / runRecruitmentTool enforce them again on every call).
// GET -> tool definitions this user may use.  POST {tool, input} -> run one tool.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/pro-lib.php';
require_once __DIR__ . '/system-health-lib.php';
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
if ($r === 'admin') $tools[] = ['name' => 'system_health_report', 'description' => 'Run the live system-health check: data-accuracy problems (missing salaries/start dates, members with no hours logged, uncategorised transactions, overdue tasks, unfollowed or duplicate leads, pending requests, recent system errors) with who should fix what. Use when the admin asks about system health, data accuracy, or how to improve the system; then add your own improvement ideas.',
    'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
if ($r === 'admin') {
    $tools[] = ['name' => 'list_tables', 'description' => 'Admin only. List every database table with its columns (to know what you can query).', 'input_schema' => ['type' => 'object', 'properties' => new stdClass()]];
    $tools[] = ['name' => 'query_database', 'description' => 'Admin only, READ-ONLY. Run ONE MySQL SELECT on the live SocialFlow database to answer any question exactly (tasks, timers, attendance, leads, finance, posts, comments, logs…). Use list_tables first if unsure of columns. Max 300 rows returned. TIMES: started_at, paused_at and ended_at in time_entries and timer_sessions are stored in UTC, so always convert them to Cairo time (UTC+2 in winter, UTC+3 in summer) before telling anyone.', 'input_schema' => ['type' => 'object', 'properties' => ['sql' => ['type' => 'string', 'description' => 'A single SELECT statement']], 'required' => ['sql']]];
}
// Every team member: send something to their OWN WhatsApp (text, or a voice note + text).
$tools[] = ['name' => 'send_to_my_whatsapp', 'description' => 'Send a message to the CURRENT USER\'s own WhatsApp (the number on their team profile). Use when they ask to get something on WhatsApp, e.g. "send me this as a voice note on WhatsApp". Write the text in the user\'s language, ready to read/listen (no markdown). Set as_voice true for a voice note (the text is also sent).',
    'input_schema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'description' => 'The message content'], 'as_voice' => ['type' => 'boolean', 'description' => 'true = voice note (plus the text)']], 'required' => ['text']]];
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
if ($tool === 'list_tables' || $tool === 'query_database') {
    $HIDE = ['auth_sessions', 'auth_attempts', 'auth_codes', 'auth_trusted_devices', 'integrations', 'email_settings'];   // secrets / tokens never exposed
    $SECRET_COL = '/pass(word)?|token|secret|api_?key|hash|otp|refresh/i';
    if ($tool === 'list_tables') {
        $outT = [];
        foreach ($pdo->query("SELECT TABLE_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() GROUP BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if (in_array($t['TABLE_NAME'], $HIDE, true)) continue;
            $outT[$t['TABLE_NAME']] = implode(',', array_filter(explode(',', $t['c']), fn($c) => !preg_match($SECRET_COL, $c)));
        }
        while (ob_get_level()) ob_end_clean(); echo json_encode(['tables' => $outT], JSON_UNESCAPED_UNICODE); exit;
    }
    $sql = trim((string)($input['sql'] ?? '')); $sql = rtrim($sql, "; \n\t");
    $err = null;
    if (!preg_match('/^\s*(select|with)\b/i', $sql)) $err = 'Only SELECT queries are allowed.';
    elseif (strpos($sql, ';') !== false) $err = 'One statement only.';
    elseif (preg_match('/\b(insert|update|delete|drop|alter|create|truncate|replace|grant|revoke|into\s+outfile|load_file|sleep|benchmark)\b/i', $sql)) $err = 'Read-only: that keyword is not allowed.';
    else foreach ($HIDE as $h) if (preg_match('/\b' . preg_quote($h, '/') . '\b/i', $sql)) { $err = "Table $h is private."; break; }
    if (!$err && preg_match($SECRET_COL, preg_replace('/\bto[a-z_]*_at\b/i', '', $sql)) && preg_match('/\b(password|token|secret|api_?key|password_hash|otp)\b/i', $sql)) $err = 'Secret columns are not readable.';
    if ($err) { while (ob_get_level()) ob_end_clean(); echo json_encode(['error' => $err]); exit; }
    try {
        $pdo->exec("SET SESSION TRANSACTION READ ONLY"); $pdo->beginTransaction();
        $q = $pdo->query($sql); $rows = [];
        while (($row = $q->fetch(PDO::FETCH_ASSOC)) && count($rows) < 300) { foreach ($row as $k => $v) if (preg_match($SECRET_COL, $k)) unset($row[$k]); elseif (is_string($v) && mb_strlen($v) > 600) $row[$k] = mb_substr($v, 0, 600) . '…'; $rows[] = $row; }
        $pdo->rollBack();
        $res = ['rows' => $rows, 'count' => count($rows), 'truncated' => count($rows) >= 300];
    } catch (Throwable $e) { try { $pdo->rollBack(); } catch (Throwable $e2) {} $res = ['error' => $e->getMessage()]; }
    while (ob_get_level()) ob_end_clean(); echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
if ($tool === 'system_health_report') { $rep = sfSystemHealthReport($pdo, false); while (ob_get_level()) ob_end_clean(); echo json_encode(['issues' => $rep['issues'], 'count' => count($rep['issues'])], JSON_UNESCAPED_UNICODE); exit; }
if ($tool === 'send_to_my_whatsapp') {
    $num = '';
    try { $st = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE id = ? OR email = ? LIMIT 1"); $st->execute([$id, $a['session']['email'] ?? '']); $num = (string)$st->fetchColumn(); } catch (Throwable $e) {}
    $text = trim((string)($input['text'] ?? ''));
    if (!$num) $res = ['error' => 'No WhatsApp number on your team profile.'];
    elseif ($text === '') $res = ['error' => 'Nothing to send.'];
    else {
        $voiceOk = null;
        if (!empty($input['as_voice'])) { try { $voiceOk = sendWhatsAppVoiceReply($num, $text); } catch (Throwable $e) { $voiceOk = false; } }
        $textOk = sendWhatsAppReply($num, $text);
        $res = ['ok' => true, 'sent_to' => substr($num, 0, 4) . '…' . substr($num, -3), 'voice_note' => $voiceOk, 'text' => (bool)$textOk];
    }
    while (ob_get_level()) ob_end_clean(); echo json_encode($res); exit;
}
try { $res = runProTool($pdo, $tool, $input, $role, $id, $name, null); }
catch (Throwable $e) { $res = ['error' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')']; }
while (ob_get_level()) ob_end_clean();
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
