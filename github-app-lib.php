<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
/**
 * github-app-lib.php — SocialFlow's own GitHub App: one connection for every website repo, instead of a token per client.
 *
 * The app's id and private key live in GHAPP_DIR (outside the web folder, readable by the web server only). They are written there by
 * github-app.php when the admin creates the app, and never reach the browser or the database.
 *
 * A client's Website integration linked through the app stores access_token = "ghapp:<signature>" instead of a real token. The signature
 * is made by the server for ONE repo and only an admin can get one, so changing the repo in the integration (which the account team can
 * edit) does not open another repo. The real token is made on demand, lasts 1 hour, and works on that one repo only.
 */
function gha_dir(): string { return rtrim(defined('GITHUB_APP_DIR') && GITHUB_APP_DIR ? GITHUB_APP_DIR : '/var/lib/socialflow-github', '/'); }
function gha_secret(): string { return hash('sha256', 'sf-github-app|' . (defined('API_KEY') ? API_KEY : '') . '|' . (defined('DB_PASS') ? DB_PASS : '')); }
function gha_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** ['id','slug','pem','owner','html_url'] or null when the app has not been created yet. */
function gha_config(): ?array {
    $j = json_decode((string)@file_get_contents(gha_dir() . '/app.json'), true);
    return is_array($j) && !empty($j['id']) && !empty($j['pem']) ? $j : null;
}
/** Writes a private file (0600) in one step, so a half-written key can never be read. */
function gha_write(string $name, array $data): bool {
    $f = gha_dir() . '/' . $name; $tmp = $f . '.' . bin2hex(random_bytes(4));
    $old = umask(0077); $ok = @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES)) !== false; umask($old);
    if ($ok && @rename($tmp, $f)) return true;
    @unlink($tmp); return false;
}

function gha_marker(string $repo): string { return 'ghapp:' . gha_b64(hash_hmac('sha256', 'repo|' . strtolower($repo), gha_secret(), true)); }
function gha_is_marker(string $token): bool { return strpos($token, 'ghapp:') === 0; }

/** Repos that must never be linked to a client: SocialFlow itself and the agency's own site. */
function gha_reserved(string $repo): bool {
    $r = strtolower($repo);
    foreach (['GITHUB_REPO', 'WEBSITE_GITHUB_REPO'] as $c) if (defined($c) && constant($c) && strtolower((string)constant($c)) === $r) return true;
    return (bool)preg_match('#/admepro-socialflow$#', $r);
}

/** Calls the GitHub API. $auth is a token or an app JWT. Returns [http code, decoded body]. */
function gha_api(string $method, string $path, ?string $auth, ?array $body = null): array {
    $base = defined('GITHUB_API_BASE') ? GITHUB_API_BASE : 'https://api.github.com';
    $h = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: SocialFlow-GitHub-App', 'Content-Type: application/json'];
    if ($auth) $h[] = 'Authorization: Bearer ' . $auth;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
    elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$res, true)];
}

function gha_jwt(array $cfg): ?string {
    $now = time();
    $p = gha_b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . gha_b64(json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => (string)$cfg['id']]));
    $sig = '';
    if (!@openssl_sign($p, $sig, $cfg['pem'], OPENSSL_ALGO_SHA256)) return null;
    return $p . '.' . gha_b64($sig);
}

/** The installation of the app: ['id','account','selection'] or ['error' => …] or null when it is not installed yet. */
function gha_installation(array $cfg): ?array {
    $jwt = gha_jwt($cfg); if (!$jwt) return ['error' => 'The saved GitHub key is broken. Create the app again.'];
    [$c, $r] = gha_api('GET', '/app/installations?per_page=100', $jwt);
    if ($c !== 200) return ['error' => $c === 401 || $c === 404 ? 'GitHub no longer accepts this app (it may have been deleted). Create it again.' : "GitHub HTTP $c"];
    foreach ($r ?? [] as $i) if (empty($i['suspended_at'])) return ['id' => (int)$i['id'], 'account' => $i['account']['login'] ?? '', 'selection' => $i['repository_selection'] ?? '', 'url' => $i['html_url'] ?? ''];
    return null;
}

