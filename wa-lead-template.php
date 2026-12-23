<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // server-only script
// The WhatsApp template for NEW LEAD alerts (used only when the 24-hour window is closed, see waSendLeadAlert in wa-lib.php).
//   php wa-lead-template.php create           sends the template to Meta for approval (once)
//   php wa-lead-template.php status           is it approved?
//   php wa-lead-template.php test 2010xxxxxxx sends a sample to that number
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/growth-lib.php';
require_once __DIR__ . '/wa-lib.php';
$cmd = $argv[1] ?? 'status'; $name = waLeadTemplateName();
if ($name === '') { echo "Lead templates are turned off (WA_LEAD_TEMPLATE is empty in config.php).\n"; exit(1); }
if (!defined('WA_ACCESS_TOKEN') || !WA_ACCESS_TOKEN || !defined('WA_PHONE_ID') || !WA_PHONE_ID) { echo "WA_PHONE_ID / WA_ACCESS_TOKEN are not set in config.php\n"; exit(1); }
if ($cmd === 'test') {
    $to = waIntlNumber($argv[2] ?? ''); if (strlen($to) < 10) { echo "Add the number: php wa-lead-template.php test 2010xxxxxxx\n"; exit(1); }
    [$ok, $code, $res] = waSendLeadTemplate($to, ['client' => 'admepro (test)', 'name' => 'Test lead', 'phone' => '+20 100 000 0000', 'source' => 'website form', 'details' => 'This is a test of the new lead alert.']);
    echo $ok ? "Accepted by WhatsApp. Check the phone.\n" : "Refused (HTTP $code): $res\n"; exit($ok ? 0 : 1);
}
$waba = gWabaId(); if ($waba === '') { echo "Could not find the WhatsApp Business Account. Add WA_WABA_ID to config.php.\n"; exit(1); }
$call = function (string $method, string $path, ?array $body = null) {
    $ch = curl_init('https://graph.facebook.com/v19.0/' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WA_ACCESS_TOKEN, 'Content-Type: application/json']]);
    if ($body) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $r = json_decode((string)curl_exec($ch), true) ?: []; curl_close($ch); return $r;
};
$find = function () use ($call, $waba, $name) {
    $r = $call('GET', "$waba/message_templates?name=" . rawurlencode($name) . '&fields=name,language,status,category,rejected_reason');
    if (isset($r['error'])) { echo 'Meta answered: ' . ($r['error']['message'] ?? 'unknown error') . "\n"; exit(1); }
    foreach ($r['data'] ?? [] as $t) if ($t['name'] === $name && $t['language'] === 'en_US') return $t; return null;
};
$t = $find();
if ($cmd === 'create' && !$t) {
    $r = $call('POST', "$waba/message_templates", ['name' => $name, 'language' => 'en_US', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => WA_LEAD_TEMPLATE_BODY,
        'example' => ['body_text' => [['Bino Bakery', 'Ahmed Ali', '+20 100 123 4567', 'website form', 'Asking about prices for a birthday order']]]]]]);
    if (empty($r['id'])) { echo 'Meta did not accept the template: ' . ($r['error']['error_user_msg'] ?? $r['error']['message'] ?? json_encode($r)) . "\n"; exit(1); }
    echo "Sent to Meta for approval. Status: " . ($r['status'] ?? 'PENDING') . "\n"; exit(0);
}
if (!$t) { echo "The template \"$name\" does not exist yet. Run: php wa-lead-template.php create\n"; exit(1); }
echo "Template \"$name\": {$t['status']} · {$t['category']}" . (!empty($t['rejected_reason']) && $t['rejected_reason'] !== 'NONE' ? " · {$t['rejected_reason']}" : '') . "\n";
if ($t['status'] === 'APPROVED') echo "New lead alerts use it whenever the 24-hour window is closed.\n";
