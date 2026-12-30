<?php
/**
 * vacation-leftover.php — admins only: what happens to the vacation days somebody did not use in a finished year.
 * Part or all can move to the new year (credit), part or all can be paid (an owed line in payroll). What is left is lost, as before.
 *   GET  ?year=2026                                       → {year, closed, people:[{id,name,total,used,left,salary,day_pay,decided,carry,pay,amount,lost,paid_out}]}
 *   POST {year, member_id, carry, pay}                    → saves the decision (doing it again replaces it)
 *   POST {year, member_id, action:"undo"}                 → takes the decision back
 * The decision is kept in leave_credit_events: credit_type 'vacation_leftover', month_key '<year>-12', reason carry | pay | lost.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/attendance-rules-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
function vlOut(int $c, array $x): void { http_response_code($c); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
$s = authResolve()['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team' || ($s['role'] ?? '') !== 'admin') vlOut(403, ['error' => 'Admins only']);
$pdo = authPdo(); $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $in = $post ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_GET;
$this_y = (int)(new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y'); $y = (int)($in['year'] ?? $this_y);
if ($y < 2025 || $y > $this_y) vlOut(400, ['error' => 'Which year?']);
$end = "$y-12-31"; $jan = ($y + 1) . '-01-01'; $key = "$y-12";
$row = function (array $m) use ($pdo, $end, $key, $y): array {
    $total = ar_vac_total($pdo, $m, $end); $used = ar_vac_used($pdo, $m, $end); $sal = (float)($m['salary'] ?? 0);
    $q = $pdo->prepare("SELECT reason, SUM(amount) a FROM leave_credit_events WHERE team_member_id = ? AND credit_type = 'vacation_leftover' AND month_key = ? GROUP BY reason"); $q->execute([$m['id'], $key]); $d = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    $q = $pdo->prepare("SELECT id, amount FROM expenses WHERE team_member_id = ? AND description LIKE ?"); $q->execute([$m['id'], "%(vacation $y)%"]); $ex = $q->fetch(PDO::FETCH_ASSOC) ?: null; $out = false;
    if ($ex) { $q = $pdo->prepare("SELECT COUNT(*) FROM outstanding_payments WHERE expense_id = ?"); $q->execute([$ex['id']]); $out = (int)$q->fetchColumn() > 0; }
    return ['id' => $m['id'], 'name' => $m['name'], 'total' => round($total, 2), 'used' => round($used, 2), 'left' => max(0, round($total - $used, 2)), 'salary' => $sal > 0, 'day_pay' => round($sal / 30, 2), 'closed' => (bool)ar_vac_close($pdo, (string)$m['id'], (string)$y),
        'decided' => (bool)$d, 'carry' => (float)($d['carry'] ?? 0), 'pay' => (float)($d['pay'] ?? 0), 'lost' => (float)($d['lost'] ?? 0), 'amount' => $ex ? (float)$ex['amount'] : 0, 'expense_id' => $ex['id'] ?? null, 'paid_out' => $out];
};
$cols = "SELECT id, name, email, role, employment_type, start_date, created_at, salary, vacation_days_total, vacation_days_used FROM team_members";
try {
    if (!$post) {
        $list = []; foreach ($pdo->query("$cols WHERE (status IS NULL OR status <> 'inactive') AND role <> 'admin' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            if (($m['employment_type'] ?? '') === 'freelance' || substr((string)($m['start_date'] ?: $m['created_at']), 0, 10) > $end) continue; $r = $row($m); if ($r['left'] > 0 || $r['decided']) { unset($r['expense_id']); $list[] = $r; } }
        vlOut(200, ['year' => $y, 'closed' => $y < $this_y, 'people' => $list]);
    }
    if ($y >= $this_y) vlOut(409, ['error' => "$y is not finished yet. Decide from 1 January, when the number can't change any more."]);
    $pdo->beginTransaction();
    $q = $pdo->prepare("$cols WHERE id = ? FOR UPDATE"); $q->execute([(string)($in['member_id'] ?? '')]); $m = $q->fetch(PDO::FETCH_ASSOC); if (!$m) { $pdo->rollBack(); vlOut(404, ['error' => 'Member not found']); }
    $r = $row($m); $undo = ($in['action'] ?? '') === 'undo'; $no = function (string $e) use ($pdo) { $pdo->rollBack(); vlOut(409, ['error' => $e]); };
    if (!$r['closed']) $no("{$m['name']}'s $y is not closed yet: the renewal of 1 January has not run for them.");
    $carry = $undo ? 0 : round((float)($in['carry'] ?? 0), 2); $pay = $undo ? 0 : round((float)($in['pay'] ?? 0), 2);
    if ($carry < 0 || $pay < 0) $no('The days can\'t be below 0.');
    if ($carry + $pay > $r['left'] + 0.004) $no("{$m['name']} has only {$r['left']} unused days in $y.");
    if ($pay > 0 && !$r['salary']) $no("{$m['name']} has no salary saved, so the days can't be paid. Add the salary first.");
    if ($r['paid_out'] && abs($pay - $r['pay']) > 0.001) $no('Part of this money was already transferred, so the paid days can\'t be changed. Correct it in Finance.');
    // Take the earlier decision back, then write the new one.
    if ($r['decided']) {
        if ($r['carry'] > 0) { ar_vac_add($pdo, (string)$m['id'], $r['carry'], $jan); $pdo->prepare("DELETE FROM leave_credit_events WHERE team_member_id = ? AND reason = 'vacation_carry' AND work_date = ?")->execute([$m['id'], $jan]); }
        $pdo->prepare("DELETE FROM leave_credit_events WHERE team_member_id = ? AND credit_type = 'vacation_leftover' AND month_key = ?")->execute([$m['id'], $key]);
        if ($r['expense_id'] && !$r['paid_out']) { $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$r['expense_id']]); $pdo->prepare("DELETE FROM team_member_events WHERE team_member_id = ? AND notes LIKE ?")->execute([$m['id'], "%(vacation $y)%"]); }
    }
    if (!$undo) {
        $ev = $pdo->prepare("INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason) VALUES (UUID(), ?, ?, ?, ?, ?, ?)"); $lost = max(0, round($r['left'] - $carry - $pay, 2));
        $ev->execute([$m['id'], 'vacation_leftover', $lost, $key, $end, 'lost']);
        if ($carry > 0) { $ev->execute([$m['id'], 'vacation_leftover', $carry, $key, $end, 'carry']); $ev->execute([$m['id'], 'vacation_days', -$carry, ($y + 1) . '-01', $jan, 'vacation_carry']); ar_vac_add($pdo, (string)$m['id'], -$carry, $jan); }
        if ($pay > 0) { $ev->execute([$m['id'], 'vacation_leftover', $pay, $key, $end, 'pay']);
            if (!$r['paid_out']) { $amt = round($pay * $r['day_pay'], 2); $d = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d'); $t = "Unused vacation $y: " . rtrim(rtrim(number_format($pay, 2, '.', ''), '0'), '.') . ' day' . ($pay == 1 ? '' : 's');
                $pdo->prepare("INSERT INTO expenses (id, type, category, description, amount, currency, date, method, team_member_id, outstanding_kind, outstanding_status, outstanding_total_payable, outstanding_principal_amount) VALUES (UUID(), 'out', 'salaries', ?, ?, 'EGP', ?, 'Outstanding', ?, 'team_member', 'outstanding', ?, ?)")->execute(["Bonus — $t (vacation $y)", $amt, $d, $m['id'], $amt, $amt]);
                $pdo->prepare("INSERT INTO team_member_events (id, team_member_id, team_member_name, event_type, title, amount, effective_date, notes, recorded_by) VALUES (UUID(), ?, ?, 'bonus', ?, ?, ?, ?, ?)")->execute([$m['id'], $m['name'], $t, $amt, $d, "Salary ÷ 30 for each day (vacation $y)", (string)($s['email'] ?? 'admin')]); } }
    }
    $pdo->commit();
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Unused vacation', 'hr', ?, 'success', ?)")->execute([$undo ? "{$m['name']} $y: decision taken back" : "{$m['name']} $y: $carry moved to " . ($y + 1) . ", $pay paid, " . max(0, round($r['left'] - $carry - $pay, 2)) . ' lost', (string)($s['email'] ?? 'admin')]); } catch (Throwable $e) {}
    $q = $pdo->prepare("$cols WHERE id = ?"); $q->execute([$m['id']]); $r = $row($m2 = $q->fetch(PDO::FETCH_ASSOC)); unset($r['expense_id']); vlOut(200, ['person' => $r, 'vacation_days_used' => (float)$m2['vacation_days_used']]);
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[vacation-leftover] ' . $e->getMessage()); vlOut(500, ['error' => 'It could not be saved. Nothing was changed.']); }
