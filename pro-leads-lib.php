<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * pro-leads-lib.php — Pro's update_lead tool: an account manager replies on WhatsApp about a lead that was assigned to them
 * ("called Mona, no answer", "she'll look at the website, remind me tomorrow 8pm", "not interested") and the lead is really updated:
 * status, follow-up date, an Activity line, an optional WhatsApp reminder for the sender, and the standard message to the lead.
 */
require_once __DIR__ . '/lead-send-lib.php';

function leadTools(): array {
    return [[
        'name' => 'create_lead',
        'description' => 'Add a NEW lead to admepro\'s Leads (from a forwarded WhatsApp chat, a screenshot of a conversation, a call, an event…). Read the name, phone and what they want from the sender\'s text or the image they sent. Duplicates are merged automatically (same phone = same lead). By default the lead gets the same welcome WhatsApp as a website form and is assigned by rotation.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'The person\'s name as shown (e.g. the WhatsApp profile name).'],
                'phone' => ['type' => 'string', 'description' => 'Phone with country code exactly as shown, e.g. +966 55 351 3577.'],
                'email' => ['type' => 'string'],
                'company' => ['type' => 'string'],
                'interest' => ['type' => 'string', 'description' => 'What they asked for, short (e.g. "logo / brand identity and social media marketing").'],
                'source' => ['type' => 'string', 'enum' => ['whatsapp', 'instagram', 'facebook', 'messenger', 'linkedin', 'tiktok', 'referral', 'call', 'event', 'other'], 'description' => 'Where they contacted us. Default whatsapp.'],
                'via_number' => ['type' => 'string', 'description' => 'Which of OUR numbers/accounts they contacted, if the sender says or the screenshot shows it (e.g. "agency number ending 140", "Mostafa personal"). Saved as a tag.'],
                'assign_to' => ['type' => 'string', 'description' => 'Team member to own it (first name / email). Omit to use the normal rotation.'],
                'send_welcome' => ['type' => 'boolean', 'description' => 'Send the standard welcome WhatsApp to the lead (default true). Pass false only if the sender says not to message them.'],
            ],
            'required' => ['name', 'phone'],
        ],
    ], [
        'name' => 'update_lead',
        'description' => 'Update or REASSIGN a LEAD. To hand a lead to someone else ("assign to Menna", "give this lead to Mona") use action=reassign with assign_to; if the sender does not name the lead (they are replying to a "contact captured" alert), pass lead="latest" and the most recent open lead is used. Update a LEAD that was assigned to the sender (the "New lead assigned to you: NAME — PHONE. Source: X." notifications). Use it whenever the sender reports what happened with a lead: no answer, asked to be called later, will look at something and get back, not interested / not qualified, or just a note. This really changes the lead in the system (status, follow-up date, activity log) and can set a WhatsApp reminder for the sender and send the lead the standard "we tried to call you" message. NEVER treat this as a client contact report and never ask which client: a lead is identified by its name or phone as in the notification.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'lead' => ['type' => 'string', 'description' => 'The lead\'s name or phone number exactly as the sender said / as in the notification. Their assigned open leads are listed in your context.'],
                'action' => ['type' => 'string', 'enum' => ['no_answer', 'call_later', 'follow_up', 'not_qualified', 'note', 'reassign'], 'description' => 'reassign = hand the lead to another team member (also set assign_to); no_answer = called and nobody picked up; call_later = the lead asked to be called at another time; follow_up = the lead needs time (e.g. to look at the website) and the sender will follow up; not_qualified = not interested / not a fit (closes the lead); note = only record what was said.'],
                'followup_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, the day to follow up (resolved from today\'s date). Omit to use tomorrow for no_answer / call_later / follow_up.'],
                'remind_at' => ['type' => 'string', 'description' => 'Only if the sender asked to be reminded: exact date+time "YYYY-MM-DD HH:MM:SS" 24h, resolved from today\'s date and the current time (in the sender\'s own time zone, Cairo).'],
                'note' => ['type' => 'string', 'description' => 'What happened, in the sender\'s own words, short. It is saved in the lead\'s Activity. REQUIRED for not_qualified: the reason (ask the sender if they did not say why).'],
                'status' => ['type' => 'string', 'enum' => ['new', 'contacted', 'follow_up', 'no_answer', 'meeting', 'negotiation', 'closed_won', 'closed_lost', 'dead'], 'description' => 'Only when the sender names the stage they want ("make it contacted", "meeting booked", "negotiation", "won"): sets the lead to exactly that status, overriding the default of the action. Works with any action (note is fine). closed_lost/dead still need a reason in note.'],
                'assign_to' => ['type' => 'string', 'description' => 'Only for action=reassign: the team member to hand the lead to, by first name, full name or email ("menna", "Mona Khalid").'],
                'send_message' => ['type' => 'boolean', 'description' => 'Send the lead the standard message for no_answer / call_later / not_qualified. Default true for no_answer and call_later, false otherwise; pass false if the sender says not to message them.'],
            ],
            'required' => ['lead', 'action'],
        ],
    ]];
}

