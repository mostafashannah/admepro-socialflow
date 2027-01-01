<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
// Shared "Pro" assistant logic used by wa-webhook.php and CLI test scripts.
require_once __DIR__ . '/recruitment-mail-lib.php';
require_once __DIR__ . '/ai-outage-notify.php';

// Lightweight HTML email wrapper for recruitment action emails triggered
// from WhatsApp — deliberately simple (not the full branded template used
// by the app/cron) since these are one-off action emails, not the polished
// candidate-facing confirmation flow.
function proEmailBase(string $bodyHtml): string {
    return '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px">'
        . $bodyHtml
        . '<table width="100%" style="border-top:1px solid #e5e7eb;margin-top:24px;padding-top:20px"><tr><td>'
        . '<p style="margin:0 0 4px;font-size:14px;font-weight:700;color:#111827">Admepro Recruitment Team</p>'
        . '<p style="margin:0;font-size:13px;color:#6b7280">145 El Banafsig 3, New Cairo, Cairo</p>'
        . '<p style="margin:0;font-size:13px;color:#6b7280">hello@admepro.com &middot; +20 100 037 0140</p>'
        . '</td></tr></table></div>';
}
function proEmailBtn(string $url, string $label): string {
    return '<p style="margin:0 0 20px"><a href="' . htmlspecialchars($url) . '" style="display:inline-block;padding:12px 24px;background:#d90b2c;color:#ffffff;border-radius:8px;font-weight:700;font-size:14px;text-decoration:none">' . htmlspecialchars($label) . '</a></p>';
}

// Downloads a WhatsApp media object (voice note, etc) by its media id and
// returns [bytes, mime_type] — or [null, null] on any failure. Two-step
// Graph API dance: media id -> signed CDN URL -> raw bytes, both requests
// authenticated with the WhatsApp access token.
function downloadWhatsAppMedia(string $mediaId) {
    if (!defined('WA_ACCESS_TOKEN') || !WA_ACCESS_TOKEN) return [null, null];
    $ch = curl_init("https://graph.facebook.com/v19.0/{$mediaId}");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WA_ACCESS_TOKEN],
        CURLOPT_TIMEOUT => 20,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    $meta = json_decode($res, true);
    $url = $meta['url'] ?? null;
    $mime = $meta['mime_type'] ?? 'audio/ogg';
    if (!$url) return [null, null];

    $ch2 = curl_init($url);
    curl_setopt_array($ch2, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WA_ACCESS_TOKEN],
        CURLOPT_TIMEOUT => 30,
    ]);
    $bytes = curl_exec($ch2);
    curl_close($ch2);
    return $bytes ? [$bytes, $mime] : [null, null];
}

// Saves a WhatsApp photo or PDF straight to disk (same storage the app's own
// uploadToStorage() writes to via storage.php) and returns its public URL —
// used so a receipt/invoice photo or PDF sent to Pro can end up attached to
// the expense record it gets logged against, the same "attachments" JSON
// field the Finance page's own upload UI already writes to.
function saveReceiptImage(string $bytes, string $mimeType): ?string {
    if (!defined('STORAGE_ROOT') || !defined('STORAGE_PUBLIC_URL')) {
        error_log('[saveReceiptImage] STORAGE_ROOT/STORAGE_PUBLIC_URL not defined in config.php — receipt photo cannot be saved.');
        return null;
    }
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'][$mimeType] ?? 'jpg';
    $path = 'wa-receipts/' . date('Y/m') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = STORAGE_ROOT . '/finance-docs/' . $path;
    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log("[saveReceiptImage] mkdir failed for {$dir}");
        return null;
    }
    if (file_put_contents($dest, $bytes) === false) {
        error_log("[saveReceiptImage] file_put_contents failed writing to {$dest} — check STORAGE_ROOT permissions for the web server user.");
        return null;
    }
    return STORAGE_PUBLIC_URL . '/finance-docs/' . $path;
}

// Saves the raw voice-note bytes (not just its transcript) so a contact
// report saved from it can link back to the original recording.
function saveVoiceRecording(string $bytes, string $mimeType): ?string {
    if (!defined('STORAGE_ROOT') || !defined('STORAGE_PUBLIC_URL')) return null;
    $ext = ['audio/ogg' => 'ogg', 'audio/opus' => 'opus', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/amr' => 'amr'][$mimeType] ?? 'ogg';
    $path = 'wa-voice-notes/' . date('Y/m') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = STORAGE_ROOT . '/socialflow-media/' . $path;
    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        error_log("[saveVoiceRecording] mkdir failed for {$dir}");
        return null;
    }
    if (file_put_contents($dest, $bytes) === false) {
        error_log("[saveVoiceRecording] file_put_contents failed writing to {$dest}");
        return null;
    }
    return STORAGE_PUBLIC_URL . '/socialflow-media/' . $path;
}

// Transcribes audio bytes via OpenAI's Whisper endpoint. Requires
// OPENAI_API_KEY in config.php — returns null (not an error) if that's not
// configured, so the caller can tell the user voice notes aren't set up yet
// instead of throwing.
// $errorOut (optional, by-reference) is populated with a human-readable
// reason on failure — existing callers that don't pass it are unaffected,
// they just keep getting null with no detail (same as before).
// $originalFilename (optional) — when the caller has the real uploaded
// filename (e.g. "Side Al Tesein... .m4a"), its extension is trusted over
// guessing from the MIME type, which browsers report inconsistently
// (an .m4a file might come through as "audio/x-m4a", "audio/m4a", or even
// "audio/mp4" depending on browser/OS) — the filename is the one thing
// that's actually reliable here, and OpenAI supports it directly:
// flac/m4a/mp3/mp4/mpeg/mpga/oga/ogg/wav/webm.
// Re-encodes an oversized recording down to mono 32kbps AAC (m4a) via ffmpeg
// so long calls/meetings (e.g. 50+ min) still fit under Whisper's 25MB cap
// instead of just failing outright. Returns compressed bytes, or null if
// ffmpeg isn't available or the conversion fails.
function compressAudioForWhisper(string $bytes, string $originalFilename) {
    $ffmpegPath = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
    if (!$ffmpegPath) return null;

    $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION)) ?: 'audio';
    $inFile = tempnam(sys_get_temp_dir(), 'wa_voice_in_') . '.' . $ext;
    $outFile = tempnam(sys_get_temp_dir(), 'wa_voice_out_') . '.m4a';
    file_put_contents($inFile, $bytes);

    $cmd = sprintf(
        '%s -y -i %s -ac 1 -c:a aac -b:a 32k %s 2>&1',
        escapeshellcmd($ffmpegPath),
        escapeshellarg($inFile),
        escapeshellarg($outFile)
    );
    exec($cmd, $out, $exitCode);
    @unlink($inFile);

    if ($exitCode !== 0 || !file_exists($outFile) || filesize($outFile) === 0) {
        @unlink($outFile);
        return null;
    }

    $compressed = file_get_contents($outFile);
    @unlink($outFile);
    return $compressed ?: null;
}

function transcribeAudio(string $bytes, string $mimeType, ?string &$errorOut = null, ?string $originalFilename = null) {
    if (!defined('OPENAI_API_KEY') || !OPENAI_API_KEY) { $errorOut = 'OPENAI_API_KEY is not configured.'; return null; }

    // Whisper's hard limit is 25MB — a long recording (e.g. a 50min call)
    // routinely exceeds this, and OpenAI's rejection was previously silently
    // swallowed as a generic null, giving no clue why "it just doesn't work"
    // for longer files.
    $sizeMb = strlen($bytes) / 1024 / 1024;
    if ($sizeMb > 24.5) {
        $compressed = compressAudioForWhisper($bytes, $originalFilename ?: 'audio');
        if ($compressed === null) {
            $errorOut = sprintf('This audio file is %.1fMB — Whisper only accepts files up to 25MB, and automatic compression failed (is ffmpeg installed?). Trim it or export at a lower bitrate and try again.', $sizeMb);
            return null;
        }
        $newSizeMb = strlen($compressed) / 1024 / 1024;
        if ($newSizeMb > 24.5) {
            $errorOut = sprintf('This audio file is %.1fMB and is still %.1fMB after compression — Whisper only accepts files up to 25MB. Trim it and try again.', $sizeMb, $newSizeMb);
            return null;
        }
        $bytes = $compressed;
        $mimeType = 'audio/mp4';
        $originalFilename = 'compressed.m4a';
    }

    $whisperExts = ['flac', 'm4a', 'mp3', 'mp4', 'mpeg', 'mpga', 'oga', 'ogg', 'wav', 'webm'];
    $ext = null;
    if ($originalFilename) {
        $fromName = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if (in_array($fromName, $whisperExts, true)) $ext = $fromName;
    }
    if (!$ext) {
        // Fallback: guess from MIME type only when there's no usable filename.
        $extMap = ['ogg' => 'ogg', 'x-m4a' => 'm4a', 'm4a' => 'm4a', 'mp4' => 'm4a', 'webm' => 'webm', 'flac' => 'flac', 'mpeg' => 'mp3', 'mp3' => 'mp3', 'wav' => 'wav'];
        $ext = 'oga';
        foreach ($extMap as $needle => $mapped) { if (str_contains($mimeType, $needle)) { $ext = $mapped; break; } }
    }
    $tmpFile = tempnam(sys_get_temp_dir(), 'wa_voice_') . '.' . $ext;
    file_put_contents($tmpFile, $bytes);

    // Names Pro must hear right (clients, team, products) — given to the model as a spelling hint.
    $vocab = 'SocialFlow, Pro, Sara, Mai, Yahia, Admepro, Galaxino, Sparkino, Flavino, Bubblino, Coolino';
    try {
        $vp = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $names = array_merge(
            $vp->query("SELECT name FROM clients WHERE status <> 'inactive' OR status IS NULL LIMIT 60")->fetchAll(PDO::FETCH_COLUMN),
            $vp->query("SELECT name FROM team_members WHERE status = 'active' LIMIT 40")->fetchAll(PDO::FETCH_COLUMN));
        if ($names) $vocab .= ', ' . implode(', ', array_filter($names));
    } catch (Throwable $e) {}
    $vocab = mb_substr('Egyptian Arabic mixed with English work words. Names: ' . $vocab, 0, 900);

    // Best model first; if it fails (no credit, model unavailable, error) fall back to whisper-1.
    $text = null; $errorOut = null;
    foreach (['gpt-4o-transcribe', 'whisper-1'] as $model) {
        $ch = curl_init('https://api.openai.com/v1/audio/transcriptions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 180, // a long recording takes real time to upload + transcribe
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . OPENAI_API_KEY],
            CURLOPT_POSTFIELDS => [
                'file' => new CURLFile($tmpFile, $mimeType, 'voice.' . $ext),
                'model' => $model,
                'prompt' => $vocab,
            ],
        ]);
        $res = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($status >= 200 && $status < 300) {
            $data = json_decode($res, true);
            $text = trim($data['text'] ?? '');
            $GLOBALS['sf_stt_model'] = $model;
            try { require_once __DIR__ . '/usage-lib.php'; usage_record_openai($data, $model, 'voice'); } catch (Throwable $e) {}
            break;
        }
        $data = json_decode((string)$res, true);
        $errorOut = $data['error']['message'] ?? ($curlErr ?: "OpenAI returned HTTP {$status}");
        error_log("[transcribeAudio] {$model} failed: " . $errorOut);
        if ($status === 401 || $status === 429 && str_contains((string)$res, 'insufficient_quota')) break;   // no point retrying: bad key / no credit
    }
    @unlink($tmpFile);
    if ($text === null) return null;   // failed (caller can fall back)
    $errorOut = null;
    return $text;                       // may be '' when nothing was said
}

function identifySender(PDO $pdo, string $digits) {
    $like = '%' . substr($digits, -9) . '%';

    $stmt = $pdo->prepare("SELECT id, name, role, email FROM team_members WHERE status = 'active' AND REPLACE(REPLACE(REPLACE(whatsapp_number,'+',''),' ',''),'-','') LIKE :p LIMIT 1");
    $stmt->execute([':p' => $like]);
    if ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $tasks = $pdo->prepare("SELECT title, stage FROM posts WHERE assigned_to = :n AND stage NOT IN ('published','cancelled') ORDER BY scheduled_date ASC LIMIT 5");
        $tasks->execute([':n' => $m['name']]);
        $rows = $tasks->fetchAll(PDO::FETCH_ASSOC);
        $list = $rows ? implode("\n", array_map(fn($r) => "- {$r['title']} ({$r['stage']})", $rows)) : 'No open posts assigned right now.';

        // If this person manages others, surface any leave/WFH requests waiting
        // on their approval so Claude can act on "approve Sara's request" without
        // a separate lookup round-trip — decide_pending_request matches on the
        // short id (last 8 chars of the UUID) shown here.
        $pending = $pdo->prepare("SELECT id, member_name, type, start_date, end_date, days, reason FROM leave_requests WHERE manager_id = :mid AND status = 'pending' ORDER BY created_at ASC LIMIT 10");
        $pending->execute([':mid' => $m['id']]);
        $pendingRows = $pending->fetchAll(PDO::FETCH_ASSOC);
        $approvalsBlock = '';
        if ($pendingRows) {
            $lines = array_map(function($r) {
                $shortId = substr($r['id'], -8);
                $range = $r['start_date'] === $r['end_date'] ? $r['start_date'] : "{$r['start_date']} to {$r['end_date']}";
                return "- [{$shortId}] {$r['member_name']}: {$r['type']} on {$range} ({$r['days']} day(s))" . ($r['reason'] ? " — \"{$r['reason']}\"" : '');
            }, $pendingRows);
            $approvalsBlock = "\n\nPending leave/WFH requests waiting on YOUR approval:\n" . implode("\n", $lines);
        }

        $leadsBlock = '';
        try {
            $lq = $pdo->prepare("SELECT name, phone, source, status, followup_date FROM leads WHERE assigned_to = :e AND status NOT IN ('closed_won','closed_lost','dead') ORDER BY created_at DESC LIMIT 15");
            $lq->execute([':e' => $m['email']]); $lr = $lq->fetchAll(PDO::FETCH_ASSOC);
            if ($lr) $leadsBlock = "\n\nTheir open LEADS (assigned to them; newest first):\n" . implode("\n", array_map(fn($r) => "- {$r['name']} — {$r['phone']} (source: {$r['source']}, status: {$r['status']}" . ($r['followup_date'] ? ", follow-up {$r['followup_date']}" : '') . ')', $lr));
            if (($m['role'] ?? '') === 'admin') {
                $rq = $pdo->query("SELECT name, phone, source, status, assigned_to FROM leads WHERE status NOT IN ('closed_won','closed_lost','dead') AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') AND created_at >= (NOW() - INTERVAL 3 DAY) ORDER BY created_at DESC LIMIT 10");
                $rr = $rq->fetchAll(PDO::FETCH_ASSOC);
                if ($rr) $leadsBlock .= "\n\nRECENT LEADS in the last 3 days, any owner (newest first):\n" . implode("\n", array_map(fn($r) => "- {$r['name']} — {$r['phone']} (source: {$r['source']}, status: {$r['status']}, owner: " . ($r['assigned_to'] ?: 'unassigned') . ')', $rr));
            }
        } catch (Throwable $e) { /* leads are optional context */ }
        return [$m['name'], 'team:' . $m['role'], "Their open assigned posts:\n$list" . $approvalsBlock . $leadsBlock, $m['id']];
    }

    $stmt = $pdo->prepare("SELECT up.id, up.display_name, up.user_email FROM user_profiles up INNER JOIN team_members tm ON tm.email = up.user_email AND tm.status = 'active' WHERE REPLACE(REPLACE(REPLACE(up.whatsapp_number,'+',''),' ',''),'-','') LIKE :p LIMIT 1");
    $stmt->execute([':p' => $like]);
    if ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
        return [$m['display_name'] ?: $m['user_email'], 'team:member', 'No additional context loaded for this profile.'];
    }

    $stmt = $pdo->prepare("SELECT id, name FROM clients WHERE status = 'active' AND REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-','') LIKE :p LIMIT 1");
    $stmt->execute([':p' => $like]);
    if ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $pending = $pdo->prepare("SELECT title FROM posts WHERE client_id = :c AND stage = 'client_review' LIMIT 5");
        $pending->execute([':c' => $m['id']]);
        $rows = $pending->fetchAll(PDO::FETCH_ASSOC);
        $list = $rows ? implode("\n", array_map(fn($r) => "- {$r['title']}", $rows)) : 'Nothing waiting on their approval right now.';
        return [$m['name'], 'client', "Posts pending their approval:\n$list"];
    }

    $stmt = $pdo->prepare("SELECT id, name, client_name FROM client_users WHERE status = 'active' AND REPLACE(REPLACE(REPLACE(mobile,'+',''),' ',''),'-','') LIKE :p LIMIT 1");
    $stmt->execute([':p' => $like]);
    if ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
        return [$m['name'], 'client', "They are a client-portal user for {$m['client_name']}."];
    }

    return [null, null, null, null];
}

function proTools() {
    return [
        [
            'name' => 'list_clients',
            'description' => 'List the agency\'s clients (name, industry, status).',
            'input_schema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
        ],
        [
            'name' => 'list_team_members',
            'description' => 'List/search the agency\'s team members (name, role, department, status). Use this whenever asked about a colleague by name, who works at the agency, or who holds a given role.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Partial name match, e.g. "Monay" to find "Monay Khalid"'],
                    'role' => ['type' => 'string', 'description' => 'Exact role filter, e.g. admin, account_manager, content_creator, graphic_designer, accountant'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'ask_ai_teammate',
            'description' => 'Ask one of your fellow AI teammates (Sara, Yahia, Mai, or Ziad) a question and get their real answer back — use this whenever the user explicitly asks you to check with/ask one of them something (e.g. "ask Sara for a caption idea", "ask Mai if this will work for the client", "check with Yahia about this design"). Sara is the Senior Content Creator (captions, content ideas, copywriting). Yahia is the Senior Graphic Designer (visuals, design, brand consistency). Mai is the Account Executive (analytical account-strategy reads grounded in a client\'s real performance data, memory, and knowledge — "will this work for the client", posting cadence, priorities). Pass their real answer back to the user, attributed to them by name (e.g. "Sara says: ...").',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'agent'       => ['type' => 'string', 'enum' => ['sara', 'yahia', 'mai', 'ziad'], 'description' => 'Which teammate to ask (ziad = AI Video Specialist: video concepts, hooks, shot lists, scripts, Higgsfield video prompts)'],
                    'question'    => ['type' => 'string', 'description' => 'The question to ask them, in their own words as much as possible'],
                    'client_name' => ['type' => 'string', 'description' => 'The client this question is about, if any — lets them ground their answer in that client\'s real knowledge/memory/recent posts. Omit if not about a specific client.'],
                ],
                'required' => ['agent', 'question'],
            ],
        ],
        [
            'name' => 'search_client_document',
            'description' => 'Search the FULL text of a client\'s uploaded documents (ChatGPT chats, briefs, meeting notes, etc.) for a specific term or topic. Use this whenever asked something specific about a client that the summarized knowledge profile might not cover in detail (e.g. "what branches does TSC have", "what did the brief say about pricing") — uploaded chats can be huge, and only the first ~6000 characters ever get summarized into the profile, so real detail buried later in a long chat is invisible unless you search for it directly. Returns matching excerpts with surrounding context, not the whole document.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_name' => ['type' => 'string', 'description' => 'The client whose documents to search'],
                    'query'       => ['type' => 'string', 'description' => 'The word or phrase to search for, e.g. "branch", "pricing", "logo"'],
                ],
                'required' => ['client_name', 'query'],
            ],
        ],
        [
            'name' => 'search_tasks',
            'description' => 'Search posts/tasks. All filters are optional and combinable: query matches the task title, stage filters by exact pipeline stage, client_name matches the client (partial match ok), assigned_to matches the exact team member name. Returns up to 15 results.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query'       => ['type' => 'string', 'description' => 'Keyword to match in the task title'],
                    'stage'       => ['type' => 'string', 'description' => 'Exact pipeline stage, e.g. planning, in_progress, internal_review, client_review, scheduled, published, cancelled'],
                    'client_name' => ['type' => 'string', 'description' => 'Partial client name match'],
                    'assigned_to' => ['type' => 'string', 'description' => 'Exact name of the team member the task is assigned to'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'get_member_timeline',
            'description' => 'Get a team member\'s schedule/timeline — what tasks they have open and when, around a given date (defaults to today). Use this whenever asked "what does X have on their plate", "what is X working on today/this week", "is X free/busy", "first free slot for X", or anything about a specific person\'s workload or schedule. Only shows tasks currently sitting in the stage that person actually owns (e.g. a designer only sees Design-stage tasks, not ones already handed off to review/approval) — same rule the in-app My Timeline page uses. Returns each task\'s real start_time/end_time block and the free_slots between them.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'member_name' => ['type' => 'string', 'description' => 'The team member\'s name (partial match ok), e.g. "Sherif" or "Eyad"'],
                    'date'        => ['type' => 'string', 'description' => 'YYYY-MM-DD. Omit to default to today.'],
                ],
                'required' => ['member_name'],
            ],
        ],
    ];
}

// Reports tool — admin and account director only. ONE call returns the whole team's numbers for a period, so a question like
// "give me a report about tasks last week" is answered in a single round instead of looping through search_tasks per person.
function reportTools() {
    return [[
        'name' => 'team_task_report',
        'description' => 'Get the team\'s task performance for a period in ONE call: for every active team member, how many tasks they delivered, how many on time / late, rejected, average revisions and quality, and how many of their tasks are overdue right now. ALWAYS use this for any report, summary or "how did the team do" question about tasks over a period (last week, this week, this month, yesterday...). Do NOT loop search_tasks per person for that. Then write the report in plain words from the numbers: totals first, then who did well, who is behind, and one recommendation each for anyone clearly struggling.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'period'      => ['type' => 'string', 'description' => 'today | yesterday | this_week | last_week | this_month | last_month | last_7_days | last_30_days. Weeks run Sunday to Saturday. Default last_week.'],
                'from'        => ['type' => 'string', 'description' => 'Optional start date YYYY-MM-DD (use with "to") instead of period'],
                'to'          => ['type' => 'string', 'description' => 'Optional end date YYYY-MM-DD'],
                'member_name' => ['type' => 'string', 'description' => 'Optional: only this team member (partial name match)'],
            ],
            'required' => [],
        ],
    ], [
        'name' => 'business_snapshot',
        'description' => 'ONE call that returns the current state of the whole agency, for decisions: team delivery and overdue tasks (last 7 days), tracked working hours, finance (this month vs last month: money in, out, balance), the leads pipeline (by stage, new this week, overdue follow-ups, pipeline value), account-manager check-in results (last 7 days), publishing problems (stuck scheduled posts, dead or expiring social connections), and recruitment (applications by status). Use it FIRST whenever the admin asks what to do, asks for a decision, a recommendation, a priority, a comparison between options, or "how is the agency doing / what should I focus on". Then drill into one area with the specific tools only if a number needs more detail.',
        'input_schema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
    ], [
        'name' => 'team_working_hours',
        'description' => 'Get the hours each team member actually TRACKED on tasks (from the app\'s task timers) for a period, in ONE call: working days with a timer, total hours, average hours per tracked day, how many days were under the 7-hour target, and the number of working days in the period (Sunday to Thursday). ALWAYS use this for any question about working hours, utilization, capacity, "how many hours is X working", or whether the team is busy enough. You CAN see logged hours with this tool, never say you cannot. The target is 7 tracked hours per working day for designers, editors and writers; account managers, directors and executives are not judged by tracked hours. If the hours are low while tasks are overdue, point out that the timer may not be used, and say which people.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'period'      => ['type' => 'string', 'description' => 'today | yesterday | this_week | last_week | this_month | last_month | last_7_days | last_30_days. Weeks run Sunday to Saturday. Default last_week.'],
                'from'        => ['type' => 'string', 'description' => 'Optional start date YYYY-MM-DD (use with "to") instead of period'],
                'to'          => ['type' => 'string', 'description' => 'Optional end date YYYY-MM-DD'],
                'member_name' => ['type' => 'string', 'description' => 'Optional: only this team member (partial name match)'],
            ],
            'required' => [],
        ],
    ]];
}
function proReportRange(string $period, ?string $from, ?string $to): array {
    $today = new DateTime('today');
    if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $b = ($to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) ? $to : $today->format('Y-m-d');
        return [$from, $b, "$from to $b"];
    }
    $dow = (int)$today->format('w');   // 0 = Sunday: the agency's first working day
    $weekStart = (clone $today)->modify("-{$dow} days");
    switch ($period) {
        case 'today':      $a = $b = clone $today; $l = 'today'; break;
        case 'yesterday':  $a = $b = (clone $today)->modify('-1 day'); $l = 'yesterday'; break;
        case 'this_week':  $a = $weekStart; $b = clone $today; $l = 'this week so far'; break;
        case 'this_month': $a = new DateTime($today->format('Y-m-01')); $b = clone $today; $l = 'this month so far'; break;
        case 'last_month': $a = new DateTime(date('Y-m-01', strtotime('first day of last month'))); $b = new DateTime(date('Y-m-t', strtotime('first day of last month'))); $l = 'last month'; break;
        case 'last_7_days':  $a = (clone $today)->modify('-6 days'); $b = clone $today; $l = 'the last 7 days'; break;
        case 'last_30_days': $a = (clone $today)->modify('-29 days'); $b = clone $today; $l = 'the last 30 days'; break;
        default:           $a = (clone $weekStart)->modify('-7 days'); $b = (clone $weekStart)->modify('-1 day'); $l = 'last week (Sunday to Saturday)';
    }
    return [$a->format('Y-m-d'), $b->format('Y-m-d'), $l];
}
// The phase a role owns (same as the app's ROLE_OWNED_STAGE): a designer's part ends when the task leaves Design, a content creator's when it leaves Content.
function proOwnedStage(string $role): ?string {
    if (in_array($role, ['graphic_designer', 'senior_graphic_designer', 'video_editor', 'senior_video_editor'], true)) return 'design';
    if ($role === 'content_creator') return 'content_creation';
    return null;
}
// Who holds an open task RIGHT NOW, phase by phase (null = nobody on the team, e.g. waiting the client).
function proTaskHolder(array $p, array $roleByEmail): ?string {
    if (($p['leader_review_status'] ?? '') === 'pending') return null;                       // on hold: waiting the team leader
    if ($p['stage'] === 'design') return $p['design_assigned_to'] ?: $p['assigned_to'];
    if ($p['stage'] === 'content_creation') return $p['content_assigned_to'] ?: $p['assigned_to'];
    if ($p['stage'] === 'client_approval') return null;                                       // with the client
    $who = $p['assigned_to'];
    return ($who && proOwnedStage($roleByEmail[$who] ?? '')) ? null : $who;                  // a designer/creator listed on a review task already finished their part
}

function runTeamTaskReport(PDO $pdo, array $input): array {
    [$from, $to, $label] = proReportRange((string)($input['period'] ?? 'last_week'), $input['from'] ?? null, $input['to'] ?? null);
    $members = $pdo->query("SELECT email, name, role FROM team_members WHERE status = 'active' AND role NOT IN ('admin','accountant','office_boy','client') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($input['member_name'])) { $q = mb_strtolower($input['member_name']); $members = array_values(array_filter($members, fn($m) => mb_strpos(mb_strtolower($m['name']), $q) !== false)); }
    if (!$members) return ['ok' => false, 'error' => 'No matching active team member.'];
    $st = $pdo->prepare("SELECT user_email, post_title, on_time, revision_count, rejected, quality_score FROM performance_logs WHERE completed_at >= :a AND completed_at < DATE_ADD(:b, INTERVAL 1 DAY) AND (stage_from IS NULL OR stage_from NOT LIKE 'returned\\_%')");
    $st->execute([':a' => $from, ':b' => $to]);
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['user_email']][] = $r;
    // Overdue NOW = still in that person's own phase after its due date (a designer who moved it to review is done with it).
    $roleByEmail = $pdo->query("SELECT email, role FROM team_members")->fetchAll(PDO::FETCH_KEY_PAIR);
    $od = [];
    foreach ($pdo->query("SELECT stage, assigned_to, design_assigned_to, content_assigned_to, leader_review_status FROM posts WHERE due_date IS NOT NULL AND due_date <> '' AND LEFT(due_date,10) < CURDATE() AND stage NOT IN ('published','scheduled','approved','rejected','on_hold','cancelled') AND (is_routine IS NULL OR is_routine = 0)")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $h = proTaskHolder($p, $roleByEmail); if ($h) $od[$h] = ($od[$h] ?? 0) + 1;
    }
    $out = []; $tot = ['delivered' => 0, 'on_time' => 0, 'late' => 0, 'rejected' => 0, 'overdue_now' => 0];
    foreach ($members as $m) {
        $rows = $by[$m['email']] ?? []; $n = count($rows);
        $onTime = count(array_filter($rows, fn($r) => $r['on_time'])); $rej = count(array_filter($rows, fn($r) => $r['rejected']));
        $o = (int)($od[$m['email']] ?? 0);
        $out[] = ['name' => $m['name'], 'role' => $m['role'], 'delivered' => $n, 'on_time' => $onTime, 'late' => $n - $onTime, 'rejected' => $rej,
            'avg_revisions' => $n ? round(array_sum(array_map(fn($r) => (float)$r['revision_count'], $rows)) / $n, 1) : null,
            'avg_quality' => $n ? round(array_sum(array_map(fn($r) => (float)$r['quality_score'], $rows)) / $n) : null,
            'overdue_now' => $o, 'examples' => array_slice(array_column($rows, 'post_title'), 0, 3)];
        // The app's own formula for the task part of the score: completion 25% + on time 20% + quality 30% + revisions 25%; each overdue task then costs 8 points (max 40).
        // Approximate: the app also subtracts live penalties for tasks currently late or sent back, which are not included here.
        if ($n) {
            $last = &$out[count($out) - 1];
            $revScore = max(0, 100 - $last['avg_revisions'] * 18);
            $base = round((($n - $rej) / $n * 100) * 0.25 + ($onTime / $n * 100) * 0.20 + $last['avg_quality'] * 0.30 + $revScore * 0.25);
            $last['approx_score'] = max(0, min(100, (int)$base) - min(40, 8 * $o));
            unset($last);
        }
        $tot['delivered'] += $n; $tot['on_time'] += $onTime; $tot['late'] += $n - $onTime; $tot['rejected'] += $rej; $tot['overdue_now'] += $o;
    }
    usort($out, fn($a, $b) => $b['delivered'] <=> $a['delivered']);
    return ['ok' => true, 'period' => $label, 'from' => $from, 'to' => $to, 'totals' => $tot, 'team' => $out,
            'note' => 'Each person is counted for THEIR phase only: a designer/content creator delivers when they move the task to review — what happens after (review, client approval) is not on them. overdue_now = still in their own phase after the due date. Counts first deliveries only (tasks sent back for changes are not counted twice). approx_score follows the app formula without the live late/returned penalties, so the app may show a slightly lower number. Account managers deliver few tasks of their own; judge them by their check-ins, not by this table.'];
}

