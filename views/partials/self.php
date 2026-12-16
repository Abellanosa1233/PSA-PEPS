<?php
declare(strict_types=1);

/* Sections of an employee's own workspace: used by the employee pages (Overview, My time off,
   My attendance, My profile) and by HR's "Employee workspace" view. */

function self_leave_status(array $leave, string $today): array
{
    if ($leave['status'] === 'approved') return $leave['end'] < $today ? ['Taken', 'plain'] : ['Approved', 'ok'];
    if ($leave['status'] === 'rejected') return ['Declined', 'bad'];
    if ($leave['status'] === 'cancelled') return ['Cancelled', 'plain'];
    return ['Pending', 'warn'];
}

function self_date_range(string $start, string $end): string
{
    $a = new DateTimeImmutable($start);
    $b = new DateTimeImmutable($end);
    if ($start === $end) return $a->format('M j, Y');
    if ($a->format('Y-m') === $b->format('Y-m')) return $a->format('M j') . ' – ' . $b->format('j, Y');
    return $a->format('M j') . ' – ' . $b->format('M j, Y');
}

/* Remaining = entitlement − taken − approved upcoming leave; pending is not deducted until approved. */
function self_leave_cards(array $state, int $id): void
{
    $year = substr($state['today'], 0, 4);
    $approved = [];
    foreach ($state['leaves'] as $l) {
        if ($l['empId'] === $id && $l['status'] === 'approved' && strpos($l['start'], $year) === 0) $approved[$l['type']] = ($approved[$l['type']] ?? 0) + $l['days'];
    }
    echo '<div class="grid self-leave-cards">';
    foreach (['Vacation leave', 'Sick leave', 'Special privilege leave'] as $type) {
        $allowance = (int) ($state['settings']['allowances'][$type] ?? 0);
        $left = max(0, $allowance - ($approved[$type] ?? 0));
        $pct = $allowance ? round(100 * $left / $allowance) : 0;
        echo '<section class="card kpi"><div class="kpi-top"><span>' . h($type) . '</span></div>'
            . '<div class="self-leave-value"><span class="kpi-value">' . $left . '</span><span class="muted">day' . ($left === 1 ? '' : 's') . ' left</span></div>'
            . '<div class="kpi-foot"><span>of ' . $allowance . ' day' . ($allowance === 1 ? '' : 's') . ' for ' . h($year) . '</span></div>'
            . '<div class="meter" role="img" aria-label="' . $left . ' of ' . $allowance . ' days left"><span style="width:' . $pct . '%"></span></div></section>';
    }
    echo '</div><p class="muted self-leave-note"><strong>' . h($year) . ' leave allowance.</strong> Remaining days = entitlement − approved leave. Pending requests are not deducted.</p>';
}

function self_leave_requests_card(array $state, int $id, int $limit = 4): void
{
    $mine = array_values(array_filter($state['leaves'], function ($l) use ($id) { return $l['empId'] === $id; }));
    $today = $state['today'];
    usort($mine, function ($a, $b) { return $b['id'] <=> $a['id']; }); // newest filed first, as on My time off
    echo '<section class="card"><div class="card-head"><h3>My leave requests</h3><a class="link-btn" href="' . h(page_url('my-time-off')) . '">View all requests ' . icon('arrowRight', 14) . '</a></div>';
    if (!$mine) {
        echo '<div class="empty"><strong>No leave requests yet</strong><span>Use Request leave to send one to HR.</span></div></section>';
        return;
    }
    echo '<div class="table-wrap"><table class="data"><thead><tr><th>Leave type</th><th>Dates</th><th class="num">Days</th><th>Status</th></tr></thead><tbody>';
    foreach (array_slice($mine, 0, $limit) as $l) {
        [$label, $style] = self_leave_status($l, $today);
        echo '<tr><td>' . h($l['type']) . '</td><td class="tabular">' . h(self_date_range($l['start'], $l['end'])) . '</td><td class="num">' . h(days_label($l['days'])) . '</td><td><span class="badge ' . $style . '">' . $label . '</span></td></tr>';
    }
    echo '</tbody></table></div>';
    $waiting = array_values(array_filter($mine, function ($l) { return $l['status'] === 'pending'; }));
    if ($waiting) echo '<div class="card-foot"><span>' . h(self_date_range($waiting[0]['start'], $waiting[0]['end'])) . ' · awaiting HR review</span></div>';
    echo '</section>';
}

