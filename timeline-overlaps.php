<?php
// Read only: tasks that already share the same time, from today on. Run: php timeline-overlaps.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php'; require_once __DIR__ . '/slot-rule-lib.php';
$pdo = authPdo(); $now = sf_slot_now(); $today = $now->format('Y-m-d'); $nm = (int)$now->format('H') * 60 + (int)$now->format('i'); $n = 0;
$q = $pdo->prepare("SELECT " . SF_SLOT_COLS . " FROM posts WHERE LEFT(due_date,10) >= ? AND (stage IN ('planning','content_creation','design') OR is_routine = 1)"); $q->execute([$today]); $by = [];
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) foreach (sf_slot_windows($pdo, $p) as $w) if ($w['day'] > $today || $w['end'] > $nm) $by[$w['day'] . '|' . $w['email']][] = $w + ['p' => $p];
ksort($by);
foreach ($by as $k => $list) {
    usort($list, fn($a, $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]); [$day, $email] = explode('|', $k);
    for ($i = 0; $i < count($list); $i++) for ($j = $i + 1; $j < count($list); $j++) { $a = $list[$i]; $b = $list[$j]; if ($b['start'] >= $a['end']) break;
        $n++; $s = !empty($b['p']['is_routine']) ? $a : $b; $o = $s === $a ? $b : $a; $f = !empty($s['p']['is_routine']) ? null : sf_slot_next($pdo, $email, $day, $s['end'] - $s['start'], (string)$s['p']['id']); $t = fn($x) => sf_slot_ampm($x['start']) . '–' . sf_slot_ampm($x['end']);
        echo "$day  " . (sf_slot_team($pdo)[$email]['name'] ?? $email) . "\n   {$o['p']['title']}  " . $t($o) . "\n   {$s['p']['title']}  " . $t($s) . ($f ? "   → free: due {$f['date']} " . sf_slot_ampm(sf_slot_mins($f['time'])) : '') . "\n"; }
}
echo $n ? "\n$n overlap(s). Nothing was changed.\n" : "No overlapping tasks from today on.\n";
