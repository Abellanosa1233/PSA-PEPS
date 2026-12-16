<?php
$status = (string) ($_GET['status'] ?? 'pending');
$section = (string) ($_GET['section'] ?? 'leave');
$activeSection = in_array($section, ['leave', 'balances', 'employee', 'team'], true) ? $section : 'leave';
$type = (string) ($_GET['type'] ?? '');
$search = trim((string) ($_GET['q'] ?? ''));
$tabs = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Declined', 'cancelled' => 'Cancelled', '' => 'All'];
$counts = array_count_values(array_column($state['leaves'], 'status'));
$counts[''] = count($state['leaves']);
$employees = employee_options($state['employees']);
$active = employee_options(array_filter($state['employees'], function ($e) { return $e['status'] === 'Active'; }));
$requests = array_filter($state['leaves'], function ($l) use ($status, $type, $search, $employees) { return ($status === '' || $l['status'] === $status) && ($type === '' || $l['type'] === $type)
    && ($search === '' || mb_stripos($employees[$l['empId']] ?? '', $search) !== false); });
$pageRows = paginate($requests, 'p', 10);
$today = $state['today'];
$monday = (new DateTimeImmutable($today))->modify('monday this week');
$friday = $monday->modify('+4 days')->format('Y-m-d');
$approved = array_filter($state['leaves'], function ($l) { return $l['status'] === 'approved'; });
usort($approved, function ($a, $b) { return $a['start'] <=> $b['start']; });
$outToday = array_filter($approved, function ($l) use ($today) { return $l['start'] <= $today && $l['end'] >= $today; });
$out = array_filter($approved, function ($l) use ($friday, $monday) { return $l['start'] <= $friday && $l['end'] >= $monday->format('Y-m-d'); });
$upcoming = array_slice(array_filter($approved, function ($l) use ($friday) { return $l['start'] > $friday; }), 0, 6);
$weekLabel = self_date_range($monday->format('Y-m-d'), $friday);

// The summary: balances running low across every leave type, for the active employees, this year.
$low = $usedUp = 0;
foreach ($state['employees'] as $e) {
    if ($e['status'] !== 'Active') continue;
    $levels = array_column(leave_year_balances($state, $e['id'], substr($today, 0, 4)), 'level');
    if (in_array('out', $levels, true)) $usedUp++;
    elseif (in_array('low', $levels, true)) $low++;
}
$names = function (array $list) use ($employees): string {
    $people = array_values(array_unique(array_map(function ($l) use ($employees) { return explode(' ', $employees[$l['empId']] ?? 'Former employee')[0]; }, $list)));
    if (!$people) return 'Nobody';
    return implode(', ', array_slice($people, 0, 2)) . (count($people) > 2 ? ' +' . (count($people) - 2) . ' more' : '');
};
$summary = [
    ['Pending requests', 'inbox', $counts['pending'] ?? 0, ($counts['pending'] ?? 0) ? 'Waiting for a decision' : 'All caught up', page_url('time-off', ['status' => 'pending']), ($counts['pending'] ?? 0) ? 'is-attention' : ''],
    ['Out today', 'userCheck', count(array_unique(array_column($outToday, 'empId'))), $names($outToday), page_url('time-off', ['section' => 'team']), ''],
    ['Out this week', 'calendar', count(array_unique(array_column($out, 'empId'))), $weekLabel, page_url('time-off', ['section' => 'team']), ''],
    ['Balances running low', 'alert', $low + $usedUp, $usedUp ? $usedUp . ' used up · ' . $low . ' low' : ($low ? $low . ' low' : 'Everyone has leave left'), page_url('time-off', ['section' => 'balances', 'balShow' => 'low']), ($low + $usedUp) ? 'is-warn' : ''],
];
$sections = [
    'leave' => ['Leave requests', 'inbox', count($state['leaves'])],
    'balances' => ['Leave balances', 'chart', null],
    'employee' => ['Employee requests', 'file', count($state['employeeRequests'])],
    'team' => ['Team & policy', 'users', null],
];
// One list of people on leave (Team & policy): avatar, name, type and dates.
$leaveList = function (array $list, string $empty) use ($employees) {
    if (!$list) { echo '<p class="timeoff-team-empty">' . h($empty) . '</p>'; return; }
    echo '<ul class="timeoff-team-people">';
    foreach ($list as $request) {
        $name = $employees[$request['empId']] ?? 'Former employee';
        echo '<li><a href="' . h(page_url('pds', ['id' => $request['empId'], 'tab' => 'record'])) . '">' . person_avatar($name)
            . '<span><strong>' . h($name) . '</strong><small>' . h($request['type']) . '</small></span>'
            . '<span class="timeoff-team-dates">' . h(self_date_range($request['start'], $request['end'])) . '<small>' . h(days_label($request['days'])) . '</small></span></a></li>';
    }
    echo '</ul>';
};
?>
<div class="time-off-page">
<div class="page-head">
    <div><h1>Time off</h1><p>Review requests, check who is out and manage leave balances.</p></div>
    <?php leave_form($active, true); ?>
