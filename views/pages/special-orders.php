<?php
/* Special Orders, laid out like COE requests, for HR and employees alike: "Open requests" and an
   "Archive" (signed or declined SOs); clicking a request opens its details.
   - HR: Edit request, Prepare SO (the SO/RTA document editor), Print, Send signed copy, Decline.
   - Employees: their own requests, a short request form (as for a COE), Edit request until HR
     prepares the SO, Cancel, Preview SO (the SO on paper; a DRAFT until HR prepares it) and View signed SO.
   All features of the original page are kept: stage filters, SO No., group participants, email status.
   The previous version of this page is kept in special-orders-v1.php: open special-orders?view=classic. */
if (($_GET['view'] ?? '') === 'classic') {
    require __DIR__ . '/special-orders-v1.php';
    return;
}
$isAdmin = is_admin($user);
$me = $isAdmin ? 0 : (int) $user['employeeId'];
$people = array_column($state['employees'], null, 'id');
$allOrders = array_values(array_filter($state['employeeRequests'], function ($r) { return $r['type'] === 'special_order'; }));
$groups = [];
foreach ($allOrders as $r) $groups[$r['docId']][] = $r;
$nameOf = function (int $empId) use ($people) { return isset($people[$empId]) ? employee_name($people[$empId]) : 'Former employee'; };
$fmt = function (?string $date) { return $date ? (new DateTimeImmutable($date))->format('M j, Y') : '—'; };

