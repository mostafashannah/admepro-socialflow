<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
// ================================================================
// Runs once, scheduled for the 5th of every month (server crontab —
// see crontab -e: `5 6 5 * * php /var/www/socialflow/monthly-payroll-cron.php`).
//
// For each active team member, generates a PENDING payroll_runs row for
// last month — base salary, minus a deduction for any vacation days used
// beyond their yearly credit — for an admin to review and approve on the
// Finance > Payroll page. Nothing is added to Outstanding automatically;
// approval is a manual step (deciding whether to actually make it a
// payable liability is a real financial decision, not something to
// silently automate).
//
// Only runs for a month once last month's attendance has actually been
// uploaded (checked via attendance_records having rows in that month) —
// otherwise the vacation/deduction numbers would be incomplete, so it
// just does nothing and can be safely re-triggered (e.g. by a retry cron)
// until the sheet is in.
// ================================================================
require_once __DIR__ . '/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$lastMonth = date('Y-m', strtotime('first day of last month'));

$hasAttendance = $pdo->prepare(
    "SELECT COUNT(*) FROM attendance_records WHERE work_date LIKE ?"
);
$hasAttendance->execute([$lastMonth . '-%']);
if ($hasAttendance->fetchColumn() == 0) {
    echo json_encode(['ok' => true, 'skipped' => true, 'reason' => "no attendance uploaded yet for $lastMonth"]) . "\n";
    exit;
}

$dayRate = 30; // salary / 30 as the per-day deduction rate

// Falls back to created_at (when their record was actually added to the
// system) whenever start_date was never explicitly set — for most hires
// that's the same day they really joined, so this avoids requiring an
// extra manual step for every new team member just to get correct payroll.
//
// Also includes members who are ALREADY inactive if their termination_date
// falls inside last month — terminate-members-cron.php flips them
// inactive the day after that date, which (by the time this runs on the
// 5th) is always before this cron sees them, so the plain
// `status != 'inactive'` filter alone would silently skip their final,
// real partial-month payroll entirely.
require_once __DIR__ . '/allowance-lib.php'; $al = al_ready($pdo); require_once __DIR__ . '/commission-payroll-lib.php';
$members = $pdo->prepare(
    "SELECT id, name, role, salary, " . ($al ? 'allowances' : 'NULL AS allowances') . ", probation_salary, probation_months, vacation_days_used, vacation_days_total, termination_date, employment_type, attendance_policy_exempt, COALESCE(start_date, DATE(created_at)) AS start_date FROM team_members
     WHERE salary IS NOT NULL AND salary > 0
       AND (status != 'inactive' OR (termination_date IS NOT NULL AND termination_date >= :monthStartForTerm))"
);
$members->execute([':monthStartForTerm' => $lastMonth . '-01']);
$members = $members->fetchAll(PDO::FETCH_ASSOC);

$exists = $pdo->prepare("SELECT 1 FROM payroll_runs WHERE team_member_id = ? AND salary_month = ? LIMIT 1");
$insert = $pdo->prepare(
    "INSERT INTO payroll_runs (id, team_member_id, member_name, salary_month, base_salary, vacation_overage_days, deduction_amount, net_amount, status)
     VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, 'pending')"
);
$extEventsStmt = $pdo->prepare(
    "SELECT previous_value, new_value, amount FROM team_member_events WHERE team_member_id = ? AND event_type = 'extend_probation' ORDER BY effective_date ASC"
);
$raiseEventsStmt = $pdo->prepare(
    "SELECT effective_date, previous_value, new_value FROM team_member_events WHERE team_member_id = ? AND event_type = 'salary_raise' AND effective_date IS NOT NULL ORDER BY effective_date ASC"
);

$year = (int)substr($lastMonth, 0, 4);
$month = (int)substr($lastMonth, 5, 2);
$monthStart = $lastMonth . '-01';
$daysInMonth = (int)date('t', strtotime($monthStart));
$monthEnd = $lastMonth . '-' . str_pad($daysInMonth, 2, '0', STR_PAD_LEFT);

