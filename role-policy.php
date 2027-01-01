<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; } // server-only script: never runnable from a browser
/**
 * role-policy.php — what a logged-in TEAM member or CLIENT may read/change
 * through api.php (security stage 2c). Mirrors the app's own permission
 * model (DEFAULT_ROLE_PERMISSIONS + the role_permissions table + hasPerm()),
 * so the server agrees with what each person already sees on screen.
 *
 * Team (non-admin):
 *   - never sees other people's passwords; salaries only with a salary permission
 *   - money tables (payroll, expenses, payments, outstanding…) only with a finance permission
 *   - cannot change roles, salaries, passwords or employment terms of others
 *     without the matching HR permission; app_settings only for their points request
 * Client:
 *   - only rows that belong to their own company; never team salaries/passwords
 *   - writes only on their own company's records
 */

require_once __DIR__ . '/integration-mask-lib.php';

const RP_DEFAULTS = [
    'hr' => ['hr.view_team','hr.edit_team','hr.manage_roles','hr.view_salary','hr.edit_salary','hr.view_performance','hr.approve_leave','hr.upload_attendance','hr.manage_recruitment'],
    'account_manager' => ['hr.view_performance','clients.manage','assets.manage','crm.leads','finance.quotes'],
    'account_director' => ['hr.view_performance','clients.manage','assets.manage','crm.leads','finance.quotes','hr.manage_recruitment'],
    'account_executive' => ['hr.view_performance','clients.manage','assets.manage','crm.leads','finance.quotes'],
    'content_creator' => ['assets.manage'], 'graphic_designer' => ['assets.manage'], 'senior_graphic_designer' => ['assets.manage'],
    'video_editor' => ['assets.manage'], 'senior_video_editor' => ['assets.manage'],
    'accountant' => ['finance.quotes','finance.full'],
];

const RP_SALARY_COLS = ['salary','allowances','probation_salary','bank_account','bank_name','iban','national_id','national_id_number'];
const RP_SECRET_TEAM_COLS = ['password','password_hash'];
const RP_PROTECTED_TEAM_COLS = ['role','status','email','password','password_hash','salary','allowances','probation_salary','probation_months','manager_id','team_leader_id',
    'employment_type','attendance_policy_exempt','termination_date','termination_reason','start_date'];

// Leave balances: changed only by someone who may decide on that person's leave.
const RP_LEAVE_COLS = ['vacation_days_total','vacation_days_used','wfh_days_total','wfh_days_used','personal_leave_hours_total','personal_leave_hours_used','extra_hours_banked'];

