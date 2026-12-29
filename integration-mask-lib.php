<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
/**
 * A client's portal shows insights for their own pages, but must never receive the real access tokens. api.php gives a client login
 * "sfint:<integration id>" where the token would be; meta-insights.php swaps it back for the real one, on the server, and only for the
 * same client. The portal page itself works exactly as before.
 */
function sfMaskCredentials(array $row): array {
    if (!array_key_exists('credentials', $row)) return $row;
    $c = is_string($row['credentials']) ? json_decode($row['credentials'], true) : $row['credentials'];
    if (!is_array($c)) { $row['credentials'] = '{}'; return $row; }
    foreach ($c as $k => $v) {
        if ($v === '' || $v === null || $v === 'zernio') continue;       // "zernio" only says which service is used
        if ($k === 'access_token') $c[$k] = 'sfint:' . $row['id'];
        elseif (is_array($v) || preg_match('/token|secret|key|password|passwd|webhook|auth/i', (string)$k)) unset($c[$k]);
    }
    $row['credentials'] = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $row;
}
/** The real token for a masked one; any other value is returned as it is. '' when this login may not use it. */
function sfRealToken(PDO $pdo, string $token, ?array $auth): string {
    if (strpos($token, 'sfint:') !== 0) return $token;
    $s = $auth['session'] ?? null; $type = $s['user_type'] ?? '';
    if (!in_array($type, ['client', 'team'], true)) return '';
    $st = $pdo->prepare("SELECT client_id, credentials FROM integrations WHERE id = ? LIMIT 1"); $st->execute([substr($token, 6)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($type === 'client' && ((string)$s['client_id'] === '' || (string)$r['client_id'] !== (string)$s['client_id']))) return '';
    return (string)((json_decode((string)$r['credentials'], true) ?: [])['access_token'] ?? '');
}
