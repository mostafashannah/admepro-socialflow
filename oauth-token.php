<?php
// Token endpoint: authorization_code (with PKCE S256) and refresh_token grants.
// The access token is a normal SocialFlow session for that person — the same key mcp.php already accepts.
require_once __DIR__ . '/oauth-lib.php';
oa_cors();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') oa_json(['error' => 'invalid_request'], 405);
$in = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
$grant = (string)($in['grant_type'] ?? '');
$cid = (string)($in['client_id'] ?? '');
if ($cid === '' && !empty($_SERVER['PHP_AUTH_USER'])) $cid = (string)$_SERVER['PHP_AUTH_USER'];   // client_secret_basic
$client = oa_verify($cid, 'client');
if (!$client) oa_json(['error' => 'invalid_client', 'error_description' => 'Unknown client'], 401);
$pdo = authPdo();

function oa_user(PDO $pdo, $uid) {
    $st = $pdo->prepare("SELECT * FROM team_members WHERE id = ? LIMIT 1"); $st->execute([(string)$uid]); $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || in_array($u['status'] ?? '', ['blocked', 'inactive'], true)) oa_json(['error' => 'invalid_grant', 'error_description' => 'This SocialFlow account is not active'], 400);
    return $u;
}
function oa_issue(PDO $pdo, array $u, $cid) {
    $_SERVER['HTTP_USER_AGENT'] = 'Claude connector (MCP)';
    $access = authCreateSession($pdo, 'team', $u, $u['role'] ?? null);
    $refresh = oa_sign(['k' => 'refresh', 'u' => (string)$u['id'], 'c' => hash('sha256', $cid), 'exp' => time() + 180 * 86400, 'n' => bin2hex(random_bytes(6))]);
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Claude connector signed in', 'mcp', 'OAuth token issued', 'success', ?)")->execute([(string)$u['email']]); } catch (Throwable $e) {}
    oa_json(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => AUTH_SESSION_DAYS * 86400, 'refresh_token' => $refresh, 'scope' => 'socialflow']);
}

if ($grant === 'authorization_code') {
    $code = oa_verify((string)($in['code'] ?? ''), 'code');
    if (!$code) oa_json(['error' => 'invalid_grant', 'error_description' => 'Code is invalid or expired'], 400);
    if (!hash_equals((string)$code['c'], hash('sha256', $cid))) oa_json(['error' => 'invalid_grant', 'error_description' => 'Code was issued to another client'], 400);
    if (isset($in['redirect_uri']) && (string)$in['redirect_uri'] !== (string)$code['ru']) oa_json(['error' => 'invalid_grant', 'error_description' => 'redirect_uri mismatch'], 400);
    $verifier = (string)($in['code_verifier'] ?? '');
    if ($verifier === '' || !hash_equals((string)$code['cc'], oa_b64e(hash('sha256', $verifier, true)))) oa_json(['error' => 'invalid_grant', 'error_description' => 'PKCE check failed'], 400);
    oa_issue($pdo, oa_user($pdo, $code['u']), $cid);
}
if ($grant === 'refresh_token') {
    $r = oa_verify((string)($in['refresh_token'] ?? ''), 'refresh');
    if (!$r || !hash_equals((string)$r['c'], hash('sha256', $cid))) oa_json(['error' => 'invalid_grant', 'error_description' => 'Refresh token is invalid or expired'], 400);
    oa_issue($pdo, oa_user($pdo, $r['u']), $cid);
}
oa_json(['error' => 'unsupported_grant_type'], 400);
