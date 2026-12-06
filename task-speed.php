<?php
// Task speed per team member, from task_logs (one row per person per phase per round).
//   wait  = assigned → opened (how long it sat before they looked at it)
//   work  = opened → moved to the next phase, in working hours only (10:00–19:00, weekends skipped)
//   plan  = the task's estimated minutes
// GET ?from=YYYY-MM-DD&to=YYYY-MM-DD   (admin, account director)
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
$role = $a ? ($a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? '')) : '';
if (!$a || !in_array($role, ['admin', 'account_director'], true)) { http_response_code(403); echo json_encode(['error' => 'not allowed']); exit; }
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo json_encode(taskSpeedReport($pdo, $_GET['from'] ?? null, $_GET['to'] ?? null), JSON_UNESCAPED_UNICODE);

function taskSpeedReport(PDO $pdo, ?string $from, ?string $to): array {
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from) ? $from : date('Y-m-d', strtotime('-30 days'));
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to) ? $to : date('Y-m-d');
    $st = $pdo->prepare("SELECT assignee_email, assignee_name, phase, post_title, assigned_at, opened_at, completed_at, work_mins, planned_mins
                         FROM task_logs WHERE completed_at IS NOT NULL AND LEFT(completed_at,10) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = strtolower((string)$r['assignee_email']); if ($k === '') continue;
        $m = &$by[$k]; $m['name'] = $r['assignee_name'] ?: $k;
        $m['done'] = ($m['done'] ?? 0) + 1;
        if ($r['work_mins'] !== null) { $m['work'] = ($m['work'] ?? 0) + (int)$r['work_mins']; $m['n_work'] = ($m['n_work'] ?? 0) + 1; }
        if ($r['work_mins'] !== null && (int)$r['planned_mins'] > 0) { $m['w_cmp'] = ($m['w_cmp'] ?? 0) + (int)$r['work_mins']; $m['p_cmp'] = ($m['p_cmp'] ?? 0) + (int)$r['planned_mins']; }
        if ($r['opened_at'] && $r['assigned_at']) { $w = (strtotime($r['opened_at']) - strtotime($r['assigned_at'])) / 60; if ($w >= 0) { $m['wait'] = ($m['wait'] ?? 0) + $w; $m['n_wait'] = ($m['n_wait'] ?? 0) + 1; } }
        else $m['never_opened'] = ($m['never_opened'] ?? 0) + 1;
        unset($m);
    }
    $out = [];
    foreach ($by as $email => $m) {
        $ratio = !empty($m['p_cmp']) ? round($m['w_cmp'] / $m['p_cmp'], 2) : null;
        $out[] = ['name' => $m['name'], 'phases_done' => $m['done'], 'work_hours' => round(($m['work'] ?? 0) / 60, 1),
                  'avg_work_mins' => !empty($m['n_work']) ? (int)round($m['work'] / $m['n_work']) : null,
                  'actual_vs_planned' => $ratio, 'speed' => $ratio === null ? 'no estimate' : ($ratio <= 0.9 ? 'faster than planned' : ($ratio <= 1.2 ? 'on plan' : 'slower than planned')),
                  'avg_wait_before_open_mins' => !empty($m['n_wait']) ? (int)round($m['wait'] / $m['n_wait']) : null,
                  'closed_without_opening' => $m['never_opened'] ?? 0];
    }
    usort($out, fn($x, $y) => $y['phases_done'] <=> $x['phases_done']);
    return ['ok' => true, 'from' => $from, 'to' => $to, 'members' => $out,
            'note' => 'Work = from when they opened the task to when they moved it on, counting 10:00–19:00 on working days only. actual_vs_planned below 1 = faster than the estimate. Rows before this tracking started have no opened time.'];
}
