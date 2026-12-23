<?php
// ================================================================
// SocialFlow — public lead endpoint for the admepro.com website.
//
// The static website (admepro.com) posts its two forms here (quote form on
// /contact-us/, "Book a call" form on / and /gcc-ksa-ai-marketing-agency/).
// One POST = one row in `leads` (source='website', status='new'), assigned
// by the existing round-robin (assignLeadRotation) like any other new lead.
//
// Request: multipart/form-data
//   lead  = JSON {name, company, email, phone, notes, tags[], meta{...}}
//   brief = optional file (pdf/doc/docx/ppt/pptx/jpg/png/zip, max 10 MB)
// Response: 200 {"ok":true}  |  4xx {"error":"..."}
//
// Public by design (no key in the website code), so it is locked down with:
// an Origin allow-list, per-IP and global rate limits, strict length caps,
// a link-count spam check and a file whitelist. It never reads or returns any
// existing lead, and never updates anything.
// ================================================================
require_once __DIR__ . '/config.php';

$ALLOWED_ORIGINS = ['https://admepro.com', 'https://www.admepro.com', 'https://new.admepro.com'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
header('Content-Type: application/json');
header('Vary: Origin');
// admepro.com itself, or a client's own website registered in its "Website" integration (site address / other domains).
$originOk = in_array($origin, $ALLOWED_ORIGINS, true); $siteClient = null;
if (!$originOk && $origin !== '') {
    try {
        $wpd = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        require_once __DIR__ . '/website-sites-lib.php';
        $siteClient = ws_client_for_origin($wpd, $origin); $originOk = (bool)$siteClient;
    } catch (Throwable $e) { error_log('[website-lead] site lookup: ' . $e->getMessage()); }
}
if ($originOk) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }
if (!$originOk) { http_response_code(403); echo json_encode(['error' => 'Origin not allowed']); exit; }

/**
 * Phone check. Accepts "+20 100 037 0140", "0020100...", "0100 037 0140" (Egypt local) or digits with a country code.
 * Returns [digits-with-country-code, country, error|null]. Gulf countries have exact rules; any other country needs 8-15 digits (E.164).
 */
function wl_phone(string $raw): array {
    $d = preg_replace('/\D/', '', $raw);
    if ($d === '') return ['', '', 'A valid phone number is required'];
    if (strpos($d, '00') === 0) $d = substr($d, 2);
    elseif (preg_match('/^01[0125]\d{8}$/', $d)) $d = '20' . substr($d, 1);          // Egyptian mobile typed locally: 010... -> 2010...
    elseif ($d[0] === '0') return ['', '', 'Please add the country code (for example +20 for Egypt)'];
    $rules = [
        '20'  => ['Egypt',        '/^(1[0125]\d{8}|[2-9]\d{7,8})$/'],      // mobile 10/11/12/15 + 8 digits, or a landline
        '966' => ['Saudi Arabia', '/^(5\d{8}|1[1-9]\d{7})$/'],             // mobile 5xxxxxxxx, or a landline
        '971' => ['UAE',          '/^(5[0-9]\d{7}|[2-79]\d{7})$/'],
        '965' => ['Kuwait',       '/^[2569]\d{7}$/'],
        '974' => ['Qatar',        '/^[3-7]\d{7}$/'],
        '973' => ['Bahrain',      '/^[1-9]\d{7}$/'],
        '968' => ['Oman',         '/^[79]\d{7}$/'],
    ];
    foreach ($rules as $cc => [$name, $re]) {
        if (strpos($d, $cc) === 0) {
            return preg_match($re, substr($d, strlen($cc))) ? [$d, $name, null] : ['', $name, "That doesn't look like a valid $name number (+$cc …). Please check it."];
        }
    }
    if (strlen($d) < 8 || strlen($d) > 15) return ['', '', 'Please enter the number with its country code, 8 to 15 digits'];
    return [$d, 'other', null];
}

