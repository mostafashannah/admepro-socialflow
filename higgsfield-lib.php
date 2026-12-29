<?php
// Higgsfield API — images (Yahia) and videos (the AI video specialist). The key lives only in config.php:
//   define('HIGGSFIELD_KEY', 'KEY_ID:KEY_SECRET');            // Higgsfield → More → API → Copy API key
// (or the HF_KEY environment variable, same format). Optional overrides:
//   define('HIGGSFIELD_BASE', 'https://api.higgsfield.ai');
//   define('HIGGSFIELD_IMAGE_MODEL', 'bytedance/seedream/v4/text-to-image');
//   define('HIGGSFIELD_VIDEO_MODEL', 'bytedance/seedance-2.5/text-to-video');
//   define('HIGGSFIELD_I2V_MODEL', '…image-to-video model…');   // used when a reference image is given
// Same flow as the official SDK (higgsfield-client 0.2.0): POST {BASE}/{model} with the arguments as JSON,
// header "Authorization: Key id:secret" → {request_id, status_url, cancel_url}; GET status_url until
// status is completed | failed | nsfw | canceled. Result: images[0].url or video.url.
function hf_key(): string { return defined('HIGGSFIELD_KEY') && HIGGSFIELD_KEY ? (string)HIGGSFIELD_KEY : (string)(getenv('HF_KEY') ?: ''); }
function hf_configured(): bool { return hf_key() !== ''; }
function hf_base(): string { return rtrim(defined('HIGGSFIELD_BASE') && HIGGSFIELD_BASE ? HIGGSFIELD_BASE : 'https://api.higgsfield.ai', '/'); }
function hf_call(string $method, string $url, ?array $body = null): array {
    $ch = curl_init($url);
    $h = ['Authorization: Key ' . hf_key(), 'Accept: application/json'];
    if ($body !== null) $h[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    return [$code, json_decode((string)$raw, true), $err ?: (is_string($raw) ? mb_substr($raw, 0, 400) : '')];
}
// Start a job. $kind = image|video. Returns ['request_id'=>…, 'status_url'=>…] or ['error'=>…].
function hf_submit(string $kind, array $in): array {
    if (!hf_configured()) return ['error' => 'Higgsfield is not connected — add HIGGSFIELD_KEY to config.php'];
    $img = (string)($in['image_url'] ?? '');
    if ($img !== '' && str_starts_with($img, 'data:')) { $img = hf_upload_data_url($img); if (!$img) return ['error' => 'Higgsfield: could not upload the reference image']; }
    if ($kind === 'video') {
        $model = $img !== '' && defined('HIGGSFIELD_I2V_MODEL') && HIGGSFIELD_I2V_MODEL ? HIGGSFIELD_I2V_MODEL
               : (defined('HIGGSFIELD_VIDEO_MODEL') && HIGGSFIELD_VIDEO_MODEL ? HIGGSFIELD_VIDEO_MODEL : 'bytedance/seedance-2.5/text-to-video');
        $body = ['prompt' => (string)($in['prompt'] ?? ''), 'duration' => (int)($in['duration'] ?? 5) ?: 5,
                 'resolution' => $in['resolution'] ?? '720p', 'aspect_ratio' => $in['aspect_ratio'] ?? '16:9'];
        if ($img !== '' && str_contains($model, 'image-to-video')) $body['image_url'] = $img;
    } else {
        $model = defined('HIGGSFIELD_IMAGE_MODEL') && HIGGSFIELD_IMAGE_MODEL ? HIGGSFIELD_IMAGE_MODEL : 'bytedance/seedream/v4/text-to-image';
        // Higgsfield image models take 720p/1080p and only these ratios — map anything else to the closest one (4:5 → 3:4, 5:4 → 4:3).
        $ar = (string)($in['aspect_ratio'] ?? '1:1');
        $ok = ['9:16', '16:9', '4:3', '3:4', '1:1', '2:3', '3:2'];
        if (!in_array($ar, $ok, true)) {
            $r = preg_match('/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $ar, $mm) && (float)$mm[2] > 0 ? (float)$mm[1] / (float)$mm[2] : 1.0;
            $best = '1:1'; $bd = 99; foreach ($ok as $o) { [$a, $b] = array_map('floatval', explode(':', $o)); $dd = abs($a / $b - $r); if ($dd < $bd) { $bd = $dd; $best = $o; } } $ar = $best;
        }
        $res = in_array(($in['resolution'] ?? ''), ['720p', '1080p'], true) ? $in['resolution'] : '1080p';
        // Image models garble any text — strip every sentence asking for text, prices, logos, margins or layout,
        // and ask for a clean full-bleed photo. The real logo and exact post size are added afterwards on our server.
        $pr = (string)($in['prompt'] ?? '');
        $parts = preg_split('/(?<=[.;!?])\s+|\s*,\s*(?=(?:with |small |large |a |an |the )?(?:text|type|typography|serif|sans|font|headline|caption|price|logo|margin|frame|border|layout)\b)/i', $pr);
        $keep = array_filter($parts, fn($x) => !preg_match('/\b(text|typography|typeface|serif|sans[- ]serif|font|headline|caption|words?|letters?|lettering|price|prices|LE ?\d|EGP|\d+ ?%|discount|logo|wordmark|margin|white space|negative space|copy space|empty (?:space|area|band)|blank|lower third|upper third|panel|frame|border|layout|title|tagline|label reading|until \d)/i', $x));
        $pr = trim(implode(' ', $keep)) ?: $pr;
        if (preg_match('/\b(hand|hands|finger|wrist|model|woman|man|person|neck|ear)\b/i', $pr)) $pr .= ' Anatomically correct, natural hand: exactly five fingers, correct joints and proportions, relaxed realistic pose, no extra or merged fingers.';
        $pr .= ' Full-bleed photograph filling the whole frame edge to edge. Absolutely no text, no letters, no numbers, no logo, no borders, no white margins.';
        $body = ['prompt' => $pr, 'resolution' => $res, 'aspect_ratio' => $ar];
    }
    // Real product photos given → image-edit model that keeps the actual product (falls back to text-to-image if refused).
    $refs = array_values(array_filter(array_map('strval', (array)($in['image_urls'] ?? [])), fn($u) => preg_match('#^https://#i', $u)));
    if ($kind !== 'video' && $refs) {
        $memo = sys_get_temp_dir() . '/sf_hf_edit_model.txt';
        $cands = array_values(array_unique(array_filter([defined('HIGGSFIELD_IMAGE_EDIT_MODEL') ? HIGGSFIELD_IMAGE_EDIT_MODEL : '', 'bytedance/seedream/v5.0/pro/edit', trim((string)@file_get_contents($memo)),
            'bytedance/seedream/v5.0/pro/edit', 'bytedance/seedream/v5.0/pro/image-to-image', 'bytedance/seedream/v5.0/edit', 'bytedance/seedream/v4.5/pro/edit', 'xai/grok-imagine/v2.0/edit', 'xai/grok-imagine/v2.0/image-to-image',
            'bytedance/seedream/v4.5/edit', 'bytedance/seedream/v4/edit', 'bytedance/seedream/v4.5/image-to-image', 'google/nano-banana-pro/edit', 'google/nano-banana/edit',
            'flux-pro/kontext/max/image-to-image', 'flux-pro/kontext/image-to-image', 'black-forest-labs/flux-kontext/edit', 'openai/gpt-image/edit'])));
        $ptxt = !empty($in['edit_base'])
            ? 'Edit the FIRST image. Keep its composition, model, pose, hand, skin, lighting, colours and background exactly the same. Replace only the jewellery with the exact product shown in the other reference image(s) — same shape, stone cut and colour, metal colour and proportions, at a realistic scale on the hand. Remove any empty white band or margin so the photo fills the frame. ' . $body['prompt']
            : null;
        if ($ptxt === null) $ptxt = 'Keep the jewellery/product from the reference image exactly as it is — same shape, stone cut and colour, metal colour, proportions and details; do not redesign it. Place it in this scene: ' . $body['prompt'];
        $c2 = 0; $d2 = null; $e2 = '';
        foreach ($cands as $em) {
            $eb = ['prompt' => $ptxt, 'image_urls' => array_slice($refs, 0, 3), 'aspect_ratio' => $body['aspect_ratio'], 'resolution' => '2k'];   // Seedream 5.0 Pro Edit (Higgsfield docs)
            [$c2, $d2, $e2] = hf_call('POST', hf_base() . '/' . $em, $eb);
            if ($c2 === 422) { $eb2 = ['prompt' => $ptxt, 'input_images' => array_slice($refs, 0, 3), 'aspect_ratio' => $body['aspect_ratio']]; [$c3, $d3, $e3] = hf_call('POST', hf_base() . '/' . $em, $eb2); if ($c3 < 300) [$c2, $d2, $e2] = [$c3, $d3, $e3]; }
            if ($c2 < 300 && ($d2['request_id'] ?? $d2['id'] ?? null)) { @file_put_contents($memo, $em); $usedRef = true; $code = $c2; $d = $d2; $err = $e2; $model = $em; goto submitted; }
            if ($c2 !== 404) { $em = $em . ' (' . $c2 . ')'; break; }
        }
        $editErr = ($em ?? '') . ' → HTTP ' . $c2 . ' ' . mb_substr(is_array($d2) ? json_encode($d2) : (string)$e2, 0, 300);
        error_log('[higgsfield] edit model refused: ' . $editErr);
    }
    // Video from a real image (product photo / approved design): try the known image-to-video models (404s cost nothing),
    // remember the one that works; if none does, fall back to text-to-video below.
    if ($kind === 'video' && $img !== '' && !(defined('HIGGSFIELD_I2V_MODEL') && HIGGSFIELD_I2V_MODEL)) {
        $memo = sys_get_temp_dir() . '/sf_hf_i2v_model.txt';
        $cands = array_values(array_unique(array_filter([trim((string)@file_get_contents($memo)),
            'bytedance/seedance-2.5/image-to-video', 'bytedance/seedance/v2.5/image-to-video', 'bytedance/seedance/v2/image-to-video', 'bytedance/seedance-2.0/image-to-video',
            'bytedance/seedance/v1/pro/image-to-video', 'kling-video/v2.1/pro/image-to-video', 'higgsfield-ai/dop/standard'])));
        $vb = $body; unset($vb['image_url']);
        $vb['prompt'] = 'Animate this exact image: keep the product exactly as shown (shape, stones, metal), only add natural camera and subject motion. ' . $vb['prompt'];
        foreach ($cands as $vm) {
            [$c2, $d2, $e2] = hf_call('POST', hf_base() . '/' . $vm, $vb + ['image_url' => $img]);
            if ($c2 === 422) [$c2, $d2, $e2] = hf_call('POST', hf_base() . '/' . $vm, $vb + ['input_image' => $img]);
            if ($c2 < 300 && ($d2['request_id'] ?? $d2['id'] ?? null)) { @file_put_contents($memo, $vm); $code = $c2; $d = $d2; $err = $e2; $model = $vm; $usedRef = true; goto submitted; }
            if ($c2 !== 404) { $editErr = "$vm → HTTP $c2 " . mb_substr(is_array($d2) ? json_encode($d2) : (string)$e2, 0, 300); break; }
            $editErr = "$vm → HTTP 404 (no image-to-video model found)";
        }
        unset($body['image_url']);
    }
    [$code, $d, $err] = hf_call('POST', hf_base() . '/' . ltrim($model, '/'), $body);
    submitted:
    // Image model id not found → try the other known Higgsfield image models (a 404 costs nothing) and remember the one that works.
    if ($kind !== 'video' && $code === 404) {
        $memo = sys_get_temp_dir() . '/sf_hf_image_model.txt';
        $cands = array_values(array_unique(array_filter([trim((string)@file_get_contents($memo)), 'higgsfield-ai/soul/standard', 'bytedance/seedream/v4.5/text-to-image', 'bytedance/seedream/v4/text-to-image', 'higgsfield-ai/soul'])));
        foreach ($cands as $m2) { if ($m2 === $model) continue;
            [$code, $d, $err] = hf_call('POST', hf_base() . '/' . $m2, $body);
            if ($code < 300) { $model = $m2; @file_put_contents($memo, $m2); break; }
            if ($code !== 404) break;
        }
    }
    $rid = $d['request_id'] ?? ($d['id'] ?? null);
    if ($code >= 300 || !$rid) return ['error' => 'Higgsfield refused (HTTP ' . $code . '): ' . (is_array($d) ? json_encode($d) : $err)];
    try { require_once __DIR__ . '/usage-lib.php'; usage_record_higgs($kind, $model); } catch (Throwable $e) {}
    return ['request_id' => $rid, 'status_url' => $d['status_url'] ?? (hf_base() . '/requests/' . $rid . '/status'), 'model' => $model, 'edit_error' => $editErr ?? null, 'used_reference' => !empty($usedRef)];
}
// Check a job. Returns ['status'=>queued|in_progress|completed|failed, 'url'=>media url when done].
function hf_status(string $statusUrl): array {
    if (!hf_configured()) return ['status' => 'failed', 'error' => 'not connected'];
    $host = parse_url($statusUrl, PHP_URL_HOST) ?: '';
    if (!preg_match('/(^|\.)higgsfield\.ai$/i', $host)) return ['status' => 'failed', 'error' => 'bad status url'];
    [$code, $d, $err] = hf_call('GET', $statusUrl);
    // A short connection or server problem is not a failed job (it is already paid for): keep waiting, the callers have their own time limit.
    if ($code === 0 || $code === 429 || $code >= 500) return ['status' => 'in_progress', 'url' => null, 'raw_status' => 'HTTP ' . $code, 'error' => null];
    if ($code >= 300 || !is_array($d)) return ['status' => 'failed', 'error' => 'HTTP ' . $code . ' ' . $err];
    $st = strtolower((string)($d['status'] ?? ''));
    $norm = in_array($st, ['completed', 'succeeded', 'success', 'done'], true) ? 'completed' : (in_array($st, ['failed', 'error', 'nsfw', 'cancelled', 'canceled'], true) ? 'failed' : ($st ?: 'in_progress'));
    $url = null;
    if ($norm === 'completed') {   // images[0].url / video.url / output… — take the first media link in the reply
        array_walk_recursive($d, function ($v, $k) use (&$url) { if (!$url && is_string($v) && preg_match('#^https?://\S+\.(png|jpe?g|webp|mp4|mov|webm)(\?\S*)?$#i', $v)) $url = $v; });
        if (!$url) array_walk_recursive($d, function ($v, $k) use (&$url) { if (!$url && is_string($v) && $k === 'url' && str_starts_with($v, 'http')) $url = $v; });
    }
    return ['status' => $norm, 'url' => $url, 'raw_status' => $st, 'error' => $norm === 'failed' ? ($st === 'nsfw' ? 'blocked by Higgsfield moderation' : ($st === 'canceled' || $st === 'cancelled' ? 'request was canceled' : ($d['error'] ?? $d['detail'] ?? 'generation failed'))) : null];
}
// Reference image given as base64 → upload to Higgsfield (pre-signed URL, as the SDK does) and return its public URL.
function hf_upload_data_url(string $dataUrl): ?string {
    if (!preg_match('#^data:([\w/+.-]+);base64,(.+)$#s', $dataUrl, $m)) return null;
    [$code, $d] = hf_call('POST', hf_base() . '/files/generate-upload-url', ['content_type' => $m[1]]);
    if ($code >= 300 || empty($d['upload_url']) || empty($d['public_url'])) return null;
    $hdr = []; foreach (($d['upload_headers'] ?? ['Content-Type' => $m[1]]) as $k => $v) $hdr[] = "$k: $v";
    $ch = curl_init($d['upload_url']);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => base64_decode($m[2]), CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    curl_exec($ch); $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) < 300; curl_close($ch);
    return $ok ? $d['public_url'] : null;
}
