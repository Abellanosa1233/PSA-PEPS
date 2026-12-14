<?php
declare(strict_types=1);

function leave_form(array $employees, bool $allowApproval = false, bool $openNow = false, string $buttonLabel = 'Request time off'): void
{
    if (!$employees) return;
    // $openNow: the page was reached through a "Request leave" button, so show the form straight away.
    ?>
    <button class="btn primary" type="button" data-open-leave-request aria-haspopup="dialog" aria-controls="leave-request-dialog"><?= $buttonLabel === 'Request time off' ? '' : icon('plus') . ' ' ?><?= h($buttonLabel) ?></button>
    <dialog class="modal wide leave-request-dialog" id="leave-request-dialog" aria-labelledby="leave-request-title"<?= $openNow ? ' data-auto-open' : '' ?>>
        <form method="post" class="leave-request-form">
            <?php hidden_inputs(['_action' => 'leave.create', '_token' => $_SESSION['web_csrf'], '_shared_form' => 'leave.create']); ?>
            <div class="modal-head">
                <div><h2 id="leave-request-title">Request time off</h2><p>Choose an employee, leave type, and dates.</p></div>
                <button class="sq" type="button" data-close-leave-request aria-label="Close"><?= icon('x', 14) ?></button>
            </div>
            <div class="modal-body">
                <div class="form-grid">
                    <?php
                    choice('empId', 'Employee', $employees);
                    choice('type', 'Leave type', options(LEAVE_TYPES));
                    field('start', 'First day', today(), 'date');
                    field('end', 'Last day', today(), 'date');
                    echo '<div class="full">';
                    field('reason', 'Reason', '', 'text', false);
                    echo '</div>';
                    if ($allowApproval) echo '<label class="full leave-approval"><input type="checkbox" name="approveNow" value="1"> Approve immediately</label>';
                    ?>
                </div>
            </div>
            <div class="modal-foot">
                <button class="btn" type="button" data-close-leave-request>Cancel</button>
                <button class="btn primary" type="submit">Submit request</button>
            </div>
        </form>
    </dialog>
    <script src="<?= h(versioned_asset('assets/js/leave-request-dialog.js')) ?>" defer></script>
    <?php
}

