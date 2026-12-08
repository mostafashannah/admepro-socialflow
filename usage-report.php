<?php
// Admin: AI spend recorded on the server (api_usage). GET ?month=YYYY-MM (default: this month).
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
if (!$a || $a['kind'] !== 'session' || !in_array($a['session']['role'] ?? '', ['admin'], true)) { http_response_code(403); echo '{"error":"admin only"}'; exit; }
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$m = preg_match('/^\d{4}-\d{2}$/', $_GET['month'] ?? '') ? $_GET['month'] : date('Y-m');
$from = "$m-01 00:00:00"; $to = date('Y-m-d H:i:s', strtotime("$from +1 month"));
$q = function ($sql) use ($pdo, $from, $to) { $s = $pdo->prepare($sql); $s->execute([$from, $to]); return $s->fetchAll(PDO::FETCH_ASSOC); };
try {
    $out = [
        'month' => $m,
        'providers' => $q("SELECT provider, COUNT(*) calls, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read, SUM(cache_write_tokens) cache_write, SUM(web_searches) web_searches, SUM(units) units, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? GROUP BY provider ORDER BY cost DESC"),
        'models'    => $q("SELECT provider, model, COUNT(*) calls, SUM(input_tokens+cache_read_tokens+cache_write_tokens) input_tokens, SUM(output_tokens) output_tokens, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? GROUP BY provider, model ORDER BY cost DESC LIMIT 20"),
        'sources'   => $q("SELECT source, COUNT(*) calls, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? GROUP BY source ORDER BY cost DESC LIMIT 15"),
        'days'      => $q("SELECT DATE(created_at) day, ROUND(SUM(cost_usd),4) cost FROM api_usage WHERE created_at >= ? AND created_at < ? GROUP BY DATE(created_at) ORDER BY day"),
        'first'     => $pdo->query("SELECT MIN(created_at) FROM api_usage")->fetchColumn(),
        'higgs_price_set' => defined('HIGGSFIELD_VIDEO_USD') || defined('HIGGSFIELD_IMAGE_USD'),
    ];
} catch (Throwable $e) { http_response_code(500); echo json_encode(['error' => 'Run vps-migration/migration-api-usage.sql first.']); exit; }
echo json_encode($out);