</div>
<div class="timeoff-summary" aria-label="Time off at a glance">
    <?php foreach ($summary as [$label, $glyph, $value, $note, $url, $tone]): ?>
        <a class="timeoff-stat<?= $tone !== '' ? ' ' . $tone : '' ?>" href="<?= h($url) ?>" aria-label="<?= h("$label: $value. $note") ?>">
            <span class="timeoff-stat-icon"><?= icon($glyph) ?></span>
            <span class="timeoff-stat-text"><span class="timeoff-stat-label"><?= h($label) ?></span><strong><?= number_format($value) ?></strong><small><?= h($note) ?></small></span>
        </a>
    <?php endforeach; ?>
</div>
<section class="card timeoff-workspace" data-timeoff-root>
    <nav class="timeoff-section-tabs" role="tablist" aria-label="Time off sections">
        <?php foreach ($sections as $key => [$label, $glyph, $count]): ?>
            <button class="timeoff-section-tab" id="timeoff-tab-<?= $key ?>" type="button" role="tab" aria-selected="<?= $activeSection === $key ? 'true' : 'false' ?>" aria-controls="timeoff-panel-<?= $key ?>" tabindex="<?= $activeSection === $key ? '0' : '-1' ?>" data-timeoff-tab>
                <?= icon($glyph) ?> <?= h($label) ?><?php if ($count !== null): ?> <span class="timeoff-tab-count"><?= $count ?></span><?php endif; ?>
            </button>
        <?php endforeach; ?>
    </nav>
    <div class="timeoff-tab-panels">
        <section class="timeoff-tab-panel phone-cards" id="timeoff-panel-leave" role="tabpanel" aria-labelledby="timeoff-tab-leave" tabindex="0" data-timeoff-panel<?= $activeSection !== 'leave' ? ' hidden' : '' ?>>
        <div class="card-head"><div><h3>Leave requests</h3><p>Click Review to see a request in full and approve or decline it.</p></div></div>
        <div class="card-body timeoff-filter-toolbar">
            <div class="timeoff-filter-row">
                <div class="timeoff-status-tabs" role="navigation" aria-label="Leave request status">
                    <?php foreach ($tabs as $value => $label): ?>
                        <a class="chip-btn<?= $value === $status ? ' on' : '' ?>" href="<?= h(page_url('time-off', ['status' => $value, 'type' => $type, 'q' => $search])) ?>"<?= $value === $status ? ' aria-current="page"' : '' ?>><?= h($label) ?> <span class="n"><?= $counts[$value] ?? 0 ?></span></a>
                    <?php endforeach; ?>
                </div>
                <?php get_form('time-off'); ?>
                <input type="hidden" name="status" value="<?= h($status) ?>">
                <input class="input sm timeoff-search" type="search" name="q" value="<?= h($search) ?>" placeholder="Find an employee" aria-label="Find an employee">
                <select class="input sm timeoff-type" name="type" aria-label="Leave type">
                    <?php foreach (['' => 'All leave types'] + options(LEAVE_TYPES) as $value => $label): ?>
                        <option value="<?= h($value) ?>"<?= $type === $value ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn sm">Filter</button></form>
                <?php if ($search !== '' || $type !== ''): link_to('time-off', 'Clear', ['status' => $status], 'btn ghost sm timeoff-clear'); endif; ?>
                <span class="muted timeoff-match-count"><?= count($requests) ?> <?= count($requests) === 1 ? 'request' : 'requests' ?></span>
            </div>
        </div>
        <?php if ($requests): ?>
            <?php leave_table($state, $pageRows['rows'], true, false, false, false, true); ?>
            <?php pagination($pageRows, 'time-off', ['status' => $status, 'type' => $type, 'q' => $search], 'requests'); ?>
        <?php else: ?>
            <div class="empty"><strong><?= $status === 'pending' && $search === '' && $type === '' ? 'No requests waiting' : 'No matching requests' ?></strong>
                <span><?= $status === 'pending' && $search === '' && $type === '' ? 'New leave requests will appear here.' : 'Try another status or clear the filters.' ?></span></div>
        <?php endif; ?>
        </section>
        <section class="timeoff-tab-panel phone-cards" id="timeoff-panel-balances" role="tabpanel" aria-labelledby="timeoff-tab-balances" tabindex="0" data-timeoff-panel<?= $activeSection !== 'balances' ? ' hidden' : '' ?>>
            <?php leave_monitor_tab($state); ?>
        </section>
        <section class="timeoff-tab-panel" id="timeoff-panel-employee" role="tabpanel" aria-labelledby="timeoff-tab-employee" tabindex="0" data-timeoff-panel<?= $activeSection !== 'employee' ? ' hidden' : '' ?>>
            <div class="card-head"><div><h3>Employee requests</h3><p>Special Order and Certificate of Employment requests filed by employees.</p></div></div>
            <?php
            $orderRequests = paginate($state['employeeRequests'], 'orderRequestPage', 10);
            $employeeRecords = array_column($state['employees'], null, 'id');
            echo '<div class="timeoff-orders">';
            web_table(['Employee', 'Request', 'Project or purpose', 'Dates', 'Status'], array_map(function ($request) use ($employees, $employeeRecords) {
                $employee = $employeeRecords[$request['empId']] ?? null;
                $name = $employees[$request['empId']] ?? 'Former employee';
                return [
                    function () use ($employee, $name) {
                        echo '<div class="timeoff-person">' . person_avatar($name, 'sm') . '<span>';
                        if ($employee) employee_detail_trigger($employee);
                        else echo h($name);
                        echo '</span></div>';
                    },
                    function () use ($request) { echo '<span class="timeoff-request-kind is-' . h($request['type']) . '">' . h(employee_request_label($request['type'])) . '</span>'; },
                    trim((string) $request['purpose']) !== '' ? $request['purpose'] : 'Not provided',
                    $request['start'] ? self_date_range($request['start'], $request['end'] ?: $request['start']) : '—',
                    function () use ($request) {
                        if ($request['type'] === 'coe') {
                            status_badge('submitted');
                            return;
                        }
                        status_badge($request['status']);
                        if ($request['decisionRole']) echo '<span class="sub">' . h($request['decisionRole'] === 'hr_admin' ? 'HR administrator' : 'Supervisor') . ($request['decidedBy'] ? ' · ' . h($request['decidedBy']) : '') . '</span>';
                    },
                ];
            }, $orderRequests['rows']));
            echo '</div>';
            pagination($orderRequests, 'time-off', ['section' => 'employee'], 'requests', 'orderRequestPage');
            ?>
        </section>
        <section class="timeoff-tab-panel" id="timeoff-panel-team" role="tabpanel" aria-labelledby="timeoff-tab-team" tabindex="0" data-timeoff-panel<?= $activeSection !== 'team' ? ' hidden' : '' ?>>
            <div class="card-head"><div><h3>Team availability</h3><p>Approved leave only. Click a person to open their record.</p></div></div>
            <div class="timeoff-team-grid">
                <?php foreach ([
                    ['Out today', date('l, M j', strtotime($today)), array_values($outToday), 'Everyone is in today.'],
                    ['Out this week', $weekLabel, array_values($out), 'Nobody is on leave this week.'],
                    ['Coming up', 'After this week', array_values($upcoming), 'No approved leave coming up.'],
                ] as [$heading, $hint, $list, $empty]): ?>
                    <section class="timeoff-team-card">
                        <header><div><h4><?= h($heading) ?></h4><p><?= h($hint) ?></p></div><span class="timeoff-insight-count"><?= count($list) ?></span></header>
                        <?php $leaveList($list, $empty); ?>
                    </section>
                <?php endforeach; ?>
            </div>
            <div class="timeoff-policy">
                <div class="timeoff-policy-head">
                    <div><h3>Leave policy</h3><p>Days each person gets per year. Vacation and sick leave with credits on record use the credits instead; CTO uses COC hours.</p></div>
                    <a class="btn sm" href="<?= h(page_url('preferences')) ?>"><?= icon('edit') ?> Edit allowances</a>
                </div>
                <div class="timeoff-policy-groups">
                    <?php $allowances = $state['settings']['allowances']; foreach (leave_type_categories() as $key => [$label, $hint, $types]): $types = array_values(array_filter($types, function ($t) use ($allowances) { return $t !== LEAVE_CTO && isset($allowances[$t]); })); if (!$types) continue; ?>
                        <section class="timeoff-policy-group">
                            <h4><?= h($label) ?></h4>
                            <dl>
                                <?php foreach ($types as $leaveType): ?>
                                    <div><dt><?= h($leaveType) ?></dt><dd><?= h($allowances[$leaveType]) ?> <span>days</span></dd></div>
                                <?php endforeach; ?>
                            </dl>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    </div>
</section>
<dialog class="modal wide timeoff-employee-dialog" id="timeoff-employee-dialog" aria-labelledby="timeoff-employee-name">
    <div class="modal-head">
        <div><h2 id="timeoff-employee-name">Employee details</h2><p id="timeoff-employee-subtitle">Employee information</p></div>
        <button class="sq" type="button" data-close-employee-details aria-label="Close"><?= icon('x', 14) ?></button>
    </div>
    <div class="modal-body">
        <dl class="timeoff-employee-details">
            <?php foreach ([
                'Position' => 'position',
                'Employment type' => 'employmentType',
                'Status' => 'status',
                'Email' => 'email',
                'Phone' => 'phone',
                'Start date' => 'startDate',
            ] as $label => $field): ?>
                <div><dt><?= h($label) ?></dt><dd data-employee-field="<?= h($field) ?>">—</dd></div>
            <?php endforeach; ?>
        </dl>
    </div>
</dialog>
<script src="<?= h(versioned_asset('assets/js/time-off-employee-modal.js')) ?>" defer></script>
<script src="<?= h(versioned_asset('assets/js/settings-tabs.js')) ?>" defer></script>
</div>
