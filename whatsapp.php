<?php
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, apikey, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") { http_response_code(200); exit; }
if ($_SERVER["REQUEST_METHOD"] !== "POST")    { http_response_code(405); echo json_encode(["error"=>"Method not allowed"]); exit; }

// Same shared-key check as api.php — internal-only endpoint (only ever
// called from the logged-in app), but had no server-side auth of its own.
$providedKey = $_SERVER['HTTP_APIKEY'] ?? '';
if (!$providedKey && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $providedKey = preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION']);
}
if (!authTeamOk(false)) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid or missing API key']);
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
$to   = trim($data["to"]   ?? "");
$body = trim($data["body"] ?? "");

if (!$to || !$body) {
    http_response_code(400);
    echo json_encode(["error" => "Missing 'to' or 'body'"]);
    exit;
}

// Normalise number: strip spaces/dashes, ensure leading +
$to = preg_replace('/[\s\-\(\)]+/', '', $to);
if (!str_starts_with($to, '+')) $to = '+' . $to;
// Remove non-digit chars except leading +
$to = '+' . preg_replace('/\D/', '', $to);

$phone_id     = defined('WA_PHONE_ID')     ? WA_PHONE_ID     : "";
$wa_token     = defined('WA_ACCESS_TOKEN') ? WA_ACCESS_TOKEN : "";

if (!$phone_id || !$wa_token) {
    http_response_code(503);
    echo json_encode(["error" => "WhatsApp not configured (WA_PHONE_ID / WA_ACCESS_TOKEN missing)"]);
    exit;
}

// Admin's delivery rules for in-app alerts (Settings → Notifications → Delivery rules).
require_once __DIR__ . '/notify-rules-lib.php';
$nrCh = nr_channel('app');
if ($nrCh === 'off') { echo json_encode(['skipped' => 'in-app WhatsApp alerts are turned off in Settings']); exit; }
if ($nrCh === 'email' || $nrCh === 'both') { $mailed = nr_send_email($to, $body); if ($nrCh === 'email') { echo json_encode(['sent_by' => 'email', 'ok' => $mailed]); exit; } }
// Team member outside WhatsApp's 24h window → send as the approved team template (only when the admin allows templates).
require_once __DIR__ . '/wa-lib.php';
if (nr_use_template($nrCh) && waIsTeamNumber(authPdo(), $to) && !waWindowOpen(authPdo(), $to)) {
    [$tok, $tstatus, $tres] = waSendTeamTemplate($to, $body);
    if ($tok) { http_response_code($tstatus); echo $tres; exit; }
}
// Team member who hasn't messaged in 24 hours and no template: Meta accepts the message and drops it later (error 131047).
// Don't send it; email it when "Email when WhatsApp can't reach someone" is on. Same rule as sendWhatsAppReply() in pro-lib.php.
if (waIsTeamNumber(authPdo(), $to) && !waWindowOpen(authPdo(), $to)) {
    $how = nr_rules()['email_fallback'] && nr_send_email($to, $body) ? 'emailed' : 'skipped';
    try { authPdo()->prepare("INSERT INTO whatsapp_send_log (to_number, body_preview, status, http_status, error_message) VALUES (?, ?, ?, 0, '24-hour window closed')")->execute([$to, mb_substr($body, 0, 200), $how]); } catch (Throwable $e) {}
    echo json_encode($how === 'emailed' ? ['sent_by' => 'email', 'ok' => true] : ['skipped' => 'This person has not messaged the WhatsApp number in 24 hours']);
    exit;
}

$endpoint = "https://graph.facebook.com/v19.0/{$phone_id}/messages";
$payload  = json_encode([
    "messaging_product" => "whatsapp",
    "to"                => $to,
    "type"              => "text",
    "text"              => ["body" => $body],
]);

$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_HTTPHEADER     => [
        "Content-Type: application/json",
        "Authorization: Bearer {$wa_token}",
    ],
]);

$response  = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err  = curl_error($ch);
curl_close($ch);

if ($curl_err) {
    http_response_code(502);
    echo json_encode(["error" => "cURL error: {$curl_err}"]);
    exit;
}

// Outside WhatsApp's 24h window: resend to TEAM members as the approved template.
if (($http_code < 200 || $http_code >= 300)) {
    require_once __DIR__ . '/wa-lib.php';
    if (waIsWindowError($http_code, $response) && waIsTeamNumber(authPdo(), $to)) {
        if (nr_use_template($nrCh)) {
            [$tok, $tstatus, $tres] = waSendTeamTemplate($to, $body);
            if ($tok) { $http_code = $tstatus; $response = $tres; }
        } elseif (nr_rules()['email_fallback'] && in_array($nrCh, ['whatsapp', 'wa_template'], true) && nr_send_email($to, $body)) {
            $http_code = 200; $response = json_encode(['sent_by' => 'email', 'reason' => 'WhatsApp window closed and templates are off']);
        }
    }
}

http_response_code($http_code);
echo $response;
