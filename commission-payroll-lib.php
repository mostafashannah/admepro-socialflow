<?php
// Commissions paid inside the monthly payroll. commission-cron.php records a commission on the person (career event) on the 1st; the payroll of the month
// before takes every one that is still waiting: not saved as its own salary line, and not already inside another payroll that is pending or approved.
const CP_FROM = '2027-01-01';   // earlier commissions were paid as their own lines
const CP_BY = 'System (Commission Cron)';
function cp_ready(PDO $pdo): bool {
    static $r = null; if ($r !== null) return $r;
    try { return $r = (bool)$pdo->query("SHOW COLUMNS FROM payroll_runs LIKE 'commission_amount'")->fetch(); } catch (Throwable $e) { return $r = false; }
}
/** Gets a payroll card every month (same people as monthly-payroll-cron.php), so the commission can go inside it. */
function cp_has_payroll(array $m): bool { return (float)($m['salary'] ?? 0) > 0 && ($m['status'] ?? '') !== 'inactive'; }
/** What goes into this person's payroll of $month (YYYY-MM): [total, [{title, amount}]]. $runId = the payroll being worked out again. The app shows the same (sfCommWaiting). */
function cp_month(PDO $pdo, string $memberId, string $month, string $runId = ''): array {
    if (!cp_ready($pdo)) return [0.0, []];
    $until = date('Y-m-t', strtotime($month . '-01 +1 month'));
    $q = $pdo->prepare("SELECT title, amount FROM team_member_events WHERE team_member_id = ? AND event_type = 'commission' AND recorded_by = ? AND effective_date >= ? AND effective_date <= ? ORDER BY effective_date, title");
    $q->execute([$memberId, CP_BY, CP_FROM, $until]); $ev = $q->fetchAll(PDO::FETCH_ASSOC); if (!$ev) return [0.0, []];
    $q = $pdo->prepare("SELECT description FROM expenses WHERE team_member_id = ? AND description LIKE 'Commission —%'"); $q->execute([$memberId]); $done = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
    $q = $pdo->prepare("SELECT commissions FROM payroll_runs WHERE team_member_id = ? AND id <> ? AND status IN ('pending','approved') AND commissions IS NOT NULL"); $q->execute([$memberId, $runId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $j) foreach (json_decode((string)$j, true) ?: [] as $c) $done[(string)($c['title'] ?? '')] = 1;
    $out = []; $sum = 0.0;
    foreach ($ev as $e) { $t = (string)$e['title']; $a = round((float)$e['amount'], 2); if (isset($done[$t]) || $a <= 0 || preg_match('/ · [A-Z]{3}$/u', $t)) continue; $done[$t] = 1; $out[] = ['title' => $t, 'amount' => $a]; $sum += $a; }
    return [round($sum, 2), $out];
}
function cp_save(PDO $pdo, string $runId, float $sum, array $list): void {
    if (cp_ready($pdo)) $pdo->prepare("UPDATE payroll_runs SET commissions = ?, commission_amount = ? WHERE id = ?")->execute([$list ? json_encode($list, JSON_UNESCAPED_UNICODE) : null, $sum, $runId]);
}