/** A short-lived installation token. With $repo it works on that repo only (contents); without it, read-only on every repo (for the list). */
function gha_token(array $cfg, ?string $repo = null): ?string {
    $file = 'token-' . sha1($cfg['id'] . '|' . strtolower((string)$repo)) . '.json';
    $c = json_decode((string)@file_get_contents(gha_dir() . '/' . $file), true);
    if (!empty($c['t']) && (int)$c['exp'] > time() + 300) return $c['t'];
    $inst = gha_installation($cfg); if (!$inst || isset($inst['error'])) return null;
    $jwt = gha_jwt($cfg);
    $body = $repo === null ? ['permissions' => ['contents' => 'read', 'metadata' => 'read']]
        : ['repositories' => [explode('/', $repo, 2)[1] ?? ''], 'permissions' => ['contents' => 'write', 'metadata' => 'read']];
    if ($repo !== null && strcasecmp(explode('/', $repo, 2)[0], (string)$inst['account']) !== 0) return null; // same name under another account
    [$code, $r] = gha_api('POST', '/app/installations/' . $inst['id'] . '/access_tokens', $jwt, $body);
    if ($code !== 201 || empty($r['token'])) return null;
    gha_write($file, ['t' => $r['token'], 'exp' => strtotime((string)($r['expires_at'] ?? '')) ?: time() + 3000]);
    return $r['token'];
}

/** What the website code calls: a normal saved token is returned as it is; an app link is checked and turned into a real token ('' if refused). */
function gha_resolve_token(string $repo, string $token): string {
    if (!gha_is_marker($token)) return $token;
    if (gha_reserved($repo) || !hash_equals(gha_marker($repo), $token)) return '';
    $cfg = gha_config();
    return $cfg ? (string)gha_token($cfg, $repo) : '';
}

/** Words that say nothing about which client a repo belongs to. */
function gha_words(string $s): array {
    $s = strtolower(preg_replace('/([a-z])([A-Z])/', '$1 $2', $s));
    $w = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
    $skip = ['website', 'web', 'site', 'www', 'new', 'final', 'landing', 'page', 'app', 'the', 'and', 'for', 'of', 'co', 'com', 'net', 'org', 'llc', 'ltd', 'inc', 'company', 'group', 'main', 'temp', 'test', 'demo', 'v1', 'v2', 'v3', 'astro', 'next', 'react', 'html', 'frontend'];
    return array_values(array_diff($w, $skip));
}
function gha_host(string $u): string {
    $u = trim($u); if ($u === '') return '';
    if (!preg_match('#^[a-z]+://#i', $u)) $u = 'https://' . $u;
    return preg_replace('/^www\./', '', strtolower((string)parse_url($u, PHP_URL_HOST)));
}
/** How sure we are that a repo is this client's website, 0–100. */
function gha_score(string $repoName, string $siteUrl, array $client): int {
    $rh = gha_host($siteUrl); $ch = gha_host((string)($client['website'] ?? ''));
    if ($rh !== '' && $rh === $ch) return 100;
    $cw = gha_words((string)($client['name'] ?? '')); if (!$cw) return 0;
    $cj = implode('', $cw); if (strlen($cj) < 3) return 0;
    $best = 0;
    foreach ([gha_words($repoName), $rh !== '' ? gha_words(preg_replace('/\.(vercel|netlify|github|pages|hostingersite)\..*$|(\.[a-z]{2,4}){1,2}$/', '', $rh)) : []] as $rw) {
        if (!$rw) continue;
        $rj = implode('', $rw);
        if ($rj === $cj) { $best = max($best, 95); continue; }
        $hit = array_intersect($cw, $rw);
        $chars = strlen(implode('', array_unique($hit)));
        if ($chars >= 4) $best = max($best, (int)round(50 + 40 * $chars / max(strlen($cj), strlen($rj))));
        if (strlen($rj) >= 4 && !array_diff($rw, $cw)) $best = max($best, 78); // "slvr" → SLVR Communities
        if (strlen($cj) >= 5 && strpos($rj, $cj) !== false) $best = max($best, 80);
        if (strlen($rj) >= 5 && strpos($cj, $rj) !== false) $best = max($best, 75);
    }
    return $best;
}
/** Picks one repo per client and one client per repo, best scores first. A tie between two clients is left for the person. */
function gha_suggest(array $repos, array $clients): array {
    $pairs = [];
    foreach ($repos as $r) {
        $sc = []; foreach ($clients as $c) { $s = gha_score($r['name'], (string)$r['site'], $c); if ($s >= 65) $sc[$c['id']] = $s; }
        if (!$sc) continue; arsort($sc); $ids = array_keys($sc);
        if (isset($ids[1]) && $sc[$ids[0]] === $sc[$ids[1]]) continue;
        $pairs[] = [$sc[$ids[0]], $r['repo'], $ids[0]];
    }
    usort($pairs, fn($a, $b) => $b[0] <=> $a[0]);
    $out = []; $used = [];
    foreach ($pairs as [$s, $repo, $cid]) { if (isset($used[$cid])) continue; $used[$cid] = true; $out[$repo] = ['client_id' => (string)$cid, 'score' => $s]; }
    return $out;
}

