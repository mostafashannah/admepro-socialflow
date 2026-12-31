<?php
/**
 * client-archive.php — admins only: archive a client, with the choices made in the pop-up.
 *   GET  ?client_id=…                                                                      → what would be touched (changes nothing)
 *   POST {client_id, posts:"hold"|"publish", tasks:"keep"|"close", zernio:"keep"|"remove", started_on, archived_on} → does it
 * posts=publish: scheduled posts stay scheduled, and the connections they need always stay on. hold: they go On Hold.
 * keep_on:       ids of connections to leave on. Every other active one is switched off.
 * portal=off:    nobody of this client can sign in to the portal (clients.portal_off, checked in auth-lib.php and auth.php). No password or login is changed.
 * tasks=close:   open tasks become Approved without points (no performance record is written), running timers and repeating tasks stop. Routines are never touched.
 * zernio=remove: the account is disconnected in Zernio and the connection deleted here, except one that kept posts still need, or that another client uses.
 * The earlier stage of every task is saved in the activity log ("Client Archive Record"), so it can be put back.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/zernio-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
function caOut(int $c, array $x): void { http_response_code($c); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
$s = authResolve()['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team' || ($s['role'] ?? '') !== 'admin') caOut(403, ['error' => 'Admins only']);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $isPost ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_GET;
$cid = trim((string)($in['client_id'] ?? '')); if ($cid === '') caOut(400, ['error' => 'Which client?']);
$pdo = authPdo();

const CA_OPEN = "stage IN ('client_request','planning','content_creation','internal_review','design','design_review','client_approval','on_hold') AND (is_routine IS NULL OR is_routine = 0)";
$all = function (string $sql, array $a = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($a); return $q->fetchAll(PDO::FETCH_ASSOC); };
/** Platforms this scheduled post still has to go out on. */
$platformsOf = function (array $p): array {
    $l = json_decode((string)($p['platforms'] ?? ''), true) ?: [];
    if (!$l && trim((string)($p['platform'] ?? '')) !== '') $l = [$p['platform']];
    $low = fn($x) => array_map(fn($v) => strtolower(trim((string)$v)), (array)$x);
    return array_values(array_diff(array_unique($low($l)), $low(json_decode((string)($p['published_platforms'] ?? ''), true) ?: [])));
};

