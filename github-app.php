<?php
/**
 * github-app.php — connects SocialFlow to GitHub once, for every website repo (Website → Client sites). Admins only.
 *   GET  ?action=status            is the app created / installed
 *   POST ?action=start             the form GitHub needs to create the app (name, permissions, where to come back)
 *   GET  ?code=…&state=…           GitHub comes back here after the app is created: the key is saved on the server, then on to "Install"
 *   GET  ?action=repos             all repos + which client each one is linked to + a suggested client for the rest
 *   GET  ?action=read&repo=…       the words of one website, read from its repo (to fill in a new client)
 *   POST ?action=link  {links:[{repo, client_id, site?}]}   links repos to clients (makes or updates each client's Website integration)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/github-app-lib.php';
header('Cache-Control: no-store');

function gaOut(int $code, array $p): void { http_response_code($code); header('Content-Type: application/json'); echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function gaPage(string $title, string $msg): void {
    http_response_code(400); header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>SocialFlow</title><body style="font-family:-apple-system,sans-serif;max-width:480px;margin:15vh auto;padding:0 20px"><h2>' . htmlspecialchars($title) . '</h2><p>' . htmlspecialchars($msg) . '</p><p><a href="/#website">Back to SocialFlow</a></p>'; exit;
}
function gaState(string $data): string { return gha_b64(hash_hmac('sha256', 'state|' . $data, gha_secret(), true)); }

/* Back from GitHub. A page load carries no SocialFlow session, so the state (made for a signed-in admin, 1 hour, one use) is the proof. */
if (isset($_GET['code'], $_GET['state'])) {
    [$exp, $nonce, $sig] = array_pad(explode('.', (string)$_GET['state'], 3), 3, '');
    if (!hash_equals(gaState("$exp.$nonce"), $sig) || (int)$exp < time()) gaPage('This link has expired', 'Go back to Website → Client sites and press "Connect GitHub" again.');
    $pending = json_decode((string)@file_get_contents(gha_dir() . '/pending.json'), true);
    if (!hash_equals((string)($pending['nonce'] ?? ''), $nonce) || $nonce === '') gaPage('This link was already used', 'Go back to Website → Client sites and press "Connect GitHub" again.');
    @unlink(gha_dir() . '/pending.json');
    [$c, $r] = gha_api('POST', '/app-manifests/' . rawurlencode((string)$_GET['code']) . '/conversions', null);
    if ($c !== 201 || empty($r['pem'])) gaPage('GitHub did not finish creating the app', "GitHub answered with HTTP $c. Press \"Connect GitHub\" again.");
    if (!gha_write('app.json', ['id' => (int)$r['id'], 'slug' => (string)$r['slug'], 'owner' => (string)($r['owner']['login'] ?? ''), 'html_url' => (string)($r['html_url'] ?? ''), 'pem' => (string)$r['pem'], 'created_at' => gmdate('c')])) gaPage('The key could not be saved', 'The server folder for the GitHub key is not writable. Delete the new app on GitHub, fix the folder and try again.');
    header('Location: https://github.com/apps/' . rawurlencode((string)$r['slug']) . '/installations/new', true, 302); exit;
}

$a = authResolve(); $s = $a['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team' || ($s['role'] ?? '') !== 'admin') gaOut(403, ['error' => 'Admins only']);
$pdo = authPdo(); $who = (string)($s['email'] ?? 'admin');
$action = (string)($_GET['action'] ?? ''); $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $post ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];
$cfg = gha_config();

if ($action === 'status') {
    $dirOk = is_dir(gha_dir()) && is_writable(gha_dir());
    if (!$cfg) gaOut(200, ['created' => false, 'folder_ready' => $dirOk, 'folder' => gha_dir()]);
    $i = gha_installation($cfg);
    gaOut(200, ['created' => true, 'folder_ready' => $dirOk, 'folder' => gha_dir(), 'slug' => $cfg['slug'], 'installed' => $i && !isset($i['error']), 'error' => $i['error'] ?? null, 'account' => $i['account'] ?? null,
        'all_repos' => ($i['selection'] ?? '') === 'all', 'manage_url' => $i['url'] ?? null, 'install_url' => 'https://github.com/apps/' . $cfg['slug'] . '/installations/new']);
}

