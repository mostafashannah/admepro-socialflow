<?php
/**
 * website-admin.php — backend for SocialFlow's Website tab (admins only).
 *
 *   GET  ?action=stats&days=30           visitor analytics from site_events + website leads
 *   GET  ?action=status                  is the GitHub connection set up / working
 *   GET  ?action=list&dir=projects|posts|pages
 *   GET  ?action=get&path=…              one content file (text) + its sha
 *   POST ?action=put    {path, content, sha?, message}     save a content file → commit → Hostinger redeploys
 *   POST ?action=upload {path, base64, message}            add/replace an image
 *
 * The website lives in its own GitHub repo; Hostinger deploys it when the branch changes.
 * config.php needs:
 *   define('WEBSITE_GITHUB_REPO',   'owner/repo');
 *   define('WEBSITE_GITHUB_TOKEN',  'github_pat_…');   // fine-grained, Contents: Read & write, that repo only
 *   define('WEBSITE_GITHUB_BRANCH', 'main');           // optional
 *   define('WEBSITE_CONTENT_ROOT',  'src/content');    // optional, where pages/posts/projects live
 *   define('WEBSITE_URL',           'https://admepro.com'); // optional
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function wOut($code, $p) { http_response_code($code); echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$a = authResolve();
$s = $a['session'] ?? null;
if (!$s || $s['user_type'] !== 'team') wOut(403, ['error' => 'Admins only']);

$pdo = authPdo();
$action = $_GET['action'] ?? '';
// Media center: admins can do everything. Team members an admin ticked under Website → Media → "Who can add files"
// (app_settings.feature_flags.website_media_uploaders = [team member ids]) can only browse, download, add new files and copy their links: never replace or delete.
require_once __DIR__ . '/work-settings-lib.php';
$isAdmin = $s['role'] === 'admin';
$isUploader = !$isAdmin && in_array((string)$s['user_id'], array_map('strval', (array)(sf_ff($pdo)['website_media_uploaders'] ?? [])), true);
if ($action === 'media_me') wOut(200, ['access' => $isAdmin ? 'admin' : ($isUploader ? 'add' : 'none')]);
if (!$isAdmin && !($isUploader && in_array($action, ['media_list', 'media_file', 'media_blob', 'media_commit'], true))) wOut(403, ['error' => 'Admins only']);
$REPO = defined('WEBSITE_GITHUB_REPO') ? WEBSITE_GITHUB_REPO : '';
$TOKEN = defined('WEBSITE_GITHUB_TOKEN') ? WEBSITE_GITHUB_TOKEN : '';
$BRANCH = defined('WEBSITE_GITHUB_BRANCH') && WEBSITE_GITHUB_BRANCH ? WEBSITE_GITHUB_BRANCH : 'main';
$ROOT = trim(defined('WEBSITE_CONTENT_ROOT') && WEBSITE_CONTENT_ROOT !== null ? WEBSITE_CONTENT_ROOT : 'src/content', '/');
$SITE = defined('WEBSITE_URL') && WEBSITE_URL ? rtrim(WEBSITE_URL, '/') : 'https://admepro.com';

/* ─────────────────────────── analytics ─────────────────────────── */
if ($action === 'stats') {
    $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
    $tz = new DateTimeZone('Africa/Cairo');
    $to = new DateTime('now', $tz); $from = (clone $to)->modify('-' . ($days - 1) . ' days');
    $pf = (clone $from)->modify('-' . $days . ' days'); $pt = (clone $from)->modify('-1 day');
    $F = $from->format('Y-m-d'); $T = $to->format('Y-m-d');
    $q = function ($sql, $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $one = function ($sql, $p = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchColumn(); };
    try { $pdo->query("SELECT 1 FROM site_events LIMIT 0"); } catch (Throwable $e) { wOut(200, ['setup' => 'missing_table']); }
    $range = "day BETWEEN ? AND ?";
    $tot = $q("SELECT COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND $range", [$F, $T])[0];
    $prev = $q("SELECT COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND $range", [$pf->format('Y-m-d'), $pt->format('Y-m-d')])[0];
    $avgSecs = (int)$one("SELECT COALESCE(AVG(secs),0) FROM site_events WHERE event='leave' AND secs BETWEEN 1 AND 3600 AND $range", [$F, $T]);
    // Bounce = visitors who saw only one page that day.
    $bounce = $q("SELECT SUM(c=1) AS one, COUNT(*) AS all_ FROM (SELECT visitor, day, COUNT(*) c FROM site_events WHERE event='pageview' AND $range GROUP BY visitor, day) x", [$F, $T])[0];
    $series = $q("SELECT day, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND $range GROUP BY day ORDER BY day", [$F, $T]);
    $pages = $q("SELECT path, MAX(title) AS title, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND $range GROUP BY path ORDER BY views DESC LIMIT 25", [$F, $T]);
    $sources = $q("SELECT COALESCE(utm_source, ref_host, 'Direct') AS source, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND $range GROUP BY source ORDER BY visitors DESC LIMIT 15", [$F, $T]);
    $campaigns = $q("SELECT utm_campaign AS campaign, utm_source AS source, COUNT(DISTINCT visitor) AS visitors FROM site_events WHERE event='pageview' AND utm_campaign IS NOT NULL AND $range GROUP BY campaign, source ORDER BY visitors DESC LIMIT 10", [$F, $T]);
    $devices = $q("SELECT device AS k, COUNT(DISTINCT visitor) AS v FROM site_events WHERE event='pageview' AND $range GROUP BY device ORDER BY v DESC", [$F, $T]);
    $browsers = $q("SELECT browser AS k, COUNT(DISTINCT visitor) AS v FROM site_events WHERE event='pageview' AND $range GROUP BY browser ORDER BY v DESC LIMIT 6", [$F, $T]);
    $countries = $q("SELECT COALESCE(country,'??') AS k, COUNT(DISTINCT visitor) AS v FROM site_events WHERE event='pageview' AND $range GROUP BY k ORDER BY v DESC LIMIT 250", [$F, $T]);
    $langs = $q("SELECT CASE WHEN path LIKE '/ar%' THEN 'Arabic' ELSE 'English' END AS k, COUNT(*) AS v FROM site_events WHERE event='pageview' AND $range GROUP BY k", [$F, $T]);
    $clicks = $q("SELECT CASE WHEN title LIKE 'tel:%' THEN 'Phone' WHEN title LIKE 'mailto:%' THEN 'Email' ELSE 'WhatsApp' END AS k, COUNT(*) AS v FROM site_events WHERE event='click' AND $range GROUP BY k", [$F, $T]);
    $live = (int)$one("SELECT COUNT(DISTINCT visitor) FROM site_events WHERE ts >= ?", [(new DateTime('now', $tz))->modify('-5 minutes')->format('Y-m-d H:i:s')]);
    $livePages = $q("SELECT path, COUNT(DISTINCT visitor) AS v FROM site_events WHERE event='pageview' AND ts >= ? GROUP BY path ORDER BY v DESC LIMIT 5", [(new DateTime('now', $tz))->modify('-5 minutes')->format('Y-m-d H:i:s')]);
    $leads = []; $leadCount = 0;
    try {
        $leads = $q("SELECT id, name, company, phone, email, status, notes, created_at, assigned_to FROM leads WHERE source = 'website' AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') ORDER BY created_at DESC LIMIT 100");
        $leadCount = (int)$one("SELECT COUNT(*) FROM leads WHERE source = 'website' AND (((client_name IS NULL OR client_name = '') AND (client_id IS NULL OR client_id = '')) OR LOWER(TRIM(client_name)) = 'admepro') AND DATE(created_at) BETWEEN ? AND ?", [$F, $T]);
    } catch (Throwable $e) {}
    // A WhatsApp tap on the site counts as a lead too: one per visitor per day (repeat taps by the same person aren't double counted).
    $waLeads = (int)$one("SELECT COUNT(*) FROM (SELECT DISTINCT visitor, day FROM site_events WHERE event='click' AND (title LIKE '%wa.me%' OR title LIKE '%whatsapp%') AND $range) x", [$F, $T]);
    $formLeads = $leadCount; $leadCount += $waLeads;
    wOut(200, [
        'from' => $F, 'to' => $T, 'days' => $days,
        'totals' => ['views' => (int)$tot['views'], 'visitors' => (int)$tot['visitors'], 'avg_secs' => $avgSecs,
            'bounce' => $bounce['all_'] ? round($bounce['one'] / $bounce['all_'] * 100) : null,
            'leads' => $leadCount, 'form_leads' => $formLeads, 'wa_leads' => $waLeads, 'conversion' => $tot['visitors'] ? round($leadCount / $tot['visitors'] * 100, 2) : null,
            'prev_views' => (int)$prev['views'], 'prev_visitors' => (int)$prev['visitors']],
        'series' => $series, 'pages' => $pages, 'sources' => $sources, 'campaigns' => $campaigns,
        'devices' => $devices, 'browsers' => $browsers, 'countries' => $countries, 'langs' => $langs, 'clicks' => $clicks,
        'live' => $live, 'live_pages' => $livePages, 'leads' => $leads, 'site' => $SITE,
    ]);
}

/* Live: who is on the site in the last 5 minutes (anonymous, one row per visitor). */
if ($action === 'live') {
    $since = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->modify('-5 minutes')->format('Y-m-d H:i:s');
    try {
        $st = $pdo->prepare("SELECT e.visitor, e.path, e.title, e.country, e.device, e.browser, e.ref_host, e.utm_source, e.ts,
                (SELECT COUNT(*) FROM site_events x WHERE x.visitor=e.visitor AND x.event='pageview' AND x.day=e.day) AS pages,
                (SELECT MIN(ts) FROM site_events x WHERE x.visitor=e.visitor AND x.day=e.day) AS first_ts
            FROM site_events e
            JOIN (SELECT visitor, MAX(id) mid FROM site_events WHERE event='pageview' AND ts >= ? GROUP BY visitor) l ON l.mid = e.id
            ORDER BY e.ts DESC LIMIT 50");
        $st->execute([$since]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['visitor'] = substr($r['visitor'], 0, 6); } unset($r);
        wOut(200, ['rows' => $rows, 'now' => (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s')]);
    } catch (Throwable $e) { wOut(200, ['rows' => [], 'error' => 'Run migration-website.sql']); }
}

/* Google search keywords via Search Console (Google never sends the keyword to the website itself).
 * config.php: define('GSC_KEY_FILE', '/etc/socialflow/gsc-key.json');  // service-account JSON, outside the web folder
 *             define('GSC_SITE', 'sc-domain:admepro.com');               // or 'https://admepro.com/'            */
function gscToken() {
    $cache = sys_get_temp_dir() . '/sf-gsc-token.json';
    $c = json_decode((string)@file_get_contents($cache), true);
    if (!empty($c['t']) && $c['exp'] > time() + 60) return $c['t'];
    $key = json_decode((string)@file_get_contents(GSC_KEY_FILE), true);
    if (empty($key['private_key']) || empty($key['client_email'])) return null;
    $b64 = fn($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
    $now = time();
    $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode(['iss' => $key['client_email'],
        'scope' => 'https://www.googleapis.com/auth/webmasters.readonly', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
    if (!openssl_sign($unsigned, $sig, $key['private_key'], 'sha256WithRSAEncryption')) return null;
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $b64($sig)])]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    if (empty($j['access_token'])) return null;
    @file_put_contents($cache, json_encode(['t' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3600)])); @chmod($cache, 0600);
    return $j['access_token'];
}
if ($action === 'keywords') {
    if (!defined('GSC_KEY_FILE') || !GSC_KEY_FILE || !is_readable(GSC_KEY_FILE)) wOut(200, ['connected' => false]);
    $tok = gscToken(); if (!$tok) wOut(200, ['connected' => false, 'error' => 'Could not sign in to Google with the key file']);
    $days = max(7, min(480, (int)($_GET['days'] ?? 30)));
    $site = defined('GSC_SITE') && GSC_SITE ? GSC_SITE : 'sc-domain:admepro.com';
    $end = (new DateTime('now'))->modify('-2 days'); $start = (clone $end)->modify('-' . ($days - 1) . ' days');
    $ask = function ($dims, $limit) use ($tok, $site, $start, $end) {
        $ch = curl_init('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($site) . '/searchAnalytics/query');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['startDate' => $start->format('Y-m-d'), 'endDate' => $end->format('Y-m-d'), 'dimensions' => $dims, 'rowLimit' => $limit])]);
        $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
        return $j;
    };
    $q = $ask(['query'], 100);
    if (isset($q['error'])) wOut(200, ['connected' => false, 'error' => $q['error']['message'] ?? 'Search Console error']);
    $c = $ask(['country'], 50);
    $map = fn($rows, $k) => array_map(fn($r) => [$k => $r['keys'][0], 'clicks' => (int)$r['clicks'], 'impressions' => (int)$r['impressions'], 'ctr' => round($r['ctr'] * 100, 1), 'position' => round($r['position'], 1)], $rows ?? []);
    wOut(200, ['connected' => true, 'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'), 'queries' => $map($q['rows'] ?? [], 'query'), 'countries' => $map($c['rows'] ?? [], 'country')]);
}

/* ─────────────────────────── GitHub content ─────────────────────────── */
function gh($method, $url, $token, $body = null) {
    $ch = curl_init('https://api.github.com' . $url);
    $h = ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: SocialFlow-Website-Tab'];
    if ($body !== null) $h[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$res, true)];
}
function safePath($p, $ROOT) {
    $p = trim(str_replace('\\', '/', (string)$p), '/');
    if ($p === '' || strpos($p, '..') !== false || preg_match('#(^|/)\.#', $p)) return null;
    // Only the website's content folder and its blog image folder can be changed from here.
    $ok = ($ROOT === '' ? true : strpos($p . '/', $ROOT . '/') === 0) || strpos($p, 'src/assets/img/site/blog/') === 0;
    return $ok ? $p : null;
}
$ghPath = fn($p) => implode('/', array_map('rawurlencode', explode('/', $p)));

if (in_array($action, ['status', 'list', 'get', 'put', 'upload', 'featured', 'set_published', 'set_project_fields', 'set_projects_batch', 'project_img', 'media_list', 'media_file', 'media_blob', 'media_commit'], true) && (!$REPO || !$TOKEN)) {
    wOut(200, ['connected' => false, 'error' => 'GitHub is not connected yet — add WEBSITE_GITHUB_REPO and WEBSITE_GITHUB_TOKEN to config.php.']);
}

/* Draft / publish one project without opening it: changes only the "published" value of its project.json (one small commit). */
if ($action === 'set_published') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $p = safePath($in['path'] ?? '', $ROOT);
    if (!$p || !preg_match('#(^|/)projects/[^/_][^/]*/project\.json$#', $p)) wOut(400, ['error' => 'Not a project file']);
    $want = !empty($in['published']);
    [$c, $r] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=" . rawurlencode($BRANCH), $TOKEN);
    if ($c !== 200) wOut($c === 404 ? 404 : 502, ['error' => "GitHub HTTP $c"]);
    $raw = (string)base64_decode((string)($r['content'] ?? ''));
    $j = json_decode($raw, true); if (!is_array($j)) wOut(400, ['error' => 'That project file is not valid JSON']);
    $val = $want ? 'true' : 'false'; $n = 0;
    // Edit the one value in place so the file keeps its formatting (no noisy diff); fall back to a full re-write only if the key is missing.
    $new = preg_replace('/^(\s*"published"\s*:\s*)(true|false)/m', '${1}' . $val, $raw, 1, $n);
    if (!$n) { $j['published'] = $want; $new = json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"; }
    if ($new !== $raw) {
        $who = $s['email'] ?? 'admin'; $title = is_string($j['title'] ?? null) ? $j['title'] : basename(dirname($p));
        $body = ['message' => ($want ? 'Publish' : 'Move to draft') . " project: $title\n\nFrom SocialFlow Website tab by " . $who, 'content' => base64_encode($new), 'branch' => $BRANCH, 'sha' => $r['sha']];
        [$c2, $r2] = gh('PUT', "/repos/$REPO/contents/" . $ghPath($p), $TOKEN, $body);
        if ($c2 === 409) wOut(409, ['error' => 'Someone changed this file in the meantime — reload and try again.']);
        if ($c2 !== 200 && $c2 !== 201) wOut(502, ['error' => "GitHub HTTP $c2: " . ($r2['message'] ?? '')]);
        @unlink(sys_get_temp_dir() . '/sf-web-featured.json');
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'website', ?, 'success', ?)")->execute([$want ? 'website_publish' : 'website_draft', $p, $who]); } catch (Throwable $e) {}
        wOut(200, ['ok' => true, 'published' => $want, 'commit' => substr($r2['commit']['sha'] ?? '', 0, 7)]);
    }
    wOut(200, ['ok' => true, 'published' => $want, 'unchanged' => true]);
}

/* Many projects in ONE commit (the project list's "Save & publish all"): every file is changed in a single Git commit, so the website builds ONCE.
 * Body: {"items":[{"path":".../project.json","published":bool?,"featuredIn":{...}?,"featured":bool?,"tagsAdd":[..]?,"tagsRemove":[..]?}]}
 * Only the website's own rules are written: places home|gcc|real_estate|retail, layout single|double|triple (or none), order a whole number, and for tags only
 * the five portfolio tags that already exist on the site (a tag missing from the site's tags.json would fail its build). Everything else in each file is kept. */
if ($action === 'set_projects_batch') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $list = array_slice((array)($in['items'] ?? []), 0, 80); if (!$list) wOut(400, ['error' => 'Nothing to save']);
    $PORT_TAGS = ['gcc', 'real-estate', 'e-commerce', 'retail', 'ai-video-production'];
    $files = []; $titles = [];
    foreach ($list as $it) {
        $p = safePath($it['path'] ?? '', $ROOT);
        if (!$p || !preg_match('#(^|/)projects/[^/_][^/]*/project\.json$#', $p)) wOut(400, ['error' => 'Not a project file: ' . ($it['path'] ?? '')]);
        [$c, $r] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=" . rawurlencode($BRANCH), $TOKEN);
        if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c reading $p"]);
        $raw = (string)base64_decode((string)($r['content'] ?? '')); $j = json_decode($raw);
        if (!is_object($j)) wOut(400, ['error' => "$p is not valid JSON"]);
        if (array_key_exists('published', $it)) $j->published = !empty($it['published']);
        if (array_key_exists('featuredIn', $it) && is_array($it['featuredIn'])) {
            $fin = [];
            foreach (['home', 'gcc', 'real_estate', 'retail'] as $k) if (isset($it['featuredIn'][$k]) && is_array($it['featuredIn'][$k])) {
                $fin[$k] = ['order' => max(1, min(999, (int)($it['featuredIn'][$k]['order'] ?? 1)))];
                if (in_array($it['featuredIn'][$k]['layout'] ?? '', ['single', 'double', 'triple'], true)) $fin[$k]['layout'] = $it['featuredIn'][$k]['layout'];   // no layout = the website's default (triple)
            }
            if ($fin) $j->featuredIn = (object)$fin; else unset($j->featuredIn);
        }
        if (array_key_exists('featured', $it)) $j->featured = !empty($it['featured']);
        if (!empty($it['tagsAdd']) || !empty($it['tagsRemove'])) {
            $tags = is_array($j->tags ?? null) ? array_values($j->tags) : [];
            foreach ((array)($it['tagsRemove'] ?? []) as $t) if (in_array($t, $PORT_TAGS, true)) $tags = array_values(array_filter($tags, fn($x) => $x !== $t));
            foreach ((array)($it['tagsAdd'] ?? []) as $t) if (in_array($t, $PORT_TAGS, true) && !in_array($t, $tags, true)) $tags[] = $t;
            $j->tags = $tags;
        }
        $new = json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $new = preg_replace_callback('/^( +)/m', fn($m) => str_repeat(' ', intdiv(strlen($m[1]), 2)), $new) . "\n";
        if (trim($new) === trim($raw)) continue;
        $files[$p] = $new; $titles[] = is_string($j->title ?? null) ? $j->title : basename(dirname($p));
    }
    if (!$files) wOut(200, ['ok' => true, 'unchanged' => true, 'changed' => 0]);
    $who = $s['email'] ?? 'admin'; $err = '';
    for ($try = 0; $try < 3; $try++) {                                   // re-read the branch tip each time: someone else may have pushed meanwhile
        [$c1, $ref] = gh('GET', "/repos/$REPO/git/ref/heads/" . rawurlencode($BRANCH), $TOKEN); if ($c1 !== 200) { $err = "branch HTTP $c1"; break; }
        $head = $ref['object']['sha'];
        [$c2, $cm] = gh('GET', "/repos/$REPO/git/commits/$head", $TOKEN); if ($c2 !== 200) { $err = "commit HTTP $c2"; break; }
        $tree = []; foreach ($files as $p => $content) $tree[] = ['path' => $p, 'mode' => '100644', 'type' => 'blob', 'content' => $content];
        [$c3, $tr] = gh('POST', "/repos/$REPO/git/trees", $TOKEN, ['base_tree' => $cm['tree']['sha'], 'tree' => $tree]); if ($c3 !== 201) { $err = "tree HTTP $c3: " . ($tr['message'] ?? ''); break; }
        $msg = 'Update ' . count($files) . ' project' . (count($files) === 1 ? '' : 's') . ' (featured, status, portfolios): ' . mb_substr(implode(', ', array_slice($titles, 0, 6)), 0, 120) . (count($titles) > 6 ? '…' : '') . "\n\nFrom SocialFlow Website tab by " . $who;
        [$c4, $cn] = gh('POST', "/repos/$REPO/git/commits", $TOKEN, ['message' => $msg, 'tree' => $tr['sha'], 'parents' => [$head]]); if ($c4 !== 201) { $err = "commit HTTP $c4: " . ($cn['message'] ?? ''); break; }
        [$c5, $up] = gh('PATCH', "/repos/$REPO/git/refs/heads/" . rawurlencode($BRANCH), $TOKEN, ['sha' => $cn['sha']]);
        if ($c5 === 200) {
            @unlink(sys_get_temp_dir() . '/sf-web-featured.json');
            try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_projects_batch', 'website', ?, 'success', ?)")->execute([count($files) . ' projects: ' . mb_substr(implode(', ', $titles), 0, 300), $who]); } catch (Throwable $e) {}
            wOut(200, ['ok' => true, 'changed' => count($files), 'commit' => substr($cn['sha'], 0, 7)]);
        }
        $err = "update HTTP $c5: " . ($up['message'] ?? ''); usleep(600000);
    }
    wOut(502, ['error' => 'Could not save: ' . $err . '. Nothing was changed — try again.']);
}

/* Several quick settings of one project in ONE commit (used by the project list): published and/or featuredIn. Everything else in the file is kept as it is. */
if ($action === 'set_project_fields') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $p = safePath($in['path'] ?? '', $ROOT);
    if (!$p || !preg_match('#(^|/)projects/[^/_][^/]*/project\.json$#', $p)) wOut(400, ['error' => 'Not a project file']);
    [$c, $r] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=" . rawurlencode($BRANCH), $TOKEN);
    if ($c !== 200) wOut($c === 404 ? 404 : 502, ['error' => "GitHub HTTP $c"]);
    $raw = (string)base64_decode((string)($r['content'] ?? ''));
    $j = json_decode($raw); if (!is_object($j)) wOut(400, ['error' => 'That project file is not valid JSON']);   // objects, so {} and [] keep their meaning
    if (array_key_exists('published', $in)) $j->published = !empty($in['published']);
    if (array_key_exists('featuredIn', $in) && is_array($in['featuredIn'])) {
        $fin = [];
        foreach (['home', 'gcc', 'real_estate', 'retail'] as $k) if (isset($in['featuredIn'][$k]) && is_array($in['featuredIn'][$k]))
            { $fin[$k] = ['order' => max(1, min(999, (int)($in['featuredIn'][$k]['order'] ?? 1)))];
                if (in_array($in['featuredIn'][$k]['layout'] ?? '', ['single', 'double', 'triple'], true)) $fin[$k]['layout'] = $in['featuredIn'][$k]['layout'];   // "auto" = no layout key: the website uses its own default
            }
        $j->featuredIn = (object)$fin; $j->featured = isset($fin['home']);   // "featured" stays true when it is on home, for older website code
    }
    $new = json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $new = preg_replace_callback('/^( +)/m', fn($m) => str_repeat(' ', intdiv(strlen($m[1]), 2)), $new) . "\n";   // 2-space indent like the editor writes
    if (trim($new) === trim($raw)) wOut(200, ['ok' => true, 'unchanged' => true]);
    $who = $s['email'] ?? 'admin'; $title = is_string($j->title ?? null) ? $j->title : basename(dirname($p));
    [$c2, $r2] = gh('PUT', "/repos/$REPO/contents/" . $ghPath($p), $TOKEN, ['message' => "Update project settings: $title\n\nFrom SocialFlow Website tab by " . $who, 'content' => base64_encode($new), 'branch' => $BRANCH, 'sha' => $r['sha']]);
    if ($c2 === 409) wOut(409, ['error' => 'Someone changed this file in the meantime — reload and try again.']);
    if ($c2 !== 200 && $c2 !== 201) wOut(502, ['error' => "GitHub HTTP $c2: " . ($r2['message'] ?? '')]);
    @unlink(sys_get_temp_dir() . '/sf-web-featured.json');
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_project_settings', 'website', ?, 'success', ?)")->execute([$p, $who]); } catch (Throwable $e) {}
    wOut(200, ['ok' => true, 'commit' => substr($r2['commit']['sha'] ?? '', 0, 7)]);
}

