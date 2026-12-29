<?php
// Server-only: finds identical files in storage and (with --apply) keeps one copy on disk.
// Every duplicate path is replaced by a hard link to the same bytes, so every URL keeps working
// and no file disappears from any task. Nothing is deleted from what users can see.
//   php storage-dedup.php           -> report only
//   php storage-dedup.php --apply   -> merge duplicates
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
$apply = in_array('--apply', $argv, true);
$root = rtrim(STORAGE_ROOT, '/');
function hb($b){ $u=['B','KB','MB','GB','TB']; $i=0; while($b>=1024&&$i<4){$b/=1024;$i++;} return round($b,1).' '.$u[$i]; }

// 1) group by size (cheap), 2) hash only same-size files.
$bySize = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    function ($f) { return $f->getFilename()[0] !== '.'; }));
$total = 0; $count = 0;
foreach ($it as $f) {
    if (!$f->isFile() || $f->isLink()) continue;
    $s = $f->getSize(); if ($s <= 0) continue;
    $bySize[$s][] = $f->getPathname(); $total += $s; $count++;
}
$groups = []; $saving = 0;
foreach ($bySize as $s => $paths) {
    if (count($paths) < 2) continue;
    $byHash = [];
    foreach ($paths as $p) { $h = @sha1_file($p); if ($h) $byHash[$h][] = $p; }
    foreach ($byHash as $h => $ps) {
        // paths already sharing one inode cost nothing extra
        $inodes = []; foreach ($ps as $p) { $st = @stat($p); if ($st) $inodes[$st['ino']][] = $p; }
        if (count($inodes) < 2) continue;
        $extra = (count($inodes) - 1) * $s; $saving += $extra;
        $groups[] = ['hash' => $h, 'size' => $s, 'paths' => $ps, 'extra' => $extra];
    }
}
usort($groups, fn($a, $b) => $b['extra'] <=> $a['extra']);
echo "Storage: $count files, " . hb($total) . "\n";
echo "Duplicate groups: " . count($groups) . " · space that can be freed: " . hb($saving) . "\n\n";
foreach (array_slice($groups, 0, 20) as $g) {
    echo hb($g['extra']) . " extra · " . count($g['paths']) . " copies of " . hb($g['size']) . "\n";
    foreach (array_slice($g['paths'], 0, 4) as $p) echo "   " . substr($p, strlen($root) + 1) . "\n";
}
if (!$apply) { echo "\nReport only. Run with --apply to keep one copy per group (all links keep working).\n"; exit; }

$freed = 0; $merged = 0;
foreach ($groups as $g) {
    $keep = $g['paths'][0]; $keepIno = @stat($keep)['ino'] ?? null;
    $idxDir = $root . '/.dedup/' . substr($g['hash'], 0, 2); $idx = $idxDir . '/' . $g['hash'];
    if (!is_file($idx)) { @mkdir($idxDir, 0755, true); @link($keep, $idx); }
    foreach (array_slice($g['paths'], 1) as $p) {
        $st = @stat($p); if (!$st || $st['ino'] === $keepIno) continue;
        if (sha1_file($p) !== $g['hash']) continue; // changed since the scan
        $tmp = $p . '.lnk' . bin2hex(random_bytes(4));
        if (@link($keep, $tmp) && @rename($tmp, $p)) { $freed += $g['size']; $merged++; }
        elseif (is_file($tmp)) @unlink($tmp);
    }
}
echo "\nMerged $merged duplicate files · freed " . hb($freed) . "\n";
