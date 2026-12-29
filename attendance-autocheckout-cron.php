<?php
// Auto check-out. Run every day at 11:59 PM (Cairo):
//   59 23 * * * php /var/www/socialflow/attendance-autocheckout-cron.php >> /var/log/sf-autocheckout.log 2>&1
// Anyone who checked in today but never checked out gets their LAST ACTIVITY in SocialFlow as the check-out time
// (the app reports "last seen" while they use it). Nothing else is changed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tz = new DateTimeZone('Africa/Cairo');
$now = new DateTime('now', $tz);
$today = $argv[1] ?? $now->format('Y-m-d');            // optional: php attendance-autocheckout-cron.php 2026-12-14
// last_seen is written with MySQL NOW() — work out the database clock's offset from Cairo time.
$dbNow = new DateTime((string)$pdo->query("SELECT NOW()")->fetchColumn(), $tz);
$offset = $now->getTimestamp() - $dbNow->getTimestamp();

$rules = []; try { $rr = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(); $rules = $rr ? (json_decode($rr, true) ?: []) : []; } catch (Throwable $e) {}
$rows = $pdo->prepare("SELECT a.id, a.team_member_id, a.member_name, a.check_in, a.note, l.last_seen
  FROM attendance_records a
  LEFT JOIN sf_attendance_live l ON l.team_member_id COLLATE utf8mb4_unicode_ci = a.team_member_id COLLATE utf8mb4_unicode_ci AND l.work_date = a.work_date
  WHERE a.work_date = ? AND a.check_in IS NOT NULL AND (a.check_out IS NULL OR a.check_out = '')");
$rows->execute([$today]);
$upd = $pdo->prepare("UPDATE attendance_records SET check_out = ?, note = ? WHERE id = ?");
$n = 0;
foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if (!$r['last_seen']) { echo "$today {$r['member_name']}: no activity recorded — left empty\n"; continue; }
    $seen = (new DateTime($r['last_seen'], $tz))->modify(($offset >= 0 ? '+' : '') . $offset . ' seconds');
    if ($seen->format('Y-m-d') !== $today) { echo "$today {$r['member_name']}: last activity not on this day — left empty\n"; continue; }
    $out = $seen->format('H:i');
    if (substr((string)$r['check_in'], 0, 5) > $out) $out = substr((string)$r['check_in'], 0, 5);
    $upd->execute([$out, trim(($r['note'] ?? '') . ' · auto check-out (last activity)'), $r['id']]);
    echo "$today {$r['member_name']}: check-out set to $out\n"; $n++;
    // same rules as a manual check-out: leaving early / extra time
    try { $res = ar_checkout($pdo, ['id' => $r['team_member_id'], 'name' => $r['member_name']], substr((string)$r['check_in'], 0, 5), $out, $today, $rules);
          if ($res) echo "   rule: {$res['message']}\n"; } catch (Throwable $e) { echo "   rule error: " . $e->getMessage() . "\n"; }
}
echo "done: $n auto check-out(s)\n";