/* Featured placements of every project (read-only): which projects are featured on the home page / the GCC, real estate and retail portfolios, with their position and view.
 * Each project.json holds   "featuredIn": { "home": {"order": 1, "layout": "auto|single|double|triple"}, "gcc": {...}, "real_estate": {...}, "retail": {...} }
 * and, for older website code, "featured": true when it is featured on home. Cached for 3 minutes (cleared on every save). */
if ($action === 'featured') {
    $cache = sys_get_temp_dir() . '/sf-web-featured.json';
    if (empty($_GET['refresh']) && is_file($cache) && time() - filemtime($cache) < 180) { $j = json_decode((string)file_get_contents($cache), true); if (is_array($j)) wOut(200, ['items' => $j]); }
    [$c, $r] = gh('GET', "/repos/$REPO/git/trees/" . rawurlencode($BRANCH) . "?recursive=1", $TOKEN);
    if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
    $base = ($ROOT ? $ROOT . '/' : '') . 'projects/'; $files = [];
    foreach ($r['tree'] ?? [] as $t) if ($t['type'] === 'blob' && strpos($t['path'], $base) === 0 && preg_match('#^([^/_][^/]*)/project\.json$#', substr($t['path'], strlen($base)), $m)) $files[$m[1]] = $t['path'];
    $mh = curl_multi_init(); $hs = [];
    foreach (array_slice($files, 0, 120, true) as $slug => $path) {
        $ch = curl_init('https://api.github.com/repos/' . $REPO . '/contents/' . $ghPath($path) . '?ref=' . rawurlencode($BRANCH));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $TOKEN, 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: SocialFlow-Website-Tab']]);
        curl_multi_add_handle($mh, $ch); $hs[$slug] = $ch;
    }
    do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1.0); } while ($run && $st === CURLM_OK);
    $items = [];
    foreach ($hs as $slug => $ch) {
        $res = json_decode((string)curl_multi_getcontent($ch), true); curl_multi_remove_handle($mh, $ch); curl_close($ch);
        $j = json_decode((string)base64_decode((string)($res['content'] ?? '')), true); if (!is_array($j)) continue;
        $fin = []; foreach (['home', 'gcc', 'real_estate', 'retail'] as $k) if (isset($j['featuredIn'][$k]) && is_array($j['featuredIn'][$k]))
            $fin[$k] = ['order' => (int)($j['featuredIn'][$k]['order'] ?? 99), 'layout' => in_array($j['featuredIn'][$k]['layout'] ?? '', ['auto', 'single', 'double', 'triple'], true) ? $j['featuredIn'][$k]['layout'] : 'auto'];
        $items[$slug] = ['title' => is_string($j['title'] ?? null) ? $j['title'] : $slug, 'published' => !array_key_exists('published', $j) || !empty($j['published']), 'featured' => !empty($j['featured']), 'order' => (int)($j['order'] ?? 99), 'featuredIn' => $fin,
            'categories' => array_slice(array_values(array_filter((array)($j['categories'] ?? []), 'is_string')), 0, 5), 'tags' => array_slice(array_values(array_filter((array)($j['tags'] ?? []), 'is_string')), 0, 8)];
    }
    curl_multi_close($mh);
    if ($items) @file_put_contents($cache, json_encode($items, JSON_UNESCAPED_UNICODE));
    wOut(200, ['items' => $items]);
}

