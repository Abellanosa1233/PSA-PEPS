<?php
declare(strict_types=1);

/* Roles in the HR screens (api/lib/roles.php): the "System access" card on an employee's
   profile, and the "Roles & access" card in Settings. */

/* The roles $viewer may give: each level only those below it. Office Head isn't here: it comes with the CSS position. */
function assignable_roles(array $viewer): array
{
    $level = staff_level($viewer);
    $roles = ['' => 'Employee only (no HR access)'];
    if (in_array($level, ['super', 'office_head'], true)) $roles['hr_head'] = STAFF_ROLE_LABELS['hr_head'];
    foreach (['admin', 'secretary', 'temporary'] as $role) $roles[$role] = STAFF_ROLE_LABELS[$role];
    return $roles;
}

function staff_role_badge(string $role, bool $expired = false): string
{
    $style = $expired ? 'plain' : (['super' => 'bad', 'office_head' => 'warn', 'hr_head' => 'warn', 'admin' => 'ok', 'secretary' => '', 'temporary' => ''][$role] ?? 'plain');
    return '<span class="badge ' . $style . '">' . h(STAFF_ROLE_LABELS[$role] . ($expired ? ' (ended)' : '')) . '</span>';
}

function system_access_card(array $state, array $employee): void
{
    $viewer = $state['user'];
    $empId = (int) $employee['id'];
    $access = employee_staff_role($empId);
    $role = $access['role'] ?? '';
    card('System access', 'employee-system-access');
    echo '<div class="card-body system-access">';
    if (!$access) {
        echo '<p class="muted">No login yet. Give them one under <strong>Edit details → Sign-in access</strong>, then choose their role here.</p></div></section>';
        return;
    }
    $expired = $access['stored'] === 'temporary' && $role === '';
    echo '<div class="system-access-current">' . staff_role_badge($expired ? 'temporary' : $role, $expired);
    if ($access['until']) {
        echo '<small>' . ($expired ? 'Ended ' : 'Until ') . h((new DateTimeImmutable($access['until']))->format('M j, Y')) . '</small>';
    }
    echo '</div><p class="muted system-access-hint">' . h(STAFF_ROLE_HINTS[$expired ? '' : $role]) . '</p>';

    $level = staff_level($viewer);
    $isSelf = $empId === (int) ($viewer['selfEmployeeId'] ?? 0);
    if ($employee['status'] !== 'Active') {
        echo '<p class="muted">Offboarded employees can’t sign in, so they have no access.</p>';
    } elseif ($role === 'office_head') {
        echo '<p class="muted">This role comes with the ' . h(OFFICE_HEAD_POSITION) . ' position and moves with it.</p>';
    } elseif ($isSelf) {
        echo '<p class="muted">You can’t change your own role.</p>';
    } elseif (!can_manage_roles($viewer)) {
        echo '<p class="muted">Only the Office Head, the HR Head or the Super Admin can change roles.</p>';
    } elseif ($level !== 'super' && $role !== '' && staff_rank($role) >= staff_rank($level)) {
        echo '<p class="muted">Only someone ranked above ' . h(STAFF_ROLE_LABELS[$role]) . ' can change this role.</p>';
    } else {
        echo '<details class="form-disclosure" data-form-dialog="form"><summary class="btn">Change role</summary>';
        post_form('role.set', ['empId' => $empId]);
        echo '<label class="field"><span>Role</span><select class="input" name="role" data-role-select>';
        foreach (assignable_roles($viewer) as $value => $label) {
            echo '<option value="' . h($value) . '"' . ($value === ($expired ? '' : $role) ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        echo '</select></label>';
        echo '<div data-role-until' . ($role === 'temporary' ? '' : ' hidden') . '>';
        field('until', 'Access ends on', $access['until'] ?? '', 'date', false, '', ['min' => date('Y-m-d')]);
        echo '<p class="hint">Temporary access switches off by itself after this day.</p></div>';
        echo '<ul class="system-access-roles">';
        foreach (array_keys(assignable_roles($viewer)) as $value) {
            echo '<li><strong>' . h(STAFF_ROLE_LABELS[$value]) . '</strong> ' . h(STAFF_ROLE_HINTS[$value]) . '</li>';
        }
        echo '</ul>';
        end_form('Save role');
        echo '</details>';
        if ($level === 'hr_head' && $role === 'admin' && !pending_role_transfer()) {
            confirm_action('role.transfer', 'Transfer HR Head', 'Ask to make ' . employee_name($employee) . ' the HR Head? The Office Head or the Super Admin has to approve it. Once approved you become an Admin and can no longer change roles.', ['empId' => $empId]);
        }
    }
    $pending = pending_role_transfer();
    if ($pending && in_array($access['userId'], [$pending['fromUserId'], $pending['toUserId']], true)) role_transfer_notice($pending, $viewer);
    if ($access['history']) {
        echo '<details class="system-access-history"><summary>Role history</summary><ul>';
        foreach ($access['history'] as $change) {
            $to = STAFF_ROLE_LABELS[$change['to_role'] ?? ''];
            $from = STAFF_ROLE_LABELS[$change['from_role'] ?? ''];
            echo '<li><span>' . h($from . ' → ' . $to) . ($change['until_date'] ? ' (until ' . h((new DateTimeImmutable($change['until_date']))->format('M j, Y')) . ')' : '')
                . '</span><small>' . h((new DateTimeImmutable($change['changed_at']))->format('M j, Y g:i A') . ($change['by_name'] ? ' · by ' . $change['by_name'] : (in_array('office_head', [$change['from_role'], $change['to_role']], true) ? ' · automatic, from the position' : ''))) . '</small></li>';
        }
        echo '</ul></details>';
    }
    echo '</div></section>';
}

/* Settings: who holds which role, and what people with roles did lately. */
function roles_access_card(): void
{
    card('Roles & access', 'settings-roles-card');
    echo '<p class="settings-card-description">Who can use the HR screens. Give or remove a role from the person’s employee profile (System access). '
        . 'Each level manages only the levels below it, and nobody can approve their own requests.</p>';
    if ($pending = pending_role_transfer()) role_transfer_notice($pending, current_user());
    $rows = staff_role_holders();
    echo '<div class="table-wrap"><table class="data"><thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Until</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $name = $r['empId'] ? '<a href="' . h(page_url('employees', ['id' => $r['empId']])) . '">' . h($r['name']) . '</a>' : h($r['name']) . ' <span class="muted">(@' . h($r['username']) . ')</span>';
        echo '<tr><td><strong>' . $name . '</strong><span class="sub">' . h($r['title']) . '</span></td><td>' . staff_role_badge($r['role'], $r['expired']) . '</td><td>'
            . ($r['until'] ? h((new DateTimeImmutable($r['until']))->format('M j, Y')) : '<span class="muted">—</span>') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    $activity = recent_staff_activity(12);
    if ($activity) {
        echo '<details class="system-access-history"><summary>Recent activity by people with roles</summary><ul>';
        foreach ($activity as $a) {
            echo '<li><span><strong>' . h($a['name'] ?? 'Unknown') . '</strong> (' . h(STAFF_ROLE_LABELS[$a['staff_role']] ?? $a['staff_role']) . ') · ' . h($a['action']) . ($a['target'] ? ' · ' . h($a['target']) : '')
                . '</span><small>' . h((new DateTimeImmutable($a['created_at']))->format('M j, Y g:i A')) . '</small></li>';
        }
        echo '</ul></details>';
    }
    echo '</section>';
}

/* A waiting HR Head transfer: approve / decline for the Office Head and Super Admin, cancel for the HR Head. */
function role_transfer_notice(array $pending, ?array $viewer): void
{
    $level = $viewer ? staff_level($viewer) : '';
    $when = (new DateTimeImmutable($pending['requestedAt']))->format('M j, Y g:i A');
    echo '<div class="role-transfer-pending"><p><strong>HR Head transfer waiting for approval</strong>'
        . '<span>' . h($pending['fromName']) . ' → ' . h($pending['toName']) . ' · asked ' . h($when) . '</span></p><div class="role-transfer-actions">';
    if (in_array($level, ['super', 'office_head'], true)) {
        confirm_action('role.transfer.decide', 'Approve', 'Make ' . $pending['toName'] . ' the HR Head? ' . $pending['fromName'] . ' becomes an Admin.', ['id' => $pending['id'], 'status' => 'approved']);
        confirm_action('role.transfer.decide', 'Decline', 'Decline this transfer? ' . $pending['fromName'] . ' stays HR Head.', ['id' => $pending['id'], 'status' => 'rejected']);
    } elseif ($viewer && $pending['fromUserId'] === (int) $viewer['id']) {
        confirm_action('role.transfer.cancel', 'Cancel transfer', 'Cancel your request to make ' . $pending['toName'] . ' the HR Head?');
        echo '<small class="muted">Waiting for the Office Head or the Super Admin.</small>';
    } else {
        echo '<small class="muted">Waiting for the Office Head or the Super Admin.</small>';
    }
    echo '</div></div>';
}