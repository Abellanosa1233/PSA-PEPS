<?php
declare(strict_types=1);

/* Roles in the HR screens (api/lib/roles.php): the "System access" card on an employee's
   profile, and the "Roles & access" card in Settings, which manages everyone's access with the same controls. */

/* The roles $viewer may give: each level only those below it. Office Head isn't here: it comes with the CSS position. */
function assignable_roles(array $viewer): array
{
    $level = staff_level($viewer);
    $roles = ['' => 'Employee only (no HR access)'];
    if ($level === 'super') $roles['developer'] = STAFF_ROLE_LABELS['developer']; // only the Super Admin gives it
    if (in_array($level, ['super', 'developer', 'office_head'], true)) $roles['hr_head'] = STAFF_ROLE_LABELS['hr_head'];
    foreach (['admin', 'secretary', 'temporary'] as $role) $roles[$role] = STAFF_ROLE_LABELS[$role];
    return $roles;
}

function staff_role_badge(string $role, bool $expired = false): string
{
    $style = $expired ? 'plain' : (['super' => 'bad', 'developer' => 'bad', 'office_head' => 'warn', 'hr_head' => 'warn', 'admin' => 'ok', 'secretary' => '', 'temporary' => ''][$role] ?? 'plain');
    return '<span class="badge ' . $style . '">' . h(STAFF_ROLE_LABELS[$role] . ($expired ? ' (ended)' : '')) . '</span>';
}

function system_access_card(array $state, array $employee): void
{
    card('System access', 'employee-system-access');
    echo '<div class="card-body system-access">';
    system_access_body($state, $employee);
    echo '</div></section>';
}

/* The card's contents: the role, and the controls the viewer may use on it. Also shown in Settings › Roles & access. */
function system_access_body(array $state, array $employee): void
{
    $viewer = $state['user'];
    $empId = (int) $employee['id'];
    $access = employee_staff_role($empId);
    $role = $access['role'] ?? '';
    if (!$access) {
        echo '<p class="muted">No login yet. Give them one on their Personal Data Sheet, under <strong>Employment &amp; access → Employment &amp; sign-in</strong>, then choose their role.</p>';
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
        echo '<p class="muted">Inactive employees can’t sign in, so they have no access.</p>';
    } elseif ($role === 'office_head') {
        echo '<p class="muted">This role comes with the ' . h(OFFICE_HEAD_POSITION) . ' position and moves with it.</p>';
    } elseif ($isSelf) {
        echo '<p class="muted">You can’t change your own role.</p>';
    } elseif (!can_manage_roles($viewer)) {
        echo '<p class="muted">Only the Office Head or the HR Head can change roles.</p>';
    } elseif ($role === 'developer' && $level !== 'super') {
        echo '<p class="muted">Only the Super Admin can give or remove the Developer role.</p>';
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
            confirm_action('role.transfer', 'Transfer HR Head', 'Ask to make ' . employee_name($employee) . ' the HR Head? The Office Head has to approve it. Once approved you become an Admin and can no longer change roles.', ['empId' => $empId]);
        }
    }
    // Hand over Office Head: the Office Head, to an Admin or the HR Head; while the seat is empty, the Super Admin or a Developer.
    $seatEmpty = !office_head_employee();
    if (!$isSelf && $employee['status'] === 'Active' && in_array($role, OFFICE_HEAD_SUCCESSOR_ROLES, true)
        && ($level === 'office_head' || ($seatEmpty && in_array($level, ['super', 'developer'], true)))) office_handover_form($employee, $viewer);
    if ($isSelf && $level === 'office_head' && $role === 'office_head') office_handover_form($employee, $viewer, true);
    system_access_tips($level, $expired ? '' : $role, $isSelf, $employee['status'] === 'Active', $seatEmpty);
    $pending = pending_role_transfer();
    if ($pending && in_array($access['userId'], [$pending['fromUserId'], $pending['toUserId']], true)) role_transfer_notice($pending, $viewer);
    if ($access['history']) {
        echo '<details class="system-access-history"><summary>Role history</summary><ul>';
        foreach ($access['history'] as $change) {
            $to = STAFF_ROLE_LABELS[$change['to_role'] ?? ''];
            $from = STAFF_ROLE_LABELS[$change['from_role'] ?? ''];
            echo '<li><span>' . h($from . ' → ' . $to) . ($change['until_date'] ? ' (until ' . h((new DateTimeImmutable($change['until_date']))->format('M j, Y')) . ')' : '')
                . '</span><small>' . h((new DateTimeImmutable($change['changed_at']))->format('M j, Y g:i A') . ($change['by_name'] && (!$change['by_super'] || $level === 'super') ? ' · by ' . $change['by_name'] : (in_array('office_head', [$change['from_role'], $change['to_role']], true) ? ' · automatic, from the position' : ''))) . '</small></li>';
        }
        echo '</ul></details>';
    }
}

