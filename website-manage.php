<?php
/**
 * website-manage.php — manage a CLIENT's website from SocialFlow (the "Website" tab on the client page and in the client portal).
 *
 * Everything works from the client's own Website integration (Client → Settings → Integrations → Website): GitHub repo, branch,
 * content/posts folders, site address. The GitHub token stays on the server; the browser never sees it. Each client is separate:
 * the client is always taken from the request and checked against the person's session.
 *
 * Who: the team (admin, account director/manager/executive) can read and write; a client's own portal user can only READ their own site.
 * Delete is admin only.
 *
 * Actions (POST JSON {action, client_id, ...} — or GET ?action=media_file&client_id=&path= for a preview image):
 *   overview        connection details, counts (articles, media files, website-form leads)
 *   articles        the site's articles (title, date, status, link)
 *   create_article  {title, body, image_url?}  writes a new article in the site's own format (translated if the site has 2 languages)
 *   media_list      images / PDFs in the repo, newest folders first
 *   media_file      GET: the file bytes (preview)
 *   media_upload    {filename, data: base64}   commits the file to <media folder>/YYYY/MM/
 *   media_delete    {path}                     admin only
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/website-publish-lib.php';
header('Cache-Control: no-store');

function wm_out(int $code, array $p): void { http_response_code($code); header('Content-Type: application/json'); echo json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$a = authResolve(); $s = $a['session'] ?? null;
if (!$s) wm_out(401, ['error' => 'Not signed in']);
$isTeam = ($s['user_type'] ?? '') === 'team' && in_array($s['role'] ?? '', ['admin', 'account_manager', 'account_director', 'account_executive'], true);
$isClient = ($s['user_type'] ?? '') === 'client';
$isAdmin = ($s['user_type'] ?? '') === 'team' && ($s['role'] ?? '') === 'admin';
if (!$isTeam && !$isClient) wm_out(403, ['error' => 'Not allowed']);

$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_GET;
$action = (string)($in['action'] ?? ($_GET['action'] ?? ''));
$clientId = preg_replace('/[^A-Za-z0-9-]/', '', (string)($in['client_id'] ?? ''));
if ($clientId === '') wm_out(400, ['error' => 'client_id is required']);
// A client's portal user can only ever see their own site.
if ($isClient && (string)($s['client_id'] ?? '') !== $clientId) wm_out(403, ['error' => 'Not allowed']);
$writeActions = ['create_article', 'media_upload', 'media_delete', 'gallery_save', 'photo_add', 'video_add'];
if (in_array($action, $writeActions, true) && !$isTeam) wm_out(403, ['error' => 'Only the team can change the website']);

$pdo = authPdo();
$st = $pdo->prepare("SELECT credentials FROM integrations WHERE app_key = 'website' AND status = 'active' AND client_id = :c LIMIT 1");
$st->execute([':c' => $clientId]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) wm_out(404, ['error' => 'This client has no active Website integration (Client → Settings → Integrations → Website).', 'not_connected' => true]);
$creds = json_decode((string)$row['credentials'], true) ?: [];
$repo = trim((string)($creds['page_id'] ?? '')); $token = gha_resolve_token($repo, trim((string)($creds['access_token'] ?? '')));
if ($repo === '' || $token === '') wm_out(400, ['error' => 'The website connection has no repo or token, or the SocialFlow GitHub App cannot open this repo.']);
$branch = trim((string)($creds['branch'] ?? '')) ?: 'main';
$root = trim((string)($creds['content_root'] ?? 'src/content'), '/');
$postsDir = trim((string)($creds['posts_dir'] ?? 'posts'), '/') ?: 'posts';
$site = rtrim(trim((string)($creds['site_url'] ?? '')), '/');
$blogPath = trim((string)($creds['blog_path'] ?? 'blog'), '/');
$langs = array_values(array_filter(array_map('trim', explode(',', strtolower((string)($creds['languages'] ?? 'en')))))) ?: ['en'];
$mediaDirCfg = trim((string)($creds['media_dir'] ?? ''), '/');

const WM_MEDIA_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'];            // what can be uploaded / previewed (videos stay on YouTube or Vimeo as links)
const WM_LIST_EXT  = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'pdf', 'mp4', 'webm', 'mov'];

/** All blobs of the branch (path, size). */
function wm_tree(string $repo, string $token, string $branch): array {
    [$c, $r] = wp_gh('GET', $repo, $token, '/git/trees/' . rawurlencode($branch) . '?recursive=1');
    if ($c !== 200) return ['error' => $c === 404 ? 'GitHub cannot find this repo or branch.' : ($c === 401 ? 'GitHub rejected the token (expired or wrong).' : "GitHub HTTP $c")];
    $out = [];
    foreach ($r['tree'] ?? [] as $t) if (($t['type'] ?? '') === 'blob') $out[] = ['path' => $t['path'], 'size' => (int)($t['size'] ?? 0)];
    return ['files' => $out, 'truncated' => !empty($r['truncated'])];
}
function wm_ext(string $p): string { return strtolower(pathinfo($p, PATHINFO_EXTENSION)); }
function wm_safe_path(string $p): ?string {
    $p = trim(str_replace('\\', '/', $p), '/');
    if ($p === '' || strpos($p, '..') !== false || preg_match('#(^|/)\.#', $p) || preg_match('#(^|/)(node_modules|\.git)(/|$)#', $p)) return null;
    return $p;
}
/** Fetches many JSON files from GitHub in parallel (raw contents). Returns path => decoded array|null. */
function wm_fetch_json_many(string $repo, string $token, string $branch, array $paths): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($paths as $p) {
        $ch = curl_init('https://api.github.com/repos/' . $repo . '/contents/' . wp_path($p) . '?ref=' . rawurlencode($branch));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github.raw', 'User-Agent: SocialFlow-Website-Manager']]);
        curl_multi_add_handle($mh, $ch); $hs[$p] = $ch;
    }
    do { $st = curl_multi_exec($mh, $active); if ($active) curl_multi_select($mh, 1.0); } while ($active && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $p => $ch) { $j = json_decode((string)curl_multi_getcontent($ch), true); $out[$p] = is_array($j) ? $j : null; curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    curl_multi_close($mh);
    return $out;
}
/** A readable title from an article of any shape. */
function wm_title(array $j, string $fallback): string {
    foreach (['title', 'name', 'headline'] as $k) { $v = $j[$k] ?? null; if (is_string($v) && trim($v) !== '') return trim($v); if (is_array($v)) foreach (['en', 'ar'] as $l) if (is_string($v[$l] ?? null) && trim($v[$l]) !== '') return trim($v[$l]); }
    foreach (['en', 'ar'] as $l) { $o = $j[$l] ?? null; if (is_array($o) && is_string($o['title'] ?? null) && trim($o['title']) !== '') return trim($o['title']); }
    return $fallback;
}
function wm_media_dir(array $files, string $cfg, string $root = ''): string {
    if ($cfg !== '') return $cfg;
    // a site with a content/ folder managed by SocialFlow keeps uploads in <content>/media (the build publishes them)
    if ($root !== '') foreach ($files as $f) if ($f['path'] === $root . '/gallery.json' || $f['path'] === $root . '/videos.json' || strpos($f['path'], $root . '/media/') === 0) return $root . '/media';
    $count = [];
    foreach ($files as $f) if (in_array(wm_ext($f['path']), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) && preg_match('#^(.*/media)(/|$)#i', $f['path'], $m)) $count[$m[1]] = ($count[$m[1]] ?? 0) + 1;
    if ($count) { arsort($count); return (string)array_key_first($count); }
    return 'content/media';
}

