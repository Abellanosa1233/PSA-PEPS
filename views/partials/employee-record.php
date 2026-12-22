<?php
declare(strict_types=1);

/* The "Employment & access" tab of an employee's Personal Data Sheet (HR only; views/pages/pds.php). It took the place
   of the Employees page's profile: employment status, system access (roles), documents, DTR, leave balance, leave
   history and Request time off. $back is the PDS address of this tab (with the list's search and filters), where
   forms here come back to. */
function employee_record_panel(array $state, array $employee, array $back): void
{
    $id = (int) $employee['id'];
    echo '<div class="employee-record">';
    echo '<div class="employee-record-actions"><button class="btn" type="button" data-open-leave-history>' . icon('calendar', 15) . ' View leave history</button>';
    if ($employee['status'] === 'Active') leave_form([$id => employee_name($employee)], true);
    echo '</div>';
    // The short cards in rows, then the leave balance table across the full width.
    echo '<div class="employee-record-grid">';
    system_access_card($state, $employee);
    card('Employment status', 'employee-profile-status');
    echo '<div class="employee-status-position"><small>Position</small><strong>' . h(($employee['title'] ?? '') ?: 'Not set') . '</strong><span>'
        . h(implode(' · ', array_filter([$employee['type'] ?? '', !empty($employee['salaryGrade']) ? 'SG ' . $employee['salaryGrade'] : '']))) . '</span></div>';
    employee_status_controls($state, $employee);
    confirm_action('employee.delete', 'Delete employee', 'This also deletes the employee’s attendance and leave records, and their sign-in access.', ['id' => $id]);
    echo '</section>';
    dtr_card_form($id, false);
    hr_employee_documents_card($state, $employee);
    hr_personal_details_card($employee);
    echo '</div>';
    card('Leave balance', 'employee-profile-balances employee-record-balances phone-cards');
    leave_balances($state, $id);
    echo '</section></div>';
    employee_leave_history_dialog($state, $employee, $back);
}

/* Every leave request of the employee, with filters, in a dialog opened by "View leave history". */
function employee_leave_history_dialog(array $state, array $employee, array $back): void
{
    $id = (int) $employee['id'];
    $leaveSearch = trim((string) ($_GET['leaveSearch'] ?? ''));
    $leaveFrom = trim((string) ($_GET['leaveFrom'] ?? ''));
    $leaveTo = trim((string) ($_GET['leaveTo'] ?? ''));
    $leaveType = trim((string) ($_GET['leaveType'] ?? ''));
    $leaveStatus = trim((string) ($_GET['leaveStatus'] ?? ''));
    $employeeLeaves = array_values(array_filter($state['leaves'], function ($l) use ($id) { return $l['empId'] === $id; }));
    $filteredLeaves = array_values(array_filter($employeeLeaves, function ($l) use ($leaveSearch, $leaveFrom, $leaveTo, $leaveType, $leaveStatus) {
        if ($leaveType && $l['type'] !== $leaveType) return false;
        if ($leaveStatus && $l['status'] !== $leaveStatus) return false;
        if ($leaveFrom && $l['end'] < $leaveFrom) return false;
        if ($leaveTo && $l['start'] > $leaveTo) return false;
        if ($leaveSearch) {
            $searchText = strtolower($l['type'] . ' ' . ($l['reason'] ?? '') . ' ' . $l['status'] . ' ' . $l['start'] . ' ' . $l['end']);
            if (strpos($searchText, strtolower($leaveSearch)) === false) return false;
        }
        return true;
    }));
    $history = paginate($filteredLeaves, 'leavePage');
    ?>
    <?php leave_live_dialogs(); ?>
    <dialog class="modal wide leave-history-dialog" id="leave-history-dialog" aria-labelledby="leave-history-title">
        <div class="modal-head">
            <div><h2 id="leave-history-title">Leave history</h2><p><?= h(employee_name($employee)) ?></p></div>
            <button class="sq" type="button" data-close-leave-history aria-label="Close"><?= icon('x', 14) ?></button>
        </div>
        <form class="leave-history-filters" method="get" action="<?= h(page_url('pds')) ?>" data-live-search=".leave-history-body, .leave-history-pages">
            <?php foreach ($back as $key => $value): ?><input type="hidden" name="<?= h((string) $key) ?>" value="<?= h((string) $value) ?>"><?php endforeach; ?>
            <label class="field leave-history-search"><span>Search</span><input class="input" type="search" name="leaveSearch" value="<?= h($leaveSearch) ?>" placeholder="Search type, reason or status"></label>
            <label class="field"><span>From</span><input class="input" type="date" name="leaveFrom" value="<?= h($leaveFrom) ?>"></label>
            <label class="field"><span>To</span><input class="input" type="date" name="leaveTo" value="<?= h($leaveTo) ?>"></label>
            <label class="field"><span>Leave type</span><select class="input" name="leaveType"><option value="">All types</option><?php foreach (LEAVE_TYPES as $type): ?><option value="<?= h($type) ?>"<?= $leaveType === $type ? ' selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?></select></label>
            <label class="field leave-history-status"><span>Status</span><select class="input" name="leaveStatus"><option value="">All statuses</option><?php foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status): ?><option value="<?= h($status) ?>"<?= $leaveStatus === $status ? ' selected' : '' ?>><?= h(ucfirst($status)) ?></option><?php endforeach; ?></select></label>
            <div class="leave-history-filter-actions"><noscript><button class="btn primary" type="submit">Apply filters</button></noscript>
                <a class="btn" data-live-clear href="<?= h(page_url('pds', $back)) ?>"<?= $leaveSearch . $leaveFrom . $leaveTo . $leaveType . $leaveStatus === '' ? ' hidden' : '' ?>>Clear filters</a></div>
        </form>
        <div class="modal-body leave-history-body">
            <?php leave_table($state, $history['rows'], true, false, true); ?>
        </div>
        <div class="leave-history-pages"><?php pagination($history, 'pds', $back + [
            'leaveSearch' => $leaveSearch, 'leaveFrom' => $leaveFrom, 'leaveTo' => $leaveTo, 'leaveType' => $leaveType, 'leaveStatus' => $leaveStatus,
        ], 'leave requests', 'leavePage'); ?></div>
    </dialog>
    <script>
    (function () {
        var dialog = document.getElementById('leave-history-dialog');
        var openButton = document.querySelector('[data-open-leave-history]');
        var closeButton = dialog && dialog.querySelector('[data-close-leave-history]');
        if (!dialog || !openButton || typeof dialog.showModal !== 'function') return;
        openButton.addEventListener('click', function () { dialog.showModal(); });
        closeButton.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
        <?php if ($leaveSearch || $leaveFrom || $leaveTo || $leaveType || $leaveStatus || (int) ($_GET['leavePage'] ?? 0) > 1): ?>
        dialog.showModal();
        <?php endif; ?>
    }());
    </script>
    <?php
}
