<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
// The commission calculation, used by the payout (commission-cron.php) and by a person's own totals (my-commission.php).
require_once __DIR__ . '/am-late-lib.php';

/** Commission is on the money without VAT. Every payment of this client in the period, VAT taken out (an invoice's tax rate, or the VAT saved on a transaction): [['date' => '2026-12-03', 'cur' => 'EGP', 'amount' => 1000.0], …]. */
function client_payments_rows(PDO $pdo, string $clientName, DateTime $start, DateTime $end): array {
    $s = $start->format('Y-m-d H:i:s');
    $e = $end->format('Y-m-d H:i:s');
    $out = [];
    $add = function ($cur, $amt, $date) use (&$out) { $out[] = ['date' => substr((string)$date, 0, 10), 'cur' => strtoupper(trim((string)$cur)) ?: 'EGP', 'amount' => (float)$amt]; };

    // Invoice payments: by the invoice id, or by its number for old payments without one. Each payment is counted once even when two invoices share a number.
    $stmt = $pdo->prepare(
        "SELECT p.id, MAX(p.payment_date) AS d, MAX(p.amount) AS amount, MAX(COALESCE(NULLIF(i.currency,''),'USD')) AS currency, MAX(COALESCE(i.tax_rate,0)) AS tax FROM payments p
         JOIN invoices i ON CONVERT(i.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_id USING utf8mb4) COLLATE utf8mb4_unicode_ci
              OR ((p.invoice_id IS NULL OR p.invoice_id = '') AND CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci)
         WHERE i.client_name = :name AND p.payment_date >= :s AND p.payment_date < :e GROUP BY p.id"
    );
    $stmt->execute([':name'=>$clientName, ':s'=>$s, ':e'=>$e]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $add($r['currency'], (float)$r['tax'] > 0 ? round((float)$r['amount'] * 100 / (100 + (float)$r['tax']), 2) : $r['amount'], $r['d']);

    // Subscription payments
    $stmt = $pdo->prepare(
        "SELECT payment_date AS d, amount, currency FROM subscription_payments
         WHERE client_name = :name AND payment_date >= :s AND payment_date < :e"
    );
    $stmt->execute([':name'=>$clientName, ':s'=>$s, ':e'=>$e]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $add($r['currency'], $r['amount'], $r['d']);

    // Manual client-payment income entries (type='in', category='client_payment'). The name may carry a prefix
    // ("Client payment — X", "Bank transfer — X"): cleaned the same way as the Finance page.
    $clean = fn($t) => mb_strtolower(trim((string)preg_replace('/^\s*(client\s*payment|bank\s*transfer|cash\s*payment|wire\s*transfer)\s*[—\-:]\s*/iu', '', (string)$t)));
    $stmt = $pdo->prepare(
        "SELECT expenses.*, date AS d FROM expenses
         WHERE type = 'in' AND category = 'client_payment' AND date >= :s AND date < :e"
    );
    $stmt->execute([':s'=>$s, ':e'=>$e]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) if ($clean($r['description']) === mb_strtolower(trim($clientName))) $add($r['currency'], max(0, (float)$r['amount'] - (float)($r['vat_amount'] ?? 0)), $r['d']);

    return $out;
}
/** Per currency: ['EGP' => 1000.0, 'USD' => 200.0]. Different currencies are never added together. */
function rows_total(array $rows): array {
    $out = [];
    foreach ($rows as $r) $out[$r['cur']] = ($out[$r['cur']] ?? 0) + $r['amount'];
    return $out;
}
/**
 * Sales commission: for the person who brought the client, never touched by the score. Kept in clients.account_manager_commissions under "_sales":
 * {member_id, percentage, basis, months, from}. Which of the client's payments (all of them, from the first day) it is paid on:
 *   first  = everything paid on the day of the first payment · months = the first N months, counted from the first payment · all = every payment.
 * Payments before `from` never count; without `from` nothing does. Same rule as sfSalesHits() in app.jsx.
 */
function sales_rows(array $sales, array $rows): array {
    $from = substr((string)($sales['from'] ?? ''), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) return [];
    $rows = array_values(array_filter($rows, fn($r) => $r['date'] >= $from && $r['amount'] > 0));
    if (!$rows) return [];
    $first = min(array_column($rows, 'date')); $basis = $sales['basis'] ?? 'first';
    if ($basis === 'all') return $rows;
    if ($basis === 'months') {
        $n = max(1, min(60, (int)($sales['months'] ?? 1)));
        [$y, $m, $d] = array_map('intval', explode('-', $first)); $m += $n; $y += intdiv($m - 1, 12); $m = ($m - 1) % 12 + 1;
        $end = sprintf('%04d-%02d-%02d', $y, $m, min($d, (int)date('t', mktime(12, 0, 0, $m, 1, $y))));
        return array_values(array_filter($rows, fn($r) => $r['date'] < $end));
    }
    return array_values(array_filter($rows, fn($r) => $r['date'] === $first));
}


// Mirrors calcUserPerf/calcAllPerf's scoring formula in app.jsx (task
// performance blended 70/30 with Mai check-in reliability where it
// applies, minus the overdue-task penalty) so the multiplier below is
// judging the same number an admin sees on that AM's Scoring tab — not a
// separate, drifting definition of "performance".
function calc_am_score(PDO $pdo, string $managerId, string $managerEmail): array {
    $logsStmt = $pdo->prepare("SELECT on_time, rejected, quality_score, revision_count FROM performance_logs WHERE user_email = :email");
    $logsStmt->execute([':email' => $managerEmail]);
    $rows = $logsStmt->fetchAll(PDO::FETCH_ASSOC);
    $total = count($rows);
    $taskScore = 0;
    if ($total > 0) {
        $onTime = 0; $rejected = 0; $qualitySum = 0.0; $revSum = 0.0;
        foreach ($rows as $r) {
            if ((int)$r['on_time']) $onTime++;
            if ((int)$r['rejected']) $rejected++;
            $qualitySum += (float)$r['quality_score'];
            $revSum += (float)$r['revision_count'];
        }
        $completionRate = round((($total - $rejected) / $total) * 100);
        $onTimeRate = round(($onTime / $total) * 100);
        $avgQuality = round($qualitySum / $total);
        $avgRevisions = round($revSum / $total, 1);
        $revScore = max(0, 100 - $avgRevisions * 18);
        $taskScore = min(100, round($completionRate * 0.25 + $onTimeRate * 0.20 + $avgQuality * 0.30 + $revScore * 0.25));
    }

    $maiStmt = $pdo->prepare("SELECT score, max_score, status FROM mai_report_sessions WHERE account_manager_id = :id AND score IS NOT NULL AND max_score IS NOT NULL AND max_score > 0");
    $maiStmt->execute([':id' => $managerId]);
    $maiRows = $maiStmt->fetchAll(PDO::FETCH_ASSOC);
    $maiScore = null;
    if (count($maiRows) > 0) {
        $sumPct = 0.0; $weight = 0;
        foreach ($maiRows as $m) {
            $w = ($m['status'] === 'missed') ? 2 : 1;
            $sumPct += ((float)$m['score'] / (float)$m['max_score'] * 100) * $w;
            $weight += $w;
        }
        $maiScore = round($sumPct / $weight);
    }

    $score = $total === 0
        ? ($maiScore ?? 0)
        : ($maiScore !== null ? round($taskScore * 0.7 + $maiScore * 0.3) : $taskScore);

    // Late work: their own briefs past the due date, and reviews waiting more than one working day (am-late-lib.php, same as countOverdueTasks() in app.jsx).
    $overdueCount = am_late_count(am_late_tasks($pdo, $managerEmail));
    $score = max(0, $score - min(40, $overdueCount * 8));

    return ['score' => (int)$score, 'overdue' => $overdueCount];
}

// Score-gated payout — a low score means the commission isn't earned at
// all, not just docked a little:
//   <=60 -> 0%, 60-80 -> 50%, 80-90 -> 75%, >90 -> 100%
function commission_multiplier(int $score): float {
    if ($score <= 60) return 0.0;
    if ($score <= 80) return 0.5;
    if ($score <= 90) return 0.75;
    return 1.0;
}

/** One person's management commission in the running period, totals only (no client, no percentage), or null when they have none. Same numbers as the card on their profile in Team. */
function commission_my_totals(PDO $pdo, array $member, DateTime $now): ?array {
    $y = (int)$now->format('Y'); $m = (int)$now->format('n'); $sum = 0.0; $exp = 0.0; $label = ''; $any = false;
    foreach ($pdo->query("SELECT name, account_manager_commissions FROM clients WHERE account_manager_commissions IS NOT NULL AND account_manager_commissions <> '' AND account_manager_commissions <> '{}'")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $all = json_decode((string)$c['account_manager_commissions'], true) ?: []; $t = $all[$member['id']] ?? null; $pct = is_array($t) ? (float)($t['percentage'] ?? 0) : 0; if ($pct <= 0) continue;
        $any = true; $q = ($t['cycle'] ?? 'monthly') === 'quarterly'; $sm = $q ? intdiv($m - 1, 3) * 3 + 1 : $m; $tz = $now->getTimezone();
        $a = new DateTime(sprintf('%04d-%02d-01', $y, $sm), $tz); $b = (clone $a)->modify($q ? '+3 months' : '+1 month'); if ($label === '') $label = $q ? 'Q' . (intdiv($sm - 1, 3) + 1) . " $y" : $a->format('F Y');
        $paid = rows_total(client_payments_rows($pdo, $c['name'], $a, $b))['EGP'] ?? 0;
        $s = is_array($all['_sales'] ?? null) ? $all['_sales'] : [];
        if ((string)($s['member_id'] ?? '') === (string)$member['id'] && (float)($s['percentage'] ?? 0) > 0)   // sales first, then management
            $paid -= rows_total(array_values(array_filter(sales_rows($s, client_payments_rows($pdo, $c['name'], new DateTime('2000-01-01'), $b)), fn($r) => $r['date'] >= $a->format('Y-m-d'))))['EGP'] ?? 0;
        $e = max(0, $paid) * $pct / 100; $sum += $e; $exp += $e / min(1, max(1, $now->getTimestamp() - $a->getTimestamp()) / ($b->getTimestamp() - $a->getTimestamp()));
    }
    if (!$any) return null;
    $sc = calc_am_score($pdo, (string)$member['id'], (string)$member['email']); $rate = commission_multiplier($sc['score']);
    return ['label' => $label, 'so_far' => round($sum), 'expected' => round($exp), 'rate' => (int)round($rate * 100), 'score' => $sc['score'], 'payout' => round($exp * $rate)];
}
/** One person's sales commission this month and last month, totals only, or null when no client gives them one. In full: the score never changes it. */
function commission_my_sales(PDO $pdo, array $member, DateTime $now): ?array {
    $tz = $now->getTimezone(); $a = new DateTime($now->format('Y-m-01'), $tz); $b = (clone $a)->modify('+1 month'); $p = (clone $a)->modify('-1 month'); $sum = 0.0; $last = 0.0; $any = false;
    foreach ($pdo->query("SELECT name, account_manager_commissions FROM clients WHERE account_manager_commissions LIKE '%_sales%'")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $s = (json_decode((string)$c['account_manager_commissions'], true) ?: [])['_sales'] ?? null; $pct = is_array($s) ? (float)($s['percentage'] ?? 0) : 0;
        if ($pct <= 0 || (string)($s['member_id'] ?? '') !== (string)$member['id']) continue; $any = true;
        foreach (sales_rows($s, client_payments_rows($pdo, $c['name'], new DateTime('2000-01-01'), $b)) as $r) { if ($r['cur'] !== 'EGP') continue;
            if ($r['date'] >= $a->format('Y-m-d')) $sum += $r['amount'] * $pct / 100; elseif ($r['date'] >= $p->format('Y-m-d')) $last += $r['amount'] * $pct / 100; }
    }
    return $any ? ['label' => $a->format('F Y'), 'so_far' => round($sum), 'paid_on' => $b->format('Y-m-d'), 'last_label' => $p->format('F Y'), 'last' => round($last)] : null;
}