function runLeadTool(PDO $pdo, array $input, string $senderRole, ?string $senderId, ?string $senderName): array {
    $q = trim((string)($input['lead'] ?? '')); $action = (string)($input['action'] ?? '');
    if (!in_array($action, ['no_answer', 'call_later', 'follow_up', 'not_qualified', 'note', 'reassign'], true) || ($q === '' && $action !== 'reassign')) return ['error' => 'Say which lead and what happened.'];
    $me = $pdo->prepare("SELECT email FROM team_members WHERE id = :i"); $me->execute([':i' => $senderId]); $email = (string)$me->fetchColumn();
    $isAdmin = in_array($senderRole, ['team:admin', 'team:account_director'], true);   // admins and account directors work every lead
    if ($action === 'reassign' && ($q === '' || in_array(mb_strtolower($q), ['latest', 'last', 'this', 'it', 'the lead'], true))) {
        // the sender replied to a "contact captured" alert without naming the lead: use the newest open lead (last 12 h), only if it is unambiguous
        $rs = $pdo->prepare("SELECT id, name, phone, email, status, assigned_to, client_id, notes, followup_date FROM leads WHERE status NOT IN ('closed_won','closed_lost','dead') AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') AND created_at >= (NOW() - INTERVAL 12 HOUR)" . ($isAdmin ? "" : " AND assigned_to = :me") . " ORDER BY created_at DESC LIMIT 6");
        $rs->execute($isAdmin ? [] : [':me' => $email]); $recent = $rs->fetchAll(PDO::FETCH_ASSOC);
        if (!$recent) return ['error' => 'No new lead in the last 12 hours — ask for the lead\'s name or phone.'];
        if (count($recent) > 1) return ['error' => 'More than one recent lead — ask which one.', 'matches' => array_map(fn($h) => ['name' => $h['name'], 'phone' => $h['phone'], 'assigned_to' => $h['assigned_to']], $recent)];
        return lead_reassign($pdo, $recent[0], (string)($input['assign_to'] ?? ''), $senderName, $email, $senderId);
    }
    $digits = preg_replace('/\D/', '', $q); $nameLike = '%' . $q . '%';
    $sql = "SELECT id, name, phone, email, status, assigned_to, client_id, notes, followup_date FROM leads WHERE status NOT IN ('closed_won','closed_lost','dead') AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') AND (name LIKE :n" . (strlen($digits) >= 6 ? " OR REPLACE(REPLACE(phone,' ',''),'+','') LIKE :p" : "") . ")" . ($isAdmin ? "" : " AND assigned_to = :me") . " ORDER BY created_at DESC LIMIT 6";
    $st = $pdo->prepare($sql); $bind = [':n' => $nameLike]; if (strlen($digits) >= 6) $bind[':p'] = '%' . substr($digits, -9) . '%'; if (!$isAdmin) $bind[':me'] = $email;
    $st->execute($bind); $hits = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($hits) > 1) { $exact = array_values(array_filter($hits, fn($h) => mb_strtolower(trim($h['name'])) === mb_strtolower($q))); if (count($exact) === 1) $hits = $exact; }
    if (!$hits) return ['error' => 'No open lead' . ($isAdmin ? '' : ' assigned to you') . ' matches "' . $q . '". Check the name or phone in the notification.'];
    if (count($hits) > 1) return ['error' => 'More than one lead matches — ask which one.', 'matches' => array_map(fn($h) => ['name' => $h['name'], 'phone' => $h['phone'], 'status' => $h['status']], $hits)];
    $lead = $hits[0];
    if ($action === 'not_qualified' && trim((string)($input['note'] ?? '')) === '') return ['error' => 'A reason is required to close a lead as not qualified. Ask the sender why (e.g. budget too low, not our service, no real need, wrong number) and pass it as note.'];
    if ($action === 'reassign') return lead_reassign($pdo, $lead, (string)($input['assign_to'] ?? ''), $senderName, $email, $senderId);

    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $fd = trim((string)($input['followup_date'] ?? '')); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fd)) $fd = '';
    $newStatus = $lead['status']; $follow = null;
    if ($action === 'not_qualified') $newStatus = 'closed_lost';
    elseif ($action === 'call_later' || $action === 'follow_up') { $newStatus = 'follow_up'; $follow = $fd ?: $tomorrow; }
    elseif ($action === 'no_answer') { if (!$lead['status'] || $lead['status'] === 'new') $newStatus = 'contacted'; $follow = $fd ?: $tomorrow; }
    elseif ($action === 'note' && $fd !== '') $follow = $fd;
    $want = (string)($input['status'] ?? '');
    if ($want !== '' && in_array($want, ['new', 'contacted', 'follow_up', 'no_answer', 'meeting', 'negotiation', 'closed_won', 'closed_lost', 'dead'], true)) {
        if (in_array($want, ['closed_lost', 'dead'], true) && trim((string)($input['note'] ?? '')) === '') return ['error' => 'A reason is required to close a lead. Ask the sender why.'];
        $newStatus = $want;
    }
    $pdo->prepare("UPDATE leads SET status = :s" . ($follow !== null ? ", followup_date = :f" : "") . " WHERE id = :id")->execute([':s' => $newStatus, ':id' => $lead['id']] + ($follow !== null ? [':f' => $follow] : []));

    // the standard message to the lead (same way they contacted us)
    $sendDefault = in_array($action, ['no_answer', 'call_later'], true);
    $doSend = array_key_exists('send_message', $input) ? !empty($input['send_message']) : $sendDefault;
    $msgResult = null;
    if ($doSend && in_array($action, ['no_answer', 'call_later', 'not_qualified'], true)) {
        $ctx = lead_context($pdo, $lead);
        $msgResult = lead_send($pdo, $lead, lead_action_text($action, $ctx['ar'], $ctx['first']), $ctx);
    }
    // reminder for the sender
    $remNote = null;
    if (!empty($input['remind_at'])) {
        $label = ['no_answer' => 'call back', 'call_later' => 'call back', 'follow_up' => 'follow up with', 'not_qualified' => 'check', 'note' => 'follow up with'][$action];
        $rr = runHrTool($pdo, 'set_reminder', ['remind_at' => (string)$input['remind_at'], 'message' => "Reminder: {$label} {$lead['name']}" . (!empty($lead['phone']) ? " ({$lead['phone']})" : '') . (!empty($input['note']) ? ' — ' . trim((string)$input['note']) : '')], $senderId, $senderName);
        $remNote = !empty($rr['ok']) ? $rr['message'] : ('Reminder NOT set: ' . ($rr['error'] ?? 'unknown error'));
    }
    $L = ['no_answer' => '📵 No answer', 'call_later' => '⏰ Call later', 'follow_up' => '📞 Follow-up', 'not_qualified' => '✖ Not qualified', 'note' => '📝 Note'][$action];
    $content = $L . ($action === 'not_qualified' ? ' — lead closed. Reason: ' . trim((string)($input['note'] ?? '')) . ' |' : ($follow !== null ? ' — follow-up ' . $follow : '')) . '. ' . (!empty($input['note']) ? trim((string)$input['note']) . '. ' : '')
        . ($msgResult ? ($msgResult['sent'] ? "{$msgResult['channel_label']} message sent to the lead." : 'Message to the lead NOT sent: ' . ($msgResult['send_error'] ?? 'unknown reason')) : '') . ($remNote ? ' ' . $remNote : '') . ' (via Pro on WhatsApp)';
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, followup_date, author_name, author_email) VALUES (UUID(), :l, :t, :c, :f, :a, :e)")
        ->execute([':l' => $lead['id'], ':t' => in_array($action, ['no_answer', 'call_later', 'follow_up'], true) ? 'call' : 'note', ':c' => trim($content), ':f' => $follow, ':a' => $senderName, ':e' => $email]); } catch (Throwable $e) {}
    return ['ok' => true, 'lead' => $lead['name'], 'status' => $newStatus, 'followup_date' => $follow, 'reminder' => $remNote,
            'message_to_lead' => $msgResult ? ($msgResult['sent'] ? 'sent on ' . $msgResult['channel_label'] : 'NOT sent: ' . ($msgResult['send_error'] ?? 'unknown reason')) : 'not sent'];
}