/** Every repo the app can see, with its live address when the repo says it (homepage, CNAME file, Astro "site", package.json). */
function gha_repos(array $cfg): array {
    $tok = gha_token($cfg); if (!$tok) return ['error' => 'The app is not installed on your GitHub account yet.'];
    $rows = [];
    for ($p = 1; $p <= 10; $p++) {
        [$c, $r] = gha_api('GET', "/installation/repositories?per_page=100&page=$p", $tok);
        if ($c !== 200) return ['error' => "GitHub HTTP $c"];
        foreach ($r['repositories'] ?? [] as $x) $rows[] = ['repo' => $x['full_name'], 'name' => $x['name'], 'site' => trim((string)($x['homepage'] ?? '')), 'branch' => $x['default_branch'] ?? 'main',
            'pushed_at' => $x['pushed_at'] ?? null, 'private' => !empty($x['private']), 'archived' => !empty($x['archived']), 'url' => $x['html_url'] ?? '', 'reserved' => gha_reserved($x['full_name'])];
        if (count($r['repositories'] ?? []) < 100) break;
    }
    foreach (array_chunk(array_keys(array_filter($rows, fn($r) => $r['site'] === '')), 40) as $chunk) {
        $q = '';
        foreach ($chunk as $i) { [$o, $n] = explode('/', $rows[$i]['repo'], 2);
            $q .= "r$i: repository(owner: " . json_encode($o) . ", name: " . json_encode($n) . ") {";
            foreach (['a' => 'CNAME', 'b' => 'public/CNAME', 'c' => 'astro.config.mjs', 'd' => 'astro.config.ts', 'e' => 'package.json'] as $k => $f) $q .= " $k: object(expression: \"HEAD:$f\") { ... on Blob { text } }";
            $q .= " }\n"; }
        [$c, $g] = gha_api('POST', '/graphql', $tok, ['query' => "query {\n$q}"]);
        if ($c === 200) foreach ($chunk as $i) $rows[$i]['site'] = gha_site_from_files($g['data']["r$i"] ?? []);
    }
    foreach ($rows as &$r) if ($r['site'] !== '' && !preg_match('#^https?://#i', $r['site'])) $r['site'] = 'https://' . $r['site'];
    unset($r);
    usort($rows, fn($a, $b) => strcmp((string)$b['pushed_at'], (string)$a['pushed_at']));
    return ['repos' => $rows];
}
function gha_site_from_files(?array $f): string {
    $t = fn($k) => (string)($f[$k]['text'] ?? '');
    foreach (['a', 'b'] as $k) if (preg_match('/^\s*([a-z0-9.-]+\.[a-z]{2,})\s*$/im', $t($k), $m)) return 'https://' . strtolower($m[1]);
    foreach (['c', 'd'] as $k) if (preg_match('/\bsite\s*:\s*[\'"](https?:\/\/[^\'"]+)/', $t($k), $m) && !preg_match('/example\.com|localhost/', $m[1])) return rtrim($m[1], '/');
    $h = json_decode($t('e'), true)['homepage'] ?? '';
    return is_string($h) && preg_match('#^https?://#', $h) && !preg_match('#github\.com|localhost#', $h) ? rtrim($h, '/') : '';
}

