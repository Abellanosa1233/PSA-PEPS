<?php
declare(strict_types=1);

/* For the printed leave form (CS Form No. 6, 6.B, or the CDO form): where the leave is spent, the illness, the study.
   Optional. assets/js/leave-request-dialog.js shows only the choices that go with the leave type. */
function leave_detail_fields(string $detail = '', string $text = ''): void
{
    echo '<div class="leave-detail-fields" data-leave-detail><label class="field"><span>Details for the leave form (optional)</span><select class="input" name="detail"><option value="">Not specified</option>';
    foreach (LEAVE_DETAILS as $key => [$label, $types, $ask]) echo '<option value="' . h($key) . '" data-for="' . h(implode('|', $types)) . '" data-text="' . h($ask) . '"' . ($key === $detail ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select></label>';
    field('detailText', 'Place or illness', $text, 'text', false, '', ['maxlength' => '100']);
    echo '</div>';
}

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
                    leave_detail_fields();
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

/* Decline on a leave request opens one box (leave_decline_dialog) where HR must say why: the employee sees the reason,
   and it prints on the leave form (7.B and 7.D). */
function leave_decline_button(array $l, string $name = '', string $class = 'btn primary'): void
{
    $GLOBALS['leaveDeclineUsed'] = true;
    echo '<button type="button" class="' . h($class) . '" data-leave-decline="' . (int) $l['id'] . '" data-leave-what="' . h(trim($name . ' · ' . $l['type'] . ' · ' . self_date_range($l['start'], $l['end']), ' ·')) . '" aria-haspopup="dialog">Decline</button>';
}

/* Cancel request: opens leave_cancel_dialog(), which asks why. The request stays in the records as Cancelled. */
function leave_cancel_button(array $l, string $name = '', string $class = 'btn', string $label = 'Cancel request'): void
{
    $GLOBALS['leaveCancelUsed'] = true;
    echo '<button type="button" class="' . h($class) . '" data-leave-cancel-open="' . (int) $l['id'] . '" data-leave-what="' . h(trim($name . ' · ' . $l['type'] . ' · ' . self_date_range($l['start'], $l['end']), ' ·')) . '"'
        . ' data-leave-approved="' . ($l['status'] === 'approved' ? '1' : '') . '" aria-haspopup="dialog">' . h($label) . '</button>';
}

function leave_cancel_dialog(): void
{
    if (empty($GLOBALS['leaveCancelUsed']) || !empty($GLOBALS['leaveCancelShown'])) return;
    $GLOBALS['leaveCancelShown'] = true;
    ?>
    <dialog class="modal sign-out-dialog leave-decline-dialog" id="leave-cancel-dialog" aria-labelledby="leave-cancel-title">
        <?php post_form('leave.cancel', ['id' => '']); ?>
            <div class="modal-head"><div><h2 id="leave-cancel-title">Cancel leave request</h2><p data-leave-cancel-what></p></div></div>
            <div class="modal-body">
                <div class="field">
                    <label for="leave-cancel-note">Reason for cancelling *</label>
                    <textarea class="input" id="leave-cancel-note" name="note" rows="4" maxlength="255" required></textarea>
                    <small class="hint" data-leave-cancel-hint>The request stays in the records as Cancelled, with this reason. Its days are no longer held.</small>
                </div>
            </div>
            <div class="modal-foot"><button class="btn" type="button" data-leave-cancel-close>Keep request</button><button class="btn danger" type="submit">Cancel request</button></div>
        </form>
    </dialog>
    <script>
        (function () {
            var dialog = document.getElementById('leave-cancel-dialog');
            var form = dialog.querySelector('form');
            var hint = dialog.querySelector('[data-leave-cancel-hint]');
            var plain = hint.textContent;
            document.addEventListener('click', function (event) {
                var button = event.target.closest('[data-leave-cancel-open]');
                if (!button) return;
                event.stopPropagation();
                form.elements.id.value = button.dataset.leaveCancelOpen;
                form.elements.note.value = '';
                dialog.querySelector('[data-leave-cancel-what]').textContent = button.dataset.leaveWhat || '';
                hint.textContent = button.dataset.leaveApproved ? plain + ' This leave was already approved: the days go back to the balance.' : plain;
                dialog.showModal();
                form.elements.note.focus();
            }, true);
            dialog.querySelector('[data-leave-cancel-close]').addEventListener('click', function () { dialog.close(); });
        }());
    </script>
    <?php
}

/* For a leave list that a live search replaces (assets/js/live-search.js): the Decline and Cancel boxes go before
   the list, so they stay on the page and work for every request the search brings in. */
function leave_live_dialogs(): void
{
    $GLOBALS['leaveDeclineUsed'] = $GLOBALS['leaveCancelUsed'] = true;
    leave_decline_dialog();
    leave_cancel_dialog();
    ?>
    <script>
        // Clicking anywhere on a request's row opens its details (not the employee's name: that shows the employee).
        document.addEventListener('click', function (event) {
            if (event.target.matches('.leave-review-dialog')) { event.target.close(); return; }
            var row = event.target.closest('tr');
            var button = row && row.querySelector('[data-leave-review]');
            var control = event.target.closest('a, button, input, select, textarea, summary, form');
            if (!button || (control && control !== button)) return;
            var dialog = document.getElementById(button.dataset.leaveReview);
            dialog.showModal();
            dialog.addEventListener('close', function () { button.focus(); }, { once: true });
        });
    </script>
    <?php
}

function leave_decline_dialog(): void
{
    if (empty($GLOBALS['leaveDeclineUsed']) || !empty($GLOBALS['leaveDeclineShown'])) return;
    $GLOBALS['leaveDeclineShown'] = true;
    ?>
    <dialog class="modal sign-out-dialog leave-decline-dialog" id="leave-decline-dialog" aria-labelledby="leave-decline-title">
        <?php post_form('leave.decide', ['id' => '', 'status' => 'rejected']); ?>
            <div class="modal-head"><div><h2 id="leave-decline-title">Decline leave request</h2><p data-leave-decline-what></p></div></div>
            <div class="modal-body">
                <div class="field">
                    <label for="leave-decline-note">Reason for declining *</label>
                    <textarea class="input" id="leave-decline-note" name="note" rows="4" maxlength="255" required></textarea>
                    <small class="hint">The employee sees this reason. It is also printed on the leave form under 7.B and 7.D.</small>
                </div>
            </div>
            <div class="modal-foot"><button class="btn" type="button" data-leave-decline-cancel>Cancel</button><button class="btn primary" type="submit">Decline request</button></div>
        </form>
    </dialog>
    <script>
        (function () {
            var dialog = document.getElementById('leave-decline-dialog');
            var form = dialog.querySelector('form');
            document.addEventListener('click', function (event) {
                var button = event.target.closest('[data-leave-decline]');
                if (!button) return;
                event.stopPropagation();
                form.elements.id.value = button.dataset.leaveDecline;
                form.elements.note.value = '';
                dialog.querySelector('[data-leave-decline-what]').textContent = button.dataset.leaveWhat || '';
                dialog.showModal();
                form.elements.note.focus();
            }, true);
            dialog.querySelector('[data-leave-decline-cancel]').addEventListener('click', function () { dialog.close(); });
        }());
    </script>
    <?php
}

function leave_table(array $state, array $leaves, bool $canDecide = true, bool $compact = false, bool $employeeOnly = false, bool $showActions = true, bool $employeeDetails = false): void
{
    $names = employee_options($state['employees']);
    $employeeRecords = array_column($state['employees'], null, 'id');
    if ($employeeOnly) {
        web_table(['Type', 'Dates', 'Days', 'Reason', 'Filed by', 'Status', 'Actions'], array_map(function ($l) use ($state, $canDecide) {
            return [
                $l['type'],
                function () use ($l) { echo h($l['start'] . ' - ' . $l['end']); },
                days_label($l['days']),
                $l['reason'] !== '' ? $l['reason'] : '—',
                function () use ($l) { echo request_actor_cell($l['filedBy'] ?? 'Not recorded'); },
                function () use ($l) { return status_badge($l['status']); },
                function () use ($l, $state, $canDecide) {
                    if ($l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId'])) {
                        action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                        leave_decline_button($l);
                    }
                    if ($l['status'] === 'pending' || ($l['status'] === 'approved' && $l['end'] >= $state['today'])) {
                        leave_cancel_button($l, '', 'btn', 'Cancel');
                    }
                },
            ];
        }, $leaves));
        leave_decline_dialog();
        leave_cancel_dialog();
        return;
    }
    if ($compact) {
        web_table(['Employee', 'Leave type', 'Dates', 'Actions'], array_map(function ($l) use ($names) {
            return [
                function () use ($names, $l) { return link_to('pds', $names[$l['empId']] ?? 'Former employee', ['id' => $l['empId'], 'tab' => 'record']); },
                $l['type'],
                function () use ($l) {
                    echo h($l['start'] . ' – ' . $l['end']) . '<span class="sub">' . h(days_label($l['days'])) . '</span>';
                },
                function () use ($l, $names) {
                    if (!decision_allowed((int) $l['empId'])) { echo '<span class="muted">Your request</span>'; return; }
                    action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                    leave_decline_button($l, $names[$l['empId']] ?? '');
                },
            ];
        }, $leaves));
        leave_decline_dialog();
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
    $headers = ['Employee', 'Type', 'Dates', 'Days', 'Reason', 'Filed by', 'Status'];
    if ($hasActions || $review) $headers[] = 'Actions';
    web_table($headers, array_map(function ($l) use ($names, $employeeRecords, $employeeDetails, $canDecide, $hasActions, $canCancelLeave, $review) {
        $employeeCell = $names[$l['empId']] ?? 'Former employee';
        $employee = $employeeRecords[$l['empId']] ?? null;
        if ($employeeDetails && $employee) {
            $employeeCell = function () use ($employee) { employee_detail_trigger($employee); };
        }
        $row = [
            $employeeCell, $l['type'], self_date_range($l['start'], $l['end']), days_label($l['days']), function () use ($l) { echo h(trim((string) $l['reason']) !== '' ? $l['reason'] : '—'); if (!empty($l['hasAttachment'])) echo '<span class="sub"><a href="' . h(page_url('leave-file', ['id' => $l['id']])) . '" target="_blank" rel="noopener">View document</a></span>'; }, function () use ($l) { echo request_actor_cell($l['filedBy'] ?? 'Not recorded'); }, function () use ($l) { return status_badge($l['status']); },
        ];
        if ($hasActions) {
            $row[] = function () use ($l, $canDecide, $canCancelLeave, $names) {
                if ($l['status'] === 'pending' && $canDecide && decision_allowed((int) $l['empId'])) {
                    action_button('leave.decide', 'Approve', ['id' => $l['id'], 'status' => 'approved']);
                    leave_decline_button($l, $names[$l['empId']] ?? '');
                }
                if ($canCancelLeave($l)) leave_cancel_button($l, $names[$l['empId']] ?? '');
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
    leave_decline_dialog();
    leave_cancel_dialog();
}

/* The details of each leave request on the Time off page, opened by clicking its row: everything about the
   request, with Approve / Decline while it waits (not one's own request; Secretary and Temporary access decide
   nothing: decision_allowed) and Cancel request where allowed. leave_live_dialogs() opens them. */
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
                    <div><dt>Filed by</dt><dd><?= h($l['filedBy'] ?? 'Not recorded') ?></dd></div>
                    <?php if ($l['status'] !== 'pending'): ?><div><dt><?= ['approved' => 'Approved by', 'cancelled' => 'Cancelled by', 'rejected' => 'Declined by'][$l['status']] ?? 'Decided by' ?></dt><dd><?= h(($l['decidedBy'] ?? '') !== '' ? $l['decidedBy'] : 'Not recorded') ?></dd></div><?php endif; ?>
                    <?php if ($l['status'] !== 'pending' && !empty($l['decidedAt'])): ?><div><dt><?= ['approved' => 'Approved on', 'cancelled' => 'Cancelled on', 'rejected' => 'Declined on'][$l['status']] ?? 'Decided on' ?></dt><dd><?= h($date($l['decidedAt'])) ?></dd></div><?php endif; ?>
                    <div class="wide"><dt>Reason</dt><dd><?= h(trim((string) $l['reason']) !== '' ? $l['reason'] : '—') ?></dd></div>
                    <?php if (in_array($l['status'], ['rejected', 'cancelled'], true) && ($l['decisionNote'] ?? '') !== ''): ?><div class="wide"><dt><?= $l['status'] === 'cancelled' ? 'Reason for cancelling' : 'Reason for declining' ?></dt><dd><?= h($l['decisionNote']) ?></dd></div><?php endif; ?>
                    <?php if (!empty($l['hasAttachment'])): ?><div class="wide"><dt>Supporting document</dt><dd><a href="<?= h(page_url('leave-file', ['id' => $l['id']])) ?>" target="_blank" rel="noopener">View document</a></dd></div><?php endif; ?>
                </dl>
                <?php if ($l['status'] === 'pending' && !$decide): ?>
                    <p class="muted"><?= decision_allowed((int) $l['empId']) ? 'You can’t decide on this request.' : 'This is your own request, so someone else decides on it.' ?></p>
                <?php endif; ?>
            </div>
            <div class="modal-foot leave-review-actions">
                <?php if ($canCancelLeave($l)): ?>
                    <?php leave_cancel_button($l, $name); ?>
                <?php endif; ?>
                <a class="btn" href="<?= h(page_url('leave-form', ['id' => $l['id']])) ?>" target="_blank" rel="noopener"><?= $l['type'] === LEAVE_CDO ? 'CDO form' : 'Leave form' ?></a>
                <span class="leave-review-spacer"></span>
                <?php if ($decide): ?>
                    <?php leave_decline_button($l, $name, 'btn'); ?>
                    <?php post_form('leave.decide', ['id' => $l['id'], 'status' => 'approved'], true); ?><button type="submit" class="btn primary" autofocus>Approve</button></form>
                <?php else: ?>
                    <form method="dialog"><button type="submit" class="btn" autofocus>Close</button></form>
                <?php endif; ?>
            </div>
        </dialog>
    <?php endforeach;
}

/* One person's leave per leave type (leave_balance_for): the allowance or credits, the approved days (used), the days
   still waiting for a decision (pending, not deducted) and what is left. 'level' is 'out' (nothing left), 'low' or ''.
   Yearly allowances are for $year (a request counts in the year it starts, as when it is filed); vacation and sick
   leave credits and COC hours are as of today. */
function leave_year_balances(array $state, int $employeeId, string $year): array
{
    static $cache = []; // the Time off summary and the Leave balances tab ask for the same people
    $key = $employeeId . '|' . $year . '|' . $state['today'] . '|' . count($state['leaves']);
    if (isset($cache[$key])) return $cache[$key];
    $balances = [];
    foreach (LEAVE_TYPES as $type) $balances[$type] = leave_balance_for($state['settings'], $state['leaves'], $employeeId, $type, $year, $state['today']);
    return $cache[$key] = $balances;
}

/* The leave types in the groups of the office's leave monitoring workbook: [key => [label, hint, [types]]]. Any type
   not named here (Leave without pay) is under "Other". */
function leave_type_categories(): array
{
    $categories = [
        'monetized' => ['Monetized', 'Vacation and sick leave credits', ['Vacation leave', 'Sick leave']],
        'non' => ['Non-monetized', 'Forced, special privilege, CDO, wellness', ['Mandatory/forced leave', 'Special privilege leave', LEAVE_CDO, 'Wellness leave']],
        'onetime' => ['One-time', 'Maternity, paternity, solo parent and more', ['Maternity leave', 'Paternity leave', 'Solo parent leave', 'Study leave', '10-day VAWC leave',
            'Rehabilitation privilege', 'Special leave benefits for women', 'Special emergency (calamity) leave', 'Adoption leave']],
        'coc' => ['COC', 'Compensatory time off, in hours', [LEAVE_CTO]],
    ];
    $named = array_merge(...array_values(array_column($categories, 2)));
    $rest = array_values(array_diff(LEAVE_TYPES, $named));
    if ($rest) $categories['other'] = ['Other', implode(', ', $rest), $rest];
    return $categories;
}

/* "94.34 of 95.34", "5 of 6", "24 of 32 hrs": what's left of a balance. */
function leave_left_text(array $b): string
{
    return leave_credit_number($b['left']) . ' of ' . leave_credit_number($b['allowance']) . ($b['unit'] === 'hours' ? ' hrs' : '');
}

/* Under a balance: what it is made of, when it isn't a plain yearly allowance. */
function leave_balance_note(array $b): string
{
    if ($b['kind'] === 'earned') return 'Earned to date (as of ' . date('M j, Y', strtotime($b['asOf'])) . ' + 1.25 a month)';
    if ($b['kind'] === 'coc') return 'COC hours' . ($b['expired'] > 0 ? ' · ' . leave_amount($b['expired'], 'hours') . ' expired' : '');
    return '';
}

/* 4, 4.5 or ½: a number of days without the word. */
function leave_number($days): string
{
    return trim(str_replace(['days', 'day'], '', days_label($days)));
}

function leave_balances(array $state, int $employeeId): void
{
    $rows = [];
    foreach (leave_year_balances($state, $employeeId, substr($state['today'], 0, 4)) as $type => $b) {
        if ($b['kind'] === 'coc' && $b['allowance'] <= 0 && $b['used'] <= 0) continue; // no COC on record
        $note = leave_balance_note($b);
        $rows[] = [function () use ($type, $note) { echo h($type) . ($note !== '' ? '<span class="sub">' . h($note) . '</span>' : ''); },
            leave_amount($b['allowance'], $b['unit']), leave_amount($b['used'], $b['unit']), leave_amount($b['pending'], $b['unit']), leave_amount($b['left'], $b['unit'])];
    }
    web_table(['Type', 'Allowance or credits', 'Used', 'Pending', 'Remaining'], $rows);
}

/* Time off → Leave balances: what the address bar asks for, and the active employees that match, each with their
   balances for the year. Used by the tab and by its CSV export. */
function leave_monitor(array $state): array
{
    $years = [substr($state['today'], 0, 4) => true];
    foreach ($state['leaves'] as $l) $years[substr($l['start'], 0, 4)] = true;
    $years = array_map('strval', array_keys($years));
    rsort($years);
    $text = function (string $key): string { return is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : ''; };
    $filters = ['balYear' => in_array($text('balYear'), $years, true) ? $text('balYear') : substr($state['today'], 0, 4), 'balName' => $text('balName'),
        'balType' => in_array($text('balType'), EMPLOYEE_TYPES, true) ? $text('balType') : '', 'balShow' => in_array($text('balShow'), ['low', 'out', 'pending'], true) ? $text('balShow') : ''];
    // Which group of leave types the table shows; "Running low" and the others count only those types.
    $categories = leave_type_categories();
    $filters['balCat'] = isset($categories[$text('balCat')]) ? $text('balCat') : 'monetized';
    $shown = array_flip($categories[$filters['balCat']][2]);
    $counts = ['' => 0, 'low' => 0, 'out' => 0, 'pending' => 0];
    $rows = [];
    foreach ($state['employees'] as $e) {
        if ($e['status'] !== 'Active' || ($filters['balType'] !== '' && $e['type'] !== $filters['balType'])
            || ($filters['balName'] !== '' && mb_stripos(employee_name($e), $filters['balName']) === false)) continue;
        $balances = leave_year_balances($state, $e['id'], $filters['balYear']);
        $inGroup = array_intersect_key($balances, $shown);
        $levels = array_column($inGroup, 'level');
        $is = ['' => true, 'low' => in_array('low', $levels, true), 'out' => in_array('out', $levels, true), 'pending' => array_sum(array_column($inGroup, 'pending')) > 0];
        foreach ($is as $key => $yes) if ($yes) $counts[$key]++;
        if ($is[$filters['balShow']]) $rows[] = ['employee' => $e, 'balances' => $balances];
    }
    return ['filters' => $filters, 'years' => $years, 'counts' => $counts, 'rows' => $rows];
}

/* The Leave balances tab: every active employee's days left per leave type. Click a row for the full picture. */
function leave_monitor_tab(array $state): void
{
    $monitor = leave_monitor($state);
    $filters = $monitor['filters'];
    $query = ['section' => 'balances'] + $filters;
    $page = paginate($monitor['rows'], 'balPage', 15);
    ?>
    <div class="card-head">
        <div><h3>Leave balances</h3><p>What each active employee has left in <?= h($filters['balYear']) ?>. Vacation and sick leave are earned credits, CTO is COC hours; pending requests aren’t deducted until approved. Click a row for the full picture.</p></div>
        <div class="leave-workbook-actions">
            <a class="btn sm" id="leave-balance-export" href="<?= h(page_url('time-off', $query + ['export' => 'xlsx'])) ?>" title="The leave monitoring workbook for <?= h($filters['balYear']) ?>: monetized and non-monetized leave, COC and the leave logs"><?= icon('download') ?> Export Excel</a>
            <?php if (has_full_hr_access(current_user() ?? [])): ?>
            <details class="employee-import">
                <summary class="btn sm"><?= icon('file') ?> Import Excel</summary>
                <div class="employee-import-panel">
                    <strong>Import the leave monitoring workbook</strong>
                    <p>The workbook from Export Excel, or the office’s own. Change it in Excel (add leave on the log sheets, COC batches, earned credits), then bring it back here. You’ll check who each name matches before anything is saved; leave already on record isn’t added twice.</p>
                    <?php post_form('leave.import.preview', [], false, 'multipart/form-data'); ?>
                    <div class="field"><label for="leaveWorkbook">Workbook (.xlsx)</label><input class="input" id="leaveWorkbook" name="workbook" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div>
                    <?php end_form('Read workbook'); ?>
                    <small>You’ll check the matches here, under the buttons, before importing.</small>
                </div>
            </details>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($_SESSION['leave_import']) && has_full_hr_access(current_user() ?? [])): // a workbook waiting to be checked ?>
    <div class="card-body leave-import-check" id="leave-import-check">
        <?php leave_import_review($state); ?>
    </div>
    <?php endif; ?>
    <?php $categories = leave_type_categories(); $types = $categories[$filters['balCat']][2]; ?>
    <div class="card-body timeoff-filter-toolbar leave-balance-toolbar">
        <nav class="leave-cat-tabs" aria-label="Leave type group">
            <?php foreach ($categories as $key => [$label, $hint]): ?>
                <a class="leave-cat-tab<?= $key === $filters['balCat'] ? ' on' : '' ?>" href="<?= h(page_url('time-off', ['balCat' => $key, 'balPage' => null] + $query)) ?>"<?= $key === $filters['balCat'] ? ' aria-current="page"' : '' ?>>
                    <strong><?= h($label) ?></strong><small><?= h($hint) ?></small>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="timeoff-filter-row">
            <div class="timeoff-status-tabs" role="navigation" aria-label="Which balances to show">
                <?php foreach (['' => 'Everyone', 'low' => 'Running low', 'out' => 'Used up', 'pending' => 'Pending'] as $value => $label): ?>
                    <a class="chip-btn<?= $value === $filters['balShow'] ? ' on' : '' ?>" href="<?= h(page_url('time-off', ['balShow' => $value, 'balPage' => null] + $query)) ?>"<?= $value === $filters['balShow'] ? ' aria-current="page"' : '' ?>><?= h($label) ?> <span class="n"><?= $monitor['counts'][$value] ?></span></a>
                <?php endforeach; ?>
            </div>
            <form method="get" action="<?= h(page_url('time-off')) ?>" class="web-fields" data-live-search=".leave-cat-tabs, .leave-balance-toolbar .timeoff-status-tabs, #leave-balance-results" data-live-links="#leave-balance-export">
            <input type="hidden" name="section" value="balances">
            <input type="hidden" name="balShow" value="<?= h($filters['balShow']) ?>">
            <input type="hidden" name="balCat" value="<?= h($filters['balCat']) ?>">
            <input class="input sm timeoff-search" type="search" name="balName" value="<?= h($filters['balName']) ?>" placeholder="Find an employee" aria-label="Find an employee">
            <select class="input sm timeoff-type" name="balType" aria-label="Employment type">
                <?php foreach (['' => 'All employment types'] + options(EMPLOYEE_TYPES) as $value => $label): ?><option value="<?= h($value) ?>"<?= $filters['balType'] === (string) $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
            </select>
            <select class="input sm timeoff-year" name="balYear" aria-label="Year">
                <?php foreach ($monitor['years'] as $year): ?><option<?= $filters['balYear'] === $year ? ' selected' : '' ?>><?= h($year) ?></option><?php endforeach; ?>
            </select>
            <noscript><button class="btn sm">Filter</button></noscript></form>
            <a class="btn ghost sm timeoff-clear" data-live-clear href="<?= h(page_url('time-off', ['section' => 'balances', 'balCat' => $filters['balCat']])) ?>">Clear</a>
        </div>
    </div>
    <script>
        // Clicking a person's row opens their leave for the year; also after a live search replaced the rows.
        document.addEventListener('click', function (event) {
            if (event.target.matches('.leave-balance-dialog')) { event.target.close(); return; }
            var row = event.target.closest('tr');
            var button = row && row.querySelector('[data-leave-balance]');
            if (!button) return;
            var dialog = document.getElementById(button.dataset.leaveBalance);
            dialog.showModal();
            dialog.addEventListener('close', function () { button.focus(); }, { once: true });
        });
    </script>
    <div id="leave-balance-results">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>No employees match</strong><?php link_to('time-off', 'Clear filters', ['section' => 'balances', 'balCat' => $filters['balCat']], 'btn sm'); ?></div></div>
        <?php return; endif; ?>
    <div class="table-wrap leave-monitor-wrap"><table class="data leave-monitor leave-monitor-<?= h($filters['balCat']) ?>">
        <?php
        // Groups with one or two types (monetized, COC) show the full breakdown, like the workbook: earned, used, pending, balance.
        $detailed = count($types) <= 2;
        $parts = function (string $type) { return $type === LEAVE_CTO ? ['Earned', 'Used', 'Expired', 'Left'] : ['Earned', 'Used', 'Pending', 'Balance']; };
        ?>
        <?php if ($detailed): ?>
        <thead><tr><th scope="col" rowspan="2">Employee</th><?php foreach ($types as $type): ?><th scope="colgroup" colspan="4" class="leave-monitor-group"><?= h($type === LEAVE_CTO ? 'Compensatory time off (CTO), hours' : $type) ?></th><?php endforeach; ?></tr>
        <tr><?php foreach ($types as $type): foreach ($parts($type) as $i => $part): ?><th scope="col" class="num<?= $i === 0 ? ' leave-monitor-start' : '' ?>"><?= h($part) ?></th><?php endforeach; endforeach; ?></tr></thead>
        <?php else: ?>
        <thead><tr><th scope="col">Employee</th><?php foreach ($types as $type): ?><th scope="col" class="num"><?= h($type === LEAVE_CTO ? 'CTO (hours)' : $type) ?></th><?php endforeach; ?></tr></thead>
        <?php endif; ?>
        <tbody>
        <?php foreach ($page['rows'] as $row): $e = $row['employee']; $dialog = 'leave-balance-' . $e['id']; ?>
            <tr class="is-clickable">
                <td data-label="Employee"><div class="leave-monitor-person"><?= person_avatar(employee_name($e), 'sm') ?><span><button type="button" class="leave-row-open" data-leave-balance="<?= h($dialog) ?>" aria-haspopup="dialog"><?= h(employee_name($e)) ?></button><span class="sub"><?= h($e['type']) ?></span></span></div></td>
                <?php foreach ($types as $type): $b = $row['balances'][$type]; $share = $b['allowance'] > 0 ? max(0, min(100, round($b['left'] / $b['allowance'] * 100))) : 0; ?>
                    <?php if ($detailed): $p = $parts($type); ?>
                        <td class="num leave-monitor-start" data-label="<?= h($type . ' · ' . $p[0]) ?>"><?= h(leave_credit_number($b['allowance'])) ?></td>
                        <td class="num" data-label="<?= h($p[1]) ?>"><?= h(leave_credit_number($b['used'])) ?></td>
                        <td class="num" data-label="<?= h($p[2]) ?>"><?= h(leave_credit_number($type === LEAVE_CTO ? $b['expired'] : $b['pending'])) ?></td>
                    <?php endif; ?>
                    <td class="num" data-label="<?= h($detailed ? $type . ' · ' . $parts($type)[3] : $type) ?>">
                        <span class="leave-left<?= $b['level'] !== '' ? ' is-' . $b['level'] : '' ?>"<?= $b['kind'] !== 'year' ? ' title="' . h(leave_balance_note($b)) . '"' : '' ?>><strong><?= h(leave_credit_number($b['left'])) ?></strong><?php if (!$detailed): ?> <span class="of">of <?= h(leave_credit_number($b['allowance'])) ?></span><?php endif; ?></span>
                        <?php if ($b['allowance'] > 0): ?><span class="leave-meter<?= $b['level'] !== '' ? ' is-' . $b['level'] : '' ?>" aria-hidden="true"><span style="width: <?= $share ?>%"></span></span><?php endif; ?>
                        <?php
                        $notes = [];
                        if ($b['over'] > 0) $notes[] = leave_credit_number($b['over']) . ' over';
                        elseif ($b['level'] !== '') $notes[] = $b['level'] === 'out' ? 'Used up' : 'Low';
                        if (!$detailed && $b['pending'] > 0) $notes[] = leave_credit_number($b['pending']) . ' pending';
                        if (!$detailed && $b['kind'] === 'earned') $notes[] = 'Credits';
                        if (!empty($b['adjust'])) $notes[] = 'Adjusted';
                        if (!$detailed && $b['expired'] > 0) $notes[] = leave_credit_number($b['expired']) . ' expired';
                        if ($notes) echo '<span class="sub">' . h(implode(' · ', $notes)) . '</span>';
                        ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
    pagination($page, 'time-off', $query, 'employees', 'balPage');
    foreach ($page['rows'] as $row) leave_balance_dialog($state, $row, $filters['balYear']);
    ?>
    </div>
    <script>
        (function () {
            var reopen = new URLSearchParams(location.search).get('leaveOpen'); // after HR changed their credits
            var dialog = reopen && document.getElementById('leave-balance-' + reopen);
            if (dialog) dialog.showModal();
        }());
    </script>
    <?php
}

/* One employee's leave for the year: the balances, and every request behind them with its printable form. */
function leave_balance_dialog(array $state, array $row, string $year): void
{
    $e = $row['employee'];
    $id = 'leave-balance-' . $e['id'];
    $requests = array_values(array_filter($state['leaves'], function ($l) use ($e, $year) { return $l['empId'] === $e['id'] && substr($l['start'], 0, 4) === $year; }));
    ?>
    <dialog class="modal sign-out-dialog wide leave-balance-dialog" id="<?= h($id) ?>" aria-labelledby="<?= h($id) ?>-title">
        <div class="modal-head">
            <div><h2 id="<?= h($id) ?>-title"><?= h(employee_name($e)) ?></h2><p>Leave in <?= h($year) ?> · <?= h($e['type']) ?></p></div>
            <form method="dialog"><button class="icon-btn" type="submit" aria-label="Close"><?= icon('x', 16) ?></button></form>
        </div>
        <div class="modal-body">
            <?php $own = (int) ($state['user']['selfEmployeeId'] ?? 0) === (int) $e['id'] && staff_level($state['user']) !== 'super'; ?>
            <?php if (!$own): ?><p class="muted leave-adjust-intro">Not right? Use <strong>Adjust</strong> to set the days this person is allowed in <?= h($year) ?>, or add days they already used that aren’t filed here. Vacation and sick leave with credits, and CTO, are changed further down.</p><?php endif; ?>
            <?php web_table(['Leave type', 'Allowance or credits', 'Used', 'Pending', 'Left', ''], array_map(function ($type, $b) use ($e, $year, $own) {
                $note = leave_balance_note($b);
                return [function () use ($type, $note, $b) { echo h($type) . ($note !== '' ? '<span class="sub">' . h($note) . '</span>' : '') . leave_adjust_note($b); },
                    leave_amount($b['allowance'], $b['unit']), leave_amount($b['used'], $b['unit']), leave_amount($b['pending'], $b['unit']),
                    leave_amount($b['left'], $b['unit']) . ($b['over'] > 0 ? ' (' . leave_credit_number($b['over']) . ' over)' : ''),
                    function () use ($e, $type, $b, $year, $own) { if (!$own && $b['kind'] === 'year') leave_adjust_form($e, $type, $b, $year); }];
            }, array_keys($row['balances']), $row['balances'])); ?>
            <?php leave_credits_section($state, $e, $row['balances'][LEAVE_CTO]); ?>
            <h3>Requests in <?= h($year) ?></h3>
            <?php if (!$requests): ?><p class="muted">No leave requests this year.</p>
            <?php else: web_table(['Type', 'Dates', 'Days', 'Status', 'Form'], array_map(function ($l) {
                return [$l['type'], self_date_range($l['start'], $l['end']), leave_number($l['days']), function () use ($l) { status_badge($l['status']); },
                    function () use ($l) { echo '<a href="' . h(page_url('leave-form', ['id' => $l['id']])) . '" target="_blank" rel="noopener">' . ($l['type'] === LEAVE_CDO ? 'CDO form' : 'Leave form') . '</a>'; }];
            }, $requests)); endif; ?>
        </div>
        <div class="modal-foot">
            <?php link_to('pds', 'Employee record', ['id' => $e['id'], 'tab' => 'record'], 'btn'); ?>
            <form method="dialog"><button type="submit" class="btn primary" autofocus>Close</button></form>
        </div>
    </dialog>
    <?php
}

/* Under a leave type in the leave dialog: HR's correction to it, if any. */
function leave_adjust_note(array $b): string
{
    $a = $b['adjust'] ?? null;
    if (!$a) return '';
    $parts = [];
    if ($a['allowance'] !== null) $parts[] = leave_credit_number($a['allowance']) . ' allowed (office: ' . leave_credit_number($b['officeAllowance']) . ')';
    if ($a['used'] > 0) $parts[] = leave_amount($a['used']) . ' used, not filed here';
    if ($a['note'] !== '') $parts[] = $a['note'];
    return '<span class="sub leave-adjusted">Adjusted' . ($parts ? ': ' . h(implode(' · ', $parts)) : '') . ($a['updatedBy'] !== '' ? ' · by ' . h($a['updatedBy']) : '') . '</span>';
}

/* HR's form to correct one yearly balance: days allowed (blank: the office's) and days already used that aren't filed here. */
function leave_adjust_form(array $e, string $type, array $b, string $year): void
{
    $a = $b['adjust'] ?? null;
    $id = 'leave-adjust-' . $e['id'] . '-' . substr(md5($type), 0, 8);
    echo '<details class="form-disclosure leave-adjust" data-form-dialog="form"><summary class="btn sm">' . icon('edit', 14) . ' Adjust</summary>';
    post_form('leave.balance.adjust', ['empId' => $e['id'], 'type' => $type, 'year' => $year]);
    echo '<p class="leave-adjust-title"><strong>' . h($type) . '</strong> · ' . h(employee_name($e)) . ' · ' . h($year) . '</p>';
    $input = function (string $name, string $label, $value, string $placeholder, string $hint) use ($id) {
        echo '<div class="field"><label for="' . h($id . '-' . $name) . '">' . h($label) . '</label><input class="input" id="' . h($id . '-' . $name) . '" name="' . h($name) . '" type="number" min="0" max="365" step="0.5" value="' . h($value) . '" placeholder="' . h($placeholder) . '"><small class="hint">' . h($hint) . '</small></div>';
    };
    $input('allowance', 'Days allowed in ' . $year, $a && $a['allowance'] !== null ? leave_credit_number($a['allowance']) : '', leave_credit_number($b['officeAllowance']),
        'Leave blank to use the office allowance (' . leave_amount($b['officeAllowance']) . '). Enter 0 if this leave doesn’t apply to them.');
    $input('used', 'Days already used, not filed here', $a && $a['used'] > 0 ? leave_credit_number($a['used']) : '', '0',
        'Leave taken in ' . $year . ' before the system, or on paper. Requests filed here are already counted.');
    echo '<div class="field"><label for="' . h($id) . '-note">Note</label><input class="input" id="' . h($id) . '-note" name="note" maxlength="160" value="' . h($a['note'] ?? '') . '" placeholder="e.g. As per the leave card"></div>';
    end_form('Save');
    echo '</details>';
    if ($a) confirm_action('leave.balance.adjust', 'Undo', 'Remove the correction to ' . employee_name($e) . '’s ' . strtolower($type) . ' in ' . $year . '? It goes back to the office allowance and the requests filed here.',
        ['empId' => $e['id'], 'type' => $type, 'year' => $year, 'remove' => '1']);
}

/* In an employee's leave dialog: their vacation and sick leave credits and their COC batches, with HR's forms to set
   them (not on HR's own record: another administrator does that, see block_own_request_decision). */
function leave_credits_section(array $state, array $e, array $cto): void
{
    $credit = leave_credit_records()[$e['id']] ?? null;
    $own = (int) ($state['user']['selfEmployeeId'] ?? 0) === (int) $e['id'] && staff_level($state['user']) !== 'super';
    echo '<h3>Vacation and sick leave credits</h3>';
    if ($credit) {
        $now = leave_credits_earned($credit, $state['today']);
        echo '<p class="muted leave-credit-summary">Earned as of ' . h(date('M j, Y', strtotime($credit['asOf']))) . ': vacation ' . h(leave_credit_number($credit['vl']))
            . ', sick ' . h(leave_credit_number($credit['sl'])) . '. Plus 1.25 each at every month end since (' . $now['months'] . ' so far), less leave taken from '
            . h(date('M j, Y', strtotime($credit['usedSince']))) . ' on.' . ($credit['updatedBy'] !== '' ? ' Set by ' . h($credit['updatedBy']) . '.' : '') . '</p>';
    } else {
        echo '<p class="muted leave-credit-summary">None on record, so vacation and sick leave use the yearly allowance. Enter the credits from the leave card, or import the leave monitoring workbook in Settings › Admin tools.</p>';
    }
    if (!$own) {
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn sm">' . ($credit ? 'Change credits' : 'Enter credits') . '</summary>';
        post_form('leave.credits.save', ['empId' => $e['id']]);
        field('asOf', 'Balance as of', $credit['asOf'] ?? date('Y-m-t', strtotime($state['today'] . ' -1 month')), 'date');
        field('vl', 'Vacation leave earned (days)', $credit ? leave_credit_number($credit['vl']) : '', 'number', true, '', ['min' => '0', 'step' => '0.001']);
        field('sl', 'Sick leave earned (days)', $credit ? leave_credit_number($credit['sl']) : '', 'number', true, '', ['min' => '0', 'step' => '0.001']);
        echo '<p class="muted">Leave taken from January 1 of that year on is deducted, as on the leave card. 1.25 days of each are added at every month end after the date.</p>';
        end_form('Save credits');
        echo '</details>';
        if ($credit) confirm_action('leave.credits.save', 'Remove credits', 'Remove ' . employee_name($e) . '’s leave credits? Vacation and sick leave go back to the yearly allowance.', ['empId' => $e['id'], 'remove' => '1']);
    }

    echo '<h3>COC for compensatory time off</h3>';
    if ($cto['batches']) {
        web_table(['Earned', 'Valid', 'Used', 'Left', 'Status', ''], array_map(function ($b) use ($own) {
            return [leave_amount($b['hours'], 'hours'), self_date_range($b['from'], $b['until']) . ($b['note'] !== '' ? ' · ' . $b['note'] : ''),
                leave_amount($b['used'], 'hours'), leave_amount($b['left'], 'hours'),
                function () use ($b) { echo $b['expired'] ? '<span class="badge plain">' . ($b['left'] > 0 ? 'Expired' : 'Used up') . '</span>' : '<span class="badge ok">Active</span>'; },
                function () use ($b, $own) { if (!$own) confirm_action('coc.delete', 'Remove', 'Remove this batch of ' . leave_amount($b['hours'], 'hours') . ' of COC? CTO already taken from it will count against the other batches.', ['id' => $b['id']]); }];
        }, $cto['batches']));
        if ($cto['over'] > 0) echo '<p class="leave-coc-short">' . h(leave_amount($cto['over'], 'hours')) . ' of CTO taken has no valid COC to cover it. Check the dates of the batches.</p>';
    } else {
        echo '<p class="muted">No COC on record.</p>';
    }
    if (!$own) {
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn sm">Record COC</summary>';
        post_form('coc.add', ['empId' => $e['id']]);
        field('hours', 'COC earned (hours)', '', 'number', true, '', ['min' => '0.5', 'step' => '0.5']);
        field('validFrom', 'Valid from', $state['today'], 'date');
        field('validUntil', 'Valid until', '', 'date', false);
        field('note', 'Note', '', 'text', false, '', ['maxlength' => '160', 'placeholder' => 'e.g. Overtime for the June census']);
        echo '<p class="muted">Leave “Valid until” empty for one year. Each CTO day uses 8 hours, from the batch that runs out first.</p>';
        end_form('Record COC');
        echo '</details>';
    }
}

/* The check of an uploaded leave monitoring workbook (Settings › Admin tools, and Time off › Leave balances): who each name
   matches, what it holds, the older-file warning, then Import or Discard. */
function leave_import_review(array $state): void
{
    $import = $_SESSION['leave_import'] ?? null;
    if (!$import) return;
    $employees = $state['employees'];
    usort($employees, function ($a, $b) { return [$a['lastName'], $a['firstName']] <=> [$b['lastName'], $b['firstName']]; });
    $people = count($import['rows']);
    $matched = count(array_filter(array_column($import['rows'], 'empId')));
    // How this file compares with what the system has: the same file again, nothing new, or an older version.
    $check = !empty($import['asOf']) ? leave_import_check($import, array_column($import['rows'], 'empId'), $import['asOf'])
        : ['credits' => 0, 'leaves' => 0, 'coc' => 0, 'missing' => 0, 'newer' => [], 'older' => null, 'sameFile' => null];
    $newer = $check['newer'];
    $latest = leave_workbook_latest();
    $how = ['exported' => 'Exported', 'imported' => 'Imported', 'credits' => 'Credits saved'];
    $plural = function (int $n, string $one, string $many = '') { return $n . ' ' . ($n === 1 ? $one : ($many !== '' ? $many : $one . 's')); };
    $nothing = !$check['credits'] && !$check['leaves'] && !$check['coc'];
    $isOlder = $check['older'] || $newer;

    // The warnings, shown in the page and in a pop-up when the check opens; Import asks again while any applies.
    $alerts = [];
    if ($check['sameFile']) {
        $past = $check['sameFile'];
        $alerts['same'] = ['info', 'You’re importing the same file again', 'This exact file' . ($past['file'] !== '' ? ' (' . $past['file'] . ')' : '')
            . ' was already imported on ' . date('M j, Y \a\t g:i A', strtotime($past['at'])) . ($past['by'] !== '' ? ' by ' . $past['by'] : '') . '. '
            . ($nothing ? 'Nothing in it is different from what the system has, so importing it won’t change anything.' : 'Leave already on record isn’t added twice.')];
    } elseif ($nothing && !$check['older']) {
        $alerts['nothing'] = ['info', 'Nothing new in this file', 'Everything in it is already in the system: the same credits, leave and COC. Importing it won’t change anything.'];
    }
    if ($isOlder) {
        $text = 'You’re importing ' . leave_workbook_version_label($import['asOf']) . ($check['older'] ? ', but the system already has ' . leave_workbook_version_label($check['older']['asOf']) : '') . '.';
        if ($check['missing']) $text .= ' The system has ' . $plural($check['missing'], 'leave record') . ' this file doesn’t; they’re kept, not removed.';
        if ($newer) $text .= ' Credits for ' . $plural(count($newer), 'employee') . ' were saved later than this file (marked below): importing would put them back to the file’s older balances, and any changes made since would be lost.';
        $alerts['older'] = ['warn', 'This file is from an older version', $text . ' Export the latest workbook and make your changes on it instead, unless you mean to use this one.'];
    }

    echo '<div class="leave-import">';
    // Header: what this is, the file, and Discard.
    echo '<header class="leave-import-head"><span class="leave-import-head-icon">' . icon('file') . '</span><div><h4>Check the workbook before importing</h4>'
        . '<p><strong>' . h($import['file']) . '</strong> · ' . h($plural($people, 'person', 'people')) . ' · Nothing is saved until you import.</p></div>';
    post_form('leave.import.cancel', [], true);
    echo '<button class="btn sm" type="submit">' . icon('x', 14) . ' Discard</button></form></header>';

    // The two versions side by side.
    $version = function (?string $asOf) { return $asOf ? ['month' => date('F Y', strtotime($asOf)), 'date' => 'As of ' . date('M j, Y', strtotime($asOf))] : ['month' => 'No date', 'date' => 'No “As of” date found in the file']; };
    $file = $version($import['asOf'] ?? null);
    echo '<div class="leave-import-compare">';
    echo '<div class="leave-import-version' . ($isOlder ? ' is-older' : '') . '"><span class="leave-import-version-label">This file' . ($isOlder ? ' <em>Older</em>' : '') . '</span><strong>' . h($file['month']) . ' version</strong><small>' . h($file['date']) . '</small></div>';
    echo '<span class="leave-import-compare-arrow" aria-hidden="true">' . icon('arrowRight') . '</span>';
    if ($latest) {
        $sys = $version($latest['asOf']);
        echo '<div class="leave-import-version"><span class="leave-import-version-label">In the system</span><strong>' . h($sys['month']) . ' version</strong><small>' . h($sys['date'])
            . (!empty($latest['at']) ? ' · ' . h($how[$latest['how']] ?? 'Saved') . ' ' . h(date('M j', strtotime($latest['at']))) . ($latest['by'] !== '' ? ' by ' . h(preg_replace('/ \(workbook import\)$/', '', $latest['by'])) : '') : '') . '</small></div>';
    } else {
        echo '<div class="leave-import-version"><span class="leave-import-version-label">In the system</span><strong>Nothing yet</strong><small>No workbook exported or imported before</small></div>';
    }
    echo '</div>';

    // What importing would do, at a glance.
    $tiles = [
        ['Matched', $matched . ' of ' . $people, $matched < $people ? ($people - $matched) . ' to pick or skip' : 'Everyone found', $matched < $people ? 'is-warn' : 'is-ok'],
        ['Leave to add', (string) $check['leaves'], $check['leaves'] ? 'New leave records' : 'Already on record', $check['leaves'] ? 'is-new' : ''],
        ['COC to add', (string) $check['coc'], $check['coc'] ? 'New COC batches' : 'Already on record', $check['coc'] ? 'is-new' : ''],
        ['Credit changes', (string) $check['credits'], $check['credits'] ? 'Vacation and sick leave' : 'Balances stay the same', $check['credits'] ? 'is-new' : ''],
    ];
    echo '<div class="leave-import-stats">';
    foreach ($tiles as [$label, $value, $note, $tone]) echo '<div class="leave-import-stat' . ($tone !== '' ? ' ' . $tone : '') . '"><span>' . h($label) . '</span><strong>' . h($value) . '</strong><small>' . h($note) . '</small></div>';
    echo '</div>';

    if ($import['notes']) {
        echo '<details class="leave-import-notes"><summary>' . icon('alert', 14) . ' ' . h($plural(count($import['notes']), 'row')) . ' in the file couldn’t be read</summary><ul>';
        foreach ($import['notes'] as $note) echo '<li>' . h($note) . '</li>';
        echo '</ul></details>';
    }

    post_form('leave.import.apply');
    foreach ($alerts as $key => [$level, $title, $text]) {
        echo '<div class="leave-import-warning" role="' . ($level === 'info' ? 'status' : 'alert') . '"><span class="leave-import-warning-icon">' . icon('alert') . '</span><div><strong>' . h($title) . '</strong><p>' . h($text) . '</p>';
        if ($key === 'older') echo '<label class="check"><input type="checkbox" name="replaceNewer" value="1" data-leave-import-older> Import this older version anyway</label>';
        echo '</div></div>';
    }
    echo '<div class="leave-import-asof"><label for="leaveImportAsOf">Credits earned as of</label><input class="input sm" id="leaveImportAsOf" type="date" name="asOf" value="' . h($import['asOf'] ?? '') . '" required>'
        . '<p>From the workbook’s “As of” date. Leave in the logs from January 1 of that year is deducted, and 1.25 days are added at every month end after it.</p></div>';
    echo '<div class="table-wrap leave-import-table-wrap"><table class="data leave-import-table"><thead><tr><th scope="col">In the workbook</th><th scope="col">Employee in the system</th>'
        . '<th scope="col" class="num">Vacation earned</th><th scope="col" class="num">Sick earned</th><th scope="col" class="num">Leave records</th><th scope="col" class="num">COC</th></tr></thead><tbody>';
    foreach ($import['rows'] as $i => $row) {
        $match = !$row['empId'] ? 'unmatched' : (isset($newer[$i]) ? 'newer' : 'matched');
        echo '<tr class="is-' . $match . '"><td data-label="In the workbook"><strong>' . h($row['name']) . '</strong>' . ($row['position'] !== '' ? '<span class="sub">' . h($row['position']) . '</span>' : '') . '</td>';
        echo '<td data-label="Employee in the system"><div class="leave-import-match"><select class="input sm" name="map[' . $i . ']" aria-label="' . h('Employee for ' . $row['name']) . '"><option value="0">Skip</option>';
        foreach ($employees as $e) {
            echo '<option value="' . (int) $e['id'] . '"' . ((int) $e['id'] === (int) $row['empId'] ? ' selected' : '') . '>' . h($e['lastName'] . ', ' . $e['firstName'] . ($e['status'] !== 'Active' ? ' (' . $e['status'] . ')' : '')) . '</option>';
        }
        echo '</select>';
        if ($match === 'matched') echo '<span class="leave-import-pill is-ok">' . icon('check', 12) . ' Matched</span>';
        elseif ($match === 'unmatched') echo '<span class="leave-import-pill is-warn">No employee with this name</span>';
        else echo '<span class="leave-import-pill is-warn">Saved credits are newer (' . h(date('M j, Y', strtotime($newer[$i]['asOf']))) . ')</span>';
        echo '</div></td>';
        echo '<td class="num" data-label="Vacation earned">' . ($row['vl'] === null ? '—' : h(leave_credit_number($row['vl']))) . '</td>';
        echo '<td class="num" data-label="Sick earned">' . ($row['sl'] === null ? '—' : h(leave_credit_number($row['sl']))) . '</td>';
        echo '<td class="num" data-label="Leave records">' . count($row['leaves']) . '</td>';
        echo '<td class="num" data-label="COC">' . ($row['batches'] ? h(leave_amount(array_sum(array_column($row['batches'], 'hours')), 'hours')) : '—') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    // Footer: what importing will do, and Import.
    $parts = [];
    if ($check['leaves']) $parts[] = 'add ' . $plural($check['leaves'], 'leave record');
    if ($check['coc']) $parts[] = 'add ' . $plural($check['coc'], 'COC batch', 'COC batches');
    if ($check['credits']) $parts[] = 'update the credits of ' . $plural($check['credits'], 'employee');
    echo '<footer class="leave-import-foot"><p>' . ($parts ? '<strong>Importing will</strong> ' . h(implode(', ', $parts)) . '.' : 'Importing won’t change anything: it’s all on record already.') . '</p>'
        . '<button class="btn primary" type="submit">' . icon('check', 14) . ' Import</button></footer></form>';
    echo '</div>';

    if ($alerts) {
        $older = isset($alerts['older']);
        $firstAlert = reset($alerts);
        $title = $older ? 'This file is from an older version' : $firstAlert[1];
        echo '<dialog class="modal sign-out-dialog leave-import-alert' . ($older ? ' is-warn' : '') . '" id="leave-import-alert" aria-labelledby="leave-import-alert-title" data-leave-import-alert="' . ($older ? 'older' : 'info') . '">'
            . '<div class="modal-head"><h2 id="leave-import-alert-title">' . icon('alert') . ' ' . h($title) . '</h2></div><div class="modal-body">';
        echo '<p class="leave-import-alert-file"><strong>' . h($import['file']) . '</strong>' . (!empty($import['asOf']) ? ' · ' . h(ucfirst(leave_workbook_version_label($import['asOf']))) : '') . '</p>';
        foreach ($alerts as [$level, $heading, $text]) echo '<div class="leave-import-alert-item' . ($level === 'warn' ? ' is-warn' : '') . '">' . (count($alerts) > 1 ? '<strong>' . h($heading) . '</strong>' : '') . '<p>' . h($text) . '</p></div>';
        echo '<p class="leave-import-alert-ask" data-leave-import-ask hidden>' . ($older ? 'Import this older version anyway?' : 'Import it anyway?') . '</p>';
        echo '</div><div class="modal-foot">'
            . '<button class="btn" type="button" data-leave-import-close>Check the file</button>'
            . '<button class="btn primary is-amber" type="button" data-leave-import-go hidden>' . ($older ? 'Import older version' : 'Import anyway') . '</button>'
            . '</div></dialog>';
        echo '<script src="' . h(versioned_asset('assets/js/leave-import-alert.js')) . '" defer></script>';
    }
}
