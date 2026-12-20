<?php
// Fast thumbnails for task files. GET thumb.php?u=/storage/public/...&w=480
// Makes (once) and serves a small JPEG of an image — or of a video's first second when ffmpeg is installed —
// cached under STORAGE_ROOT/thumbs/. Only files already public under /storage/public/ are allowed.
require_once __DIR__ . '/config.php';
$u = (string)($_GET['u'] ?? '');
$w = max(120, min(1024, (int)($_GET['w'] ?? 480)));
$path = (string)parse_url($u, PHP_URL_PATH);
if (!defined('STORAGE_ROOT') || !preg_match('#^/?storage/public/([^?]+)$#', $path, $m)) { http_response_code(404); exit; }
$root = realpath(STORAGE_ROOT);
$src = realpath(STORAGE_ROOT . '/' . urldecode($m[1]));
if (!$root || !$src || strpos($src, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($src)) { http_response_code(404); exit; }

$dir = $root . '/thumbs'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
$dst = $dir . '/' . sha1($src . '|' . filemtime($src) . '|' . $w) . '.jpg';
$isVideo = (bool)preg_match('/\.(mp4|mov|m4v|webm)$/i', $src);

if (!is_file($dst)) {
    // Make one thumbnail at a time (server-wide) so a page full of new files can't eat all the memory.
    $lk = @fopen($dir . '/.lock', 'c');
    if ($lk) { flock($lk, LOCK_EX); }
    clearstatcache();
}
if (!is_file($dst)) {
    $img = null;
    if ($isVideo) {
        $ff = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($ff !== '') {
            $tmp = $dst . '.tmp.jpg';
            @shell_exec('timeout 20 ' . escapeshellarg($ff) . ' -threads 1 -y -loglevel error -ss 0.5 -i ' . escapeshellarg($src) . ' -frames:v 1 -vf ' . escapeshellarg('scale=' . $w . ':-2') . ' ' . escapeshellarg($tmp) . ' 2>/dev/null');
            if (is_file($tmp) && filesize($tmp) > 0) { rename($tmp, $dst); }
        }
        if (!is_file($dst)) { http_response_code(404); exit; }   // no ffmpeg: the page falls back to the video itself
    } else {
        if (!function_exists('imagecreatefromstring')) { header('Location: ' . $u); exit; }
        $sz = @getimagesize($src);
        // Very large images (over 40 megapixels) would need hundreds of MB to decode: send the original instead.
        if (!$sz || ($sz[0] * $sz[1]) > 40000000) { header('Location: ' . $u); exit; }
        $img = @imagecreatefromstring((string)file_get_contents($src));
        if (!$img) { header('Location: ' . $u); exit; }
        $ow = imagesx($img); $oh = imagesy($img);
        $nw = min($w, $ow); $nh = (int)round($oh * $nw / max(1, $ow));
        $t = imagecreatetruecolor($nw, $nh);
        imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
        imagecopyresampled($t, $img, 0, 0, 0, 0, $nw, $nh, $ow, $oh);
        imagejpeg($t, $dst, 80); imagedestroy($img); imagedestroy($t);
    }
}
header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=31536000, immutable');
header('Content-Length: ' . filesize($dst));
readfile($dst);
