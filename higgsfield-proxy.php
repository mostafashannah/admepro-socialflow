<?php
// Browser → Higgsfield (key stays on the server).  ?mode=ping | create (POST {kind,prompt,aspect_ratio,image_url,duration}) | status&status_url=…
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/higgsfield-lib.php';
header('Content-Type: application/json');
if (!authResolve()) { http_response_code(401); echo json_encode(['error' => 'Not signed in']); exit; }
$mode = $_GET['mode'] ?? 'ping';
if ($mode === 'ping') { echo json_encode(['connected' => hf_configured()]); exit; }
if ($mode === 'create') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $kind = ($in['kind'] ?? '') === 'video' ? 'video' : 'image';
    $r = hf_submit($kind, $in);
    if (isset($r['error'])) http_response_code(502);
    echo json_encode($r); exit;
}
if ($mode === 'status') { echo json_encode(hf_status((string)($_GET['status_url'] ?? ''))); exit; }
http_response_code(400); echo json_encode(['error' => 'unknown mode']);
