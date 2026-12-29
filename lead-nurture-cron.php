<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// Karim's slow follow-up of "No answer" leads (rules in lead-nurture-lib.php).
// Crontab:  17 * * * * php /var/www/socialflow/lead-nurture-cron.php >> /var/log/sf-leads.log 2>&1
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pro-lib.php';
require_once __DIR__ . '/growth-lib.php';
require_once __DIR__ . '/lead-nurture-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$tz = new DateTimeZone('Africa/Cairo'); $now = new DateTime('now', $tz); $today = $now->format('Y-m-d');
require_once __DIR__ . '/work-settings-lib.php'; $LC = sf_leads_cfg($pdo);   // Settings → Sales & Leads
if (!$LC['nurture_on']) { echo date('c') . " nurture: switched off in Settings\n"; exit; }
$sendHours = (int)$now->format('G') >= $LC['hour_from'] && (int)$now->format('G') < $LC['hour_to'] && !in_array((int)$now->format('w'), [5, 6], true);
$capFile = sys_get_temp_dir() . "/sf_nurture_wa_$today.txt"; $sentToday = (int)@file_get_contents($capFile); $CAP = $LC['daily_cap'];
$adm = $pdo->query("SELECT id FROM clients WHERE LOWER(TRIM(name)) = 'admepro'")->fetchAll(PDO::FETCH_COLUMN);
$leads = $pdo->query("SELECT id, name, phone, email, notes, tags, client_id, client_name, company FROM leads WHERE status = 'no_answer' AND (converted IS NULL OR converted = 0) AND created_at >= '" . (defined('LEADS_RULES_FROM') ? LEADS_RULES_FROM : '2026-12-20') . "'")->fetchAll(PDO::FETCH_ASSOC);
$upd = $pdo->prepare("UPDATE leads SET tags = ? WHERE id = ?");
$days = fn($from) => (int)floor((strtotime($today) - strtotime($from)) / 86400);
$log = [];
foreach ($leads as $l) {
    $cn = strtolower(trim((string)$l['client_name']));
    if ($cn !== '' ? $cn !== 'admepro' : ($l['client_id'] && !in_array($l['client_id'], $adm, true))) continue;   // a client's lead
    $tags = nurture_tags($l);
    if (in_array('nurture_stop', $tags, true)) continue;
    $since = nurture_tag($tags, 'na_since:');
    if (!$since) { $tags[] = 'na_since:' . $today; $tags[] = 'nurture:0:' . $today; $upd->execute([json_encode($tags, JSON_UNESCAPED_UNICODE), $l['id']]); continue; }   // starts counting today
    $st = explode(':', (string)nurture_tag($tags, 'nurture:')); $step = (int)($st[0] ?? 0); $last = $st[1] ?? $since;
    $age = $days($since);
    $ar = (bool)preg_match('/\p{Arabic}/u', (string)$l['name']);
    $first = trim(explode(' ', trim((string)$l['name']))[0] ?? ''); if ($first === '' || preg_match('/\d/', $first)) $first = $ar ? 'عميلنا' : 'there';
    $d = preg_replace('/\D/', '', (string)$l['phone']); if (preg_match('/^01[0125]\d{8}$/', $d)) $d = '2' . $d;
    $setStep = function (int $n) use (&$tags, $l, $upd, $today) { $tags = nurture_without($tags, ['nurture:']); $tags[] = "nurture:$n:$today"; $upd->execute([json_encode($tags, JSON_UNESCAPED_UNICODE), $l['id']]); };
    $wa = function (string $tpl) use ($d, $ar, $first, &$sentToday, $capFile) {
        [$ok, , $err] = gSendWaTemplate($d, $tpl, $ar ? 'ar' : 'en_US', [$first]);
        if ($ok) { $sentToday++; @file_put_contents($capFile, (string)$sentToday); }
        return [$ok, $err];
    };
    if ($step === 0 && $age >= $LC['wa1_day']) {                                       // 1) WhatsApp follow-up
        if (!$sendHours || $sentToday >= $CAP || strlen($d) < 8) continue;
        [$ok, $err] = $wa('lead_followup');
        nurture_note($pdo, $l['id'], 'whatsapp', $ok ? 'Karim sent the WhatsApp follow-up (template lead_followup).' : 'Karim could NOT send the WhatsApp follow-up: ' . mb_substr((string)$err, 0, 200));
        $setStep(1); $log[] = "{$l['name']}: WA1 " . ($ok ? 'sent' : 'failed');
    } elseif ($step === 1 && $age >= $LC['email_day']) {                                // 2) personal email (if we have one)
        if (!filter_var((string)$l['email'], FILTER_VALIDATE_EMAIL)) { $setStep(2); continue; }
        if (!$sendHours) continue;
        $acts = $pdo->prepare("SELECT content FROM lead_activities WHERE lead_id = ? ORDER BY created_at DESC LIMIT 8"); $acts->execute([$l['id']]);
        $ctx = "Lead: {$l['name']}" . ($l['company'] ? " ({$l['company']})" : '') . "\nNotes: " . mb_substr((string)$l['notes'], 0, 1500) . "\nRecent activity:\n" . implode("\n", array_map(fn($x) => '- ' . mb_substr($x, 0, 200), $acts->fetchAll(PDO::FETCH_COLUMN)));
        [$okC, $txt] = gClaude(['max_tokens' => 800, 'system' => "You are Karim, admepro's sales agent (a social media & marketing agency in Cairo). Write a SHORT, warm, non-pushy follow-up email to a lead we couldn't reach. " . ($ar ? 'Write in Egyptian Arabic.' : 'Write in English.') . " Mention what they were interested in if known; offer a quick call; no prices, no invented facts. Return JSON only: {\"subject\":\"…\",\"body\":\"…\"} (body without signature).",
            'messages' => [['role' => 'user', 'content' => $ctx]]], 90);
        $j = $okC ? json_decode((string)preg_replace('/^[^{]*|[^}]*$/s', '', $txt), true) : null;
        if (!$j || empty($j['subject']) || empty($j['body'])) { $log[] = "{$l['name']}: email draft failed"; continue; }
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#111;direction:' . ($ar ? 'rtl' : 'ltr') . '">' . nl2br(htmlspecialchars($j['body'])) . '<br><br>Karim · admepro<br>0100 037 0140 · <a href="https://admepro.com/">admepro.com</a></div>';
        $ok = function_exists('authSendMail') ? authSendMail($l['email'], mb_substr($j['subject'], 0, 150), $html, 'admepro', 'info@admepro.com') : false;
        if (!$ok && !function_exists('authSendMail')) { require_once __DIR__ . '/auth-lib.php'; $ok = authSendMail($l['email'], mb_substr($j['subject'], 0, 150), $html, 'admepro', 'info@admepro.com'); }
        nurture_note($pdo, $l['id'], 'email', ($ok ? "Karim emailed {$l['email']} — Subject: {$j['subject']}\n" : "Karim could NOT email {$l['email']}\n") . $j['body']);
        $setStep(2); $log[] = "{$l['name']}: email " . ($ok ? 'sent' : 'failed');
    } elseif ($step === 2 && $age >= $LC['wa2_day'] && $days($last) >= 14) {          // 3) last WhatsApp check-in
        if (!$sendHours || $sentToday >= $CAP || strlen($d) < 8) continue;
        [$ok, $err] = $wa('lead_last_check');
        nurture_note($pdo, $l['id'], 'whatsapp', $ok ? 'Karim sent the last WhatsApp check-in (template lead_last_check).' : 'Karim could NOT send the last check-in: ' . mb_substr((string)$err, 0, 200));
        $setStep(3); $log[] = "{$l['name']}: WA2 " . ($ok ? 'sent' : 'failed');
    } elseif ($step === 3 && $days($last) >= $LC['dead_after']) {                          // 4) no reply → Dead
        $tags = nurture_without($tags, ['nurture:', 'na_since:']); $tags[] = 'nurture_stop';
        $pdo->prepare("UPDATE leads SET status = 'dead', tags = ? WHERE id = ?")->execute([json_encode($tags, JSON_UNESCAPED_UNICODE), $l['id']]);
        nurture_note($pdo, $l['id'], 'status_change', 'No reply to any of Karim\'s follow-ups in a month — moved to Dead.');
        $log[] = "{$l['name']}: dead";
    }
}
echo date('c') . ' nurture: ' . count($leads) . ' in No answer' . ($log ? ' | ' . implode('; ', $log) : '') . "\n";
