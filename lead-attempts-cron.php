<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// Every 30 min: counts how many times each admepro lead was contacted WITHOUT a reply, and after 3 tries hands it to the
// account director (Monay) to decide: move to "No answer" or give it to another account manager.
//  - one try = a day with an outgoing contact (logged call / WhatsApp / email activity, a quick-action message, a chat
//    reply or a template). Several messages on the same day count once.
//  - counting starts after the lead's last reply, and restarts when the lead is reassigned ("reset:" tag).
//  - the count is saved on the lead as tag "attempts:N"; "noreply3" marks it as waiting for the account director.
// Crontab:  */30 * * * * php /var/www/socialflow/lead-attempts-cron.php >> /var/log/sf-leads.log 2>&1
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pro-lib.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
require_once __DIR__ . '/work-settings-lib.php'; $LC = sf_leads_cfg($pdo); define('TRIES_LIMIT', $LC['tries']);   // Settings → Sales & Leads
$adm = $pdo->query("SELECT id FROM clients WHERE LOWER(TRIM(name)) = 'admepro'")->fetchAll(PDO::FETCH_COLUMN);
$leads = $pdo->query("SELECT id, name, phone, notes, tags, assigned_to, client_id, client_name, status FROM leads
                      WHERE status IN ('new','contacted','follow_up') AND (converted IS NULL OR converted = 0)
                        AND created_at >= '" . (defined('LEADS_RULES_FROM') ? LEADS_RULES_FROM : '2026-12-20') . "'")->fetchAll(PDO::FETCH_ASSOC);   // new leads only — old data is left alone
$directors = $pdo->query("SELECT name, email, whatsapp_number FROM team_members WHERE role = 'account_director' AND (status IS NULL OR status <> 'inactive')")->fetchAll(PDO::FETCH_ASSOC);
$qIn  = $pdo->prepare("SELECT MAX(created_at) FROM customer_messages WHERE direction = 'in' AND customer_id IN (?, ?, ?)");
$qAct = $pdo->prepare("SELECT DISTINCT DATE(created_at) FROM lead_activities WHERE lead_id = ? AND created_at > ?
                        AND (type IN ('call','email','whatsapp','contact_attempt') OR content LIKE '%message sent%' OR content LIKE '%template%sent%') AND content NOT LIKE '%NOT sent%'");
$qOut = $pdo->prepare("SELECT DISTINCT DATE(created_at) FROM customer_messages WHERE direction = 'out' AND sent_by = 'human' AND customer_id IN (?, ?, ?) AND created_at > ?");
$upd  = $pdo->prepare("UPDATE leads SET tags = ? WHERE id = ?");
$n = 0; $flagged = 0;
foreach ($leads as $l) {
    $cn = strtolower(trim((string)$l['client_name']));
    if ($cn !== '' ? $cn !== 'admepro' : ($l['client_id'] && !in_array($l['client_id'], $adm, true))) continue;   // a client's lead, not ours
    $tags = json_decode((string)$l['tags'], true); if (!is_array($tags)) $tags = [];
    $d = preg_replace('/\D/', '', (string)$l['phone']);
    $src = preg_match('/src_id:(?:whatsapp|instagram|messenger):(\S+)/', (string)$l['notes'], $m) ? $m[1] : $d;
    $ids = [$src, $d, '+' . $d];
    $qIn->execute($ids); $lastIn = (string)$qIn->fetchColumn();
    $reset = ''; $ownerTag = null; foreach ($tags as $t) { if (str_starts_with((string)$t, 'reset:')) $reset = substr($t, 6); if (str_starts_with((string)$t, 'owner:')) $ownerTag = substr($t, 6); }
    // reassigned (by Monay, Pro, rotation or by hand) → the new owner starts from zero tries
    $owner = strtolower((string)$l['assigned_to']);
    if ($ownerTag !== null && $ownerTag !== $owner) { $reset = date('Y-m-d H:i:s'); $tags = array_values(array_filter($tags, fn($t) => !str_starts_with((string)$t, 'reset:'))); $tags[] = 'reset:' . $reset; }
    $from = max($lastIn ?: '1970-01-01 00:00:00', $reset ?: '1970-01-01 00:00:00');
    $qAct->execute([$l['id'], $from]); $days = $qAct->fetchAll(PDO::FETCH_COLUMN);
    $qOut->execute([$ids[0], $ids[1], $ids[2], $from]); $days = array_unique(array_merge($days, $qOut->fetchAll(PDO::FETCH_COLUMN)));
    $tries = count($days);
    $was3 = in_array('noreply3', $tags, true);
    $new = array_values(array_filter($tags, fn($t) => !str_starts_with((string)$t, 'attempts:') && !str_starts_with((string)$t, 'owner:') && $t !== 'noreply3'));
    $new[] = 'owner:' . $owner;
    if ($tries > 0) $new[] = 'attempts:' . $tries;
    $hit = $tries >= TRIES_LIMIT;
    if ($hit) $new[] = 'noreply3';
    $orig = json_decode((string)$l['tags'], true); if (!is_array($orig)) $orig = [];
    if ($new !== $orig) { $upd->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $l['id']]); $n++; }
    // old leads that were already past 3 tries before this started: tag them quietly (no flood of messages to Monay)
    $recent = $days && max($days) >= date('Y-m-d', strtotime('-2 days'));
    if ($hit && !$was3 && $recent) {   // just reached 3 tries → hand to the account director
        $flagged++;
        $owner = $l['assigned_to'] ?: 'nobody';
        try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name) VALUES (UUID(), ?, 'note', ?, 'System')")
                  ->execute([$l['id'], "Contacted on $tries days with no reply — sent to the account director to decide (No answer, or another account manager)."]); } catch (Throwable $e) {}
        foreach ($directors as $dr) {
            try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'page', 'growth_leads')")
                      ->execute([$dr['email'], "No reply after $tries tries: {$l['name']}", "Owner: $owner. Move it to No answer, or give it to another account manager."]); } catch (Throwable $e) {}
            if (!empty($dr['whatsapp_number'])) sendWhatsAppReply($dr['whatsapp_number'], "Lead with no reply after $tries tries: *{$l['name']}* ({$l['phone']})\nOwner: $owner\nOpen it in the Leads Center to move it to *No answer* or give it to another account manager.");
        }
    }
}
echo date('c') . " leads checked: " . count($leads) . ", updated: $n, sent to account director: $flagged\n";
