<?php
// One-time fix (CLI): profile photos stored INSIDE the database (data: URLs) are moved to normal files in storage,
// and the record keeps only the link. Makes the team list tiny again, so the workspace loads faster.
// Run:  php fix-embedded-avatars.php        (add "dry" to only report)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
$dry = ($argv[1] ?? '') === 'dry';
$pdo = authPdo();
$dir = STORAGE_ROOT . '/socialflow-media/avatars';
if (!$dry && !is_dir($dir)) mkdir($dir, 0755, true);
$fixed = 0;
foreach ([['team_members', 'avatar_url'], ['clients', 'logo_url']] as [$table, $col]) {
    try { $rows = $pdo->query("SELECT id, `$col` v FROM `$table` WHERE `$col` LIKE 'data:%'")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) { echo "skip $table.$col: {$e->getMessage()}\n"; continue; }
    foreach ($rows as $r) {
        if (!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#s', $r['v'], $m)) { echo "$table {$r['id']}: unknown format, skipped\n"; continue; }
        $ext = $m[1] === 'jpeg' ? 'jpg' : $m[1]; $bin = base64_decode($m[2]);
        $name = $table . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $r['id']) . '_' . substr(md5($bin), 0, 8) . '.' . $ext;
        $url = '/storage/public/socialflow-media/avatars/' . $name;
        echo "$table {$r['id']}: " . round(strlen($r['v']) / 1024) . " KB → $url\n";
        if ($dry) continue;
        file_put_contents($dir . '/' . $name, $bin);
        $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?")->execute([$url, $r['id']]);
        $fixed++;
    }
}
echo $dry ? "Dry run only.\n" : "Done: $fixed photo(s) moved to files.\n";
