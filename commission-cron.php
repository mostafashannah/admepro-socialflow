<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * commission-cron.php — daily cron that auto-creates a Commission career
 * event (paid inside the monthly payroll, see commission-payroll-lib.php) for every account manager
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
require_once __DIR__ . '/commission-lib.php';   // payments, sales rule, score and rate
require_once __DIR__ . '/commission-payroll-lib.php';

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
    "INSERT INTO expenses (id, type, category, description, amount, currency, date, team_member_id, source, method, outstanding_kind, outstanding_status, outstanding_total_payable, outstanding_principal_amount)
     VALUES (UUID(), 'out', 'salaries', :desc, :amount, :cur, :date, :mid, 'app', 'Outstanding', 'team_member', 'outstanding', :a2, :a3)"
);

$teamStmt = $pdo->prepare("SELECT id, name, email, salary, status FROM team_members WHERE id = :id");

$created = 0;
if ($dry) echo "PREVIEW for {$today->format('j F Y')}. Nothing is saved.\n";
/** Saves one commission, once. It is paid inside the monthly payroll; without a payroll (no salary, or another currency) it is saved as money owed to the person. */
$pay = function (array $manager, string $title, float $amount, string $cur, string $notes) use ($pdo, &$created, $dry, $today, $eventExists, $insertEvent, $insertExpense) {
    $eventExists->execute([':mid' => $manager['id'], ':title' => $title]);
    $already = (int)$eventExists->fetchColumn() > 0; $inPayroll = cp_ready($pdo) && $cur === 'EGP' && cp_has_payroll($manager);
    if ($dry) { echo "  {$manager['name']}: {$cur} " . number_format($amount, 2) . "  {$title}" . ($already ? '  (already created)' : ($inPayroll ? '  (with the payroll)' : '  (owed, no payroll)')) . "\n      {$notes}\n"; if (!$already) $created++; return; }
    if ($already) return; // already created — idempotent
    $insertEvent->execute([':mid' => $manager['id'], ':mname' => $manager['name'], ':title' => $title, ':amount' => $amount, ':eff' => $today->format('Y-m-d'), ':notes' => $notes]);
    if (!$inPayroll) $insertExpense->execute([':a2' => $amount, ':a3' => $amount, ':desc' => $title, ':amount' => $amount, ':cur' => $cur, ':date' => $today->format('Y-m-d'), ':mid' => $manager['id']]);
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
