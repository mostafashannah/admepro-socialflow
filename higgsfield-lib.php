<?php
// Higgsfield API — images (Yahia) and videos (the AI video specialist). The key lives only in config.php:
//   define('HIGGSFIELD_KEY', 'KEY_ID:KEY_SECRET');            // from cloud.higgsfield.ai → API keys
// Optional overrides (if Higgsfield changes paths/models):
//   define('HIGGSFIELD_BASE', 'https://platform.higgsfield.ai');
//   define('HIGGSFIELD_IMAGE_MODEL', 'higgsfield-ai/soul/standard');
//   define('HIGGSFIELD_VIDEO_MODEL', 'higgsfield-ai/dop/standard');   // image → video
// Flow: POST {BASE}/{model} {"prompt":…} → {request_id, status_url}; GET status_url until completed → media URL.
function hf_configured(): bool { return defined('HIGGSFIELD_KEY') && HIGGSFIELD_KEY; }
function hf_base(): string { return rtrim(defined('HIGGSFIELD_BASE') && HIGGSFIELD_BASE ? HIGGSFIELD_BASE : 'https://platform.higgsfield.ai', '/'); }
function hf_call(string $method, string $url, ?array $body = null): array {
    $ch = curl_init($url);
    $h = ['Authorization: Key ' . HIGGSFIELD_KEY, 'Accept: application/json'];
    if ($body !== null) $h[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    return [$code, json_decode((string)$raw, true), $err ?: (is_string($raw) ? mb_substr($raw, 0, 400) : '')];
}
// Start a job. $kind = image|video. Returns ['request_id'=>…, 'status_url'=>…] or ['error'=>…].
function hf_submit(string $kind, array $in): array {
    if (!hf_configured()) return ['error' => 'Higgsfield is not connected — add HIGGSFIELD_KEY to config.php'];
    $model = $kind === 'video' ? (defined('HIGGSFIELD_VIDEO_MODEL') && HIGGSFIELD_VIDEO_MODEL ? HIGGSFIELD_VIDEO_MODEL : 'higgsfield-ai/dop/standard')
                               : (defined('HIGGSFIELD_IMAGE_MODEL') && HIGGSFIELD_IMAGE_MODEL ? HIGGSFIELD_IMAGE_MODEL : 'higgsfield-ai/soul/standard');
    $body = ['prompt' => (string)($in['prompt'] ?? '')];
    if (!empty($in['aspect_ratio'])) $body['aspect_ratio'] = $in['aspect_ratio'];
    if ($kind === 'image') $body['resolution'] = $in['resolution'] ?? '1080p';
    if ($kind === 'video') {
        if (!empty($in['image_url'])) $body['image_url'] = $in['image_url'];
        if (!empty($in['duration'])) $body['duration'] = (int)$in['duration'];
    }
    [$code, $d, $err] = hf_call('POST', hf_base() . '/' . ltrim($model, '/'), $body);
    $rid = $d['request_id'] ?? ($d['id'] ?? null);
    if ($code >= 300 || !$rid) return ['error' => 'Higgsfield refused (HTTP ' . $code . '): ' . (is_array($d) ? json_encode($d) : $err)];
    return ['request_id' => $rid, 'status_url' => $d['status_url'] ?? (hf_base() . '/requests/' . $rid . '/status'), 'model' => $model];
}
// Check a job. Returns ['status'=>queued|in_progress|completed|failed, 'url'=>media url when done].
function hf_status(string $statusUrl): array {
    if (!hf_configured()) return ['status' => 'failed', 'error' => 'not connected'];
    $host = parse_url($statusUrl, PHP_URL_HOST) ?: '';
    if (!preg_match('/(^|\.)higgsfield\.ai$/i', $host)) return ['status' => 'failed', 'error' => 'bad status url'];
    [$code, $d, $err] = hf_call('GET', $statusUrl);
    if ($code >= 300 || !is_array($d)) return ['status' => 'failed', 'error' => 'HTTP ' . $code . ' ' . $err];
    $st = strtolower((string)($d['status'] ?? ''));
    $norm = in_array($st, ['completed', 'succeeded', 'success', 'done'], true) ? 'completed' : (in_array($st, ['failed', 'error', 'nsfw', 'cancelled', 'canceled'], true) ? 'failed' : ($st ?: 'in_progress'));
    $url = null;
    if ($norm === 'completed') {   // images[0].url / video.url / output… — take the first media link in the reply
        array_walk_recursive($d, function ($v, $k) use (&$url) { if (!$url && is_string($v) && preg_match('#^https?://\S+\.(png|jpe?g|webp|mp4|mov|webm)(\?\S*)?$#i', $v)) $url = $v; });
        if (!$url) array_walk_recursive($d, function ($v, $k) use (&$url) { if (!$url && is_string($v) && $k === 'url' && str_starts_with($v, 'http')) $url = $v; });
    }
    return ['status' => $norm, 'url' => $url, 'raw_status' => $st, 'error' => $norm === 'failed' ? ($d['error'] ?? $d['detail'] ?? 'generation failed') : null];
}
