<?php
/**
 * attendance-appeal.php — an employee can appeal a day of their attendance; an admin decides.
 *   GET  ?member=<team member id>  → {ready, days:{date:{pl,vac,sal,extra}}, appeals:[…]}   what each day really cost / added (own days, or HR / admin)
 *   GET  ?list=1                   → admin: every waiting appeal + the last decided ones
 *   POST {action:"create", record_id, kind:"time"|"deduction", check_in, check_out, reason}
 *   POST {action:"decide", id, decision:"approve"|"reject", note}                             admin only
 * Approve "time": the record gets the corrected times and that day's charges are taken back and worked out again with the same attendance rules.
 * Approve "deduction": the times stay, that day's deduction is given back.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/role-policy.php';
require_once __DIR__ . '/attendance-rules-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
function aaOut(int $c, array $x): void { http_response_code($c); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
$a = authResolve(); $s = $a['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team') aaOut(401, ['error' => 'Sign in first']);
$pdo = authPdo(); $isAdmin = ($s['role'] ?? '') === 'admin'; $me = (string)$s['user_id'];

const AA_CHARGES = ['late_arrival', 'late_arrival_spillover', 'late_arrival_past_month', 'left_early', 'absent_left_early', 'unapproved_absence', 'stale_absence_refund', 'wfh_over_quota', 'wfh_checkin_rejected', 'appeal_refund'];
const AA_EXTRA = ['extra_time', 'appeal_extra'];

/** What each day cost (pl hours, vac days, sal hours) and added (extra hours), net of what was given back. */
function aaDays(PDO $pdo, string $mid, ?string $date = null, array $skip = []): array {
    $rs = array_values(array_diff(array_merge(AA_CHARGES, AA_EXTRA), $skip));
    $q = $pdo->prepare("SELECT work_date, credit_type, reason, SUM(amount) t FROM leave_credit_events WHERE team_member_id = ? AND work_date IS NOT NULL AND reason IN (" . implode(',', array_fill(0, count($rs), '?')) . ")" . ($date ? " AND work_date = ?" : "") . " GROUP BY work_date, credit_type, reason");
    $q->execute(array_merge([$mid], $rs, $date ? [$date] : [])); $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = substr((string)$r['work_date'], 0, 10); $out[$d] = $out[$d] ?? ['pl' => 0.0, 'vac' => 0.0, 'sal' => 0.0, 'extra' => 0.0]; $t = (float)$r['t'];
        if (in_array($r['reason'], AA_EXTRA, true)) $out[$d]['extra'] += -$t * 8;      // kept as days of vacation used, so extra time is negative there
        elseif ($r['credit_type'] === 'personal_leave_hours') $out[$d]['pl'] += $t;
        elseif ($r['credit_type'] === 'vacation_days') $out[$d]['vac'] += $t;
        elseif ($r['credit_type'] === 'salary_hours') $out[$d]['sal'] += $t;
    }
    foreach ($out as &$x) foreach ($x as &$v) $v = max(0, round($v, 2)); unset($x, $v);
    return $out;
}
function aaText(array $x): string {
    $o = []; if ($x['pl'] > 0) $o[] = ar_hm($x['pl']) . ' Personal Leave'; if ($x['vac'] > 0) { $h = $x['vac'] * 8; $n = round($h * 2) / 2; $o[] = ar_hm(abs($h - $n) <= 0.045 ? $n : $h) . ' vacation'; }   // in hours like the app (1 day = 8h)
    if ($x['sal'] > 0) $o[] = ar_hm($x['sal']) . ' salary';
    return $o ? implode(' + ', $o) : 'no deduction';
}
/** Gives back everything the day was charged; with $extraToo also takes back the extra time (it is worked out again afterwards). */
function aaReverse(PDO $pdo, array $m, string $date, bool $extraToo): void {
    // Corrected times don't touch a WFH charge of that day: only the late / early / absent ones are worked out again.
    $x = aaDays($pdo, $m['id'], $date, $extraToo ? ['wfh_over_quota', 'wfh_checkin_rejected'] : [])[$date] ?? ['pl' => 0, 'vac' => 0, 'sal' => 0, 'extra' => 0];
    if ($x['pl'] > 0) {
        if (substr($date, 0, 7) === (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m'))   // the hours of an earlier month were already reset
            $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) - ? WHERE id = ?")->execute([$x['pl'], $m['id']]);
        ar_log($pdo, $m, 'personal_leave_hours', -$x['pl'], 'appeal_refund', $date);
    }
    if ($x['vac'] > 0) { ar_vac_add($pdo, $m['id'], -$x['vac'], $date); ar_log($pdo, $m, 'vacation_days', -$x['vac'], 'appeal_refund', $date); }
    if ($x['sal'] > 0) {
        $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM sf_salary_deductions WHERE team_member_id = ? AND work_date = ?" . ($extraToo ? " AND reason NOT LIKE 'wfh%'" : '')); $q->execute([$m['id'], $date]); $amt = (float)$q->fetchColumn();
        $pdo->prepare("INSERT INTO sf_salary_deductions (id, team_member_id, work_date, hours, amount, reason) VALUES (UUID(), ?, ?, ?, ?, 'appeal_refund')")->execute([$m['id'], $date, -$x['sal'], -$amt]);
        ar_log($pdo, $m, 'salary_hours', -$x['sal'], 'appeal_refund', $date);
    }
    if ($extraToo && $x['extra'] > 0) { ar_vac_add($pdo, $m['id'], $x['extra'] / 8, $date); ar_log($pdo, $m, 'vacation_days', $x['extra'] / 8, 'appeal_extra', $date); }
}
function aaNotify(PDO $pdo, string $email, string $title, string $msg): void {
    try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'page', ?)")->execute([$email, $title, $msg, str_starts_with($title, 'Attendance appeal from') ? 'users' : 'account']); } catch (Throwable $e) { error_log('[appeal] notify: ' . $e->getMessage()); }
}