// ---------- Media page lists (gallery.json / videos.json) ----------
function wm_log(PDO $pdo, string $action, string $details, string $by): void {
    try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), :a, 'website', :d, 'success', :u)")->execute([':a' => $action, ':d' => $details, ':u' => $by]); } catch (Throwable $e) {}
}
function wm_list_path(string $root, string $kind): string { return ($root !== '' ? $root . '/' : '') . ($kind === 'videos' ? 'videos.json' : 'gallery.json'); }
/** [items|null, sha] — accepts a plain array or {"items": [...]} */
function wm_read_list(string $repo, string $token, string $branch, string $path): array {
    [$c, $r] = wp_gh('GET', $repo, $token, '/contents/' . wp_path($path) . '?ref=' . rawurlencode($branch));
    if ($c !== 200 || !isset($r['content'])) return [null, ''];
    $j = json_decode((string)base64_decode(str_replace("\n", '', (string)$r['content'])), true);
    if (isset($j['items']) && is_array($j['items'])) $j = $j['items'];
    return [is_array($j) ? array_values($j) : null, (string)($r['sha'] ?? '')];
}
function wm_write_list(string $repo, string $token, string $branch, string $path, array $items, string $sha, string $msg): array {
    $json = json_encode(array_values($items), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $json = preg_replace_callback('/^( +)/m', fn($m) => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";   // 2-space indent like the site's files
    $body = ['message' => $msg, 'content' => base64_encode($json), 'branch' => $branch];
    if ($sha !== '') $body['sha'] = $sha;
    [$c, $r] = wp_gh('PUT', $repo, $token, '/contents/' . wp_path($path), $body);
    if ($c === 422 && stripos((string)($r['message'] ?? ''), 'sha') !== false) $c = 409;
    return [$c, $r];
}
/** "/media/2025/03/x.webp" → the repo file (the build converts jpg/png to webp, so any of the three counts) */
function wm_resolve_media(string $root, string $src, array $files): ?string {
    if (!preg_match('#^/media/(.+)\.(webp|jpg|jpeg|png)$#i', $src, $m)) return null;
    $stem = ($root !== '' ? $root . '/' : '') . 'media/' . $m[1];
    foreach (['webp', 'jpg', 'png', 'jpeg'] as $e) if (in_array("$stem.$e", $files, true)) return "$stem.$e";
    return null;
}
/** project slugs from tags.json (array of {slug|id|key} or an object keyed by slug) */
function wm_projects(string $repo, string $token, string $branch, string $root): array {
    static $cache = null; if ($cache !== null) return $cache;
    $p = ($root !== '' ? $root . '/' : '') . 'tags.json';
    $j = wm_fetch_json_many($repo, $token, $branch, [$p])[$p] ?? null; $out = [];
    $list = $j['projects'] ?? [];
    if (is_array($list)) foreach ($list as $k => $v) {
        $slug = is_array($v) ? (string)($v['slug'] ?? $v['id'] ?? $v['key'] ?? (is_string($k) ? $k : '')) : (is_string($k) ? $k : (string)$v);
        if ($slug === '') continue;
        $label = is_array($v) ? (string)(is_array($v['en'] ?? null) ? ($v['en']['name'] ?? $v['en']['title'] ?? $slug) : ($v['en'] ?? $v['name'] ?? $v['title'] ?? $v['name_en'] ?? $slug)) : (is_string($v) && is_string($k) ? $v : $slug);
        $out[] = ['slug' => $slug, 'label' => $label];
    }
    return $cache = $out;
}
function wm_text($v): string { return trim(str_replace(['—', '–'], ['-', '-'], preg_replace('/\s+/u', ' ', strip_tags((string)$v)))); }
function wm_clean_name(string $file, string $caption): string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION)); if ($ext === 'jpeg') $ext = 'jpg';
    $base = $caption !== '' ? $caption : pathinfo($file, PATHINFO_FILENAME);
    $base = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base) : $base;
    $base = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9]+/', '-', strtolower($base))), '-');
    $base = substr($base, 0, 60) ?: ('photo-' . date('Ymd-His'));
    if (strlen($base) < 4) $base .= '-' . date('Ymd-His');
    return $base . '.' . $ext;
}
/** [provider, id] from a YouTube / Vimeo link or a bare id */
function wm_video_id(string $u): array {
    $u = trim($u);
    if (preg_match('#(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $u, $m)) return ['youtube', $m[1]];
    if (preg_match('#vimeo\.com/(?:video/|channels/[^/]+/)?(\d{5,})#', $u, $m)) return ['vimeo', $m[1]];
    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $u)) return ['youtube', $u];
    return [null, null];
}
/** Same rules as the site's tools/check_content.py, so a save can never break the deploy. Fills $clean. */
function wm_validate_list(string $kind, array $items, array $files, string $root, array $projects, array &$clean): array {
    $errs = []; $seen = []; $slugs = array_column($projects, 'slug'); $clean = [];
    $keys = $kind === 'photos' ? ['src', 'alt_en', 'alt_ar', 'project', 'date', 'featured'] : ['provider', 'id', 'title_en', 'title_ar', 'cover', 'orientation', 'project', 'date', 'featured'];
    foreach ($items as $i => $it) {
        $n = '#' . ($i + 1);
        if (!is_array($it)) { $errs[] = "$n is not an item"; continue; }
        $o = [];
        foreach ($keys as $k) if (array_key_exists($k, $it)) $o[$k] = $it[$k];
        foreach (['alt_en', 'alt_ar', 'title_en', 'title_ar'] as $k) if (isset($o[$k])) { $o[$k] = wm_text($o[$k]); if ($o[$k] === '') unset($o[$k]); }
        if (isset($o['project']) && (string)$o['project'] === '') unset($o['project']);
        if (isset($o['project']) && $slugs && !in_array($o['project'], $slugs, true)) $errs[] = "$n: unknown project \"{$o['project']}\"";
        if (isset($o['date']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$o['date'])) $errs[] = "$n: date must be YYYY-MM-DD";
        if (array_key_exists('featured', $o)) $o['featured'] = (bool)$o['featured'];
        if ($kind === 'photos') {
            $src = (string)($o['src'] ?? '');
            if (!wm_resolve_media($root, $src, $files)) $errs[] = "$n: photo file not found ($src)";
            $key = $src;
        } else {
            $p = (string)($o['provider'] ?? '');
            if ($p === 'youtube' && !preg_match('/^[A-Za-z0-9_-]{11}$/', (string)($o['id'] ?? ''))) $errs[] = "$n: YouTube id must be 11 characters";
            elseif ($p === 'vimeo' && !preg_match('/^\d+$/', (string)($o['id'] ?? ''))) $errs[] = "$n: Vimeo id must be digits";
            elseif (!in_array($p, ['youtube', 'vimeo'], true)) $errs[] = "$n: provider must be youtube or vimeo";
            if (isset($o['orientation']) && !in_array($o['orientation'], ['landscape', 'portrait'], true)) $errs[] = "$n: orientation must be landscape or portrait";
            if (isset($o['cover']) && $o['cover'] !== '' && !wm_resolve_media($root, (string)$o['cover'], $files)) $errs[] = "$n: cover file not found";
            if (isset($o['cover']) && $o['cover'] === '') unset($o['cover']);
            $key = $p . ':' . ($o['id'] ?? '');
        }
        if (isset($seen[$key])) $errs[] = "$n is a duplicate of #" . $seen[$key];
        $seen[$key] = $i + 1;
        $clean[] = $o;
    }
    return $errs;
}

