<?php
declare(strict_types=1);

/* System roles and who may do what.

   Super Admin   The system's own default administrator account (users.is_super). Belongs to
                 no employee, so it outlasts any administration. Can do everything, including
                 giving or removing every role below. It can't be demoted or removed here.
   Developer     The system's developers (e.g. while it's being built). The same clearance as the
                 Super Admin, but only the Super Admin gives or removes it: the Office Head and HR Head
                 can't. Like everyone else, developers don't decide their own requests or change their own role.
   Office Head   Whoever holds the Chief Statistical Specialist (CSS) position: one person. Full HR
                 work, and gives or removes every role below, including HR Head. Hands the role to a
                 successor who already has the Admin / HR or HR Head role with "Hand over Office Head", or
                 steps down without one. While the seat is empty, the Super Admin or a Developer appoints one.

   The Super Admin is a fail-safe: nothing shown to anyone else mentions it, and its own
   rows are left out of the role lists, role histories and System log they see.
   HR Head       One employee at a time. Full HR work (views Special Orders and COEs without editing them), and gives or removes the Admin,
                 Secretary and Temporary roles. Hands HR Head over with "Transfer".
   Admin         Employees doing HR work: everything HR does, but no role changes. Views Special Orders and COEs
                 without editing them (DOCUMENT_VIEW_ONLY_ROLES).
   Secretary     Prepares COEs and Special Orders: generate, print, upload the signed copy, send.
   Temporary     Like Secretary, with an end date (e.g. OJT trainees in HR). Stops by itself.
   Employee      Everyone else: only their own records.

   An employee who holds a role still signs in with their own employee login. They switch
   between "My workspace" (their own records, as any employee) and "HR workspace" (the HR
   screens, limited to their role). Nobody can approve, decide or issue their own requests,
   and nobody can change their own role. */

/* The Office Head role isn't given by hand: it belongs to whoever holds this position (one person). */
const OFFICE_HEAD_POSITION = 'Chief Statistical Specialist';

const STAFF_ROLES = ['developer', 'office_head', 'hr_head', 'admin', 'secretary', 'temporary'];
const STAFF_ROLE_LABELS = [
    'super' => 'Super Admin', 'developer' => 'Developer', 'office_head' => 'Office Head', 'hr_head' => 'HR Head', 'admin' => 'Admin / HR',
    'secretary' => 'Secretary', 'temporary' => 'Temporary access', '' => 'Employee',
];
const STAFF_ROLE_HINTS = [
    'developer' => 'Develops and manages the system: the same access as the Super Admin, including every role change. Only the Super Admin gives or removes it.',
    'office_head' => 'Comes with the Chief Statistical Specialist (CSS) position, which only one person can hold. Full HR access, approves HR Head transfers, and gives or removes every role below, including HR Head.',
    'hr_head' => 'Full HR access, and gives or removes the Admin, Secretary and Temporary roles. Views Special Orders and COEs but can’t edit them. Only one person at a time.',
    'admin' => 'Full HR access: employees, attendance, time off, COE, Special Orders, reports and settings. Views Special Orders and COEs but can’t edit them, and can’t change roles.',
    'secretary' => 'Prepares COEs and Special Orders: generate, print, upload the signed copy and send, and reopen a sent one. No approvals.',
    'temporary' => 'Same as Secretary, except reopening a sent COE or Special Order, until the end date (e.g. OJT trainees). Switches off automatically.',
    '' => 'Only their own records.',
];
// Pages the Secretary and Temporary roles can open in the HR workspace.
const DOCUMENT_ROLE_PAGES = ['coe-requests', 'coe-certificate', 'special-orders', 'special-order-edit', 'special-order-print',
    'special-order-file', 'messages', 'message', 'message-file', 'messenger', 'messenger-file', 'help', 'work-calendar', 'preferences'];
// What they can do there: document work only.
const DOCUMENT_ROLE_ACTIONS = ['specialorder.generate', 'specialorder.numbering', 'specialorder.update', 'specialorder.email', 'specialorder.sign', 'signedcopy.reopen',
    'coe.update', 'coe.send', 'coe.verify', 'message.send', 'password.change', 'username.change', 'profile.photo', 'profile.photo.remove', 'workspace.switch'];

// Roles that open Special Orders and COEs without editing them. To let a role edit again, take it out of this list (to be confirmed with HR).
const DOCUMENT_VIEW_ONLY_ROLES = ['hr_head', 'admin'];
// What counts as editing. Verifying and declining a request stay allowed; the signed copy is sent by the employee who asked (signed_copy_refusal).
const DOCUMENT_EDIT_ACTIONS = ['specialorder.generate', 'specialorder.update', 'specialorder.numbering', 'coe.update'];

/* Why this person can't edit Special Orders and COEs in the HR workspace, or '' when they can. */
function document_view_only(array $user): string
{
    if (!in_array(staff_level($user), DOCUMENT_VIEW_ONLY_ROLES, true)) return '';
    return 'Your role (' . STAFF_ROLE_LABELS[staff_level($user)] . ') can view Special Orders and COEs but not edit them. Ask the Secretary to make changes.';
}

/* The signed copy of a COE or Special Order is sent (scanned or uploaded) by the employee who requested it, from their own
   workspace, once. The roles that prepare these documents can send it too; the view-only roles can't.
   Why this person can't send request $id's signed copy, or '' when they can. */
