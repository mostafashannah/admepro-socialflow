<?php
// Server test (makes ONE billable Seedance 2.5 video):  php higgsfield-test.php
// Prints the video link only if Higgsfield finishes; failed / canceled / moderated are reported as such.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/higgsfield-lib.php';
if (!hf_configured()) { echo "HIGGSFIELD_KEY is missing in config.php\n"; exit(1); }
$last = sys_get_temp_dir() . '/sf_hf_last_test.txt';
if (($argv[1] ?? '') === 'check') {   // php higgsfield-test.php check  → status of the last test video
    $u = trim((string)@file_get_contents($last)); if (!$u) { echo "No test request saved yet.\n"; exit(1); }
    $s = hf_status($u); echo "status: " . ($s['raw_status'] ?? $s['status']) . ($s['url'] ? "\nvideo: {$s['url']}" : '') . ($s['error'] ? "\nerror: {$s['error']}" : '') . "\n"; exit;
}
$r = hf_submit('video', ['prompt' => 'A cinematic scene at sunset', 'duration' => 5, 'resolution' => '720p', 'aspect_ratio' => '16:9']);
if (isset($r['error'])) { echo "FAILED to start: {$r['error']}\n"; exit(1); }
echo "started: request {$r['request_id']} ({$r['model']})\n"; @file_put_contents($last, $r['status_url']);
for ($i = 0; $i < 360; $i++) {
    sleep(5); $s = hf_status($r['status_url']);
    echo "status: " . ($s["raw_status"] ?? $s["status"]) . "\n";
    if ($s['status'] === 'completed') { if ($s['url']) { echo "SUCCESS video: {$s['url']}\n"; exit(0); } echo "Completed but no video URL in the reply\n"; exit(1); }
    if ($s['status'] === 'failed') { echo "FAILED: {$s['error']}\n"; exit(1); }
}
echo "Still not finished after 30 minutes — not counted as success. Check later: php higgsfield-test.php check\n"; exit(1);
