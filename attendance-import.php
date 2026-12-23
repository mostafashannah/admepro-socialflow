<?php
// ================================================================
// SocialFlow — monthly attendance sheet import.
//
// Accepts two formats, auto-detected from the header row:
//
// 1. Manual CSV: name, date, status[, check_in, check_out, note]
//    status is one of: present, absent, late, half_day, leave, wfh
//    (case-insensitive; anything unrecognized is stored as "present" if a
//    check-in time is given, otherwise "absent").
//
// 2. Raw biometric device export (.csv/.xls/.xlsx): Emp No., AC-No.,
//    Name, Date, Clock In 1, Clock Out 1[, Total in time] — one row per
//    day actually clocked in, nothing for days off. Since a day just
//    missing from this export could mean "absent" OR "weekend"/"holiday"
//    (the device doesn't say which), every date between the earliest and
//    latest date in the file, per employee, that ISN'T in the file gets
//    filled in as 'absent' — UNLESS it falls on a configured weekly
//    weekend day or a configured national holiday (Team → Attendance
//    Rules), in which case no row is created for it at all, so it's
//    never counted as an absence or a vacation deduction.
//
// Matches each row to a team_members row by exact name match so the
// UI can link attendance back to a profile; unmatched rows are still
// stored (team_member_id NULL) so nothing silently disappears.
// ================================================================
require_once 'config.php';
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/attendance-rules-lib.php';
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, apikey, Authorization");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") { http_response_code(200); exit; }
if ($_SERVER["REQUEST_METHOD"] !== "POST")    { http_response_code(405); echo json_encode(["error"=>"Method not allowed"]); exit; }

// Same shared-key check as api.php — this endpoint writes directly to
// attendance_records with no other auth, and previously had none at all
// (any site could POST a crafted CSV and inject fake attendance data for
// any team member by name, thanks to Access-Control-Allow-Origin: *).
$providedKey = $_SERVER['HTTP_APIKEY'] ?? '';
if (!$providedKey && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $providedKey = preg_replace('/^Bearer\s+/i', '', $_SERVER['HTTP_AUTHORIZATION']);
}
if (!authTeamOk(false)) {
    http_response_code(401);
    echo json_encode(['error' => 'Invalid or missing API key']);
    exit;
}
sfRequireTeamPerm('hr.upload_attendance'); // same people who see the Attendance tab

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

// ── Name resolution — a device export's name (e.g. "SHADY", a device
// nickname) rarely matches a real team member's full name exactly. Rather
// than requiring an exact match, this mode lets an admin either point an
// unmatched device name at the correct team member (all its already-
// imported rows get backfilled with that team_member_id) or reject it
// outright (delete those rows — "I don't need to sync this one").
if (($_GET['mode'] ?? '') === 'remap') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $memberName = trim((string)($body['member_name'] ?? ''));
    if ($memberName === '') { http_response_code(400); echo json_encode(["error" => "Missing member_name"]); exit; }
    try {
        if (!empty($body['reject'])) {
            $stmt = $pdo->prepare("DELETE FROM attendance_records WHERE member_name = ? AND team_member_id IS NULL");
            $stmt->execute([$memberName]);
            echo json_encode(["ok" => true, "deleted" => $stmt->rowCount()]);
        } else {
            $teamMemberId = trim((string)($body['team_member_id'] ?? ''));
            if ($teamMemberId === '') { http_response_code(400); echo json_encode(["error" => "Missing team_member_id"]); exit; }
            $startDateStmt = $pdo->prepare("SELECT COALESCE(start_date, DATE(created_at)), termination_date FROM team_members WHERE id = ?");
            $startDateStmt->execute([$teamMemberId]);
            [$startDate, $termDate] = $startDateStmt->fetch(PDO::FETCH_NUM) ?: [null, null];
            // A blind "SET team_member_id WHERE member_name=..." used to create
            // a duplicate the moment this person ALSO already had a row for the
            // same day under their real name (e.g. a later re-import matched
            // them properly while this raw device label — "EYAD", "SHMS" —
            // was still sitting there unmatched from an earlier import). Check
            // for that first and fold the orphaned row into the existing one
            // instead of ending up with two rows for the same person/day.
            $rows = $pdo->prepare("SELECT id, work_date, check_in, check_out, note FROM attendance_records WHERE member_name = ? AND team_member_id IS NULL");
            $rows->execute([$memberName]);
            $toRemap = $rows->fetchAll(PDO::FETCH_ASSOC);
            $updated = 0; $merged = 0; $skippedPreStart = 0;
            foreach ($toRemap as $row) {
                // This device label's row predates the person's actual start
                // date (e.g. the sheet covers the whole month but they only
                // joined partway through) — it never happened, drop it rather
                // than assigning it to them.
                if (($startDate && $row['work_date'] < $startDate) || ($termDate && $row['work_date'] > $termDate)) {
                    $pdo->prepare("DELETE FROM attendance_records WHERE id = ?")->execute([$row['id']]);
                    $skippedPreStart++;
                    continue;
                }
                $existing = $pdo->prepare("SELECT id FROM attendance_records WHERE team_member_id = ? AND work_date = ? AND id != ? LIMIT 1");
                $existing->execute([$teamMemberId, $row['work_date'], $row['id']]);
                $targetId = $existing->fetchColumn();
                if ($targetId) {
                    $pdo->prepare("UPDATE attendance_records SET check_in = COALESCE(check_in, ?), check_out = COALESCE(check_out, ?), note = COALESCE(NULLIF(note,''), ?) WHERE id = ?")
                        ->execute([$row['check_in'], $row['check_out'], $row['note'], $targetId]);
                    $pdo->prepare("DELETE FROM attendance_records WHERE id = ?")->execute([$row['id']]);
                    $merged++;
                } else {
                    $pdo->prepare("UPDATE attendance_records SET team_member_id = ? WHERE id = ?")->execute([$teamMemberId, $row['id']]);
                    $updated++;
                }
            }
            echo json_encode(["ok" => true, "updated" => $updated, "merged" => $merged, "skipped_pre_start" => $skippedPreStart]);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(["error" => "Remap failed: " . $e->getMessage()]);
    }
    exit;
}

