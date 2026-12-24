<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
/**
 * Which tasks count as LATE for an account manager (commission-cron.php, rating-compare.php). Same rule as amLateKind() in app.jsx:
 *   - their own work past its due date: Brief, or a task in Content / Design still in their name;
 *   - work waiting for their review (Review / Design Review) for more than one working day (Timeline settings can change it) since it was sent to them.
 * Never late: routines (closed or missed), approved, waiting for the client, client requests, held, scheduled, published, rejected.
 */
function am_late_kind(array $p, DateTime $now, array $weekend, array $holidays, int $days = 1): ?string {
    if (!empty($p['is_routine'])) return null;
    $stage = (string)$p['stage'];
    if (in_array($stage, ['planning', 'content_creation', 'design'], true)) {
        $due = substr((string)($p['due_date'] ?? ''), 0, 10);
        return $due !== '' && $due < $now->format('Y-m-d') ? ($stage === 'planning' ? (!empty($p['is_plan_parent']) ? 'plan' : 'brief') : 'own') : null;
    }
    if (!in_array($stage, ['internal_review', 'design_review'], true)) return null;
    $sent = $stage === 'design_review' ? ($p['design_completed_at'] ?? null) : ($p['content_completed_at'] ?? null);
    if (!$sent) $sent = (json_decode((string)($p['coworker_since'] ?? ''), true) ?: [])['_sent'] ?? null;
    if (!$sent) return 'review_unknown';   // no record of when it was sent: not counted
    $limit = new DateTime(substr(str_replace('T', ' ', rtrim((string)$sent, 'Z')), 0, 19), new DateTimeZone('UTC')); $limit->setTimezone($now->getTimezone());
    $off = fn(DateTime $d) => in_array((int)$d->format('w'), $weekend, true) || in_array($d->format('Y-m-d'), $holidays, true);
    if ($off($limit)) { do { $limit->modify('+1 day'); } while ($off($limit)); $limit->setTime(0, 0); }   // sent on a day off: the clock starts on the next working day
    for ($i = 0; $i < max(1, $days); $i++) { do { $limit->modify('+1 day'); } while ($off($limit)); }   // that many working days later, same time
    return $now > $limit ? 'review' : null;
}
/** Counts per kind for one person: brief, plan, own, review (these count) and review_unknown (does not). */
function am_late_tasks(PDO $pdo, string $email): array {
    static $rules = null; if ($rules === null) { try { $rules = json_decode((string)$pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(), true) ?: []; } catch (Throwable $e) { $rules = []; } }
    $weekend = array_map('intval', (array)($rules['weekendDays'] ?? [5, 6])); $hol = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : (string)$h, (array)($rules['holidays'] ?? []));
    static $days = null; if ($days === null) { require_once __DIR__ . '/work-settings-lib.php'; $days = sf_timeline_rules($pdo)['review_days']; }   // Timeline settings
    $st = $pdo->prepare("SELECT stage, due_date, is_routine, is_plan_parent, design_completed_at, content_completed_at, coworker_since FROM posts WHERE assigned_to = :e AND stage IN ('planning','content_creation','design','internal_review','design_review')");
    $st->execute([':e' => $email]); $now = new DateTime('now', new DateTimeZone('Africa/Cairo')); $out = ['brief' => 0, 'plan' => 0, 'own' => 0, 'review' => 0, 'review_unknown' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) if ($k = am_late_kind($p, $now, $weekend, $hol, $days)) $out[$k]++;
    return $out;
}
function am_late_count(array $k): int { return $k['brief'] + $k['plan'] + $k['own'] + $k['review']; }
