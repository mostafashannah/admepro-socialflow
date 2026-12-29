<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
/**
 * storage-refs-lib.php — every uploaded file that is mentioned anywhere in the database (used by storage-scan.php and storage-auto-delete-cron.php
 * to decide which files are unused). A missed mention means a file in use gets deleted, so when in doubt a file counts as used.
 */

/** Adds the paths (relative to socialflow-media/) mentioned in $text to $out. */
function storage_refs_in_text(string $text, array &$out): void {
    if (strpos($text, 'socialflow-media') === false) return;
    // Lists saved as text hold the address with escaped slashes (https:\/\/…\/storage\/…, more than one level when nested) and escaped letters (\u0645).
    $t = preg_replace('~\\\\+/~', '/', $text) ?? $text;
    $t = preg_replace_callback('~\\\\+u([0-9a-fA-F]{4})~', fn($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $t) ?? $t;
    // Second pattern: names with brackets, e.g. photo(1).jpg.
    foreach (['~/storage/public/socialflow-media/([^"\'\\\\\s)\]]+)~i', '~/storage/public/socialflow-media/([^"\'\\\\\s<>]+)~i'] as $re) {
        if (!preg_match_all($re, $t, $m)) continue;
        foreach ($m[1] as $p) {
            $p = preg_replace('~[?#].*$~', '', $p);
            foreach ([$p, rtrim($p, '.,;:!?'), rtrim($p, '.,;:!?)]')] as $x) { if ($x === '') continue; $out[$x] = true; $out[urldecode($x)] = true; $out[rawurldecode($x)] = true; }
        }
    }
}
function collectReferencedPaths(PDO $pdo) {
    $referenced = [];
    foreach ($pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $stmt = $pdo->query("SELECT * FROM `" . str_replace('`', '', $table) . "`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) foreach ($row as $v) if (is_string($v)) storage_refs_in_text($v, $referenced);
    }
    return $referenced;
}
