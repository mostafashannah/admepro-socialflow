<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script. READ ONLY: changes nothing.
//   php rating-compare.php     today's rating next to the proposed one, for every active member, and what it would do to the account managers' commission
// Today: every return is stored as an extra "task" (quality 0, on time), so one return lowers several numbers.
// Proposed: only finished tasks count as tasks; returns count once, in the "sent back" part (returns per finished task). Same weights.
// Points for tasks that are late or returned right now are the same in both, so they are left out here.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/am-late-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$logs = []; foreach ($pdo->query("SELECT user_email, stage_from, on_time, rejected, quality_score, revision_count FROM performance_logs") as $r) $logs[strtolower((string)$r['user_email'])][] = $r;
$mai = []; foreach ($pdo->query("SELECT account_manager_id id, score, max_score, status FROM mai_report_sessions WHERE score IS NOT NULL AND max_score > 0") as $r) $mai[$r['id']][] = $r;
$part = function (int $done, float $onTime, float $quality, float $back) { $rev = max(0, 100 - round($back, 1) * 18); return min(100, round($done * 0.25 + $onTime * 0.20 + $quality * 0.30 + $rev * 0.25)); };
$out = [];
foreach ($pdo->query("SELECT id, name, email, role FROM team_members WHERE status = 'active' AND role NOT IN ('admin','accountant','office_boy','client','hr') ORDER BY role, name") as $m) {
    $l = $logs[strtolower($m['email'])] ?? []; $ret = array_filter($l, fn($r) => strpos((string)$r['stage_from'], 'returned_') === 0); $fin = array_filter($l, fn($r) => strpos((string)$r['stage_from'], 'returned_') !== 0);
    $s = null; if (!empty($mai[$m['id']])) { $sum = 0; $w = 0; foreach ($mai[$m['id']] as $x) { $k = $x['status'] === 'missed' ? 2 : 1; $sum += $x['score'] / $x['max_score'] * 100 * $k; $w += $k; } $s = round($sum / $w); }
    $avg = fn($a, $c) => $a ? array_sum(array_map('floatval', array_column($a, $c))) / count($a) : 0;
    $mix = fn($t) => $t === null ? $s : ($s === null ? $t : round($t * 0.7 + $s * 0.3));
    $old = $l ? $part((int)round((1 - $avg($l, 'rejected')) * 100), round($avg($l, 'on_time') * 100), round($avg($l, 'quality_score')), $avg($l, 'revision_count')) : null;
    // Never fewer returns than the finished tasks themselves remember.
    $back = $fin ? max(count($ret), array_sum(array_map('floatval', array_column($fin, 'revision_count')))) / count($fin) : 0;
    $new = $fin ? $part(100, round($avg($fin, 'on_time') * 100), round($avg($fin, 'quality_score')), $back) : null;
    if ($mix($old) === null) continue;
    $st = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE assigned_to = ? AND due_date <> '' AND due_date < ? AND stage NOT IN ('published','scheduled','rejected','on_hold')"); $st->execute([$m['email'], date('Y-m-d')]);
    $out[] = $m + ['all' => count($l), 'fin' => count($fin), 'ret' => count($ret), 'old' => $mix($old), 'new' => $mix($new), 'ot' => $fin ? round($avg($fin, 'on_time') * 100) : 0, 'late' => (int)$st->fetchColumn(), 'kinds' => am_late_tasks($pdo, (string)$m['email'])];
}
$pad = fn($t, $n) => $t . str_repeat(' ', max(0, $n - mb_strlen((string)$t)));
echo $pad('NAME', 24) . $pad('ROLE', 26) . $pad('TASKS now', 11) . $pad('finished', 10) . $pad('returns', 9) . $pad('on time', 9) . $pad('STARS now', 11) . "proposed\n";
foreach ($out as $r) echo $pad(mb_substr($r['name'], 0, 22), 24) . $pad($r['role'], 26) . $pad($r['all'], 11) . $pad($r['fin'], 10) . $pad($r['ret'], 9) . $pad($r['fin'] ? $r['ot'] . '%' : '-', 9) . $pad(number_format($r['old'] / 20, 1), 11) . ($r['new'] === null ? '-' : number_format($r['new'] / 20, 1)) . "\n";
$mult = fn($x) => $x <= 60 ? 0 : ($x <= 80 ? 50 : ($x <= 90 ? 75 : 100));
echo "\nCOMMISSION (same steps as commission-cron.php; it pays on the 1st of the month)\n";
foreach ($out as $r) if (in_array($r['role'], ['account_manager', 'account_director', 'account_executive'], true)) {
    $k = $r['kinds']; $n = am_late_count($k); $pay = function ($score, $late) use ($mult) { $x = max(0, $score - min(40, $late * 8)); return "$x -> {$mult($x)}%"; };
    echo "  {$r['name']}\n      late tasks: old rule {$r['late']} · new rule $n (briefs {$k['brief']}, calendar plans {$k['plan']}, own Content/Design {$k['own']}, reviews over 1 working day {$k['review']})" . ($k['review_unknown'] ? " · {$k['review_unknown']} reviews with no date, not counted" : '') . "\n"
        . "      old late rule: score " . $pay($r['old'], $r['late']) . "\n      IN USE NOW (new late rule, current rating): score " . $pay($r['old'], $n) . ($r['new'] === null ? '' : "\n      with the proposed rating too: score " . $pay($r['new'], $n)) . "\n";
}
echo "\nNothing was changed.\n";
