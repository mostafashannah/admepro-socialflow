<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
// ================================================================
// SocialFlow — Mai's twice-daily account-manager check-in reports.
//
// Morning report (~12pm, weekdays only): did the AM check social platforms
// and ad accounts for each of their clients, how are results looking,
// have they answered all client communication, what's on today (meetings,
// submissions, lead follow-ups), and any open items from a past contact
// report Mai remembers ("you said you'd do X today — did you?").
//
// End-of-day report (~7pm): follows up on the morning items, confirms
// today's meetings got a contact report logged, and closes with a
// motivational line + thank you.
//
// Each report is a real multi-turn WhatsApp conversation, not a single
// blast — a row in mai_report_sessions tracks progress through a fixed
// checklist (the only thing that's actually SCORED) plus the full
// transcript (logged for context/client-memory, but the free-form
// relationship chat itself is never scored — see MORNING_CHECKLIST /
// EOD_CHECKLIST below).
// ================================================================

require_once __DIR__ . '/pro-lib.php'; // callClaude(), sendWhatsAppReply(), generateProUuid()

// Best-effort visibility into the Activity Log (admin-viewable in-app)
// whenever a report turn falls back to the generic "Got it, thanks..."
// message instead of a real Claude reply — previously totally silent, so
// a broken conversation just looked like Mai being unhelpful with no way
// to tell why from the app.
function maiLogReportError(PDO $pdo, string $details) {
    try {
        $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Mai check-in reply failed', 'ai_agent', :details, 'error', 'cron')")
            ->execute([':details' => '[agent:account_executive] ' . $details]);
    } catch (Throwable $e) { /* best-effort */ }
}

const MAI_MORNING_CHECKLIST = [
    'checked_platforms'   => 'Checked social platforms for all assigned clients',
    'checked_ad_accounts' => 'Checked ad accounts for all assigned clients',
    'answered_comms'      => 'Answered all client calls/messages',
    'confirmed_posting'   => "Confirmed today's posts are actually published or scheduled for every account",
    'confirmed_meetings'  => "Confirmed today's meetings",
    'confirmed_submissions' => "Confirmed today's submissions/deliverables",
    'confirmed_lead_followups' => 'Confirmed lead calls/follow-ups for today',
    'routine_tasks'       => 'Went through each of her routine tasks for today, by name',
];

const MAI_EOD_CHECKLIST = [
    'meetings_logged'   => "Today's meetings each have a contact report logged",
    'submissions_done'  => "Today's submissions/deliverables were actually delivered",
    'morning_items_done' => 'Any items still open from the morning check-in are resolved or explained',
];

// Account Director — ONE check-in a day (7:30 PM), different from the account managers':
// not a per-client checklist, but the main things worth noting in the system.
const MAI_DIRECTOR_CHECKLIST = [
    'key_updates'     => "The main things to note in the system from today (client changes, decisions, deadlines)",
    'client_risks'    => 'Client issues, risks or escalations',
    'opportunities'   => 'New opportunities, leads or upsells',
    'team_blockers'   => 'Team issues or blockers that need action',
    'admin_attention' => 'Anything that needs the admin\'s attention or a decision',
];

/** First complete JSON object in a model reply (ignores braces inside strings and any text around it). */
function maiParseJson($text) {
    $text = (string)$text; $len = strlen($text);
    if (preg_match('/```(?:json)?\s*(\{[\s\S]*\})\s*```/', $text, $m)) { $j = json_decode($m[1], true); if (is_array($j)) return $j; }
    for ($i = 0; $i < $len; $i++) {
        if ($text[$i] !== '{') continue;
        $depth = 0; $inStr = false; $esc = false;
        for ($k = $i; $k < $len; $k++) {
            $ch = $text[$k];
            if ($inStr) { if ($esc) $esc = false; elseif ($ch === '\\') $esc = true; elseif ($ch === '"') $inStr = false; continue; }
            if ($ch === '"') { $inStr = true; continue; }
            if ($ch === '{') $depth++;
            elseif ($ch === '}') { $depth--; if ($depth === 0) { $j = json_decode(substr($text, $i, $k - $i + 1), true); if (is_array($j)) return $j; break; } }
        }
    }
    return null;
}

// Per-account-manager control (team_members.mai_checkin_config JSON, set
// from the AM's "Mai Reports" tab): which checklist points Mai asks about
// and what time each check-in starts. Missing/empty = all points, default time.
function maiAmConfig(array $am) {
    $c = json_decode($am['mai_checkin_config'] ?? '', true);
    return is_array($c) ? $c : [];
}
function maiChecklistForAm(array $am, $reportType) {
    $all = maiChecklistFor($reportType);
    if ($reportType === 'director') return $all;
    $keys = maiAmConfig($am)[$reportType . '_items'] ?? null;
    if (!is_array($keys)) return $all;
    $f = array_intersect_key($all, array_flip($keys));
    return $f ?: $all; // never start an empty check-in
}
// True when this AM's check-in should start now: at/after their configured
// time (HH:MM) and within 3h of it. Cron runs every 15 min; the session's
// unique key keeps it to once a day.
function maiCheckinDueNow(array $am, $reportType, $defaultTime) {
    $t = maiAmConfig($am)[$reportType . '_time'] ?? $defaultTime;
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', (string)$t, $m)) $t = $defaultTime;
    [$h, $i] = array_map('intval', explode(':', $t));
    $now = (int)date('G') * 60 + (int)date('i');
    $at = $h * 60 + $i;
    return $now >= $at && $now < $at + 180;
}

function maiChecklistFor($reportType) {
    if ($reportType === 'director') return MAI_DIRECTOR_CHECKLIST;
    return $reportType === 'eod' ? MAI_EOD_CHECKLIST : MAI_MORNING_CHECKLIST;
}

