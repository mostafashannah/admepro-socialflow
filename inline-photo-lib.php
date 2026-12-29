<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
/**
 * A profile photo or logo picked in the app arrives as text ("data:image/…;base64,…"). Kept in the database, every person downloaded every
 * photo again on each refresh. It is saved as a normal file instead and the record keeps only the link (browsers then remember the picture).
 * Used by api.php on every save, and by fix-embedded-avatars.php for the old ones.
 */
const SF_PHOTO_COLS = ['team_members' => 'avatar_url', 'user_profiles' => 'photo_url', 'clients' => 'logo_url'];

/** The link of the saved file; the value itself when it is not an embedded picture or could not be saved, so nothing is ever lost. */
function sfPhotoToFile($v) {
    if (!is_string($v) || strncmp($v, 'data:image/', 11) !== 0 || !defined('STORAGE_ROOT')) return $v;
    $at = strpos($v, ';base64,'); if ($at === false || $at > 60) return $v;
    $bin = base64_decode(substr($v, $at + 8), true); if (!$bin) return $v;
    $info = @getimagesizefromstring($bin);   // the real type of the picture, not what the text says
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null; if (!$ext) return $v;
    $dir = STORAGE_ROOT . '/socialflow-media/avatars'; if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return $v;
    $name = 'p_' . sha1($bin) . '.' . $ext;  // same picture = same file
    if (!is_file("$dir/$name")) {
        $tmp = "$dir/.$name." . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $bin) !== strlen($bin) || !@rename($tmp, "$dir/$name")) { @unlink($tmp); return $v; }
    }
    return (defined('STORAGE_PUBLIC_URL') && STORAGE_PUBLIC_URL ? rtrim(STORAGE_PUBLIC_URL, '/') : '/storage/public') . '/socialflow-media/avatars/' . $name;
}
function sfPhotoField(string $table, array $rec): array {
    $c = SF_PHOTO_COLS[$table] ?? null;
    if ($c && isset($rec[$c])) $rec[$c] = sfPhotoToFile($rec[$c]);
    return $rec;
}
