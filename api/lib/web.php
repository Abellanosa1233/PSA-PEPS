<?php
declare(strict_types=1);

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function html_json(array $value): string
{
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        return h(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    $json = json_encode($value);
    if ($json === false && json_last_error() === JSON_ERROR_UTF8) {
        array_walk_recursive($value, function (&$item): void {
            if (is_string($item)) $item = mb_scrub($item, 'UTF-8');
        });
        $json = json_encode($value);
    }
    return h($json);
}

function page_url(string $page, array $query = []): string
{
    $route = $page === 'preferences' ? 'settings' : $page;
    $parameters = http_build_query($query);
    return $route . ($parameters === '' ? '' : '?' . $parameters);
}

function versioned_asset(string $path): string
{
    $version = hash_file('sha256', __DIR__ . '/../../' . $path);
    return $path . '?v=' . substr($version, 0, 12);
}

function web_message(string $error, string $notice): void
{
    if ($error !== '') echo '<p class="card web-message" role="alert">' . h($error) . '</p>';
    if ($notice !== '') echo '<p class="card web-message" role="status">' . h($notice) . '</p>';
}

function action_success_message(string $action, array $input): string
{
    $attendanceClockMessage = 'Clock-out recorded.';
    switch ($input['slot'] ?? '') {
        case 'amIn':
        case 'pmIn':
            $attendanceClockMessage = 'Clock-in recorded.';
            break;
        case 'amUndertime':
        case 'pmUndertime':
            $attendanceClockMessage = 'Undertime clock-out recorded.';
            break;
        case 'otIn':
            $attendanceClockMessage = 'Overtime clock-in recorded.';
            break;
        case 'otOut':
            $attendanceClockMessage = 'Overtime clock-out recorded.';
            break;
    }

    $messages = [
        'install' => 'Database installed.',
        'setup' => 'Administrator account created.',
        'login' => 'Signed in successfully.',
        'logout' => 'Signed out successfully.',
        'employee.save' => empty($input['id']) ? 'Employee added successfully.' : 'Employee updated.',
        'employee.status' => ($input['status'] ?? '') === 'Active' ? 'Employee is active again and can sign in with their old username and password, if they have a login.' : 'Employee is now inactive and can no longer sign in.',
        'employee.delete' => 'Employee deleted.',
        'leave.create' => empty($input['approveNow']) ? 'Leave request submitted.' : 'Leave request approved.',
        'leave.decide' => ($input['status'] ?? '') === 'approved' ? 'Leave request approved.' : 'Leave request declined.',
        'leave.cancel' => 'Leave request cancelled. It stays in the records with your reason.',
        'employee.request.create' => 'Request submitted for review.',
        'coe.request' => 'Certificate of Employment request sent to HR.',
        'coe.update' => 'COE corrections saved.',
        'coe.verify' => 'COE request verified. HR can now prepare and send the certificate.',
        'employee.request.decide' => ($input['status'] ?? '') === 'approved' ? 'Request approved.' : 'Request declined.',
        'employee.request.cancel' => 'Request canceled.',
        'attendance.set' => 'Attendance updated.',
        'attendance.fill' => 'Attendance fill completed.',
        'attendance.clock' => $attendanceClockMessage,
        'event.save' => !empty($input['noWork']) ? ($input['noWork'] === 'full' ? 'No-work day saved. Nobody is counted absent that day.' : 'Event saved. ' . (NO_WORK_LABELS[$input['noWork']] ?? '') . ' that day.') : 'Schedule event saved.',
        'event.delete' => 'Schedule event removed.',
        'event.done' => !empty($input['done']) ? 'Event marked as done. It stays on the calendar, crossed out.' : 'Event is no longer marked as done.',
        'position.save' => 'Recruitment role saved.',
        'position.status' => ($input['status'] ?? '') === 'open' ? 'Recruitment role reopened.' : 'Recruitment role closed.',
        'position.delete' => 'Recruitment role deleted.',
        'candidate.save' => 'Candidate added.',
        'candidate.move' => 'Candidate stage updated.',
        'settings.save' => 'Office settings saved.',
        'workspace.view' => 'Workspace selection updated.',
        'profile.save' => 'Profile saved.',
        'record.change.review' => ['confirm' => 'Confirmed. The employee’s details are updated.', 'decline' => 'Declined. Nothing was changed, and the employee can see why.',
            'withdraw' => 'Withdrawn. Your details stay as they were.'][$input['decision'] ?? ''] ?? 'Marked as reviewed. Thank you.',
        'password.change' => 'Password changed.',
        'username.change' => 'Username changed. Use the new one the next time you sign in.',
        'admin.create' => 'Administrator account added.',
        'employee.position.add' => 'Employee position added.',
        'employee.position.delete' => 'Position removed from the list.',
        'leave.credits.save' => !empty($input['remove']) ? 'Leave credits removed. Vacation and sick leave are back to the yearly allowance.' : 'Leave credits saved.',
        'coc.add' => 'COC hours recorded.',
        'leave.balance.adjust' => !empty($input['remove']) ? 'Correction removed. The balance is back to the office allowance and the requests filed.' : 'Leave balance updated.',
        'coc.delete' => 'COC batch removed.',
        'vehicle.add' => 'Vehicle added.',
        'vehicle.delete' => 'Vehicle removed.',
        'theme' => 'Appearance saved.',
        'account.create' => 'Sign-in access created. Share the temporary password privately.',
        'account.password' => 'Temporary password set.',
        'account.remove' => 'Sign-in access removed.',
        'announcement.save' => 'Announcement posted. Employees see it on their Overview.',
        'announcement.delete' => 'Announcement removed.',
        'correction.create' => 'Correction sent to HR. You’ll be notified when it’s reviewed.',
        'correction.cancel' => 'Correction request cancelled.',
        'correction.decide' => ($input['status'] ?? '') === 'approved' ? 'Correction approved and attendance updated.' : 'Correction declined.',
        'profile.personal.save' => 'Personal details saved.',
        'profile.email.save' => 'Work email updated.',
        'profile.emergency.save' => 'Emergency contact saved.',
        'document.upload' => 'Document shared.',
        'document.delete' => 'Document removed.',
        'document.acknowledge' => 'Thanks — your acknowledgement is recorded.',
    ];
    return $messages[$action] ?? 'Changes saved.';
}

function post_form(string $action, array $values = [], bool $inline = false, string $enctype = ''): void
{
    echo '<form method="post" class="' . ($inline ? 'web-inline' : 'web-fields') . '"' .
        ($enctype !== '' ? ' enctype="' . h($enctype) . '"' : '') . '>';
    hidden_inputs(['_action' => $action, '_token' => $_SESSION['web_csrf'] ?? ''] + $values);
}

function hidden_inputs(array $values): void
{
    foreach ($values as $name => $value) {
        echo '<input type="hidden" name="' . h($name) . '" value="' . h($value) . '">';
    }
}

function end_form(string $label): void
{
    echo '<button class="btn primary" type="submit">' . h($label) . '</button></form>';
}

function action_button(string $action, string $label, array $values = []): void
{
    post_form($action, $values, true);
    end_form($label);
}

function field(string $name, string $label, $value = '', string $type = 'text', bool $required = true, string $error = '', array $attributes = []): void
{
    $errorId = 'field-error-' . $name;
    $passwordToggle = $type === 'password' && !empty($attributes['passwordToggle']);
    $inputId = $passwordToggle ? 'signin-password' : '';
    echo $passwordToggle
        ? '<div class="field"><label for="' . h($inputId) . '">' . h($label) . '</label><div class="password-field">'
        : '<label class="field"><span>' . h($label) . '</span>';
    echo '<input class="input" ' . ($passwordToggle ? 'id="' . h($inputId) . '" ' : '') . 'name="' . h($name)
        . '" type="' . h($type) . '" value="' . h($value) . '"' . ($required ? ' required' : '')
        . ($type === 'number' ? ' step="any"' : '')
        . ($error !== '' ? ' aria-invalid="true" aria-describedby="' . h($errorId) . '"' : '');
    foreach ($attributes as $attribute => $attributeValue) {
        if (in_array($attribute, ['autocomplete', 'minlength', 'maxlength', 'pattern', 'placeholder', 'inputmode'], true)) {
            echo ' ' . $attribute . '="' . h($attributeValue) . '"';
        }
    }
    echo '>';
    if ($passwordToggle) {
        echo '<button class="password-toggle" type="button" data-password-toggle aria-controls="' . h($inputId)
            . '" aria-label="Show password" aria-pressed="false" title="Show password"><span class="password-eye">'
            . icon('eye', 18) . '</span><span class="password-eye-off">' . icon('eyeOff', 18) . '</span></button></div>';
    }
    if ($error !== '') echo '<span class="field-error" id="' . h($errorId) . '">' . h($error) . '</span>';
    echo $passwordToggle ? '</div>' : '</label>';
}

function choice(string $name, string $label, array $options, $selected = ''): void
{
    echo '<label class="field"><span>' . h($label) . '</span><select class="input" name="' . h($name) . '">';
    foreach ($options as $value => $text) {
        echo '<option value="' . h($value) . '"' . ((string) $selected === (string) $value ? ' selected' : '') . '>' . h($text) . '</option>';
    }
    echo '</select></label>';
}

function options(array $values): array
{
    return array_combine($values, $values);
}

function card(string $title, string $class = ''): void
{
    echo '<section class="card web-card' . ($class !== '' ? ' ' . h($class) : '') . '"><h2>' . h($title) . '</h2>';
}

function web_table(array $headers, array $rows): void
{
    echo '<div class="table-wrap"><table class="data"><thead><tr>';
    foreach ($headers as $header) echo '<th scope="col">' . h($header) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $index => $cell) {
            $header = $headers[$index] ?? '';
            echo '<td' . ($header === 'Actions' ? ' class="actions"' : '')
                . ($header !== '' ? ' data-label="' . h($header) . '"' : '') . '>';
            if ($cell instanceof Closure) $cell();
            else echo h($cell);
            echo '</td>';
        }
        echo '</tr>';
    }
    if (!$rows) echo '<tr><td colspan="' . count($headers) . '">No records found.</td></tr>';
    echo '</tbody></table></div>';
}