const SIGNED_COPY_ACTIONS = ['specialorder.sign' => 'id', 'coe.send' => 'requestId']; // action => the field with the request
function signed_copy_refusal(array $user, int $id): string
{
    $r = q("SELECT emp_id, so_group_id, coe_document_id, signed_at FROM employee_requests WHERE id = ? AND request_type IN ('coe', 'special_order')", [$id])->fetch();
    if (!$r) return 'That request no longer exists.';
    if (is_admin($user)) return document_view_only($user) === '' ? '' : 'The employee who requested it sends the signed copy, from their own workspace.';
    // Someone added to a group Special Order has a row of their own (so_group_id), but didn't request it.
    if ($r['so_group_id'] || (int) $r['emp_id'] !== (int) ($user['employeeId'] ?? 0)) return 'Only the employee who requested it can send the signed copy.';
    return $r['signed_at'] || $r['coe_document_id'] ? 'The signed copy was already sent. If it’s the wrong file, ask the Secretary or the Office Head to reopen the request.' : '';
}

/* Reopening an archived COE or Special Order whose signed copy was a mistake (act_signed_copy_reopen): the Office Head
   and the Secretary, besides the Super Admin and Developers, who can do everything. */
const SIGNED_COPY_REOPEN_ROLES = ['super', 'developer', 'office_head', 'secretary'];
function can_reopen_signed_copy(array $user): bool
{
    return in_array(staff_level($user), SIGNED_COPY_REOPEN_ROLES, true);
}

function ensure_staff_roles(): void
{
    static $checked = false;
    if ($checked) return;
    ensure_account_columns();
    $columns = array_flip(q('SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?', [DB_NAME, 'users'])->fetchAll(PDO::FETCH_COLUMN));
    $add = [];
    if (!isset($columns['is_super'])) $add[] = 'ADD COLUMN is_super TINYINT(1) NOT NULL DEFAULT 0';
    if (!isset($columns['staff_role'])) $add[] = 'ADD COLUMN staff_role VARCHAR(20) NULL';
    if (!isset($columns['staff_role_until'])) $add[] = 'ADD COLUMN staff_role_until DATE NULL';
    if ($add) {
        try {
            q('ALTER TABLE users ' . implode(', ', $add));
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1060) throw $e; // added by a request running at the same time
        }
    }
    // The Super Admin is the default "admin" account; without one, the oldest administrator account.
    // Exactly one account holds it, so it moves back to "admin" if another account had it.
    $superId = (int) (q("SELECT id FROM users WHERE username = ? AND account_role = 'admin'", [DEFAULT_ADMIN_USERNAME])->fetchColumn()
        ?: q("SELECT MIN(id) FROM users WHERE account_role = 'admin'")->fetchColumn());
    if ($superId && q('SELECT COUNT(*) FROM users WHERE is_super <> (id = ?)', [$superId])->fetchColumn()) {
        q('UPDATE users SET is_super = (id = ?)', [$superId]);
    }
    // Check first: CREATE TABLE commits an open transaction (db_table_exists).
    if (!db_table_exists('role_changes')) q("CREATE TABLE role_changes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        from_role VARCHAR(20) NULL,
        to_role VARCHAR(20) NULL,
        until_date DATE NULL,
        changed_by INT NULL,
        changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_role_changes_user (user_id)
    )");
    if (!db_table_exists('role_transfer_requests')) q("CREATE TABLE role_transfer_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        from_user_id INT NOT NULL,
        to_user_id INT NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_by INT NULL,
        decided_at DATETIME NULL,
        INDEX idx_role_transfer_status (status)
    )");
    $checked = true;
    sync_office_head();
}

/* The role an account holds right now: '' when none, or when Temporary access has ended. */
function effective_staff_role(?string $role, ?string $until): string
{
    if (!in_array($role, STAFF_ROLES, true)) return '';
    if ($role === 'temporary' && ($until === null || $until < date('Y-m-d'))) return '';
    return $role;
}

/* The level of the signed-in user, as current_user() returns them. */
function staff_level(array $user): string
{
    if (($user['accountRole'] ?? '') !== 'admin') return '';
    if (!empty($user['isSuper'])) return 'super';
    return $user['staffRole'] ?? 'admin'; // a standalone administrator account from before roles existed counts as Admin
}

function can_manage_roles(array $user): bool
{
    return in_array(staff_level($user), ['super', 'developer', 'office_head', 'hr_head'], true);
}

/* Full HR work (everything but role changes): Super Admin, Developer, Office Head, HR Head and Admin. */
function has_full_hr_access(array $user): bool
{
    return in_array(staff_level($user), ['super', 'developer', 'office_head', 'hr_head', 'admin'], true);
}

/* Secretary or Temporary in the HR workspace: COE and Special Order documents only. */
function is_document_role(array $user): bool
{
    return in_array(staff_level($user), ['secretary', 'temporary'], true);
}

function staff_page_allowed(array $user, string $page): bool
{
    return !is_document_role($user) || in_array($page, DOCUMENT_ROLE_PAGES, true);
}

/* Checks a write made in the HR workspace. Super Admin may do anything; everyone else is held to
   their role, may not change roles unless HR Head, and may not decide their own requests. */