function leave_table(array $state, array $leaves, bool $canDecide = true, bool $compact = false, bool $employeeOnly = false, bool $showActions = true, bool $employeeDetails = false): void
{
    $names = employee_options($state['employees']);
    $employeeRecords = array_column($state['employees'], null, 'id');
    if ($employeeOnly) {
        web_table(['Type', 'Dates', 'Days', 'Reason', 'Status', 'Actions'], array_map(function ($l) use ($state, $canDecide) {
            return [
                $l['type'],
                function () use ($l) { echo h($l['start'] . ' - ' . $l['end']); },
                days_label($l['days']),
                $l['reason'] !== '' ? $l['reason'] : '—',
                function () use ($l) { return status_badge($l['status']); },
                function () use ($l, $state, $canDecide) {
                    if ($l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId'])) {
                        action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                        action_button('leave.decide', 'Decline', ['id' => $l['id'], 'status' => 'rejected']);
                    }
                    if ($l['status'] === 'pending' || ($l['status'] === 'approved' && $l['end'] >= $state['today'])) {
                        confirm_action('leave.cancel', 'Cancel', 'Cancel this leave request?', ['id' => $l['id']]);
                    }
                },
            ];
        }, $leaves));
        return;
    }
    if ($compact) {
        web_table(['Employee', 'Leave type', 'Dates', 'Actions'], array_map(function ($l) use ($names) {
            return [
                function () use ($names, $l) { return link_to('employees', $names[$l['empId']] ?? 'Former employee', ['id' => $l['empId']]); },
                $l['type'],
                function () use ($l) {
                    echo h($l['start'] . ' – ' . $l['end']) . '<span class="sub">' . h(days_label($l['days'])) . '</span>';
                },
                function () use ($l) {
                    if (!decision_allowed((int) $l['empId'])) { echo '<span class="muted">Your request</span>'; return; }
                    action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                    action_button('leave.decide', 'Decline', ['id' => $l['id'], 'status' => 'rejected']);
                },
            ];
        }, $leaves));
        return;
    }
    $canCancelLeave = function (array $l) use ($state) {
        return is_admin($state['user'])
            ? ($l['status'] === 'pending' || ($l['status'] === 'approved' && $l['end'] >= $state['today']))
            : ($l['status'] === 'pending' && $l['empId'] === $state['user']['employeeId']);
    };
    $hasActions = $showActions;
    // Time off (employee details shown): each request opens its details, where it is approved or declined (leave_review_dialogs).
    $review = $employeeDetails && !$showActions;
    $headers = ['Employee', 'Type', 'Dates', 'Days', 'Reason', 'Status'];
    if ($hasActions || $review) $headers[] = 'Actions';
    web_table($headers, array_map(function ($l) use ($names, $employeeRecords, $employeeDetails, $canDecide, $hasActions, $canCancelLeave, $review) {
        $employeeCell = $names[$l['empId']] ?? 'Former employee';
        $employee = $employeeRecords[$l['empId']] ?? null;
        if ($employeeDetails && $employee) {
            $employeeCell = function () use ($employee) { employee_detail_trigger($employee); };
        }
        $row = [
            $employeeCell, $l['type'], $l['start'] . ' – ' . $l['end'], days_label($l['days']), function () use ($l) { echo h(trim((string) $l['reason']) !== '' ? $l['reason'] : '—'); if (!empty($l['hasAttachment'])) echo '<span class="sub"><a href="' . h(page_url('leave-file', ['id' => $l['id']])) . '" target="_blank" rel="noopener">View document</a></span>'; }, function () use ($l) { return status_badge($l['status']); },
        ];
        if ($hasActions) {
            $row[] = function () use ($l, $canDecide, $canCancelLeave) {
                if ($l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId'])) {
                    action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                    action_button('leave.decide', 'Decline', ['id' => $l['id'], 'status' => 'rejected']);
                }
                if ($canCancelLeave($l)) {
                    confirm_action('leave.cancel', 'Cancel request', 'Remove this leave request?', ['id' => $l['id']]);
                }
            };
        } elseif ($review) {
            $row[] = function () use ($l, $canDecide) {
                $decide = $l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId']);
                echo '<button type="button" class="btn sm' . ($decide ? ' primary' : '') . '" data-leave-review="leave-review-' . (int) $l['id'] . '" aria-haspopup="dialog">' . ($decide ? 'Review' : 'View') . '</button>';
            };
        }
        return $row;
    }, $leaves));
    if ($review) leave_review_dialogs($state, $leaves, $canDecide, $canCancelLeave);
}

/* The details of each leave request on the Time off page, opened by clicking its row: everything about the
   request, with Approve / Decline while it waits (not one's own request; Secretary and Temporary access decide
   nothing: decision_allowed) and Cancel request where allowed. */