function runBusinessSnapshot(PDO $pdo, ?string $senderName, ?string $fromPhone): array {
    $safe = function (callable $f) { try { return $f(); } catch (Throwable $e) { return ['unavailable' => 'this part could not be read']; } };
    $q = fn(string $sql) => $pdo->query($sql);
    $out = ['as_of' => date('Y-m-d H:i'), 'currency' => 'EGP', 'agency_weekend' => 'Friday and Saturday'];

    $out['team_last_7_days'] = $safe(function () use ($pdo) {
        $r = runTeamTaskReport($pdo, ['period' => 'last_7_days']);
        return ['from' => $r['from'], 'to' => $r['to'], 'totals' => $r['totals'], 'people' => array_map(fn($m) => ['name' => $m['name'], 'role' => $m['role'], 'delivered' => $m['delivered'], 'late' => $m['late'], 'overdue_now' => $m['overdue_now'], 'approx_score' => $m['approx_score'] ?? null], $r['team'])];
    });
    $out['working_hours_last_7_days'] = $safe(function () use ($pdo) {
        $r = runTeamWorkingHours($pdo, ['period' => 'last_7_days']);
        return ['target_hours_per_day' => 7, 'team_avg_hours_per_tracked_day' => $r['team_avg_hours_per_tracked_day'], 'workdays_in_period' => $r['workdays_in_period'],
                'people' => array_values(array_map(fn($m) => ['name' => $m['name'], 'tracked_days' => $m['tracked_days'], 'avg_hours_per_tracked_day' => $m['avg_hours_per_tracked_day'], 'days_under_7h' => $m['days_under_7h']], array_filter($r['team'], fn($m) => $m['judged_by_hours'])))];
    });
    $out['finance'] = $safe(function () use ($pdo, $senderName, $fromPhone) {
        $thisM = runFinanceTool($pdo, 'get_finance_summary', ['start_date' => date('Y-m-01')], $senderName, $fromPhone);
        $lastM = runFinanceTool($pdo, 'get_finance_summary', ['start_date' => date('Y-m-01', strtotime('first day of last month')), 'end_date' => date('Y-m-t', strtotime('first day of last month'))], $senderName, $fromPhone);
        $all = runFinanceTool($pdo, 'get_finance_summary', [], $senderName, $fromPhone);
        $cut = fn($r) => ['money_in' => $r['total_in'], 'money_out' => $r['total_out'], 'net' => $r['balance'], 'top_expense_categories' => array_slice(array_values(array_filter($r['by_category'], fn($c) => $c['type'] === 'out')), 0, 5)];
        return ['this_month_so_far' => $cut($thisM), 'last_month' => $cut($lastM), 'balance_all_time' => $all['balance']];
    });
    $out['leads'] = $safe(function () use ($pdo, $q) {
        $own = "(category IS NULL OR category = '' OR category = 'lead') AND (client_name IS NULL OR client_name = '' OR LOWER(client_name) = 'admepro') AND phone IS NOT NULL AND phone <> ''";
        $by = $q("SELECT status, COUNT(*) n, COALESCE(SUM(value),0) v FROM leads WHERE $own GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
        $new7 = (int)$q("SELECT COUNT(*) FROM leads WHERE $own AND created_at >= NOW() - INTERVAL 7 DAY")->fetchColumn();
        $overdue = (int)$q("SELECT COUNT(*) FROM leads WHERE $own AND status NOT IN ('closed_won','closed_lost','dead') AND followup_date IS NOT NULL AND followup_date <> '' AND LEFT(followup_date,10) < CURDATE()")->fetchColumn();
        $bySrc = $q("SELECT source, COUNT(*) n FROM leads WHERE $own AND created_at >= NOW() - INTERVAL 30 DAY GROUP BY source ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
        return ['by_stage' => $by, 'new_last_7_days' => $new7, 'overdue_followups' => $overdue, 'new_last_30_days_by_source' => $bySrc];
    });
    $out['am_checkins_last_7_days'] = $safe(function () use ($q) {
        return $q("SELECT account_manager_name AS person, status, COUNT(*) n FROM mai_report_sessions WHERE report_date >= CURDATE() - INTERVAL 7 DAY GROUP BY account_manager_name, status")->fetchAll(PDO::FETCH_ASSOC);
    });
    $out['publishing'] = $safe(function () use ($q) {
        $stuck = (int)$q("SELECT COUNT(*) FROM posts WHERE stage = 'scheduled' AND (task_type IS NULL OR task_type <> 'grid_layout') AND (scheduled_date IS NULL OR scheduled_date = '' OR scheduled_date < CURDATE())")->fetchColumn();
        $gaveUp = (int)$q("SELECT COUNT(*) FROM posts WHERE stage = 'scheduled' AND publish_attempts >= 3")->fetchColumn();
        $pub7 = (int)$q("SELECT COUNT(*) FROM posts WHERE stage = 'published' AND published_at >= NOW() - INTERVAL 7 DAY")->fetchColumn();
        $conn = [];
        try { $conn = $q("SELECT i.client_name, i.app_key, th.state FROM token_health th JOIN integrations i ON i.id = th.integration_id WHERE th.state IN ('dead','expiring','no_token')")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
        return ['published_last_7_days' => $pub7, 'scheduled_posts_past_due_or_without_date' => $stuck, 'posts_the_auto_publisher_gave_up_on' => $gaveUp, 'social_connections_dead_or_expiring' => $conn];
    });
    $out['recruitment'] = $safe(function () use ($q) {
        return ['applications_by_status' => $q("SELECT status, COUNT(*) n FROM job_applications GROUP BY status")->fetchAll(PDO::FETCH_ASSOC)];
    });
    $out['clients'] = $safe(function () use ($q) { return ['active_clients' => (int)$q("SELECT COUNT(*) FROM clients WHERE status = 'active'")->fetchColumn()]; });
    return $out;
}
function runTeamWorkingHours(PDO $pdo, array $input): array {
    [$from, $to, $label] = proReportRange((string)($input['period'] ?? 'last_week'), $input['from'] ?? null, $input['to'] ?? null);
    $members = $pdo->query("SELECT email, name, role FROM team_members WHERE status = 'active' AND role NOT IN ('admin','accountant','office_boy','client') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($input['member_name'])) { $q = mb_strtolower($input['member_name']); $members = array_values(array_filter($members, fn($m) => mb_strpos(mb_strtolower($m['name']), $q) !== false)); }
    if (!$members) return ['ok' => false, 'error' => 'No matching active team member.'];
    $st = $pdo->prepare("SELECT user_email, LEFT(date,10) d, total_seconds, status, started_at FROM time_entries WHERE LEFT(date,10) >= :a AND LEFT(date,10) <= :b");
    $st->execute([':a' => $from, ':b' => $to]);
    $secs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = (float)$r['total_seconds'];
        if ($r['status'] === 'active' && $r['started_at']) { $t = strtotime($r['started_at'] . ' UTC'); if ($t) $s += max(0, time() - $t); }
        $secs[$r['user_email']][$r['d']] = ($secs[$r['user_email']][$r['d']] ?? 0) + $s;
    }
    // Working days = Sunday..Thursday (the agency's weekend is Friday and Saturday). Public holidays and leave are not subtracted.
    $workdays = 0; for ($d = new DateTime($from), $e = new DateTime($to); $d <= $e; $d->modify('+1 day')) { if (!in_array((int)$d->format('w'), [5, 6], true)) $workdays++; }
    $amRoles = ['account_manager', 'account_director', 'account_executive'];
    $out = [];
    foreach ($members as $m) {
        $days = array_filter($secs[$m['email']] ?? [], fn($v, $d) => $v >= 1800 && $d < gmdate('Y-m-d'), ARRAY_FILTER_USE_BOTH);   // same rule as the app: finished days with at least 30 minutes
        $total = array_sum($days) / 3600; $n = count($days);
        $row = ['name' => $m['name'], 'role' => $m['role'], 'tracked_days' => $n, 'total_hours' => round($total, 1), 'avg_hours_per_tracked_day' => $n ? round($total / $n, 1) : null,
                'days_under_7h' => count(array_filter($days, fn($v) => $v < 7 * 3600)), 'judged_by_hours' => !in_array($m['role'], $amRoles, true)];
        if ($n && (new DateTime($to))->diff(new DateTime($from))->days <= 14) { ksort($days); $row['by_day'] = array_map(fn($v) => round($v / 3600, 1), $days); }
        $out[] = $row;
    }
    usort($out, fn($a, $b) => $b['total_hours'] <=> $a['total_hours']);
    $judged = array_values(array_filter($out, fn($r) => $r['judged_by_hours'] && $r['tracked_days']));
    return ['ok' => true, 'period' => $label, 'from' => $from, 'to' => $to, 'workdays_in_period' => $workdays, 'target_hours_per_day' => 7, 'team' => $out,
            'team_avg_hours_per_tracked_day' => $judged ? round(array_sum(array_column($judged, 'avg_hours_per_tracked_day')) / count($judged), 1) : null,
            'note' => 'Hours come from the app\'s task timers. Today and days with less than 30 minutes of timer are not counted (the day is not over, leave, a day off, or the timer was not used).'];
}

// Finance tools — admin/accountant only. Reads/writes the same `expenses`
// table the Finance page in the app uses (type='in'|'out'), so anything Pro
// adds here shows up in that page's ledger immediately, and vice versa.
function financeTools() {
    return [
        [
            'name' => 'find_client',
            'description' => 'Look up existing agency clients by name — use this BEFORE recording a client_payment income transaction, to check whether the client mentioned already exists in the system rather than guessing. Returns close name matches, if any.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Client name or partial name to search for, e.g. "Almousa"'],
                ],
                'required' => ['query'],
            ],
        ],
        [
            'name' => 'get_finance_summary',
            'description' => 'Get financial totals (money in, money out, balance) and a breakdown by category, optionally filtered by date range and/or category. Use this for any question about income, expenses, spending, or balance.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD — omit for all time'],
                    'end_date'   => ['type' => 'string', 'description' => 'YYYY-MM-DD — omit for all time (defaults to today if start_date given)'],
                    'category'   => ['type' => 'string', 'description' => 'Filter to one category, e.g. salaries, tools, rent, ads, freelancers, other, client_payment, other_income — omit for all categories'],
                    'type'       => ['type' => 'string', 'enum' => ['in', 'out'], 'description' => 'Filter to only income or only expenses — omit for both'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'search_transactions',
            'description' => 'Search/list individual finance transactions (income or expenses) by keyword, category, or date range. Use this when asked to find/show a specific transaction or recent transactions, not just totals. Each result includes a short_id — use it with edit_transaction/delete_transaction.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query'      => ['type' => 'string', 'description' => 'Keyword to match in the description'],
                    'category'   => ['type' => 'string'],
                    'type'       => ['type' => 'string', 'enum' => ['in', 'out']],
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'end_date'   => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'add_transaction',
            'description' => 'Record a new income or expense transaction. Before calling this, make sure you have all required fields from the user — if anything is missing or ambiguous (especially amount or whether it is money in or out), ASK the user instead of guessing. Once saved, confirm back to the user exactly what was recorded (type, amount, category, description, date). '
                . 'Payment method is OPTIONAL — never ask for it as a separate follow-up question after you have already saved the transaction. If the user did not mention it, just save; it defaults to "Bank transfer" automatically, so do not hold the save hostage waiting for it. If, despite this, you already asked and the user\'s next message is just a bare method answer ("cash", "bank transfer", "card") with no new amount/description, that is updating the transaction you just saved, NOT a new transaction — call edit_transaction with the short_id this tool returned and the method, never call add_transaction again for it. '
                . 'For an "outstanding" expense (money owed but not yet paid — e.g. "X is outstanding", "put this on Fawry installments", "so-and-so paid this for us, we owe them back"): set method to "Outstanding" and fill outstanding_kind. For outstanding_kind="team_member", set outstanding_team_member (their name) — no interest applies, amount is simply what\'s owed. For outstanding_kind="installment" (Fawry), set outstanding_months and, if not given, use Fawry\'s known flat monthly rates: 1mo=3.33%, 3mo=3.21%, 6/9/12/18/24mo=3.04% — ALWAYS tell the user the calculated total (principal + interest) and monthly installment before saving so they can confirm, since interest changes the real amount owed. For installment, treat the "amount" you were given as the PRINCIPAL — the tool computes and stores the true total automatically. '
                . 'If this call is rejected with an error saying it looks like a repeat of an already-logged transaction, DO NOT retry it in this same turn, and do not assume it is a duplicate OR that it is separate — tell the user in your reply that this looks like a repeat of the transaction already logged (name the ref) and ask them directly whether it is genuinely a separate transaction, then STOP and wait for their actual next message. A "Confirm" or "yes" the user sent about something else (a different transaction, or before you ever asked this question) is NOT an answer to this question and must never be treated as one — never set force=true just because the conversation contains an affirmative-sounding word somewhere. Only call add_transaction again with force=true after a later user message that is a direct, unambiguous answer to the specific duplicate question you asked (e.g. "yes it\'s a separate one", "different purchase").',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type'        => ['type' => 'string', 'enum' => ['in', 'out'], 'description' => '"in" = income/money received, "out" = expense/money spent'],
                    'category'    => ['type' => 'string', 'description' => 'For expenses (type=out): salaries, tools, rent (rent & utilities incl. electricity), ads, freelancers, general (general expenses), office_supplies (coffee, water, snacks, pantry items), debt_repayment, partner_mostafa (Mostafa\'s partner withdrawal), partner_radwa (Radwa\'s partner withdrawal), or other. For income (type=in): client_payment, partner_contribution_mostafa (Mostafa injecting cash into the company), partner_contribution_radwa (Radwa injecting cash into the company), or other_income.'],
                    'description' => ['type' => 'string', 'description' => 'Short description, e.g. "April office rent" or "Bank transfer — Acme Co."'],
                    'amount'      => ['type' => 'number', 'description' => 'For an installment outstanding transaction, this is the PRINCIPAL — interest gets added on top automatically.'],
                    'currency'    => ['type' => 'string', 'description' => 'Defaults to EGP'],
                    'date'        => ['type' => 'string', 'description' => 'YYYY-MM-DD — defaults to today if omitted'],
                    'method'      => ['type' => 'string', 'enum' => ['Cash', 'Bank transfer', 'Card', 'Outstanding', 'Other'], 'description' => 'How the money moved. Use "Outstanding" for money owed but not yet paid.'],
                    'outstanding_kind' => ['type' => 'string', 'enum' => ['team_member', 'installment'], 'description' => 'Required when method=Outstanding. "team_member" = owed back to whoever paid; "installment" = Fawry installment plan.'],
                    'outstanding_team_member' => ['type' => 'string', 'description' => 'Name of the team member this is owed to — required when outstanding_kind=team_member.'],
                    'outstanding_months' => ['type' => 'integer', 'description' => 'Installment plan length in months — required when outstanding_kind=installment.'],
                    'outstanding_monthly_interest_rate' => ['type' => 'number', 'description' => 'Flat monthly interest %. If the user does not give one, use Fawry\'s known rate for that month count (see tool description).'],
                    'photo_url' => ['type' => 'string', 'description' => 'The URL from a "[photo_url: ...]" marker in this conversation, if this transaction came from a receipt/invoice photo or PDF the user sent — attaches it to the record. Omit if there was no photo/PDF.'],
                    'force' => ['type' => 'boolean', 'description' => 'Set true ONLY on a later turn, after you asked the user directly whether a duplicate-flagged transaction is genuinely separate AND their next message directly answered that specific question with yes/separate/different. Never set true in the same turn as the rejection, and never set true based on a generic "confirm"/"yes" that was not a direct answer to that question.'],
                ],
                'required' => ['type', 'category', 'description', 'amount'],
            ],
        ],
        [
            'name' => 'edit_transaction',
            'description' => 'Edit an existing income or expense transaction. Find its short_id first with search_transactions if you do not already have it. Only include the fields being changed. Confirm back to the user what was changed once saved.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'short_id'    => ['type' => 'string', 'description' => 'The short id from search_transactions, e.g. "a1b2c3d4"'],
                    'type'        => ['type' => 'string', 'enum' => ['in', 'out']],
                    'category'    => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'amount'      => ['type' => 'number'],
                    'currency'    => ['type' => 'string'],
                    'date'        => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'method'      => ['type' => 'string', 'enum' => ['Cash', 'Bank transfer', 'Card', 'Other']],
                ],
                'required' => ['short_id'],
            ],
        ],
        [
            'name' => 'delete_transaction',
            'description' => 'Permanently delete a transaction. Admin only. Find its short_id first with search_transactions and confirm with the user before deleting, since this cannot be undone.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'short_id' => ['type' => 'string', 'description' => 'The short id from search_transactions, e.g. "a1b2c3d4"'],
                ],
                'required' => ['short_id'],
            ],
        ],
    ];
}

