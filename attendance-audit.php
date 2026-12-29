<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script. READ ONLY: changes nothing.
//   php attendance-audit.php        checks every member against the attendance rules: each day since they started, and all balances
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$all = function (string $sql, array $a = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($a); return $q->fetchAll(PDO::FETCH_ASSOC); };
$rules = json_decode((string)$pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(), true) ?: [];
$on = array_map('strtolower', json_decode((string)$pdo->query("SELECT v FROM sf_attendance_cfg WHERE k = 'members'")->fetchColumn(), true) ?: []);
$start0 = (string)($rules['lateThresholdTime'] ?? '11:00'); $today = date('Y-m-d'); $mk = date('Y-m'); $year = date('Y'); $bad = 0;
echo "RULES IN USE\n  Start time $start0 · weekend days " . implode(',', (array)($rules['weekendDays'] ?? [5, 6])) . ' (5 = Friday, 6 = Saturday) · absence ' . ($rules['absentDeductDays'] ?? 2) . ' vacation day(s)' . (($rules['absentEnabled'] ?? true) ? '' : ' (OFF)') . ' · ' . count((array)($rules['holidays'] ?? [])) . " holidays\n  Checked from " . AR_RULES_FROM . " to $today\n";
$min = fn($t) => (int)substr((string)$t, 0, 2) * 60 + (int)substr((string)$t, 3, 2);
foreach ($all("SELECT * FROM team_members WHERE (status IS NULL OR status <> 'inactive') AND (role IS NULL OR role <> 'client') AND email NOT LIKE '%@ai.socialflow' ORDER BY name") as $m) {
    $id = (string)$m['id']; $ex = ar_exempt($pdo, $m); $in = in_array(strtolower((string)$m['email']), $on, true); $pe = ar_probation_end($m); $iss = []; $ok = 0;
    $ev = $all("SELECT credit_type, amount, reason, month_key, COALESCE(work_date, DATE(created_at)) AS d, created_at FROM leave_credit_events WHERE team_member_id = ? ORDER BY created_at", [$id]);
    $rec = $all("SELECT * FROM attendance_records WHERE team_member_id = ? AND work_date >= ? AND work_date <= ? ORDER BY work_date", [$id, AR_RULES_FROM, $today]);
    $removed = array_column($all("SELECT work_date FROM sf_attendance_appeals WHERE team_member_id = ? AND status = 'approved' AND kind = 'deduction'", [$id]), 'work_date');
    echo "\n" . str_pad($m['name'], 20) . ' ' . ($in ? 'SocialFlow check-in' : 'NOT on SocialFlow check-in') . ($ex ? ' · exempt from the rules' : '') . ' · joined ' . substr((string)($m['start_date'] ?: $m['created_at']), 0, 10) . ($pe && $pe > $today ? " · on probation until $pe (no vacation: Personal Leave, then salary)" : '') . "\n";
    $have = [];
    foreach ($rec as $a) {
        $d = substr((string)$a['work_date'], 0, 10); $have[$d] = 1; if (!$in) continue;
        $sum = fn(array $rs) => array_reduce(array_filter($ev, fn($e) => $e['d'] === $d && in_array($e['reason'], $rs, true)), function ($c, $e) { $c[$e['credit_type']] = ($c[$e['credit_type']] ?? 0) + (float)$e['amount']; return $c; }, []);
        // what the day should cost: [Personal Leave hours, or else vacation / salary hours]
        $want = []; $off = ar_day_off($d, $rules); $ci = $a['check_in']; $co = $a['check_out']; $extra = 0;
        if (!$ex && $ci) {
            $st = ar_start_after_leave($pdo, $id, $d, $start0); $late = $st === null ? 0 : $min($ci) - $min($st);
            if ($late > 0 && !$off) $want[] = $late <= 60 ? ['late', 1, 2] : ($late <= 120 ? ['late', 2, 4] : ['late', 2 + ($late - 120) / 60, 4 + ($late - 120) / 60]);
            if ($co && $min($co) > $min($ci)) {
                $w = $min($co) - $min($ci); $sh = 480 - $w;
                $pl = $all("SELECT 1 FROM leave_requests WHERE team_member_id = ? AND type = 'personal_leave' AND status = 'approved' AND start_date = ?", [$id, $d]);
                if ($sh > 0 && !$pl && !$off) $want[] = $sh > 240 ? ['left early = absent', null, 8 * (float)($rules['absentDeductDays'] ?? 2)] : ['left early', $sh <= 120 ? 2 : 4, max(1, 2 * $sh / 60)];
                $extra = ar_extra_minutes($d, $w, $rules) / 60;
                if ($extra && ar_weekend($d, $rules)) { $q = $all("SELECT status FROM sf_attendance_appeals WHERE team_member_id = ? AND work_date = ? AND kind = 'weekend'", [$id, $d]); $st2 = $q[0]['status'] ?? 'no request';
                    if ($st2 !== 'approved') { if ($st2 !== 'rejected') $iss[] = "$d work on a day off " . ar_hm($extra) . ": $st2" . ($st2 === 'pending' ? ', waiting for the manager' : ''); $extra = 0; } }
            }
        }
        $c = $sum(['late_arrival', 'left_early', 'absent_left_early', 'appeal_refund', 'wfh_over_quota', 'wfh_checkin_rejected', 'unapproved_absence', 'stale_absence_refund']);
        $wfh = $sum(['wfh_over_quota', 'wfh_checkin_rejected']);
        $got = ['pl' => round($c['personal_leave_hours'] ?? 0, 2), 'vs' => round(($c['vacation_days'] ?? 0) * 8 + ($c['salary_hours'] ?? 0), 2)];
        $gx = round(-($sum(['extra_time', 'appeal_extra'])['vacation_days'] ?? 0) * 8, 2);
        $gw = round(($wfh['personal_leave_hours'] ?? 0) + ($wfh['vacation_days'] ?? 0) * 8 + ($wfh['salary_hours'] ?? 0), 2);
        $times = substr((string)$ci, 0, 5) . '-' . ($co ? substr((string)$co, 0, 5) : '?') . (str_contains((string)$a['note'], 'auto check-out') ? ' (auto check-out)' : '');
        if (in_array($d, $removed, true)) $want = [];
        // each penalty is paid either from Personal Leave or from vacation / salary: any mix of the two is allowed
        $fit = false; $n = count($want);
        for ($b = 0; $b < (1 << $n) && !$fit; $b++) { $p = 0; $v = 0; $can = true; foreach ($want as $k => $x) { if ($b >> $k & 1) { if ($x[1] === null) $can = false; else $p += $x[1]; } else $v += $x[2]; }
            if ($can && abs($p + $v + $gw - $got['pl'] - $got['vs']) <= 0.1 && ($gw > 0 || abs($p - $got['pl']) <= 0.06)) $fit = true; }
        $wt = $want ? implode(' + ', array_map(fn($x) => $x[0] . ': ' . ($x[1] === null ? '' : ar_hm($x[1]) . ' Personal Leave or ') . ar_hm($x[2]) . ' vacation/salary', $want)) : 'nothing';
        $gt = trim(($got['pl'] ? ar_hm($got['pl']) . ' Personal Leave ' : '') . ($got['vs'] ? ar_hm($got['vs']) . ' vacation/salary' : '')) ?: 'nothing';
        if (!$fit) $iss[] = "$d $times {$a['status']}: charged $gt, should be $wt"; else $ok++;
        if (abs($gx - $extra) > 0.06) $iss[] = "$d $times: extra time added " . ar_hm($gx) . ', should be ' . ar_hm($extra);
        if ($a['status'] === 'absent' && !$ci && !$got['vs'] && !$off && !$ex && empty($a['absence_deducted'])) $iss[] = "$d absent: not charged yet (charged when the attendance sheet is uploaded)";
        if ($ci && !$co && $d < $today) $iss[] = "$d checked in at " . substr($ci, 0, 5) . ', never checked out: leaving early / extra time was not worked out';
    }
    // Personal Leave first: a late / early charge taken from vacation or salary while enough Personal Leave was left that month
    $plT = (float)($m['personal_leave_hours_total'] ?? 4); $plU = 0;
    foreach ($ev as $e) {
        if ($e['month_key'] !== $mk) continue;
        if ($e['credit_type'] === 'personal_leave_hours') { $plU += (float)$e['amount']; continue; }
        if (!in_array($e['reason'], ['late_arrival', 'left_early', 'wfh_over_quota'], true) || (float)$e['amount'] <= 0 || $e['d'] < AR_RULES_FROM || !in_array($e['credit_type'], ['vacation_days', 'salary_hours'], true)) continue;
        $h = $e['credit_type'] === 'vacation_days' ? $e['amount'] * 8 : (float)$e['amount']; $need = $e['reason'] === 'late_arrival' ? $h / 2 : ($e['reason'] === 'left_early' ? ($h <= 4.1 ? 2 : 4) : 4);
        if ($plT - $plU >= $need - 0.05) $iss[] = "{$e['d']} {$e['reason']}: " . ar_hm($h) . ' taken from ' . ($e['credit_type'] === 'vacation_days' ? 'vacation' : 'salary') . ' while ' . ar_hm($plT - $plU) . ' Personal Leave was left';
        if ($e['credit_type'] === 'salary_hours' && !($pe && $e['d'] < $pe)) $iss[] = "{$e['d']} {$e['reason']}: " . ar_hm($h) . ' came from salary (no vacation was left at that moment)';
    }
    // working days with no record at all
    if ($in && !$ex) for ($t = strtotime(max(AR_RULES_FROM, substr((string)($m['start_date'] ?: AR_RULES_FROM), 0, 10))); $t < strtotime($today); $t += 86400) { $d = date('Y-m-d', $t); if (ar_day_off($d, $rules) || isset($have[$d])) continue;
        if (!$all("SELECT 1 FROM leave_requests WHERE team_member_id = ? AND status = 'approved' AND type <> 'personal_leave' AND start_date <= ? AND COALESCE(end_date, start_date) >= ?", [$id, $d, $d])) $iss[] = "$d no check-in and no approved request: not counted as absent (only the attendance sheet does that)"; }
    // balances
    $s = fn($t, $f) => round(array_sum(array_map(fn($e) => $e['credit_type'] === $t && $f($e) ? (float)$e['amount'] : 0, $ev)), 2);
    $vr = $s('vacation_days', fn($e) => substr($e['d'], 0, 4) === $year && $e['d'] >= substr((string)($m['start_date'] ?: '2000-01-01'), 0, 10) && $e['reason'] !== 'points_prize'); $pr = $s('personal_leave_hours', fn($e) => $e['month_key'] === $mk); $wr = $s('wfh_days', fn($e) => $e['month_key'] === $mk);
    $tot = ar_vac_total($pdo, $m, $today); $u = (float)$m['vacation_days_used']; $p = (float)$m['personal_leave_hours_used']; $w = (float)$m['wfh_days_used'];
    printf("  Vacation %s / %s used · Personal Leave %sh / %sh · WFH %s / %s this month · days checked OK: %d\n", round($u, 2), $tot, $p, $plT, $w, (float)($m['wfh_days_total'] ?? 2), $ok);
    if (abs($u - $vr) >= 0.06 && (float)$m['vacation_days_total'] > 0) $iss[] = "vacation used is $u but its records add up to $vr";
    if (abs($p - $pr) >= 0.06) $iss[] = "Personal Leave used is {$p}h but this month's records add up to {$pr}h";
    if (abs($w - $wr) >= 0.06) $iss[] = "WFH used is $w but this month's records add up to $wr";
    foreach ($iss as $x) echo "  !! $x\n"; $bad += count($iss);
}
echo "\n" . ($bad ? "$bad point(s) to look at (marked !!). Nothing was changed." : 'Everything matches the rules.') . "\n";
