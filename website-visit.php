<?php
// ================================================================
// SocialFlow — public visit counter for clients' websites (until Google Analytics is linked).
//
// The site sends one tiny request per page view:  navigator.sendBeacon('https://<socialflow>/website-visit.php', JSON {p: path})
// Only sites registered in a client's Website integration are counted (same domain list as the lead forms).
// No cookies, no personal data stored: a visitor is a daily hash of IP + browser, so it counts unique visitors per day.
// Bots and crawlers are ignored. Response is always 204 with no body.
// ================================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/website-sites-lib.php';

$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin === '' && !empty($_SERVER['HTTP_REFERER'])) { $u = parse_url((string)$_SERVER['HTTP_REFERER']); if (!empty($u['host'])) $origin = ($u['scheme'] ?? 'https') . '://' . $u['host']; }
header('Vary: Origin');
header('Cache-Control: no-store');
$done = function () { http_response_code(204); exit; };
if ($origin === '') $done();

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $site = ws_client_for_origin($pdo, $origin);
    if (!$site) $done();
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $done();

    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|axios|facebookexternalhit|whatsapp/i', $ua)) $done();
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 2048), true) ?: [];
    $path = substr(preg_replace('/[^\x20-\x7E]/', '', (string)($in['p'] ?? '/')), 0, 190) ?: '/';
    $path = strtok($path, '?#') ?: '/';
    if ($path[0] !== '/') $path = '/';

    $pdo->exec("CREATE TABLE IF NOT EXISTS website_visits_daily (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, visitors INT NOT NULL DEFAULT 0, pageviews INT NOT NULL DEFAULT 0, PRIMARY KEY (client_id, day)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS website_visitors_seen (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, vhash CHAR(40) NOT NULL, PRIMARY KEY (client_id, day, vhash)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS website_pages_daily (client_id VARCHAR(64) NOT NULL, day DATE NOT NULL, path VARCHAR(190) NOT NULL, views INT NOT NULL DEFAULT 0, PRIMARY KEY (client_id, day, path)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $cid = (string)$site['client_id']; $day = date('Y-m-d');
    $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''); $ip = trim(explode(',', $ip)[0]);
    $h = sha1($day . '|' . $cid . '|' . $ip . '|' . $ua . '|' . (defined('DB_PASS') ? DB_PASS : ''));   // salted daily hash, not reversible to the IP
    $new = $pdo->prepare("INSERT IGNORE INTO website_visitors_seen (client_id, day, vhash) VALUES (?, ?, ?)");
    $new->execute([$cid, $day, $h]);
    $isNew = $new->rowCount() > 0 ? 1 : 0;
    $pdo->prepare("INSERT INTO website_visits_daily (client_id, day, visitors, pageviews) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE visitors = visitors + VALUES(visitors), pageviews = pageviews + 1")->execute([$cid, $day, $isNew]);
    $pdo->prepare("INSERT INTO website_pages_daily (client_id, day, path, views) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE views = views + 1")->execute([$cid, $day, $path]);
    if (mt_rand(1, 500) === 1) $pdo->exec("DELETE FROM website_visitors_seen WHERE day < CURDATE() - INTERVAL 2 DAY");
} catch (Throwable $e) { error_log('[website-visit] ' . $e->getMessage()); }
$done();
