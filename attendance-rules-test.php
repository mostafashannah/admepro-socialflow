<?php
// Self-test for attendance-rules-lib.php. Runs every rule against ONE real team member inside a database
// transaction and ROLLS EVERYTHING BACK at the end — nothing is saved.
//   php attendance-rules-test.php someone@example.com
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$email = strtolower(trim($argv[1] ?? ''));
$q = $pdo->prepare("SELECT * FROM team_members WHERE LOWER(email) = ?"); $q->execute([$email]); $m = $q->fetch(PDO::FETCH_ASSOC);
if (!$m) { echo "Give a team member email: php attendance-rules-test.php name@example.com\n"; exit(1); }
ar_ensure_tables($pdo);                       // (creates the salary-deductions table before the transaction starts)
$today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$rules = ['absentDeductDays' => 2, 'weekendDays' => []];   // any day of the week can be tested
$pass = 0; $fail = 0;

$pdo->beginTransaction();
try {
    // Put the member in a known state for each test.
    $set = function (float $plUsed, float $vacUsed, bool $probation) use ($pdo, $m) {
        $pdo->prepare("UPDATE team_members SET personal_leave_hours_total = 4, personal_leave_hours_used = ?, vacation_days_total = 21, vacation_days_used = ?,
                       start_date = ?, probation_months = ?, probation_salary = 12000, salary = 15000 WHERE id = ?")
            ->execute([$plUsed, $vacUsed, $probation ? date('Y-m-d', strtotime('-1 month')) : date('Y-m-d', strtotime('-2 years')), $probation ? 3 : 3, $m['id']]);
    };
    $check = function (string $name, $got, string $expect) use (&$pass, &$fail) {
        $txt = $got === null ? 'no charge' : (is_array($got) ? ($got['message'] ?? $got['text'] ?? json_encode($got)) : (string)$got);
        $from = is_array($got) ? ($got['from'] ?? (isset($got['hours']) ? 'extra' : '')) : '';
        $hours = is_array($got) && isset($got['hours']) ? round($got['hours'], 2) + 0 : '';
        $actual = $got === null ? 'none' : trim("$from $hours");
        $ok = $actual === $expect;
        $ok ? $pass++ : $fail++;
        printf("%s %-46s expected [%s] got [%s]\n     %s\n", $ok ? 'PASS' : 'FAIL', $name, $expect, $actual, $txt);
    };

    echo "── Late check-in (start 11:00)\n";
    $set(0, 0, false); $check('11:00 on time', ar_late($pdo, $m, '11:00', $today), 'none');
    $set(0, 0, false); $check('11:25, Personal Leave left', ar_late($pdo, $m, '11:25', $today), 'pl 1');
    $set(3.5, 0, false); $check('11:25, PL not enough → vacation 2h', ar_late($pdo, $m, '11:25', $today), 'vacation 2');
    $set(0, 0, false); $check('12:30, PL left → 2h', ar_late($pdo, $m, '12:30', $today), 'pl 2');
    $set(3, 0, false); $check('12:30, PL not enough → vacation 4h', ar_late($pdo, $m, '12:30', $today), 'vacation 4');
    $set(0, 0, false); $check('13:30, PL left → 2h30', ar_late($pdo, $m, '13:30', $today), 'pl 2.5');
    $set(4, 0, false); $check('13:30, no PL → vacation 4h30', ar_late($pdo, $m, '13:30', $today), 'vacation 4.5');
    $set(4, 21, false); $check('11:25, no PL, no vacation → salary 2h', ar_late($pdo, $m, '11:25', $today), 'salary 2');
    $set(4, 0, true);  $check('11:25, probation, no PL → salary 2h', ar_late($pdo, $m, '11:25', $today), 'salary 2');
    $set(0, 0, true);  $check('11:25, probation, PL left → PL 1h', ar_late($pdo, $m, '11:25', $today), 'pl 1');

    echo "── Leaving early (8 h from check-in)\n";
    $set(0, 0, false); $check('11:00–18:50 (10m short), PL left → PL 2h', ar_checkout($pdo, $m, '11:00', '18:50', $today, $rules), 'pl 2');
    $set(4, 0, false); $check('10m short, no PL → vacation 1h (minimum)', ar_checkout($pdo, $m, '11:00', '18:50', $today, $rules), 'vacation 1');
    $set(4, 0, false); $check('1h30 short, no PL → vacation 3h (double)', ar_checkout($pdo, $m, '11:00', '17:30', $today, $rules), 'vacation 3');
    $set(0, 0, false); $check('3h short, PL left → PL 4h', ar_checkout($pdo, $m, '11:00', '16:00', $today, $rules), 'pl 4');
    $set(0, 0, false); $check('5h short → absent (2 days = 16h vacation)', ar_checkout($pdo, $m, '11:00', '14:00', $today, $rules), 'vacation 16');
    $set(4, 0, true);  $check('1h short, probation, no PL → salary 2h', ar_checkout($pdo, $m, '11:00', '18:00', $today, $rules), 'salary 2');
    $set(0, 0, false);
    $pdo->prepare("INSERT INTO leave_requests (id, team_member_id, member_name, type, start_date, end_date, days, hours, reason, status) VALUES (UUID(), ?, ?, 'personal_leave', ?, ?, 0, 2, 'test', 'approved')")->execute([$m['id'], $m['name'], $today, $today]);
    $r = ar_checkout($pdo, $m, '11:00', '17:30', $today, $rules);
    $check('1h30 short with approved Personal Leave', $r && !isset($r['from']) ? null : $r, 'none');

    echo "── Extra time\n";
    $set(0, 5, false); $check('11:00–20:40 (9h40) → +1h40', ar_checkout($pdo, $m, '11:00', '20:40', $today, $rules), 'extra 1.67');
    $set(0, 5, false); $check('11:00–19:50 (8h50) → nothing', ar_checkout($pdo, $m, '11:00', '19:50', $today, $rules), 'none');
    $set(0, 0, false); $check('11:00–19:00 exactly 8h → nothing', ar_checkout($pdo, $m, '11:00', '19:00', $today, $rules), 'none');

    echo "── WFH\n";
    $set(0, 0, false); $check('WFH beyond quota, PL left → PL 4h', ar_charge($pdo, $m, 4, 4, 'wfh_over_quota', $today), 'pl 4');
    $set(4, 0, false); $check('WFH beyond quota, no PL → vacation 4h', ar_charge($pdo, $m, 4, 4, 'wfh_over_quota', $today), 'vacation 4');
    $set(0, 0, false); $check('Rejected WFH check-in → 1 vacation day', ar_charge($pdo, $m, null, 8, 'wfh_checkin_rejected', $today), 'vacation 8');
    $set(0, 0, true);  $check('Rejected WFH on probation → salary 8h', ar_charge($pdo, $m, null, 8, 'wfh_checkin_rejected', $today), 'salary 8');

    echo "── Payroll\n";
    $sum = ar_salary_deductions_for_month($pdo, $m['id'], substr($today, 0, 7));
    printf("     salary deductions recorded in this test run: EGP %s (added to that month's payroll)\n", number_format($sum, 2));
} finally {
    $pdo->rollBack();
}
echo "\n$pass passed, $fail failed. Everything was rolled back — no balances or records were changed.\n";
