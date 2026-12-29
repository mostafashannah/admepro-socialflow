<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
// Karim (AI sales agent) re-engages "No answer" leads, slowly and politely:
//   day 7 in No answer  → WhatsApp template lead_followup
//   day 14              → a short personal email written by Karim (only if we have an email)
//   day 30              → WhatsApp template lead_last_check ("should we close your request?")
//   day 37, no reply    → moved to Dead
// Max 2 WhatsApp messages per lead, ≥ 2 weeks apart, Sun–Thu 11:00–19:00 Cairo, max 20 WhatsApp a day.
// A reply stops everything: the lead goes back to Contacted and to the account director (Monay) to assign.
// "stop" / "not interested" → Dead, never messaged again.
// State lives in the lead's tags:  na_since:YYYY-MM-DD   nurture:N:YYYY-MM-DD (last step done)   nurture_stop
const NURTURE_STOP_RE = '/^\s*(stop|unsubscribe|not interested|no thanks?|لا ?شكرا|لا شكراً|مش مهتم|مش عايز|الغاء|إلغاء|ايقاف|إيقاف)\s*[.!]*\s*$/iu';

function nurture_tags($lead): array { $t = json_decode((string)($lead['tags'] ?? ''), true); return is_array($t) ? $t : []; }
function nurture_tag(array $tags, string $prefix): ?string { foreach ($tags as $t) if (str_starts_with((string)$t, $prefix)) return substr((string)$t, strlen($prefix)); return null; }
function nurture_without(array $tags, array $prefixes): array { return array_values(array_filter($tags, function ($t) use ($prefixes) { foreach ($prefixes as $p) if (str_starts_with((string)$t, $p)) return false; return true; })); }
function nurture_note(PDO $pdo, string $leadId, string $type, string $text): void {
    try { $pdo->prepare("INSERT INTO lead_activities (id, lead_id, type, content, author_name, author_email) VALUES (UUID(), ?, ?, ?, 'Karim (Sales)', 'karim@ai.socialflow')")->execute([$leadId, $type, $text]); } catch (Throwable $e) {}
}
function nurture_directors(PDO $pdo): array {
    return $pdo->query("SELECT name, email, whatsapp_number FROM team_members WHERE role = 'account_director' AND (status IS NULL OR status <> 'inactive')")->fetchAll(PDO::FETCH_ASSOC);
}

/** Called by the Pro WhatsApp webhook for a NON-team number. Returns true when it was a lead Karim is following up (handled here). */
function nurture_on_reply(PDO $pdo, string $from, string $text): bool {
    $d = preg_replace('/\D/', '', $from); if (strlen($d) < 8) return false;
    $st = $pdo->prepare("SELECT id, name, phone, tags, assigned_to, status FROM leads WHERE REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-','') LIKE ? AND status IN ('no_answer','closed_lost') ORDER BY created_at DESC LIMIT 1");
    $st->execute(['%' . substr($d, -9)]); $lead = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lead) return false;
    $tags = nurture_tags($lead);
    try { $pdo->prepare("INSERT INTO customer_messages (client_id, client_name, channel, customer_id, customer_name, direction, message_text, sent_by, thread_status) VALUES ('', 'admepro', 'whatsapp', ?, ?, 'in', ?, 'customer', 'open')")->execute(['+' . $d, $lead['name'], $text]); } catch (Throwable $e) {}
    $wasStatus = $lead['status']; $byKarim = in_array(true, array_map(fn($t) => str_starts_with((string)$t, 'nurture:'), $tags), true);
    if ($byKarim && preg_match(NURTURE_STOP_RE, $text)) {
        $new = nurture_without($tags, ['nurture:', 'na_since:']); $new[] = 'nurture_stop';
        $pdo->prepare("UPDATE leads SET status = 'dead', tags = ? WHERE id = ?")->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $lead['id']]);
        nurture_note($pdo, $lead['id'], 'status_change', "Replied \"$text\" to Karim's follow-up — moved to Dead and won't be messaged again.");
        sendWhatsAppReply($from, preg_match('/\p{Arabic}/u', $text) ? 'تمام، مش هنبعتلك تاني. شكراً لوقتك.' : "Understood — we won't message you again. Thank you.");
        return true;
    }
    $new = nurture_without($tags, ['nurture:', 'na_since:', 'attempts:', 'noreply3', 'reset:']); $new[] = 'reset:' . date('Y-m-d H:i:s');
    // Rule: a Lost / No answer lead that writes again comes back as NEW.
    $pdo->prepare("UPDATE leads SET status = 'new', tags = ? WHERE id = ?")->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $lead['id']]);
    nurture_note($pdo, $lead['id'], 'status_change', "Came back! Sent a new message while in " . ($wasStatus === 'closed_lost' ? 'Lost' : 'No answer') . ": \"" . mb_substr($text, 0, 300) . "\" — moved to New and sent to the account director to assign.");
    foreach (nurture_directors($pdo) as $dr) {
        try { $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'page', 'growth_leads')")
                  ->execute([$dr['email'], "Lead is back: {$lead['name']}", "Replied to Karim's follow-up: \"" . mb_substr($text, 0, 160) . "\". Assign it to an account manager."]); } catch (Throwable $e) {}
        if (!empty($dr['whatsapp_number'])) sendWhatsAppReply($dr['whatsapp_number'], "*Lead is back:* {$lead['name']} ({$lead['phone']}) replied to Karim's follow-up:\n\"" . mb_substr($text, 0, 300) . "\"\nPrevious owner: " . ($lead['assigned_to'] ?: 'none') . "\nIt's in Contacted — open the Leads Center and assign it.");
    }
    sendWhatsAppReply($from, preg_match('/\p{Arabic}/u', $text) ? 'أهلاً بيك! حد من فريق admepro هيتواصل معاك قريب جداً.' : 'Great to hear from you! Someone from the admepro team will contact you very soon.');
    return true;
}
