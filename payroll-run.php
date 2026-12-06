<?php
// Admin: generate last month's payroll now (same as the 5th-of-month cron), then refresh any PENDING rows
// with the latest attendance. Used right after the attendance sheet is uploaded, and by the "Run payroll" button.
// Safe to run more than once: existing rows are kept (approved/rejected rows are never touched).
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
header('Content-Type: application/json');
$a = authResolve();
$role = $a ? ($a['kind'] === 'key' ? 'admin' : ($a['session']['role'] ?? '')) : '';
if (!$a || !in_array($role, ['admin', 'accountant'], true)) { http_response_code(403); echo json_encode(['error' => 'Only the admin or accountant can run payroll.']); exit; }
// Both scripts declare the same helper functions, so each runs in its own PHP process (exactly as the cron does).
$php = is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
$run = function ($f) use ($php) { $out = []; exec(escapeshellcmd($php) . ' ' . escapeshellarg(__DIR__ . '/' . $f) . ' 2>&1', $out, $code); return [$code, implode("\n", $out)]; };
[$c1, $gen] = $run('monthly-payroll-cron.php');
[$c2, $re] = $run('recompute-pending-payroll.php');
if ($c1 !== 0 || $c2 !== 0) { http_response_code(500); echo json_encode(['error' => 'Payroll script failed', 'detail' => mb_substr($gen . "\n" . $re, -800)]); exit; }
$last = function ($t) { $lines = array_values(array_filter(explode("\n", trim($t)))); $j = json_decode(end($lines) ?: '', true); return $j ?: mb_substr($t, -400); };
echo json_encode(['ok' => true, 'generate' => $last($gen), 'recompute' => $last($re)], JSON_UNESCAPED_UNICODE);
