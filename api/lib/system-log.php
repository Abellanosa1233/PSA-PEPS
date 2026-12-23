<?php
declare(strict_types=1);

/* System log: an append-only record of every change made in the system — who did it (and with
   which role), what they did in plain words, to whom, when, and from where. Approvals, declines,
   edits, deletions, role changes, sign-ins and blocked attempts all land here, so HR can trace
   any record back to the person responsible. Nothing in the system edits or deletes these rows.

   Recording happens around each action (index.php and api/index.php):
     system_log_snapshot()  before the action, for what it is about to change or delete
     system_log_record()    after it succeeds
     system_log_blocked()   when the action was refused for lack of permission
   Mail and chat messages are conversations, not records, and are not logged. */

const SYSTEM_LOG_SKIP = ['theme', 'workspace.switch', 'workspace.view', 'leave.preview', 'message.send', 'install', 'setup', 'leave.import.preview', 'leave.import.cancel', 'email.test', 'profile.notify.save'];

const SYSTEM_LOG_CATEGORIES = [
    'Leave', 'Special Orders', 'COE', 'Attendance', 'Employees', 'Accounts', 'Roles',
    'Recruitment', 'Calendar', 'Documents', 'HR requests', 'Reports', 'Settings', 'Sign-in',
];

function ensure_system_log(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE commits an open transaction, and the log is written as actions finish (db_table_exists).
    if (!db_table_exists('system_log')) q("CREATE TABLE system_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        user_id INT NULL,
        actor_name VARCHAR(160) NOT NULL,
        actor_role VARCHAR(60) NOT NULL,
        action VARCHAR(60) NOT NULL,
        category VARCHAR(30) NOT NULL,
        outcome VARCHAR(12) NOT NULL DEFAULT 'done',
        summary VARCHAR(600) NOT NULL,
        target_emp_id INT NULL,
        ip VARCHAR(45) NULL,
        INDEX idx_system_log_time (created_at),
        INDEX idx_system_log_user (user_id, created_at),
        INDEX idx_system_log_target (target_emp_id, created_at),
        INDEX idx_system_log_category (category, created_at)
    )");
    $checked = true;
}

/* Who the access level says they are when they did it, e.g. "HR Head" or "Employee". */
function system_log_actor_role(array $user): string
{
    $level = staff_level($user);
    if ($level !== '') return STAFF_ROLE_LABELS[$level];
    return !empty($user['staffRole']) ? STAFF_ROLE_LABELS[$user['staffRole']] . ' (personal view)' : 'Employee';
}

