<?php
/* The top bar's notification bell: what it lists and its number. Used by the page layout (views/layouts/site.php)
   and by the live check "notifications-live" (index.php), which re-renders it every so often so the number and the
   list stay current without reloading the page.
   Someone with a role works in two workspaces (HR and My workspace) with one account, so their bell lists both:
   in each workspace it adds the other one's notifications, marked "HR" or "Personal", and opening one switches
   to the workspace it belongs to (?workspace=, index.php). */

/* Read notifications: each bell item has a key (what it is, and its version: a request's decision, an HR edit's
   time…), and opening it, or "Mark all as read", stores the key for the account. The bell's number counts only
   unread ones; read ones stay in the list, dimmed, until they age out. */
function ensure_notification_reads(): void
{
    static $checked = false;
    if ($checked) return;
    // Check first: CREATE TABLE would silently commit an open transaction.
    if (!db_table_exists('notification_reads')) db()->exec("CREATE TABLE notification_reads (
        user_id INT NOT NULL, item_key VARCHAR(120) NOT NULL, read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, item_key), INDEX idx_notification_read_at (read_at),
        CONSTRAINT fk_notification_read_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $checked = true;
}

/* [key => true] for this account's read notifications. */
function notification_read_keys(int $userId): array
{
    if (!db_table_exists('notification_reads')) return [];
    return array_fill_keys(q('SELECT item_key FROM notification_reads WHERE user_id = ?', [$userId])->fetchAll(PDO::FETCH_COLUMN), true);
}

/* Marks these keys read (the live route "notification-read", index.php). Items age out of the bell in weeks, so
   reads older than 90 days are cleared now and then. */
function notification_mark_read(int $userId, array $keys): void
{
    ensure_notification_reads();
    foreach (array_slice(array_unique(array_filter(array_map('strval', $keys))), 0, 100) as $key) {
        if (strlen($key) <= 120) q('INSERT IGNORE INTO notification_reads (user_id, item_key) VALUES (?, ?)', [$userId, $key]);
    }
    if (random_int(1, 50) === 1) q('DELETE FROM notification_reads WHERE read_at < NOW() - INTERVAL 90 DAY');
}

/* Everything the bell (and the sidebar's request counts) show for this person. $withOther: also the other
   workspace's notifications, for someone with a role. */
