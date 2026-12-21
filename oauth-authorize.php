<?php
// "Sign in with SocialFlow" — the page Claude opens when someone adds the SocialFlow connector.
// GET: shows sign-in (if needed) + permission screen. POST (from that page): issues the authorization code.
require_once __DIR__ . '/oauth-lib.php';

$p = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET;
$client = oa_verify((string)($p['client_id'] ?? ''), 'client');
$ru = (string)($p['redirect_uri'] ?? '');
$bad = '';
if (!$client) $bad = 'This app is not registered with SocialFlow.';
elseif (!in_array($ru, (array)$client['r'], true)) $bad = 'The return address does not match this app.';
elseif (($p['response_type'] ?? 'code') !== 'code') $bad = 'Unsupported request.';
elseif (empty($p['code_challenge']) || ($p['code_challenge_method'] ?? '') !== 'S256') $bad = 'This request is missing its security check (PKCE).';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json');
    if ($bad) oa_json(['error' => $bad], 400);
    $sep = (strpos($ru, '?') === false ? '?' : '&');
    $state = isset($p['state']) ? '&state=' . rawurlencode((string)$p['state']) : '';
    if (($p['decision'] ?? '') !== 'allow') oa_json(['redirect' => $ru . $sep . 'error=access_denied' . $state]);
    $AUTH = authResolve();   // the person's SocialFlow session, sent as X-SF-Session by the page
    if (($AUTH['kind'] ?? '') !== 'session' || ($AUTH['session']['user_type'] ?? '') !== 'team') oa_json(['error' => 'Please sign in again.'], 401);
    $code = oa_sign(['k' => 'code', 'u' => (string)$AUTH['session']['user_id'], 'c' => hash('sha256', (string)$p['client_id']), 'ru' => $ru, 'cc' => (string)$p['code_challenge'], 'exp' => time() + 300, 'n' => bin2hex(random_bytes(6))]);
    oa_json(['redirect' => $ru . $sep . 'code=' . rawurlencode($code) . $state]);
}

