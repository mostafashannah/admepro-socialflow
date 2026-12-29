<?php
// SocialFlow check-in. Only RECORDS attendance (check_in / check_out / status present|wfh) into attendance_records,
// exactly like the sheet import does — all attendance rules (late, deductions, weekends, credits) stay untouched.
//   GET                          → my status today (enabled? checked in? at office? ask "still there?")
//   POST {action:"checkin", mode:"office"|"wfh"|"outside", note, lat, lng}
//   POST {action:"seen"}         → I'm active in the app (last seen)
//   POST {action:"still"}        → "Yes, still working" (asked again in 15 min)
//   POST {action:"checkout"}
//   POST {action:"anchor", key}  → the office computer reports its IP (learns the changing provider IP)
//   POST {action:"register_anchor"} (admin) → returns a key for this computer
//   POST {action:"set_cfg", ...}  (admin) → fixed IPs, office location, members
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/attendance-rules-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || ($a['session']['user_type'] ?? '') !== 'team') { http_response_code(401); echo '{"error":"auth"}'; exit; }
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tz = new DateTimeZone('Africa/Cairo'); $now = new DateTime('now', $tz); $today = $now->format('Y-m-d'); $hm = $now->format('H:i');
$role = $a['session']['role'] ?? ''; $email = strtolower((string)($a['session']['email'] ?? ''));
function out($x) { echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function cfg(PDO $pdo, $k, $def = null) { try { $s = $pdo->prepare("SELECT v FROM sf_attendance_cfg WHERE k = ?"); $s->execute([$k]); $v = $s->fetchColumn(); return $v === false ? $def : $v; } catch (Throwable $e) { return $def; } }
function setcfg(PDO $pdo, $k, $v) { $pdo->prepare("INSERT INTO sf_attendance_cfg (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$k, $v]); }
$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
$ip = trim(explode(',', $ip)[0]);
$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$act = $in['action'] ?? 'status';
// Office computer by ACCOUNT: whenever the set account (e.g. Eyad on the office iMac) uses SocialFlow from a Mac desktop
// browser, its current IP is learned as the office IP — so a provider/network change is picked up automatically.
// Set with: INSERT INTO sf_attendance_cfg (k,v) VALUES ('anchor_email','<email>') ON DUPLICATE KEY UPDATE v=VALUES(v)
try {
    $__ae = strtolower(trim((string)cfg($pdo, 'anchor_email', '')));
    $__ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($__ae !== '' && $__ae === $email && $ip !== '' && stripos($__ua, 'Macintosh') !== false && !preg_match('/iPhone|iPad|Mobile/i', $__ua)) {
        $pdo->prepare("INSERT INTO sf_office_ips (ip, source) VALUES (?, 'anchor') ON DUPLICATE KEY UPDATE last_seen = CURRENT_TIMESTAMP")->execute([$ip]);
    }
} catch (Throwable $e) {}

// ── office computer (Eyad's iMac) and admin settings ──
if ($act === 'anchor') {
    $key = (string)($in['key'] ?? ''); $h = cfg($pdo, 'anchor_key_hash', '');
    if (!$h || !hash_equals($h, hash('sha256', $key))) out(['error' => 'not the office computer']);
    $pdo->prepare("INSERT INTO sf_office_ips (ip, source) VALUES (?, 'anchor') ON DUPLICATE KEY UPDATE last_seen = CURRENT_TIMESTAMP")->execute([$ip]);
    out(['ok' => true, 'ip' => $ip]);
}
if ($act === 'register_anchor' || $act === 'set_cfg' || $act === 'cfg') {
    if ($role !== 'admin') out(['error' => 'admin only']);
    if ($act === 'register_anchor') {
        $key = bin2hex(random_bytes(24)); setcfg($pdo, 'anchor_key_hash', hash('sha256', $key));
        if (!empty($in['link'])) out(['ok' => true, 'key' => $key]);   // link for another computer: don't record the admin's own IP
        $pdo->prepare("INSERT INTO sf_office_ips (ip, source) VALUES (?, 'anchor') ON DUPLICATE KEY UPDATE last_seen = CURRENT_TIMESTAMP")->execute([$ip]);
        out(['ok' => true, 'key' => $key, 'ip' => $ip]);
    }
    if ($act === 'set_cfg') {
        if (isset($in['fixed_ips'])) {
            $pdo->exec("DELETE FROM sf_office_ips WHERE source = 'fixed'");
            foreach (preg_split('/[\s,]+/', (string)$in['fixed_ips']) as $f) if (filter_var($f, FILTER_VALIDATE_IP)) $pdo->prepare("INSERT INTO sf_office_ips (ip, source) VALUES (?, 'fixed') ON DUPLICATE KEY UPDATE source = 'fixed'")->execute([$f]);
        }
        if (isset($in['office'])) setcfg($pdo, 'office', json_encode(['lat' => (float)$in['office']['lat'], 'lng' => (float)$in['office']['lng'], 'radius' => (int)($in['office']['radius'] ?? 150)]));
        if (isset($in['members']) && is_array($in['members'])) setcfg($pdo, 'members', json_encode(array_values(array_map('strtolower', $in['members']))));
    }
    out(['ips' => $pdo->query("SELECT ip, source, last_seen FROM sf_office_ips ORDER BY source, last_seen DESC")->fetchAll(PDO::FETCH_ASSOC),
         'office' => json_decode((string)cfg($pdo, 'office', '{}'), true), 'members' => json_decode((string)cfg($pdo, 'members', '[]'), true), 'my_ip' => $ip]);
}

// Manager / admin: after approving or rejecting a WFH request, apply the attendance rules for it.
//   approved + beyond the monthly WFH quota → half day (4 h): Personal Leave → Vacation → Salary
//   rejected check-in WFH → 1 vacation day (8 h): Vacation → Salary (probation: salary)
if ($act === 'wfh_decided') {
    if (!in_array($role, ['admin', 'account_director', 'account_manager'], true)) { $mq0 = $pdo->prepare("SELECT COUNT(*) FROM team_members t JOIN leave_requests r ON r.team_member_id = t.id JOIN team_members mg ON mg.id = t.manager_id WHERE r.id = ? AND LOWER(mg.email) = ?"); $mq0->execute([(string)($in['request_id'] ?? ''), $email]); if (!(int)$mq0->fetchColumn()) out(['error' => 'not allowed']); }
    $rq = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ?"); $rq->execute([(string)($in['request_id'] ?? '')]); $req = $rq->fetch(PDO::FETCH_ASSOC);
    if (!$req || $req['type'] !== 'wfh') out(['error' => 'not a WFH request']);
    $mm = ar_member($pdo, $req['team_member_id']); $d = substr((string)$req['start_date'], 0, 10);
    // Each decision is charged once: calling this again for the same request changes nothing.
    $lk = $pdo->prepare("SELECT GET_LOCK(?, 5)"); $lk->execute(['wfhdec' . substr(md5((string)$req['id']), 0, 20)]);
    $chargedBefore = function (string $reason) use ($pdo, $mm, $d): bool {
        $q = $pdo->prepare("SELECT COUNT(*) FROM leave_credit_events WHERE team_member_id = ? AND work_date = ? AND reason = ?"); $q->execute([$mm['id'], $d, $reason]);
        return (int)$q->fetchColumn() > 0;
    };
    if ($req['status'] === 'rejected' && ($req['source'] ?? '') === 'checkin') {
        if ($chargedBefore('wfh_checkin_rejected')) out(['ok' => true, 'already' => true]);
        $r = ar_charge($pdo, $mm, null, 8, 'wfh_checkin_rejected', $d);
        $pdo->prepare("UPDATE attendance_records SET status = 'leave', note = CONCAT(COALESCE(note,''), ' · WFH rejected — counted as a vacation day') WHERE team_member_id = ? AND work_date = ?")->execute([$mm['id'], $d]);
        out(['ok' => true, 'charged' => $r]);
    }
    if ($req['status'] === 'approved' && !empty($in['overflow_days'])) {
        if ($chargedBefore('wfh_over_quota')) out(['ok' => true, 'already' => true]);
        $over = min((int)ceil((float)$in['overflow_days']), max(1, (int)ceil((float)($req['days'] ?? 1))));   // never more days than the request itself
        $res = []; for ($i = 0; $i < $over; $i++) $res[] = ar_charge($pdo, $mm, 4, 4, 'wfh_over_quota', $d);
        out(['ok' => true, 'charged' => $res]);
    }
    out(['ok' => true]);
}
// ── who uses SocialFlow check-in (the rest stay on the sheet) ──
$members = json_decode((string)cfg($pdo, 'members', '[]'), true) ?: [];
if (!in_array($email, $members, true)) out(['enabled' => false]);
$st = $pdo->prepare("SELECT id, name, manager_id FROM team_members WHERE LOWER(email) = ? LIMIT 1"); $st->execute([$email]); $me = $st->fetch(PDO::FETCH_ASSOC);
if (!$me) out(['enabled' => false]);

// working day? uses the SAME weekend/holiday settings as the sheet import (rules untouched)
$rules = []; try { $r = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(); $rules = $r ? (json_decode($r, true) ?: []) : []; } catch (Throwable $e) {}
$weekend = $rules['weekendDays'] ?? [5, 6];   // JS day numbers: 5 = Friday, 6 = Saturday
$dow = (int)$now->format('w');
$holidays = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : $h, $rules['holidays'] ?? []);
$workday = !in_array($dow, array_map('intval', (array)$weekend), true) && !in_array($today, $holidays, true);

// at the office? office IP list (fixed + learned from the office computer in the last 14 days) OR GPS inside the radius
$officeIp = false;
try { $q = $pdo->prepare("SELECT COUNT(*) FROM sf_office_ips WHERE ip = ? AND (source = 'fixed' OR last_seen >= NOW() - INTERVAL 14 DAY)"); $q->execute([$ip]); $officeIp = (int)$q->fetchColumn() > 0; } catch (Throwable $e) {}
$office = json_decode((string)cfg($pdo, 'office', '{}'), true) ?: [];
$inGps = false;
if (isset($in['lat'], $in['lng']) && !empty($office['lat'])) {
    $R = 6371000; $dLat = deg2rad($in['lat'] - $office['lat']); $dLng = deg2rad($in['lng'] - $office['lng']);
    $h = sin($dLat / 2) ** 2 + cos(deg2rad($office['lat'])) * cos(deg2rad((float)$in['lat'])) * sin($dLng / 2) ** 2;
    $inGps = 2 * $R * asin(min(1, sqrt($h))) <= (int)($office['radius'] ?? 150);
}
$atOffice = $officeIp || $inGps;

$rec = $pdo->prepare("SELECT id, status, check_in, check_out, note FROM attendance_records WHERE team_member_id = ? AND work_date = ? LIMIT 1");
$rec->execute([$me['id'], $today]); $row = $rec->fetch(PDO::FETCH_ASSOC) ?: null;
$touch = function () use ($pdo, $me, $today, $ip) { $pdo->prepare("INSERT INTO sf_attendance_live (team_member_id, work_date, last_seen, last_ip) VALUES (?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE last_seen = NOW(), last_ip = VALUES(last_ip)")->execute([$me['id'], $today, $ip]); };

if ($act === 'checkin') {
    if ($row && $row['check_in']) out(['ok' => true, 'already' => true, 'check_in' => $row['check_in']]);
    $mode = in_array($in['mode'] ?? '', ['office', 'wfh', 'outside'], true) ? $in['mode'] : 'office';
    if ($mode === 'office' && !$atOffice) { $b0 = ar_balances($pdo, $me); out(['need_choice' => true, 'wfh_left' => $b0['wfh_left'], 'pl_left' => $b0['pl_left']]); }          // not at the office → ask WFH / outside
    $status = $mode === 'wfh' ? 'wfh' : 'present';
    $note = 'SocialFlow check-in · ' . ($mode === 'office' ? 'office (' . ($officeIp ? 'office network' : 'location') . ')' : ($mode === 'wfh' ? 'WFH' : 'working outside')) . (trim((string)($in['note'] ?? '')) !== '' ? ' — ' . mb_substr(trim($in['note']), 0, 200) : '');
    $msgs = [];
    // WFH: an approved WFH request for today → accepted; otherwise it waits for the manager (rejected = 1 vacation day).
    // On a weekend day the hours themselves wait for the manager (at check-out), so no WFH day is used or requested.
    if (ar_weekend($today, $rules)) $msgs[] = 'You are working on a day off: your hours are added as extra time after your manager approves them.';
    elseif ($mode === 'wfh') {
        $aq = $pdo->prepare("SELECT COUNT(*) FROM leave_requests WHERE team_member_id = ? AND type = 'wfh' AND status = 'approved' AND start_date <= ? AND COALESCE(end_date, start_date) >= ?");
        $aq->execute([$me['id'], $today, $today]);
        $b = ar_balances($pdo, $me);
        if ((int)$aq->fetchColumn() > 0) {
            $msgs[] = "You're checked in as WFH (approved request). You have " . $b['wfh_left'] . ' WFH day(s) left this month.';
        } else {
            $pdo->prepare("INSERT INTO leave_requests (id, team_member_id, member_name, type, start_date, end_date, days, reason, status, source) VALUES (UUID(), ?, ?, 'wfh', ?, ?, 1, ?, 'pending', 'checkin')")
                ->execute([$me['id'], $me['name'], $today, $today, 'Checked in as WFH · ' . $hm]);
            $note .= ' · WFH pending manager approval';
            $mgr = null;
            if (!empty($me['manager_id'])) { $mq = $pdo->prepare("SELECT email FROM team_members WHERE id = ?"); $mq->execute([$me['manager_id']]); $mgr = $mq->fetchColumn() ?: null; }
            $to = $mgr ? [$mgr] : $pdo->query("SELECT email FROM team_members WHERE role = 'admin' AND (status IS NULL OR status <> 'inactive')")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($to as $e) { try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read) VALUES (UUID(), ?, ?, ?, 'info', 0)")->execute([$e, 'WFH check-in — approval needed', $me['name'] . " checked in as WFH today ({$hm}) without an approved request. Approve or reject it in Team → Leave & WFH. If rejected it counts as a vacation day."]); } catch (Throwable $e2) {} }
            $msgs[] = "You're checked in as WFH — waiting for your manager's approval. " . ($b['wfh_left'] > 0 ? 'You have ' . $b['wfh_left'] . ' WFH day(s) left this month.' : 'You have no WFH days left this month: if approved it counts as a half day (4 hours from Personal Leave, then Vacation, then salary).') . ' If it is rejected, the day counts as a vacation day.';
        }
    }
    if ($row) $pdo->prepare("UPDATE attendance_records SET check_in = ?, status = ?, note = ? WHERE id = ?")->execute([$hm, $status, $note, $row['id']]);
    else $pdo->prepare("INSERT INTO attendance_records (id, team_member_id, member_name, work_date, status, check_in, note) VALUES (UUID(), ?, ?, ?, ?, ?, ?)")->execute([$me['id'], $me['name'], $today, $status, $hm, $note]);
    // Late check-in (start time 11:00): charged right away.
    if ($workday) {
        $lr = ar_late($pdo, $me, $hm, $today, (string)($rules['lateThresholdTime'] ?? '11:00'));
        if ($lr) { $msgs[] = $lr['message']; $pdo->prepare("UPDATE attendance_records SET late_deducted = 1 WHERE team_member_id = ? AND work_date = ?")->execute([$me['id'], $today]); }
        elseif ($mode !== 'wfh') $msgs[] = "You're on time.";
    }
    $touch(); out(['ok' => true, 'check_in' => $hm, 'mode' => $mode, 'messages' => $msgs]);
}
if ($act === 'checkout') {
    if (!$row || !$row['check_in']) out(['error' => 'not checked in']);
    // One check-out a day: a second click / retry must not charge (or credit) the day again.
    $co = $pdo->prepare("UPDATE attendance_records SET check_out = ? WHERE id = ? AND check_out IS NULL"); $co->execute([$hm, $row['id']]);
    if ($co->rowCount() === 0) out(['ok' => true, 'already' => true, 'check_out' => $row['check_out'] ?: $hm, 'messages' => ['You already checked out today.']]);
    $r = ar_checkout($pdo, $me, substr((string)$row['check_in'], 0, 5), $hm, $today, $rules);
    out(['ok' => true, 'check_out' => $hm, 'messages' => $r ? [$r['message']] : []]);
}
if ($act === 'seen') { $touch(); }
if ($act === 'still') { $touch(); $pdo->prepare("UPDATE sf_attendance_live SET still_asked_at = NOW() WHERE team_member_id = ? AND work_date = ?")->execute([$me['id'], $today]); out(['ok' => true]); }

// status
$askStill = false;
$stillFrom = (string)cfg($pdo, 'still_from', '18:00');
if ($row && $row['check_in'] && !$row['check_out'] && $hm >= $stillFrom) {
    // gap measured on the DATABASE clock only (PHP and MySQL time zones differ, which made it wait hours instead of 15 min)
    $l = $pdo->prepare("SELECT still_asked_at IS NULL OR TIMESTAMPDIFF(SECOND, still_asked_at, NOW()) >= 900 FROM sf_attendance_live WHERE team_member_id = ? AND work_date = ?"); $l->execute([$me['id'], $today]);
    $v = $l->fetchColumn(); $askStill = $v === false || (int)$v === 1;
}
out(['enabled' => true, 'workday' => $workday, 'weekend' => ar_weekend($today, $rules), 'now' => $hm, 'at_office' => $atOffice, 'office_set' => !empty($office['lat']),
     'wfh_left' => ar_balances($pdo, $me)['wfh_left'],
     'checked_in' => (bool)($row['check_in'] ?? null), 'check_in' => $row['check_in'] ?? null, 'check_out' => $row['check_out'] ?? null, 'ask_still' => $askStill]);
