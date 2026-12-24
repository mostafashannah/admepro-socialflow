<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
// Admin-editable settings (Settings → Working hours, Sales & Leads), stored in app_settings.feature_flags.
// Every reader falls back to the old fixed values, so nothing changes until the admin saves new ones.
function sf_ff(PDO $pdo): array {
    static $ff = null; if ($ff !== null) return $ff;
    try { $ff = json_decode((string)$pdo->query("SELECT feature_flags FROM app_settings ORDER BY created_at DESC LIMIT 1")->fetchColumn(), true) ?: []; } catch (Throwable $e) { $ff = []; }
    return $ff;
}
/** Minutes since midnight. office = the paid office day (task speed, auto timers); day = the timeline window (manual timers stop at day_end). */
function sf_work_hours(PDO $pdo): array {
    $w = (array)(sf_ff($pdo)['work_hours'] ?? []);
    $m = fn($v, $d) => preg_match('/^(\d{1,2}):(\d{2})$/', (string)$v, $x) ? (int)$x[1] * 60 + (int)$x[2] : $d;
    return ['office_start' => $m($w['office_start'] ?? '', 10 * 60), 'office_end' => $m($w['office_end'] ?? '', 19 * 60),
            'day_start' => $m($w['day_start'] ?? '', 11 * 60), 'day_end' => $m($w['day_end'] ?? '', 23 * 60)];
}
/** Timeline settings (the button on the timeline page). Same keys and defaults as SF_TL_DEFAULT in app.jsx; only what the server jobs need. */
function sf_timeline_rules(PDO $pdo): array {
    $c = (array)(sf_ff($pdo)['timeline_rules'] ?? []);
    $i = fn($k, $d, $lo, $hi) => isset($c[$k]) && is_numeric($c[$k]) ? max($lo, min($hi, (int)$c[$k])) : $d;
    return ['auto_timer' => ($c['auto_timer'] ?? true) !== false, 'remind_lead' => $i('remind_lead', 60, 5, 1440), 'remind_am' => $i('remind_am', 120, 5, 1440), 'review_days' => $i('review_days', 1, 1, 10)];
}
function sf_leads_cfg(PDO $pdo): array {
    $c = (array)(sf_ff($pdo)['leads_cfg'] ?? []);
    $i = fn($k, $d, $lo, $hi) => isset($c[$k]) && is_numeric($c[$k]) ? max($lo, min($hi, (int)$c[$k])) : $d;
    return ['tries' => $i('tries', 3, 1, 10), 'nurture_on' => ($c['nurture_on'] ?? true) !== false,
            'wa1_day' => $i('wa1_day', 7, 1, 60), 'email_day' => $i('email_day', 14, 2, 90), 'wa2_day' => $i('wa2_day', 30, 3, 120), 'dead_after' => $i('dead_after', 7, 1, 60),
            'hour_from' => $i('hour_from', 11, 0, 23), 'hour_to' => $i('hour_to', 19, 1, 24), 'daily_cap' => $i('daily_cap', 20, 1, 500)];
}
