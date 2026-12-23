<?php
// Browser → Higgsfield (key stays on the server).  ?mode=ping | create (POST {kind,prompt,aspect_ratio,image_url,duration}) | status&status_url=…
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/higgsfield-lib.php';
header('Content-Type: application/json');
if (!authResolve()) { http_response_code(401); echo json_encode(['error' => 'Not signed in']); exit; }
if (in_array(authResolve()['session']['user_type'] ?? '', ['guest', 'client'], true) && ($_GET['mode'] ?? 'ping') !== 'ping') { http_response_code(403); echo json_encode(['error' => 'Not allowed']); exit; } // team only: public links and client logins never use this paid service
$mode = $_GET['mode'] ?? 'ping';
if ($mode === 'ping') { echo json_encode(['connected' => hf_configured()]); exit; }
if ($mode === 'create') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $kind = ($in['kind'] ?? '') === 'video' ? 'video' : 'image';
    $r = hf_submit($kind, $in);
    if (isset($r['error'])) http_response_code(502);
    echo json_encode($r); exit;
}
// Finished image → exact post size (centre crop, 1080 wide) + the client's real logo in a corner. Saved to our storage.
if ($mode === 'finalize') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $src = (string)($in['url'] ?? ''); $ratio = (string)($in['ratio'] ?? '4:5'); $logo = (string)($in['logo_url'] ?? '');
    $fetch = function (string $u) {
        if (preg_match('#^/?storage/public/([^?]+)#', parse_url($u, PHP_URL_PATH) ?: '', $m) && defined('STORAGE_ROOT')) { $f = STORAGE_ROOT . '/' . urldecode($m[1]); if (is_file($f) && strpos(realpath($f), realpath(STORAGE_ROOT)) === 0) return file_get_contents($f); }
        if (!preg_match('#^https://#i', $u)) return null;
        $ch = curl_init($u); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_MAXFILESIZE => 30000000]);
        $b = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return ($b !== false && $c < 300) ? $b : null;
    };
    $raw = $src ? $fetch($src) : null; $im = $raw ? @imagecreatefromstring($raw) : false;
    if (!$im || !defined('STORAGE_ROOT')) { echo json_encode(['url' => $src, 'note' => 'kept original']); exit; }
    // Cut off flat empty bands (white/solid margins the model drew for a "layout") so only the photo is kept.
    $flat = function ($im, $y0, $horizontal) { $w = imagesx($im); $h = imagesy($im); $vals = [];
        for ($i = 0; $i < 40; $i++) { [$x, $y] = $horizontal ? [(int)($w * $i / 40), $y0] : [$y0, (int)($h * $i / 40)]; $c = imagecolorat($im, min($w - 1, $x), min($h - 1, $y)); $vals[] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255]; }
        $avg = [0, 0, 0]; foreach ($vals as $v) for ($k = 0; $k < 3; $k++) $avg[$k] += $v[$k] / 40;
        foreach ($vals as $v) if (abs($v[0] - $avg[0]) + abs($v[1] - $avg[1]) + abs($v[2] - $avg[2]) > 24) return false; return true; };
    $sw0 = imagesx($im); $sh0 = imagesy($im); $top = 0; $bot = $sh0 - 1; $lef = 0; $rig = $sw0 - 1; $st = max(2, (int)($sh0 / 300));
    while ($top < $sh0 * 0.45 && $flat($im, $top, true)) $top += $st;
    while ($bot > $sh0 * 0.55 && $flat($im, $bot, true)) $bot -= $st;
    while ($lef < $sw0 * 0.45 && $flat($im, $lef, false)) $lef += $st;
    while ($rig > $sw0 * 0.55 && $flat($im, $rig, false)) $rig -= $st;
    if ($top > $sh0 * 0.04 || $bot < $sh0 * 0.96 || $lef > $sw0 * 0.04 || $rig < $sw0 * 0.96) {
        $cut = imagecrop($im, ['x' => $lef, 'y' => $top, 'width' => max(50, $rig - $lef), 'height' => max(50, $bot - $top)]); if ($cut) $im = $cut;
    }
    [$rw, $rh] = array_map('floatval', explode(':', preg_match('/^\d+:\d+$/', $ratio) ? $ratio : '4:5'));
    $W = 1080; $H = (int)round($W * $rh / $rw);
    $sw = imagesx($im); $sh = imagesy($im); $scale = max($W / $sw, $H / $sh);
    $cw = (int)round($W / $scale); $ch2 = (int)round($H / $scale);
    $out = imagecreatetruecolor($W, $H);
    imagecopyresampled($out, $im, 0, 0, (int)(($sw - $cw) / 2), (int)(($sh - $ch2) / 2), $W, $H, $cw, $ch2);
    // Pick the logo version that shows on this corner: light/olive logo on bright photos, white logo on dark ones.
    $logoDark = (string)($in['logo_dark_url'] ?? '');
    if ($logoDark) { $sum = 0; $n = 0; for ($x = (int)($W * 0.7); $x < $W; $x += 12) for ($y = (int)($H * 0.8); $y < $H; $y += 12) { $c = imagecolorat($out, $x, $y); $sum += 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255); $n++; }
        if ($n && $sum / $n < 110) $logo = $logoDark; }
    if ($logo && ($lr = $fetch($logo)) && ($lg = @imagecreatefromstring($lr))) {
        imagealphablending($out, true); imagesavealpha($lg, true);
        $frac = max(0.06, min(0.5, (float)($in['logo_size'] ?? 0.18)));
        $lw = (int)round($W * $frac); $lh = (int)round(imagesy($lg) * $lw / max(1, imagesx($lg)));
        $pad = (int)round($W * 0.05); $pos = strtolower((string)($in['logo_position'] ?? 'bottom-right'));
        $x = str_contains($pos, 'left') ? $pad : (str_contains($pos, 'right') ? $W - $lw - $pad : (int)(($W - $lw) / 2));
        $y = str_contains($pos, 'top') ? $pad : (str_contains($pos, 'bottom') ? $H - $lh - $pad : (int)(($H - $lh) / 2));
        imagecopyresampled($out, $lg, $x, $y, 0, 0, $lw, $lh, imagesx($lg), imagesy($lg));
        $logoBox = [$x, $y, $lw, $lh];
    }
    // Text on the visual, set by us in a real font (image models garble lettering). Latin only — GD can't join Arabic letters.
    $lines = array_values(array_filter([trim((string)($in['headline'] ?? '')), trim((string)($in['subline'] ?? ''))], 'strlen'));
    if ($lines && !preg_match('/[\x{0600}-\x{06FF}]/u', implode(' ', $lines))) {
        $fdir = __DIR__ . '/fonts/'; $fs = is_file($fdir . 'Serif.ttf') ? $fdir . 'Serif.ttf' : null;
        $fsans = is_file($fdir . 'Sans.otf') ? $fdir . 'Sans.otf' : (is_file($fdir . 'Sans.ttf') ? $fdir . 'Sans.ttf' : $fs);
        if ($fs) {
            $hex = ltrim((string)($in['text_color'] ?? ''), '#');
            if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) { // auto: dark text on bright photos, white on dark
                $sum = 0; $n = 0; for ($x = 40; $x < $W; $x += 30) for ($y = (str_contains(strtolower((string)($in['text_position'] ?? '')), 'bottom') ? (int)($H * 0.65) : 40); $y < (str_contains(strtolower((string)($in['text_position'] ?? '')), 'bottom') ? $H - 20 : (int)($H * 0.35)); $y += 30) { $c = imagecolorat($out, $x, $y); $sum += (($c >> 16) & 255) * .299 + (($c >> 8) & 255) * .587 + ($c & 255) * .114; $n++; }
                $hex = ($n && $sum / $n < 120) ? 'ffffff' : '2b2b2b'; }
            $col = imagecolorallocate($out, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
            $tpos = strtolower((string)($in['text_position'] ?? 'auto')); $pad = (int)round($W * 0.07);
            // Typography style: font (serif | sans | light | thin), letter-spacing (em), uppercase, small label above or below
            $fmap = ['serif' => $fs, 'sans' => $fsans, 'light' => $fdir . 'SansLight.otf', 'thin' => $fdir . 'SansThin.otf'];
            $hf = $fmap[strtolower((string)($in['text_font'] ?? 'serif'))] ?? $fs; if (!is_file($hf)) $hf = $fs;
            $sf = $fmap[strtolower((string)($in['sub_font'] ?? ($in['text_font'] ?? 'sans')))] ?? $fsans; if (!is_file($sf)) $sf = $fsans;
            $track = max(0, min(0.6, (float)($in['text_tracking'] ?? 0)));          // headline letter-spacing, share of font size
            $subTrack = max(0, min(0.8, (float)($in['sub_tracking'] ?? ($track ? 0.35 : 0.04))));
            $upper = !empty($in['text_uppercase']); $subAbove = strtolower((string)($in['sub_position'] ?? 'below')) === 'above';
            $hs = (int)round($W * max(0.03, min(0.16, (float)($in['headline_size'] ?? 0.058)))); $ss = (int)round($W * max(0.012, min(0.05, (float)($in['sub_size'] ?? 0.026))));
            $tw = function ($t, $sz, $f, $tr) { if ($tr <= 0) { $bb = imagettfbbox($sz, 0, $f, $t); return $bb[2] - $bb[0]; }   // measured exactly the way it is drawn
                $w = 0; $chs = preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY); foreach ($chs as $i => $ch) { $bb = imagettfbbox($sz, 0, $f, $ch); $w += ($bb[2] - $bb[0]) + ($i < count($chs) - 1 ? $sz * $tr + ($ch === ' ' ? $sz * 0.28 : 0) : 0); } return $w; };
            $draw = function ($t, $x, $y, $sz, $f, $tr, $c) use ($out) { if ($tr <= 0) { imagettftext($out, $sz, 0, (int)$x, (int)$y, $c, $f, $t); return; }
                foreach (preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch) { imagettftext($out, $sz, 0, (int)$x, (int)$y, $c, $f, $ch); $bb = imagettfbbox($sz, 0, $f, $ch); $x += ($bb[2] - $bb[0]) + $sz * $tr + ($ch === ' ' ? $sz * 0.28 : 0); } };
            $head = $lines[0]; $sub = $lines[1] ?? '';
            if ($upper) $head = mb_strtoupper($head); $sub = mb_strtoupper($sub);
            $wrap = function ($t, $sz, $f, $tr) use ($tw, $W, $pad) { $rows = []; $cur = ''; foreach (preg_split('/\s+/', $t) as $w) { $try = trim($cur . ' ' . $w); if ($tw($try, $sz, $f, $tr) > $W - 2 * $pad && $cur !== '') { $rows[] = $cur; $cur = $w; } else $cur = $try; } $rows[] = $cur; return $rows; };
            $block = [];
            $hRows = array_map(fn($r) => [$r, $hs, $hf, $track], $wrap($head, $hs, $hf, $track));
            $sRows = $sub !== '' ? array_map(fn($r) => [$r, $ss, $sf, $subTrack], $wrap($sub, $ss, $sf, $subTrack)) : [];
            $block = $subAbove ? array_merge($sRows, [null], $hRows) : array_merge($hRows, $sRows ? [null] : [], $sRows);
            $bh = 0; foreach ($block as $r) $bh += $r === null ? (int)($hs * 0.45) : (int)($r[1] * 1.15);
            // "auto" (default): put the text where the photo is calmest — least detail, away from the product and the logo.
            if ($tpos === '' || $tpos === 'auto') {
                $maxW = 0; foreach ($block as $r) if ($r) $maxW = max($maxW, $tw($r[0], $r[1], $r[2], $r[3]));
                $cands = []; foreach (['top', 'middle', 'bottom'] as $v) foreach (['left', 'center', 'right'] as $h) $cands[] = "$v-$h";
                $best = 'top-center'; $bestScore = PHP_INT_MAX;
                foreach ($cands as $cnd) {
                    $cx = str_contains($cnd, 'right') ? $W - $pad - $maxW : (str_contains($cnd, 'center') ? ($W - $maxW) / 2 : $pad);
                    $cy = str_starts_with($cnd, 'bottom') ? $H - $pad - $bh : (str_starts_with($cnd, 'middle') ? ($H - $bh) / 2 : $pad);
                    if (isset($logoBox)) { [$lx0, $ly0, $lw0, $lh0] = $logoBox; if ($cx < $lx0 + $lw0 && $cx + $maxW > $lx0 && $cy < $ly0 + $lh0 + 20 && $cy + $bh > $ly0 - 20) continue; }
                    $sum = 0; $sq = 0; $n = 0; $edge = 0; $prev = null;
                    for ($yy = (int)$cy; $yy < $cy + $bh; $yy += 8) for ($xx = (int)$cx; $xx < $cx + $maxW; $xx += 8) {
                        $c = imagecolorat($out, max(0, min($W - 1, $xx)), max(0, min($H - 1, $yy))); $l = (($c >> 16) & 255) * .299 + (($c >> 8) & 255) * .587 + ($c & 255) * .114;
                        $sum += $l; $sq += $l * $l; $n++; if ($prev !== null) $edge += abs($l - $prev); $prev = $l; }
                    if (!$n) continue; $var = $sq / $n - ($sum / $n) ** 2; $score = $var + 4 * $edge / $n + (str_starts_with($cnd, 'middle') ? 60 : 0);   // slight preference for top/bottom bands
                    if ($score < $bestScore) { $bestScore = $score; $best = $cnd; }
                }
                $tpos = $best;
            }
            $top = str_contains($tpos, 'bottom') ? $H - $pad - $bh : (str_contains($tpos, 'middle') ? (int)(($H - $bh) / 2) : $pad);
            if (isset($logoBox)) { [$lx0, $ly0, $lw0, $lh0] = $logoBox; $gap = (int)($W * 0.04);
                if ($top < $ly0 + $lh0 + $gap && $top + $bh > $ly0 - $gap) $top = str_contains($tpos, 'bottom') ? $ly0 - $gap - $bh : $ly0 + $lh0 + $gap; }
            if (!preg_match('/^#?[0-9a-f]{6}$/i', (string)($in['text_color'] ?? ''))) {   // colour from the area the text actually sits on
                $sum = 0; $n = 0; for ($yy = $top; $yy < $top + $bh; $yy += 10) for ($xx = $pad; $xx < $W - $pad; $xx += 20) { $c = imagecolorat($out, $xx, max(0, min($H - 1, $yy))); $sum += (($c >> 16) & 255) * .299 + (($c >> 8) & 255) * .587 + ($c & 255) * .114; $n++; }
                $hex = ($n && $sum / $n < 140) ? 'ffffff' : '2b2b2b'; $col = imagecolorallocate($out, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))); }
            $shadow = imagecolorallocatealpha($out, 0, 0, 0, 112);
            $y = $top;
            foreach ($block as $r) {
                if ($r === null) { $y += (int)($hs * 0.45); continue; }
                [$t, $sz, $f, $tr] = $r; $y += (int)($sz * 1.0);
                $w0 = $tw($t, $sz, $f, $tr);
                $x = str_contains($tpos, 'right') ? $W - $pad - $w0 : (str_contains($tpos, 'center') ? (int)(($W - $w0) / 2) : $pad);
                if ($hex === 'ffffff') $draw($t, $x + 1, $y + 1, $sz, $f, $tr, $shadow);
                $c2 = $col; if ($sz === $ss && preg_match('/^#?([0-9a-f]{6})$/i', (string)($in['sub_color'] ?? ''), $sm)) $c2 = imagecolorallocate($out, hexdec(substr($sm[1], 0, 2)), hexdec(substr($sm[1], 2, 2)), hexdec(substr($sm[1], 4, 2)));
                $draw($t, $x, $y, $sz, $f, $tr, $c2);
                $y += (int)($sz * 0.15);
            }
        }
    }
    $rel = 'ai-designs/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $dir = STORAGE_ROOT . '/socialflow-media/ai-designs'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    imagejpeg($out, STORAGE_ROOT . '/socialflow-media/' . $rel, 92);
    echo json_encode(['url' => '/storage/public/socialflow-media/' . $rel, 'w' => $W, 'h' => $H]); exit;
}
// Add one generated file to a task's design assets ON THE SERVER (atomic append), so two agents finishing at
// the same time can never overwrite each other's files.
if ($mode === 'append_asset') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $pid = (string)($in['post_id'] ?? ''); $asset = $in['asset'] ?? null;
    if ($pid === '' || !is_array($asset) || empty($asset['url'])) { http_response_code(400); echo '{"error":"post_id and asset.url required"}'; exit; }
    $asset = array_intersect_key($asset, array_flip(['name', 'type', 'url', 'uploaded_at', 'ai_prompt', 'by']));
    $pdo = authPdo();
    $st = $pdo->prepare("UPDATE posts SET design_assets = JSON_ARRAY_APPEND(IF(JSON_VALID(design_assets), design_assets, '[]'), '$', CAST(? AS JSON)) WHERE id = ?");
    $st->execute([json_encode($asset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $pid]);
    $row = $pdo->prepare("SELECT design_assets FROM posts WHERE id = ?"); $row->execute([$pid]);
    echo json_encode(['ok' => $st->rowCount() > 0, 'design_assets' => json_decode((string)$row->fetchColumn(), true) ?: []]); exit;
}
if ($mode === 'status') { echo json_encode(hf_status((string)($_GET['status_url'] ?? ''))); exit; }
http_response_code(400); echo json_encode(['error' => 'unknown mode']);
