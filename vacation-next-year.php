<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// Sets somebody's yearly vacation number for NEXT year. It is applied by the renewal on 1 January; this year stays as it is.
//   php vacation-next-year.php "Shady Shakrany=21" "Sherif Hossam=21"          list only
//   php vacation-next-year.php "Shady Shakrany=21" "Sherif Hossam=21" apply    save it
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$apply = in_array('apply', $argv, true); $y = (string)((int)date('Y') + 1); $set = [];
$team = $pdo->query("SELECT id, name, vacation_days_total AS t FROM team_members WHERE status IS NULL OR status <> 'inactive' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
foreach (array_slice($argv, 1) as $a) { if ($a === 'apply') continue;
    if (!preg_match('/^(.+)=(\d+(?:\.\d+)?)$/', $a, $x)) { echo "Write it as \"Name=21\": $a. Nothing was changed.\n"; exit(1); }
    $hit = array_values(array_filter($team, fn($m) => mb_strtolower(trim($m['name'])) === mb_strtolower(trim($x[1]))));
    if (count($hit) !== 1) { echo "\"{$x[1]}\": " . count($hit) . " people found. Nothing was changed.\n"; exit(1); }
    $set[(string)$hit[0]['id']] = (float)$x[2]; }
$row = $pdo->query("SELECT id, attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC); $rules = json_decode((string)$row['attendance_rules'], true) ?: [];
if (!isset($rules['vacation_year'])) { echo "Run vacation-year-rule.php first. Nothing was changed.\n"; exit(1); }
$all = $set + (array)($rules['vacation_year']['yearly'][$y] ?? []);
printf("%-20s %8s %8s\n", 'Name', date('Y'), $y); foreach ($team as $m) printf("%-20s %8.2f %8.2f%s\n", $m['name'], $m['t'], $all[$m['id']] ?? $m['t'], isset($all[$m['id']]) ? '  <-- changes on 1 January' : '');
if (!$apply || !$set) { echo "\nList only, nothing was changed.\n"; exit; }
$rules['vacation_year']['yearly'][$y] = $all; $pdo->prepare("UPDATE app_settings SET attendance_rules = ? WHERE id = ?")->execute([json_encode($rules, JSON_UNESCAPED_UNICODE), $row['id']]); echo "\nSAVED.\n";