function leave_review_dialogs(array $state, array $leaves, bool $canDecide, callable $canCancelLeave): void
{
    $employees = array_column($state['employees'], null, 'id');
    $date = function (?string $d) { return $d ? date('M j, Y', strtotime($d)) : '—'; };
    foreach ($leaves as $l):
        $employee = $employees[$l['empId']] ?? null;
        $name = $employee ? employee_name($employee) : 'Former employee';
        $decide = $l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId']);
        $id = 'leave-review-' . (int) $l['id'];
        $dayLength = ['am' => 'Morning (half day)', 'pm' => 'Afternoon (half day)'][$l['dayLength'] ?? ''] ?? 'Whole day' . ((float) $l['days'] > 1 ? 's' : '');
        ?>
        <dialog class="modal sign-out-dialog wide leave-review-dialog" id="<?= h($id) ?>" aria-labelledby="<?= h($id) ?>-title">
            <div class="modal-head">
                <div><h2 id="<?= h($id) ?>-title">Leave request</h2><p><?= h($name) ?><?= $employee && ($employee['title'] ?? '') !== '' ? ' · ' . h($employee['title']) : '' ?></p></div>
                <form method="dialog"><button class="icon-btn" type="submit" aria-label="Close"><?= icon('x', 16) ?></button></form>
            </div>
            <div class="modal-body">
                <dl class="leave-review-facts">
                    <div><dt>Leave type</dt><dd><?= h($l['type']) ?></dd></div>
                    <div><dt>Status</dt><dd><?php status_badge($l['status']); ?></dd></div>
                    <div><dt>Dates</dt><dd><?= h($l['start'] === $l['end'] ? $date($l['start']) : $date($l['start']) . ' – ' . $date($l['end'])) ?></dd></div>
                    <div><dt>Days</dt><dd><?= h(days_label($l['days'])) ?> · <?= h($dayLength) ?></dd></div>
                    <div><dt>Filed on</dt><dd><?= h($date($l['createdAt'] ?? null)) ?></dd></div>
                    <?php if ($l['status'] !== 'pending' && !empty($l['decidedAt'])): ?><div><dt><?= $l['status'] === 'approved' ? 'Approved on' : 'Decided on' ?></dt><dd><?= h($date($l['decidedAt'])) ?></dd></div><?php endif; ?>
                    <div class="wide"><dt>Reason</dt><dd><?= h(trim((string) $l['reason']) !== '' ? $l['reason'] : '—') ?></dd></div>
                    <?php if (!empty($l['hasAttachment'])): ?><div class="wide"><dt>Supporting document</dt><dd><a href="<?= h(page_url('leave-file', ['id' => $l['id']])) ?>" target="_blank" rel="noopener">View document</a></dd></div><?php endif; ?>
                </dl>
                <?php if ($l['status'] === 'pending' && !$decide): ?>
                    <p class="muted"><?= decision_allowed((int) $l['empId']) ? 'You can’t decide on this request.' : 'This is your own request, so someone else decides on it.' ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-foot leave-review-actions">
                <?php if ($canCancelLeave($l)): ?>
                    <?php post_form('leave.cancel', ['id' => $l['id']], true); ?><button type="submit" class="btn" data-leave-cancel>Cancel request</button></form>
                <?php endif; ?>
                <span class="leave-review-spacer"></span>
                <?php if ($decide): ?>
                    <?php post_form('leave.decide', ['id' => $l['id'], 'status' => 'rejected'], true); ?><button type="submit" class="btn">Decline</button></form>
                    <?php post_form('leave.decide', ['id' => $l['id'], 'status' => 'approved'], true); ?><button type="submit" class="btn primary" autofocus>Approve</button></form>
                <?php else: ?>
                    <form method="dialog"><button type="submit" class="btn" autofocus>Close</button></form>
                <?php endif; ?>
            </div>
        </dialog>
    <?php endforeach; ?>
    <script>
        (function () {
            // Clicking anywhere on a request's row opens its details (not the employee's name: that shows the employee).
            document.querySelectorAll('[data-leave-review]').forEach(function (button) {
                var row = button.closest('tr');
                var dialog = document.getElementById(button.dataset.leaveReview);
                if (!row || !dialog) return;
                row.classList.add('is-clickable');
                var open = function () { dialog.showModal(); };
                button.addEventListener('click', function (event) { event.stopPropagation(); open(); });
                row.addEventListener('click', function (event) {
                    if (event.target.closest('a, button, input, select, textarea, summary, form')) return;
                    open();
                });
                dialog.addEventListener('close', function () { button.focus(); });
                dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
            });
            document.querySelectorAll('[data-leave-cancel]').forEach(function (button) {
                button.form.addEventListener('submit', function (event) {
                    if (!window.confirm('Remove this leave request?')) event.preventDefault();
                });
            });
        }());
    </script>
    <?php
}

function leave_balances(array $state, int $employeeId): void
{
    $year = substr($state['today'], 0, 4);
    $balances = [];
    foreach ($state['leaves'] as $leave) {
        if ($leave['empId'] !== $employeeId || strpos($leave['start'], $year) !== 0) continue;
        $type = $leave['type'];
        $status = $leave['status'];
        $balances[$type][$status] = ($balances[$type][$status] ?? 0) + $leave['days'];
    }
    $rows = [];
    foreach ($state['settings']['allowances'] as $type => $allowance) {
        $used = $balances[$type]['approved'] ?? 0;
        $pending = $balances[$type]['pending'] ?? 0;
        $rows[] = [$type, $allowance, $used, $pending, $allowance - $used - $pending];
    }
    web_table(['Type', 'Allowance', 'Used', 'Pending', 'Remaining'], $rows);
}