/* One project's picture, streamed straight from the website repo — used by the Projects preview.
 * Finds the picture the project.json points at (cover / image / thumbnail / images[0] / any image path inside it) by file name anywhere in the repo,
 * then falls back to the first file in the project's own images folder. Add &debug=1 to see what was found. */
if ($action === 'project_img') {
    @set_time_limit(90);
    $slug = preg_replace('/[^A-Za-z0-9._-]/', '', (string)($_GET['slug'] ?? ''));
    if ($slug === '') wOut(400, ['error' => 'slug?']);
    $cache = sys_get_temp_dir() . '/sf-web-imgtree2.json'; $T = null;
    if (is_file($cache) && time() - filemtime($cache) < 300) $T = json_decode((string)file_get_contents($cache), true);
    if (!is_array($T) || empty($T['by'])) {
        [$c, $r] = gh('GET', "/repos/$REPO/git/trees/" . rawurlencode($BRANCH) . "?recursive=1", $TOKEN);
        if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
        $T = ['by' => [], 'json' => []];
        $pbase = ($ROOT ? $ROOT . '/' : '') . 'projects/';
        foreach ($r['tree'] ?? [] as $t) {
            if ($t['type'] !== 'blob') continue;
            if (preg_match('#\.(jpe?g|png|webp|gif)$#i', $t['path'])) $T['by'][strtolower(basename($t['path']))][] = ['p' => $t['path'], 's' => (int)($t['size'] ?? 0)];
            if (strpos($t['path'], $pbase) === 0 && preg_match('#^([^/_][^/]*)/project\.json$#', substr($t['path'], strlen($pbase)), $m)) $T['json'][$m[1]] = $t['path'];
        }
        @file_put_contents($cache, json_encode($T));
    }
    $cands = [];
    if (!empty($T['json'][$slug])) {
        [$cj, $rj] = gh('GET', "/repos/$REPO/contents/" . $ghPath($T['json'][$slug]) . "?ref=" . rawurlencode($BRANCH), $TOKEN);
        $pj = $cj === 200 ? json_decode((string)base64_decode((string)($rj['content'] ?? '')), true) : null;
        if (is_array($pj)) {
            foreach (['cover', 'image', 'thumbnail', 'thumb', 'hero', 'banner', 'poster', 'og', 'ogImage'] as $k) if (isset($pj[$k])) $cands[] = $pj[$k];
            if (isset($pj['images']) && is_array($pj['images'])) foreach ($pj['images'] as $im) $cands[] = $im;
            array_walk_recursive($pj, function ($v) use (&$cands) { if (is_string($v) && preg_match('#\.(jpe?g|png|webp|gif)(\?.*)?$#i', $v)) $cands[] = $v; });
        }
    }
    $pick = null; $tried = [];
    foreach ($cands as $cnd) {
        if (is_array($cnd)) $cnd = $cnd['src'] ?? $cnd['url'] ?? $cnd['image'] ?? '';
        if (!is_string($cnd) || $cnd === '') continue;
        $bn = strtolower(basename(parse_url($cnd, PHP_URL_PATH) ?: $cnd)); $tried[] = $bn;
        $hits = $T['by'][$bn] ?? [];
        if (!$hits) continue;
        usort($hits, fn($a, $b) => (strpos($b['p'], "/$slug/") !== false) <=> (strpos($a['p'], "/$slug/") !== false));
        $pick = $hits[0]; break;
    }
    if (!$pick) {   // fallback: any picture inside the project's own folder
        foreach ($T['by'] as $bn => $list) foreach ($list as $f) if (strpos($f['p'], "/projects/$slug/") !== false) { $pick = $f; break 2; }
    }
    if (!empty($_GET['debug'])) wOut(200, ['slug' => $slug, 'has_json' => !empty($T['json'][$slug]), 'candidates' => $tried, 'picked' => $pick['p'] ?? null, 'images_in_repo' => count($T['by'])]);
    if (!$pick) { http_response_code(404); exit; }
    if ($pick['s'] > 12 * 1024 * 1024) { http_response_code(413); exit; }
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    header_remove('Content-Type'); header('Content-Type: ' . ($types[strtolower(pathinfo($pick['p'], PATHINFO_EXTENSION))] ?? 'application/octet-stream')); header('Cache-Control: private, max-age=3600'); header('X-Content-Type-Options: nosniff');
    $ch = curl_init("https://api.github.com/repos/$REPO/contents/" . $ghPath($pick['p']) . "?ref=" . rawurlencode($BRANCH));
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $TOKEN, 'Accept: application/vnd.github.raw', 'User-Agent: SocialFlow-Website-Tab']]);
    curl_exec($ch); curl_close($ch); exit;
}