try {
    $client = $all("SELECT * FROM clients WHERE id = ?", [$cid])[0] ?? null; if (!$client) caOut(404, ['error' => 'Client not found']);
    $dated = array_key_exists('archived_on', $client);   // vps-migration/migration-client-dates.sql
    $today = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
    $start = (string)(($client['started_on'] ?? '') ?: substr((string)($client['created_at'] ?? ''), 0, 10));
    $day = function (string $k, string $def) use ($in, $today): string { $v = (string)($in[$k] ?? ''); if ($v === '') return $def; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) || $v > $today) caOut(400, ['error' => 'Check the dates']); return $v; };
    if ($isPost) {
        $d1 = $day('started_on', $start); $d2 = $day('archived_on', $today); if ($d1 > $d2) caOut(400, ['error' => 'The start date is after the archive date']);
        foreach (['posts' => ['hold', 'publish'], 'tasks' => ['keep', 'close'], 'zernio' => ['keep', 'remove']] as $k => $ok) if (!in_array($in[$k] ?? '', $ok, true)) caOut(400, ['error' => "Choose what to do with: $k"]);
        $pdo->beginTransaction();
    }
    $lock = $isPost ? ' FOR UPDATE' : '';
    $sched = $all("SELECT id, stage, platform, platforms, published_platforms, scheduled_date, leader_review_status FROM posts WHERE client_id = ? AND stage = 'scheduled' ORDER BY scheduled_date$lock", [$cid]);
    $open = $all("SELECT id, stage, leader_review_status FROM posts WHERE client_id = ? AND " . CA_OPEN . $lock, [$cid]);
    $ints = $all("SELECT id, name, app_key, status, credentials FROM integrations WHERE client_id = ?", [$cid]);
    $repeat = $all("SELECT id FROM recurring_tasks WHERE client_id = ? AND active = 1", [$cid]);
    $need = []; foreach ($sched as $p) foreach ($platformsOf($p) as $x) $need[$x] = ($need[$x] ?? 0) + 1;
    foreach ($ints as &$i) {
        $c = json_decode((string)$i['credentials'], true) ?: []; $i['zernio'] = ($c['access_token'] ?? '') === ZERNIO_TOKEN_MARKER; $i['account'] = (string)($c['page_id'] ?? '');
        $i['account_name'] = (string)($c['account_name'] ?? ''); $i['needed'] = $need[strtolower((string)$i['app_key'])] ?? 0; unset($i['credentials']);
    } unset($i);
    // A Zernio account that another connection also uses must stay in Zernio.
    $mine = array_column($ints, 'id'); $used = [];
    if (array_filter($ints, fn($i) => $i['zernio'])) foreach ($all("SELECT id, credentials FROM integrations") as $r) { $c = json_decode((string)$r['credentials'], true) ?: []; if (($c['access_token'] ?? '') === ZERNIO_TOKEN_MARKER && !in_array($r['id'], $mine, true)) $used[(string)($c['page_id'] ?? '')] = 1; }

    if (!$isPost) {
        $dates = array_values(array_filter(array_map(fn($p) => substr((string)$p['scheduled_date'], 0, 10), $sched)));
        $auto = $all("SELECT auto_publish_enabled a FROM client_intelligence WHERE client_id = ? LIMIT 1", [$cid])[0]['a'] ?? null;
        caOut(200, ['name' => $client['name'], 'dates' => $dated, 'logins' => $dated && empty($client['portal_off']) ? count($all("SELECT id FROM client_users WHERE client_id = ?", [$cid])) + (trim((string)($client['portal_password'] ?? '')) !== '' ? 1 : 0) : 0, 'started_on' => $start, 'today' => $today, 'scheduled' => count($sched), 'last_date' => $dates ? max($dates) : null, 'auto_off' => $auto !== null && (int)$auto === 0, 'open_tasks' => count($open), 'repeating' => count($repeat),
            'integrations' => array_map(fn($i) => ['id' => $i['id'], 'name' => $i['name'], 'app' => $i['app_key'], 'active' => $i['status'] === 'active', 'zernio' => $i['zernio'], 'account_name' => $i['account_name'], 'needed' => $i['needed'], 'shared' => $i['zernio'] && isset($used[$i['account']])], $ints)]);
    }

    $portalOff = $dated && ($in['portal'] ?? '') === 'off';
    $keepPosts = $in['posts'] === 'publish'; $close = $in['tasks'] === 'close'; $ids = fn($l) => array_column($l, 'id');
    $run = function (string $sql, array $list, array $pre = []) use ($pdo) { foreach (array_chunk($list, 300) as $c) $pdo->prepare(str_replace('(#)', '(' . implode(',', array_fill(0, count($c), '?')) . ')', $sql))->execute(array_merge($pre, $c)); };
    $log = $pdo->prepare("INSERT INTO activity_logs (id, action, category, details, status, performed_by) VALUES (UUID(), ?, 'clients', ?, 'success', ?)"); $by = (string)($s['email'] ?? 'admin');
    $touched = array_merge($close ? $open : [], $keepPosts ? [] : $sched);
    foreach (array_chunk($touched, 500) as $c) $log->execute(['Client Archive Record', json_encode(['client' => $cid, 'was' => array_map(fn($p) => [$p['id'], $p['stage'], $p['leader_review_status']], $c)]), $by]);
    if ($close && $open) {
        $run("UPDATE posts SET stage = 'approved', leader_review_status = NULL WHERE id IN (#)", $ids($open));
        $timers = []; foreach (array_chunk($ids($open), 300) as $c) $timers = array_merge($timers, $all("SELECT id, started_at, total_seconds FROM time_entries WHERE status = 'active' AND post_id IN (" . implode(',', array_fill(0, count($c), '?')) . ")", $c));
        foreach ($timers as $e) $pdo->prepare("UPDATE time_entries SET status = 'paused', paused_at = ?, total_seconds = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s'), (int)$e['total_seconds'] + max(0, time() - (int)strtotime(substr(str_replace('T', ' ', (string)$e['started_at']), 0, 19) . ' UTC')), $e['id']]);
    }
    if ($close && $repeat) $run("UPDATE recurring_tasks SET active = 0 WHERE id IN (#)", $ids($repeat));
    if (!$keepPosts && $sched) $run("UPDATE posts SET stage = 'on_hold' WHERE id IN (#) AND stage = 'scheduled'", $ids($sched));
    $stay = array_filter($ints, fn($i) => $keepPosts && $i['needed'] > 0 && $i['status'] === 'active'); $keepOn = array_map('strval', is_array($in['keep_on'] ?? null) ? $in['keep_on'] : []);
    $off = array_values(array_filter($ints, fn($i) => $i['status'] === 'active' && !in_array($i['id'], $ids($stay), true) && !in_array($i['id'], $keepOn, true)));
    if ($off) $run("UPDATE integrations SET status = 'inactive' WHERE id IN (#)", $ids($off));
    $pdo->prepare("UPDATE clients SET status = 'hidden' WHERE id = ?")->execute([$cid]);
    if ($dated) $pdo->prepare("UPDATE clients SET started_on = ?, archived_on = ? WHERE id = ?")->execute([$d1 ?: null, $d2, $cid]);
    if ($portalOff) $pdo->prepare("UPDATE clients SET portal_off = 1 WHERE id = ?")->execute([$cid]);
    $pdo->commit(); $saved = true;

    // Zernio last, once everything else is saved: a problem there never leaves the client half archived.
    $removed = []; $failed = []; $gone = [];
    if ($in['zernio'] === 'remove') foreach ($ints as $i) {
        if (!$i['zernio'] || in_array($i['id'], $ids($stay), true)) continue;
        if ($i['account'] !== '' && !isset($used[$i['account']]) && !isset($gone[$i['account']])) {
            [$code, $r] = zernio_request('DELETE', '/accounts/' . rawurlencode($i['account']));
            if (($code < 200 || $code >= 300) && $code !== 404) { $failed[] = ['name' => $i['name'], 'error' => is_string($r['error'] ?? null) ? $r['error'] : "Zernio answered $code"]; continue; }
            $gone[$i['account']] = 1;
        }
        $pdo->prepare("DELETE FROM integrations WHERE id = ? AND client_id = ?")->execute([$i['id'], $cid]); $removed[] = $i['id'];
    }
    $log->execute(['Client Hidden', $client['name'] . ' archived: ' . count($sched) . ' scheduled post(s) ' . ($keepPosts ? 'will still be published' : 'put On Hold') . ', ' . count($open) . ' open task(s) ' . ($close ? 'closed' : 'kept open')
        . ', ' . count($off) . ' connection(s) switched off' . ($portalOff ? ', portal access off' : '') . ($removed ? ', ' . count($removed) . ' Zernio connection(s) removed' : '') . ($failed ? ', ' . count($failed) . ' could not be removed from Zernio' : ''), $by]);
    caOut(200, ['ok' => true, 'dates' => $dated ? ['started_on' => $d1, 'archived_on' => $d2] + ($portalOff ? ['portal_off' => 1] : []) : null, 'held' => $keepPosts ? [] : $ids($sched), 'publishing' => $keepPosts ? count($sched) : 0, 'closed' => $close ? $ids($open) : [], 'off' => $ids($off), 'removed' => $removed, 'failed' => $failed]);
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[client-archive] ' . $e->getMessage()); caOut(500, ['error' => empty($saved) ? 'Could not archive. Nothing was changed.' : 'The client is archived, but the last step (Zernio) stopped. Refresh and check the connections.']); }
