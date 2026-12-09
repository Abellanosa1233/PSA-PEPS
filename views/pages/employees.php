<?php
declare(strict_types=1);

function employees_view(array $state): void
{
    $employees = array_column($state['employees'], null, 'id');
    $id = (int) ($_GET['id'] ?? 0);
    $employee = $employees[$id] ?? [];
    if ($employee) {
        echo '<div class="employee-profile">';
        link_to('employees', 'Back to employees');
        echo '<div class="employee-profile-heading"><div class="employee-profile-person">' . person_avatar(employee_name($employee), 'lg') . '<div><h1>' . h(employee_name($employee)) . '</h1><p>' . h($employee['title']) . '</p></div></div>';
        echo '<div class="employee-profile-heading-actions"><button class="btn primary" type="button" data-open-leave-history>View leave history</button>';
        if ($employee['status'] === 'Active') leave_form([$id => employee_name($employee)], true);
        echo '</div></div>';
        echo '<div class="employee-profile-primary">';
        card('Employee details', 'employee-profile-details-card');
        $account = ((array) ($state['accounts'] ?? []))[$id] ?? null;
        echo '<div class="card-body"><dl class="self-rows">';
        foreach ([
            'First name' => $employee['firstName'], 'Last name' => $employee['lastName'],
            'Email' => $employee['email'], 'Phone' => $employee['phone'],
            'Employment type' => $employee['type'],
            'Position' => $employee['title'] === 'Employee' ? '' : $employee['title'],
            'Location' => $employee['location'], 'Start date' => $employee['startDate'],
            'Biometric ID' => $employee['biometricId'], 'Username' => $account['username'] ?? '',
        ] as $label => $value) {
            echo '<dt>' . h($label) . '</dt><dd>' . self_value($value === null ? null : (string) $value, '—') . '</dd>';
        }
        echo '</dl>';
        link_to('employees', 'Edit details', ['id' => $id, 'edit' => $id], 'btn primary');
        echo '</div></section>';
        hr_personal_details_card($employee);
        echo '</div>';
        echo '<details class="employee-profile-more"><summary><span class="employee-profile-more-copy"><strong>Additional information and actions</strong><small>Employment status, system access, time records, documents and leave balance</small></span></summary>';
        echo '<div class="employee-profile-grid employee-profile-more-grid">';
        echo '<div class="employee-profile-side">';
        card('Employment status', 'employee-profile-status');
        if ($employee['status'] === 'Active') {
            post_form('employee.status', ['id' => $id, 'status' => 'Offboarded']);
            field('endDate', 'Last working day', $state['today'], 'date');
            end_form('Offboard');
        } else {
            action_button('employee.status', 'Reactivate', ['id' => $id, 'status' => 'Active']);
        }
        confirm_action('employee.delete', 'Delete employee', 'This also deletes the employee’s attendance and leave records, and their sign-in access.', ['id' => $id]);
        echo '</section>';
        hr_employee_documents_card($state, $employee);
        dtr_card_form($id, false);
        system_access_card($state, $employee);
        card('Leave balance', 'employee-profile-balances');
        leave_balances($state, $id);
        echo '</section></div></div></details>';
        $employeeLeaves = array_values(array_filter($state['leaves'], function ($l) use ($id) { return $l['empId'] === $id; }));
        echo '</div>';

        $leaveSearch = trim((string) ($_GET['leaveSearch'] ?? ''));
        $leaveFrom = trim((string) ($_GET['leaveFrom'] ?? ''));
        $leaveTo = trim((string) ($_GET['leaveTo'] ?? ''));
        $leaveType = trim((string) ($_GET['leaveType'] ?? ''));
        $leaveStatus = trim((string) ($_GET['leaveStatus'] ?? ''));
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
        <dialog class="modal wide leave-history-dialog" id="leave-history-dialog" aria-labelledby="leave-history-title">
            <div class="modal-head">
                <div><h2 id="leave-history-title">Leave history</h2><p><?= h(employee_name($employee)) ?></p></div>
                <button class="sq" type="button" data-close-leave-history aria-label="Close"><?= icon('x', 14) ?></button>
            </div>
            <form class="leave-history-filters" method="get" action="<?= h(page_url('employees', ['id' => $id])) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <label class="field leave-history-search"><span>Search</span><input class="input" type="search" name="leaveSearch" value="<?= h($leaveSearch) ?>" placeholder="Search type, reason or status"></label>
                <label class="field"><span>From</span><input class="input" type="date" name="leaveFrom" value="<?= h($leaveFrom) ?>"></label>
                <label class="field"><span>To</span><input class="input" type="date" name="leaveTo" value="<?= h($leaveTo) ?>"></label>
                <label class="field"><span>Leave type</span><select class="input" name="leaveType"><option value="">All types</option><?php foreach (LEAVE_TYPES as $type): ?><option value="<?= h($type) ?>"<?= $leaveType === $type ? ' selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?></select></label>
                <label class="field leave-history-status"><span>Status</span><select class="input" name="leaveStatus"><option value="">All statuses</option><?php foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status): ?><option value="<?= h($status) ?>"<?= $leaveStatus === $status ? ' selected' : '' ?>><?= h(ucfirst($status)) ?></option><?php endforeach; ?></select></label>
                <div class="leave-history-filter-actions"><button class="btn primary" type="submit">Apply filters</button></div>
            </form>
            <div class="modal-body leave-history-body">
                <?php leave_table($state, $history['rows'], true, false, true); ?>
            </div>
            <?php pagination($history, 'employees', [
                'id' => $id,
                'leaveSearch' => $leaveSearch,
                'leaveFrom' => $leaveFrom,
                'leaveTo' => $leaveTo,
                'leaveType' => $leaveType,
                'leaveStatus' => $leaveStatus,
            ], 'leave requests', 'leavePage'); ?>
        </dialog>
        <script>
        (function () {
            var dialog = document.getElementById('leave-history-dialog');
            var openButton = document.querySelector('[data-open-leave-history]');
            var closeButton = dialog && dialog.querySelector('[data-close-leave-history]');
            if (!dialog || !openButton || typeof dialog.showModal !== 'function') return;
            openButton.addEventListener('click', function () { dialog.showModal(); });
            closeButton.addEventListener('click', function () { dialog.close(); });
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) dialog.close();
            });
            <?php if ($leaveSearch || $leaveFrom || $leaveTo || $leaveType || $leaveStatus || (int) ($_GET['leavePage'] ?? 0) > 1): ?>
            dialog.showModal();
            <?php endif; ?>
        }());
        </script>
        <?php
        return;
    }

    employee_directory($state, 'employees');
}

employees_view($state);
