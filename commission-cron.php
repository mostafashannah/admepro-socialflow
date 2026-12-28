<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * commission-cron.php — daily cron that auto-creates a Commission career
 * event (+ linked Salaries & Payroll expense) for every account manager
 * with commission terms set on a client, at the end of each commission
 * cycle (monthly or quarterly).
 *
 * Setup (same pattern as meta-insights-cron.php):
 *   Cron command: php /var/www/socialflow/commission-cron.php
 *   Schedule: once daily, e.g. 0 3 * * *
 *
 * Preview (writes nothing): php commission-cron.php dry             what the next 1st of the month would pay, from the payments so far
 *                           php commission-cron.php dry 2027-01-01  the same for a given 1st
 *
 * Two kinds: MANAGEMENT commission (scaled by the manager's score) and SALES commission (for who brought the client, no score).
 * A payment that gives someone a sales commission gives the same person no management commission.
 *
 * Only actually does anything on the FIRST DAY of a new cycle (the 1st of
 * every month for "monthly" managers; the 1st of Jan/Apr/Jul/Oct for
 * "quarterly" managers) — every other day it's a no-op. Idempotent: skips
 * a client/manager/cycle combo that already has a matching event, so
 * re-running the same day twice (or a missed day caught up later) never
 * double-pays.
 */

// CLI-only — this script writes real payroll/financial records and has no
// authentication of its own, so it must never be reachable over plain HTTP
// (this file sits in the public web root alongside the app, like every
// other *-cron.php).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/am-late-lib.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

$dry = ($argv[1] ?? '') === 'dry';
$today = $dry ? new DateTime(($argv[2] ?? '') ?: 'first day of next month') : new DateTime('today');
$today->setTime(0, 0, 0);
$dayOfMonth = (int)$today->format('j');
$monthNum = (int)$today->format('n');

$isMonthlyTrigger = ($dayOfMonth === 1);
$isQuarterlyTrigger = ($dayOfMonth === 1 && in_array($monthNum, [1,4,7,10], true));

if (!$isMonthlyTrigger && !$isQuarterlyTrigger) {
    echo "Not the 1st of a cycle — nothing to do today.\n";
    exit;
}

// Previous calendar month range [start, end)
$prevMonthStart = (clone $today)->modify('first day of last month')->setTime(0,0,0);
$thisMonthStart = (clone $today)->modify('first day of this month')->setTime(0,0,0);

// Previous calendar quarter range [start, end)
$qStartMonth = intdiv($monthNum - 1, 3) * 3 + 1; // this quarter's start month (1,4,7,10)
$thisQuarterStart = new DateTime("{$today->format('Y')}-" . str_pad($qStartMonth, 2, '0', STR_PAD_LEFT) . "-01");
$prevQuarterStart = (clone $thisQuarterStart)->modify('-3 months');

/** Every payment of this client in the period: [['date' => '2026-12-03', 'cur' => 'EGP', 'amount' => 1000.0], …]. */
function client_payments_rows(PDO $pdo, string $clientName, DateTime $start, DateTime $end): array {
    $s = $start->format('Y-m-d H:i:s');
    $e = $end->format('Y-m-d H:i:s');
    $out = [];
    $add = function ($cur, $amt, $date) use (&$out) { $out[] = ['date' => substr((string)$date, 0, 10), 'cur' => strtoupper(trim((string)$cur)) ?: 'EGP', 'amount' => (float)$amt]; };

    // Invoice payments: by the invoice id, or by its number for old payments without one. Each payment is counted once even when two invoices share a number.
    $stmt = $pdo->prepare(
        "SELECT p.id, MAX(p.payment_date) AS d, MAX(p.amount) AS amount, MAX(COALESCE(NULLIF(i.currency,''),'USD')) AS currency FROM payments p
         JOIN invoices i ON CONVERT(i.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_id USING utf8mb4) COLLATE utf8mb4_unicode_ci
              OR ((p.invoice_id IS NULL OR p.invoice_id = '') AND CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci)
         WHERE i.client_name = :name AND p.payment_date >= :s AND p.payment_date < :e GROUP BY p.id"
    );
    $stmt->execute([':name'=>$clientName, ':s'=>$s, ':e'=>$e]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $add($r['currency'], $r['amount'], $r['d']);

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
        "SELECT date AS d, description, amount, currency FROM expenses
         WHERE type = 'in' AND category = 'client_payment' AND date >= :s AND date < :e"
    );
    $stmt->execute([':s'=>$s, ':e'=>$e]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) if ($clean($r['description']) === mb_strtolower(trim($clientName))) $add($r['currency'], $r['amount'], $r['d']);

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

$clients = $pdo->query(
    "SELECT id, name, account_manager_commissions FROM clients
     WHERE account_manager_commissions IS NOT NULL AND account_manager_commissions <> '' AND account_manager_commissions <> '{}'"
)->fetchAll(PDO::FETCH_ASSOC);

$eventExists = $pdo->prepare(
    "SELECT COUNT(*) FROM team_member_events WHERE team_member_id = :mid AND event_type = 'commission' AND title = :title"
);
$insertEvent = $pdo->prepare(
    "INSERT INTO team_member_events (id, team_member_id, team_member_name, event_type, title, amount, effective_date, notes, recorded_by)
     VALUES (UUID(), :mid, :mname, 'commission', :title, :amount, :eff, :notes, 'System (Commission Cron)')"
);
$insertExpense = $pdo->prepare(
    "INSERT INTO expenses (id, type, category, description, amount, currency, date, team_member_id, source)
     VALUES (UUID(), 'out', 'salaries', :desc, :amount, :cur, :date, :mid, 'app')"
);

$teamStmt = $pdo->prepare("SELECT id, name, email FROM team_members WHERE id = :id");

$created = 0;
if ($dry) echo "PREVIEW for {$today->format('j F Y')}. Nothing is saved.\n";
/** Saves one commission (career event + salary expense), once. */
$pay = function (array $manager, string $title, float $amount, string $cur, string $notes) use (&$created, $dry, $today, $eventExists, $insertEvent, $insertExpense) {
    $eventExists->execute([':mid' => $manager['id'], ':title' => $title]);
    $already = (int)$eventExists->fetchColumn() > 0;
    if ($dry) { echo "  {$manager['name']}: {$cur} " . number_format($amount, 2) . "  {$title}" . ($already ? '  (already created)' : '') . "\n      {$notes}\n"; if (!$already) $created++; return; }
    if ($already) return; // already created — idempotent
    $insertEvent->execute([':mid' => $manager['id'], ':mname' => $manager['name'], ':title' => $title, ':amount' => $amount, ':eff' => $today->format('Y-m-d'), ':notes' => $notes]);
    $insertExpense->execute([':desc' => $title, ':amount' => $amount, ':cur' => $cur, ':date' => $today->format('Y-m-d'), ':mid' => $manager['id']]);
    $created++;
};
foreach ($clients as $client) {
    $commissions = json_decode($client['account_manager_commissions'] ?? '{}', true) ?: [];
    $sales = is_array($commissions['_sales'] ?? null) ? $commissions['_sales'] : [];
    unset($commissions['_sales']);
    $salesMember = (string)($sales['member_id'] ?? ''); $salesPct = (float)($sales['percentage'] ?? 0);
    // Every payment up to now that earns the sales commission.
    $salesHits = $salesMember !== '' && $salesPct > 0 ? sales_rows($sales, client_payments_rows($pdo, $client['name'], new DateTime('2000-01-01'), $thisMonthStart)) : [];
    $within = fn(array $rows, DateTime $a, DateTime $b) => array_values(array_filter($rows, fn($r) => $r['date'] >= $a->format('Y-m-d') && $r['date'] < $b->format('Y-m-d')));

    // SALES commission: monthly, in full, whatever the score is.
    if ($isMonthlyTrigger && ($hits = $within($salesHits, $prevMonthStart, $thisMonthStart))) {
        $teamStmt->execute([':id' => $salesMember]);
        if ($seller = $teamStmt->fetch(PDO::FETCH_ASSOC)) foreach (rows_total($hits) as $cur => $total) {
            $amount = round($total * $salesPct / 100, 2); if ($amount <= 0) continue;
            $label = $prevMonthStart->format('F Y');
            $what = ['all' => 'every payment', 'months' => 'first ' . max(1, (int)($sales['months'] ?? 1)) . ' month(s)'][$sales['basis'] ?? 'first'] ?? 'first payment';
            $pay($seller, "Commission — {$client['name']} (sales, {$label})" . ($cur === 'EGP' ? '' : " · {$cur}"), $amount, $cur,
                "Sales commission ({$what}): {$salesPct}% of {$cur} " . number_format($total, 2) . " paid in {$label}. Not affected by the score.");
        }
    }

    foreach ($commissions as $managerId => $terms) {
        $pct = (float)($terms['percentage'] ?? 0);
        $cycle = ($terms['cycle'] ?? 'monthly') === 'quarterly' ? 'quarterly' : 'monthly';
        if ($pct <= 0) continue;
        if ($cycle === 'monthly' && !$isMonthlyTrigger) continue;
        if ($cycle === 'quarterly' && !$isQuarterlyTrigger) continue;

        $start = $cycle === 'quarterly' ? $prevQuarterStart : $prevMonthStart;
        $end   = $cycle === 'quarterly' ? $thisQuarterStart : $thisMonthStart;
        $cycleLabel = $cycle === 'quarterly'
            ? 'Q' . (intdiv(((int)$start->format('n')) - 1, 3) + 1) . ' ' . $start->format('Y')
            : $start->format('F Y');

        $rows = client_payments_rows($pdo, $client['name'], $start, $end);
        $totals = rows_total($rows);
        // Sales first, then management: what already gives this person a sales commission is taken out here.
        $sold = (string)$managerId === $salesMember ? rows_total($within($salesHits, $start, $end)) : [];
        foreach ($sold as $cur => $t) $totals[$cur] = round(($totals[$cur] ?? 0) - $t, 2);
        if (!array_filter($totals, fn($t) => $t > 0)) continue;

        $teamStmt->execute([':id'=>$managerId]);
        $manager = $teamStmt->fetch(PDO::FETCH_ASSOC);
        if (!$manager) continue;

        $scoreInfo = calc_am_score($pdo, $managerId, $manager['email'] ?? '');
        $multiplier = commission_multiplier($scoreInfo['score']);

        // One commission per currency the client paid in (normally just EGP).
        foreach ($totals as $cur => $total) {
            $rawCommission = round($total * $pct / 100, 2);
            $commission = round($rawCommission * $multiplier, 2);
            if ($dry && $commission <= 0 && $rawCommission > 0) echo "  {$manager['name']}: {$cur} 0.00  Commission — {$client['name']} ({$cycleLabel})\n      score {$scoreInfo['score']}, {$scoreInfo['overdue']} late: 0% of {$cur} " . number_format($rawCommission, 2) . "\n";
            if ($commission <= 0) continue; // nothing paid, or score at or below 60 — commission not earned this cycle

            $title = "Commission — {$client['name']} ({$cycleLabel})" . ($cur === 'EGP' ? '' : " · {$cur}");
            $notes = "{$pct}% of {$cur} " . number_format($total, 2) . " in {$cycleLabel} client payments "
                . "= {$cur} " . number_format($rawCommission, 2) . " raw, scaled to " . number_format($multiplier * 100, 0)
                . "% (score {$scoreInfo['score']}" . ($scoreInfo['overdue'] > 0 ? ", {$scoreInfo['overdue']} overdue task(s)" : "") . ")."
                . (!empty($sold[$cur]) ? " Without {$cur} " . number_format($sold[$cur], 2) . " that gave a sales commission." : '');
            $pay($manager, $title, $commission, $cur, $notes);
        }
    }
}

echo ($dry ? "Would create: " : "Commission events created: ") . "{$created}\n";
