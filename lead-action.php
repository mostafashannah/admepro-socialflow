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
if ($leadId === '' || !in_array($action, ['no_answer', 'call_later', 'not_qualified', 'reply', 'brief', 'meeting', 'welcome'], true)) { http_response_code(400); echo json_encode(['error' => 'lead_id and a valid action are required']); exit; }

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
if ($text === '') { http_response_code(400); echo json_encode(['error' => 'The message is empty']); exit; }
if (mb_strlen($text) > 2000) $text = mb_substr($text, 0, 2000);

$r = lead_send($pdo, $lead, $text, $c);
echo json_encode(['ok' => true, 'text' => $text] + $r + $extra, JSON_UNESCAPED_UNICODE);