function notification_data(array $state, array $user, bool $withOther = true): array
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
    $pendingEmployeeRequests = array_filter($state['employeeRequests'] ?? [], function ($item) use ($needsDecision, $isAdmin) {
        // Special Orders: nobody hears of one before the employee sends it; then it waits for the Secretary's review (below).
        if ($item['type'] === 'special_order' && ($isAdmin || special_order_unsent($item))) return false;
        return $item['type'] !== 'coe' && $needsDecision($item);
    });
    // Attendance corrections are decided by HR only.
    $pendingCorrections = $isAdmin && !$documentRole ? array_filter($state['corrections'] ?? [], function ($c) use ($user, $ownToo) { return $c['status'] === 'pending' && empty($c['requestId']) && ($ownToo || $c['empId'] !== ($user['selfEmployeeId'] ?? null)); }) : []; // sent as an HR request: handled in HR requests only
    $pendingCount = count($pendingLeaves) + count($pendingEmployeeRequests) + count($pendingCorrections);
    // Special Orders the Secretary still has to review or get signed.
    $openSpecialOrders = $isAdmin ? count(array_filter($state['employeeRequests'] ?? [], function ($r) {
        return $r['type'] === 'special_order' && $r['groupId'] === null && in_array(special_order_stage($r), ['for_review', 'for_signature'], true);
    })) : 0;
    // COE requests not sent yet: the ones listed on HR's Certificate of Employment page.
    $openCoeRequests = $isAdmin ? count(array_filter($state['employeeRequests'] ?? [], function ($r) { return $r['type'] === 'coe' && empty($r['coeDocumentId']); })) : 0;
    $employeesById = array_column($state['employees'] ?? [], null, 'id');
    $notifications = [];
    // Each with 'when' (when it was filed), so the bell lists the newest first.
    foreach ($pendingLeaves as $leave) $notifications[] = ['leave', $leave + ['when' => (string) ($leave['createdAt'] ?? '')]];
    foreach ($pendingEmployeeRequests as $request) $notifications[] = ['request', $request + ['when' => (string) ($request['createdAt'] ?? '')]];
    foreach ($pendingCorrections as $correction) $notifications[] = ['correction', $correction + ['start' => $correction['date'], 'when' => (string) ($correction['createdAt'] ?? '')]];
    // An HR Head transfer waits for the Office Head.
    if ($isAdmin && in_array($staffLevel, ['super', 'developer', 'office_head'], true) && ($transfer = pending_role_transfer())) {
        $notifications[] = ['transfer', ['empId' => $transfer['toEmpId'], 'start' => substr($transfer['requestedAt'], 0, 10), 'from' => $transfer['fromName'], 'when' => (string) $transfer['requestedAt']]];
        $pendingCount++;
    }
    usort($notifications, function ($a, $b) { return strcmp($b[1]['when'], $a[1]['when']); });
    // New calendar events reach everyone (calendar_event_updates); an employee also hears of their own requests.
    $myUpdates = $isAdmin ? calendar_event_updates(true, (int) $user['id']) : employee_updates($state, (int) $user['employeeId']);
    // The Secretary, and the roles that stand in, hear of each Special Order sent for review.
    if ($isAdmin && document_view_only($user) === '') {
        foreach ($state['employeeRequests'] ?? [] as $r) {
            if ($r['type'] !== 'special_order' || $r['groupId'] !== null || special_order_stage($r) !== 'for_review') continue;
            $who = $employeesById[$r['empId']] ?? null;
            $sentAt = (string) ($r['submittedAt'] ?: $r['generatedAt']);
            $myUpdates[] = ['ok' => true, 'class' => 'is-warn', 'title' => ($who ? employee_name($who) : 'Former employee') . ' · SO ready to review', 'detail' => $r['purpose'] . ' · ' . date('M j', strtotime($sentAt)),
                'href' => special_order_link($r), 'icon' => 'file', 'when' => $sentAt, 'key' => 'so-review:' . $r['id'] . ':' . $sentAt];
        }
    }
    // Contact HR: employees hear when HR replied; HR sees what's waiting for them.
    $hrWaiting = 0;
    $hrReplied = 0; // employee: requests HR replied to that they haven't opened
    if (!$isAdmin) {
        $hrReplied = count(hr_request_unseen((int) $user['id']));
        foreach (array_reverse(hr_request_unseen((int) $user['id'])) as $r) {
            array_unshift($myUpdates, ['ok' => true, 'title' => 'HR replied to your request', 'detail' => $r['subject'], 'href' => page_url('contact-hr', ['id' => $r['id']]), 'icon' => 'inbox', 'when' => (string) $r['updated_at'], 'key' => 'hr-reply:' . $r['id'] . ':' . $r['updated_at']]);
        }
    } elseif (has_full_hr_access($user)) {
        // New requests nobody has accepted, and replies on the ones this person handles.
        $waiting = hr_request_waiting($user);
        $hrWaiting = count($waiting);
        foreach (array_slice($waiting, 0, 5) as $r) {
            $mine = hr_request_assignee($r) === (int) $user['id'];
            $myUpdates[] = ['ok' => true, 'class' => 'is-warn', 'title' => hr_request_name($r) . ' · ' . ($mine ? 'replied to your request' : 'new HR request'), 'detail' => $r['subject'], 'href' => page_url('hr-requests', ['id' => $r['id']]), 'when' => (string) ($r['updated_at'] ?? ''), 'icon' => 'inbox', 'key' => 'hr-waiting:' . $r['id'] . ':' . $r['updated_at']];
        }
        // Employees who changed their own details (api/lib/record-changes.php), with what they changed.
        foreach (record_changes_self_edits((int) $user['id'], '-14 days', 8) as $c) {
            $pending = $c['status'] === 'pending'; // waits for HR to ask the employee and confirm
            $myUpdates[] = ['ok' => true, 'class' => $c['reviewedAt'] ? 'is-ok' : 'is-warn', 'title' => $c['employeeName'] . ($pending ? ' edited their details · confirm with them' : ' updated their details'),
                'detail' => record_change_fields_text($c) . ' · ' . date('M j', strtotime($c['createdAt'])), 'href' => page_url('record-change', ['id' => $c['id']]),
                'icon' => 'user', 'when' => (string) $c['createdAt'], 'key' => 'record-self:' . $c['id']];
        }
    }
    $reviewPage = $isAdmin ? 'time-off' : 'supervisor';
    $reviewQuery = $isAdmin ? ['status' => 'pending'] : [];

    // The bell's list, each item ready to show: [title, detail, href, class, icon or avatar, key].
    $entries = [];
    foreach ($myUpdates as $u) {
        $entries[] = ['title' => $u['title'], 'detail' => $u['detail'], 'href' => $u['href'] ?? page_url('my-time-off'),
            'class' => $u['class'] ?? ($u['ok'] ? 'is-ok' : 'is-bad'), 'icon' => $u['icon'] ?? ($u['ok'] ? 'check' : 'x'), 'calendar' => !empty($u['calendar']),
            'key' => $u['key'] ?? ('update:' . md5($u['title'] . '|' . $u['detail'])), 'when' => (string) ($u['when'] ?? '')];
    }
    // Pending requests: the 8 newest (the rest are on the review page).
    $notifications = array_slice($notifications, 0, 8);
    foreach ($notifications as [$kind, $item]) {
        $employee = $employeesById[$item['empId']] ?? null;
        $name = $employee ? employee_name($employee) : 'Former employee';
        $label = $kind === 'transfer' ? 'To become HR Head (from ' . $item['from'] . ') · needs your approval' : ($kind === 'leave' ? 'Requested ' . strtolower($item['type'])
            : ($kind === 'correction' ? 'Attendance correction' : employee_request_label($item['type']) . ' · ' . $item['purpose']));
        $href = $kind === 'transfer' ? page_url('preferences') : ($kind === 'correction' ? page_url('attendance')
            : ($kind === 'request' && $isAdmin && $item['type'] === 'special_order' ? special_order_link($item)
            : ($kind === 'request' && $isAdmin ? page_url('special-orders') : page_url($reviewPage, $reviewQuery))));
        $key = $kind === 'transfer' ? 'transfer:' . $item['empId'] . ':' . $item['start'] : 'pending:' . $kind . ':' . ($item['id'] ?? '');
        $entries[] = ['title' => $name, 'detail' => $label . ' · ' . $item['start'], 'href' => $href, 'class' => 'is-warn', 'avatar' => initials($name), 'calendar' => false, 'key' => $key, 'when' => $item['when']];
    }
    // One list, newest first, whatever kind each item is.
    usort($entries, function ($a, $b) { return strcmp($b['when'], $a['when']); });
    // Read or not (notification_read_keys); the bell counts the unread ones. Pending requests show the first 8.
    $read = notification_read_keys((int) $user['id']);
    foreach ($entries as &$e) $e['read'] = isset($read[$e['key']]);
    unset($e);
    $bellCount = count(array_filter($entries, function ($e) { return !$e['read']; }));
    $footer = $notifications ? page_url($reviewPage, $reviewQuery) : '';

    // The other workspace (someone with a role): their own requests and HR's replies while in HR, or HR's work
    // while in My workspace. Calendar events are already in this workspace's list.
    $other = [];
    $selfEmp = (int) ($user['selfEmployeeId'] ?? 0);
    if ($withOther && !empty($user['staffRole']) && $selfEmp) {
        $toWorkspace = $isAdmin ? 'self' : 'hr';
        if ($isAdmin) {
            $mine = employee_updates($state, $selfEmp, false); // HR's state has everyone's requests, theirs included
            foreach (array_reverse(hr_request_unseen((int) $user['id'])) as $r) {
                array_unshift($mine, ['ok' => true, 'title' => 'HR replied to your request', 'detail' => $r['subject'], 'href' => page_url('contact-hr', ['id' => $r['id']]), 'icon' => 'inbox', 'when' => (string) $r['updated_at'], 'key' => 'hr-reply:' . $r['id'] . ':' . $r['updated_at']]);
            }
            foreach ($mine as $u) {
                $k = $u['key'] ?? ('update:' . md5($u['title'] . '|' . $u['detail']));
                $other[] = ['title' => $u['title'], 'detail' => $u['detail'], 'href' => $u['href'] ?? page_url('my-time-off'),
                    'class' => $u['class'] ?? ($u['ok'] ? 'is-ok' : 'is-bad'), 'icon' => $u['icon'] ?? ($u['ok'] ? 'check' : 'x'), 'calendar' => false,
                    'key' => $k, 'read' => isset($read[$k]), 'when' => (string) ($u['when'] ?? '')];
            }
            usort($other, function ($a, $b) { return strcmp($b['when'], $a['when']); });
        } else {
            $hrUser = ['accountRole' => 'admin', 'employeeId' => null, 'workspace' => 'hr', 'hasTeam' => false] + $user;
            $hr = notification_data(build_state($hrUser), $hrUser, false);
            $other = array_values(array_filter($hr['entries'], function ($e) { return !$e['calendar']; }));
        }
        foreach ($other as &$e) {
            $e['href'] .= (strpos($e['href'], '?') === false ? '?' : '&') . 'workspace=' . $toWorkspace;
            $e['tag'] = $toWorkspace === 'hr' ? 'HR' : 'Personal';
        }
        unset($e);
        $bellCount += count(array_filter($other, function ($e) { return !$e['read']; }));
    }
    return compact('isAdmin', 'documentRole', 'staffLevel', 'pendingLeaves', 'pendingEmployeeRequests', 'pendingCorrections',
        'pendingCount', 'openSpecialOrders', 'openCoeRequests', 'employeesById', 'notifications', 'myUpdates', 'hrWaiting', 'hrReplied', 'reviewPage', 'reviewQuery',
        'entries', 'other', 'bellCount', 'footer');
}

