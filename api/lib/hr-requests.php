<?php
declare(strict_types=1);

/* Contact HR: an employee writes to the whole HR team (topic, subject, message, optional file).
   One HR member accepts it, and from then on only they can open it and work on it. They can pass it
   to someone else in HR (e.g. the HR Head, or when they go on leave), and the HR Head / Office Head can
   open any request to reassign it or take it over. The employee always just sees "HR". Each request is its
   own conversation, kept apart from Mail so it never depends on which HR person picked it up.
   Pages: contact-hr (employee), hr-requests (HR), hr-request-file (attachment, after a check).
   Attachments are stored like Mail's (storage/messages, never served directly). */

const HR_REQUEST_TOPICS = [
    'work_details' => 'Update my work details',
    'personal' => 'Personal information or records',
    'leave' => 'Leave and time off',
    'attendance' => 'Attendance or DTR',
    'coe' => 'Certificate of Employment',
    'special_order' => 'Special Order or Travel Order',
    'other' => 'Something else',
];
const HR_REQUEST_STATUS = [
    'open' => ['Waiting for HR', 'warn'],
    'answered' => ['HR replied', 'ok'],
    'closed' => ['Resolved', 'plain'],
];

function ensure_hr_requests(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    $tables = q("SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name IN ('hr_requests', 'hr_request_messages')", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('hr_requests', $tables, true)) db()->exec("CREATE TABLE hr_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,                     -- the employee account that asked
        emp_id INT NULL,
        topic VARCHAR(30) NOT NULL, subject VARCHAR(160) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'open', -- open (waiting for HR), answered, closed
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        employee_seen_at DATETIME NULL,           -- when the employee last opened it (for 'HR replied' alerts)
        closed_at DATETIME NULL, closed_by INT NULL,
        INDEX idx_hr_request_user (user_id, updated_at), INDEX idx_hr_request_status (status, updated_at),
        CONSTRAINT fk_hr_request_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!in_array('hr_request_messages', $tables, true)) db()->exec("CREATE TABLE hr_request_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        request_id INT NOT NULL,
        user_id INT NULL, from_hr TINYINT(1) NOT NULL DEFAULT 0,
        body TEXT NOT NULL,
        attachment_path VARCHAR(80) NULL, attachment_name VARCHAR(160) NULL,
        attachment_type VARCHAR(100) NULL, attachment_size INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_hr_request_message (request_id, created_at),
        CONSTRAINT fk_hr_request_message FOREIGN KEY (request_id) REFERENCES hr_requests(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Who is handling the request, and HR-only notes in the conversation (accepted / passed on).
    $have = q("SELECT CONCAT(table_name, '.', column_name) AS col FROM information_schema.columns WHERE table_schema = ? AND table_name IN ('hr_requests', 'hr_request_messages') AND column_name IN ('assigned_to', 'internal')", [DB_NAME])->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('hr_requests.assigned_to', $have, true)) q('ALTER TABLE hr_requests ADD COLUMN assigned_to INT NULL, ADD COLUMN assigned_at DATETIME NULL, ADD INDEX idx_hr_request_assigned (assigned_to, status)');
    if (!in_array('hr_request_messages.internal', $have, true)) q('ALTER TABLE hr_request_messages ADD COLUMN internal TINYINT(1) NOT NULL DEFAULT 0');
    $checked = true;
}

/* Answers HR requests: full HR access in the HR workspace (not Secretary / Temporary). */
function hr_request_is_staff(array $user): bool
{
    return is_admin($user) && has_full_hr_access($user);
}

function hr_request_row(int $id): ?array
{
    ensure_hr_requests();
    $r = q('SELECT r.*, e.first_name, e.last_name, e.title, e.email FROM hr_requests r LEFT JOIN employees e ON e.id = r.emp_id WHERE r.id = ?', [$id])->fetch();
    return $r ?: null;
}

function hr_request_name(array $r): string
{
    return $r['first_name'] ? $r['first_name'] . ' ' . $r['last_name'] : 'Former employee';
}

/* Who can handle requests: Office Head, HR Head and Admin / HR (active), and HR administrator accounts.
   userId => name, role, empId. */
function hr_request_handlers(): array
{
    static $list = null;
    if ($list !== null) return $list;
    ensure_staff_roles();
    $rows = q("SELECT u.id, u.account_role, u.is_super, u.staff_role, u.display_name, e.id AS emp_id, e.first_name, e.last_name
               FROM users u LEFT JOIN employees e ON e.id = u.employee_id
               WHERE u.account_role = 'admin' OR (u.account_role = 'employee' AND u.staff_role IN ('office_head', 'hr_head', 'admin') AND e.status = 'Active')
               ORDER BY FIELD(u.staff_role, 'hr_head', 'office_head', 'admin'), e.last_name, u.display_name")->fetchAll();
    $list = [];
    foreach ($rows as $r) {
        $standalone = $r['account_role'] === 'admin';
        $list[(int) $r['id']] = [
            'name' => $standalone ? $r['display_name'] : $r['first_name'] . ' ' . $r['last_name'],
            'role' => $standalone ? ($r['is_super'] ? 'super' : 'admin') : $r['staff_role'],
            'empId' => $r['emp_id'] ? (int) $r['emp_id'] : null,
        ];
    }
    return $list;
}

/* The HR member handling it, or null when nobody has accepted it (or they no longer have HR access). */
function hr_request_assignee(array $r): ?int
{
    $id = (int) ($r['assigned_to'] ?? 0);
    return $id && isset(hr_request_handlers()[$id]) ? $id : null;
}

function hr_request_handler_name(?int $userId): string
{
    if (!$userId) return 'nobody yet';
    return hr_request_handlers()[$userId]['name'] ?? message_person($userId)['name'];
}

/* HR Head, Office Head (and the Super Admin) oversee every request: they can open any and reassign it. */
function hr_request_supervises(array $user): bool
{
    return in_array(staff_level($user), ['super', 'developer', 'office_head', 'hr_head'], true);
}

/* The Office Head's own request with an attendance correction still to decide: theirs to decide (decides_own_requests). */
function hr_request_own_decision(array $r, array $user): bool
{
    if (!decides_own_requests($user) || !hr_request_own($r, $user)) return false;
    $c = hr_request_correction((int) $r['id']);
    return $c !== null && $c['status'] === 'pending';
}

/* An HR member's own request, filed from their Personal workspace. */
function hr_request_own(array $r, array $user): bool
{
    return (int) $r['emp_id'] && (int) $r['emp_id'] === (int) ($user['selfEmployeeId'] ?? 0);
}

/* What an HR member may do with a request: 'open' (nobody has accepted it: they can read and accept it),
   'mine' (they handle it), 'supervise' (someone else handles it; HR Head and above can read and reassign it)
   or '' (someone else handles it: locked). */
function hr_request_access(array $r, array $user): string
{
    if (!hr_request_is_staff($user)) return '';
    $assignee = hr_request_assignee($r);
    if ($assignee === null) return 'open';
    if ($assignee === (int) $user['id']) return 'mine';
    return hr_request_supervises($user) ? 'supervise' : '';
}

/* Why an HR member can't reply, resolve or reopen. */
function hr_request_lock_message(array $r, array $user): string
{
    if (hr_request_own($r, $user)) return 'This is your own request. Someone else in HR handles it.';
    $assignee = hr_request_assignee($r);
    return $assignee === null ? 'Accept this request first. Once you accept it, only you can work on it.'
        : 'This request is being handled by ' . hr_request_handler_name($assignee) . '. Only they can work on it.';
}

/* The request, if this account may open it: the employee who sent it, or HR as hr_request_access allows. */
function hr_request_for(array $user, int $id): ?array
{
    $r = hr_request_row($id);
    if (!$r) return null;
    if (hr_request_is_staff($user)) return hr_request_access($r, $user) !== '' ? $r : null;
    return !is_admin($user) && (int) $r['user_id'] === (int) $user['id'] ? $r : null;
}

/* For an action on a request: the request, or the reason this account can't act on it. */
function hr_request_for_action(array $user, int $id): array
{
    $r = hr_request_row($id);
    if ($r && hr_request_is_staff($user) && hr_request_access($r, $user) === '') fail(hr_request_lock_message($r, $user), 403);
    $r = $r ? hr_request_for($user, $id) : null;
    if (!$r) fail('That request was not found.', 404);
    return $r;
}

function hr_request_messages(int $id, bool $withNotes = true): array
{
    ensure_hr_requests();
    return q('SELECT * FROM hr_request_messages WHERE request_id = ?' . ($withNotes ? '' : ' AND internal = 0') . ' ORDER BY created_at, id', [$id])->fetchAll();
}

/* An HR-only line in the conversation: accepted, passed on, taken over. */
function hr_request_note(int $requestId, array $user, string $text): void
{
    q('INSERT INTO hr_request_messages (request_id, user_id, from_hr, internal, body) VALUES (?,?,1,1,?)', [$requestId, $user['id'], mb_substr($text, 0, 5000)]);
}

function hr_request_store_file(?array $file): ?string
{
    if (!$file) return null;
    $stored = bin2hex(random_bytes(16)) . '.' . $file['ext'];
    if (!move_uploaded_file($file['tmp'], message_storage_dir() . '/' . $stored)) fail('The attachment could not be saved. Try again.', 500, 'attachment');
    return $stored;
}

function hr_request_add_message(int $requestId, array $user, bool $fromHr, string $body, ?array $file): int
{
    $stored = hr_request_store_file($file);
    q('INSERT INTO hr_request_messages (request_id, user_id, from_hr, body, attachment_path, attachment_name, attachment_type, attachment_size) VALUES (?,?,?,?,?,?,?,?)',
        [$requestId, $user['id'], $fromHr ? 1 : 0, $body, $stored, $file['name'] ?? null, $file['type'] ?? null, $file['size'] ?? null]);
    return (int) db()->lastInsertId();
}

/* An employee's new request, to the whole HR team. */
function act_hr_request_send(array $in, array $user, ?array $file = null): array
{
    ensure_hr_requests();
    if (is_admin($user)) fail('Send a request to HR from your Personal workspace.', 403);
    $topic = (string) ($in['topic'] ?? '');
    if (!isset(HR_REQUEST_TOPICS[$topic])) fail('Choose what your request is about.', 422, 'topic');
    $subject = str_in($in, 'subject', 160, true, 'Subject');
    $body = str_in($in, 'body', 5000, true, 'Message');
    q("INSERT INTO hr_requests (user_id, emp_id, topic, subject, status, employee_seen_at) VALUES (?,?,?,?,'open',NOW())",
        [$user['id'], (int) $user['employeeId'] ?: null, $topic, $subject]);
    $id = (int) db()->lastInsertId();
    hr_request_add_message($id, $user, false, $body, $file);
    return ['id' => $id, 'subject' => $subject, 'topic' => $topic];
}

/* A reply: from HR (the request becomes "HR replied") or from the employee ("Waiting for HR" again). */
function act_hr_request_reply(array $in, array $user, ?array $file = null): array
{
    $r = hr_request_for_action($user, (int) ($in['id'] ?? 0));
    $fromHr = hr_request_is_staff($user);
    if ($fromHr && hr_request_access($r, $user) !== 'mine') fail(hr_request_lock_message($r, $user), 403);
    if (!$fromHr && $r['status'] === 'closed') fail('This request is resolved. Send a new request if you need more help.', 422);
    $body = str_in($in, 'body', 5000, $file === null, 'Message');
    $messageId = hr_request_add_message((int) $r['id'], $user, $fromHr, $body, $file);
    if ($fromHr) {
        q("UPDATE hr_requests SET status = 'answered', updated_at = NOW(), closed_at = NULL, closed_by = NULL WHERE id = ?", [$r['id']]);
        hr_request_email_employee($r, $user, $body, $file['name'] ?? null, $messageId);
    } else {
        q("UPDATE hr_requests SET status = 'open', updated_at = NOW(), employee_seen_at = NOW() WHERE id = ?", [$r['id']]);
    }
    return ['id' => (int) $r['id'], 'subject' => $r['subject'], 'empId' => (int) $r['emp_id'], 'fromHr' => $fromHr];
}

/* Resolved: by the employee who asked, or by HR. */
function act_hr_request_close(array $in, array $user): array
{
    $r = hr_request_for_action($user, (int) ($in['id'] ?? 0));
    if (hr_request_is_staff($user) && hr_request_access($r, $user) !== 'mine') fail(hr_request_lock_message($r, $user), 403);
    if ($r['status'] === 'closed') return ['id' => (int) $r['id'], 'changed' => false];
    // An attendance correction sent as this request: HR decides it before resolving; the employee resolving it withdraws it.
    $correction = hr_request_correction((int) $r['id']);
    if ($correction && $correction['status'] === 'pending') {
        if (hr_request_is_staff($user)) fail('Approve or decline the attendance correction first.', 422);
        q("DELETE FROM attendance_corrections WHERE id = ? AND status = 'pending'", [$correction['id']]);
        hr_request_add_message((int) $r['id'], $user, false, 'I cancelled this correction request.', null);
    }
    q("UPDATE hr_requests SET status = 'closed', closed_at = NOW(), closed_by = ?, updated_at = NOW() WHERE id = ?", [$user['id'], $r['id']]);
    return ['id' => (int) $r['id'], 'subject' => $r['subject'], 'empId' => (int) $r['emp_id']];
}

/* HR only: back to "Waiting for HR". */
function act_hr_request_reopen(array $in, array $user): array
{
    if (!hr_request_is_staff($user)) fail('Only HR can reopen a request.', 403);
    $r = hr_request_for_action($user, (int) ($in['id'] ?? 0));
    if (hr_request_access($r, $user) !== 'mine') fail(hr_request_lock_message($r, $user), 403);
    if ($r['status'] !== 'closed') return ['id' => (int) $r['id'], 'changed' => false];
    q("UPDATE hr_requests SET status = 'open', closed_at = NULL, closed_by = NULL, updated_at = NOW() WHERE id = ?", [$r['id']]);
    return ['id' => (int) $r['id'], 'subject' => $r['subject'], 'empId' => (int) $r['emp_id']];
}

/* Lets the employee know HR answered, at their email on file. Failing to send never stops the reply. */
function hr_request_email_employee(array $r, array $hrUser, string $body, ?string $attachment, int $messageId): void
{
    if (trim((string) $r['email']) === '' || !function_exists('message_mail')) return;
    try {
        $signIn = defined('EMPLOYEE_SIGN_IN_URL') && EMPLOYEE_SIGN_IN_URL !== '' ? EMPLOYEE_SIGN_IN_URL : '';
        $text = 'Hello ' . hr_request_name($r) . ",\n\n" . 'HR replied to your request “' . $r['subject'] . '”:' . "\n\n"
            . ($body !== '' ? $body . "\n\n" : '')
            . ($attachment ? '[Attachment: ' . $attachment . " — open it in PSA HRMS › Contact HR]\n\n" : '')
            . "— \nRead and reply in PSA HRMS › Contact HR" . ($signIn ? ': ' . $signIn : '.');
        message_mail((string) $r['email'], $r['subject'] . ' — reply from HR', $text, null, '<hrms-hr-' . $messageId . '-' . bin2hex(random_bytes(4)) . '@psa-hrms>');
    } catch (Throwable $e) {
        error_log('[hr-requests] email: ' . $e->getMessage());
    }
}

/* An employee's requests, newest activity first, with whether HR replied since they last looked. */
function hr_requests_of_user(int $userId): array
{
    ensure_hr_requests();
    return q("SELECT r.*, (SELECT MAX(m.created_at) FROM hr_request_messages m WHERE m.request_id = r.id) AS last_at,
                     EXISTS(SELECT 1 FROM hr_request_messages m WHERE m.request_id = r.id AND m.from_hr = 1
                            AND m.created_at > COALESCE(r.employee_seen_at, '1970-01-01')) AS unseen
              FROM hr_requests r WHERE r.user_id = ? ORDER BY r.updated_at DESC, r.id DESC", [$userId])->fetchAll();
}

/* Requests where HR replied and the employee hasn't opened them since. */
function hr_request_unseen(int $userId): array
{
    return array_values(array_filter(hr_requests_of_user($userId), function ($r) { return (int) $r['unseen'] === 1; }));
}

function hr_request_mark_seen(int $id): void
{
    q('UPDATE hr_requests SET employee_seen_at = NOW() WHERE id = ?', [$id]);
}

/* The HR list: status ('open', 'answered', 'closed' or '' for all), topic and a search. */
function hr_requests_for_staff(string $topic, string $search): array
{
    ensure_hr_requests();
    $where = [];
    $params = [];
    if ($topic !== '') { $where[] = 'r.topic = ?'; $params[] = $topic; }
    if ($search !== '') {
        $where[] = "(r.subject LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR EXISTS(SELECT 1 FROM hr_request_messages s WHERE s.request_id = r.id AND s.body LIKE ?))";
        $like = '%' . addcslashes($search, '%_\\') . '%';
        array_push($params, $like, $like, $like);
    }
    return q("SELECT r.*, e.first_name, e.last_name, e.title,
                     (SELECT COUNT(*) FROM hr_request_messages m WHERE m.request_id = r.id) AS message_count
              FROM hr_requests r LEFT JOIN employees e ON e.id = r.emp_id"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY r.updated_at DESC, r.id DESC', $params)->fetchAll(); // latest activity first, open or resolved
}

/* Requests waiting for this HR member: new ones nobody has accepted, and their own that the employee answered.
   Never their own request. */
function hr_request_waiting(array $user): array
{
    if (!hr_request_is_staff($user)) return [];
    ensure_hr_requests();
    $rows = q("SELECT r.*, e.first_name, e.last_name, e.title FROM hr_requests r LEFT JOIN employees e ON e.id = r.emp_id
               WHERE r.status <> 'closed' ORDER BY r.updated_at DESC, r.id DESC")->fetchAll();
    return array_values(array_filter($rows, function ($r) use ($user) {
        if (hr_request_own($r, $user) && !hr_request_own_decision($r, $user)) return false;
        $access = hr_request_access($r, $user);
        return $access === 'open' || ($access === 'mine' && $r['status'] === 'open');
    }));
}

function hr_request_waiting_count(array $user): int
{
    return count(hr_request_waiting($user));
}

/* Accept: the request becomes this HR member's; nobody else in HR can work on it from then on. */
function act_hr_request_accept(array $in, array $user): array
{
    $r = hr_request_row((int) ($in['id'] ?? 0));
    if (!$r || !hr_request_is_staff($user)) fail('That request was not found.', 404);
    if (hr_request_own($r, $user)) fail('This is your own request. Someone else in HR handles it.', 403);
    $assignee = hr_request_assignee($r);
    if ($assignee === (int) $user['id']) return ['id' => (int) $r['id'], 'changed' => false];
    if ($assignee !== null) fail('This request is already being handled by ' . hr_request_handler_name($assignee) . '.', 409);
    if (!isset(hr_request_handlers()[(int) $user['id']])) fail('Your account can’t take HR requests.', 403);
    // Only if nobody took it in the meantime.
    $taken = q('UPDATE hr_requests SET assigned_to = ?, assigned_at = NOW() WHERE id = ? AND COALESCE(assigned_to, 0) = ?', [$user['id'], $r['id'], (int) $r['assigned_to']])->rowCount();
    if (!$taken) fail('Someone else in HR just accepted this request.', 409);
    hr_request_note((int) $r['id'], $user, 'Accepted by ' . hr_request_handler_name((int) $user['id']));
    return ['id' => (int) $r['id'], 'subject' => $r['subject'], 'empId' => (int) $r['emp_id']];
}

/* Who a request can be passed to: everyone else who handles HR requests, HR Head first. HR Head and
   above may also choose themselves (take it over). Never the person who asked. */
function hr_request_transfer_targets(array $r, array $user): array
{
    $assignee = hr_request_assignee($r);
    $me = (int) $user['id'];
    $out = [];
    foreach (hr_request_handlers() as $id => $h) {
        if ($h['role'] === 'super' || $id === $assignee) continue;
        if ($h['empId'] && $h['empId'] === (int) $r['emp_id']) continue;
        if ($id === $me && !hr_request_supervises($user)) continue;
        $out[$id] = $id === $me ? $h['name'] . ' (take it over myself)' : $h['name'] . ' — ' . STAFF_ROLE_LABELS[$h['role']];
    }
    return $out;
}

/* Pass a request on: by the HR member handling it, or by the HR Head / Office Head (e.g. when the
   person handling it is away). A reason is required and kept as an HR-only note. */
function act_hr_request_transfer(array $in, array $user): array
{
    $r = hr_request_row((int) ($in['id'] ?? 0));
    if (!$r || !hr_request_is_staff($user)) fail('That request was not found.', 404);
    $access = hr_request_access($r, $user);
    if ($access !== 'mine' && !hr_request_supervises($user)) {
        fail($access === 'open' ? 'Accept this request first, then you can pass it on.' : 'Only the HR member handling this request, or the HR Head, can pass it on.', 403);
    }
    $targets = hr_request_transfer_targets($r, $user);
    $to = (int) ($in['to'] ?? 0);
    if (!isset($targets[$to])) fail('Choose who to pass this request to.', 422, 'to');
    $reason = str_in($in, 'reason', 500, true, 'Reason');
    $from = hr_request_assignee($r);
    $me = (int) $user['id'];
    q('UPDATE hr_requests SET assigned_to = ?, assigned_at = NOW(), updated_at = NOW() WHERE id = ?', [$to, $r['id']]);
    $toName = hr_request_handler_name($to);
    $note = $to === $me ? hr_request_handler_name($me) . ' took over from ' . hr_request_handler_name($from)
        : ($from === $me ? 'Passed to ' . $toName . ' by ' . hr_request_handler_name($me)
        : ($from ? 'Moved from ' . hr_request_handler_name($from) . ' to ' . $toName . ' by ' . hr_request_handler_name($me) : 'Assigned to ' . $toName . ' by ' . hr_request_handler_name($me)));
    hr_request_note((int) $r['id'], $user, $note . '. Reason: ' . $reason);
    return ['id' => (int) $r['id'], 'subject' => $r['subject'], 'empId' => (int) $r['emp_id'], 'to' => $toName, 'self' => $to === $me,
        'stillOpen' => $to === $me || hr_request_supervises($user)];
}

/* "Pass on" form for the request page. */
function hr_request_transfer_form(array $r, array $user, string $label): void
{
    $targets = hr_request_transfer_targets($r, $user);
    if (!$targets) return;
    echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">' . h($label) . '</summary>';
    post_form('hrrequest.transfer', ['id' => (int) $r['id']]);
    echo '<p>The person you choose handles it from now on' . (hr_request_supervises($user) ? '' : ', and you can no longer open it') . '. Pass it to the HR Head when it needs a higher decision.</p>';
    choice('to', 'Pass it to', ['' => 'Choose…'] + $targets, '');
    echo '<label class="field full"><span>Reason</span><textarea class="input" name="reason" rows="3" maxlength="500" required placeholder="e.g. On emergency leave, or needs the HR Head’s decision"></textarea></label>';
    echo '<p class="hint">Only HR sees this. The employee still just sees “HR”.</p>';
    end_form('Pass it on');
    echo '</details>';
}

/* An attachment, for the employee who sent the request or HR. */
function hr_request_attachment_for(array $user, int $messageId): ?array
{
    ensure_hr_requests();
    $m = q('SELECT request_id, attachment_path, attachment_name, attachment_type FROM hr_request_messages WHERE id = ? AND attachment_path IS NOT NULL', [$messageId])->fetch();
    if (!$m || !hr_request_for($user, (int) $m['request_id'])) return null;
    $path = message_storage_dir() . '/' . basename($m['attachment_path']);
    if (!is_file($path)) return null;
    return ['bytes' => (string) file_get_contents($path), 'name' => $m['attachment_name'], 'type' => $m['attachment_type']];
}

function hr_request_status_badge(string $status): string
{
    [$label, $style] = HR_REQUEST_STATUS[$status] ?? [ucfirst($status), 'plain'];
    return '<span class="badge ' . $style . '">' . h($label) . '</span>';
}

/* The conversation, shared by both pages: the employee's messages on one side, HR's on the other. */
function hr_request_thread(array $r, array $messages, array $viewer, bool $asStaff): void
{
    $fileLabels = ['pdf' => 'PDF', 'image' => 'Image', 'word' => 'Word', 'excel' => 'Excel', 'file' => 'File'];
    $employee = hr_request_name($r);
    echo '<div class="msg-thread hr-request-thread">';
    $day = null;
    foreach ($messages as $m) {
        $mine = $asStaff ? (bool) $m['from_hr'] : !$m['from_hr'];
        $label = message_day_label($m['created_at']);
        if ($label !== $day) { $day = $label; echo '<div class="msg-day"><span>' . h($label) . '</span></div>'; }
        if (!empty($m['internal'])) {
            if ($asStaff) echo '<div class="hr-request-note"><span>' . h($m['body']) . ' · ' . h((new DateTimeImmutable($m['created_at']))->format('g:i A')) . '</span></div>';
            continue;
        }
        // The employee sees "HR" (the team answers); HR sees which colleague answered.
        $sender = $m['from_hr'] ? ($asStaff ? message_person((int) $m['user_id'])['name'] : 'HR') : $employee;
        if ((int) $m['user_id'] === (int) $viewer['id']) $sender = 'You';
        echo '<article class="msg' . ($mine ? ' msg-mine' : '') . '">' . ($mine ? '' : message_avatar($sender)) . '<div class="msg-stack">';
        echo '<span class="hr-request-sender">' . h($sender) . '</span>';
        echo '<div class="msg-bubble">';
        if (trim($m['body']) !== '') echo '<div class="msg-body">' . nl2br(h($m['body'])) . '</div>';
        if ($m['attachment_path']) {
            $kind = message_file_kind((string) $m['attachment_type'], (string) $m['attachment_name']);
            $url = page_url('hr-request-file', ['id' => $m['id']]);
            if ($kind === 'image') echo '<a class="msg-photo" href="' . h($url) . '" target="_blank" rel="noopener"><img src="' . h($url) . '" alt="' . h($m['attachment_name']) . '" loading="lazy"></a>';
            echo '<a class="msg-file" href="' . h($url) . '" target="_blank" rel="noopener"><span class="msg-file-badge kind-' . $kind . '">' . icon($kind === 'image' ? 'image' : 'file', 18) . '</span>'
                . '<span class="msg-file-text"><strong>' . h($m['attachment_name']) . '</strong><small>' . $fileLabels[$kind] . ' · ' . h(message_file_size((int) $m['attachment_size'])) . '</small></span>'
                . '<span class="msg-file-get">' . icon('download', 16) . '</span></a>';
        }
        echo '</div><div class="msg-meta"><time datetime="' . h((new DateTimeImmutable($m['created_at']))->format('c')) . '">' . h((new DateTimeImmutable($m['created_at']))->format('g:i A')) . '</time></div></div></article>';
    }
    echo '</div>';
}

/* Reply box under the conversation (same as Mail's). */
function hr_request_composer(int $id, string $placeholder): void
{
    echo '<form method="post" enctype="multipart/form-data" class="msg-composer">';
    hidden_inputs(['_action' => 'hrrequest.reply', '_token' => $_SESSION['web_csrf'] ?? '', 'id' => $id]);
    echo '<div class="msg-composer-box"><textarea class="msg-input" name="body" rows="2" maxlength="5000" placeholder="' . h($placeholder) . '" aria-label="Reply"></textarea>'
        . '<div class="msg-composer-bar"><label class="msg-attach" title="Attach a file (PDF, JPG, PNG, Word or Excel, up to ' . MESSAGE_ATTACHMENT_MAX_MB . ' MB)">'
        . icon('paperclip', 18) . '<span data-attach-name>Attach file</span><input type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls"></label>'
        . '<span class="msg-hint">Ctrl+Enter to send</span><button class="btn primary msg-send" type="submit">' . icon('send', 16) . 'Send</button></div></div></form>';
}

/* The conversation starts at the newest message; the reply box grows, sends on Ctrl+Enter and shows the file chosen. */
function hr_request_script(): void
{
    ?>
    <script>
        (function () {
            var thread = document.querySelector('.hr-request-thread');
            if (thread) thread.scrollTop = thread.scrollHeight;
            var form = document.querySelector('.hr-request-page .msg-composer');
            if (!form) return;
            var input = form.querySelector('textarea');
            var file = form.querySelector('input[type=file]');
            var name = form.querySelector('[data-attach-name]');
            input.addEventListener('input', function () {
                input.style.height = 'auto';
                input.style.height = Math.min(input.scrollHeight, 220) + 'px';
            });
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); form.requestSubmit(); }
            });
            file.addEventListener('change', function () {
                name.textContent = file.files.length ? file.files[0].name : 'Attach file';
                name.parentElement.classList.toggle('has-file', file.files.length > 0);
            });
            form.addEventListener('submit', function (event) {
                if (!input.value.trim() && !file.files.length) { event.preventDefault(); input.focus(); }
            });
        }());
    </script>
    <?php
}

/* ---------- Attendance corrections sent as requests (act_correction_create) ---------- */

/* The attendance correction a request was sent for, if any. */
function hr_request_correction(int $requestId): ?array
{
    ensure_attendance_corrections();
    $c = q('SELECT * FROM attendance_corrections WHERE hr_request_id = ? ORDER BY id DESC LIMIT 1', [$requestId])->fetch();
    return $c ?: null;
}

/* The correction above the conversation: what was asked, what the DTR shows now and its status. HR handling it
   (or anyone who may accept it) approves or declines it here, with an optional message to the employee. */
function hr_request_correction_panel(array $request, array $user, bool $asStaff, string $access = '', bool $own = false): void
{
    $c = hr_request_correction((int) $request['id']);
    if (!$c) return;
    $clock = function (?string $t): string { return $t ? date('g:i A', strtotime($t)) : ''; };
    $status = ['pending' => ['Waiting for a decision', 'warn'], 'approved' => ['Approved', 'ok'], 'rejected' => ['Declined', 'bad']][$c['status']] ?? [$c['status'], 'plain'];
    $emp = q('SELECT id, start_date, end_date FROM employees WHERE id = ?', [$c['emp_id']])->fetch();
    $now = '';
    if ($emp) {
        $day = new DateTimeImmutable($c['work_date']);
        $row = dtr_card(['id' => (int) $emp['id'], 'startDate' => $emp['start_date'], 'endDate' => $emp['end_date']], $day, $day, today())['rows'][0];
        $s = $row['slots'];
        // Morning and afternoon, as on the DTR: "7:50 AM – 12:00 PM · 1:00 PM – —"
        $pair = function ($a, $b) use ($clock) { return $a || $b ? ($clock($a) ?: '—') . ' – ' . ($clock($b) ?: '—') : ''; };
        $now = implode(' · ', array_filter([$pair($s['amIn'] ?? null, $s['amOut'] ?? null), $pair($s['pmIn'] ?? null, $s['pmOut'] ?? null)]));
        if ($now === '') $now = $row['note'] !== '' ? $row['note'] : 'No times';
    }
    $canDecide = $asStaff && $c['status'] === 'pending' && in_array($access, ['open', 'mine'], true) && (!$own || decides_own_requests($user)) && decision_allowed((int) $c['emp_id']);
    ?>
    <section class="hr-request-correction" aria-label="Attendance correction">
        <div class="hr-request-correction-head">
            <strong><?= icon('clock', 15) ?> Attendance correction</strong>
            <span class="badge <?= h($status[1]) ?>"><?= h($status[0]) ?></span>
        </div>
        <dl>
            <div><dt>Day</dt><dd><?= h((new DateTimeImmutable($c['work_date']))->format('D, M j, Y')) ?></dd></div>
            <div><dt>Filed by</dt><dd><?= h(request_actor_label($c['filed_by_name'] ?? '', $c['filed_by_role'] ?? '')) ?></dd></div>
            <div><dt>Asked for</dt><dd><?= h(correction_asked_text(correction_asked($c))) ?><small class="muted">The other times stay as recorded.</small></dd></div>
            <div><dt><?= $c['status'] === 'approved' ? 'DTR shows' : 'DTR shows now' ?></dt><dd><?= h($now) ?></dd></div>
        </dl>
        <?php if ($canDecide): ?>
            <?php post_form('correction.decide', ['id' => (int) $c['id']]); ?>
                <div class="field"><label for="correction-note">Message to <?= h(hr_request_name($request)) ?> <span class="muted">(optional)</span></label>
                    <textarea class="input" id="correction-note" name="note" rows="2" maxlength="1000" placeholder="Added to the request with your decision"></textarea></div>
                <div class="hr-request-correction-actions">
                    <button class="btn primary" type="submit" name="status" value="approved">Approve correction</button>
                    <button class="btn" type="submit" name="status" value="rejected">Decline</button>
                    <a class="btn ghost" href="<?= h(page_url('dtr', ['emp' => (int) $c['emp_id'], 'month' => substr($c['work_date'], 0, 7), 'half' => (int) substr($c['work_date'], 8, 2) <= 15 ? 'first' : 'second'])) ?>"><?= icon('file', 14) ?> Open DTR</a>
                </div>
                <?php if ($access === 'open'): ?><p class="hint">Deciding accepts this request: from then on only you can work on it.</p><?php endif; ?>
            </form>
        <?php elseif (!$asStaff && $c['status'] === 'pending'): ?>
            <div class="hr-request-correction-actions">
                <?php confirm_action('correction.cancel', 'Cancel correction', 'Cancel this correction request? HR won’t review it, and this request is marked resolved.', ['id' => (int) $c['id']]); ?>
            </div>
        <?php elseif ($asStaff && $c['status'] === 'pending' && $access === 'supervise'): ?>
            <p class="hint">Only <?= h(hr_request_handler_name(hr_request_assignee($request))) ?> decides it, unless you take the request over.</p>
        <?php endif; ?>
    </section>
    <?php
}

/* For the live check on every page (message-live): HR requests waiting for this HR member, or (employees, and
   HR members in their Personal workspace) requests HR replied to that they haven't opened. Works out the
   account's workspace from the session without extending the sign-in, like the rest of that check. */
function hr_request_live_counts(int $uid): array
{
    ensure_staff_roles();
    $u = q('SELECT id, account_role, is_super, staff_role, staff_role_until, employee_id FROM users WHERE id = ?', [$uid])->fetch();
    if (!$u) return ['hrWaiting' => null, 'hrReplied' => null];
    $isEmployee = $u['account_role'] === 'employee';
    $staffRole = $isEmployee ? effective_staff_role($u['staff_role'], $u['staff_role_until']) : '';
    $hrWorkspace = !$isEmployee || ($staffRole !== '' && ($_SESSION['workspace'] ?? 'hr') === 'hr');
    $user = ['id' => (int) $u['id'], 'accountRole' => $hrWorkspace ? 'admin' : 'employee', 'isSuper' => !$isEmployee && (bool) $u['is_super'],
        'staffRole' => $isEmployee ? $staffRole : null, 'staffRoleUntil' => $u['staff_role_until'],
        'employeeId' => $hrWorkspace ? null : (int) $u['employee_id'], 'selfEmployeeId' => $isEmployee ? (int) $u['employee_id'] : null];
    if (!$hrWorkspace) return ['hrWaiting' => null, 'hrReplied' => count(hr_request_unseen($uid))];
    return ['hrWaiting' => has_full_hr_access($user) ? hr_request_waiting_count($user) : null, 'hrReplied' => null];
}
