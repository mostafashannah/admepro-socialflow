<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/**
 * wa-lib.php — WhatsApp's 24-hour rule workaround for TEAM members.
 * Meta only delivers free-text messages within 24h of the person's last message
 * (error 131047 otherwise). Outside that window we resend the same text inside an
 * approved utility template, so team notifications arrive any time.
 *
 * Template (create once in Meta WhatsApp Manager → Message templates, category UTILITY):
 *   name:     team_update   (or set WA_TEAM_TEMPLATE in config.php)
 *   language: English (US) = en_US  (or set WA_TEAM_TEMPLATE_LANG)
 *   body:     SocialFlow update: {{1}}
 */
function waIsWindowError($httpStatus, $response) {
    if ($httpStatus >= 200 && $httpStatus < 300) {
        // Accepted calls can still fail later; only the synchronous error is handled here.
        return false;
    }
    return (bool)preg_match('/131047|131026|re-?engagement|24 ?hours?|outside.*window/i', (string)$response);
}

function waIsTeamNumber(PDO $pdo, $to) {
    $d = preg_replace('/\D/', '', (string)$to);
    if (strlen($d) < 8) return false;
    $tail = substr($d, -9); // last 9 digits ignore +20 / 0 prefixes
    try {
        $st = $pdo->prepare("SELECT 1 FROM team_members WHERE status = 'active' AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(whatsapp_number,''),'+',''),' ',''),'-',''),'(','') LIKE ? LIMIT 1");
        $st->execute(['%' . $tail]);
        if ($st->fetchColumn()) return true;
        $st = $pdo->prepare("SELECT 1 FROM user_profiles up JOIN team_members tm ON tm.email = up.user_email AND tm.status = 'active' WHERE REPLACE(REPLACE(REPLACE(COALESCE(up.whatsapp_number,''),'+',''),' ',''),'-','') LIKE ? LIMIT 1");
        $st->execute(['%' . $tail]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** True when this number messaged us in the last ~23h (free text is allowed). */
function waWindowOpen(PDO $pdo, $to) {
    $tail = substr(preg_replace('/\D/', '', (string)$to), -9);
    if (!empty($GLOBALS['sf_wa_inbound_from']) && substr($GLOBALS['sf_wa_inbound_from'], -9) === $tail) return true;
    try {
        $st = $pdo->prepare("SELECT 1 FROM pro_messages WHERE role = 'user' AND phone LIKE ? AND created_at >= (NOW() - INTERVAL 23 HOUR) LIMIT 1");
        $st->execute(['%' . $tail]);
        if ($st->fetchColumn()) return true;
    } catch (Throwable $e) { return true; } // unknown → try free text first
    // Replies to Mai are kept in her report sessions, not in pro_messages — check those too.
    try {
        $st = $pdo->prepare("SELECT tm.id FROM team_members tm LEFT JOIN user_profiles up ON up.user_email = tm.email
            WHERE tm.status = 'active' AND (REPLACE(REPLACE(REPLACE(COALESCE(tm.whatsapp_number,''),'+',''),' ',''),'-','') LIKE ?
               OR REPLACE(REPLACE(REPLACE(COALESCE(up.whatsapp_number,''),'+',''),' ',''),'-','') LIKE ?) LIMIT 1");
        $st->execute(['%' . $tail, '%' . $tail]);
        $mid = $st->fetchColumn();
        if ($mid) {
            $st = $pdo->prepare("SELECT transcript FROM mai_report_sessions WHERE account_manager_id = ? AND started_at >= (NOW() - INTERVAL 2 DAY) ORDER BY started_at DESC LIMIT 6");
            $st->execute([$mid]);
            $cut = time() - 23 * 3600;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tr) {
                foreach ((json_decode((string)$tr, true) ?: []) as $turn) {
                    if (($turn['role'] ?? '') === 'user' && !empty($turn['at']) && strtotime($turn['at']) >= $cut) return true;
                }
            }
        }
    } catch (Throwable $e) { return true; }
    return false;
}

/** Sends $body to $to as the team template. Returns [ok, httpStatus, response]. */
/** Splits a WhatsApp-style text into sections: a line that is only *Bold* starts a section; the first block is the title. */
function waSections($text) {
    $out = [['head' => '', 'items' => []]];
    foreach (preg_split('/\R/', strip_tags($text)) as $line) {
        $line = trim(preg_replace('/^[•\-\s]+/u', '', trim($line)));
        if ($line === '') continue;
        if (preg_match('/^\*([^*]+)\*:?$/u', $line, $m)) { $out[] = ['head' => trim($m[1]), 'items' => []]; continue; }
        if (preg_match('/^Full details:/i', $line)) continue;
        $out[count($out) - 1]['items'][] = rtrim($line, '.');
    }
    // the title block is kept even when short; other empty sections are dropped
    return array_values(array_filter($out, fn($x, $i) => $i === 0 || $x['items'], ARRAY_FILTER_USE_BOTH));
}
/** One-line version: "Title — greeting ┃ *Tasks:* a · b ┃ *Finance:* c · d". */
function waFlatten(array $sections) {
    $parts = [];
    foreach ($sections as $i => $x) {
        $txt = implode(', ', $x['items']);
        $parts[] = $i === 0 ? trim(($x['head'] ? $x['head'] . ' — ' : '') . $txt) : '*' . $x['head'] . ':* ' . $txt;
    }
    return implode(' ┃ ', array_filter($parts, 'strlen'));
}
function waSendTeamTemplate($to, $body) {
    $name = defined('WA_TEAM_TEMPLATE') && WA_TEAM_TEMPLATE ? WA_TEAM_TEMPLATE : 'team_update';
    $lang = defined('WA_TEAM_TEMPLATE_LANG') && WA_TEAM_TEMPLATE_LANG ? WA_TEAM_TEMPLATE_LANG : 'en_US';
    // Template parameters can't contain new lines/tabs or 4+ spaces, max ~1024 chars.
    $sections = waSections((string)$body);
    $params = null;
    // Structured brief template (optional): keeps each section on its own line.
    // Body in Meta, category Utility, 6 variables:
    //   {{1}}\n\n{{2}}\n\n{{3}}\n\n{{4}}\n\n{{5}}\n\n{{6}}\n\nFull details: socialflow.admepro.com
    if (defined('WA_BRIEF_TEMPLATE') && WA_BRIEF_TEMPLATE && count($sections) >= 3) {
        $name = WA_BRIEF_TEMPLATE;
        $title = array_shift($sections);
        $parts = array_map(fn($x) => ($x['head'] ? '*' . $x['head'] . ':* ' : '') . implode(', ', $x['items']), $sections);
        while (count($parts) > 5) { $last = array_pop($parts); $parts[4] .= ' ┃ ' . $last; }
        while (count($parts) < 5) $parts[] = '—';
        $params = array_merge([($title['head'] ? $title['head'] . ' — ' : '') . implode(' ', $title['items'])], $parts);
    } else {
        $params = [waFlatten($sections)];
    }
    $params = array_map(function ($p) { $p = trim(preg_replace('/\s{2,}/', ' ', $p)) ?: '—'; return mb_strlen($p) > 1000 ? mb_substr($p, 0, 997) . '…' : $p; }, $params);
    $payload = json_encode([
        'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template',
        'template' => ['name' => $name, 'language' => ['code' => $lang],
            'components' => [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => $p], $params)]]],
    ]);
    $ch = curl_init('https://graph.facebook.com/v19.0/' . WA_PHONE_ID . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . WA_ACCESS_TOKEN]]);
    $res = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($status < 200 || $status >= 300) error_log('[wa-lib] team template failed: HTTP ' . $status . ' ' . $res);
    return [$status >= 200 && $status < 300, $status, $res];
}

