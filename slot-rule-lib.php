<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // library
/**
 * HARD RULE: one lane per person, no task is ever saved on the time of another task of the same person.
 *
 * Every way of saving a task goes through here: api.php (the app and the Mac island), pro-lib.php (Pro on WhatsApp and MCP), recurring tasks and Trello.
 * The planned time of a task is [due_time - duration, due_time], the same as sfPlanned() in app.jsx. Only work that still takes time counts:
 * Brief / Content / Design, open steps, coworkers and open routines. Not: on hold, in review, waiting for the team leader, finished, or already over.
 * A change is refused only when it puts a task on a NEW time that is taken, so work that already overlapped before this rule can still be edited.
 */
require_once __DIR__ . '/work-settings-lib.php';
const SF_SLOT_KEYS = ['due_date', 'due_time', 'estimated_minutes', 'assigned_to', 'design_assigned_to', 'content_assigned_to', 'assigned_to_extra', 'coworker_since', 'task_steps', 'stage', 'leader_review_status', 'routine_status'];
const SF_SLOT_COLS = 'id, title, stage, due_date, due_time, estimated_minutes, assigned_to, design_assigned_to, content_assigned_to, assigned_to_extra, coworker_since, task_steps, leader_review_status, is_routine, routine_status, is_plan_parent, created_by_email';

