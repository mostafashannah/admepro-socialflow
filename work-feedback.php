<?php
/**
 * work-feedback.php — why work was sent back, and 1-5 stars for approved work. Points use it from 1 Feb 2027; ratings and commission don't use it yet.
 * api.php adds kind='move' rows: who moved a due date later.
 *   GET  → {rows}                                                              what the points need (app.jsx, calcMemberPoints); who gave a score is never sent
 *   POST {action:"unmove", post_id}                                               the system moved this task to make room for a fix: my last "date moved" doesn't count
 *   POST {action:"back",  post_id, stage, worker, reason:"ours"|"client"|"brief"}   any team member who sends work back
 *   POST {action:"need",  post_id, stage, worker}  → {need}                        may I score this work, and has nobody scored this round yet?
 *   POST {action:"stars", post_id, stage, worker, stars:1..5}                      admin, account team, or the worker's own team leader; never yourself
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
function wfOut(int $c, array $x): void { http_response_code($c); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
$a = authResolve(); $s = $a['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team') wfOut(401, ['error' => 'Sign in first']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    try { $rows = authPdo()->query("SELECT kind, post_id, post_title, stage, LOWER(worker_email) worker, LOWER(am_email) am, reason, stars, created_at, (LOWER(worker_email) = LOWER(by_email)) self, IF(kind = 'move', LOWER(by_email), '') mover FROM work_feedback ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { wfOut(200, ['rows' => null]); }   // table not made yet
    foreach ($rows as &$r) { $r['self'] = (int)$r['self'] === 1; $r['stars'] = $r['stars'] === null ? null : (int)$r['stars']; } unset($r);
    wfOut(200, ['rows' => $rows]);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wfOut(405, ['error' => 'POST only']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: []; $act = (string)($in['action'] ?? '');
if ($act === 'unmove') {
    try { authPdo()->prepare("DELETE FROM work_feedback WHERE kind = 'move' AND post_id = ? AND by_email = ? AND created_at > ? ORDER BY id DESC LIMIT 1")->execute([(string)($in['post_id'] ?? ''), (string)$s['email'], gmdate('Y-m-d H:i:s', time() - 120)]); } catch (Throwable $e) {}
    wfOut(200, ['ok' => true]);
}
$stage = (string)($in['stage'] ?? ''); if (!in_array($stage, ['design', 'content_creation'], true)) wfOut(422, ['error' => 'Unknown stage']);
$pdo = authPdo(); $acct = ['account_manager', 'account_director', 'account_executive'];
$one = function (string $sql, array $v) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($v); return $q->fetch(PDO::FETCH_ASSOC) ?: null; };
try {
    $me = $one("SELECT id, email, role FROM team_members WHERE id = ?", [(string)$s['user_id']]); if (!$me) wfOut(403, ['error' => 'Not a team member']);
    $p = $one("SELECT id, title, client_id, client_name, created_by_email FROM posts WHERE id = ?", [(string)($in['post_id'] ?? '')]); if (!$p) wfOut(404, ['error' => 'Task not found']);
    $w = !empty($in['worker']) ? $one("SELECT id, email, role, team_leader_id FROM team_members WHERE email = ?", [(string)$in['worker']]) : null;
    $same = fn($x, $y) => strcasecmp((string)$x, (string)$y) === 0;
    // The account manager who owns the task: whoever created it, or the client's first account manager.
    $am = ''; $c = $one("SELECT email, role FROM team_members WHERE email = ?", [(string)$p['created_by_email']]);
    if ($c && in_array($c['role'], $acct, true)) $am = $c['email'];
    elseif ($p['client_id']) { $r = $one("SELECT account_manager_id FROM clients WHERE id = ?", [$p['client_id']]); $ids = json_decode((string)($r['account_manager_id'] ?? ''), true); $id = is_array($ids) ? ($ids[0] ?? '') : ($r['account_manager_id'] ?? '');
        if ($id) $am = (string)($one("SELECT email FROM team_members WHERE id = ?", [(string)$id])['email'] ?? ''); }
    $save = function (?string $reason, ?int $stars) use ($pdo, $act, $p, $stage, $w, $am, $me) {
        $pdo->prepare("INSERT INTO work_feedback (created_at, kind, post_id, post_title, client_name, stage, worker_email, am_email, by_email, by_role, reason, stars) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([gmdate('Y-m-d H:i:s'), $act, $p['id'], $p['title'], $p['client_name'], $stage, (string)($w['email'] ?? ''), $am, $me['email'], $me['role'], $reason, $stars]); };
    if ($act === 'back') {
        if (!in_array($in['reason'] ?? '', ['ours', 'client', 'brief'], true)) wfOut(422, ['error' => 'Pick a reason']);
        $save($in['reason'], null); wfOut(200, ['ok' => true]);
    }
    if ($act !== 'need' && $act !== 'stars') wfOut(422, ['error' => 'Unknown action']);
    $may = $w && !$same($w['email'], $me['email']) && ($me['role'] === 'admin' || in_array($me['role'], $acct, true) || (!empty($w['team_leader_id']) && (string)$w['team_leader_id'] === (string)$me['id']));
    // One score per round: scored already, and not sent back since.
    $last = $one("SELECT kind FROM work_feedback WHERE post_id = ? AND stage = ? AND kind <> 'move' ORDER BY id DESC LIMIT 1", [$p['id'], $stage]); $need = $may && ($last['kind'] ?? '') !== 'stars';
    if ($act === 'need') wfOut(200, ['need' => $need]);
    if (!$may) wfOut(403, ['error' => "You can't score this work"]);
    $n = (int)($in['stars'] ?? 0); if ($n < 1 || $n > 5) wfOut(422, ['error' => 'Pick 1 to 5 stars']);
    if ($need) $save(null, $n);
    wfOut(200, ['ok' => true, 'saved' => $need]);
} catch (Throwable $e) { error_log('work-feedback: ' . $e->getMessage()); wfOut(500, ['error' => "Couldn't save"]); }
