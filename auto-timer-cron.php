<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * auto-timer-cron.php — starts each person's task timer by itself when the task's timeline slot begins,
 * and pauses it when the slot ends (or the task moves on). Nobody has to press Start or even have the app open.
 * Task-based: one queue per person (overdue → due today → no due time). A timer runs until the task leaves their phase,
 * then the next task starts. Auto timers stop at 19:00, any timer at 23:00.
 * People who use SocialFlow check-in: nothing starts before they check in that day; their first task starts as soon as they do
 * (also before the timeline day begins). Everyone else (attendance from the sheet, exempt) starts at the timeline day start.
 * Never starts a second timer for someone who already has one running, and never restarts a task they already
 * started/paused today. Run every minute:
 *   * * * * * /usr/bin/php /var/www/socialflow/auto-timer-cron.php >> /var/www/socialflow/auto-timer-cron.log 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);

$OWNED = ['content_creator' => 'content_creation', 'graphic_designer' => 'design', 'senior_graphic_designer' => 'design', 'video_editor' => 'design', 'senior_video_editor' => 'design'];
require_once __DIR__ . '/work-settings-lib.php'; $WH = sf_work_hours($pdo);
$WORK_START = $WH['day_start']; $WORK_END = $WH['day_end'];   // Settings → Working hours
$TL = sf_timeline_rules($pdo);   // Timeline settings (button on the timeline page)

$now = new DateTime('now', new DateTimeZone('Africa/Cairo'));
$today = $now->format('Y-m-d');
$nowMins = (int)$now->format('H') * 60 + (int)$now->format('i');
$utcNow = gmdate('Y-m-d H:i:s');
$utcDate = gmdate('Y-m-d');

$members = []; $allMembers = [];
// Nobody gets an automatic timer on a day they're off: company weekend / holiday, a part-time member's day off,
// or an approved vacation / company day off covering today.
$__rules = []; try { $__r = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(); $__rules = $__r ? (json_decode($__r, true) ?: []) : []; } catch (Throwable $e) {}
$__dowJs = (int)$now->format('w');
$__companyOff = in_array($__dowJs, array_map('intval', (array)($__rules['weekendDays'] ?? [5, 6])), true)
    || in_array($today, array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : $h, $__rules['holidays'] ?? []), true);
$__onLeave = [];
try { $__lq = $pdo->prepare("SELECT r.team_member_id, r.is_company_wide FROM leave_requests r WHERE r.status = 'approved' AND r.type <> 'wfh' AND r.type <> 'personal_leave' AND r.start_date <= ? AND COALESCE(r.end_date, r.start_date) >= ?");
      $__lq->execute([$today, $today]); foreach ($__lq->fetchAll(PDO::FETCH_ASSOC) as $__l) { if (!empty($__l['is_company_wide'])) $__companyOff = true; else $__onLeave[$__l['team_member_id']] = 1; } } catch (Throwable $e) {}
