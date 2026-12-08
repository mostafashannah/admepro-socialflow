<?php
// ================================================================
// SocialFlow — Inbound WhatsApp webhook ("Pro" via WhatsApp)
//
// Lets team members and clients message the SocialFlow number on WhatsApp
// and get a reply from "Pro" (the same assistant persona used in-app),
// with light context pulled from the live MySQL DB (who they are, their
// open tasks / pending approvals). Team members additionally get Claude
// tool-use access to look up clients and search tasks by stage/keyword/
// client (see pro-lib.php), so they can ask broader questions ("what
// clients do we have", "what stage is the Acme reel in"). This is a
// stateless MVP — each incoming message is answered independently; it
// does not carry chat history across messages.
//
// Setup in Meta App Dashboard → WhatsApp → Configuration:
//   Callback URL: https://yourdomain.com/wa-webhook.php
//   Verify token: same value as WA_VERIFY_TOKEN in config.php
//   Subscribe to the "messages" webhook field.
// ================================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pro-lib.php';
require_once __DIR__ . '/mai-report-lib.php';

// ---- 1. Verification handshake (GET) ----
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode      = $_GET['hub_mode'] ?? '';
    $token     = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';
    if ($mode === 'subscribe' && hash_equals(WA_VERIFY_TOKEN, (string)$token)) {
        http_response_code(200);
        echo $challenge;
        exit;
    }
    http_response_code(403);
    echo 'Verification failed';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// ---- 2. Verify Meta's signature on the raw body ----
$raw = file_get_contents('php://input');
$signatureHeader = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $raw, WA_APP_SECRET);
if (!$signatureHeader || !hash_equals($expected, $signatureHeader)) {
    http_response_code(403);
    exit;
}

// Acknowledge immediately so Meta doesn't retry/timeout; do the work after.
http_response_code(200);
echo 'EVENT_RECEIVED';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

$body    = json_decode($raw, true);
$value   = $body['entry'][0]['changes'][0]['value'] ?? [];
$message = $value['messages'][0] ?? null;
// Delivery reports: only FAILED ones matter. They explain why a template/message never reached the phone (not on WhatsApp,
// not allowed to message, Meta chose not to deliver…) — written to the Activity Log and, if it was a website lead's welcome, to the lead.
foreach (($value['statuses'] ?? []) as $stt) {
    if (($stt['status'] ?? '') !== 'failed') continue;
    try {
        $err = $stt['errors'][0] ?? []; $rcpt = preg_replace('/\D/', '', (string)($stt['recipient_id'] ?? ''));
        $why = trim(($err['code'] ?? '') . ' ' . ($err['title'] ?? '') . ' ' . ($err['message'] ?? ($err['error_data']['details'] ?? '')));
        $dbf = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $dbf->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'WhatsApp delivery failed', 'whatsapp', :d, 'error', 'system')")
            ->execute([':d' => 'to=…' . substr($rcpt, -4) . ' ' . mb_substr($why, 0, 300)]);
        if (strlen($rcpt) >= 8) {
            $lq = $dbf->prepare("SELECT id FROM leads WHERE source = 'website' AND REPLACE(REPLACE(phone,'+',''),' ','') = :p AND created_at >= (NOW() - INTERVAL 2 DAY) ORDER BY created_at DESC LIMIT 1");
            $lq->execute([':p' => $rcpt]);
            if ($lid = $lq->fetchColumn()) $dbf->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name) VALUES (UUID(), :l, 'note', :c, 'System')")
                ->execute([':l' => $lid, ':c' => 'WhatsApp NOT delivered: ' . mb_substr($why ?: 'unknown reason', 0, 300)]);
        }
    } catch (Throwable $e) { error_log('[wa-webhook] status log: ' . $e->getMessage()); }
}
$msgType = $message['type'] ?? '';
if (!$message || !in_array($msgType, ['text', 'audio', 'image', 'document'], true)) {
    exit; // ignore (other) statuses, non-text/audio/image/document messages, etc.
}

$phoneNumberId = (string)($value['metadata']['phone_number_id'] ?? ''); // which of our numbers received it
$from = preg_replace('/\D/', '', $message['from'] ?? ''); // digits only, no '+'
$GLOBALS['sf_wa_inbound_from'] = $from; // they just wrote to us → their 24h window is open (free text, no template)
$contactName = $value['contacts'][0]['profile']['name'] ?? null; // customer display name, if sent
$isVoiceNote = false;
$imageBase64 = null;
$imageMime = null;
$documentBase64 = null;
$documentMime = null;

