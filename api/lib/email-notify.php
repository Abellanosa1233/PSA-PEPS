<?php
declare(strict_types=1);

/* Email notifications: what the bell shows, by email too.
   - The employee gets a confirmation when a request of theirs is submitted, and hears when their leave, Special Order, travel order, COE or attendance correction is decided or returned.
   - Whoever acts next hears of a new request: HR (leave, Contact HR), the Secretary (a Special Order sent for review),
     focal persons (COE), the direct supervisor (travel orders).
   Set in Settings › Email notifications (off until someone turns it on), and each person can turn off their own in
   My profile › Account. email_notify() runs after an action succeeded (index.php, api/index.php); the emails go out once
   the page has been answered, and a failure never affects the action. Senders are the ones in api/config.php (message_mail).
   Signed copies, HR's replies and Mail alerts are emailed by their own code and don't follow these switches. */

const EMAIL_NOTIFY_MAX = 15; // people per event

function email_notify_settings(): array
{
    $v = q("SELECT v FROM settings WHERE k = 'emailNotify'")->fetchColumn();
    return array_merge(['on' => false, 'testTo' => '', 'siteUrl' => ''], $v ? (array) json_decode((string) $v, true) : []);
}

function email_sender_ready(): bool
{
    return (defined('GMAIL_SMTP_USER') && GMAIL_SMTP_USER !== '')
        || (defined('RESEND_API_KEY') && trim(RESEND_API_KEY) !== '' && defined('EMPLOYEE_MAIL_FROM') && trim(EMPLOYEE_MAIL_FROM) !== '');
}