/* Thumbnails for the Projects preview: slug -> real image of each live project (same source the newsletter builder uses). */
if ($action === 'site_images') {
    @set_time_limit(150);
    require_once __DIR__ . '/growth-lib.php';
    try { $c = gSiteContent(); } catch (Throwable $e) { wOut(200, ['images' => new stdClass(), 'error' => 'Could not read the site: ' . $e->getMessage()]); }
    $map = [];
    foreach ($c['projects'] ?? [] as $p) if (!empty($p['slug']) && !empty($p['image'])) $map[$p['slug']] = $p['image'];
    wOut(200, ['images' => (object)$map, 'error' => $c['error'] ?? null, 'projects' => count($c['projects'] ?? [])]);
}

/* ─────────────────────────── Media center ───────────────────────────
 * Every picture, video and PDF of the website, read from the repo's branch. Each file's public link is where the site build copies it:
 *   src/assets/img|video/…            → <site>/assets/img|video/…
 *   <content root>/projects/<slug>/…  → <site>/project/<slug>/…
 * Adding: the browser sends each file once (media_blob → a Git blob), then media_commit puts them all in ONE commit, so the site builds once.
 * New files never overwrite: a clash gets -2, -3 … Replacing a file (same path, same type) is for admins only. Nothing is ever deleted here. */
$MEDIA_RX = '/\.(webp|jpe?g|png|gif|svg|avif|ico|mp4|webm|mov|pdf)$/i';
$mediaTree = function () use ($REPO, $TOKEN, $BRANCH, $ROOT, $SITE, $MEDIA_RX) {
    [$c, $r] = gh('GET', "/repos/$REPO/git/trees/" . rawurlencode($BRANCH) . "?recursive=1", $TOKEN);
    if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
    $pbase = ($ROOT ? $ROOT . '/' : '') . 'projects/'; $items = []; $all = []; $slugs = [];
    foreach ($r['tree'] ?? [] as $t) {
        if ($t['type'] !== 'blob') continue; $p = $t['path']; $all[$p] = $t['sha'];
        if (strpos($p, $pbase) === 0 && preg_match('#^([^/_.][^/]*)/project\.json$#', substr($p, strlen($pbase)), $m)) $slugs[$m[1]] = true;
        if (!preg_match($MEDIA_RX, $p)) continue;
        if (preg_match('#^src/assets/(img|video)/(.+)$#', $p, $m)) {
            $url = $SITE . '/assets/' . $m[1] . '/' . $m[2];
            $g = strpos($m[2], 'uploads/') === 0 ? 'uploads' : ($m[1] === 'video' ? 'video' : (strpos($m[2], 'site/blog/') === 0 ? 'blog' : (strpos($m[2], 'brand/') === 0 ? 'brand' : 'site')));
        } elseif (strpos($p, $pbase) === 0 && preg_match('#^([^/_.][^/]*)/(.+)$#', substr($p, strlen($pbase)), $m)) {
            $url = $SITE . '/project/' . $m[1] . '/' . $m[2]; $g = 'project:' . $m[1];
        } else continue;
        $items[] = ['path' => $p, 'name' => basename($p), 'size' => (int)($t['size'] ?? 0), 'sha' => $t['sha'], 'url' => implode('/', array_map(fn($x) => preg_match('#^https?:$#', $x) ? $x : rawurlencode($x), explode('/', $url))), 'group' => $g,
            'kind' => preg_match('/\.(mp4|webm|mov)$/i', $p) ? 'video' : (preg_match('/\.pdf$/i', $p) ? 'pdf' : 'image')];
    }
    return [$items, $all, array_keys($slugs)];
};
if ($action === 'media_list') {
    [$items, , $slugs] = $mediaTree();
    $out = ['items' => $items, 'projects' => $slugs, 'site' => $SITE, 'access' => $isAdmin ? 'admin' : 'add'];
    if ($isAdmin) {
        $out['uploaders'] = array_values(array_map('strval', (array)(sf_ff($pdo)['website_media_uploaders'] ?? [])));
        try { $out['team'] = $pdo->query("SELECT id, name, email, role FROM team_members WHERE status = 'active' AND role <> 'admin' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $out['team'] = []; }
    }
    wOut(200, $out);
}
/* Admins: who may add files (team member ids). Stored with the other admin settings in app_settings.feature_flags. */
if ($action === 'media_access') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $ids = array_values(array_unique(array_map('strval', array_filter((array)($in['ids'] ?? []), fn($x) => is_scalar($x) && $x !== ''))));
    $row = $pdo->query("SELECT id, feature_flags FROM app_settings ORDER BY created_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$row) wOut(500, ['error' => 'No app settings row yet — open Settings once and save.']);
    $ff = json_decode((string)$row['feature_flags'], true) ?: []; $ff['website_media_uploaders'] = $ids;
    $pdo->prepare("UPDATE app_settings SET feature_flags = ? WHERE id = ?")->execute([json_encode($ff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $row['id']]);
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_media_access', 'website', ?, 'success', ?)")->execute([implode(',', $ids), $s['email'] ?? 'admin']); } catch (Throwable $e) {}
    wOut(200, ['ok' => true, 'uploaders' => $ids]);
}
/* Download one media file (GET, path = its path in the repo). Read only: streamed from the repo, so it works before the site has finished publishing. */
if ($action === 'media_file') {
    [$items] = $mediaTree(); $it = null; $want = (string)($_GET['path'] ?? '');
    foreach ($items as $x) if ($x['path'] === $want) { $it = $x; break; }
    if (!$it) wOut(404, ['error' => 'That file is not in the media center']);
    @set_time_limit(300); $code = 0;
    $ch = curl_init('https://api.github.com/repos/' . $REPO . '/git/blobs/' . $it['sha']);
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => 280, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $TOKEN, 'Accept: application/vnd.github.raw+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: SocialFlow-Website-Tab'],
        CURLOPT_WRITEFUNCTION => function ($c, $part) use (&$code, $it) {
            if (!$code) {
                $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
                if ($code === 200) { header('Content-Type: application/octet-stream'); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $it['name']) . '"'); if ($it['size']) header('Content-Length: ' . $it['size']); }
            }
            if ($code === 200) echo $part;
            return strlen($part);
        }]);
    curl_exec($ch); curl_close($ch);
    if ($code !== 200) wOut(502, ['error' => "Could not download (GitHub HTTP $code)"]);
    exit;
}
/* One file → a Git blob (nothing changes on the site yet). Body: {"base64": "..."} */
if ($action === 'media_blob') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    @set_time_limit(300); @ini_set('memory_limit', '512M');   // a 25 MB file is ~35 MB of text, held a few times while it is passed on
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $b64 = preg_replace('#^data:[^;]*;base64,#', '', (string)($in['base64'] ?? '')); unset($in);
    if ($b64 === '' || !preg_match('#^[A-Za-z0-9+/=\s]+$#', $b64)) wOut(400, ['error' => 'Empty or broken file']);
    if (strlen($b64) > 36 * 1024 * 1024) wOut(400, ['error' => 'File too large (max 25 MB). Compress the video or picture first.']);
    [$c, $r] = gh('POST', "/repos/$REPO/git/blobs", $TOKEN, ['content' => preg_replace('/\s+/', '', $b64), 'encoding' => 'base64']);
    if ($c !== 201) wOut(502, ['error' => "GitHub HTTP $c: " . ($r['message'] ?? '')]);
    wOut(200, ['blob' => $r['sha']]);
}
/* Put the uploaded blobs into the site in ONE commit.
 * Body: {"files":[{"blob":sha,"name":"photo.webp","folder":"uploads"|"project:<slug>"} | {"blob":sha,"replace":"<existing path>"}], "note": "..."} */
