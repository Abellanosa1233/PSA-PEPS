<?php
declare(strict_types=1);

function action_handler(string $action): string
{
    static $writeActions = [
        'employee.save' => 'act_employee_save', 'employee.status' => 'act_employee_status', 'employee.delete' => 'act_employee_delete',
        'employee.request.create' => 'act_employee_request_create', 'employee.request.decide' => 'act_employee_request_decide',
        'employee.request.cancel' => 'act_employee_request_cancel',
        // Special Orders: HR/secretary; employees only as allowed in authorize_action (edit their own SO)
        'specialorder.generate' => 'act_special_order_generate', 'specialorder.email' => 'act_special_order_email',
        'specialorder.update' => 'act_special_order_update', 'specialorder.numbering' => 'act_special_order_numbering',
        'specialorder.review' => 'act_special_order_review', 'specialorder.return' => 'act_special_order_return', // the Secretary checks the SO the employee filled in
        'email.settings' => 'act_email_settings', 'email.test' => 'act_email_test', 'profile.notify.save' => 'act_profile_notify_save', // api/lib/email-notify.php
        'coe.request' => 'act_coe_request',
        'signedcopy.reopen' => 'act_signed_copy_reopen', // the Office Head and the Secretary (can_reopen_signed_copy)
        'coe.update' => 'act_coe_update',
        'coe.verify' => 'act_coe_verify', // a focal person (SG 11 and above) checks a COE request before HR sends it
        'leave.create' => 'act_leave_create', 'leave.decide' => 'act_leave_decide', 'leave.cancel' => 'act_leave_cancel',
        // Vacation/sick leave credits and COC batches (api/lib/leave-credits.php); the workbook import is in index.php
        'leave.credits.save' => 'act_leave_credits_save', 'coc.add' => 'act_coc_add', 'coc.delete' => 'act_coc_delete', 'leave.balance.adjust' => 'act_leave_balance_adjust',
        'leave.import.apply' => 'act_leave_import_apply', 'leave.import.cancel' => 'act_leave_import_cancel', // api/lib/leave-import.php
        'attendance.set' => 'act_attendance_set', 'attendance.fill' => 'act_attendance_fill', 'attendance.clock' => 'act_attendance_clock',
        'event.save' => 'act_event_save', 'event.delete' => 'act_event_delete', 'event.done' => 'act_event_done',
        'position.save' => 'act_position_save', 'position.status' => 'act_position_status', 'position.delete' => 'act_position_delete',
        'candidate.save' => 'act_candidate_save', 'candidate.move' => 'act_candidate_move',
        'settings.save' => 'act_settings_save', 'workspace.view' => 'act_workspace_view', 'profile.save' => 'act_profile_save',
        'password.change' => 'act_password_change', 'username.change' => 'act_username_change',
        'account.create' => 'act_account_create', 'account.password' => 'act_account_password', 'account.remove' => 'act_account_remove',
        'admin.create' => 'act_admin_create',
        'role.set' => 'act_role_set', 'role.transfer' => 'act_role_transfer', 'role.transfer.decide' => 'act_role_transfer_decide', 'role.transfer.cancel' => 'act_role_transfer_cancel', 'role.office.handover' => 'act_office_handover', 'role.office.stepdown' => 'act_office_stepdown', 'role.stepdown' => 'act_role_stepdown', 'workspace.switch' => 'act_workspace_switch',
        'employee.position.add' => 'act_employee_position_add', 'employee.position.delete' => 'act_employee_position_delete',
        'vehicle.add' => 'act_vehicle_add', 'vehicle.delete' => 'act_vehicle_delete',
        'announcement.save' => 'act_announcement_save', 'announcement.delete' => 'act_announcement_delete',
        'correction.create' => 'act_correction_create', 'correction.cancel' => 'act_correction_cancel', 'correction.decide' => 'act_correction_decide',
        'profile.personal.save' => 'act_profile_personal_save', 'profile.emergency.save' => 'act_profile_emergency_save',
        'profile.email.save' => 'act_profile_email_save',
        'document.delete' => 'act_document_delete', 'document.acknowledge' => 'act_document_acknowledge',
        'dtr.edit' => 'act_dtr_edit', // authorized HR edit a day on an employee's DTR (api/lib/dtr.php)
        'pds.save' => 'act_pds_save', // HR edits an employee's Personal Data Sheet, an employee their own (api/lib/pds.php)
        'record.change.review' => 'act_record_change_review', // an employee confirms HR's changes to their details; HR reviews an employee's own (api/lib/record-changes.php)
        // Contact HR (api/lib/hr-requests.php); the web form passes its attachment in index.php
        'hrrequest.send' => 'act_hr_request_send', 'hrrequest.reply' => 'act_hr_request_reply',
        'hrrequest.close' => 'act_hr_request_close', 'hrrequest.reopen' => 'act_hr_request_reopen',
        'hrrequest.accept' => 'act_hr_request_accept', 'hrrequest.transfer' => 'act_hr_request_transfer',
    ];
    if (!isset($writeActions[$action])) fail('Unknown action.', 404);
    return $writeActions[$action];
}

