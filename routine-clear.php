<?php
/**
 * routine-clear.php — admins only: clear one person's missed routines, so they stop counting (points: -5 each). Nothing is deleted.
 *   GET  ?email=…                          → {missed, first, last, cleared}
 *   POST {email, action:"clear"|"undo"}    → {n}      missed → cleared, or back again
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
function rcOut(int $c, array $x): void { http_response_code($c); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
$s = authResolve()['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team' || ($s['role'] ?? '') !== 'admin') rcOut(403, ['error' => 'Admins only']);
$pdo = authPdo(); $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $post ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_GET; $email = trim((string)($in['email'] ?? ''));
if ($email === '') rcOut(400, ['error' => 'Whose routines?']);
$today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
// Missed = marked by the nightly job, or still open from an earlier day.
$mine = "is_routine = 1 AND LOWER(assigned_to) = LOWER(?)"; $missed = "(routine_status = 'missed' OR (routine_status = 'open' AND due_date <> '' AND LEFT(due_date,10) < ?))";
try {
    if ($post) {
        $undo = ($in['action'] ?? '') === 'undo'; if (!$undo && ($in['action'] ?? '') !== 'clear') rcOut(400, ['error' => 'clear or undo']);
        if ($undo) { $q = $pdo->prepare("UPDATE posts SET routine_status = 'missed' WHERE $mine AND routine_status = 'cleared'"); $q->execute([$email]); }
        else { $q = $pdo->prepare("UPDATE posts SET routine_status = 'cleared' WHERE $mine AND $missed"); $q->execute([$email, $today]); }
        $n = $q->rowCount();
        if ($n) { try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'tasks', ?, 'success', ?)")->execute([$undo ? 'Missed routines put back' : 'Missed routines cleared', "$n for $email", (string)($s['email'] ?? 'admin')]); } catch (Throwable $e) {} }
        rcOut(200, ['n' => $n]);
    }
    $q = $pdo->prepare("SELECT COUNT(*) missed, MIN(LEFT(due_date,10)) first, MAX(LEFT(due_date,10)) last FROM posts WHERE $mine AND $missed"); $q->execute([$email, $today]); $r = $q->fetch(PDO::FETCH_ASSOC);
    $q = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE $mine AND routine_status = 'cleared'"); $q->execute([$email]);
    rcOut(200, ['missed' => (int)$r['missed'], 'first' => $r['first'], 'last' => $r['last'], 'cleared' => (int)$q->fetchColumn()]);
} catch (Throwable $e) { error_log('[routine-clear] ' . $e->getMessage()); rcOut(500, ['error' => 'Could not do it. Nothing was changed.']); }