function authorize_staff_action(string $action, array &$in, array $user): void
{
    $level = staff_level($user);
    if ($action === 'admin.create') {
        // One Super Admin only; everyone else with HR access is an employee given a role.
        fail('New administrators are employees given a role. Open their Personal Data Sheet and use System access on its Employment & access tab.', 403);
    }
    if ($level === 'super') return;
    if ($action === 'profile.save' && !empty($user['staffRole'])) {
        fail('Your name and position come from your employee record. Ask HR to update them there.', 403);
    }
    if ($action === 'employee.save' && array_key_exists('title', $in)) office_head_position_guard($in, $level);
    $self = (int) ($user['selfEmployeeId'] ?? 0);
    if ($action === 'role.stepdown') return; // anyone may give up their own role (act_role_stepdown checks it)
    if ($level === 'developer') { // Super Admin clearance, but still not over their own requests (act_role_set checks the Developer role itself)
        if ($self) block_own_request_decision($action, $in, $self);
        return;
    }
    if (in_array($action, ['role.office.handover', 'role.office.stepdown'], true)) return; // act_office_handover / act_office_stepdown check who
    if ($action === 'role.transfer.decide') {
        if ($level !== 'office_head') fail('Only the Office Head can approve an HR Head transfer.', 403);
        return;
    }
    if (in_array($action, ['role.set', 'role.transfer', 'role.transfer.cancel'], true)) {
        if (!in_array($level, ['office_head', 'hr_head'], true)) fail('Only the Office Head or the HR Head can change roles.', 403);
        return; // act_role_set / act_role_transfer check the details
    }
    if (is_document_role($user) && !in_array($action, DOCUMENT_ROLE_ACTIONS, true)) {
        fail('Your role (' . STAFF_ROLE_LABELS[$level] . ') can prepare COEs and Special Orders only. Ask the HR Head for anything else.', 403);
    }
    if (in_array($action, DOCUMENT_EDIT_ACTIONS, true) && ($viewOnly = document_view_only($user)) !== '') fail($viewOnly, 403);
    if (isset(SIGNED_COPY_ACTIONS[$action]) && ($refusal = signed_copy_refusal($user, (int) ($in[SIGNED_COPY_ACTIONS[$action]] ?? 0))) !== '') fail($refusal, 403);
    // A login reset would let someone sign in as that person, and offboarding ends their access:
    // only allowed on people ranked below you.
    $targets = ['account.create' => 'empId', 'account.password' => 'empId', 'account.remove' => 'empId',
        'employee.status' => 'id', 'employee.delete' => 'id'];
    if (isset($targets[$action])) {
        $targetRole = employee_staff_role((int) ($in[$targets[$action]] ?? 0))['role'] ?? '';
        if ($targetRole !== '' && staff_rank($targetRole) >= staff_rank($level)) {
            fail('This person is ' . STAFF_ROLE_LABELS[$targetRole] . '. Only someone ranked above them can change their login or employment status.', 403);
        }
    }
    if ($self) block_own_request_decision($action, $in, $self, decides_own_requests($user));
}

/* The Office Head, HR Head and Developers give up their role before their account can be made inactive, whoever asks
   (act_employee_status): '' when the role doesn't hold it back. Admin / HR and below can be made inactive directly. */
function role_blocks_inactive(string $role): string
{
    $how = [
        'office_head' => 'They hand over the role or step down first.',
        'hr_head' => 'They transfer the role or step down first, or someone above them changes it with Change role.',
        'developer' => 'They step down first, or the Super Admin removes the role with Change role.',
    ][$role] ?? '';
    return $how === '' ? '' : 'This person is still ' . ($role === 'developer' ? 'a ' : 'the ') . STAFF_ROLE_LABELS[$role] . ', so their account can’t be made inactive. ' . $how;
}

function staff_rank(string $role): int
{
    return ['super' => 5, 'developer' => 5, 'office_head' => 4, 'hr_head' => 3, 'admin' => 2, 'secretary' => 1, 'temporary' => 1][$role] ?? 0;
}

/* Nobody approves, decides or issues their own request, or edits their own employment record. */
/* The Office Head (whoever holds the CSS position) has nobody above them in the office, so they decide their own
   requests (leave, Special and Travel Orders, attendance corrections), and are
   notified of them like anyone else's. They also edit their own employee record (block_own_request_decision); their own attendance, DTR, employment status and
   login still go to someone else. */
const OWN_REQUEST_DECISIONS = ['leave.decide', 'leave.create', 'employee.request.decide', 'correction.decide'];
function decides_own_requests(?array $user): bool
{
    return $user !== null && staff_level($user) === 'office_head';
}