/** Hand a lead to another active team member: update the assignee, log it in the lead's Activity and tell the new owner on WhatsApp. */
function lead_reassign(PDO $pdo, array $lead, string $to, ?string $senderName, string $senderEmail, ?string $senderId): array {
    $to = trim($to);
    if ($to === '') return ['error' => 'Say who to assign it to.'];
    $st = $pdo->prepare("SELECT id, name, email, whatsapp_number FROM team_members WHERE status = 'active' AND (name LIKE :n1 OR email LIKE :n2) ORDER BY name LIMIT 8");
    $st->execute([':n1' => '%' . $to . '%', ':n2' => '%' . $to . '%']); $c = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($c) > 1) { $ex = array_values(array_filter($c, fn($r) => mb_strtolower(trim($r['name'])) === mb_strtolower($to) || mb_strtolower($r['email']) === mb_strtolower($to))); if (count($ex) === 1) $c = $ex; }
    if (!$c) return ['error' => 'No active team member matches "' . $to . '".'];
    if (count($c) > 1) return ['error' => 'More than one team member matches — ask which one.', 'matches' => array_map(fn($r) => $r['name'], $c)];
    $new = $c[0];
    if (mb_strtolower((string)$lead['assigned_to']) === mb_strtolower($new['email'])) return ['ok' => true, 'lead' => $lead['name'], 'assigned_to' => $new['name'], 'note' => 'Already assigned to them — nothing changed.'];
    $pdo->prepare("UPDATE leads SET assigned_to = :e, assigned_at = NOW() WHERE id = :id")->execute([':e' => $new['email'], ':id' => $lead['id']]);
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name, author_email) VALUES (UUID(), :l, 'note', :c, :a, :e)")
        ->execute([':l' => $lead['id'], ':c' => 'Reassigned from ' . ($lead['assigned_to'] ?: 'nobody') . ' to ' . $new['name'] . ' (via Pro on WhatsApp)', ':a' => $senderName, ':e' => $senderEmail]); } catch (Throwable $e) {}
    $notified = false;
    if (mb_strtolower($new['email']) !== mb_strtolower($senderEmail) && !empty($new['whatsapp_number']) && function_exists('sendWhatsAppReply')) {
        try { sendWhatsAppReply($new['whatsapp_number'], "New lead assigned to you: \"{$lead['name']}\"" . (!empty($lead['phone']) ? " — {$lead['phone']}" : '') . ". " . ($senderName ?: 'A teammate') . " handed it to you — take a look when you can."); $notified = true; } catch (Throwable $e) {}
    }
    return ['ok' => true, 'lead' => $lead['name'], 'phone' => $lead['phone'], 'assigned_to' => $new['name'], 'previous' => $lead['assigned_to'] ?: null, 'new_owner_notified_on_whatsapp' => $notified];
}


