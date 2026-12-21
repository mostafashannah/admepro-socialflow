<?php
// Data for the SocialFlow Mac notch island (mac-island/). GET with header X-SF-Session: <token>.
// Returns the signed-in team member's running timer, open tasks for today, next tasks, and Cairo prayer times.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-SF-Session');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;

$AUTH = authResolve();
if (($AUTH['kind'] ?? '') !== 'session' || ($AUTH['session']['user_type'] ?? '') !== 'team') {
    http_response_code(401); echo json_encode(['error' => 'Sign in again: paste a fresh key from SocialFlow → My account.']); exit;
}
$email = (string)$AUTH['session']['email'];
$pdo = authPdo();
$tz = new DateTimeZone('Africa/Cairo');
$now = new DateTime('now', $tz);
$today = $now->format('Y-m-d');

$name = $email;
try { $st = $pdo->prepare("SELECT name FROM team_members WHERE email = ? LIMIT 1"); $st->execute([$email]); $name = (string)($st->fetchColumn() ?: $email); } catch (Throwable $e) {}

// Open tasks assigned to this person
$closed = ['published','scheduled','approved','rejected','done','completed','cancelled'];
$tasks = [];
try {
    $in = implode(',', array_fill(0, count($closed), '?'));
    $st = $pdo->prepare("SELECT id, title, client_name, stage, due_date, due_time FROM posts
        WHERE (assigned_to = ? OR design_assigned_to = ? OR content_assigned_to = ?)
          AND (stage IS NULL OR stage NOT IN ($in)) AND (is_routine IS NULL OR is_routine = 0)
          AND due_date IS NOT NULL AND due_date <= ?
        ORDER BY due_date ASC, due_time ASC LIMIT 40");
    $st->execute(array_merge([$email, $email, $email], $closed, [date('Y-m-d', strtotime($today . ' +7 days'))]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = substr((string)$r['due_date'], 0, 10);
        $tasks[] = [
            'id' => (string)$r['id'], 'title' => (string)$r['title'], 'client' => (string)($r['client_name'] ?? ''),
            'stage' => str_replace('_', ' ', (string)($r['stage'] ?? '')), 'due_date' => $d,
            'due_time' => $r['due_time'] ? substr((string)$r['due_time'], 0, 5) : '',
            'overdue' => $d < $today, 'today' => $d === $today,
        ];
    }
} catch (Throwable $e) {}

// Running timer
$timer = null;
try {
    $st = $pdo->prepare("SELECT t.post_id, t.started_at, t.total_seconds, p.title, p.client_name FROM time_entries t
        LEFT JOIN posts p ON p.id = t.post_id WHERE t.user_email = ? AND t.status = 'active' ORDER BY t.started_at DESC LIMIT 1");
    $st->execute([$email]);
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $start = $r['started_at'] ? strtotime($r['started_at'] . ' UTC') : time();
        $timer = ['title' => (string)($r['title'] ?? 'Task'), 'client' => (string)($r['client_name'] ?? ''),
                  'seconds' => (int)$r['total_seconds'] + max(0, time() - $start)];
    }
} catch (Throwable $e) {}

// Seconds tracked today
$todaySecs = 0;
try {
    $st = $pdo->prepare("SELECT status, started_at, total_seconds FROM time_entries WHERE user_email = ? AND date = ?");
    $st->execute([$email, $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $todaySecs += (int)$r['total_seconds'];
        if ($r['status'] === 'active' && $r['started_at']) $todaySecs += max(0, time() - strtotime($r['started_at'] . ' UTC'));
    }
} catch (Throwable $e) {}

// Prayers ticked today
$prayed = [];
try { $st = $pdo->prepare("SELECT prayer FROM prayer_logs WHERE user_email = ? AND prayer_date = ?"); $st->execute([$email, $today]); $prayed = $st->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}

// Cairo prayer times (Egyptian General Authority: Fajr 19.5°, Isha 17.5°, Asr standard) — same maths as the web app.
function sf_prayer_times(DateTime $d) {
    $lat = 30.0444; $lng = 31.2357; $D = M_PI / 180;
    $off = $d->getOffset() / 3600;
    $y = (int)$d->format('Y'); $mo = (int)$d->format('n'); $dd = (int)$d->format('j');
    $Y = $mo <= 2 ? $y - 1 : $y; $M = $mo <= 2 ? $mo + 12 : $mo; $A = floor($Y / 100); $B = 2 - $A + floor($A / 4);
    $jd = floor(365.25 * ($Y + 4716)) + floor(30.6001 * ($M + 1)) + $dd + $B - 1524.5 - $lng / 360;
    $fix = function ($h) { return fmod(fmod($h, 24) + 24, 24); };
    $sun = function ($j) use ($D) {
        $t = $j - 2451545.0; $g = fmod(357.529 + 0.98560028 * $t, 360); $q = fmod(280.459 + 0.98564736 * $t, 360);
        $L = fmod($q + 1.915 * sin($g * $D) + 0.020 * sin(2 * $g * $D), 360); $e = 23.439 - 0.00000036 * $t;
        $RA = atan2(cos($e * $D) * sin($L * $D), cos($L * $D)) / $D / 15; $RA = fmod(fmod($RA, 24) + 24, 24);
        return ['dec' => asin(sin($e * $D) * sin($L * $D)) / $D, 'eq' => $q / 15 - $RA];
    };
    $noon = function ($f) use ($sun, $jd, $fix) { return $fix(12 - $sun($jd + $f)['eq']); };
    $at = function ($ang, $f, $ccw = false) use ($sun, $jd, $lat, $D, $noon) {
        $s = $sun($jd + $f);
        $v = (-sin($ang * $D) - sin($s['dec'] * $D) * sin($lat * $D)) / (cos($s['dec'] * $D) * cos($lat * $D));
        $tt = acos(max(-1, min(1, $v))) / $D / 15; return $noon($f) + ($ccw ? -$tt : $tt);
    };
    $asr = function ($f) use ($sun, $jd, $lat, $D, $at) { $s = $sun($jd + $f); $a = -atan(1 / (1 + tan(abs($lat - $s['dec']) * $D))) / $D; return $at($a, $f); };
    $r = ['fajr' => $at(19.5, 5 / 24, true), 'sunrise' => $at(0.833, 6 / 24, true), 'dhuhr' => $noon(12 / 24) + 1 / 60,
          'asr' => $asr(13 / 24 + 0.54), 'maghrib' => $at(0.833, 18 / 24), 'isha' => $at(17.5, 18 / 24)];
    $out = [];
    foreach ($r as $k => $h) { $h = $fix($h + $off - $lng / 15); $m = (int)round($h * 60) % 1440; $out[$k] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
    return $out;
}
$pt = sf_prayer_times($now);
$prayers = [];
foreach (['fajr' => 'Fajr', 'dhuhr' => 'Dhuhr', 'asr' => 'Asr', 'maghrib' => 'Maghrib', 'isha' => 'Isha'] as $k => $label) {
    $prayers[] = ['key' => $k, 'name' => $label, 'time' => $pt[$k], 'done' => in_array($k, $prayed, true)];
}

echo json_encode([
    'name' => $name, 'now' => $now->format('c'), 'today' => $today,
    'timer' => $timer, 'tracked_today' => $todaySecs,
    'tasks' => $tasks, 'prayers' => $prayers, 'sunrise' => $pt['sunrise'],
], JSON_UNESCAPED_UNICODE);
