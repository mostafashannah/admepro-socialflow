<?php
/**
 * fx-rate.php?date=2026-12-30 — how many EGP one US dollar was worth that day, to fill the rate box in Finance.
 * Free daily market rates, kept on the server once read. Saves nothing in the database. Test on the server: php fx-rate.php [date]
 */
$cli = PHP_SAPI === 'cli';
if (!$cli) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/auth-lib.php';
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $s = authResolve()['session'] ?? null;
    if (!$s || ($s['user_type'] ?? '') !== 'team') { http_response_code(401); echo json_encode(['error' => 'Sign in first']); exit; }
}
$today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$date = (string)($cli ? ($argv[1] ?? $today) : ($_GET['date'] ?? $today));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4)) || $date > $today) $date = $today;

$file = sys_get_temp_dir() . "/sf-usd-egp-$date.json";
$out = json_decode((string)@file_get_contents($file), true);
// A finished day never changes. Today's rate, or one borrowed from another day, is asked for again after 3 hours.
if (!is_array($out) || (($out['date'] ?? '') !== $date || $date === $today) && time() - (int)@filemtime($file) > 10800) {
    $get = function (string $url): ?array {
        $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
        $b = curl_exec($c); $ok = curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200; curl_close($c); $j = $ok ? json_decode((string)$b, true) : null; return is_array($j) ? $j : null;
    };
    $new = null; $good = fn($r) => is_numeric($r) && $r > 5 && $r < 1000;
    for ($i = 0; $i < 3 && !$new; $i++) { // that day, or the closest day before it
        $d = date('Y-m-d', strtotime("$date -$i day"));
        $j = $get('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@' . date('Y.n.j', strtotime($d)) . '/v1/currencies/usd.min.json');
        if ($good($j['usd']['egp'] ?? null)) $new = ['rate' => round((float)$j['usd']['egp'], 2), 'date' => (string)($j['date'] ?? $d)];
    }
    if (!$new && $date >= date('Y-m-d', strtotime("$today -2 day"))) { $j = $get('https://open.er-api.com/v6/latest/USD'); if ($good($j['rates']['EGP'] ?? null)) $new = ['rate' => round((float)$j['rates']['EGP'], 2), 'date' => gmdate('Y-m-d', (int)($j['time_last_update_unix'] ?? time()))]; }
    if ($new) { $out = $new; @file_put_contents($file, json_encode($out), LOCK_EX); }
}
if (!is_array($out)) { if (!$cli) http_response_code(502); echo json_encode(['error' => 'No rate for this day']) . "\n"; exit($cli ? 1 : 0); }
echo $cli ? "1 USD = {$out['rate']} EGP (rate of {$out['date']})\n" : json_encode($out);
