<?php
// Live numbers Pro can quote: website visits per client and team working hours.
// Admin / account director / account manager see everyone; other members see only their own hours.
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/pro-lib.php';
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
if ($all) {
    // admepro's own website (site_events from site-track.php)
    try {
        $q = $pdo->query("SELECT SUM(day = CURDATE()) pv_today, COUNT(DISTINCT CASE WHEN day = CURDATE() THEN visitor END) v_today, COUNT(DISTINCT CASE WHEN day = CURDATE() - INTERVAL 1 DAY THEN visitor END) v_yday, COUNT(DISTINCT CASE WHEN day >= CURDATE() - INTERVAL 6 DAY THEN visitor END) v_week, COUNT(DISTINCT visitor) v_month, COUNT(*) pv_month FROM site_events WHERE day >= CURDATE() - INTERVAL 29 DAY AND event = 'pageview'");
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r) array_unshift($out['website'], ['client' => 'admepro website (our own site)', 'today' => (int)$r['v_today'], 'yesterday' => (int)$r['v_yday'], 'last_7_days' => (int)$r['v_week'], 'last_30_days' => (int)$r['v_month'], 'pageviews_30_days' => (int)$r['pv_month']]);
        $q = $pdo->query("SELECT COALESCE(NULLIF(utm_source,''), NULLIF(ref_host,''), 'direct') src, COUNT(DISTINCT visitor) n FROM site_events WHERE day = CURDATE() AND event = 'pageview' GROUP BY src ORDER BY n DESC LIMIT 5");
        $out['admepro_sources_today'] = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $pdo->query("SELECT COALESCE(NULLIF(utm_source,''), NULLIF(ref_host,''), 'direct') src, COUNT(DISTINCT visitor) n FROM site_events WHERE day >= CURDATE() - INTERVAL 29 DAY AND event = 'pageview' GROUP BY src ORDER BY n DESC LIMIT 8");
        $out['admepro_sources_30d'] = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $pdo->query("SELECT path, COUNT(*) n FROM site_events WHERE day >= CURDATE() - INTERVAL 29 DAY AND event = 'pageview' GROUP BY path ORDER BY n DESC LIMIT 8");
        $out['admepro_top_pages_30d'] = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $pdo->query("SELECT COUNT(*) FROM site_events WHERE day >= CURDATE() - INTERVAL 29 DAY AND event = 'lead'");
        $out['admepro_website_leads_30d'] = (int)$q->fetchColumn();
    } catch (Throwable $e) { $out['admepro_error'] = $e->getMessage(); }
}
// Timer times are saved in UTC, as "2026-12-21T09:00:00.000Z" (app) or "2026-12-21 09:00:00" (auto-timer). Read both as UTC and show Cairo time.
$tsUtc = function ($v) { $v = trim((string)$v); if ($v === '') return 0; return (int)strtotime(rtrim(str_replace('T', ' ', $v), 'Z') . ' UTC'); };
$cairo = function ($v, $f) use ($tsUtc) { $t = $tsUtc($v); return $t ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Africa/Cairo'))->format($f) : ''; };
$hours = [];
$add = function ($email, $name, $period, $h) use (&$hours) { $k = strtolower((string)$email); if ($k === '') return; $hours[$k] = $hours[$k] ?? ['name' => $name ?: $k, 'today' => 0, 'week' => 0]; if ($name) $hours[$k]['name'] = $name; $hours[$k][$period] += $h; };
try {
    $q = $pdo->query("SELECT user_email, user_name, date, total_seconds, status, started_at FROM time_entries WHERE date >= DATE_FORMAT(CURDATE() - INTERVAL 6 DAY, '%Y-%m-%d')");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sec = (float)$r['total_seconds'];
        if ($r['status'] === 'active' && $r['started_at']) { $st = $tsUtc($r['started_at']); if ($st) $sec += max(0, time() - $st); }
        $h = $sec / 3600; $add($r['user_email'], $r['user_name'], 'week', $h); if ($r['date'] === date('Y-m-d')) $add($r['user_email'], $r['user_name'], 'today', $h);
    }
} catch (Throwable $e) {}
try {
    $q = $pdo->query("SELECT logged_by, log_date, duration_minutes FROM time_logs WHERE log_date >= DATE_FORMAT(CURDATE() - INTERVAL 6 DAY, '%Y-%m-%d')");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $h = (float)$r['duration_minutes'] / 60; $add($r['logged_by'], null, 'week', $h); if ($r['log_date'] === date('Y-m-d')) $add($r['logged_by'], null, 'today', $h); }
} catch (Throwable $e) {}
try { foreach ($pdo->query("SELECT email, name FROM team_members")->fetchAll(PDO::FETCH_ASSOC) as $m) { $k = strtolower($m['email']); if (isset($hours[$k])) $hours[$k]['name'] = $m['name']; } } catch (Throwable $e) {}
// Every timer entry of the last 7 days (task, start, pause, seconds, running), so Pro can explain any number exactly.
try {
    $st = $pdo->query("SELECT user_email, user_name, post_title, date, started_at, paused_at, status, total_seconds FROM time_entries WHERE date >= DATE_FORMAT(CURDATE() - INTERVAL 6 DAY, '%Y-%m-%d') ORDER BY date DESC, started_at");
    $ent = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!$all && strtolower((string)$r['user_email']) !== $me) continue;
        $sec = (float)$r['total_seconds']; if ($r['status'] === 'active' && $r['started_at']) { $t = $tsUtc($r['started_at']); if ($t) $sec += max(0, time() - $t); }
        $ent[] = ['who' => $r['user_name'] ?: $r['user_email'], 'task' => $r['post_title'], 'date' => $r['date'], 'started' => $cairo($r['started_at'], 'H:i'), 'paused' => $cairo($r['paused_at'], 'H:i'), 'status' => $r['status'], 'minutes' => round($sec / 60)];
    }
    $out['timer_entries'] = array_slice($ent, 0, 400);
    // Exact sessions (start → pause) once the timer_sessions log exists.
    try {
        $ss = $pdo->query("SELECT user_email, user_name, post_title, entry_date, started_at, ended_at, seconds FROM timer_sessions WHERE recorded_at >= NOW() - INTERVAL 7 DAY ORDER BY started_at")->fetchAll(PDO::FETCH_ASSOC);
        $out['timer_sessions'] = array_values(array_slice(array_filter(array_map(fn($x) => ['who' => $x['user_name'] ?: $x['user_email'], 'email' => strtolower((string)$x['user_email']), 'task' => $x['post_title'], 'day' => $x['entry_date'], 'from' => $cairo($x['started_at'], 'Y-m-d H:i'), 'to' => $cairo($x['ended_at'], 'Y-m-d H:i'), 'minutes' => round($x['seconds'] / 60)], $ss), fn($x) => $all || $x['email'] === $me), 0, 500));
    } catch (Throwable $e) { $out['timer_sessions_missing'] = true; }
} catch (Throwable $e) { $out['timer_entries_error'] = $e->getMessage(); }
foreach ($hours as $k => $v) { if (!$all && $k !== $me) continue; $out['hours'][] = ['name' => $v['name'], 'hours_today' => round($v['today'], 1), 'hours_last_7_days' => round($v['week'], 1)]; }
// Mai's daily check-in reports with the account managers (last 7 days) — admin & account leads see all, an AM sees their own.
try {
    $sql = "SELECT account_manager_name, account_manager_email, report_type, report_date, status, score, max_score, summary, checklist FROM mai_report_sessions WHERE report_date >= CURDATE() - INTERVAL 7 DAY";
    $prm = [];
    if (!$all) { $sql .= " AND LOWER(account_manager_email) = :me"; $prm[':me'] = $me; }
    $st = $pdo->prepare($sql . " ORDER BY report_date DESC LIMIT 40"); $st->execute($prm);
    $out['mai_reports'] = array_map(fn($r) => ['am' => $r['account_manager_name'], 'type' => $r['report_type'], 'date' => $r['report_date'], 'status' => $r['status'], 'score' => $r['score'] . '/' . $r['max_score'],
        'summary' => mb_substr((string)$r['summary'], 0, 1200), 'checklist' => mb_substr((string)$r['checklist'], 0, 1500)], $st->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) { $out['mai_reports_error'] = $e->getMessage(); }
if (in_array($role, ['admin', 'accountant'], true)) {
    try { $tz = new DateTimeZone('Africa/Cairo'); foreach ([0, -1] as $off) { $d = new DateTime('first day of this month', $tz); if ($off) $d->modify("$off month"); $out['payroll'][] = sfPayrollMonth($pdo, $d->format('Y-m')); } }
    catch (Throwable $e) { $out['payroll_error'] = $e->getMessage(); }
}
echo json_encode($out);
