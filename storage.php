<?php
// ================================================================
// SocialFlow — File storage, replaces Supabase Storage.
// Mirrors the 2 calls app.jsx's uploadToStorage() makes:
//   POST {SB_STORAGE_URL}/object/{bucket}/{path}   -> upload, body = raw file bytes
//   GET  {SB_STORAGE_URL}/object/public/{bucket}/{path} -> public read (served by nginx/Apache directly, see below)
// ================================================================

require_once __DIR__ . '/config.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, apikey, Authorization, X-SF-Session');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Accepts a real login session (X-SF-Session, see auth.php) or — for now —
// the legacy shared key. $AUTH says which; stage 1 grants both the same access.
require_once __DIR__ . '/auth-lib.php';
$AUTH = authResolve();
if (!$AUTH) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid or missing API key']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$bucket = $_GET['bucket'] ?? '';
$path = $_GET['path'] ?? '';
if (!preg_match('/^[a-zA-Z0-9_-]+$/', $bucket) || $path === '' || strpos($path, '..') !== false) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid bucket or path']);
    exit;
}

$dest = STORAGE_ROOT . '/' . $bucket . '/' . $path;

// Never store files a browser/server could run: a .php/.html/.js uploaded here would be served from
// this same domain (code execution / stealing logged-in sessions).
if (preg_match('/\.(php\d?|phtml|phar|pht|htaccess|htm|html|xhtml|js|mjs|shtml|cgi|pl|py|sh)$/i', $path) || basename($path)[0] === '.') {
    http_response_code(400);
    echo json_encode(['error' => 'This file type cannot be uploaded']);
    exit;
}
// Guest passes (public link pages) may only add files to their own folder, never delete.
if (($AUTH['kind'] ?? '') === 'session' && ($AUTH['session']['user_type'] ?? '') === 'guest') {
    require_once __DIR__ . '/guest-policy.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !guestUploadAllowed($AUTH['session'], $path) || preg_match('/\.svg$/i', $path)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not allowed for this link']);
        exit;
    }
}

// Client logins and public links: never remove a file, and never write over one that is already there. (An upload repeated within the
// hour is the browser retrying the same file after a lost connection.) The app removes the record; the file itself just stays on disk.
if (($AUTH['kind'] ?? '') === 'session' && ($AUTH['session']['user_type'] ?? '') !== 'team') {
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') { echo json_encode(['deleted' => false, 'kept' => true]); exit; }
    if (is_file($dest) && filemtime($dest) < time() - 3600) { http_response_code(409); echo json_encode(['error' => 'A file with this name already exists']); exit; }
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    // Not finding the file is not an error from the caller's point of view —
    // the end state (file gone) is already true, so treat it the same as a
    // successful delete instead of surfacing a 404 the UI has to special-case.
    if (is_file($dest)) unlink($dest);
    echo json_encode(['deleted' => true]);
    exit;
}

$dir = STORAGE_ROOT . '/' . $bucket . '/' . dirname($path);
if (!is_dir($dir)) mkdir($dir, 0755, true);

// Stream the upload straight to disk. Reading the whole body into a PHP variable (file_get_contents) ran out of memory on big
// videos before they were even saved; copying the stream uses a few KB of memory whatever the size.
@set_time_limit(0);
// Written to a temp name first, then renamed into place: the final path may be a hard link shared with
// identical files (see dedup below), and writing into it directly would change every copy.
$part = $dest . '.part' . bin2hex(random_bytes(4));
$in = fopen('php://input', 'rb'); $out = $in ? fopen($part, 'wb') : false;
$copied = ($in && $out) ? stream_copy_to_stream($in, $out) : false;
if ($in) fclose($in); if ($out) fclose($out);
$expected = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : null;
if ($copied === false || ($expected !== null && $expected > 0 && $copied < $expected) || !@rename($part, $dest)) {
    if (is_file($part)) @unlink($part);   // never leave a half-written video behind
    http_response_code(500);
    echo json_encode(['error' => 'Failed to write file (the upload was cut off or the disk is full)']);
    exit;
}

// Same file uploaded again (any folder, any name): keep ONE copy on disk. The new path becomes a hard link
// to the existing bytes, so every URL still works on its own and deleting one path never removes the others.
// Index: STORAGE_ROOT/.dedup/ab/<sha1> (dot folder: not served by nginx, skipped by the storage scanners).
try {
    $sha = @sha1_file($dest);
    if ($sha && $copied > 0) {
        $idxDir = STORAGE_ROOT . '/.dedup/' . substr($sha, 0, 2);
        $idx = $idxDir . '/' . $sha;
        if (is_file($idx)) { $st = @stat($idx); if ($st && $st['nlink'] <= 1) { @unlink($idx); } } // only the index is left: stale
        if (is_file($idx) && filesize($idx) === filesize($dest) && sha1_file($idx) === $sha) {
            $lnk = $dest . '.lnk' . bin2hex(random_bytes(4));
            if (@link($idx, $lnk)) { if (!@rename($lnk, $dest)) @unlink($lnk); }
        } elseif (!is_file($idx)) {
            if (!is_dir($idxDir)) @mkdir($idxDir, 0755, true);
            @link($dest, $idx);
        }
    }
} catch (Throwable $e) { /* dedup is best-effort: the upload itself already succeeded */ }

echo json_encode([
    'Key' => $bucket . '/' . $path,
    'publicUrl' => STORAGE_PUBLIC_URL . '/' . $bucket . '/' . $path,
]);
