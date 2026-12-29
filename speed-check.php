<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// Where does the loading time go? Read-only: changes nothing and prints no names or content, only sizes and times.
//   sudo -u www-data php speed-check.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
$kb = fn($b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : round($b / 1024) . ' KB';

echo "== Files ==\n";
$html = (string)@file_get_contents(__DIR__ . '/index.html');
$paths = ['/'];
if (preg_match_all('#<script src="(/[^"]+)"#', $html, $m)) $paths = array_merge($paths, $m[1]);
foreach ($paths as $p) {
    $h = []; $ch = curl_init('https://socialflow.admepro.com' . $p);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip, br'],
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$h) { if (strpos($l, ':')) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } return strlen($l); }]);
    $body = (string)curl_exec($ch);
    printf("%-34s HTTP %d  sent %-8s compressed: %-5s cache: %s  first byte %d ms\n", $p, curl_getinfo($ch, CURLINFO_HTTP_CODE), $kb(strlen($body)),
        $h['content-encoding'] ?? 'NO', $h['cache-control'] ?? 'none', curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000);
    curl_close($ch);
}

echo "\n== Data loaded on every refresh (and again every minute) ==\n";
// table => [order column, limit], the same as the app's two loading waves
$first = ['team_members' => ['', 500], 'posts' => ['created_at', 500], 'projects' => ['', 500], 'clients' => ['', 500], 'app_settings' => ['', 500], 'branding_assets' => ['', 500], 'notifications' => ['created_at', 500]];
$second = ['comments' => ['created_at', 5000], 'assets' => ['created_at', 5000], 'time_logs' => ['', 500], 'templates' => ['', 500], 'quotes' => ['created_at', 500], 'leads' => ['created_at', 5000], 'lead_activities' => ['', 500],
    'invoices' => ['created_at', 500], 'payments' => ['', 500], 'integrations' => ['created_at', 500], 'integration_logs' => ['created_at', 500], 'subscriptions' => ['', 500], 'subscription_payments' => ['', 500], 'email_settings' => ['', 500],
    'client_knowledge' => ['last_analyzed', 500], 'client_documents' => ['created_at', 500], 'performance_logs' => ['completed_at', 500], 'ai_insights' => ['', 500], 'time_entries' => ['created_at', 500], 'schedule_overrides' => ['', 500],
    'client_contracts' => ['', 500], 'user_invitations' => ['', 500], 'access_requests' => ['', 500], 'client_users' => ['', 500], 'client_intelligence' => ['', 500], 'content_pillars' => ['', 500], 'email_logs' => ['sent_at', 200],
    'activity_logs' => ['performed_at', 500], 'notification_prefs' => ['', 2000], 'client_tasks' => ['', 500], 'client_memory' => ['updated_at', 500], 'generated_leads' => ['', 500], 'lead_agent_configs' => ['', 500], 'agent_configs' => ['', 500],
    'agent_logs' => ['timestamp', 200], 'agent_runs' => ['started_at', 100], 'system_sessions' => ['login_at', 200], 'monthly_briefs' => ['created_at', 200], 'customer_messages' => ['created_at', 500], 'reply_bot_settings' => ['', 500],
    'role_permissions' => ['', 500], 'leave_requests' => ['created_at', 500], 'attendance_records' => ['work_date', 1000], 'contact_reports' => ['created_at', 500], 'lead_notify_settings' => ['', 500], 'expenses' => ['date', 1000],
    'finance_client_notes' => ['', 500], 'contact_report_activity' => ['created_at', 2000], 'mai_report_sessions' => ['started_at', 2000], 'leave_credit_events' => ['created_at', 5000], 'payroll_runs' => ['', 500], 'prayer_logs' => ['prayer_date', 5000]];
$pdo = authPdo(); $rowsOut = [];
foreach ([1 => $first, 2 => $second] as $wave => $tables) {
    $b = $z = $ms = 0;
    foreach ($tables as $t => [$order, $limit]) {
        $t0 = microtime(true);
        try { $rows = $pdo->query("SELECT * FROM `$t`" . ($order ? " ORDER BY `$order` DESC" : '') . " LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { continue; }
        $q = (microtime(true) - $t0) * 1000; $json = (string)json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE); $gz = strlen((string)gzencode($json, 5));
        $cols = []; foreach ($rows as $r) foreach ($r as $k => $v) $cols[$k] = ($cols[$k] ?? 0) + strlen((string)$v);
        arsort($cols); $big = array_slice($cols, 0, 2, true);
        $rowsOut[] = [$wave, $t, count($rows), $q, strlen($json), $gz, implode(', ', array_map(fn($k, $v) => "$k " . $kb($v), array_keys($big), $big))];
        $b += strlen($json); $z += $gz; $ms += $q; unset($rows, $json);
    }
    echo $wave === 1 ? 'Before the app shows: ' : 'After, in the background: '; echo count($tables) . ' requests, ' . $kb($b) . ' (' . $kb($z) . " compressed), database " . round($ms) . " ms\n";
}
usort($rowsOut, fn($a, $b) => $b[4] <=> $a[4]);
printf("%-5s %-26s %6s %9s %9s %9s  %s\n", 'wave', 'table', 'rows', 'db ms', 'size', 'gzip', 'biggest columns');
foreach (array_slice($rowsOut, 0, 18) as $r) printf("%-5d %-26s %6d %9.1f %9s %9s  %s\n", $r[0], $r[1], $r[2], $r[3], $kb($r[4]), $kb($r[5]), $r[6]);

echo "\n== Server ==\n";
echo 'CPUs: ' . trim((string)shell_exec('nproc')) . '   load: ' . implode(' ', array_map(fn($x) => round($x, 2), sys_getloadavg())) . "\n";
echo trim((string)shell_exec('free -m | sed -n 1,2p')) . "\n";
foreach (glob('/etc/php/*/fpm/pool.d/*.conf') ?: [] as $f) if (preg_match_all('/^\s*(pm(?:\.[a-z_]+)?)\s*=\s*(\S+)/m', (string)@file_get_contents($f), $m, PREG_SET_ORDER)) echo basename($f) . ': ' . implode('  ', array_map(fn($x) => "$x[1]=$x[2]", $m)) . "\n";
echo 'JSON compressed by nginx: ' . (preg_match('/^\s*gzip_types[^;]*application\/json/m', (string)shell_exec('cat /etc/nginx/nginx.conf /etc/nginx/conf.d/*.conf /etc/nginx/sites-enabled/* 2>/dev/null')) ? 'yes' : 'NO') . "\n";
