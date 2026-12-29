<?php
// Dynamic client registration (RFC 7591). The client id is a signed record of the client's redirect URIs.
require_once __DIR__ . '/oauth-lib.php';
oa_cors();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') oa_json(['error' => 'invalid_request', 'error_description' => 'POST required'], 405);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$uris = array_values(array_filter((array)($in['redirect_uris'] ?? []), 'is_string'));
if (!$uris) oa_json(['error' => 'invalid_redirect_uri', 'error_description' => 'redirect_uris is required'], 400);
foreach ($uris as $u) if (!oa_redirect_ok($u)) oa_json(['error' => 'invalid_redirect_uri', 'error_description' => "Not allowed: $u"], 400);
$name = mb_substr((string)($in['client_name'] ?? 'Claude'), 0, 80);
$cid = oa_sign(['k' => 'client', 'r' => $uris, 'n' => $name, 'iat' => time()]);
oa_json([
    'client_id' => $cid, 'client_id_issued_at' => time(), 'client_name' => $name, 'redirect_uris' => $uris,
    'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
], 201);
