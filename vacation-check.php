<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script. Changes nothing, except with fix-records.
//   php vacation-check.php                  everybody: the used vacation number against its records
//   php vacation-check.php "Suha Mahmoud"   every record of one person, and when the number was edited by hand
//   php vacation-check.php fix-records      adds the record of approved vacations that have none (only where that explains the difference). Balances do not change.
require_once __DIR__ . '/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$year = date('Y'); $who = trim($argv[1] ?? ''); $fix = $who === 'fix-records'; if ($fix) $who = '';
$type = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leave_credit_events' AND COLUMN_NAME = 'credit_type'")->fetchColumn();
echo "Record types: $type" . (stripos($type, 'enum') === 0 ? "   <-- run migration-leave-record-types.sql before 1 January" : '   (OK)') . "\n\n";
$ev = $pdo->prepare("SELECT COALESCE(work_date, DATE(created_at)) AS d, amount, reason, created_at FROM leave_credit_events WHERE team_member_id = ? AND credit_type = 'vacation_days' AND reason <> 'points_prize' AND YEAR(COALESCE(work_date, created_at)) = ? AND COALESCE(work_date, DATE(created_at)) >= ? ORDER BY created_at");
printf("%-20s %8s %8s %10s\n", 'Name', 'Used', 'Records', 'Difference');
foreach ($pdo->query("SELECT id, name, vacation_days_used AS u, COALESCE(start_date, '2000-01-01') AS st FROM team_members WHERE status IS NULL OR status <> 'inactive' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $m) {
    if ($who !== '' && mb_strtolower($who) !== mb_strtolower(trim($m['name']))) continue;
    $ev->execute([$m['id'], $year, $m['st']]);   // records of an earlier contract are left out
    $rows = $ev->fetchAll(PDO::FETCH_ASSOC); $sum = array_sum(array_column($rows, 'amount')); $diff = round((float)$m['u'] - $sum, 2);
    printf("%-20s %8.2f %8.2f %10.2f%s\n", $m['name'], $m['u'], $sum, $diff, abs($diff) >= 0.06 ? '  <--' : '');
    if ($fix && $diff >= 0.94) {
        $have = array_column(array_filter($rows, fn($r) => $r['reason'] === 'leave_request_approved'), 'd');
        $q = $pdo->prepare("SELECT start_date, days FROM leave_requests WHERE team_member_id = ? AND type = 'vacation' AND status = 'approved' AND YEAR(start_date) = ? ORDER BY start_date"); $q->execute([$m['id'], $year]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = substr((string)$r['start_date'], 0, 10); $n = (float)$r['days'];
            if ($n <= 0 || in_array($d, $have, true) || $n > $diff + 0.06) continue;
            $pdo->prepare("INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason) VALUES (UUID(), ?, 'vacation_days', ?, ?, ?, 'leave_request_approved')")->execute([$m['id'], $n, substr($d, 0, 7), $d]);
            $have[] = $d; $diff = round($diff - $n, 2); echo "    record added: vacation $d, $n day(s). Difference now $diff\n";
        }
    }
    if ($who === '') continue;
    echo "\nRecords\n"; foreach ($rows as $r) printf("  %s  %+6.2f  %-26s saved %s\n", $r['d'], $r['amount'], $r['reason'], $r['created_at']);
    $q = $pdo->prepare("SELECT start_date, end_date, days, created_at, decided_at FROM leave_requests WHERE team_member_id = ? AND type = 'vacation' AND status = 'approved' AND YEAR(start_date) = ? ORDER BY start_date"); $q->execute([$m['id'], $year]);
    echo "\nApproved vacations\n"; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) echo "  {$r['start_date']} to {$r['end_date']}  {$r['days']} day(s)  decided {$r['decided_at']}\n";
    $q = $pdo->prepare("SELECT created_at, performed_by FROM activity_logs WHERE action = 'Team Member Updated' AND details LIKE ? AND details LIKE '%vacation_days_used%' ORDER BY created_at DESC LIMIT 40"); $q->execute([$m['name'] . ' —%']);
    echo "\nTimes the number was saved from the app\n"; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) echo "  {$r['created_at']}  {$r['performed_by']}\n";
}