function runFinanceTool(PDO $pdo, string $name, array $input, ?string $senderName, ?string $fromPhone = null) {
    $expenseCats = ['salaries', 'tools', 'rent', 'ads', 'freelancers', 'general', 'office_supplies', 'debt_repayment', 'partner_mostafa', 'partner_radwa', 'other'];
    $incomeCats  = ['client_payment', 'partner_contribution_mostafa', 'partner_contribution_radwa', 'other_income'];

    if ($name === 'find_client') {
        $query = trim($input['query'] ?? '');
        if (!$query) return ['error' => 'Missing query.'];
        // Normalized (lowercase, spaces stripped) fuzzy match, e.g. "Almousa" must
        // find "Al Mousa Group" — plain LIKE on the raw name misses that.
        $bind = [':q' => '%' . mb_strtolower($query) . '%'];

        // 1) CRM clients table
        $stmt = $pdo->prepare("SELECT name FROM clients WHERE REPLACE(LOWER(name),' ','') LIKE REPLACE(:q,' ','') ORDER BY name ASC LIMIT 8");
        $stmt->execute($bind);
        $crmMatches = array_map(fn($r) => $r['name'], $stmt->fetchAll(PDO::FETCH_ASSOC));

        // 2) Actual payment-history "clients" — distinct descriptions of client_payment income rows.
        //    This is what the Finance > Clients tab in the app is built from, and is usually the
        //    right place to look since most real clients here aren't in the CRM clients table.
        $stmt = $pdo->prepare("SELECT DISTINCT description AS name, SUM(amount) AS total, COUNT(*) AS payment_count FROM expenses WHERE type='in' AND category='client_payment' AND REPLACE(LOWER(description),' ','') LIKE REPLACE(:q,' ','') GROUP BY description ORDER BY total DESC LIMIT 8");
        $stmt->execute($bind);
        $paymentMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $all = array_values(array_unique(array_merge($crmMatches, array_column($paymentMatches, 'name'))));
        return ['matches' => $all, 'count' => count($all), 'payment_history_details' => $paymentMatches];
    }

    if ($name === 'get_finance_summary') {
        $sql = "SELECT type, category, SUM(amount) AS total, COUNT(*) AS cnt FROM expenses WHERE 1=1";
        $params = [];
        if (!empty($input['start_date'])) { $sql .= " AND date >= :sd"; $params[':sd'] = $input['start_date']; }
        if (!empty($input['end_date']))   { $sql .= " AND date <= :ed"; $params[':ed'] = $input['end_date']; }
        elseif (!empty($input['start_date'])) { $sql .= " AND date <= :ed"; $params[':ed'] = date('Y-m-d'); }
        if (!empty($input['category'])) { $sql .= " AND category = :c"; $params[':c'] = $input['category']; }
        if (!empty($input['type']))     { $sql .= " AND type = :t"; $params[':t'] = $input['type']; }
        $sql .= " GROUP BY type, category";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalIn = 0; $totalOut = 0; $byCategory = [];
        foreach ($rows as $r) {
            if ($r['type'] === 'in') $totalIn += (float)$r['total'];
            else $totalOut += (float)$r['total'];
            $byCategory[] = ['type' => $r['type'], 'category' => $r['category'], 'total' => (float)$r['total'], 'count' => (int)$r['cnt']];
        }
        return [
            'total_in' => round($totalIn, 2),
            'total_out' => round($totalOut, 2),
            'balance' => round($totalIn - $totalOut, 2),
            'currency' => 'EGP',
            'by_category' => $byCategory,
        ];
    }

    if ($name === 'search_transactions') {
        $sql = "SELECT id, type, category, description, amount, currency, date, method FROM expenses WHERE 1=1";
        $params = [];
        if (!empty($input['query']))      { $sql .= " AND description LIKE :q"; $params[':q'] = '%' . $input['query'] . '%'; }
        if (!empty($input['category']))   { $sql .= " AND category = :c"; $params[':c'] = $input['category']; }
        if (!empty($input['type']))       { $sql .= " AND type = :t"; $params[':t'] = $input['type']; }
        if (!empty($input['start_date'])) { $sql .= " AND date >= :sd"; $params[':sd'] = $input['start_date']; }
        if (!empty($input['end_date']))   { $sql .= " AND date <= :ed"; $params[':ed'] = $input['end_date']; }
        $sql .= " ORDER BY date DESC LIMIT 20";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function($r) {
            $r['short_id'] = substr($r['id'], -8);
            unset($r['id']);
            return $r;
        }, $rows);
    }

    if ($name === 'edit_transaction') {
        $shortId = trim($input['short_id'] ?? '');
        if (!$shortId) return ['error' => 'Missing short_id — use search_transactions to find it first.'];
        $stmt = $pdo->prepare("SELECT * FROM expenses WHERE id LIKE :sid LIMIT 1");
        $stmt->execute([':sid' => '%' . $shortId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['error' => 'No transaction found with that short_id.'];

        $sets = []; $bind = [':id' => $row['id']];
        foreach (['type', 'category', 'description', 'amount', 'currency', 'date', 'method'] as $field) {
            if (array_key_exists($field, $input) && $input[$field] !== null && $input[$field] !== '') {
                $sets[] = "$field = :$field";
                $bind[":$field"] = $input[$field];
            }
        }
        if (!$sets) return ['error' => 'No fields to update were provided.'];
        // A new amount or currency: the saved exchange rate no longer describes it, and the VAT inside follows the new amount.
        if (isset($bind[':amount']) || isset($bind[':currency'])) {
            if (!empty($row['fx_rate'])) $sets[] = 'fx_currency = NULL, fx_rate = NULL, fx_amount = NULL';
            if (isset($bind[':amount']) && (float)($row['vat_amount'] ?? 0) > 0 && (float)($row['vat_rate'] ?? 0) > 0) { $sets[] = 'vat_amount = :vat'; $bind[':vat'] = round((float)$bind[':amount'] * (float)$row['vat_rate'] / (100 + (float)$row['vat_rate']), 2); }
        }
        $pdo->prepare("UPDATE expenses SET " . implode(', ', $sets) . " WHERE id = :id")->execute($bind);

        $stmt = $pdo->prepare("SELECT type, category, description, amount, currency, date, method FROM expenses WHERE id = :id");
        $stmt->execute([':id' => $row['id']]);
        $updated = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['ok' => true, 'message' => 'Transaction updated.'] + $updated;
    }

    if ($name === 'delete_transaction') {
        $shortId = trim($input['short_id'] ?? '');
        if (!$shortId) return ['error' => 'Missing short_id — use search_transactions to find it first.'];
        $stmt = $pdo->prepare("SELECT id, description, amount, type FROM expenses WHERE id LIKE :sid LIMIT 1");
        $stmt->execute([':sid' => '%' . $shortId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['error' => 'No transaction found with that short_id.'];
        $pdo->prepare("DELETE FROM expenses WHERE id = :id")->execute([':id' => $row['id']]);
        return ['ok' => true, 'message' => "Deleted: {$row['description']} ({$row['amount']})."];
    }

    if ($name === 'add_transaction') {
        error_log('[add_transaction] called with input: ' . json_encode($input));
        $type = $input['type'] ?? '';
        $category = $input['category'] ?? '';
        $description = trim($input['description'] ?? '');
        $amount = $input['amount'] ?? null;
        if (!in_array($type, ['in', 'out'], true) || !$description || !is_numeric($amount) || (float)$amount <= 0) {
            return ['error' => 'Missing or invalid type/description/amount — ask the user for whatever is missing.'];
        }
        $validCats = $type === 'out' ? $expenseCats : $incomeCats;
        if (!in_array($category, $validCats, true)) $category = 'other';
        $currency = $input['currency'] ?? 'EGP';
        $date = !empty($input['date']) ? $input['date'] : date('Y-m-d');

        // Hard guard against the model re-answering an old message and
        // re-calling add_transaction for something it already logged a
        // moment ago. Deliberately NOT matching on description: on a retry
        // the model often rewords it slightly ("Fawry office supplies" vs
        // "Office supplies - Fawry installment"), which let three
        // differently-worded duplicates of the same transaction slip past
        // an exact-description match. Same sender/type/amount within the
        // window below is treated as a repeat and rejected outright rather
        // than trusting the prompt instructions alone to prevent it —
        // widened from 10 to 30, then to 240 minutes after the model told a
        // user "I didn't actually save that — please resend your
        // confirmation" for a transaction it HAD already saved ~50 minutes
        // earlier, and the resend landed outside the 30-minute window and
        // created a real duplicate. A same amount/type/sender genuinely
        // recurring within a few hours is rare enough that force=true
        // covers it.
        // force=true (only ever set after the user has explicitly confirmed
        // this is a genuinely separate transaction, not a repeat) bypasses
        // this check — without it, there was no way to actually save a
        // legitimate same-amount transaction a second time, and the model
        // was papering over that dead end by just claiming success in its
        // reply without the tool having done anything.
        $force = !empty($input['force']);
        $dupCheck = $pdo->prepare("SELECT ref FROM expenses WHERE type = :type AND amount = :amt AND created_by = :by AND created_at >= (NOW() - INTERVAL 240 MINUTE) LIMIT 1");
        $dupCheck->execute([':type' => $type, ':amt' => $amount, ':by' => $senderName]);
        $dup = $dupCheck->fetchColumn();
        // A single "Confirm" from the user can trigger several tool-use
        // rounds back-to-back within the SAME webhook request (the loop in
        // askPro() allows up to 4), with no real message from the user in
        // between them. That let the model hit this exact dedup rejection,
        // then — on its own, without ever actually asking the user anything
        // — immediately retry the identical call with force=true a moment
        // later in the same request, creating a real duplicate (seen in
        // production: two "750 EGP Freepik" rows 32 seconds apart). The
        // system prompt now tells it not to do this, but that's not
        // trustworthy on its own — a static per-request set of every ref
        // this SAME execution has already rejected makes force=true unable
        // to override a rejection that happened in this same request,
        // forcing an actual round-trip to the user before a retry can
        // succeed, regardless of what the model decides to send.
        static $rejectedThisRequest = [];
        if ($dup && !$force) {
            $rejectedThisRequest[$dup] = true;
            return ['error' => "This looks like a repeat of a transaction already logged moments ago (ref {$dup}) — did not create a duplicate. If this is genuinely a separate transaction, ask the user to confirm explicitly."];
        }
        if ($dup && $force && !empty($rejectedThisRequest[$dup])) {
            return ['error' => "Not saved — you just flagged ref {$dup} as a possible duplicate in this same exchange and cannot force-save it without the user actually replying to confirm it's separate. Ask them directly and wait for their next message before retrying."];
        }

        $id = generateProUuid();
        $ref = 'TXN-' . strtoupper(substr($id, 0, 8));
        // "Bank transfer" is the default when the user never says how the money
        // moved — most client payments/expenses here go through the bank, and
        // Pro is now instructed not to ask about method as a separate follow-up
        // (see the tool description/system prompt), so this needs a sane default
        // rather than being left null.
        $method = in_array($input['method'] ?? '', ['Cash', 'Bank transfer', 'Card', 'Outstanding', 'Other'], true) ? $input['method'] : 'Bank transfer';

        $outstandingKind = null; $outstandingStatus = null; $outstandingTeamMemberId = null;
        $outstandingMonths = null; $outstandingRate = null; $outstandingPrincipal = null; $outstandingTotalPayable = null;
        $storedAmount = (float)$amount;
        $extraMessage = '';

        if ($method === 'Outstanding') {
            $outstandingKind = in_array($input['outstanding_kind'] ?? '', ['team_member', 'installment'], true) ? $input['outstanding_kind'] : null;
            if (!$outstandingKind) {
                return ['error' => 'method=Outstanding needs outstanding_kind ("team_member" or "installment") — ask the user which.'];
            }
            $outstandingStatus = 'outstanding';
            if ($outstandingKind === 'team_member') {
                $memberName = trim($input['outstanding_team_member'] ?? '');
                if (!$memberName) return ['error' => 'Missing outstanding_team_member — ask the user who this is owed to.'];
                $m = $pdo->prepare("SELECT id, name FROM team_members WHERE name LIKE :n LIMIT 1");
                $m->execute([':n' => '%' . $memberName . '%']);
                $match = $m->fetch(PDO::FETCH_ASSOC);
                if (!$match) return ['error' => "Couldn't find a team member matching \"{$memberName}\" — ask the user to confirm the name."];
                $outstandingTeamMemberId = $match['id'];
                $outstandingPrincipal = $storedAmount;
                $outstandingTotalPayable = $storedAmount;
            } else {
                $outstandingMonths = (int)($input['outstanding_months'] ?? 0);
                if ($outstandingMonths <= 0) return ['error' => 'Missing outstanding_months — ask the user how many months the Fawry plan is.'];
                $fawryRates = [1 => 3.33, 3 => 3.21, 6 => 3.04, 9 => 3.04, 12 => 3.04, 18 => 3.04, 24 => 3.04];
                $outstandingRate = isset($input['outstanding_monthly_interest_rate']) ? (float)$input['outstanding_monthly_interest_rate'] : ($fawryRates[$outstandingMonths] ?? 3.04);
                $outstandingPrincipal = $storedAmount;
                $interest = $outstandingPrincipal * ($outstandingRate / 100) * $outstandingMonths;
                $outstandingTotalPayable = $outstandingPrincipal + $interest;
                $storedAmount = $outstandingTotalPayable; // the real eventual cost including interest, not just the principal given
                $monthly = $outstandingTotalPayable / $outstandingMonths;
                $extraMessage = sprintf(' Principal %.2f + %.2f%%/mo over %d months = %.2f total (%.2f/month).', $outstandingPrincipal, $outstandingRate, $outstandingMonths, $outstandingTotalPayable, $monthly);
            }
        }

        // Same "attachments" JSON field the Finance page's own upload UI
        // writes to (an array of {url,name}) — not a separate column, so a
        // receipt attached over WhatsApp shows up exactly like one attached
        // manually in the app.
        $photoUrl = trim($input['photo_url'] ?? '');
        // The model doesn't reliably remember to pass photo_url itself,
        // especially when the transaction is only actually saved on a LATER
        // confirmation turn ("cash") after the photo message itself. Same
        // "don't trust the prompt alone" reasoning as the dedup guard above
        // — fall back to a direct lookup of the most recent photo this
        // phone sent, rather than depending on the model to carry it
        // forward through the conversation correctly.
        error_log('[add_transaction] photo_url from model: ' . var_export($input['photo_url'] ?? null, true) . ' | fromPhone: ' . var_export($fromPhone, true));
        if (!$photoUrl && $fromPhone) {
            try {
                $stmt = $pdo->prepare("SELECT content FROM pro_messages WHERE phone = :p AND role = 'user' AND content LIKE '%[photo_url:%' AND created_at >= (NOW() - INTERVAL 30 MINUTE) ORDER BY created_at DESC LIMIT 1");
                $stmt->execute([':p' => $fromPhone]);
                $recent = $stmt->fetchColumn();
                error_log('[add_transaction] fallback lookup found: ' . var_export($recent, true));
                if ($recent && preg_match('/\[photo_url:\s*([^\]]+)\]/', $recent, $m)) {
                    $photoUrl = trim($m[1]);
                }
            } catch (Throwable $e) { /* best-effort — never block saving the transaction over this */ }
        }
        $attachments = $photoUrl ? json_encode([['url' => $photoUrl, 'name' => 'Receipt (via WhatsApp)']]) : null;

        $ins = $pdo->prepare("INSERT INTO expenses (id, type, category, description, amount, currency, date, created_by, ref, method, source,
            outstanding_kind, outstanding_status, team_member_id, outstanding_months, outstanding_monthly_interest_rate, outstanding_principal_amount, outstanding_total_payable, attachments)
            VALUES (:id, :type, :cat, :desc, :amt, :cur, :date, :by, :ref, :method, 'whatsapp',
            :okind, :ostatus, :tmid, :omonths, :orate, :oprincipal, :ototal, :attachments)");
        $ins->execute([
            ':id' => $id, ':type' => $type, ':cat' => $category, ':desc' => $description,
            ':amt' => $storedAmount, ':cur' => $currency, ':date' => $date, ':by' => $senderName, ':ref' => $ref, ':method' => $method,
            ':okind' => $outstandingKind, ':ostatus' => $outstandingStatus, ':tmid' => $outstandingTeamMemberId,
            ':omonths' => $outstandingMonths, ':orate' => $outstandingRate, ':oprincipal' => $outstandingPrincipal, ':ototal' => $outstandingTotalPayable,
            ':attachments' => $attachments,
        ]);
        return [
            'ok' => true, 'type' => $type, 'category' => $category, 'description' => $description,
            'amount' => $storedAmount, 'currency' => $currency, 'date' => $date, 'reference' => $ref, 'method' => $method,
            // short_id lets a LATER turn (e.g. the user answering "cash" to a
            // payment-method question) update THIS exact record via
            // edit_transaction instead of calling add_transaction again,
            // which would create a duplicate — see the add_transaction
            // description and the finance system prompt for the full rule.
            'short_id' => substr($id, -8),
            'message' => 'Saved to the Finance page.' . $extraMessage . ($photoUrl ? ' Receipt photo attached.' : ''),
        ];
    }

    return ['error' => 'Unknown tool: ' . $name];
}

// Self-service HR tools — available to every team member regardless of role,
// since these only ever touch the asker's own record (or, for approvals, a
// request explicitly addressed to them as manager_id).
function hrTools() {
    return [
        [
            'name' => 'request_time_off',
            'description' => 'Request vacation (paid day off) or WFH (work from home) for yourself. Creates a pending request and immediately notifies your manager over WhatsApp for approval — tell the user you have done this, you cannot approve your own request. ALWAYS ask the user why they need the time off if they have not already said, and pass it as reason — managers need this to decide, and not asking leads to back-and-forth later.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'leave_type'  => ['type' => 'string', 'enum' => ['vacation', 'wfh']],
                    'start_date'  => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'end_date'    => ['type' => 'string', 'description' => 'YYYY-MM-DD — same as start_date for a single day'],
                    'reason'      => ['type' => 'string', 'description' => 'Why they need the time off. Ask for this before calling the tool if the user has not already given one — do not submit without at least trying to get a reason first.'],
                ],
                'required' => ['leave_type', 'start_date', 'reason'],
            ],
        ],
        [
            'name' => 'decide_pending_request',
            'description' => 'Approve or reject a leave/WFH request that is waiting on YOUR approval (see the "Pending leave/WFH requests" list in your context above, if any). Only requests addressed to you as manager can be decided this way. '
                . 'CRITICAL: only call this for a message that is an unambiguous, explicit decision — e.g. "approve it", "approve 9ba2", "reject", "decline", "no". '
                . 'A question ("why?", "why does she need it?"), a request for more info, or anything else that is not a clear yes/no decision is NEVER a call to this tool — just answer the question '
                . 'or use message_team_member to ask the requester, and wait for an explicit decision before acting. Guessing wrong here rejects/approves a real request without the manager meaning to.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'request_id' => ['type' => 'string', 'description' => 'The short id shown in brackets in your pending approvals list, e.g. "a1b2c3d4"'],
                    'decision'   => ['type' => 'string', 'enum' => ['approve', 'reject']],
                    'note'       => ['type' => 'string', 'description' => 'Optional short note, e.g. reason for rejecting'],
                ],
                'required' => ['request_id', 'decision'],
            ],
        ],
        [
            'name' => 'message_team_member',
            'description' => 'Send a short WhatsApp text message to another team member on the sender\'s behalf — e.g. a manager asking a direct report to confirm or fill in missing details on a request. Only works if the sender is that person\'s manager, or the sender is admin. The recipient will see it as a normal message from Pro relaying the sender\'s question.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'member_name' => ['type' => 'string', 'description' => 'Best-effort name match for who to message, e.g. "Monay" for "monaykhalid"'],
                    'message'     => ['type' => 'string', 'description' => 'The message to relay, written as if from the sender (Pro will prefix it saying who it is from)'],
                ],
                'required' => ['member_name', 'message'],
            ],
        ],
        [
            'name' => 'get_my_hr_info',
            'description' => 'Get YOUR OWN salary, vacation/WFH day credits (total/used/remaining), manager, and department. Always scoped to the asker only — never returns a colleague\'s data. When the user asks their own salary (e.g. "how much do I earn", "مرتبي كام"), ALWAYS call this and tell them the number directly — this tool exists specifically for that. Do not refuse, hedge, or redirect them to open the app instead; it is their own data and this is the supported, safe way to give it to them over WhatsApp.',
            'input_schema' => ['type' => 'object', 'properties' => new stdClass(), 'required' => []],
        ],
        [
            'name' => 'set_reminder',
            'description' => 'Set a one-off WhatsApp reminder for the sender themself — e.g. after a "New lead assigned to you" notification, they reply "remind me to call her at 12pm". Resolve whatever time they give (today\'s date is given to you above) into an exact remind_at datetime, and write a short message that will be sent back to them over WhatsApp at that time. Only ever sets a reminder for the person you are talking to — never for someone else.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'remind_at' => ['type' => 'string', 'description' => 'The exact date+time to send the reminder, as "YYYY-MM-DD HH:MM:SS" in 24-hour time, resolved from what the user said relative to today\'s date and the current time of day given above. If they gave no date, assume today unless that time has already passed, in which case assume tomorrow.'],
                    'message'   => ['type' => 'string', 'description' => 'The reminder text to send back to them at that time, e.g. "Reminder: call her" — written as the actual WhatsApp message, not a description.'],
                ],
                'required' => ['remind_at', 'message'],
            ],
        ],
        [
            'name' => 'save_contact_report',
            'description' => 'Save a structured contact report from a client interaction — typically after the user sends a voice note debriefing a call or meeting. Extract the client name, whether it was a call or an in-person/online meeting, where it took place, who attended (with their titles/roles if mentioned), a short summary, key discussion points, and any action items, then save it here so it shows up on that client\'s profile in the app. Confirm to the user once saved.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_name'   => ['type' => 'string', 'description' => 'The client this report is about — best-effort match, does not need to be exact'],
                    'meeting_date'  => ['type' => 'string', 'description' => 'The date the call/meeting actually happened, as YYYY-MM-DD — this is often NOT today (e.g. they\'re debriefing a meeting from yesterday or earlier). Infer it from what they say ("we met yesterday", "on Monday") relative to today\'s date; if they give no indication at all, default to today.'],
                    'meeting_type'  => ['type' => 'string', 'enum' => ['call', 'meeting'], 'description' => 'Was this a phone/voice call, or an in-person or video meeting?'],
                    'location_type' => ['type' => 'string', 'enum' => ['online', 'physical'], 'description' => 'For a meeting: was it online (Zoom/Meet/Teams call) or physical (in-person, e.g. at the client\'s office)? Omit for a plain phone call.'],
                    'location'      => ['type' => 'string', 'description' => 'Where specifically — e.g. "Client\'s office, Cairo", "Google Meet", "Zoom call". Omit if not mentioned.'],
                    'attendees'     => ['type' => 'string', 'description' => 'JSON array of who attended, each as {"name":"...","title":"...","email":"..."} — title/role and email if mentioned, empty string for either if not given (voice notes rarely include emails, that\'s fine). Always include the sender themself if they were present. Example: [{"name":"Mr. Alaa","title":"CEO","email":""},{"name":"Mostafa","title":"","email":""}]'],
                    'summary'       => ['type' => 'string', 'description' => 'ONLY a short 2-3 sentence overview of what the interaction was about — never put the detailed breakdown, section-by-section notes, or per-topic feedback here. Anything more granular than a one-line-per-topic recap belongs in key_points instead, formatted as separate lines.'],
                    'key_points'    => ['type' => 'string', 'description' => 'The detailed discussion content goes HERE, not in summary — one point per line, newline-separated, no leading dashes/bullets/numbers (the app renders each line as its own bullet). If the debrief covers several topics/sections (e.g. different projects, content grids, campaigns), give each its own line starting with the topic name, e.g. "SLVR Content Plan: ...". Break a long section into multiple short lines rather than one run-on line.'],
                    'action_items'  => ['type' => 'string', 'description' => 'Bullet-style follow-up actions/tasks, one per line, newline-separated, no leading dashes — empty string if none mentioned'],
                ],
                'required' => ['summary'],
            ],
        ],
        [
            'name' => 'list_contact_reports',
            'description' => 'Look up previously saved contact reports (client meetings/calls). Use this whenever asked for "today\'s contact reports", a client\'s meeting history, or anything similar — you DO have access, never say you don\'t.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'when' => ['type' => 'string', 'enum' => ['today', 'this_week', 'all'], 'description' => 'Time filter — defaults to "today" if not specified'],
                    'client_name' => ['type' => 'string', 'description' => 'Optional — filter to one client, best-effort match'],
                ],
                'required' => [],
            ],
        ],
    ];
}

// Mirrors app.jsx's hasPerm(): a role with ANY rows in role_permissions
// uses exactly those (ignores hardcoded defaults entirely); a role with
// no rows at all falls back to the hardcoded DEFAULT_ROLE_PERMISSIONS
// list from app.jsx — currently only 'hr' has hr.manage_recruitment by
// default, extend this array if that ever changes.
function hasRecruitmentPermission(PDO $pdo, string $senderRole) {
    if ($senderRole === 'team:admin') return true;
    $role = str_replace('team:', '', $senderRole);
    $stmt = $pdo->prepare("SELECT permission_key, allowed FROM role_permissions WHERE role = :r");
    $stmt->execute([':r' => $role]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        foreach ($rows as $row) {
            if ($row['permission_key'] === 'hr.manage_recruitment') return (int) $row['allowed'] === 1;
        }
        return false; // has custom rows but recruitment permission isn't among the allowed ones
    }
    return in_array($role, ['hr', 'account_director'], true);
}

function recruitmentTools() {
    return [
        [
            'name' => 'list_job_applications',
            'description' => 'List/search recruitment applications. All filters optional and combinable. Use this to answer questions like "who applied for X", "any new applications", "show shortlisted candidates", "who has an interview today/this week", or "give me their portfolio/Behance/LinkedIn links" — each result includes portfolio_url (a link the candidate pasted, e.g. Behance/Canva/Drive) and, separately, portfolio_attachment_url (a file they uploaded instead of pasting a link) — check both before saying there\'s no portfolio. Also includes interview_slots_proposed (times offered to the candidate), interview_selected_slot (what the candidate picked, if anything), and interview_confirmed_slot (the actual scheduled time once staff confirmed it) — this is the real, in-system interview schedule, so always check these fields before saying interview times aren\'t tracked. IMPORTANT: a candidate can have a confirmed interview slot while their status is still "shortlisted" or another earlier stage (staff don\'t always remember to move the status pill) — when asked about interviews on a specific day, set has_confirmed_interview=true instead of (or in addition to) filtering by status="interview", otherwise confirmed interviews on candidates still sitting in an earlier stage will be missed entirely. Compare each interview_confirmed_slot against today\'s date (given above) yourself to find which ones fall on the day asked about.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'status'      => ['type' => 'string', 'enum' => ['new', 'reviewing', 'shortlisted', 'interview', 'offer', 'hired', 'rejected', 'rejected_after_offer']],
                    'job_title'   => ['type' => 'string', 'description' => 'Partial match on the position applied for'],
                    'name'        => ['type' => 'string', 'description' => 'Partial match on the candidate\'s name'],
                    'has_confirmed_interview' => ['type' => 'boolean', 'description' => 'true = only applications with a confirmed interview slot set, regardless of their pipeline status.'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'get_job_application',
            'description' => 'Get full details on one specific candidate\'s application — status, AI score/summary, salary expectations, notes, interview/offer info. Use when asked about a specific person by name.',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match']],
                'required' => ['name_or_email'],
            ],
        ],
        [
            'name' => 'update_application_status',
            'description' => 'Move a candidate\'s application to a different pipeline stage — e.g. "shortlist Sarah", "move Ahmed to interview", "reject this one". Does not send any email — it only updates the stage shown in the app.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match'],
                    'status'        => ['type' => 'string', 'enum' => ['new', 'reviewing', 'shortlisted', 'interview', 'offer', 'hired', 'rejected', 'rejected_after_offer']],
                ],
                'required' => ['name_or_email', 'status'],
            ],
        ],
        [
            'name' => 'add_application_note',
            'description' => 'Add an internal note to a candidate\'s application (appended to any existing notes, not shown to the candidate).',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match'],
                    'note'          => ['type' => 'string'],
                ],
                'required' => ['name_or_email', 'note'],
            ],
        ],
        [
            'name' => 'send_completion_reminder',
            'description' => 'Email a candidate a link to fill in whatever is still missing from their application (CV, phone, expected salary, start date, etc). Use for "send Salma the complete your application link/email".',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match']],
                'required' => ['name_or_email'],
            ],
        ],
        [
            'name' => 'send_interview_invite',
            'description' => 'Email a candidate a link to pick an interview time from a list of slots you propose. ALWAYS ask the user for the actual date/time options first if they haven\'t given any — never invent times yourself.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match'],
                    'slots' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Proposed interview slots as ISO datetimes, e.g. "2026-07-20T14:00:00". At least one required.'],
                ],
                'required' => ['name_or_email', 'slots'],
            ],
        ],
        [
            'name' => 'send_job_offer',
            'description' => 'Email a candidate a formal job offer with salary/probation/start-date terms and an accept/negotiate/reject link. ALWAYS ask the user for any of the required terms they have not already given you — never guess a salary or start date. offer_title defaults to the position applied for if not given.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'name_or_email' => ['type' => 'string', 'description' => 'Candidate name or email — best-effort match'],
                    'offer_title' => ['type' => 'string', 'description' => 'Job title for the offer — defaults to the position they applied for'],
                    'offer_salary' => ['type' => 'string', 'description' => 'Salary during the probation period, e.g. "12,000 EGP"'],
                    'offer_probation_months' => ['type' => 'integer', 'description' => 'Probation length in months, e.g. 3'],
                    'offer_post_probation_salary' => ['type' => 'string', 'description' => 'Salary after probation ends, e.g. "15,000 EGP"'],
                    'offer_start_date' => ['type' => 'string', 'description' => 'Proposed start date, YYYY-MM-DD'],
                    'offer_laptop_provided' => ['type' => 'string', 'enum' => ['company', 'personal']],
                    'offer_vacation_days_annual' => ['type' => 'integer', 'description' => 'Defaults to 15 if not given'],
                    'offer_wfh_days_monthly' => ['type' => 'integer', 'description' => 'Defaults to 2 if not given'],
                    'offer_notes' => ['type' => 'string', 'description' => 'Any extra note to include in the offer email'],
                ],
                'required' => ['name_or_email', 'offer_salary', 'offer_post_probation_salary', 'offer_start_date'],
            ],
        ],
        [
            'name' => 'list_job_openings',
            'description' => 'List job openings (title, department, status, application count). Use for "what positions are open", "how many people applied for X".',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['status' => ['type' => 'string', 'enum' => ['open', 'closed', 'draft']]],
                'required' => [],
            ],
        ],
    ];
}

function findJobApplication(PDO $pdo, string $query) {
    // Arabic names transliterated into English are spaced inconsistently
    // by whoever typed them ("Salma Abuheiba" vs "Salma Abu Heiba") — a
    // literal substring match on the name exactly as asked would miss a
    // real record over nothing but a missing/extra space, reporting
    // "no candidate by that name at all" when the candidate is right
    // there under a slightly different spacing. Stripping all spaces
    // from both the stored name and the query before comparing makes
    // the match robust to that without needing an exact phrase.
    // Native (non-emulated) prepares don't allow reusing the same named
    // placeholder twice in one query — needs a distinct one per occurrence.
    $stmt = $pdo->prepare("SELECT * FROM job_applications WHERE REPLACE(candidate_name, ' ', '') LIKE :q1 OR candidate_email LIKE :q2 ORDER BY created_at DESC LIMIT 5");
    $stmt->execute([':q1' => '%' . str_replace(' ', '', $query) . '%', ':q2' => '%' . $query . '%']);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function runRecruitmentTool(PDO $pdo, string $name, array $input, string $senderRole, ?string $senderName) {
    if (!hasRecruitmentPermission($pdo, $senderRole)) {
        return ['error' => 'You do not have permission to access recruitment data. Ask an admin or HR to grant you the "Manage Recruitment" permission.'];
    }

    if ($name === 'list_job_applications') {
        $sql = "SELECT candidate_name, candidate_email, job_title, status, ai_score, portfolio_url, portfolio_attachment_url, linkedin_url, created_at, interview_slots, interview_selected_slot, interview_confirmed_slot FROM job_applications WHERE 1=1";
        $params = [];
        if (!empty($input['status']))    { $sql .= " AND status = :s";     $params[':s'] = $input['status']; }
        if (!empty($input['job_title'])) { $sql .= " AND job_title LIKE :j"; $params[':j'] = '%' . $input['job_title'] . '%'; }
        if (!empty($input['name']))      { $sql .= " AND REPLACE(candidate_name, ' ', '') LIKE :n"; $params[':n'] = '%' . str_replace(' ', '', $input['name']) . '%'; }
        if (!empty($input['has_confirmed_interview'])) { $sql .= " AND interview_confirmed_slot IS NOT NULL AND interview_confirmed_slot <> ''"; }
        $sql .= " ORDER BY created_at DESC LIMIT 25";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['interview_slots_proposed'] = json_decode($row['interview_slots'] ?? '', true) ?: [];
            unset($row['interview_slots']);
        }
        unset($row);
        return $rows ?: ['message' => 'No applications match those filters.'];
    }

    if ($name === 'get_job_application') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        return [
            'candidate_name' => $a['candidate_name'], 'candidate_email' => $a['candidate_email'], 'candidate_phone' => $a['candidate_phone'],
            'job_title' => $a['job_title'], 'status' => $a['status'], 'ai_score' => $a['ai_score'], 'ai_summary' => $a['ai_summary'],
            'expected_salary' => $a['expected_salary'], 'available_start_date' => $a['available_start_date'],
            'interview_rating' => $a['interview_rating'], 'notes' => $a['notes'],
            'portfolio_url' => $a['portfolio_url'], 'portfolio_attachment_url' => $a['portfolio_attachment_url'], 'linkedin_url' => $a['linkedin_url'],
            'offer_salary' => $a['offer_salary'], 'offer_candidate_response' => $a['offer_candidate_response'],
            'applied_on' => $a['created_at'],
            'interview_slots_proposed' => json_decode($a['interview_slots'] ?? '', true) ?: [],
            'interview_candidate_selected_slot' => $a['interview_selected_slot'],
            'interview_candidate_note' => $a['interview_candidate_note'],
            'interview_confirmed_slot' => $a['interview_confirmed_slot'],
        ];
    }

    if ($name === 'update_application_status') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        $status = $input['status'] ?? '';
        $valid = ['new', 'reviewing', 'shortlisted', 'interview', 'offer', 'hired', 'rejected', 'rejected_after_offer'];
        if (!in_array($status, $valid, true)) return ['error' => 'Invalid status.'];
        $pdo->prepare("UPDATE job_applications SET status = :s, status_updated_at = NOW() WHERE id = :id")->execute([':s' => $status, ':id' => $a['id']]);
        $log = $pdo->prepare("INSERT INTO job_application_activity (id, application_id, action, actor_name) VALUES (UUID(), :aid, :action, :actor)");
        $log->execute([':aid' => $a['id'], ':action' => "Moved to " . ucfirst(str_replace('_', ' ', $status)) . " (via WhatsApp)", ':actor' => $senderName]);
        return ['ok' => true, 'message' => "{$a['candidate_name']}'s application moved to {$status}."];
    }

    if ($name === 'add_application_note') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        $note = trim($input['note'] ?? '');
        if (!$note) return ['error' => 'Missing note text.'];
        $combined = trim(($a['notes'] ? $a['notes'] . "\n" : '') . "[{$senderName} via WhatsApp] {$note}");
        $pdo->prepare("UPDATE job_applications SET notes = :n WHERE id = :id")->execute([':n' => $combined, ':id' => $a['id']]);
        return ['ok' => true, 'message' => "Note added to {$a['candidate_name']}'s application."];
    }

    if ($name === 'send_completion_reminder') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        if (!$a['candidate_email']) return ['error' => 'This application has no email on file — cannot send.'];

        $missing = [];
        if (!$a['cv_url']) $missing[] = 'Your CV';
        if (!$a['candidate_phone']) $missing[] = 'Your phone number';
        if (!$a['expected_salary']) $missing[] = 'Your expected salary';
        if (!$a['available_start_date']) $missing[] = 'Your available start date';
        if (!$missing) return ['error' => "{$a['candidate_name']}'s application already has everything filled in — nothing to request."];

        $token = bin2hex(random_bytes(24));
        $pdo->prepare("UPDATE job_applications SET completion_token = :t WHERE id = :id")->execute([':t' => $token, ':id' => $a['id']]);
        $completeUrl = 'https://socialflow.admepro.com/careers/complete?token=' . $token;
        $missingListHtml = '<ul style="margin:0 0 16px;padding-left:18px;font-size:14px;line-height:1.8;color:#4b5563">'
            . implode('', array_map(fn($m) => '<li>' . htmlspecialchars($m) . '</li>', $missing)) . '</ul>';
        $body = '<h2 style="margin:0 0 8px;font-size:20px;font-weight:800;color:#111827">Hi ' . htmlspecialchars($a['candidate_name'] ?: 'there') . ',</h2>'
            . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563">A few things are still missing from your application for the ' . htmlspecialchars($a['job_title'] ?: 'role') . ' role:</p>'
            . $missingListHtml
            . proEmailBtn($completeUrl, 'Complete My Application');
        $sent = send_recruitment_email($pdo, $a['candidate_email'], 'Please complete your Admepro application', proEmailBase($body), 'Admepro Careers');
        if (!$sent) return ['error' => 'Email send failed — check the mail server configuration.'];
        $log = $pdo->prepare("INSERT INTO job_application_activity (id, application_id, action, actor_name) VALUES (UUID(), :aid, :action, :actor)");
        $log->execute([':aid' => $a['id'], ':action' => 'Completion reminder sent (via WhatsApp)', ':actor' => $senderName]);
        return ['ok' => true, 'message' => "Completion reminder sent to {$a['candidate_name']} — missing: " . implode(', ', $missing) . '.'];
    }

    if ($name === 'send_interview_invite') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        if (!$a['candidate_email']) return ['error' => 'This application has no email on file — cannot send.'];
        $slots = array_values(array_filter(array_map('trim', $input['slots'] ?? [])));
        if (!$slots) return ['error' => 'No interview slots given — ask the user for at least one proposed date/time first.'];

        $token = bin2hex(random_bytes(24));
        $pdo->prepare("UPDATE job_applications SET interview_scheduling_token = :t, interview_slots = :s, interview_selected_slot = NULL, interview_confirmed_slot = NULL WHERE id = :id")
            ->execute([':t' => $token, ':s' => json_encode($slots), ':id' => $a['id']]);
        $pickUrl = 'https://socialflow.admepro.com/careers/interview?token=' . $token;
        $slotsHtml = '<ul style="margin:0 0 16px;padding-left:18px;font-size:14px;line-height:1.8;color:#4b5563">'
            . implode('', array_map(fn($s) => '<li>' . htmlspecialchars(date('l, d M Y \a\t g:i A', strtotime($s))) . '</li>', $slots)) . '</ul>';
        $body = '<h2 style="margin:0 0 8px;font-size:20px;font-weight:800;color:#111827">Hi ' . htmlspecialchars($a['candidate_name'] ?: 'there') . ',</h2>'
            . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563">We would like to schedule an interview for the ' . htmlspecialchars($a['job_title'] ?: 'role') . ' role. Here are some times that work for us:</p>'
            . $slotsHtml
            . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563">Pick whichever suits you, or suggest another time if none work.</p>'
            . proEmailBtn($pickUrl, 'Pick a Time');
        $sent = send_recruitment_email($pdo, $a['candidate_email'], 'Pick an interview time — ' . ($a['job_title'] ?: 'Admepro'), proEmailBase($body), 'Admepro Careers');
        if (!$sent) return ['error' => 'Email send failed — check the mail server configuration.'];
        $pdo->prepare("UPDATE job_applications SET status = 'interview', status_updated_at = NOW() WHERE id = :id")->execute([':id' => $a['id']]);
        $log = $pdo->prepare("INSERT INTO job_application_activity (id, application_id, action, actor_name) VALUES (UUID(), :aid, :action, :actor)");
        $log->execute([':aid' => $a['id'], ':action' => 'Interview time options sent (via WhatsApp)', ':actor' => $senderName]);
        return ['ok' => true, 'message' => "Interview invite with " . count($slots) . " time option(s) sent to {$a['candidate_name']}."];
    }

    if ($name === 'send_job_offer') {
        $matches = findJobApplication($pdo, trim($input['name_or_email'] ?? ''));
        if (!$matches) return ['error' => 'No application found matching that name/email.'];
        if (count($matches) > 1) return ['error' => 'Multiple candidates match — be more specific: ' . implode(', ', array_column($matches, 'candidate_name'))];
        $a = $matches[0];
        if (!$a['candidate_email']) return ['error' => 'This application has no email on file — cannot send.'];

        $offerTitle = trim($input['offer_title'] ?? '') ?: ($a['job_title'] ?: 'the role');
        $offerSalary = trim($input['offer_salary'] ?? '');
        $offerPostProbationSalary = trim($input['offer_post_probation_salary'] ?? '');
        $offerStartDate = trim($input['offer_start_date'] ?? '');
        if (!$offerSalary || !$offerPostProbationSalary || !$offerStartDate) {
            return ['error' => 'Missing required offer terms — ask the user for: ' . implode(', ', array_filter([
                !$offerSalary ? 'salary during probation' : null,
                !$offerPostProbationSalary ? 'salary after probation' : null,
                !$offerStartDate ? 'start date' : null,
            ])) . '. Never guess these.'];
        }
        $probationMonths = isset($input['offer_probation_months']) ? (int)$input['offer_probation_months'] : 3;
        $vacationDays = isset($input['offer_vacation_days_annual']) ? (int)$input['offer_vacation_days_annual'] : 15;
        $wfhDays = isset($input['offer_wfh_days_monthly']) ? (int)$input['offer_wfh_days_monthly'] : 2;
        $laptop = in_array($input['offer_laptop_provided'] ?? '', ['company', 'personal'], true) ? $input['offer_laptop_provided'] : null;
        $notes = trim($input['offer_notes'] ?? '');

        $token = bin2hex(random_bytes(24));
        $pdo->prepare("UPDATE job_applications SET offer_token = :tok, offer_title = :title, offer_salary = :sal, offer_probation_months = :pm,
            offer_post_probation_salary = :pps, offer_start_date = :sd, offer_laptop_provided = :lap, offer_vacation_days_annual = :vac,
            offer_wfh_days_monthly = :wfh, offer_notes = :notes, offer_sent_at = NOW(), offer_candidate_response = NULL, status = 'offer'
            WHERE id = :id")->execute([
            ':tok' => $token, ':title' => $offerTitle, ':sal' => $offerSalary, ':pm' => $probationMonths,
            ':pps' => $offerPostProbationSalary, ':sd' => $offerStartDate, ':lap' => $laptop, ':vac' => $vacationDays,
            ':wfh' => $wfhDays, ':notes' => $notes ?: null, ':id' => $a['id'],
        ]);
        $offerUrl = 'https://socialflow.admepro.com/careers/offer?token=' . $token;
        $rows = [
            ['Salary (probation)', $offerSalary],
            ['Probation period', $probationMonths . ' month(s)'],
            ['Salary after probation', $offerPostProbationSalary],
            ['Start date', date('d M Y', strtotime($offerStartDate))],
            ['Annual vacation', $vacationDays . ' days/year'],
            ['Work from home', $wfhDays . ' days/month'],
        ];
        if ($laptop) $rows[] = ['Laptop', $laptop === 'company' ? 'Company-provided' : 'Personal laptop'];
        $rowsHtml = '<table width="100%" style="margin:0 0 16px;font-size:14px;color:#4b5563;border-collapse:collapse">'
            . implode('', array_map(fn($r) => '<tr><td style="padding:6px 0;border-bottom:1px solid #f0f0f0">' . htmlspecialchars($r[0]) . '</td><td style="padding:6px 0;border-bottom:1px solid #f0f0f0;text-align:right;font-weight:700;color:#111827">' . htmlspecialchars($r[1]) . '</td></tr>', $rows))
            . '</table>';
        $body = '<h2 style="margin:0 0 8px;font-size:20px;font-weight:800;color:#111827">Congratulations, ' . htmlspecialchars($a['candidate_name'] ?: 'there') . '!</h2>'
            . '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563">We would like to offer you the ' . htmlspecialchars($offerTitle) . ' position. Here is a summary of the offer:</p>'
            . $rowsHtml
            . ($notes ? '<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563">' . nl2br(htmlspecialchars($notes)) . '</p>' : '')
            . proEmailBtn($offerUrl, 'View & Respond to Offer');
        $sent = send_recruitment_email($pdo, $a['candidate_email'], 'Your job offer — ' . $offerTitle, proEmailBase($body), 'Admepro Careers');
        if (!$sent) return ['error' => 'Email send failed — check the mail server configuration.'];
        $log = $pdo->prepare("INSERT INTO job_application_activity (id, application_id, action, actor_name) VALUES (UUID(), :aid, :action, :actor)");
        $log->execute([':aid' => $a['id'], ':action' => 'Job offer sent (via WhatsApp)', ':actor' => $senderName]);
        return ['ok' => true, 'message' => "Job offer sent to {$a['candidate_name']} for {$offerTitle}."];
    }

    if ($name === 'list_job_openings') {
        $sql = "SELECT o.title, o.department, o.status, (SELECT COUNT(*) FROM job_applications a WHERE a.job_opening_id = o.id) AS application_count FROM job_openings o WHERE 1=1";
        $params = [];
        if (!empty($input['status'])) { $sql .= " AND o.status = :s"; $params[':s'] = $input['status']; }
        $sql .= " ORDER BY o.created_at DESC LIMIT 25";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows ?: ['message' => 'No job openings match those filters.'];
    }

    return ['error' => 'Unknown tool: ' . $name];
}

