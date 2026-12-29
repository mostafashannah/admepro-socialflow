<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// Vacation in the joining year = yearly number / 12 x the months from joining to December. The people named here keep their full number.
//   php vacation-year-rule.php "Sherif Hossam" "Monay Khalid"          list only, changes nothing
//   php vacation-year-rule.php "Sherif Hossam" "Monay Khalid" apply    switch it on
// Days already used over the new number are remembered, so payroll does not deduct them.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$args = array_slice($argv, 1); $apply = in_array('apply', $args, true); $names = array_values(array_diff($args, ['apply']));
$team = $pdo->query("SELECT id, name, COALESCE(start_date, DATE(created_at)) AS st, vacation_days_total AS t, vacation_days_used AS u FROM team_members WHERE status IS NULL OR status <> 'inactive' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$full = [];
foreach ($names as $n) {
    $hit = array_values(array_filter($team, fn($m) => mb_strtolower(trim($m['name'])) === mb_strtolower(trim($n))));
    if (count($hit) !== 1) { echo "\"$n\": " . count($hit) . " people found with this name. Nothing was changed.\n"; exit(1); }
    $full[] = (string)$hit[0]['id'];
}
if (!$full) { echo "Write the names that keep their full number. Nothing was changed.\n"; exit(1); }
$row = $pdo->query("SELECT id, attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$row) { echo "No settings row. Nothing was changed.\n"; exit(1); }
$rules = json_decode((string)$row['attendance_rules'], true) ?: []; $year = date('Y');
$grace = (array)($rules['vacation_year']['grace'][$year] ?? []);
printf("%-20s %-11s %7s %8s %7s %7s\n", 'Name', 'Joined', 'Yearly', $year, 'Used', 'Left');
foreach ($team as $m) {
    $tot = in_array((string)$m['id'], $full, true) ? (float)$m['t'] : ar_vac_share((float)$m['t'], (string)$m['st'], $year);
    $left = round($tot - (float)$m['u'], 2);
    if ($left < 0 && !isset($grace[$m['id']])) $grace[$m['id']] = -$left;
    printf("%-20s %-11s %7.2f %8.2f %7.2f %7.2f%s\n", $m['name'], substr((string)$m['st'], 0, 10), $m['t'], $tot, $m['u'], $left, isset($grace[$m['id']]) ? '  (' . $grace[$m['id']] . ' day over: not deducted from salary)' : '');
}
if (!$apply) { echo "\nList only, nothing was changed. To switch it on, add the word apply at the end.\n"; exit; }
$rules['vacation_year'] = ['full' => $full, 'grace' => [$year => (object)$grace] + (array)($rules['vacation_year']['grace'] ?? [])];
$pdo->prepare("UPDATE app_settings SET attendance_rules = ? WHERE id = ?")->execute([json_encode($rules, JSON_UNESCAPED_UNICODE), $row['id']]);
echo "\nDONE: the rule is on.\n";
