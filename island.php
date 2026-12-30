<?php
// Data for the SocialFlow Mac notch island (mac-island/). GET with header X-SF-Session: <token>.
// Returns the signed-in team member's running timer, open tasks for today, next tasks, and Cairo prayer times.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: X-SF-Session, Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;

$AUTH = authResolve();
if (($AUTH['kind'] ?? '') !== 'session' || ($AUTH['session']['user_type'] ?? '') !== 'team') {
    http_response_code(401); echo json_encode(['error' => 'Sign in again: paste a fresh key from SocialFlow → My account.']); exit;
}
$email = (string)$AUTH['session']['email'];
$pdo = authPdo();
$tz = new DateTimeZone('Africa/Cairo');
$now = new DateTime('now', $tz);
$today = $now->format('Y-m-d');

$name = $email; $memberId = ''; $role = (string)($AUTH['session']['role'] ?? '');
try { $st = $pdo->prepare("SELECT id, name FROM team_members WHERE email = ? LIMIT 1"); $st->execute([$email]); if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $name = (string)($r['name'] ?: $email); $memberId = (string)$r['id']; } } catch (Throwable $e) {}
// ?me=1 — the signed-in profile only (the island's hidden SocialFlow copy needs it to open signed in)
if (isset($_GET['me'])) {
    try { $st = $pdo->prepare("SELECT * FROM team_members WHERE email = ? LIMIT 1"); $st->execute([$email]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) { $u = []; }
    foreach (array_keys($u) as $k) if (preg_match('/pass|token|secret|hash|pin/i', $k)) unset($u[$k]);
    echo json_encode($u, JSON_UNESCAPED_UNICODE); exit;
}

// ───────────── Actions from the island (POST JSON). Every action checks the person's role, like the web app. ─────────────
$CAN_FINANCE = in_array($role, ['admin', 'accountant'], true);
$CAN_LEADS = in_array($role, ['admin', 'account_director', 'account_manager', 'account_executive', 'sales'], true);
$CAN_DECIDE_ALL = in_array($role, ['admin', 'account_director', 'account_manager'], true);

// Calls another SocialFlow endpoint as this same signed-in person.
function sf_self_call($path, array $body) {
    $url = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com') . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-SF-Session: ' . ($_SERVER['HTTP_X_SF_SESSION'] ?? '')],
        CURLOPT_POSTFIELDS => json_encode($body)]);
    $r = curl_exec($ch); curl_close($ch); return $r;
}
function sf_uuid() { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
function sf_credit(PDO $pdo, $mid, $type, $amount, $month, $date, $reason) {
    try { $pdo->prepare("INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason) VALUES (?, ?, ?, ?, ?, ?, ?)")
              ->execute([sf_uuid(), $mid, $type, $amount, $month, $date, $reason]); } catch (Throwable $e) {}
}
function sf_out($code, $arr) { http_response_code($code); echo json_encode($arr); exit; }
function sf_log(PDO $pdo, $action, $cat, $details, $by) { try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, ?, ?, 'success', ?)")->execute([$action, $cat, $details, $by]); } catch (Throwable $e) {} }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $act = (string)($in['action'] ?? '');

    // Approve / reject a leave or WFH request — the same rules as the web app's decideLeaveRequest.
    if ($act === 'decide_leave') {
        $st = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ?"); $st->execute([(string)($in['id'] ?? '')]); $req = $st->fetch(PDO::FETCH_ASSOC);
        if (!$req) sf_out(404, ['error' => 'Request not found']);
        if (($req['status'] ?? '') !== 'pending') sf_out(200, ['ok' => true, 'already' => $req['status']]);
        $st = $pdo->prepare("SELECT * FROM team_members WHERE id = ?"); $st->execute([$req['team_member_id']]); $member = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!($CAN_DECIDE_ALL || ($member && $memberId && ($member['manager_id'] ?? '') === $memberId))) sf_out(403, ['error' => 'Not allowed']);
        if ($role !== 'admin' && $memberId !== '' && (string)$req['team_member_id'] === $memberId) sf_out(403, ['error' => "You can't decide on your own request"]);
        $status = ($in['decision'] ?? '') === 'approve' ? 'approved' : 'rejected';
        $note = trim((string)($in['note'] ?? '')) ?: null;
        $up = $pdo->prepare("UPDATE leave_requests SET status = ?, decision_note = ?, decided_at = ? WHERE id = ? AND status = 'pending'"); $up->execute([$status, $note, gmdate('Y-m-d H:i:s'), $req['id']]);
        if (!$up->rowCount()) sf_out(200, ['ok' => true, 'already' => 'decided']);   // decided a moment ago (double tap, or on the website): never charge twice
        $month = substr((string)$req['start_date'], 0, 7);
        if ($status === 'approved' && $member) {
            if ($req['type'] === 'personal_leave') {
                $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) + ? WHERE id = ?")->execute([(float)$req['hours'], $member['id']]);
                sf_credit($pdo, $member['id'], 'personal_leave_hours', (float)$req['hours'], $month, $req['start_date'], 'leave_request_approved');
            } else {
                $col = $req['type'] === 'vacation' ? 'vacation_days_used' : 'wfh_days_used';
                $st = $pdo->prepare("SELECT id, work_date FROM attendance_records WHERE team_member_id = ? AND status = 'absent' AND absence_deducted = 1 AND work_date BETWEEN ? AND ?");
                $st->execute([$member['id'], $req['start_date'], $req['end_date'] ?: $req['start_date']]); $stale = $st->fetchAll(PDO::FETCH_ASSOC);
                $credit = (float)($req['days'] ?: 1); $overflow = 0;
                if ($req['type'] === 'wfh') {
                    $left = max(0, (float)($member['wfh_days_total'] ?? 2) - (float)($member['wfh_days_used'] ?? 0));
                    $overflow = max(0, $credit - $left); $credit -= $overflow;
                }
                $was = (float)($member[$col] ?? 0); $newUsed = $was + $credit - count($stale) * 2; if ($was >= 0) $newUsed = max(0, $newUsed);   // below 0 = credit (days moved from last year): kept
                $pdo->prepare("UPDATE team_members SET $col = ? WHERE id = ?")->execute([$newUsed, $member['id']]);
                if ($credit > 0) sf_credit($pdo, $member['id'], $req['type'] === 'vacation' ? 'vacation_days' : 'wfh_days', $credit, $month, $req['start_date'], 'leave_request_approved');
                if ($overflow > 0) {
                    sf_self_call('/attendance-checkin.php', ['action' => 'wfh_decided', 'request_id' => $req['id'], 'overflow_days' => $overflow]);
                    $on = "$overflow of {$req['days']} day(s) over the monthly WFH quota — counted as half-day.";
                    $pdo->prepare("UPDATE leave_requests SET decision_note = ? WHERE id = ?")->execute([implode(' — ', array_filter([$note, $on])), $req['id']]);
                }
                foreach ($stale as $a) {
                    $pdo->prepare("UPDATE attendance_records SET absence_deducted = 0 WHERE id = ?")->execute([$a['id']]);
                    sf_credit($pdo, $member['id'], 'vacation_days', -2, substr((string)$a['work_date'], 0, 7), $a['work_date'], 'stale_absence_refund');
                }
            }
        }
        if ($status === 'rejected' && $req['type'] === 'wfh' && ($req['source'] ?? '') === 'checkin') sf_self_call('/attendance-checkin.php', ['action' => 'wfh_decided', 'request_id' => $req['id']]);
        $label = $req['type'] === 'vacation' ? 'vacation' : ($req['type'] === 'personal_leave' ? 'personal leave' : 'WFH');
        if ($member && !empty($member['whatsapp_number'])) sf_self_call('/whatsapp.php', ['to' => $member['whatsapp_number'], 'body' => "Your $label request for {$req['start_date']} has been " . ($status === 'approved' ? 'approved ✅' : 'rejected ❌') . " by $name." . ($note ? "\nNote: $note" : '')]);
        if ($member && !empty($member['email'])) { try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read) VALUES (UUID(), ?, ?, ?, 'info', 0)")->execute([$member['email'], ucfirst($label) . ' request ' . $status, "Your $label request for {$req['start_date']} was $status by $name."]); } catch (Throwable $e) {} }
        sf_log($pdo, 'Leave Request ' . ucfirst($status) . ' (Mac island)', 'users', ($req['member_name'] ?? ($member['name'] ?? '')) . " — {$req['type']} ({$req['start_date']})", $email);
        sf_out(200, ['ok' => true, 'status' => $status]);
    }

    // Attach an uploaded file to a task (the island uploads it to /storage first)
    if ($act === 'attach') {
        $st = $pdo->prepare("SELECT id, title, design_assets, assigned_to, design_assigned_to, content_assigned_to FROM posts WHERE id = ?"); $st->execute([(string)($in['post_id'] ?? '')]); $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) sf_out(404, ['error' => 'Task not found']);
        if (!(in_array($email, [$p['assigned_to'], $p['design_assigned_to'], $p['content_assigned_to']], true) || $CAN_DECIDE_ALL)) sf_out(403, ['error' => 'Not your task']);
        $url = (string)($in['url'] ?? '');
        if (!preg_match('#^https?://[^/]+/storage/#', $url)) sf_out(400, ['error' => 'Bad file link']);
        $assets = json_decode((string)$p['design_assets'], true); if (!is_array($assets)) $assets = [];
        $assets[] = ['name' => mb_substr((string)($in['name'] ?? 'file'), 0, 180), 'type' => in_array($in['type'] ?? '', ['image', 'video', 'file'], true) ? $in['type'] : 'file', 'url' => $url, 'uploaded_at' => gmdate('c'), 'uploaded_by' => $email];
        $pdo->prepare("UPDATE posts SET design_assets = ? WHERE id = ?")->execute([json_encode($assets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $p['id']]);
        sf_log($pdo, 'File uploaded (Mac island)', 'tasks', ($in['name'] ?? 'file') . ' → ' . $p['title'], $email);
        sf_out(200, ['ok' => true, 'count' => count($assets)]);
    }

    // A long-lasting key just for this Mac: signing out of the browser no longer signs the island out.
    if ($act === 'device_key') {
        $st = $pdo->prepare("SELECT * FROM team_members WHERE email = ? LIMIT 1"); $st->execute([$email]); $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) sf_out(404, ['error' => 'Team member not found']);
        $_SERVER['HTTP_USER_AGENT'] = 'SocialFlow Island (Mac)';
        sf_out(200, ['key' => authCreateSession($pdo, 'team', $u, $u['role'] ?? $role)]);
    }

    // Command bar search: tasks (yours, or all for managers), clients, leads (lead roles)
    if ($act === 'search') {
        $q = trim((string)($in['q'] ?? '')); if (mb_strlen($q) < 2) sf_out(200, ['results' => []]);
        $like = '%' . $q . '%'; $res = [];
        $w = "(title LIKE ? OR client_name LIKE ?)" . ($CAN_DECIDE_ALL ? '' : " AND (assigned_to = ? OR design_assigned_to = ? OR content_assigned_to = ?)");
        $args = [$like, $like]; if (!$CAN_DECIDE_ALL) array_push($args, $email, $email, $email);
        $st = $pdo->prepare("SELECT id, title, client_name, stage FROM posts WHERE $w ORDER BY (stage IN ('published','done','completed','cancelled')) ASC, updated_at DESC LIMIT 8"); $st->execute($args);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $res[] = ['kind' => 'task', 'id' => (string)$r['id'], 'title' => (string)$r['title'], 'sub' => trim(($r['client_name'] ?? '') . ' · ' . str_replace('_', ' ', (string)$r['stage']), ' ·')];
        $st = $pdo->prepare("SELECT id, name, industry FROM clients WHERE name LIKE ? ORDER BY name LIMIT 4"); $st->execute([$like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $res[] = ['kind' => 'client', 'id' => (string)$r['id'], 'title' => (string)$r['name'], 'sub' => (string)($r['industry'] ?? 'Client')];
        if ($CAN_LEADS) {
            $st = $pdo->prepare("SELECT id, name, company, status, phone FROM leads WHERE name LIKE ? OR company LIKE ? OR phone LIKE ? ORDER BY created_at DESC LIMIT 5"); $st->execute([$like, $like, $like]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $res[] = ['kind' => 'lead', 'id' => (string)$r['id'], 'title' => (string)$r['name'], 'sub' => trim(($r['company'] ?? '') . ' · ' . str_replace('_', ' ', (string)$r['status']), ' ·')];
        }
        sf_out(200, ['results' => $res]);
    }

    // Pro chats — the same saved conversations as Pro in SocialFlow (your own only)
    $txt = function ($c) { if (is_string($c)) return $c; if (is_array($c)) { $o = ''; foreach ($c as $p) if (is_array($p) && ($p['type'] ?? '') === 'text') $o .= ($p['text'] ?? ''); return $o; } return ''; };
    if ($act === 'pro_chats') {
        $mac = !empty($in['island']);      // only the chats made in the Mac island
        $st = $pdo->prepare("SELECT id FROM pro_chat_sessions WHERE user_email = ?" . ($mac ? " AND (title = 'Island' OR title LIKE 'Island until %' OR CAST(messages AS CHAR) LIKE '%mac_island%')" : '') . " ORDER BY updated_at DESC LIMIT " . ($mac ? 100 : 15)); $st->execute([$email]); $out = [];
        $one = $pdo->prepare("SELECT id, title, updated_at, messages FROM pro_chat_sessions WHERE id = ?");      // one by one: MySQL can't sort chats this big
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $one->execute([$cid]); $r = $one->fetch(PDO::FETCH_ASSOC); if (!$r) continue;
            $msgs = json_decode((string)$r['messages'], true) ?: []; $last = '';
            for ($i = count($msgs) - 1; $i >= 0 && $last === ''; $i--) $last = trim($txt($msgs[$i]['content'] ?? ''));
            $out[] = ['id' => (string)$r['id'], 'title' => (string)($r['title'] ?: 'Conversation'), 'updated' => substr((string)$r['updated_at'], 0, 16), 'preview' => mb_substr(preg_replace('/\s+/', ' ', $last), 0, 90)];
        }
        sf_out(200, ['chats' => $out]);
    }
    // All chats page on the website: every chat of the signed-in person, names and dates only (messages are read when a chat is opened)
    if ($act === 'pro_list') {
        $st = $pdo->prepare("SELECT id, title, created_at, updated_at, shared_with, is_shared_copy,
              (title = 'Island' OR title LIKE 'Island until %' OR CAST(messages AS CHAR) LIKE '%mac_island%') AS island
            FROM pro_chat_sessions WHERE user_email = ? AND (CAST(messages AS CHAR) LIKE '%\"role\": \"user\"%' OR CAST(messages AS CHAR) LIKE '%\"role\":\"user\"%')");
        $st->execute([$email]); $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['id' => (string)$r['id'], 'title' => (string)($r['title'] ?: 'New conversation'), 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            'shared_with' => json_decode((string)$r['shared_with'], true) ?: [], 'is_shared_copy' => (int)$r['is_shared_copy'] === 1, 'island' => (int)$r['island'] === 1];
        sf_out(200, ['member' => $memberId, 'chats' => $out]);
    }
    if ($act === 'pro_chat') {
        $st = $pdo->prepare("SELECT messages FROM pro_chat_sessions WHERE id = ? AND user_email = ?"); $st->execute([(string)($in['id'] ?? ''), $email]); $raw = $st->fetchColumn();
        if ($raw === false) sf_out(404, ['error' => 'Chat not found']);
        $out = [];
        foreach ((json_decode((string)$raw, true) ?: []) as $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : (($m['role'] ?? '') === 'user' ? 'user' : '');
            $t = trim($txt($m['content'] ?? '')); if ($role === '' || $t === '' || str_starts_with($t, '[{') ) continue;
            $out[] = ['role' => $role, 'content' => mb_substr($t, 0, 4000)];
        }
        sf_out(200, ['messages' => array_slice($out, -30)]);
    }
    // The island always talks in one saved chat called "Island". fresh = "start a new session": the old one is kept, with its date in the name.
    if ($act === 'island_chat') {
        $st = $pdo->prepare("SELECT id FROM pro_chat_sessions WHERE user_email = ? AND title = 'Island' AND (is_shared_copy IS NULL OR is_shared_copy = 0) ORDER BY created_at DESC, updated_at DESC LIMIT 1"); $st->execute([$email]); $cid = $st->fetchColumn(); $r = null;
        if ($cid !== false) { $st = $pdo->prepare("SELECT id, messages FROM pro_chat_sessions WHERE id = ?"); $st->execute([$cid]); $r = $st->fetch(PDO::FETCH_ASSOC); }
        $now = gmdate('Y-m-d H:i:s'); $keep = [];
        if ($r) {
            $all = json_decode((string)$r['messages'], true) ?: [];
            $long = count($all) > 300;      // very long chats get slow: carry on in a new one that starts with the last messages
            if (empty($in['fresh']) && !$long) {
                $pdo->prepare("UPDATE pro_chat_sessions SET updated_at = ? WHERE id = ?")->execute([$now, $r['id']]);   // keeps it in the list SocialFlow loads
                sf_out(200, ['ok' => true, 'id' => (string)$r['id']]);
            }
            if (!$all) sf_out(200, ['ok' => true, 'id' => (string)$r['id']]);      // already an empty new one
            if (empty($in['fresh'])) $keep = array_slice($all, -20);
            $pdo->prepare("UPDATE pro_chat_sessions SET title = ? WHERE id = ?")->execute(['Island until ' . (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('j M, g:i a'), $r['id']]);
        }
        $id = sf_uuid();
        $pdo->prepare("INSERT INTO pro_chat_sessions (id, user_email, client_id, title, messages, shared_with, is_shared_copy, created_at, updated_at) VALUES (?, ?, '', 'Island', ?, '[]', 0, ?, ?)")->execute([$id, $email, json_encode($keep, JSON_UNESCAPED_UNICODE), $now, $now]);
        sf_out(200, ['ok' => true, 'id' => $id]);
    }
    // Append the island's question + answer to a chat (or start a new one) so it also shows in SocialFlow
    if ($act === 'pro_save') {
        $add = []; foreach ((array)($in['messages'] ?? []) as $m) { $r = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user'; $c = (string)($m['content'] ?? ''); if ($c !== '') $add[] = ['role' => $r, 'content' => $c, 'via' => 'mac_island']; }
        if (!$add) sf_out(400, ['error' => 'Nothing to save']);
        $id = (string)($in['id'] ?? '');
        if ($id !== '') {
            $st = $pdo->prepare("SELECT messages FROM pro_chat_sessions WHERE id = ? AND user_email = ?"); $st->execute([$id, $email]); $raw = $st->fetchColumn();
            if ($raw !== false) {
                $all = array_merge(json_decode((string)$raw, true) ?: [], $add);
                $pdo->prepare("UPDATE pro_chat_sessions SET messages = ?, updated_at = ? WHERE id = ?")->execute([json_encode($all, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s'), $id]);
                sf_out(200, ['ok' => true, 'id' => $id]);
            }
        }
        $id = sf_uuid(); $title = mb_substr(trim((string)($add[0]['content'] ?? 'Mac island chat')), 0, 60);
        $pdo->prepare("INSERT INTO pro_chat_sessions (id, user_email, client_id, title, messages, shared_with, is_shared_copy) VALUES (?, ?, '', ?, ?, '[]', 0)")->execute([$id, $email, $title, json_encode($add, JSON_UNESCAPED_UNICODE)]);
        sf_out(200, ['ok' => true, 'id' => $id]);
    }

    // Full task card for the island (your own tasks, or any task for managers)
    if ($act === 'task_detail' || $act === 'add_comment') {
        $st = $pdo->prepare("SELECT * FROM posts WHERE id = ?"); $st->execute([(string)($in['id'] ?? '')]); $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) sf_out(404, ['error' => 'Task not found']);
        $people = array_values(array_unique(array_filter([$p['assigned_to'] ?? '', $p['design_assigned_to'] ?? '', $p['content_assigned_to'] ?? ''])));
        if (!(in_array($email, $people, true) || $CAN_DECIDE_ALL)) sf_out(403, ['error' => 'Not your task']);
        if ($act === 'add_comment') {
            $text = trim((string)($in['text'] ?? '')); if ($text === '') sf_out(400, ['error' => 'Write something']);
            $pdo->prepare("INSERT INTO comments (id, post_id, content, author_name, author_email, type, audience) VALUES (?, ?, ?, ?, ?, 'comment', 'internal')")->execute([sf_uuid(), $p['id'], $text, $name, $email]);
            foreach ($people as $to) if ($to !== $email) { try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'post', ?)")->execute([$to, "$name commented on " . $p['title'], mb_substr($text, 0, 140), $p['id']]); } catch (Throwable $e) {} }
            sf_out(200, ['ok' => true]);
        }
        $names = [];
        if ($people) { $in2 = implode(',', array_fill(0, count($people), '?')); $st = $pdo->prepare("SELECT email, name FROM team_members WHERE email IN ($in2)"); $st->execute($people); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $names[$r['email']] = $r['name']; }
        $role_of = function ($e) use ($p) { $r = []; if (($p['design_assigned_to'] ?? '') === $e) $r[] = 'Design'; if (($p['content_assigned_to'] ?? '') === $e) $r[] = 'Content'; if (($p['assigned_to'] ?? '') === $e) $r[] = 'Owner'; return implode(' · ', $r); };
        $files = [];
        foreach ((json_decode((string)($p['design_assets'] ?? ''), true) ?: []) as $a) { $u = $a['url'] ?? ($a['file_url'] ?? ''); if ($u) $files[] = ['name' => (string)($a['name'] ?? basename(parse_url($u, PHP_URL_PATH))), 'url' => $u, 'type' => (string)($a['type'] ?? 'file')]; }
        foreach ((json_decode((string)($p['design_urls'] ?? ''), true) ?: []) as $u) { if (is_string($u) && $u) $files[] = ['name' => basename(parse_url($u, PHP_URL_PATH)), 'url' => $u, 'type' => preg_match('/\.(mp4|mov|webm)$/i', $u) ? 'video' : 'image']; }
        $comments = [];
        try {
            $st = $pdo->prepare("SELECT author_name, content, type, created_at FROM comments WHERE post_id = ? AND (type IS NULL OR type NOT IN ('review_report')) ORDER BY created_at DESC LIMIT 15"); $st->execute([$p['id']]);
            foreach (array_reverse($st->fetchAll(PDO::FETCH_ASSOC)) as $c) $comments[] = ['author' => (string)($c['author_name'] ?? ''), 'text' => mb_substr(strip_tags((string)$c['content']), 0, 600), 'system' => ($c['type'] ?? '') === 'stage_change', 'at' => substr((string)$c['created_at'], 0, 16)];
        } catch (Throwable $e) {}
        sf_out(200, ['task' => [
            'id' => (string)$p['id'], 'title' => (string)$p['title'], 'client' => (string)($p['client_name'] ?? ''), 'stage' => str_replace('_', ' ', (string)($p['stage'] ?? '')), 'stage_key' => (string)($p['stage'] ?? ''),
            'due' => trim(substr((string)($p['due_date'] ?? ''), 0, 10) . ' ' . substr((string)($p['due_time'] ?? ''), 0, 5)),
            'platform' => (string)($p['platform'] ?? ''), 'post_type' => str_replace('_', ' ', (string)($p['post_type'] ?? '')),
            'brief' => (string)($p['description'] ?? ''), 'caption' => (string)($p['caption'] ?? ''), 'text_on_visual' => (string)($p['text_on_visual'] ?? ''),
            'people' => array_map(function ($e) use ($names, $role_of) { return ['name' => (string)($names[$e] ?? $e), 'role' => $role_of($e)]; }, $people),
            'files' => $files, 'comments' => $comments,
        ]]);
    }

    // Find a task by (part of) its name, with its files — for Pro's upload / download commands
    if ($act === 'find_task') {
        $q = trim((string)($in['q'] ?? '')); if ($q === '') sf_out(400, ['error' => 'Say which task']);
        $w = "(title LIKE ? OR client_name LIKE ?)" . ($CAN_DECIDE_ALL ? '' : " AND (assigned_to = ? OR design_assigned_to = ? OR content_assigned_to = ?)");
        $args = ['%' . $q . '%', '%' . $q . '%']; if (!$CAN_DECIDE_ALL) array_push($args, $email, $email, $email);
        $st = $pdo->prepare("SELECT id, title, client_name, stage, design_assets, design_urls FROM posts WHERE $w ORDER BY (stage IN ('published','done','completed','cancelled')) ASC, updated_at DESC LIMIT 5");
        $st->execute($args); $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $files = [];
            foreach ((json_decode((string)$r['design_assets'], true) ?: []) as $a) { $u = $a['url'] ?? ($a['file_url'] ?? ''); if ($u && ($a['type'] ?? '') !== 'link') $files[] = ['name' => (string)($a['name'] ?? basename(parse_url($u, PHP_URL_PATH))), 'url' => $u]; }
            foreach ((json_decode((string)$r['design_urls'], true) ?: []) as $u) { if (is_string($u) && $u) $files[] = ['name' => basename(parse_url($u, PHP_URL_PATH)), 'url' => $u]; }
            $out[] = ['id' => (string)$r['id'], 'title' => (string)$r['title'], 'client' => (string)($r['client_name'] ?? ''), 'files' => $files];
        }
        sf_out(200, ['tasks' => $out]);
    }

    // Names of open tasks (same access as find_task): Pro picks the one you said when the spelling is different, e.g. an English name said in Arabic
    if ($act === 'open_tasks') {
        $w = "(stage IS NULL OR stage NOT IN ('published','done','completed','cancelled'))" . ($CAN_DECIDE_ALL ? '' : " AND (assigned_to = ? OR design_assigned_to = ? OR content_assigned_to = ?)");
        $st = $pdo->prepare("SELECT id, title, client_name FROM posts WHERE $w ORDER BY updated_at DESC LIMIT 200");
        $st->execute($CAN_DECIDE_ALL ? [] : [$email, $email, $email]);
        sf_out(200, ['tasks' => array_map(function ($r) { return ['id' => (string)$r['id'], 'title' => (string)$r['title'], 'client' => (string)($r['client_name'] ?? '')]; }, $st->fetchAll(PDO::FETCH_ASSOC))]);
    }

    // Quick add: task (for yourself; admins / account managers can give it to someone)
    if ($act === 'add_task') {
        if ($role === 'client') sf_out(403, ['error' => 'Not allowed']);
        $title = trim((string)($in['title'] ?? '')); if ($title === '') sf_out(400, ['error' => 'Add a title']);
        if (trim((string)($in['description'] ?? '')) === '') sf_out(400, ['error' => 'Write the brief first']);
        $cid = (string)($in['client_id'] ?? ''); $cname = '';
        if ($cid !== '') { $st = $pdo->prepare("SELECT name FROM clients WHERE id = ?"); $st->execute([$cid]); $cname = (string)($st->fetchColumn() ?: ''); }
        $to = $CAN_DECIDE_ALL && !empty($in['assigned_to']) ? (string)$in['assigned_to'] : $email;
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['due_date'] ?? '')) ? $in['due_date'] : $today;
        $time = preg_match('/^\d{2}:\d{2}$/', (string)($in['due_time'] ?? '')) ? $in['due_time'] . ':00' : null;
        $id = sf_uuid();
        $pdo->prepare("INSERT INTO posts (id, title, description, client_id, client_name, stage, assigned_to, due_date, due_time, created_by_email) VALUES (?, ?, ?, ?, ?, 'client_request', ?, ?, ?, ?)")
            ->execute([$id, mb_substr($title, 0, 250), (string)($in['description'] ?? ''), $cid ?: null, $cname, $to, $due, $time, $email]);
        if ($to !== $email) { try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'post', ?)")->execute([$to, 'New task: ' . $title, "$name gave you a task" . ($cname ? " for $cname" : ''), $id]); } catch (Throwable $e) {} }
        sf_log($pdo, 'Task Created (Mac island)', 'tasks', $title . ($cname ? " — $cname" : ''), $email);
        sf_out(200, ['ok' => true, 'id' => $id]);
    }

    // Quick add: lead (people with lead access only)
    if ($act === 'add_lead') {
        if (!$CAN_LEADS) sf_out(403, ['error' => 'No lead access']);
        $lname = trim((string)($in['name'] ?? '')); if ($lname === '') sf_out(400, ['error' => 'Add a name']);
        $phone = preg_replace('/[^0-9+]/', '', (string)($in['phone'] ?? ''));
        if ($phone !== '') {
            // Same person whatever way the number was typed (010…, +2010…); leads that belong to a client are not ours
            $st = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE REPLACE(REPLACE(REPLACE(phone,' ',''),'+',''),'-','') LIKE ? AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro')"); $st->execute(['%' . substr(ltrim($phone, '+'), -9)]);
            if ((int)$st->fetchColumn() > 0) sf_out(409, ['error' => 'A lead with this phone already exists']);
        }
        $id = sf_uuid();
        $pdo->prepare("INSERT INTO leads (id, name, company, phone, email, source, status, notes, category, assigned_to, assigned_at) VALUES (?, ?, ?, ?, ?, 'mac_island', 'new', ?, 'lead', ?, NOW())")
            ->execute([$id, $lname, (string)($in['company'] ?? ''), $phone, (string)($in['email'] ?? ''), (string)($in['notes'] ?? ''), $email]);
        sf_log($pdo, 'Lead Created (Mac island)', 'leads', $lname, $email);
        sf_out(200, ['ok' => true, 'id' => $id]);
    }

    // Quick add: transaction (money in / out) — finance roles only
    if ($act === 'add_transaction') {
        if (!$CAN_FINANCE) sf_out(403, ['error' => 'No finance access']);
        $amount = (float)($in['amount'] ?? 0); if ($amount <= 0) sf_out(400, ['error' => 'Add an amount']);
        $type = ($in['type'] ?? '') === 'in' ? 'in' : 'out';
        $id = sf_uuid();
        $pdo->prepare("INSERT INTO expenses (id, type, category, description, amount, currency, date, method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $type, (string)($in['category'] ?? 'other'), (string)($in['description'] ?? ''), $amount, (string)($in['currency'] ?? 'EGP'), $today, (string)($in['method'] ?? 'Cash')]);
        sf_log($pdo, 'Transaction Added (Mac island)', 'finance', ($type === 'in' ? '+' : '−') . $amount . ' — ' . ($in['description'] ?? ''), $email);
        sf_out(200, ['ok' => true, 'id' => $id]);
    }
    sf_out(400, ['error' => 'Unknown action']);
}

// Approvals waiting for this person
$approvals = [];
try {
    $sql = "SELECT r.id, r.type, r.start_date, r.days, r.hours, r.reason, t.name FROM leave_requests r JOIN team_members t ON t.id = r.team_member_id WHERE r.status = 'pending'" . ($CAN_DECIDE_ALL ? '' : ' AND t.manager_id = ?') . " ORDER BY r.created_at ASC LIMIT 10";
    $st = $pdo->prepare($sql); $st->execute($CAN_DECIDE_ALL ? [] : [$memberId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = $r['days'] ?: 1;
        $what = $r['type'] === 'personal_leave' ? ((float)$r['hours']) . 'h personal leave' : ($n . ' day' . ($n == 1 ? '' : 's') . ' ' . ($r['type'] === 'wfh' ? 'WFH' : $r['type']));
        $approvals[] = ['kind' => 'leave', 'id' => (string)$r['id'], 'title' => (string)$r['name'], 'detail' => $what . ' · ' . substr((string)$r['start_date'], 0, 10), 'note' => (string)($r['reason'] ?? '')];
    }
    if ($CAN_DECIDE_ALL) {
        $st = $pdo->prepare("SELECT id, title, client_name, stage FROM posts WHERE stage IN ('internal_review','design_review') ORDER BY updated_at ASC LIMIT 8"); $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $approvals[] = ['kind' => 'review', 'id' => (string)$r['id'], 'title' => (string)$r['title'], 'detail' => trim(($r['client_name'] ?? '') . ' · ' . str_replace('_', ' ', $r['stage'])), 'note' => ''];
    }
} catch (Throwable $e) {}

// Clients for the quick-add task form
$clientsList = [];
try { if ($role !== 'client') { $st = $pdo->query("SELECT id, name FROM clients WHERE status IS NULL OR status = 'active' ORDER BY name LIMIT 200"); foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $clientsList[] = ['id' => (string)$r['id'], 'name' => (string)$r['name']]; } } catch (Throwable $e) {}
$caps = ['finance' => $CAN_FINANCE, 'leads' => $CAN_LEADS, 'assign' => $CAN_DECIDE_ALL];

// Open tasks assigned to this person
$closed = ['published','scheduled','approved','rejected','done','completed','cancelled'];
$tasks = [];
try {
    $in = implode(',', array_fill(0, count($closed), '?'));
    $st = $pdo->prepare("SELECT id, title, client_name, stage, due_date, due_time FROM posts
        WHERE (assigned_to = ? OR design_assigned_to = ? OR content_assigned_to = ?)
          AND (stage IS NULL OR stage NOT IN ($in)) AND (is_routine IS NULL OR is_routine = 0)
          AND due_date IS NOT NULL AND due_date <= ?
        ORDER BY due_date ASC, due_time ASC LIMIT 40");
    $st->execute(array_merge([$email, $email, $email], $closed, [date('Y-m-d', strtotime($today . ' +7 days'))]));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = substr((string)$r['due_date'], 0, 10);
        $tasks[] = [
            'id' => (string)$r['id'], 'title' => (string)$r['title'], 'client' => (string)($r['client_name'] ?? ''),
            'stage' => str_replace('_', ' ', (string)($r['stage'] ?? '')), 'stage_key' => (string)($r['stage'] ?? ''), 'due_date' => $d,
            'due_time' => $r['due_time'] ? substr((string)$r['due_time'], 0, 5) : '',
            'overdue' => $d < $today, 'today' => $d === $today,
        ];
    }
} catch (Throwable $e) {}

// Running timer
$timer = null;
try {
    $st = $pdo->prepare("SELECT t.post_id, t.started_at, t.total_seconds, p.title, p.client_name FROM time_entries t
        LEFT JOIN posts p ON p.id = t.post_id WHERE t.user_email = ? AND t.status = 'active' ORDER BY t.started_at DESC LIMIT 1");
    $st->execute([$email]);
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $start = $r['started_at'] ? strtotime($r['started_at'] . ' UTC') : time();
        $timer = ['post_id' => (string)$r['post_id'], 'title' => (string)($r['title'] ?? 'Task'), 'client' => (string)($r['client_name'] ?? ''),
                  'seconds' => (int)$r['total_seconds'] + max(0, time() - $start)];
    }
} catch (Throwable $e) {}

// Seconds tracked today
$todaySecs = 0;
try {
    $st = $pdo->prepare("SELECT status, started_at, total_seconds FROM time_entries WHERE user_email = ? AND date = ?");
    $st->execute([$email, $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $todaySecs += (int)$r['total_seconds'];
        if ($r['status'] === 'active' && $r['started_at']) $todaySecs += max(0, time() - strtotime($r['started_at'] . ' UTC'));
    }
} catch (Throwable $e) {}

// Prayers ticked today
$prayed = [];
try { $st = $pdo->prepare("SELECT prayer FROM prayer_logs WHERE user_email = ? AND prayer_date = ?"); $st->execute([$email, $today]); $prayed = $st->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) {}

// Cairo prayer times (Egyptian General Authority: Fajr 19.5°, Isha 17.5°, Asr standard) — same maths as the web app.
function sf_prayer_times(DateTime $d) {
    $lat = 30.0444; $lng = 31.2357; $D = M_PI / 180;
    $off = $d->getOffset() / 3600;
    $y = (int)$d->format('Y'); $mo = (int)$d->format('n'); $dd = (int)$d->format('j');
    $Y = $mo <= 2 ? $y - 1 : $y; $M = $mo <= 2 ? $mo + 12 : $mo; $A = floor($Y / 100); $B = 2 - $A + floor($A / 4);
    $jd = floor(365.25 * ($Y + 4716)) + floor(30.6001 * ($M + 1)) + $dd + $B - 1524.5 - $lng / 360;
    $fix = function ($h) { return fmod(fmod($h, 24) + 24, 24); };
    $sun = function ($j) use ($D) {
        $t = $j - 2451545.0; $g = fmod(357.529 + 0.98560028 * $t, 360); $q = fmod(280.459 + 0.98564736 * $t, 360);
        $L = fmod($q + 1.915 * sin($g * $D) + 0.020 * sin(2 * $g * $D), 360); $e = 23.439 - 0.00000036 * $t;
        $RA = atan2(cos($e * $D) * sin($L * $D), cos($L * $D)) / $D / 15; $RA = fmod(fmod($RA, 24) + 24, 24);
        return ['dec' => asin(sin($e * $D) * sin($L * $D)) / $D, 'eq' => $q / 15 - $RA];
    };
    $noon = function ($f) use ($sun, $jd, $fix) { return $fix(12 - $sun($jd + $f)['eq']); };
    $at = function ($ang, $f, $ccw = false) use ($sun, $jd, $lat, $D, $noon) {
        $s = $sun($jd + $f);
        $v = (-sin($ang * $D) - sin($s['dec'] * $D) * sin($lat * $D)) / (cos($s['dec'] * $D) * cos($lat * $D));
        $tt = acos(max(-1, min(1, $v))) / $D / 15; return $noon($f) + ($ccw ? -$tt : $tt);
    };
    $asr = function ($f) use ($sun, $jd, $lat, $D, $at) { $s = $sun($jd + $f); $a = -atan(1 / (1 + tan(abs($lat - $s['dec']) * $D))) / $D; return $at($a, $f); };
    $r = ['fajr' => $at(19.5, 5 / 24, true), 'sunrise' => $at(0.833, 6 / 24, true), 'dhuhr' => $noon(12 / 24) + 1 / 60,
          'asr' => $asr(13 / 24 + 0.54), 'maghrib' => $at(0.833, 18 / 24), 'isha' => $at(17.5, 18 / 24)];
    $out = [];
    foreach ($r as $k => $h) { $h = $fix($h + $off - $lng / 15); $m = (int)round($h * 60) % 1440; $out[$k] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
    return $out;
}
$pt = sf_prayer_times($now);
$prayers = [];
foreach (['fajr' => 'Fajr', 'dhuhr' => 'Dhuhr', 'asr' => 'Asr', 'maghrib' => 'Maghrib', 'isha' => 'Isha'] as $k => $label) {
    $prayers[] = ['key' => $k, 'name' => $label, 'time' => $pt[$k], 'done' => in_array($k, $prayed, true)];
}

// Notifications (unread)
$notifs = []; $unread = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE recipient_email = ? AND (is_read = 0 OR is_read IS NULL)"); $st->execute([$email]); $unread = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT title, message, created_at FROM notifications WHERE recipient_email = ? AND (is_read = 0 OR is_read IS NULL) ORDER BY created_at DESC LIMIT 4");
    $st->execute([$email]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $notifs[] = ['title' => (string)$r['title'], 'message' => mb_substr(strip_tags((string)$r['message']), 0, 120), 'at' => (string)$r['created_at']];
} catch (Throwable $e) {}

// Leads: new today + mine still open (sales roles / admins see team totals)
$leads = null;
try {
    $all = in_array($role, ['admin', 'account_director'], true);
    $w = $all ? '1=1' : '(assigned_to = ? OR assigned_to = ?)';
    $args = $all ? [] : [$email, $memberId];
    $st = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE $w AND status = 'new'"); $st->execute($args); $newL = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE $w AND DATE(created_at) = ?"); $st->execute(array_merge($args, [$today])); $todayL = (int)$st->fetchColumn();
    if ($newL || $todayL || $all || in_array($role, ['account_manager', 'account_executive', 'sales'], true)) $leads = ['new' => $newL, 'today' => $todayL, 'scope' => $all ? 'team' : 'mine'];
} catch (Throwable $e) {}

// Attendance today
$attendance = null;
try {
    if ($memberId) {
        $st = $pdo->prepare("SELECT check_in, check_out, status FROM attendance_records WHERE team_member_id = ? AND work_date = ? LIMIT 1");
        $st->execute([$memberId, $today]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) $attendance = ['check_in' => $r['check_in'] ? substr((string)$r['check_in'], 0, 5) : '', 'check_out' => !empty($r['check_out']) ? substr((string)$r['check_out'], 0, 5) : '', 'status' => (string)$r['status']];
        else $attendance = ['check_in' => '', 'check_out' => '', 'status' => 'not_checked_in'];
    }
} catch (Throwable $e) {}

// Going live today (scheduled posts) — for this person's clients / everyone for admins
$going = [];
try {
    $st = $pdo->prepare("SELECT title, client_name, scheduled_time FROM posts WHERE DATE(scheduled_date) = ? AND stage IN ('scheduled','approved') ORDER BY scheduled_time ASC LIMIT 6");
    $st->execute([$today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $going[] = ['title' => (string)$r['title'], 'client' => (string)($r['client_name'] ?? ''), 'time' => $r['scheduled_time'] ? substr((string)$r['scheduled_time'], 0, 5) : ''];
} catch (Throwable $e) {}

// Last 7 days for the charts: hours tracked, prayers ticked, tasks delivered
$week = [];
try {
    $from = date('Y-m-d', strtotime($today . ' -6 days'));
    $tr = []; $pr = []; $dn = [];
    $st = $pdo->prepare("SELECT date, SUM(total_seconds) s FROM time_entries WHERE user_email = ? AND date >= ? GROUP BY date"); $st->execute([$email, $from]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $tr[substr((string)$r['date'], 0, 10)] = (int)$r['s'];
    try { $st = $pdo->prepare("SELECT prayer_date d, COUNT(*) n FROM prayer_logs WHERE user_email = ? AND prayer_date >= ? GROUP BY prayer_date"); $st->execute([$email, $from]);
          foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $pr[substr((string)$r['d'], 0, 10)] = (int)$r['n']; } catch (Throwable $e) {}
    try { $st = $pdo->prepare("SELECT DATE(completed_at) d, COUNT(*) n FROM performance_logs WHERE user_email = ? AND completed_at >= ? GROUP BY DATE(completed_at)"); $st->execute([$email, $from]);
          foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dn[substr((string)$r['d'], 0, 10)] = (int)$r['n']; } catch (Throwable $e) {}
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime($today . " -$i days"));
        $week[] = ['date' => $d, 'day' => date('D', strtotime($d)), 'tracked' => $tr[$d] ?? 0, 'prayers' => $pr[$d] ?? 0, 'done' => $dn[$d] ?? 0];
    }
} catch (Throwable $e) {}

// Finance — only for admins and accountants (same as the web app's finance pages)
$finance = null;
if (in_array($role, ['admin', 'accountant'], true)) {
    try {
        $one = function ($sql, $args = []) use ($pdo) { try { $st = $pdo->prepare($sql); $st->execute($args); return (float)$st->fetchColumn(); } catch (Throwable $e) { return 0.0; } };
        // Same rules as the web Finance page / dashboard: money IN = invoice payments + subscription payments
        // + manual income (expenses type 'in', not instalment items) + paid instalments of 'in' items; OUT likewise.
        $inBetween = function ($f, $t) use ($one) {
            return $one("SELECT COALESCE(SUM(amount),0) FROM payments p WHERE NOT EXISTS (SELECT 1 FROM invoices i WHERE CONVERT(i.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND COALESCE(NULLIF(i.currency,''),'USD') <> 'EGP') AND LEFT(payment_date,10) BETWEEN ? AND ?", [$f, $t])
                 + $one("SELECT COALESCE(SUM(amount),0) FROM subscription_payments WHERE (currency IS NULL OR currency IN ('','EGP')) AND LEFT(payment_date,10) BETWEEN ? AND ?", [$f, $t])
                 + $one("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE (currency IS NULL OR currency IN ('','EGP')) AND COALESCE(type,'out') = 'in' AND (outstanding_kind IS NULL OR outstanding_kind = '') AND LEFT(date,10) BETWEEN ? AND ?", [$f, $t])
                 + $one("SELECT COALESCE(SUM(op.amount),0) FROM outstanding_payments op JOIN expenses e ON e.id = op.expense_id WHERE (e.currency IS NULL OR e.currency IN ('','EGP')) AND e.outstanding_kind IS NOT NULL AND e.outstanding_kind <> '' AND COALESCE(e.type,'out') = 'in' AND LEFT(op.date,10) BETWEEN ? AND ?", [$f, $t]);
        };
        $outBetween = function ($f, $t) use ($one) {
            return $one("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE (currency IS NULL OR currency IN ('','EGP')) AND COALESCE(type,'out') = 'out' AND (outstanding_kind IS NULL OR outstanding_kind = '') AND LEFT(date,10) BETWEEN ? AND ?", [$f, $t])
                 + $one("SELECT COALESCE(SUM(op.amount),0) FROM outstanding_payments op JOIN expenses e ON e.id = op.expense_id WHERE (e.currency IS NULL OR e.currency IN ('','EGP')) AND e.outstanding_kind IS NOT NULL AND e.outstanding_kind <> '' AND COALESCE(e.type,'out') = 'out' AND LEFT(op.date,10) BETWEEN ? AND ?", [$f, $t]);
        };
        $mFrom = substr($today, 0, 7) . '-01';
        $pmFrom = date('Y-m-01', strtotime($mFrom . ' -1 month')); $pmTo = date('Y-m-t', strtotime($pmFrom));
        // Totals are in EGP: other currencies are left out of them, and named beside the amount in the lists below.
        $unpaidAll = "FROM invoices WHERE COALESCE(status,'') NOT IN ('paid','cancelled','draft')"; $unpaidSql = $unpaidAll . " AND currency = 'EGP'";
        $cur = fn($c, $blank) => ($c = (string)($c ?: $blank)) === 'EGP' ? '' : " ($c)";
        $balance = "GREATEST(0, COALESCE(balance_due, COALESCE(total,0) - COALESCE(amount_paid,0)))";
        $finance = [
            'received_month' => $inBetween($mFrom, $today),
            'received_last_month' => $inBetween($pmFrom, $pmTo),
            'unpaid' => $one("SELECT COALESCE(SUM($balance),0) $unpaidSql"),
            'overdue_count' => (int)$one("SELECT COUNT(*) $unpaidAll AND $balance > 0 AND due_date IS NOT NULL AND due_date <> '' AND LEFT(due_date,10) < ?", [$today]),
            'overdue_amount' => $one("SELECT COALESCE(SUM($balance),0) $unpaidSql AND due_date IS NOT NULL AND due_date <> '' AND LEFT(due_date,10) < ?", [$today]),
            'expenses_month' => $outBetween($mFrom, $today),
            'days' => [],
        ];
        for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime($today . " -$i days")); $finance['days'][] = ['date' => $d, 'amount' => $inBetween($d, $d)]; }
        // Details for the Finance tab
        $q = function ($sql, $args = []) use ($pdo) { try { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; } };
        $finance['months'] = [];
        for ($i = 5; $i >= 0; $i--) { $f = date('Y-m-01', strtotime($mFrom . " -$i months")); $t = date('Y-m-t', strtotime($f)); if ($t > $today) $t = $today;
            $finance['months'][] = ['month' => date('M', strtotime($f)), 'in' => $inBetween($f, $t), 'out' => $outBetween($f, $t)]; }
        $finance['in_split'] = [
            ['label' => 'Invoices', 'amount' => $one("SELECT COALESCE(SUM(amount),0) FROM payments p WHERE NOT EXISTS (SELECT 1 FROM invoices i WHERE CONVERT(i.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND COALESCE(NULLIF(i.currency,''),'USD') <> 'EGP') AND LEFT(payment_date,10) BETWEEN ? AND ?", [$mFrom, $today])],
            ['label' => 'Subscriptions', 'amount' => $one("SELECT COALESCE(SUM(amount),0) FROM subscription_payments WHERE (currency IS NULL OR currency IN ('','EGP')) AND LEFT(payment_date,10) BETWEEN ? AND ?", [$mFrom, $today])],
            ['label' => 'Other income', 'amount' => $one("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE (currency IS NULL OR currency IN ('','EGP')) AND COALESCE(type,'out') = 'in' AND (outstanding_kind IS NULL OR outstanding_kind = '') AND LEFT(date,10) BETWEEN ? AND ?", [$mFrom, $today])],
        ];
        $finance['out_by_category'] = array_map(function ($r) { return ['label' => ucwords(str_replace('_', ' ', (string)($r['c'] ?: 'other'))), 'amount' => (float)$r['a']]; },
            $q("SELECT category c, SUM(amount) a FROM expenses WHERE (currency IS NULL OR currency IN ('','EGP')) AND COALESCE(type,'out') = 'out' AND (outstanding_kind IS NULL OR outstanding_kind = '') AND LEFT(date,10) BETWEEN ? AND ? GROUP BY category ORDER BY a DESC LIMIT 6", [$mFrom, $today]));
        $finance['overdue'] = array_map(function ($r) use ($today, $cur) { return ['client' => (string)$r['client_name'], 'number' => (string)$r['invoice_number'] . $cur($r['currency'], 'USD'), 'amount' => (float)$r['b'], 'days' => max(0, (int)((strtotime($today) - strtotime(substr((string)$r['due_date'], 0, 10))) / 86400))]; },
            $q("SELECT client_name, invoice_number, due_date, currency, $balance b $unpaidAll AND $balance > 0 AND due_date IS NOT NULL AND due_date <> '' AND LEFT(due_date,10) < ? ORDER BY due_date ASC LIMIT 6", [$today]));
        $finance['subs_due'] = array_map(function ($r) use ($cur) { return ['client' => (string)($r['client_name'] ?? ''), 'service' => (string)($r['service_name'] ?? '') . $cur($r['currency'], 'EGP'), 'amount' => (float)$r['amount'], 'date' => substr((string)$r['next_payment_date'], 0, 10)]; },
            $q("SELECT client_name, service_name, amount, currency, next_payment_date FROM subscriptions WHERE status = 'active' AND next_payment_date BETWEEN ? AND ? ORDER BY next_payment_date LIMIT 6", [$today, date('Y-m-d', strtotime($today . ' +7 days'))]));
        $recent = [];
        foreach ($q("SELECT p.amount, p.payment_date d, i.client_name, i.currency FROM payments p LEFT JOIN invoices i ON CONVERT(i.id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.invoice_id USING utf8mb4) COLLATE utf8mb4_unicode_ci ORDER BY p.payment_date DESC LIMIT 6") as $r) $recent[] = ['in' => true, 'label' => 'Payment · ' . ($r['client_name'] ?: 'invoice') . $cur($r['currency'], $r['client_name'] ? 'USD' : 'EGP'), 'amount' => (float)$r['amount'], 'date' => substr((string)$r['d'], 0, 10)];
        foreach ($q("SELECT type, amount, currency, date d, description, category FROM expenses WHERE (outstanding_kind IS NULL OR outstanding_kind = '') ORDER BY date DESC LIMIT 6") as $r) $recent[] = ['in' => ($r['type'] ?? 'out') === 'in', 'label' => (string)($r['description'] ?: ucwords(str_replace('_', ' ', (string)$r['category']))) . $cur($r['currency'], 'EGP'), 'amount' => (float)$r['amount'], 'date' => substr((string)$r['d'], 0, 10)];
        usort($recent, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        $finance['recent'] = array_slice($recent, 0, 8);
    } catch (Throwable $e) { $finance = null; }
}

// Timeline for today: tracked blocks (time entries) + tasks at their due times. Admins / ADs also get a lane per team member.
$timeline = ['blocks' => [], 'lanes' => []];
try {
    $toCairo = function ($utc) use ($tz) { if (!$utc) return null; $d = new DateTime($utc, new DateTimeZone('UTC')); $d->setTimezone($tz); return $d; };
    $st = $pdo->prepare("SELECT t.started_at, t.total_seconds, t.status, p.title, p.client_name FROM time_entries t LEFT JOIN posts p ON p.id = t.post_id WHERE t.user_email = ? AND t.date = ? ORDER BY t.started_at");
    $st->execute([$email, $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $secs = (int)$r['total_seconds']; $start = $toCairo($r['started_at']);
        if ($r['status'] === 'active' && $start) $secs += max(0, time() - $start->getTimestamp());
        if (!$start || $secs < 60) continue;
        $end = (clone $start)->modify("+$secs seconds");
        if ($r['status'] !== 'active') { $start = (clone $start); }
        $timeline['blocks'][] = ['title' => (string)($r['title'] ?? 'Task'), 'client' => (string)($r['client_name'] ?? ''), 'start' => $start->format('H:i'), 'end' => $end->format('H:i'), 'active' => $r['status'] === 'active'];
    }
    if (in_array($role, ['admin', 'account_director'], true)) {
        // Combined team timeline: one lane per real team member (no AI agents, clients or office staff)
        $st = $pdo->query("SELECT name, email FROM team_members WHERE status = 'active' AND email NOT LIKE '%@ai.socialflow' AND (role IS NULL OR role NOT IN ('client','office_boy','AI','ai','agent')) ORDER BY name");
        $members = $st->fetchAll(PDO::FETCH_ASSOC); $byEmail = [];
        foreach ($members as $mb) $byEmail[strtolower($mb['email'])] = ['name' => (string)$mb['name'], 'working' => false, 'blocks' => [], 'items' => []];
        // worked blocks today
        $st = $pdo->prepare("SELECT t.user_email, t.started_at, t.total_seconds, t.status, p.title FROM time_entries t LEFT JOIN posts p ON p.id = t.post_id WHERE t.date = ? ORDER BY t.started_at");
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = strtolower((string)$r['user_email']); if (!isset($byEmail[$k])) continue;
            $start = $toCairo($r['started_at']); if (!$start) continue;
            $secs = (int)$r['total_seconds'] + ($r['status'] === 'active' ? max(0, time() - $start->getTimestamp()) : 0);
            if ($secs < 120) continue;
            if ($r['status'] === 'active') $byEmail[$k]['working'] = true;
            $end = (clone $start)->modify("+$secs seconds");
            $byEmail[$k]['blocks'][] = ['title' => (string)($r['title'] ?? 'Task'), 'client' => '', 'start' => $start->format('H:i'), 'end' => $end->format('H:i'), 'active' => $r['status'] === 'active'];
        }
        // tasks due today
        $st = $pdo->prepare("SELECT stage, is_routine, assigned_to, design_assigned_to, content_assigned_to, title, due_time, client_name FROM posts WHERE due_date = ? AND (is_routine = 1 OR stage IN ('planning','content_creation','design'))");
        $st->execute([$today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // same rule as the timeline: a task sits only with the person doing its current phase
            $who = !empty($r['is_routine']) ? $r['assigned_to'] : ($r['stage'] === 'design' ? ($r['design_assigned_to'] ?: $r['assigned_to']) : ($r['stage'] === 'content_creation' ? ($r['content_assigned_to'] ?: $r['assigned_to']) : $r['assigned_to']));
            foreach (array_filter([$who]) as $e) {
                $k = strtolower((string)$e); if (!isset($byEmail[$k]) || count($byEmail[$k]['items']) >= 10) continue;
                $byEmail[$k]['items'][] = ['title' => (string)$r['title'], 'time' => $r['due_time'] ? substr((string)$r['due_time'], 0, 5) : '', 'client' => (string)($r['client_name'] ?? '')];
            }
        }
        foreach ($byEmail as $l) $timeline['lanes'][] = $l;
        usort($timeline['lanes'], function ($a, $b) { return ($b['working'] <=> $a['working']) ?: (count($b['blocks']) <=> count($a['blocks'])) ?: strcmp($a['name'], $b['name']); });
    }
} catch (Throwable $e) {}

// Prayers ticked this month (points)
$prayMonth = 0;
try { $st = $pdo->prepare("SELECT COUNT(*) FROM prayer_logs WHERE user_email = ? AND prayer_date >= ?"); $st->execute([$email, substr($today, 0, 7) . '-01']); $prayMonth = (int)$st->fetchColumn(); } catch (Throwable $e) {}

echo json_encode([
    'name' => $name, 'email' => $email, 'now' => $now->format('c'), 'today' => $today,
    'timer' => $timer, 'tracked_today' => $todaySecs,
    'tasks' => $tasks, 'prayers' => $prayers, 'sunrise' => $pt['sunrise'], 'role' => $role,
    'unread' => $unread, 'notifications' => $notifs, 'leads' => $leads, 'attendance' => $attendance,
    'going_live' => $going, 'prayers_month' => $prayMonth, 'week' => $week, 'finance' => $finance, 'approvals' => $approvals, 'timeline' => $timeline, 'clients' => $clientsList, 'caps' => $caps,
], JSON_UNESCAPED_UNICODE);
