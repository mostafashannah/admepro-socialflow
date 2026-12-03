<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// Nightly: anyone who checked in through SocialFlow but never checked out gets their LAST ACTIVE time as check-out,
// marked "auto check-out" in the note. Only touches SocialFlow check-ins; attendance rules are not changed.
// Crontab:  55 23 * * * php /var/www/socialflow/attendance-autocheckout-cron.php >> /var/log/sf-attendance.log 2>&1
require_once __DIR__ . '/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$rows = $pdo->prepare("SELECT a.id, a.note, l.last_seen FROM attendance_records a LEFT JOIN sf_attendance_live l ON l.team_member_id = a.team_member_id AND l.work_date = a.work_date
                       WHERE a.work_date = ? AND a.check_in IS NOT NULL AND (a.check_out IS NULL OR a.check_out = '') AND a.note LIKE 'SocialFlow check-in%'");
$rows->execute([$today]); $n = 0;
foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $out = $r['last_seen'] ? (new DateTime($r['last_seen']))->format('H:i') : null;
    if (!$out) continue;
    $pdo->prepare("UPDATE attendance_records SET check_out = ?, note = CONCAT(note, ' · auto check-out (last active)') WHERE id = ?")->execute([$out, $r['id']]); $n++;
}
echo date('c') . " auto check-out: $n\n";