function self_today_attendance_card(array $state, int $id, bool $withClock = true, bool $showViewLink = true): void
{
    $today = $state['today'];
    $record = ((array) ($state['attendance']->{$today} ?? []))[$id] ?? [];
    $leave = attendance_leave_part($id, $today);
    $onLeave = $leave === 'full'; // on half-day leave, they clock the half they work
    $in = $record['in'] ?? '';
    $out = $record['out'] ?? '';
    $slots = $withClock && !$onLeave ? attendance_day_slots($id, $today, $record, false) : null; // the clock buttons: as they clocked it
    [$state1, $style] = $onLeave ? ['On leave', 'warn'] : ($out ? ['Clocked out', 'plain'] : ($in ? ['Clocked in', 'ok'] : ['Not clocked in', 'plain']));
    if (!empty($slots['otIn']) && empty($slots['otOut'])) {
        [$state1, $style] = ['Working overtime', 'ok'];
    }
    $fmt = function (string $hm) { return $hm === '' ? '' : (new DateTimeImmutable('2000-01-01 ' . $hm))->format('g:i A'); };
    $start = $state['settings']['workStart'] ?? '08:00';
    $end = $state['settings']['workEnd'] ?? '17:00';
    $where = ['office' => 'In office', 'remote' => 'Remote', 'away' => 'Away'][$record['status'] ?? ''] ?? 'Not set';
    $assignment = attendance_assignments($state, $today)[$id] ?? null; // out on an approved SO/TO
    if ($assignment) $where = $assignment === 'travel_order' ? 'On Travel Order' : 'On Special Order';
    echo '<section class="card self-today"><div class="card-head"><h3>Today’s attendance</h3><span class="badge ' . $style . '">' . $state1 . '</span></div><div class="card-body">';
    echo '<div class="self-today-primary"><div class="self-today-time">' . h($in ? $fmt($in) : '—') . '</div><p class="muted">' . h((new DateTimeImmutable($today))->format('l, M j, Y')) . ($in ? ' · time in' : '') . ($out ? ' · out at ' . h($fmt($out)) : '') . '</p></div>';
    echo '<dl class="self-today-facts"><dt>Schedule</dt><dd>' . h($fmt($start) . ' – ' . $fmt($end)) . '</dd><dt>Work location</dt><dd>' . h($onLeave ? 'On leave' : $where) . '</dd></dl>';
    if ($leave === 'am' || $leave === 'pm') echo '<p class="muted">' . ($leave === 'am'
        ? 'You’re on approved leave this morning. Clock in when you start in the afternoon, from 1:00 PM.'
        : 'You’re on approved leave this afternoon. Clock out when your morning ends.') . '</p>';
    if ($slots !== null) {
        $automatic = attendance_day_is_automatic($id, $today);
        if ($automatic) echo '<p class="muted">Regular attendance is recorded automatically for your assignment today.</p>';
        if (attendance_day_source($id, $today)['from'] === 'device') echo '<p class="muted self-today-device">' . icon('clock', 14) . ' Your times today come from the biometric scanner. Times you clock here are kept, but the scanner’s are the ones recorded.</p>';
        self_clock_actions($id, $slots, $automatic);
    }
    if ($showViewLink) echo '<a class="btn self-wide" href="' . h(page_url('my-attendance')) . '">View attendance ' . icon('arrowRight', 14) . '</a>';
    echo '</div></section>';
}

function self_schedule_card(array $state): void
{
    $today = array_values(array_filter($state['events'], function ($e) use ($state) { return $e['date'] === $state['today']; }));
    echo '<section class="card"><div class="card-head"><h3>Today’s schedule</h3></div>';
    if (!$today) {
        echo '<div class="empty"><strong>Nothing scheduled today</strong><span>Meetings and events HR adds to the calendar appear here.</span></div></section>';
        return;
    }
    echo '<div class="sched">';
    foreach ($today as $e) {
        $minutes = intdiv(strtotime($e['end']) - strtotime($e['start']), 60);
        $length = $minutes >= 60 ? (intdiv($minutes, 60) . ' hour' . (intdiv($minutes, 60) === 1 ? '' : 's') . ($minutes % 60 ? ' ' . ($minutes % 60) . ' min' : '')) : ($minutes . ' min');
        echo '<div class="sched-item"><div class="t"><strong>' . h($e['start']) . '</strong></div><div class="rule"></div><div class="e"><strong>' . h($e['title']) . '</strong><small>' . h($length . ($e['detail'] ? ' · ' . $e['detail'] : '')) . '</small></div></div>';
    }
    echo '</div></section>';
}

function self_company_updates_card(array $state): void
{
    $items = [];
    foreach ($state['announcements'] ?? [] as $a) $items[] = [$a['title'], $a['body']];
    echo '<section class="card"><div class="card-head"><h3>Company updates</h3></div>';
    if (!$items) {
        echo '<div class="empty"><strong>No updates right now</strong><span>Announcements from HR appear here.</span></div></section>';
        return;
    }
    echo '<div class="self-updates">';
    foreach (array_slice($items, 0, 4) as [$title, $body]) echo '<div class="self-update"><strong>' . h($title) . '</strong><p class="muted">' . h($body) . '</p></div>';
    echo '</div></section>';
}

/* ---------- Sections reused by My time off / My attendance and HR's employee view ---------- */