function block_own_request_decision(string $action, array $in, int $self, bool $ownRequestsAllowed = false): void
{
    if ($ownRequestsAllowed && in_array($action, OWN_REQUEST_DECISIONS, true)) return;
    $id = (int) ($in['id'] ?? 0);
    $owner = null;
    $what = '';
    switch ($action) {
        case 'leave.decide':
            $owner = q('SELECT emp_id FROM leave_requests WHERE id = ?', [$id])->fetchColumn();
            $what = 'your own leave';
            break;
        case 'leave.credits.save': case 'coc.add': case 'leave.balance.adjust': // nobody sets their own leave credits
            if ((int) ($in['empId'] ?? 0) === $self) fail('You can’t change your own leave credits. Another HR administrator will.', 403);
            return;
        case 'coc.delete':
            if ((int) q('SELECT emp_id FROM coc_batches WHERE id = ?', [(int) ($in['id'] ?? 0)])->fetchColumn() === $self) fail('You can’t change your own leave credits. Another HR administrator will.', 403);
            return;
        case 'leave.create':
            if ((int) ($in['empId'] ?? 0) === $self && !empty($in['approveNow'])) {
                fail('You can’t approve your own leave. Request it from My workspace; another administrator will decide it.', 403);
            }
            return;
        case 'employee.request.decide':
            $owner = q('SELECT emp_id FROM employee_requests WHERE id = ?', [$id])->fetchColumn();
            $what = 'your own Special or Travel Order';
            break;
        case 'correction.decide':
            $owner = q('SELECT emp_id FROM attendance_corrections WHERE id = ?', [$id])->fetchColumn();
            $what = 'your own attendance correction';
            break;
        case 'attendance.set':
            if ((int) ($in['empId'] ?? 0) === $self) fail('You can’t change your own attendance. Send a correction from My workspace instead.', 403);
            return;
        case 'dtr.edit':
            if ((int) ($in['empId'] ?? 0) === $self) fail('You can’t edit your own DTR. Send a correction from My attendance; another administrator will review it.', 403);
            return;
        case 'employee.save':
            // The Office Head keeps their own details up to date (no one is above them in the office). Their CSS
            // position still changes only by handing over the role (office_head_position_guard).
            if ($ownRequestsAllowed) return;
            if ((int) ($in['id'] ?? 0) === $self) fail('You can’t change your own employee record. Ask another administrator.', 403);
            return;
        case 'employee.status':
        case 'employee.delete':
            if ((int) ($in['id'] ?? 0) === $self) fail('You can’t change your own employee record. Ask another administrator.', 403);
            return;
        case 'account.create':
        case 'account.password':
        case 'account.remove':
            if ((int) ($in['empId'] ?? 0) === $self) fail('You can’t change your own login here. Use Settings to change your password.', 403);
            return;
        default:
            return;
    }
    if ($owner !== false && $owner !== null && (int) $owner === $self) {
        fail('You can’t decide ' . $what . '. Another administrator has to do it.', 403);
    }
}