if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(["error" => "Missing or invalid file upload (field name must be 'file')"]);
    exit;
}

$autoload = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoload)) require_once $autoload;

// ── Read the uploaded file into a plain array of rows (header + data) ──
// regardless of whether it's .csv, .xls, or .xlsx.
$origName = $_FILES['file']['name'] ?? '';
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
$rows = [];
if ($ext === 'xls' || $ext === 'xlsx') {
    if (!class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory')) {
        http_response_code(500);
        echo json_encode(["error" => "Reading .xls/.xlsx requires phpoffice/phpspreadsheet — run: composer require phpoffice/phpspreadsheet"]);
        exit;
    }
    $originalErr = null;
    try {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($_FILES['file']['tmp_name']);
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($sheet->toArray(null, true, true, false) as $r) $rows[] = $r;
    } catch (Throwable $e) {
        $originalErr = $e->getMessage();
    }

    // Fallback 1: some biometric device software writes a RAW BIFF (old
    // binary Excel format) record stream directly, with no OLE/CFB
    // compound-file container wrapped around it — real Excel opens these
    // fine (it's lenient), but PhpSpreadsheet's strict format sniffer
    // rejects them outright with "Unable to identify a reader". Since this
    // device's export uses plain BIFF LABEL (opcode 0x0004) records for
    // every cell — including numbers and dates, stored as literal text —
    // walk the record stream directly: each LABEL record is
    // [opcode:2][reclen:2][row:2][col:2][xf:2][unused:1][strlen:1][string
    // bytes]. Reading cell text this way is exact (framed by the file's
    // own length fields), not a guess.
    if (empty($rows)) {
        $raw = file_get_contents($_FILES['file']['tmp_name']);
        $n = strlen($raw);
        $cells = []; $maxRow = -1; $maxCol = -1; $found = 0;
        $i = 0;
        while ($i + 4 <= $n) {
            $opcode = ord($raw[$i]) | (ord($raw[$i+1]) << 8);
            $reclen = ord($raw[$i+2]) | (ord($raw[$i+3]) << 8);
            if ($opcode === 0x0004 && $i + 12 <= $n) {
                $row = ord($raw[$i+4]) | (ord($raw[$i+5]) << 8);
                $col = ord($raw[$i+6]) | (ord($raw[$i+7]) << 8);
                $strlen = ord($raw[$i+11]);
                $start = $i + 12;
                if ($start + $strlen <= $n) {
                    $cells[$row][$col] = substr($raw, $start, $strlen);
                    if ($row > $maxRow) $maxRow = $row;
                    if ($col > $maxCol) $maxCol = $col;
                    $found++;
                }
            }
            $i += 4 + ($reclen > 0 ? $reclen : 1);
        }
        if ($found >= 2 && $maxRow >= 1) {
            for ($r = 0; $r <= $maxRow; $r++) {
                $line = [];
                for ($c = 0; $c <= $maxCol; $c++) $line[] = $cells[$r][$c] ?? '';
                $rows[] = $line;
            }
        }
    }

    // Fallback 2: many biometric attendance devices export a file named
    // "X.xls" that is actually a plain HTML table, not real Excel binary.
    $htmlErr = null;
    if (empty($rows)) {
        try {
            $htmlReader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Html');
            $spreadsheet = $htmlReader->load($_FILES['file']['tmp_name']);
            $sheet = $spreadsheet->getActiveSheet();
            foreach ($sheet->toArray(null, true, true, false) as $r) $rows[] = $r;
        } catch (Throwable $e2) {
            $htmlErr = $e2->getMessage();
        }
    }

    // Fallback 3 (last resort): some device software exports a plain
    // delimited text file (tab or comma-separated) still named "X.xls",
    // often in UTF-16 (common on Windows). Detect the encoding via BOM,
    // normalize to UTF-8, and auto-detect the delimiter from the header
    // line before giving up entirely.
    $delimErr = null;
    if (empty($rows)) {
        try {
            $raw = file_get_contents($_FILES['file']['tmp_name']);
            if (substr($raw, 0, 2) === "\xFF\xFE") { $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE'); }
            elseif (substr($raw, 0, 2) === "\xFE\xFF") { $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE'); }
            elseif (substr($raw, 0, 3) === "\xEF\xBB\xBF") { $raw = substr($raw, 3); }
            $lines = preg_split('/\r\n|\r|\n/', trim($raw));
            if (count($lines) < 2) throw new Exception('Not enough lines to be a delimited text file.');
            $headerLine = $lines[0];
            $delimiter = substr_count($headerLine, "\t") >= substr_count($headerLine, ',') ? "\t" : (substr_count($headerLine, ',') >= substr_count($headerLine, ';') ? ',' : ';');
            foreach ($lines as $line) {
                if (trim($line) === '') continue;
                $rows[] = str_getcsv($line, $delimiter);
            }
            if (count($rows) < 2) throw new Exception('No data rows found after splitting.');
        } catch (Throwable $e3) {
            $delimErr = $e3->getMessage();
        }
    }

    if (empty($rows)) {
        http_response_code(400);
        echo json_encode(["error" => "Could not read spreadsheet: " . ($originalErr ?: 'unrecognized format')
            . ($htmlErr ? " | as HTML: " . $htmlErr : "")
            . ($delimErr ? " | as delimited text: " . $delimErr : "")
            . ". This file format isn't recognized — please open it in Excel and re-save as a real .xlsx or .csv file, then re-upload."]);
        exit;
    }
} else {
    $fh = fopen($_FILES['file']['tmp_name'], 'r');
    if (!$fh) { http_response_code(400); echo json_encode(["error" => "Could not read uploaded file"]); exit; }
    while (($r = fgetcsv($fh)) !== false) $rows[] = $r;
    fclose($fh);
}

if (!$rows) { http_response_code(400); echo json_encode(["error" => "Empty file"]); exit; }

// Everything below writes to the database and can hit a real SQL error
// (e.g. a column this code expects isn't actually on the live schema yet)
// — previously an uncaught PDOException here would crash with ZERO output
// (Content-Type: application/json was already sent, but nothing was ever
// echoed), which the frontend can only describe as "not valid JSON" with
// no further detail. Wrapping it all means a real crash still reports
// exactly what broke instead of dying silently.
try {

$header = array_map(fn($h) => mb_strtolower(trim((string)$h)), array_shift($rows));
$colIdx = array_flip($header);

$members = $pdo->query("SELECT id, name FROM team_members")->fetchAll(PDO::FETCH_KEY_PAIR);
$byLowerName = [];
foreach ($members as $id => $name) { $byLowerName[mb_strtolower(trim($name))] = $id; }
// Device "Emp No." matching — set once per person (Team Members → Edit →
// Attendance Device ID) and every future import matches by that ID
// instead of guessing from a device nickname against their full name.
$byDeviceId = [];
try {
    foreach ($pdo->query("SELECT id, attendance_device_id FROM team_members WHERE attendance_device_id IS NOT NULL AND attendance_device_id != ''")->fetchAll(PDO::FETCH_KEY_PAIR) as $tid => $devId) {
        $byDeviceId[trim((string)$devId)] = $tid;
    }
} catch (Throwable $e) { /* column may not exist yet on an older schema — name matching still works */ }

// ── Weekend/holiday config (Team → Attendance Rules) ──
$weekendDays = [5, 6]; // PHP date('N'): 1=Mon..7=Sun — default Fri+Sat (Egypt)
$holidays = []; // set of 'Y-m-d' strings
try {
    $settingsRow = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $rules = $settingsRow && !empty($settingsRow['attendance_rules']) ? json_decode($settingsRow['attendance_rules'], true) : [];
    $rules = is_array($rules) ? $rules : [];
    if (!empty($rules['weekendDays']) && is_array($rules['weekendDays'])) {
        $weekendDays = array_map('intval', $rules['weekendDays']);
    }
    if (!empty($rules['holidays']) && is_array($rules['holidays'])) {
        foreach ($rules['holidays'] as $h) {
            $d = is_array($h) ? ($h['date'] ?? null) : $h;
            if ($d) $holidays[$d] = true;
        }
    }
} catch (Throwable $e) { /* fall back to defaults below */ }
$isDayOff = function (string $ymd) use ($weekendDays, $holidays) {
    if (isset($holidays[$ymd])) return true;
    $dow = (int) date('N', strtotime($ymd));
    return in_array($dow, $weekendDays, true);
};

// check_in/check_out are SQL TIME columns — device exports (and some
// manual sheets) write 12-hour clock times like "9:18:00 AM", which MySQL
// rejects outright for a TIME column ("Incorrect time value"). Normalize
// to 24-hour "HH:MM:SS" before it ever reaches the query; anything that
// still doesn't parse as a time is dropped (stored NULL) rather than
// crashing the whole import over one bad cell.
function normalizeTimeForSql(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    $ts = strtotime($raw);
    if ($ts === false) return null;
    return date('H:i:s', $ts);
}

$validStatuses = ['present','absent','late','half_day','leave','wfh'];
$upsert = $pdo->prepare(
    "INSERT INTO attendance_records (id, team_member_id, member_name, work_date, status, check_in, check_out, note)
     VALUES (UUID(), :tid, :name, :wdate, :status, :cin, :cout, :note)
     ON DUPLICATE KEY UPDATE team_member_id = VALUES(team_member_id), status = VALUES(status),
       check_in = VALUES(check_in), check_out = VALUES(check_out), note = VALUES(note)"
);

// The table's own UNIQUE KEY is (member_name, work_date) — that alone only
// catches an EXACT repeat of the same device name text for the same day.
// It does NOT catch "same real person, same day" when the device name text
// differs between imports (e.g. matched via AC-No. this time but wasn't
// last time, or the device relabels a nickname) — that produced a second
// row for someone who was already matched, showing as a duplicated day on
// their profile. Once a team_member_id is known, check for an existing row
// on that (team_member_id, work_date) FIRST and update it in place instead
// of letting a second, differently-named row slip in under the table's
// name-based unique key.
// A device export/sheet often covers a date range that starts before some
// team members even joined (e.g. it's re-run for the whole month, but
// someone started mid-month) — without this, they'd show up with
// attendance history predating their own start date, which never happened
// and threw off their attendance stats. Cached per script run since this
// gets called once per imported row.
function memberStartDate(PDO $pdo, string $teamMemberId): ?string {
    static $cache = null;
    if ($cache === null) {
        // start_date is rarely filled in by hand — fall back to when their
        // profile was created (same "Joined" date shown on their profile,
        // and the same fallback monthly-payroll-cron.php already uses)
        // rather than requiring a separate manual entry before this guard
        // does anything at all.
        $rows = $pdo->query("SELECT id, COALESCE(start_date, DATE(created_at)) AS effective_start FROM team_members")->fetchAll(PDO::FETCH_KEY_PAIR);
        $cache = $rows;
    }
    return $cache[$teamMemberId] ?? null;
}

// Same idea at the other end — a re-run/whole-month sheet shouldn't create
// attendance rows for a terminated member past their actual last day.
function memberTerminationDate(PDO $pdo, string $teamMemberId): ?string {
    static $cache = null;
    if ($cache === null) {
        $cache = $pdo->query("SELECT id, termination_date FROM team_members WHERE termination_date IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $cache[$teamMemberId] ?? null;
}

// Freelance (no schedule at all) OR attendance_policy_exempt (a full/part
// -time member who still has real scheduled days for task purposes, but
// isn't tracked by the fingerprint device or docked vacation days) is
// exempt from the device/time-machine entirely — never gets an
// attendance_records row created for them at all, even from a real device
// row that happens to match their name (e.g. they still show up on the
// shared office device but aren't subject to the attendance policy).
function memberIsFreelance(PDO $pdo, string $teamMemberId): bool {
    static $cache = null;
    if ($cache === null) {
        $cache = $pdo->query("SELECT id, 1 FROM team_members WHERE employment_type = 'freelance' OR attendance_policy_exempt = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return isset($cache[$teamMemberId]);
}

function fixedByAppeal(PDO $pdo, string $recordId): bool {
    static $ids = null;
    if ($ids === null) { try { $ids = array_flip($pdo->query("SELECT record_id FROM sf_attendance_appeals WHERE status = 'approved'")->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { $ids = []; } }
    return isset($ids[$recordId]);
}

function upsertAttendanceRow(PDO $pdo, $upsert, ?string $teamMemberId, string $name, string $ymd, string $status, ?string $cin, ?string $cout, ?string $note) {
    if ($teamMemberId) {
        if (memberIsFreelance($pdo, $teamMemberId)) return;
        $startDate = memberStartDate($pdo, $teamMemberId);
        if ($startDate && $ymd < $startDate) return; // predates this person's actual start date — never happened, skip it
        $termDate = memberTerminationDate($pdo, $teamMemberId);
        if ($termDate && $ymd > $termDate) return; // after their actual last day — never happened, skip it
    }
    if ($teamMemberId) {
        $existing = $pdo->prepare("SELECT id FROM attendance_records WHERE team_member_id = :tid AND work_date = :wdate LIMIT 1");
        $existing->execute([':tid' => $teamMemberId, ':wdate' => $ymd]);
        if ($existingId = $existing->fetchColumn()) {
            if (fixedByAppeal($pdo, (string)$existingId)) return;   // the admin approved a correction: a new sheet must not undo it
            $pdo->prepare("UPDATE attendance_records SET member_name = :name, status = :status, check_in = :cin, check_out = :cout, note = :note WHERE id = :id")
                ->execute([':name' => $name, ':status' => $status, ':cin' => $cin, ':cout' => $cout, ':note' => $note, ':id' => $existingId]);
            return;
        }
    }
    $upsert->execute([':tid' => $teamMemberId, ':name' => $name, ':wdate' => $ymd, ':status' => $status, ':cin' => $cin, ':cout' => $cout, ':note' => $note]);
}

$imported = 0; $unmatched = []; $skipped = 0; $daysOffSkipped = 0;
$fileMin = null; $fileMax = null;   // first / last day that is really in this file

// ── Format detection ──
$isRawDeviceFormat = isset($colIdx['name']) && isset($colIdx['date']) && !isset($colIdx['status'])
    && (isset($colIdx['clock in 1']) || isset($colIdx['clock in']));

if ($isRawDeviceFormat) {
    $cinCol = $colIdx['clock in 1'] ?? $colIdx['clock in'] ?? null;
    $coutCol = $colIdx['clock out 1'] ?? $colIdx['clock out'] ?? null;
    // Group parsed rows by employee so we can fill in the gaps per person.
    // "AC-No." is this device's actual stable per-person badge id — "Emp
    // No." looked like the matching field at a glance, but verified against
    // a real export it's a different, non-matching number (e.g. Shady was
    // Emp No. 14 / AC-No. 13, and profiles were set up using AC-No.).
    // AC-No. is preferred; Emp No. is only a fallback for exports that lack
    // an AC-No. column at all.
    $empNoCol = $colIdx['ac-no.'] ?? $colIdx['ac no.'] ?? $colIdx['ac-no'] ?? $colIdx['ac no']
        ?? $colIdx['emp no.'] ?? $colIdx['emp no'] ?? null;
    $byEmployee = []; // name => ['dates' => [ymd => [cin,cout]], 'min'=>, 'max'=>, 'empNo'=>]
    foreach ($rows as $row) {
        $name = trim((string)($row[$colIdx['name']] ?? ''));
        $dateRaw = trim((string)($row[$colIdx['date']] ?? ''));
        if (!$name || !$dateRaw) { $skipped++; continue; }
        $ts = is_numeric($dateRaw) ? \PhpOffice\PhpSpreadsheet\Shared\Date::excelToTimestamp((float)$dateRaw) : strtotime($dateRaw);
        if (!$ts) { $skipped++; continue; }
        $ymd = date('Y-m-d', $ts);
        if ($fileMin === null || $ymd < $fileMin) $fileMin = $ymd;
        if ($fileMax === null || $ymd > $fileMax) $fileMax = $ymd;
        if (!isset($byEmployee[$name])) $byEmployee[$name] = ['dates' => [], 'min' => $ymd, 'max' => $ymd, 'empNo' => $empNoCol !== null ? trim((string)($row[$empNoCol] ?? '')) : ''];
        $byEmployee[$name]['dates'][$ymd] = [
            $cinCol !== null ? trim((string)($row[$cinCol] ?? '')) : null,
            $coutCol !== null ? trim((string)($row[$coutCol] ?? '')) : null,
        ];
        if ($ymd < $byEmployee[$name]['min']) $byEmployee[$name]['min'] = $ymd;
        if ($ymd > $byEmployee[$name]['max']) $byEmployee[$name]['max'] = $ymd;
    }

    foreach ($byEmployee as $name => $info) {
        // Device "Emp No." match takes priority over the name — set once
        // per person (Attendance Device ID field), it's exact and doesn't
        // care that the device only knows them by a nickname.
        $teamMemberId = ($info['empNo'] !== '' ? ($byDeviceId[$info['empNo']] ?? null) : null) ?? ($byLowerName[mb_strtolower($name)] ?? null);
        if (!$teamMemberId) $unmatched[$name] = true;

        // Present/late rows for every date actually in the file.
        foreach ($info['dates'] as $ymd => [$cin, $cout]) {
            upsertAttendanceRow($pdo, $upsert, $teamMemberId, $name, $ymd, 'present', normalizeTimeForSql($cin), normalizeTimeForSql($cout), null);
            $imported++;
        }

        // Fill every gap in [min, max] with 'absent' — except weekends/holidays,
        // which get no row at all (never counted as absence or vacation).
        $cursor = new DateTime($info['min']);
        $end = new DateTime($info['max']);
        while ($cursor <= $end) {
            $ymd = $cursor->format('Y-m-d');
            if (!isset($info['dates'][$ymd])) {
                if ($isDayOff($ymd)) {
                    $daysOffSkipped++;
                } else {
                    upsertAttendanceRow($pdo, $upsert, $teamMemberId, $name, $ymd, 'absent', null, null, null);
                    $imported++;
                }
            }
            $cursor->modify('+1 day');
        }
    }
} else {
    foreach (['name','date','status'] as $required) {
        if (!isset($colIdx[$required])) {
            http_response_code(400);
            echo json_encode(["error" => "Missing required column: {$required}. Expected columns: name, date, status[, check_in, check_out, note] — or a raw device export with Name, Date, Clock In 1[, Clock Out 1]."]);
            exit;
        }
    }
    foreach ($rows as $row) {
        $name = trim((string)($row[$colIdx['name']] ?? ''));
        $dateRaw = trim((string)($row[$colIdx['date']] ?? ''));
        $statusRaw = mb_strtolower(trim((string)($row[$colIdx['status']] ?? '')));
        if (!$name || !$dateRaw) { $skipped++; continue; }

        $ts = is_numeric($dateRaw) && class_exists('PhpOffice\\PhpSpreadsheet\\Shared\\Date')
            ? \PhpOffice\PhpSpreadsheet\Shared\Date::excelToTimestamp((float)$dateRaw) : strtotime($dateRaw);
        if (!$ts) { $skipped++; continue; }
        $workDate = date('Y-m-d', $ts);
        if ($fileMin === null || $workDate < $fileMin) $fileMin = $workDate;
        if ($fileMax === null || $workDate > $fileMax) $fileMax = $workDate;

        // A weekend/holiday should never count as a day off, even if the
        // sheet explicitly marked it 'absent' by mistake — skip the row
        // entirely rather than storing a status that would get deducted.
        if ($isDayOff($workDate) && in_array($statusRaw, ['absent', ''], true)) {
            $daysOffSkipped++;
            continue;
        }

        $status = in_array($statusRaw, $validStatuses, true) ? $statusRaw : (!empty($row[$colIdx['check_in'] ?? -1]) ? 'present' : 'absent');
        // A row with a real clock-in is never an absence, whatever the status column says.
        if ($status === 'absent' && !empty($row[$colIdx['check_in'] ?? -1])) $status = 'present';
        $teamMemberId = $byLowerName[mb_strtolower($name)] ?? null;
        if (!$teamMemberId) $unmatched[$name] = true;

        upsertAttendanceRow(
            $pdo, $upsert, $teamMemberId, $name, $workDate, $status,
            !empty($row[$colIdx['check_in'] ?? -1]) ? normalizeTimeForSql($row[$colIdx['check_in']]) : null,
            !empty($row[$colIdx['check_out'] ?? -1]) ? normalizeTimeForSql($row[$colIdx['check_out']]) : null,
            !empty($row[$colIdx['note'] ?? -1]) ? $row[$colIdx['note']] : null
        );
        $imported++;
    }
}

// Records one deduction/credit event permanently, keyed to the calendar
// month it happened in — team_members' own totals get reset every month
// (see monthly-leave-reset-cron.php) so that's the only place a PAST
// month's actual usage can still be read back from afterward.
function logLeaveCreditEvent($pdo, $teamMemberId, $creditType, $amount, $reason, $workDate = null) {
    $monthKey = $workDate ? substr($workDate, 0, 7) : date('Y-m');
    $stmt = $pdo->prepare(
        "INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason)
         VALUES (UUID(), ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$teamMemberId, $creditType, $amount, $monthKey, $workDate, $reason]);
}

// ── Company-wide reconciliation ──
// The per-employee gap-fill above only covers [min,max] of dates that
// EMPLOYEE actually has rows for IN THIS FILE — if their device simply
// never recorded them at all near the end/start of the sheet (as
// opposed to recording nothing on an in-range day), no row, and so no
// deduction, ever gets created for that date. The UI's own gap display
// independently fills these in for VIEWING, but that's client-side only
// and was never persisted or deducted. This pass closes that: for every
// active member, walk the date range of the uploaded file and
// record a real 'absent' row for anything still missing — unless it's
// not actually a working day for them, or an approved leave/WFH request
// already covers it — so every upload keeps the whole team's record
// complete, not just whoever's rows happened to be in this specific file.
try {
    // Only the days covered by THIS file. The whole table also holds the daily SocialFlow check-ins, so last month's sheet used to
    // mark everyone who is not on SocialFlow check-in as absent for this month too (2 vacation days each).
    $rangeRow = ['mn' => $fileMin, 'mx' => $fileMax !== null ? min($fileMax, date('Y-m-d')) : null];
    if ($rangeRow && $rangeRow['mn'] && $rangeRow['mx']) {
        // Freelance is exempt from the device/time-machine entirely — no
        // absent/late tracking and no vacation/leave deductions apply to
        // them at all, so skip them from the company-wide reconciliation
        // fill (and, further below, the unapproved-absence/late rules).
        $members = $pdo->query("SELECT id, name, employment_type, work_days FROM team_members WHERE status != 'inactive' AND (employment_type IS NULL OR employment_type != 'freelance') AND attendance_policy_exempt = 0")->fetchAll(PDO::FETCH_ASSOC);
        $existingStmt = $pdo->prepare("SELECT 1 FROM attendance_records WHERE team_member_id = ? AND work_date = ? LIMIT 1");
        $leaveStmt = $pdo->prepare("SELECT 1 FROM leave_requests WHERE team_member_id = ? AND status = 'approved' AND start_date <= ? AND end_date >= ? LIMIT 1");
        foreach ($members as $mem) {
            // work_days is stored using JS Date.getDay() convention
            // (0=Sun..6=Sat) — PHP's date('N') is 1=Mon..7=Sun, so 0 maps to 7.
            $workDaysPhp = null;
            if (($mem['employment_type'] ?? '') === 'part_time' && !empty($mem['work_days'])) {
                $decoded = json_decode($mem['work_days'], true);
                if (is_array($decoded)) {
                    $workDaysPhp = array_map(function ($d) { $d = intval($d); return $d === 0 ? 7 : $d; }, $decoded);
                }
            }
            $cursor = new DateTime($rangeRow['mn']);
            $end = new DateTime($rangeRow['mx']);
            while ($cursor <= $end) {
                $ymd = $cursor->format('Y-m-d');
                if ($isDayOff($ymd)) { $cursor->modify('+1 day'); continue; }
                if ($workDaysPhp !== null && !in_array((int) date('N', strtotime($ymd)), $workDaysPhp, true)) {
                    $cursor->modify('+1 day'); continue;
                }
                $existingStmt->execute([$mem['id'], $ymd]);
                if ($existingStmt->fetchColumn()) { $cursor->modify('+1 day'); continue; }
                $leaveStmt->execute([$mem['id'], $ymd, $ymd]);
                if ($leaveStmt->fetchColumn()) { $cursor->modify('+1 day'); continue; }
                upsertAttendanceRow($pdo, $upsert, $mem['id'], $mem['name'], $ymd, 'absent', null, null, null);
                $imported++;
                $cursor->modify('+1 day');
            }
        }
    }
} catch (Throwable $e) { /* reconciliation is best-effort — import itself already succeeded */ }

// ── Attendance rules: late-arrival + unapproved-absence deductions ──
// Configured from the app (Users > Attendance tab, admin only), stored as
// JSON on app_settings.attendance_rules. Applied on every import so it
// covers both freshly-imported rows and any older undeducted rows.
$rulesDeducted = ['late' => 0, 'absent' => 0];
try {
    $settingsRow = $pdo->query("SELECT attendance_rules FROM app_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $rules = $settingsRow && !empty($settingsRow['attendance_rules']) ? json_decode($settingsRow['attendance_rules'], true) : [];
    $rules = is_array($rules) ? $rules : [];

    // Late arrivals: every N late check-ins (after the configured threshold
    // time) deducts a fixed number of hours from Personal Leave hours
    // first, only spilling into vacation_days_used once that's exhausted
    // (see below). On by default (2 hrs per late day, matching "the first
    // 2 times you're late in a month" exactly draining the 4-hr/month
    // Personal Leave pool) — lateEnabled only exists to let an admin turn
    // this OFF entirely, not to opt into it.
    // Late arrivals are charged at SocialFlow check-in (attendance-rules-lib.php); the import no longer charges them.
    if (false && ($rules['lateEnabled'] ?? true)) {
        $threshold = $rules['lateThresholdTime'] ?? '09:15';
        $triggerCount = max(1, intval($rules['lateTriggerCount'] ?? 1));
        $deductHours = floatval($rules['lateDeductHours'] ?? 2);

        // A late check-in already covered by an APPROVED personal-leave
        // request for that same date (and, when the request has clock
        // times, actually spanning the check-in moment) is expected, not a
        // violation — its hours were already deducted from Personal Leave
        // when the request was approved (see decideLeaveRequest), so
        // counting it again here would double-charge the same lateness.
        // Older personal-leave rows saved before start_time/end_time
        // existed fall back to a day-level match (NULL bound = unbounded).
        $lateStmt = $pdo->prepare(
            "SELECT id, team_member_id, work_date FROM attendance_records a
             WHERE team_member_id IS NOT NULL AND late_deducted = 0
               AND check_in IS NOT NULL AND check_in > :thresh
               AND status NOT IN ('leave','wfh')
               AND team_member_id NOT IN (SELECT id FROM team_members WHERE employment_type = 'freelance' OR attendance_policy_exempt = 1)
               AND NOT EXISTS (
                 SELECT 1 FROM leave_requests lr
                 WHERE lr.team_member_id = a.team_member_id
                   AND lr.type = 'personal_leave' AND lr.status = 'approved'
                   AND lr.start_date = a.work_date
                   AND (lr.start_time IS NULL OR a.check_in >= lr.start_time)
                   AND (lr.end_time IS NULL OR a.check_in <= lr.end_time)
               )
             ORDER BY team_member_id, work_date"
        );
        $lateStmt->execute([':thresh' => $threshold]);
        // Tiered late policy (per late check-in, in date order):
        //   after the start time up to +1h  → 1 h of Personal Leave if available, otherwise 2 h of vacation
        //   later than that (and beyond)    → 2 h of Personal Leave if available, otherwise 4 h of vacation
        // Personal Leave is the live pool of the CURRENT month only; a late arrival from an earlier month
        // (already reset) goes straight to vacation.
        $currentMonthKey = date('Y-m');
        [$th, $tm] = array_map('intval', explode(':', substr($threshold, 0, 5)) + [0, 0]);
        $tier2From = sprintf('%02d:%02d', $th + 1, $tm);   // e.g. 11:00 start → 12:00
        $rowsAll = $lateStmt->fetchAll(PDO::FETCH_ASSOC);
        $ci = $pdo->prepare("SELECT check_in FROM attendance_records WHERE id = ?");
        $mark = $pdo->prepare("UPDATE attendance_records SET late_deducted = 1 WHERE id = ?");
        $mRow = $pdo->prepare("SELECT personal_leave_hours_total, personal_leave_hours_used FROM team_members WHERE id = ?");
        foreach ($rowsAll as $row) {
            $ci->execute([$row['id']]); $checkIn = substr((string)$ci->fetchColumn(), 0, 5);
            $tier2 = $checkIn > $tier2From;
            $plNeed = $tier2 ? 2 : 1; $vacHours = $tier2 ? 4 : 2;
            $monthKey = substr((string)$row['work_date'], 0, 7);
            $tid = $row['team_member_id'];
            $mark->execute([$row['id']]);
            $plAvailable = 0;
            if ($monthKey === $currentMonthKey) {
                $mRow->execute([$tid]); $m = $mRow->fetch(PDO::FETCH_ASSOC) ?: [];
                $plAvailable = max(0, floatval($m['personal_leave_hours_total'] ?? 4) - floatval($m['personal_leave_hours_used'] ?? 0));
            }
            if ($plAvailable >= $plNeed) {
                $pdo->prepare("UPDATE team_members SET personal_leave_hours_used = COALESCE(personal_leave_hours_used,0) + ? WHERE id = ?")->execute([$plNeed, $tid]);
                logLeaveCreditEvent($pdo, $tid, 'personal_leave_hours', $plNeed, 'late_arrival', $row['work_date']);
            } else {
                $deductDays = $vacHours / 8;
                $pdo->prepare("UPDATE team_members SET vacation_days_used = COALESCE(vacation_days_used,0) + ? WHERE id = ?")->execute([$deductDays, $tid]);
                logLeaveCreditEvent($pdo, $tid, 'vacation_days', $deductDays, $monthKey === $currentMonthKey ? 'late_arrival_spillover' : 'late_arrival_past_month', $row['work_date']);
            }
            $rulesDeducted['late'] += 1;
        }
    }

    // Unapproved absences: any 'absent' row with no approved vacation/WFH
    // request covering that date deducts vacation days — 2 days by default
    // (a no-request absence is penalized double a normal leave day; an
    // absence that's actually covered by an approved request only ever
    // costs the usual 1 day, deducted separately when that request was
    // approved — see decideLeaveRequest). Weekend/holiday dates never
    // reach here as 'absent' rows in the first place (skipped above at
    // import time), so nothing further to exclude. On by default —
    // absentEnabled only exists to let an admin turn this OFF entirely,
    // not to opt into it.
    if (($rules['absentEnabled'] ?? true)) {
        $deductDays = floatval($rules['absentDeductDays'] ?? 2);
        $absentStmt = $pdo->query(
            "SELECT id, team_member_id, work_date FROM attendance_records
             WHERE status = 'absent' AND absence_deducted = 0 AND team_member_id IS NOT NULL
               AND team_member_id NOT IN (SELECT id FROM team_members WHERE employment_type = 'freelance' OR attendance_policy_exempt = 1)"
        );
        $checkStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM leave_requests
             WHERE team_member_id = ? AND status = 'approved' AND start_date <= ? AND end_date >= ?"
        );
        foreach ($absentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $checkStmt->execute([$row['team_member_id'], $row['work_date'], $row['work_date']]);
            $covered = $checkStmt->fetchColumn() > 0;
            if (!$covered) {
                ar_vac_add($pdo, (string)$row['team_member_id'], $deductDays, substr((string)$row['work_date'], 0, 10));   // December's sheet uploaded in January counts in the old year
                logLeaveCreditEvent($pdo, $row['team_member_id'], 'vacation_days', $deductDays, 'unapproved_absence', $row['work_date']);
                $rulesDeducted['absent']++;
            }
            $pdo->prepare("UPDATE attendance_records SET absence_deducted = 1 WHERE id = ?")->execute([$row['id']]);
        }
    }
} catch (Exception $e) { /* rules are best-effort; import itself already succeeded */ }

echo json_encode([
    'ok' => true,
    'imported' => $imported,
    'skipped' => $skipped,
    'days_off_skipped' => $daysOffSkipped,
    'format' => $isRawDeviceFormat ? 'raw_device_export' : 'manual_csv',
    'unmatched_names' => array_keys($unmatched),
    'rules_applied' => $rulesDeducted,
]);

} catch (Throwable $fatal) {
    http_response_code(500);
    echo json_encode(["error" => "Import failed: " . $fatal->getMessage() . " (in " . basename($fatal->getFile()) . " line " . $fatal->getLine() . ")"]);
    exit;
}