function self_clock_actions(int $id, array $slots, bool $automatic): void
{
    $leave = attendance_leave_part($id, today());
    if ($leave === 'full') return; // act_attendance_clock refuses it
    $settings = settings();
    $windows = attendance_clock_windows(
        $slots,
        $automatic,
        $settings['workStart'] ?? '08:00',
        $settings['workEnd'] ?? '17:00',
        $leave
    );
    if (!$windows) return;
    $clock = new DateTimeImmutable();
    $now = $clock->format('H:i');
    echo '<div class="attendance-clock-actions" data-attendance-clock data-clock-seconds="'
        . (dtr_minutes($now) * 60 + (int) $clock->format('s')) . '">';
    foreach ($windows as $slot => [$from, $until, $late, $label]) {
        $available = $now >= $from && $now < $until;
        $isLate = $late !== null && $now >= $late;
        echo '<div data-clock-from="' . dtr_minutes($from) . '" data-clock-until="' . dtr_minutes($until)
            . '"' . ($late === null ? '' : ' data-clock-late="' . dtr_minutes($late) . '"') . ($available ? ' data-available' : ' hidden') . '>';
        post_form('attendance.clock', ['empId' => $id, 'slot' => $slot], true);
        echo '<button class="btn primary attendance-clock-button' . ($isLate ? ' is-late' : '') . '" type="submit">'
            . h($label) . '<span data-clock-late-label' . ($isLate ? '' : ' hidden') . '> · Late</span></button></form></div>';
    }
    echo '</div>';
}

function self_clock_card(array $state, int $id): void
{
    $record = ((array) ($state['attendance']->{$state['today']} ?? []))[$id] ?? [];
    card('Attendance today');
    if (!empty($record['in'])) echo '<p>Clocked in at ' . h($record['in']) . '</p>';
    if (!empty($record['out'])) echo '<p>Clocked out at ' . h($record['out']) . '</p>';
    self_clock_actions($id, attendance_day_slots($id, $state['today'], $record, false), attendance_day_is_automatic($id, $state['today']));
    echo '</section>';
}

function self_time_off_section(array $state, int $id, string $page, bool $openForm = false): void
{
    $employees = array_column($state['employees'], null, 'id');
    card('Time off');
    leave_balances($state, $id);
    leave_form([$id => employee_name($employees[$id])], false, $openForm);
    $requests = paginate(array_filter($state['leaves'], function ($l) use ($id) { return $l['empId'] === $id; }), 'leavePage');
    leave_table($state, $requests['rows'], false);
    pagination($requests, $page, array_intersect_key($_GET, ['slipsPage' => true]), 'requests', 'leavePage');
    echo '</section>';
}

/* Step 1 of a Special Order: the employee asks for one. Shared by My time off and Special Orders. */
function special_order_request_form(int $id): void
{
    // The request is filled in on the Special Order itself (views/pages/special-order-request.php).
    echo '<a class="btn primary" href="' . h(page_url('special-order-request')) . '">Request Special Order</a>';
}

function self_orders_section(array $state, int $id): void
{
    $myRequests = array_values(array_filter($state['employeeRequests'], function ($request) use ($id) { return $request['empId'] === $id; }));
    card('Employee requests');
    echo '<div class="card-body"><p class="muted" style="margin-bottom:12px">Your supervisor or HR can review orders. HR prepares certificates from submitted COE requests.</p><div class="toolbar">';
    // Special Orders are requested on the Special Order itself (Special Orders page).
    special_order_request_form($id);
    echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Request Travel Order</summary>';
    post_form('employee.request.create', ['empId' => $id, 'type' => 'travel_order']);
    field('purpose', 'Travel purpose');
    field('destination', 'Destination');
    field('start', 'Departure date', today(), 'date');
    field('end', 'Return date', today(), 'date');
    field('details', 'Details', '', 'text', false);
    end_form('Submit Travel Order');
    echo '</details><details class="form-disclosure" data-form-dialog="form"><summary class="btn">Request Employment Memo</summary>';
    post_form('employee.request.create', ['empId' => $id, 'type' => 'employment_memo']);
    field('purpose', 'Memo subject');
    field('start', 'Start date', today(), 'date');
    field('end', 'End date', '', 'date', false);
    end_form('Submit Employment Memo');
    echo '</details><details class="form-disclosure coe-request" data-form-dialog="form"><summary class="btn">Request Certificate of Employment</summary>';
    post_form('coe.request', ['empId' => $id]);
    $employee = array_column($state['employees'], null, 'id')[$id];
    coe_request_person($employee);
    coe_request_fields(['position' => $employee['title'] === 'Employee' ? '' : $employee['title']]);
    end_form('Submit request');
    echo '</details></div>';
    $documents = array_column($state['documents'] ?? [], null, 'id');
    web_table(['Request', 'Details', 'Dates', 'Status', 'Actions'], array_map(function ($request) use ($id, $documents) {
        $document = $documents[$request['coeDocumentId'] ?? 0] ?? null;
        $hasCopy = $request['type'] === 'coe' && ($document['empId'] ?? null) === $id;
        return [
            function () use ($request, $document, $hasCopy) {
                $label = employee_request_label($request['type']);
                if ($hasCopy) {
                    echo '<a class="link-btn" href="' . h(page_url('document', ['id' => $document['id']])) . '" target="_blank" rel="noopener" aria-label="View Certificate of Employment PDF">' . h($label) . '</a>';
                } else {
                    echo h($label);
                }
            },
            function () use ($request) {
                if ($request['type'] === 'coe') {
                    echo '<strong>' . h($request['purpose']) . '</strong>';
                    return;
                }
                employee_request_details($request);
            },
            $request['start'] . ($request['end'] ? ' – ' . $request['end'] : ''),
            function () use ($request, $hasCopy) {
                if ($request['type'] === 'coe') {
                    status_badge($hasCopy ? 'approved' : 'submitted');
                    return;
                }
                status_badge($request['status']);
                if ($request['decisionRole']) echo '<span class="sub">Reviewed by ' . h($request['decisionRole'] === 'hr_admin' ? 'HR administrator' : 'supervisor') . ($request['decidedBy'] ? ' · ' . h($request['decidedBy']) : '') . '</span>';
            },
            function () use ($request, $id) {
                if ($request['type'] === 'coe' && !empty($request['coeDocumentId'])) return;
                if ($request['status'] === 'pending' || ($request['type'] === 'coe' && $request['status'] === 'submitted')) {
                    confirm_action('employee.request.cancel', 'Cancel', 'Cancel this request?', ['id' => $request['id'], 'empId' => $id]);
                }
            },
        ];
    }, $myRequests));
    echo '</div></section>';
}