function sf_slot_now(): DateTime { return new DateTime(getenv('SF_NOW') && PHP_SAPI === 'cli' ? getenv('SF_NOW') : 'now', new DateTimeZone('Africa/Cairo')); }
function sf_slot_json($v): array { $j = is_string($v) ? json_decode($v, true) : $v; return is_array($j) ? $j : []; }
function sf_slot_mins($t): ?int { return preg_match('/^(\d{1,2}):(\d{2})/', (string)$t, $m) ? (int)$m[1] * 60 + (int)$m[2] : null; }
function sf_slot_hm(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
function sf_slot_ampm(int $m): string { $h = intdiv($m, 60); return (($h % 12) ?: 12) . ':' . sprintf('%02d', $m % 60) . ($h >= 12 ? ' PM' : ' AM'); }
/** email (lower case) => ['role','name'] of the active team. */
function sf_slot_team(PDO $pdo): array {
    static $t = null; if ($t !== null) return $t; $t = [];
    foreach ($pdo->query("SELECT id, email, name, role, employment_type, work_days FROM team_members WHERE status <> 'inactive'")->fetchAll(PDO::FETCH_ASSOC) as $m) $t[strtolower((string)$m['email'])] = $m;
    return $t;
}
/** Minutes a task takes. No estimate saved: 15, so a guess never blocks anybody (the app checks with its own table first). */
function sf_slot_dur(array $p, int $none = 15): int {
    $fix = (int)(sf_slot_json($p['coworker_since'] ?? '')['_fix'] ?? 0); if ($fix > 0) return $fix;
    return (int)($p['estimated_minutes'] ?? 0) > 0 ? (int)$p['estimated_minutes'] : $none;
}
/** Planned times of a task: [['email','day','start','end'], …] */
function sf_slot_windows(PDO $pdo, array $p): array {
    static $owned = ['content_creator' => 'content_creation', 'graphic_designer' => 'design', 'senior_graphic_designer' => 'design', 'video_editor' => 'design', 'senior_video_editor' => 'design'];
    static $acct = ['account_manager', 'account_director', 'account_executive'];
    $day = substr((string)($p['due_date'] ?? ''), 0, 10); $due = sf_slot_mins($p['due_time'] ?? ''); $stage = (string)($p['stage'] ?? ''); $routine = !empty($p['is_routine']);
    if ($day === '' || !empty($p['is_plan_parent']) || ($p['leader_review_status'] ?? '') === 'pending') return [];
    if ($routine ? ($p['routine_status'] ?? 'open') !== 'open' : !in_array($stage, ['planning', 'content_creation', 'design'], true)) return [];
    $team = sf_slot_team($pdo); $H = sf_work_hours($pdo); $A = $H['day_start']; $B = $H['day_end']; $out = [];
    $fits = function (string $e, bool $main) use ($team, $owned, $acct, $stage, $routine) {   // is this work on that person's lane?
        $m = $team[strtolower($e)] ?? null; if (!$m) return false; if ($routine) return true;
        if (in_array($m['role'], $acct, true)) return $stage === 'planning';
        return !$main || !isset($owned[$m['role']]) || $owned[$m['role']] === $stage; };
    $steps = $routine ? [] : array_values(array_filter(sf_slot_json($p['task_steps'] ?? ''), fn($s) => is_array($s) && !empty($s['email'])));
    if ($steps) {
        foreach ($steps as $s) { $f = sf_slot_mins($s['from'] ?? ''); $t = sf_slot_mins($s['to'] ?? '');
            if (($s['status'] ?? '') !== 'submitted' && empty($s['fz']) && $f !== null && $t !== null && $t > $f && isset($team[strtolower($s['email'])])) $out[] = ['email' => strtolower($s['email']), 'day' => $day, 'start' => $f, 'end' => $t]; }
        return $out;
    }
    if ($due === null) return [];
    $d = sf_slot_dur($p); $st = max($A, min($due - $d, $B - $d)); $en = $st + $d;
    $cs = sf_slot_json($p['coworker_since'] ?? ''); $extra = $routine ? [] : array_filter(sf_slot_json($p['assigned_to_extra'] ?? ''), 'is_string');
    $owner = (string)($stage === 'design' && !$routine ? (($p['design_assigned_to'] ?? '') ?: ($p['assigned_to'] ?? '')) : ($stage === 'content_creation' && !$routine ? (($p['content_assigned_to'] ?? '') ?: ($p['assigned_to'] ?? '')) : ($p['assigned_to'] ?? '')));
    if ($owner !== '' && $fits($owner, true) && !($extra && !empty($cs['_done'][$owner]))) $out[] = ['email' => strtolower($owner), 'day' => $day, 'start' => $st, 'end' => $en];
    foreach ($extra as $e) {
        if (strcasecmp($e, $owner) === 0 || !$fits($e, false) || !empty($cs['_done'][$e])) continue; $s2 = $st;
        if (!empty($cs[$e]) && is_string($cs[$e])) { try { $j = new DateTime($cs[$e]); $j->setTimezone(new DateTimeZone('Africa/Cairo')); if ($j->format('Y-m-d') === $day) $s2 = max($st, (int)$j->format('H') * 60 + (int)$j->format('i')); } catch (Throwable $x) {} }
        if ($s2 < $en) $out[] = ['email' => strtolower($e), 'day' => $day, 'start' => $s2, 'end' => $en];
    }
    return $out;
}
/** Times already taken for one person on one day: [['start','end','title','id','am'], …], first one first. */
function sf_slot_busy(PDO $pdo, string $email, string $day, ?string $exceptId = null): array {
    $st = $pdo->prepare("SELECT " . SF_SLOT_COLS . " FROM posts WHERE LEFT(due_date,10) = ? AND (stage IN ('planning','content_creation','design') OR is_routine = 1)"); $st->execute([$day]); $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) { if ($exceptId !== null && (string)$p['id'] === $exceptId) continue;
        foreach (sf_slot_windows($pdo, $p) as $w) if ($w['email'] === strtolower($email)) $out[] = ['start' => $w['start'], 'end' => $w['end'], 'title' => (string)$p['title'], 'id' => (string)$p['id'], 'am' => (string)$p['created_by_email']]; }
    usort($out, fn($a, $b) => $a['start'] <=> $b['start']); return $out;
}
/** The first clash if $new were saved over $old (null for a new task), or null when the time is free. */
function sf_slot_clash(PDO $pdo, array $new, ?array $old): ?array {
    $now = sf_slot_now(); $today = $now->format('Y-m-d'); $nm = (int)$now->format('H') * 60 + (int)$now->format('i'); $had = $old ? sf_slot_windows($pdo, $old) : [];
    if (!empty($new['is_routine'])) return null;   // routines keep their fixed daily time
    foreach (sf_slot_windows($pdo, $new) as $w) {
        if ($w['day'] < $today || ($w['day'] === $today && $w['end'] <= $nm)) continue;   // already over: it shows as late, nothing is booked
        foreach ($had as $h) if ($h['email'] === $w['email'] && $h['day'] === $w['day'] && $h['start'] <= $w['start'] && $h['end'] >= $w['end']) continue 2;   // same time as before, or less
        $s = $w['day'] === $today ? max($w['start'], $nm) : $w['start'];
        foreach (sf_slot_busy($pdo, $w['email'], $w['day'], isset($new['id']) ? (string)$new['id'] : null) as $b) if ($b['start'] < $w['end'] && $b['end'] > $s) return $w + ['with' => $b, 'dur' => $w['end'] - $w['start']];
    }
    return null;
}
/** First free time for this person from a day on: ['date','time'] (time = when it is due) or null. $days = how many days to look. */
function sf_slot_next(PDO $pdo, string $email, string $day, int $dur, ?string $exceptId = null, int $days = 30): ?array {
    $H = sf_work_hours($pdo); $now = sf_slot_now(); $today = $now->format('Y-m-d'); $m = sf_slot_team($pdo)[strtolower($email)] ?? [];
    $r = []; try { $r = json_decode((string)$pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(), true) ?: []; } catch (Throwable $e) {}
    $we = array_map('intval', (array)($r['weekendDays'] ?? [5, 6])); $hol = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : (string)$h, (array)($r['holidays'] ?? []));
    $wd = ($m['employment_type'] ?? '') === 'part_time' ? array_map('intval', sf_slot_json($m['work_days'] ?? '')) : [];
    $lv = []; try { $q = $pdo->prepare("SELECT start_date, COALESCE(end_date, start_date) e FROM leave_requests WHERE status = 'approved' AND type NOT IN ('wfh','personal_leave') AND (team_member_id = ? OR is_company_wide = 1)"); $q->execute([$m['id'] ?? '']); $lv = $q->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    for ($d = new DateTime(max($day, $today)), $i = 0; $i < $days; $i++, $d->modify('+1 day')) {
        $k = $d->format('Y-m-d'); $w = (int)$d->format('w');
        if ($days > 1 && (in_array($w, $we, true) || in_array($k, $hol, true) || ($wd && !in_array($w, $wd, true)))) continue;
        foreach ($lv as $l) if (substr((string)$l['start_date'], 0, 10) <= $k && substr((string)$l['e'], 0, 10) >= $k) continue 2;
        $t = $H['day_start']; if ($k === $today) $t = max($t, (int)ceil(((int)$now->format('H') * 60 + (int)$now->format('i')) / 15) * 15);
        foreach (sf_slot_busy($pdo, $email, $k, $exceptId) as $b) { if ($b['end'] <= $t) continue; if ($t + $dur <= $b['start']) break; $t = $b['end']; }
        if ($t + $dur <= $H['day_end']) return ['date' => $k, 'time' => sf_slot_hm($t + $dur)];
    }
    return null;
}
/** Plain words for the person who tried to save it. */
function sf_slot_message(PDO $pdo, array $c, ?string $id = null): string {
    $who = sf_slot_team($pdo)[$c['email']]['name'] ?? $c['email']; $f = sf_slot_next($pdo, $c['email'], $c['day'], $c['dur'], $id); $dl = fn($d) => (new DateTime($d))->format('D, M j');
    return "{$who} already has \"{$c['with']['title']}\" on " . $dl($c['day']) . ', ' . sf_slot_ampm($c['with']['start']) . '–' . sf_slot_ampm($c['with']['end']) . '. Two tasks can\'t share the same time.'
        . ($f ? " First free time: due " . $dl($f['date']) . ', ' . sf_slot_ampm(sf_slot_mins($f['time'])) . '.' : '');
}
/** For jobs that must not lose a task (new tasks, recurring, Trello): the same row, moved to the next free time when its time is taken. */
function sf_slot_place(PDO $pdo, array $new, ?array $old = null): array {
    $c = sf_slot_clash($pdo, $new, $old); if (!$c) return $new;
    $f = sf_slot_next($pdo, $c['email'], $c['day'], $c['dur'], isset($new['id']) ? (string)$new['id'] : null); if (!$f) return $new;
    $new['due_date'] = $f['date']; $new['due_time'] = $f['time']; return $new;
}
/** Two people saving at the same second: one at a time. */
function sf_slot_lock(PDO $pdo, bool $on): void { try { $pdo->query($on ? "SELECT GET_LOCK('sf_slot', 5)" : "SELECT RELEASE_LOCK('sf_slot')")->fetchColumn(); } catch (Throwable $e) {} }
