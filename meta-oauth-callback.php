<?php
// ================================================================
// SocialFlow — Step 2 of the Instagram "Connect" flow (Instagram API
// with Instagram login). Instagram redirects here with ?code=...&
// state=... after the user approves the login dialog from
// meta-oauth-start.php. We exchange the code for a short-lived token,
// exchange that for a long-lived token (~60 days), fetch the
// connected account's id/username, then postMessage the result back
// to the opener window (Settings → Integrations) and close the popup.
// ================================================================

require_once __DIR__ . '/config.php';

function redact_secrets($str) {
    $str = preg_replace('/((?:client_secret|access_token)=)[^&"\s]+/', '$1[REDACTED]', (string)$str);
    // also tokens inside JSON replies, e.g. "access_token": "IGAA..."
    return preg_replace('/("(?:access_token|client_secret|refresh_token)"\s*:\s*")[^"]+/', '$1[REDACTED]', $str);
}

function ig_post($url, $fields) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        // Passing an array here makes PHP-cURL send multipart/form-data, which
        // graph.instagram.com's /access_token endpoint fails to parse (it returns
        // a generic "Unsupported request - method type" error instead of a real
        // one). Force application/x-www-form-urlencoded by pre-encoding the body.
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    error_log("ig_post " . redact_secrets($url) . " -> HTTP {$httpCode} raw=" . redact_secrets(substr((string)$res, 0, 1000)));
    if ($err) return [null, "cURL error: {$err}"];
    $data = json_decode($res, true);
    if (isset($data['error_message'])) return [null, $data['error_message']];
    if (isset($data['error'])) return [null, is_array($data['error']) ? ($data['error']['message'] ?? 'Unknown error') : $data['error']];
    return [$data, null];
}

function ig_get($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    error_log("ig_get " . redact_secrets($url) . " -> HTTP {$httpCode} raw=" . redact_secrets(substr((string)$res, 0, 1000)));
    if ($err) return [null, "cURL error: {$err}"];
    $data = json_decode($res, true);
    if (isset($data['error'])) return [null, is_array($data['error']) ? ($data['error']['message'] ?? 'Unknown error') : $data['error']];
    return [$data, null];
}

// redact_secrets() above only matches "key=value" query-string style text —
// it never matched here since json_encode() produces "key":"value", not
// "key=value", so every Page access token was still logged in plaintext
// despite the call looking like a safeguard. Redact the array itself first.
function redactTokenFields($value) {
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) { $out[$k] = ($k === 'access_token') ? '[REDACTED]' : redactTokenFields($v); }
        return $out;
    }
    return $value;
}

function finish($ok, $payload) {
    error_log('meta-oauth-callback finish: ok=' . ($ok ? '1' : '0') . ' payload=' . json_encode(redactTokenFields($payload)));
    header('Content-Type: text/html; charset=UTF-8');
    $json = json_encode(array_merge(['type' => 'meta_oauth_result', 'ok' => $ok], $payload));
    echo "<!DOCTYPE html><html><body><script>
        if (window.opener) { window.opener.postMessage(" . $json . ", window.location.origin); }
        window.close();
    </script><p>You can close this window.</p></body></html>";
    exit;
}

$state = $_GET['state'] ?? '';
$cookieState = $_COOKIE['ig_oauth_state'] ?? '';
if (!$state || !$cookieState || !hash_equals($cookieState, $state)) {
    finish(false, ['error' => 'Invalid or expired login attempt. Please try connecting again.']);
}
setcookie('ig_oauth_state', '', ['expires' => time() - 3600, 'path' => '/']);

if (!empty($_GET['error'])) {
    finish(false, ['error' => $_GET['error_description'] ?? $_GET['error']]);
}

$code = $_GET['code'] ?? '';
if (!$code) {
    finish(false, ['error' => 'No authorization code received from Instagram.']);
}
// Instagram sometimes appends "#_" to the code in the redirect.
$code = rtrim($code, '#_');

$origin = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
$redirectUri = $origin . '/meta-oauth-callback.php';