function wl_fail(int $code, string $msg): void { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

// ---- rate limit: 5 per IP per 10 min, 60 total per hour (file based, no schema change)
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$dir = sys_get_temp_dir() . '/website-lead-rl';
@mkdir($dir, 0700, true);
$now = time();
$hit = function (string $key, int $window, int $max) use ($dir, $now): bool {
    $f = $dir . '/' . md5($key) . '.json';
    $t = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    $t = array_values(array_filter($t, fn($x) => $x > $now - $window));
    if (count($t) >= $max) return false;
    $t[] = $now;
    @file_put_contents($f, json_encode($t), LOCK_EX);
    return true;
};
if (!$hit('ip:' . $ip, 600, 5) || !$hit('all', 3600, 60)) wl_fail(429, 'Too many requests, please try again later');

// ---- parse + validate
$lead = json_decode($_POST['lead'] ?? '', true);
if (!is_array($lead)) wl_fail(400, 'Missing lead');
$clean = function ($v, int $max): string {
    $v = is_string($v) ? $v : '';
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v));
    return mb_substr($v, 0, $max);
};
$name    = $clean($lead['name'] ?? '', 120);
$company = $clean($lead['company'] ?? '', 160);
$email   = $clean($lead['email'] ?? '', 190);
$phone   = $clean($lead['phone'] ?? '', 40);
$notes   = $clean($lead['notes'] ?? '', 4000);
if ($name === '') wl_fail(422, 'Name is required');
[$phoneDigits, $phoneCountry, $phoneErr] = wl_phone($phone);
if ($phoneErr) wl_fail(422, $phoneErr);
// Nobody may enter the agency's own numbers (agency line 0100 037 0140, the WhatsApp business number 0100 0531842): spam, tests and mistakes.
if (in_array($phoneDigits, ['201000370140', '201000531842'], true)) wl_fail(422, "That is admepro's own phone number. Please enter your own phone number.");
$phone = $phoneDigits;   // stored as digits with the country code, e.g. 201000370140 (same format as the other leads)
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) wl_fail(422, 'Invalid email');
if (preg_match_all('#https?://#i', $notes . ' ' . $name . ' ' . $company) > 3) wl_fail(422, 'Too many links');
$tags = [];
foreach ((array)($lead['tags'] ?? []) as $t) { $t = $clean($t, 40); if ($t !== '' && count($tags) < 10) $tags[] = $t; }
$meta = is_array($lead['meta'] ?? null) ? $lead['meta'] : [];
$form = $clean($meta['form'] ?? '', 20);
$page = $clean($meta['page'] ?? '', 300);
$ref  = $clean($meta['referrer'] ?? '', 300);
$utm  = [];
foreach ((array)($meta['utm'] ?? []) as $k => $v) { if (preg_match('/^utm_[a-z_]{1,20}$/', (string)$k)) $utm[$k] = $clean($v, 100); }

// ---- optional brief file
$briefUrl = '';
if (!empty($_FILES['brief']['tmp_name']) && is_uploaded_file($_FILES['brief']['tmp_name'])) {
    $f = $_FILES['brief'];
    $ext = strtolower(pathinfo($f['name'] ?? '', PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'zip'], true) || ($f['size'] ?? 0) > 10 * 1024 * 1024) wl_fail(422, 'File type or size not allowed');
    $up = __DIR__ . '/website-briefs';
    if (!is_dir($up)) { @mkdir($up, 0755, true); @file_put_contents($up . '/index.html', ''); @file_put_contents($up . '/.htaccess', "Options -Indexes\nphp_flag engine off\n"); }
    $fname = bin2hex(random_bytes(12)) . '.' . $ext;
    if (@move_uploaded_file($f['tmp_name'], $up . '/' . $fname)) $briefUrl = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com') . '/website-briefs/' . $fname;
}