/* Name (with MR. or MS. from the PDS's sex at birth) and contact number, as they go on the certificate. */
function coe_request_person(array $employee): void
{
    $title = coe_honorific((int) $employee['id']);
    echo '<div class="field"><span>Name</span><strong>' . h(trim($title . ' ' . mb_strtoupper(employee_name($employee), 'UTF-8'))) . '</strong>'
        . ($title === '' ? '<small class="hint">Set your sex at birth in your <a href="' . h(page_url('pds')) . '">Personal Data Sheet</a> first: it decides MR. or MS. on the certificate.</small>' : '') . '</div>';
    echo '<div class="field"><span>Contact number</span><strong>' . h($employee['phone'] ?: 'Not set in My profile') . '</strong></div>';
}

/* The COE's other activity: its name as saved, or "Training" for requests from before the choice, which had
   only training dates; '' when there is none. Takes a request's details or the form's values. */
function coe_activity_name(array $details): string
{
    $activity = trim((string) ($details['activity'] ?? ''));
    if ($activity === 'Other') $activity = trim((string) ($details['activityOther'] ?? ''));
    if ($activity === '' && !array_key_exists('activity', $details) && (($details['trainingStart'] ?? $details['training'] ?? '') !== '')) $activity = 'Training';
    return $activity;
}

function coe_request_fields(array $values, array $feedback = []): void
{
    foreach (['position' => ['Position', 120], 'project' => ['Name of project', 160], 'area' => ['Area of assignment', 160]] as $key => [$label, $limit]) {
        field($key, $label, $values[$key] ?? '', 'text', true, $feedback[$key] ?? '', ['maxlength' => (string) $limit]);
    }
    // One more activity besides the period covered, if any (not every COE has training): chosen from the list or
    // typed in under "Other". Its dates show once one is chosen.
    $activity = coe_activity_name($values);
    $choice = $activity === '' ? '' : (in_array($activity, COE_ACTIVITIES, true) ? $activity : 'Other');
    echo '<fieldset class="full coe-form-section" data-coe-activity><legend>Other activity covered (optional)</legend><div class="coe-form-section-fields">';
    choice('activity', 'Activity', ['' => 'None'] + array_combine(COE_ACTIVITIES, array_map(function ($a) { return $a === 'Other' ? 'Other (specify)' : $a; }, COE_ACTIVITIES)), $choice);
    echo '<div data-coe-activity-other' . ($choice === 'Other' ? '' : ' hidden') . '>';
    field('activityOther', 'Specify the activity', $choice === 'Other' ? $activity : ((string) ($values['activityOther'] ?? '')), 'text', false, $feedback['activityOther'] ?? '', ['maxlength' => '60']);
    echo '</div><div class="coe-form-section-fields full" data-coe-activity-dates' . ($choice === '' ? ' hidden' : '') . '>';
    field('trainingStart', 'Activity start date', $values['trainingStart'] ?? '', 'date', false, $feedback['trainingStart'] ?? '');
    field('trainingEnd', 'Activity end date', $values['trainingEnd'] ?? '', 'date', false, $feedback['trainingEnd'] ?? '');
    echo '</div></div></fieldset>';
    if (empty($GLOBALS['coeActivityScript'])) {
        $GLOBALS['coeActivityScript'] = true;
        echo '<script>document.addEventListener("change", function (event) {'
            . ' if (event.target.name !== "activity" || !event.target.closest("[data-coe-activity]")) return;'
            . ' var box = event.target.closest("[data-coe-activity]"), value = event.target.value;'
            . ' box.querySelector("[data-coe-activity-other]").hidden = value !== "Other";'
            . ' box.querySelector("[name=activityOther]").required = value === "Other";'
            . ' var dates = box.querySelector("[data-coe-activity-dates]"); dates.hidden = !value;'
            . ' dates.querySelectorAll("input").forEach(function (input) { input.required = !!value; if (!value) input.value = ""; });'
            . '});</script>';
    }
    echo '<fieldset class="full coe-form-section"><legend>Period covered</legend><div class="coe-form-section-fields">';
    field('start', 'Period start', $values['start'] ?? '', 'date', true, $feedback['start'] ?? '');
    field('end', 'Period end', $values['end'] ?? '', 'date', true, $feedback['end'] ?? '');
    echo '</div></fieldset>';
}

