<?php
// One-time fix (CLI): profile photos and logos stored INSIDE the database are moved to normal files in storage, and the record keeps only
// the link. Makes the team list small again, so SocialFlow opens faster. Safe to run again.
// Run:  sudo -u www-data php fix-embedded-avatars.php        (add "dry" to only report)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/inline-photo-lib.php';
$dry = ($argv[1] ?? '') === 'dry'; $pdo = authPdo(); $fixed = $left = 0;
foreach (SF_PHOTO_COLS as $table => $col) {
    try { $rows = $pdo->query("SELECT id, `$col` v FROM `$table` WHERE `$col` LIKE 'data:%'")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { echo "skip $table.$col: {$e->getMessage()}\n"; continue; }
    foreach ($rows as $r) {
        $size = round(strlen($r['v']) / 1024) . ' KB';
        if ($dry) { echo "$table: $size\n"; continue; }
        $url = sfPhotoToFile($r['v']);
        if ($url === $r['v']) { $left++; echo "$table: $size could not be moved, left as it was\n"; continue; }
        $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ? AND `$col` = ?")->execute([$url, $r['id'], $r['v']]); // only if nobody changed it meanwhile
        $fixed++; echo "$table: $size moved to a file\n";
    }
}
echo $dry ? "Dry run only.\n" : "Done: $fixed photo(s) moved to files" . ($left ? ", $left left as they were" : '') . ".\n";
