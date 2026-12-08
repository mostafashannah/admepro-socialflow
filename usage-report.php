<?php
// Admin: AI spend recorded on the server (api_usage). GET ?month=YYYY-MM (default: this month).
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || !in_array($a['session']['role'] ?? '', ['admin'], true)) { http_response_code(403); echo '{"error":"admin only"}'; exit; }
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// Higgsfield has no balance API: the admin types the credit balance from the Higgsfield dashboard now and then.
// Between two readings: credits used ÷ what was generated = real credits per image / per video (a video counted as
// VIDEO/IMAGE price-ratio images, 12 by default). Those generations are then re-priced at the real cost.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $cr = (float)($in['credits'] ?? -1); $upc = max(0, (float)($in['usd_per_credit'] ?? 0));
    if ($cr < 0) { http_response_code(400); echo '{"error":"Enter the credit balance"}'; exit; }
    $prev = $pdo->query("SELECT created_at, units, cost_usd FROM api_usage WHERE provider = 'hf_balance' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$upc && $prev) $upc = (float)$prev['cost_usd'];
    $pdo->prepare("INSERT INTO api_usage (provider, model, source, units, unit_label, cost_usd) VALUES ('hf_balance', 'balance', 'admin', ?, 'credits', ?)")->execute([$cr, $upc]);
    $res = ['ok' => true];
    if ($prev && (float)$prev['units'] > $cr) {   // credits went down → spent (a top-up in between can't be told apart; enter right after topping up)
        $used = (float)$prev['units'] - $cr;
        $g = $pdo->prepare("SELECT unit_label, COUNT(*) n FROM api_usage WHERE provider = 'higgsfield' AND created_at >= ? GROUP BY unit_label"); $g->execute([$prev['created_at']]);
        $n = ['image' => 0, 'video' => 0]; foreach ($g->fetchAll(PDO::FETCH_ASSOC) as $r) $n[$r['unit_label']] = (int)$r['n'];
        $ratio = (defined('HIGGSFIELD_IMAGE_USD') && HIGGSFIELD_IMAGE_USD > 0 && defined('HIGGSFIELD_VIDEO_USD')) ? HIGGSFIELD_VIDEO_USD / HIGGSFIELD_IMAGE_USD : 12;
        $w = $n['image'] + $ratio * $n['video'];
        if ($w > 0) {
            $perImg = $used / $w; $perVid = $perImg * $ratio;
            $res += ['credits_used' => $used, 'images' => $n['image'], 'videos' => $n['video'], 'credits_per_image' => round($perImg, 3), 'credits_per_video' => round($perVid, 3)];
            $pdo->prepare("INSERT INTO api_usage (provider, model, source, units, unit_label) VALUES ('hf_rate', 'image', 'admin', ?, 'credits'), ('hf_rate', 'video', 'admin', ?, 'credits')")->execute([$perImg, $perVid]);
            if ($upc > 0) {   // re-price those generations with the real cost
                $u = $pdo->prepare("UPDATE api_usage SET cost_usd = ? WHERE provider = 'higgsfield' AND unit_label = ? AND created_at >= ?");
                $u->execute([$perImg * $upc, 'image', $prev['created_at']]); $u->execute([$perVid * $upc, 'video', $prev['created_at']]);
                $res['repriced'] = true;
            }
        }
    }
    echo json_encode($res); exit;
}
$m = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
$from = "$m-01 00:00:00"; $to = date('Y-m-d H:i:s', strtotime("$from +1 month"));
$q = function ($sql) use ($pdo, $from, $to) { $s = $pdo->prepare($sql); $s->execute([$from, $to]); return $s->fetchAll(PDO::FETCH_ASSOC); };
try {
    $out = [
        'month' => $m,
        'providers' => $q("SELECT provider, COUNT(*) calls, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read, SUM(cache_write_tokens) cache_write, SUM(web_searches) web_searches, SUM(units) units, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? AND provider NOT IN ('hf_balance','hf_rate') GROUP BY provider ORDER BY cost DESC"),
        'models'    => $q("SELECT provider, model, COUNT(*) calls, SUM(input_tokens+cache_read_tokens+cache_write_tokens) input_tokens, SUM(output_tokens) output_tokens, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? AND provider NOT IN ('hf_balance','hf_rate') GROUP BY provider, model ORDER BY cost DESC LIMIT 20"),
        'sources'   => $q("SELECT source, COUNT(*) calls, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? AND provider NOT IN ('hf_balance','hf_rate') GROUP BY source ORDER BY cost DESC LIMIT 15"),
        'days'      => $q("SELECT DATE(created_at) day, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? AND provider NOT IN ('hf_balance','hf_rate') GROUP BY DATE(created_at) ORDER BY day"),
        'first'     => $pdo->query("SELECT MIN(created_at) FROM api_usage")->fetchColumn(),
        'higgs_price_set' => defined('HIGGSFIELD_VIDEO_USD') || defined('HIGGSFIELD_IMAGE_USD'),
        'hf_balances' => $pdo->query("SELECT created_at, units credits, cost_usd usd_per_credit FROM api_usage WHERE provider = 'hf_balance' ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC),
        'hf_rates' => $pdo->query("SELECT model, units credits, created_at FROM api_usage WHERE provider = 'hf_rate' ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC),
    ];
} catch (Throwable $e) { http_response_code(500); echo json_encode(['error' => 'Run vps-migration/migration-api-usage.sql first.']); exit; }
echo json_encode($out);
