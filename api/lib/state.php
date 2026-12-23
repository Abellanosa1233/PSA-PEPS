<?php
declare(strict_types=1);

/* Everything the frontend needs in one payload. Small enough for a team of a few hundred. */
function build_state(array $user): array
{
    sync_assignment_attendance();
    $hm = function (?string $t) { return $t === null ? '' : substr($t, 0, 5); };
    ensure_salary_grade();
    ensure_coe_verification();

    $employees = array_map(function ($e) {
        return [
            'id' => (int) $e['id'], 'firstName' => $e['first_name'], 'lastName' => $e['last_name'],
            'email' => (string) ($e['email'] ?? ''), 'phone' => $e['phone'], 'title' => $e['title'], 'department' => $e['department'],
            'location' => $e['location'], 'type' => $e['emp_type'], 'startDate' => $e['start_date'], 'endDate' => $e['end_date'], 'endReason' => $e['end_reason'] ?? null,
            'salary' => (float) $e['salary'], 'managerId' => $e['manager_id'] === null ? null : (int) $e['manager_id'], 'status' => $e['status'],
            'biometricId' => $e['biometric_id'] ?? null,
            'salaryGrade' => isset($e['salary_grade']) ? (int) $e['salary_grade'] : null, // SG 11 and above verify COE requests
            // Personal and emergency details: blanked for everyone except the employee and HR (see scope_state_to_employee)
            'preferredName' => $e['preferred_name'] ?? null, 'personalEmail' => $e['personal_email'] ?? null, 'homeAddress' => $e['home_address'] ?? null,
            'emergencyName' => $e['emergency_name'] ?? null, 'emergencyRelationship' => $e['emergency_relationship'] ?? null, 'emergencyPhone' => $e['emergency_phone'] ?? null,
        ];
    }, q('SELECT * FROM employees ORDER BY first_name, last_name')->fetchAll());

    ensure_leave_extras();
    ensure_request_actors(); // who filed each request (api/lib/request-actors.php)
    $leaves = array_map(function ($l) {
        $days = (float) $l['days'];
        return [
            'id' => (int) $l['id'], 'empId' => (int) $l['emp_id'], 'type' => $l['leave_type'], 'start' => $l['start_date'],
            'end' => $l['end_date'], 'days' => $days == floor($days) ? (int) $days : $days, 'status' => $l['status'], 'reason' => $l['reason'], 'createdAt' => $l['created_at'],
            'dayLength' => $l['day_length'], 'hasAttachment' => (bool) $l['has_attachment'], 'decidedAt' => $l['decided_at'],
            'detail' => $l['detail'], 'detailText' => $l['detail_text'], 'commutation' => $l['commutation'], // for the printed leave form
            'decisionNote' => $l['decision_note'], // why HR declined or someone cancelled it
            'filedBy' => request_actor_label($l['filed_by_name'], $l['filed_by_role']),
            'decidedBy' => $l['status'] === 'pending' ? '' : request_actor_label($l['decided_by_name'], $l['decided_by_role']),
        ];
    }, q('SELECT id, emp_id, leave_type, start_date, end_date, days, status, reason, created_at, decided_at, day_length, detail, detail_text, commutation, decision_note, filed_by_name, filed_by_role, decided_by_name, decided_by_role, attachment IS NOT NULL AS has_attachment
          FROM leave_requests ORDER BY created_at DESC, id DESC')->fetchAll()); // newest filed first; the document itself is never loaded here

    ensure_special_orders();
    $employeeRequests = array_map(function ($r) {
        $decidedBy = $r['reviewer_user_name'] ?: trim(($r['reviewer_first_name'] ?? '') . ' ' . ($r['reviewer_last_name'] ?? ''));
        return [
            'id' => (int) $r['id'], 'empId' => (int) $r['emp_id'], 'type' => $r['request_type'],
            'purpose' => $r['purpose'], 'destination' => $r['destination'], 'start' => $r['start_date'],
            'end' => $r['end_date'], 'details' => $r['details'], 'status' => $r['status'],
            'coeDocumentId' => isset($r['coe_document_id']) ? (int) $r['coe_document_id'] : null,
            'decisionRole' => $r['decision_role'], 'decidedBy' => $decidedBy, 'decidedAt' => $r['decided_at'],
            'createdAt' => $r['created_at'],
            'verifiedAt' => $r['coe_verified_at'], 'verifiedBy' => $r['coe_verified_name'], // COE: checked by a focal person
            'filedBy' => request_actor_label($r['filed_by_name'], $r['filed_by_role']),
            // Special Order document (see special-orders.php); the signed file itself is never loaded here
            'soNumber' => $r['so_number'], 'soTitle' => $r['so_title'], 'soOffice' => $r['so_office'], 'soBody' => $r['so_body'], 'soMeta' => special_order_meta($r['so_meta']),
            'signatoryName' => $r['signatory_name'], 'signatoryTitle' => $r['signatory_title'],
            'preparedBy' => $r['preparer_name'], // who filled in the SO/RTA; the CSS's signature is the approval
            'submittedAt' => $r['so_submitted_at'], 'reviewedAt' => $r['so_reviewed_at'], 'reviewedBy' => (string) $r['so_reviewed_name'], // the Secretary's review
            'returnedAt' => $r['so_returned_at'], 'returnNote' => (string) $r['so_return_note'],
            'generatedAt' => $r['generated_at'], 'signedAt' => $r['signed_at'], 'hasSignedFile' => (bool) $r['has_signed_file'],
            'emailedAt' => $r['emailed_at'], 'emailError' => $r['email_error'], 'calendarAdded' => (bool) $r['calendar_added'],
            'groupId' => $r['so_group_id'] === null ? null : (int) $r['so_group_id'],
            'accommodation' => $r['so_accommodation'] ?: 'LIVE-OUT', 'travelTime' => $r['so_travel_time'] ?: 'INCLUSIVE',
        ];
    }, q('SELECT r.id, r.emp_id, r.request_type, r.purpose, r.destination, r.start_date, r.end_date, r.details, r.status, r.coe_document_id,
                 r.decision_role, r.decided_at, r.created_at, r.so_number, r.so_title, r.so_office, r.so_body, r.so_meta, r.signatory_name, r.signatory_title,
                 r.generated_at, r.signed_at, r.signed_file IS NOT NULL AS has_signed_file, r.emailed_at, r.email_error, r.calendar_added,
                 r.so_group_id, r.so_accommodation, r.so_travel_time, r.filed_by_name, r.filed_by_role, r.coe_verified_at, r.coe_verified_name,
                 r.so_submitted_at, r.so_reviewed_at, r.so_reviewed_name, r.so_returned_at, r.so_return_note,
                 u.display_name AS reviewer_user_name, e.first_name AS reviewer_first_name, e.last_name AS reviewer_last_name,
                 g.display_name AS preparer_name
          FROM employee_requests r LEFT JOIN users u ON u.id=r.decided_by_user_id LEFT JOIN users g ON g.id=r.generated_by
          LEFT JOIN employees e ON e.id=r.decided_by_employee_id ORDER BY r.created_at DESC, r.id DESC')->fetchAll());
    $employeeRequests = special_order_share_documents($employeeRequests);

    $attendance = [];
    $since = (new DateTime('-120 days'))->format('Y-m-d');
    foreach (q('SELECT * FROM attendance WHERE work_date >= ?', [$since])->fetchAll() as $a) {
        $attendance[$a['work_date']][(string) $a['emp_id']] = ['status' => $a['status'], 'in' => $hm($a['time_in']), 'out' => $hm($a['time_out'])];
    }
    $attendance = array_map(function ($day) { return (object) $day; }, $attendance);

    ensure_announcements(); // the events table is up to date (columns, SO events for everyone) before it is read
    $events = array_map(function ($e) use ($hm) {
        return [
            'id' => (int) $e['id'], 'date' => $e['event_date'], 'start' => $hm($e['start_time']), 'end' => $hm($e['end_time']),
            'title' => $e['title'], 'detail' => $e['detail'], 'forEmployees' => !empty($e['for_employees']),
            'importance' => isset(EVENT_IMPORTANCE[$e['importance'] ?? '']) ? $e['importance'] : 'normal',
            'source' => $e['source'] ?? null, // null: added by HR, so editable
            'createdAt' => $e['created_at'] ?? null,
            'doneAt' => $e['done_at'] ?? null, // marked as done: shown crossed out
            'noWork' => NO_WORK_PARTS[(int) ($e['no_work'] ?? 0)] ?? '', // full, am, pm, or '' on a work day
        ];
    }, q('SELECT * FROM events ORDER BY event_date, start_time')->fetchAll());

    $positions = array_map(function ($p) {
        return [
            'id' => (int) $p['id'], 'title' => $p['title'], 'department' => $p['department'], 'type' => $p['emp_type'],
            'location' => $p['location'], 'status' => $p['status'], 'createdAt' => $p['created_at'],
        ];
    }, q('SELECT * FROM positions ORDER BY status = "open" DESC, created_at DESC')->fetchAll());

    $candidates = array_map(function ($c) {
        return [
            'id' => (int) $c['id'], 'positionId' => (int) $c['position_id'], 'name' => $c['name'], 'email' => $c['email'],
            'source' => $c['source'], 'stage' => $c['stage'], 'appliedAt' => $c['applied_at'],
            'employeeId' => $c['employee_id'] === null ? null : (int) $c['employee_id'],
        ];
    }, q('SELECT * FROM candidates ORDER BY applied_at DESC')->fetchAll());

    $state = [
        'user' => $user,
        'today' => today(),
        'settings' => settings(),
        'employees' => $employees,
        'leaves' => $leaves,
        'employeeRequests' => $employeeRequests,
        'attendance' => (object) $attendance,
        'events' => $events,
        'positions' => $positions,
        'candidates' => $candidates,
    ];
    ensure_announcements();
    $state['announcements'] = array_map(function ($a) {
        return ['id' => (int) $a['id'], 'title' => $a['title'], 'body' => $a['body'], 'createdAt' => $a['created_at']];
    }, q('SELECT id, title, body, created_at FROM announcements ORDER BY created_at DESC, id DESC LIMIT 20')->fetchAll());
    // Attendance correction requests (pending, plus decisions from the last 60 days)
    ensure_attendance_corrections();
    $hmOrNull = function ($t) { return $t === null ? null : substr($t, 0, 5); };
    $state['corrections'] = array_map(function ($c) use ($hmOrNull) {
        return ['id' => (int) $c['id'], 'empId' => (int) $c['emp_id'], 'date' => $c['work_date'], 'in' => $hmOrNull($c['time_in']), 'out' => $hmOrNull($c['time_out']), 'asked' => correction_asked($c),
            'reason' => $c['reason'], 'status' => $c['status'], 'createdAt' => $c['created_at'], 'decidedAt' => $c['decided_at'],
            'requestId' => isset($c['hr_request_id']) ? ((int) $c['hr_request_id'] ?: null) : null,
            'filedBy' => request_actor_label($c['filed_by_name'] ?? '', $c['filed_by_role'] ?? '')];
    }, q("SELECT * FROM attendance_corrections WHERE status = 'pending' OR decided_at >= NOW() - INTERVAL 60 DAY ORDER BY created_at DESC, id DESC")->fetchAll());
    $state['documents'] = documents_state($user); // already limited to what this account may see
    if (!is_admin($user)) return scope_state_to_employee($state, (int) $user['employeeId']);

    // HR sees which employees can sign in (usernames only, never passwords).
    ensure_account_columns();
    $accounts = [];
    foreach (q("SELECT employee_id, username, must_change_password FROM users WHERE account_role = 'employee' AND employee_id IS NOT NULL")->fetchAll() as $a) {
        $accounts[(string) $a['employee_id']] = ['username' => $a['username'], 'mustChangePassword' => (bool) $a['must_change_password']];
    }
    $state['accounts'] = (object) $accounts;
    return $state;
}

function current_chief_statistical_specialists(): array
{
    $date = today();
    return q("SELECT CONCAT(first_name, ' ', last_name) FROM employees
              WHERE status = 'Active' AND LOWER(TRIM(title)) IN ('chief statistical specialist', 'css')
                AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)
              LIMIT 2", [$date, $date])->fetchAll(PDO::FETCH_COLUMN);
}

function coe_requests_for_staff(array $user, ?int $id = null): array
{
    if (!is_admin($user)) fail('You do not have access to the COE requests dashboard.', 403);
    ensure_employee_requests_table();
    ensure_profile_details();
    ensure_request_actors();
    ensure_coe_verification();
    $filter = $id === null ? '' : ' AND r.id = ?';
    return array_map(function ($r) { return $r + ['filedBy' => request_actor_label($r['filed_by_name'], $r['filed_by_role'])]; }, q("SELECT r.id, r.emp_id AS empId, CONCAT(e.first_name, ' ', e.last_name) AS employeeName, e.emp_type AS employmentType,
                     r.request_type AS type, r.purpose, r.destination, r.details,
                     r.start_date AS start, r.end_date AS end, r.status, r.created_at AS createdAt,
                     r.coe_document_id IS NOT NULL AS archived, d.id AS coeDocumentId, d.created_at AS sentAt,
                     r.filed_by_name, r.filed_by_role, r.coe_verified_at AS verifiedAt, r.coe_verified_name AS verifiedBy
              FROM employee_requests r JOIN employees e ON e.id = r.emp_id
              LEFT JOIN employee_documents d ON d.id = r.coe_document_id AND d.emp_id = r.emp_id
              WHERE r.request_type = 'coe'$filter ORDER BY r.created_at DESC, r.id DESC", $id === null ? [] : [$id])->fetchAll());
}

/* What an employee account may see: their own records and, if they supervise people,
   their direct reports' attendance and Special/Travel Orders. Never anyone else's leave
   request (planned time off is private between the employee and HR), salaries except
   their own, recruitment, schedule or private settings.
   Once HR approves leave or an order, the person's team sees only that they are out and
   when ("teamAbsences"): no leave type, reason, purpose or destination. */
function scope_state_to_employee(array $state, int $me): array
{
    $byId = array_column($state['employees'], null, 'id');
    $self = $byId[$me] ?? null;
    $myManager = $self['managerId'] ?? null;
    $teamIds = [];   // direct reports
    $peerIds = [];   // colleagues who share my supervisor
    foreach ($state['employees'] as $e) {
        if ($e['status'] !== 'Active' || $e['id'] === $me) continue;
        if ($e['managerId'] === $me) $teamIds[$e['id']] = true;
        if ($myManager !== null && $e['managerId'] === $myManager) $peerIds[$e['id']] = true;
    }
    $peopleIds = [$me => true] + $teamIds;
    $aroundMe = $teamIds + $peerIds + ($myManager !== null ? [$myManager => true] : []);
    $visible = $peopleIds + $aroundMe;

    $employees = [];
    foreach ($state['employees'] as $e) {
        if (!isset($visible[$e['id']])) continue;
        if ($e['id'] !== $me) {
            $e['salary'] = null;
            $e['phone'] = '';
            foreach (['preferredName', 'personalEmail', 'homeAddress', 'emergencyName', 'emergencyRelationship', 'emergencyPhone'] as $private) $e[$private] = null;
        }
        $employees[] = $e;
    }
    // Approved absences of the people around me, reduced to who / what kind / when.
    $teamAbsences = [];
    foreach ($state['leaves'] as $l) {
        if ($l['status'] === 'approved' && isset($aroundMe[$l['empId']]) && $l['end'] >= $state['today']) {
            $teamAbsences[] = ['empId' => $l['empId'], 'kind' => 'leave', 'start' => $l['start'], 'end' => $l['end']];
        }
    }
    foreach ($state['employeeRequests'] as $r) {
        $end = $r['end'] ?: $r['start'];
        if ($r['type'] !== 'coe' && $r['status'] === 'approved' && isset($aroundMe[$r['empId']]) && $end >= $state['today']) {
            $teamAbsences[] = ['empId' => $r['empId'], 'kind' => $r['type'], 'start' => $r['start'], 'end' => $end];
        }
    }
    usort($teamAbsences, function ($a, $b) { return [$a['start'], $a['empId']] <=> [$b['start'], $b['empId']]; });
    $mine = function (array $rows) use ($peopleIds) {
        return array_values(array_filter($rows, function ($row) use ($peopleIds) { return isset($peopleIds[$row['empId']]); }));
    };
    $attendance = [];
    foreach ((array) $state['attendance'] as $day => $records) {
        $kept = array_intersect_key((array) $records, array_flip(array_map('strval', array_keys($peopleIds))));
        if ($kept) $attendance[$day] = (object) $kept;
    }
    $settings = array_intersect_key($state['settings'], array_flip(['company', 'workspace', 'currency', 'allowances', 'workStart', 'workEnd']));
    // Every calendar event, past and future: everything on the work calendar is for everyone, it shows any month,
    // and each other place (today's schedule, the bell) picks its own dates.
    $events = $state['events'];
    return [
        'user' => $state['user'],
        'today' => $state['today'],
        'settings' => $settings + ['selfEmpId' => $me, 'supervisorId' => $me],
        'employees' => $employees,
        'leaves' => array_values(array_filter($state['leaves'], function ($l) use ($me) { return $l['empId'] === $me; })),
        'employeeRequests' => array_values(array_filter($mine($state['employeeRequests']), function ($request) use ($me) {
            return $request['type'] !== 'coe' || $request['empId'] === $me;
        })),
        'teamAbsences' => $teamAbsences,
        'corrections' => array_values(array_filter($state['corrections'] ?? [], function ($c) use ($me) { return $c['empId'] === $me; })),
        'documents' => $state['documents'] ?? [],
        'attendance' => (object) $attendance,
        'events' => $events,
        'positions' => [],
        'candidates' => [],
        'announcements' => $state['announcements'] ?? [],
        'accounts' => (object) [],
    ];
}