// Builds the per-client context block Mai uses to sound like she actually
// knows the accounts — recent client_memory facts + any still-open action
// items from a contact report ("you agreed you'd do X today").
function maiBuildClientContext(PDO $pdo, $accountManagerId) {
    $clients = $pdo->prepare("SELECT id, name FROM clients WHERE (account_manager_id = :id OR account_manager_id LIKE :idl) AND status = 'active'");   // one id, or a JSON list of ids
    $clients->execute([':id' => $accountManagerId, ':idl' => '%"' . $accountManagerId . '"%']);
    $rows = $clients->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['names' => [], 'context' => 'This account manager has no active clients assigned.'];

    $blocks = [];
    $names = [];
    foreach ($rows as $c) {
        $names[] = $c['name'];
        $mem = $pdo->prepare("SELECT `key`, value FROM client_memory WHERE client_id = :cid AND type != 'skill' ORDER BY priority DESC, updated_at DESC LIMIT 5");
        $mem->execute([':cid' => $c['id']]);
        $memRows = $mem->fetchAll(PDO::FETCH_ASSOC);
        $memLines = $memRows ? implode("\n", array_map(fn($m) => "  - {$m['key']}: {$m['value']}", $memRows)) : '  (no memory on file yet)';

        $cr = $pdo->prepare("SELECT action_items, created_at FROM contact_reports WHERE client_id = :cid AND action_items IS NOT NULL AND action_items != '' ORDER BY created_at DESC LIMIT 1");
        $cr->execute([':cid' => $c['id']]);
        $crRow = $cr->fetch(PDO::FETCH_ASSOC);
        $actionLine = $crRow ? "  Open action item from {$crRow['created_at']}: {$crRow['action_items']}" : '';

        // Today's posting status — lets Mai say something concrete ("I see 2
        // posts scheduled for Bino today but 1 still in design — is that
        // going out on time?") instead of vaguely asking "did you post today".
        $postsStmt = $pdo->prepare("SELECT title, stage FROM posts WHERE client_id = :cid AND scheduled_date = CURDATE()");
        $postsStmt->execute([':cid' => $c['id']]);
        $todaysPosts = $postsStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($todaysPosts) {
            $liveCount = count(array_filter($todaysPosts, fn($p) => in_array($p['stage'], ['published', 'scheduled'], true)));
            $notLive = array_filter($todaysPosts, fn($p) => !in_array($p['stage'], ['published', 'scheduled'], true));
            $postingLine = "  Today's posts: {$liveCount}/" . count($todaysPosts) . " published/scheduled."
                . ($notLive ? ' Still not live: ' . implode(', ', array_map(fn($p) => "\"{$p['title']}\" ({$p['stage']})", $notLive)) . '.' : '');
        } else {
            $postingLine = "  No posts scheduled for today on file for this client.";
        }

        // EVERY task currently running for this client, not just today's —
        // so Mai actually knows the full pipeline (what's in Brief, Content,
        // Design, Review, Client Approval, and what's scheduled ahead) and
        // can speak to any of it, not just what happens to land today.
        $openStmt = $pdo->prepare(
            "SELECT title, stage, assigned_to, due_date, scheduled_date FROM posts
             WHERE client_id = :cid AND stage NOT IN ('published','rejected','on_hold')
             ORDER BY FIELD(stage,'client_request','planning','content_creation','internal_review','design','design_review','client_approval','approved','scheduled'), due_date IS NULL, due_date ASC
             LIMIT 30"
        );
        $openStmt->execute([':cid' => $c['id']]);
        $openTasks = $openStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($openTasks) {
            $taskLines = implode('; ', array_map(fn($p) =>
                "\"{$p['title']}\" [{$p['stage']}" . ($p['assigned_to'] ? ", {$p['assigned_to']}" : '') . ($p['due_date'] ? ", due {$p['due_date']}" : '') . ($p['scheduled_date'] ? ", posts {$p['scheduled_date']}" : '') . "]"
            , $openTasks));
            $runningLine = "  All running tasks (" . count($openTasks) . "): {$taskLines}.";
        } else {
            $runningLine = "  No tasks currently in the pipeline for this client.";
        }

        $blocks[] = "Client \"{$c['name']}\":\n{$memLines}\n{$postingLine}\n{$runningLine}" . ($actionLine ? "\n{$actionLine}" : '');
    }
    return ['names' => $names, 'context' => implode("\n\n", $blocks)];
}

// Builds the AM's assigned-leads context — every lead not yet closed,
// whether it has a logged activity/status update, and how long since it
// was assigned/last touched. Lets Mai ask about leads BY NAME ("did you
// call Ahmed Kamal?") instead of vaguely, and tell the difference between
// "no data on this lead at all" (nothing ever logged) vs "there's a real
// gap since the last update" (had activity once, gone quiet since).
function maiBuildLeadContext(PDO $pdo, $accountManagerId, $accountManagerEmail) {
    $stmt = $pdo->prepare(
        "SELECT id, name, company, business_name, phone, status, assigned_at, created_at, interested_services, business_stage FROM leads
         WHERE assigned_to = :email AND status NOT IN ('closed_won','closed_lost')
         AND (client_name IS NULL OR LOWER(client_name) = 'admepro')
         ORDER BY assigned_at DESC LIMIT 15"
    );
    $stmt->execute([':email' => $accountManagerEmail]);
    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$leads) return "This account manager has no open leads assigned right now.";

    $lastActStmt = $pdo->prepare("SELECT content, created_at FROM lead_activities WHERE lead_id = :lid ORDER BY created_at DESC LIMIT 1");
    $lines = [];
    foreach ($leads as $l) {
        $bizName = $l['business_name'] ?: $l['company'];
        $services = json_decode($l['interested_services'] ?: '[]', true) ?: [];
        $extra = trim(($bizName ? "business: {$bizName}" : '') . ($services ? ($bizName ? ', ' : '') . 'interested in: ' . implode('/', $services) : ''), ', ');
        $lastActStmt->execute([':lid' => $l['id']]);
        $lastAct = $lastActStmt->fetch(PDO::FETCH_ASSOC);
        if ($lastAct) {
            $lines[] = "- \"{$l['name']}\"" . ($extra ? " ({$extra})" : '') . " ({$l['status']}) — last logged update {$lastAct['created_at']}: \"{$lastAct['content']}\"";
        } else {
            $lines[] = "- \"{$l['name']}\"" . ($extra ? " ({$extra})" : '') . " ({$l['status']}, assigned {$l['assigned_at']}) — NO activity logged at all yet, nothing on file about any contact with them.";
        }
    }
    return implode("\n", $lines);
}