/** Pro: create a new admepro lead from WhatsApp (text or a screenshot the sender forwarded). Same rules as a website form lead. */
function runCreateLeadTool(PDO $pdo, array $input, string $senderRole, ?string $senderId, ?string $senderName): array {
    require_once __DIR__ . '/reply-bot-lib.php';
    $name = trim(preg_replace('/^~/', '', (string)($input['name'] ?? '')));
    $raw = (string)($input['phone'] ?? ''); $d = preg_replace('/\D/', '', $raw);
    if (strpos($d, '00') === 0) $d = substr($d, 2); elseif (preg_match('/^01[0125]\d{8}$/', $d)) $d = '20' . substr($d, 1);
    if ($name === '' || strlen($d) < 8 || strlen($d) > 15) return ['error' => 'I need the lead\'s name and a full phone number with the country code.'];
    if (in_array($d, ['201000370140', '201000531842'], true)) return ['error' => 'That is one of our own agency numbers, not the lead\'s. Send the customer\'s number.'];
    $phone = '+' . $d;
    $src = in_array($input['source'] ?? '', ['whatsapp', 'instagram', 'facebook', 'messenger', 'linkedin', 'tiktok', 'referral', 'call', 'event', 'other'], true) ? $input['source'] : 'whatsapp';
    $interest = trim((string)($input['interest'] ?? '')); $via = trim((string)($input['via_number'] ?? ''));
    $me = $pdo->prepare("SELECT email FROM team_members WHERE id = :i"); $me->execute([':i' => $senderId]); $senderEmail = (string)$me->fetchColumn();
    $tags = array_values(array_filter(['added via Pro', $via !== '' ? 'via: ' . $via : null]));
    $notes = trim(($interest !== '' ? "Interested in: $interest\n" : '') . ($via !== '' ? "Contacted us on: $via\n" : '') . 'Added from WhatsApp by ' . ($senderName ?: 'team') . ' on ' . date('Y-m-d H:i'));

    $lock = lead_phone_lock($pdo, $phone);
    try {
        if ($dup = lead_find_open_by_phone($pdo, $phone, null, null)) {
            $pdo->prepare("UPDATE leads SET notes = :n WHERE id = :id")->execute([':n' => mb_substr((string)$dup['notes'] . "\n\n— Added again from WhatsApp:\n" . $notes, 0, 60000), ':id' => $dup['id']]);
            lead_note_activity($pdo, (string)$dup['id'], 'Added again from WhatsApp by ' . ($senderName ?: 'team') . ($interest !== '' ? ': ' . $interest : '.'));
            return ['ok' => true, 'already_existed' => true, 'lead' => $dup['name'] ?? $name, 'assigned_to' => $dup['assigned_to'] ?? null, 'note' => 'This phone already has an open lead, so the new details were added to it. No second welcome message was sent.'];
        }
        // owner: the named person, else the rotation
        $owner = null;
        if (trim((string)($input['assign_to'] ?? '')) !== '') {
            $t = trim((string)$input['assign_to']);
            $st = $pdo->prepare("SELECT id, name, email, whatsapp_number FROM team_members WHERE status = 'active' AND (name LIKE :a OR email LIKE :b) ORDER BY name LIMIT 5");
            $st->execute([':a' => '%' . $t . '%', ':b' => '%' . $t . '%']); $c = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($c) !== 1) return ['error' => $c ? 'More than one team member matches "' . $t . '" — ask which one.' : 'No active team member matches "' . $t . '".'];
            $owner = $c[0];
        } else {
            try { $owner = function_exists('assignLeadRotation') ? assignLeadRotation($pdo) : null; } catch (Throwable $e) {}
        }
        $ins = ['name' => $name, 'company' => trim((string)($input['company'] ?? '')) ?: null, 'phone' => $phone, 'email' => trim((string)($input['email'] ?? '')) ?: null,
                'to' => $owner['email'] ?? null, 'at' => $owner ? date('Y-m-d H:i:s') : null, 'src' => $src, 'pl' => json_encode([$src]), 'notes' => $notes, 'tags' => json_encode($tags)];
        try {
            $pdo->prepare("INSERT INTO leads (name, company, phone, email, source, status, platforms, notes, tags, category, assigned_to, assigned_at) VALUES (:name, :company, :phone, :email, :src, 'new', :pl, :notes, :tags, 'lead', :to, :at)")
                ->execute(array_combine(array_map(fn($k) => ':' . $k, array_keys($ins)), array_values($ins)));
        } catch (Throwable $e) {
            $pdo->prepare("INSERT INTO leads (name, phone, source, status, platforms, notes, category, assigned_to, assigned_at) VALUES (:name, :phone, :src, 'new', :pl, :notes, 'lead', :to, :at)")
                ->execute([':name' => $name, ':phone' => $phone, ':src' => $src, ':pl' => $ins['pl'], ':notes' => 'Tags: ' . implode(', ', $tags) . "\n" . $notes, ':to' => $ins['to'], ':at' => $ins['at']]);
        }
        $q = $pdo->prepare("SELECT id FROM leads WHERE phone = :p ORDER BY created_at DESC LIMIT 1"); $q->execute([':p' => $phone]); $leadId = (string)$q->fetchColumn();
    } finally { lead_phone_unlock($pdo, $lock); }

    if ($leadId) lead_note_activity($pdo, $leadId, '➕ Added from WhatsApp by ' . ($senderName ?: 'team') . ($via !== '' ? " (contacted us on {$via})" : '') . ($interest !== '' ? ". Interested in: $interest" : '.'));
    // the new owner is told (unless they added it themselves)
    if ($owner && mb_strtolower((string)$owner['email']) !== mb_strtolower($senderEmail) && function_exists('sendWhatsAppReply')) {
        try { $w = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE email = :e LIMIT 1"); $w->execute([':e' => $owner['email']]); if ($wa = $w->fetchColumn()) sendWhatsAppReply($wa, "New lead assigned to you: \"{$name}\" — {$phone}" . ($interest !== '' ? ". Interested in: {$interest}" : '') . '.'); } catch (Throwable $e) {}
    }
    // the same welcome WhatsApp as a website form lead (approved template)
    $welcome = null;
    if (!array_key_exists('send_welcome', $input) || !empty($input['send_welcome'])) {
        try {
            require_once __DIR__ . '/growth-lib.php';
            $tpl = defined('WEBSITE_WELCOME_TEMPLATE') && WEBSITE_WELCOME_TEMPLATE !== '' ? (string)WEBSITE_WELCOME_TEMPLATE : 'lead_welcome';
            $first = trim(explode(' ', $name)[0] ?? '') ?: 'there';
            [$okT, , $errT] = gSendWaTemplate($d, $tpl, 'en_US', [$first]);
            $welcome = $okT ? 'sent' : ('not sent: ' . mb_substr((string)$errT, 0, 200));
            if ($leadId) lead_note_activity($pdo, $leadId, $okT ? "Welcome WhatsApp sent (template {$tpl})." : 'Welcome WhatsApp NOT sent: ' . mb_substr((string)$errT, 0, 300));
        } catch (Throwable $e) { $welcome = 'not sent: ' . $e->getMessage(); }
    }
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Lead added from WhatsApp (Pro)', 'leads', :d, 'success', :u)")->execute([':d' => "{$name} {$phone}" . ($via !== '' ? " via {$via}" : ''), ':u' => $senderEmail ?: 'pro']); } catch (Throwable $e) {}
    return ['ok' => true, 'lead' => $name, 'phone' => $phone, 'source' => $src, 'tags' => $tags, 'assigned_to' => $owner['name'] ?? null, 'welcome_whatsapp' => $welcome ?? 'skipped (sender asked not to message)'];
}
