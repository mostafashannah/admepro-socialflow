<?php
// ================================================================
// SocialFlow attendance rules (system check-in / check-out). One place for every charge:
//   late check-in · leaving early · extra time · WFH beyond the monthly quota · rejected WFH check-in.
// Order of payment: Personal Leave (current month) → Vacation credit → Salary.
// On probation (start date + probation months, extensions included) there is no Vacation credit:
// Personal Leave → Salary (probation salary).
// Vacation hours convert at 8 h = 1 day. Salary rate = monthly salary / 30 per day.
// ================================================================

const AR_RULES_FROM = '2026-12-21';   // first full day the check-in rules charged late / early / absent (they were switched on during 20 December)

const AR_WEEKEND_FROM = '2026-12-25';   // from this day all hours worked on a day off (weekend or official holiday) are extra time, once the manager approves them

function ar_member(PDO $pdo, string $id): array {
    $q = $pdo->prepare("SELECT * FROM team_members WHERE id = ?"); $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

// Probation end (YYYY-MM-DD) or null.
function ar_probation_end(array $m): ?string {
    $start = $m['start_date'] ?? null; $months = (int)($m['probation_months'] ?? 0);
    if (!$start || $months <= 0) return null;
    $end = date('Y-m-d', strtotime(substr($start, 0, 10) . " +{$months} months"));
    // "End Probation" career event ends it earlier.
    global $pdo;
    if ($pdo instanceof PDO && !empty($m['id'])) { try {
        $q = $pdo->prepare("SELECT MIN(effective_date) FROM team_member_events WHERE team_member_id = ? AND event_type = 'end_probation' AND effective_date IS NOT NULL AND effective_date <> ''");
        $q->execute([$m['id']]); $ep = $q->fetchColumn(); if ($ep && substr($ep, 0, 10) < $end) $end = substr($ep, 0, 10);
    } catch (Throwable $e) {} }
    return $end;
}
function ar_on_probation(array $m, string $date): bool { $e = ar_probation_end($m); return $e !== null && $date < $e; }

function ar_ensure_tables(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    // The app's database user can't create tables; the table is created once by an admin (see setup SQL). Never fail here.
    try { $pdo->query("SELECT 1 FROM sf_salary_deductions LIMIT 1"); return; } catch (Throwable $e) {}
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS sf_salary_deductions (
        id CHAR(36) PRIMARY KEY, team_member_id CHAR(36) NOT NULL, work_date DATE NOT NULL, hours DECIMAL(8,2) NOT NULL,
        amount DECIMAL(12,2) NOT NULL, reason VARCHAR(80) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY (team_member_id, work_date))"); } catch (Throwable $e) { error_log('sf_salary_deductions missing: ' . $e->getMessage()); }
}

function ar_log(PDO $pdo, array $m, string $type, float $amount, string $reason, string $date): void {
    try {
        $pdo->prepare("INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason) VALUES (UUID(), ?, ?, ?, ?, ?, ?)")
            ->execute([$m['id'], $type, $amount, substr($date, 0, 7), $date, $reason]);
    } catch (Throwable $e) { error_log('[leave-record] ' . $type . '/' . $reason . ': ' . $e->getMessage()); }
}

function ar_hm(float $hours): string { $min = max(0, (int)round($hours * 60)); $h = intdiv($min, 60); $mm = $min % 60;
    if ($h === 0) return $mm . 'm'; return $h . 'h' . ($mm ? sprintf(' %02dm', $mm) : ''); }

// ── Vacation credit runs by calendar year (1 January – 31 December) ──
// On 1 January everyone's used days go back to 0 (monthly-leave-reset-cron.php). The closing number of the old year is kept as a
// 'vacation_year_close' event: December's payroll and late December charges (the sheet is uploaded in January) still belong to it.
function ar_vac_close(PDO $pdo, string $mid, string $year): ?array {
    $q = $pdo->prepare("SELECT id, amount FROM leave_credit_events WHERE team_member_id = ? AND credit_type = 'vacation_year_close' AND month_key = ? LIMIT 1"); $q->execute([$mid, $year . '-12']);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
/** Used vacation days of the year $date is in. */
function ar_vac_used(PDO $pdo, array $m, string $date): float {
    $c = substr($date, 0, 4) < date('Y') ? ar_vac_close($pdo, (string)$m['id'], substr($date, 0, 4)) : null;
    return $c ? (float)$c['amount'] : (float)($m['vacation_days_used'] ?? 0);
}
/** Adds (or with a minus gives back) used vacation days, in the year the day belongs to. */
function ar_vac_add(PDO $pdo, string $mid, float $days, string $date): void {
    $c = substr($date, 0, 4) < date('Y') ? ar_vac_close($pdo, $mid, substr($date, 0, 4)) : null;
    if ($c) $pdo->prepare("UPDATE leave_credit_events SET amount = amount + ? WHERE id = ?")->execute([$days, $c['id']]);
    else $pdo->prepare("UPDATE team_members SET vacation_days_used = COALESCE(vacation_days_used,0) + ? WHERE id = ?")->execute([$days, $mid]);
}
/** The vacation-year settings (app_settings.attendance_rules.vacation_year), or null while the rule is not switched on (vacation-year-rule.php). */
function ar_vac_cfg(PDO $pdo): ?array {
    static $cfg = false; if ($cfg !== false) return $cfg;
    try { $r = json_decode((string)$pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(), true); } catch (Throwable $e) { return null; }
    return $cfg = (is_array($r['vacation_year'] ?? null) ? $r['vacation_year'] : null);
}
/** Yearly number for someone who joined on $joined: in the joining year only 1/12 per month from the joining month to December. */
function ar_vac_share(float $yearly, string $joined, string $year): float {
    if (!preg_match('/^(\d{4})-(\d{2})/', $joined, $x) || $x[1] !== $year) return $yearly;
    return round($yearly / 12 * (13 - (int)$x[2]), 2);
}
/** Vacation days a person has in the year $date is in. $m needs id, vacation_days_total, start_date (created_at when it is empty). The app shows the same number (sfVacationYear). */
function ar_vac_total(PDO $pdo, array $m, string $date): float {
    $yearly = (float)($m['vacation_days_total'] ?? 30); $cfg = ar_vac_cfg($pdo); $y = substr($date, 0, 4);
    if ($y < date('Y') && isset($cfg['was'][$y][(string)$m['id']])) $yearly = (float)$cfg['was'][$y][(string)$m['id']];   // the number changed at the renewal: an earlier year keeps its own
    if (!$cfg || in_array((string)$m['id'], (array)($cfg['full'] ?? []), true)) return $yearly;
    return ar_vac_share($yearly, (string)(($m['start_date'] ?? '') ?: ($m['created_at'] ?? '')), substr($date, 0, 4));
}
/** Days used over the total that payroll deducts. Days taken before the rule was switched on ('grace') are never deducted. */
function ar_vac_over(PDO $pdo, array $m, string $date): float {
    $cfg = ar_vac_cfg($pdo); $grace = (float)($cfg['grace'][substr($date, 0, 4)][(string)$m['id']] ?? 0);
    return max(0, round(ar_vac_used($pdo, $m, $date) - ar_vac_total($pdo, $m, $date) - $grace, 4));
}
/** Starts the new vacation year for everybody still working here. Safe to run again: each person is renewed once a year. Returns how many were renewed. */
function ar_vac_renew(PDO $pdo, int $newYear): int {
    $jan1 = $newYear . '-01-01'; $n = 0; $next = (array)(ar_vac_cfg($pdo)['yearly'][(string)$newYear] ?? []); $was = [];   // new yearly numbers set in advance (vacation-next-year.php)
    foreach ($pdo->query("SELECT id, vacation_days_used, vacation_days_total, COALESCE(start_date, DATE(created_at)) AS st FROM team_members WHERE status IS NULL OR status <> 'inactive'")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if (($m['st'] ?? '') >= $jan1 || ar_vac_close($pdo, (string)$m['id'], (string)($newYear - 1))) continue;
        // Vacation already approved for the new year was counted when it was approved: it moves to the new year.
        $ahead = 0.0; $q = $pdo->prepare("SELECT start_date, COALESCE(end_date, start_date) AS e FROM leave_requests WHERE team_member_id = ? AND type = 'vacation' AND status = 'approved' AND COALESCE(end_date, start_date) >= ?"); $q->execute([$m['id'], $jan1]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $ahead += (int)round((strtotime(substr($r['e'], 0, 10)) - strtotime(max($jan1, substr($r['start_date'], 0, 10)))) / 86400) + 1;
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason) VALUES (UUID(), ?, 'vacation_year_close', ?, ?, ?, 'year_renewal')")
                ->execute([$m['id'], (float)$m['vacation_days_used'] - $ahead, ($newYear - 1) . '-12', ($newYear - 1) . '-12-31']);
            $pdo->prepare("UPDATE team_members SET vacation_days_used = ? WHERE id = ?")->execute([$ahead, $m['id']]);
            if (isset($next[$m['id']])) $pdo->prepare("UPDATE team_members SET vacation_days_total = ? WHERE id = ?")->execute([(float)$next[$m['id']], $m['id']]);
            $pdo->commit(); $n++; if (isset($next[$m['id']])) $was[(string)$m['id']] = (float)$m['vacation_days_total'];
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[vacation-year] ' . $m['id'] . ': ' . $e->getMessage()); }
    }
    if ($was) { $row = $pdo->query("SELECT id, attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC); $rules = json_decode((string)$row['attendance_rules'], true) ?: []; $o = (string)($newYear - 1);
        $rules['vacation_year']['was'][$o] = $was + (array)($rules['vacation_year']['was'][$o] ?? []); $pdo->prepare("UPDATE app_settings SET attendance_rules = ? WHERE id = ?")->execute([json_encode($rules, JSON_UNESCAPED_UNICODE), $row['id']]); }
    return $n;
}

// Balances for the popup.
function ar_balances(PDO $pdo, array $m): array {
    $m = ar_member($pdo, $m['id']);
    return [
        'pl_left'  => max(0, (float)($m['personal_leave_hours_total'] ?? 4) - (float)($m['personal_leave_hours_used'] ?? 0)),
        'vac_left' => round(ar_vac_total($pdo, $m, date('Y-m-d')) - (float)($m['vacation_days_used'] ?? 0), 2),
        'wfh_left' => max(0, (float)($m['wfh_days_total'] ?? 2) - (float)($m['wfh_days_used'] ?? 0)),
    ];
}

// Charge one penalty. $plHours: Personal Leave hours if enough is left (null = this penalty never uses PL);
// $vacHours: hours charged when PL can't cover it. Returns ['from'=>pl|vacation|salary, 'hours'=>..., 'amount'=>EGP, 'text'=>...].
function ar_charge(PDO $pdo, array $m, ?float $plHours, float $vacHours, string $reason, string $date): array {
    ar_ensure_tables($pdo);
    $m = ar_member($pdo, $m['id']);
    $curMonth = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m');
    if ($plHours !== null && $plHours > 0 && substr($date, 0, 7) === $curMonth) {
        $plLeft = max(0, (float)($m['personal_leave_hours_total'] ?? 4) - (float)($m['personal_leave_hours_used'] ?? 0));
        if ($plLeft >= $plHours) {
            $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) + ? WHERE id = ?")->execute([$plHours, $m['id']]);
            ar_log($pdo, $m, 'personal_leave_hours', $plHours, $reason, $date);
            return ['from' => 'pl', 'hours' => $plHours, 'amount' => 0, 'text' => ar_hm($plHours) . ' deducted from your Personal Leave (' . ar_hm($plLeft - $plHours) . ' left this month)'];
        }
    }
    $probation = ar_on_probation($m, $date);
    if (!$probation) {
        $vacLeft = ar_vac_total($pdo, $m, $date) - ar_vac_used($pdo, $m, $date);
        $vacLeftH = max(0, $vacLeft * 8);
        $fromVac = min($vacHours, $vacLeftH);
        if ($fromVac > 0) {
            ar_vac_add($pdo, $m['id'], $fromVac / 8, $date);
            ar_log($pdo, $m, 'vacation_days', $fromVac / 8, $reason, $date);
        }
        $rest = $vacHours - $fromVac;
        if ($rest <= 0.0001) return ['from' => 'vacation', 'hours' => $vacHours, 'amount' => 0, 'text' => ar_hm($vacHours) . ' deducted from your Vacation credit (' . round(($vacLeftH - $vacHours) / 8, 2) . ' days left)'];
        $amt = ar_salary_charge($pdo, $m, $rest, $reason, $date, false);
        return ['from' => 'salary', 'hours' => $vacHours, 'amount' => $amt, 'text' => ($fromVac > 0 ? ar_hm($fromVac) . ' from your Vacation credit and ' : '') . ar_hm($rest) . ' deducted from your salary (EGP ' . number_format($amt) . ')'];
    }
    $amt = ar_salary_charge($pdo, $m, $vacHours, $reason, $date, true);
    return ['from' => 'salary', 'hours' => $vacHours, 'amount' => $amt, 'text' => ar_hm($vacHours) . ' deducted from your salary (EGP ' . number_format($amt) . ') — no Vacation credit during probation'];
}

function ar_salary_charge(PDO $pdo, array $m, float $hours, string $reason, string $date, bool $probation): float {
    $monthly = $probation && (float)($m['probation_salary'] ?? 0) > 0 ? (float)$m['probation_salary'] : (float)($m['salary'] ?? 0);
    $amt = round($hours / 8 * $monthly / 30, 2);
    $pdo->prepare("INSERT INTO sf_salary_deductions (id, team_member_id, work_date, hours, amount, reason) VALUES (UUID(), ?, ?, ?, ?, ?)")->execute([$m['id'], $date, $hours, $amt, $reason]);
    ar_log($pdo, $m, 'salary_hours', $hours, $reason, $date);
    return $amt;
}

// Extra time → added to Vacation credit (8 h = 1 day).
function ar_credit_extra(PDO $pdo, array $m, float $hours, string $date): array {
    ar_vac_add($pdo, $m['id'], -$hours / 8, $date);
    ar_log($pdo, $m, 'vacation_days', -$hours / 8, 'extra_time', $date);
    $b = ar_balances($pdo, $m);
    return ['hours' => $hours, 'text' => ar_hm($hours) . ' extra added to your Vacation credit (+' . round($hours / 8, 2) . ' day). New balance: ' . $b['vac_left'] . ' days'];
}

/** Freelancers and people marked exempt are outside the attendance rules (the sheet import and payroll skip them too). */
function ar_exempt(PDO $pdo, array $m): bool {
    $x = array_key_exists('attendance_policy_exempt', $m) ? $m : ar_member($pdo, (string)$m['id']);
    return ($x['employment_type'] ?? '') === 'freelance' || !empty($x['attendance_policy_exempt']);
}
/** Weekend or holiday from Settings (0 = Sunday … 6 = Saturday). Nobody is charged for leaving early on a day off. */
function ar_day_off(string $date, array $rules): bool {
    $wk = array_map(fn($d) => (int)$d % 7, (array)($rules['weekendDays'] ?? [5, 6]));
    $hol = array_map(fn($h) => is_array($h) ? ($h['date'] ?? '') : $h, (array)($rules['holidays'] ?? []));
    return in_array((int)date('w', strtotime($date)), $wk, true) || in_array($date, $hol, true);
}
/** A day off from Settings: Friday / Saturday or an official holiday. */
function ar_weekend(string $date, array $rules): bool { return $date >= AR_WEEKEND_FROM && ar_day_off($date, $rules); }
/**
 * Work on a day off waits for the manager: saved beside the attendance appeals (kind 'weekend') and decided in attendance-appeal.php.
 * Nothing is added or deducted before that. Already approved for this day (its times were corrected later): added right away.
 */
function ar_weekend_request(PDO $pdo, array $m, string $date, string $in, string $out, int $worked): array {
    $m = ar_member($pdo, (string)$m['id']); $in = substr($in, 0, 5); $out = substr($out, 0, 5); $day = date('l', strtotime($date)); $h = ar_hm($worked / 60);
    $q = $pdo->prepare("SELECT id, status FROM sf_attendance_appeals WHERE team_member_id = ? AND work_date = ? AND kind = 'weekend' ORDER BY created_at DESC LIMIT 1"); $q->execute([$m['id'], $date]); $r = $q->fetch(PDO::FETCH_ASSOC);
    if ($r && $r['status'] === 'approved') { $c = ar_credit_extra($pdo, $m, $worked / 60, $date); return ['message' => "You worked $h on $day: " . $c['text'] . '.'] + $c; }
    if ($r && $r['status'] === 'rejected') return ['message' => "You worked $h on $day. Your manager did not approve the work of this day off, so nothing is added."];
    if ($r) $pdo->prepare("UPDATE sf_attendance_appeals SET check_in = ?, check_out = ? WHERE id = ?")->execute([$in, $out, $r['id']]);
    else {
        $q = $pdo->prepare("SELECT id FROM attendance_records WHERE team_member_id = ? AND work_date = ? LIMIT 1"); $q->execute([$m['id'], $date]);
        $pdo->prepare("INSERT INTO sf_attendance_appeals (id, record_id, team_member_id, member_name, work_date, kind, check_in, check_out, old_values, reason, status, created_at) VALUES (UUID(), ?, ?, ?, ?, 'weekend', ?, ?, '{}', ?, 'pending', ?)")
            ->execute([(string)$q->fetchColumn(), $m['id'], $m['name'], $date, $in, $out, "Worked on $day $in - $out ($h)", (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s')]);
        $mgr = null; if (!empty($m['manager_id'])) { $mq = $pdo->prepare("SELECT email FROM team_members WHERE id = ? AND (status IS NULL OR status <> 'inactive')"); $mq->execute([$m['manager_id']]); $mgr = $mq->fetchColumn() ?: null; }
        foreach ($mgr ? [$mgr] : $pdo->query("SELECT email FROM team_members WHERE role = 'admin' AND (status IS NULL OR status <> 'inactive')")->fetchAll(PDO::FETCH_COLUMN) as $e) { try {
            $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, ?, ?, 'info', 0, 'page', 'dashboard')")->execute([$e, 'Work on a day off: approval needed', "{$m['name']} worked on $day $date, $in - $out ($h). Approve it on your dashboard to add it as extra time."]); } catch (Throwable $x) {} }
    }
    return ['message' => "You worked $h on $day. It is waiting for your manager's approval, then it is added as extra time."];
}
/** Extra minutes of a day: everything on a day off (Friday, Saturday, official holiday), otherwise what is over 8 hours, counted from 15 minutes. */
function ar_extra_minutes(string $date, int $worked, array $rules): int {
    if (ar_weekend($date, $rules)) return max(0, $worked);
    return $worked - 480 >= 15 ? $worked - 480 : 0;
}
/** Start time of the day: an approved Personal Leave that covers the morning moves it to the end of that leave (those hours were already deducted). null = the leave has no times, so the day can't be late. */
function ar_start_after_leave(PDO $pdo, string $mid, string $date, string $start): ?string {
    $q = $pdo->prepare("SELECT start_time, end_time FROM leave_requests WHERE team_member_id = ? AND type = 'personal_leave' AND status = 'approved' AND start_date = ? ORDER BY start_time"); $q->execute([$mid, $date]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
        if (empty($l['start_time']) || empty($l['end_time'])) return null;
        if (substr($l['start_time'], 0, 5) <= $start && substr($l['end_time'], 0, 5) > $start) $start = substr($l['end_time'], 0, 5);
    }
    return $start;
}
// Late check-in. $start = 'HH:MM' (e.g. 11:00). Returns null when on time.
function ar_late(PDO $pdo, array $m, string $checkIn, string $date, string $start = '11:00'): ?array {
    if (ar_exempt($pdo, $m)) return null;
    $start = ar_start_after_leave($pdo, (string)$m['id'], $date, $start); if ($start === null) return null;
    $toMin = fn($t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2);
    $late = $toMin($checkIn) - $toMin($start);
    if ($late <= 0) return null;
    if ($late <= 60)      { $pl = 1; $vac = 2; }
    elseif ($late <= 120) { $pl = 2; $vac = 4; }
    else { $extra = ($late - 120) / 60; $pl = 2 + $extra; $vac = 4 + $extra; }
    $r = ar_charge($pdo, $m, $pl, $vac, 'late_arrival', $date);
    $r['late_by'] = $late;
    $r['message'] = "You're late ({$checkIn}). " . $r['text'] . '.';
    return $r;
}

// Check-out: leaving early (< 8 h) or extra time (>= 9 h). $auto = automatic check-out.
function ar_checkout(PDO $pdo, array $m, string $checkIn, string $checkOut, string $date, array $rules = []): ?array {
    $toMin = fn($t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2);
    $worked = $toMin($checkOut) - $toMin($checkIn);
    if ($worked <= 0 || ar_exempt($pdo, $m)) return null;
    $extra = ar_extra_minutes($date, $worked, $rules);
    $short = 480 - $worked;
    if ($short > 0 && !$extra) {
        if (ar_day_off($date, $rules)) return null;
        // approved Personal Leave that day → already charged when it was approved
        $q = $pdo->prepare("SELECT COUNT(*) FROM leave_requests WHERE team_member_id = ? AND type = 'personal_leave' AND status = 'approved' AND start_date = ?");
        $q->execute([$m['id'], $date]);
        if ((int)$q->fetchColumn() > 0) return ['message' => 'You worked ' . ar_hm($worked / 60) . ' today — covered by your approved Personal Leave.'];
        if ($short > 240) {   // more than 4 hours short → absent
            $days = (float)($rules['absentDeductDays'] ?? 2);
            $r = ar_charge($pdo, $m, null, $days * 8, 'absent_left_early', $date);
            return ['message' => 'You worked only ' . ar_hm($worked / 60) . ' — counted as absent. ' . $r['text'] . '.'] + $r;
        }
        $pl = $short <= 120 ? 2 : 4;
        $vac = max(1.0, 2 * $short / 60);
        $r = ar_charge($pdo, $m, $pl, $vac, 'left_early', $date);
        return ['message' => 'You are checking out ' . ar_hm($short / 60) . ' early. ' . $r['text'] . '.'] + $r;
    }
    if ($extra > 0 && ar_weekend($date, $rules)) return ar_weekend_request($pdo, $m, $date, $checkIn, $checkOut, $worked);
    if ($extra > 0) {
        $r = ar_credit_extra($pdo, $m, $extra / 60, $date);
        return ['message' => 'You worked ' . ar_hm($worked / 60) . ' today: ' . $r['text'] . '.'] + $r;
    }
    return null;
}

/**
 * Approves or rejects a leave / WFH request with the same accounting as the website, and writes the record of it. Used by Pro on WhatsApp.
 * Returns false when somebody else already decided it (nothing is charged twice).
 */
function ar_decide_request(PDO $pdo, array $req, bool $approve, ?string $note): bool {
    $u = $pdo->prepare("UPDATE leave_requests SET status = ?, decision_note = ?, decided_at = ? WHERE id = ? AND status = 'pending'"); $u->execute([$approve ? 'approved' : 'rejected', $note, gmdate('Y-m-d H:i:s'), $req['id']]);
    if (!$u->rowCount()) return false;
    $m = ar_member($pdo, (string)$req['team_member_id']); $d = substr((string)$req['start_date'], 0, 10); $to = substr((string)($req['end_date'] ?: $req['start_date']), 0, 10); if (!$m) return true;
    if (!$approve) { if ($req['type'] === 'wfh' && ($req['source'] ?? '') === 'checkin') { ar_charge($pdo, $m, null, 8, 'wfh_checkin_rejected', $d);
            $pdo->prepare("UPDATE attendance_records SET status = 'leave', note = CONCAT(COALESCE(note,''), ' · WFH rejected — counted as a vacation day') WHERE team_member_id = ? AND work_date = ?")->execute([$m['id'], $d]); }
        return true; }
    if ($req['type'] === 'personal_leave') {
        $h = (float)$req['hours']; $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) + ? WHERE id = ?")->execute([$h, $m['id']]);
        ar_log($pdo, $m, 'personal_leave_hours', $h, 'leave_request_approved', $d); return true;
    }
    $days = (float)($req['days'] ?: 1); $over = 0;
    if ($req['type'] === 'vacation') { ar_vac_add($pdo, (string)$m['id'], $days, $d); ar_log($pdo, $m, 'vacation_days', $days, 'leave_request_approved', $d); }
    else {
        $over = max(0, $days - max(0, (float)($m['wfh_days_total'] ?? 2) - (float)($m['wfh_days_used'] ?? 0))); $in = $days - $over;
        if ($in > 0) { $pdo->prepare("UPDATE team_members SET wfh_days_used = COALESCE(wfh_days_used,0) + ? WHERE id = ?")->execute([$in, $m['id']]); ar_log($pdo, $m, 'wfh_days', $in, 'leave_request_approved', $d); }
        for ($i = 0; $i < (int)ceil($over); $i++) ar_charge($pdo, $m, 4, 4, 'wfh_over_quota', $d);   // over the monthly limit: half a day each
    }
    // Days already charged as an absence with no request: that charge is given back.
    $q = $pdo->prepare("SELECT id, work_date FROM attendance_records WHERE team_member_id = ? AND status = 'absent' AND absence_deducted = 1 AND work_date BETWEEN ? AND ?"); $q->execute([$m['id'], $d, $to]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) { $w = substr((string)$a['work_date'], 0, 10);
        $pdo->prepare("UPDATE attendance_records SET absence_deducted = 0 WHERE id = ?")->execute([$a['id']]); ar_vac_add($pdo, (string)$m['id'], -2, $w); ar_log($pdo, $m, 'vacation_days', -2, 'stale_absence_refund', $w); }
    return true;
}

// Monthly salary deductions recorded by these rules (for payroll).
function ar_salary_deductions_for_month(PDO $pdo, string $memberId, string $monthKey): float {
    try { ar_ensure_tables($pdo);
        $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM sf_salary_deductions WHERE team_member_id = ? AND DATE_FORMAT(work_date,'%Y-%m') = ?");
        $q->execute([$memberId, $monthKey]); return (float)$q->fetchColumn();
    } catch (Throwable $e) { return 0.0; }
}
