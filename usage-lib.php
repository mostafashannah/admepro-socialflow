<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
// Records what each AI call costs, on the server (all users, crons, WhatsApp — not just one browser).
// Claude: exact token counts from the API's "usage" (input, output, cache read/write, web searches) × list prices.
// OpenAI: tokens where the API reports them, otherwise an estimate. Higgsfield: count + optional price per item from config.php.
// Claude list prices, $ per 1M tokens: [input, output, cache read]. Cache writes are billed at 1.25× input.
const SF_CLAUDE_PRICES = [
    'claude-fable-5-2' => [8, 40, 0.20], 'claude-mythos-5-2' => [8, 40, 0.20],
    'claude-fable-5-1' => [10, 50, 1.00], 'claude-fable-5' => [10, 50, 1.00],
    'claude-opus-5-5' => [4, 20, 0.20], 'claude-opus-5' => [5, 25, 0.50],
    'claude-opus-4-8' => [5, 25, 0.50], 'claude-opus-4-7' => [5, 25, 0.50], 'claude-opus-4-6' => [5, 25, 0.50],
    'claude-sonnet-5-5' => [2, 10, 0.10], 'claude-sonnet-5' => [2, 10, 0.20], 'claude-sonnet-4-6' => [3, 15, 0.30],
    'claude-haiku-5-5' => [0.10, 0.50, 0.01], 'claude-haiku-4-5' => [1, 5, 0.10],
];
const SF_WEB_SEARCH_USD = 0.01;   // $10 per 1,000 searches
// OpenAI, $ per 1M tokens [input, output] (estimates where the API gives no counts)
const SF_OPENAI_PRICES = ['gpt-5.1' => [1.25, 10], 'gpt-4o-transcribe' => [6, 10], 'gpt-image-1' => [10, 40], 'gpt-4o-mini-tts' => [0.60, 12]];

