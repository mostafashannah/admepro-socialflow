<?php
// Live numbers Pro can quote: website visits per client and team working hours.
// Admin / account director / account manager see everyone; other members see only their own hours.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || ($a['kind'] === 'session' && ($a['session']['user_type'] ?? '') !== 'team')) { http_response_code(401); echo '{"error":"auth"}'; exit; }
$role = $a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? '');
$me = $a['kind'] === 'key' ? '' : strtolower($a['session']['email'] ?? '');
$all = in_array($role, ['admin', 'account_director', 'account_manager'], true);
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$out = ['website' => [], 'hours' => []];
if ($all) {
    try {
        $q = $pdo->query("SELECT c.name, SUM(CASE WHEN v.day = CURDATE() THEN v.visitors ELSE 0 END) today, SUM(CASE WHEN v.day = CURDATE() - INTERVAL 1 DAY THEN v.visitors ELSE 0 END) yesterday, SUM(CASE WHEN v.day >= CURDATE() - INTERVAL 6 DAY THEN v.visitors ELSE 0 END) week, SUM(v.visitors) month, SUM(v.pageviews) month_views FROM website_visits_daily v LEFT JOIN clients c ON c.id = v.client_id WHERE v.day >= CURDATE() - INTERVAL 29 DAY GROUP BY v.client_id, c.name");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out['website'][] = ['client' => $r['name'] ?: 'Unknown', 'today' => (int)$r['today'], 'yesterday' => (int)$r['yesterday'], 'last_7_days' => (int)$r['week'], 'last_30_days' => (int)$r['month'], 'pageviews_30_days' => (int)$r['month_views']];
    } catch (Throwable $e) {}
}
$hours = [];
$add = function ($email, $name, $period, $h) use (&$hours) { $k = strtolower((string)$email); if ($k === '') return; $hours[$k] = $hours[$k] ?? ['name' => $name ?: $k, 'today' => 0, 'week' => 0]; if ($name) $hours[$k]['name'] = $name; $hours[$k][$period] += $h; };
try {
    $q = $pdo->query("SELECT user_email, user_name, date, total_seconds, status, started_at FROM time_entries WHERE date >= DATE_FORMAT(CURDATE() - INTERVAL 6 DAY, '%Y-%m-%d')");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sec = (float)$r['total_seconds'];
        if ($r['status'] === 'active' && $r['started_at']) { $st = strtotime($r['started_at']); if ($st) $sec += max(0, time() - $st); }
        $h = $sec / 3600; $add($r['user_email'], $r['user_name'], 'week', $h); if ($r['date'] === date('Y-m-d')) $add($r['user_email'], $r['user_name'], 'today', $h);
    }
} catch (Throwable $e) {}
try {
    $q = $pdo->query("SELECT logged_by, log_date, duration_minutes FROM time_logs WHERE log_date >= DATE_FORMAT(CURDATE() - INTERVAL 6 DAY, '%Y-%m-%d')");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $h = (float)$r['duration_minutes'] / 60; $add($r['logged_by'], null, 'week', $h); if ($r['log_date'] === date('Y-m-d')) $add($r['logged_by'], null, 'today', $h); }
} catch (Throwable $e) {}
try { foreach ($pdo->query("SELECT email, name FROM team_members")->fetchAll(PDO::FETCH_ASSOC) as $m) { $k = strtolower($m['email']); if (isset($hours[$k])) $hours[$k]['name'] = $m['name']; } } catch (Throwable $e) {}
foreach ($hours as $k => $v) { if (!$all && $k !== $me) continue; $out['hours'][] = ['name' => $v['name'], 'hours_today' => round($v['today'], 1), 'hours_last_7_days' => round($v['week'], 1)]; }
echo json_encode($out);