$ready = true; try { $pdo->query("SELECT 1 FROM sf_attendance_appeals LIMIT 1"); } catch (Throwable $e) { $ready = false; }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (isset($_GET['list'])) {
        if (!$ready) aaOut(200, ['ready' => false, 'appeals' => []]);
        $rows = $pdo->query("SELECT * FROM sf_attendance_appeals " . "WHERE " . (!empty($_GET['pending']) ? "status = 'pending'" : '1=1') . ($isAdmin ? '' : " AND kind = 'weekend'") . " ORDER BY (status = 'pending') DESC, created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC); $cache = [];
        // Appeals are for the admin; weekend work is for the person's manager (and whoever may approve leave).
        if (!$isAdmin) $rows = array_values(array_filter($rows, fn($r) => rpCanDecideLeave($pdo, $s, $r['team_member_id'])));
        foreach ($rows as &$r) { $r['old_values'] = json_decode((string)$r['old_values'], true) ?: []; $k = $r['team_member_id']; $cache[$k] = $cache[$k] ?? aaDays($pdo, $k); $r['now'] = aaText($cache[$k][$r['work_date']] ?? ['pl' => 0, 'vac' => 0, 'sal' => 0]); } unset($r);
        aaOut(200, ['ready' => true, 'appeals' => $rows]);
    }
    $mid = (string)($_GET['member'] ?? $me);
    if ($mid !== $me && !$isAdmin && !rpHas($pdo, $s, 'hr.edit_team') && !rpHas($pdo, $s, 'hr.upload_attendance') && !rpCanDecideLeave($pdo, $s, $mid)) aaOut(403, ['error' => 'Not allowed']);
    $ap = [];
    if ($ready) { $q = $pdo->prepare("SELECT id, record_id, work_date, kind, check_in, check_out, reason, status, decision_note, result, created_at FROM sf_attendance_appeals WHERE team_member_id = ? ORDER BY created_at DESC LIMIT 200"); $q->execute([$mid]); $ap = $q->fetchAll(PDO::FETCH_ASSOC); }
    aaOut(200, ['ready' => $ready, 'days' => (object)aaDays($pdo, $mid), 'appeals' => $ap]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') aaOut(405, ['error' => 'POST only']);
if (!$ready) aaOut(503, ['error' => 'Appeals are not set up on the server yet.']);
$in = json_decode((string)file_get_contents('php://input'), true) ?: []; $act = (string)($in['action'] ?? '');
$now = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s');

if ($act === 'create') {
    $q = $pdo->prepare("SELECT * FROM attendance_records WHERE id = ? LIMIT 1"); $q->execute([(string)($in['record_id'] ?? '')]); $rec = $q->fetch(PDO::FETCH_ASSOC);
    $m = ar_member($pdo, $me);
    if (!$rec || !$m || !((string)$rec['team_member_id'] === $me || (empty($rec['team_member_id']) && $rec['member_name'] === $m['name']))) aaOut(403, ['error' => 'You can only appeal your own attendance.']);
    $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 1000); if (mb_strlen($reason) < 5) aaOut(422, ['error' => 'Write the reason for your appeal.']);
    $kind = ($in['kind'] ?? '') === 'time' ? 'time' : 'deduction'; $ci = $co = null; $date = substr((string)$rec['work_date'], 0, 10);
    if ($kind === 'time') {
        $ok = fn($t) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$t); $ci = (string)($in['check_in'] ?? ''); $co = (string)($in['check_out'] ?? '') ?: null;
        if (!$ok($ci) || ($co !== null && !$ok($co))) aaOut(422, ['error' => 'Write the correct check-in time (and check-out, if you had one).']);
        if ($co !== null && $co <= $ci) aaOut(422, ['error' => 'The check-out must be after the check-in.']);
        if ($co === null && $date < substr($now, 0, 10)) aaOut(422, ['error' => 'Write the check-out time too.']);
        if ($ci === substr((string)$rec['check_in'], 0, 5) && (string)$co === substr((string)$rec['check_out'], 0, 5)) aaOut(422, ['error' => 'These are the times already saved. Change the one that is wrong.']);
    } elseif (aaText(aaDays($pdo, $me, $date)[$date] ?? ['pl' => 0, 'vac' => 0, 'sal' => 0]) === 'no deduction') aaOut(422, ['error' => 'This day has no deduction. Choose "The time is wrong" instead.']);
    $lk = $pdo->prepare("SELECT GET_LOCK(?, 5)"); $lk->execute(['appeal' . substr(md5((string)$rec['id']), 0, 20)]);
    $q = $pdo->prepare("SELECT COUNT(*) FROM sf_attendance_appeals WHERE record_id = ? AND status = 'pending' AND kind <> 'weekend'"); $q->execute([$rec['id']]);
    if ((int)$q->fetchColumn() > 0) aaOut(409, ['error' => 'You already have an appeal waiting for this day.']);
    $old = ['check_in' => $rec['check_in'], 'check_out' => $rec['check_out'], 'status' => $rec['status'], 'deduction' => aaText(aaDays($pdo, $me, $date)[$date] ?? ['pl' => 0, 'vac' => 0, 'sal' => 0])];
    $pdo->prepare("INSERT INTO sf_attendance_appeals (id, record_id, team_member_id, member_name, work_date, kind, check_in, check_out, old_values, reason, status, created_at) VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)")
        ->execute([$rec['id'], $me, $m['name'], $date, $kind, $ci, $co, json_encode($old, JSON_UNESCAPED_UNICODE), $reason, $now]);
    foreach ($pdo->query("SELECT email FROM team_members WHERE role = 'admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $e) aaNotify($pdo, (string)$e, 'Attendance appeal from ' . $m['name'], "$date: \"" . mb_substr($reason, 0, 250) . '" Open Team → Leave & WFH → Appeals.');
    aaOut(200, ['ok' => true]);
}

if ($act === 'decide') {
    $approve = ($in['decision'] ?? '') === 'approve'; $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500) ?: null;
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM sf_attendance_appeals WHERE id = ? FOR UPDATE"); $q->execute([(string)($in['id'] ?? '')]); $ap = $q->fetch(PDO::FETCH_ASSOC);
        if (!$ap) { $pdo->rollBack(); aaOut(404, ['error' => 'Appeal not found']); }
        if ($ap['status'] !== 'pending') { $pdo->rollBack(); aaOut(409, ['error' => 'This appeal was already ' . $ap['status'] . '.']); }
        if (!$isAdmin && !($ap['kind'] === 'weekend' && rpCanDecideLeave($pdo, $s, $ap['team_member_id']))) { $pdo->rollBack(); aaOut(403, ['error' => $ap['kind'] === 'weekend' ? 'Only their manager can decide on this.' : 'Only an admin can decide on an appeal.']); }
        $m = ar_member($pdo, $ap['team_member_id']); $date = $ap['work_date']; $result = '';
        if ($ap['kind'] === 'weekend') {
            if ($approve && $m) { $w = (strtotime($ap['check_out']) - strtotime($ap['check_in'])) / 60; if ($w > 0) { ar_credit_extra($pdo, $m, $w / 60, $date); $result = ar_hm($w / 60) . ' extra time added to the vacation credit.'; } }
            elseif (!$approve) $result = 'Nothing was added or deducted.';
        } elseif ($approve) {
            $q = $pdo->prepare("SELECT * FROM attendance_records WHERE id = ? FOR UPDATE"); $q->execute([$ap['record_id']]); $rec = $q->fetch(PDO::FETCH_ASSOC);
            if (!$rec || !$m) { $pdo->rollBack(); aaOut(404, ['error' => 'The attendance record no longer exists.']); }
            if ($ap['kind'] === 'time') {
                aaReverse($pdo, $m, $date, true);
                $status = strtolower((string)$rec['status']) === 'wfh' ? 'wfh' : 'present'; $late = 0;
                // People on SocialFlow check-in: the same rules as at check-in / check-out, with the corrected times. The sheet never charges these.
                $rules = []; try { $r0 = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(); $rules = $r0 ? (json_decode($r0, true) ?: []) : []; } catch (Throwable $e) {}
                $onCheckin = false; try { $c0 = $pdo->query("SELECT v FROM sf_attendance_cfg WHERE k = 'members'")->fetchColumn(); $onCheckin = in_array(strtolower((string)$m['email']), array_map('strtolower', json_decode((string)$c0, true) ?: []), true); } catch (Throwable $e) {}
                if ($onCheckin) {
                    $dow = (int)date('w', strtotime($date)); $hol = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : $h, $rules['holidays'] ?? []);
                    $workday = !in_array($dow, array_map('intval', (array)($rules['weekendDays'] ?? [5, 6])), true) && !in_array($date, $hol, true);
                    // Days before the rules started were never charged for anybody: correcting one only adds its extra time.
                    $charged = $date >= AR_RULES_FROM;
                    if ($charged && $workday && ar_late($pdo, $m, $ap['check_in'], $date, (string)($rules['lateThresholdTime'] ?? '11:00'))) $late = 1;
                    if ($ap['check_out'] && $charged) ar_checkout($pdo, $m, $ap['check_in'], $ap['check_out'], $date, $rules);
                    elseif ($ap['check_out']) { $w = ar_extra_minutes($date, (int)((strtotime($ap['check_out']) - strtotime($ap['check_in'])) / 60), $rules); if ($w > 0) ar_credit_extra($pdo, $m, $w / 60, $date); }
                }
                $pdo->prepare("UPDATE attendance_records SET check_in = ?, check_out = ?, status = ?, late_deducted = ?, absence_deducted = 0, note = ? WHERE id = ?")
                    ->execute([$ap['check_in'], $ap['check_out'], $status, $late, mb_substr(trim((string)($rec['note'] ?? '') . ' · Corrected by appeal'), 0, 240), $rec['id']]);
            } else {
                aaReverse($pdo, $m, $date, false);   // the record keeps its "already charged" marks, so nothing charges the day again
                $pdo->prepare("UPDATE attendance_records SET note = ? WHERE id = ?")->execute([mb_substr(trim((string)($rec['note'] ?? '') . ' · Deduction removed by appeal'), 0, 240), $rec['id']]);
            }
            $x = aaDays($pdo, $m['id'], $date)[$date] ?? ['pl' => 0, 'vac' => 0, 'sal' => 0, 'extra' => 0];
            $result = 'Now: ' . aaText($x) . (($x['extra'] ?? 0) > 0 ? ', ' . ar_hm($x['extra']) . ' extra time' : '') . '.';
        }
        $pdo->prepare("UPDATE sf_attendance_appeals SET status = ?, decided_by = ?, decision_note = ?, result = ?, decided_at = ? WHERE id = ?")->execute([$approve ? 'approved' : 'rejected', $s['email'], $note, $result ?: null, $now, $ap['id']]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[appeal] ' . $e->getMessage()); aaOut(500, ['error' => 'The appeal could not be decided. Nothing was changed.']); }
    if (!empty($m['email'])) aaNotify($pdo, $m['email'], ($ap['kind'] === 'weekend' ? 'Your work on a day off was ' : 'Your attendance appeal was ') . ($approve ? 'approved' : 'rejected'), "$date. " . trim($result . ' ' . (string)$note));
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'hr', ?, 'success', ?)")->execute([($ap['kind'] === 'weekend' ? 'Work on a day off ' : 'Attendance appeal ') . ($approve ? 'approved' : 'rejected'), "{$ap['member_name']} — $date. $result", $s['email']]); } catch (Throwable $e) {}
    // A salary refund only reaches a payroll that is still waiting.
    $paid = false; if ($approve && $ap['kind'] !== 'weekend') { try { $q = $pdo->prepare("SELECT COUNT(*) FROM payroll_runs WHERE team_member_id = ? AND salary_month = ? AND status = 'approved'"); $q->execute([$ap['team_member_id'], substr($date, 0, 7)]); $paid = (int)$q->fetchColumn() > 0 && str_contains((string)(json_decode((string)$ap['old_values'], true)['deduction'] ?? ''), 'salary'); } catch (Throwable $e) {} }
    $q = $pdo->prepare("SELECT * FROM attendance_records WHERE id = ?"); $q->execute([$ap['record_id']]);
    aaOut(200, ['ok' => true, 'result' => $result, 'record' => $q->fetch(PDO::FETCH_ASSOC) ?: null, 'warning' => $paid ? 'The salary of that month was already approved: return the difference by hand.' : null]);
}
aaOut(400, ['error' => 'Unknown action']);