/* Active / Inactive with the button to change it: in Manage (Settings › Roles & access) and on the PDS. */
function employee_status_controls(array $state, array $employee): void
{
    $viewer = $state['user'];
    $id = (int) $employee['id'];
    $active = $employee['status'] === 'Active';
    $name = employee_name($employee);
    echo '<div class="employee-status-controls"><div class="system-access-current">' . ($active ? '<span class="badge ok">Active</span>' : '<span class="badge bad">Inactive</span>');
    if (!$active && $employee['endDate']) echo '<small>Left ' . h((new DateTimeImmutable($employee['endDate']))->format('M j, Y')) . ($employee['endReason'] ? ' · ' . h($employee['endReason']) : '') . '</small>';
    echo '</div>';
    if ($blocked = employee_status_blocked($viewer, $id, $active)) {
        // The button stays, but clicking it only shows why it can't be used.
        echo '<details class="employee-status-blocked"><summary class="btn' . ($active ? ' danger' : '') . '" aria-disabled="true">' . ($active ? 'Set as inactive' : 'Reactivate') . '</summary>'
            . '<p class="employee-status-warning" role="alert">' . icon('info', 15) . '<span>' . h($blocked) . '</span></p></details></div>';
        return;
    }
    if ($active) {
        echo '<details class="form-disclosure destructive-action" data-form-dialog="form"><summary class="btn danger">Set as inactive</summary>';
        post_form('employee.status', ['id' => $id, 'status' => 'Offboarded']);
        echo '<p class="employee-status-note">' . h($name) . ' is signed out and can’t sign in anymore. Any HR role and leave requests still waiting for approval are removed. Their other records are kept.</p>';
        echo '<label class="field"><span>Reason</span><select class="input" name="endReason" required><option value="">Choose…</option>';
        foreach (EMPLOYEE_END_REASONS as $reason) echo '<option>' . h($reason) . '</option>';
        echo '</select></label><label class="field"><span>Last working day</span><input class="input" type="date" name="endDate" value="' . h($state['today']) . '" max="' . h($state['today']) . '" required></label>';
        end_form('Set as inactive');
        echo '</details>';
    } else {
        confirm_action('employee.status', 'Reactivate', 'Make ' . $name . ' active again? If they have a login, their old username and password work again. They come back without an HR role.', ['id' => $id, 'status' => 'Active']);
    }
    echo '</div>';
}

/* Why the viewer can't change this person's status ('' when they can). The same rules as authorize_staff_action and act_employee_status. */
function employee_status_blocked(array $viewer, int $empId, bool $active): string
{
    if ($empId === (int) ($viewer['selfEmployeeId'] ?? 0)) return 'You can’t change your own status.';
    $level = staff_level($viewer);
    $role = employee_staff_role($empId)['role'] ?? '';
    if ($active && ($held = role_blocks_inactive($role))) return $held;
    if (!in_array($level, ['super', 'developer'], true) && $role !== '' && staff_rank($role) >= staff_rank($level)) return 'Only someone ranked above ' . STAFF_ROLE_LABELS[$role] . ' can change their status.';
    return '';
}

/* Settings › Roles & access: everyone's system access in one place. Each active employee is listed with their role
   from the highest position to the lowest; Manage opens the same controls as the System access card on their PDS. */