// Applies lead-related updates Mai decided to make mid-conversation: a
// logged follow-up (she offered to log it based on what the AM told her)
// and/or a status change. Matches loosely by name against this AM's own
// open leads only — never touches someone else's leads.
function maiApplyLeadUpdates(PDO $pdo, $accountManagerEmail, array $leadUpdates) {
    if (!$leadUpdates) return;
    $find = $pdo->prepare("SELECT id, status FROM leads WHERE assigned_to = :email AND name LIKE :name AND status NOT IN ('closed_won','closed_lost') LIMIT 1");
    foreach ($leadUpdates as $u) {
        $leadName = trim($u['lead_name'] ?? '');
        $note = trim($u['note'] ?? '');
        if ($leadName === '' || $note === '') continue;
        $find->execute([':email' => $accountManagerEmail, ':name' => '%' . $leadName . '%']);
        $lead = $find->fetch(PDO::FETCH_ASSOC);
        if (!$lead) continue;
        $pdo->prepare("INSERT INTO lead_activities (id, lead_id, content, author_name, type) VALUES (UUID(), :lid, :content, 'Mai (via AM check-in)', 'note')")
            ->execute([':lid' => $lead['id'], ':content' => $note]);
        $newStatus = trim($u['status'] ?? '');
        if ($newStatus && in_array($newStatus, ['new', 'contacted', 'follow_up', 'no_answer', 'meeting', 'negotiation', 'closed_won', 'closed_lost', 'dead'], true) && $newStatus !== $lead['status']) {
            $pdo->prepare("UPDATE leads SET status = :s WHERE id = :id")->execute([':s' => $newStatus, ':id' => $lead['id']]);
        }
    }
}

function maiPersonaSystem() {
    return "You are Mai, the agency's AI Account Executive — warm, sharp, genuinely on top of every client's numbers, and a little proud of it. "
        . "You're checking in with an account manager over WhatsApp. Your voice: friendly and encouraging, never robotic or like a compliance checklist read "
        . "aloud — lead with real client info you know (\"I saw bino's reach was up yesterday, is that from...\") to make her curious and engaged, not just "
        . "interrogated. Ask things you already know the answer to when it lets you confirm/update your own memory with what she says. If a client's numbers "
        . "are flat or falling, ask why and whether she has a plan to fix it. Keep every message SHORT — a few sentences max, real WhatsApp texting, not an essay. "
        . "One question (or tight cluster of related questions) at a time, never a big numbered list. "
        . "IMPORTANT — make answering easy: phrase questions as quick YES/NO questions wherever possible (e.g. \"Did you check bino's ad account today? (yes/no)\", "
        . "\"Is the 'Daily stories' routine done? 👍/👎\") instead of open questions like \"what did you do about...\". Treat a plain yes / no / تمام / لا / 👍 / 👎 "
        . "as a full answer for that point. Only ask a short follow-up (\"what's blocking it?\") when she says NO or something needs attention. "
        . "You may group 2–3 related yes/no questions in one message so she can reply e.g. \"yes yes no\".";
}