function paginate(array $rows, string $parameter = 'p', int $size = 10): array
{
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $size));
    $current = max(1, min($pages, (int) ($_GET[$parameter] ?? 1)));
    $offset = ($current - 1) * $size;
    return [
        'rows' => array_slice($rows, $offset, $size), 'current' => $current, 'pages' => $pages,
        'first' => $total ? $offset + 1 : 0, 'last' => min($offset + $size, $total), 'total' => $total,
    ];
}

function pagination(array $list, string $page, array $query, string $label, string $parameter = 'p'): void
{
    if (!$list['total']) return;
    $current = $list['current'];
    $pages = $list['pages'];
    ?>
    <nav class="card-foot list-pagination" aria-label="<?= h(ucfirst($label) . ' pages') ?>">
        <span>Showing <?= $list['first'] ?>–<?= $list['last'] ?> of <?= $list['total'] ?> <?= h($label) ?></span>
        <?php if ($pages > 1): ?>
            <div class="toolbar">
                <?php if ($current > 1) link_to($page, 'Previous', [$parameter => $current - 1] + $query, 'btn sm'); ?>
                <?php
                if ($pages <= 7) {
                    $numbers = range(1, $pages);
                } else {
                    $numbers = [1, 2, 3];
                    $windowStart = max(4, $current - 1);
                    $windowEnd = min($pages - 1, $current + 1);
                    if ($windowStart <= $windowEnd) $numbers = array_merge($numbers, range($windowStart, $windowEnd));
                    $numbers[] = $pages;
                }
                $previous = 0;
                foreach ($numbers as $number):
                    if ($previous && $number > $previous + 1) echo '<span aria-hidden="true">…</span>';
                    $previous = $number;
                    if ($number === $current): ?>
                        <span class="btn sm primary" aria-current="page" aria-label="Page <?= $number ?>"><?= $number ?></span>
                    <?php else: ?>
                        <a class="btn sm" href="<?= h(page_url($page, [$parameter => $number] + $query)) ?>" aria-label="Page <?= $number ?>"><?= $number ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($current < $pages) link_to($page, 'Next', [$parameter => $current + 1] + $query, 'btn sm'); ?>
            </div>
        <?php endif; ?>
    </nav>
    <?php
}

