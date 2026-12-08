<?php
// One-time check (CLI only): does Higgsfield's API show the credit balance or the cost of a finished job?
//   php higgsfield-balance-probe.php
// Prints only HTTP codes and the reply's field names/short values — never the key.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/higgsfield-lib.php';
if (!hf_configured()) { echo "HIGGSFIELD_KEY missing\n"; exit(1); }
$paths = ['/account', '/accounts/me', '/me', '/user', '/users/me', '/balance', '/credits', '/billing', '/billing/balance', '/wallet',
          '/v1/account', '/v1/me', '/v1/balance', '/v1/credits', '/v1/user', '/api/v1/user', '/workspace', '/workspaces'];
$short = function ($v) { $s = is_scalar($v) ? (string)$v : json_encode($v); return mb_substr($s, 0, 80); };
foreach ($paths as $p) {
    [$code, $d, $err] = hf_call('GET', hf_base() . $p);
    echo str_pad($p, 20) . " HTTP $code";
    if ($code >= 200 && $code < 300 && is_array($d)) {
        $flat = []; array_walk_recursive($d, function ($v, $k) use (&$flat, $short) { if (count($flat) < 12) $flat[] = "$k=" . $short($v); });
        echo "  → " . implode(' | ', $flat);
    }
    echo "\n";
}
// The last test video's status reply: does it carry a cost / credits field?
$u = trim((string)@file_get_contents(sys_get_temp_dir() . '/sf_hf_last_test.txt'));
if ($u) {
    [$code, $d] = hf_call('GET', $u);
    echo "\nLast test job status HTTP $code — fields: ";
    $keys = []; array_walk_recursive($d, function ($v, $k) use (&$keys) { $keys[] = $k; });
    echo implode(', ', array_unique($keys)) . "\n";
    foreach (['cost', 'credits', 'credits_used', 'price', 'amount', 'billing'] as $k) if (isset($d[$k])) echo "  $k = " . json_encode($d[$k]) . "\n";
}