function usage_pdo(): ?PDO {
    static $p = null; if ($p) return $p;
    try { $p = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { return null; }
    return $p;
}
function usage_source(?string $src = null): string {
    if ($src) return $src;
    $f = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? 'cli'));
    return $f === 'ai-proxy.php' ? 'app' : ($f === 'wa-webhook.php' ? 'whatsapp-pro' : preg_replace('/\.php$/', '', $f));
}
function usage_insert(array $r): void {
    $pdo = usage_pdo(); if (!$pdo) return;
    try {
        $pdo->prepare("INSERT INTO api_usage (provider, model, source, input_tokens, output_tokens, cache_read_tokens, cache_write_tokens, web_searches, units, unit_label, cost_usd) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$r['provider'], $r['model'] ?? null, usage_source($r['source'] ?? null), (int)($r['in'] ?? 0), (int)($r['out'] ?? 0), (int)($r['cr'] ?? 0), (int)($r['cw'] ?? 0), (int)($r['ws'] ?? 0), (float)($r['units'] ?? 0), $r['unit_label'] ?? null, round((float)($r['cost'] ?? 0), 6)]);
    } catch (Throwable $e) { error_log('[usage] ' . $e->getMessage()); }
}
function usage_claude_price(string $model): array {
    $m = preg_replace('/-\d{8}$/', '', $model);   // drop a date suffix
    if (isset(SF_CLAUDE_PRICES[$m])) return SF_CLAUDE_PRICES[$m];
    foreach (SF_CLAUDE_PRICES as $k => $v) if (str_starts_with($m, $k)) return $v;
    return str_contains($m, 'haiku') ? [1, 5, 0.10] : (str_contains($m, 'opus') ? [5, 25, 0.50] : (str_contains($m, 'fable') ? [10, 50, 1] : [3, 15, 0.30]));
}
/** A Claude Messages API response (decoded or raw). */
function usage_record_claude($resp, ?string $source = null): void {
    $d = is_array($resp) ? $resp : json_decode((string)$resp, true);
    if (!is_array($d) || empty($d['usage'])) return;
    $u = $d['usage']; $model = (string)($d['model'] ?? '');
    [$pi, $po, $pcr] = usage_claude_price($model);
    $fast = ($u['speed'] ?? '') === 'fast' ? 2 : 1;
    $in = (int)($u['input_tokens'] ?? 0); $out = (int)($u['output_tokens'] ?? 0);
    $cr = (int)($u['cache_read_input_tokens'] ?? 0); $cw = (int)($u['cache_creation_input_tokens'] ?? 0);
    $ws = (int)($u['server_tool_use']['web_search_requests'] ?? 0);
    $cost = $fast * ($in * $pi + $out * $po + $cr * $pcr + $cw * $pi * 1.25) / 1e6 + $ws * SF_WEB_SEARCH_USD;
    usage_insert(['provider' => 'claude', 'model' => $model, 'source' => $source, 'in' => $in, 'out' => $out, 'cr' => $cr, 'cw' => $cw, 'ws' => $ws, 'cost' => $cost]);
}
/** An OpenAI JSON response (chat, image, transcription). */
function usage_record_openai($resp, string $fallbackModel = '', ?string $source = null): void {
    $d = is_array($resp) ? $resp : json_decode((string)$resp, true); if (!is_array($d)) return;
    $model = (string)($d['model'] ?? $fallbackModel); $u = $d['usage'] ?? [];
    $in = (int)($u['prompt_tokens'] ?? $u['input_tokens'] ?? 0); $out = (int)($u['completion_tokens'] ?? $u['output_tokens'] ?? 0);
    $p = SF_OPENAI_PRICES[$model] ?? null; if (!$p) foreach (SF_OPENAI_PRICES as $k => $v) if (str_starts_with($model, $k)) { $p = $v; break; }
    $p = $p ?: [1.25, 10];
    $cost = ($in * $p[0] + $out * $p[1]) / 1e6;
    if ($model === 'whisper-1' && !$in) $cost = 0.006;   // ~1 minute, Whisper reports no usage
    usage_insert(['provider' => 'openai', 'model' => $model, 'source' => $source, 'in' => $in, 'out' => $out, 'cost' => $cost]);
}
/** OpenAI text-to-speech: estimated from the text length (~$15 per 1M characters). */
function usage_record_tts(string $text, string $model = 'gpt-4o-mini-tts', ?string $source = null): void {
    $n = mb_strlen($text); usage_insert(['provider' => 'openai', 'model' => $model, 'source' => $source, 'units' => $n, 'unit_label' => 'chars', 'cost' => $n * 15 / 1e6]);
}
/** Higgsfield: one row per generation; cost from HIGGSFIELD_IMAGE_USD / HIGGSFIELD_VIDEO_USD in config.php (0 if not set). */
function usage_record_higgs(string $kind, string $model, ?string $source = null): void {
    try { $pdo = usage_pdo();   // real rate from the last balance reading, when there is one
        $r = $pdo ? $pdo->query("SELECT (SELECT units FROM api_usage WHERE provider='hf_rate' AND model=" . $pdo->quote($kind) . " ORDER BY id DESC LIMIT 1) cr, (SELECT cost_usd FROM api_usage WHERE provider='hf_balance' ORDER BY id DESC LIMIT 1) upc")->fetch(PDO::FETCH_ASSOC) : null;
        if ($r && (float)$r['cr'] > 0 && (float)$r['upc'] > 0) { usage_insert(['provider' => 'higgsfield', 'model' => $model, 'source' => $source, 'units' => 1, 'unit_label' => $kind, 'cost' => (float)$r['cr'] * (float)$r['upc']]); return; }
    } catch (Throwable $e) {}
    $c = $kind === 'video' ? (defined('HIGGSFIELD_VIDEO_USD') ? (float)HIGGSFIELD_VIDEO_USD : 0) : (defined('HIGGSFIELD_IMAGE_USD') ? (float)HIGGSFIELD_IMAGE_USD : 0);
    usage_insert(['provider' => 'higgsfield', 'model' => $model, 'source' => $source, 'units' => 1, 'unit_label' => $kind, 'cost' => $c]);
}