/* The QR code of "Scan with phone", filled in by assets/js/coe-scan.js. */
function coe_scan_code_box(): void
{
    echo '<div class="coe-scan-code" data-coe-code hidden><a target="_blank" rel="noopener noreferrer" data-coe-phone-link>'
        . '<img width="220" height="220" alt="Scan this QR code with your phone’s camera"></a>'
        . '<p class="hint">Point your phone’s camera at the code, open the link and sign in with this account. Already on your phone? Tap the code.</p></div>';
}

/* Sending a signed copy: choose a file, or scan the pages with a phone (assets/js/coe-scan.js, on an element with
   data-scan-dashboard). $hidden names the request for the action; $id is the request. */
function signed_copy_forms(string $action, array $hidden, int $id, string $field, string $accept, string $label, string $hint): void
{
    post_form($action, $hidden, false, 'multipart/form-data');
    echo '<label class="coe-pdf-picker"><input type="file" name="' . h($field) . '" accept="' . h($accept) . '" aria-label="' . h($label) . '" required>'
        . '<span class="coe-pdf-picker-icon" aria-hidden="true">' . icon('file', 22) . '</span>'
        . '<span class="coe-pdf-picker-copy"><strong>' . h($label) . '</strong><span class="muted" data-file-name aria-live="polite">No file selected</span></span>'
        . '<span class="btn sm coe-pdf-picker-action" aria-hidden="true">Choose file</span></label><small class="hint">' . h($hint) . '</small>';
    end_form('Send signed copy');
    echo '<section class="coe-scan-panel" data-coe-scan data-request-id="' . $id . '"><strong>No file yet? Scan the signed pages</strong>'
        . '<button class="btn" type="button" data-coe-pair>Scan with phone</button><p class="hint" data-coe-pair-status role="status" hidden></p>';
    coe_scan_code_box();
    echo '<p data-coe-attachment-status role="status" hidden></p><form method="post" class="coe-scan-actions" data-coe-release hidden>';
    hidden_inputs(['_action' => $action, '_token' => $_SESSION['web_csrf'] ?? '', 'draftRevision' => ''] + $hidden);
    echo '<a class="btn" target="_blank" rel="noopener noreferrer" data-coe-scan-preview>Preview scan</a>'
        . '<button class="btn primary" type="submit">Send scanned copy</button></form></section>';
}

function employee_request_label(string $type): string
{
    return [
        'special_order' => 'Special Order',
        'travel_order' => 'Travel Order',
        'employment_memo' => 'Employment Memo',
        'coe' => 'Certificate of Employment',
    ][$type] ?? 'Employee request';
}

function employee_request_details(array $request, bool $includeName = true): void
{
    $details = $request['type'] === 'coe' ? json_decode($request['details'], true) : null;
    if (!is_array($details) || !isset($details['position'], $details['name'])) {
        echo h($request['purpose']);
        if ($request['destination']) echo '<span class="sub">' . h($request['destination']) . '</span>';
        if ($request['details']) echo '<span class="sub">' . h($request['details']) . '</span>';
        return;
    }
    foreach ([
        'Name' => $includeName ? ($details['name'] ?? '') : '',
        'Position' => $details['position'],
        'Name of project' => $request['purpose'],
        'Area of assignment' => $request['destination'],
        'Date of training' => $details['training'] ?? '',
        'Training start date' => $details['trainingStart'] ?? '',
        'Training end date' => $details['trainingEnd'] ?? '',
        'No. of mandays' => $details['mandays'] ?? '',
        'Contact number' => $details['contact'] ?? '',
        'Name of focal person' => $details['focalName'] ?? '',
        'Focal person’s position' => $details['focalPosition'] ?? '',
    ] as $label => $value) {
        if ($value !== '') echo '<span class="sub"><strong>' . h($label) . '</strong><span>' . h($value) . '</span></span>';
    }
}