/* The single gate for every write an employee account makes. HR administrators may do
   anything; employees may only act on their own records, plus approve or decline their
   direct reports' Special and Travel Orders. Leave is HR-only: supervisors can't decide
   (or even see) their team's leave, so nobody learns of a colleague's planned time off.
   Inputs that name an employee are overwritten with the signed-in employee, so a
   tampered form can't act for someone else. */
function authorize_action(string $action, array &$in, array $user): void
{
    if (is_admin($user)) {
        // HR workspace: held to the person's role (api/lib/roles.php).
        authorize_staff_action($action, $in, $user);
        return;
    }
    $me = (int) $user['employeeId'];
    switch ($action) {
        case 'workspace.switch':
            if (empty($user['staffRole'])) fail('Your account has no HR workspace.', 403);
            return;

        case 'password.change':
        case 'username.change':
        case 'profile.email.save':
        case 'profile.notify.save':     // their own email notifications on or off
        case 'profile.photo':
        case 'profile.photo.remove':
        case 'record.change.review':    // act_record_change_review allows only the employee's own record
        case 'coe.verify':              // act_coe_verify allows only focal persons (SG 11 and above), never on their own request
            return;

        case 'attendance.clock':
        case 'employee.request.create':
        case 'coe.request':
        case 'employee.request.cancel':
        case 'correction.create':   // corrections go to HR (correction.decide is HR-only)
        case 'correction.cancel':
        case 'profile.personal.save':   // employees edit only their own personal and emergency details
        case 'profile.emergency.save':
        case 'pds.save':                // their own Personal Data Sheet. Edits to their details wait for HR to confirm (record_change_hold)
        case 'document.acknowledge':    // document.upload and document.delete are HR-only
            $in['empId'] = $me;
            return;

        case 'leave.create':
            $in['empId'] = $me;
            unset($in['approveNow']);
            if (trim((string) ($in['reason'] ?? '')) === '') fail('Add a reason so HR can review your request.', 422, 'reason');
            if ($missing = leave_form_missing($in)) fail($missing[0], 422, $missing[1]);
            return;

        case 'hrrequest.send':
        case 'hrrequest.reply':
        case 'hrrequest.close':
            // Contact HR: the act_ functions allow only the employee's own requests (hrrequest.reopen is HR-only).
            return;

        case 'message.send':
            // Anyone may message another account; act_message_send always sends as the signed-in account
            // and replies only within conversations the account is part of.
            return;

        case 'specialorder.update':
            // Employees may correct a Special Order they are on until the Secretary approves it for printing. "id" is the SO
            // itself (the lead request); for a group SO the change applies to every participant, as for HR.
            $leadId = (int) ($in['id'] ?? 0);
            $request = q("SELECT emp_id, status, generated_at, signed_at, so_reviewed_at FROM employee_requests WHERE id = ? AND request_type = 'special_order' AND so_group_id IS NULL", [$leadId])->fetch();
            $onIt = $request && q('SELECT COUNT(*) FROM employee_requests WHERE (id = ? OR so_group_id = ?) AND emp_id = ?', [$leadId, $leadId, $me])->fetchColumn();
            if (!$onIt) fail('You can only edit your own Special Orders.', 403);
            if ($request['signed_at']) fail('This Special Order is already signed, so it can no longer be edited. Contact your HR administrator for changes.', 403);
            if ($request['status'] === 'rejected') fail('This request was declined, so it can no longer be edited.', 403);
            if ($request['so_reviewed_at']) fail(SO_REVIEWED_REASON, 403);
            // Adding people to a prepared SO: the person who requested it, like on the request form.
            if (!empty($in['persons']) && $request['generated_at'] && (int) $request['emp_id'] !== $me) fail('Only the person who requested this Special Order can add people to it.', 403);
            return;

        case 'specialorder.generate':
            // The employee who asked fills in the SO/RTA document; from then on everyone on it may edit it, until the
            // Secretary approves it for printing. The Secretary keeps the SO number and the header logo for all SOs.
            // Participants can be added and removed here (never the requester: act_special_order_generate
            // keeps them), with each one's accommodation and travel time.
            $leadId = (int) ($in['id'] ?? 0);
            $so = q("SELECT so_number, status, generated_at, signed_at, so_reviewed_at FROM employee_requests WHERE id = ? AND request_type = 'special_order' AND so_group_id IS NULL", [$leadId])->fetch();
            $people = $so ? q('SELECT emp_id, so_accommodation, so_travel_time FROM employee_requests WHERE id = ? OR so_group_id = ?', [$leadId, $leadId])->fetchAll() : [];
            if (!in_array($me, array_map('intval', array_column($people, 'emp_id')), true)) fail('You can only edit Special Orders you are on.', 403);
            if ($so['signed_at']) fail('This Special Order is already signed, so it can no longer be edited. Contact your HR administrator for changes.', 403);
            if ($so['status'] === 'rejected') fail('This request was declined, so it can no longer be edited.', 403);
            if ($so['so_reviewed_at']) fail(SO_REVIEWED_REASON, 403);
            $in['soNumber'] = (string) $so['so_number'];
            unset($in['resetSoLogo']);
            return;

        case 'specialorder.sign':
        case 'coe.send':
            fail(signed_copy_refusal($user, (int) ($in[SIGNED_COPY_ACTIONS[$action]] ?? 0)), 403); // the Secretary's, in the HR workspace

        case 'leave.cancel':
            $leave = q('SELECT emp_id, status FROM leave_requests WHERE id = ?', [(int) ($in['id'] ?? 0)])->fetch();
            if (!$leave || (int) $leave['emp_id'] !== $me) fail('You can only cancel your own requests.', 403);
            if ($leave['status'] === 'approved') fail('Approved time off can only be cancelled by HR. Contact your HR administrator.', 403);
            if ($leave['status'] !== 'pending') fail('This request was already ' . ($leave['status'] === 'rejected' ? 'declined' : $leave['status']) . '.');
            return;

        case 'leave.decide':
            fail('Leave requests are approved by HR only.', 403);

        case 'employee.request.decide':
            $in['reviewerId'] = $me; // act_employee_request_decide checks the reviewer is the direct supervisor
            return;
    }
    fail('Your account doesn’t have access to that. Ask your HR administrator.', 403);
}

