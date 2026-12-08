<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
/**
 * notify-rules-lib.php — the admin's control over INTERNAL notifications (Settings → Notifications → Delivery rules).
 * Stored in app_settings.feature_flags.notify_rules:
 *   team_template  bool  send a team member outside WhatsApp's 24h window as the approved template (default OFF)
 *   email_fallback bool  when WhatsApp can't reach a team member, send the same text by email instead (default OFF)
 *   types          {type: "whatsapp" | "wa_template" | "email" | "both" | "off"}  how each kind is sent (default whatsapp)
 *                  wa_template = normal WhatsApp inside the 24h window, the approved template outside it (paid)
 * The kind is worked out from the script that sends it, so every existing sender is covered without changing it.
 * Pro's own chat replies are never touched (a reply to someone who just wrote is always inside the window).
 */

const NR_TYPES = [
    'leads'       => ['label' => 'Leads (new, captured, reassigned, rotation, 3 tries with no reply)', 'files' => ['website-lead.php', 'reply-bot-lib.php', 'lead-rotation-sweep-cron.php', 'pro-leads-lib.php', 'lead-attempts-cron.php']],
    'publishing'  => ['label' => 'Publishing (published, failed, connection problems)', 'files' => ['publish-alert-lib.php', 'token-health-cron.php', 'auto-publish.php']],
    'tasks'       => ['label' => 'Tasks and reminders (due, overdue, Trello)', 'files' => ['wa-reminders-cron.php', 'notification-reminders-cron.php', 'trello-webhook.php']],
    'reports'     => ['label' => 'Daily reports and greetings (daily report, Mai, sales, morning)', 'files' => ['daily-report-cron.php', 'daily-report-lib.php', 'mai-report-lib.php', 'mai-daily-report-cron.php', 'sales-daily-cron.php', 'morning-greeting.php']],
    'recruitment' => ['label' => 'Recruitment (applications, forms)', 'files' => ['imap-recruitment-cron.php', 'recruitment-notify.php', 'mai-form-lib.php']],
    'ai'          => ['label' => 'AI agents (Yahia images, Ziad videos ready)', 'files' => ['higgsfield-wa-cron.php']],
    'app'         => ['label' => 'In-app alerts (assignments, approvals, mentions sent from the app)', 'files' => ['whatsapp.php']],
];

function nr_rules(): array {
    static $r = null; if ($r !== null) return $r;
    $r = ['team_template' => false, 'email_fallback' => false, 'types' => []];
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $raw = $pdo->query("SELECT feature_flags FROM app_settings ORDER BY created_at DESC LIMIT 1")->fetchColumn();
        $ff = json_decode((string)$raw, true) ?: [];
        $nr = is_array($ff['notify_rules'] ?? null) ? $ff['notify_rules'] : [];
        if (array_key_exists('team_template', $nr)) $r['team_template'] = (bool)$nr['team_template'];
        if (array_key_exists('email_fallback', $nr)) $r['email_fallback'] = (bool)$nr['email_fallback'];
        if (is_array($nr['types'] ?? null)) $r['types'] = $nr['types'];
    } catch (Throwable $e) {}
    return $r;
}

/** Which kind of notification this is, from the scripts on the call stack (null = not an internal notification we control). */
function nr_type_from_stack(): ?string {
    $files = array_map(fn($f) => basename($f['file'] ?? ''), debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
    $files[] = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    foreach ($files as $f) foreach (NR_TYPES as $k => $t) if (in_array($f, $t['files'], true)) return $k;
    return null;
}

/** "whatsapp" | "email" | "both" | "off" for this kind. */
function nr_channel(?string $type): string {
    if ($type === null) return 'whatsapp';
    $c = nr_rules()['types'][$type] ?? 'whatsapp';
    return in_array($c, ['whatsapp', 'wa_template', 'email', 'both', 'off'], true) ? $c : 'whatsapp';
}

/** Team member's email for a WhatsApp number (last 9 digits), or null. */
function nr_team_email(string $to): ?string {
    $tail = substr(preg_replace('/\D/', '', $to), -9); if (strlen($tail) < 8) return null;
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $st = $pdo->prepare("SELECT email FROM team_members WHERE status = 'active' AND REPLACE(REPLACE(REPLACE(COALESCE(whatsapp_number,''),'+',''),' ',''),'-','') LIKE ? LIMIT 1");
        $st->execute(['%' . $tail]); $e = $st->fetchColumn();
        return $e ? (string)$e : null;
    } catch (Throwable $e) { return null; }
}

/** Sends a WhatsApp-style text as a plain email to a team member. */
function nr_send_email(string $to, string $body): bool {
    $email = nr_team_email($to); if (!$email) return false;
    if (!function_exists('authSendMail')) require_once __DIR__ . '/auth-lib.php';
    $first = trim(strtok(preg_replace('/[*_~]/', '', $body), "\n")) ?: 'SocialFlow notification';
    $html = '<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#111">' . nl2br(htmlspecialchars(preg_replace('/[*_~]/', '', $body), ENT_QUOTES, 'UTF-8')) . '</div>';
    try { return (bool)authSendMail($email, mb_substr($first, 0, 120), $html); } catch (Throwable $e) { return false; }
}

/** Use the team template for this kind when the 24h window is closed? */
function nr_use_template(string $ch): bool { return $ch === 'wa_template' || nr_rules()['team_template']; }