/* Creates what's missing. Check first: DDL silently commits an open transaction. */
function ensure_email_notify(): void
{
    static $checked = false;
    if ($checked) return;
    if (!q("SELECT 1 FROM information_schema.columns WHERE table_schema = ? AND table_name = 'users' AND column_name = 'email_notify'", [DB_NAME])->fetchColumn()) {
        q('ALTER TABLE users ADD COLUMN email_notify TINYINT(1) NOT NULL DEFAULT 1');
    }
    if (!q("SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = 'email_log'", [DB_NAME])->fetchColumn()) {
        q("CREATE TABLE email_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            recipient VARCHAR(500) NOT NULL,          -- who it's for
            sent_to VARCHAR(160) NOT NULL DEFAULT '', -- the address used ('' = none on record)
            subject VARCHAR(200) NOT NULL,
            error VARCHAR(255) NULL                   -- NULL = sent
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $checked = true;
}

function email_notify_wanted(int $userId): bool
{
    ensure_email_notify();
    return (bool) q('SELECT email_notify FROM users WHERE id = ?', [$userId])->fetchColumn();
}

/* People to email: active employees, at their work email or else their personal one. Someone who turned emails off is left out. */
function email_people(string $where, array $params): array
{
    return q("SELECT e.id AS empId, u.id AS userId, e.first_name AS firstName, CONCAT(e.first_name, ' ', e.last_name) AS name,
                     COALESCE(NULLIF(TRIM(e.email), ''), NULLIF(TRIM(e.personal_email), ''), '') AS email
              FROM employees e LEFT JOIN users u ON u.employee_id = e.id
              WHERE e.status = 'Active' AND COALESCE(u.email_notify, 1) = 1 AND ($where)
              ORDER BY e.last_name, e.first_name LIMIT " . EMAIL_NOTIFY_MAX, $params)->fetchAll();
}

/* The people holding these roles (never Temporary past its end date). */
function email_role_holders(array $roles): array
{
    return email_people('u.staff_role IN (' . implode(',', array_fill(0, count($roles), '?')) . ") AND (u.staff_role <> 'temporary' OR u.staff_role_until >= CURDATE())", $roles);
}

/* The first of these groups of roles that anyone holds, other than $except (the person asking).
   Someone who turned emails off still holds the role: it isn't passed on to the next group. */
function email_first_holders(array $groups, int $except): array
{
    foreach ($groups as $roles) {
        if (q("SELECT 1 FROM users u JOIN employees e ON e.id = u.employee_id WHERE e.status = 'Active' AND e.id <> ? AND u.staff_role IN (" . implode(',', array_fill(0, count($roles), '?')) . ")
               AND (u.staff_role <> 'temporary' OR u.staff_role_until >= CURDATE()) LIMIT 1", array_merge([$except], $roles))->fetchColumn()) return email_role_holders($roles);
    }
    return [];
}

/* Who reviews a Special Order: the Secretary; with none, Temporary access, then the Office Head, then the Developer. */
function email_so_reviewers(int $except): array
{
    return email_first_holders([['secretary'], ['temporary'], ['office_head'], ['developer']], $except);
}

/* After an action succeeded: queues the emails it calls for. */
function email_notify(string $action, array $in, array $user, $result): void
{
    static $watched = ['leave.create', 'leave.decide', 'leave.cancel', 'employee.request.create', 'employee.request.decide', 'specialorder.generate',
        'specialorder.review', 'specialorder.return', 'coe.request', 'coe.verify', 'correction.create', 'correction.decide', 'hrrequest.send'];
    if (!in_array($action, $watched, true)) return;
    $result = is_array($result) ? $result : [];
    if (($result['changed'] ?? true) === false) return;
    try {
        $settings = email_notify_settings();
        if (!$settings['on']) return;
        ensure_email_notify();
        foreach (email_notify_events($action, $in, $user, $result) as $event) email_queue($event, $settings);
    } catch (Throwable $e) {
        error_log('[email-notify] ' . $action . ': ' . $e->getMessage());
        email_log_add('System', '', $action, 'Could not prepare this email. The server’s error log has the details.');
    }
}

/* What to send: [['to' => people, 'subject' =>, 'text' =>, 'page' =>, 'query' => [], 'hr' => bool]]. The person who did it isn't emailed. */
function email_notify_events(string $action, array $in, array $user, array $result): array
{
    $actorEmp = (int) ($user['selfEmployeeId'] ?? $user['employeeId'] ?? 0);
    $others = function (array $people, int $except = 0) use ($actorEmp) {
        return array_values(array_filter($people, function ($p) use ($actorEmp, $except) { return !in_array((int) $p['empId'], array_filter([$actorEmp, $except]), true); }));
    };
    $one = function ($empId) use ($others) { return $others(email_people('e.id = ?', [(int) $empId])); };
    $nameOf = function ($empId) { return (string) q("SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE id = ?", [(int) $empId])->fetchColumn(); };
    // Everyone with full HR access (has_full_hr_access): the same people the bell tells. The Super Admin has no employee record, so no email.
    $hr = function ($empId) use ($others) { return $others(email_role_holders(['office_head', 'hr_head', 'admin', 'developer']), (int) $empId); };
    // To whoever the request is for, also when they sent it themselves.
    $receipt = function ($empId, string $what, string $text, string $page, array $query = []) {
        return ['to' => email_people('e.id = ?', [(int) $empId]), 'subject' => 'We received your ' . $what, 'text' => $text, 'page' => $page, 'query' => $query];
    };
    $id = (int) ($result['id'] ?? $in['id'] ?? $in['requestId'] ?? 0);

    if (strpos($action, 'leave.') === 0) {
        $l = q('SELECT emp_id, leave_type, start_date, end_date, status, decision_note FROM leave_requests WHERE id = ?', [$id])->fetch();
        if (!$l) return [];
        $dates = special_order_dates((string) $l['start_date'], (string) $l['end_date']);
        if ($action === 'leave.create') {
            $type = mb_strtolower((string) $l['leave_type']);
            if ($l['status'] === 'approved') return [['to' => $one($l['emp_id']), 'subject' => 'Your leave was approved', 'text' => 'HR filed and approved your ' . $type . ' for ' . $dates . '.', 'page' => 'my-time-off']];
            if ($l['status'] !== 'pending') return [];
            // To HR, not the type or the reason: those are personal, and are read in the system.
            return [$receipt($l['emp_id'], 'leave request', 'Your request for ' . $type . ' for ' . $dates . ' was submitted. HR will review it, and you’ll get an email when it’s decided.', 'my-time-off'),
                ['to' => $hr($l['emp_id']), 'subject' => 'Leave request from ' . $nameOf($l['emp_id']),
                'text' => $nameOf($l['emp_id']) . ' requested leave for ' . $dates . '. It’s waiting for a decision.', 'page' => 'time-off', 'hr' => true]];
        }
        $done = $action === 'leave.cancel' ? 'cancelled' : ($l['status'] === 'approved' ? 'approved' : 'declined');
        return [['to' => $one($l['emp_id']), 'subject' => 'Your leave was ' . $done,
            'text' => 'Your ' . mb_strtolower((string) $l['leave_type']) . ' for ' . $dates . ' was ' . $done . '.' . email_note('Reason', $l['decision_note'] ?? ''), 'page' => 'my-time-off']];
    }

    if ($action === 'hrrequest.send' || $action === 'correction.create') {
        $requestId = (int) ($action === 'correction.create' ? $result['requestId'] ?? 0 : $id);
        $r = $requestId ? q('SELECT emp_id, subject FROM hr_requests WHERE id = ?', [$requestId])->fetch() : null;
        if (!$r) return [];
        return [$receipt($r['emp_id'], 'request to HR', 'HR received your request: “' . $r['subject'] . '”. You’ll get an email when they reply.', 'contact-hr', ['id' => $requestId]),
            ['to' => $hr($r['emp_id']), 'subject' => 'New request to HR from ' . $nameOf($r['emp_id']),
            'text' => $nameOf($r['emp_id']) . ' sent HR a request: “' . $r['subject'] . '”. It’s waiting for someone in HR to accept it.', 'page' => 'hr-requests', 'query' => ['id' => $requestId], 'hr' => true]];
    }

    if ($action === 'correction.decide') { // one sent as an HR request is answered there, by email too (act_correction_decide)
        $c = q('SELECT emp_id, work_date, status, hr_request_id FROM attendance_corrections WHERE id = ?', [$id])->fetch();
        if (!$c || $c['hr_request_id']) return [];
        $done = $c['status'] === 'approved' ? 'approved' : 'declined';
        return [['to' => $one($c['emp_id']), 'subject' => 'Your attendance correction was ' . $done,
            'text' => 'Your attendance correction for ' . date('F j, Y', strtotime($c['work_date'])) . ' was ' . $done . '.' . email_note('Note', $in['note'] ?? ''), 'page' => 'my-attendance']];
    }

    // The rest are in employee_requests: Special Orders, travel orders, memos and COEs.
    if ($action === 'coe.verify') $id = (int) ($in['requestId'] ?? 0);
    $r = q('SELECT id, emp_id, request_type, purpose, start_date, end_date, status, so_number, so_return_note FROM employee_requests WHERE id = ?', [$id])->fetch();
    if (!$r) return [];
    $name = $nameOf($r['emp_id']);
    $so = $r['request_type'] === 'special_order';
    $what = ['special_order' => 'Special Order', 'travel_order' => 'travel order', 'employment_memo' => 'employment memo'][$r['request_type']] ?? 'request';
    $about = '“' . $r['purpose'] . '” (' . special_order_dates((string) $r['start_date'], $r['end_date']) . ')';
    $open = $so ? ['page' => 'special-orders', 'query' => ['open' => $r['id']]] : ['page' => 'my-time-off'];
    switch ($action) {
        case 'employee.request.create':
            if ($so) return []; // the Secretary hears once the employee sends it (specialorder.generate)
            $manager = (int) q('SELECT manager_id FROM employees WHERE id = ?', [$r['emp_id']])->fetchColumn();
            return [$receipt($r['emp_id'], $what . ' request', 'Your ' . $what . ' request was submitted: ' . $about . '. You’ll get an email when it’s decided.', 'my-time-off'),
                ['to' => $manager ? $others(email_people('e.id = ?', [$manager]), (int) $r['emp_id']) : $hr($r['emp_id']),
                'subject' => 'New ' . $what . ' request from ' . $name, 'text' => $name . ' requested a ' . $what . ': ' . $about . '. It’s waiting for a decision.', 'page' => 'overview']];
        case 'employee.request.decide':
            $done = $r['status'] === 'approved' ? 'approved' : 'declined';
            return [['to' => $one($r['emp_id']), 'subject' => 'Your ' . $what . ' was ' . $done, 'text' => 'Your ' . $what . ' ' . $about . ' was ' . $done . '.'] + $open];
        case 'specialorder.generate':
            if (empty($result['sent'])) return [];
            return [$receipt($r['emp_id'], 'Special Order', 'Your Special Order ' . $about . ' was sent to the Secretary for review. You’ll get an email when it’s approved for printing or returned.', 'special-orders', ['open' => $r['id']]),
                ['to' => $others(email_so_reviewers((int) $r['emp_id']), (int) $r['emp_id']), 'subject' => 'Special Order to review from ' . $name,
                'text' => $name . ' filled in a Special Order: ' . $about . '. Please check it, then approve it for printing or return it with a note.', 'hr' => true] + $open];
        case 'specialorder.review':
            return [['to' => $one($r['emp_id']), 'subject' => 'Your Special Order was checked',
                'text' => 'The Secretary checked your Special Order ' . $about . ' and approved it for printing. Next, the CSS signs it. You’ll get the signed copy by email.'] + $open];
        case 'specialorder.return':
            return [['to' => $one($r['emp_id']), 'subject' => 'Your Special Order needs fixing',
                'text' => 'The Secretary returned your Special Order ' . $about . '. Fix it and send it again.' . email_note('What to fix', $r['so_return_note'])] + $open];
        case 'coe.request':
            $receipts = [$receipt($r['emp_id'], 'COE request', 'Your request for a Certificate of Employment was submitted. A focal person checks the details first. You’ll get an email when it’s verified, and again with the signed copy.', 'my-coe')];
            // Same test as coe_unverified_reason(): with nobody able to verify it, HR is told what to fix.
            if (!q("SELECT 1 FROM employees e JOIN users u ON u.employee_id = e.id WHERE e.status = 'Active' AND e.salary_grade >= ? AND e.id <> ? LIMIT 1", [COE_FOCAL_MIN_GRADE, $r['emp_id']])->fetchColumn()) {
                return array_merge($receipts, [['to' => $hr($r['emp_id']), 'subject' => 'COE request from ' . $name . ' can’t be verified yet',
                    'text' => $name . ' requested a Certificate of Employment. ' . coe_unverified_reason((int) $r['emp_id']), 'page' => 'coe-requests', 'hr' => true]]);
            }
            return array_merge($receipts, [['to' => $others(email_people('u.id IS NOT NULL AND e.salary_grade >= ?', [COE_FOCAL_MIN_GRADE]), (int) $r['emp_id']), 'subject' => 'COE request to verify from ' . $name,
                'text' => $name . ' requested a Certificate of Employment. A focal person (any one of you) checks the details and verifies it.', 'page' => 'my-coe', 'query' => ['tab' => 'verify']]]);
        case 'coe.verify':
            return [
                ['to' => $one($r['emp_id']), 'subject' => 'Your COE request was verified', 'text' => 'Your request for a Certificate of Employment was verified. Next, it’s printed and signed. You’ll get the signed copy by email.', 'page' => 'my-coe'],
                ['to' => $others(email_so_reviewers((int) $r['emp_id']), (int) $r['emp_id']), 'subject' => 'COE ready to print for ' . $name, 'text' => 'The Certificate of Employment request of ' . $name . ' was verified. It can now be printed for signature.', 'page' => 'coe-requests', 'hr' => true],
            ];
    }
    return [];
}

function email_note(string $label, $note): string
{
    $note = trim((string) $note);
    return $note === '' ? '' : "\n\n" . $label . ': ' . $note;
}

/* Adds an event's emails to the ones sent after the page is answered. With a testing address, one email goes there instead. */
function email_queue(array $event, array $settings): void
{
    if (!$event['to']) { // shown in Latest emails, so a missing role doesn't look like a broken sender
        email_log_add('Nobody', '', $event['subject'], 'Nobody to email: no one has the role for this, or they turned their emails off or did it themselves.');
        return;
    }
    $link = '';
    if ($settings['siteUrl'] !== '') { // a set address, not the one the browser asked for: that one can be made up
        $link = "\n\nOpen it: " . $settings['siteUrl'] . '/' . page_url($event['page'], ($event['query'] ?? []) + ['workspace' => !empty($event['hr']) ? 'hr' : 'self']);
    }
    $foot = "\n\n— \nPSA HRMS. To stop these emails, open My profile › Account & privacy.";
    if ($settings['testTo'] !== '') {
        $names = implode(', ', array_map(function ($p) { return $p['name'] . ($p['email'] === '' ? ' (no email on record)' : ''); }, $event['to']));
        email_send_later(['recipient' => 'Test: for ' . $names, 'email' => $settings['testTo'], 'subject' => '[Test] ' . $event['subject'],
            'text' => 'TESTING: this email would go to ' . $names . ".\n\n" . $event['text'] . $link . $foot]);
        return;
    }
    foreach ($event['to'] as $p) {
        email_send_later(['recipient' => $p['name'], 'email' => $p['email'], 'subject' => $event['subject'], 'text' => 'Hello ' . $p['firstName'] . ",\n\n" . $event['text'] . $link . $foot]);
    }
}

function email_send_later(array $mail): void
{
    static $queue = null;
    if ($queue === null) {
        $queue = new ArrayObject();
        register_shutdown_function(function () use (&$queue) {
            email_finish_response();
            foreach ($queue as $m) email_send_now($m);
        });
    }
    // Listed before it's sent, so one the server cuts off still shows in Latest emails.
    $mail['logId'] = email_log_add($mail['recipient'], $mail['email'], $mail['subject'], 'Not finished: the server stopped before this was sent.');
    $queue[] = $mail;
}

/* Answers the browser, so nobody waits for the mail server. */
function email_finish_response(): void
{
    ignore_user_abort(true);
    @set_time_limit(150);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); // their next page isn't held up either
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); return; }
    if (function_exists('litespeed_finish_request')) { litespeed_finish_request(); return; }
    if (!headers_sent() && ob_get_level() <= 1) {
        header('Connection: close');
        header('Content-Length: ' . (ob_get_level() ? (int) ob_get_length() : 0));
    }
    while (ob_get_level() > 0) if (!@ob_end_flush()) break;
    flush();
}

/* Sends one and records how it went. Returns the error, or null. */
function email_send_now(array $m): ?string
{
    try {
        $error = $m['email'] === '' ? 'No email on record.'
            : (!filter_var($m['email'], FILTER_VALIDATE_EMAIL) ? 'Not a valid email address.'
            : message_mail($m['email'], $m['subject'] . ' — PSA HRMS', $m['text'], null, '<hrms-note-' . bin2hex(random_bytes(8)) . '@psa-hrms>'));
    } catch (Throwable $e) {
        error_log('[email-notify] send: ' . $e->getMessage());
        $error = 'The email could not be sent.';
    }
    if (!empty($m['logId'])) {
        try {
            q('UPDATE email_log SET error = ? WHERE id = ?', [$error === null ? null : mb_substr($error, 0, 255), $m['logId']]);
        } catch (Throwable $e) {
            error_log('[email-notify] log: ' . $e->getMessage());
        }
    } else email_log_add($m['recipient'], $m['email'], $m['subject'], $error);
    return $error;
}

/* Returns the row's id, or 0 when it couldn't be saved. */
function email_log_add(string $recipient, string $sentTo, string $subject, ?string $error): int
{
    try {
        q('INSERT INTO email_log (recipient, sent_to, subject, error) VALUES (?, ?, ?, ?)',
            [mb_substr($recipient, 0, 500), mb_substr($sentTo, 0, 160), mb_substr($subject, 0, 200), $error === null ? null : mb_substr($error, 0, 255)]);
        $id = (int) db()->lastInsertId();
        if (random_int(1, 50) === 1) q('DELETE FROM email_log WHERE created_at < NOW() - INTERVAL 90 DAY');
        return $id;
    } catch (Throwable $e) {
        error_log('[email-notify] log: ' . $e->getMessage());
        return 0;
    }
}

/* ---------- Settings › Email notifications (full HR access) and each person's own switch ---------- */
function email_notify_admin(array $user): void
{
    if (!is_admin($user) || !has_full_hr_access($user)) fail('Only HR can change the email notifications.', 403);
}

function email_address_in(array $in, string $key, string $label, bool $required): string
{
    $email = strtolower(str_in($in, $key, 160, $required, $label));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address, like name@gmail.com.', 422, $key);
    return $email;
}

function act_email_settings(array $in, array $user): array
{
    email_notify_admin($user);
    $url = rtrim(str_in($in, 'siteUrl', 200, false, 'System address'), '/');
    if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https?://[^\s?#]+$~i', $url))) fail('Enter the system’s address, like https://psa-hrms.ct.ws.', 422, 'siteUrl');
    $testTo = email_address_in($in, 'testTo', 'Testing address', false);
    ensure_email_notify();
    $on = !empty($in['on']);
    set_setting('emailNotify', ['on' => $on, 'testTo' => $testTo, 'siteUrl' => $url]);
    return ['on' => $on];
}

/* Sent while they wait, so they see the mail server's answer. */
function act_email_test(array $in, array $user): array
{
    email_notify_admin($user);
    ensure_email_notify();
    $to = email_address_in($in, 'to', 'Email address', true);
    $error = email_send_now(['recipient' => 'Test email', 'email' => $to, 'subject' => 'Test email',
        'text' => "This is a test from PSA HRMS. If you can read it, the system can send email.\n\n— \nPSA HRMS"]);
    if ($error !== null) fail('The test email was not sent. ' . $error, 422);
    return ['to' => $to];
}

function act_profile_notify_save(array $in, array $user): array
{
    ensure_email_notify();
    q('UPDATE users SET email_notify = ? WHERE id = ?', [empty($in['on']) ? 0 : 1, $user['id']]);
    return [];
}

/* The system's address as this browser opened it, to fill in the setting for the first time. */
function email_site_url_guess(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $origin = lan_origin() ?: ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'); // on this computer: the address others on the Wi-Fi can open
    return $origin . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
}

function email_settings_panel(array $user): void
{
    ensure_email_notify();
    $s = email_notify_settings();
    $own = email_people('e.id = ?', [(int) ($user['selfEmployeeId'] ?? 0)])[0]['email'] ?? '';
    $missing = (int) q("SELECT COUNT(*) FROM employees WHERE status = 'Active' AND TRIM(COALESCE(email, '')) = '' AND TRIM(COALESCE(personal_email, '')) = ''")->fetchColumn();
    $total = (int) q("SELECT COUNT(*) FROM employees WHERE status = 'Active'")->fetchColumn();
    card('Email notifications', 'settings-email');
    echo '<p class="settings-card-description">Emails the employee when they submit a request and when it’s approved, declined or returned, and whoever acts next when a new request comes in. The bell keeps working either way.</p>';
    if (!email_sender_ready()) echo '<p class="signed-copy-reopened"><strong>No email sender yet.</strong> Add the Gmail address and app password in <code>api/config.php</code> on this server. Nothing can be sent until then.</p>';
    post_form('email.settings');
    echo '<fieldset class="settings-fields"><legend>Sending</legend><label class="check-line"><input type="checkbox" name="on" value="1"' . ($s['on'] ? ' checked' : '') . '> <span>Send email notifications</span></label>'
        . '<div class="settings-fields-grid">';
    field('siteUrl', 'System address (for the links in the emails)', $s['siteUrl'] !== '' ? $s['siteUrl'] : email_site_url_guess(), 'text', false, '', ['maxlength' => '200', 'placeholder' => 'https://psa-hrms.ct.ws']);
    field('testTo', 'Testing: send everything to this address instead', $s['testTo'], 'email', false, '', ['maxlength' => '160', 'placeholder' => 'Leave blank to email the real people']);
    echo '</div>';
    if ($missing) echo '<p class="muted">' . $missing . ' of ' . $total . ' active employees have no email on record, so they get none. Add it in Personal Data Sheet → the employee.</p>';
    echo '</fieldset>';
    end_form('Save');
    echo '<div class="settings-email-test"><h3>Send a test email</h3>';
    post_form('email.test');
    field('to', 'Send to', $own, 'email', true, '', ['maxlength' => '160']);
    end_form('Send test email');
    echo '</div><h3>Latest emails</h3>';
    $rows = q('SELECT created_at, recipient, sent_to, subject, error FROM email_log ORDER BY id DESC LIMIT 20')->fetchAll();
    if (!$rows) echo '<p class="muted">None yet. Each notification shows here with whether it was sent.</p>';
    else web_table(['When', 'For', 'About', 'Result'], array_map(function ($r) {
        return [
            date('M j, g:i A', strtotime($r['created_at'])),
            function () use ($r) { echo '<strong>' . h($r['recipient']) . '</strong>' . ($r['sent_to'] !== '' ? '<span class="sub">' . h($r['sent_to']) . '</span>' : ''); },
            $r['subject'],
            function () use ($r) { echo '<span class="badge ' . ($r['error'] === null ? 'ok' : 'bad') . '">' . ($r['error'] === null ? 'Sent' : 'Not sent') . '</span>' . ($r['error'] !== null ? '<span class="sub">' . h($r['error']) . '</span>' : ''); },
        ];
    }, $rows));
    echo '</section>';
}
