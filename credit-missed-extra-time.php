<?php
/**
 * credit-missed-extra-time.php — SocialFlow check-in started on 3 December 2026, but extra time was only added to vacation from 20 December
 * (and only from one hour, until 23 December). Lists the SocialFlow check-out days with 15 minutes or more over 8 hours that were never added.
 *   php credit-missed-extra-time.php          list only, changes nothing
 *   php credit-missed-extra-time.php apply    adds them to the vacation credit (8 h = 1 day). Safe to run again: a day is added once.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$apply = ($argv[1] ?? '') === 'apply';
$rows = $pdo->query("SELECT a.team_member_id, m.name, a.work_date, a.check_in, a.check_out, a.note FROM attendance_records a JOIN team_members m ON m.id = a.team_member_id
    WHERE a.work_date BETWEEN '2026-12-03' AND '2026-12-23' AND a.note LIKE '%SocialFlow check-in%' AND a.check_in IS NOT NULL AND a.check_out IS NOT NULL
      AND (m.status IS NULL OR m.status <> 'inactive')
      AND NOT EXISTS (SELECT 1 FROM leave_credit_events e WHERE e.team_member_id = a.team_member_id AND e.work_date = a.work_date AND e.reason IN ('extra_time', 'appeal_extra'))
    ORDER BY m.name, a.work_date")->fetchAll(PDO::FETCH_ASSOC);
$min = fn($t) => (int)substr((string)$t, 0, 2) * 60 + (int)substr((string)$t, 3, 2);
$sum = []; $auto = 0;
foreach ($rows as $r) {
    $x = $min($r['check_out']) - $min($r['check_in']) - 480; if ($x < 15) continue;
    if (stripos((string)$r['note'], 'auto') !== false) { $auto++; continue; }   // closed by the system, not by the person
    $d = substr((string)$r['work_date'], 0, 10);
    printf("  %-28s %s  %s - %s  +%s\n", $r['name'], $d, substr($r['check_in'], 0, 5), substr($r['check_out'], 0, 5), ar_hm($x / 60));
    $sum[$r['name']] = ($sum[$r['name']] ?? 0) + $x;
    if ($apply) ar_credit_extra($pdo, ['id' => $r['team_member_id']], $x / 60, $d);
}
echo "\nTotal per person:\n"; foreach ($sum as $n => $x) printf("  %-28s %s = %s vacation day\n", $n, ar_hm($x / 60), round($x / 480, 2));
if (!$sum) echo "  nothing to add\n";
if ($auto) echo "\n$auto day(s) left out: the person did not check out, the system closed the day.\n";
echo $apply ? "\nADDED to the vacation credit.\n" : "\nList only, nothing was changed. To add them: php credit-missed-extra-time.php apply\n";