function self_recent_attendance(array $state, int $id, int $days = 14): void
{
    card('Recent attendance');
    $rows = [];
    for ($d = new DateTimeImmutable($state['today']), $n = 0; $n < $days; $d = $d->modify('-1 day'), $n++) {
        $day = $d->format('Y-m-d');
        $r = ((array) ($state['attendance']->{$day} ?? []))[$id] ?? null;
        $leave = null;
        foreach ($state['leaves'] as $l) if ($l['empId'] === $id && $l['status'] === 'approved' && $l['start'] <= $day && $l['end'] >= $day) $leave = $l;
        $weekend = (int) $d->format('N') >= 6;
        if (!$r && !$leave && $weekend) continue;
        $status = $leave ? 'leave' : ($r['status'] ?? '');
        $off = !$r ? dtr_day_off($day) : null;
        $hours = '';
        if ($r && $r['in'] && $r['out']) { $m = intdiv(strtotime($r['out']) - strtotime($r['in']), 60); $hours = intdiv($m, 60) . 'h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . 'm'; }
        $rows[] = [$d->format('D, M j'), function () use ($status, $off) { if ($off) echo '<span class="badge plain">' . h(dtr_day_off_text($off['kind'], $off['name'])) . '</span>'; else status_badge($status); }, $r['in'] ?? '', $r['out'] ?? '', $hours];
    }
    web_table(['Day', 'Status', 'Time in', 'Time out', 'Hours'], $rows);
    echo '</section>';
}

/* ---------- My time off ---------- */

/* Every leave request of one employee, filterable by status, with Cancel on pending ones. */
function self_leave_history_card(array $state, int $id): void
{
    $today = $state['today'];
    $filters = ['' => 'All statuses', 'pending' => 'Pending', 'approved' => 'Approved', 'taken' => 'Taken', 'declined' => 'Declined', 'cancelled' => 'Cancelled'];
    $filter = (string) ($_GET['status'] ?? '');
    if (!isset($filters[$filter])) $filter = '';
    $mine = array_values(array_filter($state['leaves'], function ($l) use ($id, $today, $filter) {
        if ($l['empId'] !== $id) return false;
        return $filter === '' || strtolower(self_leave_status($l, $today)[0]) === $filter;
    }));
    usort($mine, function ($a, $b) { return $b['id'] <=> $a['id']; }); // newest filed first
    $page = paginate($mine, 'leavePage');

    echo '<section class="card self-leave-history phone-cards"><div class="card-head"><h3>Leave request history</h3>';
    echo '<form method="get" action="' . h(page_url('my-time-off')) . '" class="toolbar self-filter">'
        . '<select class="input sm" name="status" aria-label="Filter by status">';
    foreach ($filters as $value => $label) echo '<option value="' . h($value) . '"' . ($value === $filter ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><button class="btn sm" type="submit">Filter</button></form></div>';
    if (!$page['rows']) {
        echo '<div class="empty"><strong>' . ($filter === '' ? 'No leave requests yet' : 'No ' . strtolower($filters[$filter]) . ' requests') . '</strong><span>Use Request leave to send one to HR.</span></div></section>';
        return;
    }
    echo '<div class="table-wrap"><table class="data"><thead><tr><th>Leave type</th><th>Dates</th><th>Duration</th><th>Submitted</th><th>Filed by</th><th>Status</th><th class="num"><span class="sr-only">Actions</span></th></tr></thead><tbody>';
    $dialogs = '';
    foreach ($page['rows'] as $l) {
        [$label, $style] = self_leave_status($l, $today);
        $dialogs .= self_leave_details_dialog($l, $label, $style);
        echo '<tr><td data-label="Leave type"><button type="button" class="leave-row-open" data-leave-details="leave-details-' . (int) $l['id'] . '" aria-haspopup="dialog">' . h($l['type']) . '</button>'
            . ($l['reason'] !== '' ? '<span class="sub">' . h($l['reason']) . '</span>' : '') . '</td>'
            . '<td class="tabular" data-label="Dates">' . h(self_date_range($l['start'], $l['end'])) . '</td>'
            . '<td data-label="Duration">' . h(days_label($l['days'])) . ($l['dayLength'] !== 'full' ? '<span class="sub">' . ($l['dayLength'] === 'am' ? 'Morning' : 'Afternoon') . '</span>' : '') . '</td>'
            . '<td class="tabular" data-label="Submitted">' . h((new DateTimeImmutable(substr($l['createdAt'], 0, 10)))->format('M j, Y')) . '</td>'
            . '<td data-label="Filed by">' . request_actor_cell($l['filedBy'] ?? 'Not recorded') . '</td>'
            . '<td data-label="Status"><span class="badge ' . $style . '">' . $label . '</span></td><td class="actions">';
        if ($l['status'] === 'pending') leave_cancel_button($l, '', 'btn sm', 'Cancel');
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    leave_cancel_dialog();
    pagination($page, 'my-time-off', $filter === '' ? [] : ['status' => $filter], 'requests', 'leavePage');
    echo $dialogs;
    // Clicking anywhere on a row (except its Cancel button) opens that request's details, as on Special Orders.
    echo "<script>(function () {
        var card = document.currentScript.closest('.self-leave-history');
        if (!card) return;
        card.addEventListener('click', function (event) {
            if (event.target.closest('td.actions, dialog')) return;
            var row = event.target.closest('tbody tr');
            var trigger = row && row.querySelector('[data-leave-details]');
            var dialog = trigger && document.getElementById(trigger.dataset.leaveDetails);
            if (!dialog || typeof dialog.showModal !== 'function') return;
            dialog.showModal();
            dialog.addEventListener('close', function () { trigger.focus(); }, { once: true });
        });
    }());</script></section>";
}

/* The details of one leave request, shown in a modal when its row is clicked. */
function self_leave_details_dialog(array $l, string $label, string $style): string
{
    $id = (int) $l['id'];
    $fmt = function (?string $at): string { return $at ? (new DateTimeImmutable($at))->format('M j, Y · g:i A') : ''; };
    $fact = function (string $title, string $html, bool $wide = false): string {
        return '<span' . ($wide ? ' class="leave-fact-wide"' : '') . '><strong>' . h($title) . '</strong><span>' . $html . '</span></span>';
    };
    $duration = h(days_label($l['days'])) . ($l['dayLength'] !== 'full' ? ' · ' . ($l['dayLength'] === 'am' ? 'Morning' : 'Afternoon') . ' only' : '');
    $facts = $fact('Leave type', h($l['type']))
        . $fact('Status', '<span class="badge ' . h($style) . '">' . h($label) . '</span>')
        . $fact('Dates', h(self_date_range($l['start'], $l['end'])))
        . $fact('Duration', $duration)
        . $fact('Submitted', h((new DateTimeImmutable(substr($l['createdAt'], 0, 10)))->format('M j, Y'))) // stored as a date only
        . $fact('Filed by', h($l['filedBy'] ?? 'Not recorded'));
    if ($l['status'] !== 'pending') $facts .= $fact(['approved' => 'Approved by', 'cancelled' => 'Cancelled by', 'rejected' => 'Declined by'][$l['status']] ?? 'Decided by', h(($l['decidedBy'] ?? '') !== '' ? $l['decidedBy'] : 'Not recorded'));
    if ($l['decidedAt'] && $l['status'] !== 'pending') $facts .= $fact(['rejected' => 'Declined on', 'cancelled' => 'Cancelled on'][$l['status']] ?? 'Approved on', h($fmt($l['decidedAt'])));
    elseif ($l['status'] === 'pending') $facts .= $fact('Waiting for', 'A decision from HR or your supervisor');
    $facts .= $fact('Reason', $l['reason'] !== '' ? nl2br(h($l['reason'])) : '<span class="muted">No reason given</span>', true);
    if (in_array($l['status'], ['rejected', 'cancelled'], true) && ($l['decisionNote'] ?? '') !== '') $facts .= $fact($l['status'] === 'cancelled' ? 'Why it was cancelled' : 'Why it was declined', nl2br(h($l['decisionNote'])), true);
    if ($l['hasAttachment']) $facts .= $fact('Supporting document', '<a href="' . h(page_url('leave-file', ['id' => $id])) . '" target="_blank" rel="noopener">Open attachment</a>', true);
    return '<dialog class="modal sign-out-dialog wide leave-details" id="leave-details-' . $id . '" aria-labelledby="leave-details-title-' . $id . '">'
        . '<div class="modal-head"><h2 id="leave-details-title-' . $id . '">Leave request</h2></div>'
        . '<div class="modal-body"><div class="leave-request-facts">' . $facts . '</div></div>'
        . '<div class="modal-foot"><a class="btn" href="' . h(page_url('leave-form', ['id' => $id])) . '" target="_blank" rel="noopener">' . ($l['type'] === LEAVE_CDO ? 'Print CDO form' : 'Print leave form') . '</a><form method="dialog"><button class="btn" autofocus>Close</button></form></div>'
        . '</dialog>';
}

/* Entitlement − taken − approved upcoming = remaining, per leave type, for this year. */
function self_leave_breakdown_card(array $state, int $id): void
{
    $today = $state['today'];
    $year = substr($today, 0, 4);
    $taken = $upcoming = [];
    foreach ($state['leaves'] as $l) {
        if ($l['empId'] !== $id || $l['status'] !== 'approved' || strpos($l['start'], $year) !== 0) continue;
        if ($l['end'] < $today) $taken[$l['type']] = ($taken[$l['type']] ?? 0) + $l['days'];
        else $upcoming[$l['type']] = ($upcoming[$l['type']] ?? 0) + $l['days'];
    }
    echo '<section class="card self-leave-breakdown phone-cards"><div class="card-head"><h3>Your leave breakdown</h3><span class="pill">' . h($year) . '</span></div>';
    echo '<div class="table-wrap"><table class="data"><thead><tr><th>Leave type</th><th class="num">Entitlement</th><th class="num">Taken</th><th class="num">Approved</th><th class="num">Remaining</th></tr></thead><tbody>';
    foreach (['Vacation leave', 'Sick leave', 'Special privilege leave', 'Wellness leave', LEAVE_CDO] as $type) {
        $entitlement = (int) ($state['settings']['allowances'][$type] ?? 0);
        $t = $taken[$type] ?? 0;
        $a = $upcoming[$type] ?? 0;
        echo '<tr><td data-label="Leave type">' . h($type) . '</td><td class="num" data-label="Entitled">' . $entitlement . '</td><td class="num" data-label="Taken">' . $t . '</td><td class="num" data-label="Approved">' . $a . '</td><td class="num" data-label="Remaining"><strong>' . max(0, $entitlement - $t - $a) . '</strong></td></tr>';
    }
    echo '</tbody></table></div></section>';
}

function self_before_you_request_card(): void
{
    echo '<section class="card"><div class="card-head"><h3>Before you request</h3></div><div class="card-body"><ol class="self-tips">'
        . '<li><span>01</span>File vacation leave 5 days ahead, and special privilege leave a week ahead.</li>'
        . '<li><span>02</span>HR reviews each request. Your team only sees that you’re out once it’s approved.</li>'
        . '<li><span>03</span>Leave allowances start over on Jan 1.</li>'
        . '</ol><a class="link-btn" href="' . h(page_url('help')) . '">Read the leave policy ' . icon('arrowRight', 14) . '</a></div></section>';
}

/* The Special Orders page with this request's details open (signed and declined ones are under Archive). */
function special_order_link(array $request): string
{
    return page_url('special-orders', ['open' => $request['id']] + (in_array(special_order_stage($request), ['signed', 'declined'], true) ? ['archive' => 1] : []));
}

/* An employee's own leave and orders that were approved or declined in the last 14 days, and new events on the
   work calendar (calendar_event_updates), for the bell. */
function employee_updates(array $state, int $me, bool $withCalendar = true): array
{
    $since = date('Y-m-d H:i:s', strtotime('-14 days'));
    $kinds = ['travel_order' => 'travel order', 'special_order' => 'special order', 'employment_memo' => 'employment memo', 'correction' => 'attendance correction'];
    $updates = [];
    $corrections = array_map(function ($c) { return ['type' => 'correction', 'start' => $c['date'], 'end' => $c['date']] + $c; }, $state['corrections'] ?? []);
    foreach (array_merge($state['leaves'] ?? [], $state['employeeRequests'] ?? [], $corrections) as $item) {
        if ($item['type'] === 'coe') continue;
        if ($item['empId'] !== $me || !in_array($item['status'], ['approved', 'rejected'], true) || ($item['decidedAt'] ?? '') < $since) continue;
        $updates[] = [
            'title' => 'Your ' . ($kinds[$item['type']] ?? strtolower($item['type'])) . ' was ' . ($item['status'] === 'approved' ? 'approved' : 'declined'),
            'detail' => self_date_range($item['start'], $item['end'] ?: $item['start']) . ' · ' . date('M j', strtotime($item['decidedAt']))
                . (($item['decisionNote'] ?? '') !== '' && $item['status'] === 'rejected' ? ' · ' . $item['decisionNote'] : ''), // a declined leave's reason
            'ok' => $item['status'] === 'approved', 'when' => $item['decidedAt'], 'key' => 'decided:' . $item['type'] . ':' . $item['id'] . ':' . $item['decidedAt'],
            'href' => $item['type'] === 'special_order' ? special_order_link($item)
                : ($item['type'] === 'correction' ? (!empty($item['requestId']) ? page_url('contact-hr', ['id' => $item['requestId']]) : page_url('my-attendance')) : page_url('my-time-off')), // leave, travel orders and memos are listed there
        ];
    }
    // HR edited their DTR (act_dtr_edit), other than by approving their own correction (heard of above).
    if (dtr_edits_ready()) {
        ensure_dtr_edits(); // the from_correction column on older databases
        foreach (q('SELECT work_date, edited_at FROM dtr_edits WHERE emp_id = ? AND edited_at >= ? AND from_correction = 0 ORDER BY edited_at DESC LIMIT 5', [$me, $since])->fetchAll() as $e) {
            $d = new DateTimeImmutable($e['work_date']);
            $updates[] = ['title' => 'HR changed your attendance', 'detail' => $d->format('D, M j') . ' · ' . date('M j', strtotime($e['edited_at'])),
                'ok' => true, 'class' => 'is-warn', 'icon' => 'clock', 'when' => $e['edited_at'], 'key' => 'dtr-edit:' . $me . ':' . $e['work_date'] . ':' . $e['edited_at'],
                'href' => page_url('dtr', ['emp' => $me, 'month' => $d->format('Y-m'), 'half' => (int) $d->format('j') <= 15 ? 'first' : 'second'])];
        }
    }
    // HR changed their details (api/lib/record-changes.php): a preview of every changed field to proofread.
    foreach (record_changes_by_hr($me, '-30 days', 5) as $c) {
        $updates[] = ['title' => $c['reviewedAt'] ? 'HR updated your details' : 'HR updated your details · please review',
            'detail' => record_change_fields_text($c) . ' · ' . date('M j', strtotime($c['createdAt'])),
            'ok' => true, 'class' => $c['reviewedAt'] ? 'is-ok' : 'is-warn', 'icon' => 'user', 'when' => $c['createdAt'], 'key' => 'record-change:' . $c['id'],
            'href' => page_url('record-change', ['id' => $c['id']])];
    }
    // Their own edits: waiting for HR, then HR's answer. Also how they notice that someone else used their account.
    foreach (record_changes_own($me, '-30 days', 5) as $c) {
        if ($c['status'] === 'withdrawn') continue;
        $when = $c['reviewedAt'] ?: $c['createdAt'];
        $updates[] = ['title' => ['pending' => 'Your details were edited · waiting for HR', 'confirmed' => 'HR confirmed your changes', 'declined' => 'HR declined your changes'][$c['status']],
            'detail' => record_change_fields_text($c) . ' · ' . date('M j', strtotime($when)),
            'ok' => $c['status'] !== 'declined', 'class' => ['pending' => 'is-warn', 'confirmed' => 'is-ok', 'declined' => 'is-bad'][$c['status']], 'icon' => 'user',
            'when' => $when, 'key' => 'record-own:' . $c['id'] . ':' . $c['status'], 'href' => page_url('record-change', ['id' => $c['id']])];
    }
    if ($withCalendar) $updates = array_merge($updates, calendar_event_updates(false, (int) ($state['user']['id'] ?? 0)));
    usort($updates, function ($a, $b) { return strcmp($b['when'], $a['when']); });
    return array_slice($updates, 0, 20); // the last 14 days already limits it; a lower cap hid items the other workspace shows
}

/* New events on the work calendar, for the bell of everyone but the person who added them: added in the last
   7 days and not yet over. Employees hear of the ones shown on employee schedules; HR and admins of all of them. */
function calendar_event_updates(bool $allEvents, int $userId): array
{
    ensure_announcements(); // events.created_at / created_by on older databases
    $updates = [];
    $rows = q('SELECT id, event_date, start_time, title, importance, no_work, created_at FROM events
                WHERE created_at >= ? AND (event_date >= CURDATE() OR no_work = 1) AND source IS NULL
                  AND (created_by IS NULL OR created_by <> ?) ORDER BY created_at DESC LIMIT 5', [date('Y-m-d H:i:s', strtotime('-7 days')), $userId])->fetchAll();
    foreach ($rows as $e) {
        $updates[] = [
            'title' => ($e['no_work'] ? ((int) $e['no_work'] === 1 ? 'No-work day' : NO_WORK_LABELS[NO_WORK_PARTS[(int) $e['no_work']] ?? 'full']) . ': ' : '') . ($e['no_work'] ? '' : ($e['importance'] === 'urgent' ? 'Urgent event: ' : ($e['importance'] === 'important' ? 'Important event: ' : 'New event: '))) . $e['title'],
            'detail' => date('D, M j', strtotime($e['event_date'])) . ' · ' . ((int) $e['no_work'] === 1 ? 'Nobody is counted absent' : date('g:i A', strtotime($e['start_time']))),
            'ok' => true, 'class' => $e['importance'] === 'urgent' ? 'is-bad' : ($e['importance'] === 'important' ? 'is-warn' : 'is-ok'), 'icon' => 'calendar', 'when' => $e['created_at'], 'calendar' => true, 'key' => 'event:' . $e['id'],
            'href' => page_url('work-calendar', ['date' => $e['event_date']]),
        ];
    }
    return $updates;
}