foreach ($pdo->query("SELECT id, email, name, role, employment_type, work_days FROM team_members WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $m) {
    if ($__companyOff || isset($__onLeave[$m['id']])) continue;   // off today: not even routine timers
    if (($m['employment_type'] ?? '') === 'part_time') { $__wd = json_decode((string)($m['work_days'] ?? ''), true); if (is_array($__wd) && $__wd && !in_array($__dowJs, array_map('intval', $__wd), true)) continue; }
    $allMembers[strtolower($m['email'])] = $m;
    if (isset($OWNED[$m['role']])) $members[strtolower($m['email'])] = $m;
}

// Check-in rule. $needsCheckin: emails on the SocialFlow check-in list. $checkedIn: those who have checked in today.
// If the list cannot be read, nobody is held back (timers work as before).
$ACCT = ['account_manager', 'account_director', 'account_executive'];   // on shared work only during Brief, or for their own step (same as the timeline)
$needsCheckin = []; $checkedIn = [];
try {
    foreach ((json_decode((string)$pdo->query("SELECT v FROM sf_attendance_cfg WHERE k = 'members'")->fetchColumn(), true) ?: []) as $__e) $needsCheckin[strtolower(trim((string)$__e))] = 1;
    if ($needsCheckin) {
        $__cq = $pdo->prepare("SELECT team_member_id FROM attendance_records WHERE work_date = ? AND check_in IS NOT NULL AND status NOT IN ('leave','absent')");
        $__cq->execute([$today]); $__in = array_flip(array_filter($__cq->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($allMembers as $__e => $__m) if (isset($__in[$__m['id']])) $checkedIn[$__e] = 1;
    }
} catch (Throwable $e) { $needsCheckin = []; error_log('[auto-timer-cron] check-in list: ' . $e->getMessage()); }
$waiting = fn(string $email) => isset($needsCheckin[strtolower($email)]) && !isset($checkedIn[strtolower($email)]);

// Today's tasks per owner, laid out exactly like the Timeline: highest priority first, each anchored at
// (due_time - estimate), and a task that collides with one already placed is pushed to start right after it.
// Task-based tracking: each person works through ONE queue — overdue work first, then tasks due today by due time,
// then tasks with no due time by priority. Their timer runs on the task they are on until it leaves their phase
// (moved to review / done), they pause it or start another task by hand, or the working day ends — then the next
// task in their queue starts by itself. One timer per person, never overlapping.
$AUTO_END = $WH['office_end'];   // auto timers stop at 19:00 (end of the office day); a timer started by hand stops at 23:00
$todayPosts = $pdo->prepare("SELECT id, title, client_name, project_id, stage, priority, scheduled_date, is_routine, routine_status, assigned_to, design_assigned_to, content_assigned_to, due_date, due_time, estimated_minutes, leader_review_status, assigned_to_extra, coworker_since, task_steps
    FROM posts WHERE (is_plan_parent IS NULL OR is_plan_parent = 0)
      AND (leader_review_status IS NULL OR leader_review_status <> 'pending')
      AND ( (is_routine = 1 AND routine_status = 'open' AND LEFT(due_date,10) = ?)
         OR ((is_routine IS NULL OR is_routine = 0) AND stage IN ('design','content_creation')
             AND (due_date IS NULL OR due_date = '' OR LEFT(due_date,10) <= ?)) )");
$todayPosts->execute([$today, $today]);

$doneKeys = [];   // "email|post" — this person finished their part of a shared task
$prio = ['urgent' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];
$byOwner = []; $ownerOf = [];
foreach ($todayPosts->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $cs0 = json_decode((string)($p['coworker_since'] ?? ''), true) ?: [];
    $done0 = $cs0['_done'] ?? [];
    $stp = json_decode((string)($p['task_steps'] ?? ''), true);
    if (empty($p['is_routine']) && is_array($stp) && $stp) continue;   // task flow: timed per step below
    $hasTime = preg_match('/^(\d{1,2}):(\d{2})/', (string)$p['due_time'], $mm);
    if (!empty($p['is_routine'])) {
        if (!$hasTime) continue;                                   // routine tasks keep their fixed time
        $m = $allMembers[strtolower((string)$p['assigned_to'])] ?? null; if (!$m) continue;
    } else {
        $owner = $p['stage'] === 'design' ? ($p['design_assigned_to'] ?: $p['assigned_to']) : ($p['content_assigned_to'] ?: $p['assigned_to']);
        $m = $members[strtolower((string)$owner)] ?? null;
        if (!$m || $OWNED[$m['role']] !== $p['stage']) continue;
        if (!empty($done0[$owner]) && !in_array((string)($p['assigned_to_extra'] ?? ''), ['', '[]'], true)) { $doneKeys[strtolower($owner) . '|' . $p['id']] = 1; continue; }   // finished their part of a shared task
    }
    $due = $hasTime ? (int)$mm[1] * 60 + (int)$mm[2] : null;
    $overdue = !empty($p['due_date']) && substr($p['due_date'], 0, 10) < $today;
    // queue order: overdue → due today (by time) → no due time (by priority)
    $p['_rank'] = [$overdue ? 0 : ($due !== null ? 1 : 2), $overdue ? 0 : ($due ?? 0), -($prio[$p['priority']] ?? 1)];
    $p['_due'] = $due ?? $AUTO_END;
    $p['_est'] = (int)($cs0['_fix'] ?? 0) ?: ((int)$p['estimated_minutes'] > 0 ? (int)$p['estimated_minutes'] : 60);   // _fix: length of a sent-back round
    $p['_member'] = $m;
    $byOwner[strtolower($m['email'])][] = $p;
    $ownerOf[$p['id']] = strtolower($m['email']);
}
// Coworkers: a shared task also runs on each coworker's clock, from when they joined (or the task's start) to its due time.
$cowStmt = $pdo->prepare("SELECT id, title, project_id, stage, due_date, due_time, estimated_minutes, assigned_to, assigned_to_extra, coworker_since FROM posts
    WHERE (is_routine IS NULL OR is_routine = 0) AND (is_plan_parent IS NULL OR is_plan_parent = 0) AND stage IN ('planning','content_creation','design')
      AND (leader_review_status IS NULL OR leader_review_status <> 'pending') AND assigned_to_extra IS NOT NULL AND assigned_to_extra <> '[]' AND (task_steps IS NULL OR task_steps = '[]') AND due_date <> '' AND LEFT(due_date,10) <= ?");
$cowStmt->execute([$today]);
$cowWin = []; // "email|post" => [start, end]
foreach ($cowStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $extra = json_decode((string)$p['assigned_to_extra'], true) ?: [];
    $since = json_decode((string)$p['coworker_since'], true) ?: [];
    $est = (int)$p['estimated_minutes'] > 0 ? (int)$p['estimated_minutes'] : 60;
    $end = preg_match('/^(\d{1,2}):(\d{2})/', (string)$p['due_time'], $mm) ? (int)$mm[1] * 60 + (int)$mm[2] : $AUTO_END;
    $start = max($WORK_START, $end - $est);
    foreach ($extra as $em) {
        $m = $allMembers[strtolower((string)$em)] ?? null; if (!$m || strtolower($em) === strtolower((string)$p['assigned_to'])) continue;
        if (in_array($m['role'], $ACCT, true) && $p['stage'] !== 'planning') continue;
        if (!empty($since['_done'][$em])) { $doneKeys[strtolower($em) . '|' . $p['id']] = 1; continue; }
        $late = substr((string)$p['due_date'], 0, 10) < $today;   // not finished on its day: carried over, any time today
        if ($late) { $p['_member'] = $m; $p['_est'] = $est; $p['_due'] = $AUTO_END; $p['_rank'] = [0, 0, 0]; unset($p['_cow']); $p['priority'] = 'high'; $p['is_routine'] = 0;
            $byOwner[strtolower($m['email'])][] = $p; $ownerOf[$p['id']] = $ownerOf[$p['id']] ?? strtolower($m['email']); continue; }
        $st = $start;
        if (!empty($since[$em])) { $j = new DateTime($since[$em]); $j->setTimezone(new DateTimeZone('Africa/Cairo')); if ($j->format('Y-m-d') === $today) $st = max($start, (int)$j->format('H') * 60 + (int)$j->format('i')); }
        if ($st >= $end) continue;
        $p['_member'] = $m; $p['_est'] = $end - $st; $p['_due'] = $end; $p['_rank'] = [0, $st, 0]; $p['_cow'] = [$st, $end]; $p['priority'] = 'high'; $p['is_routine'] = 0;
        $byOwner[strtolower($m['email'])][] = $p;
        $cowWin[strtolower($m['email']) . '|' . $p['id']] = [$st, $end];
        $ownerOf[$p['id']] = $ownerOf[$p['id']] ?? strtolower($m['email']);
    }
}
// Task flow steps: each person's clock runs only inside their own step window, until they submit their part.
$stepStmt = $pdo->prepare("SELECT id, title, project_id, stage, due_date, due_time, task_steps FROM posts
    WHERE task_steps IS NOT NULL AND task_steps <> '[]' AND stage IN ('planning','content_creation','design')
      AND (leader_review_status IS NULL OR leader_review_status <> 'pending') AND due_date <> '' AND LEFT(due_date,10) <= ?");
$stepStmt->execute([$today]);
foreach ($stepStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $all = json_decode((string)$p['task_steps'], true) ?: []; $late = substr((string)$p['due_date'], 0, 10) < $today;
    // Submitted all their steps: their timer on this task stops.
    foreach ($all as $stp) if (!array_filter($all, fn($x) => strtolower((string)($x['email'] ?? '')) === strtolower((string)($stp['email'] ?? '')) && ($x['status'] ?? '') !== 'submitted')) $doneKeys[strtolower((string)($stp['email'] ?? '')) . '|' . $p['id']] = 1;
    foreach ($all as $stp) {
        if (($stp['status'] ?? '') === 'submitted') continue;
        // A step waits for every step with a lower number; if the last of them came in after its start, it runs the same length from then.
        $wait = false; $from = 0;
        foreach ($all as $b4) if ((int)($b4['n'] ?? 1) < (int)($stp['n'] ?? 1)) {
            if (($b4['status'] ?? '') !== 'submitted') { $wait = true; break; }
            if (!empty($b4['submitted_at'])) { $j = new DateTime($b4['submitted_at']); $j->setTimezone(new DateTimeZone('Africa/Cairo')); if ($j->format('Y-m-d') === $today) $from = max($from, (int)$j->format('H') * 60 + (int)$j->format('i')); }
        }
        if ($wait) continue;
        $m = $allMembers[strtolower((string)($stp['email'] ?? ''))] ?? null; if (!$m) continue;
        if (!preg_match('/^(\d{1,2}):(\d{2})/', (string)($stp['from'] ?? ''), $a) || !preg_match('/^(\d{1,2}):(\d{2})/', (string)($stp['to'] ?? ''), $b)) continue;
        $st = (int)$a[1] * 60 + (int)$a[2]; $en = (int)$b[1] * 60 + (int)$b[2]; if ($en <= $st) continue;
        if ($late) { $q = $p; $q['_member'] = $m; $q['_est'] = $en - $st; $q['_due'] = $AUTO_END; $q['_rank'] = [0, 0, 0]; $q['priority'] = 'high'; $q['is_routine'] = 0; $q['estimated_minutes'] = $en - $st;
            $byOwner[strtolower($m['email'])][] = $q; $ownerOf[$p['id']] = $ownerOf[$p['id']] ?? strtolower($m['email']); continue; }
        if ($from > $st) { $en += $from - $st; $st = $from; }
        $have = $cowWin[strtolower($m['email']) . '|' . $p['id']] ?? null; if ($have && $nowMins < $have[1]) continue;   // two steps for one person: one window at a time
        $q = $p; $q['_member'] = $m; $q['_est'] = $en - $st; $q['_due'] = $en; $q['_rank'] = [0, $st, 0]; $q['_cow'] = [$st, $en]; $q['priority'] = 'high'; $q['is_routine'] = 0; $q['estimated_minutes'] = $en - $st;
        $byOwner[strtolower($m['email'])][] = $q;
        $cowWin[strtolower($m['email']) . '|' . $p['id']] = [$st, $en];
        $ownerOf[$p['id']] = $ownerOf[$p['id']] ?? strtolower($m['email']);
    }
}
// Planned slots, back to back (used for the alerts and the debug view).
$placed = [];
foreach ($byOwner as $k => $list) {
    usort($list, fn($a, $b) => $a['_rank'] <=> $b['_rank']);
    $byOwner[$k] = $list; $cursor = $WORK_START;
    foreach ($list as $p) { $placed[$p['id']] = ['start' => $cursor, 'end' => $cursor + $p['_est'], 'member' => $p['_member'], 'post' => $p]; $cursor += $p['_est']; }
}

$debug = in_array('debug', $argv ?? [], true);
$dbg = function ($m) use ($debug) { if ($debug) echo "  · $m\n"; };
$dbg('members timed: ' . count($members) . ' | now ' . $now->format('Y-m-d H:i') . " (mins $nowMins) | utc date $utcDate");
$started = 0; $paused = 0;
$pauseRow = function (array $e) use ($pdo, $utcNow, &$paused) {
    $st = strtotime(str_replace('T', ' ', rtrim((string)$e['started_at'], 'Z')) . ' UTC');
    $total = (float)$e['total_seconds'] + ($st ? max(0, time() - $st) : 0);
    $pdo->prepare("UPDATE time_entries SET status = 'paused', paused_at = ?, total_seconds = ? WHERE id = ?")->execute([$utcNow, $total, $e['id']]);
    $paused++;
};

// 1) Stop timers that should not run any more.
foreach ($pdo->query("SELECT * FROM time_entries WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $e) {
    $auto = (int)$e['auto_started'] === 1;
    if ($nowMins >= $WORK_END) { $pauseRow($e); continue; }                                   // nothing runs past 23:00
    if ($auto && $nowMins >= $AUTO_END) { $pauseRow($e); continue; }                         // auto timers end with the office day
    if ($auto && $waiting((string)$e['user_email'])) { $pauseRow($e); continue; }            // not checked in today: no automatic timer
    if ($auto && !isset($ownerOf[$e['post_id']])) { $pauseRow($e); continue; }               // task left their phase / on hold / not theirs any more
    if (isset($doneKeys[strtolower((string)$e['user_email']) . '|' . $e['post_id']])) { $pauseRow($e); continue; }   // done with their part (even a timer started by hand)
    $cw = $cowWin[strtolower((string)$e['user_email']) . '|' . $e['post_id']] ?? null;
    if ($auto && $cw && $nowMins >= $cw[1]) { $pauseRow($e); continue; }                     // coworker's part ends at the task's due time
    if (!($cw && $nowMins >= $cw[0] && $nowMins < $cw[1])) foreach ($cowWin as $k => [$a0, $b0]) { [$em0, $pid0] = explode('|', $k, 2);
        if ($auto && $em0 === strtolower((string)$e['user_email']) && $pid0 !== $e['post_id'] && $nowMins >= $a0 && $nowMins < $b0) { $pauseRow($e); continue 2; } } // their shared-task window is open: switch to it
}

// 2) Anyone with no running timer gets the next task in their queue: from their check-in, or from the timeline day start if they don't use check-in.
$hasActive = $pdo->prepare("SELECT 1 FROM time_entries WHERE user_email = ? AND status = 'active' LIMIT 1");
$lastEntry = $pdo->prepare("SELECT id, status, auto_started FROM time_entries WHERE user_email = ? AND post_id = ? AND date = ? ORDER BY created_at DESC LIMIT 1");
$ins = $pdo->prepare("INSERT INTO time_entries (id, post_id, post_title, user_email, user_name, started_at, date, status, total_seconds, project_id, auto_started) VALUES (UUID(), ?, ?, ?, ?, ?, ?, 'active', 0, ?, 1)");
if ($TL['auto_timer'] && $nowMins < $AUTO_END) {
    foreach ($byOwner as $email => $list) {
        $m = $list[0]['_member'];
        if ($waiting($email)) { $dbg("{$m['name']}: waiting for check-in"); continue; }
        if (!isset($needsCheckin[$email]) && $nowMins < $WORK_START) continue;
        $hasActive->execute([$m['email']]); if ($hasActive->fetchColumn()) { $dbg("{$m['name']}: timer already running"); continue; }
        foreach ($list as $p) {
            // a routine task only starts at its own time
            if (!empty($p['is_routine']) && $nowMins < $p['_due'] - $p['_est']) continue;
            if (!empty($p['_cow']) && ($nowMins < $p['_cow'][0] || $nowMins >= $p['_cow'][1])) continue;   // shared task: only inside their window
            $lastEntry->execute([$m['email'], $p['id'], $utcDate]); $ex = $lastEntry->fetch(PDO::FETCH_ASSOC);
            if ($ex && (int)$ex['auto_started'] !== 1) continue;   // they paused this one by hand today — respect that, go to the next
            if ($ex) $pdo->prepare("UPDATE time_entries SET status = 'active', started_at = ? WHERE id = ?")->execute([$utcNow, $ex['id']]);
            else $ins->execute([$p['id'], $p['title'], $m['email'], $m['name'], $utcNow, $utcDate, $p['project_id'] ?: '']);
            $started++; $dbg("{$m['name']}: started {$p['title']}");
            break;
        }
    }
}

// 3) Email alerts to the task owner: (a) when their slot starts, (b) 5 minutes before the due time — deliver and close it to protect their score.
// Each alert goes out once per task per day (task_alert_log). Respects notification preferences.
function alertPrefsAllow(PDO $pdo, string $email): bool {
    $st = $pdo->prepare("SELECT all_disabled, mentions_only, task_due_soon FROM notification_prefs WHERE user_email = ? LIMIT 1");
    $st->execute([$email]); $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return true;
    if ((string)$r['all_disabled'] === '1' || (string)$r['mentions_only'] === '1') return false;
    return $r['task_due_soon'] === null || (string)$r['task_due_soon'] !== '0';
}
function alertEmailHtml(string $name, string $headline, string $lead, string $title, array $rows, string $tipColor): string {
    $trs = '';
    foreach ($rows as [$l, $v]) $trs .= '<tr><td style="padding:9px 14px;font-size:12px;color:#6b7280;font-weight:600">' . $l . '</td><td style="padding:9px 14px;font-size:13px;font-weight:700;color:#111827;text-align:right">' . htmlspecialchars($v) . '</td></tr>';
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"/></head><body style="margin:0;background:#f4f4f5;font-family:-apple-system,Segoe UI,sans-serif"><table width="100%" cellpadding="0" cellspacing="0" style="padding:32px 16px"><tr><td align="center"><table width="100%" style="max-width:520px;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb"><tr><td style="background:#d90b2c;padding:22px;text-align:center;color:#fff;font-size:20px;font-weight:800">SocialFlow</td></tr><tr><td style="padding:28px">'
        . '<h2 style="margin:0 0 8px;font-size:20px;color:#111827">' . $headline . '</h2>'
        . '<p style="margin:0 0 14px;font-size:14px;line-height:1.6;color:#4b5563">Hi <strong>' . htmlspecialchars($name) . '</strong>, ' . $lead . '</p>'
        . '<div style="background:#f9fafb;border-left:4px solid ' . $tipColor . ';padding:12px 16px;border-radius:0 10px 10px 0;margin:12px 0"><p style="margin:0;font-size:15px;font-weight:800;color:#111827">' . htmlspecialchars($title) . '</p></div>'
        . '<table width="100%" style="border:1px solid #e5e7eb;border-radius:10px;margin:14px 0">' . $trs . '</table>'
        . '<div style="text-align:center;margin:20px 0 4px"><a href="https://socialflow.admepro.com" style="display:inline-block;background:#d90b2c;color:#fff;text-decoration:none;padding:12px 28px;border-radius:10px;font-weight:700;font-size:14px">Open my timeline</a></div>'
        . '</td></tr></table></td></tr></table></body></html>';
}
function alertSend(string $to, string $subject, string $html): bool {
    if (!(defined('TEAM_NOTIFICATION_EMAILS') && TEAM_NOTIFICATION_EMAILS)) return false; // team notification emails are off (WhatsApp / in-app instead)
    $ch = curl_init("https://api.resend.com/emails");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => json_encode(["from" => "SocialFlow <noreply@admepro.com>", "to" => [$to], "subject" => $subject, "html" => $html]),
        CURLOPT_HTTPHEADER => ["Authorization: Bearer " . RESEND_API_KEY, "Content-Type: application/json"]]);
    curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $code >= 200 && $code < 300;
}
$fmt = fn(int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
$sentAlerts = 0;
try {
    $claim = $pdo->prepare("INSERT IGNORE INTO task_alert_log (id, post_id, user_email, kind, alert_date) VALUES (UUID(), ?, ?, ?, ?)");
    foreach ($placed as $pid => $slot) {
        $p = $slot['post']; $m = $slot['member'];
        $dueMins = (int)$p['_due'];
        $kinds = [];
        if ($nowMins >= $slot['start'] && $nowMins < $slot['end']) { if (!$waiting($m['email'])) $kinds[] = 'start'; }   // "your timer is running" is only true after check-in
        if (!empty($p['due_time']) && $nowMins >= $dueMins - 5 && $nowMins < $dueMins) $kinds[] = 'due5';
        foreach ($kinds as $kind) {
            if (!alertPrefsAllow($pdo, $m['email'])) continue;
            $claim->execute([$pid, $m['email'], $kind, $today]);
            if ($claim->rowCount() === 0) continue; // already sent today
            $rows = [['Client', $p['client_name'] ?? '—'], ['Your slot', $fmt($slot['start']) . ' – ' . $fmt($slot['end'])], ['Due time', $fmt($dueMins)]];
            if ($kind === 'start') {
                $ok = alertSend($m['email'], '[SocialFlow] Your task starts now: ' . $p['title'],
                    alertEmailHtml($m['name'], 'Your task is starting now', 'your scheduled task has started. Your timer is running — focus on it and deliver by the due time.', $p['title'], $rows, '#16a34a'));
            } else {
                $ok = alertSend($m['email'], '[SocialFlow] 5 minutes left: ' . $p['title'],
                    alertEmailHtml($m['name'], '⏰ 5 minutes left', !empty($p['is_routine']) ? 'this routine task is due in 5 minutes. Tick the last points and close it with your end note now — closing it on time improves your score.' : 'this task is due in 5 minutes. Deliver it and move it to the next stage now — closing it on time improves your score.', $p['title'], $rows, '#f59e0b'));
            }
            if ($ok) $sentAlerts++;
            $dbg("alert $kind -> {$m['email']} ({$p['title']}): " . ($ok ? 'sent' : 'FAILED'));
        }
    }
} catch (Throwable $e) { error_log('[auto-timer-cron] alerts: ' . $e->getMessage()); $dbg('alerts error: ' . $e->getMessage()); }
// 4) Team-leader approvals waiting too long: the leader is reminded, later the account manager is told (in the app, once each; standard 1 and 2 working hours, Timeline settings).
//    Only working time counts (timeline day start to the end of the office day, no weekend / holiday).
try {
    if (!$__companyOff && $nowMins >= $WORK_START && $nowMins < $AUTO_END) {
        $tz = new DateTimeZone('Africa/Cairo'); $weekend = array_map(fn($d) => (int)$d % 7, (array)($__rules['weekendDays'] ?? [5, 6]));
        $hol = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : $h, $__rules['holidays'] ?? []);
        $worked = function (string $utc) use ($now, $tz, $WORK_START, $AUTO_END, $weekend, $hol): int {
            $a = new DateTime($utc, new DateTimeZone('UTC')); $a->setTimezone($tz); $mins = 0; $day = (clone $a)->setTime(0, 0);
            for ($i = 0; $i < 60 && $day <= $now; $i++, $day->modify('+1 day')) {
                if (in_array((int)$day->format('w'), $weekend, true) || in_array($day->format('Y-m-d'), $hol, true)) continue;
                $from = $day->format('Y-m-d') === $a->format('Y-m-d') ? (int)$a->format('H') * 60 + (int)$a->format('i') : 0;
                $to = $day->format('Y-m-d') === $now->format('Y-m-d') ? (int)$now->format('H') * 60 + (int)$now->format('i') : 1440;
                $mins += max(0, min($to, $AUTO_END) - max($from, $WORK_START));
            }
            return $mins;
        };
        $names = []; $roles = []; $ids = [];
        foreach ($pdo->query("SELECT id, email, name, role FROM team_members WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $m) { $names[$m['email']] = $m['name']; $roles[$m['email']] = $m['role']; $ids[$m['id']] = $m['email']; }
        $mark = $pdo->prepare("INSERT IGNORE INTO task_alert_log (id, post_id, user_email, kind, alert_date) VALUES (UUID(), ?, ?, ?, ?)");
        $note = $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'post', ?)");
        foreach ($pdo->query("SELECT id, title, client_id, created_by_email, leader_reviewer, leader_review_at FROM posts WHERE leader_review_status = 'pending' AND leader_reviewer <> '' AND leader_review_at IS NOT NULL AND stage IN ('design','content_creation')")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $at = substr(str_replace('T', ' ', rtrim((string)$p['leader_review_at'], 'Z')), 0, 19); $w = $worked($at); if ($w < $TL['remind_lead'] || !isset($names[$p['leader_reviewer']])) continue;
            $sentDay = substr($at, 0, 10); $tag = substr(md5($at), 0, 6);   // one reminder per time it was sent
            $mark->execute([$p['id'], $p['leader_reviewer'], 'lead1' . $tag, $sentDay]);
            if ($mark->rowCount()) $note->execute([$p['leader_reviewer'], 'Waiting for your approval', '"' . $p['title'] . '" has been waiting for ' . intdiv($w, 60) . 'h ' . ($w % 60) . 'm.', $p['id']]);
            if ($w < $TL['remind_am']) continue;
            $acct = ['account_manager', 'account_director', 'account_executive']; $am = in_array($roles[$p['created_by_email'] ?? ''] ?? '', $acct, true) ? $p['created_by_email'] : null;
            if (!$am && $p['client_id']) { $q = $pdo->prepare('SELECT account_manager_id FROM clients WHERE id = ?'); $q->execute([$p['client_id']]); $v = (string)$q->fetchColumn(); $l = json_decode($v, true); foreach (is_array($l) ? $l : [$v] as $x) if (isset($ids[$x])) { $am = $ids[$x]; break; } }
            if (!$am) continue;
            $mark->execute([$p['id'], $am, 'lead2' . $tag, $sentDay]);
            if ($mark->rowCount()) $note->execute([$am, 'Approval is taking long', '"' . $p['title'] . '" has been waiting for ' . $names[$p['leader_reviewer']] . '\'s approval for ' . intdiv($w, 60) . 'h ' . ($w % 60) . 'm.', $p['id']]);
        }
    }
} catch (Throwable $e) { error_log('[auto-timer-cron] approvals: ' . $e->getMessage()); $dbg('approvals error: ' . $e->getMessage()); }
echo json_encode(['started' => $started, 'paused' => $paused, 'alerts' => $sentAlerts, 'at' => $now->format('H:i')]) . "\n";