if ($action === 'media_commit') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $list = array_slice((array)($in['files'] ?? []), 0, 30); if (!$list) wOut(400, ['error' => 'No files']);
    [$items, $all, $slugs] = $mediaTree();
    $byPath = []; foreach ($items as $it) $byPath[$it['path']] = $it;
    $tree = []; $done = []; $taken = $all; $month = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m');
    foreach ($list as $f) {
        $blob = (string)($f['blob'] ?? ''); if (!preg_match('/^[0-9a-f]{40}$/', $blob)) wOut(400, ['error' => 'Bad file reference']);
        if (!empty($f['replace'])) {
            if (!$isAdmin) wOut(403, ['error' => 'Only admins can replace files']);
            $p = (string)$f['replace']; if (!isset($byPath[$p])) wOut(400, ['error' => 'That file is not in the media center: ' . $p]);
            $newExt = strtolower(pathinfo((string)($f['name'] ?? ''), PATHINFO_EXTENSION));
            if ($newExt !== strtolower(pathinfo($p, PATHINFO_EXTENSION))) wOut(400, ['error' => 'A replacement must be the same type as ' . basename($p) . ' (.' . pathinfo($p, PATHINFO_EXTENSION) . ')']);
            $tree[] = ['path' => $p, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob]; $done[] = ['path' => $p, 'replaced' => true];
            continue;
        }
        $name = strtolower(preg_replace('/-{2,}/', '-', preg_replace('/[^A-Za-z0-9._-]+/', '-', basename((string)($f['name'] ?? '')))));
        $name = trim($name, '-.');
        if ($name === '' || !preg_match($MEDIA_RX, $name)) wOut(400, ['error' => 'Only pictures, videos and PDFs can be added (' . ($f['name'] ?? '') . ')']);
        $isVid = (bool)preg_match('/\.(mp4|webm|mov)$/i', $name);
        $fo = (string)($f['folder'] ?? 'uploads');
        if ($fo === 'uploads') $dir = 'src/assets/' . ($isVid ? 'video' : 'img') . '/uploads/' . $month;
        elseif (preg_match('/^project:([^\/_.][^\/]*)$/', $fo, $m) && in_array($m[1], $slugs, true)) $dir = ($ROOT ? $ROOT . '/' : '') . 'projects/' . $m[1] . '/images';
        else wOut(400, ['error' => 'Choose where to add the file']);
        $p = "$dir/$name"; $n = 2;
        while (isset($taken[$p])) { $p = $dir . '/' . preg_replace('/(\.[^.]+)$/', '-' . $n . '$1', $name); $n++; }
        $taken[$p] = $blob; $tree[] = ['path' => $p, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob]; $done[] = ['path' => $p];
    }
    $who = $s['email'] ?? 'team'; $err = '';
    $repl = count(array_filter($done, fn($d) => !empty($d['replaced'])));
    $msg = ($repl ? "Media: replace $repl, add " . (count($done) - $repl) : 'Media: add ' . count($done)) . ' file' . (count($done) === 1 ? '' : 's') . ': ' . mb_substr(implode(', ', array_map(fn($d) => basename($d['path']), $done)), 0, 150)
        . "\n\n" . (trim((string)($in['note'] ?? '')) !== '' ? mb_substr(trim((string)$in['note']), 0, 300) . "\n\n" : '') . 'From SocialFlow Website → Media by ' . $who;
    for ($try = 0; $try < 3; $try++) {
        [$c1, $ref] = gh('GET', "/repos/$REPO/git/ref/heads/" . rawurlencode($BRANCH), $TOKEN); if ($c1 !== 200) { $err = "branch HTTP $c1"; break; }
        $head = $ref['object']['sha'];
        [$c2, $cm] = gh('GET', "/repos/$REPO/git/commits/$head", $TOKEN); if ($c2 !== 200) { $err = "commit HTTP $c2"; break; }
        [$c3, $tr] = gh('POST', "/repos/$REPO/git/trees", $TOKEN, ['base_tree' => $cm['tree']['sha'], 'tree' => $tree]); if ($c3 !== 201) { $err = "tree HTTP $c3: " . ($tr['message'] ?? ''); break; }
        [$c4, $cn] = gh('POST', "/repos/$REPO/git/commits", $TOKEN, ['message' => $msg, 'tree' => $tr['sha'], 'parents' => [$head]]); if ($c4 !== 201) { $err = "commit HTTP $c4: " . ($cn['message'] ?? ''); break; }
        [$c5, $up] = gh('PATCH', "/repos/$REPO/git/refs/heads/" . rawurlencode($BRANCH), $TOKEN, ['sha' => $cn['sha']]);
        if ($c5 === 200) {
            foreach ($done as &$d) {
                $d['name'] = basename($d['path']);
                $d['url'] = preg_match('#^src/assets/(img|video)/(.+)$#', $d['path'], $m) ? $SITE . '/assets/' . $m[1] . '/' . $m[2]
                    : (preg_match('#projects/([^/]+)/(.+)$#', $d['path'], $m) ? $SITE . '/project/' . $m[1] . '/' . $m[2] : null);
            } unset($d);
            try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_media', 'website', ?, 'success', ?)")->execute([mb_substr(implode(', ', array_column($done, 'path')), 0, 500), $who]); } catch (Throwable $e) {}
            wOut(200, ['ok' => true, 'files' => $done, 'commit' => substr($cn['sha'], 0, 7)]);
        }
        $err = "update HTTP $c5: " . ($up['message'] ?? ''); usleep(600000);
    }
    wOut(502, ['error' => 'Could not save: ' . $err . '. Nothing was changed — try again.']);
}

if ($action === 'status') {
    [$c, $r] = gh('GET', "/repos/$REPO", $TOKEN);
    if ($c !== 200) wOut(200, ['connected' => false, 'error' => "GitHub said HTTP $c — check the token and repo name.", 'repo' => $REPO]);
    [$c2, $r2] = gh('GET', "/repos/$REPO/commits?sha=" . rawurlencode($BRANCH) . "&per_page=8", $TOKEN);
    $commits = $c2 === 200 ? array_map(fn($x) => ['sha' => substr($x['sha'], 0, 7), 'msg' => strtok((string)$x['commit']['message'], "\n"), 'by' => $x['commit']['author']['name'] ?? '', 'at' => $x['commit']['author']['date'] ?? ''], $r2) : [];
    wOut(200, ['connected' => true, 'repo' => $REPO, 'branch' => $BRANCH, 'root' => $ROOT, 'site' => $SITE, 'private' => !empty($r['private']), 'can_write' => !empty($r['permissions']['push']), 'commits' => $commits]);
}

if ($action === 'list') {
    $dir = $_GET['dir'] ?? '';
    if (!in_array($dir, ['projects', 'posts', 'pages'], true)) wOut(400, ['error' => 'Unknown folder']);
    [$c, $r] = gh('GET', "/repos/$REPO/git/trees/" . rawurlencode($BRANCH) . "?recursive=1", $TOKEN);
    if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
    $base = ($ROOT ? $ROOT . '/' : '') . $dir . '/';
    $out = [];
    foreach ($r['tree'] ?? [] as $t) {
        if ($t['type'] !== 'blob' || strpos($t['path'], $base) !== 0) continue;
        $rel = substr($t['path'], strlen($base));
        if ($dir === 'projects') {
            if (preg_match('#^([^/_][^/]*)/project\.json$#', $rel, $m)) $out[$m[1]]['json'] = $t['path'];
            elseif (preg_match('#^([^/_][^/]*)/images/(.+)$#', $rel, $m)) $out[$m[1]]['images'][] = $m[2];
        } elseif (preg_match('#^[^/]+\.json$#', $rel)) {
            $out[basename($rel, '.json')] = ['json' => $t['path']];
        }
    }
    wOut(200, ['items' => $out, 'truncated' => !empty($r['truncated'])]);
}

if ($action === 'get') {
    $p = safePath($_GET['path'] ?? '', $ROOT); if (!$p) wOut(400, ['error' => 'Path not allowed']);
    [$c, $r] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=" . rawurlencode($BRANCH), $TOKEN);
    if ($c !== 200) wOut($c === 404 ? 404 : 502, ['error' => "GitHub HTTP $c"]);
    $raw = base64_decode((string)($r['content'] ?? ''));
    $isText = (bool)preg_match('/\.(json|md|txt|html)$/i', $p);
    wOut(200, ['path' => $p, 'sha' => $r['sha'], 'content' => $isText ? $raw : null, 'base64' => $isText ? null : base64_encode($raw)]);
}

