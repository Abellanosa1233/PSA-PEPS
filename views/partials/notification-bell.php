<?php
/* The top bar's notification bell: what it lists and its number. Used by the page layout (views/layouts/site.php)
   and by the live check "notifications-live" (index.php), which re-renders it every so often so the number and the
   list stay current without reloading the page. */

/* Everything the bell (and the sidebar's request counts) show for this person. */
function notification_data(array $state, array $user): array
{
    $isAdmin = is_admin($user);
    $documentRole = $isAdmin && is_document_role($user); // Secretary / Temporary access: COE and SO pages only
    $staffLevel = staff_level($user);
    // HR is notified of every pending request (but not their own, which someone else decides); a supervising
    // employee only of their direct reports' requests. Secretary / Temporary access decide nothing.
    $ownToo = decides_own_requests($user); // the Office Head decides, and hears of, their own requests too
    $needsDecision = function ($item) use ($isAdmin, $user, $documentRole, $ownToo) {
        if ($item['status'] !== 'pending' || $documentRole) return false;
        return $isAdmin ? $ownToo || $item['empId'] !== ($user['selfEmployeeId'] ?? null) : $item['empId'] !== $user['employeeId'];
    };
    $pendingLeaves = array_filter($state['leaves'] ?? [], $needsDecision);
    $pendingEmployeeRequests = array_filter($state['employeeRequests'] ?? [], function ($item) use ($needsDecision) {
        return $item['type'] !== 'coe' && $needsDecision($item);
    });
    // Attendance corrections are decided by HR only.
    $pendingCorrections = $isAdmin && !$documentRole ? array_filter($state['corrections'] ?? [], function ($c) use ($user, $ownToo) { return $c['status'] === 'pending' && empty($c['requestId']) && ($ownToo || $c['empId'] !== ($user['selfEmployeeId'] ?? null)); }) : []; // sent as an HR request: handled in HR requests only
    $pendingCount = count($pendingLeaves) + count($pendingEmployeeRequests) + count($pendingCorrections);
    // Special Orders the secretary still has to generate or get signed.
    $openSpecialOrders = $isAdmin ? count(array_filter($state['employeeRequests'] ?? [], function ($r) {
        return $r['type'] === 'special_order' && $r['groupId'] === null && in_array(special_order_stage($r), ['requested', 'for_signature'], true);
    })) : 0;
    $employeesById = array_column($state['employees'] ?? [], null, 'id');
    $notifications = [];
    foreach ($pendingLeaves as $leave) $notifications[] = ['leave', $leave];
    foreach ($pendingEmployeeRequests as $request) $notifications[] = ['request', $request];
    foreach ($pendingCorrections as $correction) $notifications[] = ['correction', $correction + ['start' => $correction['date']]];
    // An HR Head transfer waits for the Office Head.
    if ($isAdmin && in_array($staffLevel, ['super', 'office_head'], true) && ($transfer = pending_role_transfer())) {
        array_unshift($notifications, ['transfer', ['empId' => $transfer['toEmpId'], 'start' => substr($transfer['requestedAt'], 0, 10), 'from' => $transfer['fromName']]]);
        $pendingCount++;
    }
    $notifications = array_slice($notifications, 0, 8);
    // New calendar events reach everyone (calendar_event_updates); an employee also hears of their own requests.
    $myUpdates = $isAdmin ? calendar_event_updates(true, (int) $user['id']) : employee_updates($state, (int) $user['employeeId']);
    // Contact HR: employees hear when HR replied; HR sees what's waiting for them.
    $hrWaiting = 0;
    $hrReplied = 0; // employee: requests HR replied to that they haven't opened
    if (!$isAdmin) {
        $hrReplied = count(hr_request_unseen((int) $user['id']));
        foreach (array_reverse(hr_request_unseen((int) $user['id'])) as $r) {
            array_unshift($myUpdates, ['ok' => true, 'title' => 'HR replied to your request', 'detail' => $r['subject'], 'href' => page_url('contact-hr', ['id' => $r['id']]), 'icon' => 'inbox']);
        }
    } elseif (has_full_hr_access($user)) {
        // New requests nobody has accepted, and replies on the ones this person handles.
        $waiting = hr_request_waiting($user);
        $hrWaiting = count($waiting);
        foreach (array_slice($waiting, 0, 5) as $r) {
            $mine = hr_request_assignee($r) === (int) $user['id'];
            $myUpdates[] = ['ok' => true, 'class' => 'is-warn', 'title' => hr_request_name($r) . ' · ' . ($mine ? 'replied to your request' : 'new HR request'), 'detail' => $r['subject'], 'href' => page_url('hr-requests', ['id' => $r['id']]), 'icon' => 'inbox'];
        }
    }
    $reviewPage = $isAdmin ? 'time-off' : 'supervisor';
    $reviewQuery = $isAdmin ? ['status' => 'pending'] : [];
    return compact('isAdmin', 'documentRole', 'staffLevel', 'pendingLeaves', 'pendingEmployeeRequests', 'pendingCorrections',
        'pendingCount', 'openSpecialOrders', 'employeesById', 'notifications', 'myUpdates', 'hrWaiting', 'hrReplied', 'reviewPage', 'reviewQuery');
}

