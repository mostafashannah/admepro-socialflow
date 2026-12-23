<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
//   php holidays-add-year.php 2027          shows the holidays that would be added
//   php holidays-add-year.php 2027 apply    adds them (the monthly job does this by itself for the coming year on 1 December)
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/holidays-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$y = (int)($argv[1] ?? date('Y') + 1); $apply = ($argv[2] ?? '') === 'apply'; $r = hl_add_year($pdo, $y, $apply);
foreach ($r['added'] as $h) echo "  {$h['date']}  " . date('D', strtotime($h['date'])) . "  {$h['name']}\n";
foreach ($r['skipped'] as $s) echo "  not copied (only for that year): $s\n";
echo !$r['added'] ? "Nothing to add for $y.\n" : ($apply ? "ADDED " . count($r['added']) . " holidays for $y.\n" : "List only, nothing was changed. Add the word apply.\n");