function account_action(string $action, array $in): array
{
    switch ($action) {
        case 'install':
            if (installed() && has_users()) fail('Horizon HRMS is already set up.', 403);
            check_setup_key($in);
            install_schema();
            ensure_default_admin();
            return ['ok' => true];

        case 'setup':
            if (!installed()) fail('Set up the database first.', 409);
            if (has_users()) fail('An administrator account already exists. Sign in instead.', 403);
            check_setup_key($in);
            $username = strtolower(str_in($in, 'username', 60, true, 'Username'));
            if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) fail('Usernames use 3–60 letters, numbers, dots, dashes or underscores.');
            $pw = (string) ($in['password'] ?? '');
            if (strlen($pw) < 8) fail('Choose a password with at least 8 characters.');
            q('INSERT INTO users (username, display_name, role_title, password_hash) VALUES (?,?,?,?)', [
                $username, str_in($in, 'name', 120, true, 'Your name'), str_in($in, 'role', 120, false) ?: 'HR administrator', password_hash($pw, PASSWORD_DEFAULT),
            ]);
            sign_in_account((int) db()->lastInsertId());
            return build_state(require_user());

        case 'login':
            $username = strtolower(trim((string) ($in['username'] ?? '')));
            $password = (string) ($in['password'] ?? '');
            if ($username === '') fail('Please enter your username.', 422, 'username');
            if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
                fail('Username must be 3–60 characters and may contain only letters, numbers, periods, hyphens, and underscores.', 422, 'username');
            }
            if ($password === '') fail('Please enter your password.', 422, 'password');
            ensure_account_columns();
            $u = q('SELECT u.id, u.password_hash, u.account_role, e.status AS employee_status
                    FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.username = ?', [$username])->fetch();
            if (!$u || !password_verify($password, $u['password_hash'])) {
                system_log_sign_in(null, $username, false, 'wrong username or password');
                usleep(400000);
                fail('The username or password is incorrect.', 401);
            }
            if ($u['account_role'] !== 'admin' && ($u['account_role'] !== 'employee' || $u['employee_status'] !== 'Active')) {
                system_log_sign_in(null, $username, false, 'account no longer active');
                fail('This account is no longer active. Contact your HR administrator.', 403);
            }
            sign_in_account((int) $u['id']);
            system_log_sign_in(current_user(), $username, true);
            return build_state(require_user());

        case 'logout':
            start_session();
            if ($leaving = current_user()) system_log_write($leaving, 'logout', 'Sign-in', 'Signed out', (int) ($leaving['employeeId'] ?? 0) ?: (int) ($leaving['selfEmployeeId'] ?? 0) ?: null);
            release_account_session();
            $_SESSION = [];
            session_destroy();
            return ['ok' => true];
    }
    fail('Unknown action.', 404);
}