/* The bell's button and its list (the inside of <details class="web-notifications-wrap">). */
function notification_bell(array $d): void
{
    extract($d);
?>
<summary class="icon-btn web-bell" id="notification-bell" aria-label="Notifications<?= $pendingCount ? ', ' . $pendingCount . ' pending' : '' ?><?= $myUpdates ? ', ' . count($myUpdates) . ' update' . (count($myUpdates) === 1 ? '' : 's') : '' ?>" aria-haspopup="true" aria-expanded="false">
    <?= icon('bell') ?><?php $bellCount = $pendingCount + count($myUpdates); if ($bellCount): ?><span class="icon-count" aria-hidden="true"><?= $bellCount > 99 ? '99+' : $bellCount ?></span><?php endif; ?>
</summary>
<div class="popover notification-popover" id="notification-popover">
    <div class="notification-popover-head"><strong>Notifications</strong><?php if ($pendingCount): ?><span class="pill"><?= $pendingCount ?> pending</span><?php elseif ($myUpdates): ?><span class="pill"><?= count($myUpdates) ?> new</span><?php endif; ?></div>
    <?php foreach ($myUpdates as $u): ?>
        <a class="notification-item <?= $u['class'] ?? ($u['ok'] ? 'is-ok' : 'is-bad') ?>" href="<?= h($u['href'] ?? page_url('my-time-off')) ?>">
            <span class="avatar sm notification-status"><?= icon($u['icon'] ?? ($u['ok'] ? 'check' : 'x'), 14) ?></span>
            <span><strong><?= h($u['title']) ?></strong><small><?= h($u['detail']) ?></small></span>
        </a>
    <?php endforeach; ?>
    <?php if ($notifications): ?>
        <?php foreach ($notifications as [$kind, $item]):
            $employee = $employeesById[$item['empId']] ?? null;
            $name = $employee ? employee_name($employee) : 'Former employee';
            $label = $kind === 'transfer' ? 'To become HR Head (from ' . $item['from'] . ') · needs your approval' : ($kind === 'leave' ? 'Requested ' . strtolower($item['type'])
                : ($kind === 'correction' ? 'Attendance correction' : employee_request_label($item['type']) . ' · ' . $item['purpose']));
        ?>
            <a class="notification-item is-warn" href="<?= h($kind === 'transfer' ? page_url('preferences') : ($kind === 'correction' ? page_url('attendance')
                : ($kind === 'request' && $isAdmin && $item['type'] === 'special_order' ? special_order_link($item)
                : ($kind === 'request' && $isAdmin ? page_url('time-off', ['section' => 'employee']) : page_url($reviewPage, $reviewQuery))))) ?>">
                <span class="avatar sm notification-status"><?= h(initials($name)) ?></span>
                <span><strong><?= h($name) ?></strong><small><?= h($label) ?> · <?= h($item['start']) ?></small></span>
            </a>
        <?php endforeach; ?>
        <a class="notification-footer" href="<?= h(page_url($reviewPage, $reviewQuery)) ?>">Review pending requests</a>
    <?php elseif (!$myUpdates): ?>
        <div class="notification-empty"><?= icon('check', 18) ?><strong>No pending notifications</strong><span>There are no new notifications.</span></div>
    <?php endif; ?>
</div>
<?php
}
