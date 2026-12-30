<?php
// Monthly allowances (transportation, mobile, …) of a team member, paid with the salary.
// team_members.allowances = JSON [{"name","amount","from":"YYYY-MM","to":"YYYY-MM"|""}]. Never reduced by deductions and never part of the day rate.
function al_ready(PDO $pdo): bool {
    static $r = null; if ($r !== null) return $r;
    try { return $r = (bool)$pdo->query("SHOW COLUMNS FROM team_members LIKE 'allowances'")->fetch() && (bool)$pdo->query("SHOW COLUMNS FROM payroll_runs LIKE 'allowance_amount'")->fetch(); } catch (Throwable $e) { return $r = false; }
}
/** What is paid for one month: [total, [{name, amount}]]. Someone who joined or left in the month gets it for the days worked. The app shows the same (sfAllowances). */
function al_month($json, string $month, int $startDay, int $endDay, int $daysInMonth): array {
    $list = is_array($json) ? $json : json_decode((string)$json, true); $out = []; $sum = 0.0; $days = max(0, $endDay - $startDay + 1);
    foreach (is_array($list) ? $list : [] as $a) {
        $amt = (float)($a['amount'] ?? 0); $from = (string)($a['from'] ?? ''); $to = (string)($a['to'] ?? '');
        if ($amt <= 0 || ($from !== '' && $month < $from) || ($to !== '' && $month > $to)) continue;
        $x = $days >= $daysInMonth ? round($amt, 2) : round($amt * $days / $daysInMonth, 2); if ($x <= 0) continue;
        $out[] = ['name' => mb_substr(trim((string)($a['name'] ?? '')) ?: 'Allowance', 0, 60), 'amount' => $x]; $sum += $x;
    }
    return [round($sum, 2), $out];
}
