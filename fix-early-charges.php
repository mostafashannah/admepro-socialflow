<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// Approved "wrong time" appeals for days before the check-in rules started were charged for being late or early, although nobody else was for those days.
//   php fix-early-charges.php          list only, changes nothing
//   php fix-early-charges.php apply    gives those charges back
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$apply = ($argv[1] ?? '') === 'apply'; $n = 0;
$q = $pdo->prepare("SELECT DISTINCT team_member_id, member_name, work_date FROM sf_attendance_appeals WHERE status = 'approved' AND kind = 'time' AND work_date < ? ORDER BY work_date"); $q->execute([AR_RULES_FROM]);
$ev = $pdo->prepare("SELECT credit_type, SUM(amount) FROM leave_credit_events WHERE team_member_id = ? AND work_date = ? AND reason IN ('late_arrival','late_arrival_spillover','late_arrival_past_month','left_early','absent_left_early','unapproved_absence','stale_absence_refund','appeal_refund') GROUP BY credit_type");
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) {
    $ev->execute([$a['team_member_id'], $a['work_date']]); $c = $ev->fetchAll(PDO::FETCH_KEY_PAIR);
    $pl = round((float)($c['personal_leave_hours'] ?? 0), 2); $vac = round((float)($c['vacation_days'] ?? 0), 2); $sal = round((float)($c['salary_hours'] ?? 0), 2);
    $what = array_filter([$pl > 0 ? ar_hm($pl) . ' Personal Leave' : '', $vac > 0 ? ar_hm($vac * 8) . ' vacation' : '', $sal > 0 ? ar_hm($sal) . ' salary' : '']);
    if (!$what) continue; $n++;
    printf("  %-20s %s  %s\n", $a['member_name'], $a['work_date'], implode(' + ', $what));
    if (!$apply) continue;
    $m = ar_member($pdo, $a['team_member_id']); $d = $a['work_date']; $pdo->beginTransaction();
    if ($pl > 0) { if (substr($d, 0, 7) === date('Y-m')) $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) - ? WHERE id = ?")->execute([$pl, $m['id']]); ar_log($pdo, $m, 'personal_leave_hours', -$pl, 'appeal_refund', $d); }
    if ($vac > 0) { ar_vac_add($pdo, $m['id'], -$vac, $d); ar_log($pdo, $m, 'vacation_days', -$vac, 'appeal_refund', $d); }
    if ($sal > 0) {
        $s = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM sf_salary_deductions WHERE team_member_id = ? AND work_date = ? AND reason NOT LIKE 'wfh%'"); $s->execute([$m['id'], $d]);
        $pdo->prepare("INSERT INTO sf_salary_deductions (id, team_member_id, work_date, hours, amount, reason) VALUES (UUID(), ?, ?, ?, ?, 'appeal_refund')")->execute([$m['id'], $d, -$sal, -(float)$s->fetchColumn()]);
        ar_log($pdo, $m, 'salary_hours', -$sal, 'appeal_refund', $d);
    }
    $pdo->commit();
}
echo !$n ? "Nothing to give back.\n" : ($apply ? "\nGIVEN BACK.\n" : "\nList only, nothing was changed. To give them back, add the word apply.\n");
echo "\nAll salary deductions of " . date('F Y') . ":\n";
$s = $pdo->prepare("SELECT team_member_id, work_date, hours, amount, reason FROM sf_salary_deductions WHERE work_date >= ? ORDER BY work_date"); $s->execute([date('Y-m-01')]); $names = $pdo->query("SELECT id, name FROM team_members")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) printf("  %-20s %s  %6.2fh  EGP %8.2f  %s\n", $names[$r['team_member_id']] ?? '?', $r['work_date'], $r['hours'], $r['amount'], $r['reason']);
