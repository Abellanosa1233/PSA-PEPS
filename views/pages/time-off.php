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
$monday = (new DateTimeImmutable($state['today']))->modify('monday this week');
$friday = $monday->modify('+4 days')->format('Y-m-d');
$approved = array_filter($state['leaves'], function ($l) { return $l['status'] === 'approved'; });
usort($approved, function ($a, $b) { return $a['start'] <=> $b['start']; });
$out = array_filter($approved, function ($l) use ($friday, $monday) { return $l['start'] <= $friday && $l['end'] >= $monday->format('Y-m-d'); });
$upcoming = array_slice(array_filter($approved, function ($l) use ($friday) { return $l['start'] > $friday; }), 0, 6);
?>
<div class="time-off-page">
<div class="page-head">
    <div><h1>Time off</h1><p>Review requests, check who is out and manage leave balances.</p></div>
    <?php leave_form($active, true); ?>
</div>
<section class="card timeoff-workspace" data-timeoff-root>
    <nav class="timeoff-section-tabs" role="tablist" aria-label="Time off sections">
        <button class="timeoff-section-tab" id="timeoff-tab-leave" type="button" role="tab" aria-selected="<?= $activeSection === 'leave' ? 'true' : 'false' ?>" aria-controls="timeoff-panel-leave" tabindex="<?= $activeSection === 'leave' ? '0' : '-1' ?>" data-timeoff-tab>
            Leave requests <span class="timeoff-tab-count"><?= count($state['leaves']) ?></span>
        </button>
        <button class="timeoff-section-tab" id="timeoff-tab-balances" type="button" role="tab" aria-selected="<?= $activeSection === 'balances' ? 'true' : 'false' ?>" aria-controls="timeoff-panel-balances" tabindex="<?= $activeSection === 'balances' ? '0' : '-1' ?>" data-timeoff-tab>
            Leave balances
        </button>
        <button class="timeoff-section-tab" id="timeoff-tab-employee" type="button" role="tab" aria-selected="<?= $activeSection === 'employee' ? 'true' : 'false' ?>" aria-controls="timeoff-panel-employee" tabindex="<?= $activeSection === 'employee' ? '0' : '-1' ?>" data-timeoff-tab>
            Employee requests <span class="timeoff-tab-count"><?= count($state['employeeRequests']) ?></span>
        </button>
        <button class="timeoff-section-tab" id="timeoff-tab-team" type="button" role="tab" aria-selected="<?= $activeSection === 'team' ? 'true' : 'false' ?>" aria-controls="timeoff-panel-team" tabindex="<?= $activeSection === 'team' ? '0' : '-1' ?>" data-timeoff-tab>
            Team &amp; policy
        </button>
    </nav>
    <div class="timeoff-tab-panels">
        <section class="timeoff-tab-panel phone-cards" id="timeoff-panel-leave" role="tabpanel" aria-labelledby="timeoff-tab-leave" tabindex="0" data-timeoff-panel<?= $activeSection !== 'leave' ? ' hidden' : '' ?>>
        <div class="card-head"><h3>Leave requests</h3></div>
        <div class="card-body timeoff-filter-toolbar">
            <div class="timeoff-status-tabs" role="navigation" aria-label="Leave request status">
                <?php foreach ($tabs as $value => $label): ?>
                    <a class="chip-btn<?= $value === $status ? ' on' : '' ?>" href="<?= h(page_url('time-off', ['status' => $value, 'type' => $type, 'q' => $search])) ?>"<?= $value === $status ? ' aria-current="page"' : '' ?>><?= h($label) ?> <span class="n"><?= $counts[$value] ?? 0 ?></span></a>
                <?php endforeach; ?>
            </div>
            <div class="timeoff-filter-row">
            <?php get_form('time-off'); ?>
            <input type="hidden" name="status" value="<?= h($status) ?>">
            <input class="input sm timeoff-search" type="search" name="q" value="<?= h($search) ?>" placeholder="Find an employee" aria-label="Find an employee">
            <select class="input sm timeoff-type" name="type" aria-label="Leave type">
                <?php foreach (['' => 'All leave types'] + options(LEAVE_TYPES) as $value => $label): ?>
                    <option value="<?= h($value) ?>"<?= $type === $value ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn sm">Filter</button></form>
            <?php link_to('time-off', 'Clear filters', ['status' => ''], 'btn ghost sm timeoff-clear'); ?>
            <span class="muted timeoff-match-count"><?= count($requests) ?> matches</span>
            </div>
        </div>
        <?php if ($requests): ?>
            <?php leave_table($state, $pageRows['rows'], true, false, false, false, true); ?>
            <?php pagination($pageRows, 'time-off', ['status' => $status, 'type' => $type, 'q' => $search], 'requests'); ?>
        <?php else: ?>
            <div class="empty"><strong>No matching requests</strong><?php link_to('time-off', 'Clear filters', ['status' => ''], 'btn sm'); ?></div>
        <?php endif; ?>
        </section>
        <section class="timeoff-tab-panel phone-cards" id="timeoff-panel-balances" role="tabpanel" aria-labelledby="timeoff-tab-balances" tabindex="0" data-timeoff-panel<?= $activeSection !== 'balances' ? ' hidden' : '' ?>>
            <?php leave_monitor_tab($state); ?>
        </section>
        <section class="timeoff-tab-panel" id="timeoff-panel-employee" role="tabpanel" aria-labelledby="timeoff-tab-employee" tabindex="0" data-timeoff-panel<?= $activeSection !== 'employee' ? ' hidden' : '' ?>>
            <?php
            $orderRequests = paginate($state['employeeRequests'], 'orderRequestPage', 10);
            $employeeRecords = array_column($state['employees'], null, 'id');
            card('Employee requests', 'employee-requests-card');
            web_table(['Employee', 'Request', 'Project name', 'Dates', 'Status'], array_map(function ($request) use ($employees, $employeeRecords) {
                $employee = $employeeRecords[$request['empId']] ?? null;
                return [
                    function () use ($employee, $employees, $request) {
                        if ($employee) employee_detail_trigger($employee);
                        else echo h($employees[$request['empId']] ?? 'Former employee');
                    },
                    employee_request_label($request['type']),
                    trim((string) $request['purpose']) !== '' ? $request['purpose'] : 'Not provided',
                    $request['start'] . ($request['end'] ? ' – ' . $request['end'] : ''),
                    function () use ($request) {
                        if ($request['type'] === 'coe') {
                            status_badge('submitted');
                            return;
                        }
                        status_badge($request['status']);
                        if ($request['decisionRole']) echo '<span class="sub">Reviewed by ' . h($request['decisionRole'] === 'hr_admin' ? 'HR administrator' : 'supervisor') . ($request['decidedBy'] ? ' · ' . h($request['decidedBy']) : '') . '</span>';
                    },
                ];
            }, $orderRequests['rows']));
            pagination($orderRequests, 'time-off', ['section' => 'employee'], 'requests', 'orderRequestPage');
            echo '</section>';
            ?>
        </section>
        <section class="timeoff-tab-panel" id="timeoff-panel-team" role="tabpanel" aria-labelledby="timeoff-tab-team" tabindex="0" data-timeoff-panel<?= $activeSection !== 'team' ? ' hidden' : '' ?>>
