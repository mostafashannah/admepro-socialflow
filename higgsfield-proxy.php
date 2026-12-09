<?php
// Browser → Higgsfield (key stays on the server).  ?mode=ping | create (POST {kind,prompt,aspect_ratio,image_url,duration}) | status&status_url=…
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/higgsfield-lib.php';
header('Content-Type: application/json');
if (!authResolve()) { http_response_code(401); echo json_encode(['error' => 'Not signed in']); exit; }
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
            $tpos = strtolower((string)($in['text_position'] ?? 'top-left')); $pad = (int)round($W * 0.07);
            $sizes = [(int)round($W * 0.058), (int)round($W * 0.026)]; $fonts = [$fs, $fsans];
            // lay out every line first (wrapped), so the whole block can be placed as one unit
            $block = []; $bh = 0;
            foreach ($lines as $i => $t) { $sz = $sizes[min($i, 1)]; $f = $fonts[min($i, 1)];
                if ($i === 1) $t = mb_strtoupper($t);
                $words = preg_split('/\s+/', $t); $cur = '';
                foreach ($words as $w) { $try = trim($cur . ' ' . $w); $bb = imagettfbbox($sz, 0, $f, $try);
                    if ($bb[2] - $bb[0] > $W - 2 * $pad && $cur !== '') { $block[] = [$cur, $sz, $f]; $bh += (int)($sz * 1.3); $cur = $w; } else $cur = $try; }
                $block[] = [$cur, $sz, $f]; $bh += (int)($sz * 1.3);
                if ($i === 0 && count($lines) > 1) $bh += (int)($sizes[1] * 0.6);
            }
            $top = str_contains($tpos, 'bottom') ? $H - $pad - $bh : $pad;
            // never overlap the logo: if they share the same edge, move the text block past the logo
            if (isset($logoBox)) { [$lx0, $ly0, $lw0, $lh0] = $logoBox; $gap = (int)($W * 0.03);
                if ($top < $ly0 + $lh0 + $gap && $top + $bh > $ly0 - $gap) $top = str_contains($tpos, 'bottom') ? $ly0 - $gap - $bh : $ly0 + $lh0 + $gap; }
            $shadow = imagecolorallocatealpha($out, 0, 0, 0, 95);
            $y = $top; $prevSz = null;
            foreach ($block as [$r, $sz, $f]) {
                if ($prevSz !== null && $sz !== $prevSz) $y += (int)($sizes[1] * 0.6);
                $y += (int)($sz * 1.0);
                $bb = imagettfbbox($sz, 0, $f, $r); $tw = $bb[2] - $bb[0];
                $x = str_contains($tpos, 'right') ? $W - $pad - $tw : (str_contains($tpos, 'center') ? (int)(($W - $tw) / 2) : $pad);
                if ($hex === 'ffffff') imagettftext($out, $sz, 0, $x + 2, $y + 2, $shadow, $f, $r);   // soft shadow keeps white text readable
                imagettftext($out, $sz, 0, $x, $y, $col, $f, $r);
                $y += (int)($sz * 0.3); $prevSz = $sz;
            }
        }
    }
    $rel = 'ai-designs/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $dir = STORAGE_ROOT . '/socialflow-media/ai-designs'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    imagejpeg($out, STORAGE_ROOT . '/socialflow-media/' . $rel, 92);
    echo json_encode(['url' => '/storage/public/socialflow-media/' . $rel, 'w' => $W, 'h' => $H]); exit;
}
if ($mode === 'status') { echo json_encode(hf_status((string)($_GET['status_url'] ?? ''))); exit; }
http_response_code(400); echo json_encode(['error' => 'unknown mode']);