/* The bell's button and its list (the inside of <details class="web-notifications-wrap">). */
function notification_bell(array $d): void
{
    $item = function (array $e): void { ?>
        <a class="notification-item <?= h($e['class']) ?><?= $e['read'] ? ' is-read' : '' ?>" href="<?= h($e['href']) ?>" data-notification-key="<?= h($e['key']) ?>">
            <span class="avatar sm notification-status"><?= isset($e['avatar']) ? h($e['avatar']) : icon($e['icon'], 14) ?></span>
            <span><strong><?= h($e['title']) ?></strong><small><?= h($e['detail']) ?></small></span>
            <?php if (!empty($e['tag'])): ?><span class="notification-tag is-<?= h(strtolower($e['tag'])) ?>" title="<?= h($e['tag'] === 'HR' ? 'From your HR workspace' : 'From My workspace') ?>"><?= h($e['tag']) ?></span><?php endif; ?>
        </a>
    <?php };
    $count = $d['bellCount'];
?>
<summary class="icon-btn web-bell" id="notification-bell" aria-label="Notifications<?= $count ? ', ' . $count . ' new' : '' ?>" aria-haspopup="true" aria-expanded="false">
    <?= icon('bell') ?><?php if ($count): ?><span class="icon-count" aria-hidden="true"><?= $count > 99 ? '99+' : $count ?></span><?php endif; ?>
</summary>
<div class="popover notification-popover" id="notification-popover" data-token="<?= h($_SESSION['web_csrf'] ?? '') ?>">
    <div class="notification-popover-head"><strong>Notifications</strong><?php if ($count): ?><span class="pill"><?= $count ?> new</span><button type="button" class="notification-mark-all" data-notification-read-all>Mark all as read</button><?php endif; ?></div>
    <?php foreach ($d['entries'] as $e) $item($e); ?>
    <?php if ($d['footer'] !== ''): ?><a class="notification-footer" href="<?= h($d['footer']) ?>">Review pending requests</a><?php endif; ?>
    <?php if ($d['other']): ?>
        <div class="notification-group"><?= h($d['isAdmin'] ? 'From My workspace' : 'From your HR workspace') ?></div>
        <?php foreach ($d['other'] as $e) $item($e); ?>
    <?php endif; ?>
    <?php if (!$d['entries'] && !$d['other']): ?>
        <div class="notification-empty"><?= icon('check', 18) ?><strong>No pending notifications</strong><span>There are no new notifications.</span></div>
    <?php endif; ?>
</div>
<?php
}
