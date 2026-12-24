<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script. READ ONLY: changes nothing.
//   php hours-check.php        timer hours saved more than once (one Resume used to start the task's timers of earlier days too), per person and day
require_once __DIR__ . '/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
try { $rows = $pdo->query("SELECT entry_id, post_title, user_email, user_name, entry_date, started_at, ended_at, seconds FROM timer_sessions WHERE seconds > 0 AND started_at IS NOT NULL ORDER BY user_email, started_at")->fetchAll(); }
catch (Throwable $e) { exit("The session log (timer_sessions) is not on this server, so saved hours can't be checked.\n"); }
if (!$rows) exit("The session log is empty.\n");
$ts = fn($v) => strtotime(substr(str_replace('T', ' ', rtrim((string)$v, 'Z')), 0, 19) . ' UTC');
$hm = fn($s) => sprintf('%dh %02dm', intdiv((int)$s, 3600), intdiv((int)$s % 3600, 60));
// Sessions of one person that began at the same second are one real session saved in several entries. The right entry is the one of that day.
$groups = []; foreach ($rows as $r) $groups[strtolower($r['user_email']) . '|' . $ts($r['started_at'])][] = $r;
$extra = []; $names = []; $moved = []; $tot = 0; $n = 0;
foreach ($groups as $g) {
    $day = gmdate('Y-m-d', $ts($g[0]['started_at']));
    usort($g, fn($a, $b) => (substr($b['entry_date'], 0, 10) === $day) <=> (substr($a['entry_date'], 0, 10) === $day) ?: strcmp($b['entry_date'], $a['entry_date']));
    foreach ($g as $i => $r) {
        $k = strtolower($r['user_email']); $names[$k] = $r['user_name'] ?: $k; $d = substr($r['entry_date'], 0, 10);
        if ($i > 0) { $extra[$k][$d] = ($extra[$k][$d] ?? 0) + (int)$r['seconds']; $tot += (int)$r['seconds']; $n++; }
        elseif ($d !== $day) $moved[$k] = ($moved[$k] ?? 0) + (int)$r['seconds'];
    }
}
$saved = []; foreach ($pdo->query("SELECT LOWER(user_email) u, LEFT(date,10) d, SUM(total_seconds) s FROM time_entries GROUP BY LOWER(user_email), LEFT(date,10)") as $r) $saved[$r['u']][$r['d']] = (float)$r['s'];
echo "Session log starts " . min(array_map(fn($r) => substr($r['entry_date'], 0, 10), $rows)) . ". Earlier days can't be checked.\n\nHOURS SAVED MORE THAN ONCE\n";
if (!$extra) echo "  none\n";
foreach ($extra as $u => $days) {
    ksort($days); echo "  {$names[$u]}: " . $hm(array_sum($days)) . " too much, on " . count($days) . " day(s)\n";
    arsort($days); foreach (array_slice($days, 0, 6, true) as $d => $s) echo "      $d  saved " . $hm($saved[$u][$d] ?? 0) . "  real about " . $hm(max(0, ($saved[$u][$d] ?? 0) - $s)) . "\n";
}
echo "  Total: " . $hm($tot) . " in $n session copies.\n";
if ($moved) { echo "\nSAVED ONCE, BUT ON AN EARLIER DAY\n"; foreach ($moved as $u => $s) echo "  {$names[$u]}: " . $hm($s) . "\n"; }
$high = []; foreach ($saved as $u => $days) foreach ($days as $d => $s) if ($s > 11 * 3600) $high[] = [$s, $names[$u] ?? $u, $d];
rsort($high); echo "\nDAYS OVER 11 HOURS (" . count($high) . ")\n"; foreach (array_slice($high, 0, 15) as [$s, $w, $d]) echo "  $d  $w  " . $hm($s) . "\n";
echo "\nNothing was changed.\n";
