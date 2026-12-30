<?php
/**
 * Remove missed routine tasks up to a day, so the count starts fresh after it. On the server only.
 *   php clear-missed-routines.php 2026-12-30          count them per person, change nothing
 *   php clear-missed-routines.php 2026-12-30 apply    remove them (saves an undo file first)
 *   php clear-missed-routines.php undo /root/missed-….json
 * Only routines that were missed. Done routines, open ones of today, the routine templates and every other task stay.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php';
$pdo = authPdo(); [, $day, $go] = array_pad($argv, 3, '');
if ($day === 'undo') {
    $n = 0; foreach (json_decode((string)@file_get_contents($go), true) ?: exit("No undo file there. Nothing changed.\n") as $r) {
        $c = array_keys($r); $s = $pdo->prepare("INSERT IGNORE INTO posts (`" . implode('`,`', $c) . "`) VALUES (" . implode(',', array_fill(0, count($c), '?')) . ")"); $s->execute(array_values($r)); $n += $s->rowCount(); }
    exit("$n missed routine(s) put back.\n");
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) exit("Use: php clear-missed-routines.php 2026-12-30 [apply]\n");
$today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$q = $pdo->prepare("SELECT * FROM posts WHERE is_routine = 1 AND due_date <> '' AND LEFT(due_date,10) <= ? AND (routine_status = 'missed' OR (routine_status = 'open' AND LEFT(due_date,10) < ?))"); $q->execute([$day, $today]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
$name = $pdo->query("SELECT LOWER(email), name FROM team_members")->fetchAll(PDO::FETCH_KEY_PAIR); $by = []; $d = [];
foreach ($rows as $r) { $k = $name[strtolower((string)$r['assigned_to'])] ?? ($r['assigned_to'] ?: 'nobody'); $by[$k] = ($by[$k] ?? 0) + 1; $d[] = substr($r['due_date'], 0, 10); } arsort($by);
echo count($rows) . " missed routine(s) up to $day" . ($d ? ' (from ' . min($d) . ' to ' . max($d) . ')' : '') . "\n"; foreach ($by as $k => $n) echo '  ' . str_pad((string)$n, 5) . $k . "\n";
$q = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE is_routine = 1 AND routine_status = 'open' AND LEFT(due_date,10) = ?"); $q->execute([$today]); $o = (int)$q->fetchColumn();
if ($day >= $today && $o) echo "$o routine(s) of today are still open. Those not closed tonight become missed: run this again tomorrow to clear them too.\n";
if (!$rows) exit;
if ($go !== 'apply') exit("PREVIEW ONLY. Nothing was changed.\n");
$f = '/root/missed-' . date('Ymd-His') . '.json'; $j = json_encode($rows, JSON_UNESCAPED_UNICODE);
if (!$j || !@file_put_contents($f, $j)) exit("The undo file could not be written (run it with sudo). Nothing changed.\n"); chmod($f, 0600);
$pdo->beginTransaction(); $x = $pdo->prepare("DELETE FROM posts WHERE id = ? AND is_routine = 1 AND routine_status IN ('missed','open')"); $n = 0; foreach ($rows as $r) { $x->execute([$r['id']]); $n += $x->rowCount(); } $pdo->commit();
try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Missed routines cleared', 'tasks', ?, 'success', 'admin (server)')")->execute(["$n missed routines up to $day removed"]); } catch (Throwable $e) {}
echo "$n missed routine(s) removed. To put them back: sudo php clear-missed-routines.php undo $f\n";
