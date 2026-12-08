<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script
// ================================================================
// SocialFlow — Zernio (https://zernio.com) posting API.
// One API key (ZERNIO_API_KEY in config.php, server-side only) posts to every
// social account connected in Zernio. A SocialFlow integration that goes through Zernio is stored as:
//     app_key = linkedin (or another platform), credentials = {page_id: <Zernio account id>, access_token: "zernio"}
// and linkedin_publish() hands those to zernio_publish() below, so manual "Publish" and the scheduled
// auto-publish both work without any other change.
// ================================================================

const ZERNIO_TOKEN_MARKER = 'zernio';

function zernio_enabled() { return defined('ZERNIO_API_KEY') && ZERNIO_API_KEY; }

/** [http_code, decoded body]. $headers = extra "Name: value" lines. */
function zernio_request($method, $path, $body = null, array $headers = []) {
    if (!zernio_enabled()) return [500, ['error' => 'ZERNIO_API_KEY is not set in config.php']];
    $ch = curl_init('https://zernio.com/api/v1' . $path);
    $h = array_merge(['Authorization: Bearer ' . ZERNIO_API_KEY, 'Accept: application/json'], $headers);
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_SSL_VERIFYPEER => true];
    if ($body !== null) { $h[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    curl_close($ch);
    if ($err) return [502, ['error' => 'Zernio request failed: ' . $err]];
    return [$code, json_decode((string)$raw, true) ?: ['raw' => substr((string)$raw, 0, 300)]];
}

function zernio_media_type($url) {
    $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
    if (in_array($ext, ['mp4', 'mov', 'm4v', 'avi', 'webm', 'mpeg'], true)) return 'video';
    if ($ext === 'pdf') return 'document';
    return 'image';
}

/**
 * Publish now through Zernio. $platform = zernio platform string (linkedin, twitter, facebook, instagram, tiktok, youtube…).
 * $mediaUrls = public https URLs (images / one video / one document). Returns [http_code, response] in the same shape the
 * other publishers use: 2xx + ['id' => platformPostId, 'post_id' => zernio post id, 'url' => live url], or [code, ['error' => …]].
 */
function zernio_publish($platform, $accountId, $message, $mediaUrls = [], array $platformSpecific = [], array $extra = []) {
    $mediaUrls = array_values(array_filter((array)$mediaUrls));
    $target = ['platform' => $platform, 'accountId' => $accountId];
    if ($platformSpecific) $target['platformSpecificData'] = $platformSpecific;
    $thumb = (string)($extra['_thumbnail'] ?? ''); unset($extra['_thumbnail']);
    $body = ['content' => $message, 'platforms' => [$target], 'publishNow' => true] + $extra;
    if ($mediaUrls) $body['mediaItems'] = array_map(fn($u) => ['type' => zernio_media_type($u), 'url' => $u], $mediaUrls);
    if ($thumb !== '' && !empty($body['mediaItems'][0]) && $body['mediaItems'][0]['type'] === 'video') $body['mediaItems'][0]['thumbnail'] = $thumb;   // YouTube custom thumbnail
    // Same content to the same account within 24h returns the original post instead of posting twice (safe cron retries).
    $idem = 'sf-' . sha1($platform . '|' . $accountId . '|' . $message . '|' . implode(',', $mediaUrls));
    [$code, $resp] = zernio_request('POST', '/posts', $body, ['Idempotency-Key: ' . $idem]);
    if ($code < 200 || $code >= 300) {
        return [$code ?: 502, ['error' => $resp['error'] ?? 'Zernio rejected the post', 'code' => $resp['code'] ?? null, 'detail' => $resp]];
    }
    $post = $resp['post'] ?? $resp;
    $pl = ($post['platforms'][0] ?? []);
    if (($pl['status'] ?? '') === 'failed' || ($post['status'] ?? '') === 'failed') {
        return [502, ['error' => $pl['errorMessage'] ?? 'Zernio reported the post failed', 'detail' => $resp]];
    }
    return [200, [
        'id'      => $pl['platformPostId'] ?? ($post['_id'] ?? null),
        'post_id' => $post['_id'] ?? null,
        'url'     => $pl['platformPostUrl'] ?? null,
        'status'  => $post['status'] ?? ($pl['status'] ?? null),
    ]];
}

/** Reply to a comment through Zernio. $externalId = "<platform post id>||<comment id>" as stored by zernio-webhook.php. */
function zernio_reply_comment($accountId, $externalId, $message) {
    [$postId, $commentId] = array_pad(explode('||', (string)$externalId, 2), 2, '');
    if ($postId === '' || $commentId === '') return [400, ['error' => 'Missing post or comment id for the reply']];
    [$code, $resp] = zernio_request('POST', '/inbox/comments/' . rawurlencode($postId),
        ['accountId' => $accountId, 'commentId' => $commentId, 'message' => $message],
        ['Idempotency-Key: sf-' . sha1($accountId . '|' . $externalId . '|' . $message)]);
    if ($code >= 200 && $code < 300) return [200, $resp];
    return [$code ?: 502, ['error' => $resp['error'] ?? 'Zernio could not post the reply', 'detail' => $resp]];
}

/**
 * YouTube through Zernio: one video per post (a vertical video of 3 minutes or less becomes a Short automatically).
 * Title = the post's title (max 100), description = caption + hashtags, tags = the hashtags, optional custom thumbnail (the cover).
 * $cfg = the integration's config: youtube_visibility (public | unlisted | private, default public).
 */
function zernio_youtube_publish($accountId, $title, $message, $videoUrl, $thumbUrl = '', array $cfg = [], ?array $meta = null) {
    if (!$videoUrl || zernio_media_type($videoUrl) !== 'video') return [422, ['error' => 'YouTube needs a video file (MP4 or MOV) attached to this post.']];
    if ($meta) {   // Sara's adapted title / description / tags
        $extra = $meta['tags'] ? ['tags' => $meta['tags']] : [];
        if ($thumbUrl) $extra['_thumbnail'] = $thumbUrl;
        $vis = in_array($cfg['youtube_visibility'] ?? '', ['public', 'unlisted', 'private'], true) ? $cfg['youtube_visibility'] : 'public';
        return zernio_publish('youtube', $accountId, $meta['description'], [$videoUrl], ['title' => $meta['title'], 'visibility' => $vis, 'madeForKids' => false], $extra);
    }
    $message = mb_substr(str_replace(['<', '>'], '', (string)$message), 0, 5000);
    $title = trim(str_replace(['<', '>'], '', (string)$title));
    if ($title === '') $title = trim(strtok((string)$message, "\n"));
    $title = mb_substr($title !== '' ? $title : 'Untitled video', 0, 100);
    preg_match_all('/#([\p{L}\p{N}_]+)/u', (string)$message, $m);
    $tags = array_slice(array_values(array_unique(array_filter(array_map(fn($t) => mb_substr($t, 0, 100), $m[1] ?? [])))), 0, 15);
    $vis = in_array($cfg['youtube_visibility'] ?? '', ['public', 'unlisted', 'private'], true) ? $cfg['youtube_visibility'] : 'public';
    $extra = $tags ? ['tags' => $tags] : [];
    if ($thumbUrl) $extra['_thumbnail'] = $thumbUrl;
    return zernio_publish('youtube', $accountId, (string)$message, [$videoUrl], ['title' => $title, 'visibility' => $vis, 'madeForKids' => false], $extra);
}

/**
 * Sara adapts a post to YouTube's rules: a searchable title (max 100 characters), a description (no < or >, max 5000), and tags
 * (max 15, 500 characters total), in the post's language and the client's tone. Returns ['title','description','tags'] or null
 * (then the plain rules in zernio_youtube_publish apply). Never invents facts.
 */
function sara_youtube_meta(PDO $pdo, array $post, string $message): ?array {
    try {
        if (!defined('ANTHROPIC_API_KEY') || ANTHROPIC_API_KEY === '' || ANTHROPIC_API_KEY === 'YOUR_ANTHROPIC_API_KEY_HERE') return null;
        $brand = '';
        if (!empty($post['client_id'])) {
            $st = $pdo->prepare("SELECT tone, dos, donts FROM client_knowledge WHERE client_id = :c LIMIT 1"); $st->execute([':c' => $post['client_id']]);
            if ($k = $st->fetch(PDO::FETCH_ASSOC)) $brand = "Brand tone: " . ($k['tone'] ?? '') . "\nDo: " . ($k['dos'] ?? '') . "\nDon't: " . ($k['donts'] ?? '') . "\n";
        }
        $prompt = "You are Sara, the agency's senior content creator. Prepare this post for YouTube.\n"
            . "Client: " . ($post['client_name'] ?? '') . "\nInternal task title (may be an internal name, not a real title): " . ($post['title'] ?? '') . "\nPost text:\n" . $message . "\n" . $brand
            . "\nReturn ONLY JSON: {\"title\":\"...\",\"description\":\"...\",\"tags\":[\"...\"]}\nRules:\n"
            . "- title: a clear, searchable YouTube title, max 90 characters, same language as the post text, no hashtags, no emojis at the start, no internal codes or dates like 'Reel 3'.\n"
            . "- description: the post text adapted for YouTube (keep its meaning, facts, links and call to action; 2-4 short paragraphs), then the hashtags on the last line. Never use the characters < or >. Max 4000 characters.\n"
            . "- tags: 5-12 relevant search tags without #, mixing the brand/project names and topic words, each under 30 characters.\n"
            . "- Never invent facts, prices, dates or claims that are not in the post.";
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1500, 'messages' => [['role' => 'user', 'content' => $prompt]]]),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['x-api-key: ' . ANTHROPIC_API_KEY, 'anthropic-version: 2023-06-01', 'Content-Type: application/json']]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($code == 200) { require_once __DIR__ . '/usage-lib.php'; usage_record_claude($res, 'zernio'); }
        if ($code < 200 || $code >= 300 || !$res) return null;
        $t = ''; foreach ((json_decode($res, true)['content'] ?? []) as $b) $t .= $b['text'] ?? '';
        if (!preg_match('/\{[\s\S]*\}/', $t, $m)) return null;
        $j = json_decode($m[0], true); if (!is_array($j)) return null;
        $title = mb_substr(trim(str_replace(['<', '>'], '', (string)($j['title'] ?? ''))), 0, 100);
        $desc = mb_substr(trim(str_replace(['<', '>'], '', (string)($j['description'] ?? ''))), 0, 5000);
        $tags = []; $len = 0;
        foreach ((array)($j['tags'] ?? []) as $tg) { $tg = trim(ltrim((string)$tg, '#')); if ($tg === '' || mb_strlen($tg) > 100 || in_array($tg, $tags, true)) continue; if ($len + mb_strlen($tg) > 450 || count($tags) >= 15) break; $tags[] = $tg; $len += mb_strlen($tg); }
        if ($title === '' || $desc === '') return null;
        return ['title' => $title, 'description' => $desc, 'tags' => $tags];
    } catch (Throwable $e) { return null; }
}

/** Length as X counts it: every link is 23 characters, whatever its real length. */
function x_len(string $t): int {
    $n = 0; $t2 = preg_replace_callback('#https?://\S+#i', function () use (&$n) { $n++; return ''; }, $t);
    return mb_strlen((string)$t2) + 23 * $n;
}