// Step 1: exchange code for a short-lived access token
[$tokenResp, $err] = ig_post('https://api.instagram.com/oauth/access_token', [
    'client_id'     => INSTAGRAM_APP_ID,
    'client_secret' => INSTAGRAM_APP_SECRET,
    'grant_type'    => 'authorization_code',
    'redirect_uri'  => $redirectUri,
    'code'          => $code,
]);
if ($err || empty($tokenResp['access_token'])) {
    // Show Instagram's own reason (e.g. code already used, redirect mismatch, account not allowed) instead of a generic line.
    $igWhy = is_array($tokenResp) ? ($tokenResp['error_message'] ?? ($tokenResp['error']['message'] ?? ($tokenResp['error_description'] ?? ''))) : '';
    finish(false, ['error' => 'Token exchange failed: ' . ($err ?: ($igWhy !== '' ? $igWhy : 'no access_token in response'))]);
}
$shortToken = $tokenResp['access_token'];
$igUserId   = $tokenResp['user_id'] ?? '';

// Step 2: exchange for a long-lived access token (~60 days). This endpoint
// only works as GET with every param in the query string (including
// access_token) — POST always fails with a generic "object does not exist"
// error because Graph's router can't find access_token in the URL/query.
[$longResp, $err] = ig_get('https://graph.instagram.com/access_token?' . http_build_query([
    'grant_type'    => 'ig_exchange_token',
    'client_secret' => INSTAGRAM_APP_SECRET,
    'access_token'  => $shortToken,
]));
$longToken = $longResp['access_token'] ?? $shortToken;

// Step 3: fetch the connected account's id/username. "user_id" here is the
// legacy Instagram-Business-Account ID — confirmed via live API testing to be
// exactly the ID Meta's webhook payload sends as entry.id, which differs from
// "id" (the Instagram-Login-scoped ID) for the very same account. Both are
// genuine, just different ID spaces; storing both lets the webhook handler
// match on whichever one Meta actually sends.
[$meResp, $err] = ig_get('https://graph.instagram.com/v21.0/me?' . http_build_query([
    'fields'       => 'id,user_id,username,account_type',
    'access_token' => $longToken,
]));
// The pinned API version can be retired by Meta ("Unsupported request"); retry without a version, then with the
// short-lived token, before giving up.
if ($err) {
    $err0 = $err;
    foreach ([['https://graph.instagram.com/me', $longToken, 'id,user_id,username,account_type'], ['https://graph.instagram.com/me', $shortToken, 'id,user_id,username,account_type'],
              ['https://graph.instagram.com/me', $longToken, 'id,username'], ['https://graph.instagram.com/' . rawurlencode((string)$igUserId), $longToken, 'id,username']] as [$__u, $__t, $__f]) {
        [$meResp, $err] = ig_get($__u . '?' . http_build_query(['fields' => $__f, 'access_token' => $__t]));
        if (!$err) { if ($__t === $shortToken) $longToken = $shortToken; break; }
    }
    if ($err) finish(false, ['error' => 'Could not fetch Instagram account info: ' . $err0 . ' — Instagram accepted the login but will not share the account — if the Meta app is not live, add this Instagram account as an Instagram Tester (Meta developer dashboard → App roles) and accept the invite in Instagram.']);
}

$accountId = $meResp['id'] ?? $igUserId;
$accountIdAlt = $meResp['user_id'] ?? null;

// Step 4: subscribe this account to webhook delivery. App-level webhook config
// (Callback URL + Verify Token + field subscription) only registers the app with
// Meta — each connected account must separately opt in to receive events, or no
// webhook POSTs will ever arrive for it.
$subscribeWarning = null;
if ($accountId) {
    [$subResp, $subErr] = ig_post("https://graph.instagram.com/v21.0/{$accountId}/subscribed_apps", [
        'subscribed_fields' => 'messages,comments',
        'access_token'      => $longToken,
    ]);
    if ($subErr || empty($subResp['success'])) {
        error_log("meta-oauth-callback: subscribed_apps FAILED for IG account {$accountId}: " . ($subErr ?: json_encode($subResp)));
        $subscribeWarning = 'Connected, but webhook subscription for DMs/comments failed: ' . ($subErr ?: 'unknown error') . '. Messages may not arrive in the inbox until this is fixed.';
    }
}

finish(true, ['accounts' => [[
    'id'           => $accountId,
    'id_alt'       => $accountIdAlt,
    'username'     => $meResp['username'] ?? '',
    'account_type' => $meResp['account_type'] ?? '',
    'access_token' => $longToken,
]], 'warning' => $subscribeWarning]);
