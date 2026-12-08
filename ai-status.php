<?php
// Admin: which AI / messaging services are set up on the server (never returns any key).
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || ($a['session']['role'] ?? '') !== 'admin') { http_response_code(403); echo '{"error":"admin only"}'; exit; }
$set = fn($c) => defined($c) && constant($c) !== '' && constant($c) !== null;
echo json_encode([
    'claude'     => $set('ANTHROPIC_API_KEY'),
    'openai'     => $set('OPENAI_API_KEY'),
    'higgsfield' => $set('HIGGSFIELD_KEY') || (string)getenv('HF_KEY') !== '',
    'resend'     => $set('RESEND_API_KEY'),
    'whatsapp'   => $set('WA_PHONE_ID') && $set('WA_ACCESS_TOKEN'),
    'waba'       => $set('WA_WABA_ID'),
]);