// Mirrors app.jsx's terminationPayrollEstimate/computeProratedMonthlySalary
// exactly: a salary raise (or a start_date) landing partway through the
// month means part of it was actually earned at the old rate and part at
// the new one, instead of the whole month being paid at whatever the
// salary is right now — AND a day still inside the person's probation
// period is paid at probation_salary regardless of what their salary or
// any raise events say, since a raise only ever applies post-probation.
// This was previously missing entirely here, so every payroll run paid a
// still-on-probation member their full post-probation salary from day one.
$parseNum = function($v) { return (float)preg_replace('/[^0-9.]/', '', (string)$v); };
// Unapproved absences (status absent, no clock-in, not covered by approved
// leave) in the first 3 months, up to the termination date, are deducted
// from a terminated member's final pay.
function firstThreeMonthsAbsenceDeduction($pdo, $memberId, $startDate, $termDate, $fullSalary, $probationSalary) {
    if (!$startDate || !$termDate) return 0.0;
    $end3 = date('Y-m-d', strtotime($startDate . ' +3 months'));
    $q = $pdo->prepare("SELECT work_date, check_in, status FROM attendance_records WHERE team_member_id = ? AND work_date >= ? AND work_date < ? AND work_date <= ?");
    $q->execute([$memberId, $startDate, $end3, $termDate]);
    $lv = $pdo->prepare("SELECT start_date, end_date FROM leave_requests WHERE team_member_id = ? AND LOWER(status) = 'approved'");
    $lv->execute([$memberId]);
    $leaves = $lv->fetchAll(PDO::FETCH_ASSOC);
    $days = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $d = substr($a['work_date'], 0, 10);
        if (strtolower((string)$a['status']) !== 'absent' || !empty($a['check_in'])) continue;
        $days[$d] = 1;
    }
    // No leave credit in the first 3 months: approved leave days are deducted too (Fri/Sat = weekend).
    foreach ($leaves as $l) {
        $t = strtotime($l['start_date']); $e = strtotime($l['end_date'] ?: $l['start_date']);
        for (; $t <= $e; $t += 86400) {
            $d = date('Y-m-d', $t); $w = (int)date('w', $t);
            if ($w === 5 || $w === 6 || $d < $startDate || $d >= $end3 || $d > $termDate) continue;
            $days[$d] = 1;
        }
    }
    $rate = ($probationSalary > 0 ? $probationSalary : $fullSalary) / 30;
    // Late-policy hours (late_deducted=1) in the first 3 months: no leave
    // credit exists yet, so they are charged as money (8h = 1 day).
    $rs = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $rules = $rs && !empty($rs['attendance_rules']) ? json_decode($rs['attendance_rules'], true) : [];
    $rules = is_array($rules) ? $rules : [];
    $hrsPer = floatval($rules['lateDeductHours'] ?? 2);
    $lq = $pdo->prepare("SELECT COUNT(*) FROM attendance_records WHERE team_member_id = ? AND late_deducted = 1 AND work_date >= ? AND work_date < ? AND work_date <= ?");
    $lq->execute([$memberId, $startDate, $end3, $termDate]);
    $lateHours = intval($lq->fetchColumn()) * $hrsPer / max(1, intval($rules['lateTriggerCount'] ?? 1));
    // Late hours are now charged when they happen (attendance-rules-lib.php → sf_salary_deductions), not here.
    return round(count($days) * $rate, 2);
}

function proratedMonthlySalary($currentSalary, $events, $year, $month, $startDay, $endDay, $daysInMonth, $probationEndDate, $probationSalary, $ext = []) {
    $total = 0.0;
    for ($d = $startDay; $d <= $endDay; $d++) {
        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $rate = $currentSalary;
        if ($probationEndDate && $dateStr < $probationEndDate) {
            $rate = $probationSalary;
            // Extended probation with its own salary (team_member_events 'extend_probation'): [from, to) pays that salary.
            foreach ($ext as $x) { if ($x['salary'] > 0 && $dateStr >= $x['from'] && $dateStr < $x['to']) $rate = $x['salary']; }
        } else {
            $applicable = null;
            foreach ($events as $e) { if ($e['date'] <= $dateStr) $applicable = $e; }
            if ($applicable) $rate = $applicable['rate'];
            elseif (count($events) > 0 && $events[0]['prevRate'] > 0) $rate = $events[0]['prevRate'];
        }
        $total += $rate / $daysInMonth;
    }
    return round($total, 2);
}