/** Looks inside a repo for the settings a Website integration needs (articles folder, languages). */
function gha_detect(string $repo, string $token, string $branch): array {
    $out = ['content_root' => 'src/content', 'posts_dir' => 'posts', 'languages' => 'en', 'articles' => 0];
    [$c, $r] = gha_api('GET', "/repos/$repo/git/trees/" . rawurlencode($branch) . '?recursive=1', $token);
    if ($c !== 200) return $out;
    $dirs = [];
    foreach ($r['tree'] ?? [] as $t) if (($t['type'] ?? '') === 'blob' && preg_match('#^((?:.*/)?(?:posts|blog|articles|news))/[^/_][^/]*\.json$#i', $t['path'], $m)) $dirs[$m[1]][] = $t['path'];
    if (!$dirs) return $out;
    uasort($dirs, fn($a, $b) => count($b) <=> count($a)); $d = array_key_first($dirs);
    $out['posts_dir'] = basename($d); $out['content_root'] = strpos($d, '/') !== false ? dirname($d) : ''; $out['articles'] = count($dirs[$d]);
    [$c2, $f] = gha_api('GET', "/repos/$repo/contents/" . implode('/', array_map('rawurlencode', explode('/', $dirs[$d][0]))) . '?ref=' . rawurlencode($branch), $token);
    $j = $c2 === 200 ? json_decode((string)base64_decode((string)($f['content'] ?? '')), true) : null;
    $two = function ($v) use (&$two) { if (!is_array($v)) return false; if (isset($v['en'], $v['ar'])) return true; foreach ($v as $x) if ($two($x)) return true; return false; };
    if ($two($j)) $out['languages'] = 'en,ar';
    return $out;
}

