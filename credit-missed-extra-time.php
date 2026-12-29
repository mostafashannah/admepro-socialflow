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
// Read table by table and matched here: the tables were created with different text formats (collations), which MySQL refuses to compare.
$names = $pdo->query("SELECT id, name FROM team_members WHERE status IS NULL OR status <> 'inactive'")->fetchAll(PDO::FETCH_KEY_PAIR);
$done = []; foreach ($pdo->query("SELECT team_member_id, work_date FROM leave_credit_events WHERE reason IN ('extra_time', 'appeal_extra')")->fetchAll(PDO::FETCH_ASSOC) as $e) $done[$e['team_member_id'] . '|' . substr((string)$e['work_date'], 0, 10)] = 1;
$rows = [];
foreach ($pdo->query("SELECT team_member_id, work_date, check_in, check_out, note FROM attendance_records
    WHERE work_date BETWEEN '2026-12-03' AND '2026-12-23' AND note LIKE '%SocialFlow check-in%' AND check_in IS NOT NULL AND check_out IS NOT NULL ORDER BY work_date")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if (!isset($names[$r['team_member_id']]) || isset($done[$r['team_member_id'] . '|' . substr((string)$r['work_date'], 0, 10)])) continue;
    $rows[] = ['name' => $names[$r['team_member_id']]] + $r;
}
usort($rows, fn($x, $y) => [$x['name'], $x['work_date']] <=> [$y['name'], $y['work_date']]);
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