function roles_access_card(array $state): void
{
    $viewer = $state['user'];
    $super = staff_level($viewer) === 'super';
    card('Roles & access', 'settings-roles-card');
    echo '<p class="settings-card-description">Who can use the HR screens. Choose <strong>Manage</strong> to give, change or remove someone’s role. '
        . 'Each level manages only the levels below it, and nobody can approve their own requests.</p>';
    your_role_strip($state);
    roles_access_guide($viewer);
    if ($pending = pending_role_transfer()) role_transfer_notice($pending, $viewer);
    if (!office_head_employee()) { // the Office Head stepped down, resigned or retired, and nobody has been appointed yet
        $appoints = in_array(staff_level($viewer), ['super', 'developer'], true);
        echo '<div class="role-transfer-pending office-head-vacant"><p><strong>The Office Head seat is empty</strong><span>'
            . ($appoints ? 'Choose <strong>Manage</strong> on an Admin / HR or the HR Head, then <strong>Appoint as Office Head</strong>. They become the ' . h(OFFICE_HEAD_POSITION) . '.'
                : 'The Super Admin or a Developer appoints the next ' . h(OFFICE_HEAD_POSITION) . '. Until then, the HR Head manages roles.') . '</span></p></div>';
    }

    // Everyone with a role (the built-in admin only for itself) plus every employee, with or without a login.
    $people = [];
    foreach (staff_role_holders() as $r) {
        if ($r['standalone'] && (!$super || $r['role'] !== 'super')) continue;
        if ($r['empId']) $people[$r['empId']] = $r;
        else $people['u' . $r['userId']] = $r;
    }
    $logins = [];
    foreach (q("SELECT employee_id FROM users WHERE account_role = 'employee' AND employee_id IS NOT NULL")->fetchAll() as $u) $logins[(int) $u['employee_id']] = true;
    $byId = [];
    foreach ($state['employees'] as $e) {
        $byId[(int) $e['id']] = $e;
        if (isset($people[(int) $e['id']])) continue;
        $people[(int) $e['id']] = ['empId' => (int) $e['id'], 'name' => employee_name($e), 'title' => $e['title'], 'role' => isset($logins[(int) $e['id']]) ? '' : 'nologin',
            'until' => null, 'expired' => false, 'standalone' => false, 'username' => ''];
    }
    foreach ($people as &$p) { // Active, or Inactive: offboarded, no longer working in the office
        $e = $p['empId'] ? ($byId[$p['empId']] ?? null) : null;
        $p['active'] = !$e || $e['status'] === 'Active';
        $p['endDate'] = $e['endDate'] ?? null;
        $p['endReason'] = $e['endReason'] ?? null;
    }
    unset($p);
    $search = trim((string) ($_GET['accessQ'] ?? ''));
    $show = (string) ($_GET['accessShow'] ?? '');
    $status = (string) ($_GET['accessStatus'] ?? '');
    $rows = array_values(array_filter($people, function ($r) use ($search, $show, $status) {
        if ($status === '' && $search === '' && !$r['active']) return false; // a search finds people who left too
        if ($status === 'inactive' && $r['active']) return false;
        if ($search !== '' && mb_stripos($r['name'], $search) === false) return false;
        if ($show === 'roles') return !in_array($r['role'], ['', 'nologin'], true) || $r['expired'];
        if ($show === 'none') return in_array($r['role'], ['', 'nologin'], true) && !$r['expired'];
        return true;
    }));
    // Highest position first, as in Employees by position. The built-in administrator is on top, people who left are last.
    $order = array_flip(sort_positions_by_rank(array_values(array_unique(array_filter(array_map(function ($r) { return trim((string) $r['title']); }, $rows))))));
    $position = function (array $r) use ($order): int { return $r['standalone'] ? -1 : $order[trim((string) $r['title'])] ?? PHP_INT_MAX; };
    $rank = ['super' => 0, 'developer' => 0, 'office_head' => 1, 'hr_head' => 2, 'admin' => 3, 'secretary' => 4, 'temporary' => 5, '' => 6, 'nologin' => 7];
    usort($rows, function ($a, $b) use ($rank, $position) { return [!$a['active'], $position($a), $rank[$a['expired'] ? '' : $a['role']] ?? 6, $a['name']] <=> [!$b['active'], $position($b), $rank[$b['expired'] ? '' : $b['role']] ?? 6, $b['name']]; });

    echo '<form method="get" action="' . h(page_url('preferences')) . '" class="settings-access-filters" data-live-search="[data-access-count], #access-results, #access-dialogs" data-live-drop=".settings-access-dialog"><input type="hidden" name="tab" value="access">'
        . '<input class="input" type="search" name="accessQ" value="' . h($search) . '" placeholder="Search by name" aria-label="Search by name">'
        . '<select class="input" name="accessShow" aria-label="Show">';
    foreach (['' => 'Everyone', 'roles' => 'With a role', 'none' => 'Employee only'] as $value => $label) echo '<option value="' . h($value) . '"' . ($show === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><select class="input" name="accessStatus" aria-label="Status">';
    foreach (['' => 'Active', 'inactive' => 'Inactive', 'all' => 'Active and inactive'] as $value => $label) echo '<option value="' . h($value) . '"' . ($status === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    // The list follows the filters as you type (assets/js/live-search.js); the button is for browsers without JavaScript.
    echo '</select><noscript><button class="btn" type="submit">Filter</button></noscript>';
    echo '<a class="btn ghost" data-live-clear href="' . h(page_url('preferences', ['tab' => 'access'])) . '"' . ($search !== '' || $show !== '' || $status !== '' ? '' : ' hidden') . '>Clear</a>';
    $inactive = $status === 'inactive' ? 0 : count(array_filter($rows, function ($r) { return !$r['active']; }));
    echo '<span class="muted" role="status" data-access-count>' . count($rows) . ' ' . (count($rows) === 1 ? 'person' : 'people') . ($inactive ? ' (' . $inactive . ' inactive)' : '') . '</span></form>';

    echo '<div id="access-results"><div class="table-wrap"><table class="data settings-access-table"><thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Until</th><th scope="col" class="num"><span class="sr-only">Manage</span></th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="5"><div class="empty"><strong>No one matches</strong></div></td></tr>';
    $dialogs = [];
    foreach ($rows as $r) {
        $badge = $r['role'] === 'nologin' ? '<span class="muted">No login</span>' : ($r['role'] === '' ? '<span class="muted">Employee</span>' : staff_role_badge($r['role'], $r['expired']));
        $employee = $r['empId'] ? ($byId[$r['empId']] ?? null) : null;
        echo '<tr' . ($employee ? ' class="is-clickable" data-access-open="access-' . $r['empId'] . '"' : '') . '><td><span class="settings-access-person">' . person_avatar($r['name'], 'sm') . '<span><strong>' . h($r['name']) . '</strong>'
            . '<span class="sub">' . h($r['title'] ?: ($r['standalone'] ? 'Administrator account' : '')) . '</span>' . ($r['active'] ? '' : '<span class="badge bad settings-access-inactive-tag">Inactive</span>') . '</span></span></td><td>' . $badge . '</td><td>'
            . ($r['active'] ? '<span class="badge ok">Active</span>' : '<span class="badge bad">Inactive</span>' . ($r['endDate'] ? '<small class="settings-access-left">Left ' . h((new DateTimeImmutable($r['endDate']))->format('M j, Y')) . ($r['endReason'] ? ' · ' . h($r['endReason']) : '') . '</small>' : '')) . '</td><td>'
            . ($r['until'] ? h((new DateTimeImmutable($r['until']))->format('M j, Y')) : '<span class="muted">—</span>') . '</td><td class="num">';
        if ($employee) {
            echo '<button class="btn sm" type="button" data-access-open="access-' . $r['empId'] . '">Manage</button>';
            $dialogs[] = $employee;
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    echo '<p class="settings-card-description">Every approval, decline, edit and role change is recorded in the '
        . '<a href="' . h(page_url('system-log', ['category' => 'Roles'])) . '">System log</a>.</p>';
    echo '</section>';

    echo '<div id="access-dialogs">';
    foreach ($dialogs as $employee) {
        $id = 'access-' . (int) $employee['id'];
        echo '<dialog class="modal sign-out-dialog settings-access-dialog" id="' . $id . '" aria-labelledby="' . $id . '-title">'
            . '<div class="modal-head"><div><span class="settings-access-kicker">SYSTEM ACCESS</span><h2 id="' . $id . '-title">' . h(employee_name($employee)) . '</h2><p class="muted">' . h($employee['title']) . '</p></div>'
            . '<form method="dialog"><button class="sq" type="submit" aria-label="Close">' . icon('x', 14) . '</button></form></div><div class="modal-body">';
        system_access_body($state, $employee);
        echo '<div class="settings-access-status"><h3>Account status</h3>';
        employee_status_controls($state, $employee);
        echo '</div><p class="settings-access-pds"><a href="' . h(page_url('pds', ['id' => $employee['id'], 'tab' => 'record'])) . '">Open their Personal Data Sheet</a></p></div></dialog>';
    }
    echo '</div>';
    echo '<script>document.addEventListener("click", function (event) {'
        . ' var trigger = event.target.closest("[data-access-open]"); if (!trigger) return;'
        . ' if (trigger.tagName === "TR" && event.target.closest("a, button, input, select, summary, form")) return;'
        . ' var dialog = document.getElementById(trigger.dataset.accessOpen); if (!dialog) return;'
        . ' if (dialog.parentElement !== document.body) document.body.append(dialog);'  // out of the tab panel, so it shows above everything
        . ' dialog.showModal(); });</script>';
}

/* A waiting HR Head transfer: approve / decline for the Office Head, cancel for the HR Head. */
function role_transfer_notice(array $pending, ?array $viewer): void
{
    $level = $viewer ? staff_level($viewer) : '';
    $when = (new DateTimeImmutable($pending['requestedAt']))->format('M j, Y g:i A');
    echo '<div class="role-transfer-pending"><p><strong>HR Head transfer waiting for approval</strong>'
        . '<span>' . h($pending['fromName']) . ' → ' . h($pending['toName']) . ' · asked ' . h($when) . '</span></p><div class="role-transfer-actions">';
    if (in_array($level, ['super', 'developer', 'office_head'], true)) {
        confirm_action('role.transfer.decide', 'Approve', 'Make ' . $pending['toName'] . ' the HR Head? ' . $pending['fromName'] . ' becomes an Admin.', ['id' => $pending['id'], 'status' => 'approved']);
        confirm_action('role.transfer.decide', 'Decline', 'Decline this transfer? ' . $pending['fromName'] . ' stays HR Head.', ['id' => $pending['id'], 'status' => 'rejected']);
    } elseif ($viewer && $pending['fromUserId'] === (int) $viewer['id']) {
        confirm_action('role.transfer.cancel', 'Cancel transfer', 'Cancel your request to make ' . $pending['toName'] . ' the HR Head?');
        echo '<small class="muted">Waiting for the Office Head.</small>';
    } else {
        echo '<small class="muted">Waiting for the Office Head.</small>';
    }
    echo '</div></div>';
}
/* Hand over Office Head (the Office Head, to an Admin or the HR Head; or the Super Admin / a Developer while the seat
   is empty), or, with $stepDown, the Office Head giving up the role without a successor. */
function office_handover_form(array $employee, array $viewer, bool $stepDown = false): void
{
    $outgoing = office_head_employee();
    $isOutgoing = $outgoing && (int) $outgoing['id'] === (int) ($viewer['selfEmployeeId'] ?? 0);
    $name = employee_name($employee);
    echo '<details class="form-disclosure' . ($stepDown ? ' destructive-action' : '') . '" data-form-dialog="form"><summary class="btn' . ($stepDown ? ' danger' : '') . '">' . ($stepDown ? 'Step down as Office Head' : ($outgoing ? 'Hand over Office Head' : 'Appoint as Office Head')) . '</summary>';
    if ($stepDown) {
        post_form('role.office.stepdown');
        echo '<p>You give up the ' . h(OFFICE_HEAD_POSITION) . ' position and the Office Head role without naming a successor. The seat stays empty until the Super Admin or a Developer appoints the next Office Head.</p>';
    } else {
        post_form('role.office.handover', ['empId' => (int) $employee['id']]);
        echo '<p>' . h($name) . ' becomes the ' . h(OFFICE_HEAD_POSITION) . ' and the Office Head, with every power that comes with it.</p>';
    }
    if ($outgoing) {
        $positions = array_keys(employee_position_options()[$outgoing['emp_type']] ?? []);
        $positions = array_values(array_filter($positions, function ($p) { return $p !== OFFICE_HEAD_POSITION; }));
        $who = $isOutgoing ? 'you' : employee_name_of($outgoing);
        echo '<label class="field"><span>' . h($isOutgoing ? ($stepDown ? 'After stepping down, you' : 'After the handover, you') : 'After the handover, ' . $who) . '</span><select class="input" name="nextPosition" data-handover-next required>';
        echo '<option value="">Choose…</option><option value="__leave__">' . h($isOutgoing ? 'Leave the office (retire or resign)' : 'Leaves the office (retire or resign)') . '</option>';
        echo '<optgroup label="' . h($isOutgoing ? 'Stay, in this position' : 'Stays, in this position') . '">';
        foreach ($positions as $p) echo '<option value="' . h($p) . '">' . h($p) . '</option>';
        echo '</optgroup></select></label>';
        echo '<div data-handover-leave hidden>';
        field('lastDay', 'Last working day', date('Y-m-d'), 'date', false);
        echo '</div>';
        echo '<p class="hint">' . h($isOutgoing ? 'You lose the Office Head role straight away and keep only your own records.' : $who . ' loses the Office Head role straight away.') . '</p>';
    }
    end_form($stepDown ? 'Step down' : ($outgoing ? 'Hand over' : 'Appoint'));
    echo '</details>';
}

/* Settings › Roles & access: the viewer's own role, and Step down to give it up. The Office Head steps down
   with the position form (another position, or leaving the office); everyone else picks what they keep. */
function your_role_strip(array $state): void
{
    $viewer = $state['user'];
    $level = staff_level($viewer);
    $self = (int) ($viewer['selfEmployeeId'] ?? 0);
    if (!$self || $level === '' || $level === 'super') return;
    $employee = null;
    foreach ($state['employees'] as $e) if ((int) $e['id'] === $self) { $employee = $e; break; }
    if (!$employee) return;
    echo '<div class="settings-your-role"><div><span class="settings-access-kicker">YOUR ROLE</span>' . staff_role_badge($level)
        . (!empty($viewer['staffRoleUntil']) ? ' <small class="muted">until ' . h((new DateTimeImmutable($viewer['staffRoleUntil']))->format('M j, Y')) . '</small>' : '') . '</div>';
    if ($level === 'office_head') {
        office_handover_form($employee, $viewer, true);
    } elseif (isset(SELF_STEPDOWN_TO[$level])) {
        $keep = SELF_STEPDOWN_TO[$level];
        echo '<details class="form-disclosure destructive-action" data-form-dialog="form"><summary class="btn danger">Step down</summary>';
        post_form('role.stepdown');
        echo '<p>You give up the ' . h(STAFF_ROLE_LABELS[$level]) . ' role straight away.' . ($level === 'hr_head' ? ' The HR Head seat stays empty until the Office Head, the Super Admin or a Developer gives it to someone.' : '') . '</p>';
        if (count($keep) > 1) {
            echo '<label class="field"><span>After stepping down, you keep</span><select class="input" name="role" required>';
            foreach ($keep as $role) echo '<option value="' . h($role) . '">' . h($role === '' ? 'Employee access only (your own records)' : STAFF_ROLE_LABELS[$role] . ' access') . '</option>';
            echo '</select></label>';
        } else {
            echo '<input type="hidden" name="role" value=""><p class="hint">You keep employee access: your own records only.</p>';
        }
        end_form('Step down');
        echo '</details>';
    }
    echo '</div>';
}

/* Plain-language tips under the System access controls: what the viewer can do next with this person,
   and why a button they might expect isn't there. At most two, the most useful first. */
function system_access_tips(string $viewerLevel, string $role, bool $isSelf, bool $active, bool $seatEmpty): void
{
    $tips = [];
    $canChange = can_manage_roles(['accountRole' => 'admin', 'staffRole' => $viewerLevel, 'isSuper' => $viewerLevel === 'super']);
    if (!$active) {
        $tips[] = 'They left the office, so they can’t sign in. To give them access again, choose <strong>Reactivate</strong> first.';
    } elseif ($isSelf) {
        if (!in_array($viewerLevel, ['super', 'office_head', ''], true)) $tips[] = 'To give up your role, use <strong>Step down</strong> under <strong>Your role</strong> at the top of Roles &amp; access.';
    } else {
        $successor = in_array($role, OFFICE_HEAD_SUCCESSOR_ROLES, true);
        if ($viewerLevel === 'hr_head' && $role !== 'admin' && in_array($role, ['', 'secretary', 'temporary'], true)) {
            $tips[] = 'Want them to take over as <strong>HR Head</strong>? First use <strong>Change role</strong> to make them <strong>Admin / HR</strong>. Open this again and <strong>Transfer HR Head</strong> appears. The Office Head approves it.';
        } elseif ($viewerLevel === 'hr_head' && $role === 'admin') {
            $tips[] = '<strong>Transfer HR Head</strong> asks the Office Head to make them the HR Head. Once it’s approved, you become an Admin / HR.';
        }
        if ($viewerLevel === 'office_head' || ($seatEmpty && in_array($viewerLevel, ['super', 'developer'], true))) {
            $verb = $viewerLevel === 'office_head' ? 'hand the Office Head role to them' : 'appoint them as Office Head';
            if (!$successor && $role !== 'office_head' && $role !== 'developer') {
                $tips[] = 'To ' . $verb . ', first use <strong>Change role</strong> to make them <strong>Admin / HR</strong>. The button then appears here.';
            } elseif ($successor && $viewerLevel === 'office_head') {
                $tips[] = '<strong>Hand over Office Head</strong> makes them the ' . h(OFFICE_HEAD_POSITION) . '. You then choose your next position, or that you’re leaving the office.';
            }
        } elseif ($successor && in_array($viewerLevel, ['super', 'developer'], true)) {
            $tips[] = 'Only the Office Head hands over the Office Head role. You can appoint one only while the seat is empty.';
        }
        if ($canChange && $role === '' && count($tips) < 2) {
            $tips[] = 'For OJT trainees or short-term help, choose <strong>Temporary access</strong> with an end date. It switches off by itself.';
        }
    }
    foreach (array_slice($tips, 0, 2) as $tip) echo '<div class="system-access-tip">' . icon('info', 15) . '<p>' . $tip . '</p></div>';
}

/* Settings › Roles & access: a short how-to for people new to the system, folded away until opened.
   Only the tasks the viewer can do. */
function roles_access_guide(array $viewer): void
{
    $level = staff_level($viewer);
    $steps = [];
    if (can_manage_roles($viewer)) {
        $steps[] = ['Give someone HR access', 'Find them in the list and choose <strong>Manage</strong> → <strong>Change role</strong>. Pick a role, then <strong>Save role</strong>. The list under the role explains what each one can do.'];
        $steps[] = ['OJT trainees or short-term help', 'Choose <strong>Temporary access</strong> and the day it ends. It switches off by itself after that day.'];
        $steps[] = ['Take away someone’s access', '<strong>Manage</strong> → <strong>Change role</strong> → <strong>Employee only</strong>. They keep their own records.'];
    }
    if ($level === 'hr_head') $steps[] = ['Hand over HR Head', 'The new HR Head must be <strong>Admin / HR</strong> first. Then <strong>Manage</strong> → <strong>Transfer HR Head</strong>. The Office Head approves it, and you become an Admin / HR.'];
    if ($level === 'office_head') $steps[] = ['Hand over Office Head', 'Your successor must be <strong>Admin / HR</strong> or the HR Head. <strong>Manage</strong> on them → <strong>Hand over Office Head</strong>, then choose your next position or that you’re leaving.'];
    if (in_array($level, ['super', 'developer'], true)) $steps[] = ['When the Office Head seat is empty', 'Choose <strong>Manage</strong> on an Admin / HR or the HR Head → <strong>Appoint as Office Head</strong>. While someone holds the seat, only they can hand it over.'];
    if ($level !== 'super') $steps[] = ['Give up your own role or resign', 'Use <strong>Step down</strong> under <strong>Your role</strong> above.' . ($level === 'office_head' ? ' Choose <strong>Leave the office</strong> if you’re resigning or retiring; the seat stays empty until someone is appointed.' : '')];
    $steps[] = ['Someone has “No login”', 'They can’t sign in yet. Open their Personal Data Sheet → <strong>Employment &amp; access</strong> and give them a login, then come back to choose their role.'];
    $steps[] = ['Someone’s contract ended or they left', '<strong>Manage</strong> → <strong>Set as inactive</strong>, then the reason and their last working day. They can’t sign in anymore, but their records are kept. The Office Head, the HR Head and Developers give up their role first.'];
    $steps[] = ['Someone came back', 'Set the status filter to <strong>Inactive</strong>, then <strong>Manage</strong> → <strong>Reactivate</strong>. Give them a role again if they need one.'];
    echo '<details class="settings-access-guide"><summary>' . icon('help', 16) . '<span><strong>How do I…?</strong> A quick guide to roles and access</span>' . icon('chevDown', 14) . '</summary><ol>';
    foreach ($steps as [$title, $text]) echo '<li><strong class="guide-title">' . h($title) . '</strong><span>' . $text . '</span></li>';
    echo '</ol></details>';
}
