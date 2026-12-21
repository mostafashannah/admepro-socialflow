<?php
// OAuth 2.1 for the SocialFlow MCP server (phase 2: "Sign in with SocialFlow" for Claude connectors).
// Stateless: client ids, authorization codes and refresh tokens are signed with the server secret,
// so no extra tables are needed. Access tokens are normal SocialFlow sessions (auth_sessions).
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';

function oa_base() { return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com'); }
function oa_secret() { return hash('sha256', 'sf-oauth|' . (defined('API_KEY') ? API_KEY : '') . '|' . (defined('DB_PASS') ? DB_PASS : '')); }
function oa_b64e($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function oa_b64d($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function oa_sign(array $data) { $p = oa_b64e(json_encode($data, JSON_UNESCAPED_SLASHES)); return $p . '.' . oa_b64e(hash_hmac('sha256', $p, oa_secret(), true)); }
function oa_verify($tok, $kind) {
    $parts = explode('.', (string)$tok);
    if (count($parts) !== 2) return null;
    if (!hash_equals(oa_b64e(hash_hmac('sha256', $parts[0], oa_secret(), true)), $parts[1])) return null;
    $d = json_decode((string)oa_b64d($parts[0]), true);
    if (!is_array($d) || ($d['k'] ?? '') !== $kind) return null;
    if (isset($d['exp']) && $d['exp'] < time()) return null;
    return $d;
}
function oa_json($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json'); header('Cache-Control: no-store'); header('Access-Control-Allow-Origin: *');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
}
function oa_cors() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Protocol-Version');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
}
function oa_resource_meta() {
    $b = oa_base();
    return ['resource' => "$b/mcp.php", 'authorization_servers' => [$b], 'scopes_supported' => ['socialflow'], 'bearer_methods_supported' => ['header'], 'resource_name' => 'SocialFlow'];
}
function oa_as_meta() {
    $b = oa_base();
    return [
        'issuer' => $b,
        'authorization_endpoint' => "$b/oauth-authorize.php",
        'token_endpoint' => "$b/oauth-token.php",
        'registration_endpoint' => "$b/oauth-register.php",
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
        'scopes_supported' => ['socialflow'],
        'service_documentation' => "$b/",
    ];
}
// A redirect URI must be https (or a localhost loopback for desktop apps).
function oa_redirect_ok($u) {
    $p = parse_url((string)$u); if (!$p || empty($p['scheme']) || empty($p['host'])) return false;
    if ($p['scheme'] === 'https') return true;
    return $p['scheme'] === 'http' && in_array($p['host'], ['localhost', '127.0.0.1'], true);
}