$appName = htmlspecialchars((string)($client['n'] ?? 'Claude'));
$params = json_encode(array_intersect_key($p, array_flip(['client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'response_type', 'scope'])), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in with SocialFlow</title>
<link rel="icon" href="/sf-favicon.svg">
<style>
:root{--bg:#f5f5f7;--card:#fff;--text:#111;--muted:#6b7280;--border:#e5e7eb;--red:#d90b2c}
@media (prefers-color-scheme:dark){:root{--bg:#0b0b0f;--card:#16161c;--text:#f5f5f7;--muted:#9ca3af;--border:#2a2a33}}
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg);color:var(--text);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Inter,sans-serif;padding:16px}
.card{width:100%;max-width:400px;background:var(--card);border:1px solid var(--border);border-radius:20px;padding:28px;box-shadow:0 20px 50px rgba(0,0,0,.08)}
.logos{display:flex;align-items:center;justify-content:center;gap:12px;margin-bottom:18px}
.logos img{width:48px;height:48px;border-radius:12px}.logos .dots{color:var(--muted);letter-spacing:3px}
.app{width:48px;height:48px;border-radius:12px;background:#d97757;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:20px}
h1{font-size:19px;text-align:center;margin:0 0 6px}p.sub{font-size:13px;color:var(--muted);text-align:center;margin:0 0 20px;line-height:1.5}
label{font-size:12px;font-weight:600;display:block;margin:12px 0 6px}input{width:100%;padding:11px 12px;border-radius:10px;border:1px solid var(--border);background:transparent;color:var(--text);font-size:14px}
button{width:100%;padding:12px;border-radius:999px;border:none;font-weight:700;font-size:14px;cursor:pointer;margin-top:16px}
.primary{background:var(--text);color:var(--bg)}.ghost{background:transparent;color:var(--muted);border:1px solid var(--border);margin-top:8px}
ul{font-size:13px;line-height:1.7;padding-left:18px;margin:8px 0 4px;color:var(--text)}.who{font-size:13px;text-align:center;margin-bottom:4px}
.err{color:#ef4444;font-size:12px;margin-top:10px;text-align:center;min-height:16px}.foot{font-size:11px;color:var(--muted);text-align:center;margin-top:16px}
.hidden{display:none}
</style></head><body>
<div class="card">
  <div class="logos"><div class="app"><?= $appName === 'Claude' || stripos($appName, 'claude') !== false ? '✳' : htmlspecialchars(mb_substr($appName, 0, 1)) ?></div><span class="dots">• • •</span><img src="/icon-180.png" alt="SocialFlow"></div>
<?php if ($bad): ?>
  <h1>Can't connect</h1><p class="sub"><?= htmlspecialchars($bad) ?></p>
<?php else: ?>
  <div id="login">
    <h1>Sign in to SocialFlow</h1><p class="sub"><?= $appName ?> wants to connect to your SocialFlow account.</p>
    <label>Email</label><input id="email" type="email" autocomplete="username">
    <label>Password</label><input id="pw" type="password" autocomplete="current-password">
    <div id="codebox" class="hidden"><label>Code we emailed you</label><input id="code" inputmode="numeric" autocomplete="one-time-code"></div>
    <button class="primary" id="signin">Sign in</button>
    <div class="err" id="err1"></div>
  </div>
  <div id="consent" class="hidden">
    <h1>Allow <?= $appName ?>?</h1>
    <p class="who" id="who"></p>
    <p class="sub"><?= $appName ?> will be able to use SocialFlow as you — only what your role can already see and do:</p>
    <ul><li>Read your tasks, clients, leads and approvals</li><li>Create tasks, comments, leads and transactions</li><li>Approve or reject requests, check in and out</li></ul>
    <button class="primary" id="allow">Allow</button>
    <button class="ghost" id="deny">Cancel</button>
    <div class="err" id="err2"></div>
  </div>
<?php endif; ?>
  <p class="foot">SocialFlow by admepro · You can disconnect any time from Claude's settings.</p>
</div>
<?php if (!$bad): ?>
<script>
const P = <?= $params ?>;
let key = ""; try { key = localStorage.getItem("sf_session") || ""; } catch (e) {}
let challenge = null;
const $ = id => document.getElementById(id);
async function who() {
  if (!key) return null;
  try { const r = await fetch("/island.php?me=1", { headers: { "X-SF-Session": key } }); if (!r.ok) return null; const u = await r.json(); return u && u.email ? u : null; } catch (e) { return null; }
}
async function showConsent() {
  const u = await who();
  if (!u) { $("login").classList.remove("hidden"); $("consent").classList.add("hidden"); return; }
  $("who").textContent = "Signed in as " + (u.name || u.email) + " · " + u.email;
  $("login").classList.add("hidden"); $("consent").classList.remove("hidden");
}
$("signin").onclick = async () => {
  $("err1").textContent = ""; $("signin").disabled = true;
  try {
    let r, j;
    if (challenge) { r = await fetch("/auth.php?action=verify", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ challenge, code: $("code").value.trim() }) }); }
    else { r = await fetch("/auth.php?action=login", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ email: $("email").value.trim(), password: $("pw").value, mode: "team" }) }); }
    j = await r.json();
    if (j.need_code) { challenge = j.challenge; $("codebox").classList.remove("hidden"); $("err1").textContent = "We emailed a code to " + (j.email_hint || "you") + "."; }
    else if (j.token) { key = j.token; try { localStorage.setItem("sf_session", key); if (j.user) localStorage.setItem("sf_user", JSON.stringify(j.user)); } catch (e) {} await showConsent(); }
    else $("err1").textContent = j.error || "Could not sign in";
  } catch (e) { $("err1").textContent = "Could not sign in"; }
  $("signin").disabled = false;
};
async function decide(d) {
  $("err2").textContent = "";
  try {
    const r = await fetch(location.pathname, { method: "POST", headers: { "Content-Type": "application/json", "X-SF-Session": key }, body: JSON.stringify(Object.assign({}, P, { decision: d })) });
    const j = await r.json();
    if (j.redirect) { location.href = j.redirect; return; }
    if (r.status === 401) { key = ""; return showConsent(); }
    $("err2").textContent = j.error || "Something went wrong";
  } catch (e) { $("err2").textContent = "Something went wrong"; }
}
$("allow").onclick = () => decide("allow");
$("deny").onclick = () => decide("deny");
showConsent();
</script>
<?php endif; ?>
</body></html>