$created = 0;
$skipped = 0;
foreach ($members as $m) {
    $exists->execute([$m['id'], $lastMonth]);
    if ($exists->fetchColumn()) continue; // already generated this month — safe to re-run

    $fullSalary = floatval($m['salary']);
    $startDate = $m['start_date'] ?: null;

    // Not employed yet during this payroll month at all — skip entirely.
    if ($startDate && $startDate > $monthEnd) { $skipped++; continue; }

    // Joined partway through this month — only count days from their real
    // start date onward, instead of assuming a full month.
    $startDay = 1;
    if ($startDate && $startDate > $monthStart) {
        $startDay = (int)date('j', strtotime($startDate));
    }

    // Left partway through this month — only count days up through their
    // real last working day, not the full month (the "add the last day to
    // be counted on payroll" behavior — their termination day itself IS
    // paid, everything after it isn't).
    $endDay = $daysInMonth;
    $termDate = $m['termination_date'] ?: null;
    if ($termDate && $termDate >= $monthStart && $termDate <= $monthEnd) {
        $endDay = (int)date('j', strtotime($termDate));
    }

    $raiseEventsStmt->execute([$m['id']]);
    $events = array_map(function($r) use ($parseNum) {
        return ['date' => $r['effective_date'], 'rate' => $parseNum($r['new_value']), 'prevRate' => $parseNum($r['previous_value'])];
    }, $raiseEventsStmt->fetchAll(PDO::FETCH_ASSOC));

    $extEventsStmt->execute([$m['id']]);
    $ext = array_map(fn($x) => ['from' => substr((string)$x['previous_value'],0,10), 'to' => substr((string)$x['new_value'],0,10), 'salary' => (float)$x['amount']], $extEventsStmt->fetchAll(PDO::FETCH_ASSOC));
    $probationSalary = floatval($m['probation_salary'] ?? 0);
    $probationMonths = intval($m['probation_months'] ?? 0);
    $probationEndDate = null;
    if ($startDate && $probationMonths > 0 && $probationSalary > 0) {
        $probationEndDate = date('Y-m-d', strtotime($startDate . " +{$probationMonths} months"));
        // "End Probation" career event: probation ends on that date instead (full salary from then on).
        $epq = $pdo->prepare("SELECT MIN(effective_date) FROM team_member_events WHERE team_member_id = ? AND event_type = 'end_probation' AND effective_date IS NOT NULL AND effective_date <> ''");
        $epq->execute([$m['id']]); $ep = $epq->fetchColumn();
        if ($ep && substr($ep, 0, 10) < $probationEndDate) $probationEndDate = substr($ep, 0, 10);
    }

    $baseSalary = proratedMonthlySalary($fullSalary, $events, $year, $month, $startDay, $endDay, $daysInMonth, $probationEndDate, $probationSalary, $ext);

    // Freelance OR attendance_policy_exempt is exempt from the vacation/
    // leave policy entirely — never deduct for vacation overage regardless
    // of what vacation_days_used happens to say (they shouldn't be
    // accruing it in the first place, see attendance-import.php, but this
    // is the payroll-side backstop).
    $isFreelance = ($m['employment_type'] ?? '') === 'freelance' || !empty($m['attendance_policy_exempt']);
    require_once __DIR__ . '/attendance-rules-lib.php';
    $overage = $isFreelance ? 0 : ar_vac_over($pdo, $m, $lastMonth . '-01');   // vacation runs by calendar year: December uses the closed year
    // Owners/admins are not on the vacation-deduction policy.
    if (strtolower((string)($m['role'] ?? '')) === 'admin') $overage = 0;
    // Only charge overage not already charged in earlier (approved/pending) payroll rows —
    // vacation_days_used is a running total, so without this the same days repeat every month.
    if ($overage > 0) {
        $prev = $pdo->prepare("SELECT COALESCE(SUM(vacation_overage_days),0) FROM payroll_runs WHERE team_member_id = ? AND status IN ('approved','pending') AND salary_month < ? AND salary_month >= ?");
        $prev->execute([$m['id'], $lastMonth, substr($lastMonth, 0, 4) . '-01']);
        $overage = max(0, $overage - floatval($prev->fetchColumn()));
    }
    $deduction = round($overage * ($fullSalary / $dayRate), 2);
    // Attendance-rule charges that came out of salary this month (credit ran out / probation).
    if (!$isFreelance) { require_once __DIR__ . '/attendance-rules-lib.php'; $deduction = round($deduction + ar_salary_deductions_for_month($pdo, $m['id'], $lastMonth), 2); }
    $net = max(0, $baseSalary - $deduction);

    // Allowances are added after the deductions: they are never reduced.
    [$alSum, $alList] = al_month($m['allowances'], $lastMonth, $startDay, $endDay, $daysInMonth); $net = round($net + $alSum, 2);
    [$cpSum, $cpList] = cp_month($pdo, $m['id'], $lastMonth); $net = round($net + $cpSum, 2);   // commissions too
    $insert->execute([$m['id'], $m['name'], $lastMonth, $baseSalary, $overage, $deduction, $net]);
    if ($cpSum > 0) { $q = $pdo->prepare("SELECT id FROM payroll_runs WHERE team_member_id = ? AND salary_month = ?"); $q->execute([$m['id'], $lastMonth]); cp_save($pdo, (string)$q->fetchColumn(), $cpSum, $cpList); }
    if ($alSum > 0) $pdo->prepare("UPDATE payroll_runs SET allowances = ?, allowance_amount = ? WHERE team_member_id = ? AND salary_month = ?")->execute([json_encode($alList, JSON_UNESCAPED_UNICODE), $alSum, $m['id'], $lastMonth]);
    $created++;
}

echo json_encode(['ok' => true, 'month' => $lastMonth, 'created' => $created, 'skipped_not_yet_hired' => $skipped]) . "\n";