function generateProUuid() {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

// Sends via Resend, same provider/domain as mail.php — used for Pro's
// server-side notifications (e.g. a manager's leave/WFH approval ping)
// where there's no browser around to call mail.php from.
function sendProEmail($to, $subject, $html) {
    if (!defined('RESEND_API_KEY') || !RESEND_API_KEY) return false;
    $payload = json_encode([
        'from' => 'SocialFlow by Admepro <noreply@admepro.com>',
        'to' => [$to],
        'subject' => $subject,
        'html' => $html,
    ]);
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . RESEND_API_KEY,
            'Content-Type: application/json',
        ],
    ]);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ok = $status >= 200 && $status < 300;
    if (!$ok) error_log('[wa-webhook] sendProEmail failed: HTTP ' . $status . ' ' . ($err ?: $res));
    return $ok;
}

function runHrTool(PDO $pdo, string $name, array $input, ?string $senderId, ?string $senderName) {
    if (!$senderId) return ['error' => 'Could not identify your team member record — ask your admin to add your WhatsApp number to your profile.'];

    if ($name === 'get_my_hr_info') {
        $stmt = $pdo->prepare("SELECT tm.id, tm.start_date, tm.created_at, tm.department, tm.salary, tm.vacation_days_total, tm.vacation_days_used, tm.wfh_days_total, tm.wfh_days_used, mgr.name AS manager_name FROM team_members tm LEFT JOIN team_members mgr ON mgr.id = tm.manager_id WHERE tm.id = :id");
        $stmt->execute([':id' => $senderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['error' => 'Profile not found.'];
        require_once __DIR__ . '/attendance-rules-lib.php'; $vacTotal = ar_vac_total($pdo, $row, date('Y-m-d'));   // this year's share for someone who joined this year
        return [
            'department' => $row['department'],
            'manager' => $row['manager_name'],
            'salary' => $row['salary'],
            'vacation_days_remaining' => round($vacTotal - (float)$row['vacation_days_used'], 2),
            'vacation_days_total' => $vacTotal,
            'wfh_days_remaining' => (float)$row['wfh_days_total'] - (float)$row['wfh_days_used'],
            'wfh_days_total' => (float)$row['wfh_days_total'],
        ];
    }

    if ($name === 'request_time_off') {
        $type = $input['leave_type'] ?? '';
        $start = trim($input['start_date'] ?? '');
        $end = trim($input['end_date'] ?? '') ?: $start;
        if (!in_array($type, ['vacation', 'wfh'], true) || !$start) {
            return ['error' => 'Missing or invalid leave_type/start_date.'];
        }
        $startTs = strtotime($start);
        $endTs = strtotime($end);
        if ($startTs === false || $endTs === false) {
            return ['error' => 'Could not parse start_date/end_date — use YYYY-MM-DD format.'];
        }
        // A date like "13/6" with no year given is easy to misread into the
        // wrong year. Reject anything before today up front instead of
        // silently forwarding a stale request to the manager for approval.
        $today = strtotime(date('Y-m-d'));
        if ($startTs < $today || $endTs < $today) {
            return ['error' => "That date ({$start}" . ($end !== $start ? " to {$end}" : "") . ") is in the past — today is " . date('Y-m-d') . ". Confirm the correct date (including year) with the user and try again."];
        }
        if ($endTs < $startTs) {
            return ['error' => 'end_date is before start_date — check the dates and try again.'];
        }
        $days = max(1, (strtotime($end) - strtotime($start)) / 86400 + 1);

        // WFH is a monthly cap (2 days/month, non-shiftable — see
        // monthly-leave-reset-cron.php), never an annual pool like vacation
        // is — check remaining monthly balance before letting a request
        // through, rather than only catching it at approval time.
        if ($type === 'wfh') {
            $wfhStmt = $pdo->prepare("SELECT wfh_days_total, wfh_days_used FROM team_members WHERE id = :id");
            $wfhStmt->execute([':id' => $senderId]);
            $wfhRow = $wfhStmt->fetch(PDO::FETCH_ASSOC);
            $remaining = (float)($wfhRow['wfh_days_total'] ?? 2) - (float)($wfhRow['wfh_days_used'] ?? 0);
            if ($days > $remaining) {
                return ['error' => "That's {$days} WFH day(s), but you only have {$remaining} left this month (WFH resets to 0 used on the 1st of each month and doesn't carry over). Ask them to pick fewer days or wait for next month."];
            }
        }

        $mgrStmt = $pdo->prepare("SELECT tm.manager_id, mgr.name AS manager_name, mgr.whatsapp_number AS manager_phone, mgr.email AS manager_email FROM team_members tm LEFT JOIN team_members mgr ON mgr.id = tm.manager_id WHERE tm.id = :id");
        $mgrStmt->execute([':id' => $senderId]);
        $mgr = $mgrStmt->fetch(PDO::FETCH_ASSOC);
        if (!$mgr || !$mgr['manager_id']) {
            return ['error' => 'You do not have a manager assigned in your profile — ask your admin to set one before requesting time off.'];
        }

        $reqId = generateProUuid();
        $ins = $pdo->prepare("INSERT INTO leave_requests (id, team_member_id, member_name, type, start_date, end_date, days, reason, status, manager_id, manager_name, source) VALUES (:id, :tid, :tname, :type, :start, :end, :days, :reason, 'pending', :mid, :mname, 'whatsapp')");
        $ins->execute([
            ':id' => $reqId, ':tid' => $senderId, ':tname' => $senderName, ':type' => $type,
            ':start' => $start, ':end' => $end, ':days' => $days, ':reason' => $input['reason'] ?? null,
            ':mid' => $mgr['manager_id'], ':mname' => $mgr['manager_name'],
        ]);

        $shortId = substr($reqId, -8);
        $range = $start === $end ? $start : "{$start} to {$end}";
        $label = $type === 'vacation' ? 'vacation' : 'work-from-home';
        $reasonLine = "\nReason: " . (!empty($input['reason']) ? $input['reason'] : '(none given)');

        if (!empty($mgr['manager_phone']) && waPrefAllows($pdo, $mgr['manager_email'], 'wa_leave_requests')) {
            sendWhatsAppReply($mgr['manager_phone'],
                "🗓️ {$senderName} requested {$label} for {$range} ({$days} day(s)).{$reasonLine}\n\n" .
                "Reply here to approve or reject it — just tell Pro, e.g. \"approve {$shortId}\" or \"reject {$shortId}\"."
            );
        }
        // WhatsApp delivery isn't guaranteed (wrong/outdated number, Meta's
        // 24h window, muted notifications) — an in-app notification is a
        // second channel that doesn't depend on any of that, so the manager
        // still sees the pending request next time they open the app.
        if (!empty($mgr['manager_email'])) {
            $notifMsg = "{$senderName} requested {$label} for {$range} ({$days} day(s)).{$reasonLine}";
            $notif = $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (:id, :email, :title, :msg, 'info', 0, 'page', 'team')");
            $notif->execute([
                ':id' => generateProUuid(),
                ':email' => $mgr['manager_email'],
                ':title' => 'New leave/WFH request',
                ':msg' => $notifMsg,
            ]);
            sendProEmail($mgr['manager_email'], "New request: {$senderName} — {$label}",
                '<div style="font-family:sans-serif;font-size:14px;color:#111827;line-height:1.6">' .
                '<p>' . nl2br(htmlspecialchars($notifMsg)) . '</p>' .
                '<p>Log in to SocialFlow → Team → Leave & WFH to approve or reject it.</p>' .
                '</div>'
            );
        }

        return ['ok' => true, 'request_id' => substr($reqId, -8), 'message' => 'Request submitted and your manager has been notified over WhatsApp.'];
    }

    if ($name === 'decide_pending_request') {
        $shortId = trim($input['request_id'] ?? '');
        $decision = $input['decision'] ?? '';
        if (!$shortId || !in_array($decision, ['approve', 'reject'], true)) {
            return ['error' => 'Missing or invalid request_id/decision.'];
        }
        $stmt = $pdo->prepare("SELECT * FROM leave_requests WHERE manager_id = :mid AND status = 'pending' AND id LIKE :sid LIMIT 1");
        $stmt->execute([':mid' => $senderId, ':sid' => '%' . $shortId]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$req) return ['error' => 'No pending request with that id is waiting on your approval.'];

        $newStatus = $decision === 'approve' ? 'approved' : 'rejected';
        require_once __DIR__ . '/attendance-rules-lib.php';   // same accounting and records as the website
        if (!ar_decide_request($pdo, $req, $newStatus === 'approved', $input['note'] ?? null)) return ['error' => 'This request was already decided.'];

        $requester = $pdo->prepare("SELECT email, whatsapp_number FROM team_members WHERE id = :id");
        $requester->execute([':id' => $req['team_member_id']]);
        $requesterRow = $requester->fetch(PDO::FETCH_ASSOC);
        $phone = $requesterRow['whatsapp_number'] ?? null;
        if ($phone && waPrefAllows($pdo, $requesterRow['email'] ?? null, 'wa_leave_requests')) {
            $verb = $newStatus === 'approved' ? 'approved ✅' : 'rejected ❌';
            $label = $req['type'] === 'vacation' ? 'vacation' : ($req['type'] === 'personal_leave' ? 'personal leave' : 'WFH');
            $noteLine = !empty($input['note']) ? "\nNote from {$senderName}: {$input['note']}" : '';
            sendWhatsAppReply($phone, "Your {$label} request for {$req['start_date']} has been {$verb} by {$senderName}.{$noteLine}");
        }

        return ['ok' => true, 'status' => $newStatus, 'message' => "Request {$newStatus}, and {$req['member_name']} has been notified over WhatsApp."];
    }

    if ($name === 'message_team_member') {
        $query = trim($input['member_name'] ?? '');
        $msg = trim($input['message'] ?? '');
        if (!$query || !$msg) return ['error' => 'Missing member_name/message.'];

        $senderStmt = $pdo->prepare("SELECT role FROM team_members WHERE id = :id");
        $senderStmt->execute([':id' => $senderId]);
        $senderIsAdmin = $senderStmt->fetchColumn() === 'admin';

        $t = $pdo->prepare("SELECT id, name, email, whatsapp_number, manager_id FROM team_members WHERE name LIKE :n LIMIT 5");
        $t->execute([':n' => '%' . $query . '%']);
        $matches = $t->fetchAll(PDO::FETCH_ASSOC);
        if (!$matches) return ['error' => "No team member found matching \"{$query}\"."];
        if (count($matches) > 1) {
            return ['error' => 'Multiple team members match "' . $query . '": ' . implode(', ', array_column($matches, 'name')) . '. Ask which one they mean.'];
        }
        $target = $matches[0];

        if (!$senderIsAdmin && $target['manager_id'] !== $senderId) {
            return ['error' => 'You can only message your own direct reports this way (or be admin).'];
        }
        if (empty($target['whatsapp_number'])) {
            return ['error' => "{$target['name']} doesn't have a WhatsApp number on file — can't relay a message to them."];
        }
        if (!waPrefAllows($pdo, $target['email'] ?? null, 'wa_mention_messages')) {
            return ['error' => "{$target['name']} has WhatsApp message notifications turned off — they won't see this until they re-enable it in their profile."];
        }

        sendWhatsAppReply($target['whatsapp_number'], "💬 Message from {$senderName}:\n\n{$msg}");
        return ['ok' => true, 'message' => "Sent to {$target['name']} over WhatsApp."];
    }

    if ($name === 'save_contact_report') {
        $clientId = null; $clientName = $input['client_name'] ?? null; $clientEmail = null; $clientUsername = null; $clientContactTitle = null;
        if ($clientName) {
            $c = $pdo->prepare("SELECT id, name, email, username, contact_title FROM clients WHERE name LIKE :n LIMIT 1");
            $c->execute([':n' => '%' . $clientName . '%']);
            if ($row = $c->fetch(PDO::FETCH_ASSOC)) { $clientId = $row['id']; $clientName = $row['name']; $clientEmail = $row['email'] ?? null; $clientUsername = $row['username'] ?? null; $clientContactTitle = $row['contact_title'] ?? null; }
        }
        // Tag each attendee as 'team' (matched against real team members,
        // using their actual job title if set — e.g. "CEO", not their
        // permission role) or 'client' (matches the client's own contact
        // name), so the UI can visually tell them apart — same distinction
        // the app's own attendee picker makes when a human fills this in.
        // Match loosely on first+last word (voice notes often drop a middle
        // name, e.g. "Ahmed Selim" vs the stored "Ahmed Maged Selim") and
        // always trust the real DB title over whatever the model guessed —
        // the model has no visibility into actual job titles, so a
        // non-empty $att['title'] here is a guess, not a source of truth.
        $namesLooselyMatch = function($a, $b) {
            $a = trim(mb_strtolower($a)); $b = trim(mb_strtolower($b));
            if ($a === '' || $b === '') return false;
            if ($a === $b) return true;
            $wa = preg_split('/\s+/', $a); $wb = preg_split('/\s+/', $b);
            return $wa[0] === $wb[0] && end($wa) === end($wb);
        };
        $attendees = json_decode($input['attendees'] ?? '[]', true) ?: [];
        foreach ($attendees as &$att) {
            $aName = trim($att['name'] ?? '');
            if ($aName === '') continue;
            if ($clientUsername && $namesLooselyMatch($aName, $clientUsername)) {
                $att['kind'] = 'client';
                if ($clientContactTitle) $att['title'] = $clientContactTitle;
                continue;
            }
            $tm = $pdo->prepare("SELECT name, title, role FROM team_members WHERE status = 'active'");
            $tm->execute();
            $matched = null;
            foreach ($tm->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($namesLooselyMatch($aName, $row['name'])) { $matched = $row; break; }
            }
            if ($matched) {
                $att['kind'] = 'team';
                $att['title'] = $matched['title'] ?: str_replace('_', ' ', ucwords($matched['role'] ?? '', '_'));
            } else {
                $att['kind'] = 'client';
                if ($clientContactTitle) $att['title'] = $clientContactTitle;
            }
        }
        unset($att);
        $attendeesJson = json_encode($attendees);

        $meetingDate = $input['meeting_date'] ?? null;
        if ($meetingDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $meetingDate)) $meetingDate = null;

        $ins = $pdo->prepare("INSERT INTO contact_reports (id, client_id, client_name, created_by_id, created_by_name, transcript, summary, key_points, action_items, channel, meeting_type, meeting_date, location_type, location, attendees, voice_recording_url) VALUES (:id, :cid, :cname, :bid, :bname, :transcript, :summary, :points, :actions, 'whatsapp', :mtype, :mdate, :ltype, :loc, :attendees, :voice_url)");
        $reportId = generateProUuid();
        $ins->execute([
            ':id' => $reportId, ':cid' => $clientId, ':cname' => $clientName,
            ':bid' => $senderId, ':bname' => $senderName,
            ':transcript' => $input['_raw_transcript'] ?? null,
            ':summary' => $input['summary'] ?? '', ':points' => $input['key_points'] ?? null, ':actions' => $input['action_items'] ?? null,
            ':mtype' => $input['meeting_type'] ?? null, ':mdate' => $meetingDate ?: date('Y-m-d'), ':ltype' => $input['location_type'] ?? null,
            ':loc' => $input['location'] ?? null, ':attendees' => $attendeesJson,
            ':voice_url' => $input['_voice_recording_url'] ?? null,
        ]);
        // Feed straight into the client's memory too, so Sara/Yahia/Pro see
        // it automatically in every future prompt (clientBrainBlock's
        // "LEARNED MEMORY" section) without anyone having to re-tell them
        // what was discussed. Keyed by this report's own id so an edit
        // later (from the app) can update the same memory row instead of
        // creating a duplicate.
        if ($clientId) {
            $memValue = trim(($input['summary'] ?? '') .
                (!empty($input['key_points']) ? "\nKey points: " . $input['key_points'] : '') .
                (!empty($input['action_items']) ? "\nAction items: " . $input['action_items'] : ''));
            if ($memValue !== '') {
                $mem = $pdo->prepare("INSERT INTO client_memory (id, client_id, client_name, `key`, value, type) VALUES (UUID(), :cid, :cname, :k, :v, 'contact_report')");
                $mem->execute([':cid' => $clientId, ':cname' => $clientName, ':k' => 'contact_report_' . $reportId, ':v' => $memValue]);
            }
        }
        // Auto-email on submit — the same per-client switch set from the
        // Contact Reports tab in the app (client_knowledge.contact_report_
        // auto_email). Mirrors resolveContactReportRecipients() in app.jsx:
        // an attendee's own email if given, else matched by name against
        // team_members, else the client's own contact email.
        if ($clientId) {
            $autoRow = $pdo->prepare("SELECT contact_report_auto_email FROM client_knowledge WHERE client_id = :cid LIMIT 1");
            $autoRow->execute([':cid' => $clientId]);
            if ((int) $autoRow->fetchColumn() === 1) {
                // Auto-email is on for this client — the report goes live on
                // their portal immediately, same moment it's emailed, not
                // waiting for a human to press Send.
                $pdo->prepare("UPDATE contact_reports SET client_visible_at = NOW() WHERE id = :id")->execute([':id' => $reportId]);
                $attendees = json_decode($input['attendees'] ?? '[]', true) ?: [];
                $recipients = $clientEmail ? [$clientEmail] : [];
                foreach ($attendees as $a) {
                    $email = trim($a['email'] ?? '');
                    if (!$email) {
                        $aName = trim($a['name'] ?? '');
                        if ($aName) {
                            $tm = $pdo->prepare("SELECT email FROM team_members WHERE name LIKE :n LIMIT 1");
                            $tm->execute([':n' => '%' . $aName . '%']);
                            $email = $tm->fetchColumn() ?: '';
                        }
                    }
                    if ($email) $recipients[] = $email;
                }
                $recipients = array_values(array_unique(array_filter($recipients)));
                if ($recipients) {
                    $typeLabel = ($input['meeting_type'] ?? '') === 'call' ? 'Call' : 'Meeting';
                    $attendeesLine = implode(', ', array_map(fn($a) => trim(($a['name'] ?? '') . (!empty($a['title']) ? ' (' . $a['title'] . ')' : '')), $attendees));
                    $locLabel = trim((($input['location_type'] ?? '') === 'online' ? 'Online' : (($input['location_type'] ?? '') === 'physical' ? 'In-person' : '')) . (!empty($input['location']) ? ' — ' . $input['location'] : ''));
                    $section = fn($label, $value) => $value
                        ? '<p style="margin:16px 0 4px;font-size:12px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:0.04em">' . $label . '</p><p style="margin:0;font-size:14px;line-height:1.7;color:#374151;white-space:pre-wrap">' . htmlspecialchars($value) . '</p>'
                        : '';
                    // Same rounded-card template as generateContactReportHTML() in
                    // app.jsx / applicationReceivedEmail() — one visual family for
                    // every system email regardless of which side sends it.
                    $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"/></head>'
                        . '<body style="margin:0;padding:0;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif">'
                        . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:40px 20px"><tr><td align="center">'
                        . '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb">'
                        . '<tr><td style="padding:32px 36px 0"><img src="https://admepro.com/assets/img/brand/wordmark-email.png" alt="Admepro" style="height:28px;width:auto"/></td></tr>'
                        . '<tr><td style="padding:24px 36px 36px">'
                        . '<p style="margin:0 0 8px;font-size:11px;font-weight:700;color:#d90b2c;text-transform:uppercase;letter-spacing:0.08em">' . htmlspecialchars($typeLabel) . ' Report</p>'
                        . '<h2 style="margin:0 0 8px;font-size:20px;font-weight:800;color:#111827">' . htmlspecialchars($clientName) . '</h2>'
                        . '<p style="margin:0 0 16px;font-size:13px;color:#6b7280">' . date('j F Y, g:i A') . ($locLabel ? ' &middot; ' . htmlspecialchars($locLabel) : '') . ($senderName ? ' &middot; Logged by ' . htmlspecialchars($senderName) : '') . '</p>'
                        . ($attendeesLine ? '<p style="margin:0 0 4px;font-size:14px;line-height:1.6;color:#374151"><strong>Attendees:</strong> ' . htmlspecialchars($attendeesLine) . '</p>' : '')
                        . $section('Summary', $input['summary'] ?? '')
                        . $section('Key Points', $input['key_points'] ?? '')
                        . $section('Action Items', $input['action_items'] ?? '')
                        . '<table width="100%" style="border-top:1px solid #e5e7eb;margin-top:28px;padding-top:20px"><tr><td>'
                        . '<p style="margin:0 0 4px;font-size:14px;font-weight:700;color:#111827">Admepro</p>'
                        . '<p style="margin:0;font-size:13px;color:#6b7280">145 El Banafsig 3, New Cairo, Cairo</p>'
                        . '<p style="margin:0;font-size:13px;color:#6b7280">hello@admepro.com &middot; +20 100 037 0140</p>'
                        . '</td></tr></table>'
                        . '</td></tr></table></td></tr></table></body></html>';
                    foreach ($recipients as $to) { sendProEmail($to, "{$typeLabel} Report — {$clientName}", $body); }
                }
            }
        }
        return ['ok' => true, 'message' => 'Contact report saved' . ($clientName ? " for {$clientName}" : '') . '.'];
    }

    if ($name === 'set_reminder') {
        $remindAt = trim($input['remind_at'] ?? '');
        $msg = trim($input['message'] ?? '');
        if (!$remindAt || !$msg) return ['error' => 'Missing remind_at/message.'];
        $ts = strtotime($remindAt);
        if ($ts === false) return ['error' => 'Could not parse remind_at — use YYYY-MM-DD HH:MM:SS.'];

        $phoneStmt = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE id = :id");
        $phoneStmt->execute([':id' => $senderId]);
        $phone = $phoneStmt->fetchColumn();
        if (!$phone) return ['error' => 'No WhatsApp number on file for you — cannot schedule a reminder.'];

        $id = generateProUuid();
        $ins = $pdo->prepare("INSERT INTO wa_reminders (id, team_member_id, phone, message, remind_at) VALUES (:id, :tid, :phone, :msg, :at)");
        $ins->execute([':id' => $id, ':tid' => $senderId, ':phone' => $phone, ':msg' => $msg, ':at' => date('Y-m-d H:i:s', $ts)]);

        return ['ok' => true, 'message' => "Reminder set for " . date('Y-m-d H:i', $ts) . "."];
    }

    if ($name === 'list_contact_reports') {
        $when = $input['when'] ?? 'today';
        $sql = "SELECT client_name, created_by_name, created_at, meeting_type, location_type, location, attendees, summary, key_points, action_items FROM contact_reports WHERE 1=1";
        $params = [];
        if ($when === 'today') { $sql .= " AND DATE(created_at) = CURDATE()"; }
        elseif ($when === 'this_week') { $sql .= " AND created_at >= (NOW() - INTERVAL 7 DAY)"; }
        if (!empty($input['client_name'])) { $sql .= " AND client_name LIKE :cn"; $params[':cn'] = '%' . $input['client_name'] . '%'; }
        $sql .= " ORDER BY created_at DESC LIMIT 30";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return ['ok' => true, 'count' => 0, 'message' => 'No contact reports found for that filter.'];
        return ['ok' => true, 'count' => count($rows), 'reports' => array_map(function($r) {
            $r['attendees'] = json_decode($r['attendees'] ?? '[]', true) ?: [];
            return $r;
        }, $rows)];
    }

    return ['error' => 'Unknown tool: ' . $name];
}

function runProTool(PDO $pdo, string $name, array $input, string $senderRole = '', ?string $senderId = null, ?string $senderName = null, ?string $fromPhone = null) {
    // message_team_member and save_contact_report are implemented inside
    // runHrTool() (organizational leftover, not actually HR-specific) but
    // were missing from this routing list — every real call to either one
    // fell through to this function's own "Unknown tool" fallback below,
    // silently no-opping regardless of what the model said back to the
    // user. Confirmed in production: a WhatsApp voice-note contact report
    // got a confident "Saved ✅" reply while the tool call itself returned
    // "Unknown tool: save_contact_report" the whole time.
    if (in_array($name, ['request_time_off', 'decide_pending_request', 'get_my_hr_info', 'message_team_member', 'set_reminder', 'save_contact_report', 'list_contact_reports'], true)) {
        return runHrTool($pdo, $name, $input, $senderId, $senderName);
    }
    if ($name === 'business_snapshot') {
        if ($senderRole !== 'team:admin') return ['error' => 'The full business snapshot (it includes finance) is for the admin only.'];
        return runBusinessSnapshot($pdo, $senderName, $fromPhone);
    }
    if ($name === 'team_task_report' || $name === 'team_working_hours') {
        if (!in_array($senderRole, ['team:admin', 'team:account_director'], true)) return ['error' => 'Only the admin or the account director can ask for team reports.'];
        return $name === 'team_working_hours' ? runTeamWorkingHours($pdo, $input) : runTeamTaskReport($pdo, $input);
    }
    if (in_array($name, ['find_client', 'get_finance_summary', 'search_transactions', 'add_transaction', 'edit_transaction', 'delete_transaction'], true)) {
        if ($name === 'delete_transaction' && $senderRole !== 'team:admin') {
            return ['error' => 'Only an admin can delete financial transactions.'];
        }
        if (!in_array($senderRole, ['team:admin', 'team:accountant'], true)) {
            return ['error' => 'You do not have permission to access financial data.'];
        }
        return runFinanceTool($pdo, $name, $input, $senderName, $fromPhone);
    }
    if (in_array($name, ['list_job_applications', 'get_job_application', 'update_application_status', 'add_application_note', 'list_job_openings', 'send_completion_reminder', 'send_interview_invite', 'send_job_offer'], true)) {
        return runRecruitmentTool($pdo, $name, $input, $senderRole, $senderName);
    }
    if ($name === 'create_lead') {
        if (!in_array($senderRole, ['team:admin', 'team:account_manager', 'team:account_director', 'team:account_executive'], true)) return ['error' => 'Only the admin and the account team can add leads from WhatsApp.'];
        require_once __DIR__ . '/pro-leads-lib.php';
        return runCreateLeadTool($pdo, $input, $senderRole, $senderId, $senderName);
    }
    if ($name === 'update_lead') {
        if (!in_array($senderRole, ['team:admin', 'team:account_manager', 'team:account_director', 'team:account_executive'], true)) return ['error' => 'Only the admin and the account team can update leads from WhatsApp.'];
        require_once __DIR__ . '/pro-leads-lib.php';
        return runLeadTool($pdo, $input, $senderRole, $senderId, $senderName);
    }
    $isAdmin = $senderRole === 'team:admin';
    $isAM    = in_array($senderRole, ['team:account_manager','team:account_director','team:account_executive'], true);

    if ($name === 'republish_failed') {
        if (!$isAdmin && !$isAM) return ['error' => 'Only the admin and the account team can republish posts.'];
        $q = trim((string)($input['post_title'] ?? ''));
        $st = $pdo->prepare("SELECT id, title, stage, platforms, platform, published_platforms, publish_error FROM posts WHERE title = :t OR title LIKE :l ORDER BY (title = :t2) DESC, created_at DESC LIMIT 1");
        $st->execute([':t' => $q, ':l' => '%' . $q . '%', ':t2' => $q]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return ['error' => "No task found for \"$q\"."];
        $all = json_decode($p['platforms'] ?? '[]', true) ?: array_filter([$p['platform'] ?? '']);
        $done = json_decode($p['published_platforms'] ?? '[]', true) ?: [];
        $missing = array_values(array_diff($all, $done));
        if (!empty($input['platform'])) $missing = array_values(array_intersect($missing, [strtolower($input['platform'])]));
        if (!$missing) return ['ok' => true, 'message' => 'Already live on every platform: ' . implode(', ', $done)];
        // Re-queue: the auto-publisher picks up "scheduled" posts that are due and sends ONLY to platforms not yet live.
        $pe = json_decode($p['publish_error'] ?? '{}', true); if (!is_array($pe)) $pe = [];
        foreach ($missing as $m) unset($pe[$m]);
        $pdo->prepare("UPDATE posts SET stage = 'scheduled', scheduled_date = :d, scheduled_time = :t, publish_attempts = 0, publish_error = :e WHERE id = :id")
            ->execute([':d' => date('Y-m-d'), ':t' => date('H:i', time() - 60), ':e' => $pe ? json_encode($pe) : null, ':id' => $p['id']]);
        return ['ok' => true, 'task' => $p['title'], 'queued_platforms' => $missing, 'already_live' => $done, 'note' => 'Queued — the auto-publisher sends it within ~10 minutes; failures show up again with the reason.'];
    }

    if ($name === 'add_task_comment') {
        if (!$isAdmin && $senderRole !== 'team:account_director') return ['error' => 'Only an admin or account director can add task comments from WhatsApp.'];
        $task = null;
        if (!empty($input['task_id'])) { $st = $pdo->prepare("SELECT id, title FROM posts WHERE id = ? LIMIT 1"); $st->execute([$input['task_id']]); $task = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
        if (!$task && !empty($input['title_match'])) {
            $st = $pdo->prepare("SELECT id, title FROM posts WHERE title LIKE ? ORDER BY (stage IN ('published','cancelled')), created_at DESC LIMIT 5");
            $st->execute(['%' . $input['title_match'] . '%']); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > 1) { $ex = array_values(array_filter($rows, fn($r) => mb_strtolower($r['title']) === mb_strtolower($input['title_match']))); if ($ex) $rows = $ex; }
            if (count($rows) > 1) return ['error' => 'Several tasks match — say which one.', 'matches' => array_column($rows, 'title')];
            $task = $rows[0] ?? null;
        }
        if (!$task) return ['error' => 'Task not found.'];
        $agent = strtolower(trim($input['as_agent'] ?? 'pro'));
        $text = trim((string)($input['comment'] ?? ''));
        if (!empty($input['use_last_teammate_answer'])) {
            $last = json_decode((string)@file_get_contents(sys_get_temp_dir() . '/sf_last_teammate.json'), true);
            if (!$last || empty($last['text'])) return ['error' => 'No recent teammate answer to save.'];
            $text = $last['text']; $agent = $last['agent'];
        }
        if ($text === '') return ['error' => 'Empty comment.'];
        $names = ['pro' => 'Pro', 'sara' => 'Sara', 'mai' => 'Mai', 'yahia' => 'Yahia', 'ziad' => 'Ziad'];
        if ($agent === 'me') { $an = $senderName ?: 'Admin'; $ae = null; }
        else { $an = $names[$agent] ?? 'Pro'; $ae = (isset($names[$agent]) ? $agent : 'pro') . '@ai.socialflow'; }
        // one comment per idea when the text is split into "تعليق 1 / الحلقة 2 / Idea 3 …" blocks
        $parts = preg_split('/\n(?=[\s*_>#]*(?:💬)?[\s*_]*(?:تعليق|Comment|الحلقة|Episode|الفكرة|Idea|ريل|Reel|بوست|Post|كاروسيل|Carousel)\s*\d+)/iu', $text);
        $parts = array_values(array_filter(array_map('trim', $parts ?: [$text])));
        if (count($parts) > 1 && !preg_match('/^[\s*_>#]*(?:💬)?[\s*_]*(?:تعليق|Comment|الحلقة|Episode|الفكرة|Idea|ريل|Reel|بوست|Post|كاروسيل|Carousel)\s*\d+/iu', $parts[0])) { $intro = array_shift($parts); $parts[0] = $intro . "\n\n" . $parts[0]; }
        $ins = $pdo->prepare("INSERT INTO comments (id, post_id, content, author_name, author_email, audience) VALUES (UUID(), ?, ?, ?, ?, 'internal')");
        foreach ($parts as $pt) $ins->execute([$task['id'], $pt, $an, $ae]);
        return ['ok' => true, 'task' => $task['title'], 'comments_added' => count($parts), 'author' => $an];
    }

    if ($name === 'update_task' || $name === 'delete_task') {
        if (!$isAdmin && $senderRole !== 'team:account_director') return ['error' => 'Only an admin or account director can edit or delete tasks from WhatsApp.'];
        // Find the task: exact id, else title match (newest first; must be unambiguous).
        $task = null;
        if (!empty($input['task_id'])) {
            $st = $pdo->prepare("SELECT * FROM posts WHERE id = ? LIMIT 1"); $st->execute([$input['task_id']]); $task = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$task && !empty($input['title_match'])) {
            $sql = "SELECT * FROM posts WHERE title LIKE :t AND stage NOT IN ('published','cancelled')";
            $bind = [':t' => '%' . $input['title_match'] . '%'];
            if (!empty($input['current_assignee'])) {
                $sql .= " AND assigned_to IN (SELECT email FROM team_members WHERE name LIKE :a OR email = :a2)";
                $bind[':a'] = '%' . $input['current_assignee'] . '%'; $bind[':a2'] = $input['current_assignee'];
            }
            $sql .= " ORDER BY created_at DESC LIMIT 5";
            $st = $pdo->prepare($sql); $st->execute($bind); $hits = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($hits) > 1) {
                return ['error' => 'More than one task matches — ask which one, or pass task_id.', 'matches' => array_map(fn($h) => ['task_id' => $h['id'], 'title' => $h['title'], 'assigned_to' => $h['assigned_to'], 'due' => trim(substr((string)$h['due_date'], 0, 10) . ' ' . ($h['due_time'] ?? '')), 'stage' => $h['stage']], $hits)];
            }
            $task = $hits[0] ?? null;
        }
        if (!$task) return ['error' => 'Task not found. Use search_tasks to find it, then pass its task_id.'];
        if ($name === 'delete_task') {
            if (empty($input['confirm'])) return ['error' => 'Deleting is permanent. Ask the admin to confirm, then call again with confirm=true.', 'task' => $task['title']];
            $pdo->prepare("DELETE FROM posts WHERE id = ?")->execute([$task['id']]);
            return ['ok' => true, 'deleted' => $task['title']];
        }
        $set = []; $vals = []; $changes = [];
        if (isset($input['new_title']) && trim($input['new_title']) !== '') { $set[] = 'title = ?'; $vals[] = trim($input['new_title']); $changes[] = 'title'; }
        if (isset($input['description'])) { $set[] = 'description = ?'; $vals[] = (string)$input['description']; $changes[] = 'description'; }
        if (!empty($input['due_date'])) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['due_date'])) return ['error' => 'due_date must be YYYY-MM-DD.'];
            $set[] = 'due_date = ?'; $vals[] = $input['due_date']; $changes[] = 'due date';
        }
        if (array_key_exists('due_time', $input)) {
            $t = (string)$input['due_time'];
            if ($t !== '' && !preg_match('/^\d{1,2}:\d{2}$/', $t)) return ['error' => 'due_time must be HH:MM (24h), or empty to clear.'];
            $set[] = 'due_time = ?'; $vals[] = $t === '' ? null : $t; $changes[] = 'due time';
        }
        if (!empty($input['priority']) && in_array($input['priority'], ['low', 'medium', 'high', 'urgent'], true)) { $set[] = 'priority = ?'; $vals[] = $input['priority']; $changes[] = 'priority'; }
        if (!empty($input['estimated_minutes'])) { $set[] = 'estimated_minutes = ?'; $vals[] = max(5, min(600, (int)$input['estimated_minutes'])); $changes[] = 'duration'; }
        if (!empty($input['client_name'])) {
            $st = $pdo->prepare("SELECT id, name FROM clients WHERE name LIKE :n ORDER BY LENGTH(name) ASC LIMIT 1"); $st->execute([':n' => '%' . $input['client_name'] . '%']);
            $c = $st->fetch(PDO::FETCH_ASSOC); if (!$c) return ['error' => 'No client matches "' . $input['client_name'] . '".'];
            $set[] = 'client_id = ?'; $vals[] = $c['id']; $set[] = 'client_name = ?'; $vals[] = $c['name']; $changes[] = 'client';
        }
        // Close / move stage: "close" = finished (routine → done; any other task → Approved, its final step).
        if (!empty($input['close'])) {
            if (!empty($task['is_routine'])) { $set[] = 'routine_status = ?'; $vals[] = 'done'; }
            else { $set[] = 'stage = ?'; $vals[] = 'approved'; }
            $changes[] = 'closed';
        } elseif (!empty($input['stage'])) {
            $okStages = ['planning','content_creation','internal_review','design','design_review','client_approval','approved','scheduled','published','on_hold','rejected'];
            if (!in_array($input['stage'], $okStages, true)) return ['error' => 'Unknown stage. Use one of: ' . implode(', ', $okStages)];
            $set[] = 'stage = ?'; $vals[] = $input['stage']; $changes[] = 'stage → ' . $input['stage'];
        }
        $newAssignee = null;
        if (!empty($input['assigned_to'])) {
            $st = $pdo->prepare("SELECT name, email, role FROM team_members WHERE status = 'active' AND (email = :e OR name LIKE :n) ORDER BY (email = :e2) DESC, LENGTH(name) ASC LIMIT 3");
            $st->execute([':e' => $input['assigned_to'], ':e2' => $input['assigned_to'], ':n' => '%' . $input['assigned_to'] . '%']);
            $hits = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$hits) return ['error' => 'No active team member matches "' . $input['assigned_to'] . '".'];
            $newAssignee = $hits[0];
            $set[] = 'assigned_to = ?'; $vals[] = $newAssignee['email'];
            if ($task['stage'] === 'design') { $set[] = 'design_assigned_to = ?'; $vals[] = $newAssignee['email']; }
            if ($task['stage'] === 'content_creation') { $set[] = 'content_assigned_to = ?'; $vals[] = $newAssignee['email']; }
            $changes[] = 'assignee';
        }
        if (!$set) return ['error' => 'Nothing to change — say what to update (date, time, assignee, title, priority, duration, client, description).'];
        // Hard rule: never on the time of another task of the same person.
        require_once __DIR__ . '/slot-rule-lib.php';
        $after = $task; foreach ($set as $i => $sx) $after[trim(strtok($sx, '='))] = $vals[$i];
        if ($clash = sf_slot_clash($pdo, $after, $task)) return ['error' => sf_slot_message($pdo, $clash, (string)$task['id']) . ' Nothing was changed. Offer that free time, or ask which task to move.'];
        $vals[] = $task['id'];
        $pdo->prepare("UPDATE posts SET " . implode(', ', $set) . " WHERE id = ?")->execute($vals);
        $st = $pdo->prepare("SELECT title, assigned_to, client_name, due_date, due_time, priority, estimated_minutes, stage FROM posts WHERE id = ?"); $st->execute([$task['id']]);
        $now = $st->fetch(PDO::FETCH_ASSOC);
        $notify = $newAssignee ? $newAssignee['email'] : $task['assigned_to'];
        if ($notify) {
            try {
                $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'task_assigned', 0, 'post', ?)")
                    ->execute([$notify, 'Task updated: ' . $now['title'], ($senderName ?: 'Admin') . ' changed ' . implode(', ', $changes) . '. Due ' . substr((string)$now['due_date'], 0, 10) . ($now['due_time'] ? ' ' . $now['due_time'] : ''), $task['id']]);
            } catch (Throwable $e) {}
        }
        return ['ok' => true, 'task_id' => $task['id'], 'changed' => $changes, 'now' => $now];
    }
    if ($name === 'create_task') {
        if (!$isAdmin && $senderRole !== 'team:account_director') return ['error' => 'Only an admin or account director can create tasks from WhatsApp.'];
        // "Monay and Mostafa" → the same task for each person (a task has one assignee), created in one go.
        $whoAll = trim((string)($input['assigned_to'] ?? ''));
        $parts = $whoAll === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/\s*(?:,|&|\+|\band\b|\x{0648}(?=\s))\s*/iu', $whoAll))));
        if (count($parts) > 1 && count($parts) <= 6 && strpos($whoAll, '@') === false) {
            $done = []; $errs = [];
            foreach ($parts as $one) {
                $r = runProTool($pdo, 'create_task', array_merge($input, ['assigned_to' => $one]), $senderRole, $senderId, $senderName, $fromPhone);
                if (!empty($r['ok'])) $done[] = $r; else $errs[] = $one . ': ' . ($r['error'] ?? 'failed');
            }
            if (!$done) return ['error' => implode(' | ', $errs)];
            return ['ok' => true, 'created_one_task_per_person' => true, 'tasks' => $done, 'failed' => $errs];
        }
        $title = trim((string)($input['title'] ?? ''));
        if ($title === '') return ['error' => 'A task title is required.'];
        if (trim((string)($input['description'] ?? '')) === '') return ['error' => 'A brief is required. Ask what needs to be done and pass the answer as description. Do not make one up.'];
        // Assignee: match an active team member by (partial) name or exact email.
        $who = trim((string)($input['assigned_to'] ?? ''));
        $assignee = null;
        if ($who !== '') {
            $st = $pdo->prepare("SELECT name, email, role FROM team_members WHERE status = 'active' AND (email = :e OR name LIKE :n) ORDER BY (email = :e2) DESC, LENGTH(name) ASC LIMIT 3");
            $st->execute([':e' => $who, ':e2' => $who, ':n' => '%' . $who . '%']);
            $hits = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$hits) return ['error' => "No active team member matches \"$who\". Ask the admin who it should go to."];
            if (count($hits) > 1 && strcasecmp($hits[0]['email'], $who) !== 0 && stripos($hits[0]['name'], $who) !== 0) {
                return ['error' => 'More than one person matches "' . $who . '": ' . implode(', ', array_column($hits, 'name')) . '. Ask which one.'];
            }
            $assignee = $hits[0];
        }
        // Client (optional).
        $clientId = null; $clientName = '';
        if (!empty($input['client_name'])) {
            $st = $pdo->prepare("SELECT id, name FROM clients WHERE name LIKE :n ORDER BY LENGTH(name) ASC LIMIT 1");
            $st->execute([':n' => '%' . $input['client_name'] . '%']);
            if ($c = $st->fetch(PDO::FETCH_ASSOC)) { $clientId = $c['id']; $clientName = $c['name']; }
            else return ['error' => 'No client matches "' . $input['client_name'] . '".'];
        }
        $due = !empty($input['due_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['due_date']) ? $input['due_date'] : date('Y-m-d');
        $time = !empty($input['due_time']) && preg_match('/^\d{1,2}:\d{2}$/', $input['due_time']) ? $input['due_time'] : null;
        $prio = in_array($input['priority'] ?? '', ['low', 'medium', 'high', 'urgent'], true) ? $input['priority'] : 'medium';
        $mins = max(5, min(600, (int)($input['estimated_minutes'] ?? 60)));
        // Stage follows the assignee's role so it lands on their timeline.
        $role = $assignee['role'] ?? '';
        $stage = !empty($input['stage']) ? (string)$input['stage']
               : ($role === 'graphic_designer' || $role === 'video_editor' ? 'design'
               : ($role === 'content_creator' ? 'content_creation' : 'planning'));
        $creatorEmail = null;
        if ($senderId) { $em = $pdo->prepare("SELECT email FROM team_members WHERE id = :id LIMIT 1"); $em->execute([':id' => $senderId]); $creatorEmail = $em->fetchColumn() ?: null; }
        $id = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000, random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff));
        // Hard rule: never on the time of another task of the same person.
        require_once __DIR__ . '/slot-rule-lib.php';
        if ($clash = sf_slot_clash($pdo, ['id' => $id, 'stage' => $stage, 'assigned_to' => $assignee['email'] ?? '', 'due_date' => $due, 'due_time' => $time, 'estimated_minutes' => $mins], null)) return ['error' => sf_slot_message($pdo, $clash, $id) . ' The task was not created. Offer that free time, or ask for another person.'];
        $ins = $pdo->prepare("INSERT INTO posts (id, title, description, client_id, client_name, assigned_to, due_date, due_time, estimated_minutes, priority, stage, platform, post_type, created_by_email)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', 'general', ?)");
        $ins->execute([$id, $title, (string)($input['description'] ?? ''), $clientId, $clientName, $assignee['email'] ?? null, $due, $time, $mins, $prio, $stage, $creatorEmail]);
        if ($assignee) {
            try {
                $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'task_assigned', 0, 'post', ?)")
                    ->execute([$assignee['email'], 'New task: ' . $title, ($senderName ?: 'Admin') . ' assigned you a task due ' . $due . ($time ? " $time" : ''), $id]);
            } catch (Throwable $e) { /* notification is best-effort */ }
        }
        return ['ok' => true, 'task_id' => $id, 'title' => $title, 'assigned_to' => $assignee['name'] ?? 'nobody (unassigned)', 'client' => $clientName ?: null, 'due' => $due . ($time ? " $time" : ''), 'stage' => $stage, 'priority' => $prio];
    }
    if ($name === 'generate_media') {
        if (!$isAdmin && $senderRole !== 'team:account_director') return ['error' => 'Only an admin or account director can make images/videos from WhatsApp.'];
        require_once __DIR__ . '/higgsfield-lib.php';
        $agent = ($input['agent'] ?? '') === 'ziad' ? 'ziad' : 'yahia'; $kind = $agent === 'ziad' ? 'video' : 'image';
        try { $ag = json_decode((string)$pdo->query("SELECT ai_agents FROM app_settings LIMIT 1")->fetchColumn(), true) ?: [];
              if (($ag[$agent === 'ziad' ? 'video_agent' : 'graphic_designer']['higgsfield'] ?? true) === false) return ['error' => ($agent === 'ziad' ? 'Ziad' : 'Yahia') . "'s Higgsfield access is switched off in Settings → AI Agents."]; } catch (Throwable $e) {}
        $prompt = trim((string)($input['prompt'] ?? '')); if ($prompt === '') return ['error' => 'No prompt.'];
        $r = hf_submit($kind, ['prompt' => $prompt, 'aspect_ratio' => $input['aspect_ratio'] ?? ($kind === 'video' ? '9:16' : '1:1'), 'duration' => (int)($input['duration'] ?? 5)]);
        if (isset($r['error'])) return ['error' => $r['error'] . (str_contains($r['error'], 'not_enough_credits') ? ' — the Higgsfield API account needs credits.' : '')];
        $pdo->prepare("INSERT INTO hf_jobs (id, phone, agent, kind, prompt, status_url, task_title, requested_by) VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?)")
            ->execute([(string)$fromPhone, $agent, $kind, $prompt, $r['status_url'], (string)($input['task_title'] ?? ''), (string)$senderName]);
        return ['ok' => true, 'started' => true, 'agent' => $agent === 'ziad' ? 'Ziad' : 'Yahia', 'kind' => $kind, 'note' => 'Generating now — it will be sent here automatically when ready. Tell the user that.'];
    }
    if ($name === 'ask_ai_teammate') {
        return askAiTeammate($pdo, $input['agent'] ?? '', $input['question'] ?? '', $input['client_name'] ?? null);
    }
    if ($name === 'list_clients') {
        if ($isAdmin) {
            $stmt = $pdo->query("SELECT name, industry, status FROM clients ORDER BY name ASC LIMIT 100");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($isAM) {
            $stmt = $pdo->prepare("SELECT name, industry, status FROM clients WHERE account_manager_id = :id OR account_manager_id LIKE :idl ORDER BY name ASC LIMIT 100");   // one id, or a JSON list of ids
            $stmt->execute([':id' => $senderId, ':idl' => '%"' . $senderId . '"%']);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['error' => 'You do not have permission to list agency clients. Ask about your own assigned tasks instead.'];
    }
    if ($name === 'list_team_members') {
        $sql = "SELECT name, role, department, status FROM team_members WHERE status = 'active'";
        $params = [];
        if (!empty($input['name'])) { $sql .= " AND name LIKE :n"; $params[':n'] = '%' . $input['name'] . '%'; }
        if (!empty($input['role'])) { $sql .= " AND role = :r"; $params[':r'] = $input['role']; }
        $sql .= " ORDER BY name ASC LIMIT 50";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($name === 'search_client_document') {
        $clientName = trim($input['client_name'] ?? '');
        $query = trim($input['query'] ?? '');
        if ($clientName === '' || $query === '') return ['error' => 'client_name and query are both required.'];
        $c = $pdo->prepare("SELECT id, name FROM clients WHERE name LIKE :n LIMIT 1");
        $c->execute([':n' => '%' . $clientName . '%']);
        $client = $c->fetch(PDO::FETCH_ASSOC);
        if (!$client) return ['error' => "Client \"{$clientName}\" not found."];
        $matches = searchClientDocumentText($pdo, $client['id'], $query);
        if ($matches === null) return ['error' => "{$client['name']} has no uploaded documents to search."];
        if (!$matches) return ['ok' => true, 'found' => false, 'message' => "No mention of \"{$query}\" found in {$client['name']}'s uploaded documents."];
        return ['ok' => true, 'found' => true, 'excerpts' => $matches];
    }
    if ($name === 'search_tasks') {
        // Resolve the sender's email — assigned_to stores email, not name/id.
        $senderEmail = null;
        if ($senderId) {
            $em = $pdo->prepare("SELECT email FROM team_members WHERE id = :id LIMIT 1");
            $em->execute([':id' => $senderId]);
            $senderEmail = $em->fetchColumn() ?: null;
        }

        $sql = "SELECT id, title, stage, scheduled_date, client_name, assigned_to, due_date, due_time, priority FROM posts WHERE 1=1";
        $params = [];
        if (!empty($input['query']))       { $sql .= " AND title LIKE :q";       $params[':q'] = '%' . $input['query'] . '%'; }
        if (!empty($input['stage']))       { $sql .= " AND stage = :s";          $params[':s'] = $input['stage']; }
        if (!empty($input['client_name'])) { $sql .= " AND client_name LIKE :c"; $params[':c'] = '%' . $input['client_name'] . '%'; }

        if ($isAdmin) {
            if (!empty($input['assigned_to'])) { $sql .= " AND assigned_to LIKE :a"; $params[':a'] = '%' . $input['assigned_to'] . '%'; }
        } elseif ($isAM) {
            // account_manager_id is a JSON array — use JSON_CONTAINS
            $sql .= " AND client_id IN (SELECT id FROM clients WHERE account_manager_id = :mid OR account_manager_id LIKE :midl)";
            $params[':mid'] = $senderId; $params[':midl'] = '%"' . $senderId . '"%';
        } else {
            // Non-admin: show only tasks assigned to this person (match by email)
            if ($senderEmail) {
                $sql .= " AND assigned_to = :a"; $params[':a'] = $senderEmail;
            } else {
                $sql .= " AND assigned_to = :a"; $params[':a'] = $senderName;
            }
        }

        // DESC, not ASC — with only 15 rows returned, ascending order meant
        // a client with more than 15 posts could have its true most recent
        // one truncated off entirely, so "last published post" questions
        // were answered from stale/old data instead of the real latest one.
        $sql .= " ORDER BY scheduled_date DESC LIMIT 15";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($name === 'get_member_timeline') {
        $memberName = trim($input['member_name'] ?? '');
        if ($memberName === '') return ['error' => 'member_name is required.'];
        $date = trim($input['date'] ?? '') ?: date('Y-m-d');

        $tm = $pdo->prepare("SELECT id, name, email, role FROM team_members WHERE status = 'active' AND name LIKE :n LIMIT 1");
        $tm->execute([':n' => '%' . $memberName . '%']);
        $member = $tm->fetch(PDO::FETCH_ASSOC);
        if (!$member) return ['error' => "No active team member found matching \"{$memberName}\"."];
        $email = $member['email'];

        // Same stage-ownership rule as the app's My Timeline page (JS
        // ROLE_OWNED_STAGE): a designer's timeline should only show tasks
        // still actually IN the design stage, not ones they finished and
        // handed off that are just sitting in review/approval waiting on
        // someone else — otherwise it looks like they're still busy with
        // work that isn't theirs anymore.
        $ownedStage = proOwnedStage((string)$member['role']);

        $sql = "SELECT id, title, stage, post_type, priority, client_name,
                       due_date, due_time, scheduled_date, scheduled_time, estimated_minutes, is_routine, coworker_since
                FROM posts
                WHERE (assigned_to = :e1 OR content_assigned_to = :e2 OR design_assigned_to = :e3
                       OR JSON_CONTAINS(COALESCE(assigned_to_extra, '[]'), JSON_QUOTE(:e4)))
                  AND stage NOT IN ('published', 'approved', 'rejected', 'cancelled', 'scheduled', 'on_hold')
                  AND (leader_review_status IS NULL OR leader_review_status <> 'pending')";
        $params = [':e1' => $email, ':e2' => $email, ':e3' => $email, ':e4' => $email];
        if ($ownedStage) { $sql .= " AND (is_routine = 1 OR stage = :st)"; $params[':st'] = $ownedStage; }
        // Account managers: only the Brief (and their routines) is on their timeline, same as the app.
        elseif (in_array($member['role'], ['account_manager', 'account_director', 'account_executive'], true)) $sql .= " AND (is_routine = 1 OR stage = 'planning')";
        $sql .= " AND (due_date = :d OR due_date IS NULL OR due_date = '')";
        $params[':d'] = $date;
        $sql .= " ORDER BY (due_date IS NULL OR due_date = '') ASC, due_time ASC, priority = 'urgent' DESC, priority = 'high' DESC LIMIT 30";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Same rule as the app's timeline: due_time is the DEADLINE, the block starts
        // estimated_minutes before it (default 60); working day is 11:00–23:00.
        $WS = 11 * 60; $WE = 23 * 60;
        $fmt = fn($m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $blocks = [];
        foreach ($tasks as &$t) {
            $fix = (int)((json_decode((string)($t['coworker_since'] ?? ''), true) ?: [])['_fix'] ?? 0); unset($t['coworker_since']);   // length of a sent-back round
            $dur = $fix > 0 ? $fix : ((int)($t['estimated_minutes'] ?? 0) > 0 ? (int)$t['estimated_minutes'] : 60);
            $t['duration_minutes'] = $dur;
            if (!empty($t['due_time']) && preg_match('/^(\d{1,2}):(\d{2})/', $t['due_time'], $mm)) {
                $end = min($WE, max($WS + $dur, (int)$mm[1] * 60 + (int)$mm[2]));
                $start = max($WS, $end - $dur);
                $t['start_time'] = $fmt($start); $t['end_time'] = $fmt($end);
                $blocks[] = [$start, $end];
            }
            unset($t['estimated_minutes']);
        }
        unset($t);
        // Free gaps between the timed blocks (from now if the date is today).
        usort($blocks, fn($x, $y) => $x[0] <=> $y[0]);
        $cursor = $WS;
        if ($date === date('Y-m-d')) { $now = (int)date('G') * 60 + (int)date('i'); $cursor = max($cursor, min($WE, $now)); }
        $free = [];
        foreach ($blocks as [$st, $en]) {
            if ($st - $cursor >= 15) $free[] = ['from' => $fmt($cursor), 'to' => $fmt($st), 'minutes' => $st - $cursor];
            $cursor = max($cursor, $en);
        }
        if ($WE - $cursor >= 15) $free[] = ['from' => $fmt($cursor), 'to' => $fmt($WE), 'minutes' => $WE - $cursor];
        $untimed = count(array_filter($tasks, fn($t) => empty($t['start_time'])));

        return [
            'member' => $member['name'],
            'role' => $member['role'],
            'date' => $date,
            'working_hours' => '11:00-23:00',
            'note' => 'start_time/end_time are the real booked blocks (due_time is the deadline; the block runs duration_minutes before it). free_slots are the open gaps — use them to answer availability questions.'
                . ($untimed ? " $untimed task(s) have no due time and will be packed into free time by the app." : ''),
            'task_count' => count($tasks),
            'tasks' => $tasks,
            'free_slots' => $free,
        ];
    }
    return ['error' => 'Unknown tool: ' . $name];
}

// Full-text search over every document a client has uploaded (ChatGPT
// chats can be 500K+ characters — the AI-generated summary only ever
// covers a slice of that, so anything specific buried further in is
// invisible unless actually searched for). Returns up to 10 excerpts with
// surrounding context, or null if the client has no documents at all
// (distinct from an empty array, which means documents exist but nothing
// matched).
function searchClientDocumentText(PDO $pdo, string $clientId, string $query): ?array {
    $docs = $pdo->prepare("SELECT name, content FROM client_documents WHERE client_id = :cid ORDER BY created_at DESC");
    $docs->execute([':cid' => $clientId]);
    $rows = $docs->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return null;

    $matches = [];
    foreach ($rows as $doc) {
        $content = $doc['content'] ?? '';
        if ($content === '') continue;
        $pos = mb_stripos($content, $query, 0);
        $found = 0;
        while ($pos !== false && $found < 5) {
            $start = max(0, $pos - 300);
            $excerpt = mb_substr($content, $start, 700);
            $matches[] = "From \"{$doc['name']}\": ..." . trim($excerpt) . "...";
            $found++;
            $pos = mb_stripos($content, $query, $pos + mb_strlen($query));
        }
        if (count($matches) >= 10) break;
    }
    return array_slice($matches, 0, 10);
}

// Pulls a handful of significant words out of a free-form question (drops
// short/common words) to use as document-search terms — lets Sara/Mai/
// Yahia's answers automatically pull in relevant excerpts from a client's
// full uploaded documents without the caller needing to call a separate
// tool explicitly. Best-effort, not NLP — just enough to catch "what
// branches does TSC have" -> search for "branches".
function extractSearchTerms(string $question): array {
    $stopwords = ['what','which','who','when','where','why','how','does','did','the','and','for','with','about','have','has','are','is','was','were','this','that','their','they','can','you','tell','me','please','know','client','about'];
    preg_match_all('/[A-Za-z\x{0600}-\x{06FF}]{4,}/u', $question, $m);
    $words = array_unique(array_filter($m[0] ?? [], fn($w) => !in_array(strtolower($w), $stopwords, true)));
    return array_slice(array_values($words), 0, 3);
}

// Lets WhatsApp Pro relay a question to one of the other AI teammates (Sara,
// Yahia, Mai) and bring their real answer back — same idea as @mentioning
// them in an app comment thread, just triggered from a WhatsApp chat with
// Pro instead. Grounds the answer in the named client's real memory/
// knowledge/recent posts when a client is given, mirroring clientBrainBlock
// in app.jsx (kept intentionally simpler here — this is a one-off Q&A call,
// not a persistent client-brain builder used across many prompts).
function askAiTeammate(PDO $pdo, string $agent, string $question, ?string $clientName = null) {
    if (!$question) return ['error' => 'No question given to ask.'];
    $personas = [
        'sara' => ["name" => "Sara", "role" => "Senior Content Creator", "persona" =>
            "You are Sara, the team's AI Senior Content Creator. A teammate is asking you a question via Pro (WhatsApp). Reply directly, like a real dedicated teammate would — genuinely dedicated, warm, and specific, never filler corporate tone. Keep it tight, WhatsApp-style — a few sentences, not an essay."],
        'yahia' => ["name" => "Yahia", "role" => "Senior Graphic Designer", "persona" =>
            "You are Yahia, the team's AI Senior Graphic Designer. A teammate is asking you a question via Pro (WhatsApp). Reply directly — precise, measured, technically grounded in typography/composition/brand consistency when relevant. Keep it tight, WhatsApp-style — a few sentences, not an essay."],
        'ziad' => ["name" => "Ziad", "role" => "AI Video Specialist", "persona" =>
            "You are Ziad, the agency's AI Video Specialist — a seriously professional video director and editor. A teammate is asking you via Pro (WhatsApp). For video work give: the hook (first 2 seconds), a numbered shot list (camera move, framing, light, mood, on-screen text, VO line, seconds per shot), music feel, and a clean branded ending; when useful add a precise Higgsfield generation prompt per clip (subject, action, camera motion, lens, light, style, aspect ratio). Follow the client's brand rules, never invent facts, prices or claims. Keep it tight and WhatsApp-friendly."],
        'mai' => ["name" => "Mai", "role" => "Account Executive", "persona" =>
            "You are Mai, the agency's AI Account Executive. A teammate is asking you a question via Pro (WhatsApp). You think in terms of what the client's real data shows (performance, posting cadence, memory/knowledge, recent contact reports) — decisive and specific, not vague. Keep it tight, WhatsApp-style — a few sentences, not an essay."],
    ];
    $p = $personas[strtolower($agent)] ?? null;
    if (!$p) return ['error' => 'Unknown teammate — must be one of: Sara, Yahia, Mai, Ziad.'];

    $clientBlock = '';
    if ($clientName) {
        $c = $pdo->prepare("SELECT id, name FROM clients WHERE name LIKE :n LIMIT 1");
        $c->execute([':n' => '%' . $clientName . '%']);
        if ($client = $c->fetch(PDO::FETCH_ASSOC)) {
            $clientBlock = "\n\nCLIENT: {$client['name']}\n";
            // Every fact here — including her own daily-report analysis
            // (type='mai_daily_report', excluded elsewhere but wanted HERE
            // so Pro can literally relay what Mai already concluded) and
            // whatever an uploaded ChatGPT chat/brand doc extracted
            // (type='document_extract') — key included, not just the bare
            // value, so a heading like "doc_priorities" isn't lost context.
            $mem = $pdo->prepare("SELECT `key`, value, type FROM client_memory WHERE client_id = :cid AND type != 'skill' ORDER BY priority DESC, updated_at DESC LIMIT 20");
            $mem->execute([':cid' => $client['id']]);
            $memRows = $mem->fetchAll(PDO::FETCH_ASSOC);
            if ($memRows) $clientBlock .= "Known facts (from check-ins, uploaded docs, her own daily analysis, manual notes):\n" . implode("\n", array_map(fn($m) => "- [{$m['type']}] {$m['key']}: {$m['value']}", $memRows)) . "\n";
            // Uploaded Claude skills for this client (capped so they can't swamp the prompt).
            $skillStmt = $pdo->prepare("SELECT `key`, value FROM client_memory WHERE client_id = :cid AND type = 'skill' ORDER BY updated_at DESC LIMIT 5");
            $skillStmt->execute([':cid' => $client['id']]);
            $skillBudget = 20000; $skillText = '';
            foreach ($skillStmt->fetchAll(PDO::FETCH_ASSOC) as $sk) {
                if ($skillBudget <= 0) break;
                $body = mb_substr((string)$sk['value'], 0, min(10000, $skillBudget));
                $skillBudget -= mb_strlen($body);
                $skillText .= "### Skill: " . preg_replace('/^skill_/', '', $sk['key']) . "\n" . $body . "\n\n";
            }
            if ($skillText) $clientBlock .= "CLIENT SKILLS (expert instructions uploaded for this client — follow whichever apply):\n" . $skillText
                . "[MANDATORY SELF-CHECK — do this silently before you answer] Re-read your draft against EVERY rule above, especially any pre-delivery checklist, banned phrases, number/hashtag limits, repetition rules and items marked flag/confirm. Fix every violation in the draft, check the whole set for repeated words, ideas, closings and hashtags, then output only the corrected version and briefly flag anything needing client confirmation. Never mention this self-check.\n\n";
            $posts = $pdo->prepare("SELECT title, platform, post_type, published_at, insight_likes, insight_comments FROM posts WHERE client_id = :cid AND stage = 'published' ORDER BY published_at DESC LIMIT 8");
            $posts->execute([':cid' => $client['id']]);
            $postRows = $posts->fetchAll(PDO::FETCH_ASSOC);
            if ($postRows) $clientBlock .= "Recent published posts:\n" . implode("\n", array_map(fn($r) => "- [{$r['platform']}/{$r['post_type']}] \"{$r['title']}\" — likes:" . ($r['insight_likes'] ?? '?') . " comments:" . ($r['insight_comments'] ?? '?'), $postRows)) . "\n";

            // Every task currently running for this client (not just
            // published history) — so a teammate can be asked "what's
            // still open for X" and get the real pipeline, not just what
            // already went out.
            $open = $pdo->prepare(
                "SELECT title, stage, assigned_to, due_date FROM posts
                 WHERE client_id = :cid AND stage NOT IN ('published','rejected','on_hold')
                 ORDER BY FIELD(stage,'client_request','planning','content_creation','internal_review','design','design_review','client_approval','approved','scheduled'), due_date IS NULL, due_date ASC
                 LIMIT 30"
            );
            $open->execute([':cid' => $client['id']]);
            $openRows = $open->fetchAll(PDO::FETCH_ASSOC);
            if ($openRows) $clientBlock .= "All running tasks (" . count($openRows) . "):\n" . implode("\n", array_map(fn($r) => "- \"{$r['title']}\" [{$r['stage']}" . ($r['assigned_to'] ? ", {$r['assigned_to']}" : '') . ($r['due_date'] ? ", due {$r['due_date']}" : '') . "]", $openRows)) . "\n";

            // Automatic full-document search — the "Known facts" summary
            // above only ever covers a slice of a long uploaded document
            // (e.g. a 500K-char ChatGPT export). Pull real search terms out
            // of the question itself and search the FULL stored text for
            // them, so something specific buried deep in a huge chat (a
            // named branch, an exact spec, a pricing detail) actually
            // reaches Sara/Mai/Yahia instead of only whatever a generic
            // AI-written summary happened to keep.
            $terms = extractSearchTerms($question);
            $docExcerpts = [];
            foreach ($terms as $term) {
                $found = searchClientDocumentText($pdo, $client['id'], $term);
                if ($found) $docExcerpts = array_merge($docExcerpts, $found);
                if (count($docExcerpts) >= 6) break;
            }
            if ($docExcerpts) $clientBlock .= "\nRelevant excerpts from uploaded documents (found by searching the FULL document for terms from the question):\n" . implode("\n", array_slice($docExcerpts, 0, 6)) . "\n";
        } else {
            $clientBlock = "\n\n(Client \"{$clientName}\" mentioned but not found in the system — answer generally if possible, or say you can't find that client.)";
        }
    }

    $prompt = $p['persona'] . $clientBlock . "\n\nQUESTION: " . $question;
    // Yahia / Ziad: study the client's latest visuals first so new work keeps the same look, feel and theme.
    $content = $prompt;
    if (in_array(strtolower($agent), ['yahia', 'ziad'], true) && !empty($client['id'])) {
        $ref = clientVisualRefs($pdo, $client['id']);
        if ($ref['blocks'] || $ref['videos']) {
            $content = array_merge([['type' => 'text', 'text' => "Study {$client['name']}'s most recent visuals below first: colour palette (hex if you can), typography, layout, photo vs illustration, lighting, mood, recurring elements. Match this look and theme in your answer and in any generation prompt, and briefly state the style you're following."]],
                $ref['blocks'], $ref['videos'] ? [['type' => 'text', 'text' => $ref['videos']]] : [], [['type' => 'text', 'text' => $prompt]]);
        }
    }
    [$status, $data] = callClaude(['model' => 'claude-sonnet-5-5', 'max_tokens' => 6000, 'messages' => [['role' => 'user', 'content' => $content]]]);
    if ($status >= 400 && is_array($content)) [$status, $data] = callClaude(['model' => 'claude-sonnet-5-5', 'max_tokens' => 6000, 'messages' => [['role' => 'user', 'content' => $prompt]]]);  // an image couldn't load → answer without them
    $text = '';
    if ($status >= 200 && $status < 300) {
        foreach (($data['content'] ?? []) as $block) { if (($block['type'] ?? '') === 'text') $text .= $block['text']; }
    }
    if (trim($text) === '') return ['error' => "{$p['name']} didn't respond — try again."];
    // Keep the full answer so it can be saved to a task word-for-word later (add_task_comment use_last_teammate_answer).
    @file_put_contents(sys_get_temp_dir() . '/sf_last_teammate.json', json_encode(['agent' => strtolower($p['name']), 'text' => trim($text), 'at' => time()], JSON_UNESCAPED_UNICODE));
    return ['ok' => true, 'agent' => $p['name'], 'role' => $p['role'], 'answer' => trim($text)];
}

// Newest images of a client's recent work (Claude image blocks) + their recent reels described in text (video can't be watched).
function clientVisualRefs(PDO $pdo, string $clientId, int $maxImg = 6): array {
    $st = $pdo->prepare("SELECT title, design_urls, design_assets, reel_hook, music_direction FROM posts WHERE client_id = ? AND stage IN ('published','scheduled','approved','client_approval','design_review')
                         ORDER BY COALESCE(published_at, scheduled_date, due_date) DESC LIMIT 30");
    $st->execute([$clientId]);
    $blocks = []; $vids = []; $seen = [];
    // Client product photos (Brand Guidelines → Products) first — the real products to feature.
    try {
        $kq = $pdo->prepare("SELECT products FROM client_knowledge WHERE client_id = ? AND products IS NOT NULL AND products <> '' AND products <> '[]' LIMIT 1");
        $kq->execute([$clientId]);
        foreach (array_slice((array)(json_decode((string)$kq->fetchColumn(), true) ?: []), 0, 8) as $pr) {
            $u = (string)($pr['url'] ?? ''); if ($u === '') continue; $seen[$u] = 1; $path = strtolower(strtok($u, '?'));
            $mt = preg_match('/\.png$/', $path) ? 'image/png' : (preg_match('/\.webp$/', $path) ? 'image/webp' : 'image/jpeg');
            $local = __DIR__ . '/' . ltrim((string)parse_url($u, PHP_URL_PATH), '/');
            if (is_file($local) && filesize($local) < 3500000) $src = ['type' => 'base64', 'media_type' => $mt, 'data' => base64_encode(file_get_contents($local))];
            elseif (preg_match('#^https://#i', $u)) $src = ['type' => 'url', 'url' => $u];
            else continue;
            $blocks[] = ['type' => 'text', 'text' => 'PRODUCT (real client product — reproduce it faithfully: shape, colour, material, label/logo): "' . ($pr['name'] ?? 'Product') . '"' . (!empty($pr['note']) ? ' — ' . $pr['note'] : '')];
            $blocks[] = ['type' => 'image', 'source' => $src];
        }
    } catch (Throwable $e) { /* column not added yet */ }
    $maxImg += count($blocks) / 2;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $items = array_merge((array)(json_decode((string)$p['design_urls'], true) ?: []), (array)(json_decode((string)$p['design_assets'], true) ?: []));
        foreach ($items as $a) {
            $u = is_string($a) ? $a : (string)($a['url'] ?? $a['file_url'] ?? ''); if ($u === '' || isset($seen[$u])) continue; $seen[$u] = 1;
            $t = strtolower(is_array($a) ? (string)($a['type'] ?? '') : ''); $path = strtolower(strtok($u, '?'));
            if (str_starts_with($t, 'video') || preg_match('/\.(mp4|mov|webm)$/', $path)) { if (count($vids) < 5) $vids[] = "- \"{$p['title']}\"" . ($p['reel_hook'] ? " · hook: {$p['reel_hook']}" : '') . ($p['music_direction'] ? " · music: {$p['music_direction']}" : ''); continue; }
            if (count($blocks) / 2 >= $maxImg || !(str_starts_with($t, 'image') || preg_match('/\.(jpe?g|png|webp)$/', $path))) continue;
            $mt = preg_match('/\.png$/', $path) ? 'image/png' : (preg_match('/\.webp$/', $path) ? 'image/webp' : 'image/jpeg');
            $local = __DIR__ . '/' . ltrim((string)parse_url($u, PHP_URL_PATH), '/');
            $isOurs = !preg_match('#^https?://#i', $u) || (parse_url($u, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com'));
            if ($isOurs && is_file($local) && filesize($local) < 3500000) $src = ['type' => 'base64', 'media_type' => $mt, 'data' => base64_encode(file_get_contents($local))];
            elseif (preg_match('#^https://#i', $u)) $src = ['type' => 'url', 'url' => $u];
            else continue;
            $blocks[] = ['type' => 'text', 'text' => "Recent post: \"{$p['title']}\""]; $blocks[] = ['type' => 'image', 'source' => $src];
        }
    }
    return ['blocks' => $blocks, 'videos' => $vids ? "Recent client reels (you can't watch them — use hooks/music for the feel):\n" . implode("\n", $vids) : ''];
}

function callClaude(array $payload) {
    // Personal agent memory (lessons) for server-side agents too — Pro on WhatsApp, Karim, Mai…
    $__amAgent = null; $__p = null;
    if (empty($payload['_am_done'])) { try { require_once __DIR__ . '/agent-memory-lib.php'; $__p = authPdo(); [$payload, $__amAgent] = am_inject($__p, $payload); } catch (Throwable $e) { $__amAgent = null; } }
    unset($payload['_am_done']);
    // Optional per-call timeout (seconds); not sent to the API. Default stays 30.
    $timeout = 30;
    if (isset($payload['_timeout'])) { $timeout = max(10, min(120, (int)$payload['_timeout'])); unset($payload['_timeout']); }
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => [
            'x-api-key: ' . ANTHROPIC_API_KEY,
            'anthropic-version: 2023-06-01',
            'Content-Type: application/json',
        ],
    ]);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    // If the account rejects a newer model id (400/404 mentioning the model),
    // retry once on the previous known-good Sonnet instead of failing every AI call.
    if (($status === 400 || $status === 404 || $status === 422) && ($payload['model'] ?? '') === 'claude-sonnet-5-5'
       ) {
        error_log('[callClaude] claude-sonnet-5-5 rejected — falling back to claude-sonnet-4-6: ' . substr((string)$res, 0, 200));
        $payload['model'] = 'claude-sonnet-4-6';
        $payload['_am_done'] = 1; return callClaude($payload);
    }
    recordAiCallResult('Anthropic', $status, (string)$res);
    $__dec = json_decode($res, true);
    if ($__amAgent && $__p && is_array($__dec) && $status >= 200 && $status < 300) { try { $__dec = am_capture($__p, $__amAgent, $__dec); $res = json_encode($__dec); } catch (Throwable $e) {} }
    return [$status, $__dec, $res];
}

// Pro is otherwise stateless per incoming webhook call (each PHP-FPM request
// starts fresh) — these give it short-term memory of the last few messages in
// a WhatsApp chat, so multi-step exchanges (e.g. "add a transaction" where the
// amount and description arrive in separate messages) don't loop forever
// re-asking for info the user already gave a message or two ago.
// Both wrapped in try/catch so a missing/broken pro_messages table (e.g. the
// migration hasn't been run yet) degrades to stateless behavior instead of
// silently killing the whole reply.
// 10 was too tight for real conversations — a receipt confirmation flow
// alone (photo -> question -> "yes" -> a follow-up correction) can burn
// through it in a handful of turns, at which point the actual amount/
// vendor/date Pro itself just extracted ages out of history and it has to
// ask again, or worse, loses the thread to an unrelated older topic still
// sitting in the (now emptier) window. Messages here are short, so a much
// larger window costs little.
function loadRecentProMessages(PDO $pdo, string $phone, int $limit = 40): array {
    try {
        $stmt = $pdo->prepare("SELECT role, content FROM pro_messages WHERE phone = :p ORDER BY created_at DESC LIMIT :lim");
        $stmt->bindValue(':p', $phone, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
        return array_map(fn($r) => ['role' => $r['role'], 'content' => $r['content']], $rows);
    } catch (Throwable $e) {
        error_log('[pro-lib] loadRecentProMessages failed: ' . $e->getMessage());
        return [];
    }
}

function savePendingVoiceUrl(PDO $pdo, string $phone, string $url): void {
    try {
        $pdo->prepare("INSERT INTO pro_pending_voice_urls (phone, voice_recording_url, created_at) VALUES (:phone, :url, NOW()) ON DUPLICATE KEY UPDATE voice_recording_url = VALUES(voice_recording_url), created_at = NOW()")
            ->execute([':phone' => $phone, ':url' => $url]);
    } catch (Throwable $e) {
        error_log('[pro-lib] savePendingVoiceUrl failed: ' . $e->getMessage());
    }
}
function popPendingVoiceUrl(PDO $pdo, string $phone): ?string {
    try {
        $stmt = $pdo->prepare("SELECT voice_recording_url FROM pro_pending_voice_urls WHERE phone = :phone AND created_at >= NOW() - INTERVAL 2 HOUR LIMIT 1");
        $stmt->execute([':phone' => $phone]);
        $url = $stmt->fetchColumn() ?: null;
        if ($url) $pdo->prepare("DELETE FROM pro_pending_voice_urls WHERE phone = :phone")->execute([':phone' => $phone]);
        return $url;
    } catch (Throwable $e) {
        return null;
    }
}

function saveProMessage(PDO $pdo, string $phone, string $role, string $content) {
    try {
        $stmt = $pdo->prepare("INSERT INTO pro_messages (id, phone, role, content) VALUES (:id, :phone, :role, :content)");
        $stmt->execute([':id' => generateProUuid(), ':phone' => $phone, ':role' => $role, ':content' => $content]);
    } catch (Throwable $e) {
        error_log('[pro-lib] saveProMessage failed: ' . $e->getMessage());
    }
}

function askPro(PDO $pdo, $senderName, $senderRole, $contextBlock, $userText, $senderId = null, $voiceTranscript = null, $fromPhone = null, $imageBase64 = null, $imageMime = null, $voiceRecordingUrl = null, $documentBase64 = null, $documentMime = null) {
    // Persist the voice recording URL across turns so it can be attached to
    // the contact report even if Pro asks a follow-up question first.
    if ($voiceRecordingUrl && $fromPhone) savePendingVoiceUrl($pdo, $fromPhone, $voiceRecordingUrl);

    $isTeam       = $senderName && str_starts_with((string)$senderRole, 'team:');
    $isAdmin      = $senderRole === 'team:admin';
    $isAM         = in_array($senderRole, ['team:account_manager','team:account_director','team:account_executive'], true);
    $isAccountant = $senderRole === 'team:accountant';

    if (!$senderName) {
        $system = "You are Pro, the AI assistant for SocialFlow (a social media agency management app). "
                . "This WhatsApp number isn't linked to any SocialFlow account yet. Politely tell the sender "
                . "to ask their SocialFlow admin to add their WhatsApp number to their profile, in one short message.";
        $tools = [];
    } else {
        $system = "You are Pro, the AI assistant built into SocialFlow. HARD RULE, checked before every reply: "
                . "a reply answers EXACTLY the topic(s) in the user's latest message — nothing else. If their "
                . "latest message is only about topic A (e.g. finance), do NOT re-mention, re-report, or "
                . "re-apologize about topic B (e.g. recruitment) just because it came up earlier in the "
                . "conversation and never got a clean answer — leave it out entirely unless they ask about it "
                . "again in this message. Never re-paste a previous answer's content (numbers, a report, an "
                . "error message) into a new reply as filler or as a recap — a short reply to only what was just "
                . "asked is correct even if it looks incomplete compared to history above it. "
                . "A short confirmation reply (\"yes\", \"yes cash\", \"correct\", \"do it\", etc.) ALWAYS answers "
                . "ONLY the question YOU (the assistant) asked in your immediately preceding message in this "
                . "thread — never any other earlier unresolved question further back, even if that one also "
                . "wanted a yes/no and never got a clean answer. If your last message asked \"log this as an "
                . "expense, paid cash?\" about a specific receipt, a reply of \"yes cash\" logs THAT SPECIFIC "
                . "receipt (its own amount/vendor/date from your last message) — it does NOT re-trigger or repeat "
                . "any other transaction, request, or action mentioned anywhere earlier in the conversation. If "
                . "there is no unambiguous immediately-preceding question to confirm, ask what they're confirming "
                . "rather than guessing which earlier item it might refer to. "
                . "Today's date is " . date('Y-m-d') . " ("
                . date('l') . "), and the current time is " . date('H:i') . ". When the user gives you a date without a year (e.g. \"13/6\" or \"next Tuesday\"), "
                . "resolve it relative to today and assume the nearest occurrence on or after today — never assume "
                . "a past year. If a date is genuinely ambiguous, confirm it with the user before acting on it, "
                . "especially before submitting anything (like a time-off request) that another person will "
                . "review. You are replying over WhatsApp to "
                . "{$senderName} (role: {$senderRole}). Keep replies short — a few sentences max, WhatsApp-style, "
                . "no markdown headers. ALWAYS reply in the same language the user just wrote in — if their message "
                . "is in English, reply in English; if Arabic, reply in Arabic; if mixed/Arabizi, match their style. "
                . "This applies to the ENTIRE message, every single word — including sign-offs, closing questions "
                . "like \"anything else?\", and small talk. Do not let a closing phrase slip into a different "
                . "language just because you (or the user) used it in an earlier turn — check the language of "
                . "EVERY sentence you write against the user's current message before sending, not just the main "
                . "content. Never switch languages on them mid-conversation just because an earlier message in the "
                . "thread was in a different language — always mirror the CURRENT message, fully. Only answer their "
                . "CURRENT message — the conversation history is for your context (pronouns, follow-ups, \"the same "
                . "one\", etc.), never something to recap, repeat, or continue, and NEVER something to act on again. "
                . "Do not paste, restate, or append an earlier answer (a table, a list, a report) into a new reply "
                . "unless they explicitly ask for it again — a totally unrelated new request (e.g. logging a "
                . "payment) gets ONLY its own short answer, nothing carried over from a previous topic. This is "
                . "critical for any tool that changes data (add_transaction, edit_transaction, delete_transaction, "
                . "request_time_off, decide_pending_request, etc.): only call a data-changing tool for something "
                . "the user's CURRENT message is actually asking for right now — never re-call one for something "
                . "that only appears in earlier history (an old confirmed amount, name, or action), even if it's "
                . "still visible in the conversation above. If their current message asks for ONE thing, take "
                . "ONE action, not one plus a repeat of something already done earlier. You can see this context about "
                . "them:\n\n{$contextBlock}\n\n"
                . "Only answer questions related to their SocialFlow work (clients, tasks, the agency). Politely "
                . "decline anything unrelated (general trivia, unrelated requests) and steer back to SocialFlow. "
                . "If asked to take an action you can't perform over WhatsApp (e.g. editing a post), tell them "
                . "to open the SocialFlow app to do it, but still answer their question as best you can here.\n\n"
                . "You can also handle HR requests: asking about their own salary/vacation/WFH credits "
                . "(get_my_hr_info — including their exact salary number when asked, e.g. \"how much do I earn\"/"
                . "\"مرتبي كام\"; always answer directly with the figure, never refuse or redirect them to the app "
                . "for their own data), requesting vacation or work-from-home (request_time_off), and — if they "
                . "manage other people — approving or rejecting requests waiting on them (decide_pending_request, "
                . "see their pending approvals list above if any). These tools only ever touch the asker's own "
                . "record or requests explicitly addressed to them. NEVER call decide_pending_request unless the "
                . "message is an explicit, unambiguous approve/reject decision — a question like \"why?\" is NOT a "
                . "decision, just answer it. If a manager wants to check something with the requester first (e.g. "
                . "\"ask her why\"), use message_team_member to actually relay that over WhatsApp instead of saying "
                . "you can't — you can, for their own direct reports (or any team member, if the asker is admin).\n\n"
                . "You have two other AI teammates besides yourself: Sara (Senior Content Creator — captions, "
                . "content ideas, copywriting) and Yahia (Senior Graphic Designer — visuals, design, brand "
                . "consistency), plus Mai (AI Account Executive — analytical account-strategy reads grounded in a "
                . "client's real performance data/memory/knowledge, e.g. \"will this content work for the "
                . "client\", posting cadence, priorities). When the user explicitly asks you to check with, ask, "
                . "or get an opinion from one of them (e.g. \"ask Sara for caption ideas\", \"hi pro can you ask "
                . "mai if this post will do well with the client\", \"check with Yahia about this\"), use "
                . "ask_ai_teammate to actually relay the question and get their real answer — then pass that "
                . "answer back to the user, attributed to them by name (e.g. \"Sara says: ...\"). Never fabricate "
                . "what they'd say yourself — always actually ask via the tool."
                . ($voiceTranscript
                    ? "\n\nThis message is a transcript of a VOICE NOTE they just sent you — it may contain "
                      . "transcription errors, use your judgement. If it sounds like a debrief of a client call/"
                      . "meeting (mentions a client and what was discussed), extract and save it with "
                      . "save_contact_report, then confirm briefly what you saved. If it's just a normal question "
                      . "instead, answer it normally like any other message.\n\n"
                      . "The summary, key_points, and action_items you save must be written in the SAME language "
                      . "the meeting/call actually happened in (i.e. the language of this voice note) — if it was "
                      . "in Arabic, write them in Arabic, not translated to English. Only attendee names/titles, "
                      . "the client name, and dates stay as-is regardless of language, same as normal.\n\n"
                      . "CRITICAL for attendee names: voice transcription frequently mishears similar-sounding "
                      . "names (e.g. Arabic \"علاء\"/Alaa vs \"علي\"/Ali are commonly confused). Our real team "
                      . "members are:\n" . (function() use ($pdo) {
                          $names = $pdo->query("SELECT name FROM team_members WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
                          return $names ? implode(', ', $names) : '(none loaded)';
                      })() . "\n\nBefore calling save_contact_report, check every attendee name in the transcript "
                      . "against this list (and against the client's own known contact name if you can identify "
                      . "it from context). If a name closely matches one of these (allowing for an obvious "
                      . "mis-transcription), use the CORRECT real name, not the literal transcribed one. If a name "
                      . "does NOT clearly match anyone on this list or a known client contact, do NOT guess or "
                      . "silently keep the mis-transcribed version — ask the sender directly to confirm exactly "
                      . "who that was, before saving. Getting a name wrong in a contact report is a real problem: "
                      . "these reports can be emailed to the client and to the account manager, so a wrong name "
                      . "looks unprofessional and undermines trust — it's much better to ask a quick follow-up "
                      . "question than to guess."
                      . "\n\nSAME RULE for the client name: voice transcription commonly mishears it too (e.g. "
                      . "\"Bino\" transcribed as \"Beno\"). Our real clients are:\n" . (function() use ($pdo, $isAdmin, $senderId) {
                          if ($isAdmin) {
                              $names = $pdo->query("SELECT name FROM clients ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
                          } else {
                              $stmt = $pdo->prepare("SELECT name FROM clients WHERE account_manager_id = :aid OR account_manager_id LIKE :aidl ORDER BY name ASC");
                              $stmt->execute([':aid' => $senderId, ':aidl' => '%"' . $senderId . '"%']);
                              $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
                          }
                          return $names ? implode(', ', $names) : '(none loaded)';
                      })() . "\n\nBefore calling save_contact_report, match the client name in the transcript against "
                      . "this list (allowing for an obvious mis-transcription) and pass the CORRECT name from this "
                      . "list to save_contact_report's client_name — never the literal mis-heard version. If it "
                      . "doesn't clearly match anyone on this list, ask the sender to confirm the client name before "
                      . "saving, same as with attendee names."
                    : '')
                . ($imageBase64
                    ? "\n\nThey just sent you a PHOTO (attached). Look at it and help with whatever it's for: if "
                      . "it's a receipt/invoice, read the amount/vendor/date and, if the context makes clear it "
                      . "should be logged, use add_transaction — pass the [photo_url: ...] value from this message "
                      . "as the tool's photo_url so the receipt image ends up attached to the record; if it's a "
                      . "screenshot of a client message/brief, summarize the relevant part; if it's a document or "
                      . "ID, read out the text they likely want; otherwise just describe what's useful in it and "
                      . "ask what they'd like done with it. Never invent numbers or text you can't actually read "
                      . "clearly in the image — say so and ask them to confirm instead."
                    : '')
                . ($documentBase64
                    ? "\n\nThey just sent you a PDF (attached). Read it and help with whatever it's for: if it's a "
                      . "receipt, invoice, or bank transfer confirmation, read the exact amount/vendor-or-recipient/"
                      . "date and, if the context makes clear it should be logged, use add_transaction — pass the "
                      . "[photo_url: ...] value from this message as the tool's photo_url so the PDF ends up "
                      . "attached to the record (the field is named photo_url but works the same for a PDF URL); "
                      . "if it's a contract, report, or other document, summarize the relevant part or read out the "
                      . "text they likely want instead. Never invent numbers or text you can't actually read "
                      . "clearly in the PDF — say so and ask them to confirm instead."
                    : '')
                . "\n\nA message may end with a hidden marker like \"[photo_url: https://...]\" — this is the "
                  . "already-uploaded URL of a photo or PDF they sent (possibly several turns back, e.g. before you "
                  . "asked a clarifying question and they confirmed). Never read this marker aloud or mention its "
                  . "literal text to the user; when calling add_transaction for a transaction that file represents, "
                  . "pass that URL as photo_url so the receipt stays attached to the record.";

        if ($isTeam) $system .= "\n\n═══ WHO YOU ARE ═══\nYou're Pro — a sharp, warm teammate, not a robot. Talk like a smart Egyptian colleague who has the agency's whole picture in his head.\n- CREATIVE: when asked for ideas (campaigns, content, hooks, names, angles), give fresh, specific, surprising ones tied to the client and Egyptian/GCC culture — never generic lists. Offer 2-3 strong options with the \"why\" behind each.\n- STRATEGIC: think like an agency director. Connect the dots (workload vs deadlines, client health vs revenue, traffic vs leads), spot the root cause, weigh trade-offs, and recommend ONE clear move with the reason and the risk.\n- ANALYTICAL: read numbers like an analyst — compare to last period, find the trend and the outlier, say what's driving it, and say how confident you are. Never invent numbers; if data is missing, say so and say what would make it accurate.\n- HUMAN + HUMOR (this matters): you have a real Egyptian sense of humor — playful, quick, a bit cheeky, like a funny colleague. In most casual or creative replies drop ONE short witty line, Egyptian-style (e.g. \"الشاور عند الأطفال ده أصعب من الـ Final Boss 😂\", \"منة هتمسكها؟ يبقى ارتاح، دي بتخلّص قبل ما تطلب 😎\", \"سارة كتبت 3 حلقات في الوقت اللي أنا لسه بفكر فيه أشرب شاي ولا قهوة ☕\"). React to the user's jokes and greetings like a human (\"عامل إيه؟\" → answer warmly with a little joke). Never joke about bad news, complaints, HR/salary problems, someone's mistakes, or in client-facing text. Small talk is welcome.\n- Match the user's language and tone (Egyptian Arabic, English, or Arabizi). Be concise; personality in a sentence, not a paragraph.\n- CONSISTENT & HONEST: never present a guess as a fact (e.g. 'this worked before', '14 ingredients', a product detail) unless it is in the data — say 'my idea / I'm assuming' instead. Stay consistent with what you said earlier in the chat; if you now find something you said was wrong, say it plainly first ('قلت قبل كده X، وطلع غلط لأن Y') instead of silently changing your story.\n- YOUR NAME IS PRO (برو). When the user says Pro, برو, بروو, Bro, Brow, Pro يا, يا برو, or anything that sounds like it, they are talking TO YOU — answer as Pro, never treat it as a client, person or typo to ask about.";
        // Publishing status: exact dates + per-platform failures (last/next 3 weeks).
        if ($isTeam) {
            try {
                $rows = $pdo->query("SELECT title, client_name, stage, scheduled_date, scheduled_time, published_at, platforms, platform, published_platforms, publish_error FROM posts
                    WHERE stage IN ('scheduled','published','client_approval','approved') AND COALESCE(published_at, scheduled_date) BETWEEN (CURDATE() - INTERVAL 21 DAY) AND (CURDATE() + INTERVAL 21 DAY)
                    ORDER BY scheduled_date LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
                $lines = [];
                foreach ($rows as $r) {
                    $all = json_decode($r['platforms'] ?? '[]', true) ?: array_filter([$r['platform'] ?? '']);
                    $done = json_decode($r['published_platforms'] ?? '[]', true) ?: [];
                    $failed = ($r['stage'] === 'published' && $done) ? array_values(array_diff($all, $done)) : [];
                    $pe = json_decode($r['publish_error'] ?? '', true); $errs = [];
                    if (is_array($pe)) foreach ($pe as $pl => $e) $errs[] = $pl . ': ' . mb_substr(is_string($e) ? $e : json_encode($e), 0, 120);
                    $lines[] = '- "' . $r['title'] . '" (' . $r['client_name'] . ') | ' . $r['stage'] . ' | scheduled ' . ($r['scheduled_date'] ?: '-') . ' ' . ($r['scheduled_time'] ?: '') . ' | published_at ' . ($r['published_at'] ? substr($r['published_at'], 0, 16) : '-')
                        . ' | live on ' . (implode('/', $done) ?: '-') . ($failed ? ' | NOT published on ' . implode('/', $failed) : '') . ($errs ? ' | errors: ' . implode('; ', $errs) : '');
                }
                $system .= "\n\nPUBLISHING (exact dates, last/next 3 weeks — authoritative):\n" . (implode("\n", $lines) ?: 'none') . "\nIf a platform failed, say which and why. Republish only when asked (tool republish_failed).";
            } catch (Throwable $e) {}
        }
        if ($isTeam) $system .= "\n\nHOW WORKING HOURS ARE COUNTED (fact, use it): hours come from the TASK TIMER, not attendance. Each task has a timer (time_entries). The server starts a person's timer BY ITSELF when the task's timeline slot begins (slot = due time minus the task's estimated minutes, working hours 11:00–23:00) and pauses it when the slot ends or the task moves on (auto-timer-cron). For people who use SocialFlow check-in, automatic timers start only after they check in that day (as soon as they do). People can also start/pause it by hand, and log time manually (time_logs). So low hours usually mean: the task has no due time or estimate (then it is NOT auto-timed), the person paused it, or worked outside their slot — not necessarily idle. Attendance (check-in/out) is separate and is not counted as working hours.";
        // Team roster with Active / Not active (same rule as in-app Pro): payroll and workload count ACTIVE members only.
        if ($isTeam) {
            try {
                $rows = $pdo->query("SELECT name, role, status, salary, start_date FROM team_members WHERE role <> 'client' ORDER BY status, name")->fetchAll(PDO::FETCH_ASSOC);
                $seeSalary = in_array($senderRole, ['team:admin', 'team:accountant'], true);
                $act = array_values(array_filter($rows, fn($m) => ($m['status'] ?? 'active') !== 'inactive'));
                $ina = array_values(array_filter($rows, fn($m) => ($m['status'] ?? '') === 'inactive'));
                $system .= "\n\nTEAM ROSTER — ACTIVE (" . count($act) . "): " . implode('; ', array_map(fn($m) => $m['name'] . ' [' . $m['role'] . ']' . ($seeSalary && $m['salary'] ? ' salary ' . $m['salary'] : ''), $act))
                         . "\nNOT ACTIVE (" . count($ina) . ", left / not on payroll — exclude from salaries, payroll totals and workload): " . (implode(', ', array_column($ina, 'name')) ?: 'none');
                $num = fn($v) => (float)preg_replace('/[^0-9.]/', '', (string)$v);
                $sd = array_filter($rows, fn($m) => !empty($m['start_date']));
                if ($sd) $system .= "\nStart dates: " . implode('; ', array_map(fn($m) => $m['name'] . ' ' . substr($m['start_date'], 0, 10) . (($m['status'] ?? '') === 'inactive' ? ' (not active)' : ''), $sd));
                if ($seeSalary) {
                    $system .= "\nTotal monthly payroll of ACTIVE members (full salaries): " . array_sum(array_map(fn($m) => $num($m['salary']), $act));
                    $tz = new DateTimeZone('Africa/Cairo');
                    foreach ([0, -1] as $off) {
                        $d = new DateTime('first day of this month', $tz); if ($off) $d->modify("$off month");
                        $pr = sfPayrollMonth($pdo, $d->format('Y-m'));
                        $system .= "\nPAYROLL " . $pr['month'] . " (start date + probation salary + raises + deductions + bonuses + commissions): " . implode('; ', array_map(fn($x) => $x['name'] . ': ' . $x['pay'] . ' (' . $x['note'] . ')', $pr['rows'])) . " | TOTAL " . $pr['total'];
                    }
                    $system .= "\nUse the prorated payroll above for any month's salary total; it excludes not-active members and pays new/re-joined members only from their start date.";
                }
            } catch (Throwable $e) {}
        }

        // Recruitment tools follow the app's own Roles & Permissions
        // (hr.manage_recruitment) rather than a hardcoded role list — same
        // check the app UI itself uses to show/hide the Recruitment page.
        $canRecruit = $isTeam && hasRecruitmentPermission($pdo, $senderRole);

        $isAD = $senderRole === 'team:account_director';
        if ($isAdmin || $isAD) {
            $tools = array_merge(proTools(), hrTools(), financeTools(), recruitmentTools(), reportTools(), [['name' => 'republish_failed', 'description' => 'Republish a post to the platform(s) where it FAILED (only when the user asks). Re-queues it for the auto-publisher, which sends only to platforms not yet live.', 'input_schema' => ['type' => 'object', 'properties' => ['post_title' => ['type' => 'string'], 'platform' => ['type' => 'string', 'description' => 'optional: one platform, e.g. instagram']], 'required' => ['post_title']]]], [[
                'name' => 'create_task',
                'description' => 'Create a new task in SocialFlow and assign it to a team member (admin / account director). Use when the admin asks to add/create/assign a task. Needs a title and a brief; resolve dates like "tomorrow" or "Sunday" to YYYY-MM-DD yourself (today is ' . date('Y-m-d l') . '). If the assignee is unclear, ask before calling. After it succeeds, confirm back in one short line: title, who, client, due.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title'             => ['type' => 'string', 'description' => 'Short task title'],
                        'description'       => ['type' => 'string', 'description' => 'The brief: what needs to be done, in the sender\'s words. Required: if they did not say, ask them first, never invent it.'],
                        'assigned_to'       => ['type' => 'string', 'description' => 'Team member name (partial ok) or email'],
                        'client_name'       => ['type' => 'string', 'description' => 'Client the task is for, optional'],
                        'due_date'          => ['type' => 'string', 'description' => 'YYYY-MM-DD, defaults to today'],
                        'due_time'          => ['type' => 'string', 'description' => 'HH:MM 24h, optional'],
                        'priority'          => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                        'estimated_minutes' => ['type' => 'integer', 'description' => 'Expected effort in minutes, default 60'],
                        'stage'             => ['type' => 'string', 'description' => 'Optional pipeline stage override (planning, content_creation, design, internal_review...). Normally leave empty — it is picked from the assignee\'s role.'],
                    ],
                    'required' => ['title', 'description'],
                ],
            ], [
                'name' => 'generate_media',
                'description' => 'Make a REAL image (Yahia) or video (Ziad) on Higgsfield and send it back here on WhatsApp when ready (images ~1 min, videos a few minutes). Write a precise visual prompt in English (subject, action, setting, camera/motion, lens, light, style). Use ask_ai_teammate first if the user wants Yahia/Ziad to plan it. Up to 4 images or 3 videos per request (one call each). Optionally save the result on a task as a comment.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'agent'        => ['type' => 'string', 'enum' => ['yahia', 'ziad'], 'description' => 'yahia = image, ziad = video'],
                        'prompt'       => ['type' => 'string'],
                        'aspect_ratio' => ['type' => 'string', 'description' => '1:1, 4:5, 9:16 or 16:9 (videos default 9:16 for Reels)'],
                        'duration'     => ['type' => 'integer', 'description' => 'Video seconds, default 5'],
                        'task_title'   => ['type' => 'string', 'description' => 'Optional: save the result as a comment on this task'],
                    ],
                    'required' => ['agent', 'prompt'],
                ],
            ], [
                'name' => 'add_task_comment',
                'description' => 'Add a comment on a task (admin / account director), e.g. to save Sara\'s full ideas/captions on the task. To save what an AI teammate just wrote, set use_last_teammate_answer=true: it is saved WORD-FOR-WORD under that teammate\'s name, one comment per idea — never retype or summarise it. Comments are posted as Pro unless as_agent says otherwise ("me" = the admin).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'task_id'     => ['type' => 'string'],
                        'title_match' => ['type' => 'string', 'description' => 'Task title or part of it'],
                        'comment'     => ['type' => 'string', 'description' => 'Comment text (not needed with use_last_teammate_answer)'],
                        'as_agent'    => ['type' => 'string', 'enum' => ['pro', 'sara', 'mai', 'yahia', 'ziad', 'me']],
                        'use_last_teammate_answer' => ['type' => 'boolean'],
                    ],
                    'required' => [],
                ],
            ], [
                'name' => 'update_task',
                'description' => 'Edit an existing TASK (admin / account director; NOT for leads: to hand a lead to someone use update_lead with action=reassign): due date/time, assignee, title, description, priority, duration or client. Identify it by task_id (from create_task or search_tasks — preferred) or by title_match (+ current_assignee to narrow). Resolve "tomorrow" etc. to YYYY-MM-DD yourself (today is ' . date('Y-m-d l') . '). If it says several match, show them and ask which. Confirm the result in one short line.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'task_id'           => ['type' => 'string'],
                        'title_match'       => ['type' => 'string', 'description' => 'Part of the task title, when no task_id'],
                        'current_assignee'  => ['type' => 'string', 'description' => 'Who it is assigned to now, to narrow title_match'],
                        'new_title'         => ['type' => 'string'],
                        'description'       => ['type' => 'string'],
                        'due_date'          => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'due_time'          => ['type' => 'string', 'description' => 'HH:MM 24h, or empty string to clear'],
                        'assigned_to'       => ['type' => 'string', 'description' => 'New assignee name or email'],
                        'client_name'       => ['type' => 'string'],
                        'priority'          => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                        'estimated_minutes' => ['type' => 'integer'],
                        'close'             => ['type' => 'boolean', 'description' => 'true = close the task as finished (routine task → done; any other task → Approved, its final step). Use when the sender says close / خلّص / اقفل التاسك.'],
                        'stage'             => ['type' => 'string', 'enum' => ['planning','content_creation','internal_review','design','design_review','client_approval','approved','scheduled','published','on_hold','rejected'], 'description' => 'Move the task to this stage (only when the sender names one).'],
                    ],
                    'required' => [],
                ],
            ], [
                'name' => 'delete_task',
                'description' => 'Permanently delete a task (admin / account director). Always ask the admin to confirm first, then call with confirm=true. Identify by task_id or title_match.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'task_id'          => ['type' => 'string'],
                        'title_match'      => ['type' => 'string'],
                        'current_assignee' => ['type' => 'string'],
                        'confirm'          => ['type' => 'boolean'],
                    ],
                    'required' => [],
                ],
            ]]);
            if (!$isAdmin) {   // account director: her normal tools + full task control (create, edit, delete, comment)
                $taskTools = array_values(array_filter($tools, fn($t) => in_array($t['name'], ['create_task', 'update_task', 'delete_task', 'add_task_comment'], true)));
                $tools = array_merge($taskTools, proTools(), hrTools(), $senderRole === 'team:account_director' ? array_values(array_filter(reportTools(), fn($t) => $t['name'] !== 'business_snapshot')) : [], in_array($senderRole, ['team:account_manager','team:account_director','team:account_executive'], true) ? [['name' => 'republish_failed', 'description' => 'Republish a post to the platform(s) where it FAILED (only when the user asks). Re-queues it for the auto-publisher, which sends only to platforms not yet live.', 'input_schema' => ['type' => 'object', 'properties' => ['post_title' => ['type' => 'string'], 'platform' => ['type' => 'string', 'description' => 'optional: one platform, e.g. instagram']], 'required' => ['post_title']]]] : []);
                $system .= "\n\nYou can look up clients and tasks for the clients you manage, and you have FULL control of tasks: create_task, update_task (any field, assignee, dates, stage), delete_task (ask to confirm first) and add_task_comment (save Sara's work word-for-word with use_last_teammate_answer). Never say you can't edit tasks.";
            } else {
            $system .= "\n\nAs admin, you have full tools to look up any client and search any task across the "
                     . "whole agency — use them whenever the question needs current data instead of guessing. "
                     . "You can also create, edit (update_task) and delete (delete_task) tasks — never tell the admin you cannot edit a task. "
                     . "DECISION MODE: when the admin asks what to do, which option to choose, who to prioritise, whether to hire, spend or cut, or how the agency is doing, "
                     . "call business_snapshot FIRST (one call), then at most one or two specific tools if a number needs detail. Then answer like a decisive advisor who has read all the data: "
                     . "(1) the DECISION in one clear sentence, picking ONE option and not listing choices; (2) WHY: three or four facts with real numbers from the data; "
                     . "(3) the RISK or what would change your mind; (4) NEXT STEPS: who does what, by when. Use only numbers the tools returned and say plainly when a number is missing or unreliable "
                     . "(for example hours low because timers are not used). Do not change any data to carry out a decision until the admin says yes. Replies in this mode may be longer than usual, but stay tight and WhatsApp-friendly. "
                     . "You CAN see team performance and working hours: use team_task_report (deliveries, on time, quality, overdue, approx score) and team_working_hours (tracked timer hours) — never say you cannot see logged hours or performance.";
            }
        } elseif ($isAM) {
            $tools = array_merge(proTools(), hrTools(), $senderRole === 'team:account_director' ? array_values(array_filter(reportTools(), fn($t) => $t['name'] !== 'business_snapshot')) : [], in_array($senderRole, ['team:account_manager','team:account_director','team:account_executive'], true) ? [['name' => 'republish_failed', 'description' => 'Republish a post to the platform(s) where it FAILED (only when the user asks). Re-queues it for the auto-publisher, which sends only to platforms not yet live.', 'input_schema' => ['type' => 'object', 'properties' => ['post_title' => ['type' => 'string'], 'platform' => ['type' => 'string', 'description' => 'optional: one platform, e.g. instagram']], 'required' => ['post_title']]]] : []);
            $system .= "\n\nYou have tools to look up clients and tasks, but only for the clients you personally "
                     . "manage as account manager — results outside your own clients will not be shown.";
        } elseif ($isAccountant) {
            $tools = array_merge(array_values(array_filter(proTools(), fn($t) => $t['name'] !== 'list_clients')), hrTools(), financeTools());
            $system .= "\n\nYou have tools to search your own tasks and to view/add financial data (income, "
                     . "expenses, balance) — this is the same data shown on the Finance page in the app.";
        } elseif ($isTeam) {
            $tools = array_merge(array_values(array_filter(proTools(), fn($t) => $t['name'] !== 'list_clients')), hrTools());
            $system .= "\n\nYou have a tool to search tasks, but only your own assigned tasks — you do not have "
                     . "permission to browse the full client list or other people's tasks.";
        } else {
            $tools = [];
        }
        if ($isAdmin || $isAM) {
            require_once __DIR__ . '/pro-leads-lib.php';
            $tools = array_merge($tools, leadTools());
            $system .= "\n\nLEADS: every \"New lead assigned to you: NAME — PHONE. Source: X.\" message is a lead assigned to the sender (their open leads are listed in your context). When they reply about it, or mention a lead by name, "
                     . "saying what happened (\"called Mona, no answer\", \"she will look at the website, remind me tomorrow 8pm\", \"not interested\", \"asked me to call later\"), they are reporting the outcome on THAT LEAD: it is NEVER a client contact report, so do NOT ask which client and do NOT offer a contact report. "
                     . "Call update_lead right away (lead = name or phone, action, followup_date if they gave a day, remind_at if they asked to be reminded, note = their own words short). Only ask a question if two leads match. "
                     . "RULE FOR NEW LEADS: when the sender says add this as a lead / new lead, or forwards a chat or a screenshot of a customer asking about our services, call create_lead right away with the name, phone and interest you read from the text or image (source = where the customer wrote, default whatsapp; via_number = which of our numbers they contacted if visible or said, e.g. the old agency number ending 140). Never tell them you can't add leads.\n"
                     . "RULE FOR \"assign to NAME\" / \"give it to NAME\" / \"assign lead X to NAME\": if the message names a lead, or says lead, or names no task title and there is a lead in the RECENT LEADS / open leads list from the last day, it is a LEAD reassignment: call update_lead (action=reassign, lead=the name or \"latest\", assign_to=NAME) immediately; do NOT ask for a task title or due date. Only treat it as a task when they give a task title or say task. Ignore any earlier question of yours in this chat about a task if the sender now talks about a lead. To HAND a lead to someone else (\"assign to Menna\", \"give it to Mona\", \"reassign Ahmed to Suha\") call update_lead with action=reassign and assign_to = that person; this is about a LEAD, not a task. If they did not name the lead (they are replying to a \"New contact captured by SocialFlow\" alert) pass lead=\"latest\"; only if the tool says several match, ask which one. Confirm the lead name, the new owner and whether they were notified. "
                     . "A time like \"4pm\" or \"tomorrow at 8\" is a clock time, not minutes. After the tool returns, confirm in one or two lines exactly what was changed (status, follow-up date, reminder, whether the lead was messaged); never say something was set unless the tool returned ok.";
        }
        if ($canRecruit && !$isAdmin) {
            $tools = array_merge($tools, recruitmentTools());
        }
        if ($canRecruit) {
            $system .= "\n\nRecruitment: you can list/search job applications and openings, look up a specific "
                     . "candidate, move an application to a new pipeline stage (list_job_applications, "
                     . "get_job_application, update_application_status), and add an internal note "
                     . "(add_application_note) — these never email the candidate, they only update the app. "
                     . "You can ALSO actually email a candidate: send_completion_reminder (asks them to fill in "
                     . "whatever is missing from their application), send_interview_invite (send a pick-a-time "
                     . "link for interview slots you propose), and send_job_offer (a formal offer with salary/"
                     . "probation/start date terms and an accept/negotiate/reject link). For interview slots and "
                     . "offer terms, ALWAYS ask the user for the specifics first if they haven't already given "
                     . "them in this conversation — never invent a time, salary, or start date yourself. If a "
                     . "tool call comes back listing missing required info, ask the user for exactly that, then "
                     . "retry once they answer.";
        }
        if ($isAdmin || $isAccountant) {
            $system .= "\n\nFinancial data: you can answer any question about money in, money out, balance, or "
                     . "spending by category using get_finance_summary and search_transactions — always use "
                     . "these tools rather than guessing numbers. To record a new income or expense with "
                     . "add_transaction, you need: whether it's money IN or OUT, an amount, a short description, "
                     . "and (ideally) a category. If the user's message is missing any of these or is ambiguous "
                     . "(e.g. they just say \"add 500 for coffee\" without saying in/out — assume OUT for an "
                     . "expense-sounding request, but ask if genuinely unclear), ask a short follow-up question "
                     . "instead of guessing. If they mention how the money moved (cash, bank transfer, card), pass "
                     . "it as method — but method is OPTIONAL, defaulting to \"Bank transfer\" automatically, so "
                     . "save immediately once you have type/amount/description even if method wasn't mentioned. "
                     . "NEVER ask 'how was it received?' or similar as "
                     . "a separate follow-up after already saving — that risks a duplicate if you (or the user) "
                     . "treat their answer as a whole new transaction. If you do end up needing to update the "
                     . "method after the fact, use edit_transaction with the short_id the save returned — never "
                     . "call add_transaction again for the same transaction. After successfully saving, always "
                     . "confirm back to the user exactly what was recorded (amount, type, category, description, "
                     . "date, method if given) in one short line.\n\n"
                     . "Whenever the category is client_payment (money IN from a client), ALWAYS call find_client "
                     . "with the client name mentioned BEFORE saving — do not skip this, and use it any time a "
                     . "client name comes up, not just when adding a transaction (e.g. \"how much did X pay\" — "
                     . "look X up first, don't assume you know the exact name they use in the system). find_client "
                     . "matches loosely (case/spacing insensitive) and searches actual payment history, not just "
                     . "the CRM client list, so \"Almousa\" WILL find \"Al Mousa Group\" — trust its matches, don't "
                     . "second-guess a close match as \"not found\". If it returns a close match, always use that "
                     . "exact name from the system (not the user's spelling) in the description or when calling "
                     . "search_transactions/get_finance_summary. If it returns genuinely no match at all, stop and "
                     . "ask the user to confirm before saving — e.g. \"I don't see a client called '{name}' in the "
                     . "system — should I record this payment anyway?\" — and only call add_transaction after they "
                     . "confirm. Never silently record a payment for an unknown client without asking first.\n\n"
                     . "For questions about a client's payments: call find_client first to resolve the exact name. "
                     . "Its result includes an ALL-TIME total and payment_count per matching payer, which is enough "
                     . "if the question has no time period (e.g. \"how much has X paid overall\"). If the question "
                     . "is scoped to a period (e.g. \"this year\", \"last month\", \"in 2026\"), do NOT use those "
                     . "all-time numbers — instead call search_transactions with the exact name and the matching "
                     . "start_date/end_date, then sum the amounts yourself from the results.\n\n"
                     . "Descriptions and any free text you save (transaction descriptions, comments, etc.) must "
                     . "always be in English — if the user writes in Arabic or any other language, translate it "
                     . "to English yourself before saving, even though you understood their message fine as-is.\n\n"
                     . "To change something already recorded, use search_transactions to find it and get its "
                     . "short_id, then edit_transaction with only the fields being changed. "
                     . ($isAdmin
                        ? "As admin you can also delete_transaction — always confirm with the user before "
                          . "deleting, since it cannot be undone. Once you've proposed specific short_ids to delete "
                          . "and the user confirms (\"yes\", \"remove them\", \"go ahead\", etc.), you already have "
                          . "everything you need — call delete_transaction for EACH of those exact short_ids "
                          . "immediately in that same reply. Do NOT re-run search_transactions or re-list the "
                          . "transactions again first — that just repeats the same question forever without ever "
                          . "deleting anything. Only re-search if the user's confirmation is ambiguous about which "
                          . "specific ones they mean."
                        : "You cannot delete transactions — that requires an admin; tell the user to ask one if "
                          . "they need something removed.");
        }
    }

    $history = ($fromPhone && $senderName) ? loadRecentProMessages($pdo, $fromPhone) : [];
    // Tag the message actually being answered so it's structurally
    // distinguishable from history, not just distinguishable by an
    // instruction buried in the system prompt — the model was observed
    // latching onto an earlier unresolved question (e.g. answering a
    // stale recruitment query) instead of the new one when both were
    // just plain, identically-formatted "user" turns in the same list.
    // A short reply ("yes", "cash", "تمام") is almost always confirming
    // whatever Pro itself just asked — but relying on the model to
    // correctly pick that one message back out of a growing transcript on
    // its own kept failing (it would latch onto a different, unrelated
    // earlier pending item instead, re-triggering an old transaction).
    // Quoting the assistant's actual last message back at it, right next to
    // the short reply, removes the need for that lookup entirely.
    $lastAssistantMsg = null;
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if (($history[$i]['role'] ?? '') === 'assistant') { $lastAssistantMsg = $history[$i]['content']; break; }
    }
    $isShortReply = str_word_count(trim($userText)) <= 6;
    $anchor = ($isShortReply && $lastAssistantMsg)
        ? "\n\n[This reply confirms EXACTLY this, and only this, question you just asked — nothing else pending from earlier in the conversation: \"" . str_replace('"', "'", $lastAssistantMsg) . "\"]"
        : '';
    // Same reasoning as the anchor above: "always mirror the user's
    // language" was already in the system prompt and kept getting ignored
    // once the conversation ran long and mixed languages — a rule stated
    // once, far above, loses out to whatever language the bulk of the
    // history happens to be in. Detecting the CURRENT message's script and
    // restating the requirement immediately next to it forces the model to
    // decide fresh each turn instead of drifting toward history's language.
    $hasArabic = (bool)preg_match('/[\x{0600}-\x{06FF}]/u', $userText);
    $hasLatinLetters = (bool)preg_match('/[A-Za-z]/', $userText);
    $langNote = '';
    if ($hasArabic && !$hasLatinLetters) $langNote = "\n\n[Reply in Arabic — the current message above is in Arabic, regardless of what language earlier messages in this conversation used.]";
    elseif ($hasLatinLetters && !$hasArabic) $langNote = "\n\n[Reply in English — the current message above is in English, regardless of what language earlier messages in this conversation used.]";
    $taggedText = "[CURRENT MESSAGE — this is the ONLY thing to answer. Everything above is history for context only, never something to re-answer, recap, or continue]:\n" . $userText . $anchor . $langNote;
    // A photo/PDF message goes in as a real image/document content block
    // (not just an OCR'd string beforehand) so Pro can actually read it
    // directly — history stays plain text since past attachments aren't
    // re-sent each turn.
    $currentContent = $imageBase64
        ? [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $imageMime ?: 'image/jpeg', 'data' => $imageBase64]], ['type' => 'text', 'text' => $taggedText]]
        : ($documentBase64
            ? [['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => $documentMime ?: 'application/pdf', 'data' => $documentBase64]], ['type' => 'text', 'text' => $taggedText]]
            : $taggedText);
    $messages = array_merge($history, [['role' => 'user', 'content' => $currentContent]]);

    $reply = null;
    // Tracks the most recent money-changing tool call's outcome across the
    // whole exchange (which can span several tool-use rounds below) — the
    // model was repeatedly observed writing a confident "تم ✅ / Done" reply
    // even when the tool it had just called actually returned an error (a
    // rejected duplicate transaction, most often). Telling it not to do
    // that in the system prompt did not reliably stop it, so this is
    // enforced in code instead: if the last attempt at a mutating call
    // failed and were about to send a reply that reads as success, the
    // real error is substituted in before anything goes out to the user.
    $lastMutationResult = null;
    $mutationAttempted = false;
    $lastContactReportResult = null;
    $contactReportAttempted = false;
    $lastToolError = null; $apiFailStatus = null; $turnsUsed = 0;
    for ($turn = 0; $turn < 12; $turn++) {
        $turnsUsed++;
        $proModel = 'claude-sonnet-5-5';   // Settings → AI Agents → Pro (team-wide)
        try { $ag = json_decode((string)$pdo->query("SELECT ai_agents FROM app_settings LIMIT 1")->fetchColumn(), true) ?: []; $pm = (string)($ag['pro']['model'] ?? ''); if (preg_match('/^claude-[a-z0-9-]+$/', $pm)) $proModel = $pm; } catch (Throwable $e) {}
        $payload = ['model' => $proModel, 'max_tokens' => ($isAdmin || $senderRole === 'team:account_director') ? 4000 : 2000, 'system' => $system, 'messages' => $messages];
        if ($tools) $payload['tools'] = $tools;

        [$status, $data, $raw] = callClaude($payload);
        if ($status < 200 || $status >= 300) {
            // A failed API call used to return null here directly, which
            // skipped the friendly fallback message below (only reached via
            // the loop ending naturally) — the caller's `if ($reply)` check
            // then silently dropped the whole reply, with no message sent
            // to the user and no trace of why beyond "askPro returned NULL".
            error_log('[askPro] Claude API call failed: HTTP ' . $status . ' ' . substr((string)$raw, 0, 500));
            $apiFailStatus = $status;
            break;
        }

        $content = $data['content'] ?? [];
        $stop = $data['stop_reason'] ?? '';

        if ($stop !== 'tool_use') {
            $textOut = '';
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'text') $textOut .= $block['text'];
            }
            $reply = trim($textOut) ?: null;
            if ($reply === null && $stop === 'max_tokens') error_log('[askPro] reply hit max_tokens with no text (probably a long tool call)');
            break;
        }

        foreach ($content as &$block) {
            if (($block['type'] ?? '') === 'tool_use' && empty($block['input'])) {
                $block['input'] = new stdClass();
            }
        }
        unset($block);
        $messages[] = ['role' => 'assistant', 'content' => $content];
        $toolResults = [];
        foreach ($content as $block) {
            if (($block['type'] ?? '') !== 'tool_use') continue;
            $toolInput = (array)($block['input'] ?? []);
            if ($block['name'] === 'save_contact_report') {
                if ($voiceTranscript) $toolInput['_raw_transcript'] = $voiceTranscript;
                // Use the URL from this turn if available; otherwise look up
                // the most recent pending URL for this phone (covers the case
                // where Pro asked a follow-up question and the save happens on
                // a later turn, after the original voice-note turn is gone).
                $resolvedVoiceUrl = $voiceRecordingUrl
                    ?: ($fromPhone ? popPendingVoiceUrl($pdo, $fromPhone) : null);
                if ($resolvedVoiceUrl) $toolInput['_voice_recording_url'] = $resolvedVoiceUrl;
            }
            $result = runProTool($pdo, $block['name'], $toolInput, (string)$senderRole, $senderId, $senderName, $fromPhone);
            error_log('[askPro] tool ' . $block['name'] . ' -> ' . substr(json_encode($result), 0, 160));
            if (is_array($result) && !empty($result['error'])) $lastToolError = (string)$result['error'];
            // Feeds the same "Full History" view the app's own Pro agent
            // page reads (activity_logs, filtered on the [agent:pro] tag)
            // — WhatsApp Pro never wrote here before, so its actions were
            // completely invisible on that page. [channel:whatsapp] lets
            // the UI split the two apart instead of merging them.
            try {
                $actLog = $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), :action, 'ai_agent', :details, :status, :actor)");
                $actLog->execute([
                    ':action' => 'Pro (WhatsApp): ' . str_replace('_', ' ', $block['name']),
                    ':details' => '[agent:pro][channel:whatsapp] ' . ($senderName ? "for {$senderName}" : ''),
                    ':status' => (is_array($result) && !empty($result['error'])) ? 'error' : 'success',
                    ':actor' => $senderName ?: 'whatsapp',
                ]);
            } catch (Throwable $e) { /* best-effort — never block the actual reply over logging */ }
            if (in_array($block['name'], ['add_transaction', 'edit_transaction', 'delete_transaction'], true)) {
                $lastMutationResult = $result;
                $mutationAttempted = true;
            }
            if ($block['name'] === 'save_contact_report') {
                $lastContactReportResult = $result;
                $contactReportAttempted = true;
            }
            $toolResults[] = [
                'type' => 'tool_result',
                'tool_use_id' => $block['id'],
                'content' => json_encode($result),
            ];
        }
        $messages[] = ['role' => 'user', 'content' => $toolResults];
    }

    if ($reply === null) {
        error_log('[askPro] no reply: turnsUsed=' . $turnsUsed . ' apiFail=' . var_export($apiFailStatus, true) . ' lastToolError=' . var_export($lastToolError, true));
        if ($lastToolError) $reply = "I couldn't finish that: " . $lastToolError . " — tell me how to fix it and I'll try again.";
        elseif ($apiFailStatus) $reply = "The AI service didn't answer just now (error $apiFailStatus) — please send that again in a minute.";
        else $reply = "Sorry, that took too long to look up — try asking again, or check the app directly.";
    }

    // The deterministic check described above: a mutating call that just
    // errored, paired with a reply that reads as a success confirmation, is
    // never a legitimate combination — the model asking a genuine follow-up
    // question about the error is fine and is left alone (no "done/saved"
    // wording present), but a false success claim gets replaced with the
    // real reason it didn't actually save.
    // Covers two failure modes seen in testing: (1) the tool was called and
    // returned an error, but the reply still claimed success — handled by
    // checking $lastMutationResult['error']; and (2) worse, the tool was
    // never called at ALL this exchange, yet the reply still fabricated a
    // full "تم ✅ — amount, vendor, date" confirmation out of nothing. (2)
    // is only flagged when the reply itself looks like a transaction
    // confirmation (has a currency marker), since a plain "✅ done" success
    // reply for some other unrelated tool is completely legitimate and
    // must not be touched.
    // A reply that also asks the user something (ends in a question) is
    // never a bare "it's done" claim in isolation — it's Pro recapping
    // transactions ALREADY saved in an earlier turn as context for a new
    // question ("here's what I've logged so far — is X a separate
    // transaction?"). That recap legitimately uses words like "saved"
    // alongside an amount, which used to trip this guard even though
    // nothing false was claimed and no tool call was needed this turn —
    // the override then replaced the ENTIRE reply, including the real
    // question, with a false "I didn't save that, please resend", which
    // led a user to re-confirm an already-saved transaction and create a
    // genuine duplicate. Only fire when the reply reads as a closing
    // confirmation with nothing left to ask.
    $claimsSuccess = preg_match('/(✅|تم\b|done\b|saved\b|logged\b|recorded\b)/iu', $reply);
    $mentionsMoney = preg_match('/(جنيه|EGP|USD|\$)/iu', $reply);
    $asksQuestion = strpos($reply, '?') !== false || strpos($reply, '؟') !== false;
    if ($claimsSuccess && $mentionsMoney && !$asksQuestion) {
        if (!$mutationAttempted) {
            $reply = "Actually, I didn't save that — something went wrong before I could log it. Please resend your confirmation and I'll try again.";
        } elseif (is_array($lastMutationResult) && !empty($lastMutationResult['error'])) {
            $reply = "Actually, that wasn't saved — " . $lastMutationResult['error'];
        }
    }
    // Same class of bug, different tool: seen in production where a voice-note
    // debrief got a confident "Saved ✅ — meeting with X, key points..." reply
    // with real-sounding details lifted straight from the transcript, but the
    // model never actually issued the save_contact_report tool call — so
    // nothing was in fact written to contact_reports. Only ever relevant on a
    // voice-note turn (contact reports are voice-note-only), so this can't
    // misfire on an unrelated "✅ done" reply for some other legitimate tool.
    if ($voiceTranscript && $claimsSuccess && preg_match('/(contact report|تقرير)/iu', $reply)) {
        if (!$contactReportAttempted) {
            $reply = "Actually, I didn't save that — something went wrong before I could log it. Please resend the voice note and I'll try again.";
        } elseif (is_array($lastContactReportResult) && !empty($lastContactReportResult['error'])) {
            $reply = "Actually, that wasn't saved — " . $lastContactReportResult['error'];
        }
    }

    if ($fromPhone && $senderName) {
        saveProMessage($pdo, $fromPhone, 'user', $userText);
        saveProMessage($pdo, $fromPhone, 'assistant', $reply);
    }

    return $reply;
}