if ($msgType === 'audio') {
    // Voice notes only make sense on the Pro number (client inbox numbers
    // don't run the transcription/HR pipeline) — resolved for real just
    // below once $proPhoneId is known; bail early here if this is clearly
    // not a Pro-bound audio message.
    require_once __DIR__ . '/pro-lib.php';
    $mediaId = $message['audio']['id'] ?? '';
    if (!$from || !$mediaId) exit;
    [$bytes, $mime] = downloadWhatsAppMedia($mediaId);
    if (!$bytes) exit;
    $transcript = transcribeAudio($bytes, $mime);
    if (!$transcript) {
        // Transcription unavailable (OPENAI_API_KEY not configured, or the
        // API call failed) — tell the sender instead of silently dropping.
        if (function_exists('sendWhatsAppReply')) {
            sendWhatsAppReply($from, "Sorry, I couldn't transcribe that voice note right now — please type your message instead.");
        }
        exit;
    }
    $text = $transcript;
    $isVoiceNote = true;
    // Saved unconditionally (not only when it turns out to be a contact
    // report) so the URL is ready to attach if save_contact_report ends up
    // being called this turn — same reasoning as $receiptUrl below.
    $voiceRecordingUrl = saveVoiceRecording($bytes, $mime ?: 'audio/ogg');
} elseif ($msgType === 'image') {
    // Photos only make sense on the Pro number too — same reasoning as
    // voice notes above (client inbox numbers go through the reply bot,
    // never Pro/tool-use).
    require_once __DIR__ . '/pro-lib.php';
    $mediaId = $message['image']['id'] ?? '';
    if (!$from || !$mediaId) exit;
    [$bytes, $mime] = downloadWhatsAppMedia($mediaId);
    if (!$bytes) exit;
    $imageBase64 = base64_encode($bytes);
    $imageMime = $mime ?: 'image/jpeg';
    // Uploaded immediately (not only if/when a transaction eventually gets
    // logged) so the URL survives into conversation history as plain text —
    // the actual add_transaction call often happens on a LATER, image-less
    // turn (e.g. after "yes cash"), by which point this image is long gone
    // from the request; the URL embedded in history is what lets that later
    // turn still attach the receipt.
    $receiptUrl = saveReceiptImage($bytes, $imageMime);
    // A caption becomes the accompanying text; without one, give Pro a
    // generic instruction so it still has something to "answer" alongside
    // the image rather than an empty user turn.
    $caption = trim($message['image']['caption'] ?? '');
    $text = ($caption !== '' ? $caption : "Here's a photo — take a look and help with whatever it's for.")
        . ($receiptUrl ? "\n[photo_url: {$receiptUrl}]" : '');
    error_log('[wa-webhook] image received, receiptUrl=' . var_export($receiptUrl, true) . ' from=' . $from);
} elseif ($msgType === 'document') {
    // Same reasoning as photos above — only meaningful on the Pro number.
    // Only PDFs are actually readable as a document content block; other
    // file types (docx, xlsx, etc.) still get saved/attached but Pro is
    // told plainly it can't read them instead of silently guessing.
    require_once __DIR__ . '/pro-lib.php';
    $mediaId = $message['document']['id'] ?? '';
    if (!$from || !$mediaId) exit;
    [$bytes, $mime] = downloadWhatsAppMedia($mediaId);
    if (!$bytes) exit;
    $mime = $mime ?: 'application/pdf';
    $receiptUrl = saveReceiptImage($bytes, $mime);
    $caption = trim($message['document']['caption'] ?? '');
    $filename = trim($message['document']['filename'] ?? 'document');
    if ($mime === 'application/pdf') {
        $documentBase64 = base64_encode($bytes);
        $documentMime = $mime;
        $text = ($caption !== '' ? $caption : "Here's a PDF ({$filename}) — take a look and help with whatever it's for.")
            . ($receiptUrl ? "\n[photo_url: {$receiptUrl}]" : '');
    } else {
        $text = ($caption !== '' ? $caption . "\n\n" : '')
            . "[Sent a {$mime} file ({$filename}) — I can only actually read PDFs, images, and voice notes right now. "
            . "If this is a receipt/invoice, please resend it as a PDF or photo instead so I can log it.]"
            . ($receiptUrl ? "\n[photo_url: {$receiptUrl}]" : '');
    }
    error_log('[wa-webhook] document received, mime=' . $mime . ' receiptUrl=' . var_export($receiptUrl, true) . ' from=' . $from);
} else {
    $text = trim($message['text']['body'] ?? '');
}

