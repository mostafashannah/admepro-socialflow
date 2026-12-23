<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only
// Copies the official holidays of one year to the next (Settings → Attendance Rules → National Holidays).
// Fixed holidays keep their day and month. Islamic holidays move about 11 days earlier each year: they get the estimated date of the new year,
// and the government confirms the exact day shortly before each one.
const HL_ISLAMIC = [   // name starts with => [Hijri month, day], first match wins
    'Eid al-Fitr Holiday' => [10, 2], 'Eid al-Fitr' => [10, 1], 'Eid al-Adha Holiday' => [12, 11], 'Eid al-Adha' => [12, 10], 'Islamic New Year' => [1, 1], "Prophet's Birthday" => [3, 12]];
const HL_KNOWN = ['2027' => ['10-1' => '2027-03-09', '10-2' => '2027-03-10', '12-10' => '2027-05-16', '12-11' => '2027-05-17', '1-1' => '2027-06-06', '3-12' => '2027-08-14']];
const HL_FIXED = ['01-07', '01-25', '04-25', '05-01', '06-30', '07-23', '10-06'];

/** Estimated date of a Hijri day in a Gregorian year (tabular calendar, can be a day off). */
function hl_islamic(int $year, int $hm, int $hd): ?string {
    if (isset(HL_KNOWN[(string)$year]["$hm-$hd"])) return HL_KNOWN[(string)$year]["$hm-$hd"];
    for ($hy = (int)floor(($year - 622) * 33 / 32) - 1, $e = $hy + 4; $hy <= $e; $hy++) {
        $jd = $hd + (int)ceil(29.5 * ($hm - 1)) + ($hy - 1) * 354 + intdiv(3 + 11 * $hy, 30) + 1948438;
        $d = gmdate('Y-m-d', ($jd - 2440587) * 86400); if ((int)substr($d, 0, 4) === $year) return $d;
    }
    return null;
}
/** Returns [added => [[date, name]], skipped => names not copied]. $save = false only shows it. */
function hl_add_year(PDO $pdo, int $year, bool $save): array {
    $row = $pdo->query("SELECT id, attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC); $rules = json_decode((string)($row['attendance_rules'] ?? ''), true) ?: [];
    $list = array_values(array_filter((array)($rules['holidays'] ?? []), fn($h) => is_array($h) && !empty($h['date']))); $have = array_column($list, 'date'); $added = []; $skipped = [];
    $names = array_map(fn($h) => substr($h['date'], 0, 4) . '|' . $h['name'], $list);
    foreach ($list as $h) {
        if (substr($h['date'], 0, 4) !== (string)($year - 1)) continue; $d = null;
        foreach (HL_ISLAMIC as $n => [$hm, $hd]) if (stripos((string)$h['name'], $n) === 0) { $d = hl_islamic($year, $hm, $hd); break; }
        if (!$d && preg_match('/m[aou]+l[ie]d|مولد/iu', (string)$h['name'])) $d = hl_islamic($year, 3, 12);   // typed by hand as "Moled Nabawy"
        if (!$d && in_array(substr($h['date'], 5), HL_FIXED, true)) $d = $year . substr($h['date'], 4);
        if (!$d) { $skipped[] = "{$h['date']} {$h['name']}"; continue; }                       // a one-time day off of that year is not repeated
        if (in_array($d, $have, true) || in_array("$year|{$h['name']}", $names, true) || in_array("$year|{$h['name']} (estimated)", $names, true)) continue;   // already there (or its date was corrected by hand)
        $have[] = $d; $added[] = ['date' => $d, 'name' => $h['name'] . (preg_match('/m[aou]+l[ie]d|مولد/iu', (string)$h['name']) && stripos((string)$h['name'], 'estimated') === false ? ' (estimated)' : '')];
    }
    if ($save && $added) { $list = array_merge($list, $added); usort($list, fn($a, $b) => strcmp($a['date'], $b['date'])); $rules['holidays'] = $list;
        $pdo->prepare("UPDATE app_settings SET attendance_rules = ? WHERE id = ?")->execute([json_encode($rules, JSON_UNESCAPED_UNICODE), $row['id']]); }
    return ['added' => $added, 'skipped' => $skipped];
}
/** Tells the admins about estimated holidays in the next 35 days, so the date is corrected when it is announced. */
function hl_remind(PDO $pdo): int {
    $rules = json_decode((string)$pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetchColumn(), true) ?: []; $soon = [];
    foreach ((array)($rules['holidays'] ?? []) as $h) if (is_array($h) && stripos((string)$h['name'], 'estimated') !== false && $h['date'] >= date('Y-m-d') && $h['date'] <= date('Y-m-d', strtotime('+35 days'))) $soon[] = "{$h['date']} {$h['name']}";
    if ($soon) foreach ($pdo->query("SELECT email FROM team_members WHERE role = 'admin' AND (status IS NULL OR status <> 'inactive')")->fetchAll(PDO::FETCH_COLUMN) as $e)
        $pdo->prepare("INSERT INTO notifications (id, recipient_email, title, message, type, is_read, link_type, link_id) VALUES (UUID(), ?, 'Check the holiday dates', ?, 'info', 0, 'page', 'users')")->execute([$e, 'Estimated dates: ' . implode(', ', $soon) . '. When the official days are announced, correct them in Team → Attendance → Attendance Rules.']);
    return count($soon);
}
