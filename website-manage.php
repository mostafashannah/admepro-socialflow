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
$writeActions = ['create_article', 'media_upload', 'media_delete'];
if (in_array($action, $writeActions, true) && !$isTeam) wm_out(403, ['error' => 'Only the team can change the website']);

$pdo = authPdo();
$st = $pdo->prepare("SELECT credentials FROM integrations WHERE app_key = 'website' AND status = 'active' AND client_id = :c LIMIT 1");
$st->execute([':c' => $clientId]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) wm_out(404, ['error' => 'This client has no active Website integration (Client → Settings → Integrations → Website).', 'not_connected' => true]);
$creds = json_decode((string)$row['credentials'], true) ?: [];
$repo = trim((string)($creds['page_id'] ?? '')); $token = trim((string)($creds['access_token'] ?? ''));
if ($repo === '' || $token === '') wm_out(400, ['error' => 'The website connection has no repo or token.']);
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
function wm_media_dir(array $files, string $cfg): string {
    if ($cfg !== '') return $cfg;
    $count = [];
    foreach ($files as $f) if (in_array(wm_ext($f['path']), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) && preg_match('#^(.*/media)(/|$)#i', $f['path'], $m)) $count[$m[1]] = ($count[$m[1]] ?? 0) + 1;
    if ($count) { arsort($count); return (string)array_key_first($count); }
    return 'content/media';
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
        wm_out(200, ['ok' => true, 'repo' => $repo, 'branch' => $branch, 'site_url' => $site, 'languages' => $langs, 'content_folder' => $root, 'articles_folder' => $base,
            'blog_path' => $blogPath, 'articles' => $articles, 'media' => $media, 'leads' => $leads, 'can_write' => $isTeam, 'is_admin' => $isAdmin,
            'upload_dir' => wm_media_dir($tree['files'], $mediaDirCfg), 'truncated' => $tree['truncated']]);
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
        wm_out(200, ['ok' => true, 'files' => $out, 'total' => $total, 'upload_dir' => wm_media_dir($tree['files'], $mediaDirCfg)]);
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
        $dir = trim(wm_media_dir($tree['files'], $mediaDirCfg), '/') . '/' . date('Y') . '/' . date('m');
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
