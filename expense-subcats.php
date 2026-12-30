<?php
// Sorts the expenses saved under General (and Other) into the right category and sub-category, as Mostafa approved on 30 Dec 2026.
//   php expense-subcats.php              shows every line before and after, changes nothing
//   php expense-subcats.php apply        does it, and writes an undo file
//   php expense-subcats.php undo FILE    puts everything back
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php';
$pdo = authPdo(); $mode = (string)($argv[1] ?? '');
if (!in_array($mode, ['', 'apply', 'undo'], true)) exit("Use: php expense-subcats.php   |   apply   |   undo FILE\n");
if (!$pdo->query("SHOW COLUMNS FROM expenses LIKE 'sub_category'")->fetch()) { echo "The sub_category column is not there yet.\n"; if ($mode !== '') exit(1); $has = false; } else $has = true;
$log = function (string $t) use ($pdo) { try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Expenses sorted', 'finance', ?, 'success', 'expense-subcats.php')")->execute([$t]); } catch (Throwable $e) {} };
if ($mode === 'undo') {
    $f = (string)($argv[2] ?? ''); $rows = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; if (!is_array($rows) || !$rows) exit("Which undo file? php expense-subcats.php undo /root/expenses-….json\n");
    // Only lines that are still as this script left them: a line somebody changed later keeps that change.
    $q = $pdo->prepare("UPDATE expenses SET category = ?, sub_category = ? WHERE id = ? AND category = ? AND sub_category <=> ?"); $n = 0; $pdo->beginTransaction();
    foreach ($rows as $r) { $q->execute([$r['from'][0], $r['from'][1], $r['id'], $r['to'][0], $r['to'][1]]); $n += $q->rowCount(); }
    $pdo->commit(); $log("Undo: $n lines put back"); exit("$n of " . count($rows) . " lines put back" . ($n < count($rows) ? '; the others were changed or deleted since, so they were left alone' : '') . ".\n");
}
const T = 'Transport'; const S = 'Shoot expenses'; const D = 'Delivery & pickup'; const G = 'Government & legal'; const B = 'Bank & transfer fees'; const C = 'Cleaning & maintenance'; const F = 'Buffet & drinks';
const RULES = [   // first match wins: [description, category, sub-category]
    ['/^monay$/iu', 'general', S], ['/^(adeeb|شمس)$/iu', 'general', T], ['/^(shady|مصطف[يى] النادي)$/iu', 'salaries', null], ['/^token update$/iu', 'general', G], ['/^cash exp$/iu', 'general', B], ['/^مصروفات$/u', 'general', null],
    ['/partner withdrawal.*malek/iu', 'partner_mostafa', null], ['/timi.*shams.*shady.*ramadan/iu', 'salaries', null],
    ['/سجل|مستخرج|توكيل|ضرائب|commercial register|tax authority/iu', 'general', G],
    ['/شحن\s+(نت|باقة|موبايل|خط)|باقة|نت ارضي|(تليفون|خط) ارضي|vodafone (bill|month)|landline|internet|mobile package/iu', 'rent', null],
    ['/كهربا(?!ئي)|بواب|electricity|doorman/iu', 'rent', null],
    ['/(مصاريف|بريك|انتقالات) تصوير|shoot transport/iu', 'general', S],
    ['/مصاريف تحويل|رسوم|(transfer|withdrawal) fee/iu', 'general', B],
    ['/انبوبة|سباكة|carpet cleaning|nodust/iu', 'general', C],
    ['/بوفي[ةه]|(^|\s)بن(\s|$)|fetar|\bbuffet\b|coffee|nescafe|\bmilk\b|^water|مياه|شاي|قهوة|سكر|لبن/iu', 'office_supplies', F],
    ['/انتقالات|مواصلات|^transport|^uber$/iu', 'general', T],
    ['/deliver|pickup|courier|handover|توصيل|استلام/iu', 'general', D],
    ['/salaries|مرتبات|eid gift/iu', 'salaries', null], ['/ahmed ads/iu', 'ads', null], ['/\bhost(ing)?\b|domain renewal|higgsfield/iu', 'tools', null],
    ['/استاند|hard drive|router|\bmic\b|office expenses|بطارية|ورق/iu', 'office_supplies', null], ['/^visa card$/iu', 'debt_repayment', null],
];
$names = ['salaries' => 'Salaries & Payroll', 'rent' => 'Rent & Utilities', 'general' => 'General', 'office_supplies' => 'Office Supplies', 'partner_mostafa' => 'Partner Withdrawal — Mostafa', 'ads' => 'Ad Spend', 'tools' => 'Tools & Software', 'debt_repayment' => 'Debt Repayment', 'other' => 'Other'];
$show = fn($c, $s) => ($names[$c] ?? $c) . ($s ? " > $s" : ''); $pad = fn(string $s, int $w) => $s . str_repeat(' ', max(1, $w - mb_strlen($s))); $n = fn($v) => number_format((float)$v);
$rows = $pdo->query("SELECT id, category, " . ($has ? 'sub_category' : 'NULL AS sub_category') . ", description, amount, currency, date FROM expenses WHERE COALESCE(type,'out') = 'out' AND category IN ('general','other','office_supplies') ORDER BY date, id")->fetchAll(PDO::FETCH_ASSOC);
$plan = []; $same = [];
foreach ($rows as $r) {
    if ($r['sub_category']) continue; $d = trim((string)$r['description']); $to = null; foreach (RULES as [$re, $c, $s]) if (preg_match($re, $d)) { $to = [$c, $s]; break; }
    if ($r['category'] === 'office_supplies' && ($to[1] ?? '') !== F) continue;   // lines already in Office Supplies: only buffet items get their sub-category, nothing leaves
    if (!$to || ($to[0] === $r['category'] && !$to[1])) { $same[] = $r; continue; }
    $plan[$show(...$to)][] = $r + ['to' => $to];
}
ksort($plan); $all = 0; $sum = 0.0;
foreach ($plan as $t => $list) { $x = array_sum(array_column($list, 'amount')); $all += count($list); $sum += $x; echo "\n=== $t: " . count($list) . ' lines, ' . $n($x) . " ===\n"; foreach ($list as $r) echo '   ' . substr((string)$r['date'], 0, 10) . '  ' . $pad($n($r['amount']) . ($r['currency'] && $r['currency'] !== 'EGP' ? ' ' . $r['currency'] : ''), 11) . $pad($names[$r['category']] ?? $r['category'], 17) . trim((string)$r['description']) . "\n"; }
if ($same) { echo "\n=== STAYS AS IT IS, no sub-category: " . count($same) . ' lines, ' . $n(array_sum(array_column($same, 'amount'))) . " ===\n"; foreach ($same as $r) echo '   ' . substr((string)$r['date'], 0, 10) . '  ' . $pad($n($r['amount']), 11) . $pad($names[$r['category']] ?? $r['category'], 17) . trim((string)$r['description']) . "\n"; }
echo "\n$all lines to sort, " . $n($sum) . ". Amounts, dates and descriptions never change.\n";
if ($mode !== 'apply') exit("NOTHING WAS CHANGED. To do it: php expense-subcats.php apply\n");
if (!$all) exit("Nothing to do.\n");
$undo = []; foreach ($plan as $list) foreach ($list as $r) $undo[] = ['id' => $r['id'], 'from' => [$r['category'], $r['sub_category']], 'to' => $r['to']];
$f = (is_writable('/root') ? '/root' : sys_get_temp_dir()) . '/expenses-' . date('Ymd-His') . '.json'; if (file_put_contents($f, json_encode($undo, JSON_UNESCAPED_UNICODE)) === false) exit("The undo file could not be written, so nothing was changed.\n"); chmod($f, 0600);
$q = $pdo->prepare("UPDATE expenses SET category = ?, sub_category = ? WHERE id = ? AND category = ?"); $k = 0;
try { $pdo->beginTransaction(); foreach ($undo as $u) { $q->execute([$u['to'][0], $u['to'][1], $u['id'], $u['from'][0]]); $k += $q->rowCount(); } $pdo->commit(); } catch (Throwable $e) { $pdo->rollBack(); exit("Stopped, nothing was changed: " . $e->getMessage() . "\n"); }
$log("$k lines sorted into categories and sub-categories"); echo "DONE: $k lines sorted.\nTo put everything back: php expense-subcats.php undo $f\n";