if ($action === 'start' && $post) {
    if (!is_dir(gha_dir()) || !is_writable(gha_dir())) gaOut(409, ['error' => 'The server folder for the GitHub key is missing. Run the setup command first.']);
    $nonce = bin2hex(random_bytes(12)); $d = (time() + 3600) . '.' . $nonce;
    if (!gha_write('pending.json', ['nonce' => $nonce])) gaOut(500, ['error' => 'Could not write to the server folder for the GitHub key.']);
    $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'socialflow.admepro.com');
    gaOut(200, ['url' => 'https://github.com/settings/apps/new?state=' . rawurlencode($d . '.' . gaState($d)), 'manifest' => json_encode([
        'name' => 'SocialFlow Admepro ' . substr($nonce, 0, 4), 'url' => $base, 'redirect_url' => $base . '/github-app.php', 'setup_url' => $base . '/#website', 'public' => false,
        'description' => 'Lets SocialFlow manage the websites Admepro builds.', 'hook_attributes' => ['url' => $base . '/github-app.php', 'active' => false],
        'default_permissions' => ['contents' => 'write', 'metadata' => 'read'], 'default_events' => []], JSON_UNESCAPED_SLASHES)]);
}

if (!$cfg) gaOut(409, ['error' => 'GitHub is not connected yet.']);
$integrations = fn() => $pdo->query("SELECT id, client_id, client_name, status, credentials FROM integrations WHERE app_key = 'website' AND client_id IS NOT NULL AND client_id <> '' ORDER BY (status = 'active') DESC, created_at")->fetchAll(PDO::FETCH_ASSOC);

if ($action === 'repos') {
    $res = gha_repos($cfg); if (isset($res['error'])) gaOut(502, $res);
    $linked = []; $busy = [];
    foreach ($integrations() as $r) { $c = json_decode((string)$r['credentials'], true) ?: []; $k = strtolower(trim((string)($c['page_id'] ?? ''))); if ($k === '') continue; $busy[$r['client_id']] = true;
        if (!isset($linked[$k])) $linked[$k] = ['client_id' => $r['client_id'], 'client_name' => $r['client_name'], 'active' => $r['status'] === 'active', 'via_app' => gha_is_marker((string)($c['access_token'] ?? '')), 'site' => (string)($c['site_url'] ?? '')]; }
    $clients = $pdo->query("SELECT id, name, website, status FROM clients ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $clients = array_values(array_filter($clients, fn($c) => ($c['status'] ?? '') !== 'hidden'));
    $free = array_values(array_filter($res['repos'], fn($r) => !$r['reserved'] && !$r['archived'] && !isset($linked[strtolower($r['repo'])])));
    $sug = gha_suggest($free, array_values(array_filter($clients, fn($c) => !isset($busy[$c['id']]))));
    foreach ($res['repos'] as &$r) { $l = $linked[strtolower($r['repo'])] ?? null; $r['linked'] = $l; if ($r['site'] === '' && $l) $r['site'] = $l['site']; $r['suggest'] = $sug[$r['repo']] ?? null; } unset($r);
    gaOut(200, ['repos' => $res['repos'], 'clients' => array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'has_site' => isset($busy[$c['id']])], $clients)]);
}

if ($action === 'read') {
    @set_time_limit(120);
    $all = gha_repos($cfg); if (isset($all['error'])) gaOut(502, $all);
    $r = null; foreach ($all['repos'] as $x) if (strcasecmp($x['repo'], (string)($_GET['repo'] ?? '')) === 0) $r = $x;
    if (!$r || $r['reserved']) gaOut(404, ['error' => 'The app cannot read this repo for a client.']);
    $tok = gha_token($cfg, $r['repo']); if (!$tok) gaOut(502, ['error' => 'GitHub did not give access to this repo.']);
    $d = gha_read_site($r['repo'], $tok, $r['branch']);
    gaOut(isset($d['error']) ? 502 : 200, $d + ['site' => $r['site']]);
}

