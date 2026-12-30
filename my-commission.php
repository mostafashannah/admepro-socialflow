<?php
/** my-commission.php — the signed-in person's own management and sales commission: totals only. Client names, payments and percentages are never sent. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/commission-lib.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
$s = authResolve()['session'] ?? null;
if (!$s || ($s['user_type'] ?? '') !== 'team') { http_response_code(401); echo json_encode(['error' => 'Sign in first']); exit; }
try {
    $pdo = authPdo(); $q = $pdo->prepare("SELECT id, email FROM team_members WHERE id = ?"); $q->execute([(string)$s['user_id']]); $m = $q->fetch(PDO::FETCH_ASSOC);
    $now = new DateTime('now', new DateTimeZone('Africa/Cairo'));
    echo json_encode(['commission' => $m ? commission_my_totals($pdo, $m, $now) : null, 'sales' => $m ? commission_my_sales($pdo, $m, $now) : null]);
} catch (Throwable $e) { error_log('[my-commission] ' . $e->getMessage()); http_response_code(500); echo json_encode(['error' => 'Could not load']); }
