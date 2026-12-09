<?php
declare(strict_types=1);

/* Sections of the employee's My attendance page. Punches come from the DTR logic. */

function self_clock12(?string $hm): string
{
    return $hm === null || $hm === '' ? '—' : date('h:i A', strtotime('2000-01-01 ' . $hm));
}

function self_minutes_label(int $minutes): string
{
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return $h ? $h . 'h' . ($m ? ' ' . $m . 'm' : '') : $m . 'm';
}

/* Check-in, check-out, break minutes, worked total and status for one DTR row. */
function self_day_summary(array $row, string $workStart): array
{
    $s = $row['slots'];
    $in = $s['amIn'] ?? $s['pmIn'];
    $out = $s['otOut'] ?? $s['pmOut'] ?? ($s['pmIn'] === null ? $s['amOut'] : null);
    $break = 0;
    if ($s['amOut'] && $s['pmIn']) {
        $break = intdiv(strtotime($s['pmIn']) - strtotime($s['amOut']), 60);
    } elseif ($s['amIn'] && $s['pmOut'] && !$s['amOut'] && !$s['pmIn'] && $s['pmOut'] > '13:00' && $s['amIn'] < DTR_NOON) {
        $break = DTR_LUNCH_MINUTES; // in/out only: the lunch hour is deducted
    }
    if ($in === null) {
        $status = self_order_status($row) ?? (in_array($row['note'], LEAVE_TYPES, true) ? 'On leave' : ($row['note'] === 'Absent' ? 'Absent' : ''));
    } else {
        $status = $in > $workStart ? 'Late' : 'On time';
    }
    return ['in' => $in, 'out' => $out, 'break' => $break, 'total' => $row['total'], 'status' => $status];
}

/* "On Special Order" / "On Travel Order" for a day spent on an approved order (no punches). */
function self_order_status(array $row): ?string
{
    return ['special_order' => 'On Special Order', 'travel_order' => 'On Travel Order'][$row['kind'] ?? ''] ?? null;
}

function self_week_label(DateTimeImmutable $mon): string
{
    $fri = $mon->modify('+4 days');
    return $mon->format('M j') . ' – ' . ($mon->format('M') === $fri->format('M') ? $fri->format('j') : $fri->format('M j')) . ', ' . $fri->format('Y');
}

