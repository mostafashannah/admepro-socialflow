<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// Requests of this month approved through Pro on WhatsApp had no record, and Personal Leave was counted as a WFH day instead of taking its hours.
//   php fix-whatsapp-approvals.php          list only, changes nothing
//   php fix-whatsapp-approvals.php apply    adds the missing records and corrects those counters
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/attendance-rules-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$apply = ($argv[1] ?? '') === 'apply'; $mk = date('Y-m'); $n = 0;
foreach ($pdo->query("SELECT * FROM team_members WHERE status IS NULL OR status <> 'inactive' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $q = $pdo->prepare("SELECT credit_type, work_date, amount, reason FROM leave_credit_events WHERE team_member_id = ? AND month_key = ?"); $q->execute([$m['id'], $mk]); $ev = $q->fetchAll(PDO::FETCH_ASSOC);
    $q = $pdo->prepare("SELECT * FROM leave_requests WHERE team_member_id = ? AND status = 'approved' AND type IN ('wfh','personal_leave') AND LEFT(start_date, 7) = ? ORDER BY start_date"); $q->execute([$m['id'], $mk]); $rq = $q->fetchAll(PDO::FETCH_ASSOC);
    $rec = array_sum(array_map(fn($e) => $e['credit_type'] === 'wfh_days' ? (float)$e['amount'] : 0, $ev)); $gap = round((float)$m['wfh_days_used'] - $rec, 2); if (!$rq && !$gap) continue;
    $out = [];
    foreach (['wfh', 'personal_leave'] as $type) foreach ($rq as $r) {
        if ($r['type'] !== $type || !empty($r['is_company_wide'])) continue; $d = substr((string)$r['start_date'], 0, 10); $ct = $type === 'wfh' ? 'wfh_days' : 'personal_leave_hours';
        $has = array_filter($ev, fn($e) => substr((string)$e['work_date'], 0, 10) === $d && $e['reason'] === 'leave_request_approved' && $e['credit_type'] === $ct) || ($type === 'wfh' && array_filter($ev, fn($e) => substr((string)$e['work_date'], 0, 10) === $d && $e['reason'] === 'wfh_over_quota'));
        $line = "    $d " . ($type === 'wfh' ? 'WFH ' . (float)$r['days'] . ' day' : 'Personal Leave ' . ar_hm((float)$r['hours'])) . ', ' . ($has ? 'recorded' : 'NO record');
        if ($has) { $out[] = $line; continue; }
        if ($type === 'wfh') { $x = min((float)($r['days'] ?: 1), max(0, $gap)); if ($x <= 0) { $out[] = $line . ' and not in the WFH counter either: check by hand'; continue; }
            $gap = round($gap - $x, 2); $n++; $out[] = $line . ' -> add the record'; if ($apply) ar_log($pdo, $m, 'wfh_days', $x, 'leave_request_approved', $d); }
        else { $h = (float)$r['hours']; $back = min((float)($r['days'] ?? 0), max(0, $gap)); $gap = round($gap - $back, 2); $n++;
            $out[] = $line . ' -> take ' . ar_hm($h) . ' from Personal Leave' . ($back > 0 ? ", give back $back WFH day" : '');
            if ($apply) { $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) + ?, wfh_days_used = COALESCE(wfh_days_used,0) - ? WHERE id = ?")->execute([$h, $back, $m['id']]); ar_log($pdo, $m, 'personal_leave_hours', $h, 'leave_request_approved', $d); } }
    }
    echo "  {$m['name']}: WFH used " . (float)$m['wfh_days_used'] . ", recorded $rec · Personal Leave used " . (float)$m['personal_leave_hours_used'] . "h\n" . ($out ? implode("\n", $out) . "\n" : '') . ($gap ? "    WFH counter: $gap day not explained by any request\n" : '');
}
echo $n ? ($apply ? "\nCORRECTED.\n" : "\nList only, nothing was changed. To correct them, add the word apply.\n") : "\nNothing to correct.\n";
