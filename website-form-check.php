<?php
/**
 * website-form-check.php — why does a client's website form not arrive? Read-only: changes nothing and sends nothing.
 *   sudo php /var/www/socialflow/website-form-check.php "client name"
 * Checks the client's Website connection, whether the live site's code sends its form here, the server's access log, saved leads and who is alerted.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/website-sites-lib.php';
$q = trim((string)($argv[1] ?? '')); if ($q === '') exit("Usage: php website-form-check.php \"client name\"\n");
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mask = fn(string $v) => strlen($v) > 6 ? substr($v, 0, 3) . '***' . substr($v, -3) : '***';
$st = $pdo->prepare("SELECT id, name, website FROM clients WHERE name LIKE ? ORDER BY name"); $st->execute(['%' . $q . '%']); $clients = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$clients) exit("No client matches \"$q\".\n");
$get = function (string $u): array {
    $ch = curl_init($u); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 6, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'Mozilla/5.0 (SocialFlow form check)']);
    $b = (string)curl_exec($ch); $r = [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), $b]; curl_close($ch); return $r;
};
$abs = function (string $base, string $l): string {
    if (preg_match('#^https?://#i', $l)) return $l;
    $p = parse_url($base); $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($l, '//')) return $p['scheme'] . ':' . $l;
    return str_starts_with($l, '/') ? $root . $l : $root . rtrim(preg_replace('#[^/]*$#', '', $p['path'] ?? '/'), '/') . '/' . preg_replace('#^\./#', '', $l);
};
foreach ($clients as $c) {
    echo "\n=== {$c['name']}  (website on the client page: " . ($c['website'] ?: 'EMPTY') . ")\n";
    $st = $pdo->prepare("SELECT status, credentials FROM integrations WHERE app_key = 'website' AND client_id = ?"); $st->execute([$c['id']]); $ints = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$ints) echo "1. Website connection: NONE\n";
    $urls = [];
    foreach ($ints as $i) {
        $k = json_decode((string)$i['credentials'], true) ?: [];
        echo "1. Website connection: {$i['status']} | repo " . ($k['page_id'] ?? '-') . " | address " . (($k['site_url'] ?? '') ?: 'EMPTY') . " | other domains " . (($k['site_domains'] ?? '') ?: '-') . "\n";
        if (!empty($k['site_url'])) $urls[] = $k['site_url'];
    }
    if (!$urls && $c['website']) $urls[] = preg_match('#^https?://#i', $c['website']) ? $c['website'] : 'https://' . $c['website'];
    foreach (array_unique($urls) as $u) {
        [$code, $final, $html] = $get($u); $h = ws_host($final);
        echo "2. Live site $u -> HTTP $code, opens as $final\n";
        if ($code !== 200) continue;
        $own = ws_client_for_origin($pdo, 'https://' . $h);
        echo "   Forms from $h are accepted for: " . ($own ? $own['client_name'] : 'NOBODY (address not saved on the connection)') . "\n";
        // home page + pages that look like a contact/quote page, then their scripts
        $pages = [$final => $html]; preg_match_all('/<a[^>]+href=["\']([^"\'#]+)/i', $html, $m);
        foreach (array_unique($m[1]) as $l) { if (count($pages) >= 5) break; if (!preg_match('/contact|quote|book|register|form|تواصل/iu', $l) || preg_match('/^(mailto|tel|javascript):/i', $l)) continue; $a = $abs($final, $l); if (ws_host($a) !== $h || isset($pages[$a])) continue; [$pc, , $pb] = $get($a); if ($pc === 200) $pages[$a] = $pb; }
        $code2 = $pages; $js = [];
        foreach ($pages as $pu => $pb) { preg_match_all('/(?:src|href)=["\']([^"\']+\.m?js(?:\?[^"\']*)?)["\']/i', $pb, $m); foreach ($m[1] as $l) { $a = $abs($pu, html_entity_decode($l)); if (ws_host($a) === $h) $js[$a] = 1; } }
        foreach (array_slice(array_keys($js), 0, 30) as $a) { [$pc, , $pb] = $get($a); if ($pc === 200) $code2[$a] = $pb; }
        $ours = []; $other = []; $forms = 0;
        foreach ($code2 as $pu => $pb) {
            if (str_contains($pb, 'website-lead.php')) $ours[] = $pu;
            $forms += preg_match_all('/<form\b/i', $pb);
            if (preg_match_all('#formspree\.io|web3forms|formsubmit\.co|emailjs|getform\.io|netlify-honeypot|data-netlify|wa\.me/|api\.whatsapp\.com|docs\.google\.com/forms|hsforms|action=["\']mailto:#i', $pb, $m)) foreach ($m[0] as $x) $other[strtolower($x)] = 1;
        }
        echo "   Read " . count($pages) . " page(s) and " . (count($code2) - count($pages)) . " script(s); forms found: $forms\n";
        echo "   Sends its form to SocialFlow: " . ($ours ? 'YES' : 'NO (website-lead.php is not in the code that was read)') . ($other ? " | also found: " . implode(', ', array_keys($other)) : '') . "\n";
    }
    $st = $pdo->prepare("SELECT source, status, created_at FROM leads WHERE client_id = ? ORDER BY created_at DESC LIMIT 5"); $st->execute([$c['id']]); $l = $st->fetchAll(PDO::FETCH_ASSOC);
    echo "3. Leads saved on this client: " . ($l ? implode(' ; ', array_map(fn($x) => "{$x['source']} {$x['status']} {$x['created_at']}", $l)) : 'none') . "\n";
    $st = $pdo->prepare("SELECT * FROM lead_notify_settings WHERE client_id = ?"); $st->execute([$c['id']]); $any = false;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $w = array_filter(array_map('trim', explode(',', (string)($n['whatsapp_number'] ?? '')))); $e = array_filter(array_map('trim', explode(',', (string)($n['emails'] ?? ''))));
        if (!$w && !$e) continue; $any = true;
        echo "4. Alerts for \"{$n['category']}\": WhatsApp " . ($w ? implode(', ', array_map($mask, $w)) : '-') . " | " . count($e) . " email(s)\n";
    }
    if (!$any) echo "4. Alerts: NOBODY is set (client > Community > Leads > Lead Notifications)\n";
}
echo "\n5. Form requests that reached this server (newest log files):\n";
$files = array_merge(glob('/var/log/nginx/*access*') ?: [], glob('/var/log/apache2/*access*') ?: [], glob('/var/log/httpd/*access*') ?: []); $n = 0; $readable = 0;
foreach ($files as $f) {
    if (str_ends_with($f, '.gz') || filemtime($f) < time() - 3 * 86400 || !is_readable($f)) continue;
    $readable++; $rows = []; $fh = fopen($f, 'r');
    while (($line = fgets($fh)) !== false) if (str_contains($line, 'website-lead.php') && preg_match('/\[([^\]]+)\] "(\w+) [^"]*" (\d{3}) \S+(?: "([^"]*)")?/', $line, $m)) $rows[] = "   {$m[1]}  {$m[2]}  HTTP {$m[3]}  from " . (ws_host($m[4] ?? '') ?: '-');
    fclose($fh); foreach (array_slice($rows, -15) as $r) { echo $r . "\n"; $n++; }
}
if (!$readable) echo "   (no readable access log; run it with sudo)\n"; elseif (!$n) echo "   none\n";
echo "   Meaning: 200 saved, 403 address not registered, 422 phone/email/name refused, 429 too many tries.\n";
