<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library only
// ================================================================
// System health: data-accuracy checks + usage signals, and Pro's improvement suggestions.
// Used by system-health-cron.php (weekly WhatsApp to admins) and by in-app Pro (tool: system_health_report).
// Every check is read-only and wrapped on its own, so one missing table/column never breaks the report.
// ================================================================
require_once __DIR__ . '/config.php';

function shCount(PDO $pdo, string $sql, array $p = []) { try { $s = $pdo->prepare($sql); $s->execute($p); return (int)$s->fetchColumn(); } catch (Throwable $e) { return null; } }
function shList(PDO $pdo, string $sql, array $p = []) { try { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return []; } }

function sfSystemHealth(PDO $pdo) {
    $issues = []; // each: [area, severity (high|medium|low), text, fix]
    $add = function ($area, $sev, $text, $fix) use (&$issues) { $issues[] = ['area' => $area, 'severity' => $sev, 'text' => $text, 'fix' => $fix]; };
    $names = fn($arr, $n = 6) => implode(', ', array_slice($arr, 0, $n)) . (count($arr) > $n ? ' +' . (count($arr) - $n) . ' more' : '');

    // ── Team & payroll accuracy ──
    $noSal = shList($pdo, "SELECT name FROM team_members WHERE status <> 'inactive' AND role NOT IN ('client','admin') AND (salary IS NULL OR salary = '' OR salary = '0')");
    if ($noSal) $add('Payroll', 'high', count($noSal) . ' active member(s) have no salary: ' . $names($noSal), 'Add their salary on Team → profile, so payroll totals are right.');
    $noStart = shList($pdo, "SELECT name FROM team_members WHERE status <> 'inactive' AND role <> 'client' AND (start_date IS NULL OR start_date = '')");
    if ($noStart) $add('Payroll', 'medium', count($noStart) . ' active member(s) have no start date: ' . $names($noStart), 'Add the start date so first-month salary is prorated correctly.');
    $noWa = shList($pdo, "SELECT name FROM team_members WHERE status <> 'inactive' AND role <> 'client' AND (whatsapp_number IS NULL OR whatsapp_number = '')");
    if ($noWa) $add('Team', 'low', count($noWa) . ' active member(s) have no WhatsApp number: ' . $names($noWa), 'Add it so Pro reminders and WhatsApp Pro reach them.');
    $noHours = shList($pdo, "SELECT tm.name FROM team_members tm WHERE tm.status <> 'inactive' AND tm.role NOT IN ('client','admin','accountant','office_boy')
        AND NOT EXISTS (SELECT 1 FROM time_entries te WHERE LOWER(te.user_email) = LOWER(tm.email) AND te.date >= DATE_FORMAT(CURDATE() - INTERVAL 7 DAY, '%Y-%m-%d'))
        AND NOT EXISTS (SELECT 1 FROM time_logs tl WHERE LOWER(tl.logged_by) = LOWER(tm.email) AND tl.log_date >= DATE_FORMAT(CURDATE() - INTERVAL 7 DAY, '%Y-%m-%d'))");
    if ($noHours) $add('Time tracking', 'high', count($noHours) . ' active member(s) logged NO hours in the last 7 days: ' . $names($noHours), 'Remind them to run the task timer — hours and performance numbers depend on it.');

    // ── Finance accuracy ──
    $n = shCount($pdo, "SELECT COUNT(*) FROM expenses WHERE date >= CURDATE() - INTERVAL 60 DAY AND (category IS NULL OR category = '')");
    if ($n) $add('Finance', 'high', "$n transaction(s) in the last 60 days have no category", 'Categorise them in Finance so reports and profit are accurate.');
    $n = shCount($pdo, "SELECT COUNT(*) FROM expenses WHERE date >= CURDATE() - INTERVAL 60 DAY AND (type IS NULL OR type NOT IN ('in','out'))");
    if ($n) $add('Finance', 'high', "$n transaction(s) have no direction (money in / money out)", 'Fix the type, otherwise income and expenses get mixed.');
    $n = shCount($pdo, "SELECT COUNT(*) FROM expenses WHERE date >= CURDATE() - INTERVAL 60 DAY AND type = 'in' AND category = 'client_payment' AND (description IS NULL OR description = '')");
    if ($n) $add('Finance', 'medium', "$n client payment(s) don't say which client paid", 'Add the client name so client revenue is tracked.');
    $n = shCount($pdo, "SELECT COUNT(*) FROM invoices WHERE status <> 'paid' AND due_date < CURDATE()");
    if ($n) $add('Finance', 'medium', "$n unpaid invoice(s) are past their due date", 'Follow up, or mark them paid if the money already arrived.');

    // ── Content accuracy ──
    $n = shCount($pdo, "SELECT COUNT(*) FROM posts WHERE stage NOT IN ('published','approved','rejected','cancelled') AND scheduled_date IS NOT NULL AND scheduled_date <> '' AND scheduled_date < DATE_FORMAT(CURDATE() - INTERVAL 2 DAY, '%Y-%m-%d')");
    if ($n) $add('Content', 'high', "$n task(s) are more than 2 days past their date and not published", 'Either they were published (move them to Published) or they are really late — check with the team.');
    $quiet = shList($pdo, "SELECT c.name FROM clients c WHERE (c.status IS NULL OR c.status IN ('active','')) AND NOT EXISTS (SELECT 1 FROM posts p WHERE p.client_id = c.id AND p.created_at >= CURDATE() - INTERVAL 14 DAY)");
    if ($quiet) $add('Clients', 'medium', count($quiet) . ' active client(s) had no new tasks in 14 days: ' . $names($quiet), 'Check if they are paused, or plan their next content.');

    // ── Leads accuracy (admepro's own leads only: leads that belong to a client are that client's) ──
    $own = "(((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') AND (category IS NULL OR category IN ('', 'lead'))";
    $n = shCount($pdo, "SELECT COUNT(*) FROM leads WHERE $own AND created_at >= CURDATE() - INTERVAL 30 DAY AND (source IS NULL OR source = '')");
    if ($n) $add('Leads', 'medium', "$n lead(s) from the last 30 days have no source", 'Set the source so you know which channel brings clients.');
    $n = shCount($pdo, "SELECT COUNT(*) FROM (SELECT REPLACE(REPLACE(phone,' ',''),'+','') ph FROM leads WHERE $own AND phone IS NOT NULL AND phone <> '' GROUP BY ph HAVING COUNT(*) > 1) d");
    if ($n) $add('Leads', 'medium', "$n phone number(s) appear on more than one admepro lead (duplicates)", 'Merge the duplicates so lead counts are real.');
    $n = shCount($pdo, "SELECT COUNT(*) FROM leads WHERE $own AND status IN ('new','') AND created_at < NOW() - INTERVAL 2 DAY");
    if ($n) $add('Leads', 'high', "$n admepro lead(s) are still 'new' after 2+ days (no follow-up)", 'Assign and contact them — slow follow-up loses deals.');

    // ── HR ──
    $n = shCount($pdo, "SELECT COUNT(*) FROM leave_requests WHERE status = 'pending' AND created_at < NOW() - INTERVAL 3 DAY");
    if ($n) $add('HR', 'medium', "$n leave/WFH request(s) waiting more than 3 days", 'Approve or reject them (you can ask Pro to do it).');

    $badAbs = shCount($pdo, "SELECT COUNT(*) FROM attendance_records WHERE status = 'absent' AND check_in IS NOT NULL AND check_in <> ''");
    if ($badAbs) $add('Attendance', 'high', "$badAbs attendance day(s) saved as Absent although they have a check-in", 'On the server run: php fix-absent-with-punches.php --apply (turns them to Present and refunds any wrongly deducted vacation).');
    $noOut = shCount($pdo, "SELECT COUNT(*) FROM attendance_records WHERE check_in IS NOT NULL AND check_in <> '' AND (check_out IS NULL OR check_out = '') AND work_date >= CURDATE() - INTERVAL 30 DAY AND work_date < CURDATE()");
    if ($noOut) $add('Attendance', 'low', "$noOut day(s) in the last 30 days have a check-in but no check-out", 'Ask the people to fix them, or correct them in User Management → Attendance.');

    // ── Storage: free space, biggest folders, duplicates, old records (read-only; nothing is deleted here) ──
    $fmt = fn($b) => $b >= 1073741824 ? round($b / 1073741824, 1) . ' GB' : ($b >= 1048576 ? round($b / 1048576) . ' MB' : round($b / 1024) . ' KB');
    $root = defined('STORAGE_ROOT') ? STORAGE_ROOT : __DIR__ . '/uploads';
    try {
        $free = @disk_free_space($root); $total = @disk_total_space($root);
        if ($free !== false && $total) {
            $pct = round($free / $total * 100);
            if ($pct < 10) $add('Storage', 'high', 'Server disk almost full: only ' . $fmt($free) . " free ($pct%)", 'Remove duplicate assets and turn on auto-delete in Settings → System → Storage, or upgrade the server disk.');
            elseif ($pct < 20) $add('Storage', 'medium', 'Server disk getting full: ' . $fmt($free) . " free ($pct%)", 'Clean up duplicates and old files in Settings → System → Storage.');
        }
        if (is_dir($root)) {   // size per top folder (stops after 150,000 files so the check stays fast)
            $sizes = []; $n = 0; $big = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (++$n > 150000) break;
                if (!$f->isFile()) continue;
                $rel = substr($f->getPathname(), strlen($root) + 1); $parts = explode('/', $rel);
                $top = count($parts) > 2 ? $parts[0] . '/' . $parts[1] : $parts[0];
                $sz = $f->getSize(); $sizes[$top] = ($sizes[$top] ?? 0) + $sz;
                if ($sz > 200 * 1048576) $big[] = $rel . ' (' . $fmt($sz) . ')';
            }
            arsort($sizes); $sum = array_sum($sizes);
            if ($sum > 0) $add('Storage', 'low', 'Uploads use ' . $fmt($sum) . ' — biggest: ' . implode(', ', array_map(fn($k, $v) => "$k " . $fmt($v), array_slice(array_keys($sizes), 0, 5), array_slice($sizes, 0, 5))), 'Check whether old campaign/reel files in the biggest folders can be archived or deleted.');
            if ($big) $add('Storage', 'low', count($big) . ' very large file(s) over 200 MB: ' . $names($big, 4), 'Keep only the final versions of big videos; delete drafts.');
        }
    } catch (Throwable $e) {}
    try {
        // Real copies only (same rule as "Scan for Duplicates" in the app): same client, project, name, category and size, or the very same file.
        $seen = []; $dup = 0;
        foreach ($pdo->query("SELECT * FROM assets") as $a) {
            $size = (float)($a['file_size'] ?? 0); $u = (string)($a['file_url'] ?? '');
            $k = $size > 0 ? implode('|', ['f', mb_strtolower(trim((string)$a['name'])), $a['category'] ?? '', $a['client_id'] ?? '', $a['project_id'] ?? '', $size]) : ($u !== '' ? 'u|' . $u : 'id|' . $a['id']);
            if (isset($seen[$k])) $dup++; else $seen[$k] = 1;
        }
        if ($dup > 0) $add('Storage', 'low', "$dup asset(s) are exact copies (same client, name and size)", 'Settings → System → Storage → Scan for Duplicates → Remove.');
    } catch (Throwable $e) {}
    $old = shCount($pdo, "SELECT COUNT(*) FROM activity_logs WHERE created_at < NOW() - INTERVAL 180 DAY");
    if ($old && $old > 20000) $add('Storage', 'low', number_format($old) . ' activity-log rows older than 6 months', 'They slow the System Log down; ask the developer to archive logs older than 6 months.');
    $oldWa = shCount($pdo, "SELECT COUNT(*) FROM whatsapp_send_log WHERE created_at < NOW() - INTERVAL 90 DAY");
    if ($oldWa && $oldWa > 20000) $add('Storage', 'low', number_format($oldWa) . ' WhatsApp send-log rows older than 3 months', 'Safe to archive.');

    // ── System errors (user experience) ──
    try {
        $s = $pdo->query("SELECT action, COUNT(*) n FROM activity_logs WHERE status = 'error' AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY action ORDER BY n DESC LIMIT 5");
        $errs = $s->fetchAll(PDO::FETCH_ASSOC);
        // WhatsApp: say why Meta didn't deliver. Most are people who can't be reached, not a broken connection.
        $why = fn($e) => $e['action'] !== 'WhatsApp delivery failed' ? '' : ' (Meta did not deliver; reasons: ' . implode(', ', array_map(fn($r) => $r['why'] . ' ×' . $r['n'],
            $pdo->query("SELECT SUBSTRING(details, LOCATE(' ', details) + 1, 70) why, COUNT(*) n FROM activity_logs WHERE action = 'WhatsApp delivery failed' AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY why ORDER BY n DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC))) . ')';
        if ($errs) $add('System', 'high', 'Errors in the last 7 days: ' . implode('; ', array_map(fn($e) => $e['action'] . ' ×' . $e['n'] . $why($e), $errs)), 'These break things for the team — fix the top one first.');
    } catch (Throwable $e) {}

    $order = ['high' => 0, 'medium' => 1, 'low' => 2];
    usort($issues, fn($a, $b) => $order[$a['severity']] <=> $order[$b['severity']]);
    return $issues;
}

// Pro writes the improvement suggestions from the findings (short, simple English, WhatsApp-ready).
function sfSystemHealthReport(PDO $pdo, bool $withSuggestions = true) {
    $issues = sfSystemHealth($pdo);
    $lines = array_map(fn($i) => '- [' . strtoupper($i['severity']) . '] ' . $i['area'] . ': ' . $i['text'] . ' → ' . $i['fix'], $issues);
    $raw = $lines ? implode("\n", $lines) : 'No data problems found.';
    $out = ['issues' => $issues, 'summary' => $raw, 'suggestions' => null];
    if ($withSuggestions && defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY) {
        $prompt = "You are Pro, the operations brain of the admepro agency's SocialFlow system. Here are this week's automatic system-health findings:\n\n$raw\n\n"
            . "Write a short WhatsApp report for the admin in simple, friendly English (no markdown headers, short lines). Use only the numbers and reasons above; never guess a cause: "
            . "1) one-line overall health score out of 10 with a light, friendly tone, 2) the 3 most important data fixes (who should do what), "
            . "3) 2-3 concrete ideas to improve the system or the team's experience based on these findings (features, reminders, automations), "
            . "4) end by asking if he wants Pro to start any of them. Max ~15 lines.";
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . ANTHROPIC_API_KEY, 'anthropic-version: 2023-06-01', 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1500, 'messages' => [['role' => 'user', 'content' => $prompt]]])]);
        $r = json_decode((string)curl_exec($ch), true); curl_close($ch); require_once __DIR__ . '/usage-lib.php'; usage_record_claude($r, 'system-health');
        $txt = trim(implode('', array_map(fn($b) => $b['text'] ?? '', $r['content'] ?? [])));
        if ($txt !== '') $out['suggestions'] = $txt;
    }
    return $out;
}