$archive = ($_GET['archive'] ?? '') === '1';
$search = $archive && is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
// HR: one row per SO (participants are listed inside it). Employees: their own requests.
$orders = array_values(array_filter($allOrders, function ($r) use ($isAdmin, $me, $archive) {
    if ($isAdmin ? $r['groupId'] !== null : $r['empId'] !== $me) return false;
    return in_array(special_order_stage($r), ['signed', 'declined'], true) === $archive;
}));
// The original stage filters, inside each tab: Open = To generate / For CSS signature; Archive = Signed / Declined.
$stages = $archive ? ['' => 'All', 'signed' => 'Signed', 'declined' => 'Declined'] : ['' => 'All open', 'requested' => 'To generate', 'for_signature' => 'For CSS signature'];
$counts = ['' => count($orders)];
foreach ($orders as $o) { $s = special_order_stage($o); $counts[$s] = ($counts[$s] ?? 0) + 1; }
$stage = is_string($_GET['stage'] ?? null) && array_key_exists($_GET['stage'], $stages) ? $_GET['stage'] : '';
if ($stage !== '') $orders = array_values(array_filter($orders, function ($o) use ($stage) { return special_order_stage($o) === $stage; }));
$listQuery = ($archive ? ['archive' => 1] : []) + ($stage !== '' ? ['stage' => $stage] : []) + ($search !== '' ? ['q' => $search] : []);
$steps = [
    ['Request', $isAdmin ? 'Employees submit the activity, dates and venue.' : 'Submit the activity, dates and venue.'],
    ['Generate SO/RTA', 'The secretary completes the SO/RTA, lists the participants and prints it for the CSS’s signature.'],
    ['Signed & emailed', 'The signed copy is stored and emailed to every participant.'],
    ['On the calendar', 'The activity and names are added to the calendar for each day.'],
];
if ($search !== '') {
    $orders = array_values(array_filter($orders, function ($o) use ($search, $groups, $nameOf) {
        $haystack = $o['purpose'] . ' ' . $o['destination'] . ' ' . special_order_plain_text((string) $o['soNumber']) . ' ' . implode(' ', array_map(function ($m) use ($nameOf) { return $nameOf($m['empId']); }, $groups[$o['docId']] ?? [$o]));
        return mb_stripos($haystack, $search) !== false;
    }));
}
$pageRows = paginate($orders, 'p', 10);
$rows = $pageRows['rows'];
$editFields = function (array $o) {
    field('purpose', 'Activity', $o['purpose'], 'text', true, '', ['maxlength' => '160']);
    field('destination', 'Venue', $o['destination'], 'text', false, '', ['maxlength' => '160']);
    field('start', 'Start date', $o['start'], 'date');
    field('end', 'End date (if more than one day)', $o['end'] ?? '', 'date', false);
    field('details', 'Notes', $o['details'], 'text', false, '', ['maxlength' => '1000']);
};
?>
<div class="employee-dashboard" id="so-requests-dashboard">
    <div class="page-head">
        <div><h1>Special Orders</h1><p><?= $isAdmin
            ? 'View employee requests, correct details, prepare the SO/RTA and send the signed copy.'
            : 'Request a Special Order, check what you submitted and correct it until HR prepares it.' ?></p></div>
        <div class="actions">
            <?php if ($isAdmin): ?>
                <a class="btn ghost" href="<?= h(page_url('special-orders', ['view' => 'classic'])) ?>" title="The previous Special Orders page">Previous version</a>
            <?php else: ?>
                <a class="btn" href="<?= h(page_url('special-order-request')) ?>" title="Fill in the activity, dates and venue on the Special Order itself">Fill in on the SO</a>
                <details class="form-disclosure" data-form-dialog="form"><summary class="btn primary">Request Special Order</summary>
                    <?php
                    post_form('employee.request.create', ['empId' => $me, 'type' => 'special_order']);
                    $editFields(['purpose' => '', 'destination' => '', 'start' => today(), 'end' => '', 'details' => '']);
                    end_form('Submit request');
                    ?>
                </details>
            <?php endif; ?>
        </div>
    </div>
    <ol class="so-steps" aria-label="How a Special Order is processed">
        <?php foreach ($steps as $i => [$title, $text]): ?>
            <li><span class="so-step-n"><?= $i + 1 ?></span><span><strong><?= h($title) ?></strong><small><?= h($text) ?></small></span></li>
        <?php endforeach; ?>
    </ol>
    <nav class="toolbar" aria-label="Special Order sections">
        <a class="btn<?= !$archive ? ' primary' : '' ?>" href="<?= h(page_url('special-orders')) ?>"<?= !$archive ? ' aria-current="page"' : '' ?>>Open requests</a>
        <a class="btn<?= $archive ? ' primary' : '' ?>" href="<?= h(page_url('special-orders', ['archive' => 1])) ?>"<?= $archive ? ' aria-current="page"' : '' ?>>Archive</a>
        <span class="so-stage-filters" aria-label="Filter by stage">
            <?php foreach ($stages as $value => $label): ?>
                <a class="chip-btn<?= $value === $stage ? ' on' : '' ?>" href="<?= h(page_url('special-orders', ($archive ? ['archive' => 1] : []) + ($value !== '' ? ['stage' => $value] : []))) ?>"><?= h($label) ?> <span class="n"><?= $counts[$value] ?? 0 ?></span></a>
            <?php endforeach; ?>
        </span>
    </nav>
    <?php if ($archive): ?>
        <form class="toolbar" method="get" action="<?= h(page_url('special-orders')) ?>">
            <input type="hidden" name="archive" value="1">
            <?php if ($stage !== ''): ?><input type="hidden" name="stage" value="<?= h($stage) ?>"><?php endif; ?>
            <input class="input grow" name="q" type="search" value="<?= h($search) ?>" placeholder="<?= $isAdmin ? 'Search employee, activity or SO number' : 'Search activity or SO number' ?>" aria-label="Search">
            <button type="submit" class="btn">Search</button>
        </form>
    <?php endif; ?>
    <?php
    card($archive ? 'Archived Special Orders' : ($isAdmin ? 'Special Order requests' : 'My Special Order requests'));
    $headers = $isAdmin ? ['Employee', 'SO No.', 'Activity', 'Dates', $archive ? 'Signed' : 'Submitted', 'Status'] : ['Activity', 'SO No.', 'Venue', 'Dates', $archive ? 'Signed' : 'Submitted', 'Status'];
    web_table($headers, array_map(function ($o, $index) use ($groups, $nameOf, $fmt, $archive, $isAdmin) {
        $members = $groups[$o['docId']] ?? [$o];
        $label = $isAdmin ? (count($members) > 1 ? $nameOf($o['empId']) . ' +' . (count($members) - 1) : $nameOf($o['empId'])) : $o['purpose'];
        $open = function () use ($label, $index, $members, $nameOf, $isAdmin) {
            echo '<button class="btn sm" type="button" data-so-details="so-details-' . $index . '" aria-haspopup="dialog">' . h($label) . '</button>';
            // As in the original list: a group SO shows who is on it.
            if ($isAdmin && count($members) > 1) echo '<span class="sub">' . h(count($members) . ' participants: ' . implode(', ', array_slice(array_map(function ($m) use ($nameOf) { return $nameOf($m['empId']); }, $members), 0, 4)) . (count($members) > 4 ? ' +' . (count($members) - 4) . ' more' : '')) . '</span>';
        };
        $when = $archive ? $fmt($o['signedAt'] ?: $o['decidedAt']) : $fmt($o['createdAt']);
        $status = function () use ($o, $members, $isAdmin) {
            $stage = special_order_stage($o);
            special_order_stage_badge($stage);
            if ($stage === 'signed') {
                $emailed = count(array_filter($members, function ($m) { return !empty($m['emailedAt']); }));
                $errors = array_values(array_filter(array_column($members, 'emailError')));
                if ($isAdmin) echo '<span class="sub">' . ($emailed === count($members) ? 'Emailed' . (count($members) > 1 ? ' to all ' . count($members) : '') : 'Emailed to ' . $emailed . ' of ' . count($members) . ($errors ? ' · ' . h($errors[0]) : '')) . '</span>';
                else echo '<span class="sub">' . ($o['emailedAt'] ? 'Emailed ' . h(substr($o['emailedAt'], 0, 16)) : 'Not emailed yet') . '</span>';
            } elseif ($stage === 'requested' && $o['status'] === 'approved') {
                echo '<span class="sub">Approved by ' . h($o['decisionRole'] === 'hr_admin' ? 'HR' : 'supervisor') . ($o['decidedBy'] ? ' · ' . h($o['decidedBy']) : '') . '</span>';
            }
        };
        $number = special_order_plain_text((string) $o['soNumber']) ?: '—'; // the editor stores it as formatted text
        return $isAdmin
            ? [$open, $number, $o['purpose'], special_order_dates($o['start'], $o['end']), $when, $status]
            : [$open, $number, $o['destination'] ?: '—', special_order_dates($o['start'], $o['end']), $when, $status];
    }, $rows, array_keys($rows)));
    pagination($pageRows, 'special-orders', $listQuery, 'requests');
    echo '</section>';
    ?>
    <?php foreach ($rows as $index => $o):
        $stage = special_order_stage($o);
        $members = $groups[$o['docId']] ?? [$o];
        $emailed = count(array_filter($members, function ($m) { return !empty($m['emailedAt']); }));
        $errors = array_values(array_filter(array_column($members, 'emailError')));
        // HR can correct a request until it's signed; an employee only their own, until HR prepares the SO.
        $editable = $isAdmin ? !in_array($stage, ['signed', 'declined'], true) : ($stage === 'requested' && $o['groupId'] === null);
        ?>
        <dialog class="modal sign-out-dialog wide" id="so-details-<?= $index ?>" aria-labelledby="so-details-title-<?= $index ?>">
            <div class="modal-head"><h2 id="so-details-title-<?= $index ?>">Special Order request</h2></div>
            <div class="modal-body coe-request-details">
                <p><strong><?= h(mb_strtoupper($nameOf($o['empId']), 'UTF-8')) ?></strong> <?php special_order_stage_badge($stage); ?></p>
                <?php if ($o['soNumber']): ?><span class="sub"><strong>SO No.</strong> <?= h(special_order_plain_text((string) $o['soNumber'])) ?></span><?php endif; ?>
                <span class="sub"><strong>Activity</strong> <?= h($o['purpose']) ?></span>
                <?php if ($o['destination']): ?><span class="sub"><strong>Venue</strong> <?= h($o['destination']) ?></span><?php endif; ?>
                <?php if ($o['details']): ?><span class="sub"><strong>Notes</strong> <?= h($o['details']) ?></span><?php endif; ?>
                <?php if (count($members) > 1 || $isAdmin): ?>
                    <span class="sub"><strong>Participants</strong> <?= h(implode(', ', array_map(function ($m) use ($nameOf) { return $nameOf($m['empId']); }, $members))) ?></span>
                <?php endif; ?>
                <span><strong>Dates</strong> <?= h(special_order_dates($o['start'], $o['end'])) ?></span>
                <span><strong>Submitted</strong> <?= h($fmt($o['createdAt'])) ?></span>
                <?php if ($o['decisionRole'] && $stage !== 'declined'): ?>
                    <span class="sub"><strong>Approved by</strong> <?= h(($o['decisionRole'] === 'hr_admin' ? 'HR' : 'Supervisor') . ($o['decidedBy'] ? ' · ' . $o['decidedBy'] : '')) ?></span>
                <?php elseif ($stage === 'declined'): ?>
                    <span class="sub"><strong>Declined by</strong> <?= h(($o['decisionRole'] === 'supervisor' ? 'Supervisor' : 'HR') . ($o['decidedBy'] ? ' · ' . $o['decidedBy'] : '')) ?></span>
                <?php endif; ?>
                <?php if ($stage === 'signed'): ?>
                    <span class="muted"><?= $isAdmin
                        ? ($emailed === count($members) ? 'Signed copy emailed to ' . (count($members) === 1 ? 'the participant' : 'all ' . count($members) . ' participants') . '.' : 'Emailed to ' . $emailed . ' of ' . count($members) . ($errors ? ' · ' . h($errors[0]) : ''))
                        : ($o['emailedAt'] ? 'The signed copy was emailed to you.' : 'The signed copy is ready to view.') ?></span>
                <?php elseif (!$isAdmin && $stage === 'for_signature'): ?>
                    <span class="muted">HR has prepared your Special Order for the CSS’s signature, so it can no longer be edited here.</span>
                <?php endif; ?>

                <?php if ($isAdmin && $stage === 'for_signature'): ?>
                    <div class="coe-upload-panel" id="so-send-<?= $index ?>" hidden>
                        <?php post_form('specialorder.sign', ['id' => $o['id']], false, 'multipart/form-data'); ?>
                        <label class="coe-pdf-picker">
                            <input type="file" name="signedFile" accept="application/pdf,.pdf,image/jpeg,image/png,.jpg,.jpeg,.png" aria-label="Signed Special Order" required>
                            <span class="coe-pdf-picker-icon" aria-hidden="true"><?= icon('file', 22) ?></span>
                            <span class="coe-pdf-picker-copy">
                                <strong>Signed Special Order</strong>
                                <span class="muted" data-so-filename aria-live="polite">No file selected</span>
                            </span>
                            <span class="btn sm coe-pdf-picker-action" aria-hidden="true">Choose file</span>
                        </label>
                        <small class="hint">PDF, JPG or PNG up to 5 MB. It’s stored here, emailed to <?= count($members) === 1 ? 'the participant' : 'all ' . count($members) . ' participants' ?> and added to the calendar.</small>
                        <?php end_form('Send signed copy'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($editable): ?>
                    <details class="form-disclosure" data-so-edit>
                        <summary class="btn">Edit request</summary>
                        <?php
                        post_form('specialorder.update', ['id' => $o['id']]);
                        echo '<div class="form-grid full">';
                        $editFields($o);
                        echo '</div>';
                        end_form('Save corrections');
                        ?>
                    </details>
                <?php endif; ?>
            </div>
            <div class="modal-foot">
                <form method="dialog"><button class="btn" autofocus>Close</button></form>
                <?php if ($isAdmin): ?>
                    <?php if ($stage === 'requested' && $o['status'] === 'pending') action_button('employee.request.decide', 'Decline', ['id' => $o['id'], 'status' => 'rejected']); ?>
                    <?php if ($stage === 'requested' || $stage === 'for_signature'): ?>
                        <a class="btn primary" href="<?= h(page_url('special-order-edit', ['id' => $o['id']])) ?>"><?= $stage === 'requested' ? 'Prepare SO' : 'Edit SO' ?></a>
                    <?php endif; ?>
                    <?php if ($stage !== 'declined'): ?>
                        <a class="btn" href="<?= h(page_url('special-order-print', ['id' => $o['id']])) ?>" target="_blank" rel="noopener" title="See the SO/RTA on paper<?= $stage === 'requested' ? ' (draft)' : ' and print it' ?>">Preview SO</a>
                    <?php endif; ?>
                    <?php if ($stage === 'for_signature'): ?>
                        <button class="btn" type="button" data-so-send="so-send-<?= $index ?>" aria-controls="so-send-<?= $index ?>" aria-expanded="false">Send signed copy</button>
                    <?php endif; ?>
                    <?php if ($stage === 'signed'): ?>
                        <?php if ($o['hasSignedFile']): ?><a class="btn primary" href="<?= h(page_url('special-order-file', ['id' => $o['id']])) ?>" target="_blank" rel="noopener">View signed SO</a><?php endif; ?>
                        <?php action_button('specialorder.email', $emailed === count($members) ? 'Resend email' : 'Send email', ['id' => $o['id']]); ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($stage === 'requested' && $o['status'] === 'pending') confirm_action('employee.request.cancel', 'Cancel request', 'Cancel this Special Order request?', ['id' => $o['id'], 'empId' => $o['empId']]); ?>
                    <?php if ($stage !== 'declined'): ?>
                        <a class="btn<?= $stage === 'signed' ? '' : ' primary' ?>" href="<?= h(page_url('special-order-print', ['id' => $o['id']])) ?>" target="_blank" rel="noopener" title="See your Special Order on paper<?= $stage === 'requested' ? ' (draft until HR prepares it)' : '' ?>">Preview SO</a>
                    <?php endif; ?>
                    <?php if ($stage === 'signed' && $o['hasSignedFile']): ?>
                        <a class="btn primary" href="<?= h(page_url('special-order-file', ['id' => $o['docId']])) ?>" target="_blank" rel="noopener">View signed SO</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </dialog>
    <?php endforeach; ?>
</div>
<script>
    (function () {
        var dashboard = document.getElementById('so-requests-dashboard');
        dashboard.addEventListener('change', function (event) {
            var input = event.target.closest('input[name="signedFile"]');
            if (input) input.closest('.coe-pdf-picker').querySelector('[data-so-filename]').textContent = input.files[0] ? input.files[0].name : 'No file selected';
        });
        dashboard.addEventListener('click', function (event) {
            // Send signed copy: swap the request details for the upload panel, as on COE requests.
            var send = event.target.closest('[data-so-send]');
            if (send) {
                var upload = document.getElementById(send.dataset.soSend);
                var edit = send.closest('dialog').querySelector('[data-so-edit]');
                var opening = upload.hidden;
                upload.hidden = !opening;
                if (edit) { edit.hidden = opening; edit.open = false; }
                send.setAttribute('aria-expanded', String(opening));
                send.textContent = opening ? 'Back to request' : 'Send signed copy';
                if (opening) upload.querySelector('input[type="file"]').focus();
                return;
            }
            // Clicking anywhere on a row opens that request.
            var row = event.target.closest('tbody tr');
            var trigger = row && row.querySelector('[data-so-details]');
            if (!trigger) return;
            var dialog = document.getElementById(trigger.dataset.soDetails);
            dialog.showModal();
            dialog.addEventListener('close', function () { trigger.focus(); }, { once: true });
        });
    }());
</script>