/** Same rule as hasPerm() in app.jsx. */
function rpHas(PDO $pdo, array $s, $key) {
    $role = (string)$s['role'];
    if ($role === 'admin') return true;
    static $cache = [];
    if (!isset($cache[$role])) {
        $list = null;
        try {
            $st = $pdo->prepare("SELECT permission_key, allowed FROM role_permissions WHERE role = ?");
            $st->execute([$role]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $allowed = array_values(array_map(fn($r) => $r['permission_key'], array_filter($rows, fn($r) => !empty($r['allowed']))));
            if ($allowed) $list = $allowed; // app: rolePerms[role] exists only when it has allowed rows
        } catch (Throwable $e) {}
        $cache[$role] = $list ?? (RP_DEFAULTS[$role] ?? []);
    }
    return in_array($key, $cache[$role], true);
}

function rpIsAdmin(array $s) { return ($s['role'] ?? '') === 'admin'; }
function rpCanSalary(PDO $pdo, array $s) { return rpHas($pdo, $s, 'hr.view_salary') || rpHas($pdo, $s, 'hr.edit_salary'); }
function rpCanFinance(PDO $pdo, array $s) { return rpHas($pdo, $s, 'finance.full'); }

function rpColumns(PDO $pdo, $table) {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $cols = [];
    try {
        $st = $pdo->query("SELECT * FROM `$table` LIMIT 0");
        for ($i = 0; $i < $st->columnCount(); $i++) { $m = $st->getColumnMeta($i); if ($m && isset($m['name'])) $cols[] = $m['name']; }
    } catch (Throwable $e) {}
    return $cache[$table] = $cols;
}

function rpDeny($msg = "You don't have permission to do that") {
    http_response_code(403);
    echo json_encode(['error' => $msg]);
    exit;
}

/* ─────────────────────────────── TEAM ─────────────────────────────── */

/** Tables a team member without the right permission gets an empty list for. */
function rpTeamTableAllowed(PDO $pdo, array $s, $table) {
    if (rpIsAdmin($s)) return true;
    switch ($table) {
        case 'payroll_runs': case 'expenses':
            return rpCanFinance($pdo, $s) || rpCanSalary($pdo, $s);
        case 'outstanding_liabilities': case 'outstanding_payments': case 'finance_client_notes':
            return rpCanFinance($pdo, $s);
        case 'payments': case 'subscription_payments':
            return rpCanFinance($pdo, $s) || rpHas($pdo, $s, 'clients.manage');
        case 'auth_sessions': case 'auth_attempts':
            return false;
    }
    return true;
}

function rpTeamFilterRows(PDO $pdo, array $s, $table, array $rows) {
    if (rpIsAdmin($s)) return $rows;
    if (!rpTeamTableAllowed($pdo, $s, $table)) {
        // Own payroll rows stay visible (a person's own pay is theirs to see).
        // The commissions inside it: amounts only, without the client names.
        if ($table === 'payroll_runs') return array_map(function ($r) { unset($r['commissions']); return $r; }, array_values(array_filter($rows, fn($r) => (string)($r['team_member_id'] ?? '') === (string)$s['user_id'])));
        return [];
    }
    $me = (string)$s['user_id'];
    if ($table === 'app_settings') return array_map('sfStripNestedSecrets', $rows);   // only an admin edits the settings, so only an admin gets saved passwords
    if ($table === 'team_members') {
        $sal = rpCanSalary($pdo, $s);
        foreach ($rows as &$r) {
            if ((string)($r['id'] ?? '') === $me) { unset($r['password_hash']); continue; }
            foreach (RP_SECRET_TEAM_COLS as $c) unset($r[$c]);
            if (!$sal) foreach (RP_SALARY_COLS as $c) unset($r[$c]);
        }
        unset($r);
    }
    if ($table === 'clients' && !rpHas($pdo, $s, 'clients.manage')) foreach ($rows as &$r) { unset($r['portal_password']); } unset($r);
    if ($table === 'client_users' && !rpHas($pdo, $s, 'clients.manage')) foreach ($rows as &$r) { unset($r['password'], $r['password_hash']); } unset($r);
    // Commission terms, and which client a paid commission came from: finance and salary people only. The person sees the amount and the period.
    if (!rpCanFinance($pdo, $s) && !rpCanSalary($pdo, $s)) {
        if ($table === 'clients') foreach ($rows as &$r) { unset($r['account_manager_commissions']); } unset($r);
        if (in_array($table, ['team_member_events', 'expenses'], true)) foreach ($rows as &$r) {
            $k = $table === 'expenses' ? 'description' : 'title'; if (!preg_match('/^Commission\s+—/u', (string)($r[$k] ?? ''))) continue;
            $r[$k] = 'Commission — ' . (preg_match('/\(([^()]*)\)(?:\s·\s\w+)?\s*$/u', (string)$r[$k], $x) ? $x[1] : 'paid'); if (array_key_exists('notes', $r)) $r['notes'] = null;
        } unset($r);
    }
    return $rows;
}

function rpRow(PDO $pdo, $table, $id) {
    if (!$id) return null;
    $st = $pdo->prepare("SELECT * FROM `$table` WHERE id = ? LIMIT 1"); $st->execute([(string)$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/**
 * May this person decide on leave / attendance of team member $memberId? Never on their own.
 * The same people who see the Approve buttons today: the leave permission, account directors, the person's own manager / team leader,
 * and the manager named on the request.
 */
function rpCanDecideLeave(PDO $pdo, array $s, $memberId, $requestManagerId = null) {
    $me = (string)$s['user_id']; $memberId = (string)$memberId;
    if ($memberId === '' || $memberId === $me) return false;
    if (rpHas($pdo, $s, 'hr.approve_leave') || ($s['role'] ?? '') === 'account_director') return true;
    if ($requestManagerId !== null && (string)$requestManagerId === $me) return true;
    $m = rpRow($pdo, 'team_members', $memberId);
    return $m && ((string)($m['manager_id'] ?? '') === $me || (string)($m['team_leader_id'] ?? '') === $me);
}

/** Returns the record to write (protected fields removed), or denies. */
function rpTeamCheckWrite(PDO $pdo, array $s, $table, $method, $id, array $rec) {
    if (rpIsAdmin($s)) return $rec;
    $me = (string)$s['user_id'];
    if (!rpTeamTableAllowed($pdo, $s, $table)) rpDeny();
    if ($table === 'role_permissions' && !rpHas($pdo, $s, 'hr.manage_roles')) rpDeny();
    if ($table === 'app_settings') {
        // Staff only ever save their own prize request here — nothing else in the settings row.
        if ($method !== 'PATCH') rpDeny();
        if (!array_key_exists('points_system', $rec)) return [];
        // Start from what is saved and add only this person's own NEW requests, waiting for approval: rules, points and other requests can't be changed here.
        $st = $pdo->prepare("SELECT points_system FROM app_settings WHERE id = ? LIMIT 1"); $st->execute([(string)$id]);
        $saved = json_decode((string)$st->fetchColumn(), true); if (!is_array($saved)) $saved = [];
        $sent = is_string($rec['points_system']) ? json_decode($rec['points_system'], true) : $rec['points_system'];
        $have = array_column((array)($saved['redemptions'] ?? []), 'id'); $new = [];
        foreach ((array)($sent['redemptions'] ?? []) as $r) {
            if (!is_array($r) || in_array($r['id'] ?? null, $have, true) || strcasecmp((string)($r['email'] ?? ''), (string)$s['email']) !== 0) continue;
            unset($r['decided_by'], $r['decided_at']); $r['status'] = 'pending'; $new[] = $r;
        }
        if (!$new) return [];
        $saved['redemptions'] = array_merge(array_values((array)($saved['redemptions'] ?? [])), $new);
        return ['points_system' => $saved];
    }
    if ($table === 'team_members') {
        if ($method === 'DELETE' || ($method === 'POST' && !rpHas($pdo, $s, 'hr.edit_team'))) rpDeny();
        $own = (string)$id === $me;
        $canTeam = rpHas($pdo, $s, 'hr.edit_team');
        $canSal = rpHas($pdo, $s, 'hr.edit_salary');
        // Only an admin makes an admin, changes an admin's account, or changes their own role.
        if ($method === 'POST' && ($rec['role'] ?? '') === 'admin') rpDeny('Only an admin can add an admin');
        $target = $method === 'PATCH' ? rpRow($pdo, 'team_members', $id) : null;
        if ($target && ($target['role'] ?? '') === 'admin') $canTeam = false;
        if ($method === 'PATCH' && ($own || ($rec['role'] ?? '') === 'admin')) unset($rec['role']);
        // Leave balances: HR when editing someone, or whoever decides on that person's leave. On your own record they are left as they are.
        if ($method === 'PATCH' && array_intersect_key($rec, array_flip(RP_LEAVE_COLS)) && ($own || (!rpHas($pdo, $s, 'hr.edit_team') && !rpCanDecideLeave($pdo, $s, $id)))) {
            foreach (RP_LEAVE_COLS as $c) unset($rec[$c]);
        }
        foreach (RP_PROTECTED_TEAM_COLS as $c) {
            if (!array_key_exists($c, $rec)) continue;
            if (($c === 'password' || $c === 'password_hash') && $own) continue;         // change your own password
            if (in_array($c, ['salary','allowances','probation_salary','probation_months'], true) ? $canSal : $canTeam) continue;
            unset($rec[$c]);
        }
        return $rec;
    }
    if ($table === 'user_invitations' && $method !== 'DELETE') {   // an invitation becomes an account with the role written in it
        if (($rec['role'] ?? '') === 'admin') rpDeny('Only an admin can invite an admin');
        if (($method === 'POST' || isset($rec['role'])) && !rpHas($pdo, $s, 'hr.edit_team') && !rpHas($pdo, $s, 'hr.manage_recruitment') && !rpHas($pdo, $s, 'clients.manage')) rpDeny();
    }
    if ($table === 'leave_requests') {
        if ($method === 'POST') {
            $who = (string)($rec['team_member_id'] ?? '');
            if (rpCanDecideLeave($pdo, $s, $who)) return $rec;
            if ($who === $me && !empty($rec['is_company_wide']) && rpHas($pdo, $s, 'hr.approve_leave')) return $rec;   // a holiday declared for everyone includes the person declaring it
            if ($who !== $me) rpDeny();
            unset($rec['is_company_wide'], $rec['decided_at'], $rec['decision_note']);   // your own request always starts as pending
            $rec['status'] = 'pending';
            return $rec;
        }
        $row = rpRow($pdo, 'leave_requests', $id); if (!$row) rpDeny();
        if (rpCanDecideLeave($pdo, $s, $row['team_member_id'] ?? '', $row['manager_id'] ?? null)) { unset($rec['team_member_id']); return $rec; }
        // Otherwise: only your own request, only while it is still pending, and never the decision.
        if ((string)($row['team_member_id'] ?? '') !== $me || ($row['status'] ?? '') !== 'pending') rpDeny();
        if (isset($rec['status']) && $rec['status'] !== 'cancelled') rpDeny();
        unset($rec['team_member_id'], $rec['manager_id'], $rec['manager_name'], $rec['decided_at'], $rec['decision_note'], $rec['is_company_wide']);
        return $rec;
    }
    if (in_array($table, ['leave_credit_events', 'attendance_records'], true)) {
        $row = $method === 'POST' ? $rec : rpRow($pdo, $table, $id); if (!$row) rpDeny();
        $who = (string)($row['team_member_id'] ?? '');
        $hr = $who !== $me && (rpHas($pdo, $s, 'hr.edit_team') || rpHas($pdo, $s, 'hr.upload_attendance'));
        if (!$hr && !rpCanDecideLeave($pdo, $s, $who)) rpDeny();
        if ($method === 'PATCH') unset($rec['team_member_id']);
        return $rec;
    }
    if ($table === 'posts' && ($rec['routine_status'] ?? '') === 'cleared' && $s['role'] !== 'admin') unset($rec['routine_status']);   // only an admin clears a missed routine
    if ($table === 'clients' && !rpCanFinance($pdo, $s)) unset($rec['account_manager_commissions']);   // commission terms are set in Finance only: nobody raises their own
    if ($method === 'DELETE' && in_array($table, ['clients', 'invoices', 'subscriptions', 'quotes', 'client_users'], true) && !rpHas($pdo, $s, 'clients.manage') && !rpCanFinance($pdo, $s)) rpDeny();
    return $rec;
}

/* ────────────────────────────── CLIENT ────────────────────────────── */

function rpClientInfo(PDO $pdo, array $s) {
    static $c = null;
    if ($c !== null) return $c;
    $st = $pdo->prepare("SELECT id, name FROM clients WHERE id = ? LIMIT 1");
    $st->execute([(string)$s['client_id']]);
    return $c = ($st->fetch(PDO::FETCH_ASSOC) ?: ['id' => (string)$s['client_id'], 'name' => '']);
}

/** Extra WHERE (and binds) so a client's query only touches its own company's rows; null = not allowed at all. */
function rpClientWhere(PDO $pdo, array $s, $table, array &$bind) {
    $b = [];
    $w = rpClientWhereInner($pdo, $s, $table, $b);
    if ($w !== null) foreach ($b as $k => $v) if (strpos($w, $k) !== false) $bind[$k] = $v; // only binds the query really uses
    return $w;
}
function rpClientWhereInner(PDO $pdo, array $s, $table, array &$bind) {
    $cl = rpClientInfo($pdo, $s);
    $cols = rpColumns($pdo, $table);
    $bind[':rp_cid'] = $cl['id'];
    if (in_array($table, ['app_settings', 'branding_assets', 'role_permissions'], true)) return '1=1';
    if ($table === 'clients') return '`id` = :rp_cid';
    if ($table === 'team_members') return '1=1'; // names/avatars for display; filtered to safe columns below
    if (in_array($table, ['notifications', 'notification_prefs', 'push_subscriptions'], true)) {
        $bind[':rp_me'] = (string)$s['email'];
        return in_array('recipient_email', $cols, true) ? '`recipient_email` = :rp_me' : (in_array('user_email', $cols, true) ? '`user_email` = :rp_me' : null);
    }
    if (in_array('client_id', $cols, true)) {
        if (in_array('client_name', $cols, true) && $cl['name'] !== '') {
            $bind[':rp_cname'] = $cl['name'];
            return "(`client_id` = :rp_cid OR ((`client_id` IS NULL OR `client_id` = '') AND `client_name` = :rp_cname))";
        }
        return '`client_id` = :rp_cid';
    }
    if (in_array('post_id', $cols, true)) return "`post_id` IN (SELECT id FROM posts WHERE client_id = :rp_cid)";
    if (in_array('contact_report_id', $cols, true)) return "`contact_report_id` IN (SELECT id FROM contact_reports WHERE client_id = :rp_cid)";
    return null;
}

function rpClientFilterRows(array $rows, $table) {
    foreach ($rows as &$r) {
        if ($table === 'team_members') { $r = array_intersect_key($r, array_flip(['id','name','email','role','title','avatar_url','status'])); continue; }
        if ($table === 'clients') unset($r['notes'], $r['platform_credentials']);   // the team's internal notes about this client, and the saved platform logins
        if ($table === 'integrations') { $r = sfMaskCredentials($r); unset($r['webhook_url'], $r['config']); }   // the portal works with a stand-in, never the real tokens
        $re = in_array($table, ['app_settings', 'branding_assets'], true) ? '/key|token|secret|password|smtp|credential|webhook/i' : '/password|token|secret|api_key|smtp|salary/i';
        foreach (array_keys($r) as $k) if (preg_match($re, $k)) unset($r[$k]);
        if ($table === 'app_settings') $r = sfStripNestedSecrets($r);
    }
    unset($r);
    return $rows;
}

/** A client may only write records of its own company. */
function rpClientCheckWrite(PDO $pdo, array $s, $table, $method, $id, array $rec) {
    if (in_array($table, ['team_members', 'role_permissions', 'app_settings', 'payroll_runs', 'expenses', 'payments', 'subscription_payments',
        'outstanding_liabilities', 'outstanding_payments', 'finance_client_notes', 'clients', 'integrations', 'leave_requests', 'leave_credit_events', 'attendance_records', 'auth_sessions', 'auth_attempts'], true)) rpDeny();
    if (in_array($table, ['notifications', 'activity_logs', 'email_logs'], true) && $method === 'POST') return $rec;
    if ($table === 'push_subscriptions' && $method === 'POST') {   // phone notifications on this client's own device
        $st = $pdo->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE endpoint = ?"); $st->execute([(string)($rec['endpoint'] ?? '')]);
        if ((string)($rec['endpoint'] ?? '') === '' || (int)$st->fetchColumn()) return [];      // this device is already saved (maybe for a team member): leave it
        $rec['user_email'] = (string)$s['email'];
        return $rec;
    }
    $cl = rpClientInfo($pdo, $s);
    $bind = [];
    $where = rpClientWhere($pdo, $s, $table, $bind);
    if ($where === null) rpDeny();
    $cols = rpColumns($pdo, $table);
    if ($method === 'POST') {
        if (in_array('client_id', $cols, true)) { $rec['client_id'] = $cl['id']; if (in_array('client_name', $cols, true) && empty($rec['client_name'])) $rec['client_name'] = $cl['name']; }
        elseif (in_array('post_id', $cols, true)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE id = ? AND client_id = ?");
            $st->execute([(string)($rec['post_id'] ?? ''), $cl['id']]);
            if (!(int)$st->fetchColumn()) rpDeny();
        } elseif (in_array('contact_report_id', $cols, true)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM contact_reports WHERE id = ? AND client_id = ?");
            $st->execute([(string)($rec['contact_report_id'] ?? ''), $cl['id']]);
            if (!(int)$st->fetchColumn()) rpDeny();
        }
        return $rec;
    }
    // PATCH / DELETE: the existing row must be theirs.
    $bind[':rp_id'] = $id;
    $st = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE `id` = :rp_id AND $where");
    $st->execute($bind);
    if (!(int)$st->fetchColumn()) rpDeny();
    unset($rec['client_id'], $rec['client_name']);
    if ($table === 'client_users') unset($rec['role'], $rec['status']);
    return $rec;
}