function role_account_for_employee(int $empId): array
{
    $account = q("SELECT u.id, u.staff_role, u.staff_role_until, e.status, e.first_name, e.last_name FROM users u JOIN employees e ON e.id = u.employee_id
                  WHERE u.employee_id = ? AND u.account_role = 'employee'", [$empId])->fetch();
    if (!$account) fail('This employee has no login yet. Give them one under Sign-in access first, then choose their role.', 422);
    if ($account['status'] !== 'Active') fail('Only active employees can be given a role.', 422);
    return $account;
}

function record_role_change(int $userId, ?string $from, ?string $to, ?string $until, int $by): void
{
    q('INSERT INTO role_changes (user_id, from_role, to_role, until_date, changed_by) VALUES (?, ?, ?, ?, ?)', [$userId, $from ?: null, $to ?: null, $until, $by ?: null]);
}

function act_role_set(array $in, array $user): array
{
    ensure_staff_roles();
    $level = staff_level($user);
    if (!can_manage_roles($user)) fail('Only the Office Head or the HR Head can change roles.', 403);
    $empId = int_in($in, 'empId');
    $role = (string) ($in['role'] ?? '');
    if ($role !== '' && !in_array($role, STAFF_ROLES, true)) fail('Choose a valid role.', 422, 'role');
    if ($empId === (int) ($user['selfEmployeeId'] ?? 0)) fail('You can’t change your own role.', 403);
    $account = role_account_for_employee($empId);
    $current = effective_staff_role($account['staff_role'], $account['staff_role_until']);
    // Each level manages only the levels below it.
    if ($current === 'office_head') fail('The Office Head role comes with the ' . OFFICE_HEAD_POSITION . ' position. Change their position to change it.', 403);
    if ($role === 'office_head') fail('The Office Head role comes with the ' . OFFICE_HEAD_POSITION . ' position. Give them that position instead.', 403, 'role');
    if (($role === 'developer' || $current === 'developer') && $level !== 'super') fail('Only the Super Admin can give or remove the Developer role.', 403, $role === 'developer' ? 'role' : null);
    if ($level === 'hr_head') {
        if ($role === 'hr_head') fail('To make someone HR Head, use Transfer HR Head. You become an Admin.', 403, 'role');
        if ($current === 'hr_head') fail('Only the Office Head can change the HR Head’s role.', 403);
    }
    $until = null;
    if ($role === 'temporary') {
        $until = date_in($in, 'until', true, 'End date');
        if ($until < date('Y-m-d')) fail('The end date can’t be in the past.', 422, 'until');
    }
    db()->beginTransaction();
    // A role change for either person (or a new HR Head) makes a waiting HR Head transfer moot.
    q("UPDATE role_transfer_requests SET status = 'cancelled', decided_by = ?, decided_at = NOW()
        WHERE status = 'pending' AND (? OR from_user_id = ? OR to_user_id = ?)", [$user['id'], (int) ($role === 'hr_head'), $account['id'], $account['id']]);
    if ($role === 'hr_head') {
        // Only one HR Head: the one before becomes an Admin.
        foreach (q('SELECT id FROM users WHERE staff_role = ? AND id <> ?', [$role, $account['id']])->fetchAll(PDO::FETCH_COLUMN) as $previous) {
            q("UPDATE users SET staff_role = 'admin', staff_role_until = NULL WHERE id = ?", [$previous]);
            record_role_change((int) $previous, $role, 'admin', null, (int) $user['id']);
        }
    }
    q('UPDATE users SET staff_role = ?, staff_role_until = ? WHERE id = ?', [$role ?: null, $until, $account['id']]);
    record_role_change((int) $account['id'], $current, $role, $until, (int) $user['id']);
    db()->commit();
    return ['name' => $account['first_name'] . ' ' . $account['last_name'], 'role' => STAFF_ROLE_LABELS[$role]];
}

/* Someone gives up their own role (the Office Head uses act_office_stepdown instead). The HR Head may stay on
   as Admin / HR or go back to employee access, which leaves the HR Head seat empty; a Developer may also keep
   Admin / HR; everyone else goes back to employee access. */
const SELF_STEPDOWN_TO = ['developer' => ['admin', ''], 'hr_head' => ['admin', ''], 'admin' => [''], 'secretary' => [''], 'temporary' => ['']];
function act_role_stepdown(array $in, array $user): array
{
    ensure_staff_roles();
    $level = staff_level($user);
    $self = (int) ($user['selfEmployeeId'] ?? 0);
    if (!$self || !isset(SELF_STEPDOWN_TO[$level])) fail('You have no role to step down from here.', 403);
    $to = (string) ($in['role'] ?? '');
    if (!in_array($to, SELF_STEPDOWN_TO[$level], true)) fail('Choose what you keep after stepping down.', 422, 'role');
    db()->beginTransaction();
    q("UPDATE role_transfer_requests SET status = 'cancelled', decided_by = ?, decided_at = NOW() WHERE status = 'pending' AND (from_user_id = ? OR to_user_id = ?)", [$user['id'], $user['id'], $user['id']]);
    q('UPDATE users SET staff_role = ?, staff_role_until = NULL WHERE id = ?', [$to ?: null, $user['id']]);
    record_role_change((int) $user['id'], $level, $to, null, (int) $user['id']);
    db()->commit();
    return ['from' => STAFF_ROLE_LABELS[$level], 'role' => STAFF_ROLE_LABELS[$to]];
}

/* The HR Head asks to hand the role to an Admin. It waits for the Office Head or the Super Admin:
   on approval the Admin becomes HR Head and the HR Head becomes an Admin. */
function act_role_transfer(array $in, array $user): array
{
    ensure_staff_roles();
    if (staff_level($user) !== 'hr_head') fail('Only the HR Head can transfer the role.', 403);
    $account = role_account_for_employee(int_in($in, 'empId'));
    if ((int) $account['id'] === (int) $user['id']) fail('You are already the HR Head.', 422);
    if (effective_staff_role($account['staff_role'], $account['staff_role_until']) !== 'admin') {
        fail('HR Head can only be transferred to someone who already has the Admin role.', 422);
    }
    if (pending_role_transfer()) fail('A transfer is already waiting for approval. Cancel it first to choose someone else.', 409);
    q('INSERT INTO role_transfer_requests (from_user_id, to_user_id) VALUES (?, ?)', [$user['id'], $account['id']]);
    return ['name' => $account['first_name'] . ' ' . $account['last_name']];
}

function act_role_transfer_cancel(array $in, array $user): array
{
    ensure_staff_roles();
    $pending = pending_role_transfer();
    if (!$pending || $pending['fromUserId'] !== (int) $user['id']) fail('There is no transfer of yours waiting for approval.', 404);
    q("UPDATE role_transfer_requests SET status = 'cancelled', decided_by = ?, decided_at = NOW() WHERE id = ?", [$user['id'], $pending['id']]);
    return ['name' => $pending['toName']];
}

function act_role_transfer_decide(array $in, array $user): array
{
    ensure_staff_roles();
    if (!in_array(staff_level($user), ['super', 'developer', 'office_head'], true)) fail('Only the Office Head can approve an HR Head transfer.', 403);
    $status = (string) ($in['status'] ?? '');
    if (!in_array($status, ['approved', 'rejected'], true)) fail('Choose approve or decline.', 422);
    $pending = pending_role_transfer();
    if (!$pending || $pending['id'] !== int_in($in, 'id')) fail('This transfer was already decided or cancelled.', 409);
    if ($status === 'approved') {
        $from = q('SELECT staff_role, staff_role_until FROM users WHERE id = ?', [$pending['fromUserId']])->fetch();
        $to = q("SELECT u.staff_role, u.staff_role_until, e.status FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ?", [$pending['toUserId']])->fetch();
        if (!$from || effective_staff_role($from['staff_role'], $from['staff_role_until']) !== 'hr_head'
            || !$to || $to['status'] !== 'Active' || effective_staff_role($to['staff_role'], $to['staff_role_until']) !== 'admin') {
            q("UPDATE role_transfer_requests SET status = 'cancelled', decided_by = ?, decided_at = NOW() WHERE id = ?", [$user['id'], $pending['id']]);
            fail('Their roles changed since the request, so it was cancelled. Change roles from the person’s Personal Data Sheet (Employment & access) instead.', 409);
        }
    }
    db()->beginTransaction();
    q('UPDATE role_transfer_requests SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?', [$status, $user['id'], $pending['id']]);
    if ($status === 'approved') {
        q("UPDATE users SET staff_role = 'hr_head', staff_role_until = NULL WHERE id = ?", [$pending['toUserId']]);
        q("UPDATE users SET staff_role = 'admin', staff_role_until = NULL WHERE id = ?", [$pending['fromUserId']]);
        record_role_change($pending['toUserId'], 'admin', 'hr_head', null, (int) $user['id']);
        record_role_change($pending['fromUserId'], 'hr_head', 'admin', null, (int) $user['id']);
    }
    db()->commit();
    return ['name' => $pending['toName'], 'from' => $pending['fromName']];
}

/* The HR Head transfer waiting for approval, if any (there is at most one). */
function pending_role_transfer(): ?array
{
    ensure_staff_roles();
    $r = q("SELECT t.id, t.from_user_id, t.to_user_id, t.requested_at,
                   fe.id AS from_emp, CONCAT(fe.first_name, ' ', fe.last_name) AS from_name,
                   te.id AS to_emp, CONCAT(te.first_name, ' ', te.last_name) AS to_name
              FROM role_transfer_requests t
              JOIN users fu ON fu.id = t.from_user_id LEFT JOIN employees fe ON fe.id = fu.employee_id
              JOIN users tu ON tu.id = t.to_user_id LEFT JOIN employees te ON te.id = tu.employee_id
             WHERE t.status = 'pending' ORDER BY t.id DESC LIMIT 1")->fetch();
    if (!$r) return null;
    return ['id' => (int) $r['id'], 'fromUserId' => (int) $r['from_user_id'], 'toUserId' => (int) $r['to_user_id'],
        'fromEmpId' => (int) $r['from_emp'], 'toEmpId' => (int) $r['to_emp'], 'fromName' => (string) $r['from_name'],
        'toName' => (string) $r['to_name'], 'requestedAt' => $r['requested_at']];
}

/* Everyone holding a role now, for the Roles & access card. */
function staff_role_holders(): array
{
    ensure_staff_roles();
    $rows = q("SELECT u.id, u.username, u.display_name, u.account_role, u.is_super, u.staff_role, u.staff_role_until, u.employee_id,
                      e.first_name, e.last_name, e.title, e.status
                 FROM users u LEFT JOIN employees e ON e.id = u.employee_id
                WHERE u.account_role = 'admin' OR u.staff_role IS NOT NULL
                ORDER BY u.is_super DESC, FIELD(u.staff_role, 'developer', 'office_head', 'hr_head', 'admin', 'secretary', 'temporary'), e.last_name, u.display_name")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        if ($r['account_role'] === 'admin') {
            $role = $r['is_super'] ? 'super' : 'admin';
            $name = $r['display_name'];
        } else {
            $role = effective_staff_role($r['staff_role'], $r['staff_role_until']);
            $name = $r['first_name'] . ' ' . $r['last_name'];
        }
        $expired = $r['account_role'] !== 'admin' && $role === '' && $r['staff_role'] === 'temporary';
        $out[] = ['userId' => (int) $r['id'], 'empId' => $r['employee_id'] ? (int) $r['employee_id'] : null, 'name' => $name,
            'title' => $r['title'] ?? 'Administrator account', 'role' => $expired ? 'temporary' : $role, 'until' => $r['staff_role_until'],
            'expired' => $expired, 'standalone' => $r['account_role'] === 'admin', 'username' => $r['username']];
    }
    return $out;
}

/* One employee's role, for their profile: [role, until, history]. */
function employee_staff_role(int $empId): ?array
{
    ensure_staff_roles();
    $u = q("SELECT id, staff_role, staff_role_until FROM users WHERE employee_id = ? AND account_role = 'employee'", [$empId])->fetch();
    if (!$u) return null;
    $history = q("SELECT c.from_role, c.to_role, c.until_date, c.changed_at, COALESCE(CONCAT(e.first_name, ' ', e.last_name), b.display_name) AS by_name, COALESCE(b.is_super, 0) AS by_super
                    FROM role_changes c LEFT JOIN users b ON b.id = c.changed_by LEFT JOIN employees e ON e.id = b.employee_id
                   WHERE c.user_id = ? ORDER BY c.changed_at DESC, c.id DESC LIMIT 6", [$u['id']])->fetchAll();
    return ['userId' => (int) $u['id'], 'role' => effective_staff_role($u['staff_role'], $u['staff_role_until']),
        'stored' => (string) $u['staff_role'], 'until' => $u['staff_role_until'], 'history' => $history];
}

/* SQL condition (users table aliased u): the account may use the HR screens. */
const STAFF_ACCESS_SQL = "(u.account_role = 'admin' OR (u.account_role = 'employee' AND (u.staff_role IN ('developer', 'office_head', 'hr_head', 'admin', 'secretary')
    OR (u.staff_role = 'temporary' AND u.staff_role_until >= CURDATE()))))";