/**
 * New-lead alert. Used ONLY when a new lead arrives (reply-bot-lib.php, website-lead.php), for the numbers in a client's Lead Notifications
 * and for the account manager it is assigned to. Those numbers are often a client's own phone, not a team member's.
 *   24-hour window open   → the normal message, exactly as before (free)
 *   window closed         → the approved template "new_lead_alert" (paid by Meta), which can be delivered at any time
 *   template not approved / refused → the normal message, exactly as before
 * Settings → Notifications → Delivery rules still decide: "off" and "email" never send a template.
 * Create the template once with: php wa-lead-template.php create      Turn it off with define('WA_LEAD_TEMPLATE', '') in config.php.
 * $f = ['client','name','phone','source','details']; $body = the normal message.
 */
const WA_LEAD_TEMPLATE_BODY = "New lead for *{{1}}*\n\nName: {{2}}\nPhone: {{3}}\nSource: {{4}}\nDetails: {{5}}\n\nPlease contact them as soon as possible. Full details are in SocialFlow.";
function waLeadTemplateName(): string { return defined('WA_LEAD_TEMPLATE') ? (string)WA_LEAD_TEMPLATE : 'new_lead_alert'; }
function waIntlNumber($to): string {   // same rules as sendWhatsAppReply()
    $d = preg_replace('/\D/', '', (string)$to);
    if (strpos($d, '00') === 0) return substr($d, 2);
    return preg_match('/^0\d{10}$/', $d) ? '20' . substr($d, 1) : $d;
}
/** Did this number write to OUR WhatsApp line in the last ~23 h? Team members by their Pro chat, anyone else by the admepro inbox. */
function waLeadWindowOpen(PDO $pdo, string $digits): bool {
    if (waWindowOpen($pdo, $digits)) return true;
    try {
        $st = $pdo->prepare("SELECT 1 FROM customer_messages WHERE channel = 'whatsapp' AND direction = 'in' AND LOWER(TRIM(client_name)) = 'admepro' AND customer_id LIKE ? AND created_at >= (NOW() - INTERVAL 23 HOUR) LIMIT 1");
        $st->execute(['%' . substr($digits, -9)]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) { return false; }
}
function waSendLeadTemplate(string $digits, array $f): array {
    $clean = function ($v, int $max) { $v = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$v))); return $v === '' ? '-' : (mb_strlen($v) > $max ? mb_substr($v, 0, $max - 1) . '…' : $v); };
    $params = [$clean($f['client'] ?? '', 80), $clean($f['name'] ?? '', 80), $clean($f['phone'] ?? '', 30), $clean($f['source'] ?? '', 80), $clean($f['details'] ?? '', 450)];
    $ch = curl_init('https://graph.facebook.com/v19.0/' . WA_PHONE_ID . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . WA_ACCESS_TOKEN],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => '+' . $digits, 'type' => 'template', 'template' => ['name' => waLeadTemplateName(), 'language' => ['code' => 'en_US'],
            'components' => [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => $p], $params)]]]])]);
    $res = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code >= 200 && $code < 300, $code, $res];
}
function waSendLeadAlert(PDO $pdo, $to, string $body, array $f) {
    try {
        require_once __DIR__ . '/notify-rules-lib.php';
        $how = nr_channel('leads'); $digits = waIntlNumber($to);
        if (waLeadTemplateName() !== '' && !in_array($how, ['off', 'email'], true) && defined('WA_PHONE_ID') && WA_PHONE_ID && defined('WA_ACCESS_TOKEN') && WA_ACCESS_TOKEN
            && strlen($digits) >= 8 && !waLeadWindowOpen($pdo, $digits)) {
            [$ok, $code, $res] = waSendLeadTemplate($digits, $f);
            try { $pdo->prepare("INSERT INTO whatsapp_send_log (to_number, body_preview, status, http_status, error_message) VALUES (?, ?, ?, ?, ?)")
                ->execute(['+' . $digits, mb_substr('[lead template] ' . $body, 0, 300), $ok ? 'sent' : 'failed', $code, $ok ? null : mb_substr($res, 0, 500)]); } catch (Throwable $e) {}
            if ($ok) { if ($how === 'both') nr_send_email((string)$to, $body); return true; }
        }
    } catch (Throwable $e) { error_log('[wa-lib] lead alert: ' . $e->getMessage()); }
    return sendWhatsAppReply($to, $body);
}
