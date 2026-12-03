<?php
// Pro → developer agent. Admin only.
//   POST {title, description}  → opens a GitHub issue labelled "pro-feature" (the workflow builds it and opens a PR)
//   GET                        → open feature requests + their pull requests (status for Pro)
// Needs on the server, in config.php:  define('GITHUB_TOKEN', '…');  define('GITHUB_REPO', 'owner/repo');
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
$role = $a ? ($a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? '')) : '';
if (!$a || $role !== 'admin') { http_response_code(403); echo json_encode(['error' => 'Only the admin can ask for new features.']); exit; }
if (!defined('GITHUB_TOKEN') || !GITHUB_TOKEN || !defined('GITHUB_REPO') || !GITHUB_REPO) { echo json_encode(['error' => 'GitHub is not connected yet — add GITHUB_TOKEN and GITHUB_REPO to config.php on the server.']); exit; }

function gh($method, $path, $body = null) {
    $ch = curl_init('https://api.github.com' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . GITHUB_TOKEN, 'Accept: application/vnd.github+json', 'User-Agent: socialflow-pro', 'Content-Type: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$r, true)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $title = trim(mb_substr((string)($in['title'] ?? ''), 0, 120));
    $desc = trim(mb_substr((string)($in['description'] ?? ''), 0, 8000));
    if ($title === '' || $desc === '') { http_response_code(400); echo json_encode(['error' => 'Title and description are required.']); exit; }
    $body = $desc . "\n\n---\nRequested by the admin from Pro on " . date('Y-m-d H:i') . ".\nBuild it on a branch and open a pull request — do not push to main.";
    $model = preg_replace('/[^a-z0-9.\-]/', '', strtolower((string)($in['model'] ?? '')));
    if ($model !== '') $body .= "\nModel: " . $model;
    [$code, $res] = gh('POST', '/repos/' . GITHUB_REPO . '/issues', ['title' => $title, 'body' => $body, 'labels' => ['pro-feature']]);
    if ($code >= 300) { echo json_encode(['error' => 'GitHub refused: HTTP ' . $code . ' ' . ($res['message'] ?? '')]); exit; }
    echo json_encode(['ok' => true, 'issue' => $res['number'] ?? null, 'url' => $res['html_url'] ?? null]); exit;
}

[$c1, $issues] = gh('GET', '/repos/' . GITHUB_REPO . '/issues?labels=pro-feature&state=all&per_page=15');
[$c2, $pulls] = gh('GET', '/repos/' . GITHUB_REPO . '/pulls?state=all&per_page=30');
$out = [];
foreach ((array)$issues as $i) {
    if (!is_array($i) || !empty($i['pull_request'])) continue;
    $pr = null;
    foreach ((array)$pulls as $p) if (is_array($p) && preg_match('/#' . $i['number'] . '\b/', (string)($p['body'] ?? '') . ' ' . ($p['title'] ?? ''))) { $pr = $p; break; }
    $out[] = ['issue' => $i['number'], 'title' => $i['title'], 'state' => $i['state'], 'url' => $i['html_url'], 'created' => substr($i['created_at'], 0, 10),
        'pr' => $pr ? ['number' => $pr['number'], 'state' => $pr['merged_at'] ? 'merged (live)' : $pr['state'], 'url' => $pr['html_url']] : null];
}
echo json_encode(['requests' => $out]);