switch ($action) {

    case 'overview': {
        $tree = wm_tree($repo, $token, $branch);
        if (isset($tree['error'])) wm_out(502, ['error' => $tree['error']]);
        $base = ($root !== '' ? $root . '/' : '') . $postsDir . '/'; $articles = 0; $media = 0;
        foreach ($tree['files'] as $f) {
            if (strpos($f['path'], $base) === 0 && preg_match('#^[^/_][^/]*\.json$#', substr($f['path'], strlen($base)))) $articles++;
            if (in_array(wm_ext($f['path']), WM_LIST_EXT, true) && !preg_match('#(^|/)(node_modules|\.git)(/|$)#', $f['path'])) $media++;
        }
        $leads = ['total' => 0, 'last30' => 0];
        if ($isTeam) { try {
            $q = $pdo->prepare("SELECT COUNT(*), SUM(created_at >= (NOW() - INTERVAL 30 DAY)) FROM leads WHERE client_id = :c AND source = 'website'"); $q->execute([':c' => $clientId]);
            [$t, $l30] = $q->fetch(PDO::FETCH_NUM); $leads = ['total' => (int)$t, 'last30' => (int)$l30];
        } catch (Throwable $e) {} }
        $paths = array_column($tree['files'], 'path');
        wm_out(200, ['ok' => true, 'repo' => $repo, 'branch' => $branch, 'site_url' => $site, 'languages' => $langs, 'content_folder' => $root, 'articles_folder' => $base,
            'blog_path' => $blogPath, 'articles' => $articles, 'media' => $media, 'leads' => $leads, 'can_write' => $isTeam, 'is_admin' => $isAdmin,
            'has_gallery' => in_array(wm_list_path($root, 'photos'), $paths, true), 'has_videos' => in_array(wm_list_path($root, 'videos'), $paths, true),
            'upload_dir' => wm_media_dir($tree["files"], $mediaDirCfg, $root), 'truncated' => $tree['truncated']]);
    }

    // ---- visitors (from website-visit.php) and form leads, last 30 days — read-only, the portal can see its own
    case 'traffic': {
        $days = []; for ($i = 29; $i >= 0; $i--) $days[date('Y-m-d', strtotime("-$i day"))] = ['date' => date('Y-m-d', strtotime("-$i day")), 'visitors' => 0, 'pageviews' => 0, 'leads' => 0];
        $pages = []; $tracking = false;
        try {
            $q = $pdo->prepare("SELECT day, visitors, pageviews FROM website_visits_daily WHERE client_id = :c AND day >= CURDATE() - INTERVAL 29 DAY"); $q->execute([':c' => $clientId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($days[$r['day']])) { $days[$r['day']]['visitors'] = (int)$r['visitors']; $days[$r['day']]['pageviews'] = (int)$r['pageviews']; $tracking = true; }
            $q = $pdo->prepare("SELECT path, SUM(views) v FROM website_pages_daily WHERE client_id = :c AND day >= CURDATE() - INTERVAL 29 DAY GROUP BY path ORDER BY v DESC LIMIT 10"); $q->execute([':c' => $clientId]);
            $pages = array_map(fn($r) => ['path' => $r['path'], 'views' => (int)$r['v']], $q->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {}   // tables are created by the first visit
        try {
            $q = $pdo->prepare("SELECT DATE(created_at) d, COUNT(*) n FROM leads WHERE client_id = :c AND source = 'website' AND created_at >= CURDATE() - INTERVAL 29 DAY GROUP BY DATE(created_at)"); $q->execute([':c' => $clientId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($days[$r['d']])) $days[$r['d']]['leads'] = (int)$r['n'];
        } catch (Throwable $e) {}
        $d = array_values($days);
        wm_out(200, ['ok' => true, 'tracking' => $tracking, 'days' => $d, 'pages' => $pages,
            'totals' => ['visitors' => array_sum(array_column($d, 'visitors')), 'pageviews' => array_sum(array_column($d, 'pageviews')), 'leads' => array_sum(array_column($d, 'leads'))]]);
    }

    // ---- the site's Media page: photos (gallery.json) and videos (videos.json), with the same rules the site's build checks
    case 'gallery_get': {
        $kind = ($in['kind'] ?? '') === 'videos' ? 'videos' : 'photos';
        $tree = wm_tree($repo, $token, $branch);
        if (isset($tree['error'])) wm_out(502, ['error' => $tree['error']]);
        [$items, $sha] = wm_read_list($repo, $token, $branch, wm_list_path($root, $kind));
        if ($items === null) wm_out(404, ['error' => 'This site has no ' . ($kind === 'videos' ? 'videos.json' : 'gallery.json') . ' yet.']);
        $files = array_column($tree['files'], 'path');
        foreach ($items as &$it) {
            $src = $kind === 'photos' ? ($it['src'] ?? '') : ($it['cover'] ?? '');
            $it['_path'] = $src ? wm_resolve_media($root, (string)$src, $files) : null;   // the repo file behind the /media/...webp address (for the preview)
        }
        unset($it);
        wm_out(200, ['ok' => true, 'kind' => $kind, 'items' => $items, 'sha' => $sha, 'projects' => wm_projects($repo, $token, $branch, $root), 'upload_dir' => wm_media_dir($tree['files'], $mediaDirCfg, $root)]);
    }

    case 'gallery_save': {
        $kind = ($in['kind'] ?? '') === 'videos' ? 'videos' : 'photos';
        $items = is_array($in['items'] ?? null) ? array_values($in['items']) : null;
        if ($items === null) wm_out(400, ['error' => 'items is required']);
        $tree = wm_tree($repo, $token, $branch);
        if (isset($tree['error'])) wm_out(502, ['error' => $tree['error']]);
        $clean = []; $errs = wm_validate_list($kind, $items, array_column($tree['files'], 'path'), $root, wm_projects($repo, $token, $branch, $root), $clean);
        if ($errs) wm_out(422, ['error' => 'Not saved: ' . implode(' · ', array_slice($errs, 0, 5))]);
        [$code, $res] = wm_write_list($repo, $token, $branch, wm_list_path($root, $kind), $clean, (string)($in['sha'] ?? ''), 'Update ' . ($kind === 'videos' ? 'videos' : 'photos') . ' order and details (via SocialFlow)');
        if ($code === 409) wm_out(409, ['error' => 'Someone changed the list meanwhile. Refresh, then make your change again.']);
        if ($code !== 200 && $code !== 201) wm_out(502, ['error' => 'GitHub did not accept the change (' . ($res['message'] ?? "HTTP $code") . ')']);
        wm_log($pdo, 'Website ' . $kind . ' updated', "client={$clientId} items=" . count($clean), (string)($s['email'] ?? 'team'));
        wm_out(200, ['ok' => true, 'sha' => $res['content']['sha'] ?? null, 'count' => count($clean)]);
    }

    case 'photo_add': {
        if (wm_text($in['alt_en'] ?? '') === '') wm_out(422, ['error' => 'Write an English caption (it is the photo description for Google and screen readers).']);
        $name = wm_clean_name((string)($in['filename'] ?? ''), (string)($in['alt_en'] ?? ''));
        $ext = wm_ext($name);
        if (!in_array($ext, ['jpg', 'png', 'webp'], true)) wm_out(422, ['error' => 'Use a JPG, PNG or WebP photo.']);
        $bin = base64_decode((string)($in['data'] ?? ''), true);
        if ($bin === false || strlen($bin) < 200) wm_out(422, ['error' => 'The photo is empty or could not be read.']);
        if (strlen($bin) > 10 * 1024 * 1024) wm_out(413, ['error' => 'The photo is bigger than 10 MB. Compress it first.']);
        $listPath = wm_list_path($root, 'photos');
        [$items, $sha] = wm_read_list($repo, $token, $branch, $listPath);
        if ($items === null) wm_out(404, ['error' => 'This site has no gallery.json yet.']);
        $y = date('Y'); $m = date('m'); $stem = pathinfo($name, PATHINFO_FILENAME);
        $dir = trim($root . '/media/' . $y . '/' . $m, '/');
        [$ec] = wp_gh('GET', $repo, $token, '/contents/' . wp_path("$dir/$stem.$ext") . '?ref=' . rawurlencode($branch));
        if ($ec === 200) $stem .= '-' . date('His');
        $entry = ['src' => "/media/$y/$m/$stem.webp", 'alt_en' => wm_text($in['alt_en'] ?? ''), 'alt_ar' => wm_text($in['alt_ar'] ?? ''),
                  'project' => (string)($in['project'] ?? ''), 'date' => date('Y-m-d'), 'featured' => !empty($in['featured'])];
        if ($entry['alt_ar'] === '') unset($entry['alt_ar']);
        // check the entry exactly like the site will, BEFORE anything is committed (the image is treated as present)
        $clean = []; $errs = wm_validate_list('photos', array_merge([$entry], $items), array_merge(array_column(wm_tree($repo, $token, $branch)['files'] ?? [], 'path'), ["$dir/$stem.$ext"]), $root, wm_projects($repo, $token, $branch, $root), $clean);
        if ($errs) wm_out(422, ['error' => 'Not added: ' . implode(' · ', array_slice($errs, 0, 4))]);
        [$pc, $pr] = wp_gh('PUT', $repo, $token, '/contents/' . wp_path("$dir/$stem.$ext"), ['message' => "Add photo: $stem (via SocialFlow)", 'content' => base64_encode($bin), 'branch' => $branch]);
        if ($pc !== 200 && $pc !== 201) wm_out(502, ['error' => 'GitHub did not accept the photo (' . ($pr['message'] ?? "HTTP $pc") . ')']);
        [$code, $res] = wm_write_list($repo, $token, $branch, $listPath, $clean, $sha, "Add photo to the gallery: $stem (via SocialFlow)");
        if ($code !== 200 && $code !== 201) wm_out(502, ['error' => 'The photo was uploaded but the gallery list could not be updated (' . ($res['message'] ?? "HTTP $code") . '). Refresh and add it again.']);
        wm_log($pdo, 'Website photo added', "client={$clientId} src={$entry['src']}", (string)($s['email'] ?? 'team'));
        wm_out(200, ['ok' => true, 'item' => $entry]);
    }

    case 'video_add': {
        [$prov, $vid] = wm_video_id((string)($in['url'] ?? ''));
        if (wm_text($in['title_en'] ?? '') === '') wm_out(422, ['error' => 'Write an English title for the video.']);
        if (!$prov) wm_out(422,['error' => 'Paste a YouTube or Vimeo link (for example https://youtu.be/… or https://vimeo.com/…).']);
        $listPath = wm_list_path($root, 'videos');
        [$items, $sha] = wm_read_list($repo, $token, $branch, $listPath);
        if ($items === null) wm_out(404, ['error' => 'This site has no videos.json yet.']);
        $entry = ['provider' => $prov, 'id' => $vid, 'title_en' => wm_text($in['title_en'] ?? ''), 'title_ar' => wm_text($in['title_ar'] ?? ''),
                  'orientation' => ($in['orientation'] ?? '') === 'portrait' ? 'portrait' : 'landscape', 'project' => (string)($in['project'] ?? ''), 'date' => date('Y-m-d'), 'featured' => !empty($in['featured'])];
        if ($entry['title_ar'] === '') unset($entry['title_ar']);
        $treeFiles = array_column(wm_tree($repo, $token, $branch)['files'] ?? [], 'path');
        // optional cover image: uploaded to <content>/media/YYYY/MM/ like a photo, then referenced as /media/.../name.webp
        $coverBin = null; $coverPath = null;
        if (!empty($in['cover_data'])) {
            $cname = wm_clean_name((string)($in['cover_filename'] ?? 'cover.jpg'), 'cover-' . $entry['title_en']);
            $cext = wm_ext($cname);
            if (!in_array($cext, ['jpg', 'png', 'webp'], true)) wm_out(422, ['error' => 'The cover must be a JPG, PNG or WebP image.']);
            $coverBin = base64_decode((string)$in['cover_data'], true);
            if ($coverBin === false || strlen($coverBin) < 200) wm_out(422, ['error' => 'The cover image is empty or could not be read.']);
            if (strlen($coverBin) > 10 * 1024 * 1024) wm_out(413, ['error' => 'The cover is bigger than 10 MB. Compress it first.']);
            $y = date('Y'); $m = date('m'); $stem = pathinfo($cname, PATHINFO_FILENAME); $dir = trim($root . '/media/' . $y . '/' . $m, '/');
            if (in_array("$dir/$stem.$cext", $treeFiles, true)) $stem .= '-' . date('His');
            $coverPath = "$dir/$stem.$cext"; $entry['cover'] = "/media/$y/$m/$stem.webp"; $treeFiles[] = $coverPath;
        }
        $clean = []; $errs = wm_validate_list('videos', array_merge([$entry], $items), $treeFiles, $root, wm_projects($repo, $token, $branch, $root), $clean);
        if ($errs) wm_out(422, ['error' => 'Not added: ' . implode(' · ', array_slice($errs, 0, 4))]);
        if ($coverBin !== null) {
            [$pc, $pr] = wp_gh('PUT', $repo, $token, '/contents/' . wp_path($coverPath), ['message' => 'Add video cover (via SocialFlow)', 'content' => base64_encode($coverBin), 'branch' => $branch]);
            if ($pc !== 200 && $pc !== 201) wm_out(502, ['error' => 'GitHub did not accept the cover (' . ($pr['message'] ?? "HTTP $pc") . ')']);
        }
        [$code, $res] = wm_write_list($repo, $token, $branch, $listPath, $clean, $sha, "Add video: {$entry['title_en']} (via SocialFlow)");
        if ($code === 409) wm_out(409, ['error' => 'Someone changed the videos meanwhile. Refresh and add it again.']);
        if ($code !== 200 && $code !== 201) wm_out(502, ['error' => 'GitHub did not accept the change (' . ($res['message'] ?? "HTTP $code") . ')']);
        wm_log($pdo, 'Website video added', "client={$clientId} {$prov}:{$vid}", (string)($s['email'] ?? 'team'));
        wm_out(200, ['ok' => true, 'item' => $entry]);
    }

    case 'articles': {
        $scan = wp_scan($repo, $token, $branch, $root, $postsDir);
        if (isset($scan['error'])) wm_out(502, ['error' => $scan['error']]);
        $paths = array_slice(array_reverse($scan['files']), 0, 60);
        $docs = wm_fetch_json_many($repo, $token, $branch, $paths); $list = [];
        foreach ($paths as $p) {
            $j = $docs[$p] ?? null; $slug = pathinfo($p, PATHINFO_FILENAME);
            $date = is_array($j) ? (string)($j['date'] ?? $j['published_at'] ?? $j['createdAt'] ?? '') : '';
            $flag = is_array($j) ? ($j['published'] ?? ($j['status'] ?? null)) : null;
            $status = $flag === false || $flag === 0 || (is_string($flag) && in_array(strtolower($flag), ['draft', 'unpublished', 'false'], true)) ? 'draft' : 'published';
            $list[] = ['slug' => $slug, 'title' => $j ? wm_title($j, $slug) : $slug, 'date' => $date, 'status' => $status,
                'url' => $site ? $site . '/' . ($blogPath !== '' ? $blogPath . '/' : '') . $slug . '/' : null, 'path' => $p];
        }
        usort($list, fn($x, $y) => strcmp((string)$y['date'], (string)$x['date']));
        wm_out(200, ['ok' => true, 'articles' => $list, 'total' => count($scan['files']), 'shown' => count($list), 'folder' => $scan['base']]);
    }

    case 'create_article': {
        $title = trim((string)($in['title'] ?? '')); $body = trim((string)($in['body'] ?? ''));
        if ($title === '' || mb_strlen($body) < 40) wm_out(422, ['error' => 'Write a title and the article text (at least a few sentences).']);
        $img = trim((string)($in['image_url'] ?? ''));
        if ($img !== '' && !preg_match('#^https://#i', $img)) wm_out(422, ['error' => 'The image link must start with https://']);
        $post = ['title' => mb_substr($title, 0, 200), 'caption' => mb_substr($body, 0, 20000), 'client_id' => $clientId, 'design_urls' => json_encode($img !== '' ? [$img] : []), 'design_assets' => '[]'];
        if (!empty($in['image_data'])) {   // cover uploaded from the computer
            $ib = base64_decode((string)$in['image_data'], true); $ie = strtolower(pathinfo((string)($in['image_filename'] ?? ''), PATHINFO_EXTENSION)); if ($ie === 'jpeg') $ie = 'jpg';
            if (!in_array($ie, ['jpg', 'png', 'webp'], true)) wm_out(422, ['error' => 'The cover must be a JPG, PNG or WebP image.']);
            if ($ib === false || strlen($ib) < 500) wm_out(422, ['error' => 'The cover image is empty or could not be read.']);
            if (strlen($ib) > 10 * 1024 * 1024) wm_out(413, ['error' => 'The cover is bigger than 10 MB. Compress it first.']);
            $post['_image_bin'] = $ib; $post['_image_ext'] = $ie; $post['design_urls'] = '[]';
        }
        [$code, $resp] = website_publish_article($pdo, $creds, $post);
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Website article created', 'website', :d, :s, :u)")
            ->execute([':d' => "client={$clientId} title=" . mb_substr($title, 0, 120) . ($code === 200 ? ' url=' . ($resp['url'] ?? '') : ' error=' . mb_substr((string)($resp['error'] ?? ''), 0, 200)), ':s' => $code === 200 ? 'success' : 'error', ':u' => (string)($s['email'] ?? 'team')]); } catch (Throwable $e) {}
        wm_out($code, $resp);
    }

    case 'media_list': {
        $tree = wm_tree($repo, $token, $branch);
        if (isset($tree['error'])) wm_out(502, ['error' => $tree['error']]);
        $files = array_values(array_filter($tree['files'], fn($f) => in_array(wm_ext($f['path']), WM_LIST_EXT, true) && !preg_match('#(^|/)(node_modules|\.git)(/|$)#', $f['path'])));
        usort($files, fn($x, $y) => strcmp($y['path'], $x['path']));
        $total = count($files); $files = array_slice($files, 0, 400);
        $out = array_map(fn($f) => ['path' => $f['path'], 'size' => $f['size'], 'ext' => wm_ext($f['path']), 'type' => in_array(wm_ext($f['path']), ['mp4', 'webm', 'mov'], true) ? 'video' : (wm_ext($f['path']) === 'pdf' ? 'pdf' : 'image')], $files);
        wm_out(200, ['ok' => true, 'files' => $out, 'total' => $total, 'upload_dir' => wm_media_dir($tree["files"], $mediaDirCfg, $root)]);
    }

    case 'media_file': {
        $p = wm_safe_path((string)($in['path'] ?? ''));
        if (!$p || !in_array(wm_ext($p), WM_LIST_EXT, true)) wm_out(400, ['error' => 'Not a media file']);
        $ch = curl_init('https://api.github.com/repos/' . $repo . '/contents/' . wp_path($p) . '?ref=' . rawurlencode($branch));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github.raw', 'User-Agent: SocialFlow-Website-Manager']]);
        $bin = curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($c !== 200 || $bin === false) wm_out($c === 404 ? 404 : 502, ['error' => 'Could not read the file']);
        if (strlen($bin) > 12 * 1024 * 1024) wm_out(413, ['error' => 'File too large to preview']);
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'][wm_ext($p)] ?? 'application/octet-stream';
        if (wm_ext($p) === 'svg') { header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\''); }
        header('Content-Type: ' . $mime); header('Cache-Control: private, max-age=3600'); header('X-Content-Type-Options: nosniff');
        echo $bin; exit;
    }

    case 'media_upload': {
        $name = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', basename((string)($in['filename'] ?? ''))));
        $name = trim(preg_replace('/-+/', '-', $name), '-.');
        $ext = wm_ext($name);
        if ($name === '' || !in_array($ext, WM_MEDIA_EXT, true)) wm_out(422, ['error' => 'Allowed files: JPG, PNG, WebP, GIF or PDF. Videos: keep them on YouTube or Vimeo and use the link.']);
        $bin = base64_decode((string)($in['data'] ?? ''), true);
        if ($bin === false || strlen($bin) < 200) wm_out(422, ['error' => 'The file is empty or could not be read.']);
        if (strlen($bin) > 5 * 1024 * 1024) wm_out(413, ['error' => 'The file is bigger than 5 MB. Compress it first (images rarely need more than 1-2 MB).']);
        $tree = wm_tree($repo, $token, $branch);
        if (isset($tree['error'])) wm_out(502, ['error' => $tree['error']]);
        $dir = trim(wm_media_dir($tree["files"], $mediaDirCfg, $root), '/') . '/' . date('Y') . '/' . date('m');
        $path = $dir . '/' . $name;
        [$ec] = wp_gh('GET', $repo, $token, '/contents/' . wp_path($path) . '?ref=' . rawurlencode($branch));
        if ($ec === 200) { $path = $dir . '/' . pathinfo($name, PATHINFO_FILENAME) . '-' . date('His') . '.' . $ext; }
        [$pc, $pr] = wp_gh('PUT', $repo, $token, '/contents/' . wp_path($path), ['message' => 'Add media: ' . $name . ' (via SocialFlow)', 'content' => base64_encode($bin), 'branch' => $branch]);
        if ($pc !== 200 && $pc !== 201) wm_out(502, ['error' => 'GitHub did not accept the file (' . ($pr['message'] ?? "HTTP $pc") . ')']);
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Website media added', 'website', :d, 'success', :u)")->execute([':d' => "client={$clientId} path={$path}", ':u' => (string)($s['email'] ?? 'team')]); } catch (Throwable $e) {}
        wm_out(200, ['ok' => true, 'path' => $path, 'size' => strlen($bin)]);
    }

    case 'media_delete': {
        if (!$isAdmin) wm_out(403, ['error' => 'Only an admin can delete files from the website']);
        $p = wm_safe_path((string)($in['path'] ?? ''));
        if (!$p || !in_array(wm_ext($p), WM_LIST_EXT, true)) wm_out(400, ['error' => 'Not a media file']);
        [$gc, $gr] = wp_gh('GET', $repo, $token, '/contents/' . wp_path($p) . '?ref=' . rawurlencode($branch));
        if ($gc !== 200 || empty($gr['sha'])) wm_out(404, ['error' => 'File not found']);
        [$dc, $dr] = wp_gh('DELETE', $repo, $token, '/contents/' . wp_path($p), ['message' => 'Remove media: ' . basename($p) . ' (via SocialFlow)', 'sha' => $gr['sha'], 'branch' => $branch]);
        if ($dc !== 200) wm_out(502, ['error' => 'GitHub did not delete the file (' . ($dr['message'] ?? "HTTP $dc") . ')']);
        try { $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), 'Website media removed', 'website', :d, 'success', :u)")->execute([':d' => "client={$clientId} path={$p}", ':u' => (string)($s['email'] ?? 'admin')]); } catch (Throwable $e) {}
        wm_out(200, ['ok' => true]);
    }
}
wm_out(400, ['error' => 'Unknown action']);
