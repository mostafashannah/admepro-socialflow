<?php
// Read only: did everything move from the lead to the client? Run: php client-from-lead-check.php "Alex Builders"
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php'; require_once __DIR__ . '/auth-lib.php';
$pdo = authPdo(); $name = trim((string)($argv[1] ?? '')); if ($name === '') exit("Use: php client-from-lead-check.php \"Client name\"\n");
$all = function (string $sql, array $a) use ($pdo) { try { $q = $pdo->prepare($sql); $q->execute($a); return $q->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; } };
$c = $all("SELECT * FROM clients WHERE name LIKE ? ORDER BY created_at DESC LIMIT 1", ["%$name%"])[0] ?? null; if (!$c) exit("No client is called \"$name\".\n");
$l = $all("SELECT * FROM leads WHERE tags LIKE ? LIMIT 1", ['%became_client:' . $c['id'] . '%'])[0] ?? null;
$short = fn($v, $n = 90) => mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $n, '…'); $yes = fn($v) => trim((string)$v) !== '' && !in_array(trim((string)$v), ['[]', '{}', 'null'], true);
echo "CLIENT: {$c['name']}  (added " . substr((string)$c['created_at'], 0, 16) . ")\n"; echo $l ? "LEAD:   " . ($l['name'] ?: $l['company']) . "  (created " . substr((string)$l['created_at'], 0, 16) . ")\n" : "LEAD:   no lead is linked to this client\n";
echo "\n1. DETAILS                 on the lead -> on the client\n";
foreach ([['Company', 'company', 'name'], ['Contact', 'name', 'username'], ['Phone', 'phone', 'phone'], ['Email', 'email', 'email'], ['Website', 'website', 'website'], ['Industry', 'industry', 'industry']] as [$t, $a, $b]) {
    $x = $l[$a] ?? ''; $y = $c[$b] ?? ''; echo '   ' . str_pad($t, 10) . ($yes($x) ? $short($x, 40) : '(empty)') . '  ->  ' . ($yes($y) ? $short($y, 40) : '(empty)') . ($yes($x) && !$yes($y) ? '   <- MISSING ON THE CLIENT' : '') . "\n"; }
echo '   Account manager: ' . ($yes($c['account_manager_id'] ?? '') ? implode(', ', array_map(fn($i) => $all("SELECT name FROM team_members WHERE id = ?", [$i])[0]['name'] ?? $i, (array)(json_decode((string)$c['account_manager_id'], true) ?: [$c['account_manager_id']]))) : 'NOT SET') . "\n";
$acts = $l ? $all("SELECT type, content, created_at FROM lead_activities WHERE lead_id = ? ORDER BY created_at", [$l['id']]) : []; $by = array_count_values(array_column($acts, 'type'));
echo "\n2. LEAD HISTORY: " . count($acts) . ' entries' . ($by ? ' (' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($by), $by)) . ')' : '') . "\n";
$mem = $all("SELECT `key`, value, type, updated_at FROM client_memory WHERE client_id = ? ORDER BY `key`", [$c['id']]); $keys = array_column($mem, 'key');
echo "\n3. CLIENT MEMORY: " . count($mem) . " entries\n"; foreach ($mem as $m) echo '   ' . str_pad($m['key'], 26) . $short($m['value']) . "\n";
$real = array_filter($acts, fn($a) => !in_array($a['type'], ['status_change', 'converted'], true) && $yes($a['content'])); $rep = array_filter($real, fn($a) => $a['type'] === 'contact_report');
$need = ['conversion_source' => (bool)$l, 'sales_history' => count($real) > count($rep), 'sales_meeting_reports' => (bool)$rep, 'lead_notes' => $l && $yes($l['notes'] ?? ''), 'deal_value' => $l && (float)($l['value'] ?? 0) > 0, 'services_wanted' => $l && $yes($l['interested_services'] ?? '')];
$miss = array_keys(array_filter($need, fn($v, $k) => $v && !in_array($k, $keys, true), ARRAY_FILTER_USE_BOTH));
$docs = $all("SELECT name, doc_type, char_count FROM client_documents WHERE client_id = ?", [$c['id']]); echo "\n4. DOCUMENTS: " . count($docs) . "\n"; foreach ($docs as $d) echo "   {$d['name']} ({$d['doc_type']}, " . ((int)$d['char_count'] ? 'read' : 'saved, not read') . ")\n";
$k = $all("SELECT summary, industry_context, target_audience FROM client_knowledge WHERE client_id = ? LIMIT 1", [$c['id']])[0] ?? null; echo "\n5. KNOWLEDGE PROFILE: " . ($k ? ($yes($k['summary']) ? $short($k['summary'], 160) : 'exists, but the summary is empty') : 'NOT BUILT') . "\n";
foreach (['quotes' => 'QUOTES', 'invoices' => 'INVOICES', 'projects' => 'PROJECTS', 'subscriptions' => 'SUBSCRIPTIONS'] as $t => $n) echo "6. $n: " . count($all("SELECT id FROM $t WHERE client_id = ?", [$c['id']])) . ($l && in_array($t, ['quotes', 'invoices'], true) && ($x = count($all("SELECT id FROM $t WHERE doc_meta LIKE ? AND (client_id IS NULL OR client_id = '')", ['%' . $l['id'] . '%']))) ? "   <- $x still only on the lead" : '') . "\n";
$sent = array_filter($acts, fn($a) => $a['type'] === 'proposal'); if ($sent && !$docs) $miss[] = count($sent) . ' proposal/quotation file(s)';
echo "\n" . ($miss ? 'NOT MOVED: ' . implode(', ', $miss) : 'Everything the lead had is on the client.') . "\nNothing was changed.\n";