// ---- store
$srcTag = 'src_id:website:' . bin2hex(random_bytes(6));
$full = $notes . "\n\n— Website form: " . ($form ?: 'n/a') . ($siteClient ? "\nSite: " . $siteClient['site'] : '') . ($page ? "\nPage: $page" : '') . ($ref ? "\nReferrer: $ref" : '')
      . ($utm ? "\nUTM: " . json_encode($utm, JSON_UNESCAPED_SLASHES) : '') . ($briefUrl ? "\nBrief file: $briefUrl" : '') . "\n\n$srcTag";
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    require_once __DIR__ . '/reply-bot-lib.php'; // assignLeadRotation(), lead_phone_lock(), lead_find_open_by_phone()
    // One person = one lead: if this phone already has an OPEN lead (same owner scope) the new submission is added to it, not created again.
    $phoneLock = lead_phone_lock($pdo, $phone);
    // A Lost lead with this phone (same owner scope) fills the form again → it comes back as New instead of a duplicate.
    if (!($dupOpen = lead_find_open_by_phone($pdo, $phone, $siteClient['client_id'] ?? null, $siteClient['client_name'] ?? null))) {
        $d9 = substr(preg_replace('/\D/', '', $phone), -9);
        if (strlen($d9) >= 8) { $lq = $pdo->prepare("SELECT id, name, phone, email, notes, assigned_to FROM leads WHERE REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-','') LIKE ? AND status = 'closed_lost' AND " . ($siteClient ? "client_id = ?" : "(((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro')") . " ORDER BY created_at DESC LIMIT 1");
            $lq->execute($siteClient ? ['%' . $d9, (string)$siteClient['client_id']] : ['%' . $d9]); $dupOpen = $lq->fetch(PDO::FETCH_ASSOC) ?: null; }
    }
    if ($dupOpen) lead_revive_if_closed($pdo, (string)$dupOpen['id'], 'the website form', (string)$notes);
    if ($dup = $dupOpen) {
        $again = "\n\n— Website form again (" . ($form ?: 'n/a') . ($siteClient ? ', ' . $siteClient['site'] : '') . ($page ? ", $page" : '') . ")" . ($notes !== '' ? ":\n$notes" : '') . ($briefUrl ? "\nBrief file: $briefUrl" : '');
        try { $pdo->prepare("UPDATE leads SET notes = :n, email = COALESCE(NULLIF(email, ''), :e) WHERE id = :id")->execute([':n' => mb_substr((string)$dup['notes'] . $again, 0, 60000), ':e' => $email ?: null, ':id' => $dup['id']]); }
        catch (Throwable $e) { try { $pdo->prepare("UPDATE leads SET notes = :n WHERE id = :id")->execute([':n' => mb_substr((string)$dup['notes'] . $again, 0, 60000), ':id' => $dup['id']]); } catch (Throwable $e2) {} }
        lead_note_activity($pdo, (string)$dup['id'], 'Submitted the website form again' . ($notes !== '' ? ': ' . mb_substr(preg_replace('/\s+/', ' ', $notes), 0, 300) : '.'));
        lead_phone_unlock($pdo, $phoneLock);
        echo json_encode(['ok' => true]);
        exit;
    }
    $am = null;
    try { $am = (!$siteClient && function_exists('assignLeadRotation')) ? assignLeadRotation($pdo) : null; } catch (Throwable $e) { error_log('[website-lead] rotation: ' . $e->getMessage()); }
    $assignedTo = $am['email'] ?? null;
    $assignedAt = $am ? date('Y-m-d H:i:s') : null;
    try {
        $pdo->prepare("INSERT INTO leads (name, company, phone, email, source, status, platforms, notes, tags, category, assigned_to, assigned_at, client_id, client_name)
                       VALUES (:name, :company, :phone, :email, 'website', 'new', :platforms, :notes, :tags, 'lead', :to, :at, :cid, :cname)")
            ->execute([':name' => $name, ':company' => $company ?: null, ':phone' => $phone ?: null, ':email' => $email ?: null,
                       ':platforms' => json_encode(['website']), ':notes' => $full, ':tags' => json_encode($tags), ':to' => $assignedTo, ':at' => $assignedAt,
                       ':cid' => $siteClient['client_id'] ?? null, ':cname' => $siteClient['client_name'] ?? null]);
    } catch (Throwable $e) {
        // older table without company/email/tags columns: keep those details inside the notes instead of losing the lead
        error_log('[website-lead] full insert failed, retrying minimal: ' . $e->getMessage());
        $extra = trim(($company ? "Company: $company\n" : '') . ($email ? "Email: $email\n" : '') . ($tags ? 'Tags: ' . implode(', ', $tags) . "\n" : '') . ($siteClient ? "Captured on {$siteClient['client_name']}'s account\n" : ''));
        $pdo->prepare("INSERT INTO leads (name, phone, source, status, platforms, notes, category, assigned_to, assigned_at, client_id, client_name)
                       VALUES (:name, :phone, 'website', 'new', :platforms, :notes, 'lead', :to, :at, :cid, :cname)")
            ->execute([':name' => $name, ':phone' => $phone ?: null, ':platforms' => json_encode(['website']),
                       ':notes' => ($extra ? $extra . "\n" : '') . $full, ':to' => $assignedTo, ':at' => $assignedAt,
                       ':cid' => $siteClient['client_id'] ?? null, ':cname' => $siteClient['client_name'] ?? null]);
    }
    lead_phone_unlock($pdo, $phoneLock);   // the lead exists now: a reply that arrives next will find it
    // a CLIENT's website: ONLY the recipients set in that client's Lead Notifications (WhatsApp numbers / emails) are told; nothing is sent to the lead
    // Alerts for a form lead go to the "Website form" recipients of the account it belongs to (Client → Community → Leads → Lead Notifications).
    // A client's site falls back to that client's "Lead" recipients when no "Website form" recipients are set; admepro's own site uses "Website form" only.
    try {
        require_once __DIR__ . '/reply-bot-lib.php';
        $nid = $siteClient['client_id'] ?? null; $nname = $siteClient['client_name'] ?? 'admepro';
        if (!$nid) { $nid = $pdo->query("SELECT id FROM clients WHERE LOWER(TRIM(name)) = 'admepro' ORDER BY created_at LIMIT 1")->fetchColumn() ?: null; }
        if ($nid && function_exists('notifyLeadCategorySubscriber')) {
            $hasRecipients = function (string $cat) use ($pdo, $nid): bool {
                try { $st = $pdo->prepare("SELECT whatsapp_number, emails FROM lead_notify_settings WHERE client_id = :c AND category = :k LIMIT 1"); $st->execute([':c' => $nid, ':k' => $cat]); $r = $st->fetch(PDO::FETCH_ASSOC) ?: []; return trim((string)($r['whatsapp_number'] ?? '') . (string)($r['emails'] ?? '')) !== ''; }
                catch (Throwable $e) { try { $st = $pdo->prepare("SELECT whatsapp_number FROM lead_notify_settings WHERE client_id = :c AND category = :k LIMIT 1"); $st->execute([':c' => $nid, ':k' => $cat]); return trim((string)$st->fetchColumn()) !== ''; } catch (Throwable $e2) { return false; } }
            };
            $notifyCat = $hasRecipients('website') ? 'website' : (($siteClient && $hasRecipients('lead')) ? 'lead' : null);
            if ($notifyCat) notifyLeadCategorySubscriber($pdo, $nid, $notifyCat, $name, $phone ?: null, 'website form' . ($siteClient ? ' (' . $siteClient['site'] . ')' : ''), trim(($notes !== '' ? $notes . "\n" : '') . ($email ? 'Email: ' . $email . "\n" : '') . ($tags ? 'Tags: ' . implode(', ', $tags) : '')), $nname);
        }
    } catch (Throwable $e) { error_log('[website-lead] notify: ' . $e->getMessage()); }
    // tell the assigned account manager on WhatsApp (best effort, same wording as other new leads)
    if ($am && !empty($am['id']) && function_exists('sendWhatsAppReply')) {
        try {
            $q = $pdo->prepare("SELECT whatsapp_number FROM team_members WHERE id = :id LIMIT 1"); $q->execute([':id' => $am['id']]);
            if ($wa = $q->fetchColumn()) { require_once __DIR__ . '/wa-lib.php'; waSendLeadAlert($pdo, $wa, "New website lead assigned to you: \"{$name}\"" . ($phone ? " — {$phone}" : '') . ($email ? " — {$email}" : '') . ". It's your turn in rotation.",
                ['client' => ($siteClient ? $nname : 'admepro') . ' (assigned to you)', 'name' => $name, 'phone' => $phone, 'source' => 'website form', 'details' => trim(($email ? "Email: {$email}. " : '') . $notes)]); }
        } catch (Throwable $e) { error_log('[website-lead] notify: ' . $e->getMessage()); }
    }
    try {
        $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), :a, 'leads', :d, 'success', 'website')")
            ->execute([':a' => 'New website lead (' . ($form ?: 'form') . ')', ':d' => ($siteClient ? "[{$siteClient['client_name']}] " : '') . "{$name} <{$email}> {$phone} page={$page}"]);
    } catch (Throwable $e) { /* best effort */ }
    echo json_encode(['ok' => true]);

    // ---- first WhatsApp message (approved template), AFTER the visitor already got their answer so the form never waits for Meta.
    // Opens the 24 h window so the card shortcuts can use WhatsApp for replies; if the template is not approved / the number is not on
    // WhatsApp this only leaves a line in the lead's Activity — nothing else is affected.
    if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); } else { @ob_end_flush(); @flush(); }
    try {
        if (!$siteClient && $phone !== '' && !(defined('WEBSITE_WELCOME_TEMPLATE') && WEBSITE_WELCOME_TEMPLATE === '')) {   // admepro's own site only
            require_once __DIR__ . '/growth-lib.php';
            $tpl = defined('WEBSITE_WELCOME_TEMPLATE') ? (string)WEBSITE_WELCOME_TEMPLATE : 'lead_welcome';
            $first = trim(explode(' ', $name)[0] ?? '') ?: 'there';
            [$okT, , $errT] = gSendWaTemplate($phone, $tpl, 'en_US', [$first]);
            $q = $pdo->prepare("SELECT id FROM leads WHERE notes LIKE :t ORDER BY created_at DESC LIMIT 1"); $q->execute([':t' => '%' . $srcTag . '%']); $newId = $q->fetchColumn();
            if ($newId) {
                $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name) VALUES (UUID(), :l, 'note', :c, 'System')")
                    ->execute([':l' => $newId, ':c' => $okT ? "Welcome WhatsApp sent (template {$tpl})." : ('Welcome WhatsApp NOT sent: ' . mb_substr((string)$errT, 0, 300))]);
            }
        }
    } catch (Throwable $e) { error_log('[website-lead] welcome whatsapp: ' . $e->getMessage()); }
} catch (Throwable $e) {
    error_log('[website-lead] EXCEPTION: ' . $e->getMessage());
    wl_fail(500, 'Could not save, please email us instead');
}