/** Never read: places where a key could be written, and files with no words about the client. */
function gha_read_skip(string $p): bool {
    return (bool)preg_match('#(^|/)(node_modules|vendor|\.[^/]+|coverage|tests?|__tests__|migrations|fonts?)/|(^|/)\.[^/]*$|((^|[/._-])env([._-][^/]*)?|(secret|credential|password|passwd|private[-_]?key|id_rsa|serviceaccount|service-account)[^/]*)$|\.min\.|(^|/)(([^/]*[-._])?lock\.(json|yaml)|composer\.json|tsconfig[^/]*|jsconfig[^/]*|components\.json|config\.php|wp-config[^/]*|vercel\.json|netlify\.toml|CLAUDE\.md|AGENTS\.md|LICENSE[^/]*|CHANGELOG[^/]*)$|(^|/)[^/]*\.config\.[a-z]+$|(^|/)components/ui/#i', $p);
}
/** How likely a file is to say who the client is and what they do; 0 = don't read. */
function gha_read_score(string $p): int {
    if (gha_read_skip($p) || !preg_match('#\.(md|mdx|json|astro|html?|tsx|jsx|vue|svelte|php|ts|js|ya?ml|liquid|txt)$#i', $p, $m)) return 0;
    $ext = strtolower($m[1]); $l = strtolower($p); $n = basename($l);
    $s = ['md' => 40, 'mdx' => 40, 'json' => 38, 'yml' => 30, 'yaml' => 30, 'astro' => 36, 'html' => 40, 'htm' => 40, 'tsx' => 32, 'jsx' => 32, 'vue' => 34, 'svelte' => 34, 'php' => 28, 'liquid' => 26, 'ts' => 10, 'js' => 8, 'txt' => 12][$ext];
    if (preg_match('/about|who-we|story|company|contact|footer|service|product|sector|brand|menu|branch|location|من-نحن|تواصل/u', $l)) $s += 40;
    if (preg_match('/^(index|home|page|app|hero)\./', $n)) $s += 25;
    if (preg_match('#(^|/)(content|data|locales?|i18n|lang|languages|messages|translations|constants|copy)/#', $l) || preg_match('/^(site|settings|content|translations?|constants|data|en|ar)\./', $n)) $s += 30;
    if (preg_match('/project|portfolio|clients|partner|team|faq|header|seo|schema|layout/', $l)) $s += 15;
    if ($n === 'readme.md') $s += 10;
    if ($n === 'package.json') $s -= 25;
    if (preg_match('#(^|/)(posts|blog|articles|news)/#', $l)) $s -= 30;
    if (preg_match('#(^|/)(dist|build|out|public/assets|assets|admin|api|scripts|hooks|utils|lib)/#', $l)) $s -= 25;
    return max(0, $s - substr_count($p, '/'));
}
/** Leaves the words of a page and drops code noise. Anything that looks like a key is removed. */
function gha_read_clean(string $t, string $path): string {
    $t = preg_replace('#[A-Za-z0-9+/=]{300,}+#', '', $t) ?? $t; // pictures and fonts saved inside the file
    if (preg_match('#\.(html?|php|astro|vue|svelte|liquid)$#i', $path)) {
        $t = preg_replace('#<style\b.*?</style>#is', '', $t) ?? $t;
        $noJs = preg_replace('#<script\b(?![^>]*ld\+json)[^>]*>.*?</script>#is', '', $t) ?? $t;
        // A page that is built by its own script keeps its words inside the script.
        if (mb_strlen(trim(preg_replace('/\s+/', ' ', strip_tags($noJs)) ?? '')) < 400 && strlen($t) > strlen($noJs) + 500) $noJs .= "\n" . gha_read_strings($t);
        $t = $noJs;
    }
    $t = preg_replace(['#<svg\b.*?</svg>#is', '#data:[a-z/+.-]+;base64,[A-Za-z0-9+/=]+#i', '#\s(?:class|className|style|d|viewBox)=(?:"[^"]*"|\'[^\']*\'|\{`[^`]*`\})#', '#^\s*import\s[^\n]*$#m', '#<!--.*?-->#s'], '', $t) ?? $t;
    $t = preg_replace(['/\b(sk|pk|rk)[-_][A-Za-z0-9_-]{16,}|\bgh[pousr]_[A-Za-z0-9]{20,}|\bgithub_pat_\w{20,}|\bAIza[\w-]{30,}|\bEAA[A-Za-z0-9]{30,}|\bAKIA[A-Z0-9]{16}|\beyJ[\w-]{20,}\.[\w.-]+/', '/((?:api[-_]?key|secret|token|password|passwd)["\']?\s*[:=]\s*)(["\'])[^"\']{6,}\2/i'], ['[removed]', '$1"[removed]"'], $t) ?? $t;
    return trim(preg_replace(['/[ \t]+/', '/\s*\n\s*/'], [' ', "\n"], $t) ?? $t);
}
/** The sentences inside JavaScript (a built site has no other text): quoted strings that read like words, not code or class names. */
function gha_read_strings(string $js): string {
    if (!preg_match_all('/"((?:[^"\\\\\n]|\\\\.)++)"|\'((?:[^\'\\\\\n]|\\\\.)++)\'|`([^`$\\\\]++)`|>([^<>{}\n]++)</u', $js, $m, PREG_SET_ORDER)) return '';
    $out = []; $len = 0;
    foreach ($m as $x) {
        if (($l = strlen(end($x))) < 6 || $l > 6000) continue;
        $v = trim(preg_replace('/\s+/u', ' ', stripcslashes_u(end($x))) ?? '');
        $contact = preg_match('/^(mailto:|tel:|https?:\/\/(www\.)?(instagram|facebook|linkedin|tiktok|wa)\.)|^[^\s@]+@[^\s@]+\.[a-z]{2,}$|^\+?\d[\d\s()-]{7,}$/i', $v);
        if (!$contact) {
            if (!preg_match('/\p{L}{2,}/u', $v) || (!preg_match('/\s/u', $v) && !preg_match('/\p{Arabic}/u', $v)) || preg_match('/[{};]|=>|\bfunction\b|\breturn\b|https?:\/\/(react|github|www\.w3)|Minified|use strict|typeof|[=!]==|&&|\|\|/', $v)) continue;
            $w = explode(' ', $v); $code = count(array_filter($w, fn($y) => preg_match('/^[a-z0-9.!\[\]#%()\/_]*[-:_\[][^\s]*$|^\d|^(flex|grid|block|hidden|relative|absolute|fixed|border|rounded|transition|uppercase|truncate|italic|underline)$/', $y)));
            if ($code * 2 >= count($w)) continue; // CSS class names
        }
        if (isset($out[$v])) continue;
        $out[$v] = true; if (($len += mb_strlen($v)) > 60000) break;
    }
    return implode("\n", array_keys($out));
}
/** \n, \" and \u0645 as real characters. */
function stripcslashes_u(string $v): string {
    $j = json_decode('"' . preg_replace('/(?<!\\\\)"/', '\"', str_replace("\\'", "'", $v)) . '"');
    return is_string($j) ? $j : $v;
}
/** The words of a website, read from its repo. When the main branch has almost none, the other branches are tried too. */
function gha_read_site(string $repo, string $token, string $branch): array {
    $best = gha_read_branch($repo, $token, $branch);
    if (isset($best['error']) || $best['chars'] >= 600) return $best;
    [$c, $l] = gha_api('GET', "/repos/$repo/branches?per_page=30", $token);
    $n = 0; foreach ($c === 200 ? ($l ?? []) : [] as $b) {
        if (($b['name'] ?? $branch) === $branch || ++$n > 4) continue;
        $x = gha_read_branch($repo, $token, $b['name']);
        if (!isset($x['error']) && $x['chars'] > $best['chars'] + 300) { $best = $x; $best['branch'] = $b['name']; }
    }
    return $best;
}
/** One branch: the most telling files first, up to ~140,000 characters. 'found' says what is in the repo, for when there is little to read. */
function gha_read_branch(string $repo, string $token, string $branch): array {
    [$c, $r] = gha_api('GET', "/repos/$repo/git/trees/" . rawurlencode($branch) . '?recursive=1', $token);
    if ($c === 409 || $c === 404) return ['error' => 'This repo is empty.'];
    if ($c !== 200) return ['error' => "GitHub HTTP $c"];
    $score = []; $big = []; $js = []; $ext = []; $count = 0;
    foreach ($r['tree'] ?? [] as $t) {
        if (($t['type'] ?? '') !== 'blob') continue;
        $p = $t['path']; $size = (int)($t['size'] ?? 0); $count++;
        $e = strtolower(pathinfo($p, PATHINFO_EXTENSION)) ?: 'other'; $ext[$e] = ($ext[$e] ?? 0) + 1;
        $s = gha_read_score($p);
        if ($s > 0 && $size > 40 && $size < 400000) $score[$p] = $s;
        elseif ($s > 0 && $size >= 400000 && $size < 8000000 && preg_match('/\.(html?|json|md)$/i', $p)) $big[$p] = [$t['sha'], $s];
        if (preg_match('/\.m?js$/i', $p) && $size > 2000 && $size < 8000000 && !preg_match('#(^|/)(node_modules|vendor|\.[^/]+)/|(secret|credential|password)|(jquery|bootstrap|swiper|gsap|polyfill|react|vendor|framework|webpack|workbox|service-worker|sw)[^/]*$#i', $p)) $js[$p] = [$t['sha'], $size];
    }
    arsort($score); $paths = array_slice(array_keys($score), 0, 60);
    [$o, $n] = explode('/', $repo, 2); $files = []; $total = 0;
    $add = function (string $p, string $t) use (&$files, &$total) {
        if (mb_strlen($t) < 40 || $total >= 140000) return;
        $t = mb_substr($t, 0, min(20000, 140000 - $total)); $total += mb_strlen($t); $files[] = ['path' => $p, 'text' => $t];
    };
    foreach (array_chunk($paths, 20) as $chunk) {
        if ($total >= 140000) break;
        $q = ''; foreach ($chunk as $i => $p) $q .= " f$i: object(expression: " . json_encode("$branch:$p", JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ') { ... on Blob { text } }';
        [$c, $g] = gha_api('POST', '/graphql', $token, ['query' => 'query { repository(owner: ' . json_encode($o) . ', name: ' . json_encode($n) . ") {{$q} } }"]);
        if ($c !== 200 || empty($g['data']['repository'])) { if (!$files) return ['error' => "GitHub could not open the files (HTTP $c)"]; break; }
        foreach ($chunk as $i => $p) $add($p, gha_read_clean((string)($g['data']['repository']["f$i"]['text'] ?? ''), $p));
    }
    $blob = function (string $sha) use ($repo, $token) { [$c, $b] = gha_api('GET', "/repos/$repo/git/blobs/$sha", $token); return $c === 200 ? (string)base64_decode((string)($b['content'] ?? '')) : ''; };
    if ($total < 20000 && $big) { uasort($big, fn($a, $b) => $b[1] <=> $a[1]); foreach (array_slice($big, 0, 4, true) as $p => $x) $add($p, gha_read_clean($blob($x[0]), $p)); }
    if ($total < 3000 && $js) { uasort($js, fn($a, $b) => $b[1] <=> $a[1]); foreach (array_slice($js, 0, 6, true) as $p => $x) $add($p, gha_read_clean(gha_read_strings($blob($x[0])), 'x.txt')); }
    arsort($ext); $top = array_slice($ext, 0, 5, true);
    return ['files' => $files, 'chars' => $total, 'found' => $count . ' file' . ($count === 1 ? '' : 's') . ($top ? ': ' . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($top), $top)) : '')];
}