if (!$from || !$text) exit;

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );

    // Marketing opt-out: a non-team number replying STOP / إلغاء stops marketing WhatsApp messages.
    if (preg_match('/^\s*(stop|unsubscribe|الغاء|إلغاء|ايقاف|إيقاف)\s*$/iu', $text)) {
        try {
            require_once __DIR__ . '/wa-lib.php';
            if (!waIsTeamNumber($pdo, $from)) {
                $st = $pdo->prepare("UPDATE mkt_contacts SET unsub_wa = 1, updated_at = NOW() WHERE REPLACE(phone,'+','') = ?");
                $st->execute([$from]);
                if ($st->rowCount() > 0) { sendWhatsAppReply($from, "You're unsubscribed from admepro updates. Reply START anytime to join again."); exit; }
            }
        } catch (Throwable $e) { error_log('[wa-webhook] stop: ' . $e->getMessage()); }
    }
    if (preg_match('/^\s*start\s*$/i', $text)) {
        try { $pdo->prepare("UPDATE mkt_contacts SET unsub_wa = 0, wa_opt_in = 1, updated_at = NOW() WHERE REPLACE(phone,'+','') = ? AND unsub_wa = 1")->execute([$from]); } catch (Throwable $e) {}
    }

    // A "No answer" lead replying to Karim's follow-up: back to Contacted and to the account director (or Dead on "stop").
    try {
        require_once __DIR__ . '/wa-lib.php';
        if ($text !== '' && !waIsTeamNumber($pdo, $from)) {
            require_once __DIR__ . '/lead-nurture-lib.php';
            if (nurture_on_reply($pdo, (string)$from, (string)$text)) exit;
        }
    } catch (Throwable $e) { error_log('[wa-webhook] nurture reply: ' . $e->getMessage()); }

    // Marketing cycle: a non-team number replying to a WhatsApp campaign becomes a lead (assigned by rotation).
    try {
        require_once __DIR__ . '/wa-lib.php';
        if (!waIsTeamNumber($pdo, $from)) {
            require_once __DIR__ . '/growth-lib.php';
            $resp = gCaptureWaResponder($pdo, $from, $text);
            if ($resp) error_log('[wa-webhook] campaign responder -> lead ' . $resp['lead_id'] . ' (' . $resp['campaign'] . ')');
        }
    } catch (Throwable $e) { error_log('[wa-webhook] responder capture: ' . $e->getMessage()); }

    // Meta can redeliver the exact same webhook message more than once
    // (slow ack, network retry) — without this check, Pro would reprocess
    // it and re-run tool calls like add_transaction, creating duplicate
    // expense/income rows. WhatsApp's own message id is globally unique,
    // so use it as an idempotency key: if we've already recorded it,
    // this is a redelivery — stop here before doing any work.
    // Hard guard against processing a STALE message as if it were new — WhatsApp
    // can deliver a backlog of old messages in one burst (e.g. after the server
    // was briefly down, the webhook subscription was toggled, or Meta simply
    // queued delivery), each with a distinct wamid, so the message-id
    // idempotency check below does NOT catch these — they look like brand-new
    // messages to that check. Without this, Pro would "reply" to (and act on,
    // e.g. re-run add_transaction for) something the user sent a day ago,
    // producing what looks like a duplicate even though no message was
    // actually redelivered. Anything older than 5 minutes is dropped outright.
    $waTimestamp = (int)($message['timestamp'] ?? 0);
    if ($waTimestamp > 0 && (time() - $waTimestamp) > 300) {
        error_log('[wa-webhook] dropping stale message (timestamp=' . $waTimestamp . ', age=' . (time() - $waTimestamp) . 's) from=' . ($message['from'] ?? '?'));
        exit;
    }

    $waMessageId = (string)($message['id'] ?? '');
    if ($waMessageId !== '') {
        try {
            $pdo->prepare("INSERT INTO wa_processed_messages (message_id) VALUES (:mid)")->execute([':mid' => $waMessageId]);
        } catch (Throwable $e) {
            // Only a genuine duplicate-key violation (code 23000, the
            // message_id primary key already exists) means "already
            // processed — skip it". Any other DB error here (e.g. the
            // migration hasn't been run yet and the table doesn't exist)
            // must NOT silently drop every message — log it and continue
            // processing normally instead.
            if ($e->getCode() === '23000') exit;
            error_log('[wa-webhook] wa_processed_messages check failed (continuing anyway): ' . $e->getMessage());
        }
    }

    // Route by which WhatsApp number received the message. The "Pro" assistant runs on
    // its own dedicated number (WA_PHONE_ID). Every OTHER connected number belongs to a
    // client's customer inbox — those messages are stored and handed to the reply bot,
    // exactly like Messenger/Instagram, instead of going to Pro.
    $proPhoneId = defined('WA_PHONE_ID') ? (string)WA_PHONE_ID : '';
    error_log("[wa-webhook] routing: incoming phone_number_id={$phoneNumberId} configured WA_PHONE_ID={$proPhoneId} from={$from}");
    if ($msgType === 'image' && $phoneNumberId !== $proPhoneId) {
        // Photo capture is a Pro-only capability — a customer sending a
        // photo to a client's own inbox number still just gets ignored,
        // same as before, instead of the reply bot firing off a reply to
        // a generic placeholder caption.
        exit;
    }
    if ($phoneNumberId && $phoneNumberId !== $proPhoneId) {
        // Match the receiving number to a client's WhatsApp integration.
        $rows = $pdo->query("SELECT client_id, client_name, credentials FROM integrations WHERE app_key='whatsapp' AND status='active' AND client_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $match = null;
        foreach ($rows as $row) {
            $creds = json_decode($row['credentials'] ?? '{}', true) ?: [];
            if (($creds['phone_id'] ?? '') === $phoneNumberId) { $match = $row; break; }
        }
        if ($match) {
            require_once __DIR__ . '/reply-bot-lib.php';
            $ins = $pdo->prepare("INSERT INTO customer_messages (client_id, client_name, channel, customer_id, customer_name, direction, message_text, sent_by, thread_status) VALUES (:cid,:cname,'whatsapp',:custid,:custname,'in',:txt,'customer','needs_human')");
            $ins->execute([':cid'=>$match['client_id'], ':cname'=>$match['client_name'], ':custid'=>$from, ':custname'=>$contactName, ':txt'=>$text]);
            try {
                maybeCaptureClientContact($pdo, 'whatsapp', $from, $contactName, $text, $match['client_id'], $match['client_name'], $from);
                maybeAutoReply($pdo, $match['client_id'], $match['client_name'], 'whatsapp', $from, $contactName);
            } catch (\Throwable $e) { error_log('[wa-webhook] reply-bot EXCEPTION: ' . $e->getMessage()); }
        }
        exit; // handled (or no matching client) — do not fall through to Pro
    }

    // ---- Pro assistant path (the dedicated Pro number) ----
    [$senderName, $senderRole, $contextBlock, $senderId] = identifySender($pdo, $from);
    // One Activity Log row per message on this line: which number, what kind, who the system thinks the sender is. Phone numbers are
    // cut to the last 4 digits. This is how to see (in the app / database) why a message did or did not reach the agency inbox.
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'WhatsApp inbound', 'whatsapp', :d, 'success', 'system')")
        ->execute([':d' => 'line=' . ($phoneNumberId === $proPhoneId ? 'pro' : $phoneNumberId) . ' from=…' . substr($from, -4) . ' type=' . $msgType . ' sender=' . ($senderName ? ($senderRole . ' / ' . $senderName) : 'unknown → agency inbox')]); } catch (\Throwable $e) { /* logging only */ }

    // If this account manager has an in-progress Mai check-in session today,
    // their reply continues THAT conversation, not the general Pro assistant —
    // otherwise "how's client X doing" mid-checklist would get answered by
    // generic Pro instead of Mai actually tracking the conversation/checklist.
    // Only plain text replies continue a Mai session — a voice note or photo
    // is always something meant for Pro directly (e.g. a contact report to
    // save), never an answer to Mai's checklist, so it must go through the
    // normal Pro/tool-use path below instead of being swallowed here.
    // Also skip Mai if Pro itself just replied to this phone very recently —
    // e.g. Pro asked a follow-up question (attendee name check on a contact
    // report) and the AM's next text is answering THAT, not Mai. Without this,
    // a text reply mid-Pro-conversation gets hijacked into Mai's generic
    // small talk and the in-progress Pro action (like saving a contact
    // report) never completes.
    $recentProReply = false;
    if ($senderId && $msgType === 'text') {
        try {
            $lastProStmt = $pdo->prepare("SELECT created_at FROM pro_messages WHERE phone = :p AND role = 'assistant' ORDER BY created_at DESC LIMIT 1");
            $lastProStmt->execute([':p' => $from]);
            $lastAt = $lastProStmt->fetchColumn();
            if ($lastAt && strtotime($lastAt) >= time() - 600) $recentProReply = true;
        } catch (Throwable $e) { /* best-effort — fall through to normal Mai check */ }
    }
    if ($senderId && $msgType === 'text' && !$recentProReply) {
        $activeSession = maiFindActiveReportSession($pdo, $senderId);
        if ($activeSession) {
            maiContinueReportSession($pdo, $activeSession, $text);
            exit; // maiContinueReportSession() sends the reply itself
        }
    }

    if (!$senderName) {
        // Not a known team member or client — an outside number messaging admepro directly (the number is shared with the
        // public). It is an AGENCY CUSTOMER, never a Pro user: the message goes into the community inbox under the client
        // "admepro", a lead is captured if it looks like a prospect, and admepro's reply bot answers (as a draft for a person
        // to approve, or automatically, whichever the admepro reply-bot setting says). Pro's "your number isn't linked" reply
        // is no longer sent to customers.
        require_once __DIR__ . '/reply-bot-lib.php';
        try {
            $agency = $pdo->query("SELECT id, name FROM clients WHERE LOWER(TRIM(name)) = 'admepro' ORDER BY created_at LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($agency && trim((string)$text) !== '') {
                // A customer's photo or file: show it as a clean "Photo" entry (the text built above is Pro's internal prompt with a hidden marker,
                // which is for team receipts, not for customers) and leave it for the team: the bot must not answer a picture it cannot see.
                $isMedia = ($msgType === 'image' || $msgType === 'document');
                if ($isMedia) {
                    $capC = trim((string)($message[$msgType]['caption'] ?? ''));
                    $text = ($msgType === 'image' ? '📷 Photo' : '📎 File') . ($capC !== '' ? ': ' . $capC : '') . (!empty($receiptUrl) ? "\n" . $receiptUrl : '');
                }
                $insA = $pdo->prepare("INSERT INTO customer_messages (client_id, client_name, channel, customer_id, customer_name, direction, message_text, sent_by, thread_status) VALUES (:cid,:cname,'whatsapp',:custid,:custname,'in',:txt,'customer','needs_human')");
                $insA->execute([':cid' => $agency['id'], ':cname' => $agency['name'], ':custid' => $from, ':custname' => $contactName, ':txt' => $text]);
                // Same call Instagram/Messenger use for admepro's own inbox: with the client, so the lead check reads the WHOLE conversation
                // (a number or the real interest often comes a message later) and the lead is tagged to admepro. The sender's WhatsApp number is the phone.
                try { maybeCreateLeadFromMessage($pdo, 'whatsapp', $from, $contactName, $text, $from, $agency['id'], $agency['name']); }
                catch (\Throwable $e) { error_log('[wa-webhook] lead-capture EXCEPTION: ' . $e->getMessage()); }
                if (!$isMedia) {
                    try { maybeAutoReply($pdo, $agency['id'], $agency['name'], 'whatsapp', $from, $contactName); }
                    catch (\Throwable $e) { error_log('[wa-webhook] agency reply-bot EXCEPTION: ' . $e->getMessage()); }
                }
                exit; // handled as an agency customer: do not fall through to Pro
            }
        } catch (\Throwable $e) {
            error_log('[wa-webhook] agency inbox EXCEPTION: ' . $e->getMessage());
            // Visible in the app's Activity Log too, so a failing customer message is never silent.
            try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Agency WhatsApp message failed', 'whatsapp', :d, 'error', 'system')")->execute([':d' => 'from ' . $from . ': ' . mb_substr($e->getMessage(), 0, 300)]); } catch (\Throwable $e2) {}
        }
        // No admepro client row, or nothing readable to store (e.g. a photo or an empty message): still run the lead check,
        // then stay silent. A customer must never receive Pro's internal "your number isn't linked" message.
        try { maybeCreateLeadFromMessage($pdo, 'whatsapp', $from, $contactName, $text, $from); }
        catch (\Throwable $e) { error_log('[wa-webhook] lead-capture EXCEPTION: ' . $e->getMessage()); }
        exit;
    }
    error_log("[wa-webhook] routing to Pro: senderName=" . var_export($senderName, true) . " senderRole=" . var_export($senderRole, true));
    $reply = askPro($pdo, $senderName, $senderRole, $contextBlock, $text, $senderId, $isVoiceNote ? $text : null, $from, $imageBase64, $imageMime, $voiceRecordingUrl ?? null, $documentBase64, $documentMime);
    error_log("[wa-webhook] askPro returned: " . var_export($reply, true));
    if ($reply) {
        // Voice note in → voice note back (text kept too, for links and reading later).
        if (!empty($isVoiceNote)) { try { sendWhatsAppVoiceReply($from, $reply); } catch (Throwable $e) { error_log('[wa-voice] ' . $e->getMessage()); } }
        sendWhatsAppReply($from, $reply);
    }
} catch (Throwable $e) {
    error_log('[wa-webhook] ' . $e->getMessage() . ' | ' . $e->getFile() . ':' . $e->getLine(), 3, '/var/www/socialflow/pro-error.log');
}
exit;