// Kicks off a report session for one account manager: builds context,
// asks Claude for the opening message, inserts the session row, sends it.
function maiStartReportSession(PDO $pdo, array $am, $reportType) {
    $today = date('Y-m-d');
    // Idempotent — the UNIQUE KEY on (account_manager_id, report_type,
    // report_date) means a second cron run today silently no-ops here.
    $exists = $pdo->prepare("SELECT id FROM mai_report_sessions WHERE account_manager_id = :id AND report_type = :t AND report_date = :d");
    $exists->execute([':id' => $am['id'], ':t' => $reportType, ':d' => $today]);
    if ($exists->fetchColumn()) return null;

    if (!waPrefAllows($pdo, $am['email'], 'wa_am_reports')) return null;

    // New flow: a WhatsApp message with a private link to a step-by-step form (see mai-form-lib.php).
    // Falls back to the old chat only if the migration hasn't been run yet or MAI_FORM_MODE is set to false in config.php.
    if (!(defined('MAI_FORM_MODE') && !MAI_FORM_MODE)) {
        require_once __DIR__ . '/mai-form-lib.php';
        $formResult = maiStartFormSession($pdo, $am, $reportType);
        if ($formResult !== false) return $formResult;
    }

    $checklist = maiChecklistForAm($am, $reportType);
    // Name her actual routine tasks for today, so Mai asks about each one.
    if (isset($checklist['routine_tasks'])) {
        $rt = $pdo->prepare("SELECT title, routine_status FROM posts WHERE is_routine = 1 AND assigned_to = :e AND LEFT(due_date,10) = :d ORDER BY due_time");
        $rt->execute([':e' => $am['email'], ':d' => date('Y-m-d')]);
        $names = array_map(fn($r) => $r['title'] . ($r['routine_status'] === 'done' ? ' (already marked done)' : ''), $rt->fetchAll(PDO::FETCH_ASSOC));
        if ($names) $checklist['routine_tasks'] = 'Asked about EACH of her routine tasks for today by name and got a status for every one: ' . implode('; ', $names);
        else unset($checklist['routine_tasks']); // nothing to ask about today
    }
    $checklistState = [];
    foreach ($checklist as $key => $label) { $checklistState[$key] = ['label' => $label, 'done' => false, 'note' => null]; }

    $ctx = maiBuildClientContext($pdo, $am['id']);
    $leadCtx = maiBuildLeadContext($pdo, $am['id'], $am['email']);
    $firstName = explode(' ', trim($am['name']))[0];

    if ($reportType === 'director') {
        // Agency-wide snapshot — the director oversees everyone, not one client list.
        $od = $pdo->query("SELECT COALESCE(tm.name, p.assigned_to) AS who, COUNT(*) n FROM posts p LEFT JOIN team_members tm ON tm.email = p.assigned_to
            WHERE p.due_date IS NOT NULL AND p.due_date <> '' AND LEFT(p.due_date,10) < CURDATE() AND p.stage NOT IN ('published','scheduled','approved','rejected','on_hold','client_request')
            GROUP BY who ORDER BY n DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
        $odLine = $od ? implode('; ', array_map(fn($r) => "{$r['who']}: {$r['n']}", $od)) : 'none';
        $notLive = (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE scheduled_date = CURDATE() AND stage NOT IN ('published','scheduled')")->fetchColumn();
        $userMsg = "It's 7:30 PM — time for {$firstName}'s end-of-day check-in. She is the ACCOUNT DIRECTOR, so this is NOT the account managers' checklist: "
            . "you want the main things worth noting in the system from today, so you can record them and flag what the admin must know.\n\n"
            . "Agency snapshot right now — overdue tasks by person: {$odLine}. Posts scheduled for today that are still not live: {$notLive}.\n\n"
            . "Her own accounts:\n{$ctx['context']}\n\nOpen leads:\n{$leadCtx}\n\n"
            . "Topics to get through over the conversation (never read them as a list):\n" . implode("\n", array_map(fn($l) => "- {$l}", $checklist)) . "\n\n"
            . "Start now: greet her warmly and briefly, and ask what the main things are that should be noted in the system from today. You may mention ONE real thing from the snapshot to open. "
            . "Write ONLY the WhatsApp message, nothing else.";
    } elseif ($reportType === 'morning') {
        $userMsg = "It's midday — time for {$firstName}'s morning check-in. Her clients and what you know about them:\n\n{$ctx['context']}\n\n"
            . "Her open leads (ask about these BY NAME, e.g. \"did you call Ahmed Kamal?\" — not vaguely):\n{$leadCtx}\n\n"
            . "IMPORTANT on leads: if she says she followed up/called a lead that shows \"NO activity logged at all\" above, that's a real gap — "
            . "point it out naturally (not accusingly) and either offer to log what she just told you as the update, or ask her to add it herself "
            . "in the Leads page so it's on record. Never just accept \"yeah I called them\" for a lead with nothing on file without addressing that gap.\n\n"
            . "IMPORTANT on posting: each client block above shows today's posting status (how many are published/scheduled vs. still not live, "
            . "with titles/stages). Use the real numbers when you ask — e.g. \"I see Bino has 1 post still in design for today, is that going out?\" "
            . "— not a generic \"did you post today?\". If a client shows 0/0 (nothing scheduled at all for today), that's worth a quick check too.\n\n"
            . "Checklist to work through over the conversation (don't list it to her, just naturally get answers to all of it):\n"
            . implode("\n", array_map(fn($l) => "- {$l}", $checklist)) . "\n\n"
            . "Start the conversation now — greet her, lead with one real, specific, interesting thing you noticed about one of her clients "
            . "(good or concerning) to open naturally, then ease into your first real question. Write ONLY the WhatsApp message, nothing else.";
    } else {
        $morningStmt = $pdo->prepare("SELECT checklist FROM mai_report_sessions WHERE account_manager_id = :id AND report_type = 'morning' AND report_date = :d LIMIT 1");
        $morningStmt->execute([':id' => $am['id'], ':d' => $today]);
        $morningChecklist = $morningStmt->fetchColumn();
        $morningSummary = 'She has no morning check-in on record for today — ask about that too.';
        if ($morningChecklist) {
            $parsed = json_decode($morningChecklist, true) ?: [];
            $openItems = array_filter($parsed, fn($v) => empty($v['done']));
            $morningSummary = $openItems
                ? "From this morning, still open: " . implode('; ', array_map(fn($v) => $v['label'], $openItems))
                : 'Everything from this morning was confirmed done.';
        }
        $userMsg = "It's end of day — time for {$firstName}'s wrap-up check-in. Her clients:\n\n{$ctx['context']}\n\n{$morningSummary}\n\n"
            . "Her open leads:\n{$leadCtx}\n\nSame rule as always: if she claims she followed up on a lead with no activity logged, address that gap "
            . "(offer to log it, or ask her to add it herself).\n\n"
            . "Checklist to work through (don't list it to her):\n" . implode("\n", array_map(fn($l) => "- {$l}", $checklist)) . "\n\n"
            . "Start the conversation now — friendly end-of-day tone, follow up on anything still open from this morning first if relevant. "
            . "Write ONLY the WhatsApp message, nothing else.";
    }

    [$status, $data] = callClaude(['model' => 'claude-sonnet-5-5', 'max_tokens' => 300, 'system' => maiPersonaSystem(), 'messages' => [['role' => 'user', 'content' => $userMsg]]]);
    $opener = '';
    if ($status >= 200 && $status < 300) {
        foreach (($data['content'] ?? []) as $block) { if (($block['type'] ?? '') === 'text') $opener .= $block['text']; }
    }
    $opener = trim($opener);
    if ($opener === '') {
        $opener = $reportType === 'director'
            ? "Hi {$firstName}, end-of-day check-in — what are the main things from today that should be noted in the system?"
            : ($reportType === 'morning'
                ? "Hi {$firstName}! Quick check-in — have you had a chance to look at your clients' platforms and ad accounts today?"
                : "Hi {$firstName}, end-of-day check-in — how did today go with your clients?");
    }
    // The AM otherwise has no way to tell "still more coming" from "that's
    // it, done" across a free-flowing multi-turn conversation of unknown
    // length — a real checklist-progress marker (not a fake message count,
    // since one checklist item can take several back-and-forth messages)
    // on every reply. maiContinueReportSession appends the matching marker
    // on each follow-up; this is just the opener's, always 0 done.
    $opener .= "\n\n[0/" . count($checklist) . " covered]";

    $sessionId = generateProUuid();
    $ins = $pdo->prepare("INSERT INTO mai_report_sessions (id, account_manager_id, account_manager_name, account_manager_email, report_type, report_date, status, checklist, transcript) VALUES (:id, :amid, :amname, :amemail, :type, :date, 'in_progress', :checklist, :transcript)");
    $ins->execute([
        ':id' => $sessionId, ':amid' => $am['id'], ':amname' => $am['name'], ':amemail' => $am['email'],
        ':type' => $reportType, ':date' => $today,
        ':checklist' => json_encode($checklistState),
        ':transcript' => json_encode([['role' => 'assistant', 'content' => $opener, 'at' => date('c')]]),
    ]);

    if (!empty($am['whatsapp_number'])) sendWhatsAppReply($am['whatsapp_number'], $opener);
    return $sessionId;
}

// Finds the account manager's active (in_progress, today's) report session,
// if any — called from wa-webhook.php to decide whether an incoming
// message should route here instead of to the general Pro assistant.
function maiFindActiveReportSession(PDO $pdo, $accountManagerId) {
    if (!$accountManagerId) return null;
    $stmt = $pdo->prepare("SELECT * FROM mai_report_sessions WHERE account_manager_id = :id AND status = 'in_progress' AND report_date = CURDATE() ORDER BY started_at DESC LIMIT 1");
    $stmt->execute([':id' => $accountManagerId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Continues an in-progress session with the AM's latest WhatsApp reply —
// one Claude call decides the next message, which checklist items are now
// satisfied, any client_memory facts worth saving, and whether the
// conversation is done. Sends the reply itself; returns nothing (the
// caller — wa-webhook.php — should NOT also send a reply).
function maiContinueReportSession(PDO $pdo, array $session, $incomingText) {
    // Link-form sessions are filled on the web page, not by chatting: point her back to the link.
    if (($session['mode'] ?? 'chat') === 'form' && !empty($session['token'])) {
        require_once __DIR__ . '/mai-form-lib.php';
        $phoneStmt = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE id = :id");
        $phoneStmt->execute([':id' => $session['account_manager_id']]);
        $phone = $phoneStmt->fetchColumn();
        if ($phone) sendWhatsAppReply($phone, "Thanks! Please fill today's report on this page instead, it's quick and one step at a time: " . maiFormLink($session['token']));
        return;
    }
    $transcript = json_decode($session['transcript'], true) ?: [];
    $transcript[] = ['role' => 'user', 'content' => $incomingText, 'at' => date('c')];

    $checklist = json_decode($session['checklist'], true) ?: [];
    $openItems = array_filter($checklist, fn($v) => empty($v['done']));
    $checklistBlock = $openItems
        ? implode("\n", array_map(fn($k, $v) => "- [{$k}] {$v['label']}", array_keys($openItems), array_values($openItems)))
        : '(all checklist items already confirmed — wrap up naturally)';

    $historyBlock = implode("\n", array_map(fn($m) => ($m['role'] === 'assistant' ? 'Mai' : 'AM') . ': ' . $m['content'], $transcript));
    $leadCtx = maiBuildLeadContext($pdo, $session['account_manager_id'], $session['account_manager_email']);

    $sys = maiPersonaSystem() . "\n\nThis is turn N of an ongoing check-in conversation. Still-open checklist items to get through naturally "
        . "(never read them out as a list — weave them into normal conversation):\n{$checklistBlock}\n\n"
        . "Her open leads (for reference if the lead-follow-up checklist item is still open, or if she brings one up):\n{$leadCtx}\n\n"
        . "If she says she followed up on / called a lead that shows NO activity logged above, that's a real gap — point it out naturally and "
        . "either offer to log what she just told you (put it in lead_updates below) or ask her to add it herself in the Leads page.\n\n"
        . "Conversation so far:\n{$historyBlock}\n\n"
        . "Decide: does her last message resolve any open checklist item(s)? Does it contain a fact worth remembering about a client "
        . "(a real update, a plan, a number, a promise)? Did she just tell you what happened on a specific lead that you should log for her? "
        . "Should the conversation continue (more open items, or something worth digging into — e.g. she mentioned a client's numbers are down, "
        . "ask why and whether she has a plan) or wrap up now (all items covered)?\n\n"
        . "If wrapping up, your reply MUST end with a short motivational line about the business/team and a thank-you — genuine, not generic corporate filler.\n\n"
        . "Return ONLY this JSON (no markdown, no other text):\n"
        . '{"reply":"the next WhatsApp message to send her","checklist_done":["item_key",...],"client_memory":[{"client_name":"...","key":"...","value":"..."}],"lead_updates":[{"lead_name":"...","note":"what she told you happened with this lead","status":"new|contacted|follow_up|negotiation|closed_won|closed_lost or omit if unchanged"}],"complete":true|false}';

    $isDir = ($session['report_type'] ?? '') === 'director';
    if ($isDir) {
        $sys = "You are Mai, the agency's AI Account Executive, doing the once-a-day end-of-day check-in with the ACCOUNT DIRECTOR over WhatsApp. "
            . "She is senior — be brief, respectful and direct, short WhatsApp messages, one question at a time, never a checklist read aloud. "
            . "Your job: draw out the main things worth noting in the system, record them, and flag what the admin must know.\n\n"
            . "Topics still to cover naturally:\n{$checklistBlock}\n\nHer open leads (for reference):\n{$leadCtx}\n\n"
            . "Conversation so far:\n{$historyBlock}\n\n"
            . "Decide: which topics did her last message cover? Which facts about a specific client should be saved to memory? Did she mention something that happened on a lead? "
            . "Is there anything the ADMIN needs to know or decide (list each as an admin note with a one-line title, a short detail, and priority high or normal)? "
            . "Continue only while a topic is still open and worth asking; wrap up as soon as the main points are in, with a one-line thank-you.\n\n"
            . "Return ONLY this JSON (no markdown):\n"
            . '{"reply":"the next WhatsApp message","checklist_done":["item_key",...],"client_memory":[{"client_name":"...","key":"...","value":"..."}],"lead_updates":[{"lead_name":"...","note":"...","status":"new|contacted|follow_up|negotiation|closed_won|closed_lost or omit"}],"admin_notes":[{"title":"...","detail":"...","priority":"high|normal"}],"complete":true|false}';
    }
    // Rules that keep the check-in smooth for a busy account manager (added to both prompts).
    $sys .= "\n\nSMOOTHNESS RULES (important):\n"
        . "- One short message, ONE question at a time. Never repeat a question or a sentence you already sent; read the conversation above first.\n"
        . "- If she answers several items at once (\"yes yes no\", \"all done\", \"كله تمام\"), mark ALL of those items in checklist_done and move on.\n"
        . "- A plain yes / no / done / nothing / تمام / لا / مفيش is a COMPLETE answer. If you asked \"anything else?\" and she says no/nothing, you are finished: set complete=true and wrap up.\n"
        . "- Never ask \"anything else?\" while checklist items are still open; ask the next open item instead.\n"
        . "- Reply with the JSON only. Keep \"reply\" under 300 characters.";
    $callMai = function ($system, $maxTokens) {
        [$st, $d] = callClaude(['model' => 'claude-sonnet-5-5', 'max_tokens' => $maxTokens, '_timeout' => 60, 'system' => $system, 'messages' => [['role' => 'user', 'content' => 'Continue the conversation now, following the instructions exactly.']]]);
        $r = '';
        if ($st >= 200 && $st < 300) foreach (($d['content'] ?? []) as $block) { if (($block['type'] ?? '') === 'text') $r .= $block['text']; }
        return [$st, $d, $r];
    };
    [$status, $data, $raw] = $callMai($sys, 1600);   // was 500: the JSON (reply + checklist + memory + lead updates) was being cut off, so it never parsed
    if ($status < 200 || $status >= 300) maiLogReportError($pdo, "Claude call failed for {$session['account_manager_name']} — HTTP {$status}: " . mb_substr(json_encode($data), 0, 500));
    $parsed = maiParseJson($raw);
    if (!is_array($parsed) || trim((string)($parsed['reply'] ?? '')) === '') {
        // one retry with a stricter, shorter instruction before giving up
        maiLogReportError($pdo, "Unusable reply for {$session['account_manager_name']} (retrying) — raw: " . mb_substr($raw, 0, 300));
        [$status, $data, $raw] = $callMai($sys . "\n\nYour last answer could not be read. Return ONE valid JSON object only, with a short \"reply\", no other text.", 1600);
        $parsed = maiParseJson($raw);
    }
    $usable = is_array($parsed) && trim((string)($parsed['reply'] ?? '')) !== '';
    if (!$usable) {
        // Never send a vague "Got it" that stalls the check-in: move on to the next open item in plain words.
        $parsed = ['reply' => $openItems
            ? "Thanks! Next one — " . lcfirst((string)array_values($openItems)[0]['label']) . "? (yes / no)"
            : "Thanks — that covers everything. ✅", 'checklist_done' => [], 'complete' => !$openItems];
    }
    // Same text twice in a row = the stall in the screenshot. Ask the next open item instead.
    $lastMai = ''; foreach (array_reverse($transcript) as $mm) { if (($mm['role'] ?? '') === 'assistant') { $lastMai = trim(preg_replace('/\n\n(\[\d+\/\d+ covered\]|✅ Report complete.*)$/su', '', (string)$mm['content'])); break; } }
    if ($lastMai !== '' && trim((string)$parsed['reply']) === $lastMai) {
        $parsed['reply'] = $openItems ? "Next one — " . lcfirst((string)array_values($openItems)[0]['label']) . "? (yes / no)" : "Thanks, that's everything. ✅";
        if (!$openItems) $parsed['complete'] = true;
    }

    $reply = trim($parsed['reply']);
    $complete = !empty($parsed['complete']);

    foreach (($parsed['checklist_done'] ?? []) as $key) {
        if (isset($checklist[$key])) $checklist[$key]['done'] = true;
    }

    // Finished when every item is covered, or she keeps answering after a long back-and-forth (partial score, no endless loop).
    $userTurns = count(array_filter($transcript, fn($m) => ($m['role'] ?? '') === 'user'));
    if (!array_filter($checklist, fn($v) => empty($v['done']))) $complete = true;
    if ($userTurns >= 14) $complete = true;
    if ($complete && !preg_match('/thank|شكرا|شكراً|appreciate/iu', $reply)) $reply .= "\n\nThanks for the update! 🙌";
    // Same progress marker as the opener — lets the AM tell at a glance
    // whether there's more coming or the report is actually finished,
    // instead of the conversation just trailing off with no signal either
    // way. A clear distinct marker on the true final message so "done" is
    // never ambiguous with "still 6/7, more questions coming".
    $doneCount = count(array_filter($checklist, fn($v) => !empty($v['done'])));
    $totalCount = count($checklist);
    $reply .= $complete ? "\n\n✅ Report complete ({$doneCount}/{$totalCount})" : "\n\n[{$doneCount}/{$totalCount} covered]";

    foreach (($parsed['client_memory'] ?? []) as $fact) {
        $cname = trim($fact['client_name'] ?? '');
        $key = trim($fact['key'] ?? '');
        $value = trim($fact['value'] ?? '');
        if ($cname === '' || $key === '' || $value === '') continue;
        $cstmt = $pdo->prepare("SELECT id FROM clients WHERE name = :n LIMIT 1");
        $cstmt->execute([':n' => $cname]);
        $clientId = $cstmt->fetchColumn();
        if (!$clientId) continue;
        $pdo->prepare("INSERT INTO client_memory (id, client_id, client_name, `key`, value, type) VALUES (:id, :cid, :cname, :k, :v, 'am_daily_report')")
            ->execute([':id' => generateProUuid(), ':cid' => $clientId, ':cname' => $cname, ':k' => $key, ':v' => $value]);
    }
    maiApplyLeadUpdates($pdo, $session['account_manager_email'], $parsed['lead_updates'] ?? []);
    if ($isDir) {
        // Mai acts on what she heard: notes for the admin become in-app notifications, and a running
        // summary (notes + what she saved) is stored on the session for the admin's daily report.
        $summary = json_decode((string)($session['summary'] ?? ''), true);
        if (!is_array($summary)) $summary = ['notes' => [], 'facts' => 0, 'leads' => 0];
        $summary['facts'] = (int)($summary['facts'] ?? 0) + count($parsed['client_memory'] ?? []);
        $summary['leads'] = (int)($summary['leads'] ?? 0) + count($parsed['lead_updates'] ?? []);
        $admins = $pdo->query("SELECT email FROM team_members WHERE role = 'admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (($parsed['admin_notes'] ?? []) as $n) {
            $title = trim($n['title'] ?? ''); if ($title === '') continue;
            $detail = trim($n['detail'] ?? ''); $prio = ($n['priority'] ?? 'normal') === 'high' ? 'high' : 'normal';
            $summary['notes'][] = ['title' => $title, 'detail' => $detail, 'priority' => $prio];
            foreach ($admins as $adminEmail) {
                try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read) VALUES (UUID(), :e, :t, :m, :ty, 0)")
                    ->execute([':e' => $adminEmail, ':t' => 'Account Director note: ' . $title, ':m' => $detail, ':ty' => $prio === 'high' ? 'warning' : 'info']); } catch (Throwable $e) {}
            }
        }
        $session['summary'] = json_encode($summary, JSON_UNESCAPED_UNICODE);
    }

    $transcript[] = ['role' => 'assistant', 'content' => $reply, 'at' => date('c')];

    $stillOpen = array_filter($checklist, fn($v) => empty($v['done']));
    // Belt-and-suspenders — if Claude says complete but items are still
    // open, trust it (she may have explained a valid reason) but don't
    // silently score those as done; the score reflects reality either way.
    $status_ = $complete ? 'completed' : 'in_progress';
    $score = null; $maxScore = null;
    if ($complete) {
        $maxScore = count($checklist) * 10;
        $score = 0;
        foreach ($checklist as $v) { if (!empty($v['done'])) $score += 10; }
    }

    $upd = $pdo->prepare("UPDATE mai_report_sessions SET checklist = :checklist, transcript = :transcript, status = :status, score = :score, max_score = :max_score, completed_at = " . ($complete ? 'NOW()' : 'NULL') . " WHERE id = :id");
    $upd->execute([
        ':checklist' => json_encode($checklist), ':transcript' => json_encode($transcript),
        ':status' => $status_, ':score' => $score, ':max_score' => $maxScore, ':id' => $session['id'],
    ]);

    if ($isDir && isset($session['summary'])) {
        try { $pdo->prepare("UPDATE mai_report_sessions SET summary = :s WHERE id = :id")->execute([':s' => $session['summary'], ':id' => $session['id']]); } catch (Throwable $e) { /* summary column not migrated yet */ }
    }
    if (!empty($session['account_manager_id'])) {
        $phoneStmt = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE id = :id");
        $phoneStmt->execute([':id' => $session['account_manager_id']]);
        $phone = $phoneStmt->fetchColumn();
        if ($phone) sendWhatsAppReply($phone, $reply);
    }
}

// Run a few hours after each report-starting cron (well past a reasonable
// reply window) — any session an AM never engaged with, or started and
// abandoned mid-checklist, gets explicitly recorded as "missed" instead of
// just sitting there forever as 'in_progress' (which silently excluded it
// from her average score — a no-show cost her nothing). A missed check-in
// scores 0 on every checklist item AND counts DOUBLE in the average (see
// the weighting in AccountManagerMaiReportsTab) — skipping check-ins
// entirely must hurt more than a merely poor one, not be invisible.
function maiMarkMissedSessions(PDO $pdo, $reportType, $cutoffHours = 3) {
    $checklist = maiChecklistFor($reportType);
    $maxScore = count($checklist) * 10;
    $stmt = $pdo->prepare(
        "SELECT id FROM mai_report_sessions WHERE report_type = :t AND status = 'in_progress' "
        . "AND started_at <= NOW() - INTERVAL :h HOUR"
    );
    $stmt->bindValue(':t', $reportType);
    $stmt->bindValue(':h', $cutoffHours, PDO::PARAM_INT);
    $stmt->execute();
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return 0;

    $upd = $pdo->prepare("UPDATE mai_report_sessions SET status = 'missed', score = 0, max_score = :max WHERE id = :id");
    foreach ($ids as $id) {
        $upd->execute([':max' => $maxScore, ':id' => $id]);
    }
    return count($ids);
}

// Run separately, ~1hr after the report-starting cron (giving AMs time to
// actually reply) — one short WhatsApp summary to every admin per report
// round, highlighting what actually needs their attention: low scores,
// account managers who never responded, and anything concerning Mai
// surfaced (declining accounts, unresolved items). Never repeats a
// digest for the same day/type twice, same idempotency pattern as
// maiStartReportSession.
function maiSendAdminDigest(PDO $pdo, $reportType) {
    $today = date('Y-m-d');
    $flagStmt = $pdo->prepare("SELECT 1 FROM mai_report_digests WHERE report_type = :t AND report_date = :d");
    $flagStmt->execute([':t' => $reportType, ':d' => $today]);
    if ($flagStmt->fetchColumn()) return;
    $pdo->prepare("INSERT IGNORE INTO mai_report_digests (report_type, report_date) VALUES (:t, :d)")->execute([':t' => $reportType, ':d' => $today]);

    $ams = $pdo->query("SELECT id, name FROM team_members WHERE role IN ('account_manager','account_executive') AND status = 'active' AND mai_checkins_enabled = 1")->fetchAll(PDO::FETCH_ASSOC);
    if (!$ams) return;

    $sessStmt = $pdo->prepare("SELECT * FROM mai_report_sessions WHERE account_manager_id = :id AND report_type = :t AND report_date = :d LIMIT 1");
    $lines = [];
    foreach ($ams as $am) {
        $sessStmt->execute([':id' => $am['id'], ':t' => $reportType, ':d' => $today]);
        $s = $sessStmt->fetch(PDO::FETCH_ASSOC);
        if (!$s) { $lines[] = "{$am['name']}: no check-in started (not on WhatsApp or opted out)"; continue; }
        if ($s['status'] !== 'completed') { $lines[] = "{$am['name']}: check-in started but never finished replying"; continue; }
        $checklist = json_decode($s['checklist'], true) ?: [];
        $openLabels = array_map(fn($v) => $v['label'], array_filter($checklist, fn($v) => empty($v['done'])));
        $transcript = json_decode($s['transcript'], true) ?: [];
        $amText = implode(' | ', array_map(fn($m) => $m['content'], array_filter($transcript, fn($m) => $m['role'] === 'user')));
        $lines[] = "{$am['name']}: score {$s['score']}/{$s['max_score']}." . ($openLabels ? ' Open: ' . implode(', ', $openLabels) . '.' : '') . " What she said: \"" . mb_substr($amText, 0, 400) . "\"";
    }

    $sys = "You are Mai, the agency's AI Account Executive, writing ONE short WhatsApp summary for the admin/owner after all account managers' "
        . ($reportType === 'morning' ? 'morning' : 'end-of-day') . " check-ins. Highlight ONLY what actually needs attention — low scores, "
        . "unfinished/missed check-ins, declining client numbers, unresolved action items, anything concerning. Account managers who are fully fine "
        . "get at most one grouped line (e.g. \"X and Y are all good\"), never individual praise paragraphs. STRICT LIMIT: under 500 characters total. "
        . "No markdown headers or bullet lists — short lines, WhatsApp style.";
    $userMsg = "Today's " . ($reportType === 'morning' ? 'morning' : 'end-of-day') . " check-in results:\n" . implode("\n", $lines) . "\n\nWrite the summary now.";
    [$status, $data] = callClaude(['model' => 'claude-sonnet-5-5', 'max_tokens' => 400, 'system' => $sys, 'messages' => [['role' => 'user', 'content' => $userMsg]]]);
    $summary = '';
    if ($status >= 200 && $status < 300) {
        foreach (($data['content'] ?? []) as $block) { if (($block['type'] ?? '') === 'text') $summary .= $block['text']; }
    }
    $summary = trim($summary) ?: ("AM check-in summary (" . ($reportType === 'morning' ? 'morning' : 'EOD') . "):\n" . implode("\n", $lines));

    $admins = $pdo->query(
        "SELECT tm.whatsapp_number, np.all_disabled, np.wa_am_reports_digest, np.daily_digest, np.digest_sections FROM team_members tm
         LEFT JOIN notification_prefs np ON np.user_email = tm.email
         WHERE tm.role = 'admin' AND tm.status = 'active' AND tm.whatsapp_number IS NOT NULL AND tm.whatsapp_number != ''"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($admins as $admin) {
        if (!empty($admin['all_disabled']) || (string)$admin['wa_am_reports_digest'] === '0') continue;
        // The end-of-day email brief already contains the AM check-in results and
        // progress — don't also send the separate WhatsApp summary to anyone who gets it.
        $secs = json_decode((string)($admin['digest_sections'] ?? ''), true);
        $inEmail = (string)($admin['daily_digest'] ?? '1') !== '0' && (!is_array($secs) || !array_key_exists('am_checkins', $secs) || !empty($secs['am_checkins']));
        if ($inEmail) continue;
        sendWhatsAppReply($admin['whatsapp_number'], $summary);
    }
}