/* "HR workspace" / "My workspace" for an employee who holds a role. */
function act_workspace_switch(array $in, array $user): array
{
    if (empty($user['staffRole'])) fail('Your account has no HR workspace.', 403);
    $_SESSION['workspace'] = one_of((string) ($in['to'] ?? ''), ['hr', 'self'], 'Workspace');
    return ['to' => $_SESSION['workspace']];
}

/* Views: false when the signed-in HR user is the person who filed the request (they can't decide
   their own), or holds a document-only role. authorize_staff_action enforces the same on submit. */
function decision_allowed(int $empId): bool
{
    static $user = false;
    if ($user === false) $user = current_user();
    if (!$user) return false;
    if (is_document_role($user)) return false;
    $self = (int) ($user['selfEmployeeId'] ?? 0);
    return !$self || $self !== $empId || decides_own_requests($user);
}

/* Giving someone the CSS position makes them Office Head, so only the role managers may; taking it
   away from the Office Head is the Super Admin's (the person ranked above them). */
function office_head_position_guard(array $in, string $level): void
{
    $id = (int) ($in['id'] ?? 0);
    $old = $id ? (string) q('SELECT title FROM employees WHERE id = ?', [$id])->fetchColumn() : '';
    $new = trim((string) $in['title']);
    if ($old === OFFICE_HEAD_POSITION && $new !== OFFICE_HEAD_POSITION) {
        fail('This person is the ' . OFFICE_HEAD_POSITION . ', which makes them the Office Head. Their position changes only when they hand over the role to a successor (Hand over Office Head on the successor’s profile).', 403, 'title');
    }
    if ($new === OFFICE_HEAD_POSITION && $old !== OFFICE_HEAD_POSITION && !in_array($level, ['developer', 'office_head', 'hr_head'], true)) {
        fail('The ' . OFFICE_HEAD_POSITION . ' position makes the person Office Head. Only the Office Head or the HR Head can give it.', 403, 'title');
    }
}

