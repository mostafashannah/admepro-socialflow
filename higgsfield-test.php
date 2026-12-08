<?php
// Server test:  php higgsfield-test.php   → makes one small image and prints its link (or the exact error).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/higgsfield-lib.php';
$r = hf_submit('image', ['prompt' => 'A single red apple on a white table, studio light', 'aspect_ratio' => '1:1']);
echo "submit: " . json_encode($r) . "\n";
if (isset($r['error'])) exit(1);
for ($i = 0; $i < 40; $i++) { sleep(4); $s = hf_status($r['status_url']); echo "status: {$s['status']}" . ($s['url'] ? " → {$s['url']}" : '') . "\n"; if (in_array($s['status'], ['completed', 'failed'], true)) break; }