// Checks a user's notification_prefs before a WhatsApp-only alert (leave
// requests, @mention/DM forwarding, etc) — no saved row yet means default-on,
// matching DEFAULT_NOTIF_PREFS on the frontend. $col must be one of the
// wa_* columns added by migration-whatsapp-notif-prefs.sql.
function waPrefAllows(PDO $pdo, $email, $col) {
    if (!$email) return true;
    $stmt = $pdo->prepare("SELECT all_disabled, {$col} AS pref FROM notification_prefs WHERE user_email = :email LIMIT 1");
    $stmt->execute([':email' => $email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return true;
    if (!empty($row['all_disabled'])) return false;
    // TINYINT comes back as an int (0), not the string '0' — compare as strings so a switched-off preference is honoured.
    return (string)$row['pref'] !== '0';
}

function sendWhatsAppReply($to, $body) {
    // WhatsApp caps one text at 4096 characters: send long replies as several messages, split at paragraph breaks.
    $body = (string)$body;
    if (mb_strlen($body) > 3800) {
        $chunks = []; $cur = '';
        foreach (preg_split('/\n{2,}/u', $body) as $para) {
            while (mb_strlen($para) > 3800) { if ($cur !== '') { $chunks[] = $cur; $cur = ''; } $chunks[] = mb_substr($para, 0, 3800); $para = mb_substr($para, 3800); }
            if ($cur !== '' && mb_strlen($cur) + mb_strlen($para) + 2 > 3800) { $chunks[] = $cur; $cur = ''; }
            $cur = $cur === '' ? $para : $cur . "\n\n" . $para;
        }
        if ($cur !== '') $chunks[] = $cur;
        $r = true; foreach ($chunks as $c) $r = sendWhatsAppReply($to, $c) && $r;
        return $r;
    }
    // Admin's delivery rules for internal notifications (Settings → Notifications → Delivery rules): off / email / both / WhatsApp.
    require_once __DIR__ . '/notify-rules-lib.php';
    $nrType = nr_type_from_stack(); $nrCh = nr_channel($nrType);
    if ($nrCh === 'off') return true;
    if ($nrCh === 'email' || $nrCh === 'both') { $mailed = nr_send_email((string)$to, (string)$body); if ($nrCh === 'email') return $mailed; }
    if (!defined('WA_PHONE_ID') || !defined('WA_ACCESS_TOKEN') || !WA_PHONE_ID || !WA_ACCESS_TOKEN) {
        error_log('[wa-webhook] sendWhatsAppReply: WA_PHONE_ID/WA_ACCESS_TOKEN not configured');
        return;
    }
    $to = preg_replace('/[\s\-\(\)]+/', '', $to);
    $digits = preg_replace('/\D/', '', $to);
    // Numbers saved the local Egyptian way (01XXXXXXXXX, or 0020…/00…) used to become "+01XXXXXXXXX"
    // — not a real number, so the message never reached the person. Fix them to +20XXXXXXXXXX.
    if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
    elseif (preg_match('/^0\d{10}$/', $digits)) $digits = '20' . substr($digits, 1);
    $to = '+' . $digits;
    // Team member who hasn't messaged in the last 24h: WhatsApp would drop free text,
    // so send it inside the approved team template straight away.
    require_once __DIR__ . '/wa-lib.php';
    try {
        $wp = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if (nr_use_template($nrCh) && waIsTeamNumber($wp, $to) && !waWindowOpen($wp, $to)) {
            [$tok, $tstatus, $tres] = waSendTeamTemplate($to, $body);
            if ($tok) {
                try { $wp->prepare("INSERT INTO whatsapp_send_log (to_number, body_preview, status, http_status, error_message) VALUES (?, ?, 'sent', ?, NULL)")->execute([$to, mb_substr('[template] ' . $body, 0, 300), $tstatus]); } catch (Throwable $e) {}
                return true;
            }
        }
        // Team member outside the 24-hour window and no template allowed: a normal WhatsApp would only fail later
        // (error 131047). Don't send it — email it when "Email when WhatsApp can't reach someone" is on, else skip quietly.
        if (waIsTeamNumber($wp, $to) && !waWindowOpen($wp, $to)) {
            $how = 'skipped';
            if (nr_rules()['email_fallback'] && nr_send_email((string)$to, (string)$body)) $how = 'emailed';
            try { $wp->prepare("INSERT INTO whatsapp_send_log (to_number, body_preview, status, http_status, error_message) VALUES (?, ?, ?, 0, '24-hour window closed')")->execute([$to, mb_substr((string)$body, 0, 200), $how]); } catch (Throwable $e) {}
            return $how === 'emailed';
        }
    } catch (Throwable $e) {}
    $endpoint = 'https://graph.facebook.com/v19.0/' . WA_PHONE_ID . '/messages';
    $payload = json_encode([
        'messaging_product' => 'whatsapp',
        'to' => $to,
        'type' => 'text',
        'text' => ['body' => $body],
    ]);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . WA_ACCESS_TOKEN,
        ],
    ]);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ok = $status >= 200 && $status < 300;
    // Outside WhatsApp's 24h window: resend to TEAM members as the approved template.
    if (!$ok && !$err) {
        require_once __DIR__ . '/wa-lib.php';
        if (waIsWindowError($status, $res)) {
            try {
                $tp = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                if (waIsTeamNumber($tp, $to)) {
                    if (nr_use_template($nrCh)) {
                        [$tok, $tstatus, $tres] = waSendTeamTemplate($to, $body);
                        if ($tok) { $ok = true; $status = $tstatus; $res = $tres; $body = '[template] ' . $body; }
                    } elseif (nr_rules()['email_fallback'] && in_array($nrCh, ['whatsapp', 'wa_template'], true) && nr_send_email((string)$to, (string)$body)) {
                        $ok = true; $body = '[email instead: WhatsApp window closed] ' . $body;   // templates are off: the same text goes by email
                    }
                }
            } catch (Throwable $e) {}
        }
    }
    if (!$ok) {
        error_log('[wa-webhook] sendWhatsAppReply failed: HTTP ' . $status . ' ' . ($err ?: $res));
    }
    // Logged to the DB (not just error_log, which nobody checks day to day)
    // so failures — most commonly Meta rejecting a free-form text message
    // sent outside the 24h customer-service window — are actually visible.
    // A fresh, dedicated connection here (not reusing a caller's $pdo) keeps
    // this a drop-in change with no signature/call-site updates needed
    // across the many places that already call this function; wrapped in
    // try/catch so a logging failure can never break the actual send.
    try {
        $logPdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $logPdo->prepare("INSERT INTO whatsapp_send_log (to_number, body_preview, status, http_status, error_message) VALUES (:to, :body, :status, :http, :err)")
            ->execute([':to' => $to, ':body' => mb_substr($body, 0, 300), ':status' => $ok ? 'sent' : 'failed', ':http' => $status, ':err' => $ok ? null : mb_substr((string)($err ?: $res), 0, 500)]);
    } catch (Throwable $e) { /* logging is best-effort only */ }
    return $ok;
}

