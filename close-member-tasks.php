<?php
/**
 * Close one person's old tasks as done (stage Approved), on the server only.
 *   php close-member-tasks.php "Name" 2026-12-25          list them, change nothing
 *   php close-member-tasks.php "Name" 2026-12-25 apply    close them (saves an undo file first)
 *   php close-member-tasks.php undo /root/closed-….json    put them back
 * Taken: tasks in that person's name with a due date up to that day, not finished yet. Not taken: approved, scheduled, published, rejected, and routines.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php'; require_once __DIR__ . '/am-late-lib.php';
$pdo = authPdo(); [, $who, $day, $go] = array_pad($argv, 4, '');
if ($who === 'undo') {
    $n = 0; $u = $pdo->prepare("UPDATE posts SET stage = ?, leader_review_status = ? WHERE id = ? AND stage = 'approved'");
    foreach (json_decode((string)@file_get_contents($day), true) ?: exit("No undo file there. Nothing changed.\n") as $r) { $u->execute([$r['stage'], $r['leader_review_status'], $r['id']]); $n += $u->rowCount(); }
    exit("$n task(s) put back.\n");
}
if ($who === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) exit("Use: php close-member-tasks.php \"Name\" 2026-12-25 [apply]\n");
$q = $pdo->prepare("SELECT name, email FROM team_members WHERE email = ? OR name LIKE ?"); $q->execute([$who, "%$who%"]); $m = $q->fetchAll(PDO::FETCH_ASSOC);
if (count($m) !== 1) exit(count($m) . " people match \"$who\"" . ($m ? ': ' . implode(', ', array_column($m, 'name')) : '') . ". Nothing changed.\n"); $m = $m[0];
$q = $pdo->prepare("SELECT id, title, client_name, stage, due_date, leader_review_status FROM posts WHERE LOWER(assigned_to) = LOWER(?) AND due_date <> '' AND LEFT(due_date,10) <= ? AND (is_routine IS NULL OR is_routine = 0)
    AND stage IN ('client_request','planning','content_creation','internal_review','design','design_review','client_approval','on_hold') ORDER BY stage, due_date"); $q->execute([$m['email'], $day]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
$L = ['client_request' => 'Client Request', 'planning' => 'Brief', 'content_creation' => 'Content', 'internal_review' => 'Review', 'design' => 'Design', 'design_review' => 'Design Review', 'client_approval' => 'Client Approval', 'on_hold' => 'On Hold']; $by = [];
foreach ($rows as $r) $by[$r['stage']][] = $r;
echo "{$m['name']}: " . count($rows) . " open task(s) due up to $day\n";
foreach ($by as $s => $l) { echo "\n{$L[$s]} (" . count($l) . ")\n"; foreach ($l as $r) echo '  ' . substr($r['due_date'], 0, 10) . '  ' . mb_substr($r['title'], 0, 60) . ($r['client_name'] ? "  · {$r['client_name']}" : '') . "\n"; }
if (!$rows) exit;
$late = fn() => am_late_count(am_late_tasks($pdo, $m['email'])); $before = $late(); $ids = array_column($rows, 'id'); $in = implode(',', array_fill(0, count($ids), '?')); $apply = $go === 'apply';
if ($apply) { $f = '/root/closed-' . date('Ymd-His') . '.json'; if (!@file_put_contents($f, json_encode($rows, JSON_UNESCAPED_UNICODE))) exit("\nThe undo file could not be written (run it as root). Nothing changed.\n"); chmod($f, 0600); }
$pdo->beginTransaction();
$pdo->prepare("UPDATE posts SET stage = 'approved', leader_review_status = NULL WHERE id IN ($in)")->execute($ids);
$t = $pdo->prepare("SELECT id, started_at, total_seconds FROM time_entries WHERE status = 'active' AND post_id IN ($in)"); $t->execute($ids); $run = $t->fetchAll(PDO::FETCH_ASSOC);   // timers still running on them stop
foreach ($run as $e) $pdo->prepare("UPDATE time_entries SET status = 'paused', paused_at = ?, total_seconds = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s'), (int)$e['total_seconds'] + max(0, time() - (int)strtotime(substr(str_replace('T', ' ', (string)$e['started_at']), 0, 19) . ' UTC')), $e['id']]);
$after = $late();
echo "\nLate items that count in the score and commission: $before now, $after after closing.\n" . (count($run) ? count($run) . " running timer(s) would stop.\n" : '');
if (!$apply) { $pdo->rollBack(); exit("PREVIEW ONLY. Nothing was changed.\n"); }
$pdo->commit();
try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Old tasks closed', 'tasks', ?, 'success', 'admin (server)')")->execute([count($ids) . " open tasks of {$m['name']} due up to $day set to Approved"]); } catch (Throwable $e) {}
echo count($ids) . " task(s) closed as done. To put them back: php close-member-tasks.php undo $f\n";