function status_badge(string $status): void
{
    $badges = [
        'submitted' => ['Submitted', 'plain'],
        'unverified' => ['To verify', 'warn'], 'verified' => ['Verified', 'ok'], // COE: checked by a focal person (SG 11 and above)
        'sent' => ['Sent', 'ok'],
        'approved' => ['Approved', 'ok'], 'pending' => ['Pending', 'warn'], 'rejected' => ['Declined', 'bad'], 'cancelled' => ['Cancelled', 'plain'],
        'office' => ['In office', 'ok'], 'remote' => ['Remote', ''], 'away' => ['Away', 'warn'],
        'special_order' => ['On Special Order', ''], 'travel_order' => ['On Travel Order', ''], // out on official business
        'leave' => ['On leave', 'warn'], 'offboarded' => ['Offboarded', 'plain'],
        'paid' => ['Paid', 'ok'], 'draft' => ['Draft', 'warn'],
    ];
    [$label, $style] = $badges[$status] ?? ['No record', 'plain'];
    echo '<span class="badge ' . h($style) . '">' . h($label) . '</span>';
}

function employee_name(array $employee): string
{
    return $employee['firstName'] . ' ' . $employee['lastName'];
}

function employee_detail_trigger(array $employee): void
{
    $details = [
        'name' => employee_name($employee),
        'position' => (string) ($employee['title'] ?? ''),
        'employmentType' => (string) ($employee['type'] ?? ''),
        'status' => (string) ($employee['status'] ?? ''),
        'email' => (string) ($employee['email'] ?? ''),
        'phone' => (string) ($employee['phone'] ?? ''),
        'location' => (string) ($employee['location'] ?? ''),
        'startDate' => (string) ($employee['startDate'] ?? ''),
    ];
    echo '<button type="button" class="timeoff-employee-trigger" aria-haspopup="dialog" aria-controls="timeoff-employee-dialog" data-employee-details="' . html_json($details) . '">' . h($details['name']) . '</button>';
}

function employee_options(array $employees): array
{
    return array_map('employee_name', array_column($employees, null, 'id'));
}

function link_to(string $page, string $label, array $query = [], string $class = ''): void
{
    echo '<a class="' . h($class) . '" href="' . h(page_url($page, $query)) . '">' . h($label) . '</a>';
}

function money($amount, array $state): string
{
    return $state['settings']['currency'] . ' ' . number_format((float) $amount, 2);
}

function selected_date(string $default): string
{
    $value = (string) ($_GET['date'] ?? $default);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : $default;
}

function employee_today_statuses(array $state): array
{
    $statuses = [];
    $assigned = attendance_assignments($state, $state['today']);
    foreach (attendance_records($state, $state['today']) as [$employee, $record, $onLeave]) {
        $statuses[$employee['id']] = $onLeave ? 'leave' : ($assigned[$employee['id']] ?? ($record['status'] ?: 'none'));
    }
    foreach ($state['employees'] as $employee) {
        if ($employee['status'] === 'Offboarded') $statuses[$employee['id']] = 'offboarded';
    }
    return $statuses;
}

function employee_list(array $state, ?array $todayStatuses = null): array
{
    $search = trim((string) ($_GET['q'] ?? ''));
    $status = (string) ($_GET['status'] ?? 'Active');
    $type = (string) ($_GET['type'] ?? '');
    $todayStatus = (string) ($_GET['todayStatus'] ?? '');
    $role = (string) ($_GET['role'] ?? '');
    if ($todayStatus !== '' && $todayStatuses === null) $todayStatuses = employee_today_statuses($state);
    return array_values(array_filter($state['employees'], function ($e) use ($search, $status, $type, $todayStatus, $todayStatuses, $role) { return ($search === '' || mb_stripos(employee_name($e), $search) !== false)
        && ($status === '' || $e['status'] === $status)
        && ($type === '' || $e['type'] === $type)
        && employee_role_matches((int) $e['id'], $role)
        && ($todayStatus === '' || ($todayStatus === 'present'
            ? in_array($todayStatuses[$e['id']] ?? 'none', ['office', 'remote', 'special_order', 'travel_order'], true)
            : ($todayStatuses[$e['id']] ?? 'none') === $todayStatus)); }
    ));
}

/* Who is out of the office on official business that day: empId => 'special_order' | 'travel_order'
   (a signed SO or an approved TO covering the date). Their attendance is filled in automatically, but they aren't in the office. */
function attendance_assignments(array $state, string $date): array
{
    $out = [];
    foreach ($state['employeeRequests'] ?? [] as $r) {
        if (!in_array($r['type'], ['special_order', 'travel_order'], true) || $r['status'] !== 'approved') continue;
        if ($r['type'] === 'special_order' && empty($r['signedAt'])) continue; // an SO counts once signed by the CSS
        if ($r['start'] <= $date && ($r['end'] ?: $r['start']) >= $date) $out[$r['empId']] = $r['type'];
    }
    return $out;
}