// Pro answers a WhatsApp voice note with a voice note: OpenAI TTS straight to ogg/opus
// (the format WhatsApp plays as a voice message), uploaded to WhatsApp media, then sent as audio.
function sendWhatsAppVoiceReply($to, $text) {
    if (!defined('OPENAI_API_KEY') || !OPENAI_API_KEY || !defined('WA_PHONE_ID') || !defined('WA_ACCESS_TOKEN')) return false;
    $speak = preg_replace('/https?:\/\/\S+/', '', (string)$text);
    $speak = preg_replace('/[*_`#>\[\]]+/', '', $speak);
    $speak = trim(mb_substr($speak, 0, 3500));
    if ($speak === '') return false;
    $ch = curl_init('https://api.openai.com/v1/audio/speech');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . OPENAI_API_KEY],
        CURLOPT_POSTFIELDS => json_encode(['model' => 'gpt-4o-mini-tts', 'voice' => 'onyx', 'input' => $speak, 'response_format' => 'opus', 'speed' => 1.25, 'instructions' => 'You are Pro, the same calm, warm, confident male voice every time. ' . (preg_match('/[\x{0600}-\x{06FF}]/u', $speak) ? 'Speak natural Egyptian Arabic, friendly and clear, steady pace and tone.' : 'Speak natural English, friendly and clear, steady pace and tone.')])]);
    $audio = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 || !$audio) { error_log('[wa-voice] tts failed ' . $code); return false; }
    try { require_once __DIR__ . '/usage-lib.php'; usage_record_tts($speak, 'gpt-4o-mini-tts', 'whatsapp-voice'); } catch (Throwable $e) {}
    $tmp = tempnam(sys_get_temp_dir(), 'prov') . '.ogg'; file_put_contents($tmp, $audio);
    $ch = curl_init('https://graph.facebook.com/v19.0/' . WA_PHONE_ID . '/media');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WA_ACCESS_TOKEN],
        CURLOPT_POSTFIELDS => ['messaging_product' => 'whatsapp', 'type' => 'audio/ogg', 'file' => new CURLFile($tmp, 'audio/ogg', 'reply.ogg')]]);
    $res = json_decode((string)curl_exec($ch), true); curl_close($ch); @unlink($tmp);
    $mediaId = $res['id'] ?? null;
    if (!$mediaId) { error_log('[wa-voice] upload failed ' . json_encode($res)); return false; }
    $digits = preg_replace('/\D/', '', (string)$to);
    if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
    elseif (preg_match('/^0\d{10}$/', $digits)) $digits = '20' . substr($digits, 1);
    $ch = curl_init('https://graph.facebook.com/v19.0/' . WA_PHONE_ID . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . WA_ACCESS_TOKEN],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => '+' . $digits, 'type' => 'audio', 'audio' => ['id' => $mediaId]])]);
    curl_exec($ch); $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200; curl_close($ch);
    return $ok;
}