<section class="timeoff-insights">
    <div class="card-head">
        <div><h3>Team availability</h3><p>Approved leave and annual allowances</p></div>
    </div>
    <div class="timeoff-insights-grid">
        <?php foreach (['Out this week' => $out, 'Coming up' => $upcoming] as $heading => $list): ?>
            <section class="timeoff-insight-section">
                <div class="timeoff-insight-heading">
                    <h4><?= h($heading) ?></h4>
                    <span class="timeoff-insight-count"><?= count($list) ?></span>
                </div>
                <div class="web-people timeoff-team-list">
                    <?php if (!$list): ?><p class="muted">No approved leave.</p><?php endif; ?>
                    <?php foreach ($list as $request): $name = $employees[$request['empId']] ?? 'Former employee'; ?>
                        <a class="who" href="<?= h(page_url('pds', ['id' => $request['empId'], 'tab' => 'record'])) ?>">
                            <?= person_avatar($name) ?>
                            <span><strong><?= h($name) ?></strong><small><?= h($request['type'] . ' · ' . $request['start'] . ' – ' . $request['end']) ?></small></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
    <div class="timeoff-policy-summary">
        <div class="timeoff-policy-heading">
            <div><h4>Leave policy</h4><p>Days per person per year</p></div>
            <a class="link-btn" href="<?= h(page_url('preferences')) ?>">Edit</a>
        </div>
        <dl class="timeoff-policy-inline-list">
            <?php foreach ($state['settings']['allowances'] as $label => $days): if ($label === LEAVE_CTO) continue; // COC hours, per employee ?>
                <div><dt><?= h($label) ?></dt><dd><?= h($days) ?><span>days</span></dd></div>
            <?php endforeach; ?>
        </dl>
    </div>
</section>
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
                'Location' => 'location',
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