/* The event forms' "Work on this day" choice (act_event_save). Choosing no work fills empty times with those hours. */
function event_no_work_field(array $state, string $part): void
{
    $start = $state['settings']['workStart'] ?? '08:00';
    $end = $state['settings']['workEnd'] ?? '17:00';
    $hours = ['full' => [$start, $end], 'am' => [$start, '12:00'], 'pm' => ['13:00', $end]];
    echo '<label class="full event-no-work"><span><strong>Work on this day</strong></span>'
        . '<select class="input" name="noWork" onchange="var t = ' . h(json_encode($hours)) . '[this.value], f = this.form.elements; if (t) { f.start.value = f.start.value || t[0]; f.end.value = f.end.value || t[1]; }">';
    foreach (['' => 'Regular work day', 'full' => 'No work the whole day', 'am' => 'No work in the morning', 'pm' => 'No work in the afternoon'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($value === $part ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select><small>For a sudden break, suspended work or an office event without duty, such as a Christmas party. Nobody is counted absent, late or undertime for the time off, leave isn’t charged for it, and the DTR shows the event. Past dates work too.</small></label>';
}

function attendance_records(array $state, string $date): array
{
    $recorded = (array) ($state['attendance']->{$date} ?? []);
    $onLeave = [];
    foreach ($state['leaves'] as $leave) {
        if ($leave['status'] === 'approved' && $leave['start'] <= $date && $leave['end'] >= $date) {
            $onLeave[$leave['empId']] = true;
        }
    }
    $records = [];
    foreach ($state['employees'] as $employee) {
        if ($employee['startDate'] > $date || ($employee['endDate'] && $employee['endDate'] < $date)) continue;
        $id = $employee['id'];
        $records[] = [$employee, $recorded[$id] ?? ['status' => '', 'in' => '', 'out' => ''], isset($onLeave[$id])];
    }
    return $records;
}

function department_report(array $state, string $month): array
{
    $end = period_end($month);
    $groups = [];
    foreach ($state['employees'] as $employee) {
        if ($employee['startDate'] <= $end && (!$employee['endDate'] || $employee['endDate'] >= $end)) {
            $groups[$employee['department']][] = $employee['salary'];
        }
    }
    ksort($groups);
    $rows = [];
    foreach ($groups as $department => $salaries) {
        $rows[] = [$department, count($salaries), round(array_sum($salaries) / count($salaries), 2)];
    }
    return $rows;
}

function report_month(array $state): string
{
    $month = (string) ($_GET['month'] ?? '');
    return preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month) ? $month : substr($state['today'], 0, 7);
}

function report_types(): array
{
    return [
        'headcount' => 'Headcount by employment type',
        'hiring' => 'Hiring and departures',
        'attendance' => 'Attendance summary',
        'leave' => 'Approved time off',
    ];
}

function selected_report_type(): string
{
    $type = $_GET['report'] ?? 'headcount';
    if (!is_string($type)) return 'headcount';
    return array_key_exists($type, report_types()) ? $type : 'headcount';
}

function report_range(array $state): array
{
    $defaultTo = $state['today'];
    $defaultFrom = substr($defaultTo, 0, 7) . '-01';
    $fromInput = $_GET['from'] ?? $defaultFrom;
    $toInput = $_GET['to'] ?? $defaultTo;
    $from = is_string($fromInput) ? $fromInput : '';
    $to = is_string($toInput) ? $toInput : '';
    $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    $error = '';
    if (!$fromDate || $fromDate->format('Y-m-d') !== $from) {
        $from = $defaultFrom;
        $error = 'Choose a valid start date.';
    }
    if (!$toDate || $toDate->format('Y-m-d') !== $to) {
        $to = $defaultTo;
        $error = 'Choose a valid end date.';
    }
    if ($from > $to) {
        $from = $defaultFrom;
        $to = $defaultTo;
        $error = 'The start date must be on or before the end date.';
    }
    return [$from, $to, $error];
}

function descriptive_report_data(array $state, string $type, string $from, string $to): array
{
    if ($type === 'headcount') {
        $groups = array_fill_keys(EMPLOYEE_TYPES, []);
        foreach ($state['employees'] as $employee) {
            if ($employee['startDate'] <= $to && (!$employee['endDate'] || $employee['endDate'] >= $to)) {
                $groups[$employee['type'] ?: 'Not set'][] = $employee['id'];
            }
        }
        $total = array_sum(array_map('count', $groups));
        $rows = [];
        $chart = [];
        foreach ($groups as $group => $members) {
            $count = count($members);
            $rows[] = [$group, $count, $total ? round($count / $total * 100) . '%' : '0%'];
            $chart[] = [$group, $count];
        }
        $represented = count(array_filter($groups));
        $sizes = array_map('count', $groups);
        arsort($sizes);
        $largest = '—';
        if ($total) {
            foreach ($sizes as $group => $count) {
                $largest = $group;
                break;
            }
        }
        return [
            'title' => 'Headcount by employment type',
            'description' => 'Employees with an active employment period on ' . $to . ', grouped by employment type.',
            'headers' => ['Employment type', 'Employees', 'Share of employees'],
            'rows' => $rows, 'chartTitle' => 'Employees by employment type', 'chart' => $chart, 'chartType' => 'bar', 'chartFormat' => 'count',
            'metrics' => [
                ['Employees at period end', $total, 'As of ' . $to],
                ['Employment types represented', $represented, 'With at least one active employee'],
                ['Largest group', $largest, $total ? $sizes[$largest] . ' of ' . $total . ' employees' : 'No active employees'],
            ],
        ];
    }

    if ($type === 'hiring') {
        $groups = [];
        foreach (EMPLOYEE_TYPES as $group) $groups[$group] = ['hires' => 0, 'leavers' => 0];
        foreach ($state['employees'] as $employee) {
            $group = $employee['type'] ?: 'Not set';
            if (!isset($groups[$group])) $groups[$group] = ['hires' => 0, 'leavers' => 0];
            if ($employee['startDate'] >= $from && $employee['startDate'] <= $to) {
                $groups[$group]['hires']++;
            }
            if ($employee['endDate'] && $employee['endDate'] >= $from && $employee['endDate'] <= $to) {
                $groups[$group]['leavers']++;
            }
        }
        $rows = [];
        $chart = [];
        $hires = $leavers = 0;
        foreach ($groups as $group => $counts) {
            $rows[] = [$group, $counts['hires'], $counts['leavers'], $counts['hires'] - $counts['leavers']];
            $chart[] = [$group, $counts['hires'], $counts['leavers']];
            $hires += $counts['hires'];
            $leavers += $counts['leavers'];
        }
        return [
            'title' => 'Hiring and departures',
            'description' => 'Employee start dates and last working dates within the selected period, grouped by employment type.',
            'headers' => ['Employment type', 'Hires', 'Departures', 'Net change'],
            'rows' => $rows, 'chartTitle' => 'Hires and departures by employment type', 'chart' => $chart, 'chartType' => 'grouped', 'chartFormat' => 'count',
            'metrics' => [
                ['Hires', $hires, 'Started between ' . $from . ' and ' . $to],
                ['Departures', $leavers, 'Last working day in the selected period'],
                ['Net change', $hires - $leavers, 'Hires minus departures'],
            ],
        ];
    }

    if ($type === 'attendance') {
        $groups = [];
        foreach (EMPLOYEE_TYPES as $group) $groups[$group] = ['office' => 0, 'remote' => 0, 'away' => 0];
        $records = q(
            'SELECT e.emp_type AS grp, a.status, COUNT(*) AS total
             FROM attendance a INNER JOIN employees e ON e.id = a.emp_id
             WHERE a.work_date BETWEEN ? AND ?
             GROUP BY e.emp_type, a.status',
            [$from, $to]
        )->fetchAll();
        foreach ($records as $record) {
            $group = $record['grp'] ?: 'Not set';
            if (!isset($groups[$group])) $groups[$group] = ['office' => 0, 'remote' => 0, 'away' => 0];
            if (isset($groups[$group][$record['status']])) {
                $groups[$group][$record['status']] = (int) $record['total'];
            }
        }
        $rows = [];
        $chart = [];
        $office = $remote = $away = 0;
        foreach ($groups as $group => $counts) {
            $recorded = $counts['office'] + $counts['remote'] + $counts['away'];
            $rate = $recorded ? round(($counts['office'] + $counts['remote']) / $recorded * 100, 1) : 0;
            $rows[] = [$group, $counts['office'], $counts['remote'], $counts['away'], $recorded, $rate];
            $chart[] = [$group, $counts['office'], $counts['remote'], $counts['away'], $rate];
            $office += $counts['office'];
            $remote += $counts['remote'];
            $away += $counts['away'];
        }
        $recorded = $office + $remote + $away;
        $rate = $recorded ? round(($office + $remote) / $recorded * 100, 1) : 0;
        return [
            'title' => 'Attendance summary',
            'description' => 'Recorded office, remote, and away workdays between ' . $from . ' and ' . $to . '. Attendance rate is present workdays divided by recorded workdays.',
            'headers' => ['Employment type', 'Office days', 'Remote days', 'Away days', 'Recorded days', 'Attendance rate'],
            'rows' => $rows, 'chartTitle' => 'Attendance mix by employment type', 'chart' => $chart, 'chartType' => 'stacked', 'chartFormat' => 'percent',
            'metrics' => [
                ['Attendance rate', number_format($rate, 1) . '%', 'Office and remote ÷ recorded days'],
                ['Recorded workdays', $recorded, 'Across all employees'],
                ['Office / remote days', $office + $remote, $office . ' office · ' . $remote . ' remote'],
            ],
        ];
    }

    if ($type === 'leave') {
        $groups = [];
        foreach (LEAVE_TYPES as $leaveType) $groups[$leaveType] = ['requests' => 0, 'days' => 0];
        foreach ($state['leaves'] as $leave) {
            if ($leave['status'] !== 'approved' || $leave['start'] > $to || $leave['end'] < $from || !isset($groups[$leave['type']])) continue;
            $groups[$leave['type']]['requests']++;
            $groups[$leave['type']]['days'] += leave_days_count(max($from, $leave['start']), min($to, $leave['end']), $leave['dayLength'] ?? 'full');
        }
        $rows = [];
        $chart = [];
        $requests = $days = 0;
        $topType = 'None';
        $topDays = 0;
        foreach ($groups as $leaveType => $counts) {
            $rows[] = [$leaveType, $counts['requests'], $counts['days']];
            $chart[] = [$leaveType, $counts['days']];
            $requests += $counts['requests'];
            $days += $counts['days'];
            if ($counts['days'] > $topDays) { $topType = $leaveType; $topDays = $counts['days']; }
        }
        return [
            'title' => 'Approved time off',
            'description' => 'Approved leave requests overlapping ' . $from . ' through ' . $to . '. Days are working days within the selected range: weekends, holidays and no-work days are left out.',
            'headers' => ['Leave type', 'Approved requests', 'Working days taken'],
            'rows' => $rows, 'chartTitle' => 'Approved working days by leave type', 'chart' => $chart, 'chartType' => 'donut', 'chartFormat' => 'days',
            'metrics' => [
                ['Approved leave days', $days, 'Working days in the selected period'],
                ['Approved requests', $requests, 'Requests overlapping the period'],
                ['Most used leave type', $topType, $topDays ? $topDays . ($topDays == 1 ? ' working day taken' : ' working days taken') : 'No approved leave'],
            ],
        ];
    }

    throw new InvalidArgumentException('Unknown report type.');
}

function export_page(string $page, array $state): void
{
    switch ($page) {
        case 'system-log':
            if (!can_view_system_log($state['user'] ?? current_user() ?? [])) return;
            $rows = [['Date', 'Time', 'Who', 'Role', 'Area', 'Result', 'What happened']];
            foreach (system_log_rows(system_log_filters(), 20000) as $r) {
                $at = new DateTimeImmutable($r['created_at']);
                $rows[] = [$at->format('Y-m-d'), $at->format('H:i:s'), $r['actor_name'], $r['actor_role'], $r['category'], $r['outcome'], $r['summary']];
            }
            break;
        case 'pds': // the employee list
            // Salary is kept by the accounting office, outside the HRMS; location and supervisor aren't used.
            $rows = [['ID', 'First name', 'Last name', 'Email', 'Phone', 'Position', 'Employment type', 'Start date', 'End date', 'Status']];
            foreach (employee_list($state) as $e) {
                $rows[] = [$e['id'], $e['firstName'], $e['lastName'], $e['email'], $e['phone'], $e['title'], $e['type'], $e['startDate'], $e['endDate'], $e['status']];
            }
            if (($_GET['export'] ?? '') === 'xlsx') {
                require_once __DIR__ . '/employee-workbook.php';
                download_employee_workbook($rows);
            }
            break;
        case 'attendance':
            $date = selected_date($state['today']);
            if (($_GET['export'] ?? '') === 'xlsx') { // the date's month and week
                require_once __DIR__ . '/attendance-workbook.php';
                download_attendance_workbook($state, $date);
            }
            $rows = [['Date', 'Employee', 'Employee email', 'Status', 'Clock in', 'Clock out']];
            foreach (attendance_records($state, $date) as [$e, $record, $onLeave]) {
                $rows[] = [$date, employee_name($e), $e['email'], $onLeave ? 'Leave' : $record['status'], $record['in'], $record['out']];
            }
            break;
        case 'time-off': // the Leave balances tab, with its filters: the leave monitoring workbook, which Import reads back
            if (($_GET['export'] ?? '') !== 'xlsx') return;
            $monitor = leave_monitor($state);
            require_once __DIR__ . '/leave-workbook.php';
            download_leave_workbook($state, array_column($monitor['rows'], 'employee'), $monitor['filters']['balYear']);
            return;
        case 'reports':
            [$from, $to] = report_range($state);
            $report = descriptive_report_data($state, selected_report_type(), $from, $to);
            $rows = array_merge([$report['headers']], $report['rows']);
            break;
        default:
            return;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . (['pds' => 'employees', 'time-off' => 'leave-balances'][$page] ?? $page) . '.csv"');
    $output = fopen('php://output', 'w');
    foreach ($rows as $row) {
        $safe = array_map(function ($v) { return is_string($v) && preg_match('/^(?:\s*[=+@-]|[\t\r\n])/', $v) ? "'" . $v : $v; }, $row);
        fputcsv($output, $safe, ',', '"', '\\');
    }
    fclose($output);
    exit;
}

/* The Excel template for importing employees (api/lib/employee-template.php). */
function employee_import_template(): void
{
    $file = employee_template_xlsx();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="employee-import-template.xlsx"');
    header('Content-Length: ' . strlen($file));
    echo $file;
    exit;
}

function attendance_import_template(): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-import-template.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Date', 'Employee', 'Employee email', 'Status', 'Clock in', 'Clock out']); // a name or an email is enough
    fclose($output);
    exit;
}

function confirm_action(string $action, string $label, string $prompt, array $values = []): void
{
    echo '<details class="form-disclosure destructive-action" data-form-dialog="confirm"><summary class="btn sm">' . h($label) . '</summary><p>' . h($prompt) . '</p>';
    action_button($action, $label, $values);
    echo '</details>';
}

function get_form(string $page): void
{
    echo '<form method="get" action="' . h(page_url($page)) . '" class="web-fields">';
}

/* Each person's avatar colour (a hue, 0–359), worked out from their name the same way as Chat
   (assets/js/messenger.js hue()), so someone has one colour everywhere until they upload a photo. */
function avatar_hue(string $name): int
{
    $h = 0;
    foreach (preg_split('//u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) as $ch) $h = ($h * 31 + mb_ord($ch, 'UTF-8')) % 360;
    return $h;
}

/* A round avatar: the profile photo if there is one, otherwise the initials on the person's colour. */
function person_avatar(string $name, string $size = '', ?string $photo = null, string $alt = ''): string
{
    $inner = $photo ? '<img src="' . h($photo) . '" alt="' . h($alt) . '">' : h(initials($name) ?: '?');
    return '<span class="avatar is-colored' . ($size !== '' ? ' ' . h($size) : '') . '" style="--av-h:' . avatar_hue($name) . '">' . $inner . '</span>';
}

function initials(string $name): string
{
    $words = preg_split('/\s+/u', trim($name), 3) ?: [];
    return mb_strtoupper(implode('', array_map(function ($word) { return mb_substr($word, 0, 1); }, array_slice($words, 0, 2))));
}

require __DIR__ . '/../../views/partials/icons.php';
require __DIR__ . '/../../views/partials/employee-form.php';
require __DIR__ . '/../../views/partials/leave.php';
require __DIR__ . '/../../views/partials/workspace.php';
require __DIR__ . '/../../views/partials/self.php';
require __DIR__ . '/../../views/partials/notification-bell.php';
require __DIR__ . '/../../views/partials/self-attendance.php';
require __DIR__ . '/../../views/partials/self-profile.php';
require __DIR__ . '/../../views/partials/special-order-doc.php';
require __DIR__ . '/../../views/partials/system-access.php';
require __DIR__ . '/../../views/partials/page-guide.php';
require __DIR__ . '/../../views/partials/employee-record.php';

/* The breadcrumb trail in the top bar: [label, url] from the workspace down to this page, the last one the
   page itself (no url). A page opened from another (an employee's profile from Employees, Request leave from
   My time off, an employee's PDS from My profile) shows that page in between, linked, so it is easy to go back. */
function web_breadcrumbs(string $page, array $pages, ?array $state, bool $isAdmin): array
{
    $trail = [[$isAdmin ? 'HR workspace' : 'My workspace', $page === 'overview' ? null : page_url('overview')]];
    if ($page === 'overview') return [[$trail[0][0], null], [$pages['overview'], null]];
    $people = $state ? array_column($state['employees'] ?? [], null, 'id') : [];
    $nameOf = function (int $id) use ($people): string { return isset($people[$id]) ? employee_name($people[$id]) : ''; };
    $id = (int) ($_GET['id'] ?? 0);
    $up = function (string $parent, array $query = []) use (&$trail, $pages): void { $trail[] = [$pages[$parent], page_url($parent, $query)]; };
    $here = $pages[$page] ?? '';

    switch ($page) {
        case 'pds':
            $editing = ($_GET['pdsEdit'] ?? '') === '1';
            if ($isAdmin) {
                $name = $id ? $nameOf($id) : '';
                if ($name !== '') {
                    $up('pds');
                    if ($editing) { $trail[] = [$name, page_url('pds', ['id' => $id])]; $here = 'Edit PDS'; }
                    elseif (($_GET['tab'] ?? '') === 'record') { $trail[] = [$name, page_url('pds', ['id' => $id])]; $here = 'Employment & access'; }
                    else $here = $name;
                }
            } else {
                $up('my-profile');
                if ($editing) { $up('pds'); $here = 'Edit my PDS'; }
            }
            break;
        case 'record-change': // listed below the PDS
            if (!$isAdmin) $up('my-profile');
            $up('pds', $isAdmin && ($_GET['via'] ?? '') === 'pds' ? ['tab' => 'changes'] : []);
            if ($id) {
                // Back to where it was opened (?via=): the PDS page's card, one employee's PDS, or else the full list.
                $via = $_GET['via'] ?? '';
                $change = $isAdmin ? record_change_find($id) : null;
                if ($change && !record_change_viewable($change, $state['user'] ?? [])) $change = null;
                $here = $change ? $change['employeeName'] : 'Change';
                if ($via === 'person' && $change) { $trail[] = [$here, page_url('pds', ['id' => $change['empId']])]; $here = 'Change'; }
                elseif ($via !== 'pds') $up('record-change');
            }
            break;
        case 'dtr': case 'attendance-calendar':
            $up($isAdmin ? 'attendance' : 'my-attendance');
            break;
        case 'request-leave':
            $up('my-time-off');
            break;
        case 'special-order-edit': case 'special-order-request': case 'special-order-print': case 'special-order-file':
            $up('special-orders');
            break;
        case 'coe-certificate':
            $up($isAdmin ? 'coe-requests' : 'my-coe');
            $here = 'Certificate';
            break;
        case 'message':
            $up('messages');
            $here = 'Conversation';
            break;
        case 'hr-requests': case 'contact-hr':
            if ($id) { $up($page); $here = 'Request'; }
            break;
        case 'document':
            $up('my-profile');
            break;
    }
    if ($page === 'my-profile' && ($_GET['changePassword'] ?? '') === '1') { $up('my-profile'); $here = 'Change password'; }
    $trail[] = [$here, null];
    return $trail;
}
