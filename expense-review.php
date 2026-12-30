<?php
// Read only: goes through every expense in one category (General Expenses unless you name another), suggests where each belongs, and shows what transport costs each month.
// Run: php expense-review.php            (or: php expense-review.php other, or: php expense-review.php transport = every transport line)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php';
$pdo = authPdo(); $list = ($argv[1] ?? '') === 'transport'; $cat = preg_replace('/[^a-z_]/', '', (string)($argv[1] ?? 'general'));
// First match wins. "→" = another category; "+" = stays here, in this sub-category.
const ER_RULES = [
    ['+ Government, tax & legal', '/سجل|مستخرج|توكيل|ضرائب/iu'],
    ['→ Rent & Utilities: phone & internet', '/شحن\s+(نت|باقة|موبايل|خط)|باقة|نت ارضي|(تليفون|خط) ارضي/iu'],
    ['→ Rent & Utilities: rent, power, building', '/كهربا(?!ئي)|بواب/iu'],
    ['+ Shoot expenses', '/(مصاريف|بريك) تصوير/iu'],
    ['→ Office Supplies', '/استاند/iu'],
    ['+ Cleaning & maintenance', '/انبوبة|سباكة/iu'],
    ['+ Bank & transfer fees', '/مصاريف تحويل/iu'],
    ['+ Buffet & drinks', '/بوفي[ةه]|(^|\s)بن(\s|$)|fetar/iu'],
    ['→ Partner Withdrawal', '/partner|withdrawal rb|مسحوبات|سحب شريك/iu'],
    ['+ Bank & transfer fees', '/insta ?pay.*fee|transfer fee|withdrawal fee|bank fee|commission fee|رسوم|عمولة تحويل/iu'],
    ['+ Shoot transport', '/(shoot|shooting|filming|تصوير).*(transport|trans|uber|car|انتقال|مواصلات)|(transport|uber|انتقال|مواصلات).*(shoot|filming|تصوير)/iu'],
    ['+ Transport (entaklat)', '/transport|\buber\b|careem|\bdidi\b|in ?drive|\btaxi\b|\bbus\b|metro|parking|\bfuel\b|petrol|benzin|gasoline|ent[ae]?[kq]al|int[ie][kq]al|entaklat|mowasl|moasl|انتقال|إنتقال|مواصلات|تاكسي|اوبر|أوبر|بنزين|باركنج|جراج/iu'],
    ['+ Delivery & pickup', '/deliver|pick ?up|courier|handover|shipping|shipment|bosta|aramex|mylerz|توصيل|شحن|مندوب|استلام/iu'],
    ['→ Tools & Software', '/freepik|canva|chat ?gpt|openai|claude|anthropic|adobe|capcut|synology|higgsfield|magnific|envato|figma|notion|zoom|hosting|hostinger|\bhost\b|domain|subscription app|google (one|workspace|storage)|icloud|\bcloud\b|vps|elevenlabs|midjourney|kling|runway|استضافة|دومين/iu'],
    ['→ Ad Spend', '/\bads?\b|facebook ad|meta ad|google ad|tiktok ad|boost|campaign budget|إعلان|اعلان/iu'],
    ['→ Salaries & Payroll', '/salar|payroll|bonus|eid gift|overtime|social insurance|مرتب|راتب|مكافأ|عيدية|تأمينات/iu'],
    ['→ Freelancers', '/freelanc|voice ?over|\bvo\b|\bmodel\b|photographer|videographer|فريلانس|مصور|موديل/iu'],
    ['→ Rent & Utilities: rent, power, building', '/\brent\b|electric|doorman|\bgas\b|garbage|villa|إيجار|ايجار|كهرباء|بواب|غاز|زبالة/iu'],
    ['→ Rent & Utilities: phone & internet', '/vodafone|orange|etisalat|\bwe\b|landline|internet|mobile package|top ?-?up|sim card|recharge|فودافون|اتصالات|انترنت|إنترنت|باقة|شحن رصيد/iu'],
    ['+ Buffet & drinks', '/buffet|coffee|nescafe|\btea\b|milk|sugar|\bwater\b|tissue|snack|lunch|dinner|breakfast|\bfood\b|بوفيه|قهوة|شاي|لبن|سكر|مياه|مناديل|غداء|غدا|فطار|أكل/iu'],
    ['+ Cleaning & maintenance', '/clean|carpet|no ?dust|mainten|repair|plumb|\bfix|detergent|نظافة|تنظيف|صيانة|تصليح|سباك|كهربائي/iu'],
    ['+ Government, tax & legal', '/\btax|commercial reg|register|lawyer|notary|licen[sc]e|stamp|syndicate|chamber|ضرائب|سجل تجاري|محامي|توكيل|شهر عقاري|دمغة/iu'],
    ['→ Office Supplies', '/hard ?(drive|disk)|\bssd\b|\bmic\b|router|cable|charger|paper|print|\bink\b|toner|stationer|pens?\b|office (expense|suppl)|furniture|chair|desk|keyboard|mouse|battery|ورق|طباعة|حبر|أدوات مكتب|كابل|بطاري/iu'],
    ['→ Debt Repayment', '/fawry|valu|visa|\bdebt|loan|installment|instalment|قسط|دين|سلف/iu'],
    ['+ Gifts & hospitality', '/\bgift|flowers|cake|birthday|هدية|هدايا|تورتة|ورد/iu'],
];
$sort = function (string $d): string { foreach (ER_RULES as $r) if (preg_match($r[1], $d)) return $r[0]; return '? Not sure: tell me what this is'; };
$key = fn(string $d): string => trim((string)preg_replace(['/\(?\binstall?ment\b\s*\(?\d*\)?/iu', '/\b(month|شهر)\s*\d+\b/iu', '/\b20\d\d\b/u', '/[\s—–\-:,.]+/u'], [' installment ', ' ', ' ', ' '], mb_strtolower($d)));
$out = $pdo->query("SELECT category, description, amount, currency, date FROM expenses WHERE type = 'out' ORDER BY date")->fetchAll(PDO::FETCH_ASSOC);
$n = fn($v) => number_format((float)$v); $pad = fn(string $s, int $w) => $s . str_repeat(' ', max(1, $w - mb_strlen($s)));
$g = []; $tot = 0; $cnt = 0; $trans = []; $cats = []; $lines = [];
foreach ($out as $e) {
    $d = trim((string)$e['description']); $cur = strtoupper((string)($e['currency'] ?: 'EGP')); $s = $d === '' ? '? No description' : $sort($d); $cats[$e['category']] = ($cats[$e['category']] ?? 0) + 1;
    if ($cur === 'EGP' && in_array($s, ['+ Transport (entaklat)', '+ Shoot transport', '+ Delivery & pickup'], true)) { $m = substr((string)$e['date'], 0, 7); $trans[$m][$s] = ($trans[$m][$s] ?? 0) + (float)$e['amount']; $trans[$m]['n'] = ($trans[$m]['n'] ?? 0) + 1; $lines[] = $pad((string)$e['date'], 12) . $pad($n($e['amount']), 9) . $pad((string)$e['category'], 17) . $pad(mb_substr($s, 2, 9), 11) . $d; }
    if ($e['category'] !== $cat) continue;
    $k = $d === '' ? '(empty)' : ($key($d) ?: $d); $r = &$g[$s][$k . ($cur === 'EGP' ? '' : " [$cur]")]; $r = $r ?? ['name' => $d, 'n' => 0, 'sum' => 0.0, 'm' => []]; $r['n']++; $r['sum'] += (float)$e['amount']; $r['m'][substr((string)$e['date'], 0, 7)] = 1; unset($r);
    $cnt++; if ($cur === 'EGP') $tot += (float)$e['amount'];
}
if ($list) { echo "EVERY TRANSPORT, SHOOT AND DELIVERY LINE (EGP)\n" . implode("\n", $lines) . "\n"; $g = []; } else {
echo "EXPENSES IN \"$cat\": $cnt lines, EGP " . $n($tot) . "\nAll categories (lines): "; arsort($cats); echo implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($cats), $cats)) . "\n";
if (!$cnt) echo "Nothing is saved under \"$cat\". Try one of the names above, for example: php expense-review.php other\n";
}
uasort($g, fn($a, $b) => array_sum(array_column($b, 'sum')) <=> array_sum(array_column($a, 'sum')));
foreach (['?' => 'NOT SURE', '→' => 'SUGGESTED: MOVE TO ANOTHER CATEGORY', '+' => 'SUGGESTED: STAYS HERE, AS A SUB-CATEGORY'] as $mark => $title) {
    $part = array_filter($g, fn($k) => mb_substr($k, 0, 1) === $mark, ARRAY_FILTER_USE_KEY); if (!$part) continue; echo "\n=== $title ===\n";
    foreach ($part as $s => $rows) { echo "\n$s  |  " . array_sum(array_column($rows, 'n')) . ' lines, ' . $n(array_sum(array_column($rows, 'sum'))) . "\n"; uasort($rows, fn($a, $b) => [$b['n'], $b['sum']] <=> [$a['n'], $a['sum']]);
        foreach ($rows as $k => $r) { $ms = array_keys($r['m']); sort($ms); echo '   ' . $pad(mb_strimwidth($r['name'], 0, 60, '…'), 62) . $pad($r['n'] . 'x', 6) . $pad($n($r['sum']), 12) . $ms[0] . (count($ms) > 1 ? ' to ' . end($ms) : '') . (str_ends_with((string)$k, ']') ? ' ' . strrchr((string)$k, '[') : '') . "\n"; } }
}
echo "\n=== TRANSPORT EVERY MONTH (EGP, found by description in ALL categories, partner withdrawals left out) ===\n" . $pad('Month', 10) . $pad('Transport', 12) . $pad('Shoots', 12) . $pad('Delivery', 12) . $pad('Total', 12) . "Lines\n";
$sum = [0, 0, 0]; ksort($trans); foreach ($trans as $m => $t) { $v = [$t['+ Transport (entaklat)'] ?? 0, $t['+ Shoot transport'] ?? 0, $t['+ Delivery & pickup'] ?? 0]; foreach ($v as $i => $x) $sum[$i] += $x; echo $pad($m, 10) . $pad($n($v[0]), 12) . $pad($n($v[1]), 12) . $pad($n($v[2]), 12) . $pad($n(array_sum($v)), 12) . $t['n'] . "\n"; }
if ($trans) echo $pad('All', 10) . $pad($n($sum[0]), 12) . $pad($n($sum[1]), 12) . $pad($n($sum[2]), 12) . $pad($n(array_sum($sum)), 12) . "\n" . $pad('Average', 10) . $pad($n($sum[0] / count($trans)), 12) . $pad($n($sum[1] / count($trans)), 12) . $pad($n($sum[2] / count($trans)), 12) . $n(array_sum($sum) / count($trans)) . "  (" . count($trans) . " months)\n";
echo "\nNothing was changed.\n";
