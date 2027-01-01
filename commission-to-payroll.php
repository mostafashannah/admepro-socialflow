<?php
/**
 * Commissions already saved as their own paid salary lines: move them into the payroll. On the server only.
 *   php commission-to-payroll.php                          show them, change nothing
 *   php commission-to-payroll.php apply                    remove those lines (an undo file is saved first); the payroll then takes them
 *   php commission-to-payroll.php undo /root/commissions-….json
 * Taken: lines made by commission-cron.php from 1 January 2027, in EGP, not changed by hand. Someone without a monthly payroll: the line stays, as money owed instead of paid.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php'; require_once __DIR__ . '/commission-payroll-lib.php';
$pdo = authPdo(); $mode = $argv[1] ?? '';
if (!cp_ready($pdo)) exit("Run this first: sudo mysql socialflow < vps-migration/migration-payroll-commissions.sql\nNothing was changed.\n");
if ($mode === 'undo') {
    $n = 0; foreach (json_decode(is_file($argv[2] ?? '') ? (string)file_get_contents($argv[2]) : '', true) ?: exit("No undo file there. Nothing was changed.\n") as $r) {
        $c = array_keys($r); $q = $pdo->prepare("REPLACE INTO expenses (`" . implode('`,`', $c) . "`) VALUES (" . implode(',', array_fill(0, count($c), '?')) . ")"); $q->execute(array_values($r)); $n++; }
    exit("$n line(s) put back.\n");
}
$q = $pdo->prepare("SELECT e.* FROM expenses e WHERE e.type = 'out' AND e.category = 'salaries' AND e.description LIKE 'Commission —%' AND e.date >= ? AND COALESCE(e.currency,'EGP') = 'EGP' AND COALESCE(e.outstanding_kind,'') = '' ORDER BY e.description"); $q->execute([CP_FROM]);
$ev = $pdo->prepare("SELECT amount FROM team_member_events WHERE team_member_id = ? AND title = ? AND event_type = 'commission' AND recorded_by = ? LIMIT 1"); $mm = $pdo->prepare("SELECT name, salary, status FROM team_members WHERE id = ?");
$take = []; $owed = []; $sum = 0;
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $e) {
    $mm->execute([$e['team_member_id']]); $m = $mm->fetch(PDO::FETCH_ASSOC) ?: []; $ev->execute([$e['team_member_id'], $e['description'], CP_BY]); $a = $ev->fetchColumn();
    $why = $a === false ? 'not made by the commission job' : (abs((float)$a - (float)$e['amount']) > 0.01 ? 'the amount was changed by hand' : ''); $pay = cp_has_payroll($m);
    echo ($why !== '' ? '  KEEP  ' : ($pay ? '  MOVE  ' : '  OWED  ')) . ($m['name'] ?? 'Unknown') . ': EGP ' . number_format((float)$e['amount'], 2) . "  {$e['description']}" . ($why !== '' ? "  ($why)" : ($pay ? '' : '  (no monthly payroll: stays here as money owed, not as paid)')) . "\n";
    if ($why !== '') continue; if ($pay) { $take[] = $e; $sum += (float)$e['amount']; } else $owed[] = $e;
}
echo count($take) . ' line(s), EGP ' . number_format($sum, 2) . ", go to the payroll.\n";
if ($mode !== 'apply') exit("PREVIEW ONLY. Nothing was changed.\n"); if (!$take && !$owed) exit;
$f = (is_writable('/root') ? '/root' : sys_get_temp_dir()) . '/commissions-' . date('Ymd-His') . '.json'; if (!file_put_contents($f, json_encode(array_merge($take, $owed), JSON_UNESCAPED_UNICODE))) exit("The undo file could not be written. Nothing was changed.\n"); chmod($f, 0600);
$pdo->beginTransaction(); $d = $pdo->prepare("DELETE FROM expenses WHERE id = ?"); foreach ($take as $e) $d->execute([$e['id']]);
$o = $pdo->prepare("UPDATE expenses SET method = 'Outstanding', outstanding_kind = 'team_member', outstanding_status = 'outstanding', outstanding_total_payable = amount, outstanding_principal_amount = amount WHERE id = ?"); foreach ($owed as $e) $o->execute([$e['id']]); $pdo->commit();
echo "DONE. They will be inside the next payroll.\nTo put them back: php commission-to-payroll.php undo $f\n";