if ($action === 'link' && $post) {
    @set_time_limit(180);
    $all = gha_repos($cfg); if (isset($all['error'])) gaOut(502, $all);
    $byRepo = []; foreach ($all['repos'] as $r) $byRepo[strtolower($r['repo'])] = $r;
    $out = [];
    foreach (array_slice(is_array($in['links'] ?? null) ? $in['links'] : [], 0, 60) as $l) {
        $r = $byRepo[strtolower((string)($l['repo'] ?? ''))] ?? null; $cid = (string)($l['client_id'] ?? '');
        $fail = function (string $m) use (&$out, $l) { $out[] = ['repo' => (string)($l['repo'] ?? ''), 'ok' => false, 'error' => $m]; };
        if (!$r) { $fail('The app cannot see this repo.'); continue; }
        if ($r['site'] === '' && preg_match('#^https?://[^\s"\'<>]+\.[^\s"\'<>]+$#i', (string)($l['site'] ?? ''))) $r['site'] = rtrim((string)$l['site'], '/'); // typed by the admin when the repo doesn't say it
        if ($r['reserved']) { $fail('This is the agency\'s own repo and cannot be given to a client.'); continue; }
        $st = $pdo->prepare("SELECT id, name FROM clients WHERE id = ?"); $st->execute([$cid]); $client = $st->fetch(PDO::FETCH_ASSOC);
        if (!$client) { $fail('Client not found.'); continue; }
        $mine = null; $stop = null;
        foreach ($integrations() as $x) { $c = json_decode((string)$x['credentials'], true) ?: []; $same = strcasecmp(trim((string)($c['page_id'] ?? '')), $r['repo']) === 0;
            if ($same && $x['client_id'] !== $cid) $stop = 'Already linked to ' . $x['client_name'] . '. Remove it in Integrations first.';
            elseif ($x['client_id'] === $cid && !$same) $stop = $client['name'] . ' already has another website (' . ($c['page_id'] ?? '') . '). Remove it in Integrations first.';
            elseif ($same && !$mine) $mine = [$x, $c]; }
        if ($stop) { $fail($stop); continue; }
        $tok = gha_token($cfg, $r['repo']); if (!$tok) { $fail('GitHub did not give access to this repo.'); continue; }
        if ($mine) { // already set up with a token: keep every setting, only swap the token for the app
            $c = $mine[1]; $c['page_id'] = $r['repo']; $c['access_token'] = gha_marker($r['repo']);
            $pdo->prepare("UPDATE integrations SET credentials = ? WHERE id = ?")->execute([json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $mine[0]['id']]);
            $out[] = ['repo' => $r['repo'], 'ok' => true, 'client' => $client['name'], 'updated' => true];
        } else {
            $d = gha_detect($r['repo'], $tok, $r['branch']);
            $c = ['page_id' => $r['repo'], 'access_token' => gha_marker($r['repo']), 'branch' => $r['branch'], 'content_root' => $d['content_root'], 'posts_dir' => $d['posts_dir'], 'site_url' => $r['site'], 'blog_path' => 'blog', 'languages' => $d['languages']];
            $pdo->prepare("INSERT INTO integrations (id, name, app_key, app_category, `trigger`, action, status, credentials, client_id, client_name, created_by) VALUES (?, ?, 'website', 'social', 'task_completed', 'publish_post', 'active', ?, ?, ?, ?)")
                ->execute([vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)), $client['name'] . ' website', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $client['id'], $client['name'], $who]);
            $out[] = ['repo' => $r['repo'], 'ok' => true, 'client' => $client['name'], 'articles' => $d['articles'], 'site' => $r['site']];
        }
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Website linked through GitHub App', 'website', ?, 'success', ?)")->execute([$r['repo'] . ' → ' . $client['name'], $who]); } catch (Throwable $e) {}
    }
    gaOut(200, ['results' => $out]);
}
gaOut(400, ['error' => 'Unknown action']);