/* Only one active employee may hold the CSS position (save_employee / act_employee_status). */
function assert_office_head_position_free(string $title, ?int $empId): void
{
    if ($title !== OFFICE_HEAD_POSITION) return;
    $other = q("SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE title = ? AND status = 'Active' AND id <> ? LIMIT 1", [$title, (int) $empId])->fetchColumn();
    if ($other) {
        fail($other . ' is already the ' . OFFICE_HEAD_POSITION . '. Only one person can hold this position. To pass it on, use Hand over Office Head on the successor’s profile.', 422, 'title');
    }
}

/* The Office Head role follows the CSS position: whoever holds it (active, with a login) has the role;
   anyone else who had it goes back to employee access. Runs once per request. */
function sync_office_head(): void
{
    $holders = q("SELECT u.id, u.staff_role FROM users u JOIN employees e ON e.id = u.employee_id
                  WHERE u.account_role = 'employee' AND e.status = 'Active' AND e.title = ?", [OFFICE_HEAD_POSITION])->fetchAll();
    $keep = count($holders) === 1 ? $holders[0] : null; // never two Office Heads, even with old duplicate data
    $keepId = $keep ? (int) $keep['id'] : 0;
    foreach (q("SELECT id FROM users WHERE staff_role = 'office_head' AND id <> ?", [$keepId])->fetchAll(PDO::FETCH_COLUMN) as $old) {
        q('UPDATE users SET staff_role = NULL, staff_role_until = NULL WHERE id = ?', [$old]);
        record_role_change((int) $old, 'office_head', null, null, 0);
    }
    if ($keep && $keep['staff_role'] !== 'office_head') {
        q("UPDATE users SET staff_role = 'office_head', staff_role_until = NULL WHERE id = ?", [$keepId]);
        q("UPDATE role_transfer_requests SET status = 'cancelled', decided_at = NOW() WHERE status = 'pending' AND (from_user_id = ? OR to_user_id = ?)", [$keepId, $keepId]);
        record_role_change($keepId, $keep['staff_role'], 'office_head', null, 0);
    }
}
/* Each employee's system access for the employee list: employee id => role ('' = employee only),
   or 'nologin' when they have no sign-in yet. Ended Temporary access counts as employee only. */
function employee_role_map(): array
{
    static $map = null;
    if ($map !== null) return $map;
    ensure_staff_roles();
    $map = [];
    foreach (q("SELECT employee_id, staff_role, staff_role_until FROM users WHERE account_role = 'employee' AND employee_id IS NOT NULL")->fetchAll() as $r) {
        $map[(int) $r['employee_id']] = effective_staff_role($r['staff_role'], $r['staff_role_until']);
    }
    return $map;
}

function employee_role_of(int $empId): string
{
    return employee_role_map()[$empId] ?? 'nologin';
}

/* The Role filter on the employee list. */
const EMPLOYEE_ROLE_FILTERS = [
    '' => 'All roles', 'hr' => 'Anyone with HR access', 'developer' => 'Developer', 'office_head' => 'Office Head', 'hr_head' => 'HR Head',
    'admin' => 'Admin / HR', 'secretary' => 'Secretary', 'temporary' => 'Temporary access',
    'employee' => 'Employee only', 'nologin' => 'No login yet',
];

function employee_role_matches(int $empId, string $filter): bool
{
    if ($filter === '' || !isset(EMPLOYEE_ROLE_FILTERS[$filter])) return true;
    $role = employee_role_of($empId);
    if ($filter === 'hr') return in_array($role, STAFF_ROLES, true);
    if ($filter === 'employee') return $role === '';
    return $role === $filter;
}

/* The current CSS (active employee in the Office Head position), if any. */
function office_head_employee(): ?array
{
    $e = q("SELECT * FROM employees WHERE title = ? AND status = 'Active' ORDER BY id LIMIT 1", [OFFICE_HEAD_POSITION])->fetch();
    return $e ?: null;
}

/* The Office Head hands the CSS position (and with it the Office Head role) to a successor who already does HR work
   (Admin / HR or HR Head): the successor becomes CSS, and the outgoing CSS either moves to another position or leaves.
   Only the Office Head hands over their own role. While the seat is empty (the CSS left or stepped down), the
   Super Admin or a Developer appoints the next one the same way. */
function act_office_handover(array $in, array $user): array
{
    ensure_staff_roles();
    $level = staff_level($user);
    $outgoing = office_head_employee();
    if ($outgoing && $level !== 'office_head') fail('Only the Office Head can hand over their role, to an Admin or the HR Head, or step down from it.', 403);
    if (!$outgoing && !in_array($level, ['super', 'developer'], true)) fail('Only the Super Admin or a Developer can appoint an Office Head while the seat is empty.', 403);
    if ($outgoing && (int) $outgoing['id'] !== (int) ($user['selfEmployeeId'] ?? 0)) fail('Only the Office Head can hand over their role.', 403);
    $successor = q('SELECT * FROM employees WHERE id = ?', [int_in($in, 'empId')])->fetch();
    if (!$successor || $successor['status'] !== 'Active') fail('Choose an active employee as the successor.', 422);
    if ($successor['title'] === OFFICE_HEAD_POSITION) fail(employee_name_of($successor) . ' is already the ' . OFFICE_HEAD_POSITION . '.', 422);
    if (!in_array(employee_staff_role((int) $successor['id'])['role'] ?? '', OFFICE_HEAD_SUCCESSOR_ROLES, true)) {
        fail('The Office Head role goes to someone who already does HR work: give ' . employee_name_of($successor) . ' the Admin / HR role first.', 422);
    }
    [$leaving, $nextTitle, $lastDay] = $outgoing ? office_head_next_step($in) : [false, '', null];
    db()->beginTransaction();
    if ($outgoing) office_head_move_out($outgoing, $leaving, $nextTitle, $lastDay);
    q("UPDATE employees SET title = ?, emp_type = 'Regular' WHERE id = ?", [OFFICE_HEAD_POSITION, $successor['id']]);
    sync_office_head();
    db()->commit();
    return ['name' => employee_name_of($successor), 'outgoing' => $outgoing ? employee_name_of($outgoing) : '', 'leaving' => $leaving, 'next' => $nextTitle, 'lastDay' => $lastDay];
}

/* The Office Head gives up the role without naming a successor: they move to another position or leave, and the
   seat stays empty until the Super Admin or a Developer appoints the next Office Head. */
function act_office_stepdown(array $in, array $user): array
{
    ensure_staff_roles();
    $outgoing = office_head_employee();
    if (staff_level($user) !== 'office_head' || !$outgoing || (int) $outgoing['id'] !== (int) ($user['selfEmployeeId'] ?? 0)) fail('Only the Office Head can step down from the role.', 403);
    [$leaving, $nextTitle, $lastDay] = office_head_next_step($in);
    db()->beginTransaction();
    office_head_move_out($outgoing, $leaving, $nextTitle, $lastDay);
    sync_office_head();
    db()->commit();
    return ['name' => employee_name_of($outgoing), 'leaving' => $leaving, 'next' => $nextTitle, 'lastDay' => $lastDay];
}

/* Roles a successor must already hold to be handed the Office Head role. */
const OFFICE_HEAD_SUCCESSOR_ROLES = ['admin', 'hr_head'];

/* The outgoing CSS's next step from the form: [leaving, new position, last working day]. */
function office_head_next_step(array $in): array
{
    $next = (string) ($in['nextPosition'] ?? '');
    if ($next === '__leave__') return [true, '', date_in($in, 'lastDay', true, 'Last working day')];
    $outgoing = office_head_employee();
    $choices = employee_position_options()[$outgoing['emp_type'] ?? ''] ?? [];
    if ($next === '' || $next === OFFICE_HEAD_POSITION || !isset($choices[$next])) fail('Choose the outgoing CSS’s new position, or that they are leaving.', 422, 'nextPosition');
    return [false, $next, null];
}

function office_head_move_out(array $outgoing, bool $leaving, string $nextTitle, ?string $lastDay): void
{
    if ($leaving) {
        q("UPDATE employees SET status = 'Offboarded', end_date = ? WHERE id = ?", [$lastDay, $outgoing['id']]);
        q('UPDATE employees SET manager_id = NULL WHERE manager_id = ?', [$outgoing['id']]);
        q("DELETE FROM leave_requests WHERE emp_id = ? AND status = 'pending'", [$outgoing['id']]);
    } else {
        q('UPDATE employees SET title = ? WHERE id = ?', [$nextTitle, $outgoing['id']]);
    }
}

function employee_name_of(array $row): string
{
    return trim($row['first_name'] . ' ' . $row['last_name']);
}