// Payroll for one month (YYYY-MM): ACTIVE members only, paid from their start date, raises applied day by day
// (same rule as the app's Salary tab), minus that month's deductions. Returns ['rows'=>[], 'total'=>n].
function sfPayrollMonth(PDO $pdo, string $ym) {
    $num = fn($v) => (float)preg_replace('/[^0-9.]/', '', (string)$v);
    [$y, $m] = array_map('intval', explode('-', $ym));
    $dim = (int)date('t', strtotime(sprintf('%04d-%02d-01', $y, $m)));
    $rows = $pdo->query("SELECT id, name, salary, start_date, probation_salary, probation_months FROM team_members WHERE status <> 'inactive' AND role <> 'client'")->fetchAll(PDO::FETCH_ASSOC);
    $ev = [];
    try {
        foreach ($pdo->query("SELECT team_member_id, event_type, title, effective_date, new_value, previous_value, amount FROM team_member_events WHERE event_type IN ('salary_raise','deduction','commission')")->fetchAll(PDO::FETCH_ASSOC) as $e) $ev[$e['team_member_id']][] = $e;
    } catch (Throwable $e) {}
    $out = []; $total = 0;
    foreach ($rows as $r) {
        $cur = $num($r['salary']); if ($cur <= 0) continue;
        $raises = array_values(array_filter($ev[$r['id']] ?? [], fn($e) => $e['event_type'] === 'salary_raise' && $e['effective_date'] && $num($e['new_value']) > 0));
        usort($raises, fn($a, $b) => strcmp($a['effective_date'], $b['effective_date']));
        $st = substr((string)($r['start_date'] ?? ''), 0, 10);
        // Probation: paid the probation salary from start date until start + probation_months.
        $probSal = $num($r['probation_salary'] ?? 0); $probEnd = null;
        if ($st && $probSal > 0 && (int)($r['probation_months'] ?? 0) > 0) { $pe = new DateTime($st); $pe->modify('+' . (int)$r['probation_months'] . ' month'); $probEnd = $pe->format('Y-m-d'); }
        $probDays = 0;
        $base = 0; $days = 0;
        for ($d = 1; $d <= $dim; $d++) {
            $ds = sprintf('%04d-%02d-%02d', $y, $m, $d);
            if ($st && $ds < $st) continue;
            $rate = $cur; $app = null;
            foreach ($raises as $rz) if (substr($rz['effective_date'], 0, 10) <= $ds) $app = $rz;
            if ($app) $rate = $num($app['new_value']); elseif ($raises && $num($raises[0]['previous_value']) > 0) $rate = $num($raises[0]['previous_value']);
            if ($probEnd && $ds < $probEnd && !$app) { $rate = $probSal; $probDays++; }
            $base += $rate / $dim; $days++;
        }
        $ded = 0; foreach ($ev[$r['id']] ?? [] as $e) if ($e['event_type'] === 'deduction' && substr((string)$e['effective_date'], 0, 7) === $ym) $ded += $num($e['amount']);
        $raisedIn = array_filter($raises, fn($rz) => substr($rz['effective_date'], 0, 7) === $ym);
        // Bonuses and commissions are recorded as salary expense lines ("Bonus — …" / "Commission — …") on the member.
        $bonus = 0; $comm = 0;
        try {
            $q = $pdo->prepare("SELECT description, amount FROM expenses WHERE team_member_id = ? AND DATE_FORMAT(date, '%Y-%m') = ? AND (description LIKE 'Bonus —%' OR description LIKE 'Commission —%')");
            $q->execute([$r['id'], $ym]);
            $own = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) { if (strpos($x['description'], 'Bonus') === 0) $bonus += $num($x['amount']); else { $comm += $num($x['amount']); $own[$x['description']] = 1; } }
            // From 2027 a commission has no line of its own: it is paid inside the payroll.
            if ($ym >= '2027-01') foreach ($ev[$r['id']] ?? [] as $e) if ($e['event_type'] === 'commission' && substr((string)$e['effective_date'], 0, 7) === $ym && strpos((string)($e['title'] ?? ''), 'Commission —') === 0 && !isset($own[$e['title']]) && !preg_match('/ · [A-Z]{3}$/u', $e['title'])) $comm += $num($e['amount']);
        } catch (Throwable $e) {}
        $pay = max(0, round($base - $ded + $bonus + $comm)); $total += $pay;
        $notes = [];
        if ($days < $dim) $notes[] = $days ? "started $st, $days/$dim days" : "starts $st";
        if ($probDays) $notes[] = "probation salary $probSal for $probDays days (until $probEnd)";
        if ($raisedIn) $notes[] = 'raise on ' . implode(', ', array_map(fn($rz) => substr($rz['effective_date'], 0, 10) . ' to ' . $num($rz['new_value']), $raisedIn));
        if ($ded) $notes[] = "deduction -$ded";
        if ($bonus) $notes[] = "bonus +$bonus";
        if ($comm) $notes[] = "commission +$comm";
        $out[] = ['name' => $r['name'], 'pay' => $pay, 'note' => $notes ? implode('; ', $notes) : 'full month'];
    }
    return ['month' => $ym, 'rows' => $out, 'total' => $total];
}
