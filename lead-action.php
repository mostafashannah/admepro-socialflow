<?php
/**
 * lead-action.php — one-tap actions on a lead (card shortcuts + the Chat reply box).
 * POST {lead_id, action: no_answer | call_later | not_qualified | reply(+text) | brief | meeting(+date "YYYY-MM-DD", time "HH:MM", type office|phone)}
 *   -> {ok, sent, channel, channel_label, text, send_error?, when?}
 * Sends the message the SAME WAY the lead came in (WhatsApp / Instagram / Messenger), Arabic when the customer wrote in Arabic.
 * The app then moves the card / sets the follow-up date and logs the activity.
 * WhatsApp / Instagram / Messenger only allow free text within 24 hours of the customer's last message; outside that window the send is
 * refused by the platform and reported back (sent:false + the reason).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/lead-send-lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$a = authResolve(); $s = $a['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team') { http_response_code(403); echo json_encode(['error' => 'Not allowed']); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST only']); exit; }
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$leadId = preg_replace('/[^A-Za-z0-9-]/', '', (string)($in['lead_id'] ?? '')); $action = (string)($in['action'] ?? '');
if ($leadId === '' || !in_array($action, ['no_answer', 'call_later', 'not_qualified', 'reply', 'brief', 'meeting', 'welcome', 'templates', 'template', 'upload', 'email'], true)) { http_response_code(400); echo json_encode(['error' => 'lead_id and a valid action are required']); exit; }

$pdo = authPdo();
$st = $pdo->prepare("SELECT id, name, phone, email, client_id, client_name, notes FROM leads WHERE id = :id LIMIT 1"); $st->execute([':id' => $leadId]); $lead = $st->fetch(PDO::FETCH_ASSOC);
if (!$lead) { http_response_code(404); echo json_encode(['error' => 'Lead not found']); exit; }
// A client's lead (not admepro's own) is only recorded: no message, brief or meeting is ever sent from here.
// (a lead tagged only with admepro's OWN client record is admepro's, same rule as the Leads page)
$ownClientId = false;
if (trim((string)($lead['client_name'] ?? '')) === '' && trim((string)($lead['client_id'] ?? '')) !== '') {
    try { $oc = $pdo->prepare("SELECT 1 FROM clients WHERE id = :c AND LOWER(TRIM(name)) = 'admepro' LIMIT 1"); $oc->execute([':c' => $lead['client_id']]); $ownClientId = (bool)$oc->fetchColumn(); } catch (Throwable $e) {}
}
if ((trim((string)($lead['client_name'] ?? '')) !== '' && strtolower(trim((string)$lead['client_name'])) !== 'admepro') || (trim((string)($lead['client_name'] ?? '')) === '' && trim((string)($lead['client_id'] ?? '')) !== '' && !$ownClientId)) { http_response_code(403); echo json_encode(['error' => "This lead belongs to a client, so no action can be taken on it from here."]); exit; }
// Email the lead from the lead card (admepro <noreply@admepro.com>; replies go to info@admepro.com and the sender).
if ($action === 'email') {
    $to = trim((string)($in['to'] ?? $lead['email'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { http_response_code(400); echo json_encode(['error' => 'This lead has no valid email address.']); exit; }
    $subject = trim((string)($in['subject'] ?? '')); $body = trim((string)($in['body'] ?? ''));
    if ($subject === '' || $body === '') { http_response_code(400); echo json_encode(['error' => 'Write a subject and a message.']); exit; }
    if (!defined('RESEND_API_KEY') || !RESEND_API_KEY) { echo json_encode(['sent' => false, 'send_error' => 'Email service is not configured.']); exit; }
    $rtl = preg_match('/\p{Arabic}/u', $body);
    $esc = preg_replace('~(https?://[^\s<]+)~', '<a href="$1">$1</a>', htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#111;direction:' . ($rtl ? 'rtl' : 'ltr') . '">' . nl2br($esc)
          . '<br><br>' . htmlspecialchars((string)($s['name'] ?? 'admepro team')) . '<br>admepro · ' . LEAD_AGENCY_PHONE . ' · <a href="https://admepro.com/">admepro.com</a></div>';
    $payload = ['from' => 'admepro <noreply@admepro.com>', 'to' => [$to], 'subject' => mb_substr($subject, 0, 200), 'html' => $html,
                'reply_to' => array_values(array_unique(array_filter(['info@admepro.com', filter_var($s['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null])))];
    $fileNote = '';
    if (!empty($in['file_data'])) {
        if (!preg_match('~^data:([\w/.+-]+);base64,(.+)$~s', (string)$in['file_data'], $fm) || strlen($fm[2]) > 14 * 1024 * 1024) { http_response_code(400); echo json_encode(['error' => 'The attachment must be under 10 MB.']); exit; }
        $fn = preg_replace('~[^\w .()-]+~u', '_', (string)($in['file_name'] ?? 'attachment')) ?: 'attachment';
        $payload['attachments'] = [['filename' => $fn, 'content' => $fm[2]]]; $fileNote = " (attachment: $fn)";
    }
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . RESEND_API_KEY, 'Content-Type: application/json']]);
    $res = curl_exec($ch); $hc = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $ok = $hc >= 200 && $hc < 300; $ej = json_decode((string)$res, true);
    $by = (string)($s['name'] ?? $s['email'] ?? 'team');
    if (!empty($in['no_log']) && $ok) { echo json_encode(['sent' => true], JSON_UNESCAPED_UNICODE); exit; }   // the app logs it itself (shows at once)
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name, author_email) VALUES (UUID(), :l, 'email', :c, :a, :e)")
        ->execute([':l' => $leadId, ':c' => ($ok ? "Email sent to $to$fileNote — Subject: $subject\n" : "Email NOT sent to $to: " . ($ej['message'] ?? "HTTP $hc") . "\nSubject: $subject\n") . mb_substr($body, 0, 3000), ':a' => $by, ':e' => $s['email'] ?? null]); } catch (Throwable $e) {}
    echo json_encode(['sent' => $ok, 'send_error' => $ok ? null : ($ej['message'] ?? "HTTP $hc")], JSON_UNESCAPED_UNICODE); exit;
}
// Attach a file to the lead (e.g. the proposal PDF) — saved only, nothing is sent to the lead.
if ($action === 'upload') {
    if (!preg_match('~^data:(application/pdf|image/(png|jpeg|webp)|application/vnd\.openxmlformats-officedocument\.(presentationml\.presentation|wordprocessingml\.document));base64,(.+)$~s', (string)($in['file_data'] ?? ''), $fm)) { http_response_code(400); echo json_encode(['error' => 'Only PDF, PowerPoint, Word or image files.']); exit; }
    $bin = base64_decode($fm[5], true);
    if ($bin === false || strlen($bin) > 25 * 1024 * 1024) { http_response_code(400); echo json_encode(['error' => 'The file is too large (25 MB max).']); exit; }
    $ext = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$fm[1]] ?? (str_contains($fm[1], 'presentation') ? 'pptx' : 'docx');
    $dir = STORAGE_ROOT . '/socialflow-media/lead-files'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $stored = bin2hex(random_bytes(10)) . '.' . $ext;
    if (@file_put_contents("$dir/$stored", $bin) === false) { http_response_code(500); echo json_encode(['error' => 'Could not save the file.']); exit; }
    echo json_encode(['ok' => true, 'url' => rtrim(STORAGE_PUBLIC_URL, '/') . '/socialflow-media/lead-files/' . $stored, 'name' => preg_replace('~[^\w .()-]+~u', '_', (string)($in['file_name'] ?? "file.$ext"))]); exit;
}
// Approved WhatsApp templates (work any time — no 24-hour window): list them, or send one to this lead.
if ($action === 'templates' || $action === 'template') {
    require_once __DIR__ . '/growth-lib.php';
    if (gWabaId() === '') { echo json_encode(['rows' => [], 'error' => 'Could not find the WhatsApp Business Account of the Pro number. Add WA_WABA_ID to config.php (Meta Business Settings → Accounts → WhatsApp accounts → the account of +20 10 00531842 → ID).']); exit; }
    $ch = curl_init('https://graph.facebook.com/v19.0/' . gWabaId() . '/message_templates?limit=200&fields=name,language,status,category,components');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WA_ACCESS_TOKEN]]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    $rows = [];
    foreach ($j['data'] ?? [] as $t) {
        if (($t['status'] ?? '') !== 'APPROVED') continue;
        $body = ''; $vars = 0; $hdr = '';
        foreach ($t['components'] ?? [] as $cmp) {
            if (($cmp['type'] ?? '') === 'BODY') { $body = (string)($cmp['text'] ?? ''); preg_match_all('/\{\{\d+\}\}/', $body, $m); $vars = count(array_unique($m[0])); }
            if (($cmp['type'] ?? '') === 'HEADER') $hdr = strtolower((string)($cmp['format'] ?? ''));
        }
        $rows[] = ['name' => $t['name'], 'lang' => $t['language'], 'category' => $t['category'] ?? '', 'body' => $body, 'vars' => $vars, 'header' => $hdr];
    }
    if ($action === 'templates') { echo json_encode(['rows' => $rows, 'error' => $j['error']['message'] ?? null], JSON_UNESCAPED_UNICODE); exit; }
    $name = (string)($in['name'] ?? ''); $tpl = null;
    foreach ($rows as $r) if ($r['name'] === $name && $r['lang'] === (string)($in['lang'] ?? $r['lang'])) { $tpl = $r; break; }
    if (!$tpl) { http_response_code(400); echo json_encode(['error' => 'That template is not approved (or was not found).']); exit; }
    if ($tpl['header'] && $tpl['header'] !== 'text' && $tpl['header'] !== 'image') { echo json_encode(['sent' => false, 'send_error' => 'Templates with a ' . $tpl['header'] . ' header can\'t be sent from here yet.']); exit; }
    $params = array_slice(array_map('strval', (array)($in['params'] ?? [])), 0, $tpl['vars']);
    if (count(array_filter($params, fn($p) => trim($p) !== '')) < $tpl['vars']) { http_response_code(400); echo json_encode(['error' => 'Fill in all ' . $tpl['vars'] . ' blanks of the template.']); exit; }
    $img = trim((string)($in['header_image'] ?? ''));
    if ($tpl['header'] === 'image' && !preg_match('#^https://#', $img)) { http_response_code(400); echo json_encode(['error' => 'This template needs a header image link (https://…).']); exit; }
    $d = preg_replace('/\D/', '', (string)$lead['phone']);
    if (preg_match('/src_id:whatsapp:(\S+)/', (string)$lead['notes'], $sm)) $d = preg_replace('/\D/', '', $sm[1]) ?: $d;
    if (strpos($d, '00') === 0) $d = substr($d, 2); elseif (preg_match('/^01[0125]\d{8}$/', $d)) $d = '20' . substr($d, 1);
    if (strlen($d) < 8) { echo json_encode(['sent' => false, 'send_error' => 'This lead has no valid WhatsApp number.']); exit; }
    [$okT, , $errT] = gSendWaTemplate($d, $tpl['name'], $tpl['lang'], $params, $tpl['header'] === 'image' ? $img : null);
    $text = $tpl['body']; foreach ($params as $i => $p) $text = str_replace('{{' . ($i + 1) . '}}', $p, $text);
    $by = (string)($s['name'] ?? $s['email'] ?? 'team');
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name) VALUES (UUID(), :l, 'note', :c, :a)")->execute([':l' => $leadId, ':c' => $okT ? "WhatsApp template \"{$tpl['name']}\" sent." : "WhatsApp template \"{$tpl['name']}\" NOT sent: " . mb_substr((string)$errT, 0, 300), ':a' => $by]); } catch (Throwable $e) {}
    if ($okT) {
        $c0 = lead_context($pdo, $lead);
        try { $pdo->prepare("INSERT INTO customer_messages (client_id, client_name, channel, customer_id, customer_name, direction, message_text, sent_by, thread_status) VALUES (:c,:cn,'whatsapp',:cid,:name,'out',:t,'human','open')")
            ->execute([':c' => $c0['client_id'], ':cn' => $c0['client_name'], ':cid' => $c0['digits'] ?: $d, ':name' => (string)$lead['name'], ':t' => "[Template: {$tpl['name']}]\n" . $text]); } catch (Throwable $e) {}
    }
    $err = (string)$errT; $ej = json_decode($err, true); if (is_array($ej)) $err = (string)($ej['error']['error_data']['details'] ?? $ej['error']['message'] ?? $err);
    echo json_encode(['sent' => (bool)$okT, 'text' => $text, 'send_error' => $okT ? null : $err], JSON_UNESCAPED_UNICODE); exit;
}
// the same welcome WhatsApp a website form lead gets (approved template): used when a lead is added by hand
if ($action === 'welcome') {
    require_once __DIR__ . '/growth-lib.php';
    $d = preg_replace('/\D/', '', (string)$lead['phone']);
    if (strpos($d, '00') === 0) $d = substr($d, 2); elseif (preg_match('/^01[0125]\d{8}$/', $d)) $d = '20' . substr($d, 1);
    if (strlen($d) < 8) { echo json_encode(['sent' => false, 'send_error' => 'No valid phone number with a country code']); exit; }
    $tpl = defined('WEBSITE_WELCOME_TEMPLATE') && WEBSITE_WELCOME_TEMPLATE !== '' ? (string)WEBSITE_WELCOME_TEMPLATE : 'lead_welcome';
    $first0 = trim(explode(' ', trim((string)$lead['name']))[0] ?? '') ?: 'there';
    [$okT, , $errT] = gSendWaTemplate($d, $tpl, 'en_US', [$first0]);
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name) VALUES (UUID(), :l, 'note', :c, 'System')")->execute([':l' => $leadId, ':c' => $okT ? "Welcome WhatsApp sent (template {$tpl})." : 'Welcome WhatsApp NOT sent: ' . mb_substr((string)$errT, 0, 300)]); } catch (Throwable $e) {}
    echo json_encode(['sent' => (bool)$okT, 'send_error' => $okT ? null : (string)$errT]); exit;
}
$c = lead_context($pdo, $lead);
$ar = $c['ar']; $first = $c['first']; $nm = $first !== '' ? ' ' . $first : '';
$when = null; $extra = [];

if ($action === 'reply') {
    $text = trim((string)($in['text'] ?? ''));
} elseif ($action === 'meeting') {
    $date = (string)($in['date'] ?? ''); $time = (string)($in['time'] ?? ''); $type = (($in['type'] ?? '') === 'phone') ? 'phone' : 'office';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) { http_response_code(400); echo json_encode(['error' => 'Choose a day and a time for the meeting.']); exit; }
    $when = DateTime::createFromFormat('Y-m-d H:i', "$date $time", new DateTimeZone('Africa/Cairo'));
    if (!$when || $when->getTimestamp() < time() - 60) { http_response_code(400); echo json_encode(['error' => 'The meeting time is in the past.']); exit; }
    $text = lead_meeting_text($when, $type, $ar, $first, 'confirm');
    $extra = ['when' => $when->format('Y-m-d\TH:i'), 'meeting_type' => $type];
} elseif ($action === 'brief') {
    $link = 'https://socialflow.admepro.com/brief.php?t=' . lead_brief_token($leadId) . ($ar ? '&l=ar' : '');
    $text = $ar
        ? "أهلاً{$nm}، علشان نجهزلك أنسب عرض، ياريت تملا الملخص السريع ده (دقيقتين بس):\n{$link}"
        : "Hi{$nm}, to prepare the right proposal for you, please fill in this short brief (2 minutes):\n{$link}";
} else {
    $text = lead_action_text($action, $ar, $first);
}
// Optional attachment on a reply (PDF or image): saved to public storage, then sent as a WhatsApp document/image,
// or as a link on other channels.
$fileUrl = ''; $fileName = ''; $fileKind = '';
if ($action === 'reply' && !empty($in['file_data'])) {
    if (!preg_match('~^data:(application/pdf|image/(png|jpeg|webp));base64,(.+)$~s', (string)$in['file_data'], $fm)) { http_response_code(400); echo json_encode(['error' => 'Only PDF, PNG, JPG or WEBP files can be sent.']); exit; }
    $bin = base64_decode($fm[3], true);
    if ($bin === false || strlen($bin) > 15 * 1024 * 1024) { http_response_code(400); echo json_encode(['error' => 'The file is too large (15 MB max).']); exit; }
    $ext = $fm[1] === 'application/pdf' ? 'pdf' : ($fm[2] === 'jpeg' ? 'jpg' : $fm[2]);
    $fileKind = $ext === 'pdf' ? 'document' : 'image';
    $fileName = preg_replace('~[^\w .()-]+~u', '_', (string)($in['file_name'] ?? ('file.' . $ext))) ?: ('file.' . $ext);
    $dir = STORAGE_ROOT . '/socialflow-media/lead-files'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $stored = bin2hex(random_bytes(10)) . '.' . $ext;
    if (@file_put_contents("$dir/$stored", $bin) === false) { http_response_code(500); echo json_encode(['error' => 'Could not save the file.']); exit; }
    $fileUrl = rtrim(STORAGE_PUBLIC_URL, '/') . '/socialflow-media/lead-files/' . $stored;
}
if ($text === '' && $fileUrl === '') { http_response_code(400); echo json_encode(['error' => 'The message is empty']); exit; }
if (mb_strlen($text) > 2000) $text = mb_substr($text, 0, 2000);

if ($fileUrl !== '') $r = lead_send_file($pdo, $lead, $fileUrl, $fileName, $fileKind, $text, $c);
else $r = lead_send($pdo, $lead, $text, $c);
// meeting booked but WhatsApp's 24-hour window is closed → confirm it with the approved template instead
if ($action === 'meeting' && empty($r['sent']) && $c['channel'] === 'whatsapp' && $when) {
    [$tOk, $tErr] = lead_meeting_template($lead, $c, $when);
    if ($tOk) $r = ['sent' => true, 'channel' => 'whatsapp', 'channel_label' => 'WhatsApp template'];
    else $r['send_error'] = ($r['send_error'] ?? '') . ' (template also failed: ' . mb_substr((string)$tErr, 0, 160) . ')';
}
echo json_encode(['ok' => true, 'text' => $text] + $r + $extra, JSON_UNESCAPED_UNICODE);