function system_log_write(?array $user, string $action, string $category, string $summary, ?int $targetEmpId = null, string $outcome = 'done', ?string $actorName = null): void
{
    try {
        ensure_system_log();
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        q('INSERT INTO system_log (user_id, actor_name, actor_role, action, category, outcome, summary, target_emp_id, ip) VALUES (?,?,?,?,?,?,?,?,?)', [
            $user ? (int) $user['id'] : null,
            mb_substr($actorName ?? ($user['name'] ?? 'Unknown'), 0, 160),
            $user ? system_log_actor_role($user) : '—',
            $action, $category, $outcome, mb_substr($summary, 0, 600), $targetEmpId ?: null, $ip ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('[system-log] ' . $e->getMessage()); // never let the log stop the work itself
    }
}

/* ---------- Describing the records an action touches ---------- */

function system_log_employee(?int $id): ?array
{
    if (!$id) return null;
    $e = q('SELECT id, first_name, last_name, email, phone, title, emp_type, department, location, start_date, biometric_id, manager_id, status FROM employees WHERE id = ?', [$id])->fetch();
    return $e ?: null;
}

function system_log_name(?array $employee): string
{
    return $employee ? trim($employee['first_name'] . ' ' . $employee['last_name']) : 'a former employee';
}

function system_log_dates(?string $start, ?string $end = null): string
{
    if (!$start) return '';
    $fmt = function (string $d): string { return (new DateTimeImmutable($d))->format('M j, Y'); };
    return $end && $end !== $start ? $fmt($start) . ' – ' . $fmt($end) : $fmt($start);
}

function system_log_request_label(string $type): string
{
    return function_exists('employee_request_label') ? employee_request_label($type) : ucwords(str_replace('_', ' ', $type)); // web.php isn't loaded for the JSON API
}

function system_log_request(int $id): ?array
{
    $r = q('SELECT id, emp_id, request_type, purpose, destination, start_date, end_date, status, so_number FROM employee_requests WHERE id = ?', [$id])->fetch();
    return $r ?: null;
}

function system_log_request_text(array $r): string
{
    $label = $r['request_type'] === 'coe' ? 'Certificate of Employment' : system_log_request_label($r['request_type']);
    $so = trim(strip_tags((string) ($r['so_number'] ?? '')));
    $purpose = trim((string) $r['purpose']);
    return $label . ($so !== '' ? ' No. ' . $so : '') . ($purpose !== '' && $r['request_type'] !== 'coe' ? ' “' . mb_strimwidth($purpose, 0, 90, '…') . '”' : '')
        . ($r['request_type'] !== 'coe' && $r['start_date'] ? ' (' . system_log_dates($r['start_date'], $r['end_date']) . ')' : '');
}

/* What the action is about to change or delete, read before it runs. */
function system_log_snapshot(string $action, array $in): array
{
    if (in_array($action, SYSTEM_LOG_SKIP, true)) return [];
    try {
        $id = (int) ($in['id'] ?? 0);
        switch ($action) {
            case 'employee.save': case 'employee.status': case 'employee.delete':
                return ['employee' => system_log_employee($id)];
            case 'leave.decide': case 'leave.cancel':
                $l = q('SELECT id, emp_id, leave_type, start_date, end_date, days, status FROM leave_requests WHERE id = ?', [$id])->fetch();
                return ['leave' => $l ?: null];
            case 'employee.request.decide': case 'employee.request.cancel': case 'specialorder.generate': case 'specialorder.update':
            case 'specialorder.sign': case 'specialorder.email': case 'specialorder.review': case 'specialorder.return': case 'signedcopy.reopen':
                return ['request' => $id ? system_log_request($id) : null];
            case 'coe.update': case 'coe.send':
                return ['request' => system_log_request((int) ($in['requestId'] ?? 0))];
            case 'correction.decide': case 'correction.cancel':
                $c = q('SELECT * FROM attendance_corrections WHERE id = ?', [$id])->fetch();
                return ['correction' => $c ?: null];
            case 'event.save': case 'event.delete': case 'event.done':
                $e = $id ? q('SELECT title, event_date FROM events WHERE id = ?', [$id])->fetch() : null;
                return ['event' => $e ?: null];
            case 'position.save': case 'position.status': case 'position.delete':
                $p = $id ? q('SELECT title, status FROM positions WHERE id = ?', [$id])->fetch() : null;
                return ['position' => $p ?: null];
            case 'candidate.save': case 'candidate.move':
                $c = $id ? q('SELECT name, stage FROM candidates WHERE id = ?', [$id])->fetch() : null;
                return ['candidate' => $c ?: null];
            case 'document.delete': case 'document.acknowledge':
                $d = $id ? q('SELECT emp_id, title FROM employee_documents WHERE id = ?', [$id])->fetch() : null;
                return ['document' => $d ?: null];
            case 'announcement.delete':
                $a = q('SELECT title FROM announcements WHERE id = ?', [$id])->fetch();
                return ['announcement' => $a ?: null];
            case 'vehicle.delete':
                $v = q('SELECT v FROM settings WHERE k = ?', [(string) ($in['id'] ?? '')])->fetchColumn();
                return ['vehicle' => $v ? json_decode((string) $v, true) : null];
            case 'coc.delete':
                $b = q('SELECT emp_id, hours, valid_from, valid_until FROM coc_batches WHERE id = ?', [(int) ($in['id'] ?? 0)])->fetch();
                return ['batch' => $b ?: null, 'employee' => $b ? system_log_employee((int) $b['emp_id']) : null];
            case 'employee.position.delete':
                $p = q('SELECT v FROM settings WHERE k = ?', [(string) ($in['id'] ?? '')])->fetchColumn();
                return ['position' => $p ? json_decode((string) $p, true) : null];
            case 'role.set': case 'role.transfer':
                $empId = (int) ($in['empId'] ?? 0);
                $role = q("SELECT staff_role, staff_role_until FROM users WHERE employee_id = ? AND account_role = 'employee'", [$empId])->fetch();
                return ['employee' => system_log_employee($empId), 'role' => $role ? effective_staff_role($role['staff_role'], $role['staff_role_until']) : ''];
            case 'role.transfer.decide': case 'role.transfer.cancel':
                return ['transfer' => pending_role_transfer()];
            case 'role.office.handover':
                return ['employee' => system_log_employee((int) ($in['empId'] ?? 0))];
            case 'hrrequest.reply': case 'hrrequest.close': case 'hrrequest.reopen': case 'hrrequest.accept': case 'hrrequest.transfer':
                $r = $id ? q('SELECT id, emp_id, subject, status FROM hr_requests WHERE id = ?', [$id])->fetch() : null;
                return ['hrRequest' => $r ?: null];
        }
    } catch (Throwable $e) {
        error_log('[system-log] snapshot ' . $action . ': ' . $e->getMessage());
    }
    return [];
}

/* [category, summary, target employee id] for a finished action. */
function system_log_describe(string $action, array $in, array $user, array $result, array $before): array
{
    $verdict = function ($status): string { return $status === 'approved' ? 'Approved' : ($status === 'rejected' ? 'Declined' : ucfirst((string) $status)); };
    $self = (int) ($user['employeeId'] ?? 0) ?: (int) ($user['selfEmployeeId'] ?? 0);
    $who = function (?int $empId) use ($self): string {
        return $empId && $empId === $self ? 'their own' : system_log_name(system_log_employee($empId)) . '’s';
    };
    $emp = $before['employee'] ?? null;
    if (!empty($result['held'])) return ['Employees', 'Edited their own details, waiting for HR to confirm: ' . mb_strimwidth(implode(', ', $result['changes']), 0, 400, '…'), (int) $result['empId']];
    switch ($action) {
        // Leave
        case 'leave.create':
            $empId = (int) ($in['empId'] ?? 0) ?: $self;
            $text = ($empId === $self ? 'Filed their own ' : 'Filed for ' . system_log_name(system_log_employee($empId)) . ': ') . ($in['type'] ?? 'leave')
                . ' (' . system_log_dates($in['start'] ?? null, $in['end'] ?? null) . ')';
            if (!empty($in['approveNow'])) $text .= ', approved at once';
            return ['Leave', $text, $empId];
        case 'leave.decide': case 'leave.cancel':
            $l = $before['leave'] ?? null;
            $what = $l ? $l['leave_type'] . ' (' . system_log_dates($l['start_date'], $l['end_date']) . ', ' . rtrim(rtrim((string) $l['days'], '0'), '.') . ' day' . ((float) $l['days'] === 1.0 ? '' : 's') . ')' : 'leave request #' . ($in['id'] ?? '?');
            $empId = $l ? (int) $l['emp_id'] : null;
            $why = trim((string) ($in['note'] ?? ''));
            return ['Leave', ($action === 'leave.decide' ? $verdict($in['status'] ?? '') : 'Cancelled') . ' ' . $who($empId) . ' ' . $what . ($why !== '' ? ': ' . mb_strimwidth($why, 0, 200, '…') : ''), $empId];

        // Special / Travel Orders and COE
        case 'employee.request.create':
            $empId = (int) ($in['empId'] ?? 0) ?: $self;
            $label = system_log_request_label((string) ($in['type'] ?? ''));
            return ['Special Orders', 'Requested a ' . $label . ($empId !== $self ? ' for ' . system_log_name(system_log_employee($empId)) : '')
                . ' “' . mb_strimwidth((string) ($in['purpose'] ?? ''), 0, 90, '…') . '” (' . system_log_dates($in['start'] ?? null, $in['end'] ?? null) . ')', $empId];
        case 'employee.request.decide': case 'employee.request.cancel': case 'specialorder.generate': case 'specialorder.update':
        case 'specialorder.sign': case 'specialorder.email': case 'specialorder.review': case 'specialorder.return':
            $r = $before['request'] ?? null;
            if ($r && in_array($action, ['specialorder.generate', 'specialorder.sign'], true)) $r = system_log_request((int) $r['id']) ?? $r; // SO number is set now
            $empId = $r ? (int) $r['emp_id'] : null;
            $what = $r ? system_log_request_text($r) : 'request #' . ($in['id'] ?? '?');
            $verb = [
                'employee.request.decide' => $verdict($in['status'] ?? ''), 'employee.request.cancel' => 'Cancelled',
                'specialorder.generate' => 'Saved', 'specialorder.review' => 'Approved for printing', 'specialorder.return' => 'Returned', 'specialorder.update' => 'Edited', 'specialorder.sign' => 'Uploaded the signed copy of',
                'specialorder.email' => 'Emailed',
            ][$action];
            return [$r && $r['request_type'] === 'coe' ? 'COE' : 'Special Orders', $verb . ' ' . $who($empId) . ' ' . $what
                . ($action === 'specialorder.return' ? ': ' . mb_strimwidth(trim((string) ($in['note'] ?? '')), 0, 200, '…') : ''), $empId];
        case 'coe.request':
            $empId = (int) ($in['empId'] ?? 0) ?: $self;
            return ['COE', $empId === $self ? 'Requested a Certificate of Employment' : 'Requested a Certificate of Employment for ' . system_log_name(system_log_employee($empId)), $empId];
        case 'signedcopy.reopen':
            $r = $before['request'] ?? null;
            $empId = $r ? (int) $r['emp_id'] : null;
            $isCoe = $r && $r['request_type'] === 'coe';
            return [$isCoe ? 'COE' : 'Special Orders', 'Reopened ' . $who($empId) . ' ' . ($isCoe ? 'Certificate of Employment' : ($r ? system_log_request_text($r) : 'request'))
                . ' to replace its signed copy: ' . mb_strimwidth(trim((string) ($in['reason'] ?? '')), 0, 200, '…'), $empId];
        case 'coe.update': case 'coe.send':
            $r = $before['request'] ?? null;
            $empId = $r ? (int) $r['emp_id'] : null;
            return ['COE', ($action === 'coe.send' ? 'Uploaded the signed copy of ' : 'Edited ') . $who($empId) . ' Certificate of Employment', $empId];

        // Attendance
        case 'attendance.set':
            $empId = (int) ($in['empId'] ?? 0);
            return ['Attendance', 'Set ' . $who($empId) . ' attendance on ' . system_log_dates($in['date'] ?? null) . ' to ' . ($in['status'] ?? '—'), $empId];
        case 'attendance.fill':
            return ['Attendance', 'Filled in attendance for ' . system_log_dates($in['date'] ?? null), null];
        case 'attendance.clock':
            return ['Attendance', 'Clocked ' . str_replace('_', ' ', (string) ($in['slot'] ?? 'in')), $self ?: null];
        case 'attendance.import': case 'attendance.biometrics':
            $n = $result['imported'] ?? $result['saved'] ?? null;
            return ['Attendance', ($action === 'attendance.biometrics' ? 'Imported the biometric log' : 'Imported attendance') . ($n !== null ? ' (' . (int) $n . ' records)' : ''), null];
        case 'correction.create':
            return ['Attendance', 'Asked to correct their attendance on ' . system_log_dates($in['date'] ?? null), $self ?: null];
        case 'dtr.edit':
            $empId = (int) ($result['empId'] ?? 0) ?: null;
            return ['Attendance', (!empty($result['removed']) ? 'Removed the HR edit on ' : 'Edited ') . $who($empId) . ' DTR for ' . system_log_dates($result['date'] ?? null)
                . ': ' . dtr_edit_changes($result['was'] ?? [], $result['now'] ?? []) . (empty($result['removed']) && trim((string) ($in['reason'] ?? '')) !== '' ? '. Reason: ' . mb_strimwidth(trim((string) $in['reason']), 0, 200, '…') : ''), $empId];
        case 'correction.cancel': case 'correction.decide':
            $c = $before['correction'] ?? null;
            $empId = $c ? (int) $c['emp_id'] : null;
            return ['Attendance', ($action === 'correction.decide' ? $verdict($in['status'] ?? '') : 'Cancelled') . ' ' . $who($empId) . ' attendance correction'
                . ($c ? ' for ' . system_log_dates($c['work_date']) . ' (' . correction_asked_text(correction_asked($c)) . ')' : ''), $empId];

        // Employees and accounts
        case 'employee.save':
            if (!empty($result['onboarded']) || !$emp) {
                $new = system_log_employee((int) ($result['id'] ?? 0));
                return ['Employees', 'Added employee ' . system_log_name($new) . ($new ? ' (' . $new['title'] . ')' : ''), $new ? (int) $new['id'] : null];
            }
            $after = system_log_employee((int) $emp['id']);
            $fields = ['first_name' => 'first name', 'last_name' => 'last name', 'email' => 'email', 'phone' => 'phone', 'title' => 'position',
                'emp_type' => 'employment type', 'department' => 'department', 'location' => 'location', 'start_date' => 'start date',
                'biometric_id' => 'biometric ID', 'manager_id' => 'supervisor'];
            $changes = [];
            foreach ($after ? $fields : [] as $key => $label) {
                if ((string) $emp[$key] === (string) $after[$key]) continue;
                $changes[] = $key === 'manager_id' ? $label
                    : $label . ': ' . ((string) $emp[$key] !== '' ? $emp[$key] : '(blank)') . ' → ' . ((string) $after[$key] !== '' ? $after[$key] : '(blank)');
            }
            $text = 'Edited ' . system_log_name($emp) . '’s details' . ($changes ? ': ' . implode('; ', $changes) : (array_key_exists('loginUsername', $in) || array_key_exists('removeAccess', $in) ? ' (sign-in access)' : ''));
            return ['Employees', $text, (int) $emp['id']];
        case 'employee.status':
            return ['Employees', (($in['status'] ?? '') === 'Offboarded' ? 'Set ' . system_log_name($emp) . ' as inactive (last working day ' . system_log_dates($in['endDate'] ?? null) . (($in['endReason'] ?? '') !== '' ? ', ' . $in['endReason'] : '') . ')' : 'Reactivated ' . system_log_name($emp)), $emp ? (int) $emp['id'] : null];
        case 'employee.delete':
            return ['Employees', 'Deleted the employee record of ' . system_log_name($emp) . ($emp ? ' (' . $emp['title'] . ')' : ''), $emp ? (int) $emp['id'] : null];
        case 'employee.import':
            return ['Employees', 'Imported ' . (int) ($result['imported'] ?? 0) . ' new employee' . ((int) ($result['imported'] ?? 0) === 1 ? '' : 's') . ' from a file'
                . (!empty($result['skipped']) ? ' (' . (int) $result['skipped'] . ' already on record, left as they were)' : ''), null];
        case 'leave.credits.save':
            $empId = (int) ($in['empId'] ?? 0);
            $name = system_log_name(system_log_employee($empId));
            return ['Leave', !empty($in['remove']) ? 'Removed ' . $name . '’s vacation and sick leave credits'
                : 'Set ' . $name . '’s leave credits as of ' . system_log_dates($in['asOf'] ?? null) . ': vacation ' . leave_credit_number($in['vl'] ?? 0) . ', sick ' . leave_credit_number($in['sl'] ?? 0), $empId];
        case 'leave.balance.adjust':
            $empId = (int) ($in['empId'] ?? 0);
            $what = ($in['type'] ?? '') . ' in ' . ($in['year'] ?? '');
            return ['Leave', !empty($result['removed']) ? 'Removed the correction to ' . system_log_name(system_log_employee($empId)) . '’s ' . $what
                : 'Corrected ' . system_log_name(system_log_employee($empId)) . '’s ' . $what . ': ' . ($result['allowance'] === null ? 'office allowance' : leave_credit_number($result['allowance']) . ' days allowed')
                . ', ' . leave_credit_number($result['used'] ?? 0) . ' already used', $empId];
        case 'coc.add':
            $empId = (int) ($in['empId'] ?? 0);
            return ['Leave', 'Recorded ' . leave_amount($result['hours'] ?? 0, 'hours') . ' of COC for ' . system_log_name(system_log_employee($empId)) . ', valid ' . system_log_dates($result['from'] ?? null, $result['until'] ?? null), $empId];
        case 'coc.delete':
            $b = $before['batch'] ?? null;
            return ['Leave', 'Removed a COC batch' . ($b ? ' of ' . leave_amount($b['hours'], 'hours') . ' (valid ' . system_log_dates($b['valid_from'], $b['valid_until']) . ')' : '') . ' from ' . system_log_name($before['employee'] ?? null), $b ? (int) $b['emp_id'] : null];
        case 'leave.import.apply':
            return ['Leave', 'Imported the leave monitoring workbook: ' . (int) ($result['credits'] ?? 0) . ' employees’ credits, ' . (int) ($result['leaves'] ?? 0) . ' leave records, ' . (int) ($result['coc'] ?? 0) . ' COC batches', null];
        case 'employee.position.add':
            return ['Employees', 'Added the position ' . ($in['name'] ?? '') . ' (' . ($in['type'] ?? '') . ')', null];
        case 'employee.position.delete':
            return ['Employees', 'Removed the position ' . ($before['position']['name'] ?? '') . ' (' . ($before['position']['type'] ?? '') . ')', null];
        case 'account.create': case 'account.password': case 'account.remove':
            $empId = (int) ($in['empId'] ?? 0);
            $name = system_log_name(system_log_employee($empId));
            $text = ['account.create' => 'Gave ' . $name . ' a login' . (!empty($in['username']) ? ' (' . $in['username'] . ')' : ''),
                'account.password' => 'Reset ' . $name . '’s password', 'account.remove' => 'Removed ' . $name . '’s login'][$action];
            return ['Accounts', $text, $empId];
        case 'pds.save':
            $empId = (int) ($in['empId'] ?? 0);
            $changes = $result['changes'] ?? [];
            return ['Employees', 'Edited ' . $who($empId) . ' Personal Data Sheet' . ($changes ? ': ' . mb_strimwidth(implode(', ', $changes), 0, 400, '…') : ''), $empId ?: null];
        case 'admin.create':
            return ['Accounts', 'Created the administrator account ' . trim((string) ($in['name'] ?? '')) . (!empty($in['username']) ? ' (' . strtolower(trim((string) $in['username'])) . ')' : ''), null];
        case 'username.change': return ['Accounts', 'Changed their own username from ' . ($result['from'] ?? '') . ' to ' . ($result['to'] ?? ''), $self ?: null];
        case 'password.change': return ['Accounts', 'Changed their own password', $self ?: null];
        case 'profile.save': return ['Accounts', 'Edited their administrator profile', null];
        case 'profile.photo': return ['Accounts', 'Changed their profile photo', $self ?: null];
        case 'profile.photo.remove': return ['Accounts', 'Removed their profile photo', $self ?: null];
        case 'profile.personal.save': return ['Accounts', 'Updated their personal details', $self ?: null];
        case 'profile.emergency.save': return ['Accounts', 'Updated their emergency contact', $self ?: null];
        case 'profile.email.save': return ['Accounts', 'Changed their email address', $self ?: null];

        // Roles
        case 'role.set':
            $to = (string) ($in['role'] ?? '');
            return ['Roles', 'Changed ' . system_log_name($emp) . '’s system access: ' . STAFF_ROLE_LABELS[$before['role'] ?? ''] . ' → ' . STAFF_ROLE_LABELS[$to] . ($to === 'temporary' && !empty($in['until']) ? ' (until ' . system_log_dates($in['until']) . ')' : ''), $emp ? (int) $emp['id'] : null];
        case 'role.transfer':
            return ['Roles', 'Asked to transfer the HR Head role to ' . system_log_name($emp) . ' (waiting for approval)', $emp ? (int) $emp['id'] : null];
        case 'role.transfer.decide': case 'role.transfer.cancel':
            $t = $before['transfer'] ?? null;
            $pair = $t ? ' from ' . $t['fromName'] . ' to ' . $t['toName'] : '';
            return ['Roles', ($action === 'role.transfer.cancel' ? 'Cancelled' : $verdict($in['status'] ?? '')) . ' the HR Head transfer' . $pair, $t ? $t['toEmpId'] : null];

        case 'role.stepdown':
            return ['Roles', 'Stepped down as ' . ($result['from'] ?? 'their role') . '; now ' . ($result['role'] ?? 'Employee'), (int) ($user['selfEmployeeId'] ?? 0) ?: null];
        case 'role.office.stepdown':
            return ['Roles', 'Stepped down as ' . OFFICE_HEAD_POSITION . ' and Office Head, without a successor; ' . (!empty($result['leaving']) ? 'leaves the office (last working day ' . system_log_dates($result['lastDay'] ?? null) . ')' : 'moves to ' . ($result['next'] ?? '')), (int) ($user['selfEmployeeId'] ?? 0) ?: null];
        case 'role.office.handover':
            $text = 'Handed over the ' . OFFICE_HEAD_POSITION . ' position and the Office Head role to ' . system_log_name($emp);
            if (($result['outgoing'] ?? '') !== '') {
                $text .= '; ' . $result['outgoing'] . (!empty($result['leaving']) ? ' leaves the office (last working day ' . system_log_dates($result['lastDay'] ?? null) . ')' : ' moves to ' . ($result['next'] ?? ''));
            }
            return ['Roles', $text, $emp ? (int) $emp['id'] : null];

        // Recruitment, calendar, documents, settings
        case 'position.save': case 'position.status': case 'position.delete':
            $title = $before['position']['title'] ?? ($in['title'] ?? 'a position');
            $text = ['position.save' => ($before['position'] ? 'Edited the opening ' : 'Opened the position ') . $title,
                'position.status' => 'Set the opening ' . $title . ' to ' . ($in['status'] ?? ''), 'position.delete' => 'Deleted the opening ' . $title][$action];
            return ['Recruitment', $text, null];
        case 'candidate.save':
            return ['Recruitment', ($before['candidate'] ? 'Edited candidate ' : 'Added candidate ') . ($in['name'] ?? $before['candidate']['name'] ?? ''), null];
        case 'candidate.move':
            return ['Recruitment', 'Moved candidate ' . ($before['candidate']['name'] ?? '#' . ($in['id'] ?? '?')) . ' to ' . ($in['stage'] ?? ''), null];
        case 'event.save':
            return ['Calendar', ($before['event'] ? 'Edited the event “' : 'Added the event “') . ($in['title'] ?? '') . '” on ' . system_log_dates($in['date'] ?? null) . (!empty($in['noWork']) ? ' (' . mb_strtolower(NO_WORK_LABELS[$in['noWork']] ?? '') . ')' : ''), null];
        case 'event.done':
            return ['Calendar', (!empty($in['done']) ? 'Marked as done the event “' : 'Marked as not done the event “') . ($before['event']['title'] ?? '') . '”' . (!empty($before['event']['event_date']) ? ' on ' . system_log_dates($before['event']['event_date']) : ''), null];
        case 'event.delete':
            return ['Calendar', 'Deleted the event “' . ($before['event']['title'] ?? '') . '”' . (!empty($before['event']['event_date']) ? ' on ' . system_log_dates($before['event']['event_date']) : ''), null];
        case 'document.upload':
            $empId = (int) ($in['empId'] ?? 0);
            return ['Documents', 'Shared the document “' . ($in['title'] ?? '') . '” ' . ($empId ? 'with ' . system_log_name(system_log_employee($empId)) : 'with everyone'), $empId ?: null];
        case 'document.delete':
            $d = $before['document'] ?? null;
            return ['Documents', 'Removed the document “' . ($d['title'] ?? '') . '”' . ($d && $d['emp_id'] ? ' from ' . system_log_name(system_log_employee((int) $d['emp_id'])) : ''), $d && $d['emp_id'] ? (int) $d['emp_id'] : null];
        case 'document.acknowledge':
            return ['Documents', 'Acknowledged the document “' . ($before['document']['title'] ?? '') . '”', $self ?: null];
        case 'specialorder.numbering': return ['Special Orders', 'Set the ' . ($result['year'] ?? '') . ' SO numbering to start at ' . ($result['year'] ?? '') . '-' . str_pad((string) ($result['start'] ?? 1), 4, '0', STR_PAD_LEFT)
            . ' (was ' . str_pad((string) ($result['was'] ?? 1), 4, '0', STR_PAD_LEFT) . ')', null];
        case 'email.settings': return ['Settings', 'Turned email notifications ' . (!empty($in['on']) ? 'on' : 'off') . (trim((string) ($in['testTo'] ?? '')) !== '' ? ', all sent to a testing address' : ''), null];
        case 'settings.save': return ['Settings', 'Changed the office settings (names, leave allowances, signatories or office hours)', null];
        case 'vehicle.add': return ['Settings', 'Added the vehicle ' . ($in['plate'] ?? ''), null];
        case 'vehicle.delete': return ['Settings', 'Removed the vehicle ' . ($before['vehicle']['plate'] ?? ''), null];
        // Contact HR: who asked HR what, and who answered (the messages themselves stay out of the log)
        case 'hrrequest.send':
            return ['HR requests', 'Sent HR a request “' . ($in['subject'] ?? '') . '” (' . (HR_REQUEST_TOPICS[$in['topic'] ?? ''] ?? 'request') . ')', $self ?: null];
        case 'hrrequest.reply': case 'hrrequest.close': case 'hrrequest.reopen': case 'hrrequest.accept': case 'hrrequest.transfer':
            $r = $before['hrRequest'] ?? null;
            $empId = $r ? (int) $r['emp_id'] : null;
            $what = $who($empId) . ' HR request “' . ($r['subject'] ?? '#' . ($in['id'] ?? '?')) . '”';
            if ($action === 'hrrequest.close') return ['HR requests', 'Marked ' . $what . ' as resolved', $empId];
            if ($action === 'hrrequest.accept') return ['HR requests', 'Accepted ' . $what, $empId];
            if ($action === 'hrrequest.transfer') return ['HR requests', (!empty($result['self']) ? 'Took over ' . $what : 'Passed ' . $what . ' to ' . ($result['to'] ?? '?')) . '. Reason: ' . mb_strimwidth((string) ($in['reason'] ?? ''), 0, 160, '…'), $empId];
            return ['HR requests', ($action === 'hrrequest.reply' ? 'Replied to ' : 'Reopened ') . $what, $empId];
        case 'record.change.review':
            $decided = ['confirm' => 'Confirmed with the employee, and saved, the changes ' . ($result['employeeName'] ?? '') . ' made to their own details',
                'decline' => 'Declined the changes sent from ' . ($result['employeeName'] ?? '') . '’s account to their own details. Reason: ' . mb_strimwidth((string) ($in['note'] ?? ''), 0, 160, '…'),
                'withdraw' => 'Withdrew the changes to their own details'][$result['decision'] ?? ''] ?? null;
            if ($decided) return ['Employees', $decided, (int) ($result['empId'] ?? 0) ?: null];
            return ['Employees', !empty($result['selfEdit']) ? 'Reviewed the changes ' . ($result['employeeName'] ?? '') . ' made to their own details' : 'Confirmed the changes HR made to their details are correct', (int) ($result['empId'] ?? 0) ?: null];
        case 'announcement.save': return ['Settings', 'Posted the announcement “' . ($in['title'] ?? '') . '”', null];
        case 'announcement.delete': return ['Settings', 'Removed the announcement “' . ($before['announcement']['title'] ?? '') . '”', null];
    }
    return ['Settings', 'Did “' . $action . '”', null];
}

function system_log_record(string $action, array $in, array $user, $result, array $before): void
{
    if (in_array($action, SYSTEM_LOG_SKIP, true)) return;
    if (is_array($result) && ($result['changed'] ?? true) === false) return; // saved with nothing changed
    try {
        [$category, $summary, $target] = system_log_describe($action, $in, $user, is_array($result) ? $result : [], $before);
    } catch (Throwable $e) {
        error_log('[system-log] describe ' . $action . ': ' . $e->getMessage());
        [$category, $summary, $target] = ['Settings', 'Did “' . $action . '”', null];
    }
    system_log_write($user, $action, $category, $summary, $target);
}

/* A refusal for lack of permission: worth knowing who tried what. */
function system_log_blocked(string $action, array $in, array $user, string $reason): void
{
    if (in_array($action, SYSTEM_LOG_SKIP, true)) return;
    try {
        if (db()->inTransaction()) db()->rollBack(); // the refused work is undone; the record of it must not be
    } catch (Throwable $e) {
    }
    try {
        [$category, $summary, $target] = system_log_describe($action, $in, $user, [], system_log_snapshot($action, $in));
    } catch (Throwable $e) {
        [$category, $summary, $target] = ['Settings', $action, null];
    }
    system_log_write($user, $action, $category, 'Not allowed: ' . $summary . '. Reason given: ' . $reason, $target, 'blocked');
}

function system_log_sign_in(?array $user, string $username, bool $ok, string $reason = ''): void
{
    system_log_write($user, $ok ? 'login' : 'login.failed', 'Sign-in', $ok ? 'Signed in' : 'Failed sign-in as “' . $username . '”' . ($reason !== '' ? ': ' . $reason : ''),
        $user ? ((int) ($user['employeeId'] ?? 0) ?: (int) ($user['selfEmployeeId'] ?? 0) ?: null) : null, $ok ? 'done' : 'failed', $user ? null : $username);
}

/* ---------- What HR looks at and takes out of the system ----------
   Not changes, but worth tracing: exporting a list, opening an employee's file (a leave document, a
   shared document, a signed SO) and opening a COE, DTR, SO or PDS to print. Only staff (HR) access is recorded,
   not employees opening their own. Opening the same thing again within 10 minutes is recorded once. */
function system_log_access(array $user, string $action, string $category, string $summary, ?int $targetEmpId = null): void
{
    if (!is_admin($user)) return;
    try {
        ensure_system_log();
        $recent = q('SELECT COUNT(*) FROM system_log WHERE user_id = ? AND action = ? AND summary = ? AND created_at > NOW() - INTERVAL 10 MINUTE',
            [(int) $user['id'], $action, mb_substr($summary, 0, 600)])->fetchColumn();
        if ($recent) return;
    } catch (Throwable $e) {
    }
    system_log_write($user, $action, $category, $summary, $targetEmpId);
}

function system_log_export(array $user, string $page): void
{
    $xlsx = ($_GET['export'] ?? '') === 'xlsx' ? ' (Excel)' : ' (CSV)';
    switch ($page) {
        case 'pds': system_log_access($user, 'export', 'Employees', 'Exported the employee list' . $xlsx); return;
        case 'attendance':
            if ($xlsx === ' (Excel)') { // one month and one week
                $day = new DateTimeImmutable(selected_date(date('Y-m-d')));
                $sunday = $day->modify('-' . $day->format('w') . ' days');
                system_log_access($user, 'export', 'Attendance', 'Exported the attendance for ' . $day->format('F Y') . ' and the week of ' . system_log_dates($sunday->format('Y-m-d')) . $xlsx);
                return;
            }
            system_log_access($user, 'export', 'Attendance', 'Exported the attendance for ' . system_log_dates(selected_date(date('Y-m-d'))) . $xlsx); return;
        case 'time-off': system_log_access($user, 'export', 'Leave', 'Exported the leave balances' . $xlsx); return;
        case 'reports': system_log_access($user, 'export', 'Reports', 'Exported a report' . $xlsx); return;
        case 'system-log': if (can_view_system_log($user)) system_log_access($user, 'export', 'Settings', 'Exported the system log' . $xlsx); return;
    }
}

/* $page is the file or print page opened; $row what it opened (see index.php). */
function system_log_open(array $user, string $page, int $id, array $row = []): void
{
    try {
        switch ($page) {
            case 'leave-file':
                $l = q('SELECT emp_id, leave_type, start_date, end_date FROM leave_requests WHERE id = ?', [$id])->fetch();
                if (!$l) return;
                system_log_access($user, 'open.file', 'Leave', 'Opened ' . system_log_name(system_log_employee((int) $l['emp_id'])) . '’s supporting document for ' . $l['leave_type'] . ' (' . system_log_dates($l['start_date'], $l['end_date']) . ')', (int) $l['emp_id']);
                return;
            case 'leave-form':
                $l = q('SELECT emp_id, leave_type, start_date, end_date FROM leave_requests WHERE id = ?', [$id])->fetch();
                if ($l) system_log_access($user, 'open.print', 'Leave', 'Opened ' . system_log_name(system_log_employee((int) $l['emp_id'])) . '’s leave form for ' . $l['leave_type'] . ' (' . system_log_dates($l['start_date'], $l['end_date']) . ') for printing', (int) $l['emp_id']);
                return;
            case 'document':
                $d = q('SELECT emp_id, title FROM employee_documents WHERE id = ?', [$id])->fetch();
                if (!$d) return;
                $empId = (int) $d['emp_id'];
                system_log_access($user, 'open.file', 'Documents', 'Opened the document “' . $d['title'] . '”' . ($empId ? ' shared with ' . system_log_name(system_log_employee($empId)) : ''), $empId ?: null);
                return;
            case 'special-order-file': case 'special-order-print': case 'coe-certificate':
                $lead = $page === 'coe-certificate' ? $id : (int) q('SELECT COALESCE(so_group_id, id) FROM employee_requests WHERE id = ?', [$id])->fetchColumn();
                $r = $lead ? system_log_request($lead) : null;
                if (!$r) return;
                $what = system_log_name(system_log_employee((int) $r['emp_id'])) . '’s ' . system_log_request_text($r);
                $text = ['special-order-file' => 'Opened the signed copy of ', 'special-order-print' => 'Opened for printing ', 'coe-certificate' => 'Opened for printing '][$page] . $what;
                if ($page === 'special-order-print' && !empty($_GET['rev'])) $text .= ' (earlier version ' . (int) $_GET['rev'] . ')';
                system_log_access($user, $page === 'special-order-file' ? 'open.file' : 'open.print', $r['request_type'] === 'coe' ? 'COE' : 'Special Orders', $text, (int) $r['emp_id']);
                return;
            case 'pds-print':
                system_log_access($user, 'open.print', 'Employees', 'Opened ' . system_log_name(system_log_employee($id)) . '’s Personal Data Sheet for printing', $id ?: null);
                return;
            case 'dtr':
                system_log_access($user, 'open.print', 'Attendance', 'Opened ' . ($id ? system_log_name(system_log_employee($id)) . '’s DTR' : 'everyone’s DTRs') . ' for ' . ($row['period'] ?? ''), $id ?: null);
                return;
        }
    } catch (Throwable $e) {
        error_log('[system-log] open ' . $page . ': ' . $e->getMessage());
    }
}

/* Who may read the log: the Office Head and the HR Head (and the Super Admin). */
/* Super Admin, Office Head, HR Head and Admin / HR (everyone with full HR access). Secretaries and temporary access don't. */
function can_view_system_log(array $user): bool
{
    return has_full_hr_access($user);
}

/* ---------- Reading ---------- */

function system_log_filters(): array
{
    $f = [
        'q' => trim((string) ($_GET['q'] ?? '')),
        'category' => in_array($_GET['category'] ?? '', SYSTEM_LOG_CATEGORIES, true) ? $_GET['category'] : '',
        'outcome' => in_array($_GET['outcome'] ?? '', ['done', 'blocked', 'failed'], true) ? $_GET['outcome'] : '',
        'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : '',
        'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : '',
        'emp' => max(0, (int) ($_GET['emp'] ?? 0)),
    ];
    $viewer = current_user();
    $f['hideSuper'] = !$viewer || staff_level($viewer) !== 'super'; // the fail-safe account stays out of sight
    return $f;
}

function system_log_where(array $f): array
{
    $where = [];
    $args = [];
    if ($f['q'] !== '') {
        // Names only: who did it, or the employee it was about.
        $where[] = "(actor_name LIKE ? OR target_emp_id IN (SELECT id FROM employees WHERE CONCAT(first_name, ' ', last_name) LIKE ?))";
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
        array_push($args, $like, $like);
    }
    if ($f['category'] !== '') { $where[] = 'category = ?'; $args[] = $f['category']; }
    if ($f['outcome'] !== '') { $where[] = 'outcome = ?'; $args[] = $f['outcome']; }
    if ($f['from'] !== '') { $where[] = 'created_at >= ?'; $args[] = $f['from'] . ' 00:00:00'; }
    if ($f['to'] !== '') { $where[] = 'created_at <= ?'; $args[] = $f['to'] . ' 23:59:59'; }
    if (!empty($f['hideSuper'])) {
        $where[] = "(user_id IS NULL OR user_id NOT IN (SELECT id FROM users WHERE is_super = 1)) AND NOT (outcome = 'failed' AND actor_name = ?)";
        $args[] = DEFAULT_ADMIN_USERNAME;
    }
    if ($f['emp']) { $where[] = '(target_emp_id = ? OR user_id = (SELECT id FROM users WHERE employee_id = ? LIMIT 1))'; array_push($args, $f['emp'], $f['emp']); }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $args];
}

function system_log_rows(array $f, int $limit, int $offset = 0): array
{
    ensure_system_log();
    [$where, $args] = system_log_where($f);
    return q("SELECT * FROM system_log $where ORDER BY id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $args)->fetchAll();
}

function system_log_count(array $f): int
{
    ensure_system_log();
    [$where, $args] = system_log_where($f);
    return (int) q("SELECT COUNT(*) FROM system_log $where", $args)->fetchColumn();
}