/* Weekly log (Mon–Fri), picked with a plain GET form. */
function self_attendance_log(array $state, int $id): void
{
    $people = array_column($state['employees'], null, 'id');
    $thisMonday = (new DateTimeImmutable($state['today']))->modify('monday this week');
    $weeks = [];
    for ($i = 0; $i < 8; $i++) {
        $mon = $thisMonday->modify("-$i week");
        $weeks[$mon->format('Y-m-d')] = self_week_label($mon);
    }
    // On Mondays the current week is nearly empty, so show last week by default.
    $default = (int) $thisMonday->format('Ymd') === (int) str_replace('-', '', $state['today']) ? $thisMonday->modify('-1 week')->format('Y-m-d') : $thisMonday->format('Y-m-d');
    $week = isset($weeks[(string) ($_GET['week'] ?? '')]) ? (string) $_GET['week'] : $default;
    $mon = new DateTimeImmutable($week);
    $card = dtr_card($people[$id], $mon, $mon->modify('+4 days'), $state['today']);
    $lateFrom = ['amIn' => ATTENDANCE_AM_LATE, 'pmIn' => ATTENDANCE_PM_LATE];

    echo '<section class="card self-attendance-log"><div class="card-head"><div><h3>Attendance log</h3><p class="muted self-log-hint">Review each day’s punches and hours for the selected week.</p></div>';
    echo '<form method="get" action="' . h(page_url('my-attendance')) . '" class="toolbar self-filter"><select class="input sm" name="week" aria-label="Week">';
    foreach ($weeks as $value => $label) echo '<option value="' . h($value) . '"' . ($value === $week ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><button class="btn sm" type="submit">Show</button></form></div>';
    echo '<div class="table-wrap"><table class="data"><thead><tr><th scope="col">Date</th><th scope="col">Punches</th><th scope="col">Total hours</th><th scope="col">Status</th></tr></thead><tbody>';
    $shown = 0;
    foreach (array_reverse($card['rows']) as $row) {
        if ($row['date'] > $state['today']) continue;
        $shown++;
        $slots = $row['slots'];
        $minutes = null;
        foreach (['amIn' => 'amOut', 'pmIn' => 'pmOut'] as $in => $out) {
            if ($slots[$in] !== null && $slots[$out] !== null) {
                $minutes = ($minutes ?? 0) + max(0, dtr_minutes($slots[$out]) - dtr_minutes($slots[$in]));
            }
        }
        $total = $minutes === null ? '—' : sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
        $overtime = $slots['otIn'] !== null && $slots['otOut'] !== null
            ? max(0, dtr_minutes($slots['otOut']) - dtr_minutes($slots['otIn']))
            : null;
        $overtimeLabel = $overtime === null ? '—' : sprintf('%dh %02dm', intdiv($overtime, 60), $overtime % 60);
        $status = '';
        if ($slots['amIn'] !== null || $slots['pmIn'] !== null) {
            $status = 'On time';
        } elseif (self_order_status($row) !== null) {
            $status = self_order_status($row);
        } elseif (in_array($row['note'], LEAVE_TYPES, true)) {
            $status = 'On leave';
        } elseif ($row['note'] === 'Absent') {
            $status = 'Absent';
        }

        echo '<tr><td class="self-log-date">' . h((new DateTimeImmutable($row['date']))->format('D, M j')) . '</td><td class="self-log-punches"><div class="self-punch-groups">';
        foreach ([['amIn', 'amOut', 'Morning'], ['pmIn', 'pmOut', 'Afternoon'], ['otIn', 'otOut', 'Overtime']] as [$inSlot, $outSlot, $label]) {
            $in = $slots[$inSlot];
            $out = $slots[$outSlot];
            $late = isset($lateFrom[$inSlot]) && $in !== null && $in >= $lateFrom[$inSlot];
            if ($late) $status = 'Late';
            echo '<div class="self-punch-group"><strong>' . h($label) . '</strong><div class="self-time-pair"><span><small>In</small>';
            echo $in !== null
                ? '<time class="tabular' . ($late ? ' attendance-log-late' : '') . '" datetime="' . h($in) . '">' . h(self_clock12($in)) . '</time>'
                : '<span class="muted">—</span>';
            echo '</span><span><small>Out</small>';
            echo $out !== null
                ? '<time class="tabular" datetime="' . h($out) . '">' . h(self_clock12($out)) . '</time>'
                : '<span class="muted">—</span>';
            echo '</span>';
            if ($inSlot === 'otIn' && $overtime !== null) echo '<small class="self-overtime-hours">Duration ' . h($overtimeLabel) . '</small>';
            echo '</div></div>';
        }
        echo '</div></td>';
        if (!empty($row['automatic'])) $status = 'Automatic';
        $style = ['On time' => 'ok', 'Late' => 'warn', 'Absent' => 'bad', 'On leave' => 'plain', 'Automatic' => 'ok'][$status] ?? 'plain';
        $orderNote = self_order_status($row) !== null ? '<span class="sub">' . h($row['note']) . '</span>' : '';
        echo '<td class="tabular self-total-hours">' . h($total) . '</td>'
            . '<td>' . ($status !== '' ? '<span class="badge ' . $style . '">' . h($status) . '</span>' . $orderNote : '<span class="muted">—</span>') . '</td></tr>';
    }
    if (!$shown) echo '<tr><td colspan="4">No workdays yet in this week.</td></tr>';
    echo '</tbody></table></div></section>';
}

/* Mon–Fri tiles for the current week. */
function self_week_tiles(array $state, int $id): void
{
    $people = array_column($state['employees'], null, 'id');
    $mon = (new DateTimeImmutable($state['today']))->modify('monday this week');
    $card = dtr_card($people[$id], $mon, $mon->modify('+4 days'), $state['today']);
    $pending = array_filter($state['leaves'], function ($l) use ($id) { return $l['empId'] === $id && $l['status'] === 'pending'; });
    $rec = ((array) ($state['attendance']->{$state['today']} ?? []))[$id] ?? [];
    $label = self_week_label($mon);
    echo '<section class="card"><div class="card-head"><h3>This week · ' . h(substr($label, 0, (int) strrpos($label, ','))) . '</h3></div><div class="card-body"><div class="self-week">';
    foreach ($card['rows'] as $row) {
        $day = $row['date'];
        $d = self_day_summary($row, $state['settings']['workStart'] ?? '08:00');
        $isLeave = in_array($row['note'], LEAVE_TYPES, true);
        $onOrder = self_order_status($row);
        $isPending = (bool) array_filter($pending, function ($l) use ($day) { return $l['start'] <= $day && $l['end'] >= $day; });
        if ($day === $state['today']) {
            $status = $isLeave ? 'On leave' : (!$d['in'] && $onOrder ? $onOrder : ($d['in'] ? (['office' => 'In office', 'remote' => 'Remote'][$rec['status'] ?? ''] ?? 'Checked in') : 'Not checked in'));
        } elseif ($day < $state['today']) {
            $status = $isLeave ? 'On leave' : ($d['in'] ? 'Present' : ($onOrder ?? ($row['note'] === 'Absent' ? 'Absent' : '—')));
        } else {
            $status = $isLeave ? 'On leave' : ($onOrder ?? ($isPending ? 'Leave pending' : 'Scheduled'));
        }
        echo '<div class="self-day' . ($day === $state['today'] ? ' today' : '') . '"><span>' . h(strtoupper((new DateTimeImmutable($day))->format('D')))
            . '</span><strong>' . (int) $row['day'] . '</strong><small>' . h($status) . '</small></div>';
    }
    echo '</div></div></section>';
}

/* "Something doesn't look right?" with the correction form and the employee's recent requests. */
function self_correction_card(array $state, int $id, bool $openForm = false): void
{
    $mine = array_values(array_filter($state['corrections'] ?? [], function ($c) use ($id) { return $c['empId'] === $id; }));
    echo '<section class="card" id="correction"><div class="card-head"><h3>Attendance corrections</h3></div><div class="card-body">';
    echo '<p class="muted">Report a missing or incorrect punch with the date and reason. It goes to HR as a request in <a href="' . h(page_url('contact-hr')) . '">Contact HR</a>, where you can follow it and reply.</p>';
    // Sent to HR as a request in Contact HR (act_correction_create): HR may reply there, and decides it there.
    echo '<details class="form-disclosure" data-form-dialog="form"' . ($openForm ? ' open data-auto-open' : '') . '><summary class="btn self-wide">Request an attendance correction ' . icon('arrowRight', 14) . '</summary>';
    post_form('correction.create', ['empId' => $id], false, 'multipart/form-data');
    echo '<p class="hint full correction-intro">' . icon('inbox', 14) . '<span>This opens a request to HR in <strong>Contact HR</strong> (topic: Attendance or DTR). HR may reply there with questions, and you’ll be notified when they approve or decline it.</span></p>';
    field('date', 'Day to correct', $state['today'], 'date');
    echo '<span class="correction-spacer" aria-hidden="true"></span>';
    // The DTR's four times (CORRECTION_SLOTS): e.g. only "Afternoon in" when the scanner missed the return from lunch.
    field('amIn', 'Morning in', '', 'time', false);
    field('amOut', 'Morning out', '', 'time', false);
    field('pmIn', 'Afternoon in', '', 'time', false);
    field('pmOut', 'Afternoon out', '', 'time', false);
    echo '<p class="hint full">Fill in only the times that are missing or wrong, the same as on your DTR; leave the others blank to keep them as recorded.</p>';
    echo '<label class="field full"><span>What happened?</span><textarea class="input" name="reason" rows="3" maxlength="1000" required placeholder="e.g. The scanner didn’t read my fingerprint when I arrived. My supervisor can confirm."></textarea></label>';
    echo '<label class="field full"><span>Supporting file <span class="muted">(optional)</span></span><input class="input" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.doc,.xlsx,.xls">'
        . '<small class="hint">For example a photo of the logbook or an approved pass slip. PDF, JPG, PNG, Word or Excel, up to ' . MESSAGE_ATTACHMENT_MAX_MB . ' MB.</small></label>';
    end_form('Send request to HR');
    echo '</details>';
    if ($mine) {
        echo '<div class="self-corrections"><div class="side-label">Your requests</div>';
        foreach (array_slice($mine, 0, 4) as $c) {
            $style = ['approved' => 'ok', 'rejected' => 'bad', 'pending' => 'warn'][$c['status']] ?? 'plain';
            $label = ['approved' => 'Approved', 'rejected' => 'Declined', 'pending' => 'Pending'][$c['status']] ?? $c['status'];
            $times = correction_asked_text($c['asked'] ?? []);
            echo '<div class="self-correction"><span><strong>' . h((new DateTimeImmutable($c['date']))->format('D, M j')) . '</strong><small>' . h($times) . '</small>'
                . (!empty($c['requestId']) ? '<a class="self-correction-link" href="' . h(page_url('contact-hr', ['id' => $c['requestId']])) . '">View request</a>' : '') . '</span>'
                . '<span class="badge ' . $style . '">' . h($label) . '</span>';
            if ($c['status'] === 'pending') confirm_action('correction.cancel', 'Cancel', 'Cancel this correction request?', ['id' => $c['id'], 'empId' => $id]);
            echo '</div>';
        }
        echo '</div>';
    }
    echo '</div></section>';
}

/* HR: pending attendance corrections sent before corrections became HR requests, with Approve / Decline. Shown on
   the Attendance page. Newer ones are HR requests and are reviewed only in HR requests (hr_request_correction_panel). */
function hr_corrections_card(array $state): void
{
    $pending = array_values(array_filter($state['corrections'] ?? [], function ($c) { return $c['status'] === 'pending' && empty($c['requestId']); }));
    if (!$pending) return;
    $people = array_column($state['employees'], null, 'id');
    card('Attendance corrections to review');
    $correctionPage = paginate($pending, 'correctionPage', 10);
    web_table(['Employee', 'Date', 'Requested change', 'Reason', 'Actions'], array_map(function ($c) use ($people) {
        $person = $people[$c['empId']] ?? null;
        return [
            $person ? employee_name($person) : 'Former employee',
            (new DateTimeImmutable($c['date']))->format('D, M j, Y'),
            correction_asked_text($c['asked'] ?? []),
            $c['reason'],
            function () use ($c) {
                if (!decision_allowed((int) $c['empId'])) { echo '<span class="muted">Your request</span>'; return; }
                action_button('correction.decide', 'Approve', ['id' => $c['id'], 'status' => 'approved']);
                action_button('correction.decide', 'Decline', ['id' => $c['id'], 'status' => 'rejected']);
            },
        ];
    }, $correctionPage['rows']));
    pagination($correctionPage, 'attendance', array_diff_key($_GET, ['correctionPage' => true, 'page' => true]), 'corrections', 'correctionPage');
    echo '</section>';
}