if (in_array($action, ['put', 'upload'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $p = safePath($in['path'] ?? '', $ROOT); if (!$p) wOut(400, ['error' => 'Path not allowed']);
    if ($action === 'put') {
        if (!preg_match('/\.json$/i', $p)) wOut(400, ['error' => 'Only .json content files']);
        $content = (string)($in['content'] ?? '');
        if (json_decode($content) === null && json_last_error() !== JSON_ERROR_NONE) wOut(400, ['error' => 'That is not valid JSON — nothing was saved.']);
        $b64 = base64_encode($content);
    } else {
        if (!preg_match('/\.(webp|jpe?g|png|gif|svg|mp4)$/i', $p)) wOut(400, ['error' => 'Only images / mp4']);
        $b64 = preg_replace('#^data:[^;]+;base64,#', '', (string)($in['base64'] ?? ''));
        if (strlen($b64) > 14 * 1024 * 1024) wOut(400, ['error' => 'File too large (max ~10 MB)']);
    }
    $sha = $in['sha'] ?? null;
    if (!$sha) { [$c0, $r0] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=" . rawurlencode($BRANCH), $TOKEN); if ($c0 === 200) $sha = $r0['sha']; }
    $who = $s['email'] ?? 'admin';
    $body = ['message' => mb_substr(trim((string)($in['message'] ?? '')) ?: ("Update " . $p), 0, 200) . "\n\nFrom SocialFlow Website tab by " . $who, 'content' => $b64, 'branch' => $BRANCH];
    if ($sha) $body['sha'] = $sha;
    [$c, $r] = gh('PUT', "/repos/$REPO/contents/" . $ghPath($p), $TOKEN, $body);
    if ($c === 409) wOut(409, ['error' => 'Someone changed this file in the meantime — reload it and try again.']);
    if ($c !== 200 && $c !== 201) wOut(502, ['error' => "GitHub HTTP $c: " . ($r['message'] ?? '')]);
    @unlink(sys_get_temp_dir() . '/sf-web-featured.json'); // featured placements may have changed
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'website', ?, 'success', ?)")->execute(['website_' . $action, $p, $who]); } catch (Throwable $e) {}
    wOut(200, ['ok' => true, 'sha' => $r['content']['sha'] ?? null, 'commit' => substr($r['commit']['sha'] ?? '', 0, 7)]);
}

/* ─────────────────────────── Inbox: files for the website repo chat ───────────────────────────
 * Files go straight from the browser through this script to GitHub, onto a separate branch ("inbox").
 * Nothing is saved on this server, nothing is published, and the site build never sees them (it only builds main).   */
if (in_array($action, ['inbox_upload', 'inbox_list', 'inbox_delete', 'inbox_big', 'inbox_raw', 'inbox_thumb_put', 'inbox_folder_create', 'inbox_folder_delete', 'inbox_move', 'inbox_move_many'], true)) {
    if (!$REPO || !$TOKEN) wOut(200, ['connected' => false, 'error' => 'GitHub is not set up yet (see the Setup tab).']);
    $IB = 'inbox'; $who = $s['email'] ?? 'admin';
    $cleanFolder = function ($f) { $f = trim(preg_replace('/_{2,}/', '_', preg_replace('/\s+/', '-', preg_replace('/[^A-Za-z0-9 _\-]+/u', '', (string)$f))), '-_ '); return mb_substr($f, 0, 50); };
    $ensureBranch = function () use ($REPO, $TOKEN, $IB, $BRANCH) {
        [$cr] = gh('GET', "/repos/$REPO/git/ref/heads/$IB", $TOKEN); if ($cr === 200) return null;
        if ($cr !== 404) return "GitHub HTTP $cr";
        [$cm, $rm] = gh('GET', "/repos/$REPO/git/ref/heads/$BRANCH", $TOKEN); if ($cm !== 200) return "Could not read the $BRANCH branch (HTTP $cm)";
        [$cc, $rc] = gh('POST', "/repos/$REPO/git/refs", $TOKEN, ['ref' => "refs/heads/$IB", 'sha' => $rm['object']['sha']]);
        return $cc === 201 ? null : "Could not create the inbox branch (HTTP $cc) — the token needs Contents: read and write. " . ($rc['message'] ?? '');
    };
    $ibUrl = fn($p) => "https://github.com/$REPO/blob/$IB/" . implode('/', array_map('rawurlencode', explode('/', $p)));
    // Small preview pictures live in one index file on the inbox branch: {file path or "release:ID": data-URI}.
    $thGet = function () use ($REPO, $TOKEN, $IB, $ghPath) {
        [$c, $r] = gh('GET', "/repos/$REPO/contents/inbox/_thumbs.json?ref=$IB", $TOKEN);
        if ($c !== 200) return [[], null];
        $raw = base64_decode((string)($r['content'] ?? ''));
        if ($raw === '' && !empty($r['sha'])) { [$cb, $rb] = gh('GET', "/repos/$REPO/git/blobs/" . $r['sha'], $TOKEN); if ($cb === 200) $raw = base64_decode((string)($rb['content'] ?? '')); }
        $j = json_decode($raw, true);
        return [is_array($j) ? $j : [], $r['sha'] ?? null];
    };
    $thPut = function (array $idx, $sha, $msg) use ($REPO, $TOKEN, $IB, $ghPath) {
        $body = ['message' => $msg, 'content' => base64_encode(json_encode($idx, JSON_UNESCAPED_SLASHES)), 'branch' => $IB]; if ($sha) $body['sha'] = $sha;
        [$c] = gh('PUT', "/repos/$REPO/contents/inbox/_thumbs.json", $TOKEN, $body);
        return $c === 200 || $c === 201;
    };
    if ($action === 'inbox_list') {
        [$thumbs] = $thGet();
        [$c, $r] = gh('GET', "/repos/$REPO/git/trees/$IB?recursive=1", $TOKEN);
        if ($c !== 404 && $c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
        $folders = []; $gitItems = [];
        $when = [];
        if ($c === 200) {
            [$cc, $rcm] = gh('GET', "/repos/$REPO/commits?sha=$IB&per_page=100", $TOKEN);
            if ($cc === 200) foreach ($rcm as $cm) { $first = strtok((string)($cm['commit']['message'] ?? ''), "\n"); if (preg_match('/^Inbox: (.+)$/', $first, $mm) && !preg_match('/^(move |new folder|remove )/i', $mm[1])) $when[$mm[1]] = $cm['commit']['author']['date'] ?? ''; }
            foreach ($r['tree'] ?? [] as $t) if ($t['type'] === 'blob' && strpos($t['path'], 'inbox/') === 0 && $t['path'] !== 'inbox/_thumbs.json') {
                $seg = explode('/', $t['path']); $fo = $seg[1] ?? ''; if ($fo !== '') $folders[$fo] = true;
                if (basename($t['path']) === '.gitkeep') continue;
                $gitItems[] = ['path' => $t['path'], 'name' => basename($t['path']), 'size' => (int)($t['size'] ?? 0), 'url' => $ibUrl($t['path']), 'folder' => $fo, 'date' => $fo, 'added' => $when[basename($t['path'])] ?? ''];
            }
        }
        // Big files: a release file is named "<folder>___<file>". (GitHub turns other separators like "~" into ".", so older moves
        // look like "<folder>.<file>" — those are renamed to the new form here, once, when the first part is a known folder.)
        $items = []; [$cl, $rl] = gh('GET', "/repos/$REPO/releases/tags/inbox-files", $TOKEN);
        if ($cl === 200) foreach ($rl['assets'] ?? [] as $a) {
            $nm = (string)$a['name']; $fo = null; $base = $nm;
            if (strpos($nm, '___') !== false) { [$fo, $base] = explode('___', $nm, 2); }
            elseif (preg_match('/^([A-Za-z0-9_-]+)\.(.+\.[A-Za-z0-9]+)$/', $nm, $m) && isset($folders[$m[1]])) {
                [$fo, $base] = [$m[1], $m[2]];
                [$cp] = gh('PATCH', "/repos/$REPO/releases/assets/" . (int)$a['id'], $TOKEN, ['name' => $fo . '___' . $base]); if ($cp === 200) $nm = $fo . '___' . $base;
            }
            $fo = $fo ?? substr((string)$a['created_at'], 0, 10); $folders[$fo] = true;
            $items[] = ['path' => 'release:' . $a['id'], 'name' => $base, 'asset' => $nm, 'size' => (int)$a['size'], 'url' => $rl['html_url'], 'big' => true, 'folder' => $fo, 'date' => substr((string)$a['created_at'], 0, 10), 'added' => (string)$a['created_at'], 'cmd' => 'gh release download inbox-files -R ' . $REPO . ' -p "' . $nm . '"'];
        }
        $items = array_merge($items, $gitItems);
        usort($items, fn($x, $y) => strcmp($y['folder'] . $y['name'], $x['folder'] . $x['name']));
        wOut(200, ['items' => array_slice($items, 0, 300), 'repo' => $REPO, 'branch' => $IB, 'thumbs' => (object)$thumbs, 'folders' => array_values(array_keys($folders))]);
    }
    // ── Big files (22–200 MB): streamed to a GitHub *release asset* (tag "inbox-files"). Git itself can't hold files over 100 MB. ──
    $RT = 'inbox-files';
    $relGet = function ($create) use ($REPO, $TOKEN, $RT, $BRANCH) {
        [$c, $r] = gh('GET', "/repos/$REPO/releases/tags/$RT", $TOKEN);
        if ($c === 200) return $r;
        if (!$create) return null;
        [$c2, $r2] = gh('POST', "/repos/$REPO/releases", $TOKEN, ['tag_name' => $RT, 'target_commitish' => $BRANCH, 'name' => 'Inbox files', 'body' => 'Large files uploaded from the SocialFlow Website tab for the website chat. Not part of the site.', 'prerelease' => true, 'draft' => false]);
        return $c2 === 201 ? $r2 : null;
    };
    if ($action === 'inbox_big') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wOut(405, ['error' => 'POST only']);
        @set_time_limit(1800); @ignore_user_abort(true);
        $name = preg_replace('/[^A-Za-z0-9._\- ]+/u', '-', basename((string)($_GET['name'] ?? '')));
        $name = preg_replace('/_{3,}/', '_', trim(preg_replace('/\s+/', '-', $name), '.-'));
        if ($name === '' || !preg_match('/\.(jpe?g|png|webp|gif|svg|mp4|mov|webm|pdf|docx?|xlsx?|pptx?|txt|csv|json|zip|md)$/i', $name)) wOut(400, ['error' => 'This file type is not allowed here.']);
        $fo = $cleanFolder($_GET['folder'] ?? ''); if ($fo !== '') $name = $fo . '___' . $name;
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len <= 0) wOut(400, ['error' => 'The server received no data — its PHP upload limit (post_max_size) is probably lower than this file. Ask for it to be raised to 210M.']);
        if ($len > 200 * 1024 * 1024) wOut(400, ['error' => 'File too large (max 200 MB).']);
        $rel = $relGet(true); if (!$rel) wOut(502, ['error' => 'Could not create the "inbox-files" release — the GitHub token needs Contents: read and write.']);
        foreach ($rel['assets'] ?? [] as $a) if ($a['name'] === $name) $name = preg_replace('/(\.[^.]+)$/', '-' . date('His') . '$1', $name);
        $in = fopen('php://input', 'r');
        $ch = curl_init("https://uploads.github.com/repos/$REPO/releases/" . (int)$rel['id'] . "/assets?name=" . rawurlencode($name));
        curl_setopt_array($ch, [CURLOPT_UPLOAD => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_INFILESIZE => $len, CURLOPT_READFUNCTION => function ($c, $fd, $n) use ($in) { return (string)fread($in, $n); },
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1700, CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $TOKEN, 'Accept: application/vnd.github+json', 'User-Agent: SocialFlow-Website-Tab', 'Content-Type: ' . (preg_match('/^[\w.+-]+\/[\w.+-]+$/', (string)($_SERVER['CONTENT_TYPE'] ?? '')) ? $_SERVER['CONTENT_TYPE'] : 'application/octet-stream'), 'Expect:']]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch); fclose($in);
        $j = json_decode((string)$res, true);
        if ($code !== 201) wOut(502, ['error' => 'GitHub upload failed' . ($cerr ? ": $cerr" : " (HTTP $code)") . (isset($j['message']) ? ' — ' . $j['message'] : '')]);
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_inbox_upload', 'website', ?, 'success', ?)")->execute(['release:' . $name, $who]); } catch (Throwable $e) {}
        wOut(200, ['ok' => true, 'path' => 'release:' . $j['id'], 'name' => (strpos($j['name'], '___') !== false ? explode('___', $j['name'], 2)[1] : $j['name']), 'size' => (int)$j['size'], 'cmd' => 'gh release download ' . $RT . ' -R ' . $REPO . ' -p "' . $j['name'] . '"']);
    }
    // Streams one inbox file to the browser (used to build previews). Passes straight through; nothing is stored here.
    if ($action === 'inbox_raw') {
        @set_time_limit(300);
        $aid = (int)($_GET['asset'] ?? 0); $p = trim((string)($_GET['path'] ?? ''), '/');
        if ($aid) { [$cm, $rm] = gh('GET', "/repos/$REPO/releases/assets/$aid", $TOKEN); if ($cm !== 200) wOut(404, ['error' => 'Not found']); $size = (int)$rm['size']; $nm = $rm['name']; $url = "https://api.github.com/repos/$REPO/releases/assets/$aid"; $accept = 'application/octet-stream'; }
        else {
            if (strpos($p, 'inbox/') !== 0 || strpos($p, '..') !== false || $p === 'inbox/_thumbs.json') wOut(400, ['error' => 'Path not allowed']);
            [$cm, $rm] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=$IB", $TOKEN); if ($cm !== 200) wOut(404, ['error' => 'Not found']);
            $size = (int)$rm['size']; $nm = basename($p); $url = "https://api.github.com/repos/$REPO/contents/" . $ghPath($p) . "?ref=$IB"; $accept = 'application/vnd.github.raw';
        }
        if ($size > 60 * 1024 * 1024) wOut(413, ['error' => 'Too large for a preview']);
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'pdf' => 'application/pdf'];
        $ct = $types[strtolower(pathinfo($nm, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        header_remove('Content-Type'); header('Content-Type: ' . $ct); header('Content-Length: ' . $size); header('Cache-Control: private, max-age=600'); header('Content-Security-Policy: sandbox'); header('X-Content-Type-Options: nosniff');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 280, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $TOKEN, 'Accept: ' . $accept, 'User-Agent: SocialFlow-Website-Tab'],
            CURLOPT_WRITEFUNCTION => function ($c, $d) { echo $d; return strlen($d); }]);
        curl_exec($ch); curl_close($ch); exit;
    }
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if ($action === 'inbox_folder_create') {
        $fo = $cleanFolder($in['name'] ?? ''); if ($fo === '' || $fo === '_thumbs') wOut(400, ['error' => 'Give the folder a name (letters, numbers, spaces, - and _).']);
        if ($e = $ensureBranch()) wOut(502, ['error' => $e]);
        [$c, $r] = gh('PUT', "/repos/$REPO/contents/inbox/" . rawurlencode($fo) . "/.gitkeep", $TOKEN, ['message' => "Inbox: new folder $fo", 'content' => base64_encode("folder\n"), 'branch' => $IB]);
        if ($c !== 200 && $c !== 201) wOut(502, ['error' => "GitHub HTTP $c: " . ($r['message'] ?? '')]);
        wOut(200, ['ok' => true, 'folder' => $fo]);
    }
    if ($action === 'inbox_folder_delete') {          // only an EMPTY folder (just its placeholder)
        $fo = $cleanFolder($in['name'] ?? ''); if ($fo === '') wOut(400, ['error' => 'Bad folder']);
        [$ct, $rt] = gh('GET', "/repos/$REPO/git/trees/$IB?recursive=1", $TOKEN); if ($ct !== 200) wOut(502, ['error' => "GitHub HTTP $ct"]);
        foreach ($rt['tree'] ?? [] as $t) if ($t['type'] === 'blob' && strpos($t['path'], "inbox/$fo/") === 0 && basename($t['path']) !== '.gitkeep') wOut(400, ['error' => 'The folder is not empty — move or delete its files first.']);
        [$cg, $rg] = gh('GET', "/repos/$REPO/contents/inbox/" . rawurlencode($fo) . "/.gitkeep?ref=$IB", $TOKEN);
        if ($cg === 200) gh('DELETE', "/repos/$REPO/contents/inbox/" . rawurlencode($fo) . "/.gitkeep", $TOKEN, ['message' => "Inbox: remove folder $fo", 'sha' => $rg['sha'], 'branch' => $IB]);
        wOut(200, ['ok' => true]);
    }
    if ($action === 'inbox_move_many') {                // several files at once: ONE commit for the Git files, a rename for each big file
        $fo = $cleanFolder($in['folder'] ?? ''); $paths = array_values(array_unique(array_filter((array)($in['paths'] ?? []), 'is_string'))); if ($fo === '' || !$paths) wOut(400, ['error' => 'Choose files and a folder']);
        if (count($paths) > 150) wOut(400, ['error' => 'Move at most 150 files at a time']);
        $gitPaths = []; $rel = []; foreach ($paths as $pth) { $pth = trim($pth, '/'); if (strpos($pth, 'release:') === 0) $rel[] = (int)substr($pth, 8); elseif (strpos($pth, 'inbox/') === 0 && strpos($pth, '..') === false && $pth !== 'inbox/_thumbs.json') $gitPaths[] = $pth; }
        $moved = 0; $errs = []; $skipped = [];
        foreach ($rel as $aid) {
            [$cm, $rm] = gh('GET', "/repos/$REPO/releases/assets/$aid", $TOKEN); if ($cm !== 200) { $errs[] = "release file $aid not found"; continue; }
            $base = strpos($rm['name'], '___') !== false ? explode('___', $rm['name'], 2)[1] : $rm['name'];
            if ($rm['name'] === $fo . '___' . $base) { $skipped[] = $base; continue; }
            [$cp, $rp] = gh('PATCH', "/repos/$REPO/releases/assets/$aid", $TOKEN, ['name' => $fo . '___' . $base]); if ($cp === 200) $moved++; else $errs[] = $base . ': ' . ($rp['message'] ?? "HTTP $cp");
        }
        if ($gitPaths) {
            [$cr, $rr] = gh('GET', "/repos/$REPO/git/ref/heads/$IB", $TOKEN); if ($cr !== 200) wOut(502, ['error' => "GitHub HTTP $cr (branch)"]);
            $parent = $rr['object']['sha']; [$cc, $rc] = gh('GET', "/repos/$REPO/git/commits/$parent", $TOKEN); if ($cc !== 200) wOut(502, ['error' => "GitHub HTTP $cc (commit)"]);
            [$ctr, $rtr] = gh('GET', "/repos/$REPO/git/trees/" . $rc['tree']['sha'] . '?recursive=1', $TOKEN); if ($ctr !== 200) wOut(502, ['error' => "GitHub HTTP $ctr (tree)"]);
            $shaOf = []; foreach ($rtr['tree'] ?? [] as $t) if ($t['type'] === 'blob') $shaOf[$t['path']] = $t['sha'];
            $entries = []; $taken = $shaOf; $map = [];
            foreach ($gitPaths as $src) {
                if (!isset($shaOf[$src])) { $errs[] = basename($src) . ': not found'; continue; }
                $dst = "inbox/$fo/" . basename($src); if ($dst === $src) { $skipped[] = basename($src); continue; }
                if (isset($taken[$dst])) $dst = preg_replace('/(\.[^.]+)$/', '-' . substr(md5($src), 0, 4) . '$1', $dst);
                $taken[$dst] = true; $entries[] = ['path' => $dst, 'mode' => '100644', 'type' => 'blob', 'sha' => $shaOf[$src]]; $entries[] = ['path' => $src, 'mode' => '100644', 'type' => 'blob', 'sha' => null]; $map[$src] = $dst;
            }
            if ($entries) {
                [$ct, $rt] = gh('POST', "/repos/$REPO/git/trees", $TOKEN, ['base_tree' => $rc['tree']['sha'], 'tree' => $entries]); if ($ct !== 201) wOut(502, ['error' => "GitHub HTTP $ct (tree): " . ($rt['message'] ?? '')]);
                [$cn, $rn] = gh('POST', "/repos/$REPO/git/commits", $TOKEN, ['message' => 'Inbox: move ' . count($map) . " file(s) to $fo", 'tree' => $rt['sha'], 'parents' => [$parent]]); if ($cn !== 201) wOut(502, ['error' => "GitHub HTTP $cn (commit): " . ($rn['message'] ?? '')]);
                [$cu, $ru] = gh('PATCH', "/repos/$REPO/git/refs/heads/$IB", $TOKEN, ['sha' => $rn['sha']]); if ($cu !== 200) wOut(502, ['error' => "GitHub HTTP $cu (update): " . ($ru['message'] ?? '')]);
                $moved += count($map);
                [$ix, $sh] = $thGet(); $ch = false; foreach ($map as $a1 => $b1) if (isset($ix[$a1])) { $ix[$b1] = $ix[$a1]; unset($ix[$a1]); $ch = true; } if ($ch) $thPut($ix, $sh, 'Move previews');
            }
        }
        wOut(200, ['ok' => true, 'moved' => $moved, 'skipped' => $skipped, 'errors' => $errs, 'asked' => count($paths)]);
    }
    if ($action === 'inbox_move') {
        $fo = $cleanFolder($in['folder'] ?? ''); $src = trim((string)($in['path'] ?? ''), '/'); if ($fo === '') wOut(400, ['error' => 'Choose a folder']);
        if (strpos($src, 'release:') === 0) {              // big file: just rename the release file ("folder~name")
            $aid = (int)substr($src, 8); [$cm, $rm] = gh('GET', "/repos/$REPO/releases/assets/$aid", $TOKEN); if ($cm !== 200) wOut(404, ['error' => 'File not found']);
            $base = strpos($rm['name'], '___') !== false ? explode('___', $rm['name'], 2)[1] : $rm['name'];
            [$cp, $rp] = gh('PATCH', "/repos/$REPO/releases/assets/$aid", $TOKEN, ['name' => $fo . '___' . $base]); if ($cp !== 200) wOut(502, ['error' => "GitHub HTTP $cp: " . ($rp['message'] ?? '')]);
            wOut(200, ['ok' => true, 'path' => $src]);
        }
        if (strpos($src, 'inbox/') !== 0 || strpos($src, '..') !== false) wOut(400, ['error' => 'Path not allowed']);
        $dst = "inbox/$fo/" . basename($src); if ($dst === $src) wOut(200, ['ok' => true, 'path' => $src]);
        [$c0, $r0] = gh('GET', "/repos/$REPO/contents/" . $ghPath($src) . "?ref=$IB", $TOKEN); if ($c0 !== 200) wOut(404, ['error' => 'File not found']);
        [$ce] = gh('GET', "/repos/$REPO/contents/" . $ghPath($dst) . "?ref=$IB", $TOKEN); if ($ce === 200) $dst = preg_replace('/(\.[^.]+)$/', '-' . date('His') . '$1', $dst);
        // Move inside Git without downloading the file: one commit that re-points the same file to its new path.
        [$cr, $rr] = gh('GET', "/repos/$REPO/git/ref/heads/$IB", $TOKEN); if ($cr !== 200) wOut(502, ['error' => "GitHub HTTP $cr (branch)"]);
        $parent = $rr['object']['sha'];
        [$cc, $rc] = gh('GET', "/repos/$REPO/git/commits/$parent", $TOKEN); if ($cc !== 200) wOut(502, ['error' => "GitHub HTTP $cc (commit)"]);
        [$ct, $rt] = gh('POST', "/repos/$REPO/git/trees", $TOKEN, ['base_tree' => $rc['tree']['sha'], 'tree' => [
            ['path' => $dst, 'mode' => '100644', 'type' => 'blob', 'sha' => $r0['sha']],
            ['path' => $src, 'mode' => '100644', 'type' => 'blob', 'sha' => null]]]);
        if ($ct !== 201) wOut(502, ['error' => "GitHub HTTP $ct (tree): " . ($rt['message'] ?? '')]);
        [$cn, $rn] = gh('POST', "/repos/$REPO/git/commits", $TOKEN, ['message' => 'Inbox: move ' . basename($src) . " to $fo", 'tree' => $rt['sha'], 'parents' => [$parent]]);
        if ($cn !== 201) wOut(502, ['error' => "GitHub HTTP $cn (commit): " . ($rn['message'] ?? '')]);
        [$cu, $ru] = gh('PATCH', "/repos/$REPO/git/refs/heads/$IB", $TOKEN, ['sha' => $rn['sha']]);
        if ($cu !== 200) wOut(502, ['error' => "GitHub HTTP $cu (update): " . ($ru['message'] ?? '')]);
        [$ix, $sh] = $thGet(); if (isset($ix[$src])) { $ix[$dst] = $ix[$src]; unset($ix[$src]); $thPut($ix, $sh, 'Move preview'); }
        wOut(200, ['ok' => true, 'path' => $dst]);
    }
    if ($action === 'inbox_thumb_put') {
        $key = (string)($in['path'] ?? ''); $data = (string)($in['data'] ?? '');
        if (!preg_match('#^(inbox/[^\s]+|release:\d+)$#', $key) || strpos($key, '..') !== false) wOut(400, ['error' => 'Bad key']);
        if (!preg_match('#^data:image/jpeg;base64,[A-Za-z0-9+/=]+$#', $data) || strlen($data) > 60000) wOut(400, ['error' => 'Bad preview']);
        [$idx, $sha] = $thGet(); $idx[$key] = $data;
        if (!$thPut($idx, $sha, 'Inbox preview')) wOut(502, ['error' => 'Could not save the preview']);
        wOut(200, ['ok' => true]);
    }
    if ($action === 'inbox_delete' && strpos((string)($in['path'] ?? ''), 'release:') === 0) {
        $aid = (int)substr((string)$in['path'], 8);
        [$c] = gh('DELETE', "/repos/$REPO/releases/assets/$aid", $TOKEN);
        if ($c !== 204) wOut(502, ['error' => "GitHub HTTP $c"]);
        [$ix, $sh] = $thGet(); if (isset($ix[$in['path']])) { unset($ix[$in['path']]); $thPut($ix, $sh, 'Remove preview'); }
        wOut(200, ['ok' => true]);
    }
    if ($action === 'inbox_delete') {
        $p = trim((string)($in['path'] ?? ''), '/');
        if (strpos($p, 'inbox/') !== 0 || strpos($p, '..') !== false) wOut(400, ['error' => 'Path not allowed']);
        [$c0, $r0] = gh('GET', "/repos/$REPO/contents/" . $ghPath($p) . "?ref=$IB", $TOKEN);
        if ($c0 !== 200) wOut(404, ['error' => 'File not found']);
        [$c, $r] = gh('DELETE', "/repos/$REPO/contents/" . $ghPath($p), $TOKEN, ['message' => 'Remove ' . basename($p) . ' from inbox', 'sha' => $r0['sha'], 'branch' => $IB]);
        if ($c !== 200) wOut(502, ['error' => "GitHub HTTP $c"]);
        [$ix, $sh] = $thGet(); if (isset($ix[$p])) { unset($ix[$p]); $thPut($ix, $sh, 'Remove preview'); }
        wOut(200, ['ok' => true]);
    }
    // upload
    $name = preg_replace('/[^A-Za-z0-9._\- ]+/u', '-', basename((string)($in['name'] ?? '')));
    $name = preg_replace('/_{3,}/', '_', trim(preg_replace('/\s+/', '-', $name), '.-'));
    if ($name === '' || !preg_match('/\.(jpe?g|png|webp|gif|svg|mp4|mov|webm|pdf|docx?|xlsx?|pptx?|txt|csv|json|zip|md)$/i', $name)) wOut(400, ['error' => 'This file type is not allowed here (images, video, PDF, Office files, text and zip are).']);
    $b64 = preg_replace('#^data:[^;]*;base64,#', '', (string)($in['base64'] ?? ''));
    if ($b64 === '') wOut(400, ['error' => 'Empty file']);
    if (strlen($b64) > 30 * 1024 * 1024) wOut(400, ['error' => 'File too large for this route (use the big-file route above 22 MB).']);
    if ($e = $ensureBranch()) wOut(502, ['error' => $e]);
    $fo = $cleanFolder($in['folder'] ?? '');
    $path = 'inbox/' . ($fo !== '' ? $fo : (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d')) . '/' . $name;
    [$ce] = gh('GET', "/repos/$REPO/contents/" . $ghPath($path) . "?ref=$IB", $TOKEN);
    if ($ce === 200) $path = preg_replace('/(\.[^.]+)$/', '-' . date('His') . '$1', $path);
    [$c, $r] = gh('PUT', "/repos/$REPO/contents/" . $ghPath($path), $TOKEN, ['message' => "Inbox: $name\n\nUploaded from the SocialFlow Website tab by $who", 'content' => $b64, 'branch' => $IB]);
    if ($c !== 200 && $c !== 201) wOut(502, ['error' => "GitHub HTTP $c: " . ($r['message'] ?? '')]);
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'website_inbox_upload', 'website', ?, 'success', ?)")->execute([$path, $who]); } catch (Throwable $e) {}
    wOut(200, ['ok' => true, 'path' => $path, 'url' => $ibUrl($path), 'size' => (int)($r['content']['size'] ?? 0)]);
}

wOut(400, ['error' => 'Unknown action']);
